<?php
/**
 * Social Output
 *
 * @package TheAnotherSEO
 * @since 1.0.0
 */

namespace TheAnother\Plugin\SEO\Social;

use TheAnother\Plugin\SEO\HookManager;
use TheAnother\Plugin\SEO\Meta\CurrentContext;
use TheAnother\Plugin\SEO\Meta\ImageResolver;
use TheAnother\Plugin\SEO\Meta\MetaOutput;
use TheAnother\Plugin\SEO\Meta\PriceCurrency;
use TheAnother\Plugin\SEO\Settings\Settings;

/**
 * Class SocialOutput
 *
 * Open Graph + Twitter Card tags. OG covers Facebook, LinkedIn, Pinterest,
 * and Instagram link-preview surfaces (there is no instagram:* protocol);
 * the two toggles are independent. WooCommerce products upgrade og:type
 * to product with price/currency/availability.
 */
class SocialOutput {

	/**
	 * Constructor.
	 *
	 * @param CurrentContext $context     Request context.
	 * @param MetaOutput     $meta_output Resolved title/description source.
	 * @param Settings       $settings    Settings.
	 */
	public function __construct(
		private readonly CurrentContext $context,
		private readonly MetaOutput $meta_output,
		private readonly Settings $settings
	) {
	}

	/**
	 * Register hooks.
	 *
	 * @param HookManager $hook_manager Hook manager.
	 * @return void
	 */
	public function init( HookManager $hook_manager ): void {
		$hook_manager->register_action( 'wp_head', array( $this, 'print_tags' ), 2 );
	}

	/**
	 * Print all enabled social tags.
	 *
	 * @return void
	 */
	public function print_tags(): void {
		$ctx = $this->context->resolve();

		if ( null === $ctx ) {
			return;
		}

		$title       = $this->meta_output->resolve_title( $ctx );
		$description = $this->meta_output->resolve_description( $ctx );
		$image_url   = $this->resolve_image_url( $ctx );

		if ( $this->settings->is_open_graph_enabled() ) {
			$this->print_open_graph( $ctx, $title, $description, $image_url );
		}

		if ( $this->settings->is_twitter_enabled() ) {
			$this->print_twitter( $ctx, $title, $description, $image_url );
		}
	}

	/**
	 * Open Graph tags.
	 *
	 * @param array<string, mixed> $ctx         Context.
	 * @param string               $title       Resolved title.
	 * @param string               $description Resolved description.
	 * @param string               $image_url   Image URL or ''.
	 * @return void
	 */
	private function print_open_graph( array $ctx, string $title, string $description, string $image_url ): void {
		$og_title       = ! empty( $ctx['row']['og_title'] ) ? (string) $ctx['row']['og_title'] : $title;
		$og_description = ! empty( $ctx['row']['og_description'] ) ? (string) $ctx['row']['og_description'] : $description;

		$product = $this->get_product( $ctx );

		echo '<meta property="og:type" content="' . esc_attr( $product ? 'product' : 'website' ) . '" />' . "\n";
		echo '<meta property="og:title" content="' . esc_attr( $og_title ) . '" />' . "\n";

		if ( '' !== $og_description ) {
			echo '<meta property="og:description" content="' . esc_attr( $og_description ) . '" />' . "\n";
		}

		// The canonical, not the raw permalink: shares of any domain's copy
		// then count toward the one page search engines index.
		$og_url = $this->meta_output->resolve_canonical( $ctx );

		if ( '' !== $og_url ) {
			echo '<meta property="og:url" content="' . esc_url( $og_url ) . '" />' . "\n";
		}

		echo '<meta property="og:site_name" content="' . esc_attr( (string) get_bloginfo( 'name' ) ) . '" />' . "\n";

		if ( '' !== $image_url ) {
			echo '<meta property="og:image" content="' . esc_url( $image_url ) . '" />' . "\n";
		}

		$app_id = $this->settings->get_facebook_app_id();

		if ( '' !== $app_id ) {
			echo '<meta property="fb:app_id" content="' . esc_attr( $app_id ) . '" />' . "\n";
		}

		if ( $product ) {
			$this->print_product_tags( $product, (int) $ctx['object_id'] );
		}
	}

	/**
	 * Price and availability tags of a product page.
	 *
	 * An empty value prints no tag: a blank amount says nothing, and a
	 * currency says nothing without one.
	 *
	 * @param object $product    WC product.
	 * @param int    $product_id Product ID.
	 * @return void
	 */
	private function print_product_tags( object $product, int $product_id ): void {
		$values = array(
			'price'        => (string) $product->get_price(),
			'availability' => $product->is_in_stock() ? 'instock' : 'oos',
		);

		/**
		 * Filters the price and availability a product page states in Open Graph.
		 *
		 * WooCommerce knows a price and a stock status. A listing sold another
		 * way, by auction for example, states its own here, or returns '' to
		 * print no tag. A non-array answer keeps WooCommerce's values.
		 *
		 * @since 1.12.0
		 *
		 * @param array{price: string, availability: string} $values     Values.
		 * @param int                                        $product_id Product ID.
		 */
		$filtered     = apply_filters( 'taseo_social_product', $values, $product_id );
		$values       = is_array( $filtered ) ? array_filter( $filtered, 'is_scalar' ) : $values;
		$price        = trim( (string) ( $values['price'] ?? '' ) );
		$availability = trim( (string) ( $values['availability'] ?? '' ) );

		if ( '' !== $price ) {
			echo '<meta property="product:price:amount" content="' . esc_attr( $price ) . '" />' . "\n";
			echo '<meta property="product:price:currency" content="' . esc_attr( PriceCurrency::for_product( $product_id ) ) . '" />' . "\n";
		}

		if ( '' !== $availability ) {
			echo '<meta property="og:availability" content="' . esc_attr( $availability ) . '" />' . "\n";
		}
	}

	/**
	 * Twitter Card tags.
	 *
	 * @param array<string, mixed> $ctx         Context.
	 * @param string               $title       Resolved title.
	 * @param string               $description Resolved description.
	 * @param string               $image_url   Image URL or ''.
	 * @return void
	 */
	private function print_twitter( array $ctx, string $title, string $description, string $image_url ): void {
		$tw_title       = ! empty( $ctx['row']['twitter_title'] ) ? (string) $ctx['row']['twitter_title'] : $title;
		$tw_description = ! empty( $ctx['row']['twitter_description'] ) ? (string) $ctx['row']['twitter_description'] : $description;

		echo '<meta name="twitter:card" content="summary_large_image" />' . "\n";
		echo '<meta name="twitter:title" content="' . esc_attr( $tw_title ) . '" />' . "\n";

		if ( '' !== $tw_description ) {
			echo '<meta name="twitter:description" content="' . esc_attr( $tw_description ) . '" />' . "\n";
		}

		$tw_image = ImageResolver::first(
			array(
				(string) ( $ctx['row']['twitter_image_url'] ?? '' ),
				ImageResolver::attachment_url( (int) ( $ctx['row']['twitter_image_id'] ?? 0 ) ),
				$image_url,
			)
		);

		$tw_image = (string) apply_filters( 'taseo_twitter_image_url', $tw_image, $ctx );

		if ( '' !== $tw_image ) {
			echo '<meta name="twitter:image" content="' . esc_url( $tw_image ) . '" />' . "\n";
		}

		$site = $this->settings->get_twitter_site();

		if ( '' !== $site ) {
			echo '<meta name="twitter:site" content="' . esc_attr( $site ) . '" />' . "\n";
		}
	}

	/**
	 * Image: row URL → row attachment → site URL → site attachment → ''.
	 *
	 * Within a level the explicit URL wins; a more specific level beats a
	 * less specific one. The filter runs last, so add_filter is the final
	 * word and can point this anywhere — returning '' suppresses the tag.
	 *
	 * @param array<string, mixed> $ctx Context.
	 * @return string URL or ''.
	 */
	private function resolve_image_url( array $ctx ): string {
		$url = ImageResolver::first(
			array(
				(string) ( $ctx['row']['og_image_url'] ?? '' ),
				ImageResolver::attachment_url( (int) ( $ctx['row']['og_image_id'] ?? 0 ) ),
				$this->settings->get_default_social_image_url(),
				ImageResolver::attachment_url( $this->settings->get_default_social_image_id() ),
			)
		);

		return (string) apply_filters( 'taseo_og_image_url', $url, $ctx );
	}

	/**
	 * WC product for the context, when applicable.
	 *
	 * @param array<string, mixed> $ctx Context.
	 * @return object|null Product or null.
	 */
	private function get_product( array $ctx ): ?object {
		// Keyed off the post type, not the subtype: a marketplace can split
		// `product` into auction/item subtypes, and those are still products
		// as far as WooCommerce is concerned.
		if ( 'product' !== ( $ctx['post_type'] ?? '' ) || ! function_exists( 'wc_get_product' ) ) {
			return null;
		}

		$product = wc_get_product( (int) $ctx['object_id'] );

		return $product ? $product : null;
	}
}
