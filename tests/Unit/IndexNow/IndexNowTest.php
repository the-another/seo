<?php
declare(strict_types=1);

namespace TheAnother\Plugin\SEO\Tests\IndexNow;

use Brain\Monkey;
use Brain\Monkey\Filters;
use Brain\Monkey\Functions;
use Mockery;
use Mockery\Adapter\Phpunit\MockeryPHPUnitIntegration;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use TheAnother\Plugin\SEO\Domains\DomainRegistry;
use TheAnother\Plugin\SEO\HookManager;
use TheAnother\Plugin\SEO\Indexable\IndexableRepository;
use TheAnother\Plugin\SEO\IndexNow\IndexNow;
use TheAnother\Plugin\SEO\IndexNow\IndexNowQueue;
use TheAnother\Plugin\SEO\Meta\MetaOutput;
use TheAnother\Plugin\SEO\Settings\Settings;

#[CoversClass( IndexNow::class )]
class IndexNowTest extends TestCase {
	use MockeryPHPUnitIntegration;

	private const KEY = '0123456789abcdef0123456789abcdef';

	private Settings $settings;
	private DomainRegistry $domains;
	private IndexableRepository $repository;
	private IndexNowQueue $queue;
	private MetaOutput $meta;
	private IndexNow $indexnow;

	/** @var array<int, string> */
	private array $passwords = array();

	/** @var array<int, array<string, mixed>> */
	private array $logged = array();

	private bool $pending_due = false;

	/** @var array<string, mixed> */
	private array $options = array();

	/** @var array<int, int> */
	private array $delays = array();

	private string $environment = 'production';

	protected function setUp(): void {
		parent::setUp();
		Monkey\setUp();

		$this->options     = array();
		$this->delays      = array();
		$this->environment = 'production';

		if ( ! defined( 'DAY_IN_SECONDS' ) ) {
			define( 'DAY_IN_SECONDS', 86400 );
		}

		if ( ! defined( 'HOUR_IN_SECONDS' ) ) {
			define( 'HOUR_IN_SECONDS', 3600 );
		}

		Functions\when( 'get_post_type' )->justReturn( 'product' );

		Functions\when( 'wp_get_environment_type' )->alias( fn() => $this->environment );
		Functions\when( 'get_option' )->alias( fn( string $name, $fallback = false ) => $this->options[ $name ] ?? $fallback );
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
		Functions\when( 'wp_parse_url' )->alias( 'parse_url' );
		Functions\when( 'wp_json_encode' )->alias( 'json_encode' );
		Functions\when( 'home_url' )->justReturn( 'https://example.com' );
		Functions\when( 'sanitize_text_field' )->returnArg();
		Functions\when( 'wp_unslash' )->returnArg();
		$this->passwords   = array();
		$this->pending_due = false;

		Functions\when( 'get_post_field' )->alias( fn( string $field, int $id ) => $this->passwords[ $id ] ?? '' );
		Functions\when( 'as_get_scheduled_actions' )->alias( fn() => $this->pending_due ? array( 1 ) : array() );
		Functions\when( 'as_unschedule_all_actions' )->justReturn( null );
		Functions\when( 'as_schedule_single_action' )->alias(
			function ( int $at ): int {
				$this->delays[] = $at - time();
				return 1;
			}
		);

		$this->settings   = Mockery::mock( Settings::class );
		$this->domains    = Mockery::mock( DomainRegistry::class );
		$this->repository = Mockery::mock( IndexableRepository::class );
		$this->queue      = Mockery::mock( IndexNowQueue::class );
		$this->meta       = Mockery::mock( MetaOutput::class );
		$this->meta->shouldReceive( 'resolve_robots' )->andReturnUsing(
			fn( array $ctx ): array => empty( $ctx['row']['robots_noindex'] ) ? array() : array( 'noindex' )
		)->byDefault();
		$this->queue->shouldReceive( 'lock' )->andReturn( true )->byDefault();
		$this->queue->shouldReceive( 'unlock' )->byDefault();

		$this->settings->shouldReceive( 'get_indexnow_key' )->andReturn( self::KEY )->byDefault();
		$this->domains->shouldReceive( 'get_hosts' )->andReturn( array( 'example.com', 'beta.example.com', 'shop.local', '10.0.0.1', 'farm.com' ) );

		$this->indexnow = new IndexNow( $this->settings, $this->domains, $this->repository, $this->queue, $this->meta );
	}

	protected function tearDown(): void {
		unset( $_SERVER['HTTP_HOST'] );
		Monkey\tearDown();
		parent::tearDown();
	}

	public function test_nothing_is_hooked_while_switched_off(): void {
		$this->settings->shouldReceive( 'is_indexnow_enabled' )->andReturn( false );
		$hooks = Mockery::mock( HookManager::class );
		$hooks->shouldNotReceive( 'register_action' );
		$hooks->shouldNotReceive( 'register_filter' );

		$this->indexnow->init( $hooks );
	}

	#[TestWith( array( 'example.com', true ) )]
	#[TestWith( array( 'www.example.com', true ) )]
	#[TestWith( array( 'beta.example.com', false ) )]
	#[TestWith( array( 'shop.local', false ) )]
	#[TestWith( array( '10.0.0.1', false ) )]
	#[TestWith( array( 'elsewhere.com', false ) )]
	public function test_only_production_hosts_are_allowed( string $host, bool $expected ): void {
		$this->assertSame( $expected, $this->indexnow->is_host_allowed( $host ) );
	}

	public function test_a_non_production_environment_or_hidden_site_allows_no_host(): void {
		$this->environment = 'staging';
		$this->assertFalse( $this->indexnow->is_host_allowed( 'example.com' ) );

		$this->environment            = 'production';
		$this->options['blog_public'] = '0';
		$this->assertFalse( $this->indexnow->is_host_allowed( 'example.com' ) );
	}

	public function test_the_key_file_is_served_only_on_an_allowed_host(): void {
		$_SERVER['HTTP_HOST'] = 'example.com';
		$this->assertSame( self::KEY, $this->indexnow->add_key_file( array() )[ self::KEY . '.txt' ]['body'] );

		$_SERVER['HTTP_HOST'] = 'beta.example.com';
		$this->assertSame( array(), $this->indexnow->add_key_file( array() ) );
	}

	/**
	 * A collected entry.
	 */
	private function entry( bool $removal, int $id, string $host = 'example.com', string $subtype = 'product' ): array {
		return array(
			'host'    => $host,
			'removal' => $removal,
			'type'    => 'post',
			'subtype' => $subtype,
			'id'      => $id,
		);
	}

	/**
	 * A published row.
	 */
	private function row( string $path, array $extra = array() ): array {
		return array_merge(
			array(
				'permalink'    => 'https://example.com/' . $path . '/',
				'is_indexable' => '1',
			),
			$extra
		);
	}

	private function expect_added( array $urls ): void {
		$this->queue->shouldReceive( 'add' )->once()->with( $urls )->andReturn(
			array(
				'dropped' => 0,
				'failed'  => 0,
			)
		);
	}

	public function test_published_and_removed_urls_are_queued_once_each(): void {
		$rows = array(
			1 => $this->row( 'new' ),
			2 => $this->row( 'trashed' ),
			3 => $this->row( 'deleted' ),
		);
		$this->repository->shouldReceive( 'find' )->andReturnUsing( fn( $type, $subtype, int $id ) => $rows[ $id ] );

		$this->indexnow->handle_synced( 'post', 'product', 1, true );
		$this->indexnow->handle_synced( 'post', 'product', 1, true );
		$this->indexnow->handle_writing( 'post', 'product', 2, array( 'permalink' => '', 'is_indexable' => false ) );
		$this->indexnow->handle_deleting( 'post', 'product', 3 );

		$this->expect_added(
			array(
				'https://example.com/new/'     => $this->entry( false, 1 ),
				'https://example.com/trashed/' => $this->entry( true, 2 ),
				'https://example.com/deleted/' => $this->entry( true, 3 ),
			)
		);

		$this->indexnow->flush();

		$this->assertCount( 1, $this->delays );
	}

	public function test_no_second_submission_is_scheduled_while_one_is_due(): void {
		$this->pending_due = true;
		$this->repository->shouldReceive( 'find' )->andReturn( $this->row( 'a' ) );
		$this->expect_added( array( 'https://example.com/a/' => $this->entry( false, 1 ) ) );

		$this->indexnow->handle_synced( 'post', 'product', 1 );
		$this->indexnow->flush();

		$this->assertSame( array(), $this->delays );
	}

	public function test_an_unchanged_row_and_an_unchanged_address_queue_nothing(): void {
		$this->repository->shouldReceive( 'find' )->andReturn( $this->row( 'a' ) );
		$this->queue->shouldNotReceive( 'add' );

		$this->indexnow->handle_synced( 'post', 'product', 1, false );
		$this->indexnow->handle_writing( 'post', 'product', 1, array( 'permalink' => 'https://example.com/a/', 'is_indexable' => true ) );
		$this->indexnow->flush();
	}

	public function test_the_brand_home_is_used_for_published_and_removed_pages(): void {
		$this->repository->shouldReceive( 'find' )->andReturn( $this->row( 'lot' ) );
		Filters\expectApplied( 'taseo_canonical_url' )->andReturnUsing(
			fn( string $url ): string => str_replace( 'example.com', 'mbgs-pinned.farm.com', $url )
		);
		$this->expect_added( array( 'https://farm.com/lot/' => $this->entry( true, 5, 'farm.com', 'aucteeno_item__farm' ) ) );

		$this->indexnow->handle_deleting( 'post', 'aucteeno_item__farm', 5 );
		$this->indexnow->flush();
	}

	public function test_a_removal_names_the_removed_page_not_its_canonical_target(): void {
		$this->repository->shouldReceive( 'find' )->andReturn( $this->row( 'a', array( 'canonical_url' => 'https://example.com/other/' ) ) );
		$this->expect_added( array( 'https://example.com/a/' => $this->entry( true, 1 ) ) );

		$this->indexnow->handle_deleting( 'post', 'product', 1 );
		$this->indexnow->flush();
	}

	public function test_a_password_protected_post_is_never_queued(): void {
		$this->passwords[1] = 'secret';
		$this->repository->shouldReceive( 'find' )->andReturn( $this->row( 'a' ) );
		$this->queue->shouldNotReceive( 'add' );

		$this->indexnow->handle_synced( 'post', 'product', 1 );
		$this->indexnow->handle_deleting( 'post', 'product', 1 );
		$this->indexnow->flush();
	}

	public function test_maintenance_announces_nothing(): void {
		$this->repository->shouldReceive( 'find' )->andReturn( $this->row( 'a' ) );
		$this->expect_added( array( 'https://example.com/a/' => $this->entry( false, 1 ) ) );

		$this->indexnow->start_maintenance();
		$this->indexnow->handle_synced( 'post', 'product', 1 );
		$this->indexnow->handle_writing( 'post', 'product', 1, array( 'is_indexable' => false ) );
		$this->indexnow->handle_deleting( 'post', 'product', 1 );
		$this->indexnow->flush();
		$this->indexnow->finish_maintenance();

		$this->indexnow->handle_synced( 'post', 'product', 1 );
		$this->indexnow->flush();
	}

	public function test_a_failed_queue_write_is_logged(): void {
		$this->repository->shouldReceive( 'find' )->andReturn( $this->row( 'a' ) );
		$this->queue->shouldReceive( 'add' )->andReturn(
			array(
				'dropped' => 0,
				'failed'  => 1,
			)
		);
		$sink = tempnam( sys_get_temp_dir(), 'taseo' );
		$was  = (string) ini_set( 'error_log', $sink );

		$this->indexnow->handle_synced( 'post', 'product', 1 );
		$this->indexnow->flush();
		ini_set( 'error_log', $was );

		$this->assertStringContainsString( '1 IndexNow URLs', (string) file_get_contents( $sink ) );
		unlink( $sink );
		$this->assertSame( 'lost: queue write failed', $this->options[ IndexNow::LOG_OPTION ][0]['result'] );
	}

	public function test_a_non_production_install_hooks_nothing(): void {
		$this->environment = 'staging';
		$this->settings->shouldReceive( 'is_indexnow_enabled' )->andReturn( true );
		$hooks = Mockery::mock( HookManager::class );
		$hooks->shouldNotReceive( 'register_action' );

		$this->indexnow->init( $hooks );
	}

	/**
	 * Queue a claimed batch of published pages and the service's answer.
	 *
	 * @param int                $code  Status.
	 * @param array<int, string> $paths Row ID (also the post ID) => path.
	 */
	private function answer( int $code, array $paths = array( 7 => 'a' ) ): void {
		$rows = array();

		foreach ( $paths as $id => $path ) {
			$rows[ $id ] = array(
				'url'     => 'https://example.com/' . $path . '/',
				'removal' => false,
				'type'    => 'post',
				'subtype' => 'product',
				'id'      => $id,
			);
		}

		$this->queue->shouldReceive( 'next_batch' )->andReturn(
			array(
				'host' => 'example.com',
				'rows' => $rows,
			)
		)->byDefault();
		$this->repository->shouldReceive( 'find' )->andReturnUsing( fn( $type, $subtype, int $id ) => $this->row( $paths[ $id ] ) )->byDefault();
		Functions\when( 'wp_remote_retrieve_response_code' )->justReturn( $code );
		Functions\when( 'wp_remote_retrieve_header' )->justReturn( '' );
	}

	public function test_an_accepted_batch_is_remembered_as_sent(): void {
		$this->answer( 200 );
		Functions\expect( 'wp_remote_post' )->once()->andReturnUsing(
			function ( string $url, array $args ): array {
				$body = json_decode( $args['body'], true );
				$this->assertSame( 'example.com', $body['host'] );
				$this->assertSame( 'https://example.com/' . self::KEY . '.txt', $body['keyLocation'] );
				$this->assertSame( array( 'https://example.com/a/' ), $body['urlList'] );
				return array();
			}
		);
		$this->queue->shouldReceive( 'mark_sent' )->once()->with( array( 7 ) );
		$this->queue->shouldReceive( 'count' )->andReturn( 0 );

		$this->indexnow->submit();

		$this->assertSame( '200', $this->options[ IndexNow::LOG_OPTION ][0]['result'] );
		$this->assertSame( array(), $this->delays );
	}

	public function test_nothing_is_sent_while_another_submission_runs(): void {
		$this->queue->shouldReceive( 'lock' )->andReturn( false );
		$this->queue->shouldNotReceive( 'next_batch' );
		Functions\expect( 'wp_remote_post' )->never();

		$this->indexnow->submit();

		$this->assertSame( array( 60 ), $this->delays );
	}

	/**
	 * Robots, password and canonical saved after the write are seen at send time.
	 */
	public function test_what_one_save_changed_later_is_honoured_when_sending(): void {
		$this->answer( 200, array( 1 => 'noindex', 2 => 'filtered', 3 => 'locked', 4 => 'elsewhere', 5 => 'moved' ) );
		$this->passwords[3] = 'secret';
		$rows               = array(
			1 => $this->row( 'noindex', array( 'robots_noindex' => '1' ) ),
			2 => $this->row( 'filtered' ),
			3 => $this->row( 'locked' ),
			4 => $this->row( 'elsewhere', array( 'canonical_url' => 'https://elsewhere.com/x/' ) ),
			5 => $this->row( 'moved', array( 'canonical_url' => 'https://example.com/home/' ) ),
		);
		$this->repository->shouldReceive( 'find' )->andReturnUsing( fn( $type, $subtype, int $id ) => $rows[ $id ] );
		// What a taseo_robots subscriber answers for row 2.
		$this->meta->shouldReceive( 'resolve_robots' )->andReturnUsing(
			fn( array $ctx ): array => ( 2 === $ctx['object_id'] || ! empty( $ctx['row']['robots_noindex'] ) ) ? array( 'noindex' ) : array()
		);
		$this->queue->shouldReceive( 'delete' )->once()->with( array( 1, 2, 3, 4, 5 ) );
		$this->expect_added( array( 'https://example.com/home/' => $this->entry( false, 5 ) ) );
		$this->queue->shouldReceive( 'count' )->andReturn( 1 );
		Functions\expect( 'wp_remote_post' )->never();

		$this->indexnow->submit();
	}

	public function test_a_rate_limit_is_retried_later(): void {
		$this->answer( 429 );
		Functions\expect( 'wp_remote_post' )->once()->andReturn( array() );
		$this->queue->shouldNotReceive( 'delete' );

		$this->indexnow->submit();
		// A second run inside the wait sends nothing.
		$this->indexnow->submit();

		$this->assertSame( 1, $this->options[ IndexNow::BACKOFF_OPTION ]['attempts'] );
		$this->assertCount( 2, $this->delays );
	}

	public function test_a_rejected_batch_is_split_and_the_single_url_dropped(): void {
		$this->answer( 422, array( 1 => 'a', 2 => 'b' ) );
		Functions\expect( 'wp_remote_post' )->twice()->andReturn( array() );
		$this->queue->shouldReceive( 'count' )->andReturn( 2 );

		$this->indexnow->submit();
		$this->assertSame( 1, $this->options[ IndexNow::SPLIT_OPTION ]['limit'] );

		$this->answer( 422, array( 1 => 'a' ) );
		$this->queue->shouldReceive( 'next_batch' )->once()->with( 1, array() )->andReturn(
			array(
				'host' => 'example.com',
				'rows' => array(
					1 => array(
						'url'     => 'https://example.com/a/',
						'removal' => true,
						'type'    => 'post',
						'subtype' => 'product',
						'id'      => 1,
					),
				),
			)
		);
		$this->queue->shouldReceive( 'delete' )->once()->with( array( 1 ) );

		$this->indexnow->submit();
		$this->assertSame( 1, $this->options[ IndexNow::SPLIT_OPTION ]['rejected']['example.com'] );
	}

	public function test_a_constant_rejection_holds_the_host_and_keeps_its_urls(): void {
		$waiting = array( 1, 2, 3, 4, 5, 6 );
		$dropped = array();
		$posts   = 0;
		$this->answer( 422, array( 1 => 'a', 2 => 'b', 3 => 'c', 4 => 'd', 5 => 'e', 6 => 'f' ) );
		$this->queue->shouldReceive( 'next_batch' )->andReturnUsing(
			function ( int $limit, array $excluded ) use ( &$waiting ): array {
				$rows = array();

				foreach ( in_array( 'example.com', $excluded, true ) ? array() : array_slice( $waiting, 0, $limit ) as $id ) {
					$rows[ $id ] = array(
						'url'     => 'https://example.com/' . $id . '/',
						'removal' => true,
						'type'    => 'post',
						'subtype' => 'product',
						'id'      => $id,
					);
				}

				return array(
					'host' => array() === $rows ? '' : 'example.com',
					'rows' => $rows,
				);
			}
		);
		$this->queue->shouldReceive( 'delete' )->andReturnUsing(
			function ( array $ids ) use ( &$waiting, &$dropped ): void {
				$dropped = array_merge( $dropped, $ids );
				$waiting = array_values( array_diff( $waiting, $ids ) );
			}
		);
		$this->queue->shouldReceive( 'count' )->andReturnUsing( fn(): int => count( $waiting ) );
		Functions\when( 'wp_remote_post' )->alias(
			function () use ( &$posts ): array {
				++$posts;
				return array();
			}
		);

		for ( $run = 0; $run < 40; $run++ ) {
			$this->indexnow->submit();
		}

		$this->assertSame( array( 1, 2 ), $dropped );
		$this->assertSame( 422, $this->indexnow->blocked_hosts()['example.com']['code'] );
		$this->assertLessThan( 12, $posts );
		$this->assertArrayNotHasKey( IndexNow::SPLIT_OPTION, $this->options );
	}

	public function test_the_removal_of_a_noindex_page_is_not_announced(): void {
		$this->repository->shouldReceive( 'find' )->andReturn( $this->row( 'a', array( 'robots_noindex' => '1' ) ) );
		$this->queue->shouldNotReceive( 'add' );

		$this->indexnow->handle_deleting( 'post', 'product', 1 );
		$this->indexnow->handle_writing( 'post', 'product', 1, array( 'is_indexable' => false ) );
		$this->indexnow->flush();
	}

	public function test_a_refused_key_stops_after_three_tries_counted_apart_from_rate_limits(): void {
		$this->options[ IndexNow::BACKOFF_OPTION ] = array( 'attempts' => 5 );
		$this->answer( 403 );
		Functions\expect( 'wp_remote_post' )->times( 3 )->andReturn( array() );
		$this->queue->shouldNotReceive( 'delete' );
		$this->queue->shouldReceive( 'count' )->andReturn( 1 );

		$this->indexnow->submit();
		$this->assertSame( array(), $this->indexnow->blocked_hosts() );

		for ( $try = 0; $try < 2; $try++ ) {
			$this->options[ IndexNow::BACKOFF_OPTION ]['until'] = 0;
			$this->indexnow->submit();
		}

		$this->assertArrayHasKey( 'example.com', $this->indexnow->blocked_hosts() );
	}

	public function test_the_daily_limit_holds_a_host_back(): void {
		$this->options[ IndexNow::DAILY_OPTION ] = array(
			'day'   => gmdate( 'Y-m-d' ),
			'hosts' => array( 'example.com' => 50000 ),
		);
		$this->queue->shouldReceive( 'next_batch' )->once()->with( 1000, array( 'example.com' ) )->andReturn(
			array(
				'host' => '',
				'rows' => array(),
			)
		);
		$this->queue->shouldReceive( 'count' )->andReturn( 3 );
		Functions\expect( 'wp_remote_post' )->never();

		$this->indexnow->submit();

		$this->assertCount( 1, $this->delays );
	}

	public function test_a_queued_test_host_is_discarded_without_a_request(): void {
		$this->queue->shouldReceive( 'next_batch' )->andReturn(
			array(
				'host' => 'beta.example.com',
				'rows' => array(
					9 => array(
						'url'     => 'https://beta.example.com/a/',
						'removal' => true,
						'type'    => 'post',
						'subtype' => 'product',
						'id'      => 9,
					),
				),
			)
		);
		Functions\expect( 'wp_remote_post' )->never();
		$this->queue->shouldReceive( 'delete' )->once()->with( array( 9 ) );
		$this->queue->shouldReceive( 'count' )->andReturn( 0 );

		$this->indexnow->submit();
	}
}
