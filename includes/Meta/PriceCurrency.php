<?php
/**
 * Price Currency
 *
 * @package TheAnotherSEO
 * @since 1.11.0
 */

namespace TheAnother\Plugin\SEO\Meta;

/**
 * Class PriceCurrency
 *
 * The currency one product's price is in. WooCommerce knows only the store
 * currency; a catalogue listing things priced elsewhere states each one
 * through the filter.
 */
class PriceCurrency {

	/**
	 * ISO 4217 code for a product's price.
	 *
	 * @param int $product_id Product ID.
	 * @return string Currency code.
	 */
	public static function for_product( int $product_id ): string {
		$store = (string) get_woocommerce_currency();

		/**
		 * Filters the currency of one product's price.
		 *
		 * Anything that is not a three letter code keeps the store currency.
		 *
		 * @since 1.11.0
		 *
		 * @param string $store      Store currency.
		 * @param int    $product_id Product ID.
		 */
		$currency = apply_filters( 'taseo_price_currency', $store, $product_id );
		$currency = is_string( $currency ) ? strtoupper( trim( $currency ) ) : '';

		return 1 === preg_match( '/^[A-Z]{3}$/', $currency ) ? $currency : $store;
	}
}
