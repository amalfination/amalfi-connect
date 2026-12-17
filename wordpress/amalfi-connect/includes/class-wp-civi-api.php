<?php
/**
 * The real CiviCRM API calls, from inside WordPress.
 *
 * @package AmalfiConnect
 */

namespace AmalfiConnect;

defined( 'ABSPATH' ) || exit;

final class Wp_Civi_Api implements Civi_ApiInterface {

	public function ready(): bool {
		if ( ! function_exists( 'civicrm_initialize' ) ) {
			return false;
		}
		try {
			return (bool) civicrm_initialize() && function_exists( 'civicrm_api4' ) && function_exists( 'civicrm_api3' );
		} catch ( \Throwable $e ) {
			return false;
		}
	}

	public function v4( string $entity, string $action, array $params = array() ): array {
		return (array) civicrm_api4( $entity, $action, $params )->getArrayCopy();
	}

	public function v3( string $entity, string $action, array $params = array() ): array {
		return (array) civicrm_api3( $entity, $action, $params );
	}
}
