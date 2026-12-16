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
 * Mass (re)indexing as a self-chaining Action Scheduler job series. One job
 * processes one bounded ID-range slice and enqueues the next; no single
 * request ever processes the whole catalog. Used for: initial backfill on
 * activation, admin "Rescan everything", and permalink-structure rebuilds.
 *
 * The chain survives a killed worker: the progress option is the source of
 * truth, and heal() re-enqueues the next batch from it whenever the option
 * exists but no batch action is pending or running (a deploy that replaces
 * the worker mid-batch leaves the action in-progress until Action Scheduler
 * marks it failed, and nothing else would re-queue it).
 */
class IndexableBackfill {

	/**
	 * Action Scheduler hook name.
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
	 * Rows per job.
	 *
	 * @var int
	 */
	public const BATCH_SIZE = 500;

	/**
	 * Progress option name.
	 *
	 * @var string
	 */
	public const PROGRESS_OPTION = 'taseo_backfill_progress';

	/**
	 * Seconds one batch may spend syncing before it saves its position and
	 * hands the rest to the next action. Well inside Action Scheduler's
	 * 300-second failure window, so a slow batch is never marked failed.
	 *
	 * @var int
	 */
	public const TIME_BUDGET = 120;

	/**
	 * Re-enqueues heal() makes at one unchanged position before it gives up.
	 * A batch that fails the same way every time (an exception on one row)
	 * would otherwise be retried forever; `wp taseo rescan` resumes it by hand
	 * once the cause is fixed.
	 *
	 * @var int
	 */
	public const MAX_HEALS = 5;

	/**
	 * Results of dispatch().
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
	 * Register the Action Scheduler callback.
	 *
	 * @param HookManager $hook_manager Hook manager.
	 * @return void
	 */
	public function init( HookManager $hook_manager ): void {
		$hook_manager->register_action( self::HOOK, array( $this, 'handle_batch_action' ) );

		// Self-heal. Action Scheduler fires these when it gives up on an
		// action: a timeout (the worker was killed mid-batch), an exception,
		// or a fatal. heal() only acts when a chain is in flight and nothing
		// is queued, so firing on other plugins' failures costs one autoloaded
		// get_option(). The 5-minute sitemap sweep is the backstop for a
		// failure whose hook never ran (the process died before it could).
		$hook_manager->register_action( 'action_scheduler_failed_action', array( $this, 'heal' ) );
		$hook_manager->register_action( 'action_scheduler_failed_execution', array( $this, 'heal' ) );
		$hook_manager->register_action( 'action_scheduler_unexpected_shutdown', array( $this, 'heal' ) );
		$hook_manager->register_action( SitemapSweeper::HOOK, array( $this, 'heal' ) );
	}

	/**
	 * Re-enqueue a chain that lost its next action.
	 *
	 * When the progress option exists, a chain is in flight; when no batch
	 * action is pending or running as well, the chain is dead (its action was
	 * killed or failed before it could enqueue the next one). Re-enqueue from
	 * the saved position, at most MAX_HEALS times per position.
	 *
	 * Hooked to Action Scheduler failure hooks, which pass arguments this
	 * method does not need.
	 *
	 * @return bool Whether a batch was re-enqueued.
	 */
	public function heal(): bool {
		$progress = get_option( self::PROGRESS_OPTION, false );

		if ( ! is_array( $progress ) ) {
			return false;
		}

		if ( ! function_exists( 'as_has_scheduled_action' ) || ! function_exists( 'as_enqueue_async_action' ) ) {
			return false;
		}

		if ( as_has_scheduled_action( self::HOOK, null, self::GROUP ) ) {
			return false;
		}

		$position = ( $progress['phase'] ?? 'posts' ) . ':' . (int) ( $progress['last_id'] ?? 0 );
		$heals    = ( $progress['heal_position'] ?? '' ) === $position ? (int) ( $progress['heals'] ?? 0 ) : 0;

		if ( $heals >= self::MAX_HEALS ) {
			return false;
		}

		$progress['heal_position'] = $position;
		$progress['heals']         = $heals + 1;
		update_option( self::PROGRESS_OPTION, $progress );

		as_enqueue_async_action( self::HOOK, array( 'mode' => (string) ( $progress['mode'] ?? 'full' ) ), self::GROUP );

		return true;
	}

	/**
	 * Action Scheduler entry point.
	 *
	 * Enqueued args are array( 'mode' => ... ), which PHP 8 binds as the named
	 * parameter $mode when Action Scheduler dispatches via call_user_func_array.
	 *
	 * @param mixed $mode Mode string (named-arg binding), or legacy array args.
	 * @return void
	 */
	public function handle_batch_action( $mode = 'full' ): void {
		if ( is_array( $mode ) ) {
			$mode = $mode['mode'] ?? 'full';
		}

		$this->process_batch( (string) $mode );
	}

	/**
	 * Start, restart or resume a chain. No-op if one is already queued.
	 *
	 * With $resume, a saved position for the same mode is kept and the chain
	 * continues from it; a different mode, or no saved position, starts from
	 * the beginning. Without $resume (installs, the admin button, permalink
	 * structure changes, whose earlier rows are stale) it always restarts.
	 *
	 * @param string $mode   'full' or 'permalink'.
	 * @param bool   $resume Continue a saved chain of the same mode.
	 * @return string One of the DISPATCH_* constants.
	 */
	public function dispatch( string $mode = 'full', bool $resume = false ): string {
		if ( as_has_scheduled_action( self::HOOK, null, self::GROUP ) ) {
			return self::DISPATCH_QUEUED;
		}

		$progress = $resume ? get_option( self::PROGRESS_OPTION, false ) : false;

		if ( is_array( $progress ) && ( $progress['mode'] ?? null ) === $mode ) {
			// A manual resume clears the heal cap, so a chain that heal()
			// gave up on can be pushed on once the cause is fixed.
			unset( $progress['heal_position'], $progress['heals'] );
			update_option( self::PROGRESS_OPTION, $progress );
			as_enqueue_async_action( self::HOOK, array( 'mode' => $mode ), self::GROUP );

			return self::DISPATCH_RESUMED;
		}

		update_option(
			self::PROGRESS_OPTION,
			array(
				'phase'   => 'posts',
				'last_id' => 0,
				'mode'    => $mode,
			)
		);

		as_enqueue_async_action( self::HOOK, array( 'mode' => $mode ), self::GROUP );

		return self::DISPATCH_STARTED;
	}

	/**
	 * Process one slice, then re-enqueue or finish.
	 *
	 * @param string $mode 'full' or 'permalink'.
	 * @return void
	 */
	public function process_batch( string $mode ): void {
		$progress = get_option( self::PROGRESS_OPTION, false );

		if ( ! is_array( $progress ) ) {
			return;
		}

		$started = ( $this->clock )();

		if ( 'posts' === $progress['phase'] ) {
			$ids = $this->next_post_ids( (int) $progress['last_id'] );

			foreach ( $ids as $post_id ) {
				$this->sync->sync_post( (int) $post_id );

				if ( $this->over_budget( $started ) ) {
					// Out of time: save the position reached and let the next
					// action pick up the rest of this slice.
					$progress['last_id'] = (int) $post_id;
					update_option( self::PROGRESS_OPTION, $progress );
					as_enqueue_async_action( self::HOOK, array( 'mode' => $mode ), self::GROUP );

					return;
				}
			}

			if ( count( $ids ) < self::BATCH_SIZE ) {
				$progress['phase']   = 'terms';
				$progress['last_id'] = 0;
			} else {
				$progress['last_id'] = (int) max( $ids );
			}

			update_option( self::PROGRESS_OPTION, $progress );
			as_enqueue_async_action( self::HOOK, array( 'mode' => $mode ), self::GROUP );

			return;
		}

		// Terms phase.
		$rows = $this->next_term_rows( (int) $progress['last_id'] );

		foreach ( $rows as $row ) {
			$this->sync->sync_term( (int) $row->term_id, (string) $row->taxonomy );

			if ( $this->over_budget( $started ) ) {
				$progress['last_id'] = (int) $row->term_id;
				update_option( self::PROGRESS_OPTION, $progress );
				as_enqueue_async_action( self::HOOK, array( 'mode' => $mode ), self::GROUP );

				return;
			}
		}

		if ( count( $rows ) < self::BATCH_SIZE ) {
			delete_option( self::PROGRESS_OPTION );

			if ( 'permalink' === $mode ) {
				/**
				 * Fires when a permalink rebuild chain has refreshed every row.
				 * The sitemap module marks all chunk files dirty on this.
				 *
				 * @since 1.0.0
				 */
				do_action( 'taseo_permalinks_rebuilt' );
			}

			return;
		}

		$last_row            = end( $rows );
		$progress['last_id'] = (int) $last_row->term_id;
		update_option( self::PROGRESS_OPTION, $progress );
		as_enqueue_async_action( self::HOOK, array( 'mode' => $mode ), self::GROUP );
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
	 * @param int $last_id Last processed post ID.
	 * @return array<int, string> Post IDs.
	 */
	private function next_post_ids( int $last_id ): array {
		global $wpdb;

		$types = $this->settings->get_enabled_post_types();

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
	 * @param int $last_id Last processed term ID.
	 * @return array<int, object> Rows with term_id + taxonomy.
	 */
	private function next_term_rows( int $last_id ): array {
		global $wpdb;

		$taxonomies = $this->settings->get_enabled_taxonomies();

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
	 * Progress for the settings-screen indicator.
	 *
	 * Reports honestly across both phases: total = post_total + term_total;
	 * processed = post_done while in the posts phase, or post_total + term_done
	 * while in the terms phase (posts are, by definition, all done by then).
	 *
	 * @return array{phase: string, total: int, processed: int, percentage: float} Progress.
	 */
	public function get_progress(): array {
		$progress = get_option( self::PROGRESS_OPTION, false );

		if ( ! is_array( $progress ) ) {
			return array(
				'phase'      => 'idle',
				'total'      => 0,
				'processed'  => 0,
				'percentage' => 100.0,
			);
		}

		$types      = $this->settings->get_enabled_post_types();
		$taxonomies = $this->settings->get_enabled_taxonomies();

		$post_total = $this->count_posts( $types );
		$term_total = $this->count_terms( $taxonomies );
		$total      = $post_total + $term_total;

		if ( 'terms' === $progress['phase'] ) {
			$processed = $post_total + $this->count_terms( $taxonomies, (int) $progress['last_id'] );
		} else {
			$processed = $this->count_posts( $types, (int) $progress['last_id'] );
		}

		return array(
			'phase'      => (string) $progress['phase'],
			'total'      => $total,
			'processed'  => $processed,
			'percentage' => $total > 0 ? round( ( $processed / $total ) * 100, 2 ) : 100.0,
		);
	}

	/**
	 * Count enabled-type posts, optionally capped at an ID.
	 *
	 * Empty type lists contribute 0 without touching the database, avoiding a
	 * placeholder-less IN() clause.
	 *
	 * @param array<int, string> $types  Enabled post types.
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
	 * Count enabled-taxonomy terms, optionally capped at an ID.
	 *
	 * Empty taxonomy lists contribute 0 without touching the database, avoiding
	 * a placeholder-less IN() clause.
	 *
	 * @param array<int, string> $taxonomies Enabled taxonomies.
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
