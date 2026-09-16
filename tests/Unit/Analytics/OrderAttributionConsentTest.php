<?php
declare(strict_types=1);

namespace TheAnother\Plugin\SEO\Tests\Analytics;

use Brain\Monkey;
use Brain\Monkey\Functions;
use Mockery;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use TheAnother\Plugin\SEO\Analytics\ConsentMode;
use TheAnother\Plugin\SEO\Analytics\OrderAttributionConsent;

#[CoversClass( OrderAttributionConsent::class )]
class OrderAttributionConsentTest extends TestCase {

	protected function setUp(): void {
		parent::setUp();
		Monkey\setUp();

		Functions\when( 'wp_print_inline_script_tag' )->alias(
			static function ( string $js, array $attributes = array() ): void {
				echo '<script id="' . ( $attributes['id'] ?? '' ) . '">' . $js . '</script>';
			}
		);
	}

	protected function tearDown(): void {
		Mockery::close();
		Monkey\tearDown();
		parent::tearDown();
	}

	private function integration( bool $active ): OrderAttributionConsent {
		$consent = Mockery::mock( ConsentMode::class );
		$consent->shouldReceive( 'is_active' )->andReturn( $active );

		return new OrderAttributionConsent( $consent );
	}

	public function test_it_holds_attribution_until_a_visitor_accepts(): void {
		$this->assertFalse( $this->integration( true )->hold_until_accepted( true ) );
	}

	public function test_it_leaves_attribution_alone_when_the_gate_is_off(): void {
		$this->assertTrue( $this->integration( false )->hold_until_accepted( true ) );
	}

	/**
	 * A site can run order attribution and no marketing tag of its own. Without
	 * offering the category there would be nothing for the visitor to accept,
	 * and attribution could never be switched back on.
	 */
	public function test_it_offers_marketing_once_it_has_held_attribution(): void {
		$integration = $this->integration( true );
		$integration->hold_until_accepted( true );

		$this->assertSame( array( 'analytics', 'marketing' ), $integration->offer_marketing( array( 'analytics' ) ) );
	}

	public function test_it_offers_nothing_when_there_is_no_attribution_to_hold(): void {
		$this->assertSame( array( 'analytics' ), $this->integration( true )->offer_marketing( array( 'analytics' ) ) );
	}

	public function test_it_does_not_offer_marketing_twice(): void {
		$integration = $this->integration( true );
		$integration->hold_until_accepted( true );

		$this->assertSame( array( 'marketing' ), $integration->offer_marketing( array( 'marketing' ) ) );
	}

	public function test_it_bridges_the_decision_to_woocommerce(): void {
		$integration = $this->integration( true );
		$integration->hold_until_accepted( true );

		ob_start();
		$integration->print_bridge();
		$out = (string) ob_get_clean();

		$this->assertStringContainsString( 'setOrderTracking', $out );
		$this->assertStringContainsString( 'taseoConsent', $out );
	}

	public function test_it_prints_no_bridge_when_it_held_nothing(): void {
		ob_start();
		$this->integration( true )->print_bridge();

		$this->assertSame( '', (string) ob_get_clean() );
	}
}
