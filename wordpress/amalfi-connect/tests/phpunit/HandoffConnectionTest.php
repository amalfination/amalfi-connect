<?php
require_once __DIR__ . '/Fakes.php';

use AmalfiConnect\Client_Assertion;
use AmalfiConnect\Connection_Manager;
use AmalfiConnect\Fingerprint;
use AmalfiConnect\Jws;
use AmalfiConnect\Key_Store;
use PHPUnit\Framework\TestCase;

/** Built by cyan. Phase 2 calls on Connection_Manager: the hand-off form, links/revoke, /connection. */
final class HandoffConnectionTest extends TestCase {

	private const BASE = 'https://amalfination.test';

	private Fake_Transport $http;
	private Memory_Store $store;
	private string $enc;
	private int $now  = 1765000000;
	private int $jtis = 0;

	protected function setUp(): void {
		$this->http  = new Fake_Transport();
		$this->store = new Memory_Store();
		$this->enc   = Key_Store::derive_key( 'test-amalfi-key', '', '' );
	}

	private function mgr(): Connection_Manager {
		return new Connection_Manager(
			$this->http,
			$this->store,
			$this->enc,
			fn() => $this->now,
			function () {
				++$this->jtis;
				return str_pad( 'jti' . $this->jtis, 22, 'x' );
			},
			static function ( int $ms ) {}
		);
	}

	private function connected( string $status = 'active' ): Connection_Manager {
		$this->http->reply_with(
			function ( array $req ) {
				$pub = Jws::b64url_decode( json_decode( $req['body'], true )['public_key'] );
				return array( 'status' => 201, 'json' => array( 'connection_id' => 'wpc_TestConnection00000000', 'kid' => 'wpk_TestKeyOne000000', 'division_id' => 'div-1', 'division_name' => 'Test', 'status' => 'pending', 'fingerprint' => Fingerprint::of( $pub ) ) );
			}
		);
		$m = $this->mgr();
		$this->assertTrue( $m->connect( self::BASE, 'AMC-ABCDEFGHIJKLMNOPQRSTUVWX', 'https://campaign.example.org', array( 'plugin' => '0', 'wordpress' => '0', 'civicrm' => '' ) )->ok );
		$this->store->state['status'] = $status;
		$this->http->sent             = array();
		$this->jtis                   = 0;
		return $m;
	}

	private function public_key(): string {
		return sodium_crypto_sign_publickey_from_secretkey( Key_Store::open( $this->store->state['sealed_key'], $this->enc ) );
	}

	public function test_handoff_form_signs_exactly_the_contract_and_sends_nothing(): void {
		$m = $this->connected();
		$r = $m->handoff_form( 42, 'jane', 'doorknocking', 'https://campaign.example.org' );
		$this->assertTrue( $r->ok );
		$this->assertSame( array(), $this->http->sent, 'minting is local: no request' );
		$this->assertSame( self::BASE . '/wp/handoff', $r->data['action'] );
		$parts  = explode( '.', $r->data['assertion'] );
		$header = json_decode( Jws::b64url_decode( $parts[0] ), true );
		$this->assertSame( array( 'alg' => 'EdDSA', 'typ' => 'amalfi-handoff+jwt', 'kid' => 'wpk_TestKeyOne000000' ), $header );
		$claims = Jws::verify( $r->data['assertion'], $this->public_key() );
		$this->assertSame(
			array(
				'iss'      => 'wpc_TestConnection00000000',
				'aud'      => self::BASE . '/wp/handoff',
				'iat'      => $this->now,
				'exp'      => $this->now + 60,
				'jti'      => str_pad( 'jti1', 22, 'x' ),
				'sub'      => '42',
				'page'     => 'doorknocking',
				'wp_site'  => 'https://campaign.example.org',
				'wp_login' => 'jane',
			),
			$claims
		);
		$this->assertSame( 1, $this->jtis, 'one jti per click' );
		$this->assertNotSame( $r->data['assertion'], $m->handoff_form( 42, 'jane', 'doorknocking', 'https://campaign.example.org' )->data['assertion'], 'a new token each click' );
	}

	public function test_handoff_form_refuses_unless_active(): void {
		foreach ( array( 'pending', 'revoked' ) as $status ) {
			$r = $this->connected( $status )->handoff_form( 42, 'jane', 'doorknocking', 'https://campaign.example.org' );
			$this->assertFalse( $r->ok, $status );
			$this->assertArrayNotHasKey( 'assertion', $r->data );
		}
		$this->store->state = array();
		$this->assertFalse( $this->mgr()->handoff_form( 42, 'jane', 'doorknocking', 'https://c.example' )->ok );
	}

	public function test_handoff_form_with_an_unreadable_key_or_a_bad_page_mints_nothing(): void {
		$this->connected();
		$other = new Connection_Manager( $this->http, $this->store, Key_Store::derive_key( 'another-key', '', '' ), fn() => $this->now );
		$this->assertFalse( $other->handoff_form( 42, 'jane', 'doorknocking', 'https://c.example' )->ok );
		$this->assertFalse( $this->mgr()->handoff_form( 42, 'jane', '../x', 'https://c.example' )->ok );
		$this->assertFalse( $this->mgr()->handoff_form( 0, 'jane', 'maps', 'https://c.example' )->ok );
	}

	public function test_revoke_link_posts_the_user_id_as_a_string_signed_for_that_body(): void {
		$m = $this->connected();
		$this->http->reply( 200, array( 'wordpress_user_id' => '42', 'revoked' => 1 ) );
		$r = $m->revoke_link( 42 );
		$this->assertTrue( $r->ok );
		$this->assertSame( 1, $r->data['revoked'] );
		$sent = $this->http->sent[0];
		$this->assertSame( 'POST', $sent['method'] );
		$this->assertSame( self::BASE . '/api/v1/wp/links/revoke', $sent['url'] );
		$this->assertSame( '{"wordpress_user_id":"42"}', $sent['body'] );
		$claims = Jws::verify( substr( $sent['headers']['Authorization'], 7 ), $this->public_key() );
		$this->assertSame( '/api/v1/wp/links/revoke', $claims['htu'] );
		$this->assertSame( 'POST', $claims['htm'] );
		$this->assertSame( Client_Assertion::body_hash( $sent['body'] ), $claims['bh'] );
	}

	public function test_revoke_link_reports_amalfis_error_code(): void {
		$m = $this->connected();
		$this->http->reply( 503, array( 'error' => 'unavailable' ) );
		$this->assertSame( 'unavailable', $m->revoke_link( 42 )->data['error'] );
		$this->assertSame( '', $m->revoke_link( 42 )->data['error'], 'no answer' );
		$this->assertSame( 'invalid_request', $m->revoke_link( 0 )->data['error'] );
	}

	/** only a disconnect Amalfi confirmed may clear the waiting revocations. */
	public function test_disconnect_says_whether_amalfi_confirmed_it(): void {
		$m = $this->connected();
		$this->http->reply( 200, array( 'status' => 'revoked', 'sync_stopped' => false, 'sync_stop_error' => null ) );
		$this->assertTrue( $m->disconnect( false )->data['server_confirmed'] ?? false );

		$m = $this->connected();
		$this->http->reply( 403, array( 'error' => 'connection_revoked' ) );
		$this->assertTrue( $m->disconnect( false )->data['server_confirmed'] ?? false );

		$m = $this->connected();
		$this->http->reply( 503, array( 'error' => 'unavailable' ) );
		$r = $m->disconnect( false );
		$this->assertTrue( $r->ok, 'still disconnected locally' );
		$this->assertFalse( $r->data['server_confirmed'] ?? false );

		$m = $this->connected();
		$this->assertFalse( $m->disconnect( false )->data['server_confirmed'] ?? false, 'no answer at all' );

		$again = $m->disconnect( false );
		$this->assertTrue( $again->ok );
		$this->assertFalse( $again->data['server_confirmed'] ?? false, 'a second press tells Amalfi nothing either' );

		$plugin = (string) file_get_contents( __DIR__ . '/../../includes/class-plugin.php' );
		$this->assertMatchesRegularExpression( "/if \\( ! empty\\( \\\$r->data\\['server_confirmed'\\] \\) \\) \\{\\s*\\/\\/[^\\n]*\\n\\s*self::queue\\(\\)->clear\\(\\);/", $plugin, 'the plugin clears the queue only when confirmed' );
	}

	public function test_refresh_reports_the_switch_and_the_clock(): void {
		$m = $this->connected();
		$this->http->reply( 200, array( 'status' => 'active', 'handoff_enabled' => true, 'server_time' => $this->now + 45 ) );
		$r = $m->refresh();
		$this->assertTrue( $r->data['handoff_enabled'] );
		$this->assertSame( $this->now + 45, $r->data['server_time'] );
		$this->assertSame( 45, $r->data['clock_skew'] );

		$this->http->reply( 200, array( 'status' => 'active', 'handoff_enabled' => 'yes' ) );
		$r = $m->refresh();
		$this->assertFalse( $r->data['handoff_enabled'], 'only a literal true switches it on' );
		$this->assertNull( $r->data['clock_skew'] );
	}
}
