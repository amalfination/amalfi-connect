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

	public function job_last_run_epoch( string $api_entity, string $api_action ): ?int {
		try {
			$v = \CRM_Core_DAO::singleValueQuery(
				'SELECT UNIX_TIMESTAMP(last_run) FROM civicrm_job WHERE api_entity = %1 AND api_action = %2 ORDER BY id LIMIT 1',
				array(
					1 => array( $api_entity, 'String' ),
					2 => array( $api_action, 'String' ),
				)
			);
		} catch ( \Throwable $e ) {
			return null;
		}
		return ( null !== $v && is_numeric( $v ) && (int) $v > 0 ) ? (int) $v : null;
	}

	public function v3( string $entity, string $action, array $params = array() ): array {
		return (array) civicrm_api3( $entity, $action, $params );
	}
}
