<?php
require_once __DIR__ . '/Fakes.php';

use AmalfiConnect\Civi_Sync;
use PHPUnit\Framework\TestCase;

/** Built by cyan. Refusing to take over a CiviCRM that already sends to another campaign. */
final class CiviSyncTargetTest extends TestCase {

	const ID_A  = '11111111-1111-4111-8111-111111111111';
	const ID_B  = '22222222-2222-4222-8222-222222222222';
	const HOST  = 'https://app.example.org';
	const SECRET = 'zzzzzzzzzzzzzzzzzzzzzzzzzzzzzzzzzzzzzzzz';

	private Fake_Civi_Api $api;

	protected function setUp(): void {
		$this->api = new Fake_Civi_Api();
	}

	private function target( string $url, bool $enabled = true ): void {
		$this->api->settings = array( 'amalfiwebhook_url' => $url, 'amalfiwebhook_enabled' => $enabled );
	}

	private function wanted( string $host = self::HOST, string $id = self::ID_A ): string {
		return $host . '/api/v1/webhooks/civicrm/cib/' . $id;
	}

	private function writes(): array {
		return array_values( array_filter( $this->api->calls, static function ( $c ) { return 'v4 Setting.set' === $c; } ) );
	}

	public function test_targets_is_true_only_for_this_exact_campaign(): void {
		$sync = new Civi_Sync( $this->api );
		$this->target( $this->wanted() . '/' );
		$this->assertTrue( $sync->targets( $this->wanted() ), 'same host and campaign, trailing slash ignored' );
		$this->target( $this->wanted( self::HOST, 'another-campaign' ) );
		$this->assertFalse( $sync->targets( $this->wanted() ), 'another campaign on the same CiviCRM: leave its sending alone' );
		$this->target( '' );
		$this->assertFalse( $sync->targets( $this->wanted() ), 'nothing configured: nothing to stop' );
		$this->target( 'not a webhook address' );
		$this->assertFalse( $sync->targets( $this->wanted() ), 'unparseable: do not touch' );
		$this->api->setting_get_throws = true;
		$this->assertFalse( $sync->targets( $this->wanted() ), 'unreadable: do not touch' );
	}

	public function test_different_campaign_on_the_same_host_is_refused_naming_host_and_id(): void {
		$this->target( $this->wanted( self::HOST, self::ID_B ) );
		$r = ( new Civi_Sync( $this->api ) )->configure( $this->wanted(), self::SECRET );
		$this->assertFalse( $r['ok'] );
		$this->assertStringContainsString( self::ID_B, $r['message'] );
		$this->assertStringContainsString( 'app.example.org', $r['message'] );
		$this->assertStringContainsString( 'not supported', $r['message'] );
		$this->assertStringContainsString( 'Administer > System Settings > Amalfination Webhook', $r['message'] );
		$this->assertStringNotContainsString( self::SECRET, $r['message'] );
		$this->assertSame( array(), $this->writes(), 'nothing is written on refusal' );
	}

	public function test_a_disabled_other_target_is_still_refused(): void {
		$this->target( $this->wanted( self::HOST, self::ID_B ), false );
		$this->assertFalse( ( new Civi_Sync( $this->api ) )->configure( $this->wanted(), self::SECRET )['ok'] );
	}

	public function test_same_id_on_a_different_host_is_refused(): void {
		$this->target( $this->wanted( 'https://other.example.net' ) );
		$sync = new Civi_Sync( $this->api );
		$msg  = $sync->refusal_for( $this->wanted() );
		$this->assertNotNull( $msg );
		$this->assertStringContainsString( 'other.example.net', $msg );
	}

	public function test_same_campaign_proceeds_even_with_case_and_trailing_slash_differences(): void {
		$sync = new Civi_Sync( $this->api );
		$this->target( $this->wanted() );
		$this->assertNull( $sync->refusal_for( $this->wanted() ) );
		$this->target( 'HTTPS://APP.example.org/api/v1/webhooks/civicrm/cib/' . strtoupper( self::ID_A ) . '/' );
		$this->assertNull( $sync->refusal_for( $this->wanted() ) );
	}

	public function test_empty_target_proceeds(): void {
		$this->target( '', false );
		$this->assertNull( ( new Civi_Sync( $this->api ) )->refusal_for( $this->wanted() ) );
		$this->api->settings = array();
		$this->assertNull( ( new Civi_Sync( $this->api ) )->refusal_for( $this->wanted() ) );
	}

	public function test_unparseable_existing_url_is_refused_without_echoing_it(): void {
		foreach ( array( 'not a url', 'https://hooks.example.org/in?token=SECRETTOKEN', 'https://app.example.org/other/path' ) as $bad ) {
			$this->target( $bad );
			$msg = ( new Civi_Sync( $this->api ) )->refusal_for( $this->wanted() );
			$this->assertNotNull( $msg, $bad );
			$this->assertStringContainsString( 'Amalfination Webhook', $msg );
			$this->assertStringNotContainsString( 'SECRETTOKEN', $msg );
		}
	}

	public function test_an_unreadable_current_target_is_refused(): void {
		$this->api->setting_get_throws = true;
		$msg                           = ( new Civi_Sync( $this->api ) )->refusal_for( $this->wanted() );
		$this->assertNotNull( $msg );
		$this->assertStringContainsString( 'Could not read', $msg );
	}

	public function test_configure_reads_with_the_settings_api_and_never_writes_before_the_check(): void {
		$this->target( $this->wanted( self::HOST, self::ID_B ) );
		( new Civi_Sync( $this->api ) )->configure( $this->wanted(), self::SECRET );
		$this->assertContains( 'v4 Setting.get', $this->api->calls );
		$this->assertSame( array(), $this->writes() );
	}

	public function test_configure_with_the_same_campaign_gets_past_the_check(): void {
		$this->target( $this->wanted() );
		$r = ( new Civi_Sync( $this->api ) )->configure( $this->wanted(), self::SECRET );
		// Past the guard; the extension's classes are not loaded in unit tests, so it stops there.
		$this->assertSame( 'The webhook extension is not loaded yet.', $r['message'] );
	}

	public function test_describe_target(): void {
		$sync = new Civi_Sync( $this->api );
		$this->assertNull( $sync->describe_target() );
		$this->target( $this->wanted( self::HOST, self::ID_B ), false );
		$this->assertSame( 'campaign ' . self::ID_B . ' at app.example.org (switched off)', $sync->describe_target() );
	}
}
