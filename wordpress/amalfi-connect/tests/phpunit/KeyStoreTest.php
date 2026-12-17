<?php
use AmalfiConnect\Key_Store;
use PHPUnit\Framework\TestCase;

final class KeyStoreTest extends TestCase {

	public function test_round_trip(): void {
		$k      = Key_Store::derive_key( 'site-secret-value', 'a', 'b' );
		$secret = sodium_crypto_sign_secretkey( sodium_crypto_sign_keypair() );
		$sealed = Key_Store::seal( $secret, $k );
		$this->assertStringNotContainsString( base64_encode( $secret ), $sealed );
		$this->assertSame( $secret, Key_Store::open( $sealed, $k ) );
	}

	public function test_sealing_twice_gives_different_output(): void {
		$k = Key_Store::derive_key( 'x', '', '' );
		$this->assertNotSame( Key_Store::seal( 'same', $k ), Key_Store::seal( 'same', $k ) );
	}

	public function test_changed_salts_or_key_cannot_open(): void {
		$sealed = Key_Store::seal( 'secret', Key_Store::derive_key( null, 'salt1', 'salt2' ) );
		$this->assertNull( Key_Store::open( $sealed, Key_Store::derive_key( null, 'salt1', 'CHANGED' ) ) );
		$this->assertNull( Key_Store::open( $sealed, Key_Store::derive_key( 'AMALFI', 'salt1', 'salt2' ) ) );
		$this->assertSame( 'secret', Key_Store::open( $sealed, Key_Store::derive_key( null, 'salt1', 'salt2' ) ) );
	}

	public function test_amalfi_key_wins_over_salts_and_no_material_gives_null(): void {
		$this->assertSame( Key_Store::derive_key( 'k', 'a', 'b' ), Key_Store::derive_key( 'k', 'c', 'd' ) );
		$this->assertNotSame( Key_Store::derive_key( 'k', 'a', 'b' ), Key_Store::derive_key( null, 'a', 'b' ) );
		$this->assertNull( Key_Store::derive_key( null, '', '' ) );
		$this->assertNull( Key_Store::derive_key( '', 'a', '' ) );
	}

	public function test_damaged_input_is_null_not_an_error(): void {
		$k = Key_Store::derive_key( 'k', '', '' );
		$this->assertNull( Key_Store::open( '', $k ) );
		$this->assertNull( Key_Store::open( '!!!', $k ) );
		$sealed = Key_Store::seal( 'secret', $k );
		$this->assertNull( Key_Store::open( substr( $sealed, 0, -4 ) . 'AAAA', $k ) );
	}
}
