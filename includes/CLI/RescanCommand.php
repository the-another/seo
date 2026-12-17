<?php
/**
 * Rescan Command
 *
 * @package TheAnotherSEO
 * @since 1.1.0
 */

declare(strict_types=1);

namespace TheAnother\Plugin\SEO\CLI;

use TheAnother\Plugin\SEO\Indexable\IndexableBackfill;
use WP_CLI;

/**
 * Class RescanCommand
 *
 * Dispatches the backfill chains that re-sync posts and terms: one chain per
 * post type (or per partition of one) and per taxonomy, up to three at a
 * time. --type, --include and --exclude pick chains. What this adds over the
 * admin buttons is that choice, the mode, resuming interrupted chains, and
 * the option to block until the chains drain.
 *
 * @since 1.1.0
 */
class RescanCommand {

	/**
	 * Accepted --mode values, mapping 1:1 to IndexableBackfill::dispatch().
	 *
	 * @var array<int, string>
	 */
	private const MODES = array( 'full', 'permalink' );

	/**
	 * Accepted --type values and the selector each adds.
	 *
	 * @var array<string, array<int, string>>
	 */
	private const TYPES = array(
		'all'   => array(),
		'posts' => array( IndexableBackfill::SCOPE_POSTS ),
		'terms' => array( IndexableBackfill::SCOPE_TERMS ),
	);

	/**
	 * Constructor.
	 *
	 * @param IndexableBackfill $backfill Backfill.
	 * @param QueueWaiter       $waiter   Shared queue wait loop.
	 */
	public function __construct(
		private readonly IndexableBackfill $backfill,
		private readonly QueueWaiter $waiter
	) {
	}

	/**
	 * Re-index every post and term.
	 *
	 * Re-resolves each object's subtype, so a post that changed subtype (or
	 * whose subtype only became declarable after an integration was
	 * installed) moves to the right sitemap family and its stale row is
	 * dropped.
	 *
	 * ## OPTIONS
	 *
	 * [--mode=<mode>]
	 * : Which chain to run.
	 * ---
	 * default: full
	 * options:
	 *   - full
	 *   - permalink
	 * ---
	 *
	 * [--type=<type>]
	 * : Which data type to re-index.
	 * ---
	 * default: all
	 * options:
	 *   - all
	 *   - posts
	 *   - terms
	 * ---
	 *
	 * [--include=<selectors>]
	 * : Comma-separated chains to run, by post type or taxonomy name, chain
	 * key (posts:product@aucteeno_item), or partition name. Combined with
	 * --type, a chain must match both.
	 *
	 * [--exclude=<selectors>]
	 * : Comma-separated chains to leave out, same selectors as --include.
	 *
	 * [--restart]
	 * : Start from the first row even when an interrupted chain of the same
	 * mode left a saved position. Without it, that chain resumes where it
	 * stopped.
	 *
	 * [--wait]
	 * : Drive the queue and block until the chain drains.
	 *
	 * ## EXAMPLES
	 *
	 *     # Same work the "Rescan everything" button does.
	 *     wp taseo rescan
	 *
	 *     # Only the terms (region hubs, auctioneer stores, ...).
	 *     wp taseo rescan --type=terms
	 *
	 *     # One taxonomy; every post chain except lots.
	 *     wp taseo rescan --include=aucteeno-location
	 *     wp taseo rescan --type=posts --exclude=aucteeno_item
	 *
	 *     # Also fires taseo_permalinks_rebuilt on completion, which marks
	 *     # every sitemap chunk dirty and re-triggers integrations listening
	 *     # for it. `full` fires nothing on completion.
	 *     wp taseo rescan --mode=permalink --wait
	 *
	 *     # Throw away an interrupted chain's position and start over.
	 *     wp taseo rescan --mode=permalink --restart
	 *
	 * @param array<int, string>    $args       Positional args (unused).
	 * @param array<string, string> $assoc_args Associative args.
	 * @return void
	 */
	public function __invoke( array $args, array $assoc_args ): void { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter -- WP-CLI invokable signature.
		$mode = isset( $assoc_args['mode'] ) ? (string) $assoc_args['mode'] : 'full';
		$type = isset( $assoc_args['type'] ) ? (string) $assoc_args['type'] : 'all';

		if ( ! in_array( $mode, self::MODES, true ) ) {
			WP_CLI::error( sprintf( 'Unknown --mode "%s". Use full or permalink.', $mode ) );
		}

		if ( ! isset( self::TYPES[ $type ] ) ) {
			WP_CLI::error( sprintf( 'Unknown --type "%s". Use all, posts or terms.', $type ) );
		}

		QueueWaiter::require_action_scheduler(
			function_exists( 'as_has_scheduled_action' ) && function_exists( 'as_enqueue_async_action' )
		);

		$include = self::selectors( $assoc_args['include'] ?? '' );
		$exclude = self::selectors( $assoc_args['exclude'] ?? '' );
		$scopes  = self::TYPES[ $type ];

		if ( array() !== $scopes && array() !== $include ) {
			// A chain must match --type and --include: run the included ones,
			// then drop those of the other scope.
			$exclude = array_merge( $exclude, array_diff( IndexableBackfill::SCOPES, $scopes ) );
		} elseif ( array() !== $scopes ) {
			$include = $scopes;
		}

		$restart = (bool) \WP_CLI\Utils\get_flag_value( $assoc_args, 'restart', false );
		$results = $this->backfill->dispatch( $mode, ! $restart, $include, $exclude );

		if ( array() === $results ) {
			WP_CLI::warning( 'No enabled post type or taxonomy matches; nothing dispatched.' );

			return;
		}

		$chains  = $this->backfill->get_progress()['chains'] ?? array();
		$started = array();

		foreach ( $results as $key => $result ) {
			if ( IndexableBackfill::DISPATCH_QUEUED === $result ) {
				// dispatch() leaves a queued chain alone, so reporting a start
				// would be a lie.
				WP_CLI::warning( sprintf( '%s is already running; not dispatched.', $key ) );
				continue;
			}

			$started[] = $key;

			if ( IndexableBackfill::DISPATCH_RESUMED === $result ) {
				WP_CLI::success( sprintf( '%s resumed in %s mode at %d%%. Pass --restart to start over.', $key, $mode, (int) ( $chains[ $key ]['percentage'] ?? 0 ) ) );
			} elseif ( IndexableBackfill::DISPATCH_WAITING === $result ) {
				WP_CLI::success( sprintf( '%s queued in %s mode; it starts when a running chain finishes.', $key, $mode ) );
			} else {
				WP_CLI::success( sprintf( '%s dispatched in %s mode.', $key, $mode ) );
			}
		}

		if ( array() === $started ) {
			return;
		}

		// get_flag_value(), not isset(): --no-wait sets the key to false, and
		// isset() would read that as a request to wait.
		if ( ! \WP_CLI\Utils\get_flag_value( $assoc_args, 'wait', false ) ) {
			return;
		}

		// Both backfill hooks, whatever was started: a started chain may be
		// waiting for a slot that only finishing other chains frees, so
		// running just its own hook could stop before it ever ran. The
		// figure and the verdict below cover only the chains started here.
		$this->waiter->wait(
			IndexableBackfill::GROUP,
			fn(): int => $this->percentage_of( $started ),
			array( IndexableBackfill::POSTS_HOOK, IndexableBackfill::TERMS_HOOK )
		);

		// The queue going quiet is not the work finishing. A failed backfill
		// action ends a chain with progress short, and wait() returns as
		// soon as nothing is due — so the only honest completion signal is
		// the progress figure itself.
		$percentage = $this->percentage_of( $started );

		if ( $percentage < 100 ) {
			WP_CLI::warning(
				sprintf(
					'The queue drained at %d%%: a chain stopped before finishing, most likely on a failed action. Check the Action Scheduler log and run again.',
					$percentage
				)
			);

			return;
		}

		WP_CLI::success( 'Rescan complete.' );
	}

	/**
	 * Completion of the given scopes, 0-100.
	 *
	 * A scope no longer in flight is finished. The figure is the share of
	 * their rows processed, so it never counts a chain this command did not
	 * start.
	 *
	 * @param array<int, string> $scopes Chain keys this command dispatched.
	 * @return int
	 */
	private function percentage_of( array $scopes ): int {
		$in_flight = array_intersect_key( $this->backfill->get_progress()['chains'] ?? array(), array_flip( $scopes ) );

		if ( array() === $in_flight ) {
			return 100;
		}

		$total     = (int) array_sum( array_map( static fn( array $chain ): int => (int) $chain['total'], $in_flight ) );
		$processed = (int) array_sum( array_column( $in_flight, 'processed' ) );

		// A chain still in flight is not finished, whatever its count says
		// (an empty or fully counted chain whose last batch has not run yet).
		return $total > 0 ? min( 99, (int) floor( ( $processed / $total ) * 100 ) ) : 0;
	}

	/**
	 * Parse a comma-separated selector list.
	 *
	 * @param mixed $value Flag value.
	 * @return array<int, string>
	 */
	private static function selectors( $value ): array {
		return array_values( array_filter( array_map( 'trim', explode( ',', (string) $value ) ) ) );
	}
}
