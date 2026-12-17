<?php
/**
 * Talks to CiviCRM in the same WordPress: detect it, install and enable our webhook extension,
 * point it at Amalfi, and read sync health. Uses CiviCRM APIv4 for reads and APIv3 for extension refresh and install (APIv4 has no such actions in 6.21); no direct
 * database access.
 *
 * @package AmalfiConnect
 */

namespace AmalfiConnect;

defined( 'ABSPATH' ) || defined( 'AMALFI_CONNECT_TESTS' ) || exit;

final class Civi_Sync {

	const EXT_KEY = 'org.amalfination.webhook';

	private Civi_ApiInterface $api;

	public function __construct( ?Civi_ApiInterface $api = null ) {
		$this->api = $api ?? new Wp_Civi_Api();
	}

	/** Is CiviCRM present and loadable in this WordPress? */
	public function available(): bool {
		return $this->api->ready();
	}

	/**
	 * @return string 'missing' (not in the extensions folder), 'uninstalled', 'installed', 'disabled', or 'unknown'.
	 *
	 * Reads with APIv4 Extension.get. A refresh (APIv3) is tried only to find an extension copied
	 * in since CiviCRM last scanned; the status never depends on the refresh succeeding.
	 */
	public function extension_status(): string {
		try {
			$status = $this->find_status();
			if ( null !== $status ) {
				return $status;
			}
			try {
				$this->api->v3( 'Extension', 'refresh', array( 'local' => true, 'remote' => false ) );
			} catch ( \Throwable $e ) {
				unset( $e ); // Not fatal: report what the first read saw.
			}
			return $this->find_status() ?? 'missing';
		} catch ( \Throwable $e ) {
			return 'unknown';
		}
	}

	private function find_status(): ?string {
		$rows = $this->api->v4(
			'Extension',
			'get',
			array(
				'where' => array( array( 'key', '=', self::EXT_KEY ) ),
			)
		);
		foreach ( $rows as $row ) {
			return (string) ( $row['status'] ?? 'unknown' );
		}
		return null;
	}

	/** Folder CiviCRM scans for extensions, or '' if it is not set or not writable. */
	public function extensions_dir(): string {
		try {
			$dir = (string) \CRM_Core_Config::singleton()->extensionsDir;
		} catch ( \Throwable $e ) {
			return '';
		}
		return ( '' !== $dir && is_dir( $dir ) && wp_is_writable( $dir ) ) ? rtrim( $dir, '/\\' ) : '';
	}

	/** Where this plugin carries a copy of the extension (filled by bin/bundle-extension.sh). */
	public function bundled_dir(): string {
		return AMALFI_CONNECT_DIR . 'bundled/' . self::EXT_KEY;
	}

	/**
	 * Install and enable the extension. Returns a message the admin can act on.
	 *
	 * @return array{ok:bool,message:string}
	 */
	public function install_extension(): array {
		if ( ! $this->available() ) {
			return array(
				'ok'      => false,
				'message' => 'CiviCRM is not active on this site.',
			);
		}
		$status = $this->extension_status();
		if ( 'installed' === $status ) {
			return array(
				'ok'      => true,
				'message' => 'The Amalfi webhook extension is already installed.',
			);
		}
		if ( 'missing' === $status ) {
			$copied = $this->copy_bundled();
			if ( ! $copied['ok'] ) {
				return $copied;
			}
		}
		try {
			try {
				$this->api->v3( 'Extension', 'refresh', array( 'local' => true, 'remote' => false ) );
			} catch ( \Throwable $e ) {
				unset( $e ); // Install is still worth trying; it reports its own failure.
			}
			$this->api->v3( 'Extension', 'install', array( 'keys' => self::EXT_KEY ) );
		} catch ( \Throwable $e ) {
			return array(
				'ok'      => false,
				'message' => 'CiviCRM refused to install the extension. In CiviCRM open Administer > System Settings > Extensions, click Refresh, then Install "Amalfination Webhook Sender".',
			);
		}
		$ok = 'installed' === $this->extension_status();
		return array(
			'ok'      => $ok,
			'message' => $ok ? 'Extension installed.' : 'CiviCRM accepted the install but the extension does not show as installed. Check CiviCRM > Administer > System Settings > Extensions.',
		);
	}

	/** @return array{ok:bool,message:string} */
	private function copy_bundled(): array {
		$src = $this->bundled_dir();
		$dst = $this->extensions_dir();
		if ( ! is_dir( $src ) ) {
			return array(
				'ok'      => false,
				'message' => 'This copy of the plugin does not include the extension. Download org.amalfination.webhook, put the folder in the CiviCRM extensions directory, then press Install again.',
			);
		}
		if ( '' === $dst ) {
			return array(
				'ok'      => false,
				'message' => 'The CiviCRM extensions directory is not set or not writable. Put the folder org.amalfination.webhook there by hand (see the README), then press Install again.',
			);
		}
		require_once ABSPATH . 'wp-admin/includes/file.php';
		if ( ! WP_Filesystem() ) {
			return array(
				'ok'      => false,
				'message' => 'WordPress could not get direct file access to copy the extension. Copy it by hand (see the README).',
			);
		}
		global $wp_filesystem;
		$result = copy_dir( $src, $dst . '/' . self::EXT_KEY );
		if ( is_wp_error( $result ) ) {
			return array(
				'ok'      => false,
				'message' => 'Copying the extension failed. Copy it by hand (see the README).',
			);
		}
		return array(
			'ok'      => true,
			'message' => 'Extension copied.',
		);
	}

	/**
	 * Point the installed extension at Amalfi and switch it on. The secret is passed in memory and
	 * stored by the extension (encrypted with CiviCRM's credential key when the site has one).
	 *
	 * @return array{ok:bool,message:string}
	 */
	public function configure( string $webhook_url, string $secret ): array {
		if ( ! class_exists( '\Civi\AmalfiWebhook\Settings' ) ) {
			return array(
				'ok'      => false,
				'message' => 'The webhook extension is not loaded yet.',
			);
		}
		if ( strlen( $secret ) < 32 ) {
			return array(
				'ok'      => false,
				'message' => 'No usable webhook secret was provided (the extension needs at least 32 characters).',
			);
		}
		try {
			\Civi\AmalfiWebhook\Settings::saveSecret( $secret );
			\Civi::settings()->set( \Civi\AmalfiWebhook\Settings::URL, $webhook_url );
			\Civi::settings()->set( \Civi\AmalfiWebhook\Settings::ENABLED, true );
			\Civi\AmalfiWebhook\Settings::flush();
		} catch ( \Throwable $e ) {
			return array(
				'ok'      => false,
				'message' => 'Could not save the extension settings.',
			);
		}
		return array(
			'ok'      => true,
			'message' => 'Sync switched on.',
		);
	}

	/**
	 * Sync health from what the extension and CiviCRM record. The extension does not keep a
	 * "last successful delivery" time (sent rows leave the queue), so this reports the scheduled
	 * job's last run and the queue counts. See README, "Known gaps".
	 *
	 * @return array{pending:?int,failed:?int,job_last_run:?string}
	 */
	public function health(): array {
		$out = array(
			'pending'      => null,
			'failed'       => null,
			'job_last_run' => null,
		);
		try {
			$out['pending'] = count( $this->api->v4( 'AmalfiWebhook', 'getQueue', array( 'status' => 'pending' ) ) );
			$out['failed']  = count( $this->api->v4( 'AmalfiWebhook', 'getQueue', array( 'status' => 'failed' ) ) );
			$jobs           = $this->api->v4(
				'Job',
				'get',
				array(
					'select' => array( 'last_run' ),
					'where'  => array( array( 'api_entity', '=', 'Job' ), array( 'api_action', '=', 'amalfi_webhook_send' ) ),
				)
			);
			foreach ( $jobs as $job ) {
				$out['job_last_run'] = isset( $job['last_run'] ) ? (string) $job['last_run'] : null;
			}
		} catch ( \Throwable $e ) {
			// Leave the unknowns as null; the panel says "unknown".
			unset( $e );
		}
		return $out;
	}
}
