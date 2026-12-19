<?php
declare(strict_types=1);

namespace TheAnother\Plugin\SEO\Tests\Sitemap;

use Brain\Monkey;
use Brain\Monkey\Functions;
use Mockery;
use Mockery\Adapter\Phpunit\MockeryPHPUnitIntegration;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use TheAnother\Plugin\SEO\Settings\Settings;
use TheAnother\Plugin\SEO\Sitemap\SitemapFileRepository;
use TheAnother\Plugin\SEO\Sitemap\SitemapFileWriter;
use TheAnother\Plugin\SEO\Sitemap\SitemapServer;
use TheAnother\Plugin\SEO\Sitemap\SitemapStorage;

#[CoversClass( SitemapServer::class )]
class SitemapServerTest extends TestCase {
	use MockeryPHPUnitIntegration;

	private $files;
	private $storage;
	private $settings;
	private SitemapServer $server;

	protected function setUp(): void {
		parent::setUp();
		Monkey\setUp();

		$this->files    = Mockery::mock( SitemapFileRepository::class );
		$this->storage  = Mockery::mock( SitemapStorage::class );
		$this->settings = Mockery::mock( Settings::class );

		// No renamed families by default: URL name = subtype key.
		$this->storage->shouldReceive( 'is_retired_name' )->andReturn( false )->byDefault();
		$this->storage->shouldReceive( 'get_subtype_for_slug' )->andReturnUsing( static fn( string $slug ): string => $slug )->byDefault();

		Functions\when( 'home_url' )->alias( fn( string $path = '' ): string => 'https://example.com' . $path );
		Functions\when( 'esc_url' )->returnArg();
		Functions\when( 'wp_unslash' )->returnArg();
		Functions\when( 'sanitize_text_field' )->returnArg();
		// Anonymous visitors by default; the admin-preview tests log in.
		Functions\when( 'is_user_logged_in' )->justReturn( false );
		Functions\when( 'current_user_can' )->justReturn( false );

		// The real predicate. The root index and orphan cleanup must agree on
		// what "live" means — they used to state it separately and could drift
		// — so this exercises the shared implementation rather than a mock
		// that would happily agree with a broken one.
		$real_files = new SitemapFileRepository();
		$this->files->shouldReceive( 'is_listable' )->andReturnUsing(
			static fn( ?array $chunk ): bool => $real_files->is_listable( $chunk )
		)->byDefault();

		$this->settings->shouldReceive( 'get_sitemap_cache_ttl' )->andReturn( 86400 )->byDefault();
		$this->settings->shouldReceive( 'get_sitemap_cache_ttl_for' )->andReturn( 86400 )->byDefault();
		$this->settings->shouldReceive( 'is_sitemap_family_enabled' )->andReturn( true )->byDefault();

		$this->server = new SitemapServer( $this->files, $this->storage, $this->settings );
	}

	protected function tearDown(): void {
		unset( $_SERVER['HTTP_IF_MODIFIED_SINCE'], $_SERVER['HTTP_IF_NONE_MATCH'], $_GET['taseo_source'], $_SERVER['HTTP_HOST'] );
		Monkey\tearDown();
		parent::tearDown();
	}

	/**
	 * Home rule for the per-host tests: `farm` subtypes live on farm.test,
	 * everything else on example.com.
	 */
	private function route_subtypes_by_host(): void {
		Monkey\Filters\expectApplied( 'taseo_sitemap_include_subtype' )
			->andReturnUsing(
				static fn( bool $include, string $subtype, string $host ): bool => str_ends_with( $subtype, '__farm' )
					? 'farm.test' === $host
					: 'example.com' === $host
			);
	}

	/**
	 * @return array<int, array<string, string|null>>
	 */
	private function farm_and_main_chunks(): array {
		return array(
			array( 'object_subtype' => 'product', 'chunk_number' => '1', 'link_count' => '10', 'last_modified' => null, 'generated_at' => '2026-12-17 09:00:00' ),
			array( 'object_subtype' => 'product__farm', 'chunk_number' => '1', 'link_count' => '10', 'last_modified' => null, 'generated_at' => '2026-12-17 09:00:00' ),
		);
	}

	public function test_each_host_lists_only_the_subtypes_it_is_home_to(): void {
		$this->storage->shouldReceive( 'get_file_name' )->andReturnUsing(
			fn( array $chunk ): string => $chunk['object_subtype'] . '-sitemap-' . $chunk['chunk_number'] . '.xml'
		);
		$this->files->shouldReceive( 'get_all_chunks' )->andReturn( $this->farm_and_main_chunks() );
		$this->route_subtypes_by_host();

		$_SERVER['HTTP_HOST'] = 'www.farm.test:443';
		$farm                 = $this->server->render_root_index();

		$_SERVER['HTTP_HOST'] = 'example.com';
		$main                 = $this->server->render_root_index();

		$this->assertStringContainsString( 'product__farm-sitemap-1.xml', $farm );
		$this->assertStringNotContainsString( 'product-sitemap-1.xml', $farm );
		$this->assertStringContainsString( 'product-sitemap-1.xml', $main );
		$this->assertStringNotContainsString( 'product__farm-sitemap-1.xml', $main );
	}

	public function test_no_host_lists_every_subtype_without_asking(): void {
		$this->storage->shouldReceive( 'get_file_name' )->andReturnUsing(
			fn( array $chunk ): string => $chunk['object_subtype'] . '-sitemap-' . $chunk['chunk_number'] . '.xml'
		);
		$this->files->shouldReceive( 'get_all_chunks' )->andReturn( $this->farm_and_main_chunks() );
		Monkey\Filters\expectApplied( 'taseo_sitemap_include_subtype' )->never();

		$xml = $this->server->render_root_index();

		$this->assertStringContainsString( 'product-sitemap-1.xml', $xml );
		$this->assertStringContainsString( 'product__farm-sitemap-1.xml', $xml );
	}

	public function test_another_homes_chunk_is_404_before_any_storage_read(): void {
		$this->settings->shouldReceive( 'is_sitemap_enabled' )->andReturn( true );
		Functions\when( 'get_query_var' )->alias(
			fn( string $var ): string => match ( $var ) {
				'taseo_sitemap'         => 'chunk',
				'taseo_sitemap_subtype' => 'product__farm',
				'taseo_sitemap_chunk'   => '1',
				default                 => '',
			}
		);
		Functions\when( 'sanitize_key' )->alias( fn( string $v ): string => strtolower( $v ) );
		Functions\expect( 'status_header' )->once()->with( 404 );
		$this->files->shouldNotReceive( 'get_by_subtype_and_number' );
		$this->storage->shouldNotReceive( 'read' );
		$this->storage->shouldNotReceive( 'stream' );
		$this->route_subtypes_by_host();
		$_SERVER['HTTP_HOST'] = 'example.com';

		ob_start();
		$this->server->maybe_serve( false );
		$output = ob_get_clean();

		$this->assertSame( '', $output );
	}

	public function test_root_index_lists_only_populated_chunks_at_root_level_urls(): void {
		$this->storage->shouldReceive( 'get_file_name' )->andReturnUsing(
			fn( array $chunk ): string => $chunk['object_subtype'] . '-sitemap-' . $chunk['chunk_number'] . '.xml'
		);

		$this->files->shouldReceive( 'get_all_chunks' )->once()->andReturn(
			array(
				array( 'object_subtype' => 'page', 'chunk_number' => '1', 'link_count' => '87', 'last_modified' => null, 'generated_at' => '2026-07-03 09:00:00' ),
				array( 'object_subtype' => 'product', 'chunk_number' => '1', 'link_count' => '1000', 'last_modified' => '2026-07-02 10:00:00', 'generated_at' => '2026-07-03 09:00:00' ),
				array( 'object_subtype' => 'product', 'chunk_number' => '2', 'link_count' => '0', 'last_modified' => null, 'generated_at' => null ),
				array( 'object_subtype' => 'product', 'chunk_number' => '3', 'link_count' => '500', 'last_modified' => null, 'generated_at' => null ),
			)
		);

		$xml = $this->server->render_root_index();

		$this->assertStringContainsString( '<sitemapindex xmlns="http://www.sitemaps.org/schemas/sitemap/0.9">', $xml );
		$this->assertStringContainsString( '<loc>https://example.com/page-sitemap-1.xml</loc>', $xml );
		$this->assertStringContainsString( '<loc>https://example.com/product-sitemap-1.xml</loc>', $xml );
		$this->assertStringContainsString( '<lastmod>2026-07-02T10:00:00+00:00</lastmod>', $xml );
		// Empty chunks, unwritten chunks (no generated_at yet), and uploads URLs never appear.
		$this->assertStringNotContainsString( 'product-sitemap-2.xml', $xml );
		$this->assertStringNotContainsString( 'product-sitemap-3.xml', $xml );
		$this->assertStringNotContainsString( 'wp-content/uploads', $xml );
	}

	public function test_maybe_serve_outputs_live_root_index(): void {
		$this->settings->shouldReceive( 'is_sitemap_enabled' )->andReturn( true );
		$this->files->shouldReceive( 'get_all_chunks' )->once()->andReturn( array() );

		Functions\when( 'get_query_var' )->alias(
			fn( string $var ): string => 'taseo_sitemap' === $var ? 'index' : ''
		);
		Functions\expect( 'status_header' )->once()->with( 200 );

		ob_start();
		$this->server->maybe_serve( false );
		$output = ob_get_clean();

		$this->assertStringContainsString( '<sitemapindex', $output );
	}

	public function test_root_index_output_passes_through_sitemap_xml_filter(): void {
		$this->settings->shouldReceive( 'is_sitemap_enabled' )->andReturn( true );
		$this->storage->shouldReceive( 'get_file_name' )->andReturn( 'page-sitemap-1.xml' );
		$this->files->shouldReceive( 'get_all_chunks' )->once()->andReturn(
			array(
				array( 'object_subtype' => 'page', 'chunk_number' => '1', 'link_count' => '10', 'last_modified' => null, 'generated_at' => '2026-07-03 09:00:00' ),
			)
		);

		Functions\when( 'get_query_var' )->alias(
			fn( string $var ): string => 'taseo_sitemap' === $var ? 'index' : ''
		);
		Functions\expect( 'status_header' )->once()->with( 200 );

		Monkey\Filters\expectApplied( 'taseo_sitemap_xml' )
			->once()
			->andReturnUsing( static fn( string $xml ): string => str_replace( 'example.com', 'brand.test', $xml ) );

		ob_start();
		$this->server->maybe_serve( false );
		$output = ob_get_clean();

		$this->assertStringContainsString( '<loc>https://brand.test/page-sitemap-1.xml</loc>', $output );
		$this->assertStringNotContainsString( 'example.com', $output );
	}

	public function test_root_index_ignores_non_string_filter_return(): void {
		$this->settings->shouldReceive( 'is_sitemap_enabled' )->andReturn( true );
		$this->files->shouldReceive( 'get_all_chunks' )->once()->andReturn( array() );

		Functions\when( 'get_query_var' )->alias(
			fn( string $var ): string => 'taseo_sitemap' === $var ? 'index' : ''
		);
		Functions\expect( 'status_header' )->once()->with( 200 );

		Monkey\Filters\expectApplied( 'taseo_sitemap_xml' )->once()->andReturn( null );

		ob_start();
		$this->server->maybe_serve( false );
		$output = ob_get_clean();

		$this->assertStringContainsString( '<sitemapindex', $output );
	}

	public function test_chunk_output_passes_through_sitemap_xml_filter_when_subscribed(): void {
		$this->settings->shouldReceive( 'is_sitemap_enabled' )->andReturn( true );

		Functions\when( 'get_query_var' )->alias(
			fn( string $var ): string => match ( $var ) {
				'taseo_sitemap'         => 'chunk',
				'taseo_sitemap_subtype' => 'product',
				'taseo_sitemap_chunk'   => '3',
				default                 => '',
			}
		);
		Functions\when( 'sanitize_key' )->alias( fn( string $v ): string => strtolower( $v ) );
		Functions\when( 'has_filter' )->justReturn( true );
		Functions\expect( 'status_header' )->once()->with( 200 );

		$expected_chunk = array( 'object_subtype' => 'product', 'chunk_number' => 3 );

		// The chunk's registry row is now read before any storage touch, so
		// an unconditional request can still be answered with a validator.
		$this->files->shouldReceive( 'get_by_subtype_and_number' )->once()->with( 'product', 3 )->andReturn(
			array( 'link_count' => '1000', 'generated_at' => '2026-07-03 09:00:00' )
		);

		$this->storage->shouldReceive( 'read' )
			->once()
			->with( $expected_chunk )
			->andReturn( '<urlset><loc>https://example.com/x.html</loc></urlset>' );
		$this->storage->shouldNotReceive( 'stream' );

		Monkey\Filters\expectApplied( 'taseo_sitemap_xml' )
			->once()
			->andReturnUsing( static fn( string $xml ): string => str_replace( 'example.com', 'brand.test', $xml ) );

		ob_start();
		$this->server->maybe_serve( false );
		$output = ob_get_clean();

		$this->assertSame( '<urlset><loc>https://brand.test/x.html</loc></urlset>', $output );
	}

	public function test_chunk_read_miss_with_subscriber_falls_back_to_registry_status(): void {
		$this->settings->shouldReceive( 'is_sitemap_enabled' )->andReturn( true );

		Functions\when( 'get_query_var' )->alias(
			fn( string $var ): string => match ( $var ) {
				'taseo_sitemap'         => 'chunk',
				'taseo_sitemap_subtype' => 'product',
				'taseo_sitemap_chunk'   => '3',
				default                 => '',
			}
		);
		Functions\when( 'sanitize_key' )->alias( fn( string $v ): string => strtolower( $v ) );
		Functions\when( 'has_filter' )->justReturn( true );
		Functions\expect( 'status_header' )->once()->with( 410 );

		$expected_chunk = array( 'object_subtype' => 'product', 'chunk_number' => 3 );

		$this->storage->shouldReceive( 'read' )->once()->with( $expected_chunk )->andReturn( null );
		$this->storage->shouldNotReceive( 'stream' );
		$this->files->shouldReceive( 'get_by_subtype_and_number' )->once()->with( 'product', 3 )
			->andReturn( array( 'id' => '3', 'link_count' => '0' ) );

		ob_start();
		$this->server->maybe_serve( false );
		$output = ob_get_clean();

		$this->assertSame( '', $output );
	}

	public function test_maybe_serve_ignores_normal_requests(): void {
		Functions\when( 'get_query_var' )->justReturn( '' );
		Functions\expect( 'status_header' )->never();

		$this->server->maybe_serve( false );
	}

	public function test_maybe_serve_404s_when_disabled(): void {
		$this->settings->shouldReceive( 'is_sitemap_enabled' )->andReturn( false );

		Functions\when( 'get_query_var' )->alias(
			fn( string $var ): string => 'taseo_sitemap' === $var ? 'index' : ''
		);
		Functions\expect( 'status_header' )->once()->with( 404 );

		$this->server->maybe_serve( false );
	}

	public function test_maybe_serve_streams_existing_chunk_file(): void {
		$this->settings->shouldReceive( 'is_sitemap_enabled' )->andReturn( true );

		Functions\when( 'get_query_var' )->alias(
			fn( string $var ): string => match ( $var ) {
				'taseo_sitemap'         => 'chunk',
				'taseo_sitemap_subtype' => 'product',
				'taseo_sitemap_chunk'   => '3',
				default                 => '',
			}
		);
		Functions\when( 'sanitize_key' )->alias( fn( string $v ): string => strtolower( $v ) );
		Functions\expect( 'status_header' )->once()->with( 200 );

		$expected_chunk = array( 'object_subtype' => 'product', 'chunk_number' => 3 );

		// The chunk's registry row is now read before any storage touch, so
		// an unconditional request can still be answered with a validator.
		$this->files->shouldReceive( 'get_by_subtype_and_number' )->once()->with( 'product', 3 )->andReturn(
			array( 'link_count' => '1000', 'generated_at' => '2026-07-03 09:00:00' )
		);

		$this->storage->shouldReceive( 'exists' )->once()->with( $expected_chunk )->andReturn( true );
		$this->storage->shouldReceive( 'stream' )
			->once()
			->with( $expected_chunk )
			->andReturnUsing(
				function () {
					echo '<urlset>static</urlset>';

					return true;
				}
			);

		ob_start();
		$this->server->maybe_serve( false );
		$output = ob_get_clean();

		$this->assertSame( '<urlset>static</urlset>', $output );
	}

	public function test_chunk_response_takes_its_cache_ttl_from_its_own_subtype(): void {
		// The header bytes are not observable from a CLI test run, so the
		// seam asserted here is the one that can actually be wrong: which
		// Settings value a chunk response consults. A chunk must use its own
		// subtype's TTL, not the global one — that is the whole point of the
		// per-type override.
		$this->settings->shouldReceive( 'is_sitemap_enabled' )->andReturn( true );
		$this->settings->shouldReceive( 'get_sitemap_cache_ttl_for' )->once()->with( 'product' )->andReturn( 900 );
		$this->settings->shouldNotReceive( 'get_sitemap_cache_ttl' );

		Functions\when( 'get_query_var' )->alias(
			fn( string $var ): string => match ( $var ) {
				'taseo_sitemap'         => 'chunk',
				'taseo_sitemap_subtype' => 'product',
				'taseo_sitemap_chunk'   => '3',
				default                 => '',
			}
		);
		Functions\when( 'sanitize_key' )->alias( fn( string $v ): string => strtolower( $v ) );
		Functions\expect( 'status_header' )->once()->with( 200 );

		$this->files->shouldReceive( 'get_by_subtype_and_number' )->once()->with( 'product', 3 )->andReturn(
			array( 'link_count' => '1000', 'generated_at' => '2026-07-03 09:00:00' )
		);

		$expected_chunk = array( 'object_subtype' => 'product', 'chunk_number' => 3 );
		$this->storage->shouldReceive( 'exists' )->once()->with( $expected_chunk )->andReturn( true );
		$this->storage->shouldReceive( 'stream' )->once()->with( $expected_chunk )->andReturn( true );

		ob_start();
		$this->server->maybe_serve( false );
		ob_get_clean();
	}

	public function test_a_304_still_consults_the_subtype_cache_ttl(): void {
		// RFC 9110 asks a 304 to carry the caching headers the 200 would
		// have; a cache that revalidates and gets no freshness back would
		// revalidate again on the very next request.
		$this->settings->shouldReceive( 'is_sitemap_enabled' )->andReturn( true );
		$this->settings->shouldReceive( 'get_sitemap_cache_ttl_for' )->once()->with( 'product' )->andReturn( 900 );

		Functions\when( 'get_query_var' )->alias(
			fn( string $var ): string => match ( $var ) {
				'taseo_sitemap'         => 'chunk',
				'taseo_sitemap_subtype' => 'product',
				'taseo_sitemap_chunk'   => '3',
				default                 => '',
			}
		);
		Functions\when( 'sanitize_key' )->alias( fn( string $v ): string => strtolower( $v ) );
		Functions\expect( 'status_header' )->once()->with( 304 );

		$this->files->shouldReceive( 'get_by_subtype_and_number' )->once()->with( 'product', 3 )->andReturn(
			array( 'link_count' => '1000', 'generated_at' => '2026-07-03 09:00:00' )
		);

		$_SERVER['HTTP_IF_MODIFIED_SINCE'] = 'Fri, 03 Jul 2026 09:00:00 GMT';

		ob_start();
		$this->server->maybe_serve( false );
		ob_get_clean();
	}

	public function test_root_index_takes_its_cache_ttl_from_the_global_setting(): void {
		// The index has no subtype of its own, so it is the one response that
		// must read the global value.
		$this->settings->shouldReceive( 'is_sitemap_enabled' )->andReturn( true );
		$this->settings->shouldReceive( 'get_sitemap_cache_ttl' )->once()->andReturn( 86400 );
		$this->settings->shouldNotReceive( 'get_sitemap_cache_ttl_for' );

		Functions\when( 'get_query_var' )->alias(
			fn( string $var ): string => 'taseo_sitemap' === $var ? 'index' : ''
		);
		Functions\expect( 'status_header' )->once()->with( 200 );

		$this->files->shouldReceive( 'get_all_chunks' )->once()->andReturn( array() );

		ob_start();
		$this->server->maybe_serve( false );
		ob_get_clean();
	}

	public function test_conditional_request_for_an_unchanged_chunk_answers_304_without_touching_storage(): void {
		// The point of the short-circuit: on offloaded uploads every storage
		// touch is a network round trip to the bucket, so an unchanged chunk
		// must be answered from the registry row alone.
		$this->settings->shouldReceive( 'is_sitemap_enabled' )->andReturn( true );

		Functions\when( 'get_query_var' )->alias(
			fn( string $var ): string => match ( $var ) {
				'taseo_sitemap'         => 'chunk',
				'taseo_sitemap_subtype' => 'product',
				'taseo_sitemap_chunk'   => '3',
				default                 => '',
			}
		);
		Functions\when( 'sanitize_key' )->alias( fn( string $v ): string => strtolower( $v ) );
		Functions\expect( 'status_header' )->once()->with( 304 );

		$this->files->shouldReceive( 'get_by_subtype_and_number' )->once()->with( 'product', 3 )->andReturn(
			array( 'link_count' => '1000', 'generated_at' => '2026-07-03 09:00:00' )
		);

		$this->storage->shouldNotReceive( 'exists' );
		$this->storage->shouldNotReceive( 'stream' );
		$this->storage->shouldNotReceive( 'read' );

		$_SERVER['HTTP_IF_MODIFIED_SINCE'] = 'Fri, 03 Jul 2026 09:00:00 GMT';

		ob_start();
		$this->server->maybe_serve( false );
		$output = ob_get_clean();

		$this->assertSame( '', $output );
	}

	public function test_conditional_request_for_a_chunk_rebuilt_since_serves_the_file(): void {
		$this->settings->shouldReceive( 'is_sitemap_enabled' )->andReturn( true );

		Functions\when( 'get_query_var' )->alias(
			fn( string $var ): string => match ( $var ) {
				'taseo_sitemap'         => 'chunk',
				'taseo_sitemap_subtype' => 'product',
				'taseo_sitemap_chunk'   => '3',
				default                 => '',
			}
		);
		Functions\when( 'sanitize_key' )->alias( fn( string $v ): string => strtolower( $v ) );
		Functions\expect( 'status_header' )->once()->with( 200 );

		$this->files->shouldReceive( 'get_by_subtype_and_number' )->once()->with( 'product', 3 )->andReturn(
			array( 'link_count' => '1000', 'generated_at' => '2026-07-04 09:00:00' )
		);

		$expected_chunk = array( 'object_subtype' => 'product', 'chunk_number' => 3 );

		$this->storage->shouldReceive( 'exists' )->once()->with( $expected_chunk )->andReturn( true );
		$this->storage->shouldReceive( 'stream' )
			->once()
			->with( $expected_chunk )
			->andReturnUsing(
				function () {
					echo '<urlset>static</urlset>';

					return true;
				}
			);

		$_SERVER['HTTP_IF_MODIFIED_SINCE'] = 'Fri, 03 Jul 2026 09:00:00 GMT';

		ob_start();
		$this->server->maybe_serve( false );
		$output = ob_get_clean();

		$this->assertSame( '<urlset>static</urlset>', $output );
	}

	public function test_conditional_request_for_a_tombstoned_chunk_is_410_not_304(): void {
		// A tombstone is not listable, so the short-circuit must not claim it
		// is unchanged — the URL stopped being a document and has to say so.
		$this->settings->shouldReceive( 'is_sitemap_enabled' )->andReturn( true );

		Functions\when( 'get_query_var' )->alias(
			fn( string $var ): string => match ( $var ) {
				'taseo_sitemap'         => 'chunk',
				'taseo_sitemap_subtype' => 'product',
				'taseo_sitemap_chunk'   => '3',
				default                 => '',
			}
		);
		Functions\when( 'sanitize_key' )->alias( fn( string $v ): string => strtolower( $v ) );
		Functions\expect( 'status_header' )->once()->with( 410 );

		$this->files->shouldReceive( 'get_by_subtype_and_number' )->once()->with( 'product', 3 )->andReturn(
			array( 'link_count' => '0', 'generated_at' => null )
		);

		$this->storage->shouldReceive( 'exists' )->andReturn( false );
		$this->storage->shouldNotReceive( 'stream' );

		$_SERVER['HTTP_IF_MODIFIED_SINCE'] = 'Fri, 03 Jul 2026 09:00:00 GMT';

		ob_start();
		$this->server->maybe_serve( false );
		$output = ob_get_clean();

		$this->assertSame( '', $output );
	}

	public function test_maybe_serve_404s_when_no_row_exists_for_missing_chunk_file(): void {
		$this->settings->shouldReceive( 'is_sitemap_enabled' )->andReturn( true );

		Functions\when( 'get_query_var' )->alias(
			fn( string $var ): string => match ( $var ) {
				'taseo_sitemap'         => 'chunk',
				'taseo_sitemap_subtype' => 'product',
				'taseo_sitemap_chunk'   => '999',
				default                 => '',
			}
		);
		Functions\when( 'sanitize_key' )->alias( fn( string $v ): string => strtolower( $v ) );
		Functions\expect( 'status_header' )->once()->with( 404 );

		$expected_chunk = array( 'object_subtype' => 'product', 'chunk_number' => 999 );

		$this->storage->shouldReceive( 'exists' )->once()->with( $expected_chunk )->andReturn( false );
		$this->storage->shouldNotReceive( 'stream' );
		$this->files->shouldReceive( 'get_by_subtype_and_number' )->once()->with( 'product', 999 )->andReturn( null );

		ob_start();
		$this->server->maybe_serve( false );
		$output = ob_get_clean();

		$this->assertSame( '', $output );
	}

	public function test_maybe_serve_404s_when_row_has_links_but_no_file(): void {
		// Temporarily gone: a disabled family, or a chunk claimed before the
		// first sweep ever wrote its file — not a tombstone (link_count > 0).
		$this->settings->shouldReceive( 'is_sitemap_enabled' )->andReturn( true );

		Functions\when( 'get_query_var' )->alias(
			fn( string $var ): string => match ( $var ) {
				'taseo_sitemap'         => 'chunk',
				'taseo_sitemap_subtype' => 'product',
				'taseo_sitemap_chunk'   => '3',
				default                 => '',
			}
		);
		Functions\when( 'sanitize_key' )->alias( fn( string $v ): string => strtolower( $v ) );
		Functions\expect( 'status_header' )->once()->with( 404 );

		$expected_chunk = array( 'object_subtype' => 'product', 'chunk_number' => 3 );

		$this->storage->shouldReceive( 'exists' )->once()->with( $expected_chunk )->andReturn( false );
		$this->storage->shouldNotReceive( 'stream' );
		$this->files->shouldReceive( 'get_by_subtype_and_number' )->once()->with( 'product', 3 )
			->andReturn( array( 'id' => '3', 'link_count' => '412' ) );

		ob_start();
		$this->server->maybe_serve( false );
		$output = ob_get_clean();

		$this->assertSame( '', $output );
	}

	public function test_maybe_serve_410s_a_tombstoned_chunk(): void {
		$this->settings->shouldReceive( 'is_sitemap_enabled' )->andReturn( true );

		Functions\when( 'get_query_var' )->alias(
			fn( string $var ): string => match ( $var ) {
				'taseo_sitemap'         => 'chunk',
				'taseo_sitemap_subtype' => 'product',
				'taseo_sitemap_chunk'   => '3',
				default                 => '',
			}
		);
		Functions\when( 'sanitize_key' )->alias( fn( string $v ): string => strtolower( $v ) );
		// Only 410 is an acceptable status_header() call here: Mockery errors
		// on any call this expectation doesn't match, so a stray 200 (which
		// would mean send_xml_headers()/header() ran first) fails the test.
		Functions\expect( 'status_header' )->once()->with( 410 );

		$expected_chunk = array( 'object_subtype' => 'product', 'chunk_number' => 3 );

		$this->storage->shouldReceive( 'exists' )->once()->with( $expected_chunk )->andReturn( false );
		$this->storage->shouldNotReceive( 'stream' );
		$this->files->shouldReceive( 'get_by_subtype_and_number' )->once()->with( 'product', 3 )
			->andReturn( array( 'id' => '3', 'link_count' => '0' ) );

		ob_start();
		$this->server->maybe_serve( false );
		$output = ob_get_clean();

		$this->assertSame( '', $output );
	}

	public function test_register_rewrites_adds_both_rules_at_top(): void {
		$this->assertSame( '^sitemap\.xml$', SitemapServer::PATTERN_INDEX );
		$this->assertSame( '^([a-z0-9_-]+)-sitemap-([0-9]+)\.xml$', SitemapServer::PATTERN_CHUNK );

		Functions\expect( 'add_rewrite_rule' )
			->once()
			->with( SitemapServer::PATTERN_INDEX, 'index.php?taseo_sitemap=index', 'top' );
		Functions\expect( 'add_rewrite_rule' )
			->once()
			->with(
				SitemapServer::PATTERN_CHUNK,
				'index.php?taseo_sitemap=chunk&taseo_sitemap_subtype=$matches[1]&taseo_sitemap_chunk=$matches[2]',
				'top'
			);

		$this->server->register_rewrites();
	}

	public function test_register_query_vars_appends_all_three(): void {
		$vars = $this->server->register_query_vars( array( 'p' ) );

		$this->assertContains( 'taseo_sitemap', $vars );
		$this->assertContains( 'taseo_sitemap_subtype', $vars );
		$this->assertContains( 'taseo_sitemap_chunk', $vars );
	}

	public function test_robots_txt_gets_sitemap_line(): void {
		$this->settings->shouldReceive( 'is_sitemap_enabled' )->andReturn( true );

		$output = $this->server->append_sitemap_line( "User-agent: *\nDisallow:\n", '1' );

		$this->assertStringContainsString( 'Sitemap: https://example.com/sitemap.xml', $output );
	}

	public function test_robots_txt_untouched_for_private_sites_or_disabled_sitemap(): void {
		$this->settings->shouldReceive( 'is_sitemap_enabled' )->andReturn( false );

		$this->assertSame( 'X', $this->server->append_sitemap_line( 'X', '1' ) );
		$this->assertSame( 'X', $this->server->append_sitemap_line( 'X', '0' ) );
	}

	public function test_apache_rules_prepend_static_serving_with_existence_guard(): void {
		$this->settings->shouldReceive( 'is_sitemap_enabled' )->andReturn( true );
		$this->storage->shouldReceive( 'is_stream_wrapped' )->andReturn( false );

		Functions\when( 'wp_upload_dir' )->justReturn(
			array( 'basedir' => '/var/www/wp-content/uploads', 'baseurl' => 'https://example.com/wp-content/uploads', 'error' => false )
		);
		Functions\when( 'wp_parse_url' )->alias( fn( string $url, int $component ) => parse_url( $url, $component ) );

		$rules = $this->server->prepend_apache_static_rules( "# WP rules\n" );

		$this->assertStringContainsString( 'RewriteCond %{DOCUMENT_ROOT}/wp-content/uploads/taseo-sitemaps/$1-sitemap-$2.xml -f', $rules );
		$this->assertStringContainsString( 'RewriteRule ^([a-z0-9_-]+)-sitemap-([0-9]+)\.xml$ /wp-content/uploads/taseo-sitemaps/$1-sitemap-$2.xml [L]', $rules );
		// Our block comes BEFORE WP's catch-all.
		$this->assertLessThan( strpos( $rules, '# WP rules' ), strpos( $rules, 'RewriteRule ^([a-z0-9_-]+)-sitemap-' ) );
	}

	public function test_apache_rules_scope_static_serving_to_canonical_host(): void {
		$this->settings->shouldReceive( 'is_sitemap_enabled' )->andReturn( true );
		$this->storage->shouldReceive( 'is_stream_wrapped' )->andReturn( false );

		Functions\when( 'wp_upload_dir' )->justReturn(
			array( 'basedir' => '/var/www/wp-content/uploads', 'baseurl' => 'https://example.com/wp-content/uploads', 'error' => false )
		);
		Functions\when( 'wp_parse_url' )->alias( fn( string $url, int $component ) => parse_url( $url, $component ) );

		$rules = $this->server->prepend_apache_static_rules( "# WP rules\n" );

		// A request on any other host (a Brand domain) must fall through to
		// the WP fallback, where the taseo_sitemap_xml filter can run.
		$host_cond = 'RewriteCond %{HTTP_HOST} ^(?:www\.)?example\.com(?::\d+)?$ [NC]';
		$this->assertStringContainsString( $host_cond, $rules );
		$this->assertLessThan(
			strpos( $rules, 'RewriteCond %{DOCUMENT_ROOT}' ),
			strpos( $rules, $host_cond )
		);
	}

	public function test_apache_rules_untouched_when_disabled(): void {
		$this->settings->shouldReceive( 'is_sitemap_enabled' )->andReturn( false );

		$this->assertSame( "# WP rules\n", $this->server->prepend_apache_static_rules( "# WP rules\n" ) );
	}

	public function test_apache_rules_suppressed_when_stream_wrapped(): void {
		$this->settings->shouldReceive( 'is_sitemap_enabled' )->andReturn( true );
		$this->storage->shouldReceive( 'is_stream_wrapped' )->andReturn( true );

		$this->assertSame( "EXISTING\n", $this->server->prepend_apache_static_rules( "EXISTING\n" ) );
	}

	public function test_core_sitemaps_disabled_while_feature_enabled(): void {
		$this->settings->shouldReceive( 'is_sitemap_enabled' )->andReturn( true );

		$this->assertFalse( $this->server->filter_core_sitemaps( true ) );
	}

	public function test_core_sitemaps_restored_when_feature_disabled(): void {
		$this->settings->shouldReceive( 'is_sitemap_enabled' )->andReturn( false );

		$this->assertTrue( $this->server->filter_core_sitemaps( true ) );
	}

	/**
	 * A server whose response headers are recorded instead of sent.
	 *
	 * @param SitemapFileWriter|null $writer Writer for the live render.
	 * @return SitemapServer Recording server; read ->headers.
	 */
	private function recording_server( ?SitemapFileWriter $writer = null ): SitemapServer {
		return new class( $this->files, $this->storage, $this->settings, $writer ) extends SitemapServer {
			/** @var array<int, string> */
			public array $headers = array();

			protected function send_header( string $header ): void {
				$this->headers[] = $header;
			}
		};
	}

	private function log_in_as_admin(): void {
		Functions\when( 'is_user_logged_in' )->justReturn( true );
		Functions\when( 'current_user_can' )->alias( fn( string $cap ): bool => 'manage_options' === $cap );
	}

	private function request_chunk( string $subtype = 'product', string $number = '3' ): void {
		Functions\when( 'get_query_var' )->alias(
			fn( string $var ): string => match ( $var ) {
				'taseo_sitemap'         => 'chunk',
				'taseo_sitemap_subtype' => $subtype,
				'taseo_sitemap_chunk'   => $number,
				default                 => '',
			}
		);
		Functions\when( 'sanitize_key' )->alias( fn( string $v ): string => strtolower( $v ) );
	}

	public function test_admin_index_is_never_cached_and_reports_dirty_chunks(): void {
		$this->log_in_as_admin();
		$this->settings->shouldReceive( 'is_sitemap_enabled' )->andReturn( true );
		$this->files->shouldReceive( 'get_all_chunks' )->once()->andReturn( array() );
		$this->files->shouldReceive( 'count_dirty' )->once()->andReturn( 12 );

		Functions\when( 'get_query_var' )->alias( fn( string $var ): string => 'taseo_sitemap' === $var ? 'index' : '' );
		Functions\expect( 'status_header' )->once()->with( 200 );
		Monkey\Actions\expectDone( 'litespeed_control_set_nocache' )->once();

		$server = $this->recording_server();

		ob_start();
		$server->maybe_serve( false );
		ob_end_clean();

		$this->assertContains( 'Cache-Control: no-store, no-cache, must-revalidate, max-age=0, private', $server->headers );
		$this->assertContains( 'X-TASEO-Sitemap-Dirty-Chunks: 12', $server->headers );
		$this->assertEmpty( preg_grep( '/^Cache-Control: public/', $server->headers ) );
	}

	public function test_anonymous_index_keeps_public_caching_and_no_preview_headers(): void {
		$this->settings->shouldReceive( 'is_sitemap_enabled' )->andReturn( true );
		$this->files->shouldReceive( 'get_all_chunks' )->once()->andReturn( array() );
		$this->files->shouldNotReceive( 'count_dirty' );

		Functions\when( 'get_query_var' )->alias( fn( string $var ): string => 'taseo_sitemap' === $var ? 'index' : '' );
		Functions\expect( 'status_header' )->once()->with( 200 );
		Monkey\Actions\expectDone( 'litespeed_control_set_nocache' )->never();

		$server = $this->recording_server();

		ob_start();
		$server->maybe_serve( false );
		ob_end_clean();

		$this->assertContains( 'Cache-Control: public, max-age=3600', $server->headers );
		$this->assertEmpty( preg_grep( '/^X-TASEO-/', $server->headers ) );
	}

	public function test_admin_chunk_renders_live_from_the_database_and_skips_the_file(): void {
		$this->log_in_as_admin();
		$this->settings->shouldReceive( 'is_sitemap_enabled' )->andReturn( true );
		$this->request_chunk();

		$row = array( 'id' => '9', 'link_count' => '400', 'generated_at' => '2026-07-03 09:00:00', 'is_dirty' => '1' );
		$this->files->shouldReceive( 'get_by_subtype_and_number' )->once()->with( 'product', 3 )->andReturn( $row );

		$writer = Mockery::mock( SitemapFileWriter::class );
		$writer->shouldReceive( 'render_live' )->once()->with( $row )->andReturn( '<urlset>live</urlset>' );

		$this->storage->shouldNotReceive( 'exists' );
		$this->storage->shouldNotReceive( 'stream' );
		$this->storage->shouldNotReceive( 'read' );

		Functions\expect( 'status_header' )->once()->with( 200 );

		$server = $this->recording_server( $writer );

		ob_start();
		$server->maybe_serve( false );
		$output = ob_get_clean();

		$this->assertSame( '<urlset>live</urlset>', $output );
		$this->assertContains( 'X-TASEO-Sitemap-Source: live', $server->headers );
		$this->assertContains( 'X-TASEO-Sitemap-Generated-At: 2026-07-03 09:00:00', $server->headers );
		$this->assertContains( 'X-TASEO-Sitemap-Dirty: 1', $server->headers );
		$this->assertContains( 'Cache-Control: no-store, no-cache, must-revalidate, max-age=0, private', $server->headers );
	}

	public function test_admin_chunk_live_render_passes_through_sitemap_xml_filter(): void {
		$this->log_in_as_admin();
		$this->settings->shouldReceive( 'is_sitemap_enabled' )->andReturn( true );
		$this->request_chunk();

		$row = array( 'id' => '9', 'link_count' => '1', 'generated_at' => null, 'is_dirty' => '1' );
		$this->files->shouldReceive( 'get_by_subtype_and_number' )->andReturn( $row );

		$writer = Mockery::mock( SitemapFileWriter::class );
		$writer->shouldReceive( 'render_live' )->andReturn( '<loc>https://example.com/a/</loc>' );

		Functions\expect( 'status_header' )->once()->with( 200 );
		Monkey\Filters\expectApplied( 'taseo_sitemap_xml' )
			->once()
			->andReturnUsing( static fn( string $xml ): string => str_replace( 'example.com', 'brand.test', $xml ) );

		$server = $this->recording_server( $writer );

		ob_start();
		$server->maybe_serve( false );
		$output = ob_get_clean();

		$this->assertSame( '<loc>https://brand.test/a/</loc>', $output );
		$this->assertContains( 'X-TASEO-Sitemap-Generated-At: none', $server->headers );
	}

	public function test_admin_chunk_is_never_answered_with_304(): void {
		$this->log_in_as_admin();
		$this->settings->shouldReceive( 'is_sitemap_enabled' )->andReturn( true );
		$this->request_chunk();
		$_SERVER['HTTP_IF_MODIFIED_SINCE'] = 'Fri, 03 Jul 2026 09:00:00 GMT';

		$row = array( 'id' => '9', 'link_count' => '400', 'generated_at' => '2026-07-03 09:00:00', 'is_dirty' => '0' );
		$this->files->shouldReceive( 'get_by_subtype_and_number' )->andReturn( $row );

		$writer = Mockery::mock( SitemapFileWriter::class );
		$writer->shouldReceive( 'render_live' )->once()->andReturn( '<urlset/>' );

		Functions\expect( 'status_header' )->once()->with( 200 );

		$server = $this->recording_server( $writer );

		ob_start();
		$server->maybe_serve( false );
		ob_end_clean();

		$this->assertEmpty( preg_grep( '/^Last-Modified:/', $server->headers ) );
	}

	public function test_admin_can_ask_for_the_stored_file_uncached(): void {
		$this->log_in_as_admin();
		$this->settings->shouldReceive( 'is_sitemap_enabled' )->andReturn( true );
		$this->request_chunk();
		$_GET['taseo_source'] = 'file';

		$this->files->shouldReceive( 'get_by_subtype_and_number' )->andReturn(
			array( 'id' => '9', 'link_count' => '400', 'generated_at' => '2026-07-03 09:00:00', 'is_dirty' => '1' )
		);

		$writer = Mockery::mock( SitemapFileWriter::class );
		$writer->shouldNotReceive( 'render_live' );

		$expected_chunk = array( 'object_subtype' => 'product', 'chunk_number' => 3 );
		$this->storage->shouldReceive( 'exists' )->once()->with( $expected_chunk )->andReturn( true );
		$this->storage->shouldReceive( 'stream' )->once()->andReturnUsing(
			function () {
				echo '<urlset>stored</urlset>';

				return true;
			}
		);

		Functions\expect( 'status_header' )->once()->with( 200 );

		$server = $this->recording_server( $writer );

		ob_start();
		$server->maybe_serve( false );
		$output = ob_get_clean();

		$this->assertSame( '<urlset>stored</urlset>', $output );
		$this->assertContains( 'X-TASEO-Sitemap-Source: file', $server->headers );
		$this->assertContains( 'Cache-Control: no-store, no-cache, must-revalidate, max-age=0, private', $server->headers );
	}

	public function test_admin_live_render_of_a_tombstoned_chunk_is_410(): void {
		$this->log_in_as_admin();
		$this->settings->shouldReceive( 'is_sitemap_enabled' )->andReturn( true );
		$this->request_chunk();

		$this->files->shouldReceive( 'get_by_subtype_and_number' )->andReturn(
			array( 'id' => '9', 'link_count' => '0', 'generated_at' => null, 'is_dirty' => '0' )
		);

		$writer = Mockery::mock( SitemapFileWriter::class );
		$writer->shouldReceive( 'render_live' )->once()->andReturn( null );

		Functions\expect( 'status_header' )->once()->with( 410 );

		$this->recording_server( $writer )->maybe_serve( false );
	}

	public function test_admin_live_render_with_no_renderable_members_is_404(): void {
		$this->log_in_as_admin();
		$this->settings->shouldReceive( 'is_sitemap_enabled' )->andReturn( true );
		$this->request_chunk();

		$this->files->shouldReceive( 'get_by_subtype_and_number' )->andReturn(
			array( 'id' => '9', 'link_count' => '3', 'generated_at' => null, 'is_dirty' => '1' )
		);

		$writer = Mockery::mock( SitemapFileWriter::class );
		$writer->shouldReceive( 'render_live' )->once()->andReturn( null );

		Functions\expect( 'status_header' )->once()->with( 404 );

		$this->recording_server( $writer )->maybe_serve( false );
	}

	public function test_anonymous_chunk_never_renders_live_even_with_a_writer(): void {
		$this->settings->shouldReceive( 'is_sitemap_enabled' )->andReturn( true );
		$this->request_chunk();

		$this->files->shouldReceive( 'get_by_subtype_and_number' )->andReturn(
			array( 'id' => '9', 'link_count' => '400', 'generated_at' => '2026-07-03 09:00:00', 'is_dirty' => '1' )
		);

		$writer = Mockery::mock( SitemapFileWriter::class );
		$writer->shouldNotReceive( 'render_live' );

		$this->storage->shouldReceive( 'exists' )->once()->andReturn( true );
		$this->storage->shouldReceive( 'stream' )->once()->andReturn( true );

		Functions\expect( 'status_header' )->once()->with( 200 );

		$server = $this->recording_server( $writer );
		$server->maybe_serve( false );

		$this->assertContains( 'Cache-Control: public, max-age=86400', $server->headers );
		$this->assertEmpty( preg_grep( '/^X-TASEO-/', $server->headers ) );
	}

	public function test_admin_preview_filter_can_grant_preview_to_a_non_admin(): void {
		Functions\when( 'is_user_logged_in' )->justReturn( true );
		$this->settings->shouldReceive( 'is_sitemap_enabled' )->andReturn( true );
		$this->files->shouldReceive( 'get_all_chunks' )->andReturn( array() );
		$this->files->shouldReceive( 'count_dirty' )->once()->andReturn( 0 );

		Functions\when( 'get_query_var' )->alias( fn( string $var ): string => 'taseo_sitemap' === $var ? 'index' : '' );
		Functions\expect( 'status_header' )->once()->with( 200 );
		Monkey\Filters\expectApplied( 'taseo_sitemap_admin_preview' )->once()->with( false )->andReturn( true );

		$server = $this->recording_server();

		ob_start();
		$server->maybe_serve( false );
		ob_end_clean();

		$this->assertContains( 'X-TASEO-Sitemap-Dirty-Chunks: 0', $server->headers );
	}

	public function test_apache_rules_send_logged_in_requests_to_wordpress(): void {
		$this->settings->shouldReceive( 'is_sitemap_enabled' )->andReturn( true );
		$this->storage->shouldReceive( 'is_stream_wrapped' )->andReturn( false );

		Functions\when( 'wp_upload_dir' )->justReturn(
			array( 'basedir' => '/var/www/wp-content/uploads', 'baseurl' => 'https://example.com/wp-content/uploads', 'error' => false )
		);
		Functions\when( 'wp_parse_url' )->alias( fn( string $url, int $component ) => parse_url( $url, $component ) );

		$rules = $this->server->prepend_apache_static_rules( "# WP rules\n" );

		$this->assertStringContainsString( 'RewriteCond %{HTTP_COOKIE} !wordpress_logged_in_ [NC]', $rules );
		// The cookie condition belongs to the static-serve rule, so it must come before it.
		$this->assertLessThan( strpos( $rules, 'RewriteRule ' ), strpos( $rules, '%{HTTP_COOKIE}' ) );
	}

	public function test_admin_preview_of_a_disabled_family_is_not_rendered_live(): void {
		$this->log_in_as_admin();
		$this->settings->shouldReceive( 'is_sitemap_enabled' )->andReturn( true );
		$this->settings->shouldReceive( 'is_sitemap_family_enabled' )->with( 'e2e_family' )->andReturn( false );
		$this->request_chunk( 'e2e_family', '1' );

		// Disabling suspends the chunk: generated_at cleared, members kept.
		$this->files->shouldReceive( 'get_by_subtype_and_number' )->andReturn(
			array( 'id' => '9', 'link_count' => '5', 'generated_at' => null, 'is_dirty' => '1' )
		);

		$writer = Mockery::mock( SitemapFileWriter::class );
		$writer->shouldNotReceive( 'render_live' );

		$this->storage->shouldReceive( 'exists' )->andReturn( false );

		Functions\expect( 'status_header' )->once()->with( 404 );

		$server = $this->recording_server( $writer );
		$server->maybe_serve( false );

		$this->assertContains( 'X-TASEO-Sitemap-Source: file', $server->headers );
	}

	// ---------------------------------------------------------------------
	// Renamed families (taseo_sitemap_slugs, 1.9.0).
	// ---------------------------------------------------------------------

	public function test_an_old_family_name_redirects_permanently_to_the_new_file(): void {
		Functions\when( 'wp_parse_url' )->alias( fn( string $url, int $component ) => parse_url( $url, $component ) );
		Functions\when( 'trailingslashit' )->alias( fn( string $s ): string => rtrim( $s, '/' ) . '/' );
		$this->settings->shouldReceive( 'is_sitemap_enabled' )->andReturn( true );
		$this->settings->shouldReceive( 'get_sitemap_cache_ttl' )->andReturn( 86400 );
		$this->request_chunk( 'vendor_store', '2' );
		$this->storage->shouldReceive( 'is_retired_name' )->with( 'vendor_store' )->andReturn( true );
		$this->storage->shouldReceive( 'get_file_name' )->with( array( 'object_subtype' => 'vendor_store', 'chunk_number' => 2 ) )->andReturn( 'auctioneer-sitemap-2.xml' );
		$this->files->shouldNotReceive( 'get_by_subtype_and_number' );
		$this->storage->shouldNotReceive( 'exists' );

		Functions\expect( 'status_header' )->once()->with( 301 );

		$server = $this->recording_server();
		$server->maybe_serve( false );

		// Relative, so a brand domain's crawler stays on its own host.
		$this->assertContains( 'Location: /auctioneer-sitemap-2.xml', $server->headers );
	}

	public function test_a_new_family_name_serves_the_chunk_of_its_subtype(): void {
		$this->settings->shouldReceive( 'is_sitemap_enabled' )->andReturn( true );
		$this->settings->shouldReceive( 'get_sitemap_cache_ttl_for' )->with( 'vendor_store' )->andReturn( 86400 );
		$this->request_chunk( 'auctioneer', '1' );
		$this->storage->shouldReceive( 'get_subtype_for_slug' )->with( 'auctioneer' )->andReturn( 'vendor_store' );

		$this->files->shouldReceive( 'get_by_subtype_and_number' )->once()->with( 'vendor_store', 1 )
			->andReturn( array( 'id' => '4', 'link_count' => '120', 'generated_at' => '2026-12-17 10:00:00' ) );
		$this->storage->shouldReceive( 'exists' )->once()->with( array( 'object_subtype' => 'vendor_store', 'chunk_number' => 1 ) )->andReturn( true );
		$this->storage->shouldReceive( 'stream' )->once()->andReturn( true );

		Functions\expect( 'status_header' )->once()->with( 200 );

		$this->recording_server()->maybe_serve( false );
	}

	public function test_a_listed_chunk_without_its_file_is_rendered_live_not_404(): void {
		// The family was renamed and the sweep has not written the new-named
		// file yet: the index already lists it, so it must answer.
		$this->settings->shouldReceive( 'is_sitemap_enabled' )->andReturn( true );
		$this->settings->shouldReceive( 'get_sitemap_cache_ttl_for' )->andReturn( 86400 );
		$this->settings->shouldReceive( 'is_sitemap_family_enabled' )->with( 'product' )->andReturn( true );
		$this->request_chunk();

		$row = array( 'id' => '3', 'link_count' => '412', 'generated_at' => '2026-12-17 10:00:00' );
		$this->files->shouldReceive( 'get_by_subtype_and_number' )->once()->with( 'product', 3 )->andReturn( $row );
		$this->storage->shouldReceive( 'exists' )->once()->andReturn( false );

		$writer = Mockery::mock( SitemapFileWriter::class );
		$writer->shouldReceive( 'render_live' )->once()->with( $row )->andReturn( '<urlset>live</urlset>' );

		Functions\expect( 'status_header' )->once()->with( 200 );

		$server = $this->recording_server( $writer );
		ob_start();
		$server->maybe_serve( false );
		$output = ob_get_clean();

		$this->assertSame( '<urlset>live</urlset>', $output );
		// Capped: a stand-in for a file the sweep writes within minutes.
		$this->assertContains( 'Cache-Control: public, max-age=' . SitemapServer::LIVE_FALLBACK_TTL, $server->headers );
	}

	public function test_a_missing_file_of_a_disabled_family_is_still_404(): void {
		$this->settings->shouldReceive( 'is_sitemap_enabled' )->andReturn( true );
		$this->settings->shouldReceive( 'get_sitemap_cache_ttl_for' )->andReturn( 86400 );
		$this->settings->shouldReceive( 'is_sitemap_family_enabled' )->with( 'product' )->andReturn( false );
		$this->request_chunk();

		$this->files->shouldReceive( 'get_by_subtype_and_number' )->once()->andReturn( array( 'id' => '3', 'link_count' => '412', 'generated_at' => '2026-12-17 10:00:00' ) );
		$this->storage->shouldReceive( 'exists' )->once()->andReturn( false );
		$writer = Mockery::mock( SitemapFileWriter::class );
		$writer->shouldNotReceive( 'render_live' );

		Functions\expect( 'status_header' )->once()->with( 404 );

		$this->recording_server( $writer )->maybe_serve( false );
	}

	public function test_an_admin_asking_for_the_file_never_gets_the_live_fallback(): void {
		$this->log_in_as_admin();
		$_GET['taseo_source'] = 'file';
		$this->settings->shouldReceive( 'is_sitemap_enabled' )->andReturn( true );
		$this->settings->shouldReceive( 'get_sitemap_cache_ttl_for' )->andReturn( 86400 );
		$this->settings->shouldReceive( 'is_sitemap_family_enabled' )->andReturn( true );
		Functions\when( 'wp_unslash' )->returnArg();
		$this->request_chunk();

		$this->files->shouldReceive( 'get_by_subtype_and_number' )->andReturn( array( 'id' => '3', 'link_count' => '412', 'generated_at' => '2026-12-17 10:00:00', 'is_dirty' => '0' ) );
		$this->storage->shouldReceive( 'exists' )->andReturn( false );
		$writer = Mockery::mock( SitemapFileWriter::class );
		$writer->shouldNotReceive( 'render_live' );

		Functions\expect( 'status_header' )->once()->with( 404 );

		$this->recording_server( $writer )->maybe_serve( false );

		unset( $_GET['taseo_source'] );
	}

	public function test_the_redirect_keeps_a_subdirectory_homes_path(): void {
		Functions\when( 'home_url' )->alias( fn( string $path = '' ): string => 'https://example.com/shop' . $path );
		Functions\when( 'wp_parse_url' )->alias( fn( string $url, int $component ) => parse_url( $url, $component ) );
		Functions\when( 'trailingslashit' )->alias( fn( string $s ): string => rtrim( $s, '/' ) . '/' );
		$this->settings->shouldReceive( 'is_sitemap_enabled' )->andReturn( true );
		$this->settings->shouldReceive( 'get_sitemap_cache_ttl' )->andReturn( 86400 );
		$this->request_chunk( 'vendor_store', '1' );
		$this->storage->shouldReceive( 'is_retired_name' )->andReturn( true );
		$this->storage->shouldReceive( 'get_file_name' )->andReturn( 'auctioneer-sitemap-1.xml' );
		Functions\expect( 'status_header' )->once()->with( 301 );

		$server = $this->recording_server();
		$server->maybe_serve( false );

		$this->assertContains( 'Location: /shop/auctioneer-sitemap-1.xml', $server->headers );
	}

	/**
	 * Serve one anonymous request and report what went out.
	 *
	 * @return array{status: int[], headers: string[], body: string}
	 */
	private function serve( array $request_headers = array() ): array {
		unset( $_SERVER['HTTP_IF_MODIFIED_SINCE'], $_SERVER['HTTP_IF_NONE_MATCH'] );
		foreach ( $request_headers as $key => $value ) {
			$_SERVER[ $key ] = $value;
		}

		$status = array();
		Functions\when( 'status_header' )->alias(
			static function ( int $code ) use ( &$status ): void {
				$status[] = $code;
			}
		);

		$server = $this->recording_server();
		ob_start();
		$server->maybe_serve( false );
		$body = (string) ob_get_clean();

		return array(
			'status'  => $status,
			'headers' => $server->headers,
			'body'    => $body,
		);
	}

	private function etag_of( array $response ): string {
		$lines = array_values( preg_grep( '/^ETag: /', $response['headers'] ) );
		$this->assertCount( 1, $lines );

		return substr( $lines[0], 6 );
	}

	/**
	 * One stored document, two domains: a multi-domain plugin rewrites the
	 * host on the way out.
	 */
	private function one_stored_chunk_rewritten_per_host(): void {
		$this->settings->shouldReceive( 'is_sitemap_enabled' )->andReturn( true );
		$this->request_chunk();
		Functions\when( 'has_filter' )->justReturn( true );
		Functions\when( 'apply_filters' )->alias(
			static fn( string $hook, $value ) => 'taseo_sitemap_xml' === $hook
				? str_replace( 'example.com', $_SERVER['HTTP_HOST'] ?? 'example.com', $value )
				: $value
		);
		$this->files->shouldReceive( 'get_by_subtype_and_number' )->andReturn(
			array( 'link_count' => '10', 'generated_at' => '2026-07-03 09:00:00' )
		);
		$this->storage->shouldReceive( 'read' )->andReturn( '<urlset><loc>https://example.com/x</loc></urlset>' );
	}

	public function test_two_hosts_sharing_a_stored_chunk_get_different_etags(): void {
		$this->one_stored_chunk_rewritten_per_host();

		$_SERVER['HTTP_HOST'] = 'example.com';
		$main                 = $this->etag_of( $this->serve() );
		$_SERVER['HTTP_HOST'] = 'brand.test';
		$brand                = $this->etag_of( $this->serve() );

		$this->assertMatchesRegularExpression( '/^"[0-9a-f]{32}"$/', $main );
		$this->assertNotSame( $main, $brand );
	}

	public function test_a_validator_from_one_host_never_answers_304_on_another(): void {
		$this->one_stored_chunk_rewritten_per_host();

		$_SERVER['HTTP_HOST'] = 'example.com';
		$main                 = $this->etag_of( $this->serve() );

		$_SERVER['HTTP_HOST'] = 'brand.test';
		$response             = $this->serve(
			array(
				'HTTP_IF_NONE_MATCH'     => $main,
				'HTTP_IF_MODIFIED_SINCE' => 'Fri, 03 Jul 2026 09:00:00 GMT',
			)
		);

		$this->assertSame( array( 200 ), $response['status'] );
		$this->assertStringContainsString( 'brand.test', $response['body'] );
	}

	public function test_a_rewritten_chunk_ignores_the_date_validator_alone(): void {
		// The date says when the shared file was written, not what this host
		// was last sent.
		$this->one_stored_chunk_rewritten_per_host();
		$_SERVER['HTTP_HOST'] = 'brand.test';

		$response = $this->serve( array( 'HTTP_IF_MODIFIED_SINCE' => 'Fri, 03 Jul 2026 09:00:00 GMT' ) );

		$this->assertSame( array( 200 ), $response['status'] );
	}

	public function test_an_untouched_chunk_still_honours_the_date_with_a_subscriber(): void {
		$this->one_stored_chunk_rewritten_per_host();
		$_SERVER['HTTP_HOST'] = 'example.com';

		$response = $this->serve( array( 'HTTP_IF_MODIFIED_SINCE' => 'Fri, 03 Jul 2026 09:00:00 GMT' ) );

		$this->assertSame( array( 304 ), $response['status'] );
		$this->assertSame( '', $response['body'] );
	}

	public function test_a_matching_etag_is_answered_304_with_the_200_headers(): void {
		$this->one_stored_chunk_rewritten_per_host();
		$_SERVER['HTTP_HOST'] = 'brand.test';
		$etag                 = $this->etag_of( $this->serve() );

		// As a compressing server weakens it, in a list, slashed like WP does.
		Functions\when( 'wp_unslash' )->alias( 'stripslashes' );
		$response = $this->serve( array( 'HTTP_IF_NONE_MATCH' => addslashes( '"old", W/' . $etag ) ) );

		$this->assertSame( array( 304 ), $response['status'] );
		$this->assertSame( '', $response['body'] );
		$this->assertSame( $etag, $this->etag_of( $response ) );
		$this->assertContains( 'Cache-Control: public, max-age=86400', $response['headers'] );
		$this->assertContains( 'Last-Modified: Fri, 03 Jul 2026 09:00:00 GMT', $response['headers'] );
	}

	public function test_the_index_has_an_etag_and_answers_it_with_304(): void {
		$this->settings->shouldReceive( 'is_sitemap_enabled' )->andReturn( true );
		$this->files->shouldReceive( 'get_all_chunks' )->andReturn( array() );
		Functions\when( 'get_query_var' )->alias( fn( string $var ): string => 'taseo_sitemap' === $var ? 'index' : '' );

		$etag     = $this->etag_of( $this->serve() );
		$response = $this->serve( array( 'HTTP_IF_NONE_MATCH' => $etag ) );

		$this->assertSame( array( 304 ), $response['status'] );
		$this->assertSame( '', $response['body'] );
		$this->assertContains( 'Cache-Control: public, max-age=3600', $response['headers'] );
	}

	public function test_two_hosts_get_different_index_etags_and_no_cross_host_304(): void {
		$this->settings->shouldReceive( 'is_sitemap_enabled' )->andReturn( true );
		$this->storage->shouldReceive( 'get_file_name' )->andReturn( 'page-sitemap-1.xml' );
		$this->files->shouldReceive( 'get_all_chunks' )->andReturn(
			array(
				array( 'object_subtype' => 'page', 'chunk_number' => '1', 'link_count' => '10', 'last_modified' => null, 'generated_at' => '2026-07-03 09:00:00' ),
			)
		);
		Functions\when( 'get_query_var' )->alias( fn( string $var ): string => 'taseo_sitemap' === $var ? 'index' : '' );
		Functions\when( 'apply_filters' )->alias(
			static fn( string $hook, $value ) => 'taseo_sitemap_xml' === $hook
				? str_replace( 'example.com', $_SERVER['HTTP_HOST'] ?? 'example.com', $value )
				: $value
		);

		$_SERVER['HTTP_HOST'] = 'example.com';
		$main                 = $this->etag_of( $this->serve() );
		$_SERVER['HTTP_HOST'] = 'brand.test';
		$response             = $this->serve( array( 'HTTP_IF_NONE_MATCH' => $main ) );

		$this->assertSame( array( 200 ), $response['status'] );
		$this->assertNotSame( $main, $this->etag_of( $response ) );
	}

	public function test_without_a_subscriber_an_etag_outranks_the_date(): void {
		$this->settings->shouldReceive( 'is_sitemap_enabled' )->andReturn( true );
		$this->request_chunk();
		$this->files->shouldReceive( 'get_by_subtype_and_number' )->andReturn(
			array( 'link_count' => '10', 'generated_at' => '2026-07-03 09:00:00' )
		);
		$this->storage->shouldReceive( 'exists' )->once()->andReturn( true );
		$this->storage->shouldReceive( 'stream' )->once();

		$response = $this->serve(
			array(
				'HTTP_IF_NONE_MATCH'     => '"other"',
				'HTTP_IF_MODIFIED_SINCE' => 'Fri, 03 Jul 2026 09:00:00 GMT',
			)
		);

		$this->assertSame( array( 200 ), $response['status'] );
	}

	public function test_a_compression_suffixed_etag_matches_and_304_is_still_xml(): void {
		$this->one_stored_chunk_rewritten_per_host();
		$_SERVER['HTTP_HOST'] = 'brand.test';
		$etag                 = $this->etag_of( $this->serve() );

		$response = $this->serve( array( 'HTTP_IF_NONE_MATCH' => substr( $etag, 0, -1 ) . '-gzip"' ) );

		$this->assertSame( array( 304 ), $response['status'] );
		$this->assertContains( 'Content-Type: application/xml; charset=UTF-8', $response['headers'] );
	}

	public function test_a_shorter_cache_setting_still_applies_to_the_index(): void {
		$this->settings->shouldReceive( 'is_sitemap_enabled' )->andReturn( true );
		$this->settings->shouldReceive( 'get_sitemap_cache_ttl' )->andReturn( 0 );
		$this->files->shouldReceive( 'get_all_chunks' )->andReturn( array() );
		Functions\when( 'get_query_var' )->alias( fn( string $var ): string => 'taseo_sitemap' === $var ? 'index' : '' );

		$this->assertContains( 'Cache-Control: public, max-age=0', $this->serve()['headers'] );
	}

	public function test_an_admin_preview_carries_no_etag_and_is_never_304(): void {
		$this->log_in_as_admin();
		$this->settings->shouldReceive( 'is_sitemap_enabled' )->andReturn( true );
		$this->files->shouldReceive( 'get_all_chunks' )->andReturn( array() );
		$this->files->shouldReceive( 'count_dirty' )->andReturn( 0 );
		Functions\when( 'get_query_var' )->alias( fn( string $var ): string => 'taseo_sitemap' === $var ? 'index' : '' );
		$empty = $this->server->render_root_index();

		$response = $this->serve( array( 'HTTP_IF_NONE_MATCH' => '"' . md5( $empty ) . '"' ) );

		$this->assertSame( array( 200 ), $response['status'] );
		$this->assertEmpty( preg_grep( '/^ETag: /', $response['headers'] ) );
	}
}
