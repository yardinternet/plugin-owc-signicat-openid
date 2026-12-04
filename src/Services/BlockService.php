<?php

declare(strict_types=1);

namespace OWCSignicatOpenID\Services;

use OWCSignicatOpenID\IdentityProvider;
use OWCSignicatOpenID\Interfaces\Services\BlockServiceInterface;
use OWCSignicatOpenID\Interfaces\Services\IdentityProviderServiceInterface;
use OWCSignicatOpenID\Interfaces\Services\OpenIDServiceInterface;
use OWCSignicatOpenID\Interfaces\Services\ViewServiceInterface;
use WP_Block_Editor_Context;
use WP_Block;

class BlockService extends Service implements BlockServiceInterface
{
	private const BLOCK_CATEGORY = 'owc-signicat-openid';

	protected OpenIDServiceInterface $openIDClient;
	protected ViewServiceInterface $viewService;
	protected IdentityProviderServiceInterface $identityProviderService;

	public function __construct(
		OpenIDServiceInterface $openIDClient,
		ViewServiceInterface $viewService,
		IdentityProviderServiceInterface $idpService
	) {
		$this->openIDClient            = $openIDClient;
		$this->viewService             = $viewService;
		$this->identityProviderService = $idpService;
	}

	public function register()
	{
		add_action( 'init', $this->registerBlocks( ... ) );
		add_filter( 'block_categories_all', $this->registerBlockCategory( ... ), 10, 2 );
	}
	public function registerBlocks()
	{
		$variations       = array();
		$isFirstVariation = true;
		foreach ($this->identityProviderService->getEnabledIdentityProviders() as $identityProvider) {
			$variations[]     = array(
				'name'        => $identityProvider->getSlug(),
				'title'       => $identityProvider->getName(),
				'description' => sprintf( '%s login knop', $identityProvider->getName() ),
				'attributes'  => array( 'idp' => $identityProvider->getSlug() ),
				'isActive'    => array( 'idp' ),
				'isDefault'   => $isFirstVariation,
			);
			$isFirstVariation = false;
		}

		register_block_type_from_metadata(
			OWC_SIGNICAT_OPENID_DIR_PATH . '/dist/openid',
			array(
				'render_callback' => array( $this, 'renderBlock' ),
				'category'        => self::BLOCK_CATEGORY,
				'variations'      => $variations,
			)
		);
	}

	public function registerBlockCategory(array $blockCategories, WP_Block_Editor_Context $blockEditorContext ): array
	{
		$blockCategories[] = array(
			'slug'  => self::BLOCK_CATEGORY,
			'title' => 'Signicat OpenID',
		);

		return $blockCategories;
	}

	public function renderBlock(array $attributes, string $blockContent, WP_Block $block ): string
	{
		$identityProvider = $this->identityProviderService->getIdentityProvider( $attributes['idp'] );

		if ( ! $identityProvider instanceof IdentityProvider) {
			return '';
		}

		$image       = $identityProvider->getLogoUrl();
		$redirectUrl = $attributes['redirectUrl'] ?? wp_unslash( $_SERVER['REQUEST_URI'] );
		$buttonText  = $attributes['buttonText'] ?? '';
		$url         = $this->openIDClient->getLoginUrl( $identityProvider, $redirectUrl );

		return $this->viewService->render(
			'block',
			array(
				'url'        => $url,
				'image'      => $image,
				'buttonText' => $buttonText,
				'errors'     => $this->openIDClient->flashErrorsByIdp( $attributes['idp'] ),
			)
		);
	}
}
