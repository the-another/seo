<?php
/**
 * IndexNow
 *
 * @package TheAnotherSEO
 * @since 1.11.0
 */

namespace TheAnother\Plugin\SEO\IndexNow;

use TheAnother\Plugin\SEO\Database\IndexNowQueueTable;
use TheAnother\Plugin\SEO\Domains\DomainRegistry;
use TheAnother\Plugin\SEO\HookManager;
use TheAnother\Plugin\SEO\Indexable\IndexableRepository;
use TheAnother\Plugin\SEO\Settings\Settings;

/**
 * Class IndexNow
 *
 * Tells IndexNow search engines (https://www.indexnow.org) about published,
 * changed and removed URLs. It follows the indexable table, collects URLs
 * during a request, and submits them in batches from Action Scheduler.
 *
 * Off unless switched on, and never for a host that is not a production one.
 */
class IndexNow {

	/**
	 * Action Scheduler hook for one submission.
	 *
	 * @var string
	 */
	public const SUBMIT_HOOK = 'taseo_indexnow_submit';

	/**
	 * Option holding the last submissions, newest first.
	 *
	 * @var string
	 */
	public const LOG_OPTION = 'taseo_indexnow_log';

	/**
	 * Option holding the failure count and the time to wait until.
	 *
	 * @var string
	 */
	public const BACKOFF_OPTION = 'taseo_indexnow_backoff';

	/**
	 * Option counting what was submitted today, per host.
	 *
	 * @var string
	 */
	public const DAILY_OPTION = 'taseo_indexnow_daily';

	/**
	 * Option holding the hosts whose key was refused, and until when they wait.
	 *
	 * @var string
	 */
	public const BLOCKED_OPTION = 'taseo_indexnow_blocked';

	/**
	 * Most URLs submitted per host and UTC day, unless filtered.
	 *
	 * @var int
	 */
	private const DAILY_LIMIT = 50000;

	/**
	 * Refusals of the key after which a host waits a day.
	 *
	 * @var int
	 */
	private const MAX_KEY_ATTEMPTS = 3;

	/**
	 * Shared endpoint; the engines taking part share what it receives.
	 *
	 * @var string
	 */
	private const ENDPOINT = 'https://api.indexnow.org/indexnow';

	/**
	 * Most URLs the protocol accepts in one request.
	 *
	 * @var int
	 */
	private const BATCH = 10000;

	/**
	 * Seconds URLs are collected before the first submission.
	 *
	 * @var int
	 */
	private const COLLECT_DELAY = 300;

	/**
	 * Seconds between two batches.
	 *
	 * @var int
	 */
	private const BATCH_DELAY = 60;

	/**
	 * Failed tries after which a batch is given up.
	 *
	 * @var int
	 */
	private const MAX_ATTEMPTS = 10;

	/**
	 * URLs held in memory before they are written out.
	 *
	 * @var int
	 */
	private const BUFFER = 500;

	/**
	 * Log entries kept.
	 *
	 * @var int
	 */
	private const LOG_SIZE = 20;

	/**
	 * URLs collected in this request.
	 *
	 * @var array<string, array{host: string, removal: bool}>
	 */
	private array $pending = array();

	/**
	 * Backfill steps running: their writes are not news.
	 *
	 * @var int
	 */
	private int $backfilling = 0;

	/**
	 * Constructor.
	 *
	 * @param Settings            $settings   Settings.
	 * @param DomainRegistry      $domains    Domain registry.
	 * @param IndexableRepository $repository Indexable rows.
	 * @param IndexNowQueue       $queue      Waiting URLs.
	 */
	public function __construct(
		private readonly Settings $settings,
		private readonly DomainRegistry $domains,
		private readonly IndexableRepository $repository,
		private readonly IndexNowQueue $queue
	) {
	}

	/**
	 * Register hooks. Nothing is registered while IndexNow is off.
	 *
	 * @param HookManager $hook_manager Hook manager.
	 * @return void
	 */
	public function init( HookManager $hook_manager ): void {
		// A test copy gets no table, no key file and no requests at all.
		if ( ! $this->settings->is_indexnow_enabled() || ! $this->is_production() ) {
			return;
		}

		IndexNowQueueTable::maybe_upgrade();

		$hook_manager->register_filter( 'taseo_verification_files', array( $this, 'add_key_file' ) );
		$hook_manager->register_action( 'taseo_indexable_writing', array( $this, 'handle_writing' ), 10, 4 );
		$hook_manager->register_action( 'taseo_indexable_synced', array( $this, 'handle_synced' ), 10, 4 );
		$hook_manager->register_action( 'taseo_indexable_deleting', array( $this, 'handle_deleting' ), 10, 3 );
		$hook_manager->register_action( 'taseo_backfill_batch_started', array( $this, 'start_backfill' ), 10, 0 );
		$hook_manager->register_action( 'taseo_backfill_batch_finished', array( $this, 'finish_backfill' ), 10, 0 );
		$hook_manager->register_action( 'shutdown', array( $this, 'flush' ), 10, 0 );
		$hook_manager->register_action( self::SUBMIT_HOOK, array( $this, 'submit' ), 10, 0 );
	}

	/**
	 * A backfill or rebuild step began.
	 *
	 * @return void
	 */
	public function start_backfill(): void {
		++$this->backfilling;
	}

	/**
	 * A backfill or rebuild step ended.
	 *
	 * @return void
	 */
	public function finish_backfill(): void {
		$this->backfilling = max( 0, $this->backfilling - 1 );
	}

	/**
	 * Whether this install is a production site that wants to be found.
	 *
	 * @return bool Production.
	 */
	private function is_production(): bool {
		return 'production' === wp_get_environment_type() && '0' !== (string) get_option( 'blog_public', '1' );
	}

	/**
	 * Whether URLs of a host may be announced.
	 *
	 * @param string $host Host name.
	 * @return bool Allowed.
	 */
	public function is_host_allowed( string $host ): bool {
		$host = DomainRegistry::normalize_host( $host );

		if ( '' === $host || ! $this->is_production() ) {
			return false;
		}

		if ( ! in_array( $host, $this->domains->get_hosts(), true ) ) {
			return false;
		}

		// Local names, addresses, and the usual names of test copies.
		if ( ! str_contains( $host, '.' )
			|| 1 === preg_match( '/^[0-9.]+$/', $host )
			|| 1 === preg_match( '/\.(local|localhost|test|invalid|example)$/', $host )
			|| 1 === preg_match( '/^(beta|staging|stage|dev|test|qa|preview)\..+\./', $host )
		) {
			return false;
		}

		/**
		 * Filters whether a host that passed the built-in checks may be
		 * announced to IndexNow. It can only refuse: a host the plugin
		 * takes for a test copy stays refused.
		 *
		 * @since 1.11.0
		 *
		 * @param bool   $allowed Whether to announce.
		 * @param string $host    Host, lower-case, without `www.`.
		 */
		return (bool) apply_filters( 'taseo_indexnow_host_allowed', true, $host );
	}

	/**
	 * Serve the key file on every host that may be announced.
	 *
	 * @param mixed $files Verification files keyed by filename.
	 * @return mixed Files.
	 */
	public function add_key_file( $files ) {
		$key  = $this->settings->get_indexnow_key();
		$host = isset( $_SERVER['HTTP_HOST'] ) ? sanitize_text_field( wp_unslash( $_SERVER['HTTP_HOST'] ) ) : '';

		if ( '' !== $key && is_array( $files ) && $this->is_host_allowed( $host ) ) {
			$files[ $key . '.txt' ] = array(
				'content_type' => 'text/plain',
				'body'         => $key,
			);
		}

		return $files;
	}

	/**
	 * Before a row is written: announce the address it is about to lose,
	 * which is gone from the row afterwards (trash, unpublish, new slug).
	 *
	 * @param string               $object_type    Object type.
	 * @param string               $object_subtype Object subtype.
	 * @param int                  $object_id      Object ID.
	 * @param array<string, mixed> $fields         Fields about to be written.
	 * @return void
	 */
	public function handle_writing( string $object_type, string $object_subtype, int $object_id, array $fields ): void {
		if ( $this->backfilling > 0 ) {
			return;
		}

		$row = $this->repository->find( $object_type, $object_subtype, $object_id );

		if ( null === $row || empty( $row['is_indexable'] ) ) {
			return;
		}

		if ( empty( $fields['is_indexable'] ) || (string) ( $fields['permalink'] ?? '' ) !== (string) $row['permalink'] ) {
			$this->collect( $row, $object_type, $object_subtype, $object_id, true );
		}
	}

	/**
	 * After a write that changed something: announce a published URL.
	 *
	 * @param string $object_type    Object type.
	 * @param string $object_subtype Object subtype.
	 * @param int    $object_id      Object ID.
	 * @param bool   $changed        Whether a synced column moved.
	 * @return void
	 */
	public function handle_synced( string $object_type, string $object_subtype, int $object_id, bool $changed = true ): void {
		if ( ! $changed || $this->backfilling > 0 ) {
			return;
		}

		$row = $this->repository->find( $object_type, $object_subtype, $object_id );

		if ( null !== $row && ! empty( $row['is_indexable'] ) && empty( $row['robots_noindex'] ) ) {
			$this->collect( $row, $object_type, $object_subtype, $object_id, false );
		}
	}

	/**
	 * Before a row is deleted: announce the removed URL.
	 *
	 * @param string $object_type    Object type.
	 * @param string $object_subtype Object subtype.
	 * @param int    $object_id      Object ID.
	 * @return void
	 */
	public function handle_deleting( string $object_type, string $object_subtype, int $object_id ): void {
		if ( $this->backfilling > 0 ) {
			return;
		}

		$row = $this->repository->find( $object_type, $object_subtype, $object_id );

		if ( null !== $row && ! empty( $row['is_indexable'] ) ) {
			$this->collect( $row, $object_type, $object_subtype, $object_id, true );
		}
	}

	/**
	 * Hold one row's URL until the end of the request.
	 *
	 * @param array<string, mixed> $row            Indexable row.
	 * @param string               $object_type    Object type.
	 * @param string               $object_subtype Object subtype.
	 * @param int                  $object_id      Object ID.
	 * @param bool                 $removal        Whether the URL is going away.
	 * @return void
	 */
	private function collect( array $row, string $object_type, string $object_subtype, int $object_id, bool $removal ): void {
		$url = $this->canonical_url( $row, $object_type, $object_subtype, $object_id );

		/**
		 * Filters the URL announced for an object. Return '' to announce nothing.
		 *
		 * @since 1.11.0
		 *
		 * @param string $url            Canonical URL.
		 * @param string $object_type    Object type.
		 * @param string $object_subtype Object subtype.
		 * @param int    $object_id      Object ID.
		 */
		$url = apply_filters( 'taseo_indexnow_url', $url, $object_type, $object_subtype, $object_id );

		if ( ! is_string( $url ) || 1 !== preg_match( '#^https?://#i', $url ) ) {
			return;
		}

		$host = strtolower( (string) wp_parse_url( $url, PHP_URL_HOST ) );

		if ( ! $this->is_host_allowed( $host ) ) {
			return;
		}

		$this->pending[ $url ] = array(
			'host'    => $host,
			'removal' => $removal,
		);

		if ( count( $this->pending ) >= self::BUFFER ) {
			$this->flush();
		}
	}

	/**
	 * The address the page names as canonical: the admin override, else the
	 * permalink, through `taseo_canonical_url` - so a site that gives a page
	 * a home on another of its domains is announced there.
	 *
	 * @param array<string, mixed> $row            Indexable row.
	 * @param string               $object_type    Object type.
	 * @param string               $object_subtype Object subtype.
	 * @param int                  $object_id      Object ID.
	 * @return string URL.
	 */
	private function canonical_url( array $row, string $object_type, string $object_subtype, int $object_id ): string {
		$permalink = (string) ( $row['permalink'] ?? '' );
		$base      = ! empty( $row['canonical_url'] ) ? (string) $row['canonical_url'] : $permalink;

		/** This filter is documented in includes/Meta/MetaOutput.php */
		$url = apply_filters(
			'taseo_canonical_url',
			$base,
			array(
				'object_type'    => $object_type,
				'object_subtype' => $object_subtype,
				'object_id'      => $object_id,
				'post_type'      => 'post' === $object_type ? (string) get_post_type( $object_id ) : '',
				'permalink'      => $permalink,
				'row'            => $row,
				'vars'           => array(),
			)
		);

		if ( ! is_string( $url ) || '' === $url ) {
			return $base;
		}

		// Multi-Brand Global Styles marks a URL it must not rewrite with a host
		// label that it removes from the rendered page; nothing is rendered here.
		return str_replace( '//mbgs-pinned.', '//', $url );
	}

	/**
	 * Write the collected URLs to the queue and make sure a submission is due.
	 *
	 * @return void
	 */
	public function flush(): void {
		if ( array() === $this->pending ) {
			return;
		}

		$dropped       = $this->queue->add( $this->pending );
		$this->pending = array();

		if ( $dropped > 0 ) {
			$this->log( '', $dropped, 'dropped: queue full' );
		}

		if ( function_exists( 'as_has_scheduled_action' ) && ! as_has_scheduled_action( self::SUBMIT_HOOK, array(), 'taseo' ) ) {
			$this->schedule( self::COLLECT_DELAY );
		}
	}

	/**
	 * Submit one batch of one host.
	 *
	 * @return void
	 */
	public function submit(): void {
		$backoff = get_option( self::BACKOFF_OPTION, array() );
		$wait    = (int) ( $backoff['until'] ?? 0 ) - time();

		if ( $wait > 0 ) {
			$this->schedule( $wait );
			return;
		}

		$key = $this->settings->get_indexnow_key();

		if ( '' === $key ) {
			return;
		}

		$sent    = $this->sent_today();
		$waiting = array_keys( $this->blocked_hosts() );

		foreach ( $sent as $host => $count ) {
			if ( $count >= $this->daily_limit( (string) $host ) ) {
				$waiting[] = (string) $host;
			}
		}

		$batch = $this->queue->next_batch( self::BATCH, $waiting );
		$host  = $batch['host'];
		$urls  = $batch['urls'];

		if ( array() === $urls ) {
			// Only held-back hosts are left: look again in an hour.
			if ( array() !== $waiting && $this->queue->count() > 0 ) {
				$this->schedule( HOUR_IN_SECONDS );
			}

			return;
		}

		if ( ! $this->is_host_allowed( $host ) ) {
			$this->drop( $host, $urls, 'skipped: not a production host' );
			return;
		}

		$room = $this->daily_limit( $host ) - ( $sent[ $host ] ?? 0 );

		if ( $room <= 0 ) {
			// A limit of zero: nothing of this host is ever sent.
			$this->drop( $host, $urls, 'skipped: daily limit is 0' );
			return;
		}

		$urls   = array_slice( $urls, 0, $room, true );
		$scheme = (string) wp_parse_url( (string) reset( $urls ), PHP_URL_SCHEME );
		$path   = trim( (string) wp_parse_url( (string) home_url(), PHP_URL_PATH ), '/' );

		$response = wp_remote_post(
			self::ENDPOINT,
			array(
				'timeout' => 15, // phpcs:ignore WordPressVIPMinimum.Performance.RemoteRequestTimeout.timeout_timeout -- background job, up to 10,000 URLs.
				'headers' => array( 'Content-Type' => 'application/json; charset=utf-8' ),
				'body'    => wp_json_encode(
					array(
						'host'        => $host,
						'key'         => $key,
						'keyLocation' => $scheme . '://' . $host . '/' . ( '' === $path ? '' : $path . '/' ) . $key . '.txt',
						'urlList'     => array_values( $urls ),
					)
				),
			)
		);

		$code = is_wp_error( $response ) ? 0 : (int) wp_remote_retrieve_response_code( $response );

		if ( 200 === $code || 202 === $code ) {
			$this->queue->mark_sent( array_keys( $urls ) );
			$this->count_sent( $host, count( $urls ) );
			$this->log( $host, count( $urls ), (string) $code );
			$this->carry_on();
			return;
		}

		// 400 and 422 say the request itself is wrong: sending it again cannot help.
		if ( 400 === $code || 422 === $code ) {
			$this->drop( $host, $urls, (string) $code );
			return;
		}

		$attempts = (int) ( $backoff['attempts'] ?? 0 ) + 1;

		// The key was not accepted: hold this host for a day and keep its URLs.
		if ( 403 === $code && $attempts >= self::MAX_KEY_ATTEMPTS ) {
			$blocked          = $this->blocked_hosts();
			$blocked[ $host ] = time() + DAY_IN_SECONDS;
			update_option( self::BLOCKED_OPTION, $blocked, false );
			delete_option( self::BACKOFF_OPTION );
			$this->log( $host, count( $urls ), 'stopped: 403, key refused' );
			$this->carry_on();
			return;
		}

		if ( $attempts >= self::MAX_ATTEMPTS ) {
			$this->drop( $host, $urls, 'given up: ' . $code );
			return;
		}

		$delay = min( DAY_IN_SECONDS, self::COLLECT_DELAY * ( 2 ** ( $attempts - 1 ) ) );

		if ( ! is_wp_error( $response ) ) {
			$delay = max( $delay, min( DAY_IN_SECONDS, (int) wp_remote_retrieve_header( $response, 'retry-after' ) ) );
		}

		update_option(
			self::BACKOFF_OPTION,
			array(
				'attempts' => $attempts,
				'until'    => time() + $delay,
			),
			false
		);
		$this->log( $host, count( $urls ), 'retry: ' . $code );
		$this->schedule( $delay );
	}

	/**
	 * Hosts held back after their key was refused.
	 *
	 * @return array<string, int> Time each waits until, keyed by host.
	 */
	public function blocked_hosts(): array {
		$blocked = get_option( self::BLOCKED_OPTION, array() );

		return array_filter( is_array( $blocked ) ? $blocked : array(), static fn( $until ): bool => (int) $until > time() );
	}

	/**
	 * Take a batch that will not be sent off the queue.
	 *
	 * @param string             $host   Host.
	 * @param array<int, string> $urls   URLs keyed by row ID.
	 * @param string             $result What happened.
	 * @return void
	 */
	private function drop( string $host, array $urls, string $result ): void {
		$this->queue->delete( array_keys( $urls ) );
		$this->log( $host, count( $urls ), $result );
		$this->carry_on();
	}

	/**
	 * Forget the failures and schedule the next batch, if any waits.
	 *
	 * @return void
	 */
	private function carry_on(): void {
		delete_option( self::BACKOFF_OPTION );

		if ( $this->queue->count() > 0 ) {
			$this->schedule( self::BATCH_DELAY );
		}
	}

	/**
	 * Most URLs a host may have submitted in one day.
	 *
	 * @param string $host Host.
	 * @return int Limit.
	 */
	private function daily_limit( string $host ): int {
		/**
		 * Filters how many URLs one host may have submitted per UTC day.
		 *
		 * @since 1.11.0
		 *
		 * @param int    $limit Limit.
		 * @param string $host  Host.
		 */
		return max( 0, (int) apply_filters( 'taseo_indexnow_daily_limit', self::DAILY_LIMIT, $host ) );
	}

	/**
	 * What was submitted today.
	 *
	 * @return array<string, int> Count keyed by host.
	 */
	private function sent_today(): array {
		$daily = get_option( self::DAILY_OPTION, array() );

		return is_array( $daily ) && ( $daily['day'] ?? '' ) === gmdate( 'Y-m-d' ) ? (array) $daily['hosts'] : array();
	}

	/**
	 * Add to today's count.
	 *
	 * @param string $host  Host.
	 * @param int    $count URLs submitted.
	 * @return void
	 */
	private function count_sent( string $host, int $count ): void {
		$hosts          = $this->sent_today();
		$hosts[ $host ] = ( $hosts[ $host ] ?? 0 ) + $count;

		update_option(
			self::DAILY_OPTION,
			array(
				'day'   => gmdate( 'Y-m-d' ),
				'hosts' => $hosts,
			),
			false
		);
	}

	/**
	 * Schedule one submission.
	 *
	 * @param int $delay Seconds from now.
	 * @return void
	 */
	private function schedule( int $delay ): void {
		if ( function_exists( 'as_schedule_single_action' ) ) {
			as_schedule_single_action( time() + $delay, self::SUBMIT_HOOK, array(), 'taseo' );
		}
	}

	/**
	 * Remember one result.
	 *
	 * @param string $host   Host.
	 * @param int    $count  URLs concerned.
	 * @param string $result HTTP status or reason.
	 * @return void
	 */
	private function log( string $host, int $count, string $result ): void {
		$log = get_option( self::LOG_OPTION, array() );
		$log = is_array( $log ) ? $log : array();

		array_unshift(
			$log,
			array(
				'time'   => gmdate( 'Y-m-d H:i:s' ),
				'host'   => $host,
				'count'  => $count,
				'result' => $result,
			)
		);

		update_option( self::LOG_OPTION, array_slice( $log, 0, self::LOG_SIZE ), false );
	}
}
