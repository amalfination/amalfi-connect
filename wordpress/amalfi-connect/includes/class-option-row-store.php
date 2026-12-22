<?php
/**
 * Row_StoreInterface over the current site's options: one non-autoloaded option per row, named
 * `<prefix><key>`. Each write touches only its own row, so two requests adding different users
 * never lose each other's write. Rows are listed straight from the options table. Built by cyan.
 *
 * @package AmalfiConnect
 */

namespace AmalfiConnect;

defined( 'ABSPATH' ) || exit;

final class Option_Row_Store implements Row_StoreInterface {

	private string $prefix;

	public function __construct( string $prefix ) {
		$this->prefix = $prefix;
	}

	public function all(): array {
		global $wpdb;
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT option_name, option_value FROM {$wpdb->options} WHERE option_name LIKE %s ORDER BY option_id",
				$wpdb->esc_like( $this->prefix ) . '%'
			)
		);
		$out = array();
		foreach ( (array) $rows as $r ) {
			$value = maybe_unserialize( $r->option_value );
			if ( is_array( $value ) ) {
				$out[ substr( (string) $r->option_name, strlen( $this->prefix ) ) ] = $value;
			}
		}
		return $out;
	}

	public function add( string $key, array $row ): void {
		add_option( $this->prefix . $key, $row, '', false ); // does nothing when the row exists.
	}

	public function put( string $key, array $row ): void {
		update_option( $this->prefix . $key, $row, false );
	}

	public function delete( string $key ): void {
		delete_option( $this->prefix . $key );
	}

	/** Delete every row (disconnect, uninstall). */
	public function clear(): void {
		foreach ( array_keys( $this->all() ) as $key ) {
			$this->delete( (string) $key );
		}
	}
}
