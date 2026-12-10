<?php

/**
 * OpenID provider.
 *
 * @package OWC_Signicat_OpenID
 * @author  Yard | Digital Agency
 * @since   0.0.1
 */

declare(strict_types=1);

namespace OWCSignicatOpenID\Services;

use Exception;
use Facile\OpenIDClient\Client\ClientInterface;
use Facile\OpenIDClient\Exception\OAuth2Exception;
use Facile\OpenIDClient\Exception\RemoteException;
use Facile\OpenIDClient\Service\AuthorizationService;
use Facile\OpenIDClient\Service\Builder\IntrospectionServiceBuilder;
use Facile\OpenIDClient\Service\Builder\RevocationServiceBuilder;
use Facile\OpenIDClient\Service\RevocationService;
use Facile\OpenIDClient\Service\Builder\UserInfoServiceBuilder;
use Facile\OpenIDClient\Token\TokenSet;
use OWCSignicatOpenID\ContainerManager;
use OWCSignicatOpenID\IdentityProvider;
use OWCSignicatOpenID\Interfaces\Services\IdentityProviderServiceInterface;
use OWCSignicatOpenID\Interfaces\Services\OpenIDServiceInterface;
use OWCSignicatOpenID\Interfaces\Services\SettingsServiceInterface;
use OWC\IdpUserData\UserDataInterface;
use Odan\Session\SessionInterface;
use Psr\Http\Client\ClientInterface as HttpClientInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Log\LoggerInterface;
use RuntimeException;
use WP_Error;

use function Facile\OpenIDClient\parse_callback_params;

class OpenIDService extends Service implements OpenIDServiceInterface
{
	private const DIGID_GENERIC_ERROR       = 'Inloggen bij deze organisatie is niet gelukt. Probeert u het later nog een keer. Lukt het nog steeds niet? Log in bij Mijn DigiD. Zo controleert u of uw DigiD goed werkt. Mogelijk is er een storing bij de organisatie waar u inlogt.';
	private const EHERKENNING_GENERIC_ERROR = 'Inloggen bij deze organisatie is niet gelukt. Probeert u het later nog een keer. Mogelijk is er een storing bij de organisatie waar u inlogt.';

	/**
	 * Maximum period of inactivity before a session is ended server-side (DigiD checklist T10).
	 * Also used by the modal, which only acts as the UX layer on top of this check.
	 *
	 * @since 3.3.0
	 */
	public const SESSION_IDLE_TIMEOUT_MINUTES = 15;

	private const LAST_ACTIVITY_SESSION_KEY_PREFIX = 'owc_openid_last_activity_';

	/**
	 * Stores the IDP end-session URL of a slot that ended through the idle timeout,
	 * so a later logout can still end the upstream session.
	 */
	private const PENDING_LOGOUT_SESSION_KEY_PREFIX = 'owc_openid_pending_logout_';

	protected ClientInterface $client;
	protected AuthorizationService $authorizationService;
	protected SessionInterface $session;
	protected SettingsServiceInterface $settings;
	protected IdentityProviderServiceInterface $identityProviderService;
	protected HttpClientInterface $httpClient;
	protected LoggerInterface $logger;

	private array $introspectCache = array();
	private array $userInfoCache   = array();

	public function __construct(
		ClientInterface $client,
		AuthorizationService $authorizationService,
		SessionInterface $session,
		SettingsServiceInterface $settings,
		IdentityProviderServiceInterface $identityProviderService,
		HttpClientInterface $httpClient,
		LoggerInterface $logger
	) {
		$this->client                  = $client;
		$this->authorizationService    = $authorizationService;
		$this->session                 = $session;
		$this->settings                = $settings;
		$this->identityProviderService = $identityProviderService;
		$this->httpClient              = $httpClient;
		$this->logger                  = $logger;

		foreach ($this->getEnabledIdentityProviders() as $identityProvider) {
			add_filter( 'owc_' . $identityProvider->getSlug() . '_is_logged_in', fn (bool $isLoggedIn ): bool => $this->isUserLoggedIn( $isLoggedIn, $identityProvider->getSlug() ) );
			add_filter( 'owc_' . $identityProvider->getSlug() . '_userdata', fn (?UserDataInterface $userData ): ?UserDataInterface => $this->retrieveUserInfo( $userData, $identityProvider->getSlug() ) );

			// Filters for the partner/second login session (slot '2'). Mirrors the primary filters above, scoped to slot '2'.
			add_filter( 'owc_' . $identityProvider->getSlug() . '_is_logged_in_2', fn (bool $isLoggedIn ): bool => $this->isUserLoggedIn( $isLoggedIn, $identityProvider->getSlug(), '2' ) );
			add_filter( 'owc_' . $identityProvider->getSlug() . '_userdata_2', fn (?UserDataInterface $userData ): ?UserDataInterface => $this->retrieveUserInfo( $userData, $identityProvider->getSlug(), '2' ) );
		}

		add_action( 'template_redirect', $this->syncSessionActivity( ... ), 0 );
	}

	/**
	 * Applies the idle timeout and records activity for every login slot before any output is sent.
	 *
	 * During rendering the session can be closed (e.g. by flashErrors()) and, once headers are sent,
	 * it cannot be reopened, so activity updates and idle cleanup done at that point would be lost.
	 * Doing both here, while the session is still writable, makes later checks in the request read-only.
	 * The session is deliberately not saved (closed) here: PHP persists it at the end of the request,
	 * and closing it early would prevent later writes such as storing OAuth state.
	 * The exception is a slot that exceeded the idle timeout: endIdleSession() saves the session right away.
	 * Because no headers are sent yet at this point, the next check simply starts the session again.
	 *
	 * @since 3.3.0
	 */
	public function syncSessionActivity(): void
	{
		$sessionName = $this->getSessionName();

		// Don't start a session for visitors that never logged in.
		if ( ! isset( $_COOKIE[ $sessionName ] ) && ! $this->session->isStarted()) {
			return;
		}

		$loginSlots = ContainerManager::getContainer()->get( 'allowed_login_slots' );

		foreach ($this->getEnabledIdentityProviders() as $identityProvider) {
			foreach ($loginSlots as $slot) {
				$this->hasActiveSession( $identityProvider, $slot );
			}
		}
	}

	public function getScopesSupported(): ?array
	{
		return $this->client->getIssuer()->getMetadata()->getScopesSupported();
	}

	public function getEnabledIdentityProviders(): array
	{
		return $this->identityProviderService->getEnabledIdentityProviders();
	}

	public function retrieveUserInfo(?UserDataInterface $userInfo, string $idpSlug, string $slot = '' ): ?UserDataInterface
	{
		$idp = $this->identityProviderService->getIdentityProvider( $idpSlug );

		if (null === $idp) {
			return $userInfo;
		}

		if ($this->hasActiveSession( $idp, $slot )) {
			$userDataClass = $idp->getUserDataClass();
			$userInfo      = new $userDataClass( $this->getUserInfo( $idp, $slot ), $idp->getMapping() );
		}

		return $userInfo;
	}

	public function isUserLoggedIn(bool $isUserLoggedIn, string $idpSlug, string $slot = '' ): bool
	{
		$idp = $this->identityProviderService->getIdentityProvider( $idpSlug );
		if (null === $idp) {
			return $isUserLoggedIn;
		}

		if ($this->hasActiveSession( $idp, $slot )) {
			$isUserLoggedIn = true;
		}

		return $isUserLoggedIn;
	}

	public function getLoginUrl(IdentityProvider $identityProvider, ?string $redirectUrl = null, ?string $refererUrl = null, array $selectedIdpScopes = array(), string $slot = '' ): string
	{
		$idpScopes = array(
			'digid'       => array( 'offline_access' ),
			'eherkenning' => array( 'eherkenning-extra' ),
		);

		$args = array_filter(
			array(
				'idp'         => $identityProvider->getSlug(),
				// Encode the URLs, otherwise their own query args (e.g. gf_token) become separate args of the login URL and get lost.
				'redirectUrl' => $redirectUrl ? rawurlencode( $redirectUrl ) : null,
				'refererUrl'  => $refererUrl ? rawurlencode( $refererUrl ) : null,
				'idpScopes'   => implode(
					' ',
					array_unique(
						array_merge( $idpScopes[ $identityProvider->getSlug() ] ?? array(), $selectedIdpScopes )
					)
				),
				'slot'        => $slot,
			)
		);

		return add_query_arg(
			$args,
			home_url( $this->settings->getSetting( 'path_login' ) )
		);
	}

	public function getLogoutUrl(?IdentityProvider $identityProvider = null, ?string $redirectUrl = null, ?string $refererUrl = null ): string
	{
		$args = array_filter(
			array(
				'idp'         => $identityProvider ? $identityProvider->getSlug() : null,
				'redirectUrl' => $redirectUrl ? rawurlencode( $redirectUrl ) : null,
				'refererUrl'  => $refererUrl ? rawurlencode( $refererUrl ) : null,
			)
		);

		return add_query_arg(
			$args,
			home_url( $this->settings->getSetting( 'path_logout' ) )
		);
	}

	public function authenticate(IdentityProvider $identityProvider, ?string $redirectUrl, ?string $refererUrl = null, string $slot = '' ): void
	{
		$stateID = $this->saveState(
			array(
				'identityProvider' => $identityProvider,
				'redirectUrl'      => $redirectUrl,
				'refererUrl'       => $refererUrl ?? wp_get_referer(),
				'slot'             => $slot,
			)
		);

		$simulatorEnabled = (bool) $this->settings->getSetting( 'enable_simulator' );

		$scope     = array( 'openid' );
		$acrValues = array();

		if ($this->isLegacyImplementation()) {
			$scope[] = $simulatorEnabled ? 'idp_scoping:simulator' : $identityProvider->getScope();
		} else {
			$acrValues[] = $simulatorEnabled ? 'idp:simulator' : 'idp:' . $identityProvider->getSlug();
			$scope[]     = 'nin';
		}

		$scope = array_merge( $scope, $identityProvider->getIdpScopes() );

		$params = array_filter(
			array(
				'scope'      => implode( ' ', array_unique( array_filter( $scope ) ) ),
				'state'      => $stateID,
				'acr_values' => implode( ',', $acrValues ),
				'prompt'     => 'login',
			)
		);

		$redirect_authorization_uri = $this->authorizationService->getAuthorizationUri( $this->client, $params );

		header( 'Location: ' . $redirect_authorization_uri );
		exit();
	}

	public function isLegacyImplementation(): bool
	{
		return strpos( $this->settings->getSetting( 'configuration_url' ), 'broker/sp/oidc/' ) !== false;
	}

	public function redirectToLogout(IdentityProvider $identityProvider, string $redirectUrl, ?string $refererUrl = null )
	{
	}

	// public function logout(IdentityProvider $identityProvider, string $redirectUrl): void
	// {
	//     $stateID = bin2hex(random_bytes(12));

	//     $logoutUrl = $this->client->getIssuer()->getMetadata()->get('');
	// }

	public function handleCallback(ServerRequestInterface $server_request ): void
	{
		$rawCallbackParams = parse_callback_params( $server_request );
		$stateId           = sanitize_key( $rawCallbackParams['state'] ?? '' );

		if (empty( $stateId )) {
			wp_safe_redirect( home_url() );
			exit();
		}

		$state            = $this->popState( $stateId );
		$identityProvider = $state['identityProvider'];
		$slot             = $state['slot'] ?? '';

		try {
			$callback_params = $this->authorizationService->getCallbackParams( $server_request, $this->client );
		} catch (OAuth2Exception $exception) {
			$this->maybeStartSession();
			$this->handleIdpsError( $exception, $identityProvider );
			$this->session->save();
			wp_safe_redirect( $state['refererUrl'] ?? home_url() );
			exit;
		}

		$this->maybeStartSession();

		$tokenSet = $this->authorizationService->callback( $this->client, $callback_params );
		if (null === $tokenSet->getIdToken()) {
			throw new RuntimeException( 'Unauthorized' );
		}

		// Rotate the session ID before storing the authenticated identity.
		$this->session->regenerateId();
		$this->setIdpTokenSet( $identityProvider, $tokenSet, $slot );
		// A new login supersedes a pending logout of an earlier idle-ended session in this slot.
		$this->session->delete( $this->getPendingLogoutSessionKey( $identityProvider, $slot ) );
		$this->touchLastActivity( $identityProvider, $slot );
		$this->session->save();

		wp_safe_redirect( $state['redirectUrl'] );
		exit;
	}

	private function handleIdpsError(OAuth2Exception $exception, IdentityProvider $identityProvider ): void
	{
		$allowed = array( 'AuthnFailed' );

		if (in_array( $exception->getError(), $allowed, true )) {
			$errorText = ContainerManager::getContainer()->get( 'idps_errors' )[ $exception->getError() ] ?? $exception->getDescription();
		} elseif ('IDP-3200' === $exception->getError()) {
			$errorText = __( 'The user cancelled the login process', 'owc-signicat-openid' );
		} elseif ('digid' === $identityProvider->getSlug()) {
			$errorText = self::DIGID_GENERIC_ERROR; // Generic error message for all other errors, to avoid showing technical details to the user.
		} elseif ('eherkenning' === $identityProvider->getSlug()) {
			$errorText = self::EHERKENNING_GENERIC_ERROR; // Generic error message for all other errors, to avoid showing technical details to the user.
		} else {
			$errorText = $exception->getDescription();
		}

		$this->session->getFlash()->add( $identityProvider->getSlug(), $errorText );
	}

	/**
	 * Retrieves flash errors for a specific IDP.
	 *
	 * Flash messages are automatically removed after retrieval. Due to the hybrid
	 * session setup, the flash storage is explicitly cleared to prevent stale
	 * messages from reappearing on subsequent requests.
	 *
	 * @since 3.0.0
	 */
	public function flashErrorsByIdp(string $idp ): array
	{
		$errors = $this->session->getFlash()->get( $idp );

		if ( 0 === count( $errors ) ) {
			return array();
		}

		// Clear the flash messages for this IDP to avoid them persisting through the native session storage.
		$this->session->getFlash()->set( $idp, array() );
		$this->session->save();

		return $errors;
	}

	/**
	 * @return WP_Error|bool
	 */
	public function refresh(IdentityProvider $identityProvider, string $slot = '' )
	{
		$this->maybeStartSession();

		// An active session only needs its activity timestamp updated (done by hasActiveSession); a refresh token is only required once the access token expired.
		if ($this->hasActiveSession( $identityProvider, $slot )) {
			$this->session->save();

			return true;
		}

		if ( ! $this->hasIdpTokenSet( $identityProvider, $slot ) || null === $this->getIdpTokenSet( $identityProvider, $slot )->getRefreshToken()) {
			return new WP_Error( 'missing_refresh_token', 'Missing refresh token' );
		}

		try {
			$tokenSet = $this->authorizationService->refresh( $this->client, $this->getIdpTokenSet( $identityProvider, $slot )->getRefreshToken() );
		} catch (Exception $e) {
			return new WP_Error( 'refresh_failed', 'Refreshing the session failed' );
		}

		$this->setIdpTokenSet( $identityProvider, $tokenSet, $slot );
		$this->touchLastActivity( $identityProvider, $slot );
		$this->session->save();

		return true;
	}

	public function getUserInfo(IdentityProvider $identityProvider, string $slot = '' ): array
	{
		$this->maybeStartSession();
		if ( ! $this->hasActiveSession( $identityProvider, $slot )) {
			return array();
		}

		$cacheKey = $identityProvider->getSlug() . '_' . $slot;

		if (isset( $this->userInfoCache[ $cacheKey ] )) {
			return $this->userInfoCache[ $cacheKey ];
		}

		$tokenSet        = $this->getIdpTokenSet( $identityProvider, $slot );
		$userInfoService = ( new UserInfoServiceBuilder() )->setHttpClient( $this->httpClient )->build();

		try {
			$userInfo = $userInfoService->getUserInfo( $this->client, $tokenSet );
		} catch (Exception $e) {
			$userInfo = array();
		}

		if (array() === $userInfo && $tokenSet instanceof TokenSet) {
			$userInfo = $tokenSet->claims();
		}

		$this->userInfoCache[ $cacheKey ] = $userInfo;

		return $userInfo;
	}

	/**
	 * Revokes the tokens of the given IDP and slot and returns the IDP end-session URL.
	 * For a slot that already ended through the idle timeout, the tokens were revoked then:
	 * only the end-session URL stored at that moment is returned (once), so the upstream session can still end.
	 */
	public function revoke(IdentityProvider $identityProvider, string $slot = '' ): string
	{
		$this->maybeStartSession();

		// Not saved here: saving closes the session, so later deletes in this method would be lost.
		// The save in removeIdpTokenSet() also persists this delete.
		$pendingLogoutKey = $this->getPendingLogoutSessionKey( $identityProvider, $slot );
		$pendingLogoutUrl = $this->session->get( $pendingLogoutKey );
		$this->session->delete( $pendingLogoutKey );

		if ( ! $this->hasIdpTokenSet( $identityProvider, $slot )) {
			if (is_string( $pendingLogoutUrl ) && '' !== $pendingLogoutUrl) {
				$this->session->save();

				return $pendingLogoutUrl;
			}

			throw new RuntimeException( 'You are not logged in' );
		}

		$tokenSet = $this->getIdpTokenSet( $identityProvider, $slot );

		if ( ! $tokenSet instanceof TokenSet ) {
			throw new RuntimeException( 'Invalid token set' );
		}

		try {
			$this->revokeTokens( $tokenSet, $identityProvider, $slot );
		} finally {
			$this->session->delete( $this->getLastActivitySessionKey( $identityProvider, $slot ) );
			$this->removeIdpTokenSet( $identityProvider, $slot );
		}

		return $this->buildEndSessionUrl( $tokenSet );
	}

	/**
	 * Revokes the access and refresh token independently, so a failure on one
	 * never prevents the other from being revoked at the IDP.
	 * Errors are logged and swallowed to ensure local cleanup always occurs.
	 *
	 * @since 3.3.0
	 */
	private function revokeTokens(TokenSet $tokenSet, IdentityProvider $identityProvider, string $slot = '' ): void
	{
		try {
			$revocationService = ( new RevocationServiceBuilder() )->build();
		} catch (Exception $e) {
			$this->logger->warning( 'Building the revocation service failed', array( 'error' => $e->getMessage() ) );

			return;
		}

		$revokers = array(
			'access_token'  => fn () => $this->revokeAccessToken( $tokenSet, $revocationService ),
			'refresh_token' => fn () => $this->revokeRefreshToken( $tokenSet, $revocationService ),
		);

		foreach ($revokers as $tokenType => $revoker) {
			try {
				$revoker();
			} catch (Exception $e) {
				$this->logger->warning(
					'Revoking token failed',
					array(
						'idp'        => $identityProvider->getSlug(),
						'slot'       => $slot,
						'token_type' => $tokenType,
						'error'      => $e->getMessage(),
					)
				);
			}
		}
	}

	private function revokeAccessToken( TokenSet $tokenSet, RevocationService $revocationService ): void
	{
		$accessToken = $tokenSet->getAccessToken();

		if ( ! is_string( $accessToken ) || '' === $accessToken ) {
			return;
		}

		$revocationService->revoke(
			$this->client,
			$accessToken,
			array(
				'token_type_hint' => 'access_token',
			)
		);
	}

	private function revokeRefreshToken( TokenSet $tokenSet, RevocationService $revocationService ): void
	{
		$refreshToken = $tokenSet->getRefreshToken();

		if ( ! is_string( $refreshToken ) || '' === $refreshToken ) {
			return;
		}

		$revocationService->revoke(
			$this->client,
			$refreshToken,
			array(
				'token_type_hint' => 'refresh_token',
			)
		);
	}

	private function buildEndSessionUrl( TokenSet $tokenSet ): string
	{
		$endSession = $this->client->getIssuer()->getMetadata()->get( 'end_session_endpoint' );

		if ( ! is_string( $endSession ) || '' === $endSession) {
			throw new RuntimeException( 'End session endpoint not configured for this identity provider' );
		}

		$idToken = $tokenSet->getIdToken();

		if ( ! is_string( $idToken ) || '' === $idToken ) {
			throw new RuntimeException( 'ID token is required for logout' );
		}

		$params = array(
			'id_token_hint'            => $idToken,
			'post_logout_redirect_uri' => home_url(),
		);

		$logoutUrl = esc_url_raw( $endSession . ( str_contains( $endSession, '?' ) ? '&' : '?' ) . http_build_query( $params ) );

		return ( $logoutUrl );
	}

	public function introspect(IdentityProvider $identityProvider, string $slot = '' ): array
	{
		if ( ! $this->hasIdpTokenSet( $identityProvider, $slot )) {
			return array();
		}

		$cacheKey = $identityProvider->getSlug() . '_' . $slot;

		if (isset( $this->introspectCache[ $cacheKey ] )) {
			return $this->introspectCache[ $cacheKey ];
		}

		$introspectionService = ( new IntrospectionServiceBuilder() )->build();

		try {
			$result = $introspectionService->introspect( $this->client, $this->getIdpTokenSet( $identityProvider, $slot )->getAccessToken() );
		} catch (Exception | RemoteException $e) {
			$result = array();
		}

		$this->introspectCache[ $cacheKey ] = $result;

		return $result;
	}

	/**
	 * Whether a token set is stored for the given IDP and slot, without applying the idle timeout
	 * or any other validation. Used for logout, where expired tokens must still be revoked.
	 * A slot that ended through the idle timeout counts as well while its end-session URL is pending,
	 * so logout can still end the upstream session.
	 *
	 * @since 3.3.0
	 */
	public function hasStoredTokenSet(IdentityProvider $identityProvider, string $slot = '' ): bool
	{
		$this->maybeStartSession();

		return $this->hasIdpTokenSet( $identityProvider, $slot )
			|| $this->session->has( $this->getPendingLogoutSessionKey( $identityProvider, $slot ) );
	}

	public function hasActiveSession(IdentityProvider $identityProvider, string $slot = '' ): bool
	{
		$this->maybeStartSession();

		if ( ! $this->hasIdpTokenSet( $identityProvider, $slot )) {
			return false;
		}

		if ($this->isIdleTimeoutExceeded( $identityProvider, $slot )) {
			$this->endIdleSession( $identityProvider, $slot );

			return false;
		}

		if ( ! $this->isTokenSetActive( $identityProvider, $slot )) {
			return false;
		}

		$this->touchLastActivity( $identityProvider, $slot );

		return true;
	}

	/**
	 * @since 3.3.0
	 */
	private function isTokenSetActive(IdentityProvider $identityProvider, string $slot = '' ): bool
	{
		$introspect = $this->introspect( $identityProvider, $slot );

		if ( true === ( $introspect['active'] ?? false ) ) {
			return true;
		}

		$tokenSet = $this->getIdpTokenSet( $identityProvider, $slot );

		if (null === $tokenSet) {
			return false;
		}

		$exp = $tokenSet->claims()['exp'] ?? null;

		if (is_int( $exp )) {
			return time() < $exp;
		}

		return false;
	}

	public function flashErrors(): array
	{
		$errors = $this->session->getFlash()->all();
		$this->session->save();

		return $errors;
	}

	public function setFlashError(string $error, string $description ): void
	{
		$this->session->getFlash()->add( $error, $description );
	}

	private function maybeStartSession()
	{
		if ( ! $this->session->isStarted() && ! headers_sent()) {
			$this->startOwnSession();

			return;
		}

		if (count( $this->session->all() ) > 0) {
			return; // Storage is already populated.
		}

		if (session_name() === $this->getSessionName()) {
			// The running session is ours, sync the storage.
			if ($this->isNativeSessionValid()) {
				$this->session->setValues( $_SESSION );
			}

			return;
		}

		// A different session is running (e.g. the Aura session of owc-gravityforms-digid), even if it is still empty.
		// Close it and start our own so the correct token data is loaded.
		if ($this->session->isStarted() && ! headers_sent()) {
			session_write_close();
			$this->startOwnSession();
		}
	}

	/**
	 * Starts the session with the ID from our own cookie.
	 *
	 * After another session was closed in this request, PHP keeps its ID and session_start() reuses it,
	 * even under a different session name. Without setting the ID explicitly, the other session's data
	 * would be loaded and our cookie overwritten with its ID, losing the stored token sets.
	 *
	 * The cookie lifetime is forced to 0 right before starting, because Odan falls back to the ini value
	 * for a lifetime of 0. Odan sets that ini value in its constructor, but PHP ignores the change while
	 * another session is active, and another plugin may have changed it since. Without this reset our
	 * cookie could inherit a persistent lifetime and survive closing the browser (DigiD checklist T10).
	 *
	 * @since 3.3.0
	 */
	private function startOwnSession(): void
	{
		// No session is active at this point, so PHP accepts the change.
		ini_set( 'session.cookie_lifetime', '0' );

		$cookieId = $_COOKIE[ $this->getSessionName() ] ?? null;

		if (is_string( $cookieId ) && 1 === preg_match( '/^[a-zA-Z0-9,-]{1,256}$/', $cookieId )) {
			session_id( $cookieId );
		} elseif ('' !== session_id()) {
			// session_create_id() returns false on failure; never fall back to the other session's ID.
			session_id( session_create_id() ?: bin2hex( random_bytes( 16 ) ) );
		}

		$this->session->start();
	}

	private function getSessionName(): string
	{
		return ContainerManager::getContainer()->get( 'session_options' )['name'] ?? 'OWC_Signicat_OpenID';
	}

	private function isNativeSessionValid(): bool
	{
		if (session_status() !== PHP_SESSION_ACTIVE) {
			return false;
		}

		return is_array( $_SESSION ) && 0 < count( $_SESSION );
	}

	private function saveState(array $state ): string
	{
		$stateID = bin2hex( random_bytes( 12 ) );
		$this->maybeStartSession();
		$this->session->set( $stateID, $state );
		$this->session->save();

		return $stateID;
	}

	private function popState(string $stateID ): array
	{
		$this->maybeStartSession();
		if ( ! $this->session->has( $stateID )) {
			throw new RuntimeException( 'State not found' );
		}

		$state = $this->session->get( $stateID );
		$this->session->delete( $stateID );

		return $state;
	}

	private function getSessionKey(IdentityProvider $identityProvider, string $slot = '' ): string
	{
		$key = 'owc_openid_' . $identityProvider->getSlug();

		return $slot !== '' ? $key . '_' . $slot : $key;
	}

	private function hasIdpTokenSet(IdentityProvider $identityProvider, string $slot = '' ): bool
	{
		$key = $this->getSessionKey( $identityProvider, $slot );

		return $this->session->has( $key ) && is_a( $this->session->get( $key ), TokenSet::class );
	}

	private function getIdpTokenSet(IdentityProvider $identityProvider, string $slot = '' ): ?TokenSet
	{
		return $this->session->get( $this->getSessionKey( $identityProvider, $slot ) );
	}

	private function setIdpTokenSet(IdentityProvider $identityProvider, TokenSet $tokenSet, string $slot = '' ): void
	{
		$this->session->set( $this->getSessionKey( $identityProvider, $slot ), $tokenSet );
	}

	/**
	 * @since 3.3.0
	 */
	private function getLastActivitySessionKey(IdentityProvider $identityProvider, string $slot = '' ): string
	{
		$key = self::LAST_ACTIVITY_SESSION_KEY_PREFIX . $identityProvider->getSlug();

		return $slot !== '' ? $key . '_' . $slot : $key;
	}

	private function getPendingLogoutSessionKey(IdentityProvider $identityProvider, string $slot = '' ): string
	{
		$key = self::PENDING_LOGOUT_SESSION_KEY_PREFIX . $identityProvider->getSlug();

		return $slot !== '' ? $key . '_' . $slot : $key;
	}

	/**
	 * Records the current time as the last activity for the given IDP and slot.
	 * Only effective while the native session is open; after save() the write would be lost,
	 * which is why syncSessionActivity() already records activity before any output is sent.
	 *
	 * @since 3.3.0
	 */
	private function touchLastActivity(IdentityProvider $identityProvider, string $slot = '' ): void
	{
		if ( ! $this->session->isStarted()) {
			return;
		}

		$this->session->set( $this->getLastActivitySessionKey( $identityProvider, $slot ), time() );
	}

	/**
	 * A missing timestamp is treated as expired, so sessions without activity tracking
	 * (e.g. created before this check existed) cannot live on indefinitely.
	 *
	 * @since 3.3.0
	 */
	private function isIdleTimeoutExceeded(IdentityProvider $identityProvider, string $slot = '' ): bool
	{
		$lastActivity = $this->session->get( $this->getLastActivitySessionKey( $identityProvider, $slot ) );

		if ( ! is_int( $lastActivity )) {
			return true;
		}

		return ( time() - $lastActivity ) > self::SESSION_IDLE_TIMEOUT_MINUTES * MINUTE_IN_SECONDS;
	}

	/**
	 * Ends a login slot that exceeded the idle timeout: revokes its tokens at the IDP and removes
	 * only that slot's token set and timestamp. The native session itself is kept, so pending
	 * OAuth state (e.g. a login started in another tab) and other login slots are preserved.
	 * The IDP end-session URL is kept separately: it needs the ID token, which is removed with the
	 * token set, and a later logout must still be able to end the upstream session.
	 *
	 * @since 3.3.0
	 */
	private function endIdleSession(IdentityProvider $identityProvider, string $slot = '' ): void
	{
		$tokenSet = $this->getIdpTokenSet( $identityProvider, $slot );

		if ($tokenSet instanceof TokenSet) {
			$this->revokeTokens( $tokenSet, $identityProvider, $slot );

			try {
				$this->session->set( $this->getPendingLogoutSessionKey( $identityProvider, $slot ), $this->buildEndSessionUrl( $tokenSet ) );
			} catch (Exception $e) {
				$this->logger->warning( 'Building the end-session URL for an idle session failed', array( 'error' => $e->getMessage() ) );
			}
		}

		$this->session->delete( $this->getSessionKey( $identityProvider, $slot ) );
		$this->session->delete( $this->getLastActivitySessionKey( $identityProvider, $slot ) );

		$cacheKey = $identityProvider->getSlug() . '_' . $slot;
		unset( $this->introspectCache[ $cacheKey ], $this->userInfoCache[ $cacheKey ] );

		$this->session->save();
	}

	private function removeIdpTokenSet(IdentityProvider $identityProvider, string $slot = '' ): void
	{
		$this->session->delete( $this->getSessionKey( $identityProvider, $slot ) );
		$this->session->save();

		$cacheKey = $identityProvider->getSlug() . '_' . $slot;
		unset( $this->introspectCache[ $cacheKey ], $this->userInfoCache[ $cacheKey ] );
	}
}
