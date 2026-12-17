<?php
use AmalfiConnect\Settings_Validator as V;
use PHPUnit\Framework\TestCase;

final class SettingsValidatorTest extends TestCase {
	private const ID = 'd687710d-48d9-42c4-8ff4-881a378c477f';

	public function test_base_url_normalised_and_default(): void {
		$this->assertSame( 'https://amalfination.com', V::normalise_base_url( 'https://Amalfination.com/' ) );
		$this->assertSame( V::DEFAULT_BASE_URL, V::normalise_base_url( '' ) );
		$this->assertSame( 'https://stage.example.org:8443', V::normalise_base_url( 'https://stage.example.org:8443' ) );
	}

	#[\PHPUnit\Framework\Attributes\DataProvider( 'bad_urls' )]
	public function test_bad_base_urls_are_rejected( string $url ): void {
		$this->assertNull( V::normalise_base_url( $url ) );
	}

	public static function bad_urls(): array {
		return array(
			array( 'http://amalfination.com' ),
			array( 'https://u:p@amalfination.com' ),
			array( 'https://amalfination.com/path' ),
			array( 'https://amalfination.com?x=1' ),
			array( 'javascript:alert(1)' ),
			array( 'amalfination.com' ),
		);
	}

	public function test_connection_codes(): void {
		$this->assertTrue( V::is_connection_code( ' amc-abcdefghijklmnopqrstuvwx ' ) );
		$this->assertTrue( V::is_connection_code( 'AMC-234567234567234567234567' ) );
		$this->assertFalse( V::is_connection_code( 'AMC-ABCDEFGHIJKLMNOPQRSTUVW' ) );
		$this->assertFalse( V::is_connection_code( 'AMC-ABCDEFGHIJKLMNOPQRSTUVW1' ), '1 is not base32' );
		$this->assertFalse( V::is_connection_code( 'XYZ-ABCDEFGHIJKLMNOPQRSTUVWX' ) );
		$this->assertFalse( V::is_connection_code( '' ) );
	}

	public function test_webhook_url(): void {
		$this->assertSame( 'https://amalfination.com/api/v1/webhooks/civicrm/cib/' . self::ID, V::webhook_url( 'https://amalfination.com', self::ID ) );
		$this->assertSame( '', V::webhook_url( 'https://amalfination.com', 'not-an-id' ) );
		$this->assertSame( '', V::webhook_url( '', self::ID ) );
	}
}
