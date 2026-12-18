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
	private ?string $bundled_override;
	private ?string $extensions_override;

	/** The two directory overrides exist for tests; production reads them from the plugin and CiviCRM. */
	public function __construct( ?Civi_ApiInterface $api = null, ?string $bundled_dir = null, ?string $extensions_dir = null ) {
		$this->api                 = $api ?? new Wp_Civi_Api();
		$this->bundled_override    = $bundled_dir;
		$this->extensions_override = $extensions_dir;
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
		$row = $this->find_row();
		return null === $row ? null : (string) ( $row['status'] ?? 'unknown' );
	}

	/** @return array<string,mixed>|null The Extension.get row for our extension, if CiviCRM knows it. */
	private function find_row(): ?array {
		$rows = $this->api->v4(
			'Extension',
			'get',
			array(
				'where' => array( array( 'key', '=', self::EXT_KEY ) ),
			)
		);
		foreach ( $rows as $row ) {
			return $row;
		}
		return null;
	}

	/** The version in the plugin's bundled copy (its info.xml), or '' if there is no readable copy. */
	public function bundled_version(): string {
		$file = $this->bundled_dir() . '/info.xml';
		if ( ! is_readable( $file ) ) {
			return '';
		}
		$prev = libxml_use_internal_errors( true );
		$xml  = simplexml_load_string( (string) file_get_contents( $file ) );
		libxml_clear_errors();
		libxml_use_internal_errors( $prev );
		return ( false !== $xml && isset( $xml->version ) ) ? trim( (string) $xml->version ) : '';
	}

	/** Folder CiviCRM scans for extensions, or '' if it is not set or not writable. */
	public function extensions_dir(): string {
		if ( null !== $this->extensions_override ) {
			return rtrim( $this->extensions_override, '/\\' );
		}
		try {
			$dir = (string) \CRM_Core_Config::singleton()->extensionsDir;
		} catch ( \Throwable $e ) {
			return '';
		}
		return ( '' !== $dir && is_dir( $dir ) && wp_is_writable( $dir ) ) ? rtrim( $dir, '/\\' ) : '';
	}

	/** Where this plugin carries a copy of the extension (filled by bin/bundle-extension.sh). */
	public function bundled_dir(): string {
		if ( null !== $this->bundled_override ) {
			return rtrim( $this->bundled_override, '/\\' );
		}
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
			return $this->upgrade_if_newer();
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

	/**
	 * The extension is installed: if the bundled copy is a newer version, replace the files and run
	 * CiviCRM's upgrade. Same or older (or no bundled copy to compare) leaves it alone.
	 *
	 * @return array{ok:bool,message:string}
	 */
	private function upgrade_if_newer(): array {
		$installed = '';
		try {
			$row       = $this->find_row();
			$installed = (string) ( $row['version'] ?? '' );
		} catch ( \Throwable $e ) {
			unset( $e );
		}
		$bundled = $this->bundled_version();
		if ( '' === $bundled || '' === $installed || version_compare( $bundled, $installed, '<=' ) ) {
			return array(
				'ok'      => true,
				'message' => 'The Amalfi webhook extension is already installed' . ( '' !== $installed ? ' (version ' . $installed . ').' : '.' ),
			);
		}
		$dst = $this->extensions_dir();
		if ( '' === $dst ) {
			return array(
				'ok'      => false,
				'message' => 'A newer version of the extension (' . $bundled . ') is bundled, but the CiviCRM extensions directory is not set or not writable. Copy the folder org.amalfination.webhook there by hand, then in CiviCRM click Refresh and Upgrade.',
			);
		}
		$live = $dst . '/' . self::EXT_KEY;
		$swap = $this->replace_extension_files( $this->bundled_dir(), $live );
		if ( null !== $swap ) {
			return array(
				'ok'      => false,
				'message' => self::failed_upgrade_message( $swap, $live ),
			);
		}
		try {
			$this->api->v3( 'Extension', 'refresh', array( 'local' => true, 'remote' => false ) );
			$this->api->v3( 'Extension', 'upgrade', array() );
		} catch ( \Throwable $e ) {
			return array(
				'ok'      => false,
				'message' => 'The new files (version ' . $bundled . ') are in place but CiviCRM would not finish the upgrade. In CiviCRM open Administer > System Settings > Extensions, click Refresh, then Upgrade.',
			);
		}
		return array(
			'ok'      => true,
			'message' => 'Extension upgraded from ' . $installed . ' to ' . $bundled . '.',
		);
	}

	/**
	 * What to tell the admin after a failed swap. It describes what is actually on disk, not what
	 * should be, because putting the old copy back can itself fail.
	 */
	public static function failed_upgrade_message( string $reason, string $live ): string {
		if ( is_dir( $live ) ) {
			return 'Upgrading the extension failed (' . $reason . '); the installed copy was left as it was.';
		}
		return 'Upgrading the extension failed (' . $reason . ') and the installed copy is NOT in place: CiviCRM cannot use the extension until it is. '
			. ( is_dir( $live . '.amalfi-old' )
				? 'It is saved as ' . self::EXT_KEY . '.amalfi-old in the CiviCRM extensions folder. Press Install again to put it back, or rename that folder to ' . self::EXT_KEY . ' by hand.'
				: 'Copy the folder ' . self::EXT_KEY . ' into the CiviCRM extensions folder by hand, then in CiviCRM click Refresh.' );
	}

	/**
	 * Replace a live extension folder without ever leaving it half-written: copy the new files to a
	 * sibling folder, rename the live one aside, rename the new one into place, and put the old one
	 * back if that last rename fails. A request that reads the extension mid-swap sees either the
	 * whole old copy or the whole new one (the two renames are one instant apart).
	 *
	 * @return string|null null on success, else a short reason (the live folder is untouched).
	 */
	public function replace_extension_files( string $src, string $live ): ?string {
		$new = $live . '.amalfi-new';
		$old = $live . '.amalfi-old';
		// An earlier swap that died between its two renames leaves the old copy as the ONLY copy:
		// put it back before anything else, never delete it.
		if ( ! file_exists( $live ) && is_dir( $old ) && ! @rename( $old, $live ) ) { // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
			return 'an earlier upgrade was interrupted and its saved copy could not be restored';
		}
		foreach ( array( $new, $old ) as $leftover ) {
			if ( file_exists( $leftover ) && ! self::remove_tree( $leftover ) ) {
				return 'could not clear a leftover folder';
			}
		}
		if ( ! self::copy_tree( $src, $new ) ) {
			self::remove_tree( $new );
			return 'could not copy the new files';
		}
		if ( is_dir( $live ) && ! @rename( $live, $old ) ) { // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- failure is handled just below.
			self::remove_tree( $new );
			return 'could not move the installed copy aside';
		}
		if ( ! @rename( $new, $live ) ) { // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
			$restored = ! is_dir( $old ) || @rename( $old, $live ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
			self::remove_tree( $new );
			return $restored ? 'could not move the new files into place' : 'could not move the new files into place, nor put the installed copy back';
		}
		self::remove_tree( $old );
		return null;
	}

	private static function copy_tree( string $from, string $to ): bool {
		if ( ! is_dir( $from ) || ( ! is_dir( $to ) && ! mkdir( $to, 0755, true ) ) ) {
			return false;
		}
		foreach ( (array) scandir( $from ) as $name ) {
			if ( '.' === $name || '..' === $name ) {
				continue;
			}
			$a = $from . '/' . $name;
			$b = $to . '/' . $name;
			if ( is_dir( $a ) ? ! self::copy_tree( $a, $b ) : ! copy( $a, $b ) ) {
				return false;
			}
		}
		return true;
	}

	private static function remove_tree( string $path ): bool {
		if ( is_dir( $path ) && ! is_link( $path ) ) {
			foreach ( (array) scandir( $path ) as $name ) {
				if ( '.' !== $name && '..' !== $name ) {
					self::remove_tree( $path . '/' . $name );
				}
			}
			return @rmdir( $path ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
		}
		return ! file_exists( $path ) || @unlink( $path ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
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
		// First of all, and before anything is written: never take over a CiviCRM that already sends
		// to another Amalfi campaign (the extension has ONE target and queues every contact).
		if ( $this->available() ) {
			$refusal = $this->refusal_for( $webhook_url );
			if ( null !== $refusal ) {
				return array(
					'ok'      => false,
					'message' => $refusal,
				);
			}
		}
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
	 * The extension's current target as stored in CiviCRM, read through the settings API.
	 *
	 * @return array{url:string,enabled:bool} Throws if CiviCRM cannot be read.
	 */
	public function current_target(): array {
		$rows = $this->api->v4(
			'Setting',
			'get',
			array(
				'select'           => array( 'amalfiwebhook_url', 'amalfiwebhook_enabled' ),
				'checkPermissions' => false,
			)
		);
		$out  = array(
			'url'     => '',
			'enabled' => false,
		);
		foreach ( $rows as $row ) {
			if ( 'amalfiwebhook_url' === ( $row['name'] ?? '' ) ) {
				$out['url'] = trim( (string) ( $row['value'] ?? '' ) );
			} elseif ( 'amalfiwebhook_enabled' === ( $row['name'] ?? '' ) ) {
				$out['enabled'] = ! empty( $row['value'] );
			}
		}
		return $out;
	}

	/**
	 * Split a webhook address into host (with any port, lower case) and campaign id (last path
	 * segment after /civicrm/cib/). Null when it does not have that shape.
	 *
	 * @return array{host:string,id:string}|null
	 */
	public static function parse_target( string $url ): ?array {
		$parts = parse_url( trim( $url ) );
		if ( ! is_array( $parts ) || empty( $parts['host'] ) || empty( $parts['path'] ) ) {
			return null;
		}
		if ( 1 !== preg_match( '#/civicrm/cib/([^/]+)/?$#', (string) $parts['path'], $m ) ) {
			return null;
		}
		$host = strtolower( (string) $parts['host'] ) . ( isset( $parts['port'] ) ? ':' . $parts['port'] : '' );
		return array(
			'host' => $host,
			'id'   => strtolower( $m[1] ),
		);
	}

	/** One line for the status page: where this CiviCRM sends now, or null when nothing is set or it cannot be read. */
	public function describe_target(): ?string {
		try {
			$t = $this->current_target();
		} catch ( \Throwable $e ) {
			return null;
		}
		if ( '' === $t['url'] ) {
			return null;
		}
		$p = self::parse_target( $t['url'] );
		return ( null === $p ? 'an address that is not an Amalfi campaign webhook' : 'campaign ' . $p['id'] . ' at ' . $p['host'] ) . ( $t['enabled'] ? '' : ' (switched off)' );
	}

	/**
	 * Why this CiviCRM may not be pointed at $webhook_url, or null if it may. A target that is
	 * already set (enabled or not) and is a different Amalfi host or campaign, cannot be read, or
	 * cannot be understood, blocks the change: fail safe. The same host and campaign, or nothing
	 * set, is fine. Never includes the secret.
	 */
	/**
	 * True only when the extension's current target is exactly this webhook address's campaign
	 * (same host and campaign id). Used before switching sending off on uninstall: on a CiviCRM
	 * shared with another site, the sending may belong to that site, so it is left alone. Any doubt
	 * (unreadable, empty, unparseable) answers false.
	 */
	public function targets( string $webhook_url ): bool {
		try {
			$cur = $this->current_target();
		} catch ( \Throwable $e ) {
			return false;
		}
		$have = self::parse_target( $cur['url'] );
		$want = self::parse_target( $webhook_url );
		return null !== $have && null !== $want && $have === $want;
	}

	public function refusal_for( string $webhook_url ): ?string {
		$fix = 'Sharing one CiviCRM between campaigns is not supported: the extension has a single target and queues every contact. A CiviCRM administrator must clear the target in CiviCRM (Administer > System Settings > Amalfination Webhook) first, and only if that other campaign is truly gone.';
		try {
			$cur = $this->current_target();
		} catch ( \Throwable $e ) {
			return 'Could not read which Amalfi campaign this CiviCRM already sends to, so sync was not set up. ' . $fix;
		}
		if ( '' === $cur['url'] ) {
			return null;
		}
		$have = self::parse_target( $cur['url'] );
		$want = self::parse_target( $webhook_url );
		if ( null === $have ) {
			return 'This CiviCRM already has a webhook target that is not an Amalfi campaign address, so sync was not set up. ' . $fix;
		}
		if ( null !== $want && $have === $want ) {
			return null;
		}
		return 'This CiviCRM already sends to another Amalfi campaign (' . $have['id'] . ' at ' . $have['host'] . '), so sync was not set up. ' . $fix;
	}

	/**
	 * Switch the extension's sending off and forget the stored secret, through CiviCRM's settings
	 * API (so it works whether or not the extension's classes are loaded in this request). Used when
	 * the admin disconnects and chooses to stop sync, and on uninstall. The extension stays installed.
	 *
	 * @return array{ok:bool,message:string}
	 */
	public function stop_sending(): array {
		if ( ! $this->available() ) {
			return array(
				'ok'      => false,
				'message' => 'CiviCRM is not active on this site, so the extension could not be switched off here.',
			);
		}
		try {
			$this->api->v4(
				'Setting',
				'set',
				array(
					'values'           => array(
						'amalfiwebhook_enabled' => false,
						'amalfiwebhook_secret'  => '',
					),
					// No CiviCRM user is signed in when this runs from uninstall or a bare CLI. The callers
					// are already gated by WordPress (capability and nonce, or its uninstall flow).
					'checkPermissions' => false,
				)
			);
		} catch ( \Throwable $e ) {
			return array(
				'ok'      => false,
				'message' => 'Could not switch the CiviCRM extension off. In CiviCRM open Administer > System Settings > Amalfination Webhook and untick the enable box, or uninstall the extension.',
			);
		}
		return array(
			'ok'      => true,
			'message' => 'The CiviCRM extension was switched off and its secret removed.',
		);
	}

	/** Show an instant (epoch seconds) in the given zone, with the zone named. */
	public static function local_time( int $epoch, \DateTimeZone $zone ): string {
		return ( new \DateTimeImmutable( '@' . $epoch ) )->setTimezone( $zone )->format( 'Y-m-d H:i:s T (P)' );
	}

	/**
	 * Sync health from what the extension and CiviCRM record. The extension does not keep a
	 * "last successful delivery" time (sent rows leave the queue), so this reports the scheduled
	 * job's last run and the queue counts. See README, "Known gaps".
	 *
	 * job_last_run_epoch is the unambiguous instant; job_last_run is zone-less text in the database
	 * connection's own zone, kept only as a fallback.
	 *
	 * @return array{pending:?int,failed:?int,job_last_run:?string,job_last_run_epoch:?int}
	 */
	public function health(): array {
		$out = array(
			'pending'      => null,
			'failed'       => null,
			'job_last_run' => null,
			'job_last_run_epoch' => null,
		);
		try {
			$out['job_last_run_epoch'] = $this->api->job_last_run_epoch( 'Job', 'amalfi_webhook_send' );
		} catch ( \Throwable $e ) {
			unset( $e ); // Fall back to the text below.
		}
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
