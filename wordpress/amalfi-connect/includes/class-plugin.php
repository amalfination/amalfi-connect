<?php
/**
 * Wires the plugin into WordPress: options, admin menu, settings and status pages, actions.
 *
 * Every page and action requires `manage_options` and every form carries a nonce.
 *
 * @package AmalfiConnect
 */

namespace AmalfiConnect;

defined( 'ABSPATH' ) || exit;

final class Plugin {

	const OPTION_SETTINGS = 'amalfi_connect_settings';
	const TRANSIENT_FEAT  = 'amalfi_connect_features';
	const CAP             = 'manage_options';
	const SLUG            = 'amalfi-connect';
	const NONCE           = 'amalfi_connect_action';

	private static ?Plugin $instance = null;

	public static function instance(): Plugin {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}
		return self::$instance;
	}

	/** Activation does not call out to anyone: it only records defaults. The admin connects on purpose. */
	public static function activate(): void {
		if ( false === get_option( self::OPTION_SETTINGS, false ) ) {
			add_option( self::OPTION_SETTINGS, array( 'base_url' => Settings_Validator::DEFAULT_BASE_URL ), '', false );
		}
	}

	public function boot(): void {
		add_action( 'admin_menu', array( $this, 'register_menu' ) );
		foreach ( array( 'connect', 'refresh', 'install', 'sync', 'rotate', 'disconnect' ) as $a ) {
			add_action( 'admin_post_amalfi_connect_' . $a, array( $this, 'handle_' . $a ) );
		}
		add_action( 'admin_notices', array( $this, 'key_warnings' ) );
	}

	/* ---- collaborators ---- */

	/** The key that protects the stored private key, or null with no usable material (design 4.2). */
	public static function enc_key(): ?string {
		return Key_Store::derive_key(
			defined( 'AMALFI_KEY' ) ? (string) AMALFI_KEY : null,
			defined( 'AUTH_KEY' ) ? (string) AUTH_KEY : '',
			defined( 'SECURE_AUTH_KEY' ) ? (string) SECURE_AUTH_KEY : ''
		);
	}

	public static function manager(): Connection_Manager {
		return new Connection_Manager( new Wp_Transport(), new Option_State_Store(), self::enc_key() );
	}

	public function make_handoff(): HandoffInterface {
		/** Phase 2 (design 9.5) swaps this for the signed hand-off. */
		return apply_filters( 'amalfi_connect_handoff', new Stub_Handoff() );
	}

	/** @return array{base_url:string} */
	public function settings(): array {
		$s = get_option( self::OPTION_SETTINGS, array() );
		return array( 'base_url' => (string) ( is_array( $s ) ? ( $s['base_url'] ?? Settings_Validator::DEFAULT_BASE_URL ) : Settings_Validator::DEFAULT_BASE_URL ) );
	}

	/** @return array<int, array{key:string,label:string,page:string}> */
	private function features(): array {
		$m = self::manager();
		if ( 'active' !== $m->status() ) {
			return array();
		}
		$cached = get_transient( self::TRANSIENT_FEAT );
		if ( is_array( $cached ) ) {
			return $cached;
		}
		$r        = $m->features();
		$features = $r->ok ? (array) $r->data['features'] : array();
		set_transient( self::TRANSIENT_FEAT, $features, ( $r->ok ? 5 : 1 ) * MINUTE_IN_SECONDS );
		return $features;
	}

	/* ---- menu ---- */

	public function register_menu(): void {
		add_menu_page( 'AmalfiNation', 'AmalfiNation', self::CAP, self::SLUG, array( $this, 'render_status' ), 'dashicons-megaphone', 58 );
		add_submenu_page( self::SLUG, 'AmalfiNation status', 'Status', self::CAP, self::SLUG, array( $this, 'render_status' ) );
		add_submenu_page( self::SLUG, 'AmalfiNation settings', 'Settings', self::CAP, self::SLUG . '-settings', array( $this, 'render_settings' ) );

		$m     = self::manager();
		$items = Menu_Builder::items( $m->status(), $this->features() );
		foreach ( $items as $item ) {
			$hook = add_submenu_page( self::SLUG, $item['label'], $item['label'] . ' ↗', self::CAP, self::SLUG . '-open-' . $item['page'], '__return_null' );
			if ( $hook ) {
				$page = $item['page'];
				add_action(
					'load-' . $hook,
					function () use ( $page ) {
						$this->open_amalfi( $page );
					}
				);
			}
		}
	}

	/** Send the browser to a whole Amalfi page. The URL comes from the stored, validated connection. */
	private function open_amalfi( string $page ): void {
		$this->guard();
		$s = self::manager()->state();
		if ( empty( $s['connection_id'] ) || empty( $s['base_url'] ) || 1 !== preg_match( Menu_Builder::PAGE_KEY, $page ) ) {
			wp_die( esc_html__( 'Not connected.', 'amalfi-connect' ), 400 );
		}
		$url = $this->make_handoff()->url_for( (string) $s['base_url'], (string) $s['connection_id'], $page );
		// phpcs:ignore WordPress.Security.SafeRedirect.wp_redirect_wp_redirect -- external Amalfi host, set by an administrator and validated as https.
		wp_redirect( esc_url_raw( $url ) );
		exit;
	}

	/* ---- warnings ---- */

	public function key_warnings(): void {
		if ( ! current_user_can( self::CAP ) ) {
			return;
		}
		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
		if ( ! $screen || false === strpos( (string) $screen->id, self::SLUG ) ) {
			return;
		}
		if ( ! defined( 'AMALFI_KEY' ) ) {
			echo '<div class="notice notice-warning"><p>' . esc_html( 'AMALFI_KEY is not set in wp-config.php. The connection key is protected with this site\'s salts instead. Add a long random AMALFI_KEY (see the plugin README) so a change of salts does not break the connection.' ) . '</p></div>';
		}
		if ( ( new Civi_Sync() )->available() && ! defined( 'CIVICRM_CRED_KEYS' ) ) {
			echo '<div class="notice notice-warning"><p>' . esc_html( 'CIVICRM_CRED_KEYS is not set in civicrm.settings.php. CiviCRM will store the sync secret as plain text in its database. Add credential keys before turning sync on.' ) . '</p></div>';
		}
	}

	/* ---- pages ---- */

	public function render_status(): void {
		$this->guard();
		$m      = self::manager();
		$s      = $m->state();
		$status = $m->status();
		$civi   = new Civi_Sync();
		$notice = isset( $_GET['amalfi_notice'] ) ? sanitize_text_field( wp_unslash( $_GET['amalfi_notice'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- display only.

		echo '<div class="wrap"><h1>AmalfiNation status</h1>';
		if ( '' !== $notice ) {
			echo '<div class="notice notice-info"><p>' . esc_html( $notice ) . '</p></div>';
		}
		echo '<table class="widefat striped" style="max-width:720px"><tbody>';
		$this->row( 'Campaign', ! empty( $s['division_name'] ) ? (string) $s['division_name'] : 'Not connected' );
		$this->row( 'Amalfi address', $this->settings()['base_url'] );
		$labels = array(
			'none'    => 'Not connected',
			'pending' => 'Waiting for an Amalfi administrator to confirm',
			'active'  => 'Connected',
			'revoked' => 'Revoked in Amalfi',
		);
		$this->row( 'Connection', $labels[ $status ] ?? $status );
		if ( in_array( $status, array( 'pending', 'active' ), true ) ) {
			$this->row( 'Key words', (string) ( $s['fingerprint'] ?? '' ) );
		}
		if ( ! $civi->available() ) {
			$this->row( 'CiviCRM', 'Not found on this site. Sync needs CiviCRM in the same WordPress.' );
		} else {
			$this->row( 'CiviCRM extension', $civi->extension_status() );
			$target = $civi->describe_target();
			if ( null !== $target ) {
				$this->row( 'CiviCRM sends to', $target );
			}
			$h = $civi->health();
			$this->row( 'Sync queue', null === $h['pending'] ? 'Unknown' : sprintf( '%d waiting, %d failed', $h['pending'], $h['failed'] ) );
			$this->row( 'Sync job last ran', $this->job_time( $h ) );
		}
		$items = Menu_Builder::items( $status, $this->features() );
		$this->row( 'Menu links shown', $items ? implode( ', ', wp_list_pluck( $items, 'label' ) ) : 'None (not connected, or no features switched on)' );
		echo '</tbody></table>';
		if ( 'pending' === $status ) {
			echo '<p>An Amalfi administrator of the campaign must now confirm this website in Amalfi (Settings, WordPress connection) by <strong>typing the six key words above</strong>. Give them the words only if you expect this connection. Then press <strong>Check connection</strong>.</p>';
		}
		echo '<p>';
		if ( in_array( $status, array( 'pending', 'active' ), true ) ) {
			$this->action_form( 'amalfi_connect_refresh', 'Check connection' );
		}
		echo '<a class="button button-primary" href="' . esc_url( admin_url( 'admin.php?page=' . self::SLUG . '-settings' ) ) . '">Settings</a></p></div>';
	}

	/** @param array{job_last_run:?string,job_last_run_epoch:?int} $h */
	private function job_time( array $h ): string {
		if ( null !== $h['job_last_run_epoch'] ) {
			return Civi_Sync::local_time( $h['job_last_run_epoch'], wp_timezone() );
		}
		// Text without a zone: say so rather than guess one.
		return null !== $h['job_last_run'] ? $h['job_last_run'] . ' (server time)' : 'Unknown or never';
	}

	private function row( string $label, string $value ): void {
		echo '<tr><th scope="row" style="width:220px">' . esc_html( $label ) . '</th><td>' . esc_html( $value ) . '</td></tr>';
	}

	public function render_settings(): void {
		$this->guard();
		$m      = self::manager();
		$status = $m->status();
		$civi   = new Civi_Sync();
		$errs   = get_transient( 'amalfi_connect_errors_' . get_current_user_id() );
		delete_transient( 'amalfi_connect_errors_' . get_current_user_id() );

		echo '<div class="wrap"><h1>AmalfiNation settings</h1>';
		if ( is_array( $errs ) ) {
			foreach ( $errs as $e ) {
				echo '<div class="notice notice-error"><p>' . esc_html( (string) $e ) . '</p></div>';
			}
		}
		if ( 'none' === $status || 'revoked' === $status ) {
			echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
			echo '<input type="hidden" name="action" value="amalfi_connect_connect" />';
			wp_nonce_field( self::NONCE, '_amalfi_nonce' );
			echo '<table class="form-table" role="presentation"><tbody>';
			echo '<tr><th scope="row"><label for="amalfi-code">Connection code</label></th><td><input id="amalfi-code" name="code" type="text" autocomplete="off" class="regular-text code" placeholder="AMC-..." /><p class="description">An Amalfi administrator creates this in Amalfi (Settings, WordPress connection). It works once and expires after 15 minutes.</p></td></tr>';
			echo '<tr><th scope="row"><label for="amalfi-base">Amalfi address</label></th><td><input id="amalfi-base" name="base_url" type="url" class="regular-text code" value="' . esc_attr( $this->settings()['base_url'] ) . '" /><p class="description">Leave as is unless Amalfination told you otherwise. https only.</p></td></tr>';
			echo '</tbody></table>';
			submit_button( 'Connect to Amalfi' );
			echo '</form>';
		} else {
			echo '<p>Connected to ' . esc_html( (string) ( $m->state()['division_name'] ?? '' ) ) . '.</p>';
		}

		if ( 'active' === $status ) {
			echo '<h2>CiviCRM sync</h2>';
			if ( $civi->available() ) {
				$this->action_form( 'amalfi_connect_install', 'Install the CiviCRM extension' );
				$this->action_form( 'amalfi_connect_sync', 'Set up sync (issues a new secret)' );
			} else {
				echo '<p>CiviCRM was not found in this WordPress, so sync cannot be set up here.</p>';
			}
			echo '<h2>Connection</h2>';
			$this->action_form( 'amalfi_connect_rotate', 'Rotate key' );
			$this->disconnect_form( $civi->available() );
		} elseif ( 'pending' === $status ) {
			echo '<p>Waiting for an Amalfi administrator to confirm. Key words to type in Amalfi: <strong>' . esc_html( (string) ( $m->state()['fingerprint'] ?? '' ) ) . '</strong></p>';
			$this->disconnect_form( false );
		}
		echo '</div>';
	}

	private function disconnect_form( bool $offer_stop_sync ): void {
		echo '<form method="post" style="margin-top:1em" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
		echo '<input type="hidden" name="action" value="amalfi_connect_disconnect" />';
		wp_nonce_field( self::NONCE, '_amalfi_nonce' );
		if ( $offer_stop_sync ) {
			echo '<label><input type="checkbox" name="stop_sync" value="1" /> Also stop CiviCRM sync (replaces the webhook secret in Amalfi)</label><br />';
		}
		submit_button( 'Disconnect', 'delete', 'submit', false );
		echo '</form>';
	}

	private function action_form( string $action, string $label ): void {
		echo '<form method="post" style="display:inline-block;margin-right:1em" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
		echo '<input type="hidden" name="action" value="' . esc_attr( $action ) . '" />';
		wp_nonce_field( self::NONCE, '_amalfi_nonce' );
		submit_button( $label, 'secondary', 'submit', false );
		echo '</form>';
	}

	/* ---- actions ---- */

	private function guard(): void {
		if ( ! current_user_can( self::CAP ) ) {
			wp_die( esc_html__( 'You do not have permission to do that.', 'amalfi-connect' ), 403 );
		}
	}

	private function guard_post(): void {
		$this->guard();
		check_admin_referer( self::NONCE, '_amalfi_nonce' );
	}

	private function back( string $page, string $notice = '' ): void {
		$args = array( 'page' => $page );
		if ( '' !== $notice ) {
			$args['amalfi_notice'] = $notice;
		}
		wp_safe_redirect( add_query_arg( $args, admin_url( 'admin.php' ) ) );
		exit;
	}

	private function fail_back( string $page, string $message ): void {
		set_transient( 'amalfi_connect_errors_' . get_current_user_id(), array( $message ), MINUTE_IN_SECONDS );
		$this->back( $page );
	}

	public function handle_connect(): void {
		$this->guard_post();
		$base = Settings_Validator::normalise_base_url( isset( $_POST['base_url'] ) ? sanitize_text_field( wp_unslash( $_POST['base_url'] ) ) : '' );
		if ( null === $base ) {
			$this->fail_back( self::SLUG . '-settings', 'The Amalfi address must be an https address with no path, user name or password.' );
		}
		$code = isset( $_POST['code'] ) ? sanitize_text_field( wp_unslash( $_POST['code'] ) ) : '';
		update_option( self::OPTION_SETTINGS, array( 'base_url' => $base ), false );
		delete_transient( self::TRANSIENT_FEAT );
		$r = self::manager()->connect(
			$base,
			$code,
			home_url(),
			array(
				'plugin'    => AMALFI_CONNECT_VERSION,
				'wordpress' => get_bloginfo( 'version' ),
				'civicrm'   => $this->civicrm_version(),
			)
		);
		if ( ! $r->ok ) {
			$this->fail_back( self::SLUG . '-settings', $r->message );
		}
		$this->back( self::SLUG, $r->message );
	}

	private function civicrm_version(): string {
		return ( new Civi_Sync() )->available() && class_exists( '\CRM_Utils_System' ) ? (string) \CRM_Utils_System::version() : '';
	}

	public function handle_refresh(): void {
		$this->guard_post();
		delete_transient( self::TRANSIENT_FEAT );
		$r = self::manager()->refresh();
		$m = self::manager();
		if ( $m->needs_rotation() ) {
			$m->rotate();
		}
		$this->back( self::SLUG, $r->message );
	}

	public function handle_install(): void {
		$this->guard_post();
		$r = ( new Civi_Sync() )->install_extension();
		$this->back( self::SLUG, $r['message'] );
	}

	/** Ask Amalfi for a new webhook secret and give it straight to the CiviCRM extension. */
	public function handle_sync(): void {
		$this->guard_post();
		$civi = new Civi_Sync();
		if ( ! $civi->available() || 'installed' !== $civi->extension_status() ) {
			$this->back( self::SLUG, 'Install the CiviCRM extension first.' );
		}
		$r = self::manager()->sync_secret();
		if ( ! $r->ok ) {
			$this->back( self::SLUG, $r->message );
		}
		$cfg = $civi->configure( (string) $r->data['webhook_url'], (string) $r->data['secret'] );
		unset( $r );
		$this->back( self::SLUG, $cfg['message'] );
	}

	public function handle_rotate(): void {
		$this->guard_post();
		$r = self::manager()->rotate();
		$this->back( self::SLUG, $r->message );
	}

	public function handle_disconnect(): void {
		$this->guard_post();
		$stop = ! empty( $_POST['stop_sync'] );
		$r    = self::manager()->disconnect( $stop );
		delete_transient( self::TRANSIENT_FEAT );
		$msg  = $r->message;
		if ( $stop ) {
			// Best effort, and whatever Amalfi said: stop the extension sending from this side too.
			try {
				$off  = ( new Civi_Sync() )->stop_sending();
				$msg .= ' ' . $off['message'];
			} catch ( \Throwable $e ) {
				$msg .= ' Could not switch the CiviCRM extension off: do it in CiviCRM (Administer > System Settings > Amalfination Webhook).';
			}
		}
		$this->back( self::SLUG, $msg );
	}
}
