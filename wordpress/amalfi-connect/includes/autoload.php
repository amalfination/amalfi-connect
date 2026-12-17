<?php
/**
 * Tiny PSR-4 style autoloader: AmalfiConnect\Foo_Bar maps to includes/class-foo-bar.php,
 * AmalfiConnect\FooInterface maps to includes/interface-foo-interface.php.
 *
 * @package AmalfiConnect
 */

spl_autoload_register(
	static function ( $class ) {
		$prefix = 'AmalfiConnect\\';
		if ( 0 !== strpos( $class, $prefix ) ) {
			return;
		}
		$name = substr( $class, strlen( $prefix ) );
		$kind = ( substr( $name, -9 ) === 'Interface' ) ? 'interface' : 'class';
		if ( 'interface' === $kind ) {
			$name = substr( $name, 0, -9 ) . '_Interface';
		}
		$slug = strtolower( str_replace( '_', '-', $name ) );
		$file = __DIR__ . '/' . $kind . '-' . $slug . '.php';
		if ( is_readable( $file ) ) {
			require_once $file;
		}
	}
);
