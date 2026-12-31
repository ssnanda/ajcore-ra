<?php
/**
 * Plugin Name:       AJ Core RA
 * Description:       Registered Agent (NC LLC Agents) extension for AJ Core. Requires the AJ Core plugin.
 * Version:           0.5.114
 * Requires PHP:      7.4
 * Author:            IT Spector LLC
 * Author URI:        https://itspector.com
 * Update URI:        false
 * License:           GPL-2.0+
 * Text Domain:       ajcore-ra
 */

if ( ! defined( 'WPINC' ) ) {
	die;
}

define( 'AJCORE_RA_VERSION', '0.5.114' );
define( 'AJCORE_RA_MIN_EXTENSION_API', 27 );
define( 'AJCORE_RA_BASENAME', plugin_basename( __FILE__ ) );

// Loads regardless of AJCore so RA stays updatable on its own.
require_once plugin_dir_path( __FILE__ ) . 'includes/class-ajcore-ra-updater.php';

// Upload folder owned by this site's RA module: a sync must never copy it between sites.
add_filter( 'synchy_live_owned_upload_dirs', function ( $dirs ) {
	return array_values( array_unique( array_merge( (array) $dirs, array( 'ajcore-ra-esign-templates', 'ajcore-ra-wo-files' ) ) ) );
} );
AJCore_RA_Updater::init();
require_once plugin_dir_path( __FILE__ ) . 'includes/ra-defaults.php';
require_once plugin_dir_path( __FILE__ ) . 'includes/admin-features.php';
require_once plugin_dir_path( __FILE__ ) . 'includes/ra-authorization-email.php';
require_once plugin_dir_path( __FILE__ ) . 'includes/class-ra-compliance-api.php';
require_once plugin_dir_path( __FILE__ ) . 'includes/class-ra-compliance-reminders.php';
require_once plugin_dir_path( __FILE__ ) . 'includes/class-ra-compliance-tasks.php';
require_once plugin_dir_path( __FILE__ ) . 'includes/class-ra-compliance-schema.php';
require_once plugin_dir_path( __FILE__ ) . 'includes/class-ra-website.php';
require_once plugin_dir_path( __FILE__ ) . 'includes/class-ra-business-profile.php';
require_once plugin_dir_path( __FILE__ ) . 'includes/class-ra-websites-api.php';
require_once plugin_dir_path( __FILE__ ) . 'includes/class-ra-esign.php';
require_once plugin_dir_path( __FILE__ ) . 'includes/class-ra-rentec-screens.php';
require_once plugin_dir_path( __FILE__ ) . 'includes/class-ra-rentec.php';
require_once plugin_dir_path( __FILE__ ) . 'includes/class-ra-eviction-files.php';
require_once plugin_dir_path( __FILE__ ) . 'includes/class-ra-wo-vendor.php';
require_once plugin_dir_path( __FILE__ ) . 'includes/class-ra-mail.php';
require_once plugin_dir_path( __FILE__ ) . 'includes/class-ra-cmra-record.php';
require_once plugin_dir_path( __FILE__ ) . 'includes/class-ra-cmra.php';
require_once plugin_dir_path( __FILE__ ) . 'includes/class-ra-vo-onboarding.php';
require_once plugin_dir_path( __FILE__ ) . 'includes/class-ra-onboarding.php';
require_once plugin_dir_path( __FILE__ ) . 'includes/class-ra-customer-merge.php';
require_once plugin_dir_path( __FILE__ ) . 'includes/class-ra-late-notice.php';
require_once plugin_dir_path( __FILE__ ) . 'includes/class-ra-suite-sync.php';
require_once plugin_dir_path( __FILE__ ) . 'includes/class-ra-reception.php';
require_once plugin_dir_path( __FILE__ ) . 'includes/class-ra-pipeline-rules.php';
require_once plugin_dir_path( __FILE__ ) . 'includes/class-ra-flyers.php';
require_once plugin_dir_path( __FILE__ ) . 'includes/class-ra-property-match.php';
require_once plugin_dir_path( __FILE__ ) . 'includes/class-ra-mail-util.php';
require_once plugin_dir_path( __FILE__ ) . 'includes/class-ra-mail-insurance.php';
require_once plugin_dir_path( __FILE__ ) . 'includes/class-ra-insurance.php';
require_once plugin_dir_path( __FILE__ ) . 'includes/class-ra-mail-hoa.php';
require_once plugin_dir_path( __FILE__ ) . 'includes/class-ra-purchases.php';
require_once plugin_dir_path( __FILE__ ) . 'includes/class-ra-stamps.php';
require_once plugin_dir_path( __FILE__ ) . 'includes/class-ra-telephony.php';
AJCore_RA_Compliance_Schema::init();
register_activation_hook( __FILE__, array( 'AJCore_RA_Compliance_Schema', 'activate' ) );

/**
 * Plugins load alphabetically by path ("ajcore-ra/" sorts before "ajcore/"), so AJCore
 * isn't loaded yet when this file runs. Check at plugins_loaded instead.
 */
function ajcore_ra_boot() {
	if ( ! class_exists( 'AJCore_Extensions' ) || AJCORE_RA_MIN_EXTENSION_API > (int) ( defined( 'AJCORE_EXTENSION_API' ) ? AJCORE_EXTENSION_API : 0 ) ) {
		add_action( 'admin_notices', 'ajcore_ra_missing_core_notice' );
		return;
	}

	AJCore_Extensions::register(
		'ajcore-ra',
		array(
			'name'        => 'AJCore RA',
			'version'     => AJCORE_RA_VERSION,
			'diagnostics' => 'ajcore_ra_diagnostics',
		)
	);

	add_action( 'rest_api_init', 'ajcore_ra_register_routes' );
	AJCore_RA_Compliance_API::init();
	AJCore_RA_Compliance_Reminders::init();
	AJCore_RA_Compliance_Tasks::init();
	AJCore_RA_Business_Profile::init();
	AJCore_RA_Website::init();
	AJCore_RA_Websites_API::init();
	AJCore_RA_Esign::init();
	AJCore_RA_Rentec::init();
	AJCore_RA_Eviction_Files::init();
	AJCore_RA_WO_Vendor::init();
	AJCore_RA_Late_Notice::init();
	AJCore_RA_Mail::init();
	AJCore_RA_CMRA_Record::init();
	AJCore_RA_CMRA::init();
	AJCore_RA_VO_Onboarding::init();
	AJCore_RA_Onboarding::init();
	AJCore_RA_Suite_Sync::init();
	AJCore_RA_Reception::init();
	AJCore_RA_Pipeline_Rules::init();
	AJCore_RA_Flyers::init();
	AJCore_RA_Purchases::init();
	AJCore_RA_Stamps::init();
	AJCore_RA_Telephony::init();
	AJCore_RA_Insurance::init();
	// Mailbox sub-pipelines under Pipeline (engine in AJCore): Insurance and HOA are separate.
	add_filter( 'ajcore_mail_pipelines', static function ( $p ) {
		$p['invoices']  = array( 'label' => __( 'Invoices', 'ajcore-ra' ), 'module' => 'invoices', 'stages' => array( 'new' => 'New', 'verified' => 'Verified', 'paid' => 'Paid', 'ignored' => 'Ignored' ), 'label_stages' => array( 'PAID' => 'paid' ) );
		$p['insurance'] = array( 'label' => __( 'Insurance', 'ajcore-ra' ), 'module' => 'insurance', 'stages' => array( 'new' => 'New', 'reviewed' => 'Reviewed', 'done' => 'Done', 'ignored' => 'Ignored' ), 'parser' => array( 'AJCore_RA_Mail_Insurance', 'parse' ), 'parser_v' => AJCore_RA_Mail_Insurance::VERSION );
		$p['hoa']       = array( 'label' => __( 'HOA', 'ajcore-ra' ), 'module' => 'hoa', 'stages' => array( 'new' => 'New', 'reviewed' => 'Reviewed', 'done' => 'Done', 'ignored' => 'Ignored' ), 'parser' => array( 'AJCore_RA_Mail_HOA', 'parse' ), 'parser_v' => AJCore_RA_Mail_HOA::VERSION );
		return $p;
	} );
	add_filter( 'ajcore_endpoint_catalog', 'ajcore_ra_endpoint_catalog' );
}
add_action( 'plugins_loaded', 'ajcore_ra_boot', 20 );

/**
 * RA routes live in AJCore's namespace (same URLs AJOps already uses) behind AJCore's own
 * ops auth. They exist only while RA is active. /ops/ra-ping is a harmless proof route.
 */
function ajcore_ra_register_routes() {
	register_rest_route(
		AJCore_Extensions::rest_namespace(),
		'/ops/ra-ping',
		array(
			'methods'             => WP_REST_Server::READABLE,
			'callback'            => 'ajcore_ra_rest_ping',
			'permission_callback' => array( 'AJCore_Extensions', 'can_manage_ops' ),
		)
	);
}

/** Lists RA's routes in AJCore's /docs and admin catalog. Moved routes add their entries here. */
function ajcore_ra_endpoint_catalog( $catalog ) {
	$catalog[] = array( 'surface' => 'OPS', 'method' => 'GET', 'path' => '/ops/ra-ping', 'auth' => 'Admin', 'purpose' => 'AJCore-RA presence check: returns the RA and AJCore versions.', 'app' => 'OPS / diagnostics' );
	return $catalog;
}

function ajcore_ra_rest_ping() {
	return rest_ensure_response(
		array(
			'extension' => 'ajcore-ra',
			'version'   => AJCORE_RA_VERSION,
			'ajcore'    => AJCORE_VERSION,
		)
	);
}

function ajcore_ra_missing_core_notice() {
	if ( ! current_user_can( 'activate_plugins' ) ) {
		return;
	}
	echo '<div class="notice notice-error"><p>' . esc_html__( 'AJCore RA is inactive: it requires an active, up-to-date AJ Core plugin.', 'ajcore-ra' ) . '</p></div>';
}

/** Rows shown on AJCore > Extensions. */
function ajcore_ra_diagnostics() {
	return array(
		'Status'         => 'Active',
		'AJCore RA'      => AJCORE_RA_VERSION,
		'AJCore'         => defined( 'AJCORE_VERSION' ) ? AJCORE_VERSION : '?',
		'Extension API'  => AJCORE_EXTENSION_API . ' (min ' . AJCORE_RA_MIN_EXTENSION_API . ')',
	);
}
