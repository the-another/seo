<?php
declare(strict_types=1);

namespace TheAnother\Plugin\SEO\Tests\Indexable;

use Brain\Monkey;
use Brain\Monkey\Actions;
use Brain\Monkey\Functions;
use Mockery;
use Mockery\Adapter\Phpunit\MockeryPHPUnitIntegration;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use TheAnother\Plugin\SEO\HookManager;
use TheAnother\Plugin\SEO\Indexable\IndexableBackfill;
use TheAnother\Plugin\SEO\Indexable\IndexableSync;
use TheAnother\Plugin\SEO\Settings\Settings;
use TheAnother\Plugin\SEO\Sitemap\SitemapSweeper;

/**
 * The backfill runs one chain per data type (scope): posts and terms, each
 * with its own hook, saved position, self-heal and progress.
 *
 * Options and the Action Scheduler queue are faked in memory, so the tests
 * assert on the state a call leaves behind rather than on call order.
 */
#[CoversClass( IndexableBackfill::class )]
class IndexableBackfillTest extends TestCase {
	use MockeryPHPUnitIntegration;

	private $sync;
	private $settings;
	private $wpdb;
	private IndexableBackfill $backfill;

	/** @var array<string, mixed> In-memory options. */
	private array $options = array();

	/** @var array<string, bool> Hooks with a pending or running action. */
	private array $queued = array();

	/** @var array<int, array{0: string, 1: array<string, string>}> Enqueued (hook, args). */
	private array $enqueued = array();

	/** @var array<int, string> Object-cache deletes, as group:key. */
	private array $cache_deletes = array();

	protected function setUp(): void {
		parent::setUp();
		Monkey\setUp();

		global $wpdb;
		$wpdb                = Mockery::mock( 'wpdb' );
		$wpdb->prefix        = 'wp_';
		$wpdb->posts         = 'wp_posts';
		$wpdb->terms         = 'wp_terms';
		$wpdb->term_taxonomy = 'wp_term_taxonomy';
		$this->wpdb          = $wpdb;
		$this->wpdb->shouldReceive( 'prepare' )->andReturnUsing( static fn( string $sql, ...$args ): array => array( $sql, $args ) )->byDefault();

		$this->sync     = Mockery::mock( IndexableSync::class );
		$this->settings = Mockery::mock( Settings::class );
		$this->settings->shouldReceive( 'get_enabled_post_types' )->andReturn( array( 'post', 'product' ) )->byDefault();
		$this->settings->shouldReceive( 'get_enabled_taxonomies' )->andReturn( array( 'category' ) )->byDefault();

		$this->options  = array();
		$this->queued   = array();
		$this->enqueued = array();

		Functions\when( 'get_option' )->alias( fn( string $name, $default = false ) => $this->options[ $name ] ?? $default );
		Functions\when( 'update_option' )->alias(
			function ( string $name, $value ): bool {
				$this->options[ $name ] = $value;

				return true;
			}
		);
		Functions\when( 'delete_option' )->alias(
			function ( string $name ): bool {
				unset( $this->options[ $name ] );

				return true;
			}
		);
		Functions\when( 'as_has_scheduled_action' )->alias( fn( string $hook ): bool => $this->queued[ $hook ] ?? false );
		Functions\when( 'as_enqueue_async_action' )->alias(
			function ( string $hook, array $args, string $group ): int {
				TestCase::assertSame( IndexableBackfill::GROUP, $group );
				$this->enqueued[]      = array( $hook, $args );
				$this->queued[ $hook ] = true; // A pending action counts as scheduled, as in Action Scheduler.

				return count( $this->enqueued );
			}
		);

		$this->cache_deletes = array();
		Functions\when( 'wp_cache_delete' )->alias(
			function ( string $key, string $group ): bool {
				$this->cache_deletes[] = $group . ':' . $key;

				return true;
			}
		);

		$this->backfill = new IndexableBackfill( $this->sync, $this->settings );
	}

	protected function tearDown(): void {
		Monkey\tearDown();
		parent::tearDown();
	}

	/**
	 * A backfill whose clock returns the given readings in turn (the last one
	 * repeats), for driving the per-batch time budget.
	 *
	 * @param array<int, float> $readings Clock readings in seconds.
	 */
	private function backfill_with_clock( array $readings ): IndexableBackfill {
		return new IndexableBackfill(
			$this->sync,
			$this->settings,
			static function () use ( &$readings ): float {
				return count( $readings ) > 1 ? array_shift( $readings ) : $readings[0];
			}
		);
	}

	/**
	 * Term rows as the terms slice query returns them.
	 *
	 * @param array<int, int> $ids Term IDs.
	 * @return array<int, object>
	 */
	private static function term_rows( array $ids ): array {
		return array_map( static fn( int $id ): object => (object) array( 'term_id' => (string) $id, 'taxonomy' => 'category' ), $ids );
	}

	// ---------------------------------------------------------------------
	// Wiring.
	// ---------------------------------------------------------------------

	public function test_init_hooks_both_chains_the_legacy_hook_and_heal(): void {
		$hooks = Mockery::mock( HookManager::class );
		$hooks->shouldReceive( 'register_action' )->once()->with( IndexableBackfill::POSTS_HOOK, array( $this->backfill, 'handle_posts_action' ) );
		$hooks->shouldReceive( 'register_action' )->once()->with( IndexableBackfill::TERMS_HOOK, array( $this->backfill, 'handle_terms_action' ) );
		$hooks->shouldReceive( 'register_action' )->once()->with( IndexableBackfill::HOOK, array( $this->backfill, 'handle_legacy_action' ) );

		foreach ( array( 'action_scheduler_failed_action', 'action_scheduler_failed_execution', 'action_scheduler_unexpected_shutdown', SitemapSweeper::HOOK ) as $hook ) {
			$hooks->shouldReceive( 'register_action' )->once()->with( $hook, array( $this->backfill, 'heal' ) );
		}

		$this->backfill->init( $hooks );
	}

	// ---------------------------------------------------------------------
	// dispatch().
	// ---------------------------------------------------------------------

	public function test_dispatch_starts_both_chains_side_by_side(): void {
		$results = $this->backfill->dispatch( 'full' );

		$this->assertSame(
			array(
				'posts' => IndexableBackfill::DISPATCH_STARTED,
				'terms' => IndexableBackfill::DISPATCH_STARTED,
			),
			$results
		);
		$this->assertSame( array( 'last_id' => 0, 'mode' => 'full' ), $this->options[ IndexableBackfill::POSTS_PROGRESS_OPTION ] );
		$this->assertSame( array( 'last_id' => 0, 'mode' => 'full' ), $this->options[ IndexableBackfill::TERMS_PROGRESS_OPTION ] );
		$this->assertSame(
			array(
				array( IndexableBackfill::POSTS_HOOK, array( 'mode' => 'full' ) ),
				array( IndexableBackfill::TERMS_HOOK, array( 'mode' => 'full' ) ),
			),
			$this->enqueued
		);
	}

	public function test_dispatch_of_one_scope_leaves_the_other_alone(): void {
		$this->options[ IndexableBackfill::POSTS_PROGRESS_OPTION ] = array( 'last_id' => 900, 'mode' => 'full' );

		$results = $this->backfill->dispatch( 'full', false, array( IndexableBackfill::SCOPE_TERMS ) );

		$this->assertSame( array( 'terms' => IndexableBackfill::DISPATCH_STARTED ), $results );
		$this->assertSame( array( 'last_id' => 900, 'mode' => 'full' ), $this->options[ IndexableBackfill::POSTS_PROGRESS_OPTION ] );
		$this->assertSame( array( array( IndexableBackfill::TERMS_HOOK, array( 'mode' => 'full' ) ) ), $this->enqueued );
	}

	public function test_dispatch_reports_a_live_scope_as_queued_and_starts_the_other(): void {
		$this->queued[ IndexableBackfill::POSTS_HOOK ] = true;

		$results = $this->backfill->dispatch( 'full', true );

		$this->assertSame( IndexableBackfill::DISPATCH_QUEUED, $results['posts'] );
		$this->assertSame( IndexableBackfill::DISPATCH_STARTED, $results['terms'] );
		$this->assertSame( array( array( IndexableBackfill::TERMS_HOOK, array( 'mode' => 'full' ) ) ), $this->enqueued );
	}

	public function test_dispatch_resume_continues_a_saved_scope_of_the_same_mode_and_clears_its_heal_cap(): void {
		$this->options[ IndexableBackfill::POSTS_PROGRESS_OPTION ] = array(
			'last_id'       => 19015,
			'mode'          => 'permalink',
			'heal_position' => 'posts:19015',
			'heals'         => IndexableBackfill::MAX_HEALS,
		);

		$results = $this->backfill->dispatch( 'permalink', true );

		$this->assertSame( IndexableBackfill::DISPATCH_RESUMED, $results['posts'] );
		$this->assertSame( IndexableBackfill::DISPATCH_STARTED, $results['terms'] );
		$this->assertSame( array( 'last_id' => 19015, 'mode' => 'permalink' ), $this->options[ IndexableBackfill::POSTS_PROGRESS_OPTION ] );
	}

	public function test_dispatch_resume_restarts_a_saved_scope_of_another_mode(): void {
		// A saved full chain does not owe the permalink completion event, so
		// a permalink request cannot pick it up half way.
		$this->options[ IndexableBackfill::POSTS_PROGRESS_OPTION ] = array( 'last_id' => 800, 'mode' => 'full' );

		$results = $this->backfill->dispatch( 'permalink', true, array( IndexableBackfill::SCOPE_POSTS ) );

		$this->assertSame( array( 'posts' => IndexableBackfill::DISPATCH_STARTED ), $results );
		$this->assertSame( array( 'last_id' => 0, 'mode' => 'permalink' ), $this->options[ IndexableBackfill::POSTS_PROGRESS_OPTION ] );
	}

	public function test_dispatch_without_resume_restarts_over_saved_progress(): void {
		$this->options[ IndexableBackfill::TERMS_PROGRESS_OPTION ] = array( 'last_id' => 40, 'mode' => 'full' );

		$this->backfill->dispatch( 'full', false, array( IndexableBackfill::SCOPE_TERMS ) );

		$this->assertSame( array( 'last_id' => 0, 'mode' => 'full' ), $this->options[ IndexableBackfill::TERMS_PROGRESS_OPTION ] );
	}

	public function test_dispatch_ignores_unknown_scopes(): void {
		$this->assertSame( array(), $this->backfill->dispatch( 'full', false, array( 'media' ) ) );
		$this->assertSame( array(), $this->enqueued );
	}

	// ---------------------------------------------------------------------
	// Batches.
	// ---------------------------------------------------------------------

	public function test_full_posts_batch_syncs_each_id_and_reenqueues_the_posts_chain(): void {
		$this->options[ IndexableBackfill::POSTS_PROGRESS_OPTION ] = array( 'last_id' => 0, 'mode' => 'full' );

		$ids = range( 1, IndexableBackfill::BATCH_SIZE );
		$this->wpdb->shouldReceive( 'get_col' )->once()->andReturn( array_map( 'strval', $ids ) );
		$this->sync->shouldReceive( 'sync_post' )->times( IndexableBackfill::BATCH_SIZE );

		$this->backfill->process_batch( IndexableBackfill::SCOPE_POSTS, 'full' );

		$this->assertSame( array( 'last_id' => IndexableBackfill::BATCH_SIZE, 'mode' => 'full' ), $this->options[ IndexableBackfill::POSTS_PROGRESS_OPTION ] );
		$this->assertSame( array( array( IndexableBackfill::POSTS_HOOK, array( 'mode' => 'full' ) ) ), $this->enqueued );
	}

	public function test_short_posts_batch_finishes_the_posts_chain_only(): void {
		// Before 1.8.0 a short posts slice flipped the chain to terms; now the
		// posts chain simply ends and the terms chain is untouched.
		$this->options[ IndexableBackfill::POSTS_PROGRESS_OPTION ] = array( 'last_id' => 5000, 'mode' => 'full' );
		$this->options[ IndexableBackfill::TERMS_PROGRESS_OPTION ] = array( 'last_id' => 30, 'mode' => 'full' );

		$this->wpdb->shouldReceive( 'get_col' )->once()->andReturn( array( '5001', '5002' ) );
		$this->sync->shouldReceive( 'sync_post' )->twice();

		$this->backfill->process_batch( IndexableBackfill::SCOPE_POSTS, 'full' );

		$this->assertArrayNotHasKey( IndexableBackfill::POSTS_PROGRESS_OPTION, $this->options );
		$this->assertSame( array( 'last_id' => 30, 'mode' => 'full' ), $this->options[ IndexableBackfill::TERMS_PROGRESS_OPTION ] );
		$this->assertSame( array(), $this->enqueued );
	}

	public function test_terms_batch_syncs_term_ids_with_taxonomy_and_finishes_on_a_short_slice(): void {
		$this->options[ IndexableBackfill::TERMS_PROGRESS_OPTION ] = array( 'last_id' => 0, 'mode' => 'full' );

		$this->wpdb->shouldReceive( 'get_results' )->once()->andReturn( self::term_rows( array( 10, 11 ) ) );
		$this->sync->shouldReceive( 'sync_term' )->once()->with( 10, 'category' );
		$this->sync->shouldReceive( 'sync_term' )->once()->with( 11, 'category' );

		$this->backfill->process_batch( IndexableBackfill::SCOPE_TERMS, 'full' );

		$this->assertArrayNotHasKey( IndexableBackfill::TERMS_PROGRESS_OPTION, $this->options );
	}

	public function test_full_terms_batch_saves_the_last_term_id_and_reenqueues_the_terms_chain(): void {
		$this->options[ IndexableBackfill::TERMS_PROGRESS_OPTION ] = array( 'last_id' => 0, 'mode' => 'full' );

		$this->wpdb->shouldReceive( 'get_results' )->once()->andReturn( self::term_rows( range( 1, IndexableBackfill::BATCH_SIZE ) ) );
		$this->sync->shouldReceive( 'sync_term' )->times( IndexableBackfill::BATCH_SIZE );

		$this->backfill->process_batch( IndexableBackfill::SCOPE_TERMS, 'full' );

		$this->assertSame( IndexableBackfill::BATCH_SIZE, $this->options[ IndexableBackfill::TERMS_PROGRESS_OPTION ]['last_id'] );
		$this->assertSame( array( array( IndexableBackfill::TERMS_HOOK, array( 'mode' => 'full' ) ) ), $this->enqueued );
	}

	public function test_process_batch_without_saved_state_is_a_noop(): void {
		$this->wpdb->shouldNotReceive( 'get_col' );

		$this->backfill->process_batch( IndexableBackfill::SCOPE_POSTS, 'full' );

		$this->assertSame( array(), $this->enqueued );
	}

	public function test_handlers_survive_action_scheduler_named_arg_dispatch(): void {
		// Action Scheduler dispatches via call_user_func_array( $callback, array( 'mode' => 'full' ) ),
		// which PHP 8 binds as named args. No state, so each handler is a no-op.
		call_user_func_array( array( $this->backfill, 'handle_posts_action' ), array( 'mode' => 'full' ) );
		call_user_func_array( array( $this->backfill, 'handle_terms_action' ), array( 'mode' => 'full' ) );
		$this->backfill->handle_posts_action( 'permalink' );

		$this->assertSame( array(), $this->enqueued );
	}

	public function test_subjects_in_the_saved_state_narrow_the_slice_to_enabled_ones(): void {
		// The include/exclude hook: a scope state's subjects list limits the
		// slice to those enabled types; a type that is not enabled is dropped.
		$this->options[ IndexableBackfill::POSTS_PROGRESS_OPTION ] = array(
			'last_id'  => 0,
			'mode'     => 'full',
			'subjects' => array( 'product', 'page' ),
		);

		$this->wpdb->shouldReceive( 'prepare' )
			->once()
			->with( Mockery::type( 'string' ), array( 0, 'product', IndexableBackfill::BATCH_SIZE ) )
			->andReturn( 'SQL' );
		$this->wpdb->shouldReceive( 'get_col' )->once()->with( 'SQL' )->andReturn( array() );

		$this->backfill->process_batch( IndexableBackfill::SCOPE_POSTS, 'full' );

		$this->assertArrayNotHasKey( IndexableBackfill::POSTS_PROGRESS_OPTION, $this->options );
	}

	public function test_a_scope_with_nothing_enabled_finishes_without_querying(): void {
		$this->settings->shouldReceive( 'get_enabled_taxonomies' )->andReturn( array() );
		$this->options[ IndexableBackfill::TERMS_PROGRESS_OPTION ] = array( 'last_id' => 0, 'mode' => 'full' );
		$this->wpdb->shouldNotReceive( 'get_results' );

		$this->backfill->process_batch( IndexableBackfill::SCOPE_TERMS, 'full' );

		$this->assertArrayNotHasKey( IndexableBackfill::TERMS_PROGRESS_OPTION, $this->options );
	}

	// ---------------------------------------------------------------------
	// Permalink rebuild completion.
	// ---------------------------------------------------------------------

	public function test_permalink_rebuild_completes_only_when_the_last_scope_finishes(): void {
		$this->options[ IndexableBackfill::POSTS_PROGRESS_OPTION ] = array( 'last_id' => 0, 'mode' => 'permalink' );
		$this->options[ IndexableBackfill::TERMS_PROGRESS_OPTION ] = array( 'last_id' => 0, 'mode' => 'permalink' );
		$this->wpdb->shouldReceive( 'get_results' )->andReturn( array() );
		$this->wpdb->shouldReceive( 'get_col' )->andReturn( array() );

		Actions\expectDone( 'taseo_permalinks_rebuilt' )->once();

		// Terms finish first: posts are still in flight, so no event yet.
		$this->backfill->process_batch( IndexableBackfill::SCOPE_TERMS, 'permalink' );
		$this->assertArrayHasKey( IndexableBackfill::POSTS_PROGRESS_OPTION, $this->options );

		// Posts finish last: the rebuild is complete.
		$this->backfill->process_batch( IndexableBackfill::SCOPE_POSTS, 'permalink' );
	}

	public function test_a_finishing_permalink_scope_reads_the_other_scope_fresh(): void {
		// Without dropping the cached options first, a worker that loaded them
		// before the other chain finished would see it still in flight, and
		// the rebuild event would never fire.
		$this->options[ IndexableBackfill::TERMS_PROGRESS_OPTION ] = array( 'last_id' => 0, 'mode' => 'permalink' );
		$this->wpdb->shouldReceive( 'get_results' )->andReturn( array() );

		Actions\expectDone( 'taseo_permalinks_rebuilt' )->once();

		$this->backfill->process_batch( IndexableBackfill::SCOPE_TERMS, 'permalink' );

		$this->assertSame(
			array( 'options:alloptions', 'options:' . IndexableBackfill::POSTS_PROGRESS_OPTION ),
			$this->cache_deletes
		);
	}

	public function test_a_full_chain_finishing_fires_nothing(): void {
		$this->options[ IndexableBackfill::TERMS_PROGRESS_OPTION ] = array( 'last_id' => 0, 'mode' => 'full' );
		$this->wpdb->shouldReceive( 'get_results' )->andReturn( array() );

		Actions\expectDone( 'taseo_permalinks_rebuilt' )->never();

		$this->backfill->process_batch( IndexableBackfill::SCOPE_TERMS, 'full' );
	}

	public function test_a_permalink_scope_finishing_beside_a_full_one_completes_the_rebuild(): void {
		// The other scope in flight is a plain full rescan: it owes no
		// permalink event, so this scope's completion is the rebuild's.
		$this->options[ IndexableBackfill::TERMS_PROGRESS_OPTION ] = array( 'last_id' => 0, 'mode' => 'permalink' );
		$this->options[ IndexableBackfill::POSTS_PROGRESS_OPTION ] = array( 'last_id' => 70, 'mode' => 'full' );
		$this->wpdb->shouldReceive( 'get_results' )->andReturn( array() );

		Actions\expectDone( 'taseo_permalinks_rebuilt' )->once();

		$this->backfill->process_batch( IndexableBackfill::SCOPE_TERMS, 'permalink' );
	}

	// ---------------------------------------------------------------------
	// Per-batch time budget (#28).
	// ---------------------------------------------------------------------

	public function test_posts_batch_stops_at_the_time_budget_and_saves_its_position(): void {
		$backfill = $this->backfill_with_clock( array( 0.0, 1.0, 2.0, (float) IndexableBackfill::TIME_BUDGET ) );
		$this->options[ IndexableBackfill::POSTS_PROGRESS_OPTION ] = array( 'last_id' => 100, 'mode' => 'permalink' );

		$this->wpdb->shouldReceive( 'get_col' )->once()->andReturn( array_map( 'strval', range( 101, 100 + IndexableBackfill::BATCH_SIZE ) ) );
		$this->sync->shouldReceive( 'sync_post' )->times( 3 );

		$backfill->process_batch( IndexableBackfill::SCOPE_POSTS, 'permalink' );

		$this->assertSame( array( 'last_id' => 103, 'mode' => 'permalink' ), $this->options[ IndexableBackfill::POSTS_PROGRESS_OPTION ] );
		$this->assertSame( array( array( IndexableBackfill::POSTS_HOOK, array( 'mode' => 'permalink' ) ) ), $this->enqueued );
	}

	public function test_terms_batch_stops_at_the_time_budget_without_finishing(): void {
		$backfill = $this->backfill_with_clock( array( 0.0, (float) IndexableBackfill::TIME_BUDGET ) );
		$this->options[ IndexableBackfill::TERMS_PROGRESS_OPTION ] = array( 'last_id' => 0, 'mode' => 'permalink' );

		$this->wpdb->shouldReceive( 'get_results' )->once()->andReturn( self::term_rows( array( 7, 9 ) ) );
		$this->sync->shouldReceive( 'sync_term' )->once()->with( 7, 'category' );

		// Short slice, but not finished: no completion.
		Actions\expectDone( 'taseo_permalinks_rebuilt' )->never();

		$backfill->process_batch( IndexableBackfill::SCOPE_TERMS, 'permalink' );

		$this->assertSame( array( 'last_id' => 7, 'mode' => 'permalink' ), $this->options[ IndexableBackfill::TERMS_PROGRESS_OPTION ] );
		$this->assertSame( array( array( IndexableBackfill::TERMS_HOOK, array( 'mode' => 'permalink' ) ) ), $this->enqueued );
	}

	// ---------------------------------------------------------------------
	// Migration of a pre-1.8.0 single chain.
	// ---------------------------------------------------------------------

	public function test_a_legacy_chain_in_its_posts_phase_becomes_both_chains(): void {
		// The production case: the old chain is deep into posts. Posts keep
		// their position, and terms start now instead of after every post.
		$this->options[ IndexableBackfill::PROGRESS_OPTION ] = array( 'phase' => 'posts', 'last_id' => 1452553, 'mode' => 'permalink', 'heals' => 2 );

		$this->assertTrue( $this->backfill->heal() );

		$this->assertArrayNotHasKey( IndexableBackfill::PROGRESS_OPTION, $this->options );
		$this->assertSame( array( 'last_id' => 1452553, 'mode' => 'permalink' ), $this->options[ IndexableBackfill::POSTS_PROGRESS_OPTION ] );
		$this->assertSame( array( 'last_id' => 0, 'mode' => 'permalink' ), $this->options[ IndexableBackfill::TERMS_PROGRESS_OPTION ] );
		$this->assertSame(
			array(
				array( IndexableBackfill::POSTS_HOOK, array( 'mode' => 'permalink' ) ),
				array( IndexableBackfill::TERMS_HOOK, array( 'mode' => 'permalink' ) ),
			),
			$this->enqueued
		);
	}

	public function test_a_legacy_chain_in_its_terms_phase_becomes_a_terms_chain(): void {
		$this->options[ IndexableBackfill::PROGRESS_OPTION ] = array( 'phase' => 'terms', 'last_id' => 40, 'mode' => 'full' );

		$this->backfill->handle_legacy_action();

		$this->assertArrayNotHasKey( IndexableBackfill::POSTS_PROGRESS_OPTION, $this->options );
		$this->assertSame( array( 'last_id' => 40, 'mode' => 'full' ), $this->options[ IndexableBackfill::TERMS_PROGRESS_OPTION ] );
		$this->assertSame( array( array( IndexableBackfill::TERMS_HOOK, array( 'mode' => 'full' ) ) ), $this->enqueued );
	}

	public function test_a_legacy_batch_with_nothing_to_migrate_does_nothing(): void {
		$this->backfill->handle_legacy_action();

		$this->assertSame( array(), $this->options );
		$this->assertSame( array(), $this->enqueued );
	}

	public function test_a_process_that_lost_the_migration_race_starts_nothing(): void {
		// Another process deleted the old option between our read and our
		// delete: delete_option() reports nothing removed, so this one must
		// not create or queue a second set of chains.
		$this->options[ IndexableBackfill::PROGRESS_OPTION ] = array( 'phase' => 'posts', 'last_id' => 500, 'mode' => 'full' );
		Functions\when( 'delete_option' )->justReturn( false );

		$this->assertFalse( $this->backfill->heal() );

		$this->assertArrayNotHasKey( IndexableBackfill::POSTS_PROGRESS_OPTION, $this->options );
		$this->assertSame( array(), $this->enqueued );
	}

	public function test_migration_keeps_a_scope_that_already_has_its_own_state(): void {
		$this->options[ IndexableBackfill::PROGRESS_OPTION ]       = array( 'phase' => 'posts', 'last_id' => 500, 'mode' => 'full' );
		$this->options[ IndexableBackfill::TERMS_PROGRESS_OPTION ] = array( 'last_id' => 77, 'mode' => 'full' );
		$this->queued[ IndexableBackfill::TERMS_HOOK ]             = true;

		$this->backfill->dispatch( 'full', true, array() );

		$this->assertSame( array( 'last_id' => 500, 'mode' => 'full' ), $this->options[ IndexableBackfill::POSTS_PROGRESS_OPTION ] );
		$this->assertSame( array( 'last_id' => 77, 'mode' => 'full' ), $this->options[ IndexableBackfill::TERMS_PROGRESS_OPTION ] );
		$this->assertSame( array( array( IndexableBackfill::POSTS_HOOK, array( 'mode' => 'full' ) ) ), $this->enqueued );
	}

	// ---------------------------------------------------------------------
	// heal().
	// ---------------------------------------------------------------------

	public function test_heal_reenqueues_each_dead_scope_from_its_saved_position(): void {
		$this->options[ IndexableBackfill::POSTS_PROGRESS_OPTION ] = array( 'last_id' => 19015, 'mode' => 'permalink' );
		$this->options[ IndexableBackfill::TERMS_PROGRESS_OPTION ] = array( 'last_id' => 30, 'mode' => 'permalink' );
		$this->queued[ IndexableBackfill::TERMS_HOOK ]             = true; // Terms chain is alive.

		$this->assertTrue( $this->backfill->heal() );

		$this->assertSame(
			array( 'last_id' => 19015, 'mode' => 'permalink', 'heal_position' => 'posts:19015', 'heals' => 1 ),
			$this->options[ IndexableBackfill::POSTS_PROGRESS_OPTION ]
		);
		$this->assertSame( array( 'last_id' => 30, 'mode' => 'permalink' ), $this->options[ IndexableBackfill::TERMS_PROGRESS_OPTION ] );
		$this->assertSame( array( array( IndexableBackfill::POSTS_HOOK, array( 'mode' => 'permalink' ) ) ), $this->enqueued );
	}

	public function test_heal_accepts_the_arguments_action_scheduler_failure_hooks_pass(): void {
		$this->options[ IndexableBackfill::TERMS_PROGRESS_OPTION ] = array( 'last_id' => 5, 'mode' => 'full' );

		$this->assertTrue( call_user_func( array( $this->backfill, 'heal' ), 123, new \stdClass() ) );
	}

	public function test_heal_is_a_noop_without_a_chain_in_flight(): void {
		$this->assertFalse( $this->backfill->heal() );
		$this->assertSame( array(), $this->enqueued );
	}

	public function test_heal_counts_repeat_attempts_at_the_same_position(): void {
		$this->options[ IndexableBackfill::TERMS_PROGRESS_OPTION ] = array( 'last_id' => 40, 'mode' => 'full', 'heal_position' => 'terms:40', 'heals' => 2 );

		$this->backfill->heal();

		$this->assertSame( 3, $this->options[ IndexableBackfill::TERMS_PROGRESS_OPTION ]['heals'] );
	}

	public function test_heal_resets_the_count_once_the_chain_moved_on(): void {
		$this->options[ IndexableBackfill::POSTS_PROGRESS_OPTION ] = array( 'last_id' => 2000, 'mode' => 'full', 'heal_position' => 'posts:1500', 'heals' => IndexableBackfill::MAX_HEALS );

		$this->assertTrue( $this->backfill->heal() );

		$this->assertSame( 'posts:2000', $this->options[ IndexableBackfill::POSTS_PROGRESS_OPTION ]['heal_position'] );
		$this->assertSame( 1, $this->options[ IndexableBackfill::POSTS_PROGRESS_OPTION ]['heals'] );
	}

	public function test_heal_gives_up_on_one_scope_without_blocking_the_other(): void {
		$this->options[ IndexableBackfill::POSTS_PROGRESS_OPTION ] = array( 'last_id' => 700, 'mode' => 'full', 'heal_position' => 'posts:700', 'heals' => IndexableBackfill::MAX_HEALS );
		$this->options[ IndexableBackfill::TERMS_PROGRESS_OPTION ] = array( 'last_id' => 3, 'mode' => 'full' );

		$this->assertTrue( $this->backfill->heal() );

		$this->assertSame( array( array( IndexableBackfill::TERMS_HOOK, array( 'mode' => 'full' ) ) ), $this->enqueued );
	}

	// ---------------------------------------------------------------------
	// get_progress().
	// ---------------------------------------------------------------------

	public function test_get_progress_is_idle_when_nothing_is_in_flight(): void {
		$this->assertSame(
			array( 'phase' => 'idle', 'total' => 0, 'processed' => 0, 'percentage' => 100.0, 'scopes' => array() ),
			$this->backfill->get_progress()
		);
	}

	public function test_get_progress_reports_each_scope_and_their_sum(): void {
		$this->options[ IndexableBackfill::POSTS_PROGRESS_OPTION ] = array( 'last_id' => 40, 'mode' => 'permalink' );
		$this->options[ IndexableBackfill::TERMS_PROGRESS_OPTION ] = array( 'last_id' => 5, 'mode' => 'permalink' );

		// Call order: post total, post done, term total, term done.
		$this->wpdb->shouldReceive( 'get_var' )->times( 4 )->andReturn( 100, 40, 20, 5 );

		$progress = $this->backfill->get_progress();

		$this->assertSame( 'posts+terms', $progress['phase'] );
		$this->assertSame( 120, $progress['total'] );
		$this->assertSame( 45, $progress['processed'] );
		$this->assertSame( 37.5, $progress['percentage'] );
		$this->assertSame( array( 'mode' => 'permalink', 'total' => 100, 'processed' => 40, 'percentage' => 40.0 ), $progress['scopes']['posts'] );
		$this->assertSame( array( 'mode' => 'permalink', 'total' => 20, 'processed' => 5, 'percentage' => 25.0 ), $progress['scopes']['terms'] );
	}

	public function test_get_progress_of_a_fresh_scope_skips_the_processed_count(): void {
		$this->options[ IndexableBackfill::TERMS_PROGRESS_OPTION ] = array( 'last_id' => 0, 'mode' => 'full' );
		$this->wpdb->shouldReceive( 'get_var' )->once()->andReturn( 20 );

		$progress = $this->backfill->get_progress();

		$this->assertSame( 'terms', $progress['phase'] );
		$this->assertSame( 0.0, $progress['percentage'] );
	}

	public function test_get_progress_skips_counting_when_nothing_is_enabled(): void {
		$this->settings->shouldReceive( 'get_enabled_post_types' )->andReturn( array() );
		$this->options[ IndexableBackfill::POSTS_PROGRESS_OPTION ] = array( 'last_id' => 9, 'mode' => 'full' );
		$this->wpdb->shouldNotReceive( 'get_var' );

		$progress = $this->backfill->get_progress();

		$this->assertSame( 100.0, $progress['scopes']['posts']['percentage'] );
	}

	public function test_get_progress_reports_an_unmigrated_legacy_chain_as_its_scopes(): void {
		// Between deploy and the first heal, the old option is still there;
		// the screen shows what it will become, and nothing is written.
		$this->options[ IndexableBackfill::PROGRESS_OPTION ] = array( 'phase' => 'posts', 'last_id' => 40, 'mode' => 'permalink' );
		$this->wpdb->shouldReceive( 'get_var' )->times( 3 )->andReturn( 100, 40, 20 );

		$progress = $this->backfill->get_progress();

		$this->assertSame( 'posts+terms', $progress['phase'] );
		$this->assertSame( 40.0, $progress['scopes']['posts']['percentage'] );
		$this->assertSame( 0.0, $progress['scopes']['terms']['percentage'] );
		$this->assertArrayHasKey( IndexableBackfill::PROGRESS_OPTION, $this->options );
		$this->assertSame( array(), $this->enqueued );
	}
}
