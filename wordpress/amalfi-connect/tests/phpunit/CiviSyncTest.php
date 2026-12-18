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

	/* ---- upgrade ---- */

	private string $tmp = '';

	private function tree(): array {
		$this->tmp = sys_get_temp_dir() . '/amalfi-civisync-' . bin2hex( random_bytes( 4 ) );
		$bundled   = $this->tmp . '/bundled';
		$ext       = $this->tmp . '/ext';
		mkdir( $bundled . '/sub', 0755, true );
		mkdir( $ext . '/org.amalfination.webhook', 0755, true );
		file_put_contents( $ext . '/org.amalfination.webhook/old.php', 'old' );
		file_put_contents( $ext . '/org.amalfination.webhook/info.xml', '<extension><version>1.0.0-alpha1</version></extension>' );
		file_put_contents( $bundled . '/sub/new.php', 'new' );
		return array( $bundled, $ext );
	}

	private function bundle( string $dir, string $version ): void {
		file_put_contents( $dir . '/info.xml', '<extension key="org.amalfination.webhook"><version>' . $version . '</version></extension>' );
	}

	protected function tearDown(): void {
		if ( '' !== $this->tmp && is_dir( $this->tmp ) ) {
			exec( 'rm -rf ' . escapeshellarg( $this->tmp ) );
		}
	}

	private function installed( string $version ): array {
		return array( array( 'key' => 'org.amalfination.webhook', 'status' => 'installed', 'version' => $version ) );
	}

	public function test_newer_bundled_copy_replaces_files_and_runs_the_upgrade(): void {
		list( $bundled, $ext ) = $this->tree();
		$this->bundle( $bundled, '1.0.0' );
		$this->api->get_answers = array( $this->installed( '1.0.0-alpha1' ) );
		$r                      = ( new Civi_Sync( $this->api, $bundled, $ext ) )->install_extension();
		$this->assertTrue( $r['ok'] );
		$this->assertSame( 'Extension upgraded from 1.0.0-alpha1 to 1.0.0.', $r['message'] );
		$this->assertFileExists( $ext . '/org.amalfination.webhook/sub/new.php' );
		$this->assertFileDoesNotExist( $ext . '/org.amalfination.webhook/old.php' );
		$this->assertSame( array( 'v3 Extension.refresh', 'v3 Extension.upgrade' ), array_slice( $this->api->calls, -2 ) );
		$this->assertNotContains( 'v3 Extension.install', $this->api->calls );
		$this->assertSame( array( 'org.amalfination.webhook' ), array_values( array_diff( scandir( $ext ), array( '.', '..' ) ) ), 'no temp folders left behind' );
	}

	public function test_failed_upgrade_message_tells_the_truth_about_the_live_copy(): void {
		list( $bundled, $ext ) = $this->tree();
		$live = $ext . '/org.amalfination.webhook';
		$this->assertStringContainsString( 'left as it was', Civi_Sync::failed_upgrade_message( 'x', $live ) );
		rename( $live, $live . '.amalfi-old' ); // the restore failed: only the saved copy is left
		$m = Civi_Sync::failed_upgrade_message( 'x', $live );
		$this->assertStringContainsString( 'NOT in place', $m );
		$this->assertStringContainsString( 'org.amalfination.webhook.amalfi-old', $m );
		$this->assertStringNotContainsString( 'left as it was', $m );
		rename( $live . '.amalfi-old', $this->tmp . '/gone' ); // no copy anywhere
		$this->assertStringContainsString( 'by hand', Civi_Sync::failed_upgrade_message( 'x', $live ) );
	}

	public function test_same_version_is_left_alone(): void {
		list( $bundled, $ext ) = $this->tree();
		$this->bundle( $bundled, '1.0.0' );
		$this->api->get_answers = array( $this->installed( '1.0.0' ) );
		$r                      = ( new Civi_Sync( $this->api, $bundled, $ext ) )->install_extension();
		$this->assertTrue( $r['ok'] );
		$this->assertSame( 'The Amalfi webhook extension is already installed (version 1.0.0).', $r['message'] );
		$this->assertFileExists( $ext . '/org.amalfination.webhook/old.php' );
		$this->assertNotContains( 'v3 Extension.upgrade', $this->api->calls );
	}

	public function test_older_bundled_copy_never_downgrades(): void {
		list( $bundled, $ext ) = $this->tree();
		$this->bundle( $bundled, '1.0.0-alpha1' );
		$this->api->get_answers = array( $this->installed( '1.1.0' ) );
		$r                      = ( new Civi_Sync( $this->api, $bundled, $ext ) )->install_extension();
		$this->assertStringContainsString( 'already installed (version 1.1.0)', $r['message'] );
		$this->assertFileExists( $ext . '/org.amalfination.webhook/old.php' );
		$this->assertNotContains( 'v3 Extension.upgrade', $this->api->calls );
	}

	public function test_upgrade_failure_is_reported_not_ok(): void {
		list( $bundled, $ext ) = $this->tree();
		$this->bundle( $bundled, '1.0.0' );
		$this->api->get_answers = array( $this->installed( '1.0.0-alpha1' ) );
		$this->api->throw       = array( 'v3 Extension.upgrade' => true );
		$r                      = ( new Civi_Sync( $this->api, $bundled, $ext ) )->install_extension();
		$this->assertFalse( $r['ok'] );
		$this->assertStringContainsString( 'Upgrade', $r['message'] );
	}

	public function test_failed_copy_leaves_the_live_folder_untouched(): void {
		list( $bundled, $ext ) = $this->tree();
		$this->assertNotNull( ( new Civi_Sync( $this->api ) )->replace_extension_files( $this->tmp . '/does-not-exist', $ext . '/org.amalfination.webhook' ) );
		$this->assertFileExists( $ext . '/org.amalfination.webhook/old.php' );
		$this->assertSame( array( 'org.amalfination.webhook' ), array_values( array_diff( scandir( $ext ), array( '.', '..' ) ) ) );
	}

	public function test_interrupted_swap_restores_the_saved_copy_instead_of_deleting_it(): void {
		list( $bundled, $ext ) = $this->tree();
		$live = $ext . '/org.amalfination.webhook';
		rename( $live, $live . '.amalfi-old' ); // as if a swap died after moving the live copy aside
		$this->assertNotNull( ( new Civi_Sync( $this->api ) )->replace_extension_files( $this->tmp . '/does-not-exist', $live ) );
		$this->assertFileExists( $live . '/old.php', 'the saved copy is back in place' );
		$this->assertDirectoryDoesNotExist( $live . '.amalfi-old' );
	}

	/* ---- stop sending ---- */

	public function test_stop_sending_sets_enabled_false_and_clears_the_secret_via_apiv4(): void {
		$r = ( new Civi_Sync( $this->api ) )->stop_sending();
		$this->assertTrue( $r['ok'] );
		$this->assertSame( array( 'v4 Setting.set' ), $this->api->calls );
		$this->assertFalse( $this->api->v4params['Setting.set']['checkPermissions'] );
		$this->assertSame(
			array( 'amalfiwebhook_enabled' => false, 'amalfiwebhook_secret' => '' ),
			$this->api->v4params['Setting.set']['values']
		);
	}

	public function test_only_stop_sending_turns_permission_checks_off(): void {
		$this->api->get_answers = array( $this->row( 'installed' ) );
		$sync                   = new Civi_Sync( $this->api );
		$sync->extension_status();
		$sync->health();
		$this->assertArrayNotHasKey( 'checkPermissions', $this->api->v4params['Extension.get'] );
		foreach ( $this->api->v4params as $key => $params ) {
			$this->assertArrayNotHasKey( 'checkPermissions', $params, $key );
		}
	}

	public function test_stop_sending_failure_is_reported_not_thrown(): void {
		$this->api->throw = array( 'v4 Setting.set' => true );
		$r                = ( new Civi_Sync( $this->api ) )->stop_sending();
		$this->assertFalse( $r['ok'] );
		$this->assertStringContainsString( 'untick', $r['message'] );
	}

	public function test_stop_sending_without_civicrm_makes_no_calls(): void {
		$this->api->ready = false;
		$this->assertFalse( ( new Civi_Sync( $this->api ) )->stop_sending()['ok'] );
		$this->assertSame( array(), $this->api->calls );
	}

	/* ---- time zone ---- */

	public function test_epoch_is_shown_in_the_site_zone_with_the_zone_named(): void {
		$e = 1797611208; // 2026-12-19 03:26:48 +11:00 = 2026-12-18 16:26:48 UTC
		$this->assertSame( '2026-12-19 03:26:48 AEDT (+11:00)', Civi_Sync::local_time( $e, new \DateTimeZone( 'Australia/Sydney' ) ) );
		$this->assertSame( '2026-12-19 00:26:48 AWST (+08:00)', Civi_Sync::local_time( $e, new \DateTimeZone( 'Australia/Perth' ) ) );
		$this->assertSame( '2026-12-18 16:26:48 UTC (+00:00)', Civi_Sync::local_time( $e, new \DateTimeZone( 'UTC' ) ) );
	}

	public function test_health_prefers_the_epoch_and_keeps_text_as_fallback(): void {
		$this->api->job_epoch = 1797611208;
		$h                    = ( new Civi_Sync( $this->api ) )->health();
		$this->assertSame( 1797611208, $h['job_last_run_epoch'] );
	}

	public function test_health_without_epoch_leaves_it_null_and_does_not_fail(): void {
		$this->api->job_epoch_throws = true;
		$h                           = ( new Civi_Sync( $this->api ) )->health();
		$this->assertNull( $h['job_last_run_epoch'] );
	}
}
