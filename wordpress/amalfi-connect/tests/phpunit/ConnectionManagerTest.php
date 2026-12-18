<?php
require_once __DIR__ . '/Fakes.php';

use AmalfiConnect\Connection_Manager;
use AmalfiConnect\Jws;
use AmalfiConnect\Key_Store;
use PHPUnit\Framework\TestCase;

final class ConnectionManagerTest extends TestCase {

	private const BASE = 'https://amalfination.com';
	private const CODE = 'AMC-ABCDEFGHIJKLMNOPQRSTUVWX';
	private const DIV  = 'd687710d-48d9-42c4-8ff4-881a378c477f';
	private const VERS = array( 'plugin' => '0.1.0', 'wordpress' => '6.7.1', 'civicrm' => '6.20.0' );

	private Fake_Transport $http;
	private Memory_Store $store;
	private string $enc;
	private int $now = 1765000000;
	private int $n   = 0;
	/** @var int[] */
	private array $slept = array();

	protected function setUp(): void {
		$this->http  = new Fake_Transport();
		$this->store = new Memory_Store();
		$this->enc   = Key_Store::derive_key( 'test-amalfi-key', '', '' );
	}

	private function mgr( ?string $enc = null ): Connection_Manager {
		return new Connection_Manager(
			$this->http,
			$this->store,
			$enc ?? $this->enc,
			fn() => $this->now,
			fn() => 'jti-' . ( ++$this->n ),
			function ( int $ms ) {
				$this->slept[] = $ms;
			}
		);
	}

	private function created(): array {
		return array( 'connection_id' => 'wpc_abc', 'kid' => 'wpk_one', 'division_id' => self::DIV, 'division_name' => 'Dickson', 'status' => 'pending', 'fingerprint' => 'one two three four five six' );
	}

	/** Amalfi's 201: the fingerprint is of the public key the plugin sent. */
	private function created_reply( ?string $fingerprint = null ): callable {
		return function ( array $req ) use ( $fingerprint ) {
			$pub = Jws::b64url_decode( json_decode( $req['body'], true )['public_key'] );
			return array( 'status' => 201, 'json' => array_merge( $this->created(), array( 'fingerprint' => $fingerprint ?? \AmalfiConnect\Fingerprint::of( $pub ) ) ) );
		};
	}

	private function connected( string $status = 'active' ): Connection_Manager {
		$this->http->reply_with( $this->created_reply() );
		$m = $this->mgr();
		$this->assertTrue( $m->connect( self::BASE, self::CODE, 'https://c.example.org', self::VERS )->ok );
		$this->store->state['status'] = $status;
		$this->http->sent             = array();
		return $m;
	}

	/** The public key a signed request must verify against: derive from the stored sealed key. */
	private function public_key(): string {
		$secret = Key_Store::open( $this->store->state['sealed_key'], $this->enc );
		return sodium_crypto_sign_publickey_from_secretkey( $secret );
	}

	public function test_connect_sends_public_key_and_valid_pop_and_stores_pending(): void {
		$this->http->reply_with( $this->created_reply() );
		$r = $this->mgr()->connect( self::BASE, strtolower( self::CODE ), 'https://c.example.org', self::VERS );
		$this->assertTrue( $r->ok );
		$sent = $this->http->sent[0];
		$this->assertSame( self::BASE . '/api/v1/wp/connect', $sent['url'] );
		$this->assertArrayNotHasKey( 'Authorization', $sent['headers'] );
		$b = json_decode( $sent['body'], true );
		$this->assertSame( self::CODE, $b['code'] );
		$pub = Jws::b64url_decode( $b['public_key'] );
		$this->assertSame( 32, strlen( $pub ) );
		$pop = Jws::verify( $b['pop'], $pub );
		$this->assertIsArray( $pop, 'pop is signed by the new private key' );
		$this->assertSame( hash( 'sha256', self::CODE ), $pop['code_sha256'] );
		$this->assertSame( 'https://c.example.org', $pop['site_url'] );
		$this->assertSame( self::BASE . '/api/v1/wp/connect', $pop['aud'] );

		$s = $this->store->state;
		$this->assertSame( 'pending', $s['status'] );
		$this->assertSame( \AmalfiConnect\Fingerprint::of( $pub ), $s['fingerprint'] );
		$this->assertSame( $pub, $this->public_key(), 'stored sealed key matches the public key sent' );
		$this->assertStringNotContainsString( 'secret_key', json_encode( array_keys( $s ) ) );
		$this->assertArrayNotHasKey( 'code', $s );
	}

	public function test_bad_code_makes_no_request(): void {
		$r = $this->mgr()->connect( self::BASE, 'AMC-SHORT', 'https://c.example.org', self::VERS );
		$this->assertFalse( $r->ok );
		$this->assertSame( array(), $this->http->sent );
		$this->assertSame( array(), $this->store->state );
	}

	public function test_no_key_material_refuses_to_connect(): void {
		$m = new Connection_Manager( $this->http, $this->store, null );
		$this->assertFalse( $m->connect( self::BASE, self::CODE, 'https://c.example.org', self::VERS )->ok );
		$this->assertSame( array(), $this->http->sent );
	}

	#[\PHPUnit\Framework\Attributes\DataProvider( 'failures' )]
	public function test_connect_failures_save_nothing( int $status, ?array $body ): void {
		$this->http->reply( $status, $body );
		$r = $this->mgr()->connect( self::BASE, self::CODE, 'https://c.example.org', self::VERS );
		$this->assertFalse( $r->ok );
		$this->assertSame( array(), $this->store->state );
		$this->assertStringNotContainsString( self::CODE, $r->message );
	}

	public static function failures(): array {
		return array(
			'invalid code' => array( 401, array( 'error' => 'invalid_code' ) ),
			'mismatch'     => array( 409, array( 'error' => 'site_mismatch' ) ),
			'bad pop'      => array( 422, array( 'error' => 'invalid_pop' ) ),
			'rate limit'   => array( 429, array( 'error' => 'rate_limited' ) ),
			'unreachable'  => array( 0, null ),
			'201 no id'    => array( 201, array( 'status' => 'pending' ) ),
		);
	}

	public function test_a_fingerprint_that_is_not_this_keys_is_refused_and_nothing_is_saved(): void {
		$this->http->reply_with( $this->created_reply( 'one two three four five six' ) );
		$r = $this->mgr()->connect( self::BASE, self::CODE, 'https://c.example.org', self::VERS );
		$this->assertFalse( $r->ok );
		$this->assertStringContainsString( 'does not match', $r->message );
		$this->assertSame( array(), $this->store->state );
	}

	public function test_plain_http_site_is_refused_before_any_request(): void {
		$r = $this->mgr()->connect( self::BASE, self::CODE, 'http://c.example.org', self::VERS );
		$this->assertFalse( $r->ok );
		$this->assertStringContainsString( 'https://', $r->message );
		$this->assertSame( array(), $this->http->sent );
		$this->http->reply_with( $this->created_reply() );
		$this->assertTrue( $this->mgr()->connect( self::BASE, self::CODE, 'http://dev.test', self::VERS )->ok, '.test hosts are allowed over http, as on the server' );
	}

	public function test_refresh_stores_rotate_by_and_rotation_follows_it(): void {
		$m = $this->connected();
		$this->http->reply( 200, array( 'status' => 'active', 'key_expires_at' => $this->now + 1000 ) );
		$m->refresh();
		$this->assertSame( $this->now + 1000, $this->store->state['rotate_by'] );
		$this->assertFalse( $m->needs_rotation() );
		$this->now += 1000;
		$this->assertTrue( $m->needs_rotation(), 'at the rotate-by date, long before 90 days' );
	}

	public function test_rotation_pop_names_the_connection_and_fingerprint_follows_the_new_key(): void {
		$m = $this->connected();
		$old_fp = $this->store->state['fingerprint'];
		$this->http->reply( 200, array( 'kid' => 'wpk_two', 'old_kid_valid_until' => $this->now + 86400 ) );
		$m->rotate();
		$b   = json_decode( $this->http->sent[0]['body'], true );
		$pop = Jws::verify( $b['pop'], Jws::b64url_decode( $b['public_key'] ) );
		$this->assertSame( 'wpc_abc', $pop['iss'] );
		$this->assertSame( array( 'aud', 'iss', 'iat', 'exp' ), array_keys( $pop ) );
		$this->assertNotSame( $old_fp, $this->store->state['fingerprint'] );
		$this->assertSame( \AmalfiConnect\Fingerprint::of( Jws::b64url_decode( $b['public_key'] ) ), $this->store->state['fingerprint'] );
		$this->assertArrayNotHasKey( 'rotate_by', $this->store->state );
	}

	public function test_sync_secret_not_connected_is_explained_in_plain_words(): void {
		$m = $this->connected();
		$this->http->reply( 409, array( 'error' => 'civicrm_not_connected' ) );
		$r = $m->sync_secret();
		$this->assertFalse( $r->ok );
		$this->assertStringContainsString( 'CiviCRM is not set up for this campaign in Amalfi', $r->message );
	}

	public function test_pending_disconnect_never_asks_and_says_amalfi_kept_its_secret(): void {
		$m = $this->connected( 'pending' );
		$this->http->reply( 200, array( 'status' => 'revoked', 'sync_stopped' => false, 'sync_stop_error' => null ) );
		$r = $m->disconnect( true );
		$this->assertSame( '{"stop_sync":false}', $this->http->sent[0]['body'] );
		// The plugin switches the extension off locally afterwards, so this must not claim sync is running.
		$this->assertStringNotContainsString( 'left running', $r->message );
		$this->assertStringContainsString( 'kept its webhook secret', $r->message );
		$this->assertStringContainsString( 'confirmed', $r->message );
	}

	public function test_stop_not_asked_says_sync_was_left_running(): void {
		$m = $this->connected();
		$this->http->reply( 200, array( 'status' => 'revoked', 'sync_stopped' => false, 'sync_stop_error' => null ) );
		$r = $m->disconnect( false );
		$this->assertSame( '{"stop_sync":false}', $this->http->sent[0]['body'] );
		$this->assertStringContainsString( 'left running', $r->message );
	}

	public function test_sync_stopped_true_is_reported_plainly(): void {
		$m = $this->connected();
		$this->http->reply( 200, array( 'status' => 'revoked', 'sync_stopped' => true, 'sync_stop_error' => null ) );
		$r = $m->disconnect( true );
		$this->assertSame( '{"stop_sync":true}', $this->http->sent[0]['body'] );
		$this->assertStringContainsString( 'Sync stopped: Amalfi replaced the webhook secret', $r->message );
		$this->assertStringNotContainsString( 'NOT', $r->message );
		$this->assertSame( array(), $this->store->state );
	}

	#[\PHPUnit\Framework\Attributes\DataProvider( 'stop_errors' )]
	public function test_each_sync_stop_error_has_its_own_message( string $code, string $needle ): void {
		$m = $this->connected();
		$this->http->reply( 200, array( 'status' => 'revoked', 'sync_stopped' => false, 'sync_stop_error' => $code ) );
		$r = $m->disconnect( true );
		$this->assertTrue( $r->ok );
		$this->assertStringContainsString( 'NOT stopped', $r->message );
		$this->assertStringContainsString( $needle, $r->message );
		$this->assertSame( array(), $this->store->state, 'local state is cleared regardless' );
	}

	public static function stop_errors(): array {
		return array(
			'pending'       => array( 'connection_pending', 'only possible once an Amalfi administrator has confirmed' ),
			'not connected' => array( 'civicrm_not_connected', 'nothing to stop' ),
			'unavailable'   => array( 'unavailable', 'try again' ),
			'unknown code'  => array( 'something_new', 'still running' ),
		);
	}

	public function test_older_server_without_the_fields_gets_the_does_not_say_message(): void {
		$m = $this->connected();
		$this->http->reply( 200, array( 'status' => 'revoked' ) );
		$r = $m->disconnect( true );
		$this->assertStringContainsString( 'did not say whether it worked', $r->message );
		$this->assertStringNotContainsString( 'Sync stopped', $r->message );
	}

	public function test_unreachable_amalfi_with_stop_requested_says_the_secret_was_not_replaced(): void {
		$m = $this->connected();
		$this->http->reply( 0 );
		$r = $m->disconnect( true );
		// Amalfi's side is what failed; the plugin still switches the extension off locally afterwards.
		$this->assertStringContainsString( 'did NOT replace the webhook secret', $r->message );
	}

	public function test_disconnect_when_already_revoked_in_amalfi(): void {
		$m = $this->connected();
		$this->http->reply( 403, array( 'error' => 'connection_revoked' ) );
		$r = $m->disconnect( false );
		$this->assertStringContainsString( 'already revoked', $r->message );
		$this->assertSame( array(), $this->store->state );
	}

	public function test_refresh_moves_pending_to_active_and_signs_the_request(): void {
		$m = $this->connected( 'pending' );
		$this->http->reply( 200, array( 'status' => 'active' ) );
		$this->assertTrue( $m->refresh()->ok );
		$this->assertSame( 'active', $this->store->state['status'] );
		$sent = $this->http->sent[0];
		$this->assertSame( 'GET', $sent['method'] );
		$tok = Jws::verify( substr( $sent['headers']['Authorization'], 7 ), $this->public_key() );
		$this->assertSame( '/api/v1/wp/connection', $tok['htu'] );
		$this->assertSame( 'wpc_abc', $tok['iss'] );
		$this->assertSame( 60, $tok['exp'] - $tok['iat'] );
	}

	public function test_each_call_has_a_new_jti(): void {
		$m = $this->connected();
		$this->http->reply( 200, array( 'status' => 'active' ) )->reply( 200, array( 'status' => 'active' ) );
		$m->refresh();
		$m->refresh();
		$a = Jws::verify( substr( $this->http->sent[0]['headers']['Authorization'], 7 ), $this->public_key() );
		$b = Jws::verify( substr( $this->http->sent[1]['headers']['Authorization'], 7 ), $this->public_key() );
		$this->assertNotSame( $a['jti'], $b['jti'] );
	}

	public function test_revoked_answer_marks_revoked(): void {
		$m = $this->connected();
		$this->http->reply( 403, array( 'error' => 'connection_revoked' ) );
		$this->assertFalse( $m->refresh()->ok );
		$this->assertSame( 'revoked', $this->store->state['status'] );
	}

	public function test_features_are_cleaned_and_menu_follows(): void {
		$m = $this->connected();
		$this->http->reply( 200, array( 'features' => array(
			array( 'key' => 'doorknocking', 'label' => 'Door knocking', 'page' => 'doorknocking' ),
			array( 'key' => 'x', 'label' => '<b>Bad</b>', 'page' => '../etc' ),
			'junk',
		) ) );
		$r = $m->features();
		$this->assertTrue( $r->ok );
		$this->assertCount( 1, $r->data['features'] );
		$this->assertSame( 'GET', $this->http->sent[0]['method'] );
	}

	public function test_sync_secret_accepts_only_the_expected_address_and_a_long_secret(): void {
		$m   = $this->connected();
		$url = self::BASE . '/api/v1/webhooks/civicrm/cib/' . self::DIV;
		$this->http->reply( 200, array( 'webhook_url' => $url, 'secret' => str_repeat( 'a', 64 ) ) );
		$r = $m->sync_secret();
		$this->assertTrue( $r->ok );
		$this->assertSame( $url, $r->data['webhook_url'] );
		$this->assertSame( '{}', $this->http->sent[0]['body'] );
		$tok = Jws::verify( substr( $this->http->sent[0]['headers']['Authorization'], 7 ), $this->public_key() );
		$this->assertSame( \AmalfiConnect\Client_Assertion::body_hash( '{}' ), $tok['bh'] );

		$this->http->reply( 200, array( 'webhook_url' => 'https://evil.example/hook', 'secret' => str_repeat( 'a', 64 ) ) );
		$this->assertFalse( $m->sync_secret()->ok );
		$this->http->reply( 200, array( 'webhook_url' => $url, 'secret' => 'short' ) );
		$this->assertFalse( $m->sync_secret()->ok );
	}

	public function test_conflict_then_success_retries_once_with_a_fresh_assertion(): void {
		$m   = $this->connected();
		$url = self::BASE . '/api/v1/webhooks/civicrm/cib/' . self::DIV;
		$this->http->reply( 409, array( 'error' => 'conflict' ) )->reply( 200, array( 'webhook_url' => $url, 'secret' => str_repeat( 'b', 64 ) ) );
		$r = $m->sync_secret();
		$this->assertTrue( $r->ok );
		$this->assertSame( str_repeat( 'b', 64 ), $r->data['secret'] );
		$this->assertCount( 2, $this->http->sent );
		$this->assertCount( 1, $this->slept );
		$a = Jws::verify( substr( $this->http->sent[0]['headers']['Authorization'], 7 ), $this->public_key() );
		$b = Jws::verify( substr( $this->http->sent[1]['headers']['Authorization'], 7 ), $this->public_key() );
		$this->assertNotSame( $a['jti'], $b['jti'], 'the retry is a new assertion, not a replay' );
	}

	public function test_conflict_twice_gives_no_secret_and_a_plain_message(): void {
		$m = $this->connected();
		$this->http->reply( 409, array( 'error' => 'conflict' ) )->reply( 409, array( 'error' => 'conflict' ) )->reply( 200, array( 'webhook_url' => 'x', 'secret' => str_repeat( 'c', 64 ) ) );
		$r = $m->sync_secret();
		$this->assertFalse( $r->ok );
		$this->assertArrayNotHasKey( 'secret', $r->data );
		$this->assertCount( 2, $this->http->sent, 'one retry only' );
		$this->assertStringContainsString( 'another change', $r->message );
		$this->assertStringContainsString( 'again', $r->message );
	}

	public function test_other_errors_are_not_retried(): void {
		$m = $this->connected();
		$this->http->reply( 409, array( 'error' => 'civicrm_not_connected' ) );
		$m->sync_secret();
		$this->assertCount( 1, $this->http->sent );
		$this->assertSame( array(), $this->slept );
	}

	public function test_result_does_not_dump_the_secret(): void {
		$m = $this->connected();
		$this->http->reply( 200, array( 'webhook_url' => self::BASE . '/api/v1/webhooks/civicrm/cib/' . self::DIV, 'secret' => 'S3CRET' . str_repeat( 'a', 60 ) ) );
		$this->assertStringNotContainsString( 'S3CRET', print_r( $m->sync_secret(), true ) );
	}

	public function test_rotate_replaces_key_and_new_key_verifies_pop(): void {
		$m   = $this->connected();
		$old = $this->public_key();
		$this->http->reply( 200, array( 'kid' => 'wpk_two', 'old_kid_valid_until' => $this->now + 86400 ) );
		$this->assertTrue( $m->rotate()->ok );
		$sent = $this->http->sent[0];
		$b    = json_decode( $sent['body'], true );
		$new  = Jws::b64url_decode( $b['public_key'] );
		$this->assertNotSame( $old, $new );
		$pop = Jws::verify( $b['pop'], $new );
		$this->assertSame( self::BASE . '/api/v1/wp/keys/rotate', $pop['aud'] );
		$this->assertArrayNotHasKey( 'code_sha256', $pop );
		$this->assertIsArray( Jws::verify( substr( $sent['headers']['Authorization'], 7 ), $old ), 'request signed with the OLD key' );
		$this->assertSame( 'wpk_two', $this->store->state['kid'] );
		$this->assertSame( $new, $this->public_key() );
	}

	public function test_failed_rotate_keeps_the_old_key(): void {
		$m   = $this->connected();
		$old = $this->public_key();
		$this->http->reply( 500, null );
		$this->assertFalse( $m->rotate()->ok );
		$this->assertSame( $old, $this->public_key() );
		$this->assertSame( 'wpk_one', $this->store->state['kid'] );
	}

	public function test_rotation_due_after_90_days_only_when_active(): void {
		$m = $this->connected();
		$this->assertFalse( $m->needs_rotation() );
		$this->now += 91 * 86400;
		$this->assertTrue( $m->needs_rotation() );
		$this->store->state['status'] = 'pending';
		$this->assertFalse( $m->needs_rotation() );
	}

	public function test_disconnect_clears_state_even_when_amalfi_is_unreachable(): void {
		$m = $this->connected();
		$this->http->reply( 0 );
		$r = $m->disconnect( true );
		$this->assertTrue( $r->ok );
		$this->assertSame( array(), $this->store->state );
		$this->assertSame( '{"stop_sync":true}', $this->http->sent[0]['body'] );
		$this->assertSame( '/api/v1/wp/disconnect', parse_url( $this->http->sent[0]['url'], PHP_URL_PATH ) );
	}

	public function test_changed_site_key_means_unreadable_key_and_no_request(): void {
		$this->connected();
		$other = $this->mgr( Key_Store::derive_key( 'different', '', '' ) );
		$r     = $other->features();
		$this->assertFalse( $r->ok );
		$this->assertStringContainsString( 'connect again', $r->message );
		$this->assertSame( array(), $this->http->sent );
	}

	public function test_calls_without_a_connection_make_no_request(): void {
		$this->assertFalse( $this->mgr()->features()->ok );
		$this->assertSame( array(), $this->http->sent );
		$this->assertSame( 'none', $this->mgr()->status() );
	}
}
