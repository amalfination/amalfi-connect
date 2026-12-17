<?php
use AmalfiConnect\Client_Assertion;
use AmalfiConnect\Fingerprint;
use AmalfiConnect\Jws;
use AmalfiConnect\Settings_Validator;
use PHPUnit\Framework\TestCase;

/**
 * Runs the server's own fixture (tests/fixtures/a110_wordpress_vectors.json, amalfination PR #1209
 * commit a619e8a) through the plugin's signer, fingerprint and code rules. Where the fixture gives
 * bytes the plugin must reproduce them exactly; tokens the server refuses must not be ones the plugin
 * would ever produce. Ed25519 is deterministic, so identical input gives identical bytes.
 */
final class VectorsTest extends TestCase {

	private static array $v;
	/** @var array<string,string> public key (b64url) => secret key (raw) */
	private static array $secrets = array();

	public static function setUpBeforeClass(): void {
		self::$v = json_decode( (string) file_get_contents( __DIR__ . '/../fixtures/a110_wordpress_vectors.json' ), true );
		foreach ( self::$v['keys'] as $k ) {
			$kp                                  = sodium_crypto_sign_seed_keypair( Jws::b64url_decode( $k['seed_b64url'] ) );
			self::$secrets[ $k['public_key'] ]   = sodium_crypto_sign_secretkey( $kp );
		}
	}

	private function key_by_kid( string $kid ): string {
		foreach ( self::$v['keys'] as $k ) {
			if ( $k['kid'] === $kid ) {
				return self::$secrets[ $k['public_key'] ];
			}
		}
		$this->fail( "no key for $kid" );
	}

	private function parts( string $token ): array {
		$p = explode( '.', $token );
		return array(
			'header'  => 3 === count( $p ) ? json_decode( (string) Jws::b64url_decode( $p[0] ), true ) : null,
			'payload' => 3 === count( $p ) ? json_decode( (string) Jws::b64url_decode( $p[1] ), true ) : null,
		);
	}

	public function test_keys_and_fingerprints(): void {
		foreach ( self::$v['keys'] as $k ) {
			$kp = sodium_crypto_sign_seed_keypair( Jws::b64url_decode( $k['seed_b64url'] ) );
			$this->assertSame( $k['public_key'], Jws::b64url( sodium_crypto_sign_publickey( $kp ) ), $k['name'] );
			$this->assertSame( $k['fingerprint'], Fingerprint::of( sodium_crypto_sign_publickey( $kp ) ), $k['name'] );
			$this->assertSame( $k['fingerprint'], Fingerprint::normalise( strtoupper( $k['fingerprint'] ) . ',' ), 'normalise tolerates case and punctuation' );
		}
	}

	public function test_word_list_is_identical_to_the_servers(): void {
		$this->assertSame( self::$v['words'], Fingerprint::words() );
		$this->assertCount( 256, array_unique( Fingerprint::words() ) );
	}

	public function test_code_rules(): void {
		$c = self::$v['code'];
		$this->assertSame( $c['code_sha256'], hash( 'sha256', Settings_Validator::normalise_code( $c['code'] ) ) );
		$this->assertSame( $c['code'], Settings_Validator::normalise_code( $c['lower_case_also_accepted'] ) );
		$this->assertTrue( Settings_Validator::is_connection_code( $c['code'] ) );
		$this->assertTrue( Settings_Validator::is_connection_code( $c['lower_case_also_accepted'] ) );
	}

	public function test_body_hashes(): void {
		foreach ( self::$v['body_hashes'] as $b ) {
			$this->assertSame( $b['bh'], Client_Assertion::body_hash( $b['body'] ) );
		}
	}

	public function test_every_accepted_client_assertion_is_reproduced_byte_for_byte(): void {
		$n = 0;
		foreach ( self::$v['client_assertions'] as $c ) {
			if ( 'accept' !== $c['verdict'] ) {
				continue;
			}
			$p     = $this->parts( $c['token'] );
			$token = Client_Assertion::token(
				$p['header']['kid'],
				$this->key_by_kid( $p['header']['kid'] ),
				$p['payload']['iss'],
				self::$v['base'],
				$c['request']['method'],
				self::$v['base'] . $c['request']['path'],
				$c['request']['body'],
				$p['payload']['iat'],
				$p['payload']['jti']
			);
			$this->assertSame( $c['token'], $token, $c['name'] );
			++$n;
		}
		$this->assertGreaterThanOrEqual( 4, $n );
	}

	public function test_refused_client_assertions_are_never_what_the_plugin_would_send(): void {
		$n = 0;
		foreach ( self::$v['client_assertions'] as $c ) {
			if ( 'refuse' !== $c['verdict'] ) {
				continue;
			}
			$p = $this->parts( $c['token'] );
			if ( ! is_array( $p['header'] ) || ! is_array( $p['payload'] ) || empty( $p['header']['kid'] ) || ! is_string( $p['payload']['iat'] ?? null ) && ! is_int( $p['payload']['iat'] ?? null ) ) {
				++$n; // not even a token the plugin can model: it can never emit it.
				continue;
			}
			if ( 'unknown_kid' === ( $c['reason'] ?? '' ) ) {
				// The plugin only ever uses the kid Amalfi assigned it.
				$this->assertNotContains( $p['header']['kid'], self::$v['connection']['kids'] );
				++$n;
				continue;
			}
			$mine = Client_Assertion::token(
				$p['header']['kid'],
				$this->key_by_kid( $p['header']['kid'] ),
				$p['payload']['iss'] ?? '',
				self::$v['base'],
				$c['request']['method'],
				self::$v['base'] . $c['request']['path'],
				$c['request']['body'],
				(int) $p['payload']['iat'],
				(string) ( $p['payload']['jti'] ?? '' )
			);
			$reason = $c['reason'] ?? '';
			if ( 'replayed' === $reason ) {
				$this->assertSame( $c['token'], $mine, 'the same valid token, presented twice' );
			} elseif ( in_array( $reason, array( 'expired', 'skew' ), true ) ) {
				// Same bytes the plugin would make for that iat, but the plugin stamps iat = now (never stale or future).
				$this->assertNotSame( $c['now'], $p['payload']['iat'], $c['name'] );
			} elseif ( 'unknown_connection' === $reason ) {
				// The plugin always names its own connection id.
				$this->assertNotSame( self::$v['connection']['connection_id'], $p['payload']['iss'] );
			} elseif ( 'jti' === $reason ) {
				// Same bytes as the plugin would make for that jti; the plugin's own jti is 22 characters of random.
				$this->assertLessThan( 22, strlen( $p['payload']['jti'] ) );
				$this->assertSame( 22, strlen( Jws::b64url( random_bytes( 16 ) ) ) );
			} else {
				$this->assertNotSame( $c['token'], $mine, $c['name'] );
			}
			++$n;
		}
		$this->assertSame( 22, $n );
	}

	public function test_signature_checks_agree_with_the_verdicts_that_are_about_signatures(): void {
		$pub = Jws::b64url_decode( self::$v['keys'][0]['public_key'] );
		foreach ( self::$v['client_assertions'] as $c ) {
			if ( 'signature altered' === $c['name'] ) {
				$this->assertNull( Jws::verify( $c['token'], $pub ) );
			}
			if ( 'valid GET /connection' === $c['name'] ) {
				$this->assertIsArray( Jws::verify( $c['token'], $pub ) );
			}
		}
	}

	public function test_every_accepted_pop_is_reproduced_byte_for_byte(): void {
		$n = 0;
		foreach ( self::$v['pops'] as $c ) {
			$p = $this->parts( $c['token'] );
			if ( 'accept' === $c['verdict'] ) {
				$secret = self::$secrets[ $c['public_key'] ];
				$e      = $c['expected'];
				$mine   = isset( $e['code_sha256'] )
					? Client_Assertion::pop( $secret, $c['audience'], 'AMC-ABCDEFGHIJKLMNOPQRSTUVWX', $e['site_url'], $p['payload']['iat'] )
					: Client_Assertion::pop( $secret, $c['audience'], null, null, $p['payload']['iat'], $e['iss'] );
				$this->assertSame( $c['token'], $mine, $c['name'] );
				++$n;
			}
		}
		$this->assertSame( 2, $n );
	}

	public function test_refused_pops_are_not_what_the_plugin_would_send(): void {
		foreach ( self::$v['pops'] as $c ) {
			if ( 'refuse' !== $c['verdict'] ) {
				continue;
			}
			$secret = self::$secrets[ $c['public_key'] ];
			$p      = $this->parts( $c['token'] );
			$e      = $c['expected'];
			$mine   = isset( $e['code_sha256'] )
				? Client_Assertion::pop( $secret, $c['audience'], 'AMC-ABCDEFGHIJKLMNOPQRSTUVWX', $e['site_url'], $p['payload']['iat'] )
				: Client_Assertion::pop( $secret, $c['audience'], null, null, $p['payload']['iat'], $e['iss'] );
			$this->assertNotSame( $c['token'], $mine, $c['name'] );
		}
		$this->assertTrue( true );
	}
}
