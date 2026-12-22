<?php
declare(strict_types=1);

namespace TheAnother\Plugin\SEO\Tests\IndexNow;

use Brain\Monkey;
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
use TheAnother\Plugin\SEO\Settings\Settings;

#[CoversClass( IndexNow::class )]
class IndexNowTest extends TestCase {
	use MockeryPHPUnitIntegration;

	private const KEY = '0123456789abcdef0123456789abcdef';

	private Settings $settings;
	private DomainRegistry $domains;
	private IndexableRepository $repository;
	private IndexNowQueue $queue;
	private IndexNow $indexnow;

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
		Functions\when( 'as_has_scheduled_action' )->justReturn( false );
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

		$this->settings->shouldReceive( 'get_indexnow_key' )->andReturn( self::KEY )->byDefault();
		$this->domains->shouldReceive( 'get_hosts' )->andReturn( array( 'example.com', 'beta.example.com', 'shop.local', '10.0.0.1' ) );

		$this->indexnow = new IndexNow( $this->settings, $this->domains, $this->repository, $this->queue );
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

	public function test_published_and_removed_urls_are_queued_once_each(): void {
		$rows = array(
			1 => array( 'permalink' => 'https://example.com/new/', 'is_indexable' => '1', 'robots_noindex' => '0' ),
			2 => array( 'permalink' => 'https://example.com/trashed/', 'is_indexable' => '1' ),
			3 => array( 'permalink' => 'https://example.com/deleted/', 'is_indexable' => '1' ),
			4 => array( 'permalink' => 'https://example.com/hidden/', 'is_indexable' => '1', 'robots_noindex' => '1' ),
		);
		$this->repository->shouldReceive( 'find' )->andReturnUsing( fn( $type, $subtype, int $id ) => $rows[ $id ] );

		$this->indexnow->handle_synced( 'post', 'product', 1, true );
		$this->indexnow->handle_synced( 'post', 'product', 1, true );
		$this->indexnow->handle_synced( 'post', 'product', 4, true );
		$this->indexnow->handle_writing( 'post', 'product', 2, array( 'permalink' => '', 'is_indexable' => false ) );
		$this->indexnow->handle_deleting( 'post', 'product', 3 );

		$this->queue->shouldReceive( 'add' )->once()->with(
			array(
				'https://example.com/new/'     => 'example.com',
				'https://example.com/trashed/' => 'example.com',
				'https://example.com/deleted/' => 'example.com',
			)
		)->andReturn( 0 );

		$this->indexnow->flush();

		$this->assertCount( 1, $this->delays );
	}

	public function test_an_unchanged_row_and_an_unchanged_address_queue_nothing(): void {
		$this->repository->shouldReceive( 'find' )->andReturn( array( 'permalink' => 'https://example.com/a/', 'is_indexable' => '1' ) );
		$this->queue->shouldNotReceive( 'add' );

		$this->indexnow->handle_synced( 'post', 'product', 1, false );
		$this->indexnow->handle_writing( 'post', 'product', 1, array( 'permalink' => 'https://example.com/a/', 'is_indexable' => true ) );
		$this->indexnow->flush();
	}

	/**
	 * One queued batch and the answer the service gives to it.
	 */
	private function answer( int $code ): void {
		$this->queue->shouldReceive( 'next_batch' )->andReturn(
			array(
				'host' => 'example.com',
				'urls' => array( 7 => 'https://example.com/a/' ),
			)
		);
		Functions\when( 'wp_remote_retrieve_response_code' )->justReturn( $code );
		Functions\when( 'wp_remote_retrieve_header' )->justReturn( '' );
	}

	public function test_an_accepted_batch_leaves_the_queue(): void {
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
		$this->queue->shouldReceive( 'delete' )->once()->with( array( 7 ) );
		$this->queue->shouldReceive( 'count' )->andReturn( 0 );

		$this->indexnow->submit();

		$this->assertSame( '200', $this->options[ IndexNow::LOG_OPTION ][0]['result'] );
		$this->assertSame( array(), $this->delays );
	}

	public function test_a_refused_batch_stays_and_is_retried_later(): void {
		$this->answer( 429 );
		Functions\expect( 'wp_remote_post' )->once()->andReturn( array() );
		$this->queue->shouldNotReceive( 'delete' );

		$this->indexnow->submit();
		// A second run inside the wait sends nothing.
		$this->indexnow->submit();

		$this->assertSame( 1, $this->options[ IndexNow::BACKOFF_OPTION ]['attempts'] );
		$this->assertCount( 2, $this->delays );
	}

	public function test_a_queued_test_host_is_discarded_without_a_request(): void {
		$this->queue->shouldReceive( 'next_batch' )->andReturn(
			array(
				'host' => 'beta.example.com',
				'urls' => array( 9 => 'https://beta.example.com/a/' ),
			)
		);
		Functions\expect( 'wp_remote_post' )->never();
		$this->queue->shouldReceive( 'delete' )->once()->with( array( 9 ) );
		$this->queue->shouldReceive( 'count' )->andReturn( 0 );

		$this->indexnow->submit();
	}
}
