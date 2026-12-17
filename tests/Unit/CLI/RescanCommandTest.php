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

		$this->backfill->shouldReceive( 'get_progress' )->andReturn( self::progress( array() ) )->byDefault();

		\WP_CLI::$lines = array();
	}

	protected function tearDown(): void {
		Monkey\tearDown();
		parent::tearDown();
	}

	/**
	 * get_progress() with the given chains in flight.
	 *
	 * @param array<string, array{0: int, 1: int|null}> $chains Key => [processed, total].
	 * @return array<string, mixed>
	 */
	private static function progress( array $chains ): array {
		$out = array();

		foreach ( $chains as $key => list( $processed, $total ) ) {
			$out[ $key ] = array(
				'label'      => $key,
				'scope'      => explode( ':', $key )[0],
				'mode'       => 'full',
				'state'      => 'running',
				'total'      => $total,
				'processed'  => $processed,
				'percentage' => $total ? round( $processed / $total * 100, 2 ) : 0.0,
			);
		}

		return array( 'phase' => array() === $out ? 'idle' : 'posts', 'total' => 0, 'processed' => 0, 'percentage' => 0.0, 'chains' => $out );
	}

	public function test_dispatches_every_chain_in_full_mode_by_default(): void {
		$this->backfill->shouldReceive( 'dispatch' )->once()->with( 'full', true, array(), array() )->andReturn(
			array(
				'posts:post'     => IndexableBackfill::DISPATCH_STARTED,
				'terms:category' => IndexableBackfill::DISPATCH_WAITING,
			)
		);
		$this->waiter->shouldNotReceive( 'wait' );

		$this->command->__invoke( array(), array() );

		$this->assertSame(
			array(
				'success: posts:post dispatched in full mode.',
				'success: terms:category queued in full mode; it starts when a running chain finishes.',
			),
			\WP_CLI::$lines
		);
	}

	public function test_dispatches_permalink_mode_when_asked(): void {
		$this->backfill->shouldReceive( 'dispatch' )->once()->with( 'permalink', true, array(), array() )->andReturn( array( 'posts:post' => IndexableBackfill::DISPATCH_STARTED ) );

		$this->command->__invoke( array(), array( 'mode' => 'permalink' ) );
	}

	public function test_rejects_an_unknown_mode(): void {
		$this->backfill->shouldNotReceive( 'dispatch' );

		$this->expectException( RuntimeException::class );

		$this->command->__invoke( array(), array( 'mode' => 'sideways' ) );
	}

	public function test_rejects_an_unknown_type(): void {
		$this->backfill->shouldNotReceive( 'dispatch' );

		$this->expectException( RuntimeException::class );

		$this->command->__invoke( array(), array( 'type' => 'media' ) );
	}

	public function test_type_selects_a_scope(): void {
		$this->backfill->shouldReceive( 'dispatch' )->once()->with( 'full', true, array( IndexableBackfill::SCOPE_TERMS ), array() )->andReturn( array( 'terms:category' => IndexableBackfill::DISPATCH_STARTED ) );

		$this->command->__invoke( array(), array( 'type' => 'terms' ) );
	}

	public function test_include_and_exclude_are_passed_as_selector_lists(): void {
		$this->backfill->shouldReceive( 'dispatch' )->once()->with( 'full', true, array( 'product', 'aucteeno-location' ), array( 'aucteeno_item' ) )->andReturn( array( 'terms:aucteeno-location' => IndexableBackfill::DISPATCH_STARTED ) );

		$this->command->__invoke( array(), array( 'include' => 'product, aucteeno-location', 'exclude' => 'aucteeno_item' ) );
	}

	public function test_type_with_include_keeps_only_chains_matching_both(): void {
		// --type=posts --include=product,category: the included chains, minus
		// those of the other scope.
		$this->backfill->shouldReceive( 'dispatch' )->once()->with( 'full', true, array( 'product', 'category' ), array( IndexableBackfill::SCOPE_TERMS ) )->andReturn( array( 'posts:product' => IndexableBackfill::DISPATCH_STARTED ) );

		$this->command->__invoke( array(), array( 'type' => 'posts', 'include' => 'product,category' ) );
	}

	public function test_warns_when_nothing_matches(): void {
		$this->backfill->shouldReceive( 'dispatch' )->once()->andReturn( array() );
		$this->waiter->shouldNotReceive( 'wait' );

		$this->command->__invoke( array(), array( 'include' => 'nope', 'wait' => true ) );

		$this->assertSame( array( 'warning: No enabled post type or taxonomy matches; nothing dispatched.' ), \WP_CLI::$lines );
	}

	public function test_warns_for_a_running_chain_and_does_not_wait_when_nothing_started(): void {
		$this->backfill->shouldReceive( 'dispatch' )->once()->andReturn( array( 'posts:post' => IndexableBackfill::DISPATCH_QUEUED ) );
		$this->waiter->shouldNotReceive( 'wait' );

		$this->command->__invoke( array(), array( 'wait' => true ) );

		$this->assertSame( array( 'warning: posts:post is already running; not dispatched.' ), \WP_CLI::$lines );
	}

	public function test_resumes_an_interrupted_chain_by_default_and_says_so(): void {
		$this->backfill->shouldReceive( 'dispatch' )->once()->with( 'permalink', true, array(), array() )->andReturn( array( 'posts:post' => IndexableBackfill::DISPATCH_RESUMED ) );
		$this->backfill->shouldReceive( 'get_progress' )->andReturn( self::progress( array( 'posts:post' => array( 140, 1000 ) ) ) );

		$this->command->__invoke( array(), array( 'mode' => 'permalink' ) );

		$this->assertSame( array( 'success: posts:post resumed in permalink mode at 14%. Pass --restart to start over.' ), \WP_CLI::$lines );
	}

	public function test_restart_flag_asks_dispatch_not_to_resume(): void {
		$this->backfill->shouldReceive( 'dispatch' )->once()->with( 'permalink', false, array(), array() )->andReturn( array( 'posts:post' => IndexableBackfill::DISPATCH_STARTED ) );

		$this->command->__invoke( array(), array( 'mode' => 'permalink', 'restart' => true ) );
	}

	public function test_no_restart_flag_still_resumes(): void {
		// --no-restart sets the key to false; it must not read as a restart.
		$this->backfill->shouldReceive( 'dispatch' )->once()->with( 'full', true, array(), array() )->andReturn( array( 'posts:post' => IndexableBackfill::DISPATCH_STARTED ) );

		$this->command->__invoke( array(), array( 'restart' => false ) );
	}

	public function test_no_wait_does_not_drive_the_queue(): void {
		// --no-wait sets the key to false. isset() reads that as "wait", so
		// the flag has to go through get_flag_value().
		$this->backfill->shouldReceive( 'dispatch' )->once()->andReturn( array( 'posts:post' => IndexableBackfill::DISPATCH_STARTED ) );
		$this->waiter->shouldNotReceive( 'wait' );

		$this->command->__invoke( array(), array( 'wait' => false ) );
	}

	public function test_waits_on_both_backfill_hooks_but_reports_only_the_started_chains(): void {
		// A terms chain was started; it may wait for a slot held by post
		// chains, so both hooks are driven. The posts chain the command did
		// not start must count for nothing in the figure.
		$this->backfill->shouldReceive( 'dispatch' )->once()->andReturn( array( 'terms:category' => IndexableBackfill::DISPATCH_STARTED ) );
		$this->backfill->shouldReceive( 'get_progress' )->andReturn(
			self::progress(
				array(
					'terms:category' => array( 10, 40 ),
					'posts:product'  => array( 900, 1000 ),
				)
			)
		);

		$this->waiter->shouldReceive( 'wait' )
			->once()
			->with( IndexableBackfill::GROUP, Mockery::type( 'callable' ), array( IndexableBackfill::POSTS_HOOK, IndexableBackfill::TERMS_HOOK ) )
			->andReturnUsing(
				static function ( string $group, callable $progress ): void {
					self::assertSame( 25, $progress() );
				}
			);

		$this->command->__invoke( array(), array( 'type' => 'terms', 'wait' => true ) );
	}

	public function test_warns_instead_of_succeeding_when_a_chain_stopped_short(): void {
		// wait() returns when nothing is DUE, which is not the same as the
		// chain having finished: one failed action ends a chain short.
		$this->backfill->shouldReceive( 'dispatch' )->once()->andReturn( array( 'posts:post' => IndexableBackfill::DISPATCH_STARTED ) );
		$this->backfill->shouldReceive( 'get_progress' )->andReturn( self::progress( array( 'posts:post' => array( 6, 10 ) ) ) );
		$this->waiter->shouldReceive( 'wait' )->once();

		$this->command->__invoke( array(), array( 'wait' => true ) );

		$output = implode( "\n", \WP_CLI::$lines );

		$this->assertStringContainsString( 'warning: The queue drained at 60%', $output );
		$this->assertStringNotContainsString( 'Rescan complete', $output );
	}

	public function test_a_started_chain_still_waiting_is_not_complete(): void {
		$this->backfill->shouldReceive( 'dispatch' )->once()->andReturn( array( 'terms:category' => IndexableBackfill::DISPATCH_WAITING ) );
		$waiting = self::progress( array( 'terms:category' => array( 0, null ) ) );
		$waiting['chains']['terms:category']['state'] = 'waiting';
		$this->backfill->shouldReceive( 'get_progress' )->andReturn( $waiting );
		$this->waiter->shouldReceive( 'wait' )->once();

		$this->command->__invoke( array(), array( 'wait' => true ) );

		$this->assertStringContainsString( 'warning: The queue drained at 0%', implode( "\n", \WP_CLI::$lines ) );
	}

	public function test_a_chain_still_in_flight_never_reads_as_complete(): void {
		$this->backfill->shouldReceive( 'dispatch' )->once()->andReturn( array( 'posts:post' => IndexableBackfill::DISPATCH_STARTED ) );
		$this->backfill->shouldReceive( 'get_progress' )->andReturn( self::progress( array( 'posts:post' => array( 100, 100 ) ) ) );
		$this->waiter->shouldReceive( 'wait' )->once();

		$this->command->__invoke( array(), array( 'wait' => true ) );

		$this->assertStringContainsString( 'warning: The queue drained at 99%', implode( "\n", \WP_CLI::$lines ) );
	}

	public function test_reports_success_when_every_started_chain_finished(): void {
		$this->backfill->shouldReceive( 'dispatch' )->once()->andReturn( array( 'posts:post' => IndexableBackfill::DISPATCH_STARTED ) );
		$this->waiter->shouldReceive( 'wait' )->once();

		$this->command->__invoke( array(), array( 'wait' => true ) );

		$this->assertStringContainsString( 'success: Rescan complete.', implode( "\n", \WP_CLI::$lines ) );
	}
}
