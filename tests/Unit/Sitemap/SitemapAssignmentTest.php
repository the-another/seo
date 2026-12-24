<?php
declare(strict_types=1);

namespace TheAnother\Plugin\SEO\Tests\Sitemap;

use Brain\Monkey;
use Brain\Monkey\Actions;
use Brain\Monkey\Filters;
use Brain\Monkey\Functions;
use Mockery;
use Mockery\Adapter\Phpunit\MockeryPHPUnitIntegration;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use TheAnother\Plugin\SEO\Indexable\PostSubtypes;
use TheAnother\Plugin\SEO\Settings\Settings;
use TheAnother\Plugin\SEO\Sitemap\SitemapAssignment;
use TheAnother\Plugin\SEO\Sitemap\SitemapFileRepository;
use TheAnother\Plugin\SEO\Sitemap\SitemapStorage;

#[CoversClass( SitemapAssignment::class )]
class SitemapAssignmentTest extends TestCase {
	use MockeryPHPUnitIntegration;

	private $wpdb;
	private $files;
	private $storage;
	private $settings;
	private $subtypes;
	private SitemapAssignment $assignment;

	protected function setUp(): void {
		parent::setUp();
		Monkey\setUp();

		global $wpdb;
		$wpdb         = Mockery::mock( 'wpdb' );
		$wpdb->prefix = 'wp_';
		$this->wpdb   = $wpdb;

		$this->files    = Mockery::mock( SitemapFileRepository::class );
		$this->storage  = Mockery::mock( SitemapStorage::class );
		$this->settings = Mockery::mock( Settings::class );

		// The inclusion toggle now gates post and term subtypes too, not just
		// families. Tests exercising the toggle itself override this.
		$this->settings->shouldReceive( 'is_sitemap_family_enabled' )->andReturn( true )->byDefault();

		$this->subtypes = Mockery::mock( PostSubtypes::class );

		$this->assignment = new SitemapAssignment( $this->files, $this->storage, $this->settings, $this->subtypes );
	}

	protected function tearDown(): void {
		Monkey\tearDown();
		parent::tearDown();
	}

	/**
	 * Stub the indexable-row lookup handle_* methods start with.
	 */
	private function stub_indexable_row( ?array $row, string $object_type = 'post', string $object_subtype = 'product', int $object_id = 88123 ): void {
		$this->wpdb->shouldReceive( 'prepare' )
			->once()
			->with(
				Mockery::on(
					fn( string $sql ): bool => str_contains( $sql, 'SELECT i.id, i.is_indexable, i.sitemap_file_id' )
						&& str_contains( $sql, 'FROM wp_taseo_indexables' )
				),
				$object_type,
				$object_subtype,
				$object_id
			)
			->andReturn( 'FIND_SQL' );
		$this->wpdb->shouldReceive( 'get_row' )->once()->with( 'FIND_SQL', ARRAY_A )->andReturn( $row );
	}

	public function test_a_row_whose_group_moved_changes_files(): void {
		Filters\expectApplied( 'taseo_sitemap_group' )->andReturn( 'category__farm' );
		$this->settings->shouldReceive( 'is_sitemap_enabled' )->andReturn( true );
		$this->settings->shouldReceive( 'get_sitemap_max_links' )->andReturn( 1000 );
		$this->stub_indexable_row( array( 'id' => '9', 'is_indexable' => '1', 'sitemap_file_id' => '3', 'chunk_subtype' => 'category' ), 'term', 'category', 7 );

		$this->files->shouldReceive( 'release_slot' )->once()->with( 3 )->andReturn( 5 );
		$this->files->shouldReceive( 'find_open_tail_chunk' )->once()->with( 'category__farm', 1000 )->andReturn( array( 'id' => '4' ) );
		$this->files->shouldReceive( 'claim_slot' )->once()->with( 4, 1000 )->andReturn( true );
		$this->wpdb->shouldReceive( 'update' )->twice();

		$this->assignment->handle_indexable_synced( 'term', 'category', 7, false );
	}

	public function test_new_indexable_claims_lowest_open_chunk(): void {
		$this->settings->shouldReceive( 'is_sitemap_enabled' )->andReturn( true );
		$this->settings->shouldReceive( 'get_sitemap_max_links' )->andReturn( 1000 );
		$this->stub_indexable_row( array( 'id' => '9', 'is_indexable' => '1', 'sitemap_file_id' => null ) );

		$this->files->shouldReceive( 'find_open_tail_chunk' )->once()->with( 'product', 1000 )->andReturn( array( 'id' => '3' ) );
		$this->files->shouldReceive( 'claim_slot' )->once()->with( 3, 1000 )->andReturn( true );
		$this->files->shouldNotReceive( 'create_chunk' );

		$this->wpdb->shouldReceive( 'update' )
			->once()
			->with( 'wp_taseo_indexables', array( 'sitemap_file_id' => 3 ), array( 'id' => 9 ) );

		$this->assignment->handle_indexable_synced( 'post', 'product', 88123 );
	}

	public function test_opens_new_chunk_when_every_existing_chunk_is_full(): void {
		$this->settings->shouldReceive( 'is_sitemap_enabled' )->andReturn( true );
		$this->settings->shouldReceive( 'get_sitemap_max_links' )->andReturn( 1000 );
		$this->stub_indexable_row( array( 'id' => '9', 'is_indexable' => '1', 'sitemap_file_id' => null ) );

		$this->files->shouldReceive( 'find_open_tail_chunk' )->once()->andReturn( null );
		$this->files->shouldReceive( 'create_chunk' )->once()->with( 'product' )->andReturn( array( 'id' => '8' ) );

		$this->wpdb->shouldReceive( 'update' )
			->once()
			->with( 'wp_taseo_indexables', array( 'sitemap_file_id' => 8 ), array( 'id' => 9 ) );

		$this->assignment->handle_indexable_synced( 'post', 'product', 88123 );
	}

	public function test_lost_slot_race_reruns_the_search(): void {
		$this->settings->shouldReceive( 'is_sitemap_enabled' )->andReturn( true );
		$this->settings->shouldReceive( 'get_sitemap_max_links' )->andReturn( 1000 );
		$this->stub_indexable_row( array( 'id' => '9', 'is_indexable' => '1', 'sitemap_file_id' => null ) );

		$this->files->shouldReceive( 'find_open_tail_chunk' )
			->twice()
			->andReturn( array( 'id' => '3' ), array( 'id' => '4' ) );
		$this->files->shouldReceive( 'claim_slot' )->once()->with( 3, 1000 )->andReturn( false ); // lost the last slot.
		$this->files->shouldReceive( 'claim_slot' )->once()->with( 4, 1000 )->andReturn( true );

		$this->wpdb->shouldReceive( 'update' )
			->once()
			->with( 'wp_taseo_indexables', array( 'sitemap_file_id' => 4 ), array( 'id' => 9 ) );

		$this->assignment->handle_indexable_synced( 'post', 'product', 88123 );
	}

	public function test_lost_create_race_reruns_the_search(): void {
		$this->settings->shouldReceive( 'is_sitemap_enabled' )->andReturn( true );
		$this->settings->shouldReceive( 'get_sitemap_max_links' )->andReturn( 1000 );
		$this->stub_indexable_row( array( 'id' => '9', 'is_indexable' => '1', 'sitemap_file_id' => null ) );

		$this->files->shouldReceive( 'find_open_tail_chunk' )
			->twice()
			->andReturn( null, array( 'id' => '5' ) ); // second pass sees the race winner's chunk.
		$this->files->shouldReceive( 'create_chunk' )->once()->andReturn( null ); // unique-key race lost.
		$this->files->shouldReceive( 'claim_slot' )->once()->with( 5, 1000 )->andReturn( true );

		$this->wpdb->shouldReceive( 'update' )
			->once()
			->with( 'wp_taseo_indexables', array( 'sitemap_file_id' => 5 ), array( 'id' => 9 ) );

		$this->assignment->handle_indexable_synced( 'post', 'product', 88123 );
	}

	public function test_retry_exhaustion_gives_up_without_assignment(): void {
		$this->settings->shouldReceive( 'is_sitemap_enabled' )->andReturn( true );
		$this->settings->shouldReceive( 'get_sitemap_max_links' )->andReturn( 1000 );
		$this->stub_indexable_row( array( 'id' => '9', 'is_indexable' => '1', 'sitemap_file_id' => null ) );

		$this->files->shouldReceive( 'find_open_tail_chunk' )->times( 5 )->andReturn( array( 'id' => '3' ) );
		$this->files->shouldReceive( 'claim_slot' )->times( 5 )->andReturn( false );

		$this->wpdb->shouldNotReceive( 'update' );

		$this->assignment->handle_indexable_synced( 'post', 'product', 88123 );
	}

	public function test_edit_to_assigned_object_only_marks_chunk_dirty(): void {
		$this->settings->shouldReceive( 'is_sitemap_enabled' )->andReturn( true );
		$this->stub_indexable_row( array( 'id' => '9', 'is_indexable' => '1', 'sitemap_file_id' => '7' ) );

		$this->files->shouldReceive( 'mark_dirty' )->once()->with( 7 );
		$this->files->shouldNotReceive( 'find_open_tail_chunk' );
		$this->files->shouldNotReceive( 'claim_slot' );

		$this->wpdb->shouldNotReceive( 'update' );

		$this->assignment->handle_indexable_synced( 'post', 'product', 88123 );
	}

	public function test_becoming_non_indexable_releases_slot(): void {
		$this->stub_indexable_row( array( 'id' => '9', 'is_indexable' => '0', 'sitemap_file_id' => '7' ) );

		$this->wpdb->shouldReceive( 'update' )
			->once()
			->with( 'wp_taseo_indexables', array( 'sitemap_file_id' => null ), array( 'id' => 9 ) );
		$this->files->shouldReceive( 'release_slot' )->once()->with( 7 )->andReturn( 412 );
		$this->files->shouldNotReceive( 'tombstone_chunk' );
		$this->storage->shouldNotReceive( 'delete' );

		// Releases are never gated on the enabled toggle — counters must stay true.
		$this->settings->shouldNotReceive( 'is_sitemap_enabled' );

		$this->assignment->handle_indexable_synced( 'post', 'product', 88123 );
	}

	public function test_chunk_tombstoned_and_file_deleted_at_zero_links(): void {
		$this->stub_indexable_row( array( 'id' => '9', 'is_indexable' => '0', 'sitemap_file_id' => '7' ) );

		$chunk = array( 'id' => '7', 'object_subtype' => 'product', 'chunk_number' => '7' );

		$this->wpdb->shouldReceive( 'update' )->once();
		$this->files->shouldReceive( 'release_slot' )->once()->with( 7 )->andReturn( 0 );
		$this->files->shouldReceive( 'get' )->once()->with( 7 )->andReturn( $chunk );
		$this->files->shouldReceive( 'tombstone_chunk' )->once()->with( 7 )->andReturn( true );
		$this->storage->shouldReceive( 'delete' )->once()->with( $chunk );

		$this->assignment->handle_indexable_synced( 'post', 'product', 88123 );
	}

	public function test_reclaimed_chunk_is_not_tombstoned_or_unlinked(): void {
		$this->stub_indexable_row( array( 'id' => '9', 'is_indexable' => '0', 'sitemap_file_id' => '7' ) );

		$chunk = array( 'id' => '7', 'object_subtype' => 'product', 'chunk_number' => '7' );

		$this->wpdb->shouldReceive( 'update' )->once();
		$this->files->shouldReceive( 'release_slot' )->once()->with( 7 )->andReturn( 0 );
		$this->files->shouldReceive( 'get' )->once()->with( 7 )->andReturn( $chunk );
		$this->files->shouldReceive( 'tombstone_chunk' )->once()->with( 7 )->andReturn( false );
		$this->storage->shouldNotReceive( 'delete' );

		$this->assignment->handle_indexable_synced( 'post', 'product', 88123 );
	}

	public function test_non_indexable_without_assignment_is_a_noop(): void {
		$this->stub_indexable_row( array( 'id' => '9', 'is_indexable' => '0', 'sitemap_file_id' => null ) );

		$this->files->shouldNotReceive( 'release_slot' );
		$this->wpdb->shouldNotReceive( 'update' );

		$this->assignment->handle_indexable_synced( 'post', 'product', 88123 );
	}

	public function test_system_pages_never_participate(): void {
		$this->wpdb->shouldNotReceive( 'get_row' );

		$this->assignment->handle_indexable_synced( 'system_page', 'home', 0 );
		$this->assignment->handle_indexable_deleting( 'system_page', 'search', 0 );
	}

	public function test_disabled_sitemap_skips_new_assignment(): void {
		$this->settings->shouldReceive( 'is_sitemap_enabled' )->andReturn( false );
		$this->stub_indexable_row( array( 'id' => '9', 'is_indexable' => '1', 'sitemap_file_id' => null ) );

		$this->files->shouldNotReceive( 'find_open_tail_chunk' );
		$this->wpdb->shouldNotReceive( 'update' );

		$this->assignment->handle_indexable_synced( 'post', 'product', 88123 );
	}

	public function test_disabled_sitemap_still_marks_assigned_chunk_dirty_on_edit(): void {
		// Intentionally no shouldReceive() for is_sitemap_enabled(): the
		// mark-dirty-on-edit path must not even consult the toggle. If the
		// code calls it anyway, Mockery errors on the unstubbed call, which
		// fails this test — a stricter check than merely asserting a return
		// value.
		$this->stub_indexable_row( array( 'id' => '9', 'is_indexable' => '1', 'sitemap_file_id' => '7' ) );

		$this->files->shouldReceive( 'mark_dirty' )->once()->with( 7 );

		$this->wpdb->shouldNotReceive( 'update' );

		$this->assignment->handle_indexable_synced( 'post', 'product', 88123 );
	}

	public function test_unchanged_resync_of_an_assigned_row_leaves_the_chunk_clean(): void {
		// A re-sync that moved no synced column renders byte-identically, so
		// dirtying the chunk would rewrite an unchanged file and move its
		// <lastmod> for no reason. Providers that re-push on a schedule make
		// this the common case, not an edge one.
		$this->stub_indexable_row( array( 'id' => '9', 'is_indexable' => '1', 'sitemap_file_id' => '7' ) );

		$this->files->shouldNotReceive( 'mark_dirty' );
		$this->wpdb->shouldNotReceive( 'update' );

		$this->assignment->handle_indexable_synced( 'post', 'product', 88123, false );
	}

	public function test_unchanged_resync_of_an_unassigned_row_still_assigns_it(): void {
		// "Nothing changed" describes the row's columns, not its membership.
		// A row that never got a chunk — an assignment that failed, or a
		// family enabled after the row was written — has to be picked up on
		// the next sync whether or not that sync moved a column.
		$this->settings->shouldReceive( 'is_sitemap_enabled' )->andReturn( true );
		$this->settings->shouldReceive( 'is_sitemap_family_enabled' )->with( 'product' )->andReturn( true );
		$this->settings->shouldReceive( 'get_sitemap_max_links' )->andReturn( 1000 );
		$this->stub_indexable_row( array( 'id' => '9', 'is_indexable' => '1', 'sitemap_file_id' => null ) );

		$this->files->shouldReceive( 'find_open_tail_chunk' )->once()->with( 'product', 1000 )->andReturn( array( 'id' => '3' ) );
		$this->files->shouldReceive( 'claim_slot' )->once()->with( 3, 1000 )->andReturn( true );
		$this->wpdb->shouldReceive( 'update' )->once()->with( 'wp_taseo_indexables', array( 'sitemap_file_id' => 3 ), array( 'id' => 9 ) );

		$this->assignment->handle_indexable_synced( 'post', 'product', 88123, false );
	}

	public function test_unchanged_resync_of_a_row_that_stopped_being_indexable_still_releases(): void {
		// Same reasoning as assignment: a stranded pointer on a row that is
		// no longer indexable means an earlier release did not happen, and
		// leaving it would over-count the chunk forever.
		$this->stub_indexable_row( array( 'id' => '9', 'is_indexable' => '0', 'sitemap_file_id' => '7' ) );

		$this->files->shouldReceive( 'release_slot' )->once()->with( 7 )->andReturn( 4 );
		$this->wpdb->shouldReceive( 'update' )->once()->with( 'wp_taseo_indexables', array( 'sitemap_file_id' => null ), array( 'id' => 9 ) );

		$this->assignment->handle_indexable_synced( 'post', 'product', 88123, false );
	}

	public function test_deleting_handler_releases_while_pointer_still_readable(): void {
		$this->stub_indexable_row( array( 'id' => '9', 'is_indexable' => '1', 'sitemap_file_id' => '7' ) );

		$this->wpdb->shouldReceive( 'update' )
			->once()
			->with( 'wp_taseo_indexables', array( 'sitemap_file_id' => null ), array( 'id' => 9 ) );
		$this->files->shouldReceive( 'release_slot' )->once()->with( 7 )->andReturn( 412 );

		$this->assignment->handle_indexable_deleting( 'post', 'product', 88123 );
	}

	public function test_custom_page_rows_are_assigned_when_family_enabled(): void {
		$this->settings->shouldReceive( 'is_sitemap_enabled' )->andReturn( true );
		$this->settings->shouldReceive( 'is_sitemap_family_enabled' )->with( 'vendor_store' )->andReturn( true );
		$this->settings->shouldReceive( 'get_sitemap_max_links' )->andReturn( 1000 );
		$this->stub_indexable_row( array( 'id' => '9', 'is_indexable' => '1', 'sitemap_file_id' => null ), 'custom_page', 'vendor_store', 501 );

		$this->files->shouldReceive( 'find_open_tail_chunk' )->once()->with( 'vendor_store', 1000 )->andReturn( array( 'id' => '3' ) );
		$this->files->shouldReceive( 'claim_slot' )->once()->with( 3, 1000 )->andReturn( true );
		$this->wpdb->shouldReceive( 'update' )->once();

		$this->assignment->handle_indexable_synced( 'custom_page', 'vendor_store', 501 );
	}

	public function test_disabled_family_blocks_new_assignment(): void {
		$this->settings->shouldReceive( 'is_sitemap_enabled' )->andReturn( true );
		$this->settings->shouldReceive( 'is_sitemap_family_enabled' )->with( 'vendor_store' )->andReturn( false );
		$this->stub_indexable_row( array( 'id' => '9', 'is_indexable' => '1', 'sitemap_file_id' => null ), 'custom_page', 'vendor_store', 501 );

		$this->files->shouldNotReceive( 'find_open_tail_chunk' );

		$this->assignment->handle_indexable_synced( 'custom_page', 'vendor_store', 501 );
	}

	public function test_disabled_family_still_releases_on_unindexable(): void {
		$this->stub_indexable_row( array( 'id' => '9', 'is_indexable' => '0', 'sitemap_file_id' => '3' ), 'custom_page', 'vendor_store', 501 );

		$this->wpdb->shouldReceive( 'update' )->once(); // pointer cleared
		$this->files->shouldReceive( 'release_slot' )->once()->with( 3 )->andReturn( 5 );

		$this->assignment->handle_indexable_synced( 'custom_page', 'vendor_store', 501 );
	}

	public function test_system_page_rows_are_still_ignored(): void {
		// No row lookup, no chunk work.
		$this->wpdb->shouldNotReceive( 'get_row' );

		$this->assignment->handle_indexable_synced( 'system_page', 'search', 0 );
		$this->assignment->handle_indexable_deleting( 'system_page', 'search', 0 );
	}

	public function test_family_disabled_deletes_files_and_suspends_chunks(): void {
		$chunk_a = array( 'id' => '1', 'object_subtype' => 'vendor_store', 'chunk_number' => '1' );
		$chunk_b = array( 'id' => '2', 'object_subtype' => 'vendor_store', 'chunk_number' => '2' );

		$this->files->shouldReceive( 'get_chunks_for_subtype' )->once()->with( 'vendor_store' )->andReturn( array( $chunk_a, $chunk_b ) );
		$this->storage->shouldReceive( 'delete' )->once()->with( $chunk_a );
		$this->storage->shouldReceive( 'delete' )->once()->with( $chunk_b );
		$this->files->shouldReceive( 'suspend_subtype_chunks' )->once()->with( 'vendor_store' );

		$this->assignment->handle_family_disabled( 'vendor_store' );
	}

	public function test_family_enabled_enqueues_sweep_and_assign_jobs(): void {
		$enqueued = array();
		Monkey\Functions\when( 'as_enqueue_async_action' )->alias(
			function ( string $hook, array $args = array(), string $group = '' ) use ( &$enqueued ): int {
				$enqueued[] = array( $hook, $args, $group );
				return 1;
			}
		);

		$this->assignment->handle_family_enabled( 'vendor_store' );

		$this->assertSame(
			array(
				array( 'taseo_sitemap_sweep', array(), 'taseo' ),
				array( 'taseo_sitemap_assign_family', array( 'family' => 'vendor_store' ), 'taseo' ),
			),
			$enqueued
		);
	}

	public function test_assign_family_batch_assigns_unassigned_rows_and_chains_on_full_batch(): void {
		$this->settings->shouldReceive( 'is_sitemap_enabled' )->andReturn( true );
		$this->settings->shouldReceive( 'is_sitemap_family_enabled' )->with( 'vendor_store' )->andReturn( true );
		$this->settings->shouldReceive( 'get_sitemap_max_links' )->andReturn( 1000 );

		// A full batch of 200 IDs.
		$ids = array();
		for ( $i = 1; $i <= 200; $i++ ) {
			$ids[] = array(
				'id'          => (string) $i,
				'object_type' => 'custom_page',
				'object_id'   => (string) $i,
			);
		}

		$this->wpdb->shouldReceive( 'prepare' )
			->once()
			->with(
				Mockery::on(
					fn( string $sql ): bool => str_contains( $sql, 'object_type IN (%s,%s,%s)' )
						&& str_contains( $sql, 'sitemap_file_id IS NULL' )
						&& str_contains( $sql, 'is_indexable = 1' )
						&& str_contains( $sql, 'id > %d' )
				),
				array( 'post', 'term', 'custom_page', 'vendor_store', 0, 200 )
			)
			->andReturn( 'BATCH_SQL' );
		$this->wpdb->shouldReceive( 'get_results' )->once()->with( 'BATCH_SQL', ARRAY_A )->andReturn( $ids );

		// Every row goes through the claim loop.
		$this->files->shouldReceive( 'find_open_tail_chunk' )->times( 200 )->andReturn( array( 'id' => '3' ) );
		$this->files->shouldReceive( 'claim_slot' )->times( 200 )->andReturn( true );
		$this->wpdb->shouldReceive( 'update' )->times( 200 );

		$chained = false;
		Monkey\Functions\when( 'as_enqueue_async_action' )->alias(
			function ( string $hook, array $args ) use ( &$chained ): int {
				$chained = $args;
				return 1;
			}
		);

		$this->assignment->assign_family_batch( 'vendor_store' );

		// The next job continues after the last row, never from the start.
		$this->assertSame( array( 'family' => 'vendor_store', 'after' => 200 ), $chained );
	}

	public function test_assign_family_batch_noops_when_family_disabled(): void {
		$this->settings->shouldReceive( 'is_sitemap_enabled' )->andReturn( true );
		$this->settings->shouldReceive( 'is_sitemap_family_enabled' )->with( 'vendor_store' )->andReturn( false );

		$this->wpdb->shouldNotReceive( 'get_results' );

		$this->assignment->assign_family_batch( 'vendor_store' );
	}

	public function test_assign_family_action_unwraps_legacy_array_args(): void {
		$this->settings->shouldReceive( 'is_sitemap_enabled' )->andReturn( false );

		// Reaching the enabled check without erroring proves the unwrap.
		$this->assignment->handle_assign_family_action( array( 'family' => 'vendor_store' ) );
		$this->assignment->handle_assign_family_action( 'vendor_store' );
		$this->addToAssertionCount( 1 );
	}

	public function test_excluded_post_leaves_its_chunk(): void {
		Filters\expectApplied( 'taseo_sitemap_excluded_post_ids' )->once()->with( array(), array( 88123 ), 'product' )->andReturn( array( '88123' ) );
		$this->stub_indexable_row( array( 'id' => '9', 'is_indexable' => '1', 'sitemap_file_id' => '7' ) );

		$this->wpdb->shouldReceive( 'update' )
			->once()
			->with( 'wp_taseo_indexables', array( 'sitemap_file_id' => null ), array( 'id' => 9 ) );
		$this->files->shouldReceive( 'release_slot' )->once()->with( 7 )->andReturn( 4 );
		$this->files->shouldNotReceive( 'mark_dirty' );

		$this->assignment->handle_indexable_synced( 'post', 'product', 88123 );
	}

	public function test_excluded_unassigned_post_is_not_assigned(): void {
		Filters\expectApplied( 'taseo_sitemap_excluded_post_ids' )->once()->andReturn( array( 88123 ) );
		$this->stub_indexable_row( array( 'id' => '9', 'is_indexable' => '1', 'sitemap_file_id' => null ) );

		$this->files->shouldNotReceive( 'find_open_tail_chunk' );
		$this->wpdb->shouldNotReceive( 'update' );

		$this->assignment->handle_indexable_synced( 'post', 'product', 88123 );
	}

	public function test_unusable_exclusion_answers_exclude_nothing(): void {
		foreach ( array( null, true, array( 5, array( 88123 ) ) ) as $answer ) {
			Filters\expectApplied( 'taseo_sitemap_excluded_post_ids' )->once()->andReturn( $answer );
			$this->stub_indexable_row( array( 'id' => '9', 'is_indexable' => '1', 'sitemap_file_id' => '7' ) );
			$this->files->shouldReceive( 'mark_dirty' )->once()->with( 7 );

			$this->assignment->handle_indexable_synced( 'post', 'product', 88123 );
		}
	}

	public function test_terms_and_family_urls_are_never_asked_about(): void {
		Filters\expectApplied( 'taseo_sitemap_excluded_post_ids' )->never();
		$this->stub_indexable_row( array( 'id' => '9', 'is_indexable' => '1', 'sitemap_file_id' => '7' ), 'term', 'category', 7 );
		$this->files->shouldReceive( 'mark_dirty' )->once()->with( 7 );

		$this->assignment->handle_indexable_synced( 'term', 'category', 7 );
	}

	/**
	 * Make has_filter() true; Brain Monkey's expectations answer the filter.
	 */
	private function stub_batch_posts( array $subtypes ): void {
		add_filter( 'taseo_sitemap_excluded_post_ids', '__return_empty_array' );
		Functions\expect( '_prime_post_caches' )->once()->with( array_keys( $subtypes ) );
		Functions\when( 'get_post' )->alias(
			static function ( int $id ): \WP_Post {
				$post     = Mockery::mock( 'WP_Post' );
				$post->ID = $id;

				return $post;
			}
		);
		$this->subtypes->shouldReceive( 'resolve' )->andReturnUsing( static fn( \WP_Post $post ): string => $subtypes[ $post->ID ] );
	}

	public function test_a_backfill_batch_asks_once_per_family(): void {
		$this->stub_batch_posts( array( 1 => 'item', 2 => 'item', 3 => 'auction' ) );
		Filters\expectApplied( 'taseo_sitemap_excluded_post_ids' )->once()->with( array(), array( 1, 2 ), 'item' )->andReturn( array( 2 ) );
		Filters\expectApplied( 'taseo_sitemap_excluded_post_ids' )->once()->with( array(), array( 3 ), 'auction' )->andReturn( array() );

		$this->assignment->prime_exclusions( array( 1, 2, 3 ) );

		// 1 stays, 2 leaves, 3 stays; none of them asks again.
		$this->stub_indexable_row( array( 'id' => '11', 'is_indexable' => '1', 'sitemap_file_id' => '7' ), 'post', 'item', 1 );
		$this->stub_indexable_row( array( 'id' => '12', 'is_indexable' => '1', 'sitemap_file_id' => '7' ), 'post', 'item', 2 );
		$this->stub_indexable_row( array( 'id' => '13', 'is_indexable' => '1', 'sitemap_file_id' => '8' ), 'post', 'auction', 3 );
		$this->files->shouldReceive( 'release_slot' )->once()->with( 7 )->andReturn( 4 );
		$this->wpdb->shouldReceive( 'update' )->once()->with( 'wp_taseo_indexables', array( 'sitemap_file_id' => null ), array( 'id' => 12 ) );

		$this->assignment->handle_indexable_synced( 'post', 'item', 1, false );
		$this->assignment->handle_indexable_synced( 'post', 'item', 2, false );
		$this->assignment->handle_indexable_synced( 'post', 'auction', 3, false );
	}

	public function test_batch_answers_are_forgotten_after_the_batch(): void {
		$this->stub_batch_posts( array( 1 => 'item' ) );
		Filters\expectApplied( 'taseo_sitemap_excluded_post_ids' )->twice()->andReturn( array( 1 ), array() );

		$this->assignment->prime_exclusions( array( 1 ) );
		$this->assignment->clear_primed_exclusions();

		$this->stub_indexable_row( array( 'id' => '11', 'is_indexable' => '1', 'sitemap_file_id' => '7' ), 'post', 'item', 1 );
		$this->files->shouldNotReceive( 'release_slot' );

		$this->assignment->handle_indexable_synced( 'post', 'item', 1, false );
	}

	public function test_a_backfill_batch_loads_nothing_when_nothing_filters(): void {
		Functions\expect( '_prime_post_caches' )->never();
		$this->subtypes->shouldNotReceive( 'resolve' );

		$this->assignment->prime_exclusions( array( 1, 2 ) );
	}

	public function test_assign_family_batch_steps_over_excluded_posts(): void {
		$this->settings->shouldReceive( 'is_sitemap_enabled' )->andReturn( true );
		$this->settings->shouldReceive( 'get_sitemap_max_links' )->andReturn( 1000 );

		$rows = array();
		for ( $i = 1; $i <= 200; $i++ ) {
			$rows[] = array( 'id' => (string) ( 1000 + $i ), 'object_type' => 'post', 'object_id' => (string) $i );
		}

		$this->wpdb->shouldReceive( 'prepare' )->once()->with( Mockery::any(), array( 'post', 'term', 'custom_page', 'product', 1000, 200 ) )->andReturn( 'BATCH_SQL' );
		$this->wpdb->shouldReceive( 'get_results' )->once()->with( 'BATCH_SQL', ARRAY_A )->andReturn( $rows );
		Filters\expectApplied( 'taseo_sitemap_excluded_post_ids' )->once()->with( array(), range( 1, 200 ), 'product' )->andReturn( range( 1, 200 ) );

		$this->files->shouldNotReceive( 'find_open_tail_chunk' );
		$this->wpdb->shouldNotReceive( 'update' );
		Functions\expect( 'as_enqueue_async_action' )->once()->with( 'taseo_sitemap_assign_family', array( 'family' => 'product', 'after' => 1200 ), 'taseo' );

		$this->assignment->handle_assign_family_action( 'product', 1000 );
	}

	/**
	 * Stub recheck_posts()'s row lookup.
	 */
	private function stub_recheck_rows( array $post_ids, array $rows ): void {
		$this->wpdb->shouldReceive( 'prepare' )
			->once()
			->with( Mockery::on( fn( string $sql ): bool => str_contains( $sql, "object_type = 'post' AND object_id IN (" ) && str_contains( $sql, 'is_indexable = 1' ) ), $post_ids )
			->andReturn( 'RECHECK_SQL' );
		$this->wpdb->shouldReceive( 'get_results' )->once()->with( 'RECHECK_SQL', ARRAY_A )->andReturn( $rows );
	}

	public function test_recheck_releases_excluded_posts_per_chunk_and_reassigns_the_rest(): void {
		$this->settings->shouldReceive( 'is_sitemap_enabled' )->andReturn( true );
		$this->settings->shouldReceive( 'get_sitemap_max_links' )->andReturn( 1000 );
		Actions\expectDone( 'taseo_indexable_synced' )->never();
		Actions\expectDone( 'taseo_indexable_deleting' )->never();

		$this->stub_recheck_rows(
			array( 1, 2, 3, 4, 5 ),
			array(
				array( 'id' => '11', 'object_subtype' => 'item', 'object_id' => '1', 'sitemap_file_id' => '7' ),
				array( 'id' => '12', 'object_subtype' => 'item', 'object_id' => '2', 'sitemap_file_id' => '7' ),
				array( 'id' => '13', 'object_subtype' => 'item', 'object_id' => '3', 'sitemap_file_id' => null ), // Relisted.
				array( 'id' => '14', 'object_subtype' => 'item', 'object_id' => '4', 'sitemap_file_id' => '7' ), // Untouched.
				array( 'id' => '15', 'object_subtype' => 'item', 'object_id' => '5', 'sitemap_file_id' => null ), // Already out.
			)
		);
		Filters\expectApplied( 'taseo_sitemap_excluded_post_ids' )->once()->with( array(), array( 1, 2, 3, 4, 5 ), 'item' )->andReturn( array( 1, 2, 5 ) );

		$this->files->shouldReceive( 'find_open_tail_chunk' )->once()->with( 'item', 1000 )->andReturn( array( 'id' => '9' ) );
		$this->files->shouldReceive( 'claim_slot' )->once()->with( 9, 1000 )->andReturn( true );
		$this->wpdb->shouldReceive( 'update' )->once()->with( 'wp_taseo_indexables', array( 'sitemap_file_id' => 9 ), array( 'id' => 13 ) );

		$this->wpdb->shouldReceive( 'prepare' )
			->once()
			->with( Mockery::on( fn( string $sql ): bool => str_contains( $sql, 'SET sitemap_file_id = NULL WHERE id IN (%d,%d) AND sitemap_file_id = %d' ) ), array( 11, 12, 7 ) )
			->andReturn( 'RELEASE_SQL' );
		$this->wpdb->shouldReceive( 'query' )->once()->with( 'RELEASE_SQL' )->andReturn( 2 );
		$this->files->shouldReceive( 'release_slots' )->once()->with( 7, 2 )->andReturn( 40 );

		$this->assignment->recheck_posts( array( '1', 2, 2, 0, 3, 4, 5 ) );
	}

	public function test_recheck_retires_a_chunk_it_emptied(): void {
		$this->settings->shouldReceive( 'is_sitemap_enabled' )->andReturn( false );
		$this->stub_recheck_rows( array( 1 ), array( array( 'id' => '11', 'object_subtype' => 'item', 'object_id' => '1', 'sitemap_file_id' => '7' ) ) );
		Filters\expectApplied( 'taseo_sitemap_excluded_post_ids' )->once()->andReturn( array( 1 ) );

		$chunk = array( 'id' => '7', 'object_subtype' => 'item', 'chunk_number' => '1' );
		$this->wpdb->shouldReceive( 'prepare' )->once()->andReturn( 'RELEASE_SQL' );
		$this->wpdb->shouldReceive( 'query' )->once()->andReturn( 1 );
		$this->files->shouldReceive( 'release_slots' )->once()->with( 7, 1 )->andReturn( 0 );
		$this->files->shouldReceive( 'get' )->once()->with( 7 )->andReturn( $chunk );
		$this->files->shouldReceive( 'tombstone_chunk' )->once()->with( 7 )->andReturn( true );
		$this->storage->shouldReceive( 'delete' )->once()->with( $chunk );

		$this->assignment->recheck_posts( array( 1 ) );
	}

	public function test_recheck_does_not_give_back_slots_another_process_released(): void {
		$this->settings->shouldReceive( 'is_sitemap_enabled' )->andReturn( true );
		$this->stub_recheck_rows( array( 1 ), array( array( 'id' => '11', 'object_subtype' => 'item', 'object_id' => '1', 'sitemap_file_id' => '7' ) ) );
		Filters\expectApplied( 'taseo_sitemap_excluded_post_ids' )->once()->andReturn( array( 1 ) );
		$this->wpdb->shouldReceive( 'prepare' )->once()->andReturn( 'RELEASE_SQL' );
		$this->wpdb->shouldReceive( 'query' )->once()->andReturn( 0 );
		$this->files->shouldNotReceive( 'release_slots' );

		$this->assignment->recheck_posts( array( 1 ) );
	}

	public function test_recheck_of_nothing_queries_nothing(): void {
		$this->wpdb->shouldNotReceive( 'get_results' );

		$this->assignment->recheck_posts( array() );
		$this->assignment->recheck_posts( array( 0, 'x' ) );
	}
}
