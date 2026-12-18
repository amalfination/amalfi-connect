<?php
use AmalfiConnect\Site_OperationsInterface;
use AmalfiConnect\Uninstaller;
use PHPUnit\Framework\TestCase;

/** Built by cyan. Records what is done on which "blog". */
final class Fake_Site_Ops implements Site_OperationsInterface {
	public int $blog = 0;
	public array $log = array();
	/** @var array<int,array{options:bool,connected:bool}> */
	public array $sites = array();
	public array $throw_on = array(); // "blog:step" => true

	private function step( string $name ): void {
		$this->log[] = $this->blog . ':' . $name;
		if ( ! empty( $this->throw_on[ $this->blog . ':' . $name ] ) ) {
			throw new \RuntimeException( 'boom' );
		}
	}
	public function has_options(): bool { return $this->sites[ $this->blog ]['options'] ?? false; }
	public function is_connected(): bool { return $this->sites[ $this->blog ]['connected'] ?? false; }
	public function disconnect(): void { $this->step( 'disconnect' ); }
	public function stop_sending(): void { $this->step( 'stop' ); }
	public function delete_options(): void { $this->step( 'delete' ); }
}

final class UninstallerTest extends TestCase {

	private Fake_Site_Ops $ops;
	private int $restores = 0;

	protected function setUp(): void {
		$this->ops      = new Fake_Site_Ops();
		$this->restores = 0;
	}

	private function make( array $ids, ?callable $switch = null ): Uninstaller {
		return new Uninstaller(
			$this->ops,
			static function () use ( $ids ) { return $ids; },
			$switch ?? function ( int $id ): void { $this->ops->blog = $id; },
			function (): void { ++$this->restores; $this->ops->blog = 1; }
		);
	}

	public function test_every_connected_site_is_disconnected_stopped_and_cleared(): void {
		$this->ops->sites = array(
			1 => array( 'options' => true, 'connected' => true ),
			2 => array( 'options' => true, 'connected' => true ),
			3 => array( 'options' => true, 'connected' => true ),
		);
		$r = $this->make( array( 1, 2, 3 ) )->clean_network();
		$this->assertSame( array( 'visited' => 3, 'cleaned' => 3, 'failed' => 0 ), $r );
		$this->assertSame(
			array( '1:disconnect', '1:stop', '1:delete', '2:disconnect', '2:stop', '2:delete', '3:disconnect', '3:stop', '3:delete' ),
			$this->ops->log
		);
		$this->assertSame( 3, $this->restores );
	}

	public function test_a_failing_site_does_not_stop_the_others_and_its_other_steps_still_run(): void {
		$this->ops->sites    = array(
			1 => array( 'options' => true, 'connected' => true ),
			2 => array( 'options' => true, 'connected' => true ),
			3 => array( 'options' => true, 'connected' => true ),
		);
		$this->ops->throw_on = array( '2:disconnect' => true, '2:stop' => true );
		$this->make( array( 1, 2, 3 ) )->clean_network();
		$this->assertContains( '2:delete', $this->ops->log, 'options are still deleted on the failing site' );
		$this->assertContains( '3:delete', $this->ops->log );
		$this->assertContains( '1:delete', $this->ops->log );
	}

	public function test_a_site_that_cannot_be_switched_to_is_counted_and_skipped(): void {
		$this->ops->sites = array(
			1 => array( 'options' => true, 'connected' => true ),
			3 => array( 'options' => true, 'connected' => true ),
		);
		$u = $this->make(
			array( 1, 2, 3 ),
			function ( int $id ): void {
				if ( 2 === $id ) {
					throw new \RuntimeException( 'gone' );
				}
				$this->ops->blog = $id;
			}
		);
		$r = $u->clean_network();
		$this->assertSame( 3, $r['visited'] );
		$this->assertSame( 1, $r['failed'] );
		$this->assertContains( '3:delete', $this->ops->log );
		$this->assertSame( 2, $this->restores, 'restore only for sites that were switched to' );
	}

	public function test_a_failing_probe_on_one_site_does_not_stop_the_others(): void {
		$ops = new class() extends stdClass implements Site_OperationsInterface {
			public int $blog = 0;
			public array $deleted = array();
			public function has_options(): bool { return true; }
			public function is_connected(): bool { if ( 2 === $this->blog ) { throw new \RuntimeException( 'x' ); } return false; }
			public function disconnect(): void {}
			public function stop_sending(): void {}
			public function delete_options(): void { $this->deleted[] = $this->blog; }
		};
		$u = new Uninstaller( $ops, static function () { return array( 1, 2, 3 ); }, function ( int $id ) use ( $ops ): void { $ops->blog = $id; }, static function (): void {} );
		$r = $u->clean_network();
		$this->assertSame( array( 1, 3 ), $ops->deleted );
		$this->assertSame( 1, $r['failed'] );
	}

	public function test_a_site_with_only_leftover_options_is_cleared_without_touching_amalfi_or_civicrm(): void {
		$this->ops->sites = array( 2 => array( 'options' => true, 'connected' => false ) );
		$this->make( array( 2 ) )->clean_network();
		$this->assertSame( array( '2:delete' ), $this->ops->log );
	}

	public function test_a_site_with_nothing_is_skipped(): void {
		$r = $this->make( array( 5 ) )->clean_network();
		$this->assertSame( array(), $this->ops->log );
		$this->assertSame( 0, $r['cleaned'] );
	}

	public function test_a_site_list_that_throws_is_survived(): void {
		$u = new Uninstaller( $this->ops, static function () { throw new \RuntimeException( 'db' ); } );
		$this->assertSame( 0, $u->clean_network()['visited'] );
	}

	public function test_single_site_runs_every_step_even_if_the_first_fails(): void {
		$this->ops->blog     = 1;
		$this->ops->throw_on = array( '1:disconnect' => true );
		( new Uninstaller( $this->ops ) )->clean_current_site();
		$this->assertSame( array( '1:disconnect', '1:stop', '1:delete' ), $this->ops->log );
	}
}
