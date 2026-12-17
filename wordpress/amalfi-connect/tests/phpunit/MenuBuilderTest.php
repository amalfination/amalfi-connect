<?php
use AmalfiConnect\Menu_Builder;
use AmalfiConnect\Stub_Handoff;
use PHPUnit\Framework\TestCase;

final class MenuBuilderTest extends TestCase {

	private function features(): array {
		return array(
			array( 'key' => 'doorknocking', 'label' => 'Door knocking', 'page' => 'doorknocking' ),
			array( 'key' => 'maps', 'label' => 'Maps', 'page' => 'maps' ),
		);
	}

	public function test_nothing_unless_connection_is_active_and_features_known(): void {
		$this->assertSame( array(), Menu_Builder::items( 'pending', $this->features() ) );
		$this->assertSame( array(), Menu_Builder::items( 'revoked', $this->features() ) );
		$this->assertSame( array(), Menu_Builder::items( 'none', $this->features() ) );
		$this->assertSame( array(), Menu_Builder::items( 'active', null ) );
	}

	public function test_active_shows_the_features_in_server_order(): void {
		$this->assertSame( array( 'doorknocking', 'maps' ), array_column( Menu_Builder::items( 'active', $this->features() ), 'page' ) );
	}

	public function test_malformed_entries_are_dropped(): void {
		$bad = array(
			array( 'key' => 'a', 'label' => '', 'page' => 'a' ),
			array( 'key' => 'a', 'label' => 'A', 'page' => 'UPPER' ),
			array( 'key' => 'a', 'label' => 'A', 'page' => 'a/b' ),
			array( 'key' => 'a', 'label' => str_repeat( 'x', 81 ), 'page' => 'a' ),
			array( 'key' => 'a', 'label' => 'A' ),
			array( 'key' => 1, 'label' => 'A', 'page' => 'a' ),
			array( 'key' => 'ok', 'label' => 'Ok', 'page' => 'ok' ),
			array( 'key' => 'dup', 'label' => 'Dup', 'page' => 'ok' ),
			null,
		);
		$this->assertSame( array( 'ok' ), array_column( Menu_Builder::clean_features( $bad ), 'page' ) );
		$this->assertSame( array(), Menu_Builder::clean_features( 'nope' ) );
	}

	public function test_open_url_is_the_phase_1_link_and_escapes(): void {
		$this->assertSame( 'https://amalfination.com/wp/open?c=wpc_abc&page=maps', Menu_Builder::open_url( 'https://amalfination.com/', 'wpc_abc', 'maps' ) );
		$this->assertSame( 'https://x.test/wp/open?c=a%26b&page=m', ( new Stub_Handoff() )->url_for( 'https://x.test', 'a&b', 'm' ) );
	}
}
