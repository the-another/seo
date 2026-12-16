<?php
declare(strict_types=1);

namespace TheAnother\Plugin\SEO\Tests\Analytics\Transport;

use Brain\Monkey;
use Brain\Monkey\Filters;
use Brain\Monkey\Functions;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use TheAnother\Plugin\SEO\Analytics\Transport\GtagTransport;

#[CoversClass( GtagTransport::class )]
class GtagTransportTest extends TestCase {

	private GtagTransport $transport;

	/**
	 * Enqueued scripts: handle => src.
	 *
	 * @var array<string, string>
	 */
	private array $enqueued = array();

	/**
	 * Inline scripts: handle => concatenated JS.
	 *
	 * @var array<string, string>
	 */
	private array $inline = array();

	protected function setUp(): void {
		parent::setUp();
		Monkey\setUp();

		$this->enqueued  = array();
		$this->inline    = array();
		$this->transport = new GtagTransport();

		Functions\when( 'wp_json_encode' )->alias( static fn( $data ) => json_encode( $data ) );
		Functions\when( 'wp_enqueue_script' )->alias(
			function ( string $handle, string $src = '' ): void {
				$this->enqueued[ $handle ] = $src;
			}
		);
		Functions\when( 'wp_add_inline_script' )->alias(
			function ( string $handle, string $js ): void {
				$this->inline[ $handle ] = ( $this->inline[ $handle ] ?? '' ) . $js;
			}
		);
	}

	protected function tearDown(): void {
		Monkey\tearDown();
		parent::tearDown();
	}

	public function test_enqueues_gtag_with_the_measurement_id(): void {
		$this->transport->emit_primary( array( 'ga4' => array( 'G-ABCD1234' ) ) );

		$this->assertArrayHasKey( 'taseo-gtag', $this->enqueued );
		$this->assertSame(
			'https://www.googletagmanager.com/gtag/js?id=G-ABCD1234',
			$this->enqueued['taseo-gtag']
		);
		$this->assertStringContainsString( "gtag('config', 'G-ABCD1234')", $this->inline['taseo-gtag'] );
		$this->assertStringContainsString( 'window.dataLayer', $this->inline['taseo-gtag'] );
	}

	public function test_enqueues_nothing_without_an_id(): void {
		$this->transport->emit_primary( array() );

		$this->assertSame( array(), $this->enqueued );
	}

	public function test_the_loader_uses_the_first_id_and_the_rest_are_config_calls(): void {
		$this->transport->emit_primary( array( 'ga4' => array( 'G-PRIMARY1', 'G-SECOND22' ) ) );

		$this->assertSame(
			'https://www.googletagmanager.com/gtag/js?id=G-PRIMARY1',
			$this->enqueued['taseo-gtag'],
			'The loader uses the first ID; the rest are config calls.'
		);
		$this->assertStringContainsString( "gtag('config', 'G-PRIMARY1')", $this->inline['taseo-gtag'] );
		$this->assertStringContainsString( "gtag('config', 'G-SECOND22')", $this->inline['taseo-gtag'] );
	}

	/**
	 * Google Ads is gtag.js too: one loader, one dataLayer, one config line per
	 * ID. Two loaders would be two copies of the same library — the reason the
	 * two vendors share a transport rather than rendering independently.
	 */
	public function test_google_ads_shares_one_loader_and_bootstrap_with_ga4(): void {
		$this->transport->emit_primary(
			array(
				'ga4'        => array( 'G-ABCD1234' ),
				'google_ads' => array( 'AW-123456789' ),
			)
		);

		$js = $this->inline['taseo-gtag'];

		$this->assertSame( 1, substr_count( $js, 'window.dataLayer = window.dataLayer || [];' ) );
		$this->assertSame( 1, substr_count( $js, "gtag('js', new Date())" ) );
		$this->assertSame( 2, substr_count( $js, "gtag('config'" ) );
		$this->assertStringContainsString( "gtag('config', 'G-ABCD1234')", $js );
		$this->assertStringContainsString( "gtag('config', 'AW-123456789')", $js );
		$this->assertSame(
			'https://www.googletagmanager.com/gtag/js?id=G-ABCD1234',
			$this->enqueued['taseo-gtag'],
			'Registry order puts GA4 first, so the loader keeps the measurement ID it uses today.'
		);
	}

	public function test_google_ads_alone_drives_the_loader(): void {
		$this->transport->emit_primary( array( 'google_ads' => array( 'AW-123456789' ) ) );

		$this->assertSame(
			'https://www.googletagmanager.com/gtag/js?id=AW-123456789',
			$this->enqueued['taseo-gtag']
		);
	}

	public function test_gtag_config_filter_adds_per_property_parameters(): void {
		Filters\expectApplied( 'taseo_analytics_gtag_config' )->once()->andReturn(
			array( 'G-ABCD1234' => array( 'send_page_view' => false ) )
		);

		$this->transport->emit_primary( array( 'ga4' => array( 'G-ABCD1234' ) ) );

		$this->assertStringContainsString(
			'gtag(\'config\', \'G-ABCD1234\', {"send_page_view":false})',
			$this->inline['taseo-gtag']
		);
	}

	public function test_gtag_config_filter_returning_an_unencodable_value_falls_back_to_no_parameters(): void {
		Filters\expectApplied( 'taseo_analytics_gtag_config' )->once()->andReturn(
			array( 'G-ABCD1234' => array( 'bad' => NAN ) )
		);

		$this->transport->emit_primary( array( 'ga4' => array( 'G-ABCD1234' ) ) );

		$js = $this->inline['taseo-gtag'];

		$this->assertStringContainsString( "gtag('config', 'G-ABCD1234');\n", $js );
		$this->assertStringNotContainsString( ', )', $js );
		$this->assertDoesNotMatchRegularExpression( '/,\s*\)/', $js, 'No dangling comma before a closing paren.' );
	}

	public function test_a_non_array_config_filter_return_is_ignored(): void {
		Filters\expectApplied( 'taseo_analytics_gtag_config' )->once()->andReturn( 'not-an-array' );

		$this->transport->emit_primary( array( 'ga4' => array( 'G-ABCD1234' ) ) );

		$this->assertStringContainsString( "gtag('config', 'G-ABCD1234');\n", $this->inline['taseo-gtag'] );
	}

	public function test_emit_noscript_prints_nothing(): void {
		ob_start();
		$this->transport->emit_noscript( array( 'ga4' => array( 'G-ABCD1234' ) ) );

		$this->assertSame( '', (string) ob_get_clean() );
	}

	private function transport_with_linker( array $stored ): GtagTransport {
		$settings = \Mockery::mock( \TheAnother\Plugin\SEO\Settings\Settings::class );
		$settings->shouldReceive( 'get_ga4_linker_domains' )->andReturn( $stored );

		return new GtagTransport( $settings );
	}

	public function test_empty_linker_list_leaves_output_unchanged(): void {
		$this->transport_with_linker( array() )->emit_primary( array( 'ga4' => array( 'G-ABCD1234' ) ) );

		$this->assertSame(
			"window.dataLayer = window.dataLayer || [];\nfunction gtag(){dataLayer.push(arguments);}\ngtag('js', new Date());\ngtag('config', 'G-ABCD1234');\n",
			$this->inline['taseo-gtag']
		);
	}

	public function test_linker_domains_are_added_to_ga4_config_only(): void {
		$this->transport_with_linker( array( 'www.a.com', 'dash.b.org' ) )->emit_primary(
			array(
				'ga4'        => array( 'G-ABCD1234' ),
				'google_ads' => array( 'AW-123456789' ),
			)
		);

		$js = $this->inline['taseo-gtag'];

		$this->assertStringContainsString( "gtag('config', 'G-ABCD1234', {\"linker\":{\"domains\":[\"www.a.com\",\"dash.b.org\"]}});", $js );
		$this->assertStringContainsString( "gtag('config', 'AW-123456789');", $js );
	}

	public function test_filter_supplies_and_sanitizes_linker_domains_and_merges_existing_params(): void {
		Filters\expectApplied( 'taseo_ga4_linker_domains' )->once()->with( array() )->andReturn( array( 'www.c.com', '"></script>' ) );
		Filters\expectApplied( 'taseo_analytics_gtag_config' )->once()->andReturn(
			array( 'G-ABCD1234' => array( 'send_page_view' => false, 'linker' => array( 'domains' => array( 'old.com' ), 'accept_incoming' => true ) ) )
		);

		( new GtagTransport() )->emit_primary( array( 'ga4' => array( 'G-ABCD1234' ) ) );

		$this->assertStringContainsString(
			'{"send_page_view":false,"linker":{"domains":["old.com","www.c.com"],"accept_incoming":true}}',
			$this->inline['taseo-gtag']
		);
		$this->assertStringNotContainsString( 'script', str_replace( 'send_page_view', '', $this->inline['taseo-gtag'] ) );
	}
}
