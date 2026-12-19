<?php
declare(strict_types=1);

namespace TheAnother\Plugin\SEO\Tests\Sitemap;

use Brain\Monkey;
use Brain\Monkey\Functions;
use Mockery;
use Mockery\Adapter\Phpunit\MockeryPHPUnitIntegration;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use TheAnother\Plugin\SEO\HookManager;
use TheAnother\Plugin\SEO\Settings\Settings;
use TheAnother\Plugin\SEO\Sitemap\SitemapFileRepository;
use TheAnother\Plugin\SEO\Sitemap\SitemapFileWriter;
use TheAnother\Plugin\SEO\Sitemap\SitemapStorage;
use TheAnother\Plugin\SEO\Sitemap\SitemapSweeper;

#[CoversClass( SitemapSweeper::class )]
class SitemapSweeperTest extends TestCase {
	use MockeryPHPUnitIntegration;

	private $files;
	private $writer;
	private $storage;
	private $settings;
	private SitemapSweeper $sweeper;

	protected function setUp(): void {
		parent::setUp();
		Monkey\setUp();

		$this->files    = Mockery::mock( SitemapFileRepository::class );
		$this->files->shouldReceive( 'with_split_subtypes' )->andReturnArg( 0 )->byDefault();
		$this->writer   = Mockery::mock( SitemapFileWriter::class );
		$this->storage  = Mockery::mock( SitemapStorage::class );
		$this->settings = Mockery::mock( Settings::class );

		// No renamed families, matching what was last applied.
		$this->storage->shouldReceive( 'get_slugs' )->andReturn( array() )->byDefault();
		Functions\when( 'get_option' )->justReturn( array() );

		$this->sweeper = new SitemapSweeper( $this->files, $this->writer, $this->storage, $this->settings );
	}

	protected function tearDown(): void {
		Monkey\tearDown();
		parent::tearDown();
	}

	public function test_handle_sweep_rebuilds_each_dirty_chunk_in_one_bounded_batch(): void {
		$this->settings->shouldReceive( 'is_sitemap_enabled' )->andReturn( true );
		$this->settings->shouldReceive( 'get_disabled_sitemap_families' )->andReturn( array() );
		$this->storage->shouldReceive( 'is_writable' )->andReturn( true );

		$chunks = array( array( 'id' => '1' ), array( 'id' => '2' ) );
		$this->files->shouldReceive( 'get_dirty_chunks' )->once()->with( SitemapSweeper::BATCH_SIZE, array() )->andReturn( $chunks );
		$this->writer->shouldReceive( 'rebuild' )->twice()->andReturn( true );

		// Partial batch — backlog drained, no follow-up chain.
		Functions\expect( 'as_enqueue_async_action' )->never();

		$this->sweeper->handle_sweep();
	}

	public function test_sweep_passes_disabled_families_to_dirty_queries(): void {
		$this->settings->shouldReceive( 'is_sitemap_enabled' )->andReturn( true );
		$this->settings->shouldReceive( 'get_disabled_sitemap_families' )->andReturn( array( 'vendor_store' ) );
		$this->storage->shouldReceive( 'is_writable' )->andReturn( true );

		$this->files->shouldReceive( 'get_dirty_chunks' )
			->once()
			->with( SitemapSweeper::BATCH_SIZE, array( 'vendor_store' ) )
			->andReturn( array() );

		$this->sweeper->handle_sweep();
	}

	public function test_handle_sweep_chains_follow_up_when_backlog_remains(): void {
		$this->settings->shouldReceive( 'is_sitemap_enabled' )->andReturn( true );
		$this->settings->shouldReceive( 'get_disabled_sitemap_families' )->andReturn( array() );
		$this->storage->shouldReceive( 'is_writable' )->andReturn( true );

		$chunks = array_fill( 0, SitemapSweeper::BATCH_SIZE, array( 'id' => '1' ) );
		$this->files->shouldReceive( 'get_dirty_chunks' )->once()->with( SitemapSweeper::BATCH_SIZE, array() )->andReturn( $chunks );
		$this->writer->shouldReceive( 'rebuild' )->times( SitemapSweeper::BATCH_SIZE )->andReturn( true );
		$this->files->shouldReceive( 'count_dirty' )->once()->with( array() )->andReturn( 3980 );

		Functions\expect( 'as_enqueue_async_action' )
			->once()
			->with( SitemapSweeper::HOOK, array(), SitemapSweeper::GROUP );

		$this->sweeper->handle_sweep();
	}

	public function test_handle_sweep_does_not_chain_on_failed_rebuilds(): void {
		$this->settings->shouldReceive( 'is_sitemap_enabled' )->andReturn( true );
		$this->settings->shouldReceive( 'get_disabled_sitemap_families' )->andReturn( array() );
		$this->storage->shouldReceive( 'is_writable' )->andReturn( true );

		$chunks = array_fill( 0, SitemapSweeper::BATCH_SIZE, array( 'id' => '1' ) );
		$this->files->shouldReceive( 'get_dirty_chunks' )->once()->with( SitemapSweeper::BATCH_SIZE, array() )->andReturn( $chunks );
		$this->writer->shouldReceive( 'rebuild' )->times( SitemapSweeper::BATCH_SIZE )->andReturn( false );

		// Failing writes must wait for the recurring tick, not spin a hot chain.
		Functions\expect( 'as_enqueue_async_action' )->never();

		$this->sweeper->handle_sweep();
	}

	public function test_handle_sweep_bails_when_disabled(): void {
		$this->settings->shouldReceive( 'is_sitemap_enabled' )->andReturn( false );

		$this->files->shouldNotReceive( 'get_dirty_chunks' );

		$this->sweeper->handle_sweep();
	}

	public function test_handle_sweep_bails_when_uploads_not_writable(): void {
		$this->settings->shouldReceive( 'is_sitemap_enabled' )->andReturn( true );
		$this->storage->shouldReceive( 'is_writable' )->andReturn( false );

		// Spec: never fatal, never partially write.
		$this->files->shouldNotReceive( 'get_dirty_chunks' );
		$this->writer->shouldNotReceive( 'rebuild' );

		$this->sweeper->handle_sweep();
	}

	public function test_ensure_recurring_schedules_exactly_once(): void {
		Functions\when( 'is_admin' )->justReturn( true );
		$this->settings->shouldReceive( 'is_sitemap_enabled' )->andReturn( true );

		Functions\expect( 'as_has_scheduled_action' )
			->once()
			->with( SitemapSweeper::HOOK, null, SitemapSweeper::GROUP )
			->andReturn( false );
		Functions\expect( 'as_schedule_recurring_action' )
			->once()
			->with(
				Mockery::type( 'int' ),
				SitemapSweeper::INTERVAL,
				SitemapSweeper::HOOK,
				array(),
				SitemapSweeper::GROUP
			);

		$this->sweeper->ensure_recurring();
	}

	public function test_ensure_recurring_skips_when_already_scheduled(): void {
		Functions\when( 'is_admin' )->justReturn( true );
		$this->settings->shouldReceive( 'is_sitemap_enabled' )->andReturn( true );

		Functions\expect( 'as_has_scheduled_action' )->once()->andReturn( true );
		Functions\expect( 'as_schedule_recurring_action' )->never();

		$this->sweeper->ensure_recurring();
	}

	public function test_ensure_recurring_skips_frontend_requests(): void {
		Functions\when( 'is_admin' )->justReturn( false );
		Functions\when( 'wp_doing_cron' )->justReturn( false );

		Functions\expect( 'as_has_scheduled_action' )->never();
		Functions\expect( 'as_schedule_recurring_action' )->never();

		$this->sweeper->ensure_recurring();
	}

	public function test_ensure_recurring_unschedules_when_disabled(): void {
		Functions\when( 'is_admin' )->justReturn( true );
		// Define the AS function so the function_exists guard passes.
		Functions\when( 'as_schedule_recurring_action' )->justReturn( null );
		$this->settings->shouldReceive( 'is_sitemap_enabled' )->andReturn( false );

		Functions\expect( 'as_has_scheduled_action' )
			->once()
			->with( SitemapSweeper::HOOK, null, SitemapSweeper::GROUP )
			->andReturn( true );
		Functions\expect( 'as_unschedule_all_actions' )
			->once()
			->with( SitemapSweeper::HOOK, array(), SitemapSweeper::GROUP );
		Functions\expect( 'as_schedule_recurring_action' )->never();

		$this->sweeper->ensure_recurring();
	}

	public function test_dispatch_full_regeneration_marks_all_dirty_and_sweeps_now(): void {
		$this->files->shouldReceive( 'mark_all_dirty' )->once();

		Functions\expect( 'as_enqueue_async_action' )
			->once()
			->with( SitemapSweeper::HOOK, array(), SitemapSweeper::GROUP );

		$this->sweeper->dispatch_full_regeneration();
	}

	public function test_init_registers_sweep_and_permalink_rebuild_listeners(): void {
		Functions\when( 'has_action' )->justReturn( false );

		$hook_manager = new HookManager();
		$this->sweeper->init( $hook_manager );

		$names = array_column( $hook_manager->get_registered_hooks(), 'hook' );

		$this->assertContains( SitemapSweeper::HOOK, $names );
		$this->assertContains( 'taseo_permalinks_rebuilt', $names );
		$this->assertContains( 'init', $names );
	}

	public function test_a_changed_slug_marks_the_renamed_and_un_renamed_subtypes_dirty_once(): void {
		// Applied: vendor_store => vendor, page => pages. Now: vendor_store =>
		// auctioneer, page back to its key. Both moved; product never did.
		$this->storage->shouldReceive( 'get_slugs' )->andReturn( array( 'vendor_store' => 'auctioneer' ) );
		Functions\when( 'get_option' )->justReturn( array( 'vendor_store' => 'vendor', 'page' => 'pages' ) );
		$this->files->shouldReceive( 'mark_subtype_dirty' )->once()->with( 'vendor_store' );
		$this->files->shouldReceive( 'mark_subtype_dirty' )->once()->with( 'page' );
		$this->files->shouldReceive( 'get_chunks_for_subtype' )->with( 'vendor_store' )->andReturn( array( array( 'chunk_number' => 1 ), array( 'chunk_number' => 2 ) ) );
		$this->files->shouldReceive( 'get_chunks_for_subtype' )->with( 'page' )->andReturn( array( array( 'chunk_number' => 1 ) ) );
		// The files under the names they were written with go at once.
		$this->storage->shouldReceive( 'delete_by_name' )->once()->with( 'vendor-sitemap-1.xml' );
		$this->storage->shouldReceive( 'delete_by_name' )->once()->with( 'vendor-sitemap-2.xml' );
		$this->storage->shouldReceive( 'delete_by_name' )->once()->with( 'pages-sitemap-1.xml' );
		Functions\expect( 'update_option' )->once()->with( SitemapSweeper::SLUGS_OPTION, array( 'vendor_store' => 'auctioneer' ), false );

		$this->sweeper->apply_slug_changes();
	}

	public function test_an_unchanged_slug_map_marks_nothing(): void {
		$this->storage->shouldReceive( 'get_slugs' )->andReturn( array( 'vendor_store' => 'auctioneer' ) );
		Functions\when( 'get_option' )->justReturn( array( 'vendor_store' => 'auctioneer' ) );
		$this->files->shouldNotReceive( 'mark_subtype_dirty' );
		Functions\expect( 'update_option' )->never();

		$this->sweeper->apply_slug_changes();
	}
}
