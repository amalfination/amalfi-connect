<?php
use AmalfiConnect\Client_Assertion;
use AmalfiConnect\Jws;
use PHPUnit\Framework\TestCase;

/** Signer behaviour that does not depend on the server's fixture (see VectorsTest for that). */
final class JwsTest extends TestCase {

	public function test_round_trip_and_exact_headers(): void {
		$kp  = sodium_crypto_sign_keypair();
		$tok = Jws::sign( Jws::TYP_CLIENT, 'wpk_x', array( 'a' => 1 ), sodium_crypto_sign_secretkey( $kp ) );
		$this->assertSame( array( 'a' => 1 ), Jws::verify( $tok, sodium_crypto_sign_publickey( $kp ) ) );
		$this->assertSame( '{"alg":"EdDSA","typ":"amalfi-client+jwt","kid":"wpk_x"}', Jws::b64url_decode( explode( '.', $tok )[0] ) );
		$pop = Jws::sign( Jws::TYP_POP, '', array(), sodium_crypto_sign_secretkey( $kp ) );
		$this->assertSame( '{"alg":"EdDSA","typ":"amalfi-pop+jwt"}', Jws::b64url_decode( explode( '.', $pop )[0] ) );
	}

	public function test_tampering_and_wrong_key_fail(): void {
		$kp  = sodium_crypto_sign_keypair();
		$tok = Jws::sign( Jws::TYP_CLIENT, 'k', array( 'htm' => 'GET' ), sodium_crypto_sign_secretkey( $kp ) );
		$p   = explode( '.', $tok );
		$bad = $p[0] . '.' . Jws::b64url( '{"htm":"PUT"}' ) . '.' . $p[2];
		$this->assertNull( Jws::verify( $bad, sodium_crypto_sign_publickey( $kp ) ) );
		$this->assertNull( Jws::verify( $tok, sodium_crypto_sign_publickey( sodium_crypto_sign_keypair() ) ) );
		$this->assertNull( Jws::verify( 'a.b', sodium_crypto_sign_publickey( $kp ) ) );
	}

	public function test_pop_carries_code_hash_not_the_code(): void {
		$kp  = sodium_crypto_sign_keypair();
		$tok = Client_Assertion::pop( sodium_crypto_sign_secretkey( $kp ), 'https://x.test/api/v1/wp/connect', 'AMC-ABCDEFGHIJKLMNOPQRSTUVWX', 'https://c.example.org', 100 );
		$p   = Jws::verify( $tok, sodium_crypto_sign_publickey( $kp ) );
		$this->assertSame( hash( 'sha256', 'AMC-ABCDEFGHIJKLMNOPQRSTUVWX' ), $p['code_sha256'] );
		$this->assertStringNotContainsString( 'ABCDEFGHIJKLMNOPQRSTUVWX', json_encode( $p ) );
	}
}
