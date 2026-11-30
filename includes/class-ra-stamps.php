<?php
/**
 * Stamps.com diagnostic (AJ Core → Stamps.com). Connects a Stamps.com account through the
 * Stamps.com/Endicia REST API ("SERA", developer.stamps.com) and runs read-only GET calls, showing
 * the raw response so we can see what data is available before building a real integration.
 *
 * API facts (developer.stamps.com/rest-api/reference/serav1.html):
 *   - OAuth 2.0 authorization-code flow. Authorize: {signin}/authorize?response_type=code&client_id&
 *     redirect_uri&scope=offline_access ; token + refresh: POST {signin}/oauth/token (JSON body).
 *   - signin: https://signin.stampsendicia.com (prod) / https://signin.testing.stampsendicia.com (staging)
 *   - API:    https://api.stampsendicia.com/sera (prod) / https://api.testing.stampsendicia.com/sera (staging)
 *   - Documented reads: GET /v1/account, /v1/balance, /v1/carrier-services, /v1/tracking, /v1/labels/{id}.
 *     No documented label/transaction history endpoint — the Custom GET box is for probing.
 *   - Client ID/secret come from a Stamps.com developer account; the redirect URI shown on the page
 *     must be registered with that client in advance.
 *
 * Deliberately GET-only: nothing here can add funds, buy, or void labels.
 * Storage: option `ajcore_ra_stamps` (client secret and tokens encrypted with AJCore's setting
 * encryption). Last result per admin user: transient `ajcore_ra_stamps_result_{user}`.
 */

if ( ! defined( 'WPINC' ) ) {
	die;
}

class AJCore_RA_Stamps {

	const OPTION = 'ajcore_ra_stamps';
	const PAGE   = 'ajcore-ra-stamps';
	const HOSTS  = array(
		'production' => array( 'signin' => 'https://signin.stampsendicia.com', 'api' => 'https://api.stampsendicia.com/sera' ),
		'staging'    => array( 'signin' => 'https://signin.testing.stampsendicia.com', 'api' => 'https://api.testing.stampsendicia.com/sera' ),
	);
	const PRESETS = array(
		'account'          => array( 'label' => 'Account', 'path' => '/v1/account' ),
		'balance'          => array( 'label' => 'Balance', 'path' => '/v1/balance' ),
		'carrier-services' => array( 'label' => 'Carrier services', 'path' => '/v1/carrier-services' ),
		'tracking'         => array( 'label' => 'Tracking', 'path' => '/v1/tracking' ),
	);

	public static function init() {
		add_action( 'admin_menu', array( __CLASS__, 'menu' ), 34 );
		add_action( 'rest_api_init', array( __CLASS__, 'routes' ) );
		foreach ( array( 'save', 'connect', 'disconnect', 'run' ) as $action ) {
			add_action( 'admin_post_ajcore_ra_stamps_' . $action, array( __CLASS__, 'handle_' . $action ) );
		}
	}

	public static function menu() {
		add_submenu_page( 'ajforms', __( 'Stamps.com', 'ajcore-ra' ), __( 'Stamps.com', 'ajcore-ra' ), 'manage_options', self::PAGE, array( __CLASS__, 'render' ) );
	}

	public static function routes() {
		register_rest_route( AJCore_Extensions::rest_namespace(), '/ra/stamps/oauth/callback', array(
			'methods'             => WP_REST_Server::READABLE,
			'callback'            => array( __CLASS__, 'oauth_callback' ),
			'permission_callback' => '__return_true', // validated by the single-use state below
		) );
	}

	// ── settings ────────────────────────────────────────────────────────────────

	private static function settings() {
		$opt = get_option( self::OPTION, array() );
		$opt = is_array( $opt ) ? $opt : array();
		return array_merge( array(
			'environment'   => 'production',
			'client_id'     => '',
			'client_secret' => '',
			'access_token'  => '',
			'refresh_token' => '',
			'expires_at'    => 0,
			'connected_at'  => '',
		), $opt );
	}

	private static function save_settings( array $s ) {
		update_option( self::OPTION, $s, false );
	}

	private static function enc( $value ) {
		return function_exists( 'ajcore_encrypt_setting_value' ) ? (string) ajcore_encrypt_setting_value( (string) $value ) : (string) $value;
	}

	private static function dec( $value ) {
		return function_exists( 'ajcore_decrypt_setting_value' ) ? (string) ajcore_decrypt_setting_value( (string) $value ) : (string) $value;
	}

	private static function hosts( array $s ) {
		return self::HOSTS[ 'staging' === $s['environment'] ? 'staging' : 'production' ];
	}

	public static function redirect_uri() {
		return rest_url( AJCore_Extensions::rest_namespace() . '/ra/stamps/oauth/callback' );
	}

	private static function page_url( array $args = array() ) {
		return add_query_arg( array_merge( array( 'page' => self::PAGE ), $args ), admin_url( 'admin.php' ) );
	}

	private static function guard( $nonce ) {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'Insufficient permissions.', 'ajcore-ra' ) );
		}
		check_admin_referer( $nonce );
	}

	// ── actions ─────────────────────────────────────────────────────────────────

	public static function handle_save() {
		self::guard( 'ajcore_ra_stamps_save' );
		$s           = self::settings();
		$environment = isset( $_POST['environment'] ) && 'staging' === $_POST['environment'] ? 'staging' : 'production';
		$client_id   = isset( $_POST['client_id'] ) ? sanitize_text_field( wp_unslash( $_POST['client_id'] ) ) : '';
		if ( $environment !== $s['environment'] || $client_id !== $s['client_id'] ) {
			// Tokens belong to one environment + client; drop them when either changes.
			$s['access_token'] = $s['refresh_token'] = $s['connected_at'] = '';
			$s['expires_at']   = 0;
		}
		$s['environment'] = $environment;
		$s['client_id']   = $client_id;
		$secret           = isset( $_POST['client_secret'] ) ? trim( (string) wp_unslash( $_POST['client_secret'] ) ) : '';
		if ( '' !== $secret ) { // blank keeps the saved secret
			$s['client_secret'] = self::enc( $secret );
		}
		self::save_settings( $s );
		wp_safe_redirect( self::page_url( array( 'stamps' => 'saved' ) ) );
		exit;
	}

	public static function handle_connect() {
		self::guard( 'ajcore_ra_stamps_connect' );
		$s = self::settings();
		if ( '' === $s['client_id'] ) {
			wp_safe_redirect( self::page_url( array( 'stamps' => 'Save the client ID first.' ) ) );
			exit;
		}
		$state = wp_generate_password( 32, false );
		set_transient( 'ajcore_ra_stamps_state_' . $state, get_current_user_id(), 10 * MINUTE_IN_SECONDS );
		$url = add_query_arg( array(
			'response_type' => 'code',
			'client_id'     => $s['client_id'],
			'redirect_uri'  => self::redirect_uri(),
			'scope'         => 'offline_access',
			'state'         => $state,
		), self::hosts( $s )['signin'] . '/authorize' );
		wp_redirect( $url ); // phpcs:ignore WordPress.Security.SafeRedirect.wp_redirect_wp_redirect -- external Stamps.com sign-in
		exit;
	}

	public static function oauth_callback( WP_REST_Request $request ) {
		$state = sanitize_text_field( (string) $request->get_param( 'state' ) );
		$user  = '' !== $state ? get_transient( 'ajcore_ra_stamps_state_' . $state ) : false;
		if ( '' !== $state ) {
			delete_transient( 'ajcore_ra_stamps_state_' . $state );
		}
		$message = 'connected';
		if ( ! $user || ! user_can( (int) $user, 'manage_options' ) ) {
			$message = 'Invalid or expired sign-in state. Click Connect again.';
		} elseif ( $request->get_param( 'error' ) ) {
			$message = 'Stamps.com: ' . sanitize_text_field( (string) $request->get_param( 'error' ) ) . ' ' . sanitize_text_field( (string) $request->get_param( 'error_description' ) );
		} else {
			$s      = self::settings();
			$tokens = self::token_request( $s, array(
				'grant_type'   => 'authorization_code',
				'code'         => sanitize_text_field( (string) $request->get_param( 'code' ) ),
				'redirect_uri' => self::redirect_uri(),
			) );
			if ( is_wp_error( $tokens ) ) {
				$message = $tokens->get_error_message();
			} else {
				self::store_tokens( $s, $tokens );
			}
		}
		wp_safe_redirect( self::page_url( array( 'stamps' => rawurlencode( substr( $message, 0, 300 ) ) ) ) );
		exit;
	}

	public static function handle_disconnect() {
		self::guard( 'ajcore_ra_stamps_disconnect' );
		$s                 = self::settings();
		$s['access_token'] = $s['refresh_token'] = $s['connected_at'] = '';
		$s['expires_at']   = 0;
		self::save_settings( $s );
		wp_safe_redirect( self::page_url( array( 'stamps' => 'disconnected' ) ) );
		exit;
	}

	public static function handle_run() {
		self::guard( 'ajcore_ra_stamps_run' );
		$preset = isset( $_POST['preset'] ) ? sanitize_key( wp_unslash( $_POST['preset'] ) ) : '';
		if ( 'custom' === $preset ) {
			$path = isset( $_POST['custom_path'] ) ? trim( sanitize_text_field( wp_unslash( $_POST['custom_path'] ) ) ) : '';
		} elseif ( 'tracking' === $preset ) {
			$number = isset( $_POST['tracking_number'] ) ? preg_replace( '/[^A-Za-z0-9]/', '', (string) wp_unslash( $_POST['tracking_number'] ) ) : '';
			$path   = '/v1/tracking?' . http_build_query( array( 'tracking_number' => $number, 'carrier' => 'usps' ) );
		} else {
			$path = isset( self::PRESETS[ $preset ] ) ? self::PRESETS[ $preset ]['path'] : '';
		}
		$result = self::get( $path );
		set_transient( 'ajcore_ra_stamps_result_' . get_current_user_id(), $result, HOUR_IN_SECONDS );
		wp_safe_redirect( self::page_url( array( 'ran' => 1 ) ) . '#result' );
		exit;
	}

	// ── API ─────────────────────────────────────────────────────────────────────

	private static function token_request( array $s, array $body ) {
		$secret = self::dec( $s['client_secret'] );
		if ( '' === $s['client_id'] || '' === $secret ) {
			return new WP_Error( 'stamps_no_client', __( 'Save the client ID and secret first.', 'ajcore-ra' ) );
		}
		$response = wp_remote_post( self::hosts( $s )['signin'] . '/oauth/token', array(
			'timeout' => 20,
			'headers' => array( 'Content-Type' => 'application/json', 'Accept' => 'application/json' ),
			'body'    => wp_json_encode( array_merge( array( 'client_id' => $s['client_id'], 'client_secret' => $secret ), $body ) ),
		) );
		if ( is_wp_error( $response ) ) {
			return $response;
		}
		$code    = (int) wp_remote_retrieve_response_code( $response );
		$decoded = json_decode( (string) wp_remote_retrieve_body( $response ), true );
		if ( $code < 200 || $code >= 300 || empty( $decoded['access_token'] ) ) {
			$detail = is_array( $decoded ) ? trim( ( $decoded['error'] ?? '' ) . ' ' . ( $decoded['error_description'] ?? '' ) ) : '';
			return new WP_Error( 'stamps_token', sprintf( 'Token request failed (HTTP %d) %s', $code, $detail ) );
		}
		return $decoded;
	}

	private static function store_tokens( array $s, array $tokens ) {
		$s['access_token'] = self::enc( (string) $tokens['access_token'] );
		if ( ! empty( $tokens['refresh_token'] ) ) { // keep the old one if the refresh response omits it
			$s['refresh_token'] = self::enc( (string) $tokens['refresh_token'] );
		}
		$s['expires_at'] = time() + max( 60, (int) ( $tokens['expires_in'] ?? 3600 ) ) - 60;
		if ( '' === $s['connected_at'] ) {
			$s['connected_at'] = current_time( 'mysql' );
		}
		self::save_settings( $s );
		return $s;
	}

	private static function access_token() {
		$s = self::settings();
		if ( '' === $s['access_token'] && '' === $s['refresh_token'] ) {
			return new WP_Error( 'stamps_not_connected', __( 'Not connected. Click Connect Stamps.com.', 'ajcore-ra' ) );
		}
		if ( '' !== $s['access_token'] && time() < (int) $s['expires_at'] ) {
			return self::dec( $s['access_token'] );
		}
		$refresh = self::dec( $s['refresh_token'] );
		if ( '' === $refresh ) {
			return new WP_Error( 'stamps_expired', __( 'Access token expired and no refresh token was issued. Connect again.', 'ajcore-ra' ) );
		}
		$tokens = self::token_request( $s, array( 'grant_type' => 'refresh_token', 'refresh_token' => $refresh ) );
		if ( is_wp_error( $tokens ) ) {
			return $tokens;
		}
		return self::dec( self::store_tokens( $s, $tokens )['access_token'] );
	}

	/** One GET against the SERA API. Returns everything needed to judge the response. */
	private static function get( $path ) {
		$out = array( 'path' => (string) $path, 'at' => current_time( 'mysql' ), 'status' => 0, 'ms' => 0, 'headers' => array(), 'body' => '', 'error' => '' );
		if ( ! preg_match( '#^/v\d+/[A-Za-z0-9_\-/.]*(\?.*)?$#', (string) $path ) ) {
			$out['error'] = 'Path must look like /v1/something (GET only).';
			return $out;
		}
		$token = self::access_token();
		if ( is_wp_error( $token ) ) {
			$out['error'] = $token->get_error_message();
			return $out;
		}
		$start    = microtime( true );
		$response = wp_remote_get( self::hosts( self::settings() )['api'] . $path, array(
			'timeout' => 25,
			'headers' => array( 'Authorization' => 'Bearer ' . $token, 'Accept' => 'application/json' ),
		) );
		$out['ms'] = (int) round( ( microtime( true ) - $start ) * 1000 );
		if ( is_wp_error( $response ) ) {
			$out['error'] = $response->get_error_message();
			return $out;
		}
		$out['status'] = (int) wp_remote_retrieve_response_code( $response );
		foreach ( array( 'content-type', 'x-request-id', 'request-id', 'x-ratelimit-limit', 'x-ratelimit-remaining', 'retry-after' ) as $h ) {
			$v = wp_remote_retrieve_header( $response, $h );
			if ( '' !== $v && null !== $v ) {
				$out['headers'][ $h ] = is_array( $v ) ? implode( ', ', $v ) : (string) $v;
			}
		}
		$body    = (string) wp_remote_retrieve_body( $response );
		$decoded = json_decode( $body, true );
		$pretty  = null !== $decoded ? wp_json_encode( $decoded, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE ) : $body;
		$out['body'] = strlen( $pretty ) > 200000 ? substr( $pretty, 0, 200000 ) . "\n… (truncated)" : $pretty;
		return $out;
	}

	// ── page ────────────────────────────────────────────────────────────────────

	public static function render() {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}
		$s         = self::settings();
		$connected = '' !== $s['refresh_token'] || '' !== $s['access_token'];
		$notice    = isset( $_GET['stamps'] ) ? sanitize_text_field( rawurldecode( wp_unslash( $_GET['stamps'] ) ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$result    = isset( $_GET['ran'] ) ? get_transient( 'ajcore_ra_stamps_result_' . get_current_user_id() ) : false; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$post      = esc_url( admin_url( 'admin-post.php' ) );
		$ok        = in_array( $notice, array( 'saved', 'connected', 'disconnected' ), true );
		?>
		<div class="wrap">
			<h1><?php esc_html_e( 'Stamps.com (diagnostic)', 'ajcore-ra' ); ?></h1>
			<?php if ( '' !== $notice ) : ?>
				<div class="notice <?php echo $ok ? 'notice-success' : 'notice-error'; ?> inline"><p><?php echo esc_html( $ok ? ucfirst( $notice ) . '.' : $notice ); ?></p></div>
			<?php endif; ?>

			<p>
				<strong><?php echo $connected ? esc_html__( 'Connected', 'ajcore-ra' ) : esc_html__( 'Not connected', 'ajcore-ra' ); ?></strong>
				· <?php echo esc_html( ucfirst( $s['environment'] ) ); ?>
				<?php if ( $s['connected_at'] ) : ?>· <?php echo esc_html( sprintf( __( 'since %s', 'ajcore-ra' ), $s['connected_at'] ) ); ?><?php endif; ?>
			</p>
			<div style="display:flex;gap:8px;flex-wrap:wrap;margin-bottom:12px">
				<form method="post" action="<?php echo $post; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped above ?>">
					<?php wp_nonce_field( 'ajcore_ra_stamps_connect' ); ?><input type="hidden" name="action" value="ajcore_ra_stamps_connect">
					<button class="button button-primary" <?php disabled( '' === $s['client_id'] ); ?>><?php echo $connected ? esc_html__( 'Reconnect', 'ajcore-ra' ) : esc_html__( 'Connect Stamps.com', 'ajcore-ra' ); ?></button>
				</form>
				<?php if ( $connected ) : ?>
				<form method="post" action="<?php echo $post; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>">
					<?php wp_nonce_field( 'ajcore_ra_stamps_disconnect' ); ?><input type="hidden" name="action" value="ajcore_ra_stamps_disconnect">
					<button class="button"><?php esc_html_e( 'Disconnect', 'ajcore-ra' ); ?></button>
				</form>
				<?php endif; ?>
			</div>

			<?php if ( $connected ) : ?>
			<h2 style="margin-top:8px"><?php esc_html_e( 'Run a call', 'ajcore-ra' ); ?></h2>
			<form method="post" action="<?php echo $post; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>" style="display:grid;grid-template-columns:repeat(auto-fit,minmax(220px,max-content));gap:8px;align-items:end">
				<?php wp_nonce_field( 'ajcore_ra_stamps_run' ); ?><input type="hidden" name="action" value="ajcore_ra_stamps_run">
				<label><?php esc_html_e( 'Call', 'ajcore-ra' ); ?><br>
					<select name="preset">
						<?php foreach ( self::PRESETS as $key => $preset ) : ?>
							<option value="<?php echo esc_attr( $key ); ?>"><?php echo esc_html( $preset['label'] . ' — GET ' . $preset['path'] ); ?></option>
						<?php endforeach; ?>
						<option value="custom"><?php esc_html_e( 'Custom GET path', 'ajcore-ra' ); ?></option>
					</select>
				</label>
				<label><?php esc_html_e( 'Tracking # (Tracking)', 'ajcore-ra' ); ?><br><input name="tracking_number" class="regular-text" placeholder="9400…"></label>
				<label><?php esc_html_e( 'Path (Custom)', 'ajcore-ra' ); ?><br><input name="custom_path" class="regular-text code" placeholder="/v1/labels?…"></label>
				<button class="button button-primary"><?php esc_html_e( 'Run', 'ajcore-ra' ); ?></button>
			</form>
			<?php endif; ?>

			<?php if ( is_array( $result ) ) : ?>
			<h2 id="result" style="margin-top:16px"><?php echo esc_html( 'GET ' . $result['path'] ); ?></h2>
			<p class="description">
				<?php echo esc_html( sprintf( 'HTTP %d · %d ms · %s', $result['status'], $result['ms'], $result['at'] ) ); ?>
				<?php foreach ( $result['headers'] as $h => $v ) : ?> · <code><?php echo esc_html( $h . ': ' . $v ); ?></code><?php endforeach; ?>
			</p>
			<?php if ( '' !== $result['error'] ) : ?><div class="notice notice-error inline"><p><?php echo esc_html( $result['error'] ); ?></p></div><?php endif; ?>
			<?php if ( '' !== $result['body'] ) : ?>
				<textarea readonly rows="24" class="large-text code" style="font-size:12px"><?php echo esc_textarea( $result['body'] ); ?></textarea>
			<?php endif; ?>
			<?php endif; ?>

			<details style="margin-top:16px" <?php echo '' === $s['client_id'] ? 'open' : ''; ?>>
				<summary style="cursor:pointer;font-weight:600"><?php esc_html_e( 'Stamps.com developer credentials & setup', 'ajcore-ra' ); ?></summary>
				<ol style="max-width:900px">
					<li><a href="https://developer.stamps.com/" target="_blank" rel="noreferrer"><?php esc_html_e( 'Open the Stamps.com developer portal ↗', 'ajcore-ra' ); ?></a> <?php esc_html_e( 'and register a developer account. Staging uses play money; production uses your real Stamps.com login.', 'ajcore-ra' ); ?></li>
					<li><?php esc_html_e( 'Request a client ID and secret for this integration, and register this exact redirect URI with it:', 'ajcore-ra' ); ?>
						<br><code style="user-select:all"><?php echo esc_html( self::redirect_uri() ); ?></code></li>
					<li><?php esc_html_e( 'Save the values below, then Connect and sign in with the Stamps.com account to read.', 'ajcore-ra' ); ?></li>
					<li><a href="https://developer.stamps.com/rest-api/reference/serav1.html" target="_blank" rel="noreferrer"><?php esc_html_e( 'API reference ↗', 'ajcore-ra' ); ?></a> — <?php esc_html_e( 'no documented label/transaction history call; use Custom GET to probe.', 'ajcore-ra' ); ?></li>
				</ol>
				<form method="post" action="<?php echo $post; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>">
					<?php wp_nonce_field( 'ajcore_ra_stamps_save' ); ?><input type="hidden" name="action" value="ajcore_ra_stamps_save">
					<table class="form-table" role="presentation">
						<tr><th scope="row"><?php esc_html_e( 'Environment', 'ajcore-ra' ); ?></th><td>
							<select name="environment">
								<option value="production" <?php selected( $s['environment'], 'production' ); ?>><?php esc_html_e( 'Production', 'ajcore-ra' ); ?></option>
								<option value="staging" <?php selected( $s['environment'], 'staging' ); ?>><?php esc_html_e( 'Staging (testing)', 'ajcore-ra' ); ?></option>
							</select></td></tr>
						<tr><th scope="row"><?php esc_html_e( 'Client ID', 'ajcore-ra' ); ?></th><td><input name="client_id" class="regular-text code" value="<?php echo esc_attr( $s['client_id'] ); ?>"></td></tr>
						<tr><th scope="row"><?php esc_html_e( 'Client secret', 'ajcore-ra' ); ?></th><td><input name="client_secret" type="password" class="regular-text" autocomplete="new-password" placeholder="<?php echo '' !== $s['client_secret'] ? esc_attr__( 'Saved — leave blank to keep', 'ajcore-ra' ) : ''; ?>"></td></tr>
						<tr><th scope="row"><?php esc_html_e( 'Redirect URI', 'ajcore-ra' ); ?></th><td><input class="regular-text code" readonly value="<?php echo esc_attr( self::redirect_uri() ); ?>" onfocus="this.select()"></td></tr>
					</table>
					<?php submit_button( __( 'Save', 'ajcore-ra' ), 'secondary', 'submit', false ); ?>
				</form>
			</details>
		</div>
		<?php
	}
}
