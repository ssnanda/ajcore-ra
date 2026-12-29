<?php
/**
 * Rentec Direct (API v3) integration, moved out of AJCore.
 *
 * Same /ajcore/v1/ops/rentec/* routes, parameters, permissions and responses AJOps already uses;
 * the handler code below is unchanged apart from where settings are read. Also provides the
 * Client Portal admin tab "Rentec" (workspace + connection settings) and the connection test.
 *
 * Settings: option `ajcore_ra_rentec` (API keys encrypted). With the shared database on, the master
 * site publishes them to the same shared row as before (`ajcore_rentec_settings`) and other sites
 * read from it. Values previously kept in AJCore's `ajforms_settings` (or that shared row) are copied
 * into this option once on first load.
 *
 */

if ( ! defined( 'WPINC' ) ) {
	die;
}

/** Rentec's list says "Unassigned"/"Assigned"; the filters and sorting use OpenU/OpenA. */
function canonical_rentec_wo_status( $status ) {
	return 'Unassigned' === $status ? 'OpenU' : ( 'Assigned' === $status ? 'OpenA' : $status );
}

class AJCore_RA_Rentec {

	const OPTION     = 'ajcore_ra_rentec';
	const SHARED_ROW = 'ajcore_rentec_settings';
	const TAB        = 'rentec';
	const LOG_OPTION = 'ajcore_ra_rentec_log';
	/** Where each eviction case stands, sent by AJOps (which keeps the encrypted list): tenant key => date, stage, court time and room only. */
	const CASES_OPTION = 'ajcore_ra_rentec_cases';

	/** @var self|null */
	private static $instance = null;

	/**
	 * Files staff marked as the current lease, insurance or notice, which Rentec cannot record:
	 * [ Rentec account id => [ 'lease'|'insurance'|'notice' => [ 'renter_id:123'|'property_id:45' => file row ] ] ].
	 * The file row is kept so marked files stay listed after they leave Rentec's newest 100.
	 */
	const CURRENT_FILES_OPTION = 'ajcore_ra_rentec_current_files';
	const CURRENT_FILE_KINDS   = array( 'lease' => 'Lease', 'insurance' => 'Insurance', 'notice' => 'Notice' );
	/** Where a file is attached, the first that applies: Rentec field => [ `_level`, label ]. */
	const FILE_LEVELS = array(
		'renter_id'      => array( 'tenant', 'Tenant' ),
		'property_id'    => array( 'property', 'Property' ),
		'workorder_id'   => array( 'work_order', 'Work order' ),
		'transaction_id' => array( 'transaction', 'Transaction' ),
		'vendor_id'      => array( 'vendor', 'Vendor' ),
		'owner_id'       => array( 'owner', 'Owner' ),
		'prospect_id'    => array( 'lead', 'Lead' ),
	);

	/** Request param => Rentec transactions param (verified live 2026-12-10; with neither, Rentec returns the last 12 months). */
	const RENTEC_TX_DATE_PARAMS = array( 'from' => 'start_date', 'to' => 'end_date' );

	/**
	 * Rentec's tenant list. tenant_account.php and edit_tenant.php also exist (checked 2026-12-16), but how they take the
	 * tenant's ID is not confirmed, so no link to a single tenant until the owner supplies one.
	 */
	const RENTEC_TENANT_PAGE = 'tenants.php';

	/** Residential tenants who owe less are not listed as behind; same in rentec-workspace.js and AJOps tenantCases.ts. */
	const MIN_RESIDENTIAL_BEHIND = 400;

	/**
	 * Property picker rules for the Transactions filter and the expense/invoice form (decided with the owner 2026-12-10).
	 * Names compare case-insensitively with spaces/punctuation ignored. Groups show as the parent only; picking one lists
	 * the parent's ledger, which is where building expenses are booked (unit rent stays on the units). Hidden parents
	 * take their units with them. Other forms (leases, work orders) still see every unit.
	 */
	const RENTEC_PICKER_GROUPS = array( 'UPOS', 'SCPB', 'Federated Storage LLC' );
	const RENTEC_PICKER_HIDDEN = array( 'Alliance Virtual Offices', 'UPOS_VO', 'OPUS_VO', 'OPUSVO', 'Registered Agent', 'Wozig' );
	const RENTEC_PICKER_HIDDEN_CONTAINS = array( 'conference room' );

	/**
	 * Invoice status comes from the bank (decided 2026-12-10): staff post invoices to the holding bank "1005 Unpaid
	 * Invoices" (one per Rentec account, created by the owner); after paying, the owner edits the entry's bank in Rentec
	 * (the API cannot edit). Matched by account name containing this text, case-insensitive.
	 */
	const RENTEC_UNPAID_BANK_NAME = 'Unpaid Invoices';

	public static function instance() {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}
		return self::$instance;
	}

	public static function init() {
		self::seed_settings();
		add_action( 'rest_api_init', array( __CLASS__, 'boot_routes' ) );
		add_filter( 'ajcore_endpoint_catalog', array( __CLASS__, 'catalog' ) );
		add_filter( 'ajcore_admin_portal_tabs', array( __CLASS__, 'admin_tab' ), 9 );
		add_action( 'ajcore_admin_portal_tab_render', array( __CLASS__, 'render_admin_tab' ) );
		add_action( 'admin_post_ajcore_ra_save_rentec', array( __CLASS__, 'handle_save' ) );
		add_action( 'wp_ajax_ajcore_test_rentec_connection', array( __CLASS__, 'ajax_test' ) );
		add_filter( 'ajcore_endpoint_catalog', array( __CLASS__, 'catalog_writes' ) );
		add_filter( 'cron_schedules', array( __CLASS__, 'cron_schedules' ) );
		add_action( 'ajcore_ra_rentec_sync', array( __CLASS__, 'run_scheduled_sync' ) );
		add_action( 'init', array( __CLASS__, 'ensure_sync_scheduled' ) );
	}

	public static function boot_routes() {
		self::instance()->register_routes();
		self::instance()->register_write_routes();
	}

	public static function ajax_test() {
		self::instance()->ajax_test_rentec_connection();
	}

	public static function handle_save() {
		self::instance()->save_from_post();
	}

	// ── settings ────────────────────────────────────────────────────────────────

	private static function keys() {
		return array( 'rentec_enabled', 'rentec_api_key', 'rentec_account_label_1', 'rentec_api_key_2', 'rentec_account_label_2', 'rentec_account_number_1', 'rentec_account_number_2', 'rentec_vendor_mail_profile', 'rentec_vendor_sender_name', 'rentec_vendor_link_site' );
	}

	private static function defaults() {
		return array(
			'rentec_enabled'         => '0',
			'rentec_api_key'         => '',
			'rentec_account_label_1' => 'Rentec Account 1',
			'rentec_api_key_2'       => '',
			'rentec_account_label_2' => 'Rentec Account 2',
			'rentec_account_number_1' => '', // the # in Rentec's account menu, for links (rentec_web_base)
			'rentec_account_number_2' => '',
			'rentec_vendor_mail_profile' => 'smtp2', // AJ Core Mail profile for vendor emails; 'default' = its Default radio
			'rentec_vendor_sender_name'  => 'Nanda and Company LLC',
			'rentec_vendor_link_site'    => 'https://intlord.com/', // blank = this site; used only once it answers (link_site)
		);
	}

	/** Choices for rentec_vendor_mail_profile, named as AJ Core Mail names them. */
	private static function vendor_mail_profiles() {
		$choices = array( 'default' => __( 'AJ Core Mail default', 'ajcore-ra' ) );
		if ( function_exists( 'ajcore_mail_profile_keys' ) && function_exists( 'ajcore_mail_profile_label' ) ) {
			$mail = get_option( 'ajforms_settings', array() );
			foreach ( ajcore_mail_profile_keys() as $key ) {
				$choices[ $key ] = ajcore_mail_profile_label( $key, is_array( $mail ) ? $mail : array() );
			}
		}
		return $choices;
	}

	/** The AJ Core Mail profile vendor emails go through. */
	public static function vendor_mail_profile() {
		$profile = (string) ( self::instance()->get_settings()['rentec_vendor_mail_profile'] ?? 'smtp2' );
		if ( 'default' !== $profile ) {
			return $profile;
		}
		return function_exists( 'ajcore_default_mail_profile' ) ? ajcore_default_mail_profile( get_option( 'ajforms_settings', array() ) ) : '';
	}

	private static function secret_keys() {
		return array( 'rentec_api_key', 'rentec_api_key_2' );
	}

	private static function is_shared() {
		return function_exists( 'ajcore_is_shared_db_enabled' ) && ajcore_is_shared_db_enabled();
	}

	private static function is_master() {
		return ! function_exists( 'ajcore_is_stripe_sync_owner' ) || ajcore_is_stripe_sync_owner();
	}

	private static function decrypt( $value ) {
		return function_exists( 'ajcore_decrypt_setting_value' ) ? (string) ajcore_decrypt_setting_value( (string) $value ) : (string) $value;
	}

	private static function encrypt( $value ) {
		return function_exists( 'ajcore_encrypt_setting_value' ) ? ajcore_encrypt_setting_value( (string) $value ) : (string) $value;
	}

	private static function read_shared() {
		if ( ! function_exists( 'ajcore_get_shared_db' ) ) {
			return array();
		}
		$db = ajcore_get_shared_db();
		if ( ! $db ) {
			return array();
		}
		$table = $db->prefix . 'aj_shared_settings';
		if ( $db->get_var( $db->prepare( 'SHOW TABLES LIKE %s', $table ) ) !== $table ) {
			return array();
		}
		$value   = $db->get_var( $db->prepare( "SELECT setting_value FROM `{$table}` WHERE setting_name = %s LIMIT 1", self::SHARED_ROW ) );
		$decoded = json_decode( (string) $value, true );
		return is_array( $decoded ) ? $decoded : array();
	}

	/** Publishes the (decrypted) settings to the shared row; master only, shared DB only. */
	private static function write_shared( array $settings ) {
		if ( ! self::is_shared() || ! self::is_master() || ! function_exists( 'ajcore_get_shared_db' ) ) {
			return false;
		}
		$db = ajcore_get_shared_db();
		if ( ! $db ) {
			return false;
		}
		$table = $db->prefix . 'aj_shared_settings';
		if ( $db->get_var( $db->prepare( 'SHOW TABLES LIKE %s', $table ) ) !== $table ) {
			return false;
		}
		$cur_raw = $db->get_var( $db->prepare( "SELECT setting_value FROM `{$table}` WHERE setting_name = %s LIMIT 1", self::SHARED_ROW ) );
		$cur     = json_decode( (string) $cur_raw, true );
		$cur     = is_array( $cur ) ? $cur : array();
		$data    = array();
		foreach ( self::keys() as $key ) {
			if ( array_key_exists( $key, $settings ) ) {
				$data[ $key ] = $settings[ $key ];
			}
		}
		// Never publish a blank API key over a non-empty one: every site reads this row, so one
		// blank save (or an undecryptable local copy) would otherwise empty the keys network-wide.
		foreach ( self::secret_keys() as $key ) {
			if ( '' === trim( (string) ( $data[ $key ] ?? '' ) ) && '' !== trim( (string) ( $cur[ $key ] ?? '' ) ) ) {
				$data[ $key ] = $cur[ $key ];
				self::log( 'shared_blank_blocked', array( 'field' => $key ) );
			}
		}
		$encoded = wp_json_encode( $data );
		if ( false === $encoded ) {
			return false;
		}
		$exists = null !== $cur_raw;
		if ( $exists ) {
			return false !== $db->update( $table, array( 'setting_value' => $encoded, 'updated_at' => current_time( 'mysql' ) ), array( 'setting_name' => self::SHARED_ROW ), array( '%s', '%s' ), array( '%s' ) );
		}
		return false !== $db->insert( $table, array( 'setting_name' => self::SHARED_ROW, 'setting_value' => $encoded, 'updated_at' => current_time( 'mysql' ) ), array( '%s', '%s', '%s' ) );
	}

	/**
	 * Settings with the same `rentec_*` keys AJCore used to expose (keys decrypted). On a non-master
	 * site with the shared DB on, the master's published values win, as before.
	 */
	public function get_settings() {
		$opt      = get_option( self::OPTION, array() );
		$opt      = is_array( $opt ) ? $opt : array();
		$settings = array();
		foreach ( self::defaults() as $key => $default ) {
			$value            = isset( $opt[ $key ] ) ? (string) $opt[ $key ] : $default;
			$settings[ $key ] = in_array( $key, self::secret_keys(), true ) ? trim( self::decrypt( $value ) ) : $value;
		}
		if ( self::is_shared() && ! self::is_master() ) {
			$shared = self::read_shared();
			if ( ! empty( $shared ) ) {
				$settings = array_merge( $settings, array_intersect_key( $shared, $settings ) );
			}
		}
		return $settings;
	}

	/** Secret fields whose stored ciphertext exists but decrypts to nothing (encryption key changed/lost). */
	private static function unreadable_keys() {
		$opt = get_option( self::OPTION, array() );
		$opt = is_array( $opt ) ? $opt : array();
		$out = array();
		foreach ( self::secret_keys() as $key ) {
			$raw = (string) ( $opt[ $key ] ?? '' );
			if ( '' !== $raw && 0 === strpos( $raw, 'ajenc' ) && '' === trim( self::decrypt( $raw ) ) ) {
				$out[] = $key;
			}
		}
		return $out;
	}

	/** Compact per-key state of a stored option array: set | empty | unreadable. */
	private static function key_states( array $opt ) {
		$states = array();
		foreach ( self::secret_keys() as $key ) {
			$raw = (string) ( $opt[ $key ] ?? '' );
			if ( '' === $raw ) {
				$states[ $key ] = 'empty';
			} else {
				$states[ $key ] = '' === trim( self::decrypt( $raw ) ) ? 'unreadable' : 'set';
			}
		}
		return $states;
	}

	/** Rolling audit trail (last 50) of everything that writes the Rentec settings. */
	private static function log( $event, array $extra = array() ) {
		$log  = get_option( self::LOG_OPTION, array() );
		$log  = is_array( $log ) ? $log : array();
		$user = function_exists( 'wp_get_current_user' ) ? wp_get_current_user() : null;
		$opt  = get_option( self::OPTION, array() );
		array_unshift(
			$log,
			array_merge(
				array(
					'at'     => gmdate( 'c' ),
					'event'  => (string) $event,
					'user'   => ( $user && $user->exists() ) ? $user->user_login : ( defined( 'WP_CLI' ) && WP_CLI ? 'wp-cli' : 'system' ),
					'master' => self::is_master() ? 1 : 0,
					'keys'   => self::key_states( is_array( $opt ) ? $opt : array() ),
				),
				$extra
			)
		);
		update_option( self::LOG_OPTION, array_slice( $log, 0, 50 ), false );
	}

	private function store( array $settings, array $log_extra = array() ) {
		$prev = get_option( self::OPTION, array() );
		$prev = is_array( $prev ) ? $prev : array();
		$opt  = array( 'seeded' => 1 );
		foreach ( self::keys() as $key ) {
			$value     = isset( $settings[ $key ] ) ? (string) $settings[ $key ] : self::defaults()[ $key ];
			$is_secret = in_array( $key, self::secret_keys(), true );
			$opt[ $key ] = $is_secret ? self::encrypt( $value ) : $value;
			// Never replace stored ciphertext with a blank (e.g. one that can't be decrypted right now).
			if ( $is_secret && '' === $opt[ $key ] && '' !== (string) ( $prev[ $key ] ?? '' ) ) {
				$opt[ $key ] = (string) $prev[ $key ];
				$log_extra[ 'kept_' . $key ] = 1;
			}
		}
		update_option( self::OPTION, $opt, false );
		self::log( 'save', $log_extra );
		self::write_shared( $settings );
	}

	/**
	 * One-time copy of the settings AJCore used to hold: its `ajforms_settings` rentec_* keys, or, on a
	 * site that never had them locally, the shared row. A master also (re)publishes to the shared row
	 * when it does not exist yet, so other sites keep inheriting the configuration.
	 */
	private static function seed_settings() {
		$opt = get_option( self::OPTION, null );
		if ( is_array( $opt ) && ! empty( $opt['seeded'] ) ) {
			return;
		}
		$found = array();
		if ( function_exists( 'ajforms_get_settings' ) ) {
			$legacy = ajforms_get_settings();
			foreach ( self::keys() as $key ) {
				if ( isset( $legacy[ $key ] ) && '' !== (string) $legacy[ $key ] && ( ! isset( self::defaults()[ $key ] ) || (string) $legacy[ $key ] !== self::defaults()[ $key ] ) ) {
					$found[ $key ] = in_array( $key, self::secret_keys(), true ) ? self::decrypt( $legacy[ $key ] ) : (string) $legacy[ $key ];
				}
			}
		}
		if ( empty( $found ) ) {
			$found = array_intersect_key( self::read_shared(), self::defaults() );
		}
		$settings = array_merge( self::defaults(), $found );
		$store    = array( 'seeded' => 1 );
		foreach ( self::keys() as $key ) {
			$store[ $key ] = in_array( $key, self::secret_keys(), true ) ? self::encrypt( $settings[ $key ] ) : $settings[ $key ];
		}
		update_option( self::OPTION, $store, false );
		self::log( 'seed', array( 'found' => array_keys( $found ) ) );
		if ( self::is_shared()&& self::is_master() && empty( self::read_shared() ) && ! empty( $found ) ) {
			self::write_shared( $settings );
		}
	}

	private function save_from_post() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'Insufficient permissions.', 'ajcore-ra' ) );
		}
		check_admin_referer( 'ajcore_ra_save_rentec' );
		if ( self::is_shared() && ! self::is_master() ) {
			wp_die( esc_html__( 'Rentec settings are managed by the AJCore master site.', 'ajcore-ra' ) );
		}

		$settings                           = $this->get_settings();
		$settings['rentec_enabled']         = isset( $_POST['rentec_enabled'] ) ? '1' : '0';
		$settings['rentec_account_label_1'] = isset( $_POST['rentec_account_label_1'] ) ? sanitize_text_field( wp_unslash( $_POST['rentec_account_label_1'] ) ) : 'Rentec Account 1';
		$settings['rentec_account_label_2'] = isset( $_POST['rentec_account_label_2'] ) ? sanitize_text_field( wp_unslash( $_POST['rentec_account_label_2'] ) ) : 'Rentec Account 2';
		foreach ( array( 'rentec_account_number_1', 'rentec_account_number_2' ) as $field ) {
			if ( isset( $_POST[ $field ] ) ) {
				$settings[ $field ] = preg_replace( '/\D+/', '', sanitize_text_field( wp_unslash( $_POST[ $field ] ) ) );
			}
		}
		$profile = isset( $_POST['rentec_vendor_mail_profile'] ) ? sanitize_key( wp_unslash( $_POST['rentec_vendor_mail_profile'] ) ) : '';
		if ( isset( self::vendor_mail_profiles()[ $profile ] ) ) {
			$settings['rentec_vendor_mail_profile'] = $profile;
		}
		if ( isset( $_POST['rentec_vendor_sender_name'] ) ) {
			$settings['rentec_vendor_sender_name'] = trim( sanitize_text_field( wp_unslash( $_POST['rentec_vendor_sender_name'] ) ) );
		}
		if ( isset( $_POST['rentec_vendor_link_site'] ) ) {
			$settings['rentec_vendor_link_site'] = AJCore_RA_WO_Vendor::normalize_site( sanitize_text_field( wp_unslash( $_POST['rentec_vendor_link_site'] ) ) );
		}
		$log_extra = array( 'enabled' => $settings['rentec_enabled'] );
		foreach ( self::secret_keys() as $field ) {
			$new = isset( $_POST[ $field ] ) ? trim( sanitize_text_field( wp_unslash( $_POST[ $field ] ) ) ) : '';
			if ( '' !== $new ) { // blank keeps the saved key
				$settings[ $field ] = $new;
			}
			$log_extra[ 'posted_' . $field ] = '' !== $new ? 'new' : 'blank';
		}
		$this->store( $settings, $log_extra );
		AJCore_RA_WO_Vendor::link_site( true );
		wp_safe_redirect( add_query_arg( array( 'page' => 'ajforms-client-portal', 'tab' => self::TAB, 'saved' => 1 ), admin_url( 'admin.php' ) ) );
		exit;
	}

	// ── Client Portal admin tab ─────────────────────────────────────────────────

	public static function admin_tab( $tabs ) {
		$tabs[ self::TAB ] = array( 'label' => __( 'Rentec', 'ajcore-ra' ) );
		return $tabs;
	}

	public static function render_admin_tab( $tab ) {
		if ( self::TAB !== $tab || ! current_user_can( 'manage_options' ) ) {
			return;
		}
		$rentec = self::instance();
		// Collapsed side by side above the workspace; an open one takes the full row, and the shared name closes the other.
		echo '<style>.ajra-tools{display:flex;flex-wrap:wrap;gap:10px;margin:0 0 14px}.ajra-tools>details.ajforms-settings-card{flex:1 1 260px;min-width:0;margin:0;padding-top:10px;padding-bottom:10px}.ajra-tools>details[open]{flex-basis:100%}</style><div class="ajra-tools">';
		echo '<details class="ajforms-settings-card" name="ajra-tools"' . ( isset( $_GET['saved'] ) ? ' open' : '' ) . '><summary style="cursor:pointer;font-weight:600">' . esc_html__( 'Connection & API keys', 'ajcore-ra' ) . '</summary>';
		$rentec->render_settings();
		echo '</details>';
		$rentec->render_diagnostics();
		echo '</div>';
		$rentec->render_workspace();
	}

	/** Collapsed "Diagnostics" card: pulls a few raw Rentec rows with every field and offers copy buttons. */
	private function render_diagnostics() {
		$accounts = $this->get_rentec_accounts_for_ops();
		$labels   = array( 'work_orders' => 'Work Orders', 'tenants' => 'Tenants', 'leads' => 'Leads', 'applications' => 'Applications', 'vendors' => 'Vendors', 'properties' => 'Properties', 'owners' => 'Owners', 'leases' => 'Leases', 'transactions' => 'Transactions', 'files' => 'Files', 'messages' => 'Messages', 'accounts' => 'Accounts', 'products' => 'Products', 'banks' => 'Banks' );
		?>
		<details class="ajforms-settings-card" name="ajra-tools" id="ajra-diag">
			<summary style="cursor:pointer;font-weight:600"><?php esc_html_e( 'Diagnostics', 'ajcore-ra' ); ?></summary>
			<div style="display:flex;flex-wrap:wrap;gap:8px;align-items:center;margin:10px 0">
				<select id="ajra-diag-resource"><?php foreach ( $labels as $key => $label ) : ?><option value="<?php echo esc_attr( $key ); ?>"><?php echo esc_html( $label ); ?></option><?php endforeach; ?></select>
				<select id="ajra-diag-account"><?php foreach ( $accounts as $id => $account ) : ?><option value="<?php echo esc_attr( $id ); ?>"><?php echo esc_html( $account['label'] ); ?></option><?php endforeach; ?></select>
				<select id="ajra-diag-limit"><?php foreach ( array( 1, 2, 3, 5 ) as $n ) : ?><option value="<?php echo (int) $n; ?>"<?php selected( 3, $n ); ?>><?php echo (int) $n; ?> <?php esc_html_e( 'rows', 'ajcore-ra' ); ?></option><?php endforeach; ?></select>
				<button type="button" class="button button-primary" id="ajra-diag-run"><?php esc_html_e( 'Pull rows', 'ajcore-ra' ); ?></button>
				<button type="button" class="button" id="ajra-diag-copy-rows" hidden><?php esc_html_e( 'Copy full rows (JSON)', 'ajcore-ra' ); ?></button>
				<button type="button" class="button" id="ajra-diag-copy-fields" hidden><?php esc_html_e( 'Copy field list', 'ajcore-ra' ); ?></button>
				<button type="button" class="button" id="ajra-diag-copy-record" hidden><?php esc_html_e( 'Copy full record (JSON)', 'ajcore-ra' ); ?></button>
				<span id="ajra-diag-status" style="color:#50575e"></span>
			</div>
			<pre id="ajra-diag-out" style="display:none;max-height:420px;overflow:auto;background:#1d2327;color:#f0f0f1;padding:12px;font-size:12px"></pre>
		</details>
		<script>
		(function () {
			var $ = function (id) { return document.getElementById(id); };
			var last = null;
			function copy(text, label) {
				var done = function () { $('ajra-diag-status').textContent = 'Copied ' + label; };
				if (navigator.clipboard) { navigator.clipboard.writeText(text).then(done); return; }
				var t = document.createElement('textarea'); t.value = text; document.body.appendChild(t); t.select(); document.execCommand('copy'); t.remove(); done();
			}
			function fieldsText(fields) { return fields.map(function (f) { return f.name + '\t' + f.type + '\t' + f.example; }).join('\n'); }
			$('ajra-diag-run').addEventListener('click', function () {
				var url = <?php echo wp_json_encode( rest_url( 'ajcore/v1/ops/rentec/diagnostics' ) ); ?>;
				url += (url.indexOf('?') > -1 ? '&' : '?') + 'resource=' + encodeURIComponent($('ajra-diag-resource').value) + '&account=' + encodeURIComponent($('ajra-diag-account').value) + '&limit=' + encodeURIComponent($('ajra-diag-limit').value);
				$('ajra-diag-status').textContent = 'Pulling…';
				fetch(url, { headers: { 'X-WP-Nonce': <?php echo wp_json_encode( wp_create_nonce( 'wp_rest' ) ); ?> }, credentials: 'same-origin' })
					.then(function (r) { return r.json().then(function (b) { return { ok: r.ok, b: b }; }); })
					.then(function (res) {
						if (!res.ok) { $('ajra-diag-status').textContent = res.b.message || 'Failed'; return; }
						last = res.b;
						var out = $('ajra-diag-out');
						out.style.display = 'block';
						out.textContent = JSON.stringify(res.b.rows, null, 2) + (res.b.detail ? '\n\n// single record #' + res.b.detail_id + (res.b.only_in_detail.length ? ' (only here: ' + res.b.only_in_detail.join(', ') + ')' : '') + '\n' + JSON.stringify(res.b.detail, null, 2) : '');
						$('ajra-diag-copy-rows').hidden = false;
						$('ajra-diag-copy-fields').hidden = false;
						$('ajra-diag-copy-record').hidden = !res.b.detail;
						$('ajra-diag-status').textContent = res.b.total + ' records · ' + res.b.fields.length + ' list fields' + (res.b.detail ? ' · ' + res.b.detail_fields.length + ' record fields' : '') + ' · ' + res.b.calls + ' call(s)';
					})
					.catch(function () { $('ajra-diag-status').textContent = 'Request failed'; });
			});
			$('ajra-diag-copy-rows').addEventListener('click', function () { if (last) { copy(JSON.stringify(last.rows, null, 2), 'rows'); } });
			$('ajra-diag-copy-record').addEventListener('click', function () { if (last && last.detail) { copy(JSON.stringify(last.detail, null, 2), 'record'); } });
			$('ajra-diag-copy-fields').addEventListener('click', function () { if (last) { copy(fieldsText(last.fields) + (last.detail ? '\n\n--- single record ---\n' + fieldsText(last.detail_fields) : ''), 'field list'); } });
		})();
		</script>
		<?php
	}

	// ── REST routes (same URLs as before) ───────────────────────────────────────

	public function register_routes() {
		$ns  = AJCore_Extensions::rest_namespace();
		$ops = array( 'AJCore_Extensions', 'can_manage_ops' );

		register_rest_route(
			$ns,
			'/ops/rentec',
			array(
				'methods'             => WP_REST_Server::READABLE,
				'callback'            => array( $this, 'get_ops_rentec_resource' ),
				'permission_callback' => $ops,
				'args'                => array(
					'account'  => array( 'required' => false, 'sanitize_callback' => 'sanitize_text_field' ),
					'resource' => array( 'required' => false, 'sanitize_callback' => 'sanitize_key' ),
					'statuses' => array( 'required' => false, 'sanitize_callback' => 'sanitize_text_field' ),
				),
			)
		);

		register_rest_route(
			$ns,
			'/ops/rentec/work-orders/(?P<id>\d+)',
			array(
				'methods'             => WP_REST_Server::READABLE,
				'callback'            => array( $this, 'get_ops_rentec_work_order' ),
				'permission_callback' => $ops,
			)
		);
		register_rest_route(
			$ns,
			'/ops/rentec/tenants/(?P<id>\d+)',
			array(
				'methods'             => WP_REST_Server::READABLE,
				'callback'            => array( $this, 'get_ops_rentec_tenant' ),
				'permission_callback' => $ops,
			)
		);
		register_rest_route(
			$ns,
			'/ops/rentec/tenants/overdue',
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => array( $this, 'get_ops_rentec_tenants_overdue' ),
				'permission_callback' => $ops,
			)
		);
		register_rest_route(
			$ns,
			'/ops/rentec/work-orders',
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => array( $this, 'create_ops_rentec_work_order' ),
				'permission_callback' => $ops,
			)
		);
		register_rest_route(
			$ns,
			'/ops/rentec/work-order-options',
			array(
				'methods'             => WP_REST_Server::READABLE,
				'callback'            => array( $this, 'get_ops_rentec_work_order_options' ),
				'permission_callback' => $ops,
			)
		);
		register_rest_route(
			$ns,
			'/ops/rentec/leads',
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => array( $this, 'create_ops_rentec_lead' ),
				'permission_callback' => $ops,
			)
		);
		register_rest_route(
			$ns,
			'/ops/rentec/vendors',
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => array( $this, 'create_ops_rentec_vendor' ),
				'permission_callback' => $ops,
			)
		);

		register_rest_route(
			$ns,
			'/ops/rentec/work-orders/(?P<id>\d+)/notes',
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => array( $this, 'add_ops_rentec_work_order_note' ),
				'permission_callback' => $ops,
				'args'                => array(
					'id'      => array( 'required' => true, 'sanitize_callback' => 'absint' ),
					'account' => array( 'required' => false, 'sanitize_callback' => 'sanitize_text_field' ),
					'note'    => array( 'required' => true, 'sanitize_callback' => 'sanitize_textarea_field' ),
					'private' => array( 'required' => false, 'sanitize_callback' => 'rest_sanitize_boolean' ),
				),
			)
		);
		register_rest_route(
			$ns,
			'/ops/rentec/work-orders/(?P<id>\d+)/email-vendor',
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => array( $this, 'email_ops_rentec_work_order_vendor' ),
				'permission_callback' => $ops,
				'args'                => array(
					'id'      => array( 'required' => true, 'sanitize_callback' => 'absint' ),
					'account' => array( 'required' => false, 'sanitize_callback' => 'sanitize_text_field' ),
					'to'      => array( 'required' => true, 'sanitize_callback' => 'sanitize_text_field' ),
					'subject' => array( 'required' => true, 'sanitize_callback' => 'sanitize_text_field' ),
					'body'    => array( 'required' => true, 'sanitize_callback' => 'sanitize_textarea_field' ),
				),
			)
		);
		register_rest_route(
			$ns,
			'/ops/rentec/work-orders/(?P<id>\d+)/attachments',
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => array( $this, 'upload_ops_rentec_work_order_attachment' ),
				'permission_callback' => $ops,
				'args'                => array(
					'id'      => array( 'required' => true, 'sanitize_callback' => 'absint' ),
					'account' => array( 'required' => false, 'sanitize_callback' => 'sanitize_text_field' ),
				),
			)
		);
	}

	public static function catalog( $catalog ) {
		$e = static function ( $method, $path, $purpose ) {
			return array( 'surface' => 'OPS', 'method' => $method, 'path' => $path, 'auth' => 'Admin', 'purpose' => $purpose, 'app' => 'OPS rentec' );
		};
		$catalog[] = $e( 'GET', '/ops/rentec', 'Rentec Direct resource list (resource, account, statuses; transactions need one of property_id|bank_id|category_id|renter_id, optional from/to dates) proxied live from Rentec API v3.' );
		$catalog[] = $e( 'GET', '/ops/rentec/work-orders/{id}', 'One Rentec work order with notes and files.' );
		$catalog[] = $e( 'GET', '/ops/rentec/tenants/{id}', 'One Rentec tenant.' );
		$catalog[] = $e( 'POST', '/ops/rentec/tenants/overdue', 'Overdue-balance calculation for the supplied Rentec tenants, with their court cost charges and payments (COURT #).' );
		$catalog[] = $e( 'POST', '/ops/rentec/work-orders', 'Creates a Rentec work order.' );
		$catalog[] = $e( 'GET', '/ops/rentec/work-order-options', 'Properties, vendors and categories for the work-order form.' );
		$catalog[] = $e( 'POST', '/ops/rentec/leads', 'Creates a Rentec lead (the API has no update/delete for leads).' );
		$catalog[] = $e( 'POST', '/ops/rentec/vendors', 'Creates a Rentec vendor.' );
		$catalog[] = $e( 'POST', '/ops/rentec/work-orders/{id}/notes', 'Adds a note to a Rentec work order.' );
		$catalog[] = $e( 'POST', '/ops/rentec/work-orders/{id}/email-vendor', 'Emails the vendor about a Rentec work order from the invoice mailbox.' );
		$catalog[] = $e( 'POST', '/ops/rentec/work-orders/{id}/attachments', 'Uploads an attachment to a Rentec work order.' );
		return $catalog;
	}

	private function get_rentec_accounts_for_ops() {
		$settings = function_exists( 'ajforms_get_settings' ) ? $this->get_settings() : get_option( 'ajforms_settings', array() );
		return array(
			'1' => array(
				'label' => sanitize_text_field( (string) ( $settings['rentec_account_label_1'] ?? 'Rentec Account 1' ) ),
				'key'   => (string) ( $settings['rentec_api_key'] ?? '' ),
				'web'   => self::rentec_web_base( $settings['rentec_account_number_1'] ?? '' ),
			),
			'2' => array(
				'label' => sanitize_text_field( (string) ( $settings['rentec_account_label_2'] ?? 'Rentec Account 2' ) ),
				'key'   => (string) ( $settings['rentec_api_key_2'] ?? '' ),
				'web'   => self::rentec_web_base( $settings['rentec_account_number_2'] ?? '' ),
			),
		);
	}

	/**
	 * Start of Rentec's own page URLs. One Rentec login can hold several accounts: /u/<account number>/ opens the page in
	 * the right one; without the number Rentec uses whichever account is active in the browser.
	 */
	private static function rentec_web_base( $number ) {
		$number = preg_replace( '/\D+/', '', (string) $number );
		return 'https://secure.rentecdirect.com/' . ( '' !== $number ? 'u/' . $number . '/' : '' ) . 'owners/';
	}

	/** rentec_web_base per account id, for features that only store the account id (Leases). @return array<string,string> */
	public static function web_bases() {
		return array_map( static function ( $account ) {
			return (string) $account['web'];
		}, self::instance()->get_rentec_accounts_for_ops() );
	}

	/** rentec_web_base of the account an API key belongs to. */
	private function rentec_web_base_for_key( $api_key ) {
		foreach ( $this->get_rentec_accounts_for_ops() as $account ) {
			if ( '' !== $account['key'] && $account['key'] === $api_key ) {
				return $account['web'];
			}
		}
		return self::rentec_web_base( '' );
	}

	/**
	 * Tenant (or other list) rows for every configured Rentec account, from the local copy when fresh. Used by the
	 * Suite Clients sync. Returns array( account id => array( 'label', 'rows' => list ) ) or a WP_Error when disabled.
	 */
	public static function rows_for_sync( $resource = 'tenants' ) {
		$self     = self::instance();
		$settings = function_exists( 'ajforms_get_settings' ) ? $self->get_settings() : get_option( 'ajforms_settings', array() );
		if ( '1' !== (string) ( $settings['rentec_enabled'] ?? '0' ) ) {
			return new WP_Error( 'ajcore_rentec_disabled', __( 'The Rentec integration is disabled.', 'ajcore-ra' ), array( 'status' => 409 ) );
		}
		$out = array();
		foreach ( $self->get_rentec_accounts_for_ops() as $id => $account ) {
			if ( '' === (string) $account['key'] ) {
				continue;
			}
			$body = $self->cached_rentec_for_ops( $self->rentec_list_url( $resource ), $account['key'], 600 );
			if ( is_wp_error( $body ) ) {
				return $body;
			}
			$rows = isset( $body['data'] ) && is_array( $body['data'] ) ? $body['data'] : ( array_values( $body ) === $body ? $body : array() );
			$out[ (string) $id ] = array( 'label' => (string) $account['label'], 'rows' => $rows );
		}
		return $out;
	}

	/**
	 * Residential units per account, from the synced property list: account id => property_id => array( label, address ).
	 * Residential = neither the unit nor any parent has Rentec's "commercial" type or is a RENTEC_PICKER_HIDDEN name
	 * (so no UPOS, virtual office, storage or registered agent). WP_Error when Rentec is off.
	 */
	public static function residential_units() {
		$accounts = self::rows_for_sync( 'properties' );
		if ( is_wp_error( $accounts ) ) {
			return $accounts;
		}
		$key    = static function ( $name ) {
			return preg_replace( '/[^a-z0-9]/', '', strtolower( (string) $name ) );
		};
		$hidden = array_map( $key, (array) apply_filters( 'ajcore_ra_rentec_picker_hidden', self::RENTEC_PICKER_HIDDEN ) );
		$out    = array();
		foreach ( $accounts as $account => $data ) {
			$by_id = array();
			foreach ( self::instance()->flatten_rentec_properties_for_ops( $data['rows'] ) as $row ) {
				$by_id[ absint( $row['property_id'] ?? 0 ) ] = $row;
			}
			$out[ $account ] = array();
			foreach ( $by_id as $id => $row ) {
				$skip = ! $id;
				for ( $up = $id, $depth = 0; $up && isset( $by_id[ $up ] ) && ! $skip && $depth < 10; $up = absint( $by_id[ $up ]['sub_of'] ?? 0 ), $depth++ ) {
					$skip = 'commercial' === strtolower( trim( (string) ( $by_id[ $up ]['ptype'] ?? '' ) ) ) || in_array( $key( $by_id[ $up ]['nickname'] ?? '' ), $hidden, true );
				}
				if ( $skip ) {
					continue;
				}
				$city    = implode( ', ', array_filter( array( (string) ( $row['city'] ?? '' ), (string) ( $row['state'] ?? '' ) ) ) );
				$address = implode( ', ', array_filter( array( trim( (string) ( $row['address'] ?? '' ) ), $city ) ) );
				$nick    = trim( (string) ( $row['nickname'] ?? '' ) );
				$out[ $account ][ $id ] = array( 'label' => sanitize_text_field( '' !== $nick ? $nick : $address ), 'address' => sanitize_text_field( $address ) );
			}
		}
		return $out;
	}

	private function get_rentec_account_for_ops_request( WP_REST_Request $request ) {
		$settings = function_exists( 'ajforms_get_settings' ) ? $this->get_settings() : get_option( 'ajforms_settings', array() );
		if ( '1' !== (string) ( $settings['rentec_enabled'] ?? '0' ) ) {
			return new WP_Error( 'ajcore_rentec_disabled', __( 'The Rentec integration is disabled.', 'ajcore-ra' ), array( 'status' => 409 ) );
		}
		$accounts = $this->get_rentec_accounts_for_ops();
		$account  = '2' === (string) $request->get_param( 'account' ) ? '2' : '1';
		if ( empty( $accounts[ $account ]['key'] ) && ! empty( $accounts[ '1' === $account ? '2' : '1' ]['key'] ) ) {
			$account = '1' === $account ? '2' : '1';
		}
		if ( empty( $accounts[ $account ]['key'] ) ) {
			return new WP_Error( 'ajcore_rentec_not_configured', __( 'The selected Rentec account does not have an API key.', 'ajcore-ra' ), array( 'status' => 409 ) );
		}
		return array( 'id' => $account, 'account' => $accounts[ $account ], 'accounts' => $accounts );
	}

	/**
	 * Rentec allows 60 calls a minute per API key, shared by every caller (screens, Sync now, the 10-minute background
	 * sync). Calls are counted per key across PHP processes (a short-lived transient of timestamps, approximate under
	 * races) and kept to RENTEC_CALL_BUDGET a minute: the background job waits for the window to free up; a screen or
	 * Sync now step gets a 429 at once instead of waiting (no long requests behind the proxy).
	 *
	 * @return true|WP_Error
	 */
	private function rentec_take_call_slot( $api_key ) {
		$key = 'ajra_rentec_calls_' . md5( $api_key );
		for ( $attempt = 0; $attempt < 3; $attempt++ ) {
			$now   = microtime( true );
			$calls = array_values( array_filter( (array) get_transient( $key ), static function ( $t ) use ( $now ) {
				return is_numeric( $t ) && $now - (float) $t < 60;
			} ) );
			if ( count( $calls ) < self::RENTEC_CALL_BUDGET ) {
				$calls[] = $now;
				set_transient( $key, $calls, 120 );
				return true;
			}
			$wait = (int) ceil( 60 - ( $now - (float) min( $calls ) ) ) + 1;
			if ( ! wp_doing_cron() ) {
				return new WP_Error( 'ajcore_rentec_rate_limited', sprintf( __( 'Rentec allows 60 requests a minute and that is used up. Try again in %d seconds.', 'ajcore-ra' ), max( 1, $wait ) ), array( 'status' => 429 ) );
			}
			sleep( min( 61, max( 1, $wait ) ) );
		}
		return new WP_Error( 'ajcore_rentec_rate_limited', __( 'Rentec allows 60 requests a minute and that is used up.', 'ajcore-ra' ), array( 'status' => 429 ) );
	}

	private function request_rentec_for_ops( $url, $api_key, $method = 'GET', $payload = null ) {
		$slot = $this->rentec_take_call_slot( $api_key );
		if ( is_wp_error( $slot ) ) {
			return $slot;
		}
		$this->rentec_live_calls++;
		$args = array(
			'method'      => $method,
			'headers'     => array(
				'Accept'       => 'application/json',
				'Content-Type' => 'application/json',
				'X-API-Key'    => $api_key,
			),
			'timeout'     => 15,
			'redirection' => 0,
		);
		if ( null !== $payload ) {
			$args['body'] = wp_json_encode( $payload );
		}
		$response = wp_remote_request( $url, $args );
		// Upstream failures answer 424, not 502: the proxy in front of the live site swaps 502 bodies for its own
		// "Bad Gateway" page, which hid Rentec's reason from AJOps. Rentec puts its reason in `error` (or `message`).
		if ( is_wp_error( $response ) ) {
			return new WP_Error( 'ajcore_rentec_request_failed', 'Rentec: ' . $response->get_error_message(), array( 'status' => 424 ) );
		}
		$status = (int) wp_remote_retrieve_response_code( $response );
		$body   = json_decode( wp_remote_retrieve_body( $response ), true );
		if ( $status < 200 || $status >= 300 || ! is_array( $body ) ) {
			$reason  = is_array( $body ) ? ( $body['error'] ?? $body['message'] ?? $body['errors'] ?? '' ) : '';
			$reason  = is_array( $reason ) ? implode( '; ', array_map( 'strval', array_map( static function ( $item ) { return is_array( $item ) ? wp_json_encode( $item ) : $item; }, $reason ) ) ) : (string) $reason;
			// `details` says what is wrong with each field: { "bank_id": "..." }, or a plain list.
			$details = array();
			foreach ( is_array( $body ) ? (array) ( $body['details'] ?? array() ) : array() as $field => $problem ) {
				$problem   = is_array( $problem ) ? wp_json_encode( $problem ) : (string) $problem;
				$details[] = is_int( $field ) ? $problem : $field . ': ' . $problem;
			}
			if ( $details ) {
				$reason = ( '' !== $reason ? $reason . ' - ' : '' ) . implode( '; ', $details );
			}
			$message = '' !== $reason
				? sprintf( __( 'Rentec (HTTP %1$d): %2$s', 'ajcore-ra' ), $status, sanitize_text_field( $reason ) )
				: sprintf( __( 'Rentec returned HTTP status %d.', 'ajcore-ra' ), $status );
			return new WP_Error( 'ajcore_rentec_response_failed', $message, array( 'status' => 429 === $status ? 429 : 424 ) );
		}
		if ( 'GET' !== strtoupper( (string) $method ) ) {
			if ( isset( $payload['note'] ) && preg_match( '#/work_orders/(\d+)/notes$#', $url, $m ) ) {
				AJCore_RA_WO_Vendor::remember_note( $this->rentec_account_of_key( $api_key ), (int) $m[1], $payload['note'], ! empty( $payload['private'] ) );
			}
			$this->refresh_rentec_after_write( $url, $api_key );
		}
		return $body;
	}

	// ── Local copy of Rentec data ───────────────────────────────────────────────
	// Rentec's v3 list endpoints cannot be paged and every call costs ~1-3 s (60 calls/min per key), so each list
	// is stored in a local table (aj_rentec_cache) and screens read from it. It is refreshed by: a background job
	// every 10 minutes, the "Sync now" button, the per-screen Refresh button, and right after any create, note or
	// upload (only the affected lists). Rentec's API cannot edit existing records, so nothing else needs pushing.

	private $rentec_bypass_cache = false;

	/** Expenses with no "WO #" in any text field, filled by rentec_work_order_expenses, used by match_unlinked_wo_expense. */
	private $rentec_unlinked_wo_expenses = array();

	/** Every expense read by rentec_work_order_expenses, keyed by transaction_id (for the work-order note link). */
	private $rentec_wo_expenses_by_txn = array();

	/** Live Rentec calls made while answering this request (a screen read from the local copy makes none). */
	private $rentec_live_calls = 0;

	/** Rentec calls a minute per API key AJCore-RA allows itself (Rentec's cap is 60; the rest is headroom). */
	const RENTEC_CALL_BUDGET = 50;

	/** Lists already fetched live in this PHP request (url + key), so Refresh asks Rentec for each one once. */
	private $rentec_request_memo = array();

	/** A stored copy older than this is treated as missing and re-fetched live (the background job normally keeps it far fresher). */
	private function rentec_cache_max_age() {
		return (int) apply_filters( 'ajcore_ra_rentec_cache_max_age', 30 * MINUTE_IN_SECONDS );
	}

	private function rentec_cache_table() {
		global $wpdb;
		return $wpdb->prefix . 'aj_rentec_cache';
	}

	private function ensure_rentec_cache_table() {
		static $done = false;
		if ( $done ) {
			return;
		}
		$done = true;
		if ( (int) get_option( 'ajcore_ra_rentec_cache_table', 0 ) >= 1 ) {
			return;
		}
		global $wpdb;
		require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		$table = $this->rentec_cache_table();
		dbDelta( "CREATE TABLE {$table} (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			key_hash char(32) NOT NULL,
			cache_key char(32) NOT NULL,
			resource varchar(40) NOT NULL DEFAULT '',
			url text NOT NULL,
			body longtext NOT NULL,
			records int(11) NOT NULL DEFAULT 0,
			synced_at datetime NOT NULL,
			PRIMARY KEY  (id),
			UNIQUE KEY entry (key_hash,cache_key),
			KEY resource (resource)
		) {$wpdb->get_charset_collate()};" );
		update_option( 'ajcore_ra_rentec_cache_table', 1, false );
	}

	/** Same URL with its query sorted, so equal requests share one stored copy. */
	private function normalize_rentec_url( $url ) {
		$parts = wp_parse_url( $url );
		$query = array();
		if ( ! empty( $parts['query'] ) ) {
			parse_str( $parts['query'], $query );
			ksort( $query );
		}
		return ( $parts['scheme'] ?? 'https' ) . '://' . ( $parts['host'] ?? '' ) . ( $parts['path'] ?? '' ) . ( $query ? '?' . http_build_query( $query ) : '' );
	}

	/** "6513 Quarterbridge Lane, Charlotte, NC" -> "6513 Quarterbridge Ln" (street only, USPS suffixes, no periods). */
	private static function short_street( $address ) {
		$street = trim( explode( ',', (string) $address )[0] );
		$map    = array( 'Lane' => 'Ln', 'Drive' => 'Dr', 'Place' => 'Pl', 'Street' => 'St', 'Avenue' => 'Ave', 'Road' => 'Rd', 'Court' => 'Ct', 'Circle' => 'Cir', 'Boulevard' => 'Blvd', 'Trace' => 'Trce', 'Springs' => 'Spgs', 'Parkway' => 'Pkwy', 'Terrace' => 'Ter', 'Highway' => 'Hwy', 'Acres' => 'Acres', 'View' => 'Vw' );
		foreach ( $map as $long => $short ) {
			$street = preg_replace( '/\b' . $long . '\b\.?/i', $short, $street );
		}
		return preg_replace( '/\b(Ln|Dr|Pl|St|Ave|Rd|Ct|Cir|Blvd|Trce|Spgs|Pkwy|Ter|Hwy|Vw)\./', '$1', $street );
	}

	/** "Nicole Graham" -> "N. Graham"; one-word names and companies (LLC, Inc…) stay as they are. */
	private static function short_person( $name ) {
		$name  = trim( (string) $name );
		$parts = preg_split( '/\s+/', $name );
		if ( count( $parts ) < 2 || preg_match( '/\b(LLC|Inc|Corp|Company|Co|LTD|PLLC)\b\.?/i', $name ) ) {
			return $name;
		}
		return strtoupper( mb_substr( $parts[0], 0, 1 ) ) . '. ' . implode( ' ', array_slice( $parts, 1 ) );
	}

	/** A URL the background Rentec Sync stores (see rentec_sync_plan / rentec_wo_invoice_urls), so its copy stays current. */
	private function rentec_url_is_synced( $url ) {
		$resource = $this->rentec_resource_of( $url );
		if ( 'transactions' === $resource ) {
			parse_str( (string) wp_parse_url( $url, PHP_URL_QUERY ), $query );
			ksort( $query );
			return array( 'bank_id', 'page' ) === array_keys( $query ) && '1' === (string) $query['page'];
		}
		// The sync keeps only the plain files list; one tenant's, property's or work order's list follows the max age.
		if ( 'files' === $resource && wp_parse_url( $url, PHP_URL_QUERY ) ) {
			return false;
		}
		return isset( $this->rentec_sync_plan()[ $resource ] ) || 'work_orders' === $resource;
	}

	/**
	 * Each active bank's ledger, page 1 with no dates (Rentec's default: last 12 months): where work-order invoices
	 * ("WO #" in Memo) are found. Kept by Rentec Sync's wo_invoices step, read by rentec_work_order_expenses.
	 */
	private function rentec_wo_invoice_urls( $api_key ) {
		$banks = $this->cached_rentec_for_ops( $this->rentec_list_url( 'banks' ), $api_key, 600 );
		$urls  = array();
		foreach ( is_wp_error( $banks ) ? array() : (array) ( $banks['data'] ?? array() ) as $bank ) {
			if ( is_array( $bank ) && ! empty( $bank['bank_id'] ) && empty( $bank['archived'] ) ) {
				$urls[ absint( $bank['bank_id'] ) ] = add_query_arg( array( 'bank_id' => absint( $bank['bank_id'] ), 'page' => 1 ), 'https://secure.rentecdirect.com/api/v3/transactions' );
			}
		}
		return $urls;
	}

	/** First path segment after /api/v3/ ("transactions/expense" -> "transactions"). */
	private function rentec_resource_of( $url ) {
		$path = (string) wp_parse_url( $url, PHP_URL_PATH );
		$path = preg_replace( '#^.*/api/v3/#', '', $path );
		$seg  = explode( '/', trim( $path, '/' ) );
		return sanitize_key( (string) $seg[0] );
	}

	private function store_rentec_cache( $url, $api_key, array $body ) {
		global $wpdb;
		$this->ensure_rentec_cache_table();
		$url = $this->normalize_rentec_url( $url );
		$wpdb->query( $wpdb->prepare( // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			"INSERT INTO `{$this->rentec_cache_table()}` (key_hash,cache_key,resource,url,body,records,synced_at) VALUES (%s,%s,%s,%s,%s,%d,%s)
			 ON DUPLICATE KEY UPDATE body=VALUES(body),records=VALUES(records),synced_at=VALUES(synced_at),url=VALUES(url),resource=VALUES(resource)",
			md5( $api_key ),
			md5( $url ),
			$this->rentec_resource_of( $url ),
			$url,
			wp_json_encode( $body ),
			isset( $body['data'] ) && is_array( $body['data'] ) ? count( $body['data'] ) : 0,
			gmdate( 'Y-m-d H:i:s' )
		) );
	}

	private function read_rentec_cache( $url, $api_key ) {
		global $wpdb;
		$this->ensure_rentec_cache_table();
		return $wpdb->get_row( $wpdb->prepare( // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			"SELECT body, synced_at FROM `{$this->rentec_cache_table()}` WHERE key_hash=%s AND cache_key=%s",
			md5( $api_key ),
			md5( $this->normalize_rentec_url( $url ) )
		) );
	}

	/** GET through the local copy. Falls back to a live call (and stores it) when missing, too old, or bypassed; serves the old copy if Rentec is unreachable. */
	private function cached_rentec_for_ops( $url, $api_key, $ttl = 0 ) {
		$memo_key = md5( $api_key . '|' . $url );
		if ( isset( $this->rentec_request_memo[ $memo_key ] ) ) {
			return $this->rentec_request_memo[ $memo_key ];
		}
		$row = $this->read_rentec_cache( $url, $api_key );
		// Like Stripe: screens read the local copy and never wait on Rentec. Lists the 10-minute Rentec Sync keeps
		// fresh are served at any age; anything else falls back to the general max age. Rentec is called only when
		// there is no copy yet, the copy was expired after a write (expire_rentec_cache), or Refresh asked for it.
		// $ttl is kept for callers but no longer shortens the age.
		$synced_at = $row ? strtotime( $row->synced_at . ' UTC' ) : 0;
		$expired   = $row && $synced_at < strtotime( '2001-01-01 UTC' );
		$fresh     = $row && ( $this->rentec_url_is_synced( $url ) || ( time() - $synced_at ) <= $this->rentec_cache_max_age() );
		if ( $row && ! $this->rentec_bypass_cache && ! $expired && $fresh ) {
			$hit = json_decode( $row->body, true );
			if ( is_array( $hit ) ) {
				return $hit;
			}
		}
		$body = $this->request_rentec_for_ops( $url, $api_key );
		if ( ! is_wp_error( $body ) ) {
			$this->store_rentec_cache( $url, $api_key, $body );
			$this->rentec_request_memo[ $memo_key ] = $body;
			return $body;
		}
		if ( $row ) {
			$stale = json_decode( $row->body, true );
			if ( is_array( $stale ) ) {
				return $stale;
			}
		}
		return $body;
	}

	private function rentec_account_of_key( $api_key ) {
		foreach ( $this->get_rentec_accounts_for_ops() as $id => $account ) {
			if ( (string) ( $account['key'] ?? '' ) === (string) $api_key ) {
				return (string) $id;
			}
		}
		return '1';
	}

	/** After a successful create/note/upload, re-fetch the stored lists it can change so the screens show it straight away. */
	private function refresh_rentec_after_write( $url, $api_key ) {
		$map = array(
			'work_orders'  => array( 'work_orders' ),
			'leads'        => array( 'leads' ),
			'vendors'      => array( 'vendors' ),
			'properties'   => array( 'properties' ),
			'tenants'      => array( 'tenants' ),
			'leases'       => array( 'leases', 'tenants' ),
			'transactions' => array( 'transactions' ),
			'messages'     => array( 'messages' ),
			'files'        => array( 'files' ),
		);
		// Rentec never returns notes: nothing stored from Rentec changes (AJCore_RA_WO_Vendor::remember_note has the copy).
		if ( preg_match( '#/work_orders/\d+/notes$#', (string) wp_parse_url( $url, PHP_URL_PATH ) ) ) {
			return;
		}
		$resource = $this->rentec_resource_of( $url );
		if ( 'transactions' === $resource || 'files' === $resource ) {
			// Transaction lists are stored per bank/property and date range (dozens of copies); refetching them all made a
			// save take ~10 s and risks the 60/min limit. Mark them out of date instead; each reloads when next viewed.
			$this->expire_rentec_cache( 'transactions', $api_key );
			if ( 'files' === $resource ) {
				$this->refresh_rentec_cache_resources( array( 'files' ), $api_key );
			}
			return;
		}
		if ( isset( $map[ $resource ] ) ) {
			$this->refresh_rentec_cache_resources( $map[ $resource ], $api_key );
		}
	}

	/** Marks every stored copy of a resource out of date (kept as the fallback if Rentec fails); the next read refetches. */
	private function expire_rentec_cache( $resource, $api_key ) {
		global $wpdb;
		$this->ensure_rentec_cache_table();
		$wpdb->query( $wpdb->prepare( // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			"UPDATE `{$this->rentec_cache_table()}` SET synced_at = '2000-01-01 00:00:00' WHERE key_hash = %s AND resource = %s",
			md5( $api_key ),
			$resource
		) );
	}

	private function refresh_rentec_cache_resources( array $resources, $api_key ) {
		global $wpdb;
		$this->ensure_rentec_cache_table();
		$place = implode( ',', array_fill( 0, count( $resources ), '%s' ) );
		$urls  = $wpdb->get_col( $wpdb->prepare( // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			"SELECT url FROM `{$this->rentec_cache_table()}` WHERE key_hash=%s AND resource IN ({$place})",
			array_merge( array( md5( $api_key ) ), $resources )
		) );
		foreach ( (array) $urls as $stored_url ) {
			if ( preg_match( '#/api/v3/[a-z_]+/\d+$#', $stored_url ) ) {
				continue; // single-record copies are refreshed by the sync or a note, not by every create
			}
			if ( 'files' === $this->rentec_resource_of( $stored_url ) && wp_parse_url( $stored_url, PHP_URL_QUERY ) ) {
				// One list per tenant, property, vendor, work order and bank year (see rentec_file_targets). A new file is
				// in the plain list; its own list is marked out of date by the upload (expire_rentec_file_lists).
				continue;
			}
			$body = $this->request_rentec_for_ops( $stored_url, $api_key );
			if ( ! is_wp_error( $body ) ) {
				$this->store_rentec_cache( $stored_url, $api_key, $body );
			}
		}
	}

	/** The Rentec lists to keep local, in sync order. resource => list of exact URLs the screens and counts request. */
	private function rentec_sync_plan() {
		$plan = array();
		// No 'messages': its screen was removed 2026-12-16.
		// No 'transactions': Rentec rejects an unfiltered transactions list (HTTP 400 "Must specify either property_id,
		// renter_id, bank_id, or category_id"), so the Transactions tab fetches one filtered ledger on demand instead.
		foreach ( array( 'work_orders', 'tenants', 'leads', 'applications', 'vendors', 'properties', 'owners', 'leases', 'files', 'accounts', 'products', 'banks' ) as $resource ) {
			$plan[ $resource ] = array( $this->rentec_list_url( $resource ) );
		}
		$base                   = 'https://secure.rentecdirect.com/api/v3/';
		$plan['applications'][] = add_query_arg( 'status', 'Unread', $base . 'applications' );
		// Work-order invoices: every bank's ledger, after 'banks' (the URLs come from the bank list; see sync_rentec_resource).
		$plan['wo_invoices'] = array();
		// Files older than Rentec's newest 100: a few lists per run, after everything they are looked up by.
		$plan['file_lists'] = array();
		return $plan;
	}

	/** The URL a screen requests for a resource's list (also what the counts and the sync use, so they share one stored copy). */
	private function rentec_list_url( $resource ) {
		$url = 'https://secure.rentecdirect.com/api/v3/' . $resource;
		if ( 'properties' === $resource ) {
			$url = add_query_arg( 'include_subunits', 'true', $url );
		} elseif ( 'messages' === $resource ) {
			$url = add_query_arg( 'page_size', 100, $url );
		} elseif ( 'work_orders' === $resource ) {
			$url = add_query_arg( 'age', '3650d', $url );
		}
		return $url;
	}

	/** Syncs one resource for one account key live; returns records stored or a WP_Error. */
	private function sync_rentec_resource( $resource, $api_key ) {
		$plan = $this->rentec_sync_plan();
		if ( ! isset( $plan[ $resource ] ) ) {
			return new WP_Error( 'ajcore_rentec_kind', __( 'Unknown Rentec resource.', 'ajcore-ra' ), array( 'status' => 400 ) );
		}
		if ( 'file_lists' === $resource ) {
			return $this->read_rentec_file_lists( $api_key );
		}
		$records = 0;
		$urls    = 'wo_invoices' === $resource ? array_values( $this->rentec_wo_invoice_urls( $api_key ) ) : $plan[ $resource ];
		foreach ( $urls as $url ) {
			$body = $this->request_rentec_for_ops( $url, $api_key );
			if ( is_wp_error( $body ) ) {
				return $body;
			}
			$this->store_rentec_cache( $url, $api_key, $body );
			$records = max( $records, isset( $body['data'] ) && is_array( $body['data'] ) ? count( $body['data'] ) : 0 );
			// Keep a local copy of each not-yet-closed work order, so its page opens without a Rentec call (capped). A closed
			// one is only re-read when a copy from before it was closed (or last changed) is stored.
			if ( 'work_orders' === $resource ) {
				$fetched = 0;
				foreach ( (array) ( $body['data'] ?? array() ) as $wo ) {
					if ( $fetched >= 30 || ! is_array( $wo ) || empty( $wo['workorder_id'] ) ) {
						continue;
					}
					$detail_url = 'https://secure.rentecdirect.com/api/v3/work_orders/' . absint( $wo['workorder_id'] );
					// Unchanged since the stored copy (same last_modified): no call. Rentec's 60/minute cap is shared.
					$stored = $this->read_rentec_cache( $detail_url, $api_key );
					if ( 'Closed' === ( $wo['status'] ?? '' ) && ( ! $stored || '' === (string) ( $wo['last_modified'] ?? '' ) ) ) {
						continue;
					}
					if ( $stored && '' !== (string) ( $wo['last_modified'] ?? '' ) ) {
						$stored_body = json_decode( $stored->body, true );
						$stored_wo   = is_array( $stored_body ) ? ( $stored_body['data'] ?? $stored_body ) : array();
						if ( is_array( $stored_wo ) && (string) ( $stored_wo['last_modified'] ?? '' ) === (string) $wo['last_modified'] ) {
							continue;
						}
					}
					$detail     = $this->request_rentec_for_ops( $detail_url, $api_key );
					if ( ! is_wp_error( $detail ) ) {
						$this->store_rentec_cache( $detail_url, $api_key, $detail );
					}
					$fetched++;
				}
			}
		}
		update_option( 'ajcore_ra_rentec_last_sync', time(), false );
		do_action( 'ajcore_ra_rentec_resource_synced', $resource ); // e.g. Suite Clients re-track leases from the fresh copy
		return $records;
	}

	/** Background job: sync every resource for every configured account. */
	public static function run_scheduled_sync() {
		$rentec   = self::instance();
		$settings = $rentec->get_settings();
		if ( '1' !== (string) ( $settings['rentec_enabled'] ?? '0' ) ) {
			return;
		}
		if ( function_exists( 'set_time_limit' ) ) {
			@set_time_limit( 300 ); // phpcs:ignore Squiz.PHP.DiscouragedFunctions.Discouraged
		}
		foreach ( $rentec->get_rentec_accounts_for_ops() as $account ) {
			if ( empty( $account['key'] ) ) {
				continue;
			}
			foreach ( array_keys( $rentec->rentec_sync_plan() ) as $resource ) {
				$rentec->sync_rentec_resource( $resource, $account['key'] );
			}
		}
	}

	public static function cron_schedules( $schedules ) {
		$schedules['ajra_ten_minutes'] = array( 'interval' => 10 * MINUTE_IN_SECONDS, 'display' => __( 'Every 10 minutes', 'ajcore-ra' ) );
		return $schedules;
	}

	public static function ensure_sync_scheduled() {
		if ( ! wp_next_scheduled( 'ajcore_ra_rentec_sync' ) ) {
			wp_schedule_event( time() + 120, 'ajra_ten_minutes', 'ajcore_ra_rentec_sync' );
		}
	}

	/** What is stored and how old, plus the steps the Sync now button walks through. */
	public function get_ops_rentec_sync_status( WP_REST_Request $request ) {
		$selected = $this->get_rentec_account_for_ops_request( $request );
		if ( is_wp_error( $selected ) ) {
			return $selected;
		}
		global $wpdb;
		$this->ensure_rentec_cache_table();
		$steps   = array();
		$entries = array();
		foreach ( $selected['accounts'] as $id => $account ) {
			if ( empty( $account['key'] ) ) {
				continue;
			}
			foreach ( array_keys( $this->rentec_sync_plan() ) as $resource ) {
				$steps[] = array( 'account' => (string) $id, 'resource' => $resource );
			}
			$rows = $wpdb->get_results( $wpdb->prepare( "SELECT resource, MAX(synced_at) AS synced_at, MAX(records) AS records FROM `{$this->rentec_cache_table()}` WHERE key_hash=%s GROUP BY resource", md5( $account['key'] ) ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			foreach ( (array) $rows as $row ) {
				$entries[] = array( 'account' => (string) $id, 'resource' => $row['resource'], 'synced_at' => strtotime( $row['synced_at'] . ' UTC' ), 'records' => (int) $row['records'] );
			}
		}
		return rest_ensure_response( array(
			'steps'            => $steps,
			'entries'          => $entries,
			'last_synced'      => $entries ? max( wp_list_pluck( $entries, 'synced_at' ) ) : 0,
			'oldest'           => $entries ? min( wp_list_pluck( $entries, 'synced_at' ) ) : 0,
			'interval_minutes' => 10,
			'next_scheduled'   => (int) wp_next_scheduled( 'ajcore_ra_rentec_sync' ),
			'now'              => time(),
		) );
	}

	/** Sync one resource for one account (the Sync now button calls this once per step). */
	public function run_ops_rentec_sync( WP_REST_Request $request ) {
		$selected = $this->get_rentec_account_for_ops_request( $request );
		if ( is_wp_error( $selected ) ) {
			return $selected;
		}
		$account  = (string) $request->get_param( 'account' );
		$resource = sanitize_key( (string) $request->get_param( 'resource' ) );
		if ( empty( $selected['accounts'][ $account ]['key'] ) ) {
			return new WP_Error( 'ajcore_rentec_not_configured', __( 'That Rentec account does not have an API key.', 'ajcore-ra' ), array( 'status' => 409 ) );
		}
		$records = $this->sync_rentec_resource( $resource, $selected['accounts'][ $account ]['key'] );
		if ( is_wp_error( $records ) ) {
			return $records;
		}
		return rest_ensure_response( array( 'account' => $account, 'resource' => $resource, 'records' => $records ) );
	}

	/** Flatten Rentec multi-unit properties and inherit blank sub-unit addresses from the parent. */
	/** bank_id => true for the account's holding bank(s) (RENTEC_UNPAID_BANK_NAME). */
	private function rentec_unpaid_bank_ids( $api_key ) {
		$needle = strtolower( (string) apply_filters( 'ajcore_ra_rentec_unpaid_bank_name', self::RENTEC_UNPAID_BANK_NAME ) );
		$banks  = $this->cached_rentec_for_ops( $this->rentec_list_url( 'banks' ), $api_key, 600 );
		$ids    = array();
		if ( '' !== $needle && ! is_wp_error( $banks ) ) {
			foreach ( (array) ( $banks['data'] ?? array() ) as $bank ) {
				if ( is_array( $bank ) && empty( $bank['archived'] ) && false !== strpos( strtolower( (string) ( $bank['account_name'] ?? '' ) ), $needle ) ) {
					$ids[ absint( $bank['bank_id'] ?? 0 ) ] = true;
				}
			}
		}
		return $ids;
	}

	/** Adds `_ledger_hidden` (true = leave out of the Transactions/expense property picker) and `_ledger_group` (the picker
	 * group a unit belongs to, else 0) per RENTEC_PICKER_* above. */
	private function mark_rentec_ledger_picker( array $rows ) {
		$key    = static function ( $name ) {
			return preg_replace( '/[^a-z0-9]/', '', strtolower( (string) $name ) );
		};
		$groups = array_map( $key, (array) apply_filters( 'ajcore_ra_rentec_picker_groups', self::RENTEC_PICKER_GROUPS ) );
		$hidden = array_map( $key, (array) apply_filters( 'ajcore_ra_rentec_picker_hidden', self::RENTEC_PICKER_HIDDEN ) );
		$names  = array();
		$parent = array();
		foreach ( $rows as $row ) {
			if ( is_array( $row ) && ! empty( $row['property_id'] ) ) {
				$names[ absint( $row['property_id'] ) ]  = $key( $row['nickname'] ?? '' );
				$parent[ absint( $row['property_id'] ) ] = absint( $row['sub_of'] ?? 0 );
			}
		}
		foreach ( $rows as &$row ) {
			if ( ! is_array( $row ) ) {
				continue;
			}
			$hide  = in_array( $key( $row['nickname'] ?? '' ), $hidden, true );
			$group = 0;
			// Any ancestor that is hidden or a group hides this unit; `_ledger_group` = the group's property_id.
			for ( $up = $parent[ absint( $row['property_id'] ?? 0 ) ] ?? 0, $depth = 0; $up && ! $hide && $depth < 10; $up = $parent[ $up ] ?? 0, $depth++ ) {
				if ( in_array( $names[ $up ] ?? '', $hidden, true ) ) {
					$hide  = true;
					$group = 0;
				} elseif ( in_array( $names[ $up ] ?? '', $groups, true ) ) {
					$group = $up;
				}
			}
			foreach ( self::RENTEC_PICKER_HIDDEN_CONTAINS as $needle ) {
				$hide = $hide || false !== stripos( (string) ( $row['nickname'] ?? '' ), $needle );
			}
			// Excluded by name (or under an excluded parent): out everywhere. Otherwise a group's unit: hidden from the
			// picker but its transactions count under the group in "All properties".
			$row['_ledger_group']  = $hide ? 0 : $group;
			$row['_ledger_hidden'] = $hide || $group;
		}
		unset( $row );
		return $rows;
	}

	private function flatten_rentec_properties_for_ops( $rows ) {
		$flattened = array();
		$seen      = array();
		// include_subunits returns each unit twice: at the top level (sub_of set) and nested under its parent. Keep one.
		$collect = function ( $properties, $parent_id = 0 ) use ( &$collect, &$flattened, &$seen ) {
			foreach ( (array) $properties as $property ) {
				if ( ! is_array( $property ) ) continue;
				$subunits = isset( $property['subunits'] ) && is_array( $property['subunits'] ) ? $property['subunits'] : array();
				unset( $property['subunits'] );
				if ( $parent_id && empty( $property['sub_of'] ) ) $property['sub_of'] = $parent_id;
				$id = absint( $property['property_id'] ?? 0 );
				if ( $id && isset( $seen[ $id ] ) ) {
					$collect( $subunits, $id );
					continue;
				}
				$seen[ $id ] = true;
				$flattened[] = $property;
				$collect( $subunits, absint( $property['property_id'] ?? 0 ) );
			}
		};
		$collect( $rows );
		$by_id = array();
		foreach ( $flattened as $property ) {
			if ( ! empty( $property['property_id'] ) ) $by_id[ absint( $property['property_id'] ) ] = $property;
		}
		foreach ( $flattened as &$property ) {
			$parent_id = absint( $property['sub_of'] ?? 0 );
			$parent = $parent_id ? ( $by_id[ $parent_id ] ?? array() ) : array();
			if ( ! $parent ) continue;
			foreach ( array( 'address', 'city', 'state', 'zip' ) as $address_field ) {
				if ( empty( $property[ $address_field ] ) && ! empty( $parent[ $address_field ] ) ) $property[ $address_field ] = $parent[ $address_field ];
			}
			$property['_parent_property_id'] = $parent_id;
			$property['_parent_nickname'] = sanitize_text_field( (string) ( $parent['nickname'] ?? '' ) );
		}
		unset( $property );
		return $flattened;
	}

	/**
	 * Tenants tab, for AJOps and wp-admin alike:
	 *  _active       not archived and linked to a unit without a past move-out
	 *  _group        the building or program of that unit (UPOS, UPOS_VO, SCPB…), else Residential or Other
	 *  _place        street and unit ("304 Ardale Dr. Unit 1A"); Rentec's own name for such a unit is just "1A"
	 *  _premises     the same with city, state and ZIP, for the late rent notice
	 *  _property_id  that unit, so people living at one residential property are listed together
	 *  _last_notice  date of the last late rent notice
	 *  _rentec_url   Rentec's page for the tenant
	 */
	private function label_rentec_tenants_for_ops( array $rows, $api_key, $account ) {
		$key   = static function ( $name ) {
			return preg_replace( '/[^a-z0-9]/', '', strtolower( (string) $name ) );
		};
		$named = array();
		foreach ( array_merge( (array) apply_filters( 'ajcore_ra_rentec_picker_groups', self::RENTEC_PICKER_GROUPS ), (array) apply_filters( 'ajcore_ra_rentec_picker_hidden', self::RENTEC_PICKER_HIDDEN ) ) as $name ) {
			$named[ $key( $name ) ] = (string) $name;
		}
		$body  = $this->cached_rentec_for_ops( add_query_arg( 'include_subunits', 'true', 'https://secure.rentecdirect.com/api/v3/properties' ), $api_key, 600 );
		$units = array();
		foreach ( is_wp_error( $body ) ? array() : $this->flatten_rentec_properties_for_ops( $body['data'] ?? array() ) as $unit ) {
			$units[ absint( $unit['property_id'] ?? 0 ) ] = $unit;
		}
		$notices = AJCore_RA_Late_Notice::last_sent( $account );
		$web     = $this->rentec_web_base_for_key( $api_key );
		$today   = gmdate( 'Y-m-d' );
		foreach ( $rows as &$row ) {
			if ( ! is_array( $row ) ) {
				continue;
			}
			$rented  = array_values( array_filter( (array) ( $row['properties'] ?? array() ), 'is_array' ) );
			$current = array_values( array_filter( $rented, static function ( $home ) use ( $today ) {
				$out = substr( (string) ( $home['move_out'] ?? '' ), 0, 10 );
				return '' === $out || '0000-00-00' === $out || $out >= $today;
			} ) );
			$home  = $current[0] ?? $rented[0] ?? array();
			$id    = absint( $home['property_id'] ?? 0 );
			$unit  = $units[ $id ] ?? $home;
			$group = $home ? ( isset( $units[ $id ] ) ? 'Residential' : 'Other' ) : 'No property';
			for ( $up = $id, $depth = 0; $up && isset( $units[ $up ] ) && $depth < 10; $up = absint( $units[ $up ]['sub_of'] ?? 0 ), $depth++ ) {
				$name = $key( $units[ $up ]['nickname'] ?? '' );
				if ( isset( $named[ $name ] ) ) {
					$group = $named[ $name ];
					break;
				}
				if ( 'commercial' === strtolower( trim( (string) ( $units[ $up ]['ptype'] ?? '' ) ) ) ) {
					$group = 'Other';
				}
			}

			$line = array();
			foreach ( array( 'address', 'address2', 'city', 'state', 'zip' ) as $field ) {
				$line[ $field ] = trim( (string) ( $unit[ $field ] ?? '' ), " ,\t\n" );
			}
			// An apartment ("1A") often has only its building's address: name the unit too.
			$code = trim( (string) ( $unit['nickname'] ?? '' ) );
			if ( ! empty( $unit['sub_of'] ) && '' !== $line['address'] && preg_match( '/^#?[\w-]{1,6}$/', $code ) && ! preg_match( '/(?<![a-z0-9])' . preg_quote( ltrim( $code, '#' ), '/' ) . '(?![a-z0-9])/i', $line['address'] . ' ' . $line['address2'] ) ) {
				$line['address'] .= ' Unit ' . ltrim( $code, '#' );
			}
			$place = '' !== $line['address'] ? implode( ', ', array_filter( array( $line['address'], $line['address2'] ) ) ) : $code;

			$row['_property_id'] = $id;
			$row['_active']      = $current && empty( $row['archived'] );
			$row['_group']       = sanitize_text_field( $group );
			$row['_place']       = sanitize_text_field( $place );
			$row['_premises']    = '' !== $line['address'] ? sanitize_text_field( implode( ', ', array_filter( $line ) ) ) : '';
			$row['_last_notice'] = $notices[ absint( $row['renter_id'] ?? 0 ) ] ?? '';
			$row['_rentec_url']  = $web . self::RENTEC_TENANT_PAGE;
		}
		unset( $row );
		return $rows;
	}

	/** Vacant units: not archived, not a building with units under it, and no renter without a past move-out. */
	private function count_vacant_rentec_units( $properties ) {
		$parents = array();
		foreach ( $properties as $property ) {
			if ( ! empty( $property['sub_of'] ) ) $parents[ absint( $property['sub_of'] ) ] = true;
		}
		$today  = gmdate( 'Y-m-d' );
		$vacant = 0;
		foreach ( $properties as $property ) {
			if ( ! empty( $property['archived'] ) || isset( $parents[ absint( $property['property_id'] ?? 0 ) ] ) ) continue;
			$occupied = false;
			foreach ( (array) ( $property['renters'] ?? array() ) as $renter ) {
				$out = is_array( $renter ) ? substr( (string) ( $renter['move_out'] ?? '' ), 0, 10 ) : '';
				if ( '' === $out || $out >= $today ) {
					$occupied = true;
					break;
				}
			}
			if ( ! $occupied ) $vacant++;
		}
		return $vacant;
	}

	// ── Extra Rentec resources: messages, files, properties, tenants, leases, expenses, notes ──
	// Rentec's v3 "write" is create-only (no update/delete) apart from sticky notes; these routes mirror that.

	/** Field whitelist per creatable record: name => type (str|email|text|int|num|bool|date|enum:a,b). */
	private function rentec_record_specs() {
		return array(
			'properties' => array(
				'path'     => 'properties',
				'required' => array(),
				'fields'   => array( 'nickname' => 'str', 'address' => 'str', 'city' => 'str', 'state' => 'str', 'zip' => 'str', 'monthly_rent' => 'num', 'security_dep' => 'num', 'bedrooms' => 'int', 'bathrooms' => 'num', 'sqft' => 'int', 'notes' => 'text', 'multiplex' => 'bool', 'multiunits' => 'int', 'owner_id' => 'int', 'default_bank' => 'int', 'default_bank_expense' => 'int' ),
			),
			'tenants'    => array(
				'path'     => 'tenants',
				'required' => array(),
				'fields'   => array( 'f_name' => 'str', 'l_name' => 'str', 'm_int' => 'str', 'company' => 'str', 'email' => 'email', 'phone' => 'str', 'mphone' => 'str', 'employer_phone' => 'str', 'dob' => 'date', 'notes' => 'text' ),
			),
			'leases'     => array(
				'path'     => 'leases',
				'required' => array( 'renter_id', 'property_id', 'move_in_date' ),
				'fields'   => array( 'renter_id' => 'int', 'property_id' => 'int', 'move_in_date' => 'date', 'begin_charges_date' => 'date', 'lease_begin_date' => 'date', 'lease_end_date' => 'date', 'rent_amount' => 'num', 'rent_period' => 'enum:daily,weekly,monthly,yearly,biweekly,quarterly', 'product_id' => 'int', 'prorate' => 'bool' ),
			),
			'expenses'   => array(
				'path'     => 'transactions/expense',
				'required' => array( 'category_id', 'amount', 'pmt_type' ),
				'fields'   => array( 'property_id' => 'int', 'bank_id' => 'int', 'renter_id' => 'int', 'vendor_id' => 'int', 'category_id' => 'int', 'amount' => 'num', 'transaction_time' => 'str', 'memo' => 'str', 'check_num' => 'str', 'pmt_type' => 'enum:CH,PCH,CA,CR,O,ACH' ),
			),
			'messages'   => array(
				'path'     => 'messages',
				'required' => array( 'body' ),
				'fields'   => array( 'subject' => 'str', 'body' => 'text', 'renter_id' => 'int', 'prospect_id' => 'int', 'owner_id' => 'int', 'vendor_id' => 'int', 'date' => 'date' ),
			),
		);
	}

	private function clean_rentec_value( $value, $type ) {
		if ( 'int' === $type ) {
			return absint( $value );
		}
		if ( 'num' === $type ) {
			return round( max( 0, (float) $value ), 2 );
		}
		if ( 'bool' === $type ) {
			return rest_sanitize_boolean( $value );
		}
		if ( 'email' === $type ) {
			return sanitize_email( (string) $value );
		}
		if ( 'text' === $type ) {
			return sanitize_textarea_field( (string) $value );
		}
		if ( 'url' === $type ) { // invoices: the vendor's pay link, kept at the end of Memo
			$value = esc_url_raw( trim( (string) $value ), array( 'http', 'https' ) );
			return $value;
		}
		if ( 'date' === $type ) {
			$value = sanitize_text_field( (string) $value );
			return preg_match( '/^\d{4}-\d{2}-\d{2}$/', $value ) ? $value : '';
		}
		if ( 0 === strpos( $type, 'enum:' ) ) {
			$value = sanitize_text_field( (string) $value );
			return in_array( $value, explode( ',', substr( $type, 5 ) ), true ) ? $value : '';
		}
		return sanitize_text_field( (string) $value );
	}

	public function register_write_routes() {
		$ops = array( 'AJCore_Extensions', 'can_manage_ops' );
		$ns  = AJCore_Extensions::rest_namespace();
		register_rest_route( $ns, '/ops/rentec/records/(?P<kind>properties|tenants|leases|expenses|messages)', array( 'methods' => WP_REST_Server::CREATABLE, 'callback' => array( $this, 'create_ops_rentec_record' ), 'permission_callback' => $ops ) );
		register_rest_route( $ns, '/ops/rentec/(?P<kind>properties|tenants)/(?P<id>\d+)/notes', array( 'methods' => WP_REST_Server::CREATABLE, 'callback' => array( $this, 'add_ops_rentec_entity_note' ), 'permission_callback' => $ops ) );
		register_rest_route( $ns, '/ops/rentec/files', array( 'methods' => WP_REST_Server::CREATABLE, 'callback' => array( $this, 'upload_ops_rentec_file' ), 'permission_callback' => $ops ) );
		register_rest_route( $ns, '/ops/rentec/counts', array( 'methods' => WP_REST_Server::READABLE, 'callback' => array( $this, 'get_ops_rentec_counts' ), 'permission_callback' => $ops ) );
		register_rest_route( $ns, '/ops/rentec/sync-status', array( 'methods' => WP_REST_Server::READABLE, 'callback' => array( $this, 'get_ops_rentec_sync_status' ), 'permission_callback' => $ops ) );
		register_rest_route( $ns, '/ops/rentec/sync', array( 'methods' => WP_REST_Server::CREATABLE, 'callback' => array( $this, 'run_ops_rentec_sync' ), 'permission_callback' => $ops ) );
		register_rest_route( $ns, '/ops/rentec/schema', array( 'methods' => WP_REST_Server::READABLE, 'callback' => function () { return rest_ensure_response( AJCore_RA_Rentec_Screens::definition() ); }, 'permission_callback' => $ops ) );
		register_rest_route( $ns, '/ops/rentec/cases', array(
			array( 'methods' => WP_REST_Server::READABLE, 'callback' => array( $this, 'get_ops_rentec_cases' ), 'permission_callback' => $ops ),
			array( 'methods' => WP_REST_Server::CREATABLE, 'callback' => array( $this, 'save_ops_rentec_cases' ), 'permission_callback' => $ops ),
		) );
		register_rest_route( $ns, '/ops/rentec/diagnostics', array( 'methods' => WP_REST_Server::READABLE, 'callback' => array( $this, 'get_ops_rentec_diagnostics' ), 'permission_callback' => $ops ) );
		register_rest_route( $ns, '/ops/rentec/lookup', array( 'methods' => WP_REST_Server::READABLE, 'callback' => array( $this, 'get_ops_rentec_lookup' ), 'permission_callback' => $ops ) );
		register_rest_route( $ns, '/ops/rentec/files/(?P<id>\d+)/download', array( 'methods' => WP_REST_Server::READABLE, 'callback' => array( $this, 'download_ops_rentec_file' ), 'permission_callback' => $ops ) );
		register_rest_route( $ns, '/ops/rentec/files/current', array(
			array( 'methods' => WP_REST_Server::READABLE, 'callback' => array( $this, 'get_ops_rentec_current_files' ), 'permission_callback' => $ops ),
			array( 'methods' => WP_REST_Server::CREATABLE, 'callback' => array( $this, 'save_ops_rentec_current_file' ), 'permission_callback' => $ops ),
		) );
	}

	/** Null until AJOps has sent the list once. */
	public function get_ops_rentec_cases() {
		$cases = get_option( self::CASES_OPTION, null );
		return rest_ensure_response( array( 'cases' => is_array( $cases ) ? (object) $cases : null ) );
	}

	/** Replaces the whole list. Keeps only the known fields, so nothing private can be stored here. */
	public function save_ops_rentec_cases( WP_REST_Request $request ) {
		$given = $request->get_param( 'cases' );
		if ( ! is_array( $given ) || count( $given ) > 5000 ) {
			return new WP_Error( 'ajcore_ra_cases_invalid', __( 'Invalid case list.', 'ajcore-ra' ), array( 'status' => 400 ) );
		}
		$is_date = static function ( $value ) {
			return is_string( $value ) && preg_match( '/^(\d{4}-\d\d-\d\d|new-filing)$/D', $value );
		};
		$cases = array();
		foreach ( $given as $key => $case ) {
			if ( ! preg_match( '/^\w+:\d+$/D', (string) $key ) || ! is_array( $case ) || ! $is_date( $case['date'] ?? null ) ) {
				continue;
			}
			$clean = array( 'date' => $case['date'] );
			$stage = is_array( $case['stage'] ?? null ) ? $case['stage'] : array();
			if ( in_array( $stage['status'] ?? '', array( 'continued', 'judgment', 'writ', 'lockout', 'hold', 'dismissed', 'closed' ), true ) ) {
				$clean['stage'] = array( 'status' => $stage['status'] );
				foreach ( array( 'from', 'judged' ) as $field ) {
					if ( $is_date( $stage[ $field ] ?? null ) ) {
						$clean['stage'][ $field ] = $stage[ $field ];
					}
				}
			}
			if ( preg_match( '/^([01]\d|2[0-3]):[0-5]\d$/D', (string) ( is_scalar( $case['time'] ?? '' ) ? $case['time'] ?? '' : '' ) ) ) {
				$clean['time'] = $case['time'];
			}
			$room = is_string( $case['room'] ?? null ) ? mb_substr( sanitize_text_field( $case['room'] ), 0, 40 ) : '';
			if ( '' !== $room ) {
				$clean['room'] = $room;
			}
			$cases[ (string) $key ] = $clean;
		}
		update_option( self::CASES_OPTION, $cases, false );
		return rest_ensure_response( array( 'saved' => count( $cases ) ) );
	}

	public static function catalog_writes( $catalog ) {
		$e = static function ( $method, $path, $purpose ) {
			return array( 'surface' => 'OPS', 'method' => $method, 'path' => $path, 'auth' => 'Admin', 'purpose' => $purpose, 'app' => 'OPS rentec' );
		};
		$catalog[] = $e( 'POST', '/ops/rentec/records/{kind}', 'Creates a Rentec record. kind: properties | tenants | leases | expenses | messages (create-only; Rentec has no update/delete).' );
		$catalog[] = $e( 'POST', '/ops/rentec/{properties|tenants}/{id}/notes', 'Adds a note to a Rentec property or tenant.' );
		$catalog[] = $e( 'GET', '/ops/rentec/files/{id}/download', 'The contents of one Rentec file (account), as the file itself rather than JSON.' );
		$catalog[] = $e( 'GET', '/ops/rentec/files/current', 'Every file marked as a current lease, insurance or notice: files[] with account, kind, party (renter_id:1 or property_id:1), file_id, filename, upload_date, bytes. No Rentec call.' );
		$catalog[] = $e( 'POST', '/ops/rentec/files/current', 'Marks a Rentec file as its tenant\'s or property\'s current lease, insurance or notice (account, file_id, kind: lease|insurance|notice, current: bool).' );
		$catalog[] = $e( 'POST', '/ops/rentec/files', 'Uploads a file to Rentec (multipart: file, optional property_id, renter_id, owner_id, vendor_id, workorder_id, transaction_id, share_owner).' );
		$catalog[] = $e( 'GET', '/ops/rentec/counts', 'Badge counts for the Rentec sidebar (open work orders, tenants owing, leads, unread applications and messages, totals), cached.' );
		$catalog[] = $e( 'GET', '/ops/rentec/sync-status', 'What is stored locally per Rentec resource and how old it is, plus the steps the Sync now button walks through.' );
		$catalog[] = $e( 'POST', '/ops/rentec/sync', 'Re-fetches one Rentec resource (account, resource) into the local copy. The background job does the same every 10 minutes.' );
		$catalog[] = $e( 'GET', '/ops/rentec/schema', 'The shared Rentec screen definition (resources, columns, badges, create forms) used by the WP-admin workspace and AJOps.' );
		$catalog[] = $e( 'GET', '/ops/rentec/cases', 'Where each eviction case stands (tenant key => date, stage, and the court time and room), as last sent by AJOps; null before the first time.' );
		$catalog[] = $e( 'POST', '/ops/rentec/cases', 'Replaces that list. Sent by AJOps when a case changes; holds no names, notes, SSNs or birth dates.' );
		$catalog[] = $e( 'GET', '/ops/rentec/diagnostics', 'Raw Rentec rows with every field (resource, account, limit<=5): unmodified list rows, the first record fetched individually, and a field list. Bypasses the cache; 1-2 Rentec calls.' );
		$catalog[] = $e( 'GET', '/ops/rentec/lookup', 'Finds a tenant, owner, vendor or prospect by exact name, email or phone (type, q) for the message recipient picker.' );
		return $catalog;
	}

	public function create_ops_rentec_record( WP_REST_Request $request ) {
		$selected = $this->get_rentec_account_for_ops_request( $request );
		if ( is_wp_error( $selected ) ) {
			return $selected;
		}
		$specs = $this->rentec_record_specs();
		$kind  = sanitize_key( (string) $request->get_param( 'kind' ) );
		if ( ! isset( $specs[ $kind ] ) ) {
			return new WP_Error( 'ajcore_rentec_kind', __( 'Unknown Rentec record type.', 'ajcore-ra' ), array( 'status' => 400 ) );
		}
		$spec    = $specs[ $kind ];
		$payload = array();
		foreach ( $spec['fields'] as $field => $type ) {
			$raw = $request->get_param( $field );
			if ( null === $raw || '' === $raw ) {
				continue;
			}
			$value = $this->clean_rentec_value( $raw, $type );
			// category_id 0 is Rentec's "0000 Uncategorized (Other)", a real expense category; other int IDs of 0 mean unset.
			if ( '' === $value || ( 'int' === $type && 0 === $value && 'category_id' !== $field ) ) {
				continue;
			}
			$payload[ $field ] = $value;
		}
		// Invoices: the vendor's pay link goes at the end of Memo ("text · Pay: https://..."). Rentec's API ignores
		// Display As (description), so Memo is the only free-text field it keeps (tested live 2026-12-10).
		if ( 'expenses' === $kind ) {
			// Posted from a work order: "WO #<number>" leads the Memo, the only link Rentec keeps (see rentec_work_order_expenses).
			$wo_number = absint( $request->get_param( 'wo_number' ) );
			if ( $wo_number && ! preg_match( '/\bWO\s*#\s*' . $wo_number . '\b/i', (string) ( $payload['memo'] ?? '' ) ) ) {
				$rest            = trim( (string) ( $payload['memo'] ?? '' ) );
				$payload['memo'] = 'WO #' . $wo_number . ( '' !== $rest ? ' · ' . $rest : '' );
			}
			$pay_link = $this->clean_rentec_value( $request->get_param( 'pay_link' ), 'url' );
			if ( '' !== $pay_link ) {
				$payload['memo'] = '' !== trim( (string) ( $payload['memo'] ?? '' ) ) ? trim( $payload['memo'] ) . ' · Pay: ' . $pay_link : 'Pay: ' . $pay_link;
			}
		}
		// Rentec wants "yyyy-mm-dd hh:ii:ss" for the expense time; the form sends just the date.
		if ( ! empty( $payload['transaction_time'] ) && preg_match( '/^\d{4}-\d{2}-\d{2}$/', $payload['transaction_time'] ) ) {
			$payload['transaction_time'] .= ' 12:00:00';
		}
		// ACH needs an ACH-enabled bank account in Rentec (bank `payment_types` includes ACH).
		if ( 'expenses' === $kind && 'ACH' === ( $payload['pmt_type'] ?? '' ) ) {
			if ( empty( $payload['bank_id'] ) ) {
				return new WP_Error( 'ajcore_rentec_required', __( 'ACH needs an ACH-enabled bank account.', 'ajcore-ra' ), array( 'status' => 400 ) );
			}
			$banks = $this->cached_rentec_for_ops( $this->rentec_list_url( 'banks' ), $selected['account']['key'], 600 );
			if ( ! is_wp_error( $banks ) ) {
				foreach ( (array) ( $banks['data'] ?? array() ) as $bank ) {
					if ( absint( $bank['bank_id'] ?? 0 ) === absint( $payload['bank_id'] ) && ! in_array( 'ACH', (array) ( $bank['payment_types'] ?? array() ), true ) ) {
						return new WP_Error( 'ajcore_rentec_bank', __( 'That bank account is not ACH-enabled in Rentec.', 'ajcore-ra' ), array( 'status' => 400 ) );
					}
				}
			}
		}
		foreach ( $spec['required'] as $field ) {
			if ( ! isset( $payload[ $field ] ) || '' === $payload[ $field ] || ( 0 === $payload[ $field ] && 'category_id' !== $field ) ) {
				return new WP_Error( 'ajcore_rentec_required', sprintf( __( '%s is required.', 'ajcore-ra' ), $field ), array( 'status' => 400 ) );
			}
		}
		if ( 'tenants' === $kind && empty( $payload['company'] ) && ( empty( $payload['f_name'] ) || empty( $payload['l_name'] ) ) ) {
			return new WP_Error( 'ajcore_rentec_required', __( 'First and last name, or a company, is required.', 'ajcore-ra' ), array( 'status' => 400 ) );
		}
		if ( 'properties' === $kind && empty( $payload['address'] ) ) {
			return new WP_Error( 'ajcore_rentec_required', __( 'Address is required.', 'ajcore-ra' ), array( 'status' => 400 ) );
		}
		// An invoice belongs to exactly one property (2026-12-10); the bank alone is not enough now that it defaults to the
		// "Unpaid Invoices" holding bank. A charge to a tenant is not an expense: Rentec's API
		// cannot create one (tried 2026-12-17; a tenant + bank expense does raise the balance, but is a transaction with no invoice
		// or product), so AJOps hands it over to Rentec's Post Charge page.
		if ( 'expenses' === $kind && empty( $payload['property_id'] ) ) {
			return new WP_Error( 'ajcore_rentec_required', __( 'Choose the property this invoice is for.', 'ajcore-ra' ), array( 'status' => 400 ) );
		}
		if ( 'messages' === $kind && empty( $payload['renter_id'] ) && empty( $payload['prospect_id'] ) && empty( $payload['owner_id'] ) && empty( $payload['vendor_id'] ) ) {
			return new WP_Error( 'ajcore_rentec_required', __( 'Choose who the message is for.', 'ajcore-ra' ), array( 'status' => 400 ) );
		}
		$body = $this->request_rentec_for_ops( 'https://secure.rentecdirect.com/api/v3/' . $spec['path'], $selected['account']['key'], 'POST', $payload );
		if ( is_wp_error( $body ) ) {
			return $body;
		}
		$record = $body['data'] ?? $body;
		$note   = null;
		if ( 'expenses' === $kind && ! empty( $wo_number ) ) {
			$posted = is_array( $record ) && isset( $record[0] ) && is_array( $record[0] ) ? $record[0] : $record; // one record or a list of one
			$txn_id = is_array( $posted ) ? absint( $posted['transaction_id'] ?? preg_replace( '/\D+/', '', (string) ( $posted['id'] ?? '' ) ) ) : 0;
			if ( $txn_id ) { // the link is kept even if the Memo is edited in Rentec later
				$links                        = $this->rentec_wo_links( $selected['account']['key'] );
				$links[ (string) $wo_number ] = $txn_id;
				$this->save_rentec_wo_links( $selected['account']['key'], $links );
			}
			$note = $this->note_posted_invoice_on_work_order( $wo_number, absint( $request->get_param( 'workorder_id' ) ), $payload, is_array( $record ) ? $record : array(), $selected['account']['key'] );
		}
		return rest_ensure_response( array( 'success' => true, 'account' => $selected['id'], 'record' => $record, 'note' => $note ) );
	}

	/**
	 * After an invoice is posted from a work order: a note on that work order recording exactly what was created, so
	 * Rentec's own work-order screen shows it. Returns 'added', 'skipped' (work order not found) or the error text;
	 * a failed note never fails the post.
	 */
	private function note_posted_invoice_on_work_order( $wo_number, $workorder_id, array $payload, array $record, $api_key ) {
		$name_from = function ( $url, $id_field, $id, $label ) use ( $api_key ) {
			if ( ! $id ) {
				return '';
			}
			$body = $this->cached_rentec_for_ops( $url, $api_key );
			foreach ( is_wp_error( $body ) ? array() : (array) ( $body['data'] ?? array() ) as $row ) {
				if ( is_array( $row ) && absint( $row[ $id_field ] ?? 0 ) === absint( $id ) ) {
					return is_callable( $label ) ? $label( $row ) : (string) ( $row[ $label ] ?? '' );
				}
			}
			return '';
		};
		if ( ! $workorder_id ) {
			$workorder_id = absint( $name_from( $this->rentec_list_url( 'work_orders' ), 'wo_number', $wo_number, 'workorder_id' ) );
		}
		if ( ! $workorder_id ) {
			return 'skipped';
		}
		$property_id = absint( $payload['property_id'] ?? 0 );
		$property    = '';
		if ( $property_id ) {
			$body = $this->cached_rentec_for_ops( $this->rentec_list_url( 'properties' ), $api_key );
			foreach ( is_wp_error( $body ) ? array() : $this->flatten_rentec_properties_for_ops( $body['data'] ?? array() ) as $row ) {
				if ( absint( $row['property_id'] ?? 0 ) === $property_id ) {
					$property = trim( implode( ', ', array_filter( array( (string) ( $row['nickname'] ?? '' ), (string) ( $row['address'] ?? '' ) ) ) ) );
					break;
				}
			}
		}
		$vendor   = $name_from( $this->rentec_list_url( 'vendors' ), 'vendor_id', $payload['vendor_id'] ?? 0, static function ( $row ) {
			return (string) ( ( $row['name'] ?? '' ) ?: ( $row['company'] ?? '' ) ?: ( $row['contact'] ?? '' ) );
		} );
		$category = '';
		if ( isset( $payload['category_id'] ) ) {
			$category = 0 === (int) $payload['category_id'] ? 'Uncategorized' : $name_from( $this->rentec_list_url( 'accounts' ), 'category_id', $payload['category_id'], 'name' );
		}
		$bank_id  = absint( $payload['bank_id'] ?? 0 );
		$bank     = $name_from( $this->rentec_list_url( 'banks' ), 'bank_id', $bank_id, 'account_name' );
		$unpaid   = $bank_id && isset( $this->rentec_unpaid_bank_ids( $api_key )[ $bank_id ] );
		$types    = array( 'CH' => 'Check', 'PCH' => 'Printed check', 'CA' => 'Cash', 'CR' => 'Credit card', 'O' => 'Other', 'ACH' => 'ACH' );
		$record   = isset( $record[0] ) && is_array( $record[0] ) ? $record[0] : $record; // one record or a list of one
		$txn_id   = absint( $record['transaction_id'] ?? preg_replace( '/\D+/', '', (string) ( $record['id'] ?? '' ) ) );
		$pay_link = preg_match( '#https?://\S+#i', (string) ( $payload['memo'] ?? '' ), $pm ) ? $pm[0] : '';
		$user     = wp_get_current_user();
		$web      = $this->rentec_web_base_for_key( $api_key );
		$lines    = array(
			sprintf( 'INVOICE POSTED%s — expense created in Rentec and attached to the property.', $unpaid ? ' (UNPAID)' : '' ),
			'Amount: $' . number_format( abs( (float) ( $payload['amount'] ?? 0 ) ), 2 ),
			'' !== $vendor ? 'Vendor: ' . $vendor : '',
			'' !== $category ? 'Category: ' . $category : '',
			'' !== $bank ? 'Bank: ' . $bank . ( $unpaid ? ' (holding bank until paid)' : '' ) : '',
			'Date: ' . substr( (string) ( $payload['transaction_time'] ?? gmdate( 'Y-m-d' ) ), 0, 10 ) . ' · Payment type: ' . ( $types[ $payload['pmt_type'] ?? '' ] ?? (string) ( $payload['pmt_type'] ?? '' ) ) . ( ! empty( $payload['check_num'] ) ? ' · Check #' . $payload['check_num'] : '' ),
			// "Rentec transaction #<id>" also links the invoice to this work order (wo_expense_from_notes): keep the wording.
			$txn_id ? 'Rentec transaction #' . $txn_id . ': ' . $web . 'edit_transaction.php?transaction_id=' . $txn_id . ( $property_id ? '&ref_property_id=' . $property_id : '' ) : 'Rentec transaction: ID not returned by Rentec',
			'' !== $pay_link ? 'Pay link: ' . $pay_link : '',
			'Memo: ' . (string) ( $payload['memo'] ?? '' ),
			$property_id ? 'Property: ' . ( '' !== $property ? $property . ' — ' : '' ) . $web . 'property_account.php?property_id=' . $property_id . ' (the transaction is on this property ledger)' : '',
			'Posted from AJOps' . ( $user && $user->exists() ? ' by ' . $user->display_name : '' ) . ' on ' . current_time( 'Y-m-d g:i a' ) . '.',
		);
		$note = implode( "\n", array_filter( $lines, 'strlen' ) );
		$sent = $this->request_rentec_for_ops( 'https://secure.rentecdirect.com/api/v3/work_orders/' . $workorder_id . '/notes', $api_key, 'POST', array( 'note' => $note, 'private' => true ) ); // staff-only: amounts and vendor
		return is_wp_error( $sent ) ? $sent->get_error_message() : 'added';
	}

	public function add_ops_rentec_entity_note( WP_REST_Request $request ) {
		$selected = $this->get_rentec_account_for_ops_request( $request );
		if ( is_wp_error( $selected ) ) {
			return $selected;
		}
		$note = sanitize_textarea_field( (string) $request->get_param( 'note' ) );
		if ( '' === $note ) {
			return new WP_Error( 'ajcore_rentec_note_required', __( 'Enter a note.', 'ajcore-ra' ), array( 'status' => 400 ) );
		}
		$kind = 'tenants' === $request->get_param( 'kind' ) ? 'tenants' : 'properties';
		$body = $this->request_rentec_for_ops( 'https://secure.rentecdirect.com/api/v3/' . $kind . '/' . absint( $request->get_param( 'id' ) ) . '/notes', $selected['account']['key'], 'POST', array( 'note' => $note ) );
		if ( is_wp_error( $body ) ) {
			return $body;
		}
		return rest_ensure_response( array( 'success' => true, 'data' => $body['data'] ?? $body ) );
	}

	/** Uploads any document (max 20 MB) to Rentec, optionally attached to a property, tenant, owner, vendor, work order or transaction. */
	public function upload_ops_rentec_file( WP_REST_Request $request ) {
		$selected = $this->get_rentec_account_for_ops_request( $request );
		if ( is_wp_error( $selected ) ) {
			return $selected;
		}
		$files = $request->get_file_params();
		$file  = isset( $files['file'] ) && is_array( $files['file'] ) ? $files['file'] : null;
		if ( ! $file || empty( $file['tmp_name'] ) || ! is_uploaded_file( $file['tmp_name'] ) || ! empty( $file['error'] ) ) {
			return new WP_Error( 'ajcore_rentec_file_required', __( 'Choose a file to upload.', 'ajcore-ra' ), array( 'status' => 400 ) );
		}
		if ( (int) $file['size'] > 20 * MB_IN_BYTES ) {
			return new WP_Error( 'ajcore_rentec_file_too_large', __( 'Files must be 20 MB or smaller.', 'ajcore-ra' ), array( 'status' => 413 ) );
		}
		$contents = file_get_contents( $file['tmp_name'] );
		if ( false === $contents ) {
			return new WP_Error( 'ajcore_rentec_file_read_failed', __( 'The uploaded file could not be read.', 'ajcore-ra' ), array( 'status' => 400 ) );
		}
		$type     = wp_check_filetype_and_ext( $file['tmp_name'], $file['name'] );
		$mime     = (string) ( $type['type'] ?? '' );
		$mime     = '' !== $mime ? $mime : 'application/octet-stream';
		$sent     = $this->send_rentec_file( $selected['account']['key'], $file['name'], $mime, $contents, $request->get_params() );
		if ( is_wp_error( $sent ) ) {
			return $sent;
		}
		$this->expire_rentec_file_lists( $request->get_params(), $selected['account']['key'] );
		$this->refresh_rentec_cache_resources( array( 'files', 'work_orders' ), $selected['account']['key'] );
		return rest_ensure_response( $sent );
	}

	/** Posts one file to Rentec. `$attach`: what it belongs to (renter_id, property_id…) and share_owner. @return array|WP_Error Rentec's reply */
	private function send_rentec_file( $api_key, $name, $mime, $contents, array $attach ) {
		$boundary = 'ajcore-' . wp_generate_password( 24, false, false );
		$eol      = "\r\n";
		$body     = '';
		foreach ( array( 'property_id', 'renter_id', 'owner_id', 'vendor_id', 'workorder_id', 'transaction_id' ) as $field ) {
			$id = absint( $attach[ $field ] ?? 0 );
			if ( $id ) {
				$body .= '--' . $boundary . $eol . 'Content-Disposition: form-data; name="' . $field . '"' . $eol . $eol . $id . $eol;
			}
		}
		if ( rest_sanitize_boolean( $attach['share_owner'] ?? false ) ) {
			$body .= '--' . $boundary . $eol . 'Content-Disposition: form-data; name="share_owner"' . $eol . $eol . 'true' . $eol;
		}
		$body .= '--' . $boundary . $eol . 'Content-Disposition: form-data; name="file"; filename="' . sanitize_file_name( $name ) . '"' . $eol . 'Content-Type: ' . $mime . $eol . $eol . $contents . $eol . '--' . $boundary . '--' . $eol;
		$response = wp_remote_post( 'https://secure.rentecdirect.com/api/v3/files', array(
			'headers' => array( 'Accept' => 'application/json', 'Content-Type' => 'multipart/form-data; boundary=' . $boundary, 'X-API-Key' => $api_key ),
			'body'    => $body,
			'timeout' => 45,
		) );
		if ( is_wp_error( $response ) ) {
			return new WP_Error( 'ajcore_rentec_upload_failed', 'Rentec: ' . $response->get_error_message(), array( 'status' => 424 ) );
		}
		$status        = (int) wp_remote_retrieve_response_code( $response );
		$response_body = json_decode( wp_remote_retrieve_body( $response ), true );
		if ( $status < 200 || $status >= 300 ) {
			$reason  = is_array( $response_body ) ? (string) ( $response_body['error'] ?? $response_body['message'] ?? '' ) : '';
			$message = '' !== $reason ? sprintf( __( 'Rentec (HTTP %1$d): %2$s', 'ajcore-ra' ), $status, sanitize_text_field( $reason ) ) : sprintf( __( 'Rentec returned HTTP status %d.', 'ajcore-ra' ), $status );
			return new WP_Error( 'ajcore_rentec_upload_failed', $message, array( 'status' => 424 ) ); // not 502: see request_rentec_for_ops()
		}
		return is_array( $response_body ) ? $response_body : array( 'success' => true );
	}

	/** Keeps a late rent notice on the tenant in Rentec and marks it as their current notice. @return true|WP_Error */
	public function save_current_notice( $account, $renter_id, $name, $pdf ) {
		$key = (string) ( $this->get_rentec_accounts_for_ops()[ $account ]['key'] ?? '' );
		if ( '' === $key || ! $renter_id ) {
			return new WP_Error( 'ajcore_rentec_not_configured', __( 'That Rentec account does not have an API key.', 'ajcore-ra' ) );
		}
		$attach = array( 'renter_id' => $renter_id );
		$sent   = $this->send_rentec_file( $key, $name, 'application/pdf', $pdf, $attach );
		if ( is_wp_error( $sent ) ) {
			return $sent;
		}
		$this->expire_rentec_file_lists( $attach, $key );
		$this->refresh_rentec_cache_resources( array( 'files' ), $key );
		$mark = new WP_REST_Request( 'POST' );
		foreach ( array( 'account' => $account, 'file_id' => absint( $sent['file_id'] ?? $sent['data']['file_id'] ?? 0 ), 'kind' => 'notice', 'current' => true ) as $param => $value ) {
			$mark->set_param( $param, $value );
		}
		$marked = $this->save_ops_rentec_current_file( $mark );
		return is_wp_error( $marked ) ? $marked : true;
	}

	/** Sidebar badge counts, summed over the configured accounts. Cached; refresh=1 bypasses. */
	public function get_ops_rentec_counts( WP_REST_Request $request ) {
		$selected = $this->get_rentec_account_for_ops_request( $request );
		if ( is_wp_error( $selected ) ) {
			return $selected;
		}
		$this->rentec_bypass_cache = rest_sanitize_boolean( $request->get_param( 'refresh' ) );
		$base   = 'https://secure.rentecdirect.com/api/v3/';
		$counts = array( 'work_orders' => 0, 'tenants' => 0, 'leads' => 0, 'applications' => 0, 'properties' => 0, 'vendors' => 0, 'owners' => 0 );
		$errors = 0;
		foreach ( $selected['accounts'] as $account_id => $account ) {
			if ( empty( $account['key'] ) ) {
				continue;
			}
			$key  = $account['key'];
			$get  = function ( $url, $ttl = 300 ) use ( $key ) {
				$body = $this->cached_rentec_for_ops( $url, $key, $ttl );
				return is_wp_error( $body ) ? null : (array) ( $body['data'] ?? array() );
			};
			$rows = $get( add_query_arg( 'age', '3650d', $base . 'work_orders' ) );
			if ( null === $rows ) {
				$errors++;
			} else {
				foreach ( $rows as $row ) {
					if ( in_array( (string) ( $row['status'] ?? '' ), array( 'OpenU', 'OpenA', 'Parts', 'Work', 'Unassigned', 'Assigned' ), true ) ) {
						$counts['work_orders']++;
					}
				}
			}
			$rows = $get( $base . 'tenants', 600 );
			if ( null === $rows ) {
				$errors++;
			} else {
				foreach ( $this->label_rentec_tenants_for_ops( $rows, $key, (string) $account_id ) as $row ) {
					// Behind, as on the Tenants tab.
					$owed = is_array( $row ) && $row['_active'] ? -1 * (float) ( $row['balance'] ?? 0 ) : 0;
					if ( $owed > 0 && ( 'Residential' !== $row['_group'] || $owed >= self::MIN_RESIDENTIAL_BEHIND ) ) {
						$counts['tenants']++;
					}
				}
			}
			$rows = $get( $base . 'leads', 600 );
			$counts['leads'] += null === $rows ? 0 : count( $rows );
			$rows = $get( add_query_arg( 'status', 'Unread', $base . 'applications' ) );
			$counts['applications'] += null === $rows ? 0 : count( $rows );
			$rows = $get( add_query_arg( 'include_subunits', 'true', $base . 'properties' ), 600 );
			$counts['properties'] += null === $rows ? 0 : $this->count_vacant_rentec_units( $this->flatten_rentec_properties_for_ops( $rows ) );
			$rows = $get( $base . 'vendors', 600 );
			$counts['vendors'] += null === $rows ? 0 : count( $rows );
			$rows = $get( $base . 'owners', 600 );
			$counts['owners'] += null === $rows ? 0 : count( $rows );
		}
		$leases           = AJCore_RA_Suite_Sync::filter_counts( array() );
		$counts['leases'] = (int) $leases['leases']['value'];
		return rest_ensure_response( array( 'counts' => $counts, 'partial' => $errors > 0 ) );
	}

	/** Raw rows exactly as Rentec returns them, so every available field is visible. No enrichment, no cache. */
	public function get_ops_rentec_diagnostics( WP_REST_Request $request ) {
		$selected = $this->get_rentec_account_for_ops_request( $request );
		if ( is_wp_error( $selected ) ) {
			return $selected;
		}
		// resource => id field of a row (for the single-record call GET /{resource}/{id}), '' = none.
		$resources = array(
			'work_orders'  => 'workorder_id',
			'tenants'      => 'renter_id',
			'leads'        => 'prospect_id',
			'vendors'      => 'vendor_id',
			'transactions' => '',
			'files'        => 'file_id',
			'messages'     => '',
			'leases'       => 'lease_id',
			'properties'   => 'property_id',
			'owners'       => 'owner_id',
			'applications' => 'application_id',
			'accounts'     => 'account_id',
			'products'     => 'product_id',
			'banks'        => 'bank_id',
		);
		$resource = sanitize_key( (string) $request->get_param( 'resource' ) );
		if ( ! isset( $resources[ $resource ] ) ) {
			return new WP_Error( 'ajcore_rentec_kind', __( 'Unknown Rentec resource.', 'ajcore-ra' ), array( 'status' => 400 ) );
		}
		$limit = max( 1, min( 5, absint( $request->get_param( 'limit' ) ) ?: 3 ) );
		$key   = $selected['account']['key'];
		$url   = 'https://secure.rentecdirect.com/api/v3/' . $resource;
		if ( 'work_orders' === $resource ) {
			$url = add_query_arg( 'age', '3650d', $url );
		} elseif ( 'messages' === $resource ) {
			$url = add_query_arg( 'page_size', $limit, $url );
		} elseif ( 'transactions' === $resource ) {
			// Rentec 400s an unfiltered /transactions: read one bank's last 12 months, the Unpaid Invoices
			// holding bank when there is one, else the first active bank.
			$bank_id = (int) array_key_first( $this->rentec_unpaid_bank_ids( $key ) );
			if ( ! $bank_id ) {
				$banks = $this->cached_rentec_for_ops( $this->rentec_list_url( 'banks' ), $key, 600 );
				foreach ( is_wp_error( $banks ) ? array() : (array) ( $banks['data'] ?? array() ) as $bank ) {
					if ( is_array( $bank ) && ! empty( $bank['bank_id'] ) && empty( $bank['archived'] ) ) {
						$bank_id = absint( $bank['bank_id'] );
						break;
					}
				}
			}
			if ( ! $bank_id ) {
				return new WP_Error( 'ajcore_rentec_no_bank', __( 'Rentec needs a bank to list transactions, and none was found.', 'ajcore-ra' ), array( 'status' => 424 ) );
			}
			$url = add_query_arg( 'bank_id', $bank_id, $url );
		}
		$list = $this->request_rentec_for_ops( $url, $key );
		if ( is_wp_error( $list ) ) {
			return $list;
		}
		$all  = (array) ( $list['data'] ?? array() );
		$rows = array_slice( $all, 0, $limit );

		$detail    = null;
		$detail_id = null;
		$detail_error = '';
		$id_field  = $resources[ $resource ];
		if ( '' !== $id_field && ! empty( $rows[0][ $id_field ] ) ) {
			$detail_id = absint( $rows[0][ $id_field ] );
		} elseif ( '' !== $id_field && ! empty( $rows[0]['id'] ) && preg_match( '/(\d+)$/', (string) $rows[0]['id'], $m ) ) {
			$detail_id = absint( $m[1] );
		}
		if ( $detail_id ) {
			$one = $this->request_rentec_for_ops( 'https://secure.rentecdirect.com/api/v3/' . $resource . '/' . $detail_id, $key );
			if ( is_wp_error( $one ) ) {
				$detail_error = $one->get_error_message();
			} else {
				$detail = $one['data'] ?? $one;
			}
		}

		$describe = static function ( $records ) {
			$fields = array();
			foreach ( (array) $records as $record ) {
				if ( ! is_array( $record ) ) {
					continue;
				}
				foreach ( $record as $name => $value ) {
					$type = null === $value ? 'null' : ( is_array( $value ) ? ( array_keys( $value ) === range( 0, count( $value ) - 1 ) && $value ? 'list' : ( $value ? 'object' : 'empty list' ) ) : gettype( $value ) );
					if ( ! isset( $fields[ $name ] ) ) {
						$fields[ $name ] = array( 'name' => (string) $name, 'type' => $type, 'example' => is_scalar( $value ) ? (string) $value : wp_json_encode( $value ) );
					} elseif ( 'null' === $fields[ $name ]['type'] && 'null' !== $type ) {
						$fields[ $name ]['type']    = $type;
						$fields[ $name ]['example'] = is_scalar( $value ) ? (string) $value : wp_json_encode( $value );
					}
				}
			}
			return array_values( $fields );
		};

		$fields        = $describe( $rows );
		$detail_fields = is_array( $detail ) ? $describe( array( $detail ) ) : array();
		$list_names    = wp_list_pluck( $fields, 'name' );
		$only_detail   = array_values( array_diff( wp_list_pluck( $detail_fields, 'name' ), $list_names ) );

		return rest_ensure_response( array(
			'account'      => $selected['id'],
			'resource'     => $resource,
			'url'          => $url,
			'total'        => isset( $list['summary']['records'] ) ? absint( $list['summary']['records'] ) : count( $all ),
			'rows'         => $rows,
			'fields'       => $fields,
			'detail_id'    => $detail_id,
			'detail'       => $detail,
			'detail_fields' => $detail_fields,
			'only_in_detail' => $only_detail,
			'detail_error' => $detail_error,
			'calls'        => 1 + ( $detail_id ? 1 : 0 ),
		) );
	}

	/** Name search across tenants / owners / vendors / prospects for the message recipient picker. */
	public function get_ops_rentec_lookup( WP_REST_Request $request ) {
		$selected = $this->get_rentec_account_for_ops_request( $request );
		if ( is_wp_error( $selected ) ) {
			return $selected;
		}
		$map  = array( 'tenant' => 'tenant', 'owner' => 'owner', 'vendor' => 'vendor', 'prospect' => 'prospect' );
		$type = sanitize_key( (string) $request->get_param( 'type' ) );
		if ( ! isset( $map[ $type ] ) ) {
			return new WP_Error( 'ajcore_rentec_kind', __( 'Unknown lookup type.', 'ajcore-ra' ), array( 'status' => 400 ) );
		}
		// Rentec's lookup takes exact fields, not free text: email, phone, or first/last name.
		$q    = sanitize_text_field( (string) $request->get_param( 'q' ) );
		$args = array();
		if ( false !== strpos( $q, '@' ) ) {
			$args['email'] = $q;
		} elseif ( strlen( preg_replace( '/\D+/', '', $q ) ) >= 7 ) {
			$args['phone'] = preg_replace( '/\D+/', '', $q );
		} else {
			$parts = preg_split( '/\s+/', trim( $q ) );
			if ( count( $parts ) > 1 ) {
				$args['f_name'] = array_shift( $parts );
				$args['l_name'] = implode( ' ', $parts );
			} elseif ( '' !== $q ) {
				$args['l_name'] = $q;
			}
		}
		if ( ! $args ) {
			return new WP_Error( 'ajcore_rentec_lookup_required', __( 'Enter a name, email or phone.', 'ajcore-ra' ), array( 'status' => 400 ) );
		}
		$url  = add_query_arg( array_map( 'rawurlencode', $args ), 'https://secure.rentecdirect.com/api/v3/lookup/' . $map[ $type ] );
		$body = $this->request_rentec_for_ops( $url, $selected['account']['key'] );
		if ( is_wp_error( $body ) ) {
			return $body;
		}
		return rest_ensure_response( array( 'account' => $selected['id'], 'rows' => array_slice( (array) ( $body['data'] ?? array() ), 0, 25 ) ) );
	}

	// ── All files ──
	// Rentec's plain files list holds only the newest 100 of an account and cannot be paged, but it can be asked for one
	// tenant's, property's, vendor's or work order's files, and transactions carry theirs. The background sync reads those
	// lists a few at a time and keeps them beside the plain one (resource 'files'); together they are every file known.

	const FILE_LIST_MAX_AGE = 3 * DAY_IN_SECONDS;
	const FILE_LEDGER_YEARS = 10;

	/** Every list to read: stored URL => null, or the bank and year whose transactions are read for it. */
	private function rentec_file_targets( $api_key ) {
		$targets = array();
		$base    = $this->rentec_list_url( 'files' );
		$rows    = function ( $resource ) use ( $api_key ) {
			$body = $this->cached_rentec_for_ops( $this->rentec_list_url( $resource ), $api_key );
			return is_wp_error( $body ) ? array() : array_filter( (array) ( $body['data'] ?? array() ), 'is_array' );
		};
		$add     = static function ( $list, $field ) use ( &$targets, $base ) {
			foreach ( $list as $row ) {
				if ( ! empty( $row[ $field ] ) ) {
					$targets[ add_query_arg( $field, absint( $row[ $field ] ), $base ) ] = null;
				}
			}
		};
		$add( $rows( 'tenants' ), 'renter_id' );
		$add( $this->flatten_rentec_properties_for_ops( $rows( 'properties' ) ), 'property_id' );
		$add( $rows( 'vendors' ), 'vendor_id' );
		$year = (int) current_time( 'Y' );
		for ( $back = 0; $back < self::FILE_LEDGER_YEARS; $back++ ) {
			foreach ( $rows( 'banks' ) as $bank ) {
				if ( ! empty( $bank['bank_id'] ) ) {
					$query = array( 'bank_id' => absint( $bank['bank_id'] ), 'start_date' => ( $year - $back ) . '-01-01', 'end_date' => ( $year - $back ) . '-12-31' );
					$targets[ add_query_arg( $query, $base ) ] = $query;
				}
			}
		}
		$add( $rows( 'work_orders' ), 'workorder_id' );
		return $targets;
	}

	/** cache_key => when it was read, for the stored file lists. */
	private function rentec_file_lists_read( $api_key ) {
		global $wpdb;
		$this->ensure_rentec_cache_table();
		$read = array();
		foreach ( (array) $wpdb->get_results( $wpdb->prepare( "SELECT cache_key, synced_at FROM `{$this->rentec_cache_table()}` WHERE key_hash=%s AND resource='files'", md5( $api_key ) ) ) as $row ) { // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			$read[ $row->cache_key ] = (int) strtotime( $row->synced_at . ' UTC' );
		}
		return $read;
	}

	/** Reads the next file lists: never read ones first, then the oldest. Leaves part of Rentec's calls a minute to the screens. */
	private function read_rentec_file_lists( $api_key ) {
		$cron = wp_doing_cron();
		$left = $cron ? 30 : 10;
		$stop = microtime( true ) + ( $cron ? 60 : 15 );
		$read = $this->rentec_file_lists_read( $api_key );
		$due  = array();
		foreach ( $this->rentec_file_targets( $api_key ) as $url => $ledger ) {
			$at = $read[ md5( $this->normalize_rentec_url( $url ) ) ] ?? 0;
			if ( time() - $at > self::FILE_LIST_MAX_AGE ) {
				$due[] = array( $at, $url, $ledger );
			}
		}
		// Stable: lists never read keep the order above (tenants first).
		usort( $due, static function ( $a, $b ) {
			return $a[0] <=> $b[0];
		} );
		$done = 0;
		foreach ( $due as list( $at, $url, $ledger ) ) {
			$recent = array_filter( (array) get_transient( 'ajra_rentec_calls_' . md5( $api_key ) ), static function ( $t ) {
				return is_numeric( $t ) && microtime( true ) - (float) $t < 60;
			} );
			if ( $left <= 0 || microtime( true ) > $stop || count( $recent ) >= 30 ) {
				break;
			}
			$before = $this->rentec_live_calls;
			$body   = $ledger ? $this->rentec_ledger_files( $ledger, $api_key ) : $this->request_rentec_for_ops( $url, $api_key );
			$left  -= max( 1, $this->rentec_live_calls - $before );
			if ( is_wp_error( $body ) ) {
				if ( 'ajcore_rentec_response_failed' !== $body->get_error_code() || 429 === (int) ( $body->get_error_data()['status'] ?? 0 ) ) {
					break; // unreachable or out of calls: carry on next time
				}
				// Refused (e.g. a deleted vendor): keep what is stored and move on, or it would hold up the rest.
				$stored = $this->read_rentec_cache( $url, $api_key );
				$body   = $stored ? json_decode( $stored->body, true ) : null;
				$body   = is_array( $body ) ? $body : array( 'data' => array() );
			}
			$this->store_rentec_cache( $url, $api_key, $body );
			$done++;
		}
		return $done;
	}

	/** The files on one bank's transactions of one year, as file rows with what the transaction was (`_txn`). */
	private function rentec_ledger_files( array $ledger, $api_key ) {
		$files = array();
		for ( $page = 1; $page <= 10; $page++ ) {
			$body = $this->request_rentec_for_ops( add_query_arg( $ledger + array( 'page' => $page ), 'https://secure.rentecdirect.com/api/v3/transactions' ), $api_key );
			if ( is_wp_error( $body ) ) {
				return $body;
			}
			foreach ( (array) ( $body['data'] ?? array() ) as $row ) {
				foreach ( is_array( $row ) && is_array( $row['files'] ?? null ) ? $row['files'] : array() as $file ) {
					if ( ! is_array( $file ) || empty( $file['file_id'] ) ) {
						continue;
					}
					$files[] = array_merge( $file, array(
						'transaction_id' => absint( $row['transaction_id'] ?? 0 ),
						'_txn'           => array(
							'date'        => substr( (string) ( $row['transaction_time'] ?? '' ), 0, 10 ),
							'amount'      => abs( (float) ( $row['amount'] ?? 0 ) ),
							'memo'        => sanitize_text_field( (string) ( $row['memo'] ?? $row['description'] ?? '' ) ),
							'property_id' => absint( $row['property_id'] ?? 0 ),
							'renter_id'   => absint( $row['renter_id'] ?? 0 ),
							'vendor_id'   => absint( $row['vendor_id'] ?? 0 ),
						),
					) );
				}
			}
			if ( empty( $body['summary']['more_records'] ) ) {
				break;
			}
		}
		return array( 'data' => $files );
	}

	/** `$rows` (Rentec's newest 100) plus every file in the stored lists, once each. */
	private function rentec_known_files( array $rows, $api_key ) {
		global $wpdb;
		$this->ensure_rentec_cache_table();
		$files = array();
		$add   = static function ( $list ) use ( &$files ) {
			foreach ( (array) $list as $file ) {
				$id = is_array( $file ) ? absint( $file['file_id'] ?? 0 ) : 0;
				if ( $id ) {
					// The same file can come from its transaction and its property: keep what each says.
					$files[ $id ] = ( $files[ $id ] ?? array() ) + array_filter( $file, static function ( $value ) {
						return null !== $value && '' !== $value;
					} );
				}
			}
		};
		$add( $rows );
		foreach ( (array) $wpdb->get_col( $wpdb->prepare( "SELECT body FROM `{$this->rentec_cache_table()}` WHERE key_hash=%s AND resource='files' AND records>0 ORDER BY synced_at DESC", md5( $api_key ) ) ) as $body ) { // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			$add( json_decode( $body, true )['data'] ?? array() );
		}
		return array_values( $files );
	}

	/** How many of the file lists have been read, so a screen can say the count is still growing. */
	private function rentec_file_index( $api_key ) {
		$read    = $this->rentec_file_lists_read( $api_key );
		$targets = array_keys( $this->rentec_file_targets( $api_key ) );
		return array( 'total' => count( $targets ), 'done' => count( array_filter( $targets, function ( $url ) use ( $read ) {
			return isset( $read[ md5( $this->normalize_rentec_url( $url ) ) ] );
		} ) ) );
	}

	/** After an upload: the lists of whatever it was attached to are read again when next needed. */
	private function expire_rentec_file_lists( array $attached, $api_key ) {
		global $wpdb;
		$this->ensure_rentec_cache_table();
		foreach ( array( 'renter_id', 'property_id', 'vendor_id', 'workorder_id' ) as $field ) {
			if ( absint( $attached[ $field ] ?? 0 ) ) {
				$url = add_query_arg( $field, absint( $attached[ $field ] ), $this->rentec_list_url( 'files' ) );
				$wpdb->update( $this->rentec_cache_table(), array( 'synced_at' => '2000-01-01 00:00:00' ), array( 'key_hash' => md5( $api_key ), 'cache_key' => md5( $this->normalize_rentec_url( $url ) ) ) );
			}
		}
	}

	/** What a file is, from its mark, name and what it is attached to. Rentec has no categories. First match wins. */
	private static function rentec_file_category( $filename, $current, $level ) {
		$marks = array( 'Lease' => 'Leases', 'Insurance' => 'Insurance', 'Notice' => 'Notices' );
		foreach ( $marks as $mark => $category ) {
			if ( in_array( $mark, $current, true ) ) {
				return $category;
			}
		}
		$name  = ' ' . strtolower( preg_replace( '/[^A-Za-z0-9]+/', ' ', (string) $filename ) ) . ' ';
		$rules = array(
			'Court'               => '/summons|complaint|evict|judge?ment| writ |scra|ejectment| cvm /',
			'Notices'             => '/notice|demand|late rent/',
			'Insurance'           => '/insur| coi |liability| acord | policy /',
			'Tax forms'           => '/ w ?9 |1099/',
			'Applications & ID'   => '/application|driver|passport| id |id card|background|credit report|pay ?stub| w ?2 |bank statement/',
			'Leases'              => '/lease|rental agreement|addendum|renewal/',
			'Inspections'         => '/inspection|move ?(in|out)|checklist|walk ?through/',
			'Invoices & receipts' => '/invoice|receipt| inv |estimate|quote| bill /',
		);
		foreach ( $rules as $category => $pattern ) {
			if ( preg_match( $pattern, $name ) ) {
				return $category;
			}
		}
		if ( 'transaction' === $level ) {
			return 'Invoices & receipts';
		}
		return preg_match( '/\.(jpe?g|png|gif|webp|heic|mp4|mov)$/i', (string) $filename ) ? 'Photos' : 'Other';
	}

	/**
	 * Files tab rows: every file known (rentec_known_files). `$q` searches file names, people, properties and addresses (a
	 * tenant also matches through the property they rent); a match whose list was not read yet is asked for now.
	 * Every row gets `_attached_to`, e.g. "Tenant · Jane Doe", with its parts `_level` (tenant, property, vendor…), `_name`
	 * and `_holder` ("renter_id:123"), `_category`, and `_current`: its marks ("Lease, Insurance").
	 * Of each tenant's late-rent demand letters only the newest is kept (`_older` counts the rest).
	 * With `$only` (a kind), just the files marked as that kind.
	 *
	 * @return array|WP_Error
	 */
	private function rentec_files_for_ops( array $rows, $q, $key, $account, $only = '' ) {
		$tenants    = array();
		$properties = array();
		$tenant_body   = $this->cached_rentec_for_ops( 'https://secure.rentecdirect.com/api/v3/tenants', $key, 600 );
		$property_body = $this->cached_rentec_for_ops( add_query_arg( 'include_subunits', 'true', 'https://secure.rentecdirect.com/api/v3/properties' ), $key, 600 );
		foreach ( is_wp_error( $tenant_body ) ? array() : (array) ( $tenant_body['data'] ?? array() ) as $tenant ) {
			if ( is_array( $tenant ) && ! empty( $tenant['renter_id'] ) ) {
				$tenants[ absint( $tenant['renter_id'] ) ] = $tenant;
			}
		}
		foreach ( is_wp_error( $property_body ) ? array() : $this->flatten_rentec_properties_for_ops( $property_body['data'] ?? array() ) as $property ) {
			if ( is_array( $property ) && ! empty( $property['property_id'] ) ) {
				$properties[ absint( $property['property_id'] ) ] = $property;
			}
		}
		$tenant_name   = static function ( $tenant ) {
			$name = trim( (string) ( $tenant['f_name'] ?? '' ) . ' ' . (string) ( $tenant['l_name'] ?? '' ) );
			return '' !== $name ? $name : (string) ( $tenant['company'] ?? '' );
		};
		$property_name = static function ( $property ) {
			return trim( (string) ( $property['nickname'] ?? '' ) . ' ' . (string) ( $property['address'] ?? '' ) );
		};
		$orders = array();
		$people = array( 'vendor' => array(), 'owner' => array() );
		foreach ( '' === $only ? array( 'work_orders' => 'workorder_id', 'vendors' => 'vendor_id', 'owners' => 'owner_id' ) : array() as $list => $field ) {
			$body = $this->cached_rentec_for_ops( $this->rentec_list_url( $list ), $key );
			foreach ( is_wp_error( $body ) ? array() : (array) ( $body['data'] ?? array() ) as $item ) {
				$id = is_array( $item ) ? absint( $item[ $field ] ?? 0 ) : 0;
				if ( $id && 'work_orders' === $list ) {
					$orders[ $id ] = $item;
				} elseif ( $id ) {
					$people[ 'vendors' === $list ? 'vendor' : 'owner' ][ $id ] = trim( (string) ( $item['name'] ?? '' ) ) ?: ( $tenant_name( $item ) ?: (string) ( $item['contact'] ?? '' ) );
				}
			}
		}
		$all_marks = get_option( self::CURRENT_FILES_OPTION, array() );
		$marks     = is_array( $all_marks ) ? (array) ( $all_marks[ $account ] ?? array() ) : array();
		$marked    = array(); // file_id => file row, with the party it is marked for
		foreach ( $marks as $kind => $files ) {
			if ( '' !== $only && $only !== $kind ) {
				continue;
			}
			foreach ( (array) $files as $party => $file ) {
				$marked[ absint( $file['file_id'] ?? 0 ) ] = array( $party, $file );
			}
		}

		$q = trim( $q );
		if ( '' !== $q ) {
			$targets = array();
			foreach ( $properties as $id => $property ) {
				if ( false !== stripos( $property_name( $property ), $q ) ) {
					$targets[] = array( 'property_id', $id );
				}
			}
			foreach ( $tenants as $id => $tenant ) {
				$text = $tenant_name( $tenant );
				foreach ( (array) ( $tenant['properties'] ?? array() ) as $rented ) {
					$text .= ' ' . (string) ( is_array( $rented ) ? ( $rented['nickname'] ?? '' ) : '' );
				}
				if ( false !== stripos( $text, $q ) ) {
					$targets[] = array( 'renter_id', $id );
				}
			}
			// One Rentec call per match not read yet; a broad search is cut short rather than spending the rate limit.
			$read    = $this->rentec_file_lists_read( $key );
			$failure = null;
			$calls   = 0;
			foreach ( $targets as $target ) {
				$url = add_query_arg( $target[0], $target[1], $this->rentec_list_url( 'files' ) );
				if ( $calls >= 15 || ( $read[ md5( $this->normalize_rentec_url( $url ) ) ] ?? 0 ) > strtotime( '2001-01-01 UTC' ) ) {
					continue;
				}
				$calls++;
				$body    = $this->cached_rentec_for_ops( $url, $key );
				$failure = is_wp_error( $body ) ? $body : $failure;
			}
		}
		if ( '' === $only ) {
			$rows = $this->rentec_known_files( $rows, $key );
		}
		$listed = array_flip( array_map( 'absint', array_column( $rows, 'file_id' ) ) );
		foreach ( $marked as $file_id => $mark ) {
			if ( ! isset( $listed[ $file_id ] ) ) {
				$rows[] = $mark[1];
			}
		}
		// Newest first; a search puts the marked files on top.
		usort( $rows, static function ( $a, $b ) use ( $q, $marked ) {
			if ( '' !== $q ) {
				$first = (int) isset( $marked[ absint( $b['file_id'] ?? 0 ) ] ) <=> (int) isset( $marked[ absint( $a['file_id'] ?? 0 ) ] );
				if ( $first ) {
					return $first;
				}
			}
			return strcmp( (string) ( $b['upload_date'] ?? '' ), (string) ( $a['upload_date'] ?? '' ) );
		} );

		// "02 Late Rent Demand for Possession - Terminate the Lease (370).pdf" is posted every month: keep the newest per tenant.
		$newest = array();
		foreach ( $rows as $index => $row ) {
			$party = self::rentec_file_party( $row );
			$name  = preg_replace( '/[\s_-]+/', ' ', (string) ( $row['filename'] ?? '' ) );
			if ( '' === $party || false === stripos( $name, 'late rent demand for possession' ) || isset( $marked[ absint( $row['file_id'] ?? 0 ) ] ) ) {
				continue;
			}
			if ( ! isset( $newest[ $party ] ) ) {
				$newest[ $party ] = $index;
				continue;
			}
			$rows[ $newest[ $party ] ]['_older'] = ( $rows[ $newest[ $party ] ]['_older'] ?? 0 ) + 1;
			unset( $rows[ $index ] );
		}
		$rows = array_values( $rows );

		foreach ( $rows as &$row ) {
			if ( ! is_array( $row ) ) {
				continue;
			}
			$renter   = absint( $row['renter_id'] ?? 0 );
			$property = absint( $row['property_id'] ?? 0 );
			$txn      = is_array( $row['_txn'] ?? null ) ? $row['_txn'] : array();
			$order    = $orders[ absint( $row['workorder_id'] ?? 0 ) ] ?? array();
			$level    = '';
			$name     = '';
			$holder   = '';
			foreach ( self::FILE_LEVELS as $field => $kind ) {
				$id = absint( $row[ $field ] ?? 0 );
				if ( ! $id ) {
					continue;
				}
				$level  = $kind[0];
				$holder = $field . ':' . $id;
				if ( 'tenant' === $level ) {
					$name = isset( $tenants[ $id ] ) ? $tenant_name( $tenants[ $id ] ) : '';
				} elseif ( 'property' === $level ) {
					$name = isset( $properties[ $id ] ) ? ( trim( (string) ( $properties[ $id ]['nickname'] ?? '' ) ) ?: $property_name( $properties[ $id ] ) ) : '';
				} elseif ( 'vendor' === $level || 'owner' === $level ) {
					$name = $people[ $level ][ $id ] ?? '';
				} elseif ( 'work_order' === $level ) {
					$name = '#' . ( absint( $order['wo_number'] ?? 0 ) ?: $id );
				} elseif ( 'transaction' === $level && $txn ) {
					$who  = $people['vendor'][ $txn['vendor_id'] ] ?? ( isset( $tenants[ $txn['renter_id'] ] ) ? $tenant_name( $tenants[ $txn['renter_id'] ] ) : '' );
					$name = implode( ' · ', array_filter( array( $who ?: $txn['memo'], '$' . number_format( $txn['amount'], 2 ), $txn['date'] ) ) );
				}
				$name = '' !== $name ? $name : '#' . $id;
				break;
			}
			$row['_level']       = $level;
			$row['_name']        = sanitize_text_field( $name );
			$row['_holder']      = $holder;
			$row['_attached_to'] = sanitize_text_field( $level ? self::FILE_LEVELS[ strtok( $holder, ':' ) ][1] . ' · ' . $name : '' );

			$party   = self::rentec_file_party( $row );
			$current = array();
			foreach ( self::CURRENT_FILE_KINDS as $kind => $name ) {
				if ( '' !== $party && absint( $marks[ $kind ][ $party ]['file_id'] ?? 0 ) === absint( $row['file_id'] ?? 0 ) ) {
					$current[] = $name;
				}
			}
			// Where the tenant lives (every property they are linked to), or the property itself.
			$places = array();
			$at = $property ?: absint( $order['property_id'] ?? 0 ) ?: absint( $txn['property_id'] ?? 0 );
			foreach ( $renter ? (array) ( $tenants[ $renter ]['properties'] ?? array() ) : array( $properties[ $at ] ?? array() ) as $place ) {
				$places[] = is_array( $place ) ? trim( (string) ( $place['nickname'] ?? '' ) ) ?: trim( (string) ( $place['address'] ?? '' ) ) : '';
			}
			$row['_property'] = sanitize_text_field( implode( ', ', array_unique( array_filter( $places ) ) ) );
			$row['_party']   = $party;
			$row['_current'] = implode( ', ', $current );
			$row['_category'] = self::rentec_file_category( $row['filename'] ?? '', $current, $level );
			$row['_find']     = $renter ? '' : (string) ( $properties[ $at ]['address'] ?? '' );
			unset( $row['_txn'] );
		}
		unset( $row );
		if ( '' !== $q ) {
			$hits = array_flip( array_map( static function ( $target ) {
				return $target[0] . ':' . $target[1];
			}, $targets ) );
			$rows = array_values( array_filter( $rows, static function ( $row ) use ( $q, $hits ) {
				return isset( $hits[ $row['_holder'] ] ) || false !== stripos( implode( ' ', array( $row['filename'] ?? '', $row['_attached_to'], $row['_property'], $row['_find'] ) ), $q );
			} ) );
			// Say so rather than "no files" when Rentec refused (e.g. its rate limit).
			if ( $failure && ! $rows ) {
				return $failure;
			}
		}
		return array_map( static function ( $row ) {
			unset( $row['_find'] );
			return $row;
		}, $rows );
	}

	/** The tenant or property a file belongs to ("renter_id:123"), or "" for transaction, work order and other files. */
	private static function rentec_file_party( $file ) {
		foreach ( array( 'renter_id', 'property_id' ) as $field ) {
			if ( ! empty( $file[ $field ] ) ) {
				return $field . ':' . absint( $file[ $field ] );
			}
		}
		return '';
	}

	/**
	 * Insurance papers in Rentec, from the local file lists (no Rentec call): marked as current insurance, or named like one
	 * (Rentec has no categories), as a PDF or photo attached to a tenant, property or owner. Vendor, work order and
	 * transaction attachments are left out. Kept 15 minutes: reading every stored list is slow.
	 *
	 * @return array rows: account, file_id, filename, upload_date, bytes, renter_id, property_id, owner_id, current
	 */
	public static function insurance_files() {
		$hit = get_transient( 'ajcore_ra_insurance_files' );
		if ( is_array( $hit ) ) {
			return $hit;
		}
		$accounts = self::rows_for_sync( 'files' );
		if ( is_wp_error( $accounts ) ) {
			return array();
		}
		$self  = self::instance();
		$keys  = $self->get_rentec_accounts_for_ops();
		$marks = (array) get_option( self::CURRENT_FILES_OPTION, array() );
		$named = '/insur| coi | eoi |liability| acord | polic(y|ies) |declarations? page| dec page| decs? | renters |lemonade|steadily|state farm|allstate|geico|assurant|evidence of coverage/';
		$out   = array();
		foreach ( $accounts as $account => $data ) {
			$marked = array();
			foreach ( (array) ( $marks[ $account ]['insurance'] ?? array() ) as $file ) {
				$marked[ absint( $file['file_id'] ?? 0 ) ] = $file;
			}
			$rows = $self->rentec_known_files( $data['rows'], $keys[ $account ]['key'] );
			$have = array_flip( array_map( 'absint', array_column( $rows, 'file_id' ) ) );
			foreach ( array_merge( $rows, array_values( array_diff_key( $marked, $have ) ) ) as $file ) {
				$id   = absint( $file['file_id'] ?? 0 );
				$name = (string) ( $file['filename'] ?? '' );
				if ( ! $id || ! preg_match( '/\.(pdf|jpe?g|png|webp)$/i', $name ) || ! empty( $file['vendor_id'] ) || ! empty( $file['workorder_id'] ) || ! empty( $file['transaction_id'] ) || isset( $file['_txn'] ) ) {
					continue;
				}
				if ( empty( $file['renter_id'] ) && empty( $file['property_id'] ) && empty( $file['owner_id'] ) ) {
					continue;
				}
				$plain = ' ' . strtolower( preg_replace( '/[^A-Za-z0-9]+/', ' ', preg_replace( '/\.\w+$/', '', $name ) ) ) . ' ';
				if ( ! isset( $marked[ $id ] ) && ! preg_match( $named, $plain ) ) {
					continue;
				}
				$out[] = array(
					'account'     => (string) $account,
					'file_id'     => $id,
					'filename'    => $name,
					'upload_date' => (string) ( $file['upload_date'] ?? '' ),
					'bytes'       => absint( $file['bytes'] ?? 0 ),
					'renter_id'   => absint( $file['renter_id'] ?? 0 ),
					'property_id' => absint( $file['property_id'] ?? 0 ),
					'owner_id'    => absint( $file['owner_id'] ?? 0 ),
					'current'     => isset( $marked[ $id ] ),
				);
			}
		}
		set_transient( 'ajcore_ra_insurance_files', $out, 15 * MINUTE_IN_SECONDS );
		return $out;
	}

	/** One Rentec file's bytes for the Insurance module, or WP_Error. */
	public static function file_bytes( $account, $file_id ) {
		$self = self::instance();
		$key  = (string) ( $self->get_rentec_accounts_for_ops()[ $account ]['key'] ?? '' );
		if ( '' === $key ) {
			return new WP_Error( 'ajcore_rentec_account', 'Unknown Rentec account.', array( 'status' => 400 ) );
		}
		$file = $self->fetch_rentec_file( $file_id, $key );
		return is_wp_error( $file ) ? $file : $file['contents'];
	}

	/** Sends one Rentec file's contents (Rentec: GET /files/{id}?download=true). Errors are the usual JSON. */
	public function download_ops_rentec_file( WP_REST_Request $request ) {
		$selected = $this->get_rentec_account_for_ops_request( $request );
		if ( is_wp_error( $selected ) ) {
			return $selected;
		}
		$file = $this->fetch_rentec_file( $request->get_param( 'id' ), $selected['account']['key'] );
		if ( is_wp_error( $file ) ) {
			return $file;
		}
		$contents = $file['contents'];
		$type     = $file['type'];
		while ( ob_get_level() ) {
			ob_end_clean();
		}
		nocache_headers();
		header( 'Content-Type: ' . ( preg_match( '#^[\w.+-]+/[\w.+-]+#', $type, $match ) ? $match[0] : 'application/octet-stream' ) );
		header( 'Content-Length: ' . strlen( $contents ) );
		header( 'Content-Disposition: attachment' );
		header( 'X-Content-Type-Options: nosniff' );
		echo $contents; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- file bytes
		exit;
	}

	/** A file's contents and content type from Rentec (one call of the shared rate limit), or WP_Error. */
	private function fetch_rentec_file( $file_id, $api_key ) {
		$slot = $this->rentec_take_call_slot( $api_key );
		if ( is_wp_error( $slot ) ) {
			return $slot;
		}
		$response = wp_remote_get( 'https://secure.rentecdirect.com/api/v3/files/' . absint( $file_id ) . '?download=true', array(
			'headers'     => array( 'X-API-Key' => $api_key ),
			'timeout'     => 60,
			'redirection' => 0,
		) );
		if ( is_wp_error( $response ) ) {
			return new WP_Error( 'ajcore_rentec_download_failed', 'Rentec: ' . $response->get_error_message(), array( 'status' => 424 ) );
		}
		$status = (int) wp_remote_retrieve_response_code( $response );
		if ( 200 !== $status ) {
			return new WP_Error( 'ajcore_rentec_download_failed', sprintf( __( 'Rentec returned HTTP status %d.', 'ajcore-ra' ), $status ), array( 'status' => in_array( $status, array( 404, 429 ), true ) ? $status : 424 ) );
		}
		return array( 'contents' => wp_remote_retrieve_body( $response ), 'type' => (string) wp_remote_retrieve_header( $response, 'content-type' ) );
	}

	/** Every marked current file, for all accounts (AJOps' Eviction picks up the leases and notices). */
	public function get_ops_rentec_current_files() {
		$files = array();
		foreach ( (array) get_option( self::CURRENT_FILES_OPTION, array() ) as $account => $kinds ) {
			foreach ( (array) $kinds as $kind => $parties ) {
				foreach ( (array) $parties as $party => $file ) {
					$files[] = array(
						'account'     => (string) $account,
						'kind'        => (string) $kind,
						'party'       => (string) $party,
						'file_id'     => absint( $file['file_id'] ?? 0 ),
						'filename'    => (string) ( $file['filename'] ?? '' ),
						'upload_date' => (string) ( $file['upload_date'] ?? '' ),
						'bytes'       => absint( $file['bytes'] ?? 0 ),
					);
				}
			}
		}
		return rest_ensure_response( array( 'files' => $files ) );
	}

	/** Marks a file as its tenant's or property's current lease, insurance or notice, replacing the earlier one, or clears the mark. */
	public function save_ops_rentec_current_file( WP_REST_Request $request ) {
		$selected = $this->get_rentec_account_for_ops_request( $request );
		if ( is_wp_error( $selected ) ) {
			return $selected;
		}
		$file_id = absint( $request->get_param( 'file_id' ) );
		$kind    = sanitize_key( (string) $request->get_param( 'kind' ) );
		if ( ! $file_id || ! isset( self::CURRENT_FILE_KINDS[ $kind ] ) ) {
			return new WP_Error( 'ajcore_rentec_current_file', __( 'A file and a kind (lease, insurance or notice) are required.', 'ajcore-ra' ), array( 'status' => 400 ) );
		}
		$file = null;
		if ( rest_sanitize_boolean( $request->get_param( 'current' ) ) ) {
			// Read from Rentec, so the mark goes to whoever the file really belongs to.
			$body = $this->request_rentec_for_ops( 'https://secure.rentecdirect.com/api/v3/files/' . $file_id, $selected['account']['key'] );
			if ( is_wp_error( $body ) ) {
				return $body;
			}
			$file = (array) ( $body['data'] ?? array() );
			if ( '' === self::rentec_file_party( $file ) ) {
				return new WP_Error( 'ajcore_rentec_current_file_party', __( 'Only a file attached to a tenant or property can be marked.', 'ajcore-ra' ), array( 'status' => 400 ) );
			}
		}
		$all     = get_option( self::CURRENT_FILES_OPTION, array() );
		$all     = is_array( $all ) ? $all : array();
		$account = (string) $selected['id'];
		if ( $file ) {
			$all[ $account ][ $kind ][ self::rentec_file_party( $file ) ] = array_intersect_key( $file, array_flip( array( 'file_id', 'property_id', 'renter_id', 'filename', 'upload_date', 'bytes' ) ) );
		} else {
			foreach ( (array) ( $all[ $account ][ $kind ] ?? array() ) as $party => $marked ) {
				if ( absint( $marked['file_id'] ?? 0 ) === $file_id ) {
					unset( $all[ $account ][ $kind ][ $party ] );
				}
			}
		}
		update_option( self::CURRENT_FILES_OPTION, $all, false );
		return rest_ensure_response( array( 'success' => true ) );
	}

	/** Adds _party ("Tenant: Jane Doe"), _party_type and _preview to message rows (one bulk call per party type present). */
	private function label_rentec_messages_for_ops( array $rows, $key ) {
		$sources = array(
			'renter_id'   => array( 'Tenant', 'tenants', 'renter_id' ),
			'vendor_id'   => array( 'Vendor', 'vendors', 'vendor_id' ),
			'owner_id'    => array( 'Owner', 'owners', 'owner_id' ),
			'prospect_id' => array( 'Lead', 'leads', 'prospect_id' ),
		);
		$names = array();
		foreach ( $sources as $field => $src ) {
			$needed = false;
			foreach ( $rows as $row ) {
				if ( ! empty( $row[ $field ] ) ) {
					$needed = true;
					break;
				}
			}
			if ( ! $needed ) {
				continue;
			}
			$body = $this->cached_rentec_for_ops( 'https://secure.rentecdirect.com/api/v3/' . $src[1], $key, 600 );
			if ( is_wp_error( $body ) ) {
				continue;
			}
			foreach ( (array) ( $body['data'] ?? array() ) as $person ) {
				if ( ! is_array( $person ) || empty( $person[ $src[2] ] ) ) {
					continue;
				}
				$name = trim( (string) ( $person['f_name'] ?? '' ) . ' ' . (string) ( $person['l_name'] ?? '' ) );
				$name = '' !== $name ? $name : (string) ( $person['name'] ?? $person['company'] ?? $person['contact'] ?? '' );
				$names[ $field ][ absint( $person[ $src[2] ] ) ] = sanitize_text_field( $name );
			}
		}
		foreach ( $rows as &$row ) {
			$row['_party'] = '';
			$row['_party_type'] = '';
			foreach ( $sources as $field => $src ) {
				if ( ! empty( $row[ $field ] ) ) {
					$row['_party_type'] = $src[0];
					$row['_party']      = $names[ $field ][ absint( $row[ $field ] ) ] ?? ( $src[0] . ' #' . absint( $row[ $field ] ) );
					break;
				}
			}
			$text = trim( preg_replace( '/\s+/', ' ', wp_strip_all_tags( (string) ( $row['body'] ?? '' ) ) ) );
			$row['_preview'] = mb_substr( $text, 0, 160 );
			$row['_direction'] = 'OUT' === ( $row['direction'] ?? '' ) ? 'Sent' : ( 'IN' === ( $row['direction'] ?? '' ) ? 'Received' : (string) ( $row['direction'] ?? '' ) );
		}
		unset( $row );
		usort( $rows, function ( $a, $b ) {
			return strcmp( (string) ( $b['email_time'] ?? '' ), (string) ( $a['email_time'] ?? '' ) );
		} );
		return $rows;
	}


	public function get_ops_rentec_resource( WP_REST_Request $request ) {
		$started  = microtime( true );
		$this->rentec_live_calls = 0;
		$selected = $this->get_rentec_account_for_ops_request( $request );
		if ( is_wp_error( $selected ) ) {
			return $selected;
		}

		// Rentec > Insurance was removed 2026-12-17: policies live in AJOps Insurance (AJCore modules/insurance); the
		// "current insurance" marks on Files stay (CURRENT_FILE_KINDS) for the later import into it.
		$allowed_resources = array( 'invoices', 'tenants', 'leads', 'vendors', 'transactions', 'work_orders', 'files', 'messages', 'leases', 'properties', 'owners', 'accounts', 'products', 'applications', 'banks' );
		$resource          = sanitize_key( (string) $request->get_param( 'resource' ) );
		if ( ! in_array( $resource, $allowed_resources, true ) ) {
			$resource = 'work_orders';
		}
		$account  = $selected['id'];
		$accounts = $selected['accounts'];

		$url = $this->rentec_list_url( $resource );
		if ( 'messages' === $resource && rest_sanitize_boolean( $request->get_param( 'unread_only' ) ) ) {
			$url = add_query_arg( 'unread_only', 'true', $url );
		}

		$statuses = array();
		if ( 'work_orders' === $resource ) {
			$allowed_statuses = array( 'OpenU', 'OpenA', 'Parts', 'Work', 'Finalized', 'Closed' );
			$statuses         = array_values( array_intersect( $allowed_statuses, array_filter( array_map( 'trim', explode( ',', (string) $request->get_param( 'statuses' ) ) ) ) ) );
			if ( empty( $statuses ) ) {
				$statuses = array( 'OpenU', 'OpenA', 'Parts', 'Work', 'Finalized' );
			}
			$url = add_query_arg( 'age', '3650d', $url );
		}

		$this->rentec_bypass_cache = rest_sanitize_boolean( $request->get_param( 'refresh' ) );
		if ( 'transactions' === $resource ) {
			$body = $this->fetch_rentec_transactions_for_ops( $request, $accounts[ $account ]['key'] );
		} elseif ( 'invoices' === $resource ) {
			$body = $this->rentec_invoices_for_ops( $accounts[ $account ]['key'] );
		} else {
			$body = $this->cached_rentec_for_ops( $url, $accounts[ $account ]['key'], 120 );
		}
		if ( is_wp_error( $body ) ) {
			return $body;
		}
		$rows = isset( $body['data'] ) && is_array( $body['data'] ) ? $body['data'] : array();
		if ( 'work_orders' === $resource ) {
			$api_key     = $accounts[ $account ]['key'];
			$wo_expenses = $this->rentec_work_order_expenses( $api_key );
			// Link order: 1) the saved link (kept once found, so later Memo/bank/status edits in Rentec cannot break it);
			// 2) "WO #" in the transaction's text; 3) the work order's own "INVOICE POSTED" note ("Rentec transaction
			// #<id>", written on Post); 4) an expense with no "WO #" by property + cost (+ vendor). New links are saved.
			$saved   = $this->rentec_wo_links( $api_key );
			$changed = false;
			foreach ( $rows as $row ) {
				$number = (string) ( is_array( $row ) ? ( $row['wo_number'] ?? '' ) : '' );
				if ( '' === $number ) {
					continue;
				}
				$match = null;
				if ( isset( $saved[ $number ] ) ) {
					$match = $this->rentec_wo_expenses_by_txn[ $saved[ $number ] ] ?? null;
					if ( $match ) {
						$this->take_unlinked_wo_expense( $match['transaction_id'] );
					}
				}
				if ( ! $match && ! isset( $wo_expenses[ $number ] ) ) {
					$match = $this->wo_expense_from_notes( $row, $api_key ) ?? $this->match_unlinked_wo_expense( $row );
				}
				if ( $match ) {
					$wo_expenses[ $number ] = $match;
				}
				$txn = absint( $wo_expenses[ $number ]['transaction_id'] ?? 0 );
				if ( $txn && ( $saved[ $number ] ?? 0 ) !== $txn ) {
					$saved[ $number ] = $txn;
					$changed          = true;
				}
			}
			if ( $changed ) {
				$this->save_rentec_wo_links( $api_key, $saved );
			}
			// A work order whose invoice is still Unpaid stays listed whatever its status (e.g. Closed but not yet paid).
			$rows = array_values(
				array_filter(
					$rows,
					function ( $row ) use ( $statuses, $wo_expenses ) {
						$expense = $wo_expenses[ (string) ( $row['wo_number'] ?? '' ) ] ?? null;
						if ( $expense && 'Paid' !== $expense['status'] ) {
							return true;
						}
						$status = (string) ( $row['status'] ?? '' );
						if ( 'Unassigned' === $status ) {
							$status = 'OpenU';
						} elseif ( 'Assigned' === $status ) {
							$status = 'OpenA';
						}
						return in_array( $status, $statuses, true );
					}
				)
			);

			// Work-order list rows only contain property/vendor IDs. Resolve both resources in
			// two bulk calls so AJOps can show the address and assignee without an N+1 request.
			$property_body = $this->cached_rentec_for_ops( add_query_arg( 'include_subunits', 'true', 'https://secure.rentecdirect.com/api/v3/properties' ), $accounts[ $account ]['key'], 600 );
			$vendor_body   = $this->cached_rentec_for_ops( 'https://secure.rentecdirect.com/api/v3/vendors', $accounts[ $account ]['key'], 600 );
			$tenant_body   = $this->cached_rentec_for_ops( 'https://secure.rentecdirect.com/api/v3/tenants', $accounts[ $account ]['key'], 600 );
			$properties    = array();
			$vendors       = array();
			$renters       = array();
			if ( ! is_wp_error( $tenant_body ) ) {
				foreach ( (array) ( $tenant_body['data'] ?? array() ) as $tenant ) {
					if ( is_array( $tenant ) && ! empty( $tenant['renter_id'] ) ) {
						$name = trim( (string) ( $tenant['f_name'] ?? '' ) . ' ' . (string) ( $tenant['l_name'] ?? '' ) );
						$renters[ absint( $tenant['renter_id'] ) ] = '' !== $name ? $name : (string) ( $tenant['company'] ?? '' );
					}
				}
			}
			if ( ! is_wp_error( $property_body ) ) {
				foreach ( $this->flatten_rentec_properties_for_ops( $property_body['data'] ?? array() ) as $property ) {
					if ( is_array( $property ) && ! empty( $property['property_id'] ) ) $properties[ absint( $property['property_id'] ) ] = $property;
				}
			}
			if ( ! is_wp_error( $vendor_body ) ) {
				foreach ( (array) ( $vendor_body['data'] ?? array() ) as $vendor ) {
					if ( is_array( $vendor ) && ! empty( $vendor['vendor_id'] ) ) $vendors[ absint( $vendor['vendor_id'] ) ] = $vendor;
				}
			}
			// Files attached to each work order, from the synced files list (an invoice on file = INV).
			$wo_files   = array();
			$files_body = $this->cached_rentec_for_ops( $this->rentec_list_url( 'files' ), $accounts[ $account ]['key'] );
			foreach ( is_wp_error( $files_body ) ? array() : (array) ( $files_body['data'] ?? array() ) as $file ) {
				$wid = is_array( $file ) ? absint( $file['workorder_id'] ?? 0 ) : 0;
				if ( $wid ) {
					$wo_files[ $wid ] = ( $wo_files[ $wid ] ?? 0 ) + 1;
				}
			}
			$list_notes    = AJCore_RA_WO_Vendor::list_notes( (string) $account );
			$vendor_states = AJCore_RA_WO_Vendor::states( (string) $account ); // vendor link: awaiting / accepted / rejected / fixed
			foreach ( $rows as &$row ) {
				$row['_rentec_web']   = $accounts[ $account ]['web'];
				$row['_vendor_state'] = $vendor_states[ absint( $row['workorder_id'] ?? 0 ) ] ?? null;
				// Invoice state: Not posted / Unpaid (posted to the Unpaid Invoices bank) / Paid (moved to a real bank).
				$expense            = $wo_expenses[ (string) ( $row['wo_number'] ?? '' ) ] ?? null;
				$row['_pay']        = $expense ? $expense['status'] : 'Not posted';
				$row['_expense']    = $expense;
				$property = $properties[ absint( $row['property_id'] ?? 0 ) ] ?? array();
				$vendor   = $vendors[ absint( $row['vendor_id'] ?? 0 ) ] ?? array();
				$city     = implode( ', ', array_filter( array_map( 'strval', array( $property['city'] ?? '', $property['state'] ?? '', $property['zip'] ?? '' ) ) ) );
				$row['_address'] = implode( ', ', array_filter( array_map( 'strval', array( $property['address'] ?? '', $city ) ) ) );
				$assigned = ! empty( $row['assigned'] ) ? $row['assigned'] : ( $vendor['name'] ?? $vendor['company'] ?? $vendor['contact'] ?? '' );
				$row['_assigned_to'] = sanitize_text_field( (string) $assigned );
				$row['_description'] = sanitize_text_field( (string) ( $row['short_desc'] ?? '' ) );
				$row['_details']     = sanitize_textarea_field( (string) ( $row['description'] ?? '' ) );
				$row['_renter_name'] = sanitize_text_field( (string) ( $renters[ absint( $row['renter_id'] ?? 0 ) ] ?? '' ) );
				// AJOps workflow: OPEN (no expense posted yet, even with an invoice attached) → UNPD
				// (expense posted to the Unpaid Invoices bank) → PAID (moved to a real bank in Rentec).
				$row['_files_count'] = $wo_files[ absint( $row['workorder_id'] ?? 0 ) ] ?? 0;
				$row['_wo_status']   = $expense ? ( 'Paid' === $expense['status'] ? 'PAID' : 'UNPD' ) : 'OPEN';
				// Property · tenant in one short cell: street with USPS suffixes, tenant as initial + last name.
				$row['_property_renter'] = trim( self::short_street( $row['_address'] ) . ( '' !== $row['_renter_name'] ? ' · ' . self::short_person( $row['_renter_name'] ) : '' ), ' ·' );
				$received            = substr( (string) ( $row['date_received'] ?? '' ), 0, 10 );
				$done                = in_array( canonical_rentec_wo_status( (string) ( $row['status'] ?? '' ) ), array( 'Finalized', 'Closed' ), true );
				$end                 = $done && ! empty( $row['date_resolved'] ) ? strtotime( substr( (string) $row['date_resolved'], 0, 10 ) ) : time();
				$row['_age_days']    = $received && strtotime( $received ) ? max( 0, (int) floor( ( $end - strtotime( $received ) ) / DAY_IN_SECONDS ) ) : '';
				$row['_notes']       = $list_notes[ absint( $row['workorder_id'] ?? 0 ) ] ?? array();
			}
			unset( $row );
			// Open work orders first (unassigned, assigned, parts, in progress), then finalized, then closed; newest first within each.
			$order = array( 'OpenU' => 0, 'OpenA' => 1, 'Parts' => 2, 'Work' => 3, 'Finalized' => 4, 'Closed' => 5 );
			usort( $rows, function ( $a, $b ) use ( $order ) {
				$ra = $order[ canonical_rentec_wo_status( (string) ( $a['status'] ?? '' ) ) ] ?? 9;
				$rb = $order[ canonical_rentec_wo_status( (string) ( $b['status'] ?? '' ) ) ] ?? 9;
				return $ra === $rb ? strcmp( (string) ( $b['date_received'] ?? '' ), (string) ( $a['date_received'] ?? '' ) ) : $ra <=> $rb;
			} );
		}
		if ( 'banks' === $resource ) {
			$holding = $this->rentec_unpaid_bank_ids( $accounts[ $account ]['key'] );
			foreach ( $rows as &$row ) {
				if ( is_array( $row ) ) {
					$row['_unpaid_holding'] = isset( $holding[ absint( $row['bank_id'] ?? 0 ) ] );
				}
			}
			unset( $row );
		}
		if ( 'files' === $resource ) {
			$q    = sanitize_text_field( (string) $request->get_param( 'q' ) );
			$rows = $this->rentec_files_for_ops( $rows, $q, $accounts[ $account ]['key'], (string) $account, '' );
			if ( is_wp_error( $rows ) ) {
				return $rows;
			}
		}
		if ( 'properties' === $resource ) {
			$rows = $this->mark_rentec_ledger_picker( $this->flatten_rentec_properties_for_ops( $rows ) );
			foreach ( $rows as &$row ) {
				$city = implode( ', ', array_filter( array_map( 'strval', array( $row['city'] ?? '', $row['state'] ?? '', $row['zip'] ?? '' ) ) ) );
				$row['_address'] = implode( ', ', array_filter( array_map( 'strval', array( $row['address'] ?? '', $city ) ) ) );
			}
			unset( $row );
		}
		if ( 'tenants' === $resource ) {
			$rows = $this->label_rentec_tenants_for_ops( $rows, $accounts[ $account ]['key'], (string) $account );
		}
		if ( 'messages' === $resource ) {
			$rows = $this->label_rentec_messages_for_ops( $rows, $accounts[ $account ]['key'] );
		}
		if ( 'leases' === $resource ) {
			// Lease rows carry only renter_id/property_id. Resolve both in two bulk calls (same
			// approach as work_orders above) so the tab can show who and where without an N+1.
			$tenant_body   = $this->cached_rentec_for_ops( 'https://secure.rentecdirect.com/api/v3/tenants', $accounts[ $account ]['key'], 600 );
			$property_body = $this->cached_rentec_for_ops( add_query_arg( 'include_subunits', 'true', 'https://secure.rentecdirect.com/api/v3/properties' ), $accounts[ $account ]['key'], 600 );
			$tenants       = array();
			$properties    = array();
			if ( ! is_wp_error( $tenant_body ) ) {
				foreach ( (array) ( $tenant_body['data'] ?? array() ) as $tenant ) {
					if ( is_array( $tenant ) && ! empty( $tenant['renter_id'] ) ) {
						$tenants[ absint( $tenant['renter_id'] ) ] = $tenant;
					}
				}
			}
			if ( ! is_wp_error( $property_body ) ) {
				foreach ( $this->flatten_rentec_properties_for_ops( $property_body['data'] ?? array() ) as $property ) {
					if ( is_array( $property ) && ! empty( $property['property_id'] ) ) {
						$properties[ absint( $property['property_id'] ) ] = $property;
					}
				}
			}

			$today     = current_time( 'Y-m-d' );
			foreach ( $rows as &$row ) {
				$tenant   = $tenants[ absint( $row['renter_id'] ?? 0 ) ] ?? array();
				$property = $properties[ absint( $row['property_id'] ?? 0 ) ] ?? array();
				$name     = trim( (string) ( $tenant['f_name'] ?? '' ) . ' ' . (string) ( $tenant['l_name'] ?? '' ) );
				if ( '' === $name ) {
					$name = (string) ( $tenant['company'] ?? '' );
				}
				$city = implode( ', ', array_filter( array_map( 'strval', array( $property['city'] ?? '', $property['state'] ?? '', $property['zip'] ?? '' ) ) ) );

				$row['_tenant_name']  = sanitize_text_field( $name );
				$row['_tenant_email'] = sanitize_text_field( (string) ( $tenant['email'] ?? '' ) );
				$row['_tenant_phone'] = sanitize_text_field( (string) ( $tenant['phone'] ?? $tenant['mphone'] ?? '' ) );
				$row['_address']      = implode( ', ', array_filter( array_map( 'strval', array( $property['address'] ?? '', $city ) ) ) );

				// A lease with no end date is open-ended, not expired.
				$lease_end          = substr( (string) ( $row['lease_end'] ?? '' ), 0, 10 );
				$row['_lease_state'] = '' === $lease_end ? 'Open-ended' : ( $lease_end < $today ? 'Expired' : 'Active' );
			}
			unset( $row );
		}

		$total = 'work_orders' === $resource
			? count( $rows )
			: ( isset( $body['summary']['records'] ) ? absint( $body['summary']['records'] ) : count( $rows ) );
		// Rentec cannot page its lists, so the full list is fetched once (and cached) and paged here.
		$per_page = min( 200, absint( $request->get_param( 'per_page' ) ) );
		$page_no  = max( 1, absint( $request->get_param( 'page' ) ) );
		if ( in_array( $resource, array( 'messages', 'files' ), true ) ) {
			// `_older`: monthly demand letters folded into the newest one.
			$total = count( $rows ) + array_sum( array_column( $rows, '_older' ) );
		}
		$most = 'files' === $resource ? 20000 : 1000; // the Files dashboard counts them all

		$account_summaries = array();
		foreach ( $accounts as $index => $configured_account ) {
			$account_summaries[] = array(
				'id'         => $index,
				'label'      => $configured_account['label'],
				'configured' => ! empty( $configured_account['key'] ),
				'web'        => $configured_account['web'],
			);
		}

		return rest_ensure_response(
			array(
				'account'  => $account,
				'accounts' => $account_summaries,
				'resource' => $resource,
				'total'    => $total,
				'rows'     => $per_page > 0 ? array_slice( $rows, ( $page_no - 1 ) * $per_page, $per_page ) : array_slice( $rows, 0, $most ),
				'limit'    => $per_page > 0 ? $per_page : $most,
				'file_index' => 'files' === $resource ? $this->rentec_file_index( $accounts[ $account ]['key'] ) : null,
				'page'     => $page_no,
				'per_page' => $per_page,
				'pages'    => $per_page > 0 ? max( 1, (int) ceil( count( $rows ) / $per_page ) ) : 1,
				'filter'   => $body['_filter'] ?? null,
				'summary'  => 'transactions' === $resource ? array_intersect_key( (array) ( $body['summary'] ?? array() ), array_flip( array( 'starting_balance', 'ending_balance', 'more_records', 'partial', 'unpaid_bank' ) ) ) : null,
				// How this answer was made: 0 rentec_calls = served entirely from the local copy.
				'timing'   => array( 'ms' => (int) round( ( microtime( true ) - $started ) * 1000 ), 'rentec_calls' => $this->rentec_live_calls ),
			)
		);
	}

	/**
	 * Transactions for the Transactions tab. Rentec lists transactions only per property_id, renter_id, bank_id or
	 * category_id (an unfiltered list is HTTP 400) and pages at 300 rows.
	 *  - With a filter: that one ledger, up to 3 pages.
	 *  - With none ("All properties"): page 1 of every active bank's ledger (every transaction is booked to a bank),
	 *    keeping only rows that have a property and dropping properties the picker hides (virtual offices etc.); rows on
	 *    units of a picker group are shown under the group. Deposits/transfers (no property) drop out, so nothing is
	 *    counted twice. One request per bank, cached like any list; on a rate limit the banks fetched so far are returned.
	 * Dates (from/to) narrow either mode; without them Rentec returns the last 12 months.
	 */
	/**
	 * Work-order invoices: expenses posted from a work order carry "WO #<number>" in their Memo (Rentec keeps no
	 * other link between the two). Reads each active bank's last 12 months from the local copy that Rentec Sync's
	 * wo_invoices step keeps (Rentec is called only on Refresh, or after a Post expired the copy), newest match per
	 * work-order number. Unpaid = still on the "Unpaid Invoices" bank.
	 *
	 * @return array<string,array> wo_number => transaction_id, status, amount, date, memo, pay_url, bank
	 */
	private function rentec_work_order_expenses( $api_key ) {
		$this->rentec_unlinked_wo_expenses = array();
		$this->rentec_wo_expenses_by_txn   = array();
		$banks = $this->cached_rentec_for_ops( $this->rentec_list_url( 'banks' ), $api_key, 600 );
		if ( is_wp_error( $banks ) ) {
			return array();
		}
		$holding = $this->rentec_unpaid_bank_ids( $api_key );
		$names   = array();
		foreach ( (array) ( $banks['data'] ?? array() ) as $bank ) {
			if ( is_array( $bank ) && ! empty( $bank['bank_id'] ) ) {
				$names[ absint( $bank['bank_id'] ) ] = (string) ( $bank['account_name'] ?? '' );
			}
		}
		$out = array();
		foreach ( $this->rentec_wo_invoice_urls( $api_key ) as $bank_id => $url ) {
			$bank = array( 'account_name' => $names[ $bank_id ] ?? '' );
			$body = $this->cached_rentec_for_ops( $url, $api_key ); // the Rentec Sync copy
			if ( is_wp_error( $body ) ) {
				break; // usually the 60 requests/minute limit: show what was read
			}
			foreach ( (array) ( $body['data'] ?? array() ) as $row ) {
				if ( ! is_array( $row ) || (float) ( $row['amount'] ?? 0 ) >= 0 ) {
					continue;
				}
				$date = substr( (string) ( $row['transaction_time'] ?? '' ), 0, 10 );
				$link = preg_match( '#https?://\S+#i', (string) ( $row['memo'] ?? '' ), $lm ) ? esc_url_raw( $lm[0], array( 'http', 'https' ) ) : '';
				$item = array(
					'transaction_id' => absint( $row['transaction_id'] ?? 0 ),
					'status'         => isset( $holding[ absint( $row['bank_id'] ?? 0 ) ] ) ? 'Unpaid' : 'Paid',
					'amount'         => abs( (float) $row['amount'] ),
					'date'           => $date,
					'memo'           => sanitize_text_field( (string) ( $row['memo'] ?? '' ) ),
					'pay_url'        => $link,
					'bank'           => sanitize_text_field( (string) ( $bank['account_name'] ?? '' ) ),
					'property_id'    => absint( $row['property_id'] ?? 0 ),
					'vendor_id'      => absint( $row['vendor_id'] ?? 0 ),
					'files'          => is_array( $row['files'] ?? null ) ? count( $row['files'] ) : 0,
				);
				if ( $item['transaction_id'] ) {
					$this->rentec_wo_expenses_by_txn[ $item['transaction_id'] ] = $item;
				}
				// "WO #<n>" in Memo, or in any other text Rentec returns for the transaction (e.g. Ref # / Display As,
				// typed in Rentec by staff; the API cannot write those, so they are only read here).
				$texts = array( (string) ( $row['memo'] ?? '' ) );
				foreach ( $row as $key => $value ) {
					if ( 'memo' !== $key && is_string( $value ) ) {
						$texts[] = $value;
					}
				}
				if ( ! preg_match( '/\bWO\s*#\s*(\d+)/i', implode( "\n", $texts ), $m ) ) {
					// No "WO #" anywhere (e.g. the Memo was replaced in Rentec): kept for match_unlinked_wo_expense.
					// Court costs charged to a tenant are never a work order's invoice.
					if ( $item['property_id'] && ! preg_match( '/\bCOURT\s*#/i', implode( "\n", $texts ) ) ) {
						$this->rentec_unlinked_wo_expenses[] = $item;
					}
					continue;
				}
				if ( isset( $out[ $m[1] ] ) && strcmp( $out[ $m[1] ]['date'], $date ) > 0 ) {
					continue;
				}
				$out[ $m[1] ] = $item;
			}
		}
		return $out;
	}

	/**
	 * Saved work-order → invoice links for one Rentec account: wo_number => transaction_id. Kept in an option (not
	 * autoloaded) so a link survives later edits in Rentec (Memo replaced, bank changed on payment, WO closed).
	 */
	private function rentec_wo_links( $api_key ) {
		$all = get_option( 'ajcore_ra_rentec_wo_links', array() );
		$out = array();
		foreach ( (array) ( is_array( $all ) ? ( $all[ md5( $api_key ) ] ?? array() ) : array() ) as $number => $txn ) {
			$out[ (string) $number ] = absint( $txn );
		}
		return $out;
	}

	private function save_rentec_wo_links( $api_key, array $links ) {
		$all = get_option( 'ajcore_ra_rentec_wo_links', array() );
		$all = is_array( $all ) ? $all : array();
		$all[ md5( $api_key ) ] = array_filter( array_map( 'absint', $links ) );
		update_option( 'ajcore_ra_rentec_wo_links', $all, false );
	}

	/** Removes an expense from the no-"WO #" pool, so the cost fallback cannot also give it to another work order. */
	private function take_unlinked_wo_expense( $transaction_id ) {
		foreach ( $this->rentec_unlinked_wo_expenses as $index => $unlinked ) {
			if ( $unlinked['transaction_id'] === absint( $transaction_id ) ) {
				unset( $this->rentec_unlinked_wo_expenses[ $index ] );
			}
		}
	}

	/**
	 * The invoice named in a work order's "INVOICE POSTED" note ("Rentec transaction #<id>"), paid or unpaid, or null.
	 */
	private function wo_expense_from_notes( array $work_order, $api_key ) {
		// AJCore-RA's own copy of the notes (no Rentec call), newest first.
		foreach ( AJCore_RA_WO_Vendor::notes( $this->rentec_account_of_key( $api_key ), absint( $work_order['workorder_id'] ?? 0 ) ) as $note ) {
			if ( preg_match( '/Rentec transaction #\s*(\d+)/i', $note['note'], $m ) && isset( $this->rentec_wo_expenses_by_txn[ absint( $m[1] ) ] ) ) {
				$expense = $this->rentec_wo_expenses_by_txn[ absint( $m[1] ) ];
				$this->take_unlinked_wo_expense( $expense['transaction_id'] );
				return $expense;
			}
		}
		return null;
	}

	/**
	 * Fallback link for a work order with no "WO #" invoice: an expense (Unpaid or Paid) with no "WO #" on the same
	 * property, for the work order's cost, from the same vendor when both name one, dated on/after the work order was
	 * received. Each expense links to one work order at most (it is taken out of the pool).
	 *
	 * @return array|null The expense, as rentec_work_order_expenses gives it, or null.
	 */
	private function match_unlinked_wo_expense( array $work_order ) {
		$cost     = round( (float) ( $work_order['cost'] ?? 0 ), 2 );
		$property = absint( $work_order['property_id'] ?? 0 );
		$vendor   = absint( $work_order['vendor_id'] ?? 0 );
		$received = substr( (string) ( $work_order['date_received'] ?? '' ), 0, 10 );
		if ( $cost <= 0 || ! $property ) {
			return null;
		}
		foreach ( $this->rentec_unlinked_wo_expenses as $index => $expense ) {
			if ( $expense['property_id'] !== $property || round( $expense['amount'], 2 ) !== $cost
				|| ( $vendor && $expense['vendor_id'] && $expense['vendor_id'] !== $vendor )
				|| ( '' !== $received && strcmp( $expense['date'], $received ) < 0 ) ) {
				continue;
			}
			unset( $this->rentec_unlinked_wo_expenses[ $index ] );
			return $expense;
		}
		return null;
	}

	/**
	 * Invoices tab: every expense still on the "Unpaid Invoices" bank (linked to a work order or not), plus every expense
	 * whose Memo carries "WO #<n>" (paid ones too). Reads the same synced bank ledgers as the work-order link, so no
	 * Rentec call on load. Each row says which work order it belongs to (_wo_number/_workorder_id), or none.
	 */
	private function rentec_invoices_for_ops( $api_key ) {
		$body = $this->fetch_rentec_transactions_for_ops( new WP_REST_Request( 'GET', '/' ), $api_key );
		if ( is_wp_error( $body ) ) {
			return $body;
		}
		$work_orders = array();
		$wo_body     = $this->cached_rentec_for_ops( $this->rentec_list_url( 'work_orders' ), $api_key );
		foreach ( is_wp_error( $wo_body ) ? array() : (array) ( $wo_body['data'] ?? array() ) as $wo ) {
			if ( is_array( $wo ) && ! empty( $wo['wo_number'] ) ) {
				$work_orders[ (string) $wo['wo_number'] ] = $wo;
			}
		}
		$rows = array();
		foreach ( (array) ( $body['data'] ?? array() ) as $row ) {
			if ( ! is_array( $row ) ) {
				continue;
			}
			$wo_number = preg_match( '/\bWO\s*#\s*(\d+)/i', (string) ( $row['memo'] ?? '' ), $m ) ? $m[1] : '';
			if ( 'Unpaid' !== ( $row['_status'] ?? '' ) && '' === $wo_number ) {
				continue; // a paid expense that never came from a work order is just ledger history
			}
			$wo                    = '' !== $wo_number ? ( $work_orders[ $wo_number ] ?? array() ) : array();
			$row['_inv_status']    = 'Unpaid' === ( $row['_status'] ?? '' ) ? 'UNPD' : 'PAID';
			$row['_wo_number']     = $wo_number;
			$row['_workorder_id']  = absint( $wo['workorder_id'] ?? 0 );
			$row['_wo_issue']      = sanitize_text_field( (string) ( $wo['short_desc'] ?? '' ) );
			$row['_wo_state']      = sanitize_text_field( (string) ( $wo['status'] ?? '' ) );
			$row['_date']          = substr( (string) ( $row['transaction_time'] ?? '' ), 0, 10 );
			$rows[]                = $row;
		}
		return array( 'summary' => array( 'records' => count( $rows ) ), 'data' => $rows );
	}

	private function fetch_rentec_transactions_for_ops( WP_REST_Request $request, $api_key ) {
		$filter = array();
		foreach ( array( 'property_id', 'bank_id', 'category_id', 'renter_id' ) as $field ) {
			$id = absint( $request->get_param( $field ) );
			if ( $id ) {
				$filter[ $field ] = $id;
				break;
			}
		}
		$dates = array();
		foreach ( self::RENTEC_TX_DATE_PARAMS as $param => $field ) {
			$date = sanitize_text_field( (string) $request->get_param( $param ) );
			if ( preg_match( '/^(19|20)\d{2}-\d{2}-\d{2}$/', $date ) ) {
				$dates[ $field ] = $date;
			}
		}
		// Rentec treats an end date with no start as that single day (seen live 2026-12-10). Give it Rentec's own default
		// span instead: the 12 months up to the end date.
		if ( ! empty( $dates['end_date'] ) && empty( $dates['start_date'] ) ) {
			$dates['start_date'] = gmdate( 'Y-m-d', strtotime( $dates['end_date'] . ' -1 year +1 day' ) );
		}
		$base = 'https://secure.rentecdirect.com/api/v3/transactions';

		// Property names as the picker shows them, plus the picker rules.
		$property_body = $this->cached_rentec_for_ops( $this->rentec_list_url( 'properties' ), $api_key, 600 );
		$properties    = array();
		if ( ! is_wp_error( $property_body ) ) {
			foreach ( $this->mark_rentec_ledger_picker( $this->flatten_rentec_properties_for_ops( $property_body['data'] ?? array() ) ) as $property ) {
				if ( is_array( $property ) && ! empty( $property['property_id'] ) ) {
					$properties[ absint( $property['property_id'] ) ] = $property;
				}
			}
		}
		$name_of = static function ( $property ) {
			$name   = trim( (string) ( $property['nickname'] ?? '' ) );
			$name   = '' !== $name ? $name : trim( (string) ( $property['address'] ?? '' ) );
			$parent = trim( (string) ( $property['_parent_nickname'] ?? '' ) );
			return ( '' !== $parent && $parent !== $name ? $parent . ' › ' : '' ) . $name;
		};

		$rows    = array();
		$summary = array();
		if ( $filter ) {
			$url = add_query_arg( array_merge( $filter, $dates ), $base );
			for ( $page = 1; $page <= 3; $page++ ) { // 3 x 300 rows: under the 1000-row list response cap and the 60 requests/minute key limit
				$body = $this->cached_rentec_for_ops( add_query_arg( 'page', $page, $url ), $api_key, 120 );
				if ( is_wp_error( $body ) ) {
					if ( 1 === $page ) {
						return $body;
					}
					break;
				}
				if ( 1 === $page ) {
					$summary = (array) ( $body['summary'] ?? array() );
				}
				$rows = array_merge( $rows, (array) ( $body['data'] ?? array() ) );
				$summary['more_records'] = ! empty( $body['summary']['more_records'] );
				if ( ! $summary['more_records'] ) {
					break;
				}
			}
		} else {
			$banks = $this->cached_rentec_for_ops( $this->rentec_list_url( 'banks' ), $api_key, 600 );
			if ( is_wp_error( $banks ) ) {
				return $banks;
			}
			// status=unpaid: only the "Unpaid Invoices" holding bank(s), so the Unpaid list is complete and costs one call
			// per account instead of one per bank.
			$only_unpaid = 'unpaid' === strtolower( (string) $request->get_param( 'status' ) );
			$holding_ids = $only_unpaid ? $this->rentec_unpaid_bank_ids( $api_key ) : array();
			$more    = false;
			$partial = false;
			foreach ( (array) ( $banks['data'] ?? array() ) as $bank ) {
				if ( ! is_array( $bank ) || empty( $bank['bank_id'] ) || ! empty( $bank['archived'] ) ) {
					continue;
				}
				if ( $only_unpaid && ! isset( $holding_ids[ absint( $bank['bank_id'] ) ] ) ) {
					continue;
				}
				$body = $this->cached_rentec_for_ops( add_query_arg( array_merge( array( 'bank_id' => absint( $bank['bank_id'] ) ), $dates, array( 'page' => 1 ) ), $base ), $api_key, 120 );
				if ( is_wp_error( $body ) ) {
					$partial = true; // usually Rentec's 60 requests/minute limit; show what we have
					break;
				}
				$more = $more || ! empty( $body['summary']['more_records'] );
				foreach ( (array) ( $body['data'] ?? array() ) as $row ) {
					$pid = absint( is_array( $row ) ? ( $row['property_id'] ?? 0 ) : 0 );
					if ( ! $pid ) {
						continue; // deposits, transfers, bank fees: not tied to a property
					}
					$rows[ (string) ( $row['transaction_id'] ?? count( $rows ) ) ] = $row;
				}
			}
			$rows    = array_values( $rows );
			$summary = array( 'more_records' => $more, 'partial' => $partial );
			// Leave out properties the picker hides; units of a group stay and are labelled with the group.
			$rows = array_values( array_filter( $rows, function ( $row ) use ( $properties ) {
				$property = $properties[ absint( $row['property_id'] ) ] ?? null;
				return ! $property || empty( $property['_ledger_hidden'] ) || ! empty( $property['_ledger_group'] );
			} ) );
		}

		// Expenses only (decided 2026-12-10): the ledger's Debit side (amount < 0), whatever the category; vendor invoices
		// are often booked "Uncategorized". Left out: income, owner payouts (account class OWNERPAY) and liability moves
		// such as deposit refunds (account type L). Picking a category shows that category as-is.
		if ( empty( $filter['category_id'] ) ) {
			$accounts = $this->cached_rentec_for_ops( $this->rentec_list_url( 'accounts' ), $api_key, 600 );
			$skip     = array();
			if ( ! is_wp_error( $accounts ) ) {
				foreach ( (array) ( $accounts['data'] ?? array() ) as $account ) {
					if ( is_array( $account ) && ( 'OWNERPAY' === ( $account['class'] ?? '' ) || 'L' === ( $account['type'] ?? '' ) ) ) {
						$skip[ (string) ( $account['category_id'] ?? '' ) ] = true;
					}
				}
			}
			$rows = array_values( array_filter( $rows, static function ( $row ) use ( $skip ) {
				return is_array( $row ) && (float) ( $row['amount'] ?? 0 ) < 0 && ! isset( $skip[ (string) ( $row['category_id'] ?? '' ) ] );
			} ) );
		}

		$holding = $this->rentec_unpaid_bank_ids( $api_key );
		$vendors = array();
		$vendor_body = $this->cached_rentec_for_ops( $this->rentec_list_url( 'vendors' ), $api_key, 600 );
		if ( ! is_wp_error( $vendor_body ) ) {
			foreach ( (array) ( $vendor_body['data'] ?? array() ) as $vendor ) {
				if ( is_array( $vendor ) && ! empty( $vendor['vendor_id'] ) ) {
					$vendors[ absint( $vendor['vendor_id'] ) ] = (string) ( $vendor['name'] ?: ( $vendor['company'] ?? '' ) ?: ( $vendor['contact'] ?? '' ) );
				}
			}
		}
		$bank_names = array();
		$bank_body  = $this->cached_rentec_for_ops( $this->rentec_list_url( 'banks' ), $api_key, 600 );
		if ( ! is_wp_error( $bank_body ) ) {
			foreach ( (array) ( $bank_body['data'] ?? array() ) as $bank ) {
				if ( is_array( $bank ) && ! empty( $bank['bank_id'] ) ) {
					$bank_names[ absint( $bank['bank_id'] ) ] = (string) ( $bank['account_name'] ?? '' );
				}
			}
		}
		foreach ( $rows as &$row ) {
			if ( ! is_array( $row ) ) {
				continue;
			}
			$row['_bank']   = sanitize_text_field( $bank_names[ absint( $row['bank_id'] ?? 0 ) ] ?? '' );
			$row['_status'] = isset( $holding[ absint( $row['bank_id'] ?? 0 ) ] ) ? 'Unpaid' : 'Paid';
			// Invoices: Memo is "text · Pay: https://..." (or just a link): split it into the text and the pay link.
			$memo_raw        = trim( (string) ( $row['memo'] ?? '' ) );
			$link            = preg_match( '#https?://\S+#i', $memo_raw, $lm ) ? $lm[0] : '';
			$row['_pay_url'] = '' !== $link ? esc_url_raw( $link, array( 'http', 'https' ) ) : '';
			$row['_memo']    = sanitize_text_field( preg_replace( '/^[\s·]+|[\s·]+$/u', '', preg_replace( '#\s*·?\s*(Pay:\s*)?' . preg_quote( $link, '#' ) . '#iu', '', $memo_raw ) ) );
			if ( '' === $link ) {
				$row['_memo'] = sanitize_text_field( $memo_raw );
			}
			$row['_vendor'] = sanitize_text_field( $vendors[ absint( $row['vendor_id'] ?? 0 ) ] ?? '' );
			$row['_amount'] = abs( (float) ( $row['amount'] ?? 0 ) ); // invoices read as positive amounts
			$row['_files']  = is_array( $row['files'] ?? null ) ? count( $row['files'] ) : 0;
			$property = $properties[ absint( $row['property_id'] ?? 0 ) ] ?? array();
			$group    = ! empty( $property['_ledger_group'] ) ? ( $properties[ absint( $property['_ledger_group'] ) ] ?? array() ) : array();
			$row['_property'] = sanitize_text_field( $property ? ( $group ? $name_of( $group ) : $name_of( $property ) ) : '' );
		}
		unset( $row );
		usort( $rows, static function ( $a, $b ) {
			return strcmp( (string) ( $b['transaction_time'] ?? '' ), (string) ( $a['transaction_time'] ?? '' ) );
		} );
		$summary['records']     = count( $rows );
		$summary['unpaid_bank'] = ! empty( $holding );
		return array( 'summary' => $summary, 'data' => $rows, '_filter' => $filter ? array_merge( $filter, $dates ) : array_merge( array( 'all' => 1 ), $dates ) );
	}

	public function get_ops_rentec_tenant( WP_REST_Request $request ) {
		$selected = $this->get_rentec_account_for_ops_request( $request );
		if ( is_wp_error( $selected ) ) {
			return $selected;
		}
		$id = absint( $request->get_param( 'id' ) );
		if ( ! $id ) {
			return new WP_Error( 'ajcore_rentec_tenant_required', __( 'A valid tenant ID is required.', 'ajcore-ra' ), array( 'status' => 400 ) );
		}
		$body = $this->request_rentec_for_ops( 'https://secure.rentecdirect.com/api/v3/tenants/' . $id, $selected['account']['key'] );
		if ( is_wp_error( $body ) ) {
			return $body;
		}
		return rest_ensure_response(
			array(
				'account' => $selected['id'],
				'tenant'  => $body['data'] ?? $body,
			)
		);
	}

	/**
	 * Rentec's tenant list only exposes an aggregate `balance`, which goes negative the moment
	 * next month's rent charge posts (often a few days before it's actually due). This checks the
	 * dated per-tenant transaction ledger and only counts charges/payments dated on or before today,
	 * so a tenant billed in advance isn't reported as overdue.
	 *
	 * Rentec hard-caps the API key at 60 requests/minute (verified: it 429s past that, shared with
	 * any other concurrent Rentec traffic on the account). Rather than sleeping/retrying inside a
	 * single request — which risks tripping a reverse-proxy timeout in production — this endpoint
	 * only ever fetches one small batch per call and reports rate-limited ids back as `retryable`,
	 * leaving pacing across batches to the caller (AJOps runs the batches on a client-side timer).
	 */
	public function get_ops_rentec_tenants_overdue( WP_REST_Request $request ) {
		$selected = $this->get_rentec_account_for_ops_request( $request );
		if ( is_wp_error( $selected ) ) {
			return $selected;
		}

		$renter_ids = array_values( array_unique( array_filter( array_map( 'absint', (array) $request->get_param( 'renter_ids' ) ) ) ) );
		if ( empty( $renter_ids ) ) {
			return new WP_Error( 'ajcore_rentec_overdue_ids_required', __( 'At least one tenant ID is required.', 'ajcore-ra' ), array( 'status' => 400 ) );
		}
		// Keep a single call comfortably under the 60/min ceiling even if it lands mid-window
		// alongside other Rentec traffic from this account.
		$renter_ids = array_slice( $renter_ids, 0, 30 );

		// Court cost charges posted earlier: found by ID even when their Memo was changed in Rentec.
		$court_ids     = array_fill_keys( array_filter( array_map( 'absint', (array) $request->get_param( 'transaction_ids' ) ) ), true );
		$api_key       = $selected['account']['key'];
		$now           = time();
		$fetch_results = $this->fetch_rentec_tenant_transactions_concurrent( $renter_ids, $api_key );

		$results   = array();
		$retryable = array();
		$errors    = 0;
		foreach ( $renter_ids as $renter_id ) {
			$outcome = $fetch_results[ $renter_id ] ?? array( 'status' => 0, 'entries' => null );
			if ( 429 === $outcome['status'] ) {
				$retryable[] = $renter_id;
				continue;
			}
			if ( null === $outcome['entries'] ) {
				$errors++;
				continue;
			}
			// A full first page means more history: fetch the rest one page at a time (rare, long tenancies).
			$incomplete = false;
			for ( $page = 2, $last = $outcome['entries']; count( $last ) >= 300 && $page <= 10; $page++ ) {
				$more = $this->request_rentec_for_ops( $this->rentec_full_ledger_url( $renter_id, $page ), $api_key );
				if ( is_wp_error( $more ) || ! is_array( $more['data'] ?? null ) ) {
					$incomplete = true;
					break;
				}
				$last               = $more['data'];
				$outcome['entries'] = array_merge( $outcome['entries'], $last );
			}
			if ( $incomplete ) {
				// A partial ledger would understate the balance; check this tenant again in the next batch.
				$retryable[] = $renter_id;
				continue;
			}
			$dated = array();
			foreach ( $outcome['entries'] as $entry ) {
				$ts = isset( $entry['transaction_time'] ) ? strtotime( (string) $entry['transaction_time'] ) : false;
				if ( false === $ts || $ts > $now ) {
					continue;
				}
				$dated[] = array( 'ts' => $ts, 'amount' => (float) ( $entry['amount'] ?? 0 ), 'rent' => $this->rentec_is_rent_charge( $entry ), 'late' => $this->rentec_is_late_fee( $entry ) );
			}
			usort( $dated, static function ( $a, $b ) {
				return $a['ts'] <=> $b['ts'];
			} );
			$true_balance = array_sum( array_column( $dated, 'amount' ) );
			$results[]    = array_merge(
				array(
					'renter_id'    => $renter_id,
					'true_balance' => round( $true_balance, 2 ),
					'overdue'      => $true_balance < -0.01,
					'court'        => self::rentec_court_entries( $outcome['entries'], $court_ids ),
				),
				self::rentec_rent_part( $dated )
			);
		}

		return rest_ensure_response(
			array(
				'account'   => $selected['id'],
				'as_of'     => gmdate( 'c', $now ),
				'results'   => $results,
				'retryable' => $retryable,
				'errors'    => $errors,
			)
		);
	}

	/**
	 * Whether a ledger charge is rent. Rentec's transactions carry no account, so this goes by text: rent charges have
	 * "Rent" or nothing as their description; late fees, court costs and returned payments are labelled (seen 2026-12-15).
	 */
	private function rentec_is_rent_charge( array $entry ) {
		$text = ( $entry['description'] ?? '' ) . ' ' . ( $entry['memo'] ?? '' ) . ' ' . ( $entry['invoice_description'] ?? '' );
		return ! preg_match( '/late|fee|court|\d{2}\s?cv[a-z]?\s?\d{4}|writ|insuffic|nsf|return|deposit|damage|util|pet\b|parking|repair|clean|key|lock/i', $text );
	}

	private function rentec_is_late_fee( array $entry ) {
		return (bool) preg_match( '/\blate\b/i', ( $entry['description'] ?? '' ) . ' ' . ( $entry['memo'] ?? '' ) . ' ' . ( $entry['invoice_description'] ?? '' ) );
	}

	/**
	 * Court cost charges and their payments on one tenant's ledger: transactions with "COURT #<file number>" or just the file
	 * number in any text (Memo, Ref #…) or with one of the given IDs. `cleared` is the first day, on or after the entry, the tenant owed nothing:
	 * a payment without the number still pays the charge once the whole balance is paid.
	 *
	 * @param array $entries Ledger rows as Rentec sends them (charges negative).
	 * @param array $ids     transaction_id => true.
	 */
	private static function rentec_court_entries( array $entries, array $ids ) {
		$entries = array_values( array_filter( $entries, 'is_array' ) );
		usort( $entries, static function ( $a, $b ) {
			return strcmp( (string) ( $a['transaction_time'] ?? '' ), (string) ( $b['transaction_time'] ?? '' ) );
		} );
		$owed  = 0.0;
		$found = array();
		foreach ( $entries as $entry ) {
			$amount = (float) ( $entry['amount'] ?? 0 );
			$date   = substr( (string) ( $entry['transaction_time'] ?? '' ), 0, 10 );
			$id     = absint( $entry['transaction_id'] ?? 0 );
			$owed  -= $amount;
			$text   = implode( "\n", array_filter( $entry, 'is_string' ) );
			$ref    = '';
			// Typed by hand the number may stand alone: "Court Costs - Dismissal Filed 26CV070658-590".
			if ( preg_match( '/\bCOURT\s*#\s*([A-Z0-9][A-Z0-9-]*)/i', $text, $m ) || preg_match( '/\b(\d{2}\s?CV[A-Z]?\s?\d{4,7}(?:-\d{2,4})?)\b/i', $text, $m ) ) {
				$ref = strtoupper( rtrim( (string) preg_replace( '/\s+/', '', $m[1] ), '-' ) );
			}
			if ( '' !== $ref || isset( $ids[ $id ] ) ) {
				$found[] = array( 'id' => $id, 'ref' => $ref, 'amount' => round( $amount, 2 ), 'date' => $date, 'cleared' => '' );
			}
			if ( $owed <= 0.01 ) {
				foreach ( $found as $index => $item ) {
					$found[ $index ]['cleared'] = '' !== $item['cleared'] ? $item['cleared'] : $date;
				}
			}
		}
		return $found;
	}

	/**
	 * Rent in arrears for the judgment (AOC-CVM-401), counted back from the balance as the owner does it (2026-12-16):
	 * the balance is matched to the latest months' charges, newest first. Each month's late fee comes off if at least half
	 * of that month is still owed (always for the latest), other charges (ACH reject, court costs…) come off for every month
	 * reached, and what is left is rent. The owner's two examples:
	 * 5,569.00 at 1,550.00 is 3 months and a small part: less 3 x 77.50 = 5,336.50.
	 * 2,705.50 at 1,450.00 is 1 month and most of another: less 72.50, 68.00 and a 25.00 ACH reject fee = 2,540.00.
	 *
	 * @param array $dated Ledger up to today, oldest first: ts, amount (charges negative), rent, late.
	 */
	private static function rentec_rent_part( array $dated ) {
		$owed   = 0.0;
		$months = array(); // charges since the balance was last clear; a month starts at its rent charge
		$blank  = array( 'month' => '', 'rent' => 0.0, 'late' => 0.0, 'count' => 0, 'other' => 0.0 );
		foreach ( $dated as $entry ) {
			$owed -= $entry['amount'];
			if ( $owed <= 0.01 ) {
				$months = array();
				continue;
			}
			if ( $entry['amount'] >= 0 ) {
				continue;
			}
			$month = gmdate( 'Y-m', $entry['ts'] );
			$last  = count( $months ) - 1;
			if ( $last < 0 || ( $entry['rent'] && '' !== $months[ $last ]['month'] && $month !== $months[ $last ]['month'] ) ) {
				$months[] = $blank;
				$last++;
			}
			if ( $entry['rent'] ) {
				$months[ $last ]['month'] = $month;
				$months[ $last ]['rent'] -= $entry['amount'];
			} elseif ( $entry['late'] ) {
				$months[ $last ]['late'] -= $entry['amount'];
				$months[ $last ]['count']++;
			} else {
				$months[ $last ]['other'] -= $entry['amount'];
			}
		}
		$owed  = max( 0.0, $owed );
		$left  = $owed;
		$count = 0;
		$late  = 0.0;
		$other = 0.0;
		foreach ( array_reverse( $months ) as $index => $month ) {
			if ( $left <= 0.01 ) {
				break;
			}
			$other += min( $month['other'], $left );
			$left  -= $month['other'];
			$charge = $month['rent'] + $month['late'];
			if ( $left > 0.01 && ( 0 === $index || $left >= $charge / 2 ) ) {
				$late  += min( $month['late'], $left );
				$count += $month['count'];
			}
			$left -= $charge;
		}
		return array(
			'rent_balance'   => round( $owed - $late - $other, 2 ),
			'late_fee_count' => $count,
			'late_fee_total' => round( $late, 2 ),
			'other_charges'  => round( $other, 2 ),
		);
	}

	/**
	 * A tenant's whole ledger, one 300-row page at a time. Without dates Rentec returns only the last 12 months, which
	 * left out older unpaid charges (7212 Michaels Landing showed $2,059 owed against $5,569 in Rentec, 2026-12-14).
	 * The end date runs a year ahead so time zones never cut today; future rows are dropped by the caller.
	 */
	private function rentec_full_ledger_url( $renter_id, $page ) {
		return 'https://secure.rentecdirect.com/api/v3/transactions?' . http_build_query( array(
			'page'       => $page,
			'renter_id'  => $renter_id,
			'start_date' => '2000-01-01',
			'end_date'   => gmdate( 'Y-m-d', strtotime( '+1 year' ) ),
		) );
	}

	/**
	 * Fetches page 1 of each tenant's transaction ledger concurrently via curl_multi (a sequential
	 * loop would take ~0.5s per tenant). The caller fetches any further pages (300+ transactions)
	 * one at a time. Returns each renter_id's HTTP status
	 * alongside its entries so the caller can tell "rate limited, retry" apart from "really failed".
	 */
	private function fetch_rentec_tenant_transactions_concurrent( array $renter_ids, $api_key ) {
		$multi   = curl_multi_init();
		$handles = array();
		foreach ( $renter_ids as $renter_id ) {
			$url = $this->rentec_full_ledger_url( $renter_id, 1 );
			$ch  = curl_init( $url );
			curl_setopt_array(
				$ch,
				array(
					CURLOPT_RETURNTRANSFER => true,
					CURLOPT_HTTPHEADER     => array( 'Accept: application/json', 'X-API-Key: ' . $api_key ),
					CURLOPT_TIMEOUT        => 15,
				)
			);
			curl_multi_add_handle( $multi, $ch );
			$handles[ $renter_id ] = $ch;
		}

		$running = null;
		do {
			curl_multi_exec( $multi, $running );
			curl_multi_select( $multi );
		} while ( $running > 0 );

		$results = array();
		foreach ( $handles as $renter_id => $ch ) {
			$body    = curl_multi_getcontent( $ch );
			$code    = (int) curl_getinfo( $ch, CURLINFO_HTTP_CODE );
			$decoded = json_decode( $body, true );
			$results[ $renter_id ] = array(
				'status'  => $code,
				'entries' => ( 200 === $code && isset( $decoded['data'] ) && is_array( $decoded['data'] ) ) ? $decoded['data'] : null,
			);
			curl_multi_remove_handle( $multi, $ch );
			curl_close( $ch );
		}
		curl_multi_close( $multi );
		return $results;
	}

	/** One property, tenant or vendor: from the synced list when it is there, else asked from Rentec. Empty array when not found. */
	private function rentec_record_for_ops( $resource, $id, $api_key ) {
		$id_field = array( 'properties' => 'property_id', 'tenants' => 'renter_id', 'vendors' => 'vendor_id' )[ $resource ];
		$url      = 'https://secure.rentecdirect.com/api/v3/' . $resource;
		$list     = $this->cached_rentec_for_ops( 'properties' === $resource ? add_query_arg( 'include_subunits', 'true', $url ) : $url, $api_key );
		$rows     = is_wp_error( $list ) ? array() : (array) ( $list['data'] ?? array() );
		foreach ( 'properties' === $resource ? $this->flatten_rentec_properties_for_ops( $rows ) : $rows as $row ) {
			if ( is_array( $row ) && absint( $row[ $id_field ] ?? 0 ) === absint( $id ) ) {
				return $row;
			}
		}
		$body = $this->request_rentec_for_ops( $url . '/' . absint( $id ), $api_key );
		if ( is_wp_error( $body ) ) {
			return array();
		}
		return isset( $body['data'] ) && is_array( $body['data'] ) ? $body['data'] : $body;
	}

	/**
	 * A work order's own stored copy with the Work Orders list's values on top when the list was synced later, so its
	 * page never shows an older status, cost or vendor than the list. No Rentec call.
	 */
	private function work_order_with_list_values( array $work_order, $id, $api_key ) {
		$list_url = $this->rentec_list_url( 'work_orders' );
		$list     = $this->read_rentec_cache( $list_url, $api_key );
		$own      = $this->read_rentec_cache( 'https://secure.rentecdirect.com/api/v3/work_orders/' . absint( $id ), $api_key );
		if ( ! $list || ( $own && $list->synced_at < $own->synced_at ) ) {
			return $work_order;
		}
		$body = json_decode( $list->body, true );
		foreach ( is_array( $body ) ? (array) ( $body['data'] ?? array() ) : array() as $row ) {
			if ( is_array( $row ) && absint( $row['workorder_id'] ?? 0 ) === absint( $id ) ) {
				return array_merge( $work_order, array_filter( $row, static function ( $value ) {
					return null !== $value;
				} ) );
			}
		}
		return $work_order;
	}

	public function get_ops_rentec_work_order( WP_REST_Request $request ) {
		$selected = $this->get_rentec_account_for_ops_request( $request );
		if ( is_wp_error( $selected ) ) {
			return $selected;
		}
		$id   = absint( $request->get_param( 'id' ) );
		$body = $this->cached_rentec_for_ops( 'https://secure.rentecdirect.com/api/v3/work_orders/' . $id, $selected['account']['key'] );
		if ( is_wp_error( $body ) ) {
			return $body;
		}

		$work_order = $this->work_order_with_list_values( (array) ( $body['data'] ?? $body ), $id, $selected['account']['key'] );
		$work_order['notes'] = AJCore_RA_WO_Vendor::notes( $selected['id'], $id ); // Rentec does not return them
		$property   = array();
		$renter     = array();
		$contact    = array();
		$vendor     = array();
		$lookups    = array(
			'property'       => array( 'resource' => 'properties', 'id' => absint( $work_order['property_id'] ?? 0 ) ),
			'renter'         => array( 'resource' => 'tenants', 'id' => absint( $work_order['renter_id'] ?? 0 ) ),
			'contact_renter' => array( 'resource' => 'tenants', 'id' => absint( $work_order['contact_renter_id'] ?? 0 ) ),
			'vendor'         => array( 'resource' => 'vendors', 'id' => absint( $work_order['vendor_id'] ?? 0 ) ),
		);
		foreach ( $lookups as $lookup_name => $lookup ) {
			if ( ! $lookup['id'] ) {
				continue;
			}
			$lookup_value = $this->rentec_record_for_ops( $lookup['resource'], $lookup['id'], $selected['account']['key'] );
			if ( ! $lookup_value ) {
				continue;
			}
			if ( 'property' === $lookup_name ) {
				$property = $lookup_value;
			} elseif ( 'renter' === $lookup_name ) {
				$renter = $lookup_value;
			} elseif ( 'contact_renter' === $lookup_name ) {
				$contact = $lookup_value;
			} else {
				$vendor = $lookup_value;
			}
		}
		if ( $property && empty( $property['address'] ) && ! empty( $property['sub_of'] ) ) {
			$parent = $this->rentec_record_for_ops( 'properties', absint( $property['sub_of'] ), $selected['account']['key'] );
			if ( $parent ) {
				foreach ( array( 'address', 'city', 'state', 'zip' ) as $address_field ) {
					if ( empty( $property[ $address_field ] ) && ! empty( $parent[ $address_field ] ) ) $property[ $address_field ] = $parent[ $address_field ];
				}
				$property['_parent_property_id'] = absint( $property['sub_of'] );
				$property['_parent_nickname'] = sanitize_text_field( (string) ( $parent['nickname'] ?? '' ) );
			}
		}

		if ( $vendor ) {
			// Same name AJOps sends as vendor_name (workOrderVendorName).
			$vendor_name        = ( $work_order['assigned'] ?? '' ) ?: ( ( $vendor['name'] ?? '' ) ?: ( ( $vendor['company'] ?? '' ) ?: ( $vendor['contact'] ?? '' ) ) );
			$vendor['email_to'] = AJCore_RA_WO_Vendor::last_emails( $vendor_name, $vendor['email'] ?? '' );
		}

		$files       = array();
		$files_error = '';
		// Asked for by work order: Rentec's plain files list holds only the newest 100 files of the account.
		$files_body  = $this->cached_rentec_for_ops( add_query_arg( 'workorder_id', $id, $this->rentec_list_url( 'files' ) ), $selected['account']['key'], 120 );
		if ( is_wp_error( $files_body ) ) {
			$files_error = $files_body->get_error_message();
		} else {
			$files = array_values( array_filter( (array) ( $files_body['data'] ?? $files_body['files'] ?? array() ), static function ( $file ) use ( $id ) {
				return is_array( $file ) && $id === absint( $file['workorder_id'] ?? 0 );
			} ) );
		}

		return rest_ensure_response(
			array(
				'account'        => $selected['id'],
				'work_order'     => $work_order,
				'property'       => $property,
				'renter'         => $renter,
				'contact_renter' => $contact,
				'vendor'         => $vendor,
				'files'          => $files,
				'files_error'    => $files_error,
				'vendor_thread'  => AJCore_RA_WO_Vendor::thread( $selected['id'], $id ),
			)
		);
	}

	public function get_ops_rentec_work_order_options( WP_REST_Request $request ) {
		$selected = $this->get_rentec_account_for_ops_request( $request );
		if ( is_wp_error( $selected ) ) {
			return $selected;
		}
		$result = array(
			'account'    => $selected['id'],
			'properties' => array(),
			'tenants'    => array(),
			'vendors'    => array(),
		);
		foreach ( array( 'properties', 'tenants', 'vendors' ) as $resource ) {
			$url = 'https://secure.rentecdirect.com/api/v3/' . $resource;
			if ( 'properties' === $resource ) $url = add_query_arg( 'include_subunits', 'true', $url );
			// The synced copy, like every other screen: opening the form must not use up Rentec's rate limit.
			$body = $this->cached_rentec_for_ops( $url, $selected['account']['key'] );
			if ( is_wp_error( $body ) ) {
				return $body;
			}
			$resource_rows = isset( $body['data'] ) && is_array( $body['data'] ) ? $body['data'] : array();
			$result[ $resource ] = 'properties' === $resource ? $this->flatten_rentec_properties_for_ops( $resource_rows ) : $resource_rows;
		}
		return rest_ensure_response( $result );
	}

	public function create_ops_rentec_work_order( WP_REST_Request $request ) {
		$selected = $this->get_rentec_account_for_ops_request( $request );
		if ( is_wp_error( $selected ) ) {
			return $selected;
		}
		$property_id = absint( $request->get_param( 'property_id' ) );
		$short_desc  = sanitize_text_field( (string) $request->get_param( 'short_desc' ) );
		if ( ! $property_id || '' === $short_desc ) {
			return new WP_Error( 'ajcore_rentec_work_order_required', __( 'Property and short description are required.', 'ajcore-ra' ), array( 'status' => 400 ) );
		}
		$payload = array(
			'property_id' => $property_id,
			'short_desc'  => function_exists( 'mb_substr' ) ? mb_substr( $short_desc, 0, 100 ) : substr( $short_desc, 0, 100 ),
			'description' => sanitize_textarea_field( (string) $request->get_param( 'description' ) ),
			'priority'    => min( 5, max( 1, absint( $request->get_param( 'priority' ) ) ?: 1 ) ),
		);
		foreach ( array( 'renter_id', 'contact_renter_id', 'vendor_id' ) as $optional_id ) {
			$value = absint( $request->get_param( $optional_id ) );
			if ( $value ) {
				$payload[ $optional_id ] = $value;
			}
		}
		// Rentec can't update a work order (PATCH/PUT/POST on /work_orders/{id} all 405), so status and cost are set
		// here or in Rentec's UI. Status codes per Rentec's enum; reads may return the aliases Unassigned/Assigned.
		$status = sanitize_text_field( (string) $request->get_param( 'status' ) );
		if ( in_array( $status, array( 'OpenU', 'OpenA', 'Parts', 'Work', 'Finalized', 'Closed' ), true ) ) {
			$payload['status'] = $status;
		}
		$cost = $request->get_param( 'cost' );
		if ( null !== $cost && '' !== $cost && is_numeric( $cost ) && (float) $cost >= 0 ) {
			$payload['cost'] = round( (float) $cost, 2 );
		}
		// Whether the tenant sees the work order in Rentec's tenant portal; also only settable here or in Rentec's UI.
		$tenant_view = $request->get_param( 'tenant_view' );
		if ( null !== $tenant_view ) {
			$payload['tenant_view'] = rest_sanitize_boolean( $tenant_view );
		}
		$create = 'https://secure.rentecdirect.com/api/v3/work_orders';
		$body   = $this->request_rentec_for_ops( $create, $selected['account']['key'], 'POST', $payload );
		if ( is_wp_error( $body ) && isset( $payload['tenant_view'] ) && false !== stripos( $body->get_error_message(), 'tenant_view' ) ) {
			// Rentec refused that field by name, so nothing was created: create without it and report it below.
			$body = $this->request_rentec_for_ops( $create, $selected['account']['key'], 'POST', array_diff_key( $payload, array( 'tenant_view' => 1 ) ) );
		}
		if ( is_wp_error( $body ) ) {
			return $body;
		}
		$work_order = is_array( $body['data'] ?? null ) ? $body['data'] : ( is_array( $body ) ? $body : array() );
		// Report fields Rentec accepted the call with but didn't keep, so AJOps can say so instead of failing silently.
		$ignored = array();
		$aliases = array( 'Unassigned' => 'OpenU', 'Assigned' => 'OpenA' );
		$saved   = (string) ( $work_order['status'] ?? '' );
		if ( isset( $payload['status'], $work_order['status'] ) && ( $aliases[ $saved ] ?? $saved ) !== $payload['status'] ) {
			$ignored[] = 'status';
		}
		if ( isset( $payload['cost'], $work_order['cost'] ) && abs( (float) $work_order['cost'] - $payload['cost'] ) > 0.001 ) {
			$ignored[] = 'cost';
		}
		if ( isset( $payload['tenant_view'] ) ) {
			$saved_view = $work_order['tenant_view'] ?? null;
			if ( null === $saved_view && ! empty( $work_order['workorder_id'] ) ) { // not in the create answer: read it back
				$detail     = $this->request_rentec_for_ops( $create . '/' . absint( $work_order['workorder_id'] ), $selected['account']['key'] );
				$saved_view = is_wp_error( $detail ) ? null : ( $detail['data']['tenant_view'] ?? null );
			}
			if ( null === $saved_view || rest_sanitize_boolean( $saved_view ) !== $payload['tenant_view'] ) {
				$ignored[] = 'Tenant View setting (' . ( $payload['tenant_view'] ? 'on' : 'off' ) . ')';
			}
		}
		return rest_ensure_response(
			array(
				'success'    => true,
				'account'    => $selected['id'],
				'work_order' => $work_order,
				'ignored'    => $ignored,
			)
		);
	}

	public function create_ops_rentec_lead( WP_REST_Request $request ) {
		$selected = $this->get_rentec_account_for_ops_request( $request );
		if ( is_wp_error( $selected ) ) {
			return $selected;
		}

		$payload = array(
			'f_name'           => sanitize_text_field( (string) $request->get_param( 'f_name' ) ),
			'l_name'           => sanitize_text_field( (string) $request->get_param( 'l_name' ) ),
			'email'            => sanitize_email( (string) $request->get_param( 'email' ) ),
			'phone'            => sanitize_text_field( (string) $request->get_param( 'phone' ) ),
			'mphone'           => sanitize_text_field( (string) $request->get_param( 'mphone' ) ),
			'monthly_rent_max' => (float) $request->get_param( 'monthly_rent_max' ),
			'search_city'      => sanitize_text_field( (string) $request->get_param( 'search_city' ) ),
			'search_state'     => strtoupper( sanitize_text_field( (string) $request->get_param( 'search_state' ) ) ),
		);
		if ( '' === $payload['f_name'] || '' === $payload['l_name'] || $payload['monthly_rent_max'] <= 0 || '' === $payload['search_city'] || '' === $payload['search_state'] || ( '' === $payload['phone'] && '' === $payload['mphone'] ) ) {
			return new WP_Error( 'ajcore_rentec_lead_required', __( 'First name, last name, phone or mobile, maximum rent, city, and state are required.', 'ajcore-ra' ), array( 'status' => 400 ) );
		}
		foreach ( array( 'monthly_income', 'monthly_rent_min' ) as $money_field ) {
			$value = (float) $request->get_param( $money_field );
			if ( $value > 0 ) {
				$payload[ $money_field ] = $value;
			}
		}
		foreach ( array( 'occupants', 'bedrooms_min', 'bathrooms_min' ) as $number_field ) {
			$value = absint( $request->get_param( $number_field ) );
			if ( $value ) {
				$payload[ $number_field ] = $value;
			}
		}
		$move_in = sanitize_text_field( (string) $request->get_param( 'move_in' ) );
		if ( '' !== $move_in ) {
			$payload['move_in'] = $move_in;
		}
		$notes = sanitize_textarea_field( (string) $request->get_param( 'notes' ) );
		if ( '' !== $notes ) {
			$payload['notes'] = $notes;
		}

		$body = $this->request_rentec_for_ops( 'https://secure.rentecdirect.com/api/v3/leads', $selected['account']['key'], 'POST', $payload );
		if ( is_wp_error( $body ) ) {
			return $body;
		}
		return rest_ensure_response( array( 'success' => true, 'account' => $selected['id'], 'lead' => $body['data'] ?? $body ) );
	}

	public function create_ops_rentec_vendor( WP_REST_Request $request ) {
		$selected = $this->get_rentec_account_for_ops_request( $request );
		if ( is_wp_error( $selected ) ) {
			return $selected;
		}

		$payload = array();
		foreach ( array( 'name', 'industry', 'contact', 'address', 'address2', 'city', 'state', 'zip', 'phone', 'mphone', 'rate' ) as $field ) {
			$value = sanitize_text_field( (string) $request->get_param( $field ) );
			if ( '' !== $value ) {
				$payload[ $field ] = $value;
			}
		}
		$email = sanitize_email( (string) $request->get_param( 'email' ) );
		if ( '' !== $email ) {
			$payload['email'] = $email;
		}
		$notes = sanitize_textarea_field( (string) $request->get_param( 'notes' ) );
		if ( '' !== $notes ) {
			$payload['notes'] = $notes;
		}
		if ( empty( $payload['name'] ) ) {
			return new WP_Error( 'ajcore_rentec_vendor_required', __( 'Vendor name is required.', 'ajcore-ra' ), array( 'status' => 400 ) );
		}

		$body = $this->request_rentec_for_ops( 'https://secure.rentecdirect.com/api/v3/vendors', $selected['account']['key'], 'POST', $payload );
		if ( is_wp_error( $body ) ) {
			return $body;
		}
		return rest_ensure_response( array( 'success' => true, 'account' => $selected['id'], 'vendor' => $body['data'] ?? $body ) );
	}

	public function upload_ops_rentec_work_order_attachment( WP_REST_Request $request ) {
		$selected = $this->get_rentec_account_for_ops_request( $request );
		if ( is_wp_error( $selected ) ) {
			return $selected;
		}
		$files = $request->get_file_params();
		$file  = isset( $files['file'] ) && is_array( $files['file'] ) ? $files['file'] : null;
		if ( ! $file || empty( $file['tmp_name'] ) || ! is_uploaded_file( $file['tmp_name'] ) ) {
			return new WP_Error( 'ajcore_rentec_file_required', __( 'Choose an image to upload.', 'ajcore-ra' ), array( 'status' => 400 ) );
		}
		if ( ! empty( $file['error'] ) ) {
			return new WP_Error( 'ajcore_rentec_file_upload_failed', __( 'The image upload did not complete.', 'ajcore-ra' ), array( 'status' => 400 ) );
		}
		if ( (int) $file['size'] > 10 * MB_IN_BYTES ) {
			return new WP_Error( 'ajcore_rentec_file_too_large', __( 'Images must be 10 MB or smaller.', 'ajcore-ra' ), array( 'status' => 413 ) );
		}
		$allowed_types = array( 'image/jpeg', 'image/png', 'image/gif', 'image/webp' );
		$file_type     = wp_check_filetype_and_ext( $file['tmp_name'], $file['name'] );
		$mime_type     = (string) ( $file_type['type'] ?? $file['type'] ?? '' );
		if ( ! in_array( $mime_type, $allowed_types, true ) ) {
			return new WP_Error( 'ajcore_rentec_file_type', __( 'Upload a JPG, PNG, GIF, or WebP image.', 'ajcore-ra' ), array( 'status' => 415 ) );
		}
		$file_contents = file_get_contents( $file['tmp_name'] );
		if ( false === $file_contents ) {
			return new WP_Error( 'ajcore_rentec_file_read_failed', __( 'The uploaded image could not be read.', 'ajcore-ra' ), array( 'status' => 400 ) );
		}

		$boundary = 'ajcore-' . wp_generate_password( 24, false, false );
		$eol      = "\r\n";
		$body     = '--' . $boundary . $eol;
		$body    .= 'Content-Disposition: form-data; name="workorder_id"' . $eol . $eol;
		$body    .= absint( $request->get_param( 'id' ) ) . $eol;
		$body    .= '--' . $boundary . $eol;
		$body    .= 'Content-Disposition: form-data; name="file"; filename="' . sanitize_file_name( $file['name'] ) . '"' . $eol;
		$body    .= 'Content-Type: ' . $mime_type . $eol . $eol;
		$body    .= $file_contents . $eol;
		$body    .= '--' . $boundary . '--' . $eol;

		$response = wp_remote_post(
			'https://secure.rentecdirect.com/api/v3/files',
			array(
				'headers' => array(
					'Accept'       => 'application/json',
					'Content-Type' => 'multipart/form-data; boundary=' . $boundary,
					'X-API-Key'    => $selected['account']['key'],
				),
				'body'    => $body,
				'timeout' => 30,
			)
		);
		if ( is_wp_error( $response ) ) {
			return new WP_Error( 'ajcore_rentec_upload_failed', 'Rentec: ' . $response->get_error_message(), array( 'status' => 424 ) );
		}
		$status   = (int) wp_remote_retrieve_response_code( $response );
		$response_body = json_decode( wp_remote_retrieve_body( $response ), true );
		if ( $status < 200 || $status >= 300 ) {
			$reason  = is_array( $response_body ) ? (string) ( $response_body['error'] ?? $response_body['message'] ?? '' ) : '';
			$message = '' !== $reason ? sprintf( __( 'Rentec (HTTP %1$d): %2$s', 'ajcore-ra' ), $status, sanitize_text_field( $reason ) ) : sprintf( __( 'Rentec returned HTTP status %d.', 'ajcore-ra' ), $status );
			return new WP_Error( 'ajcore_rentec_upload_failed', $message, array( 'status' => 424 ) ); // not 502: see request_rentec_for_ops()
		}
		$this->expire_rentec_file_lists( array( 'workorder_id' => $request->get_param( 'id' ) ), $selected['account']['key'] );
		$this->refresh_rentec_cache_resources( array( 'files', 'work_orders' ), $selected['account']['key'] );
		return rest_ensure_response( is_array( $response_body ) ? $response_body : array( 'success' => true ) );
	}

	public function add_ops_rentec_work_order_note( WP_REST_Request $request ) {
		$selected = $this->get_rentec_account_for_ops_request( $request );
		if ( is_wp_error( $selected ) ) {
			return $selected;
		}
		$note = sanitize_textarea_field( (string) $request->get_param( 'note' ) );
		if ( '' === $note ) {
			return new WP_Error( 'ajcore_rentec_note_required', __( 'Enter a note.', 'ajcore-ra' ), array( 'status' => 400 ) );
		}
		$id   = absint( $request->get_param( 'id' ) );
		$body = $this->request_rentec_for_ops(
			'https://secure.rentecdirect.com/api/v3/work_orders/' . $id . '/notes',
			$selected['account']['key'],
			'POST',
			array( 'note' => $note, 'private' => rest_sanitize_boolean( $request->get_param( 'private' ) ) )
		);
		if ( is_wp_error( $body ) ) {
			return $body;
		}
		return rest_ensure_response( array( 'success' => true, 'data' => $body['data'] ?? $body ) );
	}

	/**
	 * Emails a vendor about a work order. AJOps composes the text (job, tenant contact, Bill To); {link} in it becomes the
	 * vendor's private page (AJCore_RA_WO_Vendor: accept / reject, comments, fixed, invoice). Sent as simple HTML, From/Reply-To
	 * the invoice mailbox; the full message is kept on the timeline, as a private Rentec note and in AJCore's Email Log.
	 */
	public function email_ops_rentec_work_order_vendor( WP_REST_Request $request ) {
		$selected = $this->get_rentec_account_for_ops_request( $request );
		if ( is_wp_error( $selected ) ) {
			return $selected;
		}
		$id      = absint( $request->get_param( 'id' ) );
		$to      = array_values( array_unique( array_filter( array_map( 'sanitize_email', preg_split( '/[,;\s]+/', (string) $request->get_param( 'to' ) ) ), 'is_email' ) ) );
		$subject = trim( sanitize_text_field( (string) $request->get_param( 'subject' ) ) );
		$body    = trim( sanitize_textarea_field( (string) $request->get_param( 'body' ) ) );
		if ( ! $to ) {
			return new WP_Error( 'ajcore_rentec_email_to', __( 'Enter the vendor email address.', 'ajcore-ra' ), array( 'status' => 400 ) );
		}
		if ( '' === $subject || '' === $body ) {
			return new WP_Error( 'ajcore_rentec_email_empty', __( 'Subject and message are required.', 'ajcore-ra' ), array( 'status' => 400 ) );
		}
		$link = AJCore_RA_WO_Vendor::prepare_link( $selected['id'], $id, sanitize_text_field( (string) $request->get_param( 'wo_number' ) ), sanitize_text_field( (string) $request->get_param( 'vendor_name' ) ), $to );
		if ( is_wp_error( $link ) ) {
			return $link;
		}
		$body = AJCore_RA_WO_Vendor::insert_link( $body, $link );
		$sent = AJCore_RA_WO_Vendor::send_mail( $to, $subject, $body, $link );
		if ( is_wp_error( $sent ) ) {
			return $sent;
		}
		AJCore_RA_WO_Vendor::mark_sent( $link, $subject, $body );

		$user  = wp_get_current_user();
		$note  = sprintf(
			"EMAILED VENDOR — %s\nSubject: %s\nFrom/Reply-To: %s\nSent from AJOps%s on %s.\n\n%s",
			implode( ', ', $to ),
			$subject,
			AJCore_RA_WO_Vendor::mailbox(),
			$user && $user->exists() ? ' by ' . $user->display_name : '',
			current_time( 'Y-m-d g:i a' ),
			$body
		);
		$noted = self::add_private_work_order_note( $selected['id'], $id, $note );
		return rest_ensure_response( array(
			'success'       => true,
			'sent'          => $to,
			'from'          => AJCore_RA_WO_Vendor::mailbox(),
			'note'          => is_wp_error( $noted ) ? $noted->get_error_message() : 'added',
			'vendor_thread' => AJCore_RA_WO_Vendor::thread( $selected['id'], $id ),
		) );
	}

	/** Staff-only note on a Rentec work order. */
	public static function add_private_work_order_note( $account, $workorder_id, $note ) {
		$self = self::instance();
		$key  = (string) ( $self->get_rentec_accounts_for_ops()[ (string) $account ]['key'] ?? '' );
		if ( '' === $key ) {
			return new WP_Error( 'ajcore_rentec_not_configured', __( 'The selected Rentec account does not have an API key.', 'ajcore-ra' ), array( 'status' => 409 ) );
		}
		return $self->request_rentec_for_ops( 'https://secure.rentecdirect.com/api/v3/work_orders/' . absint( $workorder_id ) . '/notes', $key, 'POST', array( 'note' => $note, 'private' => true ) );
	}

	/** The Rentec account id a request resolves to ('1' / '2'), or a WP_Error. */
	public static function account_id_for( WP_REST_Request $request ) {
		$selected = self::instance()->get_rentec_account_for_ops_request( $request );
		return is_wp_error( $selected ) ? $selected : (string) $selected['id'];
	}

	// ── Connection test (AJAX) ─────────────────────────────────────────────────

	/**
	 * Test Rentec Direct API v3 access and return aggregate availability only.
	 *
	 * Response bodies are never returned to the browser or persisted. Each resource
	 * response is reduced to the count supplied by Rentec's summary envelope.
	 */
	public function ajax_test_rentec_connection() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( __( 'Insufficient permissions.', 'ajcore-ra' ), 403 );
		}

		check_ajax_referer( 'ajcore_test_rentec_connection', 'nonce' );

		$settings      = $this->get_settings();
		$account_index = isset( $_POST['account'] ) && '2' === sanitize_text_field( wp_unslash( $_POST['account'] ) ) ? '2' : '1';
		$setting_key   = '2' === $account_index ? 'rentec_api_key_2' : 'rentec_api_key';
		$api_key       = isset( $_POST['api_key'] ) ? trim( sanitize_text_field( wp_unslash( $_POST['api_key'] ) ) ) : '';
		if ( '' === $api_key ) {
			$api_key = isset( $settings[ $setting_key ] ) ? trim( (string) $settings[ $setting_key ] ) : '';
		}

		if ( '' === $api_key ) {
			wp_send_json_error( __( 'Enter a Rentec Direct API key or save one first.', 'ajcore-ra' ), 400 );
		}

		$base_url = 'https://secure.rentecdirect.com/api/v3/';
		$headers  = array(
			'Accept'    => 'application/json',
			'X-API-Key' => $api_key,
		);
		$ping     = wp_remote_get(
			$base_url . 'ping',
			array(
				'headers'     => $headers,
				'timeout'     => 12,
				'redirection' => 0,
			)
		);

		if ( is_wp_error( $ping ) ) {
			wp_send_json_error( $ping->get_error_message(), 502 );
		}

		$ping_status = (int) wp_remote_retrieve_response_code( $ping );
		if ( 200 !== $ping_status ) {
			$message = 401 === $ping_status
				? __( 'Rentec rejected the API key.', 'ajcore-ra' )
				: sprintf( __( 'Rentec connection failed with HTTP status %d.', 'ajcore-ra' ), $ping_status );
			wp_send_json_error( $message, $ping_status >= 400 && $ping_status < 600 ? $ping_status : 502 );
		}

		$resources = array(
			'properties'   => __( 'Properties', 'ajcore-ra' ),
			'tenants'      => __( 'Tenants', 'ajcore-ra' ),
			'leases'       => __( 'Leases', 'ajcore-ra' ),
			'owners'       => __( 'Owners', 'ajcore-ra' ),
			'vendors'      => __( 'Vendors', 'ajcore-ra' ),
			'work_orders'  => __( 'Work Orders', 'ajcore-ra' ),
			'leads'        => __( 'Leads', 'ajcore-ra' ),
			'messages'     => __( 'Messages', 'ajcore-ra' ),
			'files'        => __( 'Files', 'ajcore-ra' ),
		);
		$metrics   = array();

		foreach ( $resources as $endpoint => $label ) {
			$url = $base_url . $endpoint;
			if ( 'work_orders' === $endpoint ) {
				$url = add_query_arg( 'age', '3650d', $url );
			}

			$response = wp_remote_get(
				$url,
				array(
					'headers'     => $headers,
					'timeout'     => 12,
					'redirection' => 0,
				)
			);

			if ( is_wp_error( $response ) ) {
				$metrics[] = array( 'label' => $label, 'available' => false, 'count' => null );
				continue;
			}

			$status = (int) wp_remote_retrieve_response_code( $response );
			$body   = json_decode( wp_remote_retrieve_body( $response ), true );
			$count  = is_array( $body ) && isset( $body['summary']['records'] )
				? absint( $body['summary']['records'] )
				: null;

			$metrics[] = array(
				'label'     => $label,
				'available' => 200 === $status,
				'count'     => 200 === $status ? $count : null,
			);
		}

		wp_send_json_success(
			array(
				'connected' => true,
				'metrics'   => $metrics,
				'note'      => __( 'Counts reflect records returned by each Rentec endpoint and may be limited by that endpoint. No record details were stored or displayed.', 'ajcore-ra' ),
			)
		);
	}

	// ── Connection settings UI ─────────────────────────────────────────────────

	/**
	 * Rentec Direct configuration for the Client Portal/AJOps integration.
	 */
	public function render_settings() {
		$settings           = $this->get_settings();
		$rentec_key_1_saved = ! empty( $settings['rentec_api_key'] );
		$rentec_key_2_saved = ! empty( $settings['rentec_api_key_2'] );
		$is_shared_db       = function_exists( 'ajcore_is_shared_db_enabled' ) && ajcore_is_shared_db_enabled();
		$is_master          = ! function_exists( 'ajcore_is_stripe_sync_owner' ) || ajcore_is_stripe_sync_owner();
		$read_only          = $is_shared_db && ! $is_master;
		$form_url            = admin_url( 'admin-post.php' );
		?>
		<?php if ( isset( $_GET['saved'] ) ) : ?>
			<div class="notice notice-success is-dismissible"><p><?php esc_html_e( 'Rentec Direct settings saved.', 'ajcore-ra' ); ?></p></div>
		<?php endif; ?>
		<div class="ajforms-settings-card" id="ajcore-rentec-settings">
			<div class="ajcore-section-head">
				<div>
					<h2><?php esc_html_e( 'Rentec Direct API v3', 'ajcore-ra' ); ?> <button type="button" id="ajcore-rentec-help-btn" title="<?php echo esc_attr__( 'Setup help: opens Rentec Direct and shows the name and permissions to use', 'ajcore-ra' ); ?>" style="display:inline-grid;place-items:center;width:22px;height:22px;margin-left:6px;border-radius:50%;border:1px solid #6366f1;background:#eef2ff;color:#4338ca;font-weight:800;font-size:13px;cursor:pointer;vertical-align:middle;">?</button></h2>
					<p><?php esc_html_e( 'Connect the Client Portal and AJOps to Rentec Direct. This first phase only checks which operational resources are readable and shows aggregate metrics.', 'ajcore-ra' ); ?></p>
				</div>
			</div>
			<?php
			$key_name = class_exists( 'AJCore_Extensions' ) && method_exists( 'AJCore_Extensions', 'site_client_name' ) ? AJCore_Extensions::site_client_name() : 'AJCore';
			$reads    = array( 'Properties', 'Tenants', 'Leases', 'Leads', 'Applications', 'Vendors', 'Owners', 'Work Orders', 'Transactions', 'Files', 'Messages', 'Accounts', 'Products', 'Banks' );
			$writes   = array(
				'Expenses'                       => __( 'posting purchases (Purchases → Rentec, later)', 'ajcore-ra' ),
				'Work Orders (+ notes, attachments)' => __( 'creating work orders and adding notes/photos', 'ajcore-ra' ),
				'Vendors'                        => __( 'adding vendors', 'ajcore-ra' ),
				'Files'                          => __( 'uploading files to a record', 'ajcore-ra' ),
				'Leads'                          => __( 'adding leads', 'ajcore-ra' ),
				'Properties / Tenants / Leases'  => __( 'creating those records from AJOps', 'ajcore-ra' ),
				'Messages'                       => __( 'sending messages', 'ajcore-ra' ),
				'Sticky notes (properties, tenants)' => __( 'adding notes', 'ajcore-ra' ),
			);
			?>
			<div id="ajcore-rentec-help" hidden style="background:#f8fafc;border:1px solid #e2e8f0;border-radius:10px;padding:12px 18px;margin:10px 0 14px;max-width:900px;">
				<ol style="margin:0;padding-left:20px;line-height:1.9;">
					<li><?php esc_html_e( 'Sign in to Rentec Direct (the button opened it), then go to Settings → Utilities → API Keys and click Add API Key. Do this in each Rentec account.', 'ajcore-ra' ); ?></li>
					<li><?php esc_html_e( 'Fill in the form with these values (use the copy buttons):', 'ajcore-ra' ); ?>
						<table style="border-collapse:collapse;margin:6px 0;">
							<tr><th style="text-align:left;padding:4px 14px 4px 0;"><?php esc_html_e( 'Application', 'ajcore-ra' ); ?></th><td style="padding:4px 10px 4px 0;"><code>Rentec API V3</code></td><td><button type="button" class="button button-small ajcore-rentec-copy" data-copy="Rentec API V3"><?php esc_html_e( 'Copy', 'ajcore-ra' ); ?></button></td></tr>
							<tr><th style="text-align:left;padding:4px 14px 4px 0;"><?php esc_html_e( 'Name', 'ajcore-ra' ); ?></th><td style="padding:4px 10px 4px 0;"><code><?php echo esc_html( $key_name ); ?></code></td><td><button type="button" class="button button-small ajcore-rentec-copy" data-copy="<?php echo esc_attr( $key_name ); ?>"><?php esc_html_e( 'Copy', 'ajcore-ra' ); ?></button></td></tr>
						</table>
						<span class="description"><?php esc_html_e( 'The same naming rule is used for the Zoho client, so every integration for this site is named alike (AJCore + site + environment).', 'ajcore-ra' ); ?></span>
					</li>
					<li><?php esc_html_e( 'Click Generate. New keys are read-only; after generating, open the key (pencil icon) and adjust its permissions:', 'ajcore-ra' ); ?>
						<div style="margin:4px 0 4px 0;"><strong><?php esc_html_e( 'Read:', 'ajcore-ra' ); ?></strong> <?php echo esc_html( implode( ', ', $reads ) ); ?>.</div>
						<div><strong><?php esc_html_e( 'Write (turn on only what you use):', 'ajcore-ra' ); ?></strong>
							<ul style="margin:2px 0 0 18px;list-style:disc;line-height:1.6;">
								<?php foreach ( $writes as $label => $why ) : ?>
									<li><?php echo esc_html( $label ); ?> <span class="description">— <?php echo esc_html( $why ); ?></span></li>
								<?php endforeach; ?>
							</ul>
						</div>
					</li>
					<li><?php esc_html_e( 'Copy the key, paste it below as the API v3 Key, give the account a clear Account Name, tick Enable, Save, then Test This Account.', 'ajcore-ra' ); ?></li>
					<li><?php esc_html_e( 'For Purchases only reading Properties is needed (it matches delivery addresses to your properties); the Expenses write permission is only for posting purchases later.', 'ajcore-ra' ); ?></li>
				</ol>
			</div>
			<script>
			(function () {
				var b = document.getElementById('ajcore-rentec-help-btn'), g = document.getElementById('ajcore-rentec-help');
				if (b && g) { b.addEventListener('click', function () { var show = g.hasAttribute('hidden'); if (show) { g.removeAttribute('hidden'); window.open('https://secure.rentecdirect.com/', '_blank', 'noopener'); } else { g.setAttribute('hidden', ''); } }); }
				document.querySelectorAll('.ajcore-rentec-copy').forEach(function (c) {
					c.addEventListener('click', function () {
						var v = c.getAttribute('data-copy'), done = function () { var o = c.textContent; c.textContent = 'Copied'; setTimeout(function () { c.textContent = o; }, 1200); };
						if (navigator.clipboard) { navigator.clipboard.writeText(v).then(done); } else { var a = document.createElement('textarea'); a.value = v; document.body.appendChild(a); a.select(); document.execCommand('copy'); a.remove(); done(); }
					});
				});
			})();
			</script>
			<?php if ( $read_only ) : ?>
				<div class="notice notice-info inline"><p><?php esc_html_e( 'Rentec integration and API accounts are managed by the AJCore master site. This site automatically uses the shared master configuration.', 'ajcore-ra' ); ?></p></div>
			<?php endif; ?>
			<?php $unreadable = self::unreadable_keys(); ?>
			<?php if ( $unreadable ) : ?>
				<div class="notice notice-warning inline"><p><?php echo esc_html( sprintf( /* translators: %s: field names */ __( 'Stored key can’t be decrypted (%s). Re-enter it and save.', 'ajcore-ra' ), implode( ', ', $unreadable ) ) ); ?></p></div>
			<?php endif; ?>
			<form method="post" action="<?php echo esc_url( $form_url ); ?>">
				<?php wp_nonce_field( 'ajcore_ra_save_rentec' ); ?>
				<input type="hidden" name="action" value="ajcore_ra_save_rentec">
				<p>
					<label>
						<input name="rentec_enabled" type="checkbox" value="1" <?php checked( '1' === (string) ( $settings['rentec_enabled'] ?? '0' ) ); ?> <?php disabled( $read_only ); ?>>
						<strong><?php esc_html_e( 'Enable Rentec Direct integration', 'ajcore-ra' ); ?></strong>
					</label>
				</p>
				<p class="description"><?php esc_html_e( 'No automatic synchronization is enabled yet. This saves the connection for future Client Portal and AJOps features.', 'ajcore-ra' ); ?></p>
				<div class="ajcore-kpi-grid" style="align-items:start;">
					<?php
					$rentec_accounts = array(
						'1' => array(
							'label'     => $settings['rentec_account_label_1'] ?? 'Rentec Account 1',
							'key_field' => 'rentec_api_key',
							'saved'     => $rentec_key_1_saved,
						),
						'2' => array(
							'label'     => $settings['rentec_account_label_2'] ?? 'Rentec Account 2',
							'key_field' => 'rentec_api_key_2',
							'saved'     => $rentec_key_2_saved,
						),
					);
					foreach ( $rentec_accounts as $account_index => $account ) :
						$label_field = 'rentec_account_label_' . $account_index;
						$number_field = 'rentec_account_number_' . $account_index;
						$key_id      = 'rentec_api_key_' . $account_index;
						?>
						<div class="ajforms-settings-card" style="margin:0;">
							<h3><?php echo esc_html( sprintf( __( 'Account %s', 'ajcore-ra' ), $account_index ) ); ?></h3>
							<p>
								<label for="<?php echo esc_attr( $label_field ); ?>"><strong><?php esc_html_e( 'Account Name', 'ajcore-ra' ); ?></strong></label><br>
								<input name="<?php echo esc_attr( $label_field ); ?>" id="<?php echo esc_attr( $label_field ); ?>" type="text" class="regular-text" value="<?php echo esc_attr( $account['label'] ); ?>" <?php disabled( $read_only ); ?>>
							</p>
							<p>
								<label for="<?php echo esc_attr( $number_field ); ?>"><strong><?php esc_html_e( 'Rentec Account #', 'ajcore-ra' ); ?></strong></label><br>
								<input name="<?php echo esc_attr( $number_field ); ?>" id="<?php echo esc_attr( $number_field ); ?>" type="text" inputmode="numeric" class="regular-text" value="<?php echo esc_attr( $settings[ $number_field ] ?? '' ); ?>" <?php disabled( $read_only ); ?>>
								<span class="description" style="display:block;"><?php esc_html_e( 'The # next to the account name in Rentec’s account menu.', 'ajcore-ra' ); ?></span>
							</p>
							<p>
								<label for="<?php echo esc_attr( $key_id ); ?>"><strong><?php esc_html_e( 'API v3 Key', 'ajcore-ra' ); ?></strong></label><br>
								<input name="<?php echo esc_attr( $account['key_field'] ); ?>" id="<?php echo esc_attr( $key_id ); ?>" type="password" class="regular-text" value="" autocomplete="new-password" placeholder="<?php echo esc_attr( $account['saved'] ? __( 'Saved — enter a new key to replace', 'ajcore-ra' ) : __( 'Paste the API key from Rentec Direct', 'ajcore-ra' ) ); ?>" <?php disabled( $read_only ); ?>>
								<?php if ( $account['saved'] ) : ?>
									<span class="description" style="display:block;"><?php echo esc_html( sprintf( __( 'Current: %s — leave blank to keep.', 'ajcore-ra' ), ajcore_mask_secret_for_display( $settings[ $account['key_field'] ] ) ) ); ?></span>
								<?php endif; ?>
							</p>
							<div class="ajforms-settings-inline-actions">
								<button type="button" class="button ajcore-test-rentec" data-account="<?php echo esc_attr( $account_index ); ?>" <?php disabled( $read_only ); ?>><?php esc_html_e( 'Test This Account', 'ajcore-ra' ); ?></button>
								<span id="ajcore-rentec-test-status-<?php echo esc_attr( $account_index ); ?>"></span>
							</div>
							<div id="ajcore-rentec-metrics-<?php echo esc_attr( $account_index ); ?>" style="display:none;margin-top:18px;"></div>
						</div>
					<?php endforeach; ?>
				</div>
				<?php
				$vendor_site = AJCore_RA_WO_Vendor::normalize_site( $settings['rentec_vendor_link_site'] ?? '' );
				$site_hint   = '' === $vendor_site || wp_parse_url( $vendor_site, PHP_URL_HOST ) === wp_parse_url( home_url(), PHP_URL_HOST )
					? __( 'Links use this site.', 'ajcore-ra' )
					: ( get_transient( 'ajcore_ra_wo_link_site' ) === $vendor_site ? __( 'Working.', 'ajcore-ra' ) : __( 'Not confirmed: links use this site until it has the latest AJCore. Save to recheck.', 'ajcore-ra' ) );
				?>
				<h3 style="margin-bottom:6px"><?php esc_html_e( 'Vendor emails', 'ajcore-ra' ); ?></h3>
				<div style="display:flex;flex-wrap:wrap;gap:10px 18px;align-items:flex-start">
					<p style="margin:0">
						<label for="rentec_vendor_sender_name"><strong><?php esc_html_e( 'Sender name', 'ajcore-ra' ); ?></strong></label><br>
						<input name="rentec_vendor_sender_name" id="rentec_vendor_sender_name" type="text" class="regular-text" value="<?php echo esc_attr( $settings['rentec_vendor_sender_name'] ?? '' ); ?>" <?php disabled( $read_only ); ?>>
						<span class="description" style="display:block"><?php echo esc_html( AJCore_RA_WO_Vendor::mailbox() ); ?></span>
					</p>
					<p style="margin:0">
						<label for="rentec_vendor_link_site"><strong><?php esc_html_e( 'Vendor link site', 'ajcore-ra' ); ?></strong></label><br>
						<input name="rentec_vendor_link_site" id="rentec_vendor_link_site" type="text" class="regular-text" value="<?php echo esc_attr( $settings['rentec_vendor_link_site'] ?? '' ); ?>" placeholder="<?php echo esc_attr( home_url( '/' ) ); ?>" <?php disabled( $read_only ); ?>>
						<span class="description" style="display:block"><?php echo esc_html( $site_hint ); ?></span>
					</p>
					<p style="margin:0">
						<label for="rentec_vendor_mail_profile"><strong><?php esc_html_e( 'Send through', 'ajcore-ra' ); ?></strong></label><br>
						<select name="rentec_vendor_mail_profile" id="rentec_vendor_mail_profile" <?php disabled( $read_only ); ?>>
							<?php foreach ( self::vendor_mail_profiles() as $profile_key => $profile_label ) : ?>
								<option value="<?php echo esc_attr( $profile_key ); ?>" <?php selected( $settings['rentec_vendor_mail_profile'] ?? 'smtp2', $profile_key ); ?>><?php echo esc_html( $profile_label ); ?></option>
							<?php endforeach; ?>
						</select>
					</p>
				</div>
				<p class="description"><?php esc_html_e( 'Create API V3 keys under Settings → Utilities → API Keys in each Rentec account. Start with read-only permissions.', 'ajcore-ra' ); ?></p>
				<?php $save_log = get_option( self::LOG_OPTION, array() ); ?>
				<?php if ( is_array( $save_log ) && $save_log ) : ?>
					<details style="margin:8px 0;">
						<summary><?php esc_html_e( 'Save log', 'ajcore-ra' ); ?></summary>
						<table class="widefat striped" style="margin-top:6px;font-size:12px;">
							<?php foreach ( array_slice( $save_log, 0, 20 ) as $entry ) : ?>
								<tr>
									<td><?php echo esc_html( (string) ( $entry['at'] ?? '' ) ); ?></td>
									<td><?php echo esc_html( (string) ( $entry['event'] ?? '' ) ); ?></td>
									<td><?php echo esc_html( (string) ( $entry['user'] ?? '' ) ); ?></td>
									<td><?php echo esc_html( wp_json_encode( array_diff_key( (array) $entry, array_flip( array( 'at', 'event', 'user' ) ) ) ) ); ?></td>
								</tr>
							<?php endforeach; ?>
						</table>
					</details>
				<?php endif; ?>
				<?php if ( ! $read_only ) : ?>
					<div class="ajforms-settings-inline-actions">
						<button type="submit" class="button button-primary"><?php esc_html_e( 'Save Rentec Settings', 'ajcore-ra' ); ?></button>
					</div>
				<?php endif; ?>
			</form>
		</div>
		<script>
		(function() {
			const testNonce = '<?php echo esc_js( wp_create_nonce( 'ajcore_test_rentec_connection' ) ); ?>';
			document.querySelectorAll('.ajcore-test-rentec').forEach(function(testButton) {
				testButton.addEventListener('click', function() {
					const account = testButton.dataset.account || '1';
					const keyInput = document.getElementById('rentec_api_key_' + account);
					const statusNode = document.getElementById('ajcore-rentec-test-status-' + account);
					const metricsNode = document.getElementById('ajcore-rentec-metrics-' + account);
					if (!keyInput || !statusNode || !metricsNode) return;

					function setStatus(message, isError) {
						statusNode.textContent = message;
						statusNode.style.color = isError ? '#b32d2e' : '#166534';
					}

					testButton.disabled = true;
					metricsNode.style.display = 'none';
					setStatus('<?php echo esc_js( __( 'Testing Rentec connection and read access...', 'ajcore-ra' ) ); ?>', false);
				const formData = new FormData();
				formData.append('action', 'ajcore_test_rentec_connection');
				formData.append('nonce', testNonce);
				formData.append('api_key', keyInput.value.trim());
					formData.append('account', account);

				fetch(ajaxurl, { method: 'POST', body: formData })
					.then(function(response) { return response.json(); })
					.then(function(response) {
						if (!response.success) {
							setStatus(typeof response.data === 'string' ? response.data : '<?php echo esc_js( __( 'Unable to test Rentec Direct.', 'ajcore-ra' ) ); ?>', true);
							return;
						}
						setStatus('<?php echo esc_js( __( 'Connected to Rentec Direct.', 'ajcore-ra' ) ); ?>', false);
						metricsNode.innerHTML = '';
						const grid = document.createElement('div');
						grid.className = 'ajcore-kpi-grid';
						(response.data.metrics || []).forEach(function(metric) {
							const card = document.createElement('div');
							card.className = 'ajcore-kpi-card';
							const label = document.createElement('span');
							label.textContent = metric.label || '';
							const value = document.createElement('strong');
							value.style.color = metric.available ? '#166534' : '#b32d2e';
							value.textContent = metric.available
								? (metric.count === null ? '<?php echo esc_js( __( 'Available', 'ajcore-ra' ) ); ?>' : String(metric.count))
								: '<?php echo esc_js( __( 'Unavailable', 'ajcore-ra' ) ); ?>';
							card.appendChild(label);
							card.appendChild(value);
							grid.appendChild(card);
						});
						const note = document.createElement('p');
						note.className = 'description';
						note.textContent = response.data.note || '';
						metricsNode.appendChild(grid);
						metricsNode.appendChild(note);
						metricsNode.style.display = 'block';
					})
					.catch(function() {
						setStatus('<?php echo esc_js( __( 'Unable to test Rentec Direct.', 'ajcore-ra' ) ); ?>', true);
					})
					.finally(function() { testButton.disabled = false; });
				});
			});
		})();
		</script>
		<?php
	}

	// ── Workspace tab ──────────────────────────────────────────────────────────

	/**
	 * Rentec workspace inside the Client Portal admin.
	 */
	/**
	 * The Rentec workspace. Built in the browser from the shared screen definition (GET /ops/rentec/schema)
	 * by assets/rentec-workspace.js, so WP admin shows the same screens as AJOps.
	 */
	public function render_workspace() {
		$settings = $this->get_settings();
		if ( '1' !== (string) ( $settings['rentec_enabled'] ?? '0' ) ) {
			echo '<div class="notice notice-warning inline"><p>' . esc_html__( 'Rentec Direct integration is disabled. Enable it under Connection & API keys above.', 'ajcore-ra' ) . '</p></div>';
			return;
		}
		$file = dirname( __DIR__ ) . '/assets/rentec-workspace.js';
		?>
		<style>
			#ajra-rentec-app{margin-top:6px}
			.ajra-sync{display:inline-flex;flex-wrap:wrap;gap:8px;align-items:center;color:#50575e;font-size:12px}
			/* AJCore's admin styles make buttons and tables large; these screens are compact, as in AJOps. */
			#ajra-rentec-app .button{min-height:28px;line-height:26px;padding:0 12px!important;border-radius:6px!important;font-size:12px;font-weight:600!important;box-shadow:none!important}
			#ajra-rentec-app .ajra-side .button{min-height:24px;line-height:22px;padding:0 8px!important}
			#ajra-rentec-app .widefat{border-radius:8px!important}
			#ajra-rentec-app .widefat td,#ajra-rentec-app .widefat th{padding:6px 10px!important}
			#ajra-rentec-app .widefat thead th{font-weight:600!important}
			#ajra-rentec-app .widefat tr.ajra-colf th{padding-top:0!important}
			.ajra-title{margin:0;font-size:18px;line-height:1.4}
			.ajra-types{display:inline-flex;gap:4px}
			.ajra-type{border:0;background:none;border-radius:6px;padding:4px 12px;cursor:pointer;font-weight:500;color:#50575e}.ajra-type:hover{background:#f0f0f1}.ajra-type.is-active{background:#2271b1;color:#fff}
			.ajra-badge.ajra-badge-due{margin-left:4px;background:#d63638;color:#fff}
			.ajra-leases th{cursor:default}.ajra-leases .ajra-num{text-align:right;white-space:nowrap}.ajra-leases small{display:block;color:#646970}
			.ajra-leases .button-link{display:block;text-decoration:none;text-align:left}.ajra-leases .ajra-client a{display:block}
			.ajra-st-green{background:#dcfce7;color:#15803d}.ajra-st-red{background:#fee2e2;color:#b91c1c}.ajra-st-yellow{background:#fef9c3;color:#a16207}.ajra-st-blue{background:#dbeafe;color:#1d4ed8}.ajra-st-gray{background:#f3f4f6;color:#4b5563}
			.ajra-nav{display:flex;flex-wrap:wrap;gap:6px;margin:0 0 12px}
			.ajra-tab{border:1px solid #c3c4c7;background:#fff;border-radius:6px;padding:6px 12px;cursor:pointer;font-size:13px}
			.ajra-tab.is-active{background:#2271b1;border-color:#2271b1;color:#fff}
			.ajra-badge{display:inline-block;margin-left:6px;background:#dcdcde;color:#1d2327;border-radius:10px;padding:0 7px;font-size:11px;font-weight:600}
			.ajra-tab.is-active .ajra-badge{background:rgba(255,255,255,.28);color:#fff}
			.ajra-card{margin:0 0 10px;padding:8px 12px;background:#fff;border:1px solid #dcdcde;border-radius:10px}
			.ajra-top,.ajra-left,.ajra-side,.ajra-side>div,.ajra-line{display:flex;flex-wrap:wrap;gap:6px 12px;align-items:center}
			.ajra-side{margin-left:auto;flex-direction:column;align-items:flex-end;gap:4px}.ajra-side>div{justify-content:flex-end}
			.ajra-tenants{margin-top:8px;padding-top:8px;border-top:1px solid #f0f0f1}.ajra-line{margin-top:8px}
			.ajra-tiles{display:flex;flex-wrap:wrap;gap:8px}
			.ajra-tile{flex:1 1 104px;display:flex;flex-direction:column;align-items:flex-start;padding:6px 12px;border:1px solid #dcdcde;border-radius:8px;background:#fff;cursor:pointer;text-align:left;font-size:12px;color:#646970}
			.ajra-tile:hover{background:#f6f7f7}.ajra-tile strong{font-size:18px;line-height:1.3;color:#1d2327}.ajra-tile strong.ajra-bad{color:#b32d2e}
			.ajra-tile.is-active{border-color:#2271b1;box-shadow:0 0 0 1px #2271b1;background:#f0f6fc}
			.ajra-scroll{overflow-x:auto}
			.ajra-mark{display:inline-block;padding:2px 9px;border:1px solid #c3c4c7;border-radius:12px;background:#fff;color:#50575e;font-size:12px;cursor:pointer}.ajra-mark.is-on{background:#edfaef;border-color:#b8e6bf;color:#007017;font-weight:600}
			.ajra-table .ajra-colf th{padding-top:0}.ajra-colf input{width:100%;min-width:64px;min-height:24px;padding:0 6px;font-size:12px;font-weight:400}
			.ajra-m{height:20px;line-height:20px;white-space:nowrap;overflow:hidden;text-overflow:ellipsis}
			.ajra-tenant-rows td,.ajra-tenant-rows th{vertical-align:middle!important}
			.ajra-owed{font-size:16px;line-height:1;font-weight:700;color:#b91c1c}
			.ajra-due{margin-right:6px;padding:1px 6px;border-radius:4px;background:#fcf0c3;color:#8a6d00;font-weight:600}
			.ajra-filters{display:flex;flex-wrap:wrap;gap:6px 14px;align-items:center;margin:0 0 12px;padding:8px 12px;background:#f6f7f7;border:1px solid #dcdcde;border-radius:6px}
			.ajra-label{font-weight:600}
			.ajra-table th{cursor:pointer;white-space:nowrap}
			.ajra-table td{max-width:320px;vertical-align:top}
			.ajra-click{cursor:pointer}
			.ajra-st{display:inline-block;padding:2px 9px;border-radius:10px;font-size:12px;font-weight:600;white-space:nowrap;background:#dcdcde;color:#1d2327}
			.ajra-st-OpenU{background:#fcf0f1;color:#b32d2e}.ajra-st-OpenA{background:#fcf9e8;color:#8a6d00}.ajra-st-Parts{background:#fff4e5;color:#a35200}
			.ajra-st-Work{background:#e5f1fa;color:#135e96}.ajra-st-Finalized{background:#edfaef;color:#007017}.ajra-st-Closed{background:#f0f0f1;color:#50575e}
			.ajra-n{margin:0 0 4px;font-size:12px;line-height:1.35}.ajra-n small{color:#787c82}
			.ajra-noterow td{background:#f6f7f7}
			.ajra-expanded td{white-space:pre-wrap;background:#f6f7f7}
			.ajra-pager{display:flex;gap:8px;align-items:center;justify-content:space-between;margin-top:10px}
			.ajra-dialog{width:min(760px,calc(100vw - 32px));border:0;border-radius:12px;padding:0;box-shadow:0 24px 70px rgba(15,23,42,.3)}
			.ajra-dialog::backdrop{background:rgba(0,0,0,.4)}
			.ajra-dialog-in{padding:20px 24px;max-height:85vh;overflow:auto}
			.ajra-dialog-head{display:flex;justify-content:space-between;align-items:center;gap:12px;margin-bottom:10px}
			.ajra-dialog-head h2{margin:0}
			.ajra-grid{display:grid;grid-template-columns:1fr 1fr;gap:10px 14px}
			.ajra-grid label{display:flex;flex-direction:column;gap:3px;font-size:12px;font-weight:600;text-transform:uppercase;color:#50575e}
			.ajra-grid label.check{flex-direction:row;align-items:center;text-transform:none;font-weight:400;font-size:13px;padding-top:18px}
			.ajra-grid .wide{grid-column:1 / -1}
			.ajra-grid input,.ajra-grid select,.ajra-grid textarea{width:100%;text-transform:none;font-weight:400}
			.ajra-actions{text-align:right;margin-top:14px}
			.ajra-dl{display:grid;grid-template-columns:repeat(auto-fit,minmax(200px,1fr));gap:10px;margin:10px 0}
			.ajra-dl dt{font-size:11px;font-weight:600;text-transform:uppercase;color:#787c82}
			.ajra-dl dd{margin:2px 0 0;word-break:break-word}
			.ajra-note{border-left:3px solid #dcdcde;padding:2px 10px;margin:6px 0}
			.ajra-file{display:flex;justify-content:space-between;align-items:center;border:1px solid #dcdcde;border-radius:6px;padding:6px 10px;margin:4px 0}
			.ajra-right{margin-left:auto}.ajra-bad{color:#b32d2e}.ajra-ok{color:#007017}
			#ajra-search{width:260px;max-width:100%}
			.ajra-notices{width:min(920px,calc(100vw - 32px))}
			.ajra-notice{border-top:1px solid #dcdcde;margin-top:12px;padding-top:12px}
			.ajra-nline{display:flex;flex-wrap:wrap;gap:8px 12px;align-items:center;margin:0 0 6px}
			.ajra-nline .grow{flex:1 1 220px}.ajra-nline .amount{width:110px;text-align:right}
			.ajra-nmail{white-space:pre-wrap;background:#f6f7f7;border-radius:6px;padding:10px 12px;margin:0 0 8px}
			.ajra-notice iframe{width:100%;height:65vh;border:1px solid #dcdcde;border-radius:6px}
			.ajra-nfoot{display:flex;gap:8px;align-items:center;position:sticky;bottom:-20px;margin:14px -24px -20px;padding:12px 24px;background:#fff;border-top:1px solid #dcdcde}
			.ajra-nfoot span{margin-right:auto}
			@media (max-width:700px){.ajra-grid{grid-template-columns:1fr}}
		</style>
		<div id="ajra-rentec-app"><p><?php esc_html_e( 'Loading…', 'ajcore-ra' ); ?></p></div>
		<script>window.AJRA_RENTEC = <?php echo wp_json_encode( array( 'base' => rest_url( AJCore_Extensions::rest_namespace() . '/ops/rentec' ), 'leases' => rest_url( AJCore_Extensions::rest_namespace() . '/ops/suite-leases' ), 'nonce' => wp_create_nonce( 'wp_rest' ), 'ops' => self::ops_url() ) ); ?>;</script>
		<script src="<?php echo esc_url( plugin_dir_url( dirname( __DIR__ ) . '/ajcore-ra.php' ) . 'assets/rentec-workspace.js?ver=' . (int) @filemtime( $file ) ); ?>"></script>
		<?php
	}

	/** AJOps address from AJCore's settings; '' = not set, and the links to AJOps stay hidden. */
	private static function ops_url() {
		$url = function_exists( 'ajcore_get_ops_url' )
			? ajcore_get_ops_url()
			: apply_filters( 'ajcore_ops_url', get_option( 'ajcore_ops_url', '' ) ); // AJCore without the AJOps URL setting
		return untrailingslashit( trim( (string) $url ) );
	}
}
