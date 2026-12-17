<?php
require_once __DIR__ . '/Fakes.php';

use AmalfiConnect\Civi_Sync;
use PHPUnit\Framework\TestCase;

final class CiviSyncTest extends TestCase {

	private Fake_Civi_Api $api;

	protected function setUp(): void {
		$this->api = new Fake_Civi_Api();
	}

	private function row( string $status ): array {
		return array( array( 'key' => 'org.amalfination.webhook', 'status' => $status ) );
	}

	public function test_status_reads_v4_get_and_does_not_need_refresh(): void {
		$this->api->get_answers = array( $this->row( 'installed' ) );
		$this->api->throw       = array( 'v3 Extension.refresh' => true );
		$this->assertSame( 'installed', ( new Civi_Sync( $this->api ) )->extension_status() );
		$this->assertSame( array( 'v4 Extension.get' ), $this->api->calls );
	}

	public function test_status_when_refresh_throws_still_answers_missing_not_unknown(): void {
		$this->api->get_answers = array( array() );
		$this->api->throw       = array( 'v3 Extension.refresh' => true );
		$this->assertSame( 'missing', ( new Civi_Sync( $this->api ) )->extension_status() );
	}

	public function test_status_finds_an_extension_that_appears_after_refresh(): void {
		$this->api->get_answers = array( array(), $this->row( 'uninstalled' ) );
		$this->assertSame( 'uninstalled', ( new Civi_Sync( $this->api ) )->extension_status() );
		$this->assertSame( array( 'v4 Extension.get', 'v3 Extension.refresh', 'v4 Extension.get' ), $this->api->calls );
	}

	public function test_status_is_unknown_only_when_the_read_itself_fails(): void {
		$this->api->v4_get_throws = true;
		$this->assertSame( 'unknown', ( new Civi_Sync( $this->api ) )->extension_status() );
	}

	public function test_install_uses_apiv3_never_v4_for_refresh_or_install(): void {
		$this->api->get_answers = array( $this->row( 'uninstalled' ), $this->row( 'installed' ) );
		$r                      = ( new Civi_Sync( $this->api ) )->install_extension();
		$this->assertTrue( $r['ok'] );
		$this->assertContains( 'v3 Extension.install', $this->api->calls );
		$this->assertNotContains( 'v4 Extension.install', $this->api->calls );
		$this->assertNotContains( 'v4 Extension.refresh', $this->api->calls );
		$this->assertSame( 'org.amalfination.webhook', $this->api->v3params['Extension.install']['keys'] );
	}

	public function test_install_still_tries_when_refresh_throws(): void {
		$this->api->get_answers = array( $this->row( 'uninstalled' ), $this->row( 'installed' ) );
		$this->api->throw       = array( 'v3 Extension.refresh' => true );
		$this->assertTrue( ( new Civi_Sync( $this->api ) )->install_extension()['ok'] );
		$this->assertContains( 'v3 Extension.install', $this->api->calls );
	}

	public function test_install_failure_gives_manual_steps_and_not_ok(): void {
		$this->api->get_answers = array( $this->row( 'uninstalled' ) );
		$this->api->throw       = array( 'v3 Extension.install' => true );
		$r                      = ( new Civi_Sync( $this->api ) )->install_extension();
		$this->assertFalse( $r['ok'] );
		$this->assertStringContainsString( 'Refresh', $r['message'] );
	}

	public function test_already_installed_does_nothing(): void {
		$this->api->get_answers = array( $this->row( 'installed' ) );
		$this->assertTrue( ( new Civi_Sync( $this->api ) )->install_extension()['ok'] );
		$this->assertNotContains( 'v3 Extension.install', $this->api->calls );
	}

	public function test_missing_without_bundled_copy_stops_before_install(): void {
		$this->api->get_answers = array( array() );
		$r                      = ( new Civi_Sync( $this->api ) )->install_extension();
		$this->assertFalse( $r['ok'] );
		$this->assertNotContains( 'v3 Extension.install', $this->api->calls );
	}

	public function test_no_civicrm_means_no_calls(): void {
		$this->api->ready = false;
		$this->assertFalse( ( new Civi_Sync( $this->api ) )->install_extension()['ok'] );
		$this->assertSame( array(), $this->api->calls );
	}
}
