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
	 * URLs collected in this request: host keyed by URL.
	 *
	 * @var array<string, string>
	 */
	private array $pending = array();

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
		if ( ! $this->settings->is_indexnow_enabled() ) {
			return;
		}

		IndexNowQueueTable::maybe_upgrade();

		$hook_manager->register_filter( 'taseo_verification_files', array( $this, 'add_key_file' ) );
		$hook_manager->register_action( 'taseo_indexable_writing', array( $this, 'handle_writing' ), 10, 4 );
		$hook_manager->register_action( 'taseo_indexable_synced', array( $this, 'handle_synced' ), 10, 4 );
		$hook_manager->register_action( 'taseo_indexable_deleting', array( $this, 'handle_deleting' ), 10, 3 );
		$hook_manager->register_action( 'shutdown', array( $this, 'flush' ), 10, 0 );
		$hook_manager->register_action( self::SUBMIT_HOOK, array( $this, 'submit' ), 10, 0 );
	}

	/**
	 * Whether URLs of a host may be announced.
	 *
	 * @param string $host Host name.
	 * @return bool Allowed.
	 */
	public function is_host_allowed( string $host ): bool {
		$host = DomainRegistry::normalize_host( $host );

		if ( '' === $host || 'production' !== wp_get_environment_type() || '0' === (string) get_option( 'blog_public', '1' ) ) {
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
		$row = $this->repository->find( $object_type, $object_subtype, $object_id );

		if ( null === $row || empty( $row['is_indexable'] ) ) {
			return;
		}

		if ( empty( $fields['is_indexable'] ) || (string) ( $fields['permalink'] ?? '' ) !== (string) $row['permalink'] ) {
			$this->collect( $row, $object_type, $object_subtype, $object_id );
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
		if ( ! $changed ) {
			return;
		}

		$row = $this->repository->find( $object_type, $object_subtype, $object_id );

		if ( null !== $row && ! empty( $row['is_indexable'] ) && empty( $row['robots_noindex'] ) ) {
			$this->collect( $row, $object_type, $object_subtype, $object_id );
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
		$row = $this->repository->find( $object_type, $object_subtype, $object_id );

		if ( null !== $row && ! empty( $row['is_indexable'] ) ) {
			$this->collect( $row, $object_type, $object_subtype, $object_id );
		}
	}

	/**
	 * Hold one row's URL until the end of the request.
	 *
	 * @param array<string, mixed> $row            Indexable row.
	 * @param string               $object_type    Object type.
	 * @param string               $object_subtype Object subtype.
	 * @param int                  $object_id      Object ID.
	 * @return void
	 */
	private function collect( array $row, string $object_type, string $object_subtype, int $object_id ): void {
		$url = ! empty( $row['canonical_url'] ) ? (string) $row['canonical_url'] : (string) ( $row['permalink'] ?? '' );

		/**
		 * Filters the URL announced for an object, for a site whose canonical
		 * address differs from the permalink. Return '' to announce nothing.
		 *
		 * @since 1.11.0
		 *
		 * @param string $url            Canonical override, else permalink.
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

		$this->pending[ $url ] = $host;

		if ( count( $this->pending ) >= self::BUFFER ) {
			$this->flush();
		}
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

		$key   = $this->settings->get_indexnow_key();
		$batch = $this->queue->next_batch( self::BATCH );
		$host  = $batch['host'];
		$urls  = $batch['urls'];

		if ( '' === $key || array() === $urls ) {
			return;
		}

		if ( ! $this->is_host_allowed( $host ) ) {
			$this->finish( $host, $urls, 'skipped: not a production host' );
			return;
		}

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

		// 400 and 422 say the request itself is wrong: sending it again cannot help.
		if ( 200 === $code || 202 === $code || 400 === $code || 422 === $code ) {
			$this->finish( $host, $urls, (string) $code );
			return;
		}

		$attempts = (int) ( $backoff['attempts'] ?? 0 ) + 1;

		if ( $attempts >= self::MAX_ATTEMPTS ) {
			$this->finish( $host, $urls, 'given up: ' . $code );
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
	 * Take a batch off the queue and carry on with what is left.
	 *
	 * @param string             $host   Host.
	 * @param array<int, string> $urls   URLs keyed by row ID.
	 * @param string             $result What happened.
	 * @return void
	 */
	private function finish( string $host, array $urls, string $result ): void {
		$this->queue->delete( array_keys( $urls ) );
		delete_option( self::BACKOFF_OPTION );
		$this->log( $host, count( $urls ), $result );

		if ( $this->queue->count() > 0 ) {
			$this->schedule( self::BATCH_DELAY );
		}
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
