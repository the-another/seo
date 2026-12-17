<?php
declare(strict_types=1);

namespace TheAnother\Plugin\SEO\Tests\Sitemap;

use Brain\Monkey;
use Mockery;
use Mockery\Adapter\Phpunit\MockeryPHPUnitIntegration;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use TheAnother\Plugin\SEO\Sitemap\SitemapStorage;

#[CoversClass( SitemapStorage::class )]
class SitemapStorageTest extends TestCase {
	use MockeryPHPUnitIntegration;

	protected function setUp(): void {
		parent::setUp();
		Monkey\setUp();

		Monkey\Functions\when( 'trailingslashit' )->alias( fn( string $s ): string => rtrim( $s, '/' ) . '/' );
		Monkey\Functions\when( 'get_post_types' )->justReturn( array( 'post' => 'post', 'product' => 'product' ) );
		Monkey\Functions\when( 'get_taxonomies' )->justReturn( array( 'category' => 'category' ) );
	}

	protected function tearDown(): void {
		unset( $GLOBALS['wp_filesystem'] );
		Monkey\tearDown();
		parent::tearDown();
	}

	private function stub_uploads( string $basedir, string $error = '' ): void {
		Monkey\Functions\when( 'wp_upload_dir' )->justReturn(
			array(
				'basedir' => $basedir,
				'baseurl' => 'https://example.com/wp-content/uploads',
				'error'   => $error,
			)
		);
	}

	public function test_paths_resolve_from_upload_dir_per_call(): void {
		$this->stub_uploads( '/srv/uploads' );

		$storage = new SitemapStorage();
		$chunk   = array( 'object_subtype' => 'vendor_store', 'chunk_number' => 3 );

		$this->assertSame( '/srv/uploads/taseo-sitemaps', $storage->get_directory_path() );
		$this->assertSame( 'vendor_store-sitemap-3.xml', $storage->get_file_name( $chunk ) );
		$this->assertSame( '/srv/uploads/taseo-sitemaps/vendor_store-sitemap-3.xml', $storage->get_file_path( $chunk ) );
	}

	public function test_stream_wrapped_detection(): void {
		$this->stub_uploads( 's3://bucket/uploads' );
		$this->assertTrue( ( new SitemapStorage() )->is_stream_wrapped() );

		$this->stub_uploads( '/srv/uploads' );
		$this->assertFalse( ( new SitemapStorage() )->is_stream_wrapped() );
	}

	public function test_is_writable_requires_no_error_and_writable_basedir(): void {
		$this->stub_uploads( '/srv/uploads' );
		Monkey\Functions\when( 'wp_is_writable' )->justReturn( true );
		$this->assertTrue( ( new SitemapStorage() )->is_writable() );

		$this->stub_uploads( '/srv/uploads', 'broken' );
		$this->assertFalse( ( new SitemapStorage() )->is_writable() );
	}

	public function test_delete_unlinks_only_existing_files(): void {
		$this->stub_uploads( '/srv/uploads' );

		$deleted = array();
		Monkey\Functions\when( 'wp_delete_file' )->alias(
			function ( string $path ) use ( &$deleted ): void {
				$deleted[] = $path;
			}
		);

		$storage = new SitemapStorage();

		// A path that certainly does not exist: nothing deleted.
		$storage->delete( array( 'object_subtype' => 'post', 'chunk_number' => 99 ) );
		$this->assertSame( array(), $deleted );
	}

	public function test_delete_unlinks_existing_file(): void {
		$dir = sys_get_temp_dir() . '/taseo-storage-test-uploads';

		if ( ! is_dir( $dir . '/taseo-sitemaps' ) ) {
			mkdir( $dir . '/taseo-sitemaps', 0777, true );
		}

		touch( $dir . '/taseo-sitemaps/product-sitemap-3.xml' );

		$this->stub_uploads( $dir );

		Monkey\Functions\expect( 'wp_delete_file' )
			->once()
			->with( $dir . '/taseo-sitemaps/product-sitemap-3.xml' );

		( new SitemapStorage() )->delete( array( 'object_subtype' => 'product', 'chunk_number' => 3 ) );

		unlink( $dir . '/taseo-sitemaps/product-sitemap-3.xml' );
	}

	public function test_read_returns_file_contents(): void {
		$dir = sys_get_temp_dir() . '/taseo-storage-test-uploads';

		if ( ! is_dir( $dir . '/taseo-sitemaps' ) ) {
			mkdir( $dir . '/taseo-sitemaps', 0777, true );
		}

		file_put_contents( $dir . '/taseo-sitemaps/product-sitemap-7.xml', '<urlset>read-me</urlset>' );

		$this->stub_uploads( $dir );

		$this->assertSame(
			'<urlset>read-me</urlset>',
			( new SitemapStorage() )->read( array( 'object_subtype' => 'product', 'chunk_number' => 7 ) )
		);

		unlink( $dir . '/taseo-sitemaps/product-sitemap-7.xml' );
	}

	public function test_read_returns_null_for_missing_file(): void {
		$this->stub_uploads( '/srv/uploads' );

		$this->assertNull(
			( new SitemapStorage() )->read( array( 'object_subtype' => 'post', 'chunk_number' => 99 ) )
		);
	}

	public function test_stream_returns_false_for_missing_file(): void {
		$this->stub_uploads( '/srv/uploads' );

		$this->assertFalse(
			( new SitemapStorage() )->stream( array( 'object_subtype' => 'post', 'chunk_number' => 99 ) )
		);
	}

	public function test_write_fails_when_mkdir_fails(): void {
		$this->stub_uploads( '/srv/uploads' );
		Monkey\Functions\when( 'wp_mkdir_p' )->justReturn( false );

		$this->assertFalse(
			( new SitemapStorage() )->write( array( 'object_subtype' => 'post', 'chunk_number' => 1 ), '<xml/>' )
		);
	}

	public function test_write_fails_when_filesystem_init_fails(): void {
		$this->stub_uploads( '/srv/uploads' );
		Monkey\Functions\when( 'wp_mkdir_p' )->justReturn( true );
		Monkey\Functions\when( 'WP_Filesystem' )->justReturn( false );

		$this->assertFalse(
			( new SitemapStorage() )->write( array( 'object_subtype' => 'post', 'chunk_number' => 1 ), '<xml/>' )
		);
	}

	public function test_parse_file_name_round_trips_get_file_name(): void {
		$this->stub_uploads( '/srv/uploads' );

		$storage = new SitemapStorage();
		$chunk   = array( 'object_subtype' => 'vendor_store', 'chunk_number' => 3 );

		$parsed = $storage->parse_file_name( $storage->get_file_name( $chunk ) );

		$this->assertSame( array( 'object_subtype' => 'vendor_store', 'chunk_number' => 3 ), $parsed );
	}

	public function test_parse_file_name_keeps_the_longest_subtype(): void {
		$this->stub_uploads( '/srv/uploads' );

		$storage = new SitemapStorage();

		// A subtype key may itself contain "-sitemap-N"; the greedy match has
		// to return whatever get_file_name() was given, or the round trip
		// silently retargets another chunk.
		$chunk = array( 'object_subtype' => 'odd-sitemap-1', 'chunk_number' => 2 );

		$this->assertSame(
			array( 'object_subtype' => 'odd-sitemap-1', 'chunk_number' => 2 ),
			$storage->parse_file_name( $storage->get_file_name( $chunk ) )
		);
	}

	public function test_parse_file_name_rejects_non_chunk_names(): void {
		$this->stub_uploads( '/srv/uploads' );

		$storage = new SitemapStorage();

		$this->assertNull( $storage->parse_file_name( 'index.html' ) );
		$this->assertNull( $storage->parse_file_name( 'sitemap.xml' ) );
		$this->assertNull( $storage->parse_file_name( 'Vendor-sitemap-1.xml' ) );
		$this->assertNull( $storage->parse_file_name( 'vendor-sitemap-0.xml' ) );
		$this->assertNull( $storage->parse_file_name( 'vendor-sitemap-1.xml.bak' ) );
	}

	public function test_modified_time_reports_the_files_mtime_and_null_when_absent(): void {
		$basedir = rtrim( sys_get_temp_dir(), '/' ) . '/taseo-mtime-' . getmypid();
		$dir     = $basedir . '/' . SitemapStorage::DIRECTORY;

		if ( ! is_dir( $dir ) ) {
			mkdir( $dir, 0777, true );
		}

		$this->stub_uploads( $basedir );

		$storage = new SitemapStorage();
		$chunk   = array( 'object_subtype' => 'product', 'chunk_number' => 1 );
		$path    = $storage->get_file_path( $chunk );

		file_put_contents( $path, '<urlset/>' );
		touch( $path, 1754000000 );

		try {
			// Delta, not identity: some filesystems store mtimes at two-second
			// granularity. The guard that reads this compares against a
			// 900-second threshold, so seconds of slack are immaterial.
			$this->assertEqualsWithDelta( 1754000000, $storage->modified_time( $chunk ), 2 );
			// Orphan cleanup reads null as "unknown, do not delete", so the
			// absent case must not report an age of zero.
			$this->assertNull( $storage->modified_time( array( 'object_subtype' => 'product', 'chunk_number' => 99 ) ) );
		} finally {
			unlink( $path );
			rmdir( $dir );
			rmdir( $basedir );
		}
	}

	public function test_list_files_returns_only_files(): void {
		$this->stub_uploads( '/srv/uploads' );

		$filesystem = Mockery::mock( 'WP_Filesystem_Base' );
		$filesystem->shouldReceive( 'dirlist' )
			->once()
			->with( '/srv/uploads/taseo-sitemaps' )
			->andReturn(
				array(
					'product-sitemap-1.xml' => array( 'type' => 'f' ),
					'nested'                => array( 'type' => 'd' ),
					'page-sitemap-2.xml'    => array( 'type' => 'f' ),
				)
			);

		$GLOBALS['wp_filesystem'] = $filesystem;
		Monkey\Functions\when( 'WP_Filesystem' )->justReturn( true );

		$names = ( new SitemapStorage() )->list_files();

		sort( $names );
		$this->assertSame( array( 'page-sitemap-2.xml', 'product-sitemap-1.xml' ), $names );
	}

	public function test_list_files_returns_empty_when_directory_cannot_be_listed(): void {
		$this->stub_uploads( '/srv/uploads' );

		$filesystem = Mockery::mock( 'WP_Filesystem_Base' );
		$filesystem->shouldReceive( 'dirlist' )->once()->andReturn( false );

		$GLOBALS['wp_filesystem'] = $filesystem;
		Monkey\Functions\when( 'WP_Filesystem' )->justReturn( true );

		$this->assertSame( array(), ( new SitemapStorage() )->list_files() );
	}

	public function test_delete_directory_removes_the_whole_tree_through_wp_filesystem(): void {
		$this->stub_uploads( '/srv/uploads' );

		$filesystem = Mockery::mock( 'WP_Filesystem_Base' );
		$filesystem->shouldReceive( 'exists' )
			->once()
			->with( '/srv/uploads/taseo-sitemaps' )
			->andReturn( true );
		$filesystem->shouldReceive( 'rmdir' )
			->once()
			->with( '/srv/uploads/taseo-sitemaps', true )
			->andReturn( true );

		$GLOBALS['wp_filesystem'] = $filesystem;
		Monkey\Functions\when( 'WP_Filesystem' )->justReturn( true );

		$this->assertTrue( ( new SitemapStorage() )->delete_directory() );
	}

	public function test_delete_directory_succeeds_when_the_directory_was_never_created(): void {
		$this->stub_uploads( '/srv/uploads' );

		$filesystem = Mockery::mock( 'WP_Filesystem_Base' );
		$filesystem->shouldReceive( 'exists' )->once()->andReturn( false );
		$filesystem->shouldReceive( 'rmdir' )->never();

		$GLOBALS['wp_filesystem'] = $filesystem;
		Monkey\Functions\when( 'WP_Filesystem' )->justReturn( true );

		$this->assertTrue( ( new SitemapStorage() )->delete_directory() );
	}

	public function test_delete_directory_fails_when_the_filesystem_is_unavailable(): void {
		$this->stub_uploads( '/srv/uploads' );

		Monkey\Functions\when( 'WP_Filesystem' )->justReturn( false );

		$this->assertFalse( ( new SitemapStorage() )->delete_directory() );
	}

	// ---------------------------------------------------------------------
	// Public slugs (taseo_sitemap_slugs, 1.9.0).
	// ---------------------------------------------------------------------

	public function test_a_renamed_subtypes_files_carry_its_slug_and_parse_back_to_the_key(): void {
		Monkey\Filters\expectApplied( 'taseo_sitemap_slugs' )->andReturn( array( 'vendor_store' => 'auctioneer' ) );
		$storage = new SitemapStorage();

		$this->assertSame( 'auctioneer-sitemap-2.xml', $storage->get_file_name( array( 'object_subtype' => 'vendor_store', 'chunk_number' => 2 ) ) );
		$this->assertSame( 'product-sitemap-1.xml', $storage->get_file_name( array( 'object_subtype' => 'product', 'chunk_number' => 1 ) ) );
		$this->assertSame( array( 'object_subtype' => 'vendor_store', 'chunk_number' => 2 ), $storage->parse_file_name( 'auctioneer-sitemap-2.xml' ) );
		$this->assertSame( 'vendor_store', $storage->get_subtype_for_slug( 'auctioneer' ) );
		$this->assertSame( 'product', $storage->get_subtype_for_slug( 'product' ) );
	}

	public function test_the_old_name_is_retired_and_parses_to_a_stale_file_name(): void {
		Monkey\Filters\expectApplied( 'taseo_sitemap_slugs' )->andReturn( array( 'vendor_store' => 'auctioneer' ) );
		$storage = new SitemapStorage();

		$this->assertTrue( $storage->is_retired_name( 'vendor_store' ) );
		$this->assertFalse( $storage->is_retired_name( 'auctioneer' ) );
		$this->assertFalse( $storage->is_retired_name( 'product' ) );

		// The old file parses to its chunk, whose current name differs: stale.
		$chunk = $storage->parse_file_name( 'vendor_store-sitemap-1.xml' );
		$this->assertSame( array( 'object_subtype' => 'vendor_store', 'chunk_number' => 1 ), $chunk );
		$this->assertNotSame( 'vendor_store-sitemap-1.xml', $storage->get_file_name( $chunk ) );
	}

	public function test_invalid_slug_entries_are_dropped_one_by_one(): void {
		Monkey\Filters\expectApplied( 'taseo_sitemap_slugs' )->andReturn(
			array(
				'vendor_store' => 'auctioneer',
				'vendor_items' => 'auctioneer',     // taken by another subtype.
				'page'         => 'Bad Slug!',      // outside [a-z0-9_-].
				'post'         => 'product',        // another mapped subtype's own key.
				'product'      => 'goods',
				'auction_x'    => 'category',       // a registered taxonomy's name.
				'category'     => 'category',       // unchanged: not a rename.
				'tag'          => 7,                // not a string.
			)
		);

		$this->assertSame( array( 'vendor_store' => 'auctioneer', 'product' => 'goods' ), ( new SitemapStorage() )->get_slugs() );
	}

	public function test_a_non_array_filter_result_renames_nothing(): void {
		Monkey\Filters\expectApplied( 'taseo_sitemap_slugs' )->andReturn( 'auctioneer' );

		$this->assertSame( array(), ( new SitemapStorage() )->get_slugs() );
	}

	public function test_name_based_delete_and_mtime_act_on_the_named_file(): void {
		$dir = sys_get_temp_dir() . '/taseo-slug-' . uniqid();
		mkdir( $dir . '/' . SitemapStorage::DIRECTORY, 0777, true );
		file_put_contents( $dir . '/' . SitemapStorage::DIRECTORY . '/vendor_store-sitemap-1.xml', '<urlset/>' );
		$this->stub_uploads( $dir );
		Monkey\Functions\when( 'wp_delete_file' )->alias( 'unlink' );
		$storage = new SitemapStorage();

		$this->assertIsInt( $storage->modified_time_by_name( 'vendor_store-sitemap-1.xml' ) );
		$this->assertNull( $storage->modified_time_by_name( 'missing-sitemap-1.xml' ) );

		$storage->delete_by_name( '../vendor_store-sitemap-1.xml' ); // basename()d: stays in the directory.
		$this->assertFileDoesNotExist( $dir . '/' . SitemapStorage::DIRECTORY . '/vendor_store-sitemap-1.xml' );

		rmdir( $dir . '/' . SitemapStorage::DIRECTORY );
		rmdir( $dir );
	}
}
