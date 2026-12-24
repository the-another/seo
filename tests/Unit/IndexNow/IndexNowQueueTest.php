<?php
declare(strict_types=1);

namespace TheAnother\Plugin\SEO\Tests\IndexNow;

use Brain\Monkey;
use Brain\Monkey\Functions;
use Mockery;
use Mockery\Adapter\Phpunit\MockeryPHPUnitIntegration;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use TheAnother\Plugin\SEO\Database\IndexNowQueueTable;
use TheAnother\Plugin\SEO\IndexNow\IndexNowQueue;

#[CoversClass( IndexNowQueue::class )]
#[CoversClass( IndexNowQueueTable::class )]
class IndexNowQueueTest extends TestCase {
	use MockeryPHPUnitIntegration;

	private $wpdb;

	protected function setUp(): void {
		parent::setUp();
		Monkey\setUp();

		global $wpdb;
		$wpdb         = Mockery::mock( 'wpdb' );
		$wpdb->prefix = 'wp_';
		$this->wpdb   = $wpdb;
		$this->wpdb->shouldReceive( 'prepare' )->andReturnUsing( static fn( string $sql ): string => $sql );
		$this->wpdb->shouldReceive( 'get_charset_collate' )->andReturn( '' );
		$this->wpdb->shouldReceive( 'esc_like' )->andReturnUsing( static fn( string $text ): string => $text );
	}

	protected function tearDown(): void {
		Monkey\tearDown();
		parent::tearDown();
	}

	public function test_a_refused_insert_is_counted(): void {
		$this->wpdb->shouldReceive( 'get_var' )->andReturn( '0' );
		$this->wpdb->shouldReceive( 'query' )->once()->andReturn( false );

		$result = ( new IndexNowQueue() )->add(
			array(
				'https://example.com/a/' => array(
					'host'    => 'example.com',
					'removal' => false,
					'type'    => 'post',
					'subtype' => 'product',
					'id'      => 1,
				),
			)
		);

		$this->assertSame(
			array(
				'dropped' => 0,
				'failed'  => 1,
			),
			$result
		);
	}

	public function test_the_table_version_is_not_recorded_when_the_table_was_not_created(): void {
		Functions\when( 'get_option' )->justReturn( '0' );
		Functions\when( 'dbDelta' )->justReturn( array() );
		Functions\expect( 'update_option' )->never();
		$this->wpdb->shouldReceive( 'get_var' )->once()->andReturn( null );

		IndexNowQueueTable::maybe_upgrade();
	}

	public function test_the_table_version_is_recorded_once_the_table_exists(): void {
		Functions\when( 'get_option' )->justReturn( '0' );
		Functions\when( 'dbDelta' )->justReturn( array() );
		Functions\expect( 'update_option' )->once();
		$this->wpdb->shouldReceive( 'get_var' )->once()->andReturn( 'wp_taseo_indexnow_queue' );

		IndexNowQueueTable::maybe_upgrade();
	}
}
