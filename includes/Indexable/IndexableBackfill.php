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
 * activation, admin "Rescan", WP-CLI `wp taseo rescan`, and permalink-structure
 * rebuilds.
 *
 * Since 1.8.0 each data type is its own chain, a scope: `posts` walks the
 * enabled post types, `terms` the enabled taxonomies. Each scope has its own
 * hook, progress option, self-heal and progress figure, so they run side by
 * side and either can be started alone. Before 1.8.0 one chain did all posts
 * and only then all terms, so terms waited for the whole post catalog.
 *
 * A scope's saved state may carry a `subjects` list (post types or
 * taxonomies). Its slices are then limited to those of the enabled ones. Today
 * every dispatch covers all enabled subjects; the list is where per-type
 * include/exclude plugs in.
 *
 * A chain survives a killed worker: its progress option is the source of
 * truth, and heal() re-enqueues the next batch from it whenever the option
 * exists but no batch action of that scope is pending or running.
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
	 * Action Scheduler group.
	 *
	 * @var string
	 */
	public const GROUP = 'taseo';

	/**
	 * Scope: posts of the enabled post types.
	 *
	 * @var string
	 */
	public const SCOPE_POSTS = 'posts';

	/**
	 * Scope: terms of the enabled taxonomies.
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
	 * Hook of the posts chain.
	 *
	 * @var string
	 */
	public const POSTS_HOOK = 'taseo_backfill_posts';

	/**
	 * Hook of the terms chain.
	 *
	 * @var string
	 */
	public const TERMS_HOOK = 'taseo_backfill_terms';

	/**
	 * Rows per job.
	 *
	 * @var int
	 */
	public const BATCH_SIZE = 500;

	/**
	 * Pre-1.8.0 progress option of the single chain. Read once to migrate it
	 * into the two scope options, then deleted.
	 *
	 * @var string
	 */
	public const PROGRESS_OPTION = 'taseo_backfill_progress';

	/**
	 * Progress option of the posts chain.
	 *
	 * @var string
	 */
	public const POSTS_PROGRESS_OPTION = 'taseo_backfill_progress_posts';

	/**
	 * Progress option of the terms chain.
	 *
	 * @var string
	 */
	public const TERMS_PROGRESS_OPTION = 'taseo_backfill_progress_terms';

	/**
	 * Seconds one batch may spend syncing before it saves its position and
	 * hands the rest to the next action. Well inside Action Scheduler's
	 * 300-second failure window, so a slow batch is never marked failed.
	 *
	 * @var int
	 */
	public const TIME_BUDGET = 120;

	/**
	 * Re-enqueues heal() makes at one unchanged position of a scope before it
	 * gives up. A batch that fails the same way every time (an exception on one
	 * row) would otherwise be retried forever; `wp taseo rescan` resumes it by
	 * hand once the cause is fixed.
	 *
	 * @var int
	 */
	public const MAX_HEALS = 5;

	/**
	 * Per-scope results of dispatch().
	 *
	 * @var string
	 */
	public const DISPATCH_QUEUED  = 'queued';
	public const DISPATCH_STARTED = 'started';
	public const DISPATCH_RESUMED = 'resumed';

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
		$hook_manager->register_action( self::POSTS_HOOK, array( $this, 'handle_posts_action' ) );
		$hook_manager->register_action( self::TERMS_HOOK, array( $this, 'handle_terms_action' ) );
		$hook_manager->register_action( self::HOOK, array( $this, 'handle_legacy_action' ) );

		// Self-heal. Action Scheduler fires these when it gives up on an
		// action: a timeout (the worker was killed mid-batch), an exception,
		// or a fatal. heal() only acts when a chain is in flight and nothing
		// is queued for it, so firing on other plugins' failures costs a few
		// autoloaded get_option() calls. The 5-minute sitemap sweep is the
		// backstop for a failure whose hook never ran.
		$hook_manager->register_action( 'action_scheduler_failed_action', array( $this, 'heal' ) );
		$hook_manager->register_action( 'action_scheduler_failed_execution', array( $this, 'heal' ) );
		$hook_manager->register_action( 'action_scheduler_unexpected_shutdown', array( $this, 'heal' ) );
		$hook_manager->register_action( SitemapSweeper::HOOK, array( $this, 'heal' ) );
	}

	/**
	 * Hook name of a scope's chain.
	 *
	 * @param string $scope Scope.
	 * @return string
	 */
	public static function hook_for( string $scope ): string {
		return self::SCOPE_TERMS === $scope ? self::TERMS_HOOK : self::POSTS_HOOK;
	}

	/**
	 * Progress option of a scope's chain.
	 *
	 * @param string $scope Scope.
	 * @return string
	 */
	public static function option_for( string $scope ): string {
		return self::SCOPE_TERMS === $scope ? self::TERMS_PROGRESS_OPTION : self::POSTS_PROGRESS_OPTION;
	}

	/**
	 * Whether a batch of the scope is pending or running.
	 *
	 * @param string $scope Scope.
	 * @return bool
	 */
	public function is_queued( string $scope ): bool {
		return (bool) as_has_scheduled_action( self::hook_for( $scope ), null, self::GROUP );
	}

	/**
	 * Re-enqueue chains that lost their next action.
	 *
	 * A scope whose progress option exists is in flight; when no batch of that
	 * scope is pending or running as well, its chain is dead (the action was
	 * killed or failed before it could enqueue the next one). Re-enqueue from
	 * the saved position, at most MAX_HEALS times per position.
	 *
	 * Also migrates a pre-1.8.0 chain, whose own hook may never run again.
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

		foreach ( self::SCOPES as $scope ) {
			$state = $this->get_state( $scope );

			if ( null === $state || $this->is_queued( $scope ) ) {
				continue;
			}

			$position = $scope . ':' . (int) ( $state['last_id'] ?? 0 );
			$heals    = ( $state['heal_position'] ?? '' ) === $position ? (int) ( $state['heals'] ?? 0 ) : 0;

			if ( $heals >= self::MAX_HEALS ) {
				continue;
			}

			$state['heal_position'] = $position;
			$state['heals']         = $heals + 1;
			update_option( self::option_for( $scope ), $state );

			$this->enqueue( $scope, (string) ( $state['mode'] ?? 'full' ) );
			$enqueued = true;
		}

		return $enqueued;
	}

	/**
	 * Action Scheduler entry point of the posts chain.
	 *
	 * Enqueued args are array( 'mode' => ... ), which PHP 8 binds as the named
	 * parameter $mode when Action Scheduler dispatches via call_user_func_array.
	 *
	 * @param mixed $mode Mode string (named-arg binding), or array args.
	 * @return void
	 */
	public function handle_posts_action( $mode = 'full' ): void {
		$this->process_batch( self::SCOPE_POSTS, self::mode_arg( $mode ) );
	}

	/**
	 * Action Scheduler entry point of the terms chain.
	 *
	 * @param mixed $mode Mode string (named-arg binding), or array args.
	 * @return void
	 */
	public function handle_terms_action( $mode = 'full' ): void {
		$this->process_batch( self::SCOPE_TERMS, self::mode_arg( $mode ) );
	}

	/**
	 * Entry point of a batch queued by a pre-1.8.0 version.
	 *
	 * Migrates the single chain's saved position into the two scopes and
	 * starts them; the work this batch would have done is their first batch.
	 *
	 * @return void
	 */
	public function handle_legacy_action(): void {
		$this->migrate_legacy_progress();
	}

	/**
	 * Normalise the mode argument Action Scheduler passes.
	 *
	 * @param mixed $mode Mode string, or array args.
	 * @return string
	 */
	private static function mode_arg( $mode ): string {
		if ( is_array( $mode ) ) {
			$mode = $mode['mode'] ?? 'full';
		}

		return (string) $mode;
	}

	/**
	 * Start, restart or resume chains. A scope already queued is left alone.
	 *
	 * With $resume, a saved position of the same mode is kept and that scope
	 * continues from it; a different mode, or no saved position, starts the
	 * scope from the beginning. Without $resume (installs, the admin button,
	 * permalink structure changes, whose earlier rows are stale) it restarts.
	 *
	 * @param string             $mode   'full' or 'permalink'.
	 * @param bool               $resume Continue a saved chain of the same mode.
	 * @param array<int, string> $scopes Scopes to dispatch; unknown names are ignored.
	 * @return array<string, string> One DISPATCH_* constant per dispatched scope.
	 */
	public function dispatch( string $mode = 'full', bool $resume = false, array $scopes = self::SCOPES ): array {
		$this->migrate_legacy_progress();

		$results = array();

		foreach ( self::SCOPES as $scope ) {
			if ( ! in_array( $scope, $scopes, true ) ) {
				continue;
			}

			if ( $this->is_queued( $scope ) ) {
				$results[ $scope ] = self::DISPATCH_QUEUED;
				continue;
			}

			$state = $resume ? $this->get_state( $scope ) : null;

			if ( null !== $state && ( $state['mode'] ?? null ) === $mode ) {
				// A manual resume clears the heal cap, so a chain that heal()
				// gave up on can be pushed on once the cause is fixed.
				unset( $state['heal_position'], $state['heals'] );
				update_option( self::option_for( $scope ), $state );
				$this->enqueue( $scope, $mode );
				$results[ $scope ] = self::DISPATCH_RESUMED;
				continue;
			}

			update_option(
				self::option_for( $scope ),
				array(
					'last_id' => 0,
					'mode'    => $mode,
				)
			);
			$this->enqueue( $scope, $mode );
			$results[ $scope ] = self::DISPATCH_STARTED;
		}

		return $results;
	}

	/**
	 * Process one slice of a scope, then re-enqueue or finish.
	 *
	 * @param string $scope Scope.
	 * @param string $mode  'full' or 'permalink'.
	 * @return void
	 */
	public function process_batch( string $scope, string $mode ): void {
		$state = $this->get_state( $scope );

		if ( null === $state ) {
			return;
		}

		$started  = ( $this->clock )();
		$subjects = $this->subjects( $scope, $state );
		$rows     = self::SCOPE_TERMS === $scope
			? $this->next_term_rows( (int) $state['last_id'], $subjects )
			: $this->next_post_ids( (int) $state['last_id'], $subjects );

		foreach ( $rows as $row ) {
			if ( self::SCOPE_TERMS === $scope ) {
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
				update_option( self::option_for( $scope ), $state );
				$this->enqueue( $scope, $mode );

				return;
			}
		}

		if ( count( $rows ) < self::BATCH_SIZE ) {
			$this->finish( $scope, $mode );

			return;
		}

		$last             = end( $rows );
		$state['last_id'] = self::SCOPE_TERMS === $scope ? (int) $last->term_id : (int) max( $rows );
		update_option( self::option_for( $scope ), $state );
		$this->enqueue( $scope, $mode );
	}

	/**
	 * End a scope's chain.
	 *
	 * A permalink rebuild is complete when no scope of it is still in flight,
	 * so the last scope to finish fires taseo_permalinks_rebuilt. If both
	 * finish at the same moment, both may fire it; the listeners mark files
	 * dirty, so twice is harmless.
	 *
	 * The other scope's state has to be read fresh. This request loaded the
	 * autoloaded options when it started, possibly before the other chain
	 * finished on another worker; reading that stale copy would make both
	 * chains wait for each other and the event would never fire. Chains end
	 * rarely, so dropping the cached options here costs one reload.
	 *
	 * @param string $scope Scope.
	 * @param string $mode  'full' or 'permalink'.
	 * @return void
	 */
	private function finish( string $scope, string $mode ): void {
		delete_option( self::option_for( $scope ) );

		if ( 'permalink' !== $mode ) {
			return;
		}

		wp_cache_delete( 'alloptions', 'options' );

		foreach ( self::SCOPES as $other ) {
			if ( $other === $scope ) {
				continue;
			}

			wp_cache_delete( self::option_for( $other ), 'options' );
			$other_state = $this->get_state( $other );

			if ( null !== $other_state && 'permalink' === ( $other_state['mode'] ?? null ) ) {
				return;
			}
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
	 * Move a pre-1.8.0 single-chain position into the two scopes.
	 *
	 * The old chain did posts, then terms. A chain in its posts phase becomes
	 * a posts chain at the same position plus a terms chain from the start, so
	 * terms no longer wait; one in its terms phase becomes a terms chain only.
	 * A scope that already has its own saved state is left as it is. Both
	 * migrated scopes are queued unless already queued.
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
		// the one whose DELETE removed the row goes on, or both would start a
		// posts chain over the same range.
		if ( ! delete_option( self::PROGRESS_OPTION ) ) {
			return false;
		}

		foreach ( self::legacy_states( $legacy ) as $scope => $state ) {
			if ( null !== $this->get_state( $scope ) ) {
				continue;
			}

			update_option( self::option_for( $scope ), $state );

			if ( ! $this->is_queued( $scope ) ) {
				$this->enqueue( $scope, $state['mode'] );
			}
		}

		return true;
	}

	/**
	 * Scope states equivalent to a pre-1.8.0 single-chain position.
	 *
	 * @param array<string, mixed> $legacy Old progress option.
	 * @return array<string, array{last_id: int, mode: string}>
	 */
	private static function legacy_states( array $legacy ): array {
		$mode = (string) ( $legacy['mode'] ?? 'full' );

		if ( 'terms' === ( $legacy['phase'] ?? 'posts' ) ) {
			return array(
				self::SCOPE_TERMS => array(
					'last_id' => (int) ( $legacy['last_id'] ?? 0 ),
					'mode'    => $mode,
				),
			);
		}

		return array(
			self::SCOPE_POSTS => array(
				'last_id' => (int) ( $legacy['last_id'] ?? 0 ),
				'mode'    => $mode,
			),
			self::SCOPE_TERMS => array(
				'last_id' => 0,
				'mode'    => $mode,
			),
		);
	}

	/**
	 * Saved state of a scope, or null when its chain is not in flight.
	 *
	 * @param string $scope Scope.
	 * @return array<string, mixed>|null
	 */
	private function get_state( string $scope ): ?array {
		$state = get_option( self::option_for( $scope ), false );

		return is_array( $state ) ? $state : null;
	}

	/**
	 * Enqueue the next batch of a scope.
	 *
	 * @param string $scope Scope.
	 * @param string $mode  'full' or 'permalink'.
	 * @return void
	 */
	private function enqueue( string $scope, string $mode ): void {
		as_enqueue_async_action( self::hook_for( $scope ), array( 'mode' => $mode ), self::GROUP );
	}

	/**
	 * Post types or taxonomies a scope's chain covers.
	 *
	 * The enabled ones, narrowed to the state's `subjects` list when it has
	 * one.
	 *
	 * @param string                    $scope Scope.
	 * @param array<string, mixed>|null $state Saved state, or null for all.
	 * @return array<int, string>
	 */
	private function subjects( string $scope, ?array $state ): array {
		$enabled = self::SCOPE_TERMS === $scope
			? $this->settings->get_enabled_taxonomies()
			: $this->settings->get_enabled_post_types();

		if ( null === $state || ! isset( $state['subjects'] ) || ! is_array( $state['subjects'] ) ) {
			return $enabled;
		}

		return array_values( array_intersect( $enabled, $state['subjects'] ) );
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
	 * Next slice of post IDs by ID range (never OFFSET pagination).
	 *
	 * @param int                $last_id Last processed post ID.
	 * @param array<int, string> $types   Post types to cover.
	 * @return array<int, string> Post IDs.
	 */
	private function next_post_ids( int $last_id, array $types ): array {
		global $wpdb;

		if ( array() === $types ) {
			return array();
		}

		$placeholders = implode( ',', array_fill( 0, count( $types ), '%s' ) );

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber
		$ids = $wpdb->get_col(
			$wpdb->prepare(
				"SELECT ID FROM {$wpdb->posts}
				WHERE ID > %d AND post_type IN ({$placeholders}) AND post_status NOT IN ('auto-draft', 'inherit')
				ORDER BY ID ASC
				LIMIT %d",
				array_merge( array( $last_id ), $types, array( self::BATCH_SIZE ) )
			)
		);
		// phpcs:enable

		return is_array( $ids ) ? $ids : array();
	}

	/**
	 * Next slice of term rows by ID range.
	 *
	 * @param int                $last_id    Last processed term ID.
	 * @param array<int, string> $taxonomies Taxonomies to cover.
	 * @return array<int, object> Rows with term_id + taxonomy.
	 */
	private function next_term_rows( int $last_id, array $taxonomies ): array {
		global $wpdb;

		if ( array() === $taxonomies ) {
			return array();
		}

		$placeholders = implode( ',', array_fill( 0, count( $taxonomies ), '%s' ) );

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT t.term_id, tt.taxonomy
				FROM {$wpdb->terms} t
				INNER JOIN {$wpdb->term_taxonomy} tt ON tt.term_id = t.term_id
				WHERE t.term_id > %d AND tt.taxonomy IN ({$placeholders})
				ORDER BY t.term_id ASC
				LIMIT %d",
				array_merge( array( $last_id ), $taxonomies, array( self::BATCH_SIZE ) )
			)
		);
		// phpcs:enable

		return is_array( $rows ) ? $rows : array();
	}

	/**
	 * Progress for the settings screen, `wp taseo status` and `--wait`.
	 *
	 * `scopes` has one entry per scope in flight. The aggregate covers only
	 * those: total and processed are their sums, and `phase` names them
	 * ('posts', 'terms' or 'posts+terms'), or is 'idle' with 100% when none is
	 * in flight. A pre-1.8.0 chain not yet migrated is reported as the scopes
	 * it will become.
	 *
	 * @return array{phase: string, total: int, processed: int, percentage: float, scopes: array<string, array{mode: string, total: int, processed: int, percentage: float}>} Progress.
	 */
	public function get_progress(): array {
		$states = array();

		foreach ( self::SCOPES as $scope ) {
			$state = $this->get_state( $scope );

			if ( null !== $state ) {
				$states[ $scope ] = $state;
			}
		}

		$legacy = get_option( self::PROGRESS_OPTION, false );

		if ( is_array( $legacy ) ) {
			$states += self::legacy_states( $legacy );
		}

		$scopes = array();

		foreach ( self::SCOPES as $scope ) {
			if ( ! isset( $states[ $scope ] ) ) {
				continue;
			}

			$state    = $states[ $scope ];
			$subjects = $this->subjects( $scope, $state );
			$last_id  = (int) ( $state['last_id'] ?? 0 );

			if ( self::SCOPE_TERMS === $scope ) {
				$total     = $this->count_terms( $subjects );
				$processed = $last_id > 0 ? $this->count_terms( $subjects, $last_id ) : 0;
			} else {
				$total     = $this->count_posts( $subjects );
				$processed = $last_id > 0 ? $this->count_posts( $subjects, $last_id ) : 0;
			}

			$scopes[ $scope ] = array(
				'mode'       => (string) ( $state['mode'] ?? 'full' ),
				'total'      => $total,
				'processed'  => $processed,
				'percentage' => self::percentage( $processed, $total ),
			);
		}

		if ( array() === $scopes ) {
			return array(
				'phase'      => 'idle',
				'total'      => 0,
				'processed'  => 0,
				'percentage' => 100.0,
				'scopes'     => array(),
			);
		}

		$total     = (int) array_sum( array_column( $scopes, 'total' ) );
		$processed = (int) array_sum( array_column( $scopes, 'processed' ) );

		return array(
			'phase'      => implode( '+', array_keys( $scopes ) ),
			'total'      => $total,
			'processed'  => $processed,
			'percentage' => self::percentage( $processed, $total ),
			'scopes'     => $scopes,
		);
	}

	/**
	 * Percentage of processed over total, rounded to two places.
	 *
	 * @param int $processed Processed rows.
	 * @param int $total     Total rows.
	 * @return float
	 */
	private static function percentage( int $processed, int $total ): float {
		return $total > 0 ? round( ( $processed / $total ) * 100, 2 ) : 100.0;
	}

	/**
	 * Count posts of the given types, optionally capped at an ID.
	 *
	 * Empty type lists contribute 0 without touching the database, avoiding a
	 * placeholder-less IN() clause.
	 *
	 * @param array<int, string> $types  Post types.
	 * @param int|null           $max_id Only count IDs up to (and including) this, or null for all.
	 * @return int Post count.
	 */
	private function count_posts( array $types, ?int $max_id = null ): int {
		global $wpdb;

		if ( array() === $types ) {
			return 0;
		}

		$placeholders = implode( ',', array_fill( 0, count( $types ), '%s' ) );

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber
		if ( null === $max_id ) {
			return (int) $wpdb->get_var(
				$wpdb->prepare(
					"SELECT COUNT(*) FROM {$wpdb->posts} WHERE post_type IN ({$placeholders})",
					$types
				)
			);
		}

		return (int) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT COUNT(*) FROM {$wpdb->posts} WHERE post_type IN ({$placeholders}) AND ID <= %d",
				array_merge( $types, array( $max_id ) )
			)
		);
		// phpcs:enable
	}

	/**
	 * Count terms of the given taxonomies, optionally capped at an ID.
	 *
	 * Empty taxonomy lists contribute 0 without touching the database, avoiding
	 * a placeholder-less IN() clause.
	 *
	 * @param array<int, string> $taxonomies Taxonomies.
	 * @param int|null           $max_id     Only count term_ids up to (and including) this, or null for all.
	 * @return int Term count.
	 */
	private function count_terms( array $taxonomies, ?int $max_id = null ): int {
		global $wpdb;

		if ( array() === $taxonomies ) {
			return 0;
		}

		$placeholders = implode( ',', array_fill( 0, count( $taxonomies ), '%s' ) );

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber
		if ( null === $max_id ) {
			return (int) $wpdb->get_var(
				$wpdb->prepare(
					"SELECT COUNT(*) FROM {$wpdb->terms} t INNER JOIN {$wpdb->term_taxonomy} tt ON tt.term_id = t.term_id WHERE tt.taxonomy IN ({$placeholders})",
					$taxonomies
				)
			);
		}

		return (int) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT COUNT(*) FROM {$wpdb->terms} t INNER JOIN {$wpdb->term_taxonomy} tt ON tt.term_id = t.term_id WHERE tt.taxonomy IN ({$placeholders}) AND t.term_id <= %d",
				array_merge( $taxonomies, array( $max_id ) )
			)
		);
		// phpcs:enable
	}
}
