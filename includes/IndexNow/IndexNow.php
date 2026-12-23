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
use TheAnother\Plugin\SEO\Meta\MetaOutput;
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
	 * Option narrowing the batch after the service rejected one, and counting
	 * the single URLs rejected in a row per host.
	 *
	 * @var string
	 */
	public const SPLIT_OPTION = 'taseo_indexnow_split';

	/**
	 * Single URLs of a host rejected in a row after which the request, not the
	 * URL, is taken to be at fault.
	 *
	 * @var int
	 */
	private const MAX_REJECTED = 3;

	/**
	 * Shared endpoint; the engines taking part share what it receives.
	 *
	 * @var string
	 */
	private const ENDPOINT = 'https://api.indexnow.org/indexnow';

	/**
	 * Most URLs in one request. The protocol allows 10,000, but each is looked
	 * at again before it is sent, and a job has to finish.
	 *
	 * @var int
	 */
	private const BATCH = 1000;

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
	 * @var array<string, array{host: string, removal: bool, type: string, subtype: string, id: int}>
	 */
	private array $pending = array();

	/**
	 * Maintenance steps running (backfill, rebuild, orphan cleaning): their
	 * writes are not news.
	 *
	 * @var int
	 */
	private int $maintenance = 0;

	/**
	 * Constructor.
	 *
	 * @param Settings            $settings   Settings.
	 * @param DomainRegistry      $domains    Domain registry.
	 * @param IndexableRepository $repository Indexable rows.
	 * @param IndexNowQueue       $queue      Waiting URLs.
	 * @param MetaOutput          $meta       Robots directives of a page.
	 */
	public function __construct(
		private readonly Settings $settings,
		private readonly DomainRegistry $domains,
		private readonly IndexableRepository $repository,
		private readonly IndexNowQueue $queue,
		private readonly MetaOutput $meta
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
		$hook_manager->register_action( 'taseo_maintenance_started', array( $this, 'start_maintenance' ), 10, 0 );
		$hook_manager->register_action( 'taseo_maintenance_finished', array( $this, 'finish_maintenance' ), 10, 0 );
		$hook_manager->register_action( 'shutdown', array( $this, 'flush' ), 10, 0 );
		$hook_manager->register_action( self::SUBMIT_HOOK, array( $this, 'submit' ), 10, 0 );
	}

	/**
	 * A maintenance step began.
	 *
	 * @return void
	 */
	public function start_maintenance(): void {
		++$this->maintenance;
	}

	/**
	 * A maintenance step ended.
	 *
	 * @return void
	 */
	public function finish_maintenance(): void {
		$this->maintenance = max( 0, $this->maintenance - 1 );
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
		if ( $this->maintenance > 0 ) {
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
		if ( ! $changed || $this->maintenance > 0 ) {
			return;
		}

		$row = $this->repository->find( $object_type, $object_subtype, $object_id );

		// Robots and canonical fields are saved after this write, so they are
		// judged when the URL is about to be sent.
		if ( null !== $row && ! empty( $row['is_indexable'] ) ) {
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
		if ( $this->maintenance > 0 ) {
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
		if ( $this->is_password_protected( $object_type, $object_id ) ) {
			return;
		}

		// A noindex page was never announced, so neither is its removal. One
		// being published is judged when it is sent, after its fields are saved.
		if ( $removal && $this->is_noindex( $row, $object_type, $object_subtype, $object_id ) ) {
			return;
		}

		// The page's own address: on the domain the site gives it, but never
		// the other page a hand-set canonical names.
		$permalink = (string) ( $row['permalink'] ?? '' );
		$url       = $this->canonical_url( array_merge( $row, array( 'canonical_url' => '' ) ), $object_type, $object_subtype, $object_id );

		if ( $this->path_of( $url ) !== $this->path_of( $permalink ) ) {
			$url = $permalink;
		}

		$url = $this->announceable( $url, $object_type, $object_subtype, $object_id );

		if ( '' === $url ) {
			return;
		}

		$this->pending[ $url ] = array(
			'host'    => strtolower( (string) wp_parse_url( $url, PHP_URL_HOST ) ),
			'removal' => $removal,
			'type'    => $object_type,
			'subtype' => $object_subtype,
			'id'      => $object_id,
		);

		if ( count( $this->pending ) >= self::BUFFER ) {
			$this->flush();
		}
	}

	/**
	 * The URL to send for a published page as it is now: its canonical, or ''
	 * when it should no longer be announced.
	 *
	 * @param string $object_type    Object type.
	 * @param string $object_subtype Object subtype.
	 * @param int    $object_id      Object ID.
	 * @return string URL or ''.
	 */
	private function current_url( string $object_type, string $object_subtype, int $object_id ): string {
		$row = $this->repository->find( $object_type, $object_subtype, $object_id );

		if ( null === $row || empty( $row['is_indexable'] ) || $this->is_password_protected( $object_type, $object_id ) ) {
			return '';
		}

		if ( $this->is_noindex( $row, $object_type, $object_subtype, $object_id ) ) {
			return '';
		}

		return $this->announceable( $this->canonical_url( $row, $object_type, $object_subtype, $object_id ), $object_type, $object_subtype, $object_id );
	}

	/**
	 * Whether the page asks not to be indexed, `taseo_robots` included.
	 *
	 * @param array<string, mixed> $row            Indexable row.
	 * @param string               $object_type    Object type.
	 * @param string               $object_subtype Object subtype.
	 * @param int                  $object_id      Object ID.
	 * @return bool Noindex.
	 */
	private function is_noindex( array $row, string $object_type, string $object_subtype, int $object_id ): bool {
		$robots = $this->meta->resolve_robots( $this->context( $row, $object_type, $object_subtype, $object_id ) );

		return array() !== array_intersect( array( 'noindex', 'none' ), $robots );
	}

	/**
	 * Apply the site's filter and keep only a URL of a host that may be told.
	 *
	 * @param string $url            URL.
	 * @param string $object_type    Object type.
	 * @param string $object_subtype Object subtype.
	 * @param int    $object_id      Object ID.
	 * @return string URL or ''.
	 */
	private function announceable( string $url, string $object_type, string $object_subtype, int $object_id ): string {
		/**
		 * Filters the URL announced for an object. Return '' to announce nothing.
		 *
		 * @since 1.11.0
		 *
		 * @param string $url            URL.
		 * @param string $object_type    Object type.
		 * @param string $object_subtype Object subtype.
		 * @param int    $object_id      Object ID.
		 */
		$url = apply_filters( 'taseo_indexnow_url', $url, $object_type, $object_subtype, $object_id );

		if ( ! is_string( $url ) || 1 !== preg_match( '#^https?://#i', $url ) ) {
			return '';
		}

		return $this->is_host_allowed( (string) wp_parse_url( $url, PHP_URL_HOST ) ) ? $url : '';
	}

	/**
	 * Path and query of a URL, for comparing addresses across domains.
	 *
	 * @param string $url URL.
	 * @return string Path and query.
	 */
	private function path_of( string $url ): string {
		return (string) wp_parse_url( $url, PHP_URL_PATH ) . '?' . (string) wp_parse_url( $url, PHP_URL_QUERY );
	}

	/**
	 * Whether the object is a post behind a password.
	 *
	 * @param string $object_type Object type.
	 * @param int    $object_id   Object ID.
	 * @return bool Protected.
	 */
	private function is_password_protected( string $object_type, int $object_id ): bool {
		return 'post' === $object_type && '' !== (string) get_post_field( 'post_password', $object_id );
	}

	/**
	 * The context the canonical and robots filters expect.
	 *
	 * @param array<string, mixed> $row            Indexable row.
	 * @param string               $object_type    Object type.
	 * @param string               $object_subtype Object subtype.
	 * @param int                  $object_id      Object ID.
	 * @return array<string, mixed> Context.
	 */
	private function context( array $row, string $object_type, string $object_subtype, int $object_id ): array {
		return array(
			'object_type'    => $object_type,
			'object_subtype' => $object_subtype,
			'object_id'      => $object_id,
			'post_type'      => 'post' === $object_type ? (string) get_post_type( $object_id ) : '',
			'permalink'      => (string) ( $row['permalink'] ?? '' ),
			'row'            => $row,
			'vars'           => array(),
		);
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
		$base = ! empty( $row['canonical_url'] ) ? (string) $row['canonical_url'] : (string) ( $row['permalink'] ?? '' );

		/** This filter is documented in includes/Meta/MetaOutput.php */
		$url = apply_filters( 'taseo_canonical_url', $base, $this->context( $row, $object_type, $object_subtype, $object_id ) );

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

		$urls          = $this->pending;
		$this->pending = array();

		$this->enqueue( $urls );
		$this->schedule( self::COLLECT_DELAY );
	}

	/**
	 * Add to the queue and say what did not get in.
	 *
	 * @param array<string, array{host: string, removal: bool, type: string, subtype: string, id: int}> $urls Entries keyed by URL.
	 * @return void
	 */
	private function enqueue( array $urls ): void {
		$result = $this->queue->add( $urls );

		if ( $result['dropped'] > 0 ) {
			$this->log( '', $result['dropped'], 'dropped: queue full' );
		}

		if ( $result['failed'] > 0 ) {
			$this->log( '', $result['failed'], 'lost: queue write failed' );
			// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- a lost write is worth a server log line.
			error_log( sprintf( 'The Another SEO: %d IndexNow URLs could not be written to the queue.', $result['failed'] ) );
		}
	}

	/**
	 * Submit one batch of one host, unless a submission is already running.
	 *
	 * @return void
	 */
	public function submit(): void {
		if ( ! $this->queue->lock() ) {
			// This job is used up: leave another so the queue is not stranded.
			$this->schedule( self::BATCH_DELAY );
			return;
		}

		try {
			$this->submit_batch();
		} finally {
			$this->queue->unlock();
		}
	}

	/**
	 * One submission.
	 *
	 * @return void
	 */
	private function submit_batch(): void {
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

		$split = (array) get_option( self::SPLIT_OPTION, array() );
		$batch = $this->queue->next_batch( min( self::BATCH, (int) ( $split['limit'] ?? self::BATCH ) ), $waiting );
		$host  = $batch['host'];

		if ( array() === $batch['rows'] ) {
			// Only URLs still settling, or of held-back hosts, are left.
			if ( $this->queue->count() > 0 ) {
				$this->schedule( self::COLLECT_DELAY );
			}

			return;
		}

		if ( ! $this->is_host_allowed( $host ) ) {
			$this->drop( $host, array_keys( $batch['rows'] ), 'skipped: not a production host' );
			return;
		}

		$room = $this->daily_limit( $host ) - ( $sent[ $host ] ?? 0 );

		if ( $room <= 0 ) {
			// A limit of zero: nothing of this host is ever sent.
			$this->drop( $host, array_keys( $batch['rows'] ), 'skipped: daily limit is 0' );
			return;
		}

		$urls = $this->check( array_slice( $batch['rows'], 0, $room, true ) );

		if ( array() === $urls ) {
			$this->carry_on();
			return;
		}

		$this->post( $host, $key, $urls, $backoff, $split );
	}

	/**
	 * Look at each URL again: what is no longer to be announced leaves the
	 * queue, and a page whose canonical moved is queued under the new one.
	 *
	 * @param array<int, array{url: string, removal: bool, type: string, subtype: string, id: int}> $rows Claimed rows keyed by row ID.
	 * @return array<int, string> URLs to send, keyed by row ID.
	 */
	private function check( array $rows ): array {
		$urls  = array();
		$stale = array();
		$moved = array();

		foreach ( $rows as $row_id => $row ) {
			$url = $row['removal'] ? $row['url'] : $this->current_url( $row['type'], $row['subtype'], $row['id'] );

			if ( $url === $row['url'] ) {
				$urls[ $row_id ] = $url;
				continue;
			}

			$stale[] = $row_id;

			if ( '' !== $url ) {
				$moved[ $url ] = array(
					'host'    => strtolower( (string) wp_parse_url( $url, PHP_URL_HOST ) ),
					'removal' => false,
					'type'    => $row['type'],
					'subtype' => $row['subtype'],
					'id'      => $row['id'],
				);
			}
		}

		if ( array() !== $stale ) {
			$this->queue->delete( $stale );
		}

		if ( array() !== $moved ) {
			$this->enqueue( $moved );
		}

		return $urls;
	}

	/**
	 * Send URLs and act on the answer.
	 *
	 * @param string               $host    Host.
	 * @param string               $key     Key.
	 * @param array<int, string>   $urls    URLs keyed by row ID.
	 * @param mixed                $backoff Failure counts so far.
	 * @param array<string, mixed> $split   Batch narrowing so far.
	 * @return void
	 */
	private function post( string $host, string $key, array $urls, $backoff, array $split ): void {
		$scheme = (string) wp_parse_url( (string) reset( $urls ), PHP_URL_SCHEME );
		$path   = trim( (string) wp_parse_url( (string) home_url(), PHP_URL_PATH ), '/' );

		$response = wp_remote_post(
			self::ENDPOINT,
			array(
				'timeout' => 15, // phpcs:ignore WordPressVIPMinimum.Performance.RemoteRequestTimeout.timeout_timeout -- background job.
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
			unset( $split['limit'], $split['rejected'][ $host ] );
			$this->save_split( $split );
			$this->carry_on();
			return;
		}

		if ( 400 === $code || 422 === $code ) {
			$this->rejected( $host, $urls, $code, $split );
			return;
		}

		// A refused key is counted apart from rate limits and outages.
		$counter             = 403 === $code ? 'refused' : 'attempts';
		$backoff             = is_array( $backoff ) ? $backoff : array();
		$backoff[ $counter ] = (int) ( $backoff[ $counter ] ?? 0 ) + 1;

		// The key was not accepted: hold this host for a day and keep its URLs.
		if ( 403 === $code && $backoff[ $counter ] >= self::MAX_KEY_ATTEMPTS ) {
			$this->hold( $host, $code );
			$this->log( $host, count( $urls ), 'stopped: 403, key refused' );
			$this->carry_on();
			return;
		}

		if ( $backoff[ $counter ] >= self::MAX_ATTEMPTS ) {
			$this->drop( $host, array_keys( $urls ), 'given up: ' . $code );
			return;
		}

		$delay = min( DAY_IN_SECONDS, self::COLLECT_DELAY * ( 2 ** ( $backoff[ $counter ] - 1 ) ) );

		if ( ! is_wp_error( $response ) ) {
			$delay = max( $delay, min( DAY_IN_SECONDS, (int) wp_remote_retrieve_header( $response, 'retry-after' ) ) );
		}

		$backoff['until'] = time() + $delay;
		update_option( self::BACKOFF_OPTION, $backoff, false );
		$this->log( $host, count( $urls ), 'retry: ' . $code );
		$this->schedule( $delay );
	}

	/**
	 * The request was called wrong: halve the batch to find the URL at fault,
	 * and drop it once it is alone. When single URLs of a host keep being
	 * rejected the fault is not in them: hold the host and keep its URLs.
	 *
	 * @param string               $host  Host.
	 * @param array<int, string>   $urls  URLs keyed by row ID.
	 * @param int                  $code  HTTP status.
	 * @param array<string, mixed> $split Batch narrowing so far.
	 * @return void
	 */
	private function rejected( string $host, array $urls, int $code, array $split ): void {
		if ( count( $urls ) > 1 ) {
			$split['limit'] = intdiv( count( $urls ), 2 );
			$this->save_split( $split );
			$this->log( $host, count( $urls ), 'split: ' . $code );
			$this->carry_on();
			return;
		}

		unset( $split['limit'] );
		$rejected = (int) ( $split['rejected'][ $host ] ?? 0 ) + 1;

		if ( $rejected < self::MAX_REJECTED ) {
			$split['rejected'][ $host ] = $rejected;
			$this->save_split( $split );
			$this->drop( $host, array_keys( $urls ), 'rejected: ' . $code );
			return;
		}

		unset( $split['rejected'][ $host ] );
		$this->save_split( $split );
		$this->hold( $host, $code );
		$this->log( $host, count( $urls ), 'stopped: ' . $code . ', requests rejected' );
		$this->carry_on();
	}

	/**
	 * Store the batch narrowing, or forget it when there is nothing to keep.
	 *
	 * @param array<string, mixed> $split Batch narrowing.
	 * @return void
	 */
	private function save_split( array $split ): void {
		$split = array_filter( $split );

		if ( array() === $split ) {
			delete_option( self::SPLIT_OPTION );
			return;
		}

		update_option( self::SPLIT_OPTION, $split, false );
	}

	/**
	 * Send nothing of a host for a day.
	 *
	 * @param string $host Host.
	 * @param int    $code Status that caused it.
	 * @return void
	 */
	private function hold( string $host, int $code ): void {
		$blocked          = $this->blocked_hosts();
		$blocked[ $host ] = array(
			'until' => time() + DAY_IN_SECONDS,
			'code'  => $code,
		);
		update_option( self::BLOCKED_OPTION, $blocked, false );
	}

	/**
	 * Hosts held back after the service refused their key or their requests.
	 *
	 * @return array<string, array{until: int, code: int}> Entries keyed by host.
	 */
	public function blocked_hosts(): array {
		$blocked = get_option( self::BLOCKED_OPTION, array() );

		return array_filter( is_array( $blocked ) ? $blocked : array(), static fn( $entry ): bool => (int) ( $entry['until'] ?? 0 ) > time() );
	}

	/**
	 * Take a batch that will not be sent off the queue.
	 *
	 * @param string          $host   Host.
	 * @param array<int, int> $ids    Row IDs.
	 * @param string          $result What happened.
	 * @return void
	 */
	private function drop( string $host, array $ids, string $result ): void {
		$this->queue->delete( $ids );
		$this->log( $host, count( $ids ), $result );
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
	 * Make sure one submission is pending no later than a delay from now. A
	 * running one is not pending, so it can still schedule its successor.
	 *
	 * @param int $delay Seconds from now.
	 * @return void
	 */
	private function schedule( int $delay ): void {
		if ( ! function_exists( 'as_schedule_single_action' ) ) {
			return;
		}

		$due = as_get_scheduled_actions(
			array(
				'hook'         => self::SUBMIT_HOOK,
				'group'        => 'taseo',
				'status'       => 'pending',
				'date'         => gmdate( 'Y-m-d H:i:s', time() + $delay ),
				'date_compare' => '<=',
				'per_page'     => 1,
			),
			'ids'
		);

		if ( ! empty( $due ) ) {
			return;
		}

		// Only a later one can be left: replace it.
		as_unschedule_all_actions( self::SUBMIT_HOOK, array(), 'taseo' );
		as_schedule_single_action( time() + $delay, self::SUBMIT_HOOK, array(), 'taseo' );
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
