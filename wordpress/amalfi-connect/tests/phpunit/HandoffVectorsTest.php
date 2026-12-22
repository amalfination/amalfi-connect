<?php
use AmalfiConnect\Handoff_Assertion;
use AmalfiConnect\Jws;
use PHPUnit\Framework\TestCase;

/**
 * Phase 2: the server's hand-off vectors (tests/fixtures/a110_wordpress_vectors.json, "handoff" and
 * "handoffs", copied unchanged from Amalfination). Every token Amalfination ACCEPTS must be the
 * exact bytes Handoff_Assertion makes from the same inputs; every token it REFUSES must be one the
 * plugin can never make. Built by cyan.
 */
final class HandoffVectorsTest extends TestCase {

	private static array $v;
	/** @var array<string,array{secret:string,connection_id:string,site:string}> kid => what the plugin holds */
	private static array $by_kid = array();

	public static function setUpBeforeClass(): void {
		self::$v = json_decode( (string) file_get_contents( __DIR__ . '/../fixtures/a110_wordpress_vectors.json' ), true );
		$seeds   = array();
		foreach ( self::$v['keys'] as $k ) {
			$seeds[ $k['kid'] ] = $k['seed_b64url'];
		}
		foreach ( self::$v['handoff']['connections'] as $c ) {
			foreach ( $c['kids'] as $kid ) {
				$seed                 = $seeds[ $kid ] ?? $c['seed_b64url'];
				self::$by_kid[ $kid ] = array(
					'secret'        => sodium_crypto_sign_secretkey( sodium_crypto_sign_seed_keypair( Jws::b64url_decode( $seed ) ) ),
					'connection_id' => $c['connection_id'],
					'site'          => $c['site_url'],
				);
			}
		}
	}

	private function parts( string $token ): array {
		$p = explode( '.', $token );
		return array(
			'header'  => 3 === count( $p ) ? json_decode( (string) Jws::b64url_decode( $p[0] ), true ) : null,
			'payload' => 3 === count( $p ) ? json_decode( (string) Jws::b64url_decode( $p[1] ), true ) : null,
		);
	}

	public function test_the_contract_matches_the_servers(): void {
		$h = self::$v['handoff'];
		$this->assertSame( 'amalfi-handoff+jwt', Jws::TYP_HANDOFF );
		$this->assertSame( $h['audience'], Handoff_Assertion::audience( self::$v['base'] ) );
		$this->assertSame( $h['audience'], Handoff_Assertion::audience( self::$v['base'] . '/' ) );
		$this->assertSame( self::$v['rules']['max_lifetime_seconds'] >= Handoff_Assertion::LIFETIME, true );

		$with_login = Handoff_Assertion::payload( 'wpc_x', self::$v['base'], 42, 'doorknocking', 'https://campaign.example.org', 'jane', 1765000000, str_repeat( 'a', 22 ) );
		$this->assertSame( array_merge( $h['required_claims'], $h['optional_claims'] ), array_keys( $with_login ), 'exactly the contract, in the server\'s order' );
		foreach ( $h['refused_claims'] as $pii ) {
			$this->assertArrayNotHasKey( $pii, $with_login, 'no personal data in the token' );
		}
		$this->assertSame( '42', $with_login['sub'] );
		$this->assertSame( 60, $with_login['exp'] - $with_login['iat'] );

		$without = Handoff_Assertion::payload( 'wpc_x', self::$v['base'], 7, 'events', 'https://campaign.example.org', '', 1765000000, str_repeat( 'a', 22 ) );
		$this->assertSame( $h['required_claims'], array_keys( $without ) );
	}

	public function test_every_accepted_handoff_is_reproduced_byte_for_byte(): void {
		$n = 0;
		foreach ( self::$v['handoffs'] as $c ) {
			if ( 'accept' !== $c['verdict'] ) {
				continue;
			}
			$p    = $this->parts( $c['token'] );
			$kid  = $p['header']['kid'];
			$own  = self::$by_kid[ $kid ];
			$mine = Handoff_Assertion::token(
				$kid,
				$own['secret'],
				$p['payload']['iss'],
				self::$v['base'],
				(int) $p['payload']['sub'],
				$p['payload']['page'],
				$p['payload']['wp_site'],
				$p['payload']['wp_login'] ?? '',
				$p['payload']['iat'],
				$p['payload']['jti']
			);
			$this->assertSame( $c['token'], $mine, $c['name'] );
			$this->assertSame( $own['connection_id'], $p['payload']['iss'], 'an accepted token names the connection that owns its key' );
			$this->assertSame( $c['expect']['wp_user_id'], $p['payload']['sub'] );
			++$n;
		}
		$this->assertSame( 4, $n );
	}

	/**
	 * Rebuild each refused token from its own inputs AS THE PLUGIN WOULD: its own connection id
	 * and site for the key, its own header, iat = now, exp = iat + 60, a 22-character jti, and only
	 * a user id and page key the plugin can hold. A refused token must not come out, except where
	 * noted (the same valid token presented twice; a valid token presented late).
	 */
	public function test_refused_handoffs_are_never_what_the_plugin_would_send(): void {
		$n       = 0;
		$reasons = array();
		foreach ( self::$v['handoffs'] as $c ) {
			if ( 'refuse' !== $c['verdict'] ) {
				continue;
			}
			++$n;
			$reasons[ $c['reason'] ] = true;
			$p                       = $this->parts( $c['token'] );
			$kid                     = $p['header']['kid'] ?? '';
			$this->assertArrayHasKey( $kid, self::$by_kid, $c['name'] );
			$own   = self::$by_kid[ $kid ];
			$claim = $p['payload'];
			$sub   = $claim['sub'] ?? null;
			if ( 'sub' === $c['reason'] ) {
				// The plugin's sub is (string) of a positive int: never missing, a number, "42a", "042" or "0".
				$this->assertFalse( is_string( $sub ) && (string) (int) $sub === $sub && (int) $sub > 0, $c['name'] );
				continue;
			}
			if ( 'jti' === $c['reason'] ) {
				$this->assertLessThan( 22, strlen( $claim['jti'] ) );
				$this->assertSame( 22, strlen( Jws::b64url( random_bytes( 16 ) ) ) );
				continue;
			}
			if ( 'page' === $c['reason'] && 1 !== preg_match( \AmalfiConnect\Menu_Builder::PAGE_KEY, $claim['page'] ) ) {
				try {
					Handoff_Assertion::payload( $own['connection_id'], self::$v['base'], 42, $claim['page'], $own['site'], '', 1, str_repeat( 'a', 22 ) );
					$this->fail( 'a page that is not a key must not be signed: ' . $c['name'] );
				} catch ( \InvalidArgumentException $e ) {
					$this->assertSame( 'page', $e->getMessage() );
				}
				continue;
			}
			$mine = Handoff_Assertion::token( $kid, $own['secret'], $own['connection_id'], self::$v['base'], (int) $sub, $claim['page'], $own['site'], (string) ( $claim['wp_login'] ?? '' ), (int) $claim['iat'], (string) $claim['jti'] );
			switch ( $c['reason'] ) {
				case 'replayed':
					$this->assertSame( $c['token'], $mine, 'the same valid token, presented twice' );
					break;
				case 'expired':
					// Same bytes; the plugin stamps iat = now and the browser posts it at once.
					$this->assertSame( $c['token'], $mine );
					$this->assertGreaterThan( 60, $c['now'] - $claim['iat'] );
					break;
				case 'page':
					// A well-formed key Amalfi does not know ("settings"). The plugin signs only pages
					// Amalfi itself listed in /features (HandoffHandlerTest: page not offered = 404).
					$this->assertSame( $c['token'], $mine );
					break;
				default:
					$this->assertNotSame( $c['token'], $mine, $c['name'] . ' (' . $c['reason'] . ')' );
			}
		}
		$this->assertSame( 29, $n, 'a new refused vector needs a decision here' );
		foreach ( array( 'personal_data', 'claims', 'wp_login', 'typ', 'aud', 'times', 'skew', 'header', 'alg', 'signature', 'wp_site', 'unknown_kid', 'unknown_connection' ) as $r ) {
			$this->assertArrayHasKey( $r, $reasons, "the fixture still covers $r" );
		}
	}

	public function test_wp_login_the_server_would_refuse_is_left_out_not_sent(): void {
		$this->assertSame( 'jane', Handoff_Assertion::clean_login( 'jane' ) );
		$this->assertSame( str_repeat( 'j', 60 ), Handoff_Assertion::clean_login( str_repeat( 'j', 60 ) ) );
		$this->assertSame( 'zoë', Handoff_Assertion::clean_login( 'zoë' ), 'counted in characters, not bytes' );
		$this->assertSame( '', Handoff_Assertion::clean_login( str_repeat( 'j', 61 ) ) );
		$this->assertSame( '', Handoff_Assertion::clean_login( '   ' ) );
		$this->assertSame( '', Handoff_Assertion::clean_login( "ja\u{202E}ne" ), 'bidi override' );
		$this->assertSame( '', Handoff_Assertion::clean_login( "ja\u{200B}ne" ), 'zero width space' );
		$this->assertSame( '', Handoff_Assertion::clean_login( "ja\nne" ) );
		$this->assertSame( '', Handoff_Assertion::clean_login( "\xff\xfe" ), 'not UTF-8' );
		$p = Handoff_Assertion::payload( 'wpc_x', self::$v['base'], 42, 'maps', 'https://s.example', str_repeat( 'j', 61 ), 1, str_repeat( 'a', 22 ) );
		$this->assertArrayNotHasKey( 'wp_login', $p );
	}

	public function test_no_user_is_never_signed(): void {
		$this->expectException( \InvalidArgumentException::class );
		Handoff_Assertion::payload( 'wpc_x', self::$v['base'], 0, 'maps', 'https://s.example', '', 1, str_repeat( 'a', 22 ) );
	}
}
