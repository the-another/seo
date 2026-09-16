<?php
/**
 * WooCommerce Order Attribution Consent
 *
 * @package TheAnotherSEO
 * @since 1.6.0
 */

namespace TheAnother\Plugin\SEO\Analytics;

use TheAnother\Plugin\SEO\HookManager;

/**
 * Class OrderAttributionConsent
 *
 * Puts WooCommerce's order attribution behind the same decision as everything
 * else this plugin gates.
 *
 * Order attribution records the referrer and campaign a visitor arrived on, in
 * `sbjs_*` cookies set by Sourcebuster, so a sale can be credited to a source.
 * That is advertising measurement, and WooCommerce sets those cookies on the
 * first page view — before a visitor has been asked anything. A banner that says
 * tracking runs only by agreement, on a page already carrying those cookies, is
 * saying something untrue.
 *
 * Nothing here suppresses or reaches inside WooCommerce. It answers the consent
 * API WooCommerce publishes for exactly this: `wc_order_attribution_allow_tracking`
 * sets the starting state, and `wc_order_attribution.setOrderTracking()` — which
 * WooCommerce documents as the call for "whenever tracking is disabled or consent
 * is revoked" — starts Sourcebuster on acceptance and deletes its cookies on
 * refusal.
 *
 * **Attribution is lost for orders placed before a visitor accepts.** That is
 * what gating it means, not a shortcoming of this integration, and it will show
 * in WooCommerce's attribution reporting.
 *
 * @since 1.6.0
 */
class OrderAttributionConsent {

	/**
	 * Whether attribution was actually found and held on this request.
	 *
	 * Set by the filter callback rather than by probing for WooCommerce classes.
	 * WooCommerce enqueues attribution on `wp_enqueue_scripts`, which runs at
	 * `wp_head` priority 1 — long before the consent config is assembled at 999
	 * and before the footer — so by the time either reads this flag, it is a
	 * certain answer rather than a guess about internals.
	 *
	 * @var bool
	 */
	private bool $held = false;

	/**
	 * Constructor.
	 *
	 * @param ConsentMode $consent Consent mode for this request.
	 */
	public function __construct( private readonly ConsentMode $consent ) {
	}

	/**
	 * Register hooks.
	 *
	 * @since 1.6.0
	 *
	 * @param HookManager $hook_manager Hook manager.
	 * @return void
	 */
	public function init( HookManager $hook_manager ): void {
		$hook_manager->register_filter( 'wc_order_attribution_allow_tracking', array( $this, 'hold_until_accepted' ) );
		$hook_manager->register_filter( 'taseo_consent_categories', array( $this, 'offer_marketing' ) );

		// After wp_print_footer_scripts at priority 20, so both the attribution
		// script and its localized parameters exist by the time this runs.
		$hook_manager->register_action( 'wp_footer', array( $this, 'print_bridge' ), 99 );
	}

	/**
	 * Start attribution switched off while the gate is on.
	 *
	 * The same answer for every visitor, so it cannot vary a cached page: nobody
	 * is attributed until they say so, and the decision itself is applied in the
	 * browser.
	 *
	 * @since 1.6.0
	 *
	 * @param mixed $allow WooCommerce's current answer.
	 * @return mixed False while gated, otherwise the answer it was given.
	 */
	public function hold_until_accepted( mixed $allow ): mixed {
		if ( ! $this->consent->is_active() ) {
			return $allow;
		}

		$this->held = true;

		return false;
	}

	/**
	 * Offer the marketing category when attribution is what it would gate.
	 *
	 * A store can run order attribution and no marketing tag of this plugin's
	 * own. Without this there would be nothing for the visitor to accept, and
	 * attribution could never be switched back on.
	 *
	 * @since 1.6.0
	 *
	 * @param array<int, string> $slugs Categories offered so far.
	 * @return array<int, string> Categories.
	 */
	public function offer_marketing( array $slugs ): array {
		$marketing = Consent::Marketing->slug();

		if ( ! $this->held || in_array( $marketing, $slugs, true ) ) {
			return $slugs;
		}

		$slugs[] = $marketing;

		return $slugs;
	}

	/**
	 * Hand the visitor's decision to WooCommerce, and keep handing it over.
	 *
	 * Reads through this plugin's published browser API rather than the stored
	 * record directly, so a theme driving consent through its own UI reaches
	 * WooCommerce the same way the default banner does.
	 *
	 * @since 1.6.0
	 *
	 * @return void
	 */
	public function print_bridge(): void {
		if ( ! $this->held ) {
			return;
		}

		wp_print_inline_script_tag(
			"( function () {\n"
			. "\tvar api = window.taseoConsent;\n"
			. "\tif ( ! api ) { return; }\n"
			. "\tfunction apply( cats ) {\n"
			. "\t\tvar wc = window.wc_order_attribution;\n"
			. "\t\tif ( wc && 'function' === typeof wc.setOrderTracking ) {\n"
			. "\t\t\twc.setOrderTracking( !! ( cats && cats.marketing ) );\n"
			. "\t\t}\n"
			. "\t}\n"
			. "\tapply( api.get() );\n"
			. "\tapi.on( 'change', apply );\n"
			. '}() );',
			array( 'id' => 'taseo-consent-order-attribution' )
		);
	}
}
