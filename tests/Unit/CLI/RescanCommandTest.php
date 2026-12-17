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

		$this->backfill->shouldReceive( 'get_progress' )->andReturn(
			array( 'phase' => 'idle', 'total' => 0, 'processed' => 0, 'percentage' => 100.0, 'scopes' => array() )
		)->byDefault();

		\WP_CLI::$lines = array();
	}

	/**
	 * Per-scope dispatch() result for both scopes.
	 *
	 * @param string $result DISPATCH_* constant.
	 * @return array<string, string>
	 */
	private static function both( string $result ): array {
		return array(
			IndexableBackfill::SCOPE_POSTS => $result,
			IndexableBackfill::SCOPE_TERMS => $result,
		);
	}

	protected function tearDown(): void {
		Monkey\tearDown();
		parent::tearDown();
	}

	public function test_dispatches_full_mode_by_default(): void {
		$this->backfill->shouldReceive( 'dispatch' )->once()->with( 'full', true, IndexableBackfill::SCOPES )->andReturn( self::both( IndexableBackfill::DISPATCH_STARTED ) );
		$this->waiter->shouldNotReceive( 'wait' );

		$this->command->__invoke( array(), array() );
	}

	public function test_dispatches_permalink_mode_when_asked(): void {
		$this->backfill->shouldReceive( 'dispatch' )->once()->with( 'permalink', true, IndexableBackfill::SCOPES )->andReturn( self::both( IndexableBackfill::DISPATCH_STARTED ) );

		$this->command->__invoke( array(), array( 'mode' => 'permalink' ) );
	}

	public function test_rejects_an_unknown_mode(): void {
		$this->backfill->shouldNotReceive( 'dispatch' );

		$this->expectException( RuntimeException::class );

		$this->command->__invoke( array(), array( 'mode' => 'sideways' ) );
	}

	public function test_warns_for_a_queued_chain_and_does_not_wait(): void {
		// dispatch() leaves a queued chain alone; the command must say so per
		// scope rather than claim a start, and with nothing started it must
		// not drive the queue.
		$this->backfill->shouldReceive( 'dispatch' )->once()->andReturn( self::both( IndexableBackfill::DISPATCH_QUEUED ) );
		$this->waiter->shouldNotReceive( 'wait' );

		$this->command->__invoke( array(), array( 'wait' => true ) );

		$output = implode( "\n", \WP_CLI::$lines );

		$this->assertStringContainsString( 'warning: The posts chain is already queued; not dispatched.', $output );
		$this->assertStringContainsString( 'warning: The terms chain is already queued; not dispatched.', $output );
		$this->assertStringNotContainsString( 'success:', $output );
	}

	public function test_type_terms_dispatches_only_the_terms_chain(): void {
		$this->backfill->shouldReceive( 'dispatch' )
			->once()
			->with( 'full', true, array( IndexableBackfill::SCOPE_TERMS ) )
			->andReturn( array( IndexableBackfill::SCOPE_TERMS => IndexableBackfill::DISPATCH_STARTED ) );

		$this->command->__invoke( array(), array( 'type' => 'terms' ) );

		$this->assertSame( array( 'success: Rescan of terms dispatched in full mode.' ), \WP_CLI::$lines );
	}

	public function test_type_posts_dispatches_only_the_posts_chain(): void {
		$this->backfill->shouldReceive( 'dispatch' )
			->once()
			->with( 'full', true, array( IndexableBackfill::SCOPE_POSTS ) )
			->andReturn( array( IndexableBackfill::SCOPE_POSTS => IndexableBackfill::DISPATCH_STARTED ) );

		$this->command->__invoke( array(), array( 'type' => 'posts' ) );

		$this->assertSame( array( 'success: Rescan of posts dispatched in full mode.' ), \WP_CLI::$lines );
	}

	public function test_rejects_an_unknown_type(): void {
		$this->backfill->shouldNotReceive( 'dispatch' );

		$this->expectException( RuntimeException::class );

		$this->command->__invoke( array(), array( 'type' => 'media' ) );
	}

	/**
	 * get_progress() with the given scopes in flight.
	 *
	 * @param array<string, array{0: int, 1: int}> $scopes Scope => [processed, total].
	 * @return array<string, mixed>
	 */
	private static function progress( array $scopes ): array {
		$out = array();

		foreach ( $scopes as $scope => list( $processed, $total ) ) {
			$out[ $scope ] = array(
				'mode'       => 'full',
				'total'      => $total,
				'processed'  => $processed,
				'percentage' => round( $processed / $total * 100, 2 ),
			);
		}

		return array( 'phase' => implode( '+', array_keys( $out ) ), 'total' => 0, 'processed' => 0, 'percentage' => 0.0, 'scopes' => $out );
	}

	public function test_waits_when_asked_on_both_chains(): void {
		$this->backfill->shouldReceive( 'dispatch' )->once()->with( 'full', true, IndexableBackfill::SCOPES )->andReturn( self::both( IndexableBackfill::DISPATCH_STARTED ) );
		$this->backfill->shouldReceive( 'get_progress' )->andReturn( self::progress( array( 'posts' => array( 40, 100 ), 'terms' => array( 20, 20 ) ) ) );

		$this->waiter->shouldReceive( 'wait' )
			->once()
			->with( IndexableBackfill::GROUP, Mockery::type( 'callable' ), array( IndexableBackfill::POSTS_HOOK, IndexableBackfill::TERMS_HOOK ) )
			->andReturnUsing(
				static function ( string $group, callable $progress ): void {
					// 60 of 120 rows; the callback must return an int for the bar.
					self::assertSame( 50, $progress() );
				}
			);

		$this->command->__invoke( array(), array( 'wait' => true ) );
	}

	public function test_type_terms_waits_on_the_terms_chain_only(): void {
		// A posts chain is also running. --type=terms must neither drive it
		// nor let its progress decide the terms outcome.
		$this->backfill->shouldReceive( 'dispatch' )->once()->andReturn( array( IndexableBackfill::SCOPE_TERMS => IndexableBackfill::DISPATCH_STARTED ) );
		$this->backfill->shouldReceive( 'get_progress' )->andReturn( self::progress( array( 'posts' => array( 10, 1000 ) ) ) );

		$this->waiter->shouldReceive( 'wait' )
			->once()
			->with( IndexableBackfill::GROUP, Mockery::type( 'callable' ), array( IndexableBackfill::TERMS_HOOK ) );

		$this->command->__invoke( array(), array( 'type' => 'terms', 'wait' => true ) );

		$this->assertContains( 'success: Rescan complete.', \WP_CLI::$lines );
	}

	public function test_a_chain_still_in_flight_never_reads_as_complete(): void {
		$this->backfill->shouldReceive( 'dispatch' )->once()->andReturn( array( IndexableBackfill::SCOPE_POSTS => IndexableBackfill::DISPATCH_STARTED ) );
		$this->backfill->shouldReceive( 'get_progress' )->andReturn( self::progress( array( 'posts' => array( 100, 100 ) ) ) );
		$this->waiter->shouldReceive( 'wait' )->once();

		$this->command->__invoke( array(), array( 'type' => 'posts', 'wait' => true ) );

		$this->assertStringContainsString( 'warning: The queue drained at 99%', implode( "\n", \WP_CLI::$lines ) );
	}

	public function test_no_wait_does_not_drive_the_queue(): void {
		// --no-wait sets the key to false. isset() reads that as "wait", so
		// the flag has to go through get_flag_value().
		$this->backfill->shouldReceive( 'dispatch' )->once()->with( 'full', true, IndexableBackfill::SCOPES )->andReturn( self::both( IndexableBackfill::DISPATCH_STARTED ) );
		$this->waiter->shouldNotReceive( 'wait' );

		$this->command->__invoke( array(), array( 'wait' => false ) );
	}

	public function test_warns_instead_of_succeeding_when_the_chain_stopped_short(): void {
		// wait() returns when nothing is DUE, which is not the same as the
		// chain having finished: one failed backfill action ends the chain
		// with progress short and nothing left to wait for.
		$this->backfill->shouldReceive( 'dispatch' )->once()->andReturn( self::both( IndexableBackfill::DISPATCH_STARTED ) );
		$this->backfill->shouldReceive( 'get_progress' )->andReturn( self::progress( array( 'posts' => array( 6, 10 ) ) ) );
		$this->waiter->shouldReceive( 'wait' )->once();

		$this->command->__invoke( array(), array( 'wait' => true ) );

		$output = implode( "\n", \WP_CLI::$lines );

		$this->assertStringContainsString( 'warning: The queue drained at 60%', $output );
		$this->assertStringNotContainsString( 'Rescan complete', $output );
	}

	public function test_reports_success_when_the_chain_reached_a_hundred_percent(): void {
		$this->backfill->shouldReceive( 'dispatch' )->once()->with( 'full', true, IndexableBackfill::SCOPES )->andReturn( self::both( IndexableBackfill::DISPATCH_STARTED ) );
		$this->backfill->shouldReceive( 'get_progress' )->andReturn(
			array( 'phase' => 'done', 'total' => 10, 'processed' => 10, 'percentage' => 100.0 )
		);
		$this->waiter->shouldReceive( 'wait' )->once();

		$this->command->__invoke( array(), array( 'wait' => true ) );

		$this->assertStringContainsString( 'success: Rescan complete.', implode( "\n", \WP_CLI::$lines ) );
	}

	public function test_resumes_an_interrupted_chain_by_default_and_says_so(): void {
		// Without --restart the command asks dispatch() to resume; when it
		// did, the output must say so per scope rather than claim a fresh start.
		$this->backfill->shouldReceive( 'dispatch' )->once()->with( 'permalink', true, IndexableBackfill::SCOPES )->andReturn(
			array(
				IndexableBackfill::SCOPE_POSTS => IndexableBackfill::DISPATCH_RESUMED,
				IndexableBackfill::SCOPE_TERMS => IndexableBackfill::DISPATCH_STARTED,
			)
		);
		$this->backfill->shouldReceive( 'get_progress' )->andReturn(
			array(
				'phase'      => 'posts+terms',
				'total'      => 1100,
				'processed'  => 140,
				'percentage' => 12.73,
				'scopes'     => array(
					'posts' => array( 'mode' => 'permalink', 'total' => 1000, 'processed' => 140, 'percentage' => 14.0 ),
					'terms' => array( 'mode' => 'permalink', 'total' => 100, 'processed' => 0, 'percentage' => 0.0 ),
				),
			)
		);

		$this->command->__invoke( array(), array( 'mode' => 'permalink' ) );

		$this->assertSame(
			array(
				'success: Rescan of posts resumed in permalink mode at 14%. Pass --restart to start over.',
				'success: Rescan of terms dispatched in permalink mode.',
			),
			\WP_CLI::$lines
		);
	}

	public function test_restart_flag_asks_dispatch_not_to_resume(): void {
		$this->backfill->shouldReceive( 'dispatch' )->once()->with( 'permalink', false, IndexableBackfill::SCOPES )->andReturn( self::both( IndexableBackfill::DISPATCH_STARTED ) );

		$this->command->__invoke( array(), array( 'mode' => 'permalink', 'restart' => true ) );

		$this->assertStringContainsString( 'success: Rescan of posts dispatched in permalink mode.', implode( "\n", \WP_CLI::$lines ) );
	}

	public function test_no_restart_flag_still_resumes(): void {
		// --no-restart sets the key to false; it must not read as a restart.
		$this->backfill->shouldReceive( 'dispatch' )->once()->with( 'full', true, IndexableBackfill::SCOPES )->andReturn( self::both( IndexableBackfill::DISPATCH_STARTED ) );

		$this->command->__invoke( array(), array( 'restart' => false ) );
	}
}
