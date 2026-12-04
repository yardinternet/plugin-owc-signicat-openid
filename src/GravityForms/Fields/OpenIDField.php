<?php

declare(strict_types=1);

namespace OWCSignicatOpenID\GravityForms\Fields;

use GFAPI;
use GFFormDisplay;
use GFFormsModel;
use GF_Field;
use OWCSignicatOpenID\ContainerManager;
use OWCSignicatOpenID\Interfaces\Services\IdentityProviderServiceInterface;
use OWCSignicatOpenID\IdentityProvider;
use OWCSignicatOpenID\Interfaces\Services\OpenIDServiceInterface;
use OWC\IdpUserData\DigiDPartnerSession;
use OWC\IdpUserData\DigiDSession;
use OWC\IdpUserData\eHerkenningPartnerSession;
use OWC\IdpUserData\eHerkenningSession;

class OpenIDField extends GF_Field {

	protected OpenIDServiceInterface $openIDService;
	public IdentityProvider $idp;
	public string $label;
	public string $idpSlug;
	public ?string $openIdSelectedScopeValue = null;
	public ?bool $openIdIsSecondLogin        = null;
	public array $selectableScopes           = array();

	public function __construct( $data = array() ) {
		if ( isset( $data['idp'] ) && ! is_a( $data['idp'], IdentityProvider::class ) ) {
			unset( $data['idp'] );
		}

		if ( empty( $data['type'] ) ) {
			$data['type'] = sprintf( 'owc-signicat-openid-%s', $data['idp']->getSlug() );
		}

		parent::__construct( $data );
	}

	public function get_form_editor_field_title() {
		return $this->idp->getName();
	}

	private function getLoginSlot(): string {
		return ( $this->openIdIsSecondLogin ?? false ) ? '2' : '';
	}

	public function get_field_input( $form, $value = '', $entry = null ) {
		if ( isset( $this->openIdSelectedScopeValue ) && null !== $this->openIdSelectedScopeValue ) {
			$this->idp->addIdpScope( $this->openIdSelectedScopeValue );
		}

		$logoElement = sprintf(
			"<img src='%s' width='90px' height='90px' class='gform-theme__disable-reset'>",
			$this->idp->getLogoUrl(),
		);

		$userInfo = $this->openIDService->getUserInfo( $this->idp, $this->getLoginSlot() );

		if ( ( $userInfo || $this->hasActiveSessionForIDP() ) && ! $this->is_form_editor() ) {
			$loggedInMessage = ( $this->openIdIsSecondLogin ?? false )
				? 'Medeaanvrager is ingelogd'
				: 'Je bent ingelogd';

			return sprintf(
				"<div class='ginput_container ginput_container_openid'>%s<p>%s</p></div>",
				$logoElement,
				$loggedInMessage
			);
		}

		$input = $logoElement;

		if ( $this->is_form_editor() ) {
			// Set the field property used for the scope select in the form editor.
			$this->selectableScopes = $this->prepareScopeSelectOptions();
		}

		if ( ! $this->is_entry_detail() && ! $this->is_form_editor() && ! $this->hasActiveSessionForIDP() ) {
			$resumeUrl = $this->getResumeUrl();
			$input     = sprintf(
				"<a href='%s'>%s<div class='ginput_container_openid__text'><div>%s</div><div>%s</div></div></a>",
				esc_url( $this->openIDService->getLoginUrl( $this->idp, $resumeUrl, $resumeUrl, $this->idp->getIdpScopes(), $this->getLoginSlot() ) ),
				$input,
				$this->field_title(),
				$this->field_sub_title()
			);

			$input = $this->addPossibleErrorsToInput( $input );
		}

		return sprintf( "<div class='ginput_container ginput_container_openid'>%s</div>", $input );
	}

	/**
	 * Prepare the scope options for the select field in the form editor.
	 *
	 * @return array<int, array{value: string, label: string}>
	 */
	private function prepareScopeSelectOptions(): array {
		$default = array(
			'value' => '',
			'label' => __( 'Select a Service Index', 'owc-signicat-openid' ),
		);

		$supportedScopes = array_map(
			function ( $scope ) {
				if ( strpos( $scope, $this->idp->getSlug() ) === false && ! $this->openIDService->isLegacyImplementation() ) {
					return null; // Skip scopes that do not match the IDP's slug.
				}

				return array(
					'value' => $scope,
					'label' => $scope,
				);
			},
			$this->openIDService->getScopesSupported() ?? array()
		);

		return array( $default, ...array_filter( $supportedScopes ) );
	}

	protected function addPossibleErrorsToInput( string $input ): string {
		$errors = $this->openIDService->flashErrors();

		if ( ! count( $errors ) ) {
			return $input;
		}

		$errorItems = $this->formatErrors( $errors );

		$html = sprintf(
			'
		<div class="alert alert-danger">
			<strong>Er zijn problemen met de inlogpoging:</strong>
			<ul>%s</ul>
		</div>',
			$errorItems
		);

		return $html . $input;
	}

	/**
	 * The errors array is double nested, implode to string.
	 */
	private function formatErrors( array $errors ): string {
		return implode(
			'',
			array_map(
				fn ( $errorGroup ) => implode(
					'',
					array_map(
						fn ( $message ) => sprintf( '<li>%s</li>', esc_html( $message ) ),
						$errorGroup
					)
				),
				$errors
			)
		);
	}

	/**
	 * Resume tokens created during this request, keyed by form ID, so multiple OpenID fields share one draft.
	 *
	 * @var array<int, string>
	 */
	private static array $resumeTokens = array();

	protected function getResumeUrl(): string {
		$currentPageURL = GFFormsModel::get_current_page_url( true );

		/**
		 * Only a submission of this form (next/previous page, failed validation) carries the entered values.
		 * On a plain page load the current URL already points to the right place: it contains the gf_token when
		 * returning from a login, or the gf_page_{formId} argument. Saving a draft there would store an empty
		 * submission and overwrite GFFormsModel::$uploaded_files via set_uploaded_files() inside process_form().
		 */
		if ( ! $this->isSubmissionOfThisForm() ) {
			return $currentPageURL;
		}

		$resumeToken = $this->saveDraftSubmission();

		if ( null === $resumeToken ) {
			return $currentPageURL;
		}

		return add_query_arg( 'gf_token', $resumeToken, remove_query_arg( 'gf_token', $currentPageURL ) );
	}

	/**
	 * @since 3.2.6
	 */
	private function isSubmissionOfThisForm(): bool {
		return absint( rgpost( 'gform_submit' ) ) === absint( $this->formId );
	}

	/**
	 * Saves the current submission as a draft and returns its resume token.
	 *
	 * The draft is saved server side for a submission Gravity Forms already accepted, so the spam checks for
	 * Save and Continue (e.g. Zero Spam, honeypot abort) are bypassed: their tokens are not always part of the
	 * request and a failing check would silently drop the user back to the first page after logging in.
	 * GFFormDisplay::$submission is restored afterwards, so the draft save does not leak into the state of the
	 * submission that is being rendered.
	 *
	 * @since 3.2.6
	 */
	private function saveDraftSubmission(): ?string {
		$formId = absint( $this->formId );

		if ( isset( self::$resumeTokens[ $formId ] ) ) {
			return self::$resumeTokens[ $formId ];
		}

		$setPageNumber = function ( $submissionJSON, $resumeToken, $form ) use ( $formId ) {
			$submissionData              = json_decode( $submissionJSON );
			$submissionData->page_number = GFFormDisplay::get_current_page( $formId );

			return json_encode( $submissionData );
		};
		$doNotAbort    = static fn (): bool => false;

		add_filter( 'gform_incomplete_submission_pre_save', $setPageNumber, 10, 3 );
		add_filter( 'gform_abort_submission_with_confirmation', $doNotAbort, PHP_INT_MAX );
		add_filter( 'gform_abort_submission_with_confirmation_' . $formId, $doNotAbort, PHP_INT_MAX );

		$this->preserveUploadedFilesInPost();
		$this->resetCachedSubmissionFiles( $formId );

		$submissionBackup  = GFFormDisplay::$submission[ $formId ] ?? null;
		$initiatedByBackup = GFFormDisplay::$submission_initiated_by;

		try {
			$resume = GFAPI::submit_form(
				$formId,
				array(
					'gf_submitting_' . $formId => true,
					'saved_for_later'          => true,
					'gform_save'               => true,
				)
			);
		} finally {
			remove_filter( 'gform_incomplete_submission_pre_save', $setPageNumber, 10 );
			remove_filter( 'gform_abort_submission_with_confirmation', $doNotAbort, PHP_INT_MAX );
			remove_filter( 'gform_abort_submission_with_confirmation_' . $formId, $doNotAbort, PHP_INT_MAX );

			if ( null === $submissionBackup ) {
				unset( GFFormDisplay::$submission[ $formId ] );
			} else {
				GFFormDisplay::$submission[ $formId ] = $submissionBackup;
			}

			GFFormDisplay::$submission_initiated_by = $initiatedByBackup;
		}

		if ( is_wp_error( $resume ) ) {
			return null;
		}

		$resumeToken = $resume['resume_token'] ?? null;

		if ( ! is_string( $resumeToken ) || 1 > strlen( $resumeToken ) ) {
			return null;
		}

		self::$resumeTokens[ $formId ] = $resumeToken;

		return $resumeToken;
	}

	/**
	 * File upload fields cache their submission files on the (shared) field object. A cache created earlier in the
	 * request can be outdated, and the draft save would then overwrite GFFormsModel::$uploaded_files with it.
	 * Clearing it makes the save read the current uploaded files.
	 *
	 * @since 3.2.6
	 */
	private function resetCachedSubmissionFiles( int $formId ): void {
		$form = GFAPI::get_form( $formId );

		foreach ( rgar( $form ?: array(), 'fields', array() ) as $field ) {
			if ( $field instanceof \GF_Field_FileUpload ) {
				$field->set_submission_files( null );
			}
		}
	}

	/**
	 * Preserve files uploaded on earlier pages so they survive inside the draft.
	 * set_uploaded_files() inside process_form() reads $_POST['gform_uploaded_files']; without this
	 * the read is empty and wipes the temp paths that forward navigation already stored in
	 * GFFormsModel::$uploaded_files, causing the draft to be saved with no file data.
	 *
	 * @since 3.2.1
	 */
	private function preserveUploadedFilesInPost(): void {
		$currentFiles = GFFormsModel::$uploaded_files[ $this->formId ] ?? array();

		if ( ! is_array( $currentFiles ) || array() === $currentFiles ) {
			return;
		}

		$_POST['gform_uploaded_files'] = json_encode( $currentFiles, JSON_UNESCAPED_UNICODE );
	}

	/**
	 * Validates that the user (or partner, when openIdIsSecondLogin is true) has an active IDP session.
	 * When multiple IDP fields are used in the same form, a field passes validation if either its own
	 * IDP session is active, or another OpenID field in the form has an active session for the same
	 * login slot (meaning the user authenticated via a different IDP).
	 */
	public function validate( $value, $form ) {
		if ( $this->hasActiveSessionForIDP() ) {
			$this->failed_validation = false;

			return;
		}

		if ( $this->otherOpenIDFieldHasActiveSession( $form ) ) {
			$this->failed_validation = false;

			return;
		}

		$this->failed_validation  = true;
		$this->validation_message = ( $this->openIdIsSecondLogin ?? false )
			? 'De medeaanvrager is niet ingelogd'
			: 'Je bent niet ingelogd';
	}

	private function otherOpenIDFieldHasActiveSession( array $form ): bool {
		foreach ( $form['fields'] as $field ) {
			if ( $field->id === $this->id || ! $field instanceof self ) {
				continue;
			}

			if ( ( $field->openIdIsSecondLogin ?? false ) !== ( $this->openIdIsSecondLogin ?? false ) ) {
				continue;
			}

			if ( $field->hasActiveSessionForIDP() ) {
				return true;
			}
		}

		return false;
	}

	private function hasActiveSessionForIDP(): bool {
		$slug = $this->resolveIDP() instanceof IdentityProvider ? $this->resolveIDP()->getSlug() : '';

		if ( $this->getLoginSlot() === '2' ) {
			return match ( $slug ) {
				'digid' => DigiDSession::isPartnerLoggedIn() && ! is_null( DigiDPartnerSession::getUserData() ),
				'eherkenning' => eHerkenningSession::isPartnerLoggedIn() && ! is_null( eHerkenningPartnerSession::getUserData() ),
				default => false,
			};
		}

		return match ( $slug ) {
			'digid' => DigiDSession::isLoggedIn() && ! is_null( DigiDSession::getUserData() ),
			'eherkenning' => eHerkenningSession::isLoggedIn() && ! is_null( eHerkenningSession::getUserData() ),
			default => false,
		};
	}

	/**
	 * Resolves the IDP from the field type (e.g. 'owc-signicat-openid-digid' → 'digid').
	 */
	private function resolveIDP(): ?IdentityProvider {
		if ( null === $this->idp ) {
			$slug        = str_replace( 'owc-signicat-openid-', '', (string) $this->type );
			$idp_service = ContainerManager::getContainer()->get( IdentityProviderServiceInterface::class );
			$this->idp   = $idp_service->get_identity_provider( $slug );
		}

		return $this->idp;
	}

	public function get_value_save_entry( $value, $form, $input_name, $lead_id, $lead ) {
		if ( ! $this->hasActiveSessionForIDP() ) {
			return '';
		}

		if ( $this->openIdIsSecondLogin ?? false ) {
			return sprintf( 'Ingelogd medeaanvrager (%s)', $this->idp->getName() );
		}

		return sprintf( 'Ingelogd (%s)', $this->idp->getName() );
	}

	public function get_value_entry_list( $value, $entry, $field_id, $columns, $form ) {
		return $value;
	}

	public function get_value_entry_detail( $value, $currency = '', $use_text = false, $format = 'html', $media = 'screen' ) {
		return $value;
	}

	public function is_value_submission_empty( $formId ) {
		return empty( $this->openIDService->getUserInfo( $this->idp, $this->getLoginSlot() ) );
	}

	public function get_value_submission( $field_values, $get_from_post_global_var = true ) {
		return $this->openIDService->getUserInfo( $this->idp, $this->getLoginSlot() );
	}

	public function get_form_editor_field_settings() {
		return array(
			'label_setting',
			'label_placement_setting',
			'description_setting',
			'columns_setting', // ?is dit nodig
			'conditional_logic_field_setting',
			'css_class_setting',
			'rules_setting',
			'open_id_select_scope_setting',
			'open_id_second_login_setting',
		);
	}

	public function get_form_editor_field_icon() {
		return $this->idp->getLogoUrl();
	}

	/**
	 * @since 3.1.4
	 */
	protected function field_title(): string {
		return apply_filters( 'owc_signicat_openid_field_display_title', __( 'Login to', 'owc-signicat-openid' ) );
	}

	/**
	 * @since 3.1.4
	 */
	protected function field_sub_title(): string {
		return apply_filters( 'owc_signicat_openid_field_display_subtitle', get_bloginfo( 'name' ) );
	}
}
