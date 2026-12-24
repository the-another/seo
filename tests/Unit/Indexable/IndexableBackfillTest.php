<?php
declare(strict_types=1);

namespace TheAnother\Plugin\SEO\Tests\Indexable;

use Brain\Monkey;
use Brain\Monkey\Actions;
use Brain\Monkey\Filters;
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
 * The backfill runs one chain per post type (or partition of one) and per
 * taxonomy, a few at a time.
 *
 * Options, the Action Scheduler queue and the option-row compare-and-swap
 * are faked in memory, so the tests assert on the state a call leaves
 * behind rather than on call order.
 */
#[CoversClass( IndexableBackfill::class )]
class IndexableBackfillTest extends TestCase {
	use MockeryPHPUnitIntegration;

	private const PRODUCT_ITEMS = 'posts:product@aucteeno_item';

	private $sync;
	private $settings;
	private $wpdb;
	private IndexableBackfill $backfill;

	/** @var array<string, mixed> In-memory options. */
	private array $options = array();

	/** @var array<string, bool> Pending or running actions, keyed hook|chain. */
	private array $queued = array();

	/** @var array<int, array{0: string, 1: string}> Enqueued (hook, chain). */
	private array $enqueued = array();

	/** @var array<int, string> SQL handed to get_var. */
	private array $queries = array();

	protected function setUp(): void {
		parent::setUp();
		Monkey\setUp();

		$this->options  = array();
		$this->queued   = array();
		$this->enqueued = array();
		$this->queries  = array();

		global $wpdb;
		$wpdb                     = Mockery::mock( 'wpdb' );
		$wpdb->prefix             = 'wp_';
		$wpdb->posts              = 'wp_posts';
		$wpdb->terms              = 'wp_terms';
		$wpdb->term_taxonomy      = 'wp_term_taxonomy';
		$wpdb->term_relationships = 'wp_term_relationships';
		$wpdb->options            = 'wp_options';
		$this->wpdb               = $wpdb;

		// prepare() keeps the SQL and the values apart so a test can read both.
		$this->wpdb->shouldReceive( 'prepare' )->andReturnUsing(
			static function ( string $sql, ...$args ): array {
				return array( $sql, 1 === count( $args ) && is_array( $args[0] ) ? $args[0] : $args );
			}
		)->byDefault();

		// The compare-and-swap UPDATE, played against the in-memory options.
		$this->wpdb->shouldReceive( 'query' )->andReturnUsing(
			function ( array $prepared ): int {
				list( $sql, $args ) = $prepared;
				TestCase::assertStringStartsWith( 'UPDATE wp_options SET option_value', $sql );
				list( $new, $name, $expected ) = $args;

				if ( ! isset( $this->options[ $name ] ) || serialize( $this->options[ $name ] ) !== $expected ) {
					return 0;
				}

				$this->options[ $name ] = unserialize( $new );

				return 1;
			}
		)->byDefault();

		// Counts in a chain's first batch: total, then the ID ceiling.
		$this->wpdb->shouldReceive( 'get_var' )->andReturnUsing(
			function ( $query ): int {
				$this->queries[] = is_array( $query ) ? $query[0] : (string) $query;

				return str_contains( (string) end( $this->queries ), 'MAX(' ) ? 10000 : 1000;
			}
		)->byDefault();

		$this->sync     = Mockery::mock( IndexableSync::class );
		$this->settings = Mockery::mock( Settings::class );
		$this->settings->shouldReceive( 'get_enabled_post_types' )->andReturn( array( 'post', 'product' ) )->byDefault();
		$this->settings->shouldReceive( 'get_enabled_taxonomies' )->andReturn( array( 'category', 'aucteeno-location' ) )->byDefault();

		Functions\when( 'get_option' )->alias( fn( string $name, $default = false ) => $this->options[ $name ] ?? $default );
		Functions\when( 'update_option' )->alias(
			function ( string $name, $value ): bool {
				$this->options[ $name ] = $value;

				return true;
			}
		);
		Functions\when( 'add_option' )->alias(
			function ( string $name, $value ): bool {
				if ( array_key_exists( $name, $this->options ) ) {
					return false;
				}

				$this->options[ $name ] = $value;

				return true;
			}
		);
		Functions\when( 'delete_option' )->alias(
			function ( string $name ): bool {
				$existed = isset( $this->options[ $name ] );
				unset( $this->options[ $name ] );

				return $existed;
			}
		);
		Functions\when( 'wp_cache_delete' )->justReturn( true );
		Functions\when( 'maybe_serialize' )->alias( static fn( $value ) => is_array( $value ) || is_object( $value ) ? serialize( $value ) : $value );
		Functions\when( 'sanitize_key' )->alias( static fn( string $key ): string => (string) preg_replace( '/[^a-z0-9_\-]/', '', strtolower( $key ) ) );
		Functions\when( 'sanitize_title' )->alias( static fn( string $title ): string => strtolower( $title ) );
		Functions\when( 'as_has_scheduled_action' )->alias(
			fn( string $hook, $args = null ): bool => $this->queued[ $hook . '|' . ( $args['chain'] ?? '' ) ] ?? false
		);
		Functions\when( 'as_enqueue_async_action' )->alias(
			function ( string $hook, array $args, string $group ): int {
				TestCase::assertSame( IndexableBackfill::GROUP, $group );
				$this->enqueued[] = array( $hook, $args['chain'] );
				// A pending action counts as scheduled, as in Action Scheduler.
				$this->queued[ $hook . '|' . $args['chain'] ] = true;

				return count( $this->enqueued );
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
	 * The aucteeno-nexus split of `product`.
	 */
	private static function product_partitions(): array {
		return array(
			array( 'name' => 'aucteeno_auction', 'label' => 'Auctions', 'taxonomy' => 'product_type', 'terms' => array( 'aucteeno-ext-auction' ), 'operator' => 'IN' ),
			array( 'name' => 'aucteeno_item', 'label' => 'Lots', 'taxonomy' => 'product_type', 'terms' => array( 'aucteeno-ext-item' ), 'operator' => 'IN' ),
			array( 'name' => 'other', 'label' => 'Products', 'taxonomy' => 'product_type', 'terms' => array( 'aucteeno-ext-auction', 'aucteeno-ext-item' ), 'operator' => 'NOT IN' ),
		);
	}

	/**
	 * Split `product` as aucteeno-nexus does.
	 */
	private function split_products(): void {
		Filters\expectApplied( 'taseo_backfill_partitions' )->andReturnUsing(
			static fn( array $partitions, string $post_type ): array => 'product' === $post_type ? self::product_partitions() : $partitions
		);
	}

	/**
	 * Saved state of a chain.
	 */
	private function state( string $key ): ?array {
		return $this->options[ IndexableBackfill::option_for( $key ) ] ?? null;
	}

	/**
	 * Put a chain in flight, as dispatch() and a first batch would leave it.
	 */
	private function in_flight( string $key, array $overrides = array() ): void {
		list( $scope, $rest ) = explode( ':', $key, 2 );
		$subject              = explode( '@', $rest )[0];

		$this->options[ IndexableBackfill::option_for( $key ) ] = $overrides + array(
			'key'       => $key,
			'scope'     => $scope,
			'subject'   => $subject,
			'label'     => $subject,
			'partition' => null,
			'mode'      => 'full',
			'last_id'   => 0,
			'started'   => true,
			'total'     => 1000,
			'max_id'    => 10000,
		);

		$run   = $this->options[ IndexableBackfill::CHAINS_OPTION ] ?? array();
		$run[] = $key;

		$this->options[ IndexableBackfill::CHAINS_OPTION ] = array_values( array_unique( $run ) );
	}

	/**
	 * Mark a chain's batch as pending or running.
	 */
	private function queue( string $key ): void {
		$this->queued[ IndexableBackfill::hook_for( $key ) . '|' . $key ] = true;
	}

	/**
	 * Keys of the enqueued chains, in order.
	 *
	 * @return array<int, string>
	 */
	private function enqueued_keys(): array {
		return array_column( $this->enqueued, 1 );
	}

	// ---------------------------------------------------------------------
	// Wiring and catalogue.
	// ---------------------------------------------------------------------

	public function test_init_hooks_both_chain_hooks_the_legacy_hook_and_heal(): void {
		$hooks = Mockery::mock( HookManager::class );
		$hooks->shouldReceive( 'register_action' )->once()->with( IndexableBackfill::POSTS_HOOK, array( $this->backfill, 'handle_chain_action' ) );
		$hooks->shouldReceive( 'register_action' )->once()->with( IndexableBackfill::TERMS_HOOK, array( $this->backfill, 'handle_chain_action' ) );
		$hooks->shouldReceive( 'register_action' )->once()->with( IndexableBackfill::HOOK, array( $this->backfill, 'handle_legacy_action' ) );

		foreach ( array( 'action_scheduler_failed_action', 'action_scheduler_failed_execution', 'action_scheduler_unexpected_shutdown', SitemapSweeper::HOOK ) as $hook ) {
			$hooks->shouldReceive( 'register_action' )->once()->with( $hook, array( $this->backfill, 'heal' ) );
		}

		$this->backfill->init( $hooks );
	}

	public function test_one_chain_per_post_type_and_per_taxonomy(): void {
		$this->assertSame(
			array( 'posts:post', 'posts:product', 'terms:category', 'terms:aucteeno-location' ),
			array_keys( $this->backfill->chains() )
		);
	}

	public function test_a_partitioned_post_type_becomes_one_chain_per_partition(): void {
		$this->split_products();

		$chains = $this->backfill->chains();

		$this->assertSame(
			array( 'posts:post', 'posts:product@aucteeno_auction', self::PRODUCT_ITEMS, 'posts:product@other', 'terms:category', 'terms:aucteeno-location' ),
			array_keys( $chains )
		);
		$this->assertSame( 'Lots', $chains[ self::PRODUCT_ITEMS ]['label'] );
		$this->assertSame( 'NOT IN', $chains['posts:product@other']['partition']['operator'] );
	}

	public function test_an_invalid_partition_list_leaves_the_post_type_whole(): void {
		// One bad partition voids the list: a partial split would leave posts
		// unscanned.
		$partitions   = self::product_partitions();
		$partitions[] = array( 'name' => 'broken', 'taxonomy' => 'product_type', 'terms' => array(), 'operator' => 'IN' );
		Filters\expectApplied( 'taseo_backfill_partitions' )->andReturn( $partitions );

		$this->assertArrayHasKey( 'posts:product', $this->backfill->chains() );
	}

	public function test_duplicate_partition_names_void_the_list(): void {
		$partitions            = self::product_partitions();
		$partitions[2]['name'] = 'aucteeno_item';
		Filters\expectApplied( 'taseo_backfill_partitions' )->andReturn( $partitions );

		$this->assertArrayHasKey( 'posts:product', $this->backfill->chains() );
	}

	// ---------------------------------------------------------------------
	// dispatch() and the concurrency limit.
	// ---------------------------------------------------------------------

	public function test_dispatch_starts_up_to_the_limit_and_the_rest_wait(): void {
		$results = $this->backfill->dispatch( 'full' );

		$this->assertSame(
			array(
				'posts:post'              => IndexableBackfill::DISPATCH_STARTED,
				'posts:product'           => IndexableBackfill::DISPATCH_STARTED,
				'terms:category'          => IndexableBackfill::DISPATCH_STARTED,
				'terms:aucteeno-location' => IndexableBackfill::DISPATCH_WAITING,
			),
			$results
		);
		$this->assertSame( array( 'posts:post', 'posts:product', 'terms:category' ), $this->enqueued_keys() );
		$this->assertSame( IndexableBackfill::POSTS_HOOK, $this->enqueued[0][0] );
		$this->assertSame( IndexableBackfill::TERMS_HOOK, $this->enqueued[2][0] );
		$this->assertFalse( $this->state( 'terms:aucteeno-location' )['started'] );
		$this->assertSame(
			array( 'posts:post', 'posts:product', 'terms:category', 'terms:aucteeno-location' ),
			$this->options[ IndexableBackfill::CHAINS_OPTION ]
		);
	}

	public function test_the_concurrency_limit_is_filterable(): void {
		Filters\expectApplied( 'taseo_backfill_max_concurrent' )->andReturn( 1 );

		$this->backfill->dispatch( 'full' );

		$this->assertSame( array( 'posts:post' ), $this->enqueued_keys() );
	}

	public function test_include_and_exclude_select_chains(): void {
		$this->split_products();

		$results = $this->backfill->dispatch( 'full', false, array( 'product', 'aucteeno-location' ), array( 'aucteeno_item' ) );

		$this->assertSame( array( 'posts:product@aucteeno_auction', 'posts:product@other', 'terms:aucteeno-location' ), array_keys( $results ) );
	}

	public function test_dispatch_with_nothing_selected_does_nothing(): void {
		$this->assertSame( array(), $this->backfill->dispatch( 'full', false, array( 'media' ) ) );
		$this->assertSame( array(), $this->enqueued );
		$this->assertArrayNotHasKey( IndexableBackfill::CHAINS_OPTION, $this->options );
	}

	public function test_dispatch_reports_a_running_chain_as_queued_and_leaves_it(): void {
		$this->in_flight( 'posts:post', array( 'last_id' => 70 ) );
		$this->queue( 'posts:post' );

		$results = $this->backfill->dispatch( 'full', false, array( 'post' ) );

		$this->assertSame( array( 'posts:post' => IndexableBackfill::DISPATCH_QUEUED ), $results );
		$this->assertSame( 70, $this->state( 'posts:post' )['last_id'] );
	}

	public function test_dispatch_resume_continues_a_saved_chain_of_the_same_mode_and_clears_its_heal_cap(): void {
		$this->in_flight( 'posts:post', array( 'last_id' => 19015, 'mode' => 'permalink', 'heal_position' => 'posts:post:19015', 'heals' => IndexableBackfill::MAX_HEALS ) );

		$results = $this->backfill->dispatch( 'permalink', true, array( 'post' ) );

		$this->assertSame( array( 'posts:post' => IndexableBackfill::DISPATCH_RESUMED ), $results );
		$this->assertSame( 19015, $this->state( 'posts:post' )['last_id'] );
		$this->assertArrayNotHasKey( 'heals', $this->state( 'posts:post' ) );
		$this->assertSame( array( 'posts:post' ), $this->enqueued_keys() );
	}

	public function test_dispatch_resume_restarts_a_saved_chain_of_another_mode(): void {
		// A saved full chain does not owe the permalink completion event.
		$this->in_flight( 'posts:post', array( 'last_id' => 800 ) );

		$this->backfill->dispatch( 'permalink', true, array( 'post' ) );

		$this->assertSame( 0, $this->state( 'posts:post' )['last_id'] );
		$this->assertSame( 'permalink', $this->state( 'posts:post' )['mode'] );
	}

	public function test_dispatch_without_resume_restarts_over_saved_progress(): void {
		$this->in_flight( 'terms:category', array( 'last_id' => 40, 'started' => false ) );

		$this->backfill->dispatch( 'full', false, array( 'category' ) );

		$this->assertSame( 0, $this->state( 'terms:category' )['last_id'] );
	}

	// ---------------------------------------------------------------------
	// Batches.
	// ---------------------------------------------------------------------

	public function test_the_first_batch_counts_the_chain_once(): void {
		$this->in_flight( 'posts:post' );
		unset( $this->options[ IndexableBackfill::option_for( 'posts:post' ) ]['total'], $this->options[ IndexableBackfill::option_for( 'posts:post' ) ]['max_id'] );
		$this->wpdb->shouldReceive( 'get_col' )->once()->andReturn( array_map( 'strval', range( 1, IndexableBackfill::BATCH_SIZE ) ) );
		$this->sync->shouldReceive( 'sync_post' )->times( IndexableBackfill::BATCH_SIZE );

		$this->backfill->process_batch( 'posts:post' );

		$this->assertSame( 1000, $this->state( 'posts:post' )['total'] );
		$this->assertSame( 10000, $this->state( 'posts:post' )['max_id'] );
		$this->assertCount( 2, $this->queries );
	}

	public function test_full_posts_batch_syncs_each_id_and_reenqueues_its_chain(): void {
		$this->in_flight( 'posts:post' );
		$this->wpdb->shouldReceive( 'get_col' )->once()->andReturn( array_map( 'strval', range( 1, IndexableBackfill::BATCH_SIZE ) ) );
		$this->sync->shouldReceive( 'sync_post' )->times( IndexableBackfill::BATCH_SIZE );

		$this->backfill->process_batch( 'posts:post' );

		$this->assertSame( IndexableBackfill::BATCH_SIZE, $this->state( 'posts:post' )['last_id'] );
		$this->assertSame( array( array( IndexableBackfill::POSTS_HOOK, 'posts:post' ) ), $this->enqueued );
		$this->assertSame( array(), $this->queries, 'A counted chain is never counted again.' );
	}

	/**
	 * A partition chain whose first batch is done: term IDs resolved.
	 */
	private function partition_in_flight( string $key, int $index, array $tt_ids, array $overrides = array() ): void {
		$partition           = self::product_partitions()[ $index ];
		$partition['tt_ids'] = $tt_ids;

		$this->in_flight( $key, $overrides + array( 'partition' => $partition ) );
	}

	public function test_a_partition_chain_checks_its_terms_per_post_inside_an_id_window(): void {
		$this->partition_in_flight( self::PRODUCT_ITEMS, 1, array( 41 ) );

		$this->wpdb->shouldReceive( 'prepare' )
			->once()
			->with(
				Mockery::on(
					static fn( string $sql ): bool => str_contains( $sql, 'p.ID > %d AND p.ID <= %d' )
						&& str_contains( $sql, 'AND EXISTS (SELECT /*+ NO_SEMIJOIN() */ 1 FROM wp_term_relationships tr WHERE tr.object_id = p.ID AND tr.term_taxonomy_id IN (%d))' )
				),
				array( 0, IndexableBackfill::PARTITION_WINDOW, 'product', 41, IndexableBackfill::BATCH_SIZE )
			)
			->andReturn( 'SQL' );
		$this->wpdb->shouldReceive( 'get_col' )->once()->with( 'SQL' )->andReturn( array( '7', '9' ) );
		$this->sync->shouldReceive( 'sync_post' )->twice();

		$this->backfill->process_batch( self::PRODUCT_ITEMS );

		$this->assertNull( $this->state( self::PRODUCT_ITEMS ), 'The window reached the last post, so the chain is done.' );
	}

	public function test_the_not_in_partition_selects_everything_else(): void {
		$this->partition_in_flight( 'posts:product@other', 2, array( 41, 42 ) );

		$this->wpdb->shouldReceive( 'prepare' )
			->once()
			->with(
				Mockery::on( static fn( string $sql ): bool => str_contains( $sql, 'AND NOT EXISTS (SELECT /*+ NO_SEMIJOIN() */ 1' ) && str_contains( $sql, 'tr.term_taxonomy_id IN (%d,%d)' ) ),
				array( 0, IndexableBackfill::PARTITION_WINDOW, 'product', 41, 42, IndexableBackfill::BATCH_SIZE )
			)
			->andReturn( 'SQL' );
		$this->wpdb->shouldReceive( 'get_col' )->once()->andReturn( array() );

		$this->backfill->process_batch( 'posts:product@other' );

		$this->assertNull( $this->state( 'posts:product@other' ) );
	}

	public function test_an_in_partition_whose_terms_do_not_exist_is_empty(): void {
		$this->partition_in_flight( self::PRODUCT_ITEMS, 1, array() );
		$this->wpdb->shouldNotReceive( 'get_col' );

		$this->backfill->process_batch( self::PRODUCT_ITEMS );

		$this->assertNull( $this->state( self::PRODUCT_ITEMS ) );
	}

	public function test_a_sparse_partition_walks_empty_windows_in_one_action(): void {
		// Posts reach ID 100,000; the first two windows hold none of this
		// partition, the third holds one. The chain moves past that window
		// and stays in flight.
		$this->partition_in_flight( self::PRODUCT_ITEMS, 1, array( 41 ), array( 'max_id' => 100000 ) );
		$this->wpdb->shouldReceive( 'get_col' )->times( 3 )->andReturn( array(), array(), array( '60000' ) );
		$this->sync->shouldReceive( 'sync_post' )->once()->with( 60000 );

		$this->backfill->process_batch( self::PRODUCT_ITEMS );

		$this->assertSame( 3 * IndexableBackfill::PARTITION_WINDOW, $this->state( self::PRODUCT_ITEMS )['last_id'] );
		$this->assertSame( array( self::PRODUCT_ITEMS ), $this->enqueued_keys() );
	}

	public function test_a_partition_out_of_time_between_windows_keeps_its_position(): void {
		$backfill = $this->backfill_with_clock( array( 0.0, 1.0, (float) IndexableBackfill::TIME_BUDGET ) );
		$this->partition_in_flight( self::PRODUCT_ITEMS, 1, array( 41 ), array( 'max_id' => 100000 ) );
		$this->wpdb->shouldReceive( 'get_col' )->once()->andReturn( array() );

		$backfill->process_batch( self::PRODUCT_ITEMS );

		$this->assertSame( IndexableBackfill::PARTITION_WINDOW, $this->state( self::PRODUCT_ITEMS )['last_id'] );
		$this->assertSame( array( self::PRODUCT_ITEMS ), $this->enqueued_keys() );
	}

	public function test_a_partitions_first_batch_resolves_its_terms_counts_from_indexes_and_saves_at_once(): void {
		$this->partition_in_flight( self::PRODUCT_ITEMS, 1, array() );
		$state = $this->state( self::PRODUCT_ITEMS );
		unset( $state['total'], $state['max_id'], $state['partition']['tt_ids'] );
		$this->options[ IndexableBackfill::option_for( self::PRODUCT_ITEMS ) ] = $state;

		$this->wpdb->shouldReceive( 'get_col' )->twice()->andReturn( array( '41' ), array_map( 'strval', range( 1, IndexableBackfill::BATCH_SIZE ) ) );
		$this->sync->shouldReceive( 'sync_post' )->times( IndexableBackfill::BATCH_SIZE );

		$this->backfill->process_batch( self::PRODUCT_ITEMS );

		$saved = $this->state( self::PRODUCT_ITEMS );
		$this->assertSame( array( 41 ), $saved['partition']['tt_ids'] );
		$this->assertSame( 1000, $saved['total'] );
		$this->assertSame( 10000, $saved['max_id'] );
		$this->assertStringContainsString( 'FROM wp_term_relationships WHERE term_taxonomy_id IN', implode( "\n", $this->queries ) );
		$this->assertStringNotContainsString( 'EXISTS', implode( "\n", $this->queries ), 'The count never joins per post.' );
	}

	public function test_terms_batch_syncs_term_ids_with_taxonomy_and_saves_the_last_one(): void {
		$this->in_flight( 'terms:category' );

		$rows = array_map( static fn( int $id ): object => (object) array( 'term_id' => (string) $id, 'taxonomy' => 'category' ), range( 1, IndexableBackfill::BATCH_SIZE ) );
		$this->wpdb->shouldReceive( 'get_results' )->once()->andReturn( $rows );
		$this->sync->shouldReceive( 'sync_term' )->times( IndexableBackfill::BATCH_SIZE )->with( Mockery::type( 'int' ), 'category' );

		$this->backfill->process_batch( 'terms:category' );

		$this->assertSame( IndexableBackfill::BATCH_SIZE, $this->state( 'terms:category' )['last_id'] );
		$this->assertSame( array( array( IndexableBackfill::TERMS_HOOK, 'terms:category' ) ), $this->enqueued );
	}

	public function test_a_disabled_subject_finishes_its_chain_without_querying(): void {
		$this->settings->shouldReceive( 'get_enabled_taxonomies' )->andReturn( array( 'category' ) );
		$this->in_flight( 'terms:aucteeno-location' );
		$this->wpdb->shouldNotReceive( 'get_results' );

		$this->backfill->process_batch( 'terms:aucteeno-location' );

		$this->assertNull( $this->state( 'terms:aucteeno-location' ) );
	}

	public function test_process_batch_without_saved_state_is_a_noop(): void {
		$this->wpdb->shouldNotReceive( 'get_col' );

		$this->backfill->process_batch( 'posts:post' );

		$this->assertSame( array(), $this->enqueued );
	}

	public function test_the_handler_survives_action_scheduler_named_arg_dispatch(): void {
		// Action Scheduler dispatches via call_user_func_array( $callback, array( 'chain' => key ) ),
		// which PHP 8 binds as named args. No state, so it is a no-op.
		call_user_func_array( array( $this->backfill, 'handle_chain_action' ), array( 'chain' => 'posts:post' ) );
		$this->backfill->handle_chain_action( array( 'chain' => 'terms:category' ) );

		$this->assertSame( array(), $this->enqueued );
	}

	public function test_posts_batch_stops_at_the_time_budget_and_saves_its_position(): void {
		$backfill = $this->backfill_with_clock( array( 0.0, 1.0, 2.0, (float) IndexableBackfill::TIME_BUDGET ) );
		$this->in_flight( 'posts:post', array( 'last_id' => 100 ) );

		$this->wpdb->shouldReceive( 'get_col' )->once()->andReturn( array_map( 'strval', range( 101, 100 + IndexableBackfill::BATCH_SIZE ) ) );
		$this->sync->shouldReceive( 'sync_post' )->times( 3 );

		$backfill->process_batch( 'posts:post' );

		$this->assertSame( 103, $this->state( 'posts:post' )['last_id'] );
		$this->assertSame( array( 'posts:post' ), $this->enqueued_keys() );
	}

	// ---------------------------------------------------------------------
	// Finishing: the next waiting chain, and permalink completion.
	// ---------------------------------------------------------------------

	public function test_a_finishing_chain_starts_the_next_waiting_one(): void {
		$this->in_flight( 'posts:post' );
		$this->queue( 'posts:post' ); // This batch is running.
		$this->in_flight( 'posts:product' );
		$this->queue( 'posts:product' );
		$this->in_flight( 'terms:category' );
		$this->queue( 'terms:category' );
		$this->in_flight( 'terms:aucteeno-location', array( 'started' => false ) );

		$this->wpdb->shouldReceive( 'get_col' )->once()->andReturn( array() );

		$this->backfill->process_batch( 'posts:post' );

		$this->assertNull( $this->state( 'posts:post' ) );
		$this->assertTrue( $this->state( 'terms:aucteeno-location' )['started'] );
		$this->assertSame( array( 'terms:aucteeno-location' ), $this->enqueued_keys() );
	}

	public function test_a_waiting_chain_another_process_already_started_is_not_started_twice(): void {
		// Two chains finished at once; the other process's swap landed first,
		// so this one's compare-and-swap changes no row.
		$this->in_flight( 'terms:aucteeno-location', array( 'started' => false ) );
		$this->wpdb->shouldReceive( 'query' )->andReturn( 0 );

		$this->assertFalse( $this->backfill->heal() );

		$this->assertSame( array(), $this->enqueued );
	}

	public function test_permalink_rebuild_completes_only_when_its_last_chain_finishes(): void {
		$this->in_flight( 'posts:post', array( 'mode' => 'permalink' ) );
		$this->queue( 'posts:post' );
		$this->in_flight( 'terms:category', array( 'mode' => 'permalink' ) );
		$this->queue( 'terms:category' );
		$this->wpdb->shouldReceive( 'get_col' )->andReturn( array() );
		$this->wpdb->shouldReceive( 'get_results' )->andReturn( array() );

		Actions\expectDone( 'taseo_permalinks_rebuilt' )->once();

		$this->backfill->process_batch( 'terms:category' );
		$this->assertNotNull( $this->state( 'posts:post' ) );

		$this->backfill->process_batch( 'posts:post' );
	}

	public function test_a_full_chain_finishing_fires_nothing(): void {
		$this->in_flight( 'terms:category' );
		$this->wpdb->shouldReceive( 'get_results' )->andReturn( array() );

		Actions\expectDone( 'taseo_permalinks_rebuilt' )->never();

		$this->backfill->process_batch( 'terms:category' );
	}

	public function test_a_permalink_chain_finishing_beside_only_full_chains_completes_the_rebuild(): void {
		$this->in_flight( 'terms:category', array( 'mode' => 'permalink' ) );
		$this->in_flight( 'posts:post', array( 'last_id' => 70 ) );
		$this->queue( 'posts:post' );
		$this->wpdb->shouldReceive( 'get_results' )->andReturn( array() );

		Actions\expectDone( 'taseo_permalinks_rebuilt' )->once();

		$this->backfill->process_batch( 'terms:category' );
	}

	// ---------------------------------------------------------------------
	// Migration of a pre-1.8.0 single chain.
	// ---------------------------------------------------------------------

	public function test_a_legacy_chain_in_its_posts_phase_becomes_every_chain(): void {
		// The production case: the old chain is deep into posts. Every post
		// chain keeps that position (post IDs share one sequence), and the
		// term chains start from the beginning instead of after every post.
		$this->split_products();
		$this->options[ IndexableBackfill::PROGRESS_OPTION ] = array( 'phase' => 'posts', 'last_id' => 1452553, 'mode' => 'permalink', 'heals' => 2 );

		$this->assertTrue( $this->backfill->heal() );

		$this->assertArrayNotHasKey( IndexableBackfill::PROGRESS_OPTION, $this->options );

		foreach ( array( 'posts:post', 'posts:product@aucteeno_auction', self::PRODUCT_ITEMS, 'posts:product@other' ) as $key ) {
			$this->assertSame( 1452553, $this->state( $key )['last_id'], $key );
			$this->assertSame( 'permalink', $this->state( $key )['mode'], $key );
		}

		$this->assertSame( 0, $this->state( 'terms:category' )['last_id'] );
		$this->assertSame( 0, $this->state( 'terms:aucteeno-location' )['last_id'] );
		$this->assertSame( array( 'posts:post', 'posts:product@aucteeno_auction', self::PRODUCT_ITEMS ), $this->enqueued_keys() );
	}

	public function test_a_legacy_chain_in_its_terms_phase_becomes_the_term_chains(): void {
		$this->options[ IndexableBackfill::PROGRESS_OPTION ] = array( 'phase' => 'terms', 'last_id' => 40, 'mode' => 'full' );

		$this->backfill->handle_legacy_action();

		$this->assertNull( $this->state( 'posts:post' ) );
		$this->assertSame( 40, $this->state( 'terms:category' )['last_id'] );
		$this->assertSame( 40, $this->state( 'terms:aucteeno-location' )['last_id'] );
		$this->assertSame( array( 'terms:category', 'terms:aucteeno-location' ), $this->enqueued_keys() );
	}

	public function test_a_legacy_batch_with_nothing_to_migrate_does_nothing(): void {
		$this->backfill->handle_legacy_action();

		$this->assertSame( array(), $this->options );
		$this->assertSame( array(), $this->enqueued );
	}

	public function test_a_process_that_lost_the_migration_race_creates_nothing(): void {
		// Another process deleted the old option between our read and our
		// delete: delete_option() reports nothing removed.
		$this->options[ IndexableBackfill::PROGRESS_OPTION ] = array( 'phase' => 'posts', 'last_id' => 500, 'mode' => 'full' );
		Functions\when( 'delete_option' )->justReturn( false );

		$this->assertFalse( $this->backfill->heal() );

		$this->assertNull( $this->state( 'posts:post' ) );
		$this->assertSame( array(), $this->enqueued );
	}

	// ---------------------------------------------------------------------
	// heal().
	// ---------------------------------------------------------------------

	public function test_heal_reenqueues_a_dead_started_chain_from_its_position(): void {
		$this->in_flight( 'posts:post', array( 'last_id' => 19015, 'mode' => 'permalink' ) );
		$this->in_flight( 'terms:category' );
		$this->queue( 'terms:category' );

		$this->assertTrue( $this->backfill->heal() );

		$this->assertSame( 'posts:post:19015', $this->state( 'posts:post' )['heal_position'] );
		$this->assertSame( 1, $this->state( 'posts:post' )['heals'] );
		$this->assertSame( array( 'posts:post' ), $this->enqueued_keys() );
	}

	public function test_heal_starts_waiting_chains_when_there_is_room(): void {
		$this->in_flight( 'terms:category', array( 'started' => false ) );

		$this->assertTrue( $this->backfill->heal() );

		$this->assertSame( array( 'terms:category' ), $this->enqueued_keys() );
		$this->assertArrayNotHasKey( 'heals', $this->state( 'terms:category' ) );
	}

	public function test_heal_accepts_the_arguments_action_scheduler_failure_hooks_pass(): void {
		$this->in_flight( 'terms:category' );

		$this->assertTrue( call_user_func( array( $this->backfill, 'heal' ), 123, new \stdClass() ) );
	}

	public function test_heal_is_a_noop_without_a_run_in_flight(): void {
		$this->assertFalse( $this->backfill->heal() );
		$this->assertSame( array(), $this->enqueued );
	}

	public function test_heal_counts_repeat_attempts_at_the_same_position(): void {
		$this->in_flight( 'terms:category', array( 'last_id' => 40, 'heal_position' => 'terms:category:40', 'heals' => 2 ) );

		$this->backfill->heal();

		$this->assertSame( 3, $this->state( 'terms:category' )['heals'] );
	}

	public function test_heal_gives_up_on_one_chain_without_blocking_the_others(): void {
		$this->in_flight( 'posts:post', array( 'last_id' => 700, 'heal_position' => 'posts:post:700', 'heals' => IndexableBackfill::MAX_HEALS ) );
		$this->in_flight( 'terms:category', array( 'last_id' => 3 ) );

		$this->assertTrue( $this->backfill->heal() );

		$this->assertSame( array( 'terms:category' ), $this->enqueued_keys() );
	}

	public function test_two_healers_on_one_read_reenqueue_once(): void {
		// The second process acted on the same read; its swap changes no row.
		$this->in_flight( 'posts:post', array( 'last_id' => 500 ) );
		$this->wpdb->shouldReceive( 'query' )->andReturn( 0 );

		$this->assertFalse( $this->backfill->heal() );
		$this->assertSame( array(), $this->enqueued );
	}

	public function test_keys_that_fold_to_the_same_name_get_distinct_options(): void {
		$this->assertNotSame( IndexableBackfill::option_for( 'posts:product@variation' ), IndexableBackfill::option_for( 'posts:product_variation' ) );
		$this->assertNotSame( IndexableBackfill::option_for( 'terms:aucteeno-location' ), IndexableBackfill::option_for( 'terms:aucteeno_location' ) );
		$this->assertStringStartsWith( IndexableBackfill::CHAIN_OPTION_PREFIX . 'terms_aucteeno_location_', IndexableBackfill::option_for( 'terms:aucteeno-location' ) );
	}

	public function test_a_run_list_written_by_another_process_meanwhile_keeps_both_keys(): void {
		// Another dispatch added a chain between our read and our swap: the
		// swap misses, and the retry merges instead of dropping its key.
		$this->in_flight( 'terms:category', array( 'started' => false ) );
		$other = 'terms:aucteeno-location';
		$first = true;

		$this->wpdb->shouldReceive( 'query' )->andReturnUsing(
			function ( array $prepared ) use ( &$first, $other ): int {
				list( , $args ) = $prepared;
				list( $replacement, $name, $expected ) = $args;

				if ( IndexableBackfill::CHAINS_OPTION === $name && $first ) {
					$first = false;
					$this->in_flight( $other, array( 'started' => false ) ); // The other writer lands first.

					return 0;
				}

				if ( serialize( $this->options[ $name ] ?? null ) !== $expected ) {
					return 0;
				}

				$this->options[ $name ] = unserialize( $replacement );

				return 1;
			}
		);
		Filters\expectApplied( 'taseo_backfill_max_concurrent' )->andReturn( 0 );

		$this->backfill->dispatch( 'full', false, array( 'post' ) );

		$this->assertSame( array( 'terms:category', $other, 'posts:post' ), $this->options[ IndexableBackfill::CHAINS_OPTION ] );
	}

	public function test_chain_state_is_never_autoloaded(): void {
		$autoload = array();
		Functions\when( 'update_option' )->alias(
			function ( string $name, $value, $load = null ) use ( &$autoload ): bool {
				$this->options[ $name ] = $value;
				$autoload[ $name ]      = $load;

				return true;
			}
		);

		$this->backfill->dispatch( 'full', false, array( 'post' ) );

		$this->assertFalse( $autoload[ IndexableBackfill::option_for( 'posts:post' ) ] );
	}

	// ---------------------------------------------------------------------
	// get_progress().
	// ---------------------------------------------------------------------

	public function test_get_progress_is_idle_when_nothing_is_in_flight(): void {
		$this->assertSame(
			array( 'phase' => 'idle', 'total' => 0, 'processed' => 0, 'percentage' => 100.0, 'chains' => array() ),
			$this->backfill->get_progress()
		);
	}

	public function test_get_progress_estimates_each_chain_from_its_position_without_counting(): void {
		$this->in_flight( 'posts:post', array( 'last_id' => 2500 ) );
		$this->in_flight( 'terms:category', array( 'started' => false ) );
		unset( $this->options[ IndexableBackfill::option_for( 'terms:category' ) ]['total'] );
		$this->wpdb->shouldNotReceive( 'get_var' );

		$progress = $this->backfill->get_progress();

		$this->assertSame( 'posts+terms', $progress['phase'] );
		$this->assertSame(
			array( 'label' => 'post', 'scope' => 'posts', 'mode' => 'full', 'state' => 'running', 'total' => 1000, 'processed' => 250, 'percentage' => 25.0 ),
			$progress['chains']['posts:post']
		);
		$this->assertSame( 'waiting', $progress['chains']['terms:category']['state'] );
		$this->assertNull( $progress['chains']['terms:category']['total'] );
		$this->assertSame( 1000, $progress['total'] );
		$this->assertSame( 250, $progress['processed'] );
	}

	public function test_a_chain_in_flight_never_reads_as_done(): void {
		$this->in_flight( 'posts:post', array( 'last_id' => 10000 ) );

		$this->assertSame( 99.99, $this->backfill->get_progress()['chains']['posts:post']['percentage'] );
	}

	public function test_get_progress_reports_an_unmigrated_legacy_chain_and_writes_nothing(): void {
		$this->options[ IndexableBackfill::PROGRESS_OPTION ] = array( 'phase' => 'posts', 'last_id' => 40, 'mode' => 'permalink' );

		$progress = $this->backfill->get_progress();

		$this->assertSame( 'posts', $progress['phase'] );
		$this->assertArrayHasKey( 'legacy', $progress['chains'] );
		$this->assertArrayHasKey( IndexableBackfill::PROGRESS_OPTION, $this->options );
		$this->assertSame( array(), $this->enqueued );
	}

	public function test_a_batch_is_bracketed_by_actions_even_when_there_is_nothing_to_do(): void {
		Actions\expectDone( 'taseo_maintenance_started' )->once();
		Actions\expectDone( 'taseo_maintenance_finished' )->once();

		$this->backfill->process_batch( 'posts:post' );
	}

	public function test_a_post_batch_is_announced_once_before_it_is_synced(): void {
		$this->in_flight( 'posts:post', array( 'last_id' => 10 ) );
		$this->wpdb->shouldReceive( 'get_col' )->andReturn( array( '11', '12' ) );

		$announced = false;
		Actions\expectDone( 'taseo_backfill_posts_batch' )->once()->with( array( 11, 12 ) )->whenHappen(
			static function () use ( &$announced ): void {
				$announced = true;
			}
		);
		$this->sync->shouldReceive( 'sync_post' )->twice()->andReturnUsing(
			static function () use ( &$announced ): void {
				self::assertTrue( $announced );
			}
		);

		$this->backfill->process_batch( 'posts:post' );
	}
}
