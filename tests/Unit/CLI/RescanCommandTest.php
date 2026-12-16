<?php
declare(strict_types=1);

namespace TheAnother\Plugin\SEO\Tests\CLI;

use Brain\Monkey;
use Mockery;
use Mockery\Adapter\Phpunit\MockeryPHPUnitIntegration;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use TheAnother\Plugin\SEO\CLI\QueueWaiter;
use TheAnother\Plugin\SEO\CLI\RescanCommand;
use TheAnother\Plugin\SEO\Indexable\IndexableBackfill;

#[CoversClass( RescanCommand::class )]
class RescanCommandTest extends TestCase {
	use MockeryPHPUnitIntegration;

	private $backfill;
	private $waiter;
	private RescanCommand $command;

	protected function setUp(): void {
		parent::setUp();
		Monkey\setUp();

		$this->backfill = Mockery::mock( IndexableBackfill::class );
		$this->waiter   = Mockery::mock( QueueWaiter::class );
		$this->command  = new RescanCommand( $this->backfill, $this->waiter );

		Monkey\Functions\when( 'as_enqueue_async_action' )->justReturn( 1 );
		Monkey\Functions\when( 'as_has_scheduled_action' )->justReturn( false );

		\WP_CLI::$lines = array();
	}

	protected function tearDown(): void {
		Monkey\tearDown();
		parent::tearDown();
	}

	public function test_dispatches_full_mode_by_default(): void {
		$this->backfill->shouldReceive( 'dispatch' )->once()->with( 'full', true )->andReturn( IndexableBackfill::DISPATCH_STARTED );
		$this->waiter->shouldNotReceive( 'wait' );

		$this->command->__invoke( array(), array() );
	}

	public function test_dispatches_permalink_mode_when_asked(): void {
		$this->backfill->shouldReceive( 'dispatch' )->once()->with( 'permalink', true )->andReturn( IndexableBackfill::DISPATCH_STARTED );

		$this->command->__invoke( array(), array( 'mode' => 'permalink' ) );
	}

	public function test_rejects_an_unknown_mode(): void {
		$this->backfill->shouldNotReceive( 'dispatch' );

		$this->expectException( RuntimeException::class );

		$this->command->__invoke( array(), array( 'mode' => 'sideways' ) );
	}

	public function test_warns_and_does_not_dispatch_when_a_chain_is_queued(): void {
		Monkey\Functions\when( 'as_has_scheduled_action' )->justReturn( true );

		$this->backfill->shouldNotReceive( 'dispatch' );
		$this->waiter->shouldNotReceive( 'wait' );

		$this->command->__invoke( array(), array() );
	}

	public function test_waits_when_asked(): void {
		$this->backfill->shouldReceive( 'dispatch' )->once()->with( 'full', true )->andReturn( IndexableBackfill::DISPATCH_STARTED );
		$this->backfill->shouldReceive( 'get_progress' )->andReturn(
			array( 'phase' => 'posts', 'total' => 10, 'processed' => 5, 'percentage' => 50.0 )
		);

		$this->waiter->shouldReceive( 'wait' )
			->once()
			->with( IndexableBackfill::GROUP, Mockery::type( 'callable' ) )
			->andReturnUsing(
				static function ( string $group, callable $progress ): void {
					// The callback must return an int for the progress bar.
					self::assertSame( 50, $progress() );
				}
			);

		$this->command->__invoke( array(), array( 'wait' => true ) );
	}

	public function test_no_wait_does_not_drive_the_queue(): void {
		// --no-wait sets the key to false. isset() reads that as "wait", so
		// the flag has to go through get_flag_value().
		$this->backfill->shouldReceive( 'dispatch' )->once()->with( 'full', true )->andReturn( IndexableBackfill::DISPATCH_STARTED );
		$this->waiter->shouldNotReceive( 'wait' );

		$this->command->__invoke( array(), array( 'wait' => false ) );
	}

	public function test_warns_instead_of_succeeding_when_the_chain_stopped_short(): void {
		// wait() returns when nothing is DUE, which is not the same as the
		// chain having finished: one failed backfill action ends the chain
		// with progress short and nothing left to wait for.
		$this->backfill->shouldReceive( 'dispatch' )->once()->with( 'full', true )->andReturn( IndexableBackfill::DISPATCH_STARTED );
		$this->backfill->shouldReceive( 'get_progress' )->andReturn(
			array( 'phase' => 'posts', 'total' => 10, 'processed' => 6, 'percentage' => 60.0 )
		);
		$this->waiter->shouldReceive( 'wait' )->once();

		$this->command->__invoke( array(), array( 'wait' => true ) );

		$output = implode( "\n", \WP_CLI::$lines );

		$this->assertStringContainsString( 'warning: The queue drained at 60%', $output );
		$this->assertStringNotContainsString( 'Rescan complete', $output );
	}

	public function test_reports_success_when_the_chain_reached_a_hundred_percent(): void {
		$this->backfill->shouldReceive( 'dispatch' )->once()->with( 'full', true )->andReturn( IndexableBackfill::DISPATCH_STARTED );
		$this->backfill->shouldReceive( 'get_progress' )->andReturn(
			array( 'phase' => 'done', 'total' => 10, 'processed' => 10, 'percentage' => 100.0 )
		);
		$this->waiter->shouldReceive( 'wait' )->once();

		$this->command->__invoke( array(), array( 'wait' => true ) );

		$this->assertStringContainsString( 'success: Rescan complete.', implode( "\n", \WP_CLI::$lines ) );
	}

	public function test_resumes_an_interrupted_chain_by_default_and_says_so(): void {
		// Without --restart the command asks dispatch() to resume; when it
		// did, the output must say so rather than claim a fresh start.
		$this->backfill->shouldReceive( 'dispatch' )->once()->with( 'permalink', true )->andReturn( IndexableBackfill::DISPATCH_RESUMED );
		$this->backfill->shouldReceive( 'get_progress' )->andReturn(
			array( 'phase' => 'posts', 'total' => 1000, 'processed' => 5, 'percentage' => 0.5 )
		);

		$this->command->__invoke( array(), array( 'mode' => 'permalink' ) );

		$this->assertStringContainsString(
			'success: Rescan resumed in permalink mode at 0%. Pass --restart to start over.',
			implode( "\n", \WP_CLI::$lines )
		);
	}

	public function test_restart_flag_asks_dispatch_not_to_resume(): void {
		$this->backfill->shouldReceive( 'dispatch' )->once()->with( 'permalink', false )->andReturn( IndexableBackfill::DISPATCH_STARTED );

		$this->command->__invoke( array(), array( 'mode' => 'permalink', 'restart' => true ) );

		$this->assertStringContainsString( 'success: Rescan dispatched in permalink mode.', implode( "\n", \WP_CLI::$lines ) );
	}

	public function test_no_restart_flag_still_resumes(): void {
		// --no-restart sets the key to false; it must not read as a restart.
		$this->backfill->shouldReceive( 'dispatch' )->once()->with( 'full', true )->andReturn( IndexableBackfill::DISPATCH_STARTED );

		$this->command->__invoke( array(), array( 'restart' => false ) );
	}
}
