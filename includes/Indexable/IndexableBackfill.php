<?php
/**
 * Indexable Backfill
 *
 * @package TheAnotherSEO
 * @since 1.0.0
 */

namespace TheAnother\Plugin\SEO\Indexable;

use TheAnother\Plugin\SEO\HookManager;
use TheAnother\Plugin\SEO\Settings\Settings;
use TheAnother\Plugin\SEO\Sitemap\SitemapSweeper;

/**
 * Class IndexableBackfill
 *
 * Mass (re)indexing as self-chaining Action Scheduler job series. One job
 * processes one bounded ID-range slice and enqueues the next; no single
 * request ever processes the whole catalog. Used for: initial backfill on
 * activation, the admin rescan buttons, WP-CLI `wp taseo rescan`, and
 * permalink-structure rebuilds.
 *
 * Since 1.8.0 the work is split into chains, one per subject: each enabled
 * post type (`posts:<type>`) and each enabled taxonomy (`terms:<taxonomy>`).
 * A plugin can split one post type further through `taseo_backfill_partitions`
 * (`posts:<type>@<partition>`), each partition limited by terms of a taxonomy;
 * aucteeno-nexus uses it to give auctions, lots and other products their own
 * chains. Each chain has its own saved position, self-heal and progress, and
 * up to MAX_CONCURRENT run at once; the others wait and start as chains
 * finish, so the backfill never takes every Action Scheduler worker. Before
 * 1.8.0 one chain did every post and only then the terms.
 *
 * A chain survives a killed worker: its state option is the source of truth,
 * and heal() re-enqueues a started chain whenever its state exists but no
 * batch of it is pending or running.
 */
class IndexableBackfill {

	/**
	 * Pre-1.8.0 hook of the single posts-then-terms chain. Still handled, so a
	 * batch queued by an older version migrates instead of being dropped.
	 *
	 * @var string
	 */
	public const HOOK = 'taseo_backfill_batch';

	/**
	 * Hook of every post chain; the chain key is the action's argument.
	 *
	 * @var string
	 */
	public const POSTS_HOOK = 'taseo_backfill_posts';

	/**
	 * Hook of every term chain; the chain key is the action's argument.
	 *
	 * @var string
	 */
	public const TERMS_HOOK = 'taseo_backfill_terms';

	/**
	 * Action Scheduler group.
	 *
	 * @var string
	 */
	public const GROUP = 'taseo';

	/**
	 * Scope of post chains.
	 *
	 * @var string
	 */
	public const SCOPE_POSTS = 'posts';

	/**
	 * Scope of term chains.
	 *
	 * @var string
	 */
	public const SCOPE_TERMS = 'terms';

	/**
	 * Every scope, in display order.
	 *
	 * @var array<int, string>
	 */
	public const SCOPES = array( self::SCOPE_POSTS, self::SCOPE_TERMS );

	/**
	 * Rows per job.
	 *
	 * @var int
	 */
	public const BATCH_SIZE = 500;

	/**
	 * Pre-1.8.0 progress option of the single chain. Read once to migrate it
	 * into chains, then deleted.
	 *
	 * @var string
	 */
	public const PROGRESS_OPTION = 'taseo_backfill_progress';

	/**
	 * Keys of the chains of the current run, in start order. Written by
	 * dispatch() and the migration only, so parallel chains never write it.
	 * A key whose state option is gone has finished.
	 *
	 * @var string
	 */
	public const CHAINS_OPTION = 'taseo_backfill_chains';

	/**
	 * Prefix of the per-chain state options.
	 *
	 * @var string
	 */
	public const CHAIN_OPTION_PREFIX = 'taseo_backfill_chain_';

	/**
	 * Chains running at once by default (filter: taseo_backfill_max_concurrent).
	 * Each batch holds an Action Scheduler worker for up to TIME_BUDGET, and
	 * other plugins' queues need workers too.
	 *
	 * @var int
	 */
	public const MAX_CONCURRENT = 3;

	/**
	 * Post IDs one partition query looks at. A partition query checks every
	 * post of its type in the range against term_relationships, so the range
	 * is bounded: a sparse partition (or the empty "other products" one) is
	 * walked window by window instead of in one scan of the whole type.
	 *
	 * @var int
	 */
	public const PARTITION_WINDOW = 25000;

	/**
	 * Seconds one batch may spend syncing before it saves its position and
	 * hands the rest to the next action. Well inside Action Scheduler's
	 * 300-second failure window, so a slow batch is never marked failed.
	 *
	 * @var int
	 */
	public const TIME_BUDGET = 120;

	/**
	 * Re-enqueues heal() makes at one unchanged position of a chain before it
	 * gives up on that chain.
	 *
	 * @var int
	 */
	public const MAX_HEALS = 5;

	/**
	 * Per-chain results of dispatch().
	 *
	 * @var string
	 */
	public const DISPATCH_QUEUED  = 'queued';
	public const DISPATCH_STARTED = 'started';
	public const DISPATCH_RESUMED = 'resumed';
	public const DISPATCH_WAITING = 'waiting';

	/**
	 * Monotonic-enough clock in seconds (injectable for tests).
	 *
	 * @var \Closure(): float
	 */
	private readonly \Closure $clock;

	/**
	 * Constructor.
	 *
	 * @param IndexableSync $sync     Sync (provides the per-object recompute unit).
	 * @param Settings      $settings Settings.
	 * @param \Closure|null $clock    Clock returning seconds as a float; defaults to microtime(true).
	 */
	public function __construct(
		private readonly IndexableSync $sync,
		private readonly Settings $settings,
		?\Closure $clock = null
	) {
		$this->clock = $clock ?? static fn(): float => microtime( true );
	}

	/**
	 * Register the Action Scheduler callbacks.
	 *
	 * @param HookManager $hook_manager Hook manager.
	 * @return void
	 */
	public function init( HookManager $hook_manager ): void {
		$hook_manager->register_action( self::POSTS_HOOK, array( $this, 'handle_chain_action' ) );
		$hook_manager->register_action( self::TERMS_HOOK, array( $this, 'handle_chain_action' ) );
		$hook_manager->register_action( self::HOOK, array( $this, 'handle_legacy_action' ) );

		// Self-heal. Action Scheduler fires these when it gives up on an
		// action: a timeout (the worker was killed mid-batch), an exception,
		// or a fatal. heal() returns after two autoloaded get_option() calls
		// when no run is in flight. The 5-minute sitemap sweep is the
		// backstop for a failure whose hook never ran.
		$hook_manager->register_action( 'action_scheduler_failed_action', array( $this, 'heal' ) );
		$hook_manager->register_action( 'action_scheduler_failed_execution', array( $this, 'heal' ) );
		$hook_manager->register_action( 'action_scheduler_unexpected_shutdown', array( $this, 'heal' ) );
		$hook_manager->register_action( SitemapSweeper::HOOK, array( $this, 'heal' ) );
	}

	// ---------------------------------------------------------------------
	// Chain catalogue.
	// ---------------------------------------------------------------------

	/**
	 * The chains a full rescan runs today, keyed by chain key.
	 *
	 * One per enabled post type, or one per partition when
	 * `taseo_backfill_partitions` splits it, then one per enabled taxonomy.
	 *
	 * @return array<string, array<string, mixed>> Chain definitions.
	 */
	public function chains(): array {
		$chains = array();

		foreach ( $this->settings->get_enabled_post_types() as $post_type ) {
			$post_type  = (string) $post_type;
			$partitions = self::valid_partitions(
				/**
				 * Filters how one post type's rescan is split into chains.
				 *
				 * Return a list of partitions, each limited to posts with (IN)
				 * or without (NOT IN) any of the given terms of a taxonomy:
				 *
				 *     array(
				 *         'name'     => 'aucteeno_item',              // sanitize_key()d, unique
				 *         'label'    => 'Lots',                       // optional, for display
				 *         'taxonomy' => 'product_type',
				 *         'terms'    => array( 'aucteeno-ext-item' ), // term slugs
				 *         'operator' => 'IN',                         // or 'NOT IN'
				 *     )
				 *
				 * Together the partitions must cover every post of the type
				 * (add a NOT IN partition for "everything else"): posts in no
				 * partition are not rescanned. An invalid list is ignored and
				 * the post type runs as one chain.
				 *
				 * @since 1.8.0
				 *
				 * @param array<int, array<string, mixed>> $partitions Partitions; empty for one chain.
				 * @param string                           $post_type  Post type.
				 */
				apply_filters( 'taseo_backfill_partitions', array(), $post_type )
			);

			if ( array() === $partitions ) {
				$key            = self::SCOPE_POSTS . ':' . $post_type;
				$chains[ $key ] = array(
					'key'     => $key,
					'scope'   => self::SCOPE_POSTS,
					'subject' => $post_type,
					'label'   => $post_type,
				);
				continue;
			}

			foreach ( $partitions as $partition ) {
				$key            = self::SCOPE_POSTS . ':' . $post_type . '@' . $partition['name'];
				$chains[ $key ] = array(
					'key'       => $key,
					'scope'     => self::SCOPE_POSTS,
					'subject'   => $post_type,
					'label'     => $partition['label'],
					'partition' => $partition,
				);
			}
		}

		foreach ( $this->settings->get_enabled_taxonomies() as $taxonomy ) {
			$key            = self::SCOPE_TERMS . ':' . $taxonomy;
			$chains[ $key ] = array(
				'key'     => $key,
				'scope'   => self::SCOPE_TERMS,
				'subject' => (string) $taxonomy,
				'label'   => (string) $taxonomy,
			);
		}

		return $chains;
	}

	/**
	 * Validate a taseo_backfill_partitions result.
	 *
	 * All or nothing: one malformed partition, or two with the same name,
	 * voids the list, because a partial split would leave posts unscanned.
	 *
	 * @param mixed $partitions Filter result.
	 * @return array<int, array{name: string, label: string, taxonomy: string, terms: array<int, string>, operator: string}>
	 */
	private static function valid_partitions( $partitions ): array {
		if ( ! is_array( $partitions ) || array() === $partitions ) {
			return array();
		}

		$valid = array();

		foreach ( $partitions as $partition ) {
			if ( ! is_array( $partition ) ) {
				return array();
			}

			$name     = sanitize_key( (string) ( $partition['name'] ?? '' ) );
			$taxonomy = sanitize_key( (string) ( $partition['taxonomy'] ?? '' ) );
			$operator = strtoupper( (string) ( $partition['operator'] ?? 'IN' ) );
			$terms    = is_array( $partition['terms'] ?? null )
				? array_values( array_filter( array_map( static fn( $term ): string => sanitize_title( (string) $term ), $partition['terms'] ) ) )
				: array();

			if ( '' === $name || isset( $valid[ $name ] ) || '' === $taxonomy || array() === $terms || ! in_array( $operator, array( 'IN', 'NOT IN' ), true ) ) {
				return array();
			}

			$valid[ $name ] = array(
				'name'     => $name,
				'label'    => '' !== (string) ( $partition['label'] ?? '' ) ? (string) $partition['label'] : $name,
				'taxonomy' => $taxonomy,
				'terms'    => $terms,
				'operator' => $operator,
			);
		}

		return array_values( $valid );
	}

	/**
	 * Whether a chain matches a selector.
	 *
	 * A selector is a scope (`posts`, `terms`), a subject (a post type or
	 * taxonomy name), a partition name, or a whole chain key.
	 *
	 * @param array<string, mixed> $chain    Chain definition.
	 * @param string               $selector Selector.
	 * @return bool
	 */
	public static function chain_matches( array $chain, string $selector ): bool {
		return in_array(
			$selector,
			array( $chain['key'], $chain['scope'], $chain['subject'], $chain['partition']['name'] ?? null ),
			true
		);
	}

	/**
	 * Hook of a chain key's scope.
	 *
	 * @param string $key Chain key, or a scope.
	 * @return string
	 */
	public static function hook_for( string $key ): string {
		return self::SCOPE_TERMS === $key || str_starts_with( $key, self::SCOPE_TERMS . ':' ) ? self::TERMS_HOOK : self::POSTS_HOOK;
	}

	/**
	 * State option of a chain key.
	 *
	 * @param string $key Chain key.
	 * @return string
	 */
	public static function option_for( string $key ): string {
		// The readable part folds ':', '@' and '-' to '_', so two keys can
		// share it (posts:product@variation vs posts:product_variation); the
		// hash keeps their options apart.
		return self::CHAIN_OPTION_PREFIX
			. substr( (string) preg_replace( '/[^a-z0-9_]+/', '_', strtolower( $key ) ), 0, 120 )
			. '_' . substr( md5( $key ), 0, 8 );
	}

	// ---------------------------------------------------------------------
	// Dispatch, migration, scheduling.
	// ---------------------------------------------------------------------

	/**
	 * Start, restart or resume chains.
	 *
	 * Selects the chains of chains() that match any of $selectors (all when
	 * empty) and none of $exclude. A chain already queued is left alone. With
	 * $resume, a chain whose saved state is of the same mode continues from
	 * it; otherwise it restarts from the first row. Selected chains join the
	 * run; up to the concurrency limit start now, the rest wait.
	 *
	 * @param string             $mode    'full' or 'permalink'.
	 * @param bool               $resume  Continue saved chains of the same mode.
	 * @param array<int, string> $selectors Selectors to run; empty for all.
	 * @param array<int, string> $exclude   Selectors to leave out.
	 * @return array<string, string> One DISPATCH_* constant per selected chain.
	 */
	public function dispatch( string $mode = 'full', bool $resume = false, array $selectors = array(), array $exclude = array() ): array {
		$this->migrate_legacy_progress();

		$selected = array();

		foreach ( $this->chains() as $key => $chain ) {
			$included = array() === $selectors || array() !== array_filter( $selectors, static fn( string $selector ): bool => self::chain_matches( $chain, $selector ) );
			$excluded = array() !== array_filter( $exclude, static fn( string $selector ): bool => self::chain_matches( $chain, $selector ) );

			if ( $included && ! $excluded ) {
				$selected[ $key ] = $chain;
			}
		}

		$results = array();

		foreach ( $selected as $key => $chain ) {
			if ( $this->is_queued( $key ) ) {
				$results[ $key ] = self::DISPATCH_QUEUED;
				continue;
			}

			$state = $resume ? $this->get_state( $key ) : null;

			if ( null !== $state && ( $state['mode'] ?? null ) === $mode ) {
				// A manual resume clears the heal cap, so a chain that heal()
				// gave up on can be pushed on once the cause is fixed.
				unset( $state['heal_position'], $state['heals'] );
				$state['started'] = false;
				update_option( self::option_for( $key ), $state, false );
				$results[ $key ] = self::DISPATCH_RESUMED;
				continue;
			}

			update_option( self::option_for( $key ), self::fresh_state( $chain, $mode, 0 ), false );
			$results[ $key ] = self::DISPATCH_STARTED;
		}

		if ( array() === $results ) {
			return array();
		}

		$this->add_to_run( array_keys( $selected ) );
		$started = $this->start_waiting_chains();

		foreach ( $results as $key => $result ) {
			if ( self::DISPATCH_QUEUED !== $result && ! in_array( $key, $started, true ) ) {
				$results[ $key ] = self::DISPATCH_WAITING;
			}
		}

		return $results;
	}

	/**
	 * Initial state of a chain.
	 *
	 * @param array<string, mixed> $chain   Chain definition.
	 * @param string               $mode    'full' or 'permalink'.
	 * @param int                  $last_id Position to start after.
	 * @return array<string, mixed>
	 */
	private static function fresh_state( array $chain, string $mode, int $last_id ): array {
		return array(
			'key'       => $chain['key'],
			'scope'     => $chain['scope'],
			'subject'   => $chain['subject'],
			'label'     => $chain['label'],
			'partition' => $chain['partition'] ?? null,
			'mode'      => $mode,
			'last_id'   => $last_id,
			'started'   => false,
		);
	}

	/**
	 * Add chain keys to the current run, keeping its order.
	 *
	 * Keys whose chain has finished (no state) are dropped on the way.
	 *
	 * @param array<int, string> $keys Chain keys.
	 * @return void
	 */
	private function add_to_run( array $keys ): void {
		// Read-change-write with a compare-and-swap, retried: a dispatch and
		// the deploy-time migration (or two dispatches) can run at once, and
		// a plain write would drop the other's keys, orphaning their chains.
		for ( $attempt = 0; $attempt < 5; $attempt++ ) {
			wp_cache_delete( self::CHAINS_OPTION, 'options' );
			$current = get_option( self::CHAINS_OPTION, false );
			$run     = array();

			foreach ( array_merge( is_array( $current ) ? $current : array(), $keys ) as $key ) {
				if ( is_string( $key ) && ! in_array( $key, $run, true ) && null !== $this->get_state( $key ) ) {
					$run[] = $key;
				}
			}

			if ( false === $current ) {
				if ( add_option( self::CHAINS_OPTION, $run, '', false ) ) {
					return;
				}

				continue;
			}

			if ( $run === $current || $this->swap_option( self::CHAINS_OPTION, $current, $run ) ) {
				return;
			}
		}
	}

	/**
	 * Keys of the current run.
	 *
	 * @return array<int, string>
	 */
	private function run_keys(): array {
		$run = get_option( self::CHAINS_OPTION, array() );

		return is_array( $run ) ? array_values( array_filter( $run, 'is_string' ) ) : array();
	}

	/**
	 * Enqueue waiting chains while fewer than the limit are running.
	 *
	 * A chain is waiting when its state says it has not been started; one
	 * that was started and has nothing queued is dead, and is heal()'s.
	 *
	 * @return array<int, string> Keys of the chains started now.
	 */
	private function start_waiting_chains(): array {
		$limit   = max( 1, (int) apply_filters( 'taseo_backfill_max_concurrent', self::MAX_CONCURRENT ) );
		$running = 0;
		$waiting = array();

		foreach ( $this->run_keys() as $key ) {
			$state = $this->get_state( $key );

			if ( null === $state ) {
				continue;
			}

			if ( $this->is_queued( $key ) ) {
				++$running;
			} elseif ( empty( $state['started'] ) ) {
				$waiting[ $key ] = $state;
			}
		}

		$started = array();

		foreach ( $waiting as $key => $state ) {
			if ( $running >= $limit ) {
				break;
			}

			// Two chains finishing at once both run this; only the process
			// whose swap lands starts the chain, or it would run twice.
			if ( ! $this->claim( $key, $state, array( 'started' => true ) + $state ) ) {
				continue;
			}

			$this->enqueue( $key );
			$started[] = $key;
			++$running;
		}

		return $started;
	}

	/**
	 * Replace a chain's state only if it is still what the caller read.
	 *
	 * A compare-and-swap on the option row: the UPDATE matches the old
	 * serialized value, so of two processes acting on the same read, one
	 * changes a row and the other changes none. update_option() cannot do
	 * this; it writes whatever it is given.
	 *
	 * @param string               $key         Chain key.
	 * @param array<string, mixed> $expected    State the caller read.
	 * @param array<string, mixed> $replacement State to write.
	 * @return bool Whether this process made the change.
	 */
	private function claim( string $key, array $expected, array $replacement ): bool {
		return $this->swap_option( self::option_for( $key ), $expected, $replacement );
	}

	/**
	 * Compare-and-swap one option row (see claim()).
	 *
	 * @param string $option      Option name.
	 * @param mixed  $expected    Value the caller read.
	 * @param mixed  $replacement Value to write.
	 * @return bool Whether this process made the change.
	 */
	private function swap_option( string $option, $expected, $replacement ): bool {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$changed = $wpdb->query(
			$wpdb->prepare(
				"UPDATE {$wpdb->options} SET option_value = %s WHERE option_name = %s AND option_value = %s",
				maybe_serialize( $replacement ),
				$option,
				maybe_serialize( $expected )
			)
		);

		// These options are not autoloaded, so the per-option cache entry is
		// the only copy to drop.
		wp_cache_delete( $option, 'options' );

		return 1 === (int) $changed;
	}

	/**
	 * Move a pre-1.8.0 single-chain position into chains.
	 *
	 * The old chain did all posts, then all terms. Post IDs come from one
	 * sequence for every post type, so a chain in its posts phase becomes
	 * every post chain at the same position, plus every term chain from the
	 * start; one in its terms phase becomes the term chains at the same term
	 * position. A chain that already has its own state keeps it.
	 *
	 * @return bool Whether anything was migrated.
	 */
	private function migrate_legacy_progress(): bool {
		$legacy = get_option( self::PROGRESS_OPTION, false );

		if ( ! is_array( $legacy ) ) {
			return false;
		}

		// The delete is the claim. heal() runs on every worker (failure hooks,
		// the sweep), so two processes can read the old option at once; only
		// the one whose DELETE removed the row goes on, or both would create
		// the chains.
		if ( ! delete_option( self::PROGRESS_OPTION ) ) {
			return false;
		}

		$mode        = (string) ( $legacy['mode'] ?? 'full' );
		$terms_phase = 'terms' === ( $legacy['phase'] ?? 'posts' );
		$last_id     = (int) ( $legacy['last_id'] ?? 0 );
		$keys        = array();

		foreach ( $this->chains() as $key => $chain ) {
			if ( $terms_phase && self::SCOPE_POSTS === $chain['scope'] ) {
				continue;
			}

			if ( null === $this->get_state( $key ) ) {
				$position = self::SCOPE_POSTS === $chain['scope'] || $terms_phase ? $last_id : 0;
				update_option( self::option_for( $key ), self::fresh_state( $chain, $mode, $position ), false );
			}

			$keys[] = $key;
		}

		$this->add_to_run( $keys );
		$this->start_waiting_chains();

		return true;
	}

	// ---------------------------------------------------------------------
	// Action Scheduler entry points.
	// ---------------------------------------------------------------------

	/**
	 * Entry point of both chain hooks.
	 *
	 * Enqueued args are array( 'chain' => key ), which PHP 8 binds as the
	 * named parameter $chain when Action Scheduler dispatches via
	 * call_user_func_array.
	 *
	 * @param mixed $chain Chain key (named-arg binding), or array args.
	 * @return void
	 */
	public function handle_chain_action( $chain = '' ): void {
		if ( is_array( $chain ) ) {
			$chain = $chain['chain'] ?? '';
		}

		$this->process_batch( (string) $chain );
	}

	/**
	 * Entry point of a batch queued by a pre-1.8.0 version.
	 *
	 * Migrates the single chain into chains and starts them; the work this
	 * batch would have done is their first batches.
	 *
	 * @return void
	 */
	public function handle_legacy_action(): void {
		$this->migrate_legacy_progress();
	}

	/**
	 * Re-enqueue started chains that lost their next action, and start
	 * waiting chains while there is room.
	 *
	 * A started chain whose state exists but which has no batch pending or
	 * running is dead (its action was killed or failed before it enqueued the
	 * next one). It is re-enqueued from its saved position, at most MAX_HEALS
	 * times per position. Also migrates a pre-1.8.0 chain, whose own hook may
	 * never run again.
	 *
	 * Hooked to Action Scheduler failure hooks, which pass arguments this
	 * method does not need.
	 *
	 * @return bool Whether a batch was enqueued.
	 */
	public function heal(): bool {
		if ( ! function_exists( 'as_has_scheduled_action' ) || ! function_exists( 'as_enqueue_async_action' ) ) {
			return false;
		}

		$enqueued = $this->migrate_legacy_progress();

		foreach ( $this->run_keys() as $key ) {
			$state = $this->get_state( $key );

			if ( null === $state || empty( $state['started'] ) || $this->is_queued( $key ) ) {
				continue;
			}

			$position = $key . ':' . (int) ( $state['last_id'] ?? 0 );
			$heals    = ( $state['heal_position'] ?? '' ) === $position ? (int) ( $state['heals'] ?? 0 ) : 0;

			if ( $heals >= self::MAX_HEALS ) {
				continue;
			}

			$healed                  = $state;
			$healed['heal_position'] = $position;
			$healed['heals']         = $heals + 1;

			// Failure hooks and the sweep run on every worker; only the
			// process whose swap lands re-enqueues, or the chain would run
			// twice over the same range.
			if ( ! $this->claim( $key, $state, $healed ) ) {
				continue;
			}

			$this->enqueue( $key );
			$enqueued = true;
		}

		if ( array() !== $this->start_waiting_chains() ) {
			$enqueued = true;
		}

		return $enqueued;
	}

	// ---------------------------------------------------------------------
	// Batches.
	// ---------------------------------------------------------------------

	/**
	 * Process one slice of a chain, then re-enqueue or finish.
	 *
	 * @param string $key Chain key.
	 * @return void
	 */
	public function process_batch( string $key ): void {
		/**
		 * Fires before maintenance (a backfill or rebuild step, orphan
		 * cleaning) writes rows, so a listener can tell those writes from
		 * real changes.
		 *
		 * @since 1.11.0
		 */
		do_action( 'taseo_maintenance_started' );

		try {
			$this->run_batch( $key );
		} finally {
			/**
			 * Fires when the step is over, however it ended.
			 *
			 * @since 1.11.0
			 */
			do_action( 'taseo_maintenance_finished' );
		}
	}

	/**
	 * One slice of a chain.
	 *
	 * @param string $key Chain key.
	 * @return void
	 */
	private function run_batch( string $key ): void {
		$state = $this->get_state( $key );

		if ( null === $state ) {
			return;
		}

		if ( ! isset( $state['total'] ) ) {
			// Counted once, here in the worker rather than on the settings
			// page, from indexes only, and saved before any slice is read so
			// a batch that dies later never repeats it. A partition's term
			// IDs are resolved here too, once.
			if ( isset( $state['partition'] ) && is_array( $state['partition'] ) ) {
				$state['partition']['tt_ids'] = $this->term_taxonomy_ids( $state['partition'] );
			}

			$state['total']  = $this->count_chain( $state );
			$state['max_id'] = $this->max_id( (string) $state['scope'] );
			update_option( self::option_for( $key ), $state, false );
		}

		$started   = ( $this->clock )();
		$terms     = self::SCOPE_TERMS === $state['scope'];
		$partition = ! $terms && isset( $state['partition'] ) && is_array( $state['partition'] ) ? $state['partition'] : null;
		$window_to = null;

		if ( $terms ) {
			$rows = $this->next_term_rows( (int) $state['last_id'], (string) $state['subject'] );
		} elseif ( null === $partition ) {
			$rows = $this->next_post_ids( (int) $state['last_id'], (string) $state['subject'] );
		} else {
			// Walk windows until one has rows, the posts run out, or the
			// budget does: an empty or sparse partition moves on in one
			// action instead of finishing on its first empty window.
			$ceiling   = max( (int) $state['max_id'], $this->max_id( self::SCOPE_POSTS ) );
			$window_to = (int) $state['last_id'];
			$rows      = array();

			while ( array() === $rows && $window_to < $ceiling && ! $this->over_budget( $started ) ) {
				$from      = $window_to;
				$window_to = $from + self::PARTITION_WINDOW;
				$rows      = $this->next_partition_ids( $from, $window_to, (string) $state['subject'], $partition );
			}

			if ( array() === $rows && $window_to < $ceiling ) {
				// Out of time between windows: keep the position.
				$state['last_id'] = $window_to;
				update_option( self::option_for( $key ), $state, false );
				$this->enqueue( $key );

				return;
			}
		}

		if ( ! $terms && array() !== $rows ) {
			/**
			 * Fires before a batch of posts is synced one by one, so a
			 * listener can look the whole batch up at once.
			 * `taseo_maintenance_finished` ends the batch.
			 *
			 * @since 1.13.0
			 *
			 * @param array<int, int> $post_ids Post IDs of the batch.
			 */
			do_action( 'taseo_backfill_posts_batch', array_map( 'intval', $rows ) );
		}

		foreach ( $rows as $row ) {
			if ( $terms ) {
				$this->sync->sync_term( (int) $row->term_id, (string) $row->taxonomy );
				$id = (int) $row->term_id;
			} else {
				$this->sync->sync_post( (int) $row );
				$id = (int) $row;
			}

			if ( $this->over_budget( $started ) ) {
				// Out of time: save the position reached and let the next
				// action pick up the rest of this slice.
				$state['last_id'] = $id;
				update_option( self::option_for( $key ), $state, false );
				$this->enqueue( $key );

				return;
			}
		}

		if ( count( $rows ) < self::BATCH_SIZE ) {
			if ( null === $window_to ) {
				$this->finish( $key, (string) $state['mode'] );

				return;
			}

			// A partition window that held fewer rows than a batch is
			// exhausted: carry on after it, unless it reached the last post.
			if ( $window_to >= max( (int) $state['max_id'], $this->max_id( self::SCOPE_POSTS ) ) ) {
				$this->finish( $key, (string) $state['mode'] );

				return;
			}

			$state['last_id'] = $window_to;
			update_option( self::option_for( $key ), $state, false );
			$this->enqueue( $key );

			return;
		}

		$last             = end( $rows );
		$state['last_id'] = $terms ? (int) $last->term_id : (int) $last;
		update_option( self::option_for( $key ), $state, false );
		$this->enqueue( $key );
	}

	/**
	 * End a chain, start the next waiting one, and complete a permalink
	 * rebuild when this was its last chain.
	 *
	 * The other chains' states have to be read fresh: this request may hold a
	 * cached copy from before another chain finished on another worker, and
	 * that stale copy could make the last two chains wait for each other so
	 * the event would never fire. Their cache entries are dropped first. Two
	 * chains finishing at the same instant may both fire the event; its
	 * listeners mark files dirty, so twice is harmless.
	 *
	 * @param string $key  Chain key.
	 * @param string $mode 'full' or 'permalink'.
	 * @return void
	 */
	private function finish( string $key, string $mode ): void {
		delete_option( self::option_for( $key ) );

		$permalink_pending = false;

		foreach ( $this->run_keys() as $other ) {
			if ( $other === $key ) {
				continue;
			}

			wp_cache_delete( self::option_for( $other ), 'options' );
			$other_state = $this->get_state( $other );

			if ( null !== $other_state && 'permalink' === ( $other_state['mode'] ?? null ) ) {
				$permalink_pending = true;
			}
		}

		$this->start_waiting_chains();

		if ( 'permalink' !== $mode || $permalink_pending ) {
			return;
		}

		/**
		 * Fires when a permalink rebuild has refreshed every row.
		 * The sitemap module marks all chunk files dirty on this.
		 *
		 * @since 1.0.0
		 */
		do_action( 'taseo_permalinks_rebuilt' );
	}

	/**
	 * Saved state of a chain, or null when it is not in flight.
	 *
	 * @param string $key Chain key.
	 * @return array<string, mixed>|null
	 */
	private function get_state( string $key ): ?array {
		$state = get_option( self::option_for( $key ), false );

		return is_array( $state ) ? $state : null;
	}

	/**
	 * Whether a batch of the chain is pending or running.
	 *
	 * @param string $key Chain key.
	 * @return bool
	 */
	public function is_queued( string $key ): bool {
		return (bool) as_has_scheduled_action( self::hook_for( $key ), array( 'chain' => $key ), self::GROUP );
	}

	/**
	 * Enqueue the next batch of a chain.
	 *
	 * @param string $key Chain key.
	 * @return void
	 */
	private function enqueue( string $key ): void {
		as_enqueue_async_action( self::hook_for( $key ), array( 'chain' => $key ), self::GROUP );
	}

	/**
	 * Whether this batch has used up its TIME_BUDGET.
	 *
	 * @param float $started Clock reading when the batch started.
	 * @return bool
	 */
	private function over_budget( float $started ): bool {
		return ( ( $this->clock )() - $started ) >= self::TIME_BUDGET;
	}

	/**
	 * The term_taxonomy_ids of a partition's terms.
	 *
	 * @param array<string, mixed> $partition Partition.
	 * @return array<int, int>
	 */
	private function term_taxonomy_ids( array $partition ): array {
		global $wpdb;

		$terms        = array_map( 'strval', (array) $partition['terms'] );
		$placeholders = implode( ',', array_fill( 0, count( $terms ), '%s' ) );

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber
		$ids = $wpdb->get_col(
			$wpdb->prepare(
				"SELECT tt.term_taxonomy_id FROM {$wpdb->term_taxonomy} tt
				INNER JOIN {$wpdb->terms} t ON t.term_id = tt.term_id
				WHERE tt.taxonomy = %s AND t.slug IN ({$placeholders})",
				array_merge( array( (string) $partition['taxonomy'] ), $terms )
			)
		);
		// phpcs:enable

		return array_values( array_map( 'intval', is_array( $ids ) ? $ids : array() ) );
	}

	/**
	 * Next slice of post IDs of a post type, by ID range.
	 *
	 * @param int    $last_id   Last processed post ID.
	 * @param string $post_type Post type.
	 * @return array<int, string> Post IDs.
	 */
	private function next_post_ids( int $last_id, string $post_type ): array {
		global $wpdb;

		if ( ! in_array( $post_type, $this->settings->get_enabled_post_types(), true ) ) {
			return array(); // Disabled since the chain started: finish it.
		}

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$ids = $wpdb->get_col(
			$wpdb->prepare(
				"SELECT ID FROM {$wpdb->posts}
				WHERE ID > %d AND post_type = %s AND post_status NOT IN ('auto-draft', 'inherit')
				ORDER BY ID ASC
				LIMIT %d",
				$last_id,
				$post_type,
				self::BATCH_SIZE
			)
		);
		// phpcs:enable

		return is_array( $ids ) ? $ids : array();
	}

	/**
	 * Post IDs of one partition within an ID window.
	 *
	 * The term check is a correlated EXISTS on term_relationships' primary
	 * key (object_id, term_taxonomy_id), one index lookup per candidate post.
	 * NO_SEMIJOIN keeps MySQL from turning it into a semi-join, which may
	 * materialise every relationship of the terms (millions of rows) for each
	 * batch; the window bounds how many posts one query looks at.
	 *
	 * @param int                  $after     Exclusive lower ID bound.
	 * @param int                  $until     Inclusive upper ID bound.
	 * @param string               $post_type Post type.
	 * @param array<string, mixed> $partition Partition, with tt_ids resolved.
	 * @return array<int, string> Post IDs.
	 */
	private function next_partition_ids( int $after, int $until, string $post_type, array $partition ): array {
		global $wpdb;

		if ( ! in_array( $post_type, $this->settings->get_enabled_post_types(), true ) ) {
			return array();
		}

		$tt_ids = array_map( 'intval', (array) ( $partition['tt_ids'] ?? array() ) );
		$not    = 'NOT IN' === $partition['operator'];

		if ( array() === $tt_ids && ! $not ) {
			return array(); // None of its terms exist: an IN partition is empty.
		}

		$term_sql    = '';
		$term_values = array();

		if ( array() !== $tt_ids ) {
			$term_sql    = sprintf(
				" AND %s (SELECT /*+ NO_SEMIJOIN() */ 1 FROM {$wpdb->term_relationships} tr WHERE tr.object_id = p.ID AND tr.term_taxonomy_id IN (%s))",
				$not ? 'NOT EXISTS' : 'EXISTS',
				implode( ',', array_fill( 0, count( $tt_ids ), '%d' ) )
			);
			$term_values = $tt_ids;
		}

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber
		$ids = $wpdb->get_col(
			$wpdb->prepare(
				"SELECT p.ID FROM {$wpdb->posts} p
				WHERE p.ID > %d AND p.ID <= %d AND p.post_type = %s AND p.post_status NOT IN ('auto-draft', 'inherit'){$term_sql}
				ORDER BY p.ID ASC
				LIMIT %d",
				array_merge( array( $after, $until, $post_type ), $term_values, array( self::BATCH_SIZE ) )
			)
		);
		// phpcs:enable

		return is_array( $ids ) ? $ids : array();
	}

	/**
	 * Next slice of term rows of a taxonomy, by ID range.
	 *
	 * @param int    $last_id  Last processed term ID.
	 * @param string $taxonomy Taxonomy.
	 * @return array<int, object> Rows with term_id + taxonomy.
	 */
	private function next_term_rows( int $last_id, string $taxonomy ): array {
		global $wpdb;

		if ( ! in_array( $taxonomy, $this->settings->get_enabled_taxonomies(), true ) ) {
			return array(); // Disabled since the chain started: finish it.
		}

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT t.term_id, tt.taxonomy
				FROM {$wpdb->terms} t
				INNER JOIN {$wpdb->term_taxonomy} tt ON tt.term_id = t.term_id
				WHERE t.term_id > %d AND tt.taxonomy = %s
				ORDER BY t.term_id ASC
				LIMIT %d",
				$last_id,
				$taxonomy,
				self::BATCH_SIZE
			)
		);
		// phpcs:enable

		return is_array( $rows ) ? $rows : array();
	}

	/**
	 * Rows a chain covers, from indexes only.
	 *
	 * A partition is counted on term_relationships by term_taxonomy_id (an
	 * IN partition), or as its post type minus those (a NOT IN one). Both
	 * are estimates (relationships of other post types or excluded statuses
	 * are not subtracted), which is all the progress figure needs.
	 *
	 * @param array<string, mixed> $state Chain state, with tt_ids resolved.
	 * @return int
	 */
	private function count_chain( array $state ): int {
		global $wpdb;

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber
		if ( self::SCOPE_TERMS === $state['scope'] ) {
			return (int) $wpdb->get_var(
				$wpdb->prepare(
					"SELECT COUNT(*) FROM {$wpdb->term_taxonomy} WHERE taxonomy = %s",
					(string) $state['subject']
				)
			);
		}

		$posts = (int) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT COUNT(*) FROM {$wpdb->posts} WHERE post_type = %s",
				(string) $state['subject']
			)
		);

		$partition = isset( $state['partition'] ) && is_array( $state['partition'] ) ? $state['partition'] : null;

		if ( null === $partition ) {
			return $posts;
		}

		$tt_ids = array_map( 'intval', (array) ( $partition['tt_ids'] ?? array() ) );
		$tagged = array() === $tt_ids ? 0 : (int) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT COUNT(*) FROM {$wpdb->term_relationships} WHERE term_taxonomy_id IN (" . implode( ',', array_fill( 0, count( $tt_ids ), '%d' ) ) . ')',
				$tt_ids
			)
		);
		// phpcs:enable

		return 'NOT IN' === $partition['operator'] ? max( 0, $posts - $tagged ) : min( $posts, $tagged );
	}

	/**
	 * Highest post or term ID now: the ceiling a chain's position is
	 * measured against.
	 *
	 * @param string $scope Scope.
	 * @return int
	 */
	private function max_id( string $scope ): int {
		global $wpdb;

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		return self::SCOPE_TERMS === $scope
			? (int) $wpdb->get_var( "SELECT MAX(term_id) FROM {$wpdb->terms}" )
			: (int) $wpdb->get_var( "SELECT MAX(ID) FROM {$wpdb->posts}" );
		// phpcs:enable
	}

	// ---------------------------------------------------------------------
	// Progress.
	// ---------------------------------------------------------------------

	/**
	 * Progress for the settings screen, `wp taseo status` and `--wait`.
	 *
	 * Reads only the saved states: no counting here. `chains` has one entry
	 * per chain of the run still in flight, with its label, state ('running'
	 * or 'waiting'), total and an estimate of rows done: total × position ÷
	 * the ID ceiling, both taken in the chain's first batch. Before that
	 * batch, total is null and done is 0. The aggregate sums the chains;
	 * `phase` lists their scopes ('posts', 'terms', 'posts+terms'), or is
	 * 'idle' with 100% when nothing is in flight. A pre-1.8.0 chain not yet
	 * migrated is reported as one line.
	 *
	 * @return array{phase: string, total: int, processed: int, percentage: float, chains: array<string, array{label: string, scope: string, mode: string, state: string, total: int|null, processed: int, percentage: float}>}
	 */
	public function get_progress(): array {
		$chains = array();
		$scopes = array();

		foreach ( $this->run_keys() as $key ) {
			$state = $this->get_state( $key );

			if ( null === $state ) {
				continue;
			}

			$total   = isset( $state['total'] ) ? (int) $state['total'] : null;
			$ceiling = (int) ( $state['max_id'] ?? 0 );
			$ratio   = $ceiling > 0 ? min( 1.0, (int) $state['last_id'] / $ceiling ) : 0.0;
			$done    = null === $total ? 0 : (int) floor( $total * $ratio );

			$chains[ $key ] = array(
				'label'      => (string) ( $state['label'] ?? $key ),
				'scope'      => (string) $state['scope'],
				'mode'       => (string) ( $state['mode'] ?? 'full' ),
				'state'      => empty( $state['started'] ) ? 'waiting' : 'running',
				'total'      => $total,
				'processed'  => $done,
				// A chain in flight has a batch left, so it never reads as done.
				'percentage' => null === $total || 0 === $total ? 0.0 : min( 99.99, round( $done / $total * 100, 2 ) ),
			);

			$scopes[ (string) $state['scope'] ] = true;
		}

		$legacy = get_option( self::PROGRESS_OPTION, false );

		if ( is_array( $legacy ) ) {
			$phase            = 'terms' === ( $legacy['phase'] ?? 'posts' ) ? self::SCOPE_TERMS : self::SCOPE_POSTS;
			$chains['legacy'] = array(
				'label'      => 'pre-1.8.0 rescan (migrating)',
				'scope'      => $phase,
				'mode'       => (string) ( $legacy['mode'] ?? 'full' ),
				'state'      => 'running',
				'total'      => null,
				'processed'  => 0,
				'percentage' => 0.0,
			);

			$scopes[ $phase ] = true;
		}

		if ( array() === $chains ) {
			return array(
				'phase'      => 'idle',
				'total'      => 0,
				'processed'  => 0,
				'percentage' => 100.0,
				'chains'     => array(),
			);
		}

		$total     = (int) array_sum( array_map( static fn( array $chain ): int => (int) $chain['total'], $chains ) );
		$processed = (int) array_sum( array_column( $chains, 'processed' ) );

		return array(
			'phase'      => implode( '+', array_values( array_intersect( self::SCOPES, array_keys( $scopes ) ) ) ),
			'total'      => $total,
			'processed'  => $processed,
			'percentage' => $total > 0 ? min( 99.99, round( $processed / $total * 100, 2 ) ) : 0.0,
			'chains'     => $chains,
		);
	}
}
