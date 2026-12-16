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
use TheAnother\Plugin\SEO\Indexable\IndexableBackfill;
use TheAnother\Plugin\SEO\Indexable\IndexableSync;
use TheAnother\Plugin\SEO\Settings\Settings;

#[CoversClass( IndexableBackfill::class )]
class IndexableBackfillTest extends TestCase {
	use MockeryPHPUnitIntegration;

	private $sync;
	private $settings;
	private $wpdb;
	private IndexableBackfill $backfill;

	protected function setUp(): void {
		parent::setUp();
		Monkey\setUp();

		global $wpdb;
		$wpdb         = Mockery::mock( 'wpdb' );
		$wpdb->prefix = 'wp_';
		$wpdb->posts  = 'wp_posts';
		$wpdb->terms  = 'wp_terms';
		$wpdb->term_taxonomy = 'wp_term_taxonomy';
		$this->wpdb   = $wpdb;

		$this->sync     = Mockery::mock( IndexableSync::class );
		$this->settings = Mockery::mock( Settings::class );
		$this->settings->shouldReceive( 'get_enabled_post_types' )->andReturn( array( 'post', 'product' ) )->byDefault();
		$this->settings->shouldReceive( 'get_enabled_taxonomies' )->andReturn( array( 'category' ) )->byDefault();

		$this->backfill = new IndexableBackfill( $this->sync, $this->settings );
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

	protected function tearDown(): void {
		Monkey\tearDown();
		parent::tearDown();
	}

	public function test_dispatch_resets_progress_and_enqueues_first_job(): void {
		Functions\expect( 'as_has_scheduled_action' )
			->once()
			->with( IndexableBackfill::HOOK, null, IndexableBackfill::GROUP )
			->andReturn( false );
		Functions\expect( 'update_option' )
			->once()
			->with( IndexableBackfill::PROGRESS_OPTION, array( 'phase' => 'posts', 'last_id' => 0, 'mode' => 'full' ) );
		Functions\expect( 'as_enqueue_async_action' )
			->once()
			->with( IndexableBackfill::HOOK, array( 'mode' => 'full' ), IndexableBackfill::GROUP );

		$this->backfill->dispatch( 'full' );
	}

	public function test_dispatch_skips_when_chain_already_running(): void {
		Functions\expect( 'as_has_scheduled_action' )->once()->andReturn( true );
		Functions\expect( 'as_enqueue_async_action' )->never();

		$this->backfill->dispatch( 'full' );
	}

	public function test_full_posts_batch_syncs_each_id_and_reenqueues(): void {
		Functions\expect( 'get_option' )
			->once()
			->with( IndexableBackfill::PROGRESS_OPTION, false )
			->andReturn( array( 'phase' => 'posts', 'last_id' => 0, 'mode' => 'full' ) );

		// A full batch (size == BATCH_SIZE) of post IDs.
		$ids = range( 1, IndexableBackfill::BATCH_SIZE );
		$this->wpdb->shouldReceive( 'prepare' )->once()->andReturn( 'SQL' );
		$this->wpdb->shouldReceive( 'get_col' )->once()->with( 'SQL' )->andReturn( array_map( 'strval', $ids ) );

		$this->sync->shouldReceive( 'sync_post' )->times( IndexableBackfill::BATCH_SIZE );

		Functions\expect( 'update_option' )
			->once()
			->with(
				IndexableBackfill::PROGRESS_OPTION,
				array( 'phase' => 'posts', 'last_id' => IndexableBackfill::BATCH_SIZE, 'mode' => 'full' )
			);
		Functions\expect( 'as_enqueue_async_action' )
			->once()
			->with( IndexableBackfill::HOOK, array( 'mode' => 'full' ), IndexableBackfill::GROUP );

		$this->backfill->process_batch( 'full' );
	}

	public function test_short_posts_batch_flips_phase_to_terms(): void {
		Functions\expect( 'get_option' )
			->once()
			->andReturn( array( 'phase' => 'posts', 'last_id' => 5000, 'mode' => 'full' ) );

		$this->wpdb->shouldReceive( 'prepare' )->once()->andReturn( 'SQL' );
		$this->wpdb->shouldReceive( 'get_col' )->once()->andReturn( array( '5001', '5002' ) ); // short batch.

		$this->sync->shouldReceive( 'sync_post' )->twice();

		Functions\expect( 'update_option' )
			->once()
			->with(
				IndexableBackfill::PROGRESS_OPTION,
				array( 'phase' => 'terms', 'last_id' => 0, 'mode' => 'full' )
			);
		Functions\expect( 'as_enqueue_async_action' )->once();

		$this->backfill->process_batch( 'full' );
	}

	public function test_exhausted_terms_phase_completes_and_cleans_up(): void {
		Functions\expect( 'get_option' )
			->once()
			->andReturn( array( 'phase' => 'terms', 'last_id' => 900, 'mode' => 'full' ) );

		$this->wpdb->shouldReceive( 'prepare' )->once()->andReturn( 'SQL' );
		$this->wpdb->shouldReceive( 'get_results' )->once()->andReturn( array() ); // nothing left.

		Functions\expect( 'delete_option' )->once()->with( IndexableBackfill::PROGRESS_OPTION );
		Functions\expect( 'as_enqueue_async_action' )->never();

		$this->backfill->process_batch( 'full' );
	}

	public function test_permalink_mode_completion_fires_rebuilt_action(): void {
		Functions\expect( 'get_option' )
			->once()
			->andReturn( array( 'phase' => 'terms', 'last_id' => 0, 'mode' => 'permalink' ) );

		$this->wpdb->shouldReceive( 'prepare' )->once()->andReturn( 'SQL' );
		$this->wpdb->shouldReceive( 'get_results' )->once()->andReturn( array() );

		Functions\expect( 'delete_option' )->once();
		Actions\expectDone( 'taseo_permalinks_rebuilt' )->once();

		$this->backfill->process_batch( 'permalink' );
	}

	public function test_terms_batch_syncs_term_ids_with_taxonomy(): void {
		Functions\expect( 'get_option' )
			->once()
			->andReturn( array( 'phase' => 'terms', 'last_id' => 0, 'mode' => 'full' ) );

		$rows = array(
			(object) array( 'term_id' => '10', 'taxonomy' => 'category' ),
			(object) array( 'term_id' => '11', 'taxonomy' => 'category' ),
		);
		$this->wpdb->shouldReceive( 'prepare' )->once()->andReturn( 'SQL' );
		$this->wpdb->shouldReceive( 'get_results' )->once()->andReturn( $rows );

		$this->sync->shouldReceive( 'sync_term' )->once()->with( 10, 'category' );
		$this->sync->shouldReceive( 'sync_term' )->once()->with( 11, 'category' );

		Functions\expect( 'delete_option' )->once(); // short batch => done.

		$this->backfill->process_batch( 'full' );
	}

	public function test_process_batch_without_progress_option_is_a_noop(): void {
		Functions\expect( 'get_option' )->once()->andReturn( false );
		Functions\expect( 'as_enqueue_async_action' )->never();

		$this->backfill->process_batch( 'full' );
	}

	public function test_handle_batch_action_survives_action_scheduler_named_arg_dispatch(): void {
		// Action Scheduler dispatches via call_user_func_array( $callback, array( 'mode' => 'full' ) ).
		// Since PHP 8 binds string-keyed arrays as named args, this exercises the real failure mode.
		Functions\expect( 'get_option' )
			->once()
			->with( IndexableBackfill::PROGRESS_OPTION, false )
			->andReturn( false );
		Functions\expect( 'as_enqueue_async_action' )->never();

		call_user_func_array( array( $this->backfill, 'handle_batch_action' ), array( 'mode' => 'full' ) );
	}

	public function test_handle_batch_action_accepts_plain_string_mode(): void {
		Functions\expect( 'get_option' )
			->once()
			->with( IndexableBackfill::PROGRESS_OPTION, false )
			->andReturn( false );
		Functions\expect( 'as_enqueue_async_action' )->never();

		$this->backfill->handle_batch_action( 'full' );
	}

	public function test_get_progress_is_idle_when_no_progress_option(): void {
		Functions\expect( 'get_option' )
			->once()
			->with( IndexableBackfill::PROGRESS_OPTION, false )
			->andReturn( false );

		$this->assertSame(
			array(
				'phase'      => 'idle',
				'total'      => 0,
				'processed'  => 0,
				'percentage' => 100.0,
			),
			$this->backfill->get_progress()
		);
	}

	public function test_get_progress_posts_phase_reports_partial_progress(): void {
		Functions\expect( 'get_option' )
			->once()
			->andReturn( array( 'phase' => 'posts', 'last_id' => 40, 'mode' => 'full' ) );

		// Call order: post_total, term_total, post_done.
		$this->wpdb->shouldReceive( 'prepare' )->times( 3 )->andReturn( 'SQL' );
		$this->wpdb->shouldReceive( 'get_var' )->times( 3 )->andReturn( 100, 20, 40 );

		$progress = $this->backfill->get_progress();

		$this->assertSame( 'posts', $progress['phase'] );
		$this->assertSame( 120, $progress['total'] );
		$this->assertSame( 40, $progress['processed'] );
		$this->assertSame( 33.33, $progress['percentage'] );
	}

	public function test_get_progress_terms_phase_reports_partial_progress_not_complete(): void {
		Functions\expect( 'get_option' )
			->once()
			->andReturn( array( 'phase' => 'terms', 'last_id' => 5, 'mode' => 'full' ) );

		// Call order: post_total, term_total, term_done.
		$this->wpdb->shouldReceive( 'prepare' )->times( 3 )->andReturn( 'SQL' );
		$this->wpdb->shouldReceive( 'get_var' )->times( 3 )->andReturn( 100, 20, 5 );

		$progress = $this->backfill->get_progress();

		$this->assertSame( 'terms', $progress['phase'] );
		$this->assertSame( 120, $progress['total'] );
		$this->assertSame( 105, $progress['processed'] ); // post_total (100) + term_done (5).
		$this->assertSame( 87.5, $progress['percentage'] );
		$this->assertNotEquals( 100.0, $progress['percentage'] );
	}

	public function test_get_progress_skips_post_count_when_no_enabled_post_types(): void {
		$this->settings->shouldReceive( 'get_enabled_post_types' )->andReturn( array() );

		Functions\expect( 'get_option' )
			->once()
			->andReturn( array( 'phase' => 'posts', 'last_id' => 0, 'mode' => 'full' ) );

		// Only the term_total query runs; post_total and post_done are skipped (empty types).
		$this->wpdb->shouldReceive( 'prepare' )->once()->andReturn( 'SQL' );
		$this->wpdb->shouldReceive( 'get_var' )->once()->andReturn( 20 );

		$progress = $this->backfill->get_progress();

		$this->assertSame( 20, $progress['total'] );
		$this->assertSame( 0, $progress['processed'] );
		$this->assertSame( 0.0, $progress['percentage'] );
	}

	public function test_get_progress_skips_term_count_when_no_enabled_taxonomies(): void {
		$this->settings->shouldReceive( 'get_enabled_taxonomies' )->andReturn( array() );

		Functions\expect( 'get_option' )
			->once()
			->andReturn( array( 'phase' => 'terms', 'last_id' => 3, 'mode' => 'full' ) );

		// Only the post_total query runs; term_total and term_done are skipped (empty taxonomies).
		$this->wpdb->shouldReceive( 'prepare' )->once()->andReturn( 'SQL' );
		$this->wpdb->shouldReceive( 'get_var' )->once()->andReturn( 100 );

		$progress = $this->backfill->get_progress();

		$this->assertSame( 100, $progress['total'] );
		$this->assertSame( 100, $progress['processed'] );
		$this->assertSame( 100.0, $progress['percentage'] );
	}

	// ---------------------------------------------------------------------
	// Self-heal (#28): a chain whose action died is re-enqueued from its
	// saved progress.
	// ---------------------------------------------------------------------

	public function test_heal_reenqueues_a_failed_chain_from_saved_progress(): void {
		// The production case: a deploy killed the worker mid-batch, Action
		// Scheduler marked the action failed, and the progress option was
		// left at its last position with nothing queued.
		Functions\expect( 'get_option' )
			->once()
			->with( IndexableBackfill::PROGRESS_OPTION, false )
			->andReturn( array( 'phase' => 'posts', 'last_id' => 19015, 'mode' => 'permalink' ) );
		Functions\expect( 'as_has_scheduled_action' )
			->once()
			->with( IndexableBackfill::HOOK, null, IndexableBackfill::GROUP )
			->andReturn( false );
		Functions\expect( 'update_option' )
			->once()
			->with(
				IndexableBackfill::PROGRESS_OPTION,
				array(
					'phase'         => 'posts',
					'last_id'       => 19015,
					'mode'          => 'permalink',
					'heal_position' => 'posts:19015',
					'heals'         => 1,
				)
			);
		Functions\expect( 'as_enqueue_async_action' )
			->once()
			->with( IndexableBackfill::HOOK, array( 'mode' => 'permalink' ), IndexableBackfill::GROUP );

		$this->assertTrue( $this->backfill->heal() );
	}

	public function test_heal_accepts_the_arguments_action_scheduler_failure_hooks_pass(): void {
		// action_scheduler_failed_action passes ($action_id, $timeout); the
		// callback must not choke on them.
		Functions\when( 'get_option' )->justReturn( false );
		Functions\expect( 'as_enqueue_async_action' )->never();

		$this->assertFalse( call_user_func( array( $this->backfill, 'heal' ), 18286498, 300 ) );
	}

	public function test_heal_is_a_noop_without_a_chain_in_flight(): void {
		Functions\expect( 'get_option' )->once()->andReturn( false );
		Functions\expect( 'as_has_scheduled_action' )->never();
		Functions\expect( 'as_enqueue_async_action' )->never();

		$this->assertFalse( $this->backfill->heal() );
	}

	public function test_heal_leaves_a_live_chain_alone(): void {
		// Pending or running batch: the chain is alive, a second action
		// would fork it.
		Functions\expect( 'get_option' )->once()->andReturn( array( 'phase' => 'posts', 'last_id' => 500, 'mode' => 'full' ) );
		Functions\expect( 'as_has_scheduled_action' )->once()->andReturn( true );
		Functions\expect( 'update_option' )->never();
		Functions\expect( 'as_enqueue_async_action' )->never();

		$this->assertFalse( $this->backfill->heal() );
	}

	public function test_heal_counts_repeat_attempts_at_the_same_position(): void {
		Functions\expect( 'get_option' )->once()->andReturn(
			array( 'phase' => 'terms', 'last_id' => 40, 'mode' => 'full', 'heal_position' => 'terms:40', 'heals' => 2 )
		);
		Functions\expect( 'as_has_scheduled_action' )->once()->andReturn( false );
		Functions\expect( 'update_option' )
			->once()
			->with(
				IndexableBackfill::PROGRESS_OPTION,
				array( 'phase' => 'terms', 'last_id' => 40, 'mode' => 'full', 'heal_position' => 'terms:40', 'heals' => 3 )
			);
		Functions\expect( 'as_enqueue_async_action' )->once();

		$this->assertTrue( $this->backfill->heal() );
	}

	public function test_heal_resets_the_count_once_the_chain_moved_on(): void {
		// Earlier heals were at another position, so the chain made
		// progress since: this is a fresh failure, not a repeat.
		Functions\expect( 'get_option' )->once()->andReturn(
			array( 'phase' => 'posts', 'last_id' => 2000, 'mode' => 'full', 'heal_position' => 'posts:1500', 'heals' => IndexableBackfill::MAX_HEALS )
		);
		Functions\expect( 'as_has_scheduled_action' )->once()->andReturn( false );
		Functions\expect( 'update_option' )
			->once()
			->with(
				IndexableBackfill::PROGRESS_OPTION,
				array( 'phase' => 'posts', 'last_id' => 2000, 'mode' => 'full', 'heal_position' => 'posts:2000', 'heals' => 1 )
			);
		Functions\expect( 'as_enqueue_async_action' )->once();

		$this->assertTrue( $this->backfill->heal() );
	}

	public function test_heal_gives_up_after_max_heals_at_one_position(): void {
		// A batch that fails the same way every time must not loop forever.
		Functions\expect( 'get_option' )->once()->andReturn(
			array( 'phase' => 'posts', 'last_id' => 700, 'mode' => 'full', 'heal_position' => 'posts:700', 'heals' => IndexableBackfill::MAX_HEALS )
		);
		Functions\expect( 'as_has_scheduled_action' )->once()->andReturn( false );
		Functions\expect( 'update_option' )->never();
		Functions\expect( 'as_enqueue_async_action' )->never();

		$this->assertFalse( $this->backfill->heal() );
	}

	public function test_init_hooks_heal_to_failures_and_the_sweep(): void {
		$hook_manager = Mockery::mock( \TheAnother\Plugin\SEO\HookManager::class );
		$hook_manager->shouldReceive( 'register_action' )->once()->with( IndexableBackfill::HOOK, array( $this->backfill, 'handle_batch_action' ) );

		foreach ( array( 'action_scheduler_failed_action', 'action_scheduler_failed_execution', 'action_scheduler_unexpected_shutdown', 'taseo_sitemap_sweep' ) as $hook ) {
			$hook_manager->shouldReceive( 'register_action' )->once()->with( $hook, array( $this->backfill, 'heal' ) );
		}

		$this->backfill->init( $hook_manager );
	}

	// ---------------------------------------------------------------------
	// Resume vs restart (#28).
	// ---------------------------------------------------------------------

	public function test_dispatch_resume_continues_saved_progress_of_the_same_mode(): void {
		Functions\expect( 'as_has_scheduled_action' )->once()->andReturn( false );
		Functions\expect( 'get_option' )->once()->andReturn(
			array( 'phase' => 'posts', 'last_id' => 19015, 'mode' => 'permalink', 'heal_position' => 'posts:19015', 'heals' => IndexableBackfill::MAX_HEALS )
		);
		// Position kept; the heal cap is cleared so the chain can heal again.
		Functions\expect( 'update_option' )
			->once()
			->with( IndexableBackfill::PROGRESS_OPTION, array( 'phase' => 'posts', 'last_id' => 19015, 'mode' => 'permalink' ) );
		Functions\expect( 'as_enqueue_async_action' )
			->once()
			->with( IndexableBackfill::HOOK, array( 'mode' => 'permalink' ), IndexableBackfill::GROUP );

		$this->assertSame( IndexableBackfill::DISPATCH_RESUMED, $this->backfill->dispatch( 'permalink', true ) );
	}

	public function test_dispatch_resume_restarts_when_saved_progress_is_another_mode(): void {
		// A saved full chain does not owe the permalink completion event, so
		// a permalink request cannot pick it up half way.
		Functions\expect( 'as_has_scheduled_action' )->once()->andReturn( false );
		Functions\expect( 'get_option' )->once()->andReturn( array( 'phase' => 'posts', 'last_id' => 800, 'mode' => 'full' ) );
		Functions\expect( 'update_option' )
			->once()
			->with( IndexableBackfill::PROGRESS_OPTION, array( 'phase' => 'posts', 'last_id' => 0, 'mode' => 'permalink' ) );
		Functions\expect( 'as_enqueue_async_action' )->once();

		$this->assertSame( IndexableBackfill::DISPATCH_STARTED, $this->backfill->dispatch( 'permalink', true ) );
	}

	public function test_dispatch_resume_starts_fresh_without_saved_progress(): void {
		Functions\expect( 'as_has_scheduled_action' )->once()->andReturn( false );
		Functions\expect( 'get_option' )->once()->andReturn( false );
		Functions\expect( 'update_option' )
			->once()
			->with( IndexableBackfill::PROGRESS_OPTION, array( 'phase' => 'posts', 'last_id' => 0, 'mode' => 'full' ) );
		Functions\expect( 'as_enqueue_async_action' )->once();

		$this->assertSame( IndexableBackfill::DISPATCH_STARTED, $this->backfill->dispatch( 'full', true ) );
	}

	public function test_dispatch_without_resume_restarts_over_saved_progress(): void {
		// Restart (the default, and `rescan --restart`) never reads the saved
		// position: installs, the admin button and permalink-structure changes
		// need every row redone.
		Functions\expect( 'as_has_scheduled_action' )->once()->andReturn( false );
		Functions\expect( 'get_option' )->never();
		Functions\expect( 'update_option' )
			->once()
			->with( IndexableBackfill::PROGRESS_OPTION, array( 'phase' => 'posts', 'last_id' => 0, 'mode' => 'permalink' ) );
		Functions\expect( 'as_enqueue_async_action' )->once();

		$this->assertSame( IndexableBackfill::DISPATCH_STARTED, $this->backfill->dispatch( 'permalink' ) );
	}

	public function test_dispatch_reports_queued_when_a_chain_is_live(): void {
		Functions\expect( 'as_has_scheduled_action' )->once()->andReturn( true );
		Functions\expect( 'as_enqueue_async_action' )->never();

		$this->assertSame( IndexableBackfill::DISPATCH_QUEUED, $this->backfill->dispatch( 'full', true ) );
	}

	// ---------------------------------------------------------------------
	// Per-batch time budget (#28).
	// ---------------------------------------------------------------------

	public function test_posts_batch_stops_at_the_time_budget_and_saves_its_position(): void {
		// Start at 0 s; the first two posts finish under budget, the third
		// crosses it. The batch stops there, records post 103 as the last
		// one done, and chains the rest.
		$backfill = $this->backfill_with_clock( array( 0.0, 1.0, 2.0, (float) IndexableBackfill::TIME_BUDGET ) );

		Functions\expect( 'get_option' )->once()->andReturn( array( 'phase' => 'posts', 'last_id' => 100, 'mode' => 'permalink' ) );

		$ids = range( 101, 100 + IndexableBackfill::BATCH_SIZE );
		$this->wpdb->shouldReceive( 'prepare' )->once()->andReturn( 'SQL' );
		$this->wpdb->shouldReceive( 'get_col' )->once()->andReturn( array_map( 'strval', $ids ) );

		$this->sync->shouldReceive( 'sync_post' )->times( 3 );

		Functions\expect( 'update_option' )
			->once()
			->with( IndexableBackfill::PROGRESS_OPTION, array( 'phase' => 'posts', 'last_id' => 103, 'mode' => 'permalink' ) );
		Functions\expect( 'as_enqueue_async_action' )
			->once()
			->with( IndexableBackfill::HOOK, array( 'mode' => 'permalink' ), IndexableBackfill::GROUP );

		$backfill->process_batch( 'permalink' );
	}

	public function test_terms_batch_stops_at_the_time_budget_and_saves_its_position(): void {
		$backfill = $this->backfill_with_clock( array( 0.0, (float) IndexableBackfill::TIME_BUDGET ) );

		Functions\expect( 'get_option' )->once()->andReturn( array( 'phase' => 'terms', 'last_id' => 0, 'mode' => 'permalink' ) );

		$this->wpdb->shouldReceive( 'prepare' )->once()->andReturn( 'SQL' );
		$this->wpdb->shouldReceive( 'get_results' )->once()->andReturn(
			array(
				(object) array( 'term_id' => '7', 'taxonomy' => 'category' ),
				(object) array( 'term_id' => '9', 'taxonomy' => 'category' ),
			)
		);

		$this->sync->shouldReceive( 'sync_term' )->once()->with( 7, 'category' );

		// Short slice, but not finished: no completion, no delete_option.
		Functions\expect( 'delete_option' )->never();
		Actions\expectDone( 'taseo_permalinks_rebuilt' )->never();
		Functions\expect( 'update_option' )
			->once()
			->with( IndexableBackfill::PROGRESS_OPTION, array( 'phase' => 'terms', 'last_id' => 7, 'mode' => 'permalink' ) );
		Functions\expect( 'as_enqueue_async_action' )->once();

		$backfill->process_batch( 'permalink' );
	}
}
