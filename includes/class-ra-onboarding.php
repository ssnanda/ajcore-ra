<?php
/**
 * Registered Agent and LLC Setup onboarding: one private link per customer and kind, no login (same idea as
 * AJCore_RA_VO_Onboarding). AJOps → customer → "Onboard Registered Agent" / "LLC Setup Appointment" emails the link.
 *
 * The page collects what staff need to fill the NC change of registered agent statement (RA) or the Articles of
 * Organization (LLC Setup). RA asks first whether the entity exists or is new, then its name, then the members (name
 * and mailing address each). LLC Setup is always a new entity, so it only captures details: names, members, contact.
 * The LLC Setup email is about booking the appointment: the page asks for up to three times first, and only the times
 * and contact details are required (the rest can be settled at the appointment). Staff confirm the time themselves.
 * Customers without Registered Agent service are reminded in that email that it is a separate service.
 * Both also ask who signs, the company mailing address, and (existing entity) how the change form gets filed.
 *
 *  - Answers are kept per customer and kind in aj_ra_onboarding (portal DB) and autosave as the customer types
 *    (no validation), so coming back to the link shows everything already given. "Send answers" checks them,
 *    marks the link answered and tells the office; editing later and sending again updates them.
 *  - The mailing address is written to the Stripe customer's `shipping` (AJOps shows it as Mailing Address).
 *  - E-Sign templates read the answers through {{onboarding.*}} merge fields (merge_values()), so the change of RA
 *    form fills itself once its boxes are placed in the template editor. Signing + the signed copy use E-Sign.
 *  - Like the VO link: the email goes from the customer's own site, the page is always handled by the Master
 *    (AJCore_Page_Relay), and opening the link never changes anything.
 */

if ( ! defined( 'WPINC' ) ) {
	die;
}

class AJCore_RA_Onboarding {

	const DB_VERSION = '1';
	const PARAM      = 'ajra_ob';
	const LINK_DAYS  = 90; // since the last email
	const MAX_MEMBERS = 10;

	public static function init() {
		add_action( 'template_redirect', array( __CLASS__, 'maybe_render' ), 0 );
		add_filter( 'ajcore_relay_routes', array( __CLASS__, 'relay_route' ) );
		add_filter( 'ajcore_customer_onboarding_build', array( __CLASS__, 'build_for_preview' ), 10, 3 );
		add_filter( 'ajcore_customer_onboarding_send', array( __CLASS__, 'send' ), 10, 3 );
		add_filter( 'ajcore_additional_branded_email_templates', array( __CLASS__, 'add_templates' ) );
		add_filter( 'ajcore_preserved_setting_prefixes', array( __CLASS__, 'preserved_prefixes' ) );
		add_action( 'rest_api_init', array( __CLASS__, 'register_routes' ) );
		add_filter( 'ajcore_endpoint_catalog', array( __CLASS__, 'catalog' ) );
	}

	public static function relay_route( $routes ) {
		$routes[ self::PARAM ] = array( 'saved' );
		return $routes;
	}

	public static function preserved_prefixes( $prefixes ) {
		$prefixes[] = 'wp_ra_onboarding_';
		$prefixes[] = 'wp_llc_onboarding_';
		return $prefixes;
	}

	private static function kinds() {
		return array(
			'ra'  => array( 'title' => 'Registered Agent setup', 'label' => 'Registered Agent Onboarding' ),
			'llc' => array( 'title' => 'LLC setup appointment', 'label' => 'LLC Setup Appointment' ),
		);
	}

	private static function valid_kind( $kind ) {
		$kind = sanitize_key( (string) $kind );
		return isset( self::kinds()[ $kind ] ) ? $kind : '';
	}

	// ── Answers ─────────────────────────────────────────────────────────────────

	/** Choice fields: value => wording on the page. */
	public static function choices() {
		return array(
			'meet'        => array( 'phone' => 'By phone', 'office' => 'In person at ' . self::office() ),
			'forming'     => array(
				'existing' => 'Existing entity: it is already registered. Change its registered agent to you.',
				'new'      => 'New entity: I am forming it and will name you as registered agent.',
			),
			'entity_type' => array( 'LLC' => 'LLC', 'Corporation' => 'Corporation', 'Nonprofit' => 'Nonprofit corporation', 'Other' => 'Other' ),
			'filing'      => array(
				'us'    => 'File it for me (filing fee applies; we will send an invoice)',
				'efile' => 'I will file it online with the NC Secretary of State',
				'mail'  => 'I will mail it to the NC Secretary of State',
			),
			'management'  => array( 'member' => 'Member-managed (the members run it)', 'manager' => 'Manager-managed' ),
			'title'       => array( 'Member' => 'Member', 'Manager' => 'Manager', 'Organizer' => 'Organizer', 'President' => 'President', 'Officer' => 'Officer' ),
		);
	}

	/** Text fields kept: key => max length. Members are kept separately as a list. */
	private static function text_fields() {
		return array(
			'company_name' => 190, 'sos_id' => 20, 'current_agent' => 190,
			'cur_street' => 190, 'cur_city' => 100, 'cur_zip' => 20, 'cur_county' => 100,
			'signer_name' => 190, 'signer_phone' => 30,
			'mail_line1' => 190, 'mail_line2' => 190, 'mail_city' => 100, 'mail_state' => 50, 'mail_zip' => 20,
			'name1' => 190, 'name2' => 190, 'name3' => 190, 'purpose' => 300, 'business_email' => 190, 'business_phone' => 30,
			'notes' => 1000,
		);
	}

	/** Appointment times the customer offers (LLC Setup), Eastern time as typed: "2027-01-05T10:30". */
	private static function time_fields() {
		return array( 'appt1' => 'First choice', 'appt2' => 'Second choice (optional)', 'appt3' => 'Third choice (optional)' );
	}

	/** "2027-01-05T10:30" as "Tue, Jan 5, 2027, 10:30 AM"; '' when empty. No time zone conversion. */
	private static function time_text( $value ) {
		$d = DateTime::createFromFormat( '!Y-m-d\TH:i', (string) $value );
		return $d ? $d->format( 'D, M j, Y, g:i A' ) : '';
	}

	/** @return array Clean answers from a posted form (choices outside the lists are dropped). */
	private static function clean_answers( array $post, $kind ) {
		$out = array();
		foreach ( self::text_fields() as $key => $max ) {
			$value       = isset( $post[ $key ] ) && is_scalar( $post[ $key ] ) ? $post[ $key ] : '';
			$out[ $key ] = mb_substr( 'notes' === $key ? sanitize_textarea_field( (string) $value ) : sanitize_text_field( (string) $value ), 0, $max );
		}
		$out['business_email'] = sanitize_email( $out['business_email'] );
		foreach ( self::choices() as $key => $list ) {
			$value       = isset( $post[ $key ] ) && is_string( $post[ $key ] ) ? $post[ $key ] : '';
			$out[ $key ] = isset( $list[ $value ] ) ? $value : '';
		}
		$out['sos_id']   = preg_replace( '/[^0-9A-Za-z\-]/', '', $out['sos_id'] );
		$out['mail_state'] = strtoupper( $out['mail_state'] );
		foreach ( array_keys( self::time_fields() ) as $key ) {
			$value       = isset( $post[ $key ] ) && is_string( $post[ $key ] ) ? substr( $post[ $key ], 0, 16 ) : '';
			$out[ $key ] = 'llc' === $kind && preg_match( '/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}$/', $value ) ? $value : '';
		}
		$members = array();
		$names   = isset( $post['member_name'] ) && is_array( $post['member_name'] ) ? $post['member_name'] : array();
		$addrs   = isset( $post['member_address'] ) && is_array( $post['member_address'] ) ? $post['member_address'] : array();
		foreach ( array_slice( array_values( $names ), 0, self::MAX_MEMBERS ) as $i => $name ) {
			$name = mb_substr( sanitize_text_field( (string) $name ), 0, 190 );
			if ( '' !== $name ) {
				$members[] = array( 'name' => $name, 'address' => mb_substr( sanitize_text_field( (string) ( array_values( $addrs )[ $i ] ?? '' ) ), 0, 300 ) );
			}
		}
		$out['members'] = $members;
		if ( 'llc' === $kind ) {
			$out['forming'] = 'new';
		}
		return $out;
	}

	/** @return string Error message, or '' when the answers are complete enough to save. */
	private static function validate( array $a, $kind ) {
		$missing = array();
		if ( 'llc' === $kind && '' === $a['appt1'] . $a['appt2'] . $a['appt3'] ) {
			$missing[] = 'a time for your appointment';
		}
		if ( 'llc' === $kind && '' === $a['meet'] ) {
			$missing[] = 'whether to meet by phone or in person';
		}
		if ( '' === $a['signer_name'] ) {
			$missing[] = 'your name';
		}
		if ( 'llc' === $kind ) {
			// Only what the appointment needs; a mailing address is optional but must be complete (it is saved to Stripe).
			if ( '' === $a['signer_phone'] ) {
				$missing[] = 'your mobile phone';
			}
			if ( '' !== $a['mail_line1'] && ( '' === $a['mail_city'] || '' === $a['mail_zip'] ) ) {
				$missing[] = 'the city and ZIP of your mailing address';
			}
			return $missing ? 'Please add ' . implode( ', ', $missing ) . '.' : '';
		}
		if ( '' === $a['mail_line1'] || '' === $a['mail_city'] || '' === $a['mail_zip'] ) {
			$missing[] = 'your mailing address';
		}
		if ( '' === $a['forming'] ) {
			$missing[] = 'whether the entity is existing or new';
		}
		if ( '' === $a['company_name'] ) {
			$missing[] = 'the entity name';
		}
		if ( 'existing' === $a['forming'] && '' === $a['filing'] ) {
			$missing[] = 'how the change form will be filed';
		}
		if ( ! $a['members'] ) {
			$missing[] = 'at least one member';
		}
		return $missing ? 'Please add ' . implode( ', ', $missing ) . '.' : '';
	}

	// ── Storage ─────────────────────────────────────────────────────────────────

	private static function db() {
		$kit = AJCore_Extensions::rest_toolkit();
		$db  = isset( $kit['portal_db'] ) ? $kit['portal_db']() : null;
		if ( $db ) {
			return $db;
		}
		global $wpdb;
		return $wpdb;
	}

	private static function table() {
		return self::db()->prefix . 'aj_ra_onboarding';
	}

	private static function maybe_install() {
		if ( get_option( 'ajcore_ra_onboarding_db' ) === self::DB_VERSION ) {
			return;
		}
		$db    = self::db();
		$table = self::table();
		$db->query( "CREATE TABLE IF NOT EXISTS `{$table}` (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			token varchar(64) NOT NULL,
			customer_id varchar(100) NOT NULL,
			kind varchar(10) NOT NULL,
			customer_name varchar(190) NOT NULL DEFAULT '',
			brand_name varchar(190) NOT NULL DEFAULT '',
			site_url varchar(255) NOT NULL DEFAULT '',
			answers longtext NULL,
			submitted_at datetime NULL,
			sent_at datetime NULL,
			created_at datetime NOT NULL,
			PRIMARY KEY  (id), UNIQUE KEY token (token), UNIQUE KEY customer_kind (customer_id, kind)
		) " . $db->get_charset_collate() ); // phpcs:ignore WordPress.DB.PreparedSQL
		if ( $db->get_var( $db->prepare( 'SHOW TABLES LIKE %s', $table ) ) === $table ) {
			update_option( 'ajcore_ra_onboarding_db', self::DB_VERSION );
		}
	}

	private static function link_for( $customer_id, $kind ) {
		$db = self::db();
		return $db->get_row( $db->prepare( 'SELECT * FROM `' . self::table() . '` WHERE customer_id = %s AND kind = %s', $customer_id, $kind ) ); // phpcs:ignore WordPress.DB.PreparedSQL
	}

	private static function link_url( $link ) {
		return add_query_arg( self::PARAM, $link->token, trailingslashit( $link->site_url ) );
	}

	private static function answers( $link ) {
		$a = $link ? json_decode( (string) $link->answers, true ) : null;
		return is_array( $a ) ? $a : array();
	}

	/** Saved answers for a customer, RA first then LLC (RA wins for shared fields). @return array kind => answers */
	public static function answers_for( $customer_id ) {
		self::maybe_install();
		$out = array();
		foreach ( array_keys( self::kinds() ) as $kind ) {
			$link = self::link_for( $customer_id, $kind );
			if ( $link && self::answers( $link ) ) {
				$out[ $kind ] = self::answers( $link ); // includes autosaved answers not sent yet
			}
		}
		return $out;
	}

	/** Writes the mailing address to the Stripe customer's shipping and to the synced copy, so AJOps shows it now. */
	private static function save_mailing_address( $customer_id, array $a, $name ) {
		if ( 0 !== strpos( $customer_id, 'cus_' ) || '' === $a['mail_line1'] ) {
			return;
		}
		$settings = function_exists( 'ajforms_get_settings' ) ? ajforms_get_settings() : array();
		$key      = trim( (string) ( $settings['stripe_secret_key'] ?? '' ) );
		if ( '' === $key ) {
			return;
		}
		$response = wp_remote_post( 'https://api.stripe.com/v1/customers/' . rawurlencode( $customer_id ), array(
			'headers' => array( 'Authorization' => 'Bearer ' . $key ),
			'body'    => array(
				'shipping' => array(
					'name'    => '' !== $name ? $name : $a['signer_name'],
					'address' => array(
						'line1' => $a['mail_line1'], 'line2' => $a['mail_line2'], 'city' => $a['mail_city'],
						'state' => $a['mail_state'], 'postal_code' => $a['mail_zip'], 'country' => 'US',
					),
				),
			),
			'timeout' => 20,
		) );
		$decoded = is_wp_error( $response ) ? null : json_decode( wp_remote_retrieve_body( $response ), true );
		if ( ! is_array( $decoded ) || ! empty( $decoded['error'] ) || empty( $decoded['id'] ) ) {
			return; // staff still see the address in the onboarding answers
		}
		$kit   = AJCore_Extensions::rest_toolkit();
		$db    = self::db();
		$table = $kit['portal_table']( 'aj_portal_stripe_customers' );
		if ( $kit['table_exists']( $db, $table ) ) {
			$db->update( $table, array( 'raw_data' => wp_json_encode( $decoded ) ), array( 'stripe_customer_id' => $customer_id ) );
		}
	}

	// ── Email ───────────────────────────────────────────────────────────────────

	private static function admin() {
		if ( ! class_exists( 'AJForms_Admin' ) ) {
			return null;
		}
		$admin = AJForms_Admin::$instance ? AJForms_Admin::$instance : new AJForms_Admin();
		return method_exists( $admin, 'get_email_toolkit' ) ? $admin : null;
	}

	public static function add_templates( $templates ) {
		foreach ( array_keys( self::kinds() ) as $kind ) {
			$templates[ $kind . '_onboarding' ] = self::template( $kind );
		}
		return $templates;
	}

	private static function template( $kind ) {
		$key = 'wp_' . $kind . '_onboarding';
		$ra  = 'ra' === $kind;
		return array(
			'label'           => self::kinds()[ $kind ]['label'],
			'key'             => $key,
			'sender_key'      => $key,
			'brand_variants'  => false,
			'to'              => __( 'Email on the customer record.', 'ajcore-ra' ),
			'fixed'           => $ra
				? __( 'Sent from AJOps. Always has the Answer Questions button (private link, no login). Lines starting with "- " become the checklist. Tokens: {name}, {site_name}, {phone}.', 'ajcore-ra' )
				: __( 'Sent from AJOps. Always has the Choose Appointment Times button (private link, no login). Customers without Registered Agent service also get the "separate service" box. Lines starting with "- " become the checklist. Tokens: {name}, {site_name}, {phone}, {office}.', 'ajcore-ra' ),
			'default_subject' => $ra ? __( 'Registered agent setup: a few questions', 'ajcore-ra' ) : __( 'Schedule your LLC setup appointment', 'ajcore-ra' ),
			'default_heading' => $ra ? __( 'Let’s set up your registered agent service', 'ajcore-ra' ) : __( 'Let’s schedule your LLC setup appointment', 'ajcore-ra' ),
			'default_body'    => $ra
				? array(
					__( 'Hi {name},', 'ajcore-ra' ),
					__( 'Thank you for choosing {site_name}. Please answer a few questions so we can prepare your change of registered agent form. It takes about five minutes and no login is needed.', 'ajcore-ra' ),
					__( '- Your company’s exact name and NC Secretary of State ID, if it already exists', 'ajcore-ra' ),
					__( '- Your current registered agent and registered office address', 'ajcore-ra' ),
					__( '- Your mailing address', 'ajcore-ra' ),
					__( '- Whether you want us to file the form for you', 'ajcore-ra' ),
				)
				: array(
					__( 'Hi {name},', 'ajcore-ra' ),
					__( 'Thank you for choosing {site_name} to form your LLC. The next step is a short appointment to go over your filing. Use the button to send us up to three times that work for you, and we will contact you to confirm one. No login is needed.', 'ajcore-ra' ),
					__( 'We can meet by phone or in person at our office: {office}.', 'ajcore-ra' ),
					__( '- The name you want for the LLC, with two backups', 'ajcore-ra' ),
					__( '- The full name and mailing address of each member', 'ajcore-ra' ),
					__( '- Who will be the registered agent', 'ajcore-ra' ),
					__( '- The company’s mailing address', 'ajcore-ra' ),
				),
		);
	}

	private static function phone() {
		return class_exists( 'AJCore_RA_VO_Onboarding' ) ? AJCore_RA_VO_Onboarding::PHONE : '';
	}

	/** True when the customer has Registered Agent service: a subscription, a paid year that has not ended, or a local service. */
	private static function has_registered_agent( $customer_id ) {
		$admin = self::admin();
		if ( ! $admin ) {
			return false;
		}
		$counts = $admin->get_portal_core_subscription_product_counts(); // knows merged customers
		if ( in_array( $customer_id, array_map( 'strval', (array) ( $counts['registered_agent_subscription_customers'] ?? array() ) ), true ) ) {
			return true;
		}
		$services = $admin->api_get_ops_customer_services( $customer_id );
		$rows     = array_merge( (array) ( $services['subscriptions'] ?? array() ), (array) ( $services['one_time_services'] ?? array() ) );
		$kit      = AJCore_Extensions::rest_toolkit();
		$db       = self::db();
		$local    = $kit['portal_table']( 'aj_portal_local_services' );
		if ( $kit['table_exists']( $db, $local ) ) {
			$rows = array_merge( $rows, (array) $db->get_results( $db->prepare( "SELECT service_name, status, contract_end_date AS service_period_end FROM `{$local}` WHERE local_customer_id = %s", $customer_id ), ARRAY_A ) ); // phpcs:ignore WordPress.DB.PreparedSQL
		}
		foreach ( $rows as $row ) {
			if ( false === stripos( (string) ( $row['service_name'] ?? '' ), 'registered agent' ) || preg_match( '/cancel|expired|ended|refund|fail|void/i', (string) ( $row['status'] ?? '' ) ) ) {
				continue;
			}
			$start = strtotime( (string) ( $row['service_period_start'] ?? '' ) );
			$end   = strtotime( (string) ( $row['service_period_end'] ?? '' ) );
			// A one-time purchase can have the same start and end day: that is no real end date.
			if ( ! $end || $end < 0 || $end >= time() - DAY_IN_SECONDS || ( $start && $end - $start < DAY_IN_SECONDS ) ) {
				return true;
			}
		}
		return false;
	}

	private static function office() {
		return class_exists( 'AJCore_RA_VO_Onboarding' ) ? AJCore_RA_VO_Onboarding::OFFICE : '';
	}

	/** @return array|WP_Error Assembled email, not sent. */
	private static function build( $customer_id, $kind, $url ) {
		$admin = self::admin();
		if ( ! $admin ) {
			return new WP_Error( 'admin_unavailable', __( 'Admin handler not initialized.', 'ajcore-ra' ) );
		}
		$kit      = $admin->get_email_toolkit();
		$customer = $kit['customer']( $customer_id );
		if ( ! $customer ) {
			return new WP_Error( 'customer_not_found', __( 'Customer not found.', 'ajcore-ra' ) );
		}
		if ( ! is_email( (string) $customer->email ) ) {
			return new WP_Error( 'no_customer_email', __( 'This customer has no valid email address on file.', 'ajcore-ra' ) );
		}
		$key      = 'wp_' . $kind . '_onboarding';
		$settings = $kit['settings']();
		$template = self::template( $kind );
		$brand    = $kit['brand']( $customer_id, (string) $customer->email );
		$sender   = $kit['sender']( $settings, $key . '_from_email', $key . '_from_name' );
		if ( $kit['is_brand_variant']( $brand ) ) {
			$sender['from_name'] = $brand['site_name'];
		}
		$name   = '' !== trim( (string) $customer->name ) ? (string) $customer->name : (string) $customer->email;
		$tokens = array( '{name}' => $name, '{site_name}' => $brand['entity_name'], '{phone}' => self::phone(), '{office}' => self::office() );
		$subject = ! empty( $settings[ $key . '_subject' ] ) ? sanitize_text_field( (string) $settings[ $key . '_subject' ] ) : $template['default_subject'];
		$copy    = $kit['copy']( $settings, $key . '_heading', $key . '_body', $template['default_heading'], $template['default_body'], $tokens );
		$ra       = 'ra' === $kind;
		$help     = sprintf( __( 'Text us at %s.', 'ajcore-ra' ), self::phone() );
		$separate = ! $ra && ! self::has_registered_agent( $customer_id );
		$message  = $kit['render'](
			array_merge(
				array(
					'kicker'          => $brand['entity_name'],
					'heading'         => $copy['heading'],
					'paragraphs'      => $copy['paragraphs'],
					'info_box_label'  => $separate ? __( 'Registered Agent service is separate', 'ajcore-ra' ) : __( 'Questions?', 'ajcore-ra' ),
					'info_box_value'  => $separate
						? __( 'Your LLC Setup purchase does not include our Registered Agent service. North Carolina requires every LLC to have a registered agent with a street address in the state. You can add our service at https://ncllcagents.com/service/ or name someone else who qualifies.', 'ajcore-ra' ) . "\n\n" . __( 'Questions?', 'ajcore-ra' ) . ' ' . $help
						: $help,
					'info_box_layout' => 'stacked',
					'checklist_title' => $ra ? __( 'What we will ask', 'ajcore-ra' ) : __( 'What to have ready', 'ajcore-ra' ),
					'checklist_items' => $copy['checklist_items'],
					'cta_text'        => $ra ? __( 'Answer Questions', 'ajcore-ra' ) : __( 'Choose Appointment Times', 'ajcore-ra' ),
					'cta_url'         => $url,
					'fallback_note'   => __( 'If the button does not work, copy and paste this link into your browser:', 'ajcore-ra' ),
					'footer_note'     => __( 'This link is private to you. Please do not forward it.', 'ajcore-ra' ),
				),
				$kit['footer_parts']( $brand, __( 'You received this because you signed up with us.', 'ajcore-ra' ) )
			)
		);
		$headers = array( 'Content-Type: text/html; charset=UTF-8' );
		if ( is_email( $sender['from_email'] ) ) {
			$headers[] = 'From: ' . $sender['from_name'] . ' <' . $sender['from_email'] . '>';
			$headers[] = 'Reply-To: ' . $sender['from_email'];
		}
		return array(
			'to'         => (string) $customer->email,
			'subject'    => $kit['brand_subject']( strtr( $subject, $tokens ), $brand ),
			'message'    => $message,
			'headers'    => $headers,
			'from_email' => $sender['from_email'],
			'from_name'  => $sender['from_name'],
			'profile'    => isset( $sender['profile'] ) ? $sender['profile'] : '',
			'name'       => $name,
			'brand_name' => $brand['entity_name'],
		);
	}

	/** Preview for AJOps. Creates nothing. */
	public static function build_for_preview( $built, $customer_id, $kind ) {
		$kind = self::valid_kind( $kind );
		if ( '' === $kind ) {
			return new WP_Error( 'invalid_kind', __( 'Unknown onboarding type.', 'ajcore-ra' ) );
		}
		self::maybe_install();
		$link = self::link_for( $customer_id, $kind );
		return self::build( $customer_id, $kind, add_query_arg( self::PARAM, $link ? $link->token : 'preview', home_url( '/' ) ) );
	}

	/** @return true|WP_Error Sending again keeps the same link and answers. */
	public static function send( $result, $customer_id, $kind ) {
		$kind = self::valid_kind( $kind );
		if ( '' === $kind ) {
			return new WP_Error( 'invalid_kind', __( 'Unknown onboarding type.', 'ajcore-ra' ) );
		}
		self::maybe_install();
		$db   = self::db();
		$link = self::link_for( $customer_id, $kind );
		if ( ! $link ) {
			$db->insert( self::table(), array(
				'token'       => bin2hex( random_bytes( 20 ) ),
				'customer_id' => $customer_id,
				'kind'        => $kind,
				'site_url'    => home_url( '/' ),
				'created_at'  => gmdate( 'Y-m-d H:i:s' ),
			) );
			$link = self::link_for( $customer_id, $kind );
		}
		if ( ! $link ) {
			return new WP_Error( 'onboarding_link', __( 'The onboarding link could not be created.', 'ajcore-ra' ) );
		}
		$link->site_url = home_url( '/' );
		$built          = self::build( $customer_id, $kind, self::link_url( $link ) );
		if ( is_wp_error( $built ) ) {
			return $built;
		}
		$db->update( self::table(), array(
			'site_url'      => $link->site_url,
			'customer_name' => mb_substr( $built['name'], 0, 190 ),
			'brand_name'    => mb_substr( $built['brand_name'], 0, 190 ),
			'sent_at'       => gmdate( 'Y-m-d H:i:s' ),
		), array( 'id' => $link->id ) );
		$kit = self::admin()->get_email_toolkit();
		if ( ! $kit['send']( $built['to'], $built['subject'], $built['message'], $built['headers'], $built['from_email'], $built['from_name'], $built['profile'] ) ) {
			$db->update( self::table(), array( 'sent_at' => $link->sent_at ), array( 'id' => $link->id ) );
			return new WP_Error( 'onboarding_failed', __( 'The onboarding email could not be sent.', 'ajcore-ra' ) );
		}
		if ( 'llc' === $kind ) {
			self::mark_meeting_offered( $customer_id );
		}
		return true;
	}

	/** Moves the customer's paid LLC Setup requests from New / Welcome to Meeting Offered; later steps stay as they are. */
	private static function mark_meeting_offered( $customer_id ) {
		$admin = self::admin();
		$kit   = AJCore_Extensions::rest_toolkit();
		$db    = self::db();
		$table = $kit['portal_table']( 'aj_portal_service_requests' );
		if ( ! $admin || ! $kit['table_exists']( $db, $table ) ) {
			return;
		}
		$rows = $db->get_results( $db->prepare( "SELECT * FROM `{$table}` WHERE stripe_customer_id = %s AND status IN ('paid','completed','active') AND (service_status IS NULL OR service_status IN ('','new','welcome'))", $customer_id ) ); // phpcs:ignore WordPress.DB.PreparedSQL
		foreach ( (array) $rows as $row ) {
			// Only the LLC Setup workflow has this step.
			if ( isset( $admin->get_service_request_service_status_options_for_ops( $row )['meeting_offered'] ) ) {
				$admin->update_service_request_from_ops( (int) $row->id, array( 'service_status' => 'meeting_offered', 'note' => __( 'LLC Setup Appointment email sent.', 'ajcore-ra' ) ) );
			}
		}
	}

	private static function notify_staff( $link, array $a ) {
		$contact = ajcore_ra_business_contact( array() );
		$to      = sanitize_email( (string) apply_filters( 'ajcore_ra_onboarding_notify', isset( $contact['email'] ) ? $contact['email'] : get_option( 'admin_email' ) ) );
		if ( ! is_email( $to ) ) {
			return;
		}
		$label = self::kinds()[ $link->kind ]['label'];
		$lines = array();
		foreach ( self::summary( $a, $link->kind ) as $row ) {
			$lines[] = $row['label'] . ': ' . $row['value'];
		}
		if ( 'us' === ( $a['filing'] ?? '' ) ) {
			$lines[] = 'ACTION: wants us to file. Invoice the filing fee.';
		}
		wp_mail( $to, $label . ': ' . $link->customer_name, $link->customer_name . ' answered the ' . strtolower( $label ) . " questions.\n\n" . implode( "\n", $lines ) . "\n\nSee the customer in AJOps.\nCustomer ID: " . $link->customer_id );
	}

	/** Answers as label/value rows, for staff (AJOps panel and the staff email). */
	public static function summary( array $a, $kind ) {
		$c    = self::choices();
		$pick = static function ( $list, $key ) use ( $a, $c ) {
			$value = (string) ( $a[ $key ] ?? '' );
			return isset( $c[ $list ][ $value ] ) ? $c[ $list ][ $value ] : '';
		};
		$rows = array();
		$add  = static function ( $label, $value ) use ( &$rows ) {
			if ( '' !== trim( (string) $value ) ) {
				$rows[] = array( 'label' => $label, 'value' => (string) $value );
			}
		};
		if ( 'ra' === $kind ) {
			$add( 'Situation', $pick( 'forming', 'forming' ) );
			$add( 'Company', $a['company_name'] ?? '' );
			$add( 'Entity type', $pick( 'entity_type', 'entity_type' ) );
			$add( 'NC SOS ID', $a['sos_id'] ?? '' );
			$add( 'Current agent', $a['current_agent'] ?? '' );
			$add( 'Current registered office', self::current_office( $a ) );
			$add( 'Filing', $pick( 'filing', 'filing' ) );
		} else {
			$times = array_filter( array_map( static function ( $key ) use ( $a ) {
				return self::time_text( $a[ $key ] ?? '' );
			}, array_keys( self::time_fields() ) ) );
			$add( 'Appointment times', implode( ' · ', $times ) );
			$add( 'Meeting', $pick( 'meet', 'meet' ) );
			$add( 'LLC name', $a['name1'] ?? '' );
			$add( 'Backup names', implode( ' · ', array_filter( array( $a['name2'] ?? '', $a['name3'] ?? '' ) ) ) );
			$add( 'Management', $pick( 'management', 'management' ) );
			$add( 'Purpose', $a['purpose'] ?? '' );
		}
		$members = array();
		foreach ( (array) ( $a['members'] ?? array() ) as $m ) {
			$members[] = $m['name'] . ( '' !== $m['address'] ? ' (' . $m['address'] . ')' : '' );
		}
		$add( 'Members (' . count( $members ) . ')', implode( '; ', $members ) );
		if ( 'llc' === $kind ) {
			$add( 'Business email', $a['business_email'] ?? '' );
			$add( 'Business phone', $a['business_phone'] ?? '' );
		}
		$add( 'Signer', trim( ( $a['signer_name'] ?? '' ) . ( ! empty( $a['title'] ) ? ', ' . $a['title'] : '' ) ) );
		$add( 'Phone', $a['signer_phone'] ?? '' );
		$add( 'Mailing address', self::mailing( $a ) );
		$add( 'Notes', $a['notes'] ?? '' );
		return $rows;
	}

	private static function current_office( array $a ) {
		$csz = trim( ( $a['cur_city'] ?? '' ) . ( ! empty( $a['cur_city'] ) ? ', NC ' : '' ) . ( $a['cur_zip'] ?? '' ) );
		return implode( ', ', array_filter( array( $a['cur_street'] ?? '', $csz, ! empty( $a['cur_county'] ) ? $a['cur_county'] . ' County' : '' ) ) );
	}

	private static function mailing( array $a ) {
		$csz = trim( ( $a['mail_city'] ?? '' ) . ( ! empty( $a['mail_city'] ) && ! empty( $a['mail_state'] ) ? ', ' : '' ) . ( $a['mail_state'] ?? '' ) . ' ' . ( $a['mail_zip'] ?? '' ) );
		return implode( ', ', array_filter( array( $a['mail_line1'] ?? '', $a['mail_line2'] ?? '', $csz ) ) );
	}

	// ── E-Sign merge fields ─────────────────────────────────────────────────────

	/** Tokens offered in the template editor: token => label. */
	public static function merge_field_catalog() {
		$c = array(
			'onboarding.company_name'   => 'Onboarding — company name',
			'onboarding.entity_type'    => 'Onboarding — entity type',
			'onboarding.sos_id'         => 'Onboarding — NC SOS ID',
			'onboarding.current_agent'  => 'Onboarding — current registered agent',
			'onboarding.current_office' => 'Onboarding — current registered office (full)',
			'onboarding.current_office.street' => 'Onboarding — current office street',
			'onboarding.current_office.city'   => 'Onboarding — current office city',
			'onboarding.current_office.zip'    => 'Onboarding — current office ZIP',
			'onboarding.current_office.county' => 'Onboarding — current office county',
			'onboarding.signer.name'    => 'Onboarding — signer name',
			'onboarding.signer.title'   => 'Onboarding — signer title',
			'onboarding.signer.phone'   => 'Onboarding — signer phone',
			'onboarding.mailing'        => 'Onboarding — mailing address (full)',
			'onboarding.mailing.line1'  => 'Onboarding — mailing street',
			'onboarding.mailing.line2'  => 'Onboarding — mailing street line 2',
			'onboarding.mailing.city'   => 'Onboarding — mailing city',
			'onboarding.mailing.state'  => 'Onboarding — mailing state',
			'onboarding.mailing.zip'    => 'Onboarding — mailing ZIP',
			'onboarding.mailing.csz'    => 'Onboarding — mailing city, state ZIP',
			'onboarding.filing'         => 'Onboarding — filing method',
			'onboarding.llc.name'       => 'Onboarding — LLC name (first choice)',
			'onboarding.llc.name2'      => 'Onboarding — LLC backup name 1',
			'onboarding.llc.name3'      => 'Onboarding — LLC backup name 2',
			'onboarding.llc.management' => 'Onboarding — LLC management',
			'onboarding.llc.purpose'    => 'Onboarding — LLC purpose',
			'onboarding.llc.members'    => 'Onboarding — member names (list)',
			'onboarding.llc.members_count' => 'Onboarding — member count',
		);
		for ( $i = 1; $i <= 4; $i++ ) {
			$c[ 'onboarding.llc.member' . $i . '.name' ]    = 'Onboarding — member ' . $i . ' name';
			$c[ 'onboarding.llc.member' . $i . '.address' ] = 'Onboarding — member ' . $i . ' mailing address';
		}
		return $c;
	}

	/** Values for those tokens for one customer (blank when not answered). */
	public static function merge_values( $customer_id ) {
		$v   = array_fill_keys( array_keys( self::merge_field_catalog() ), '' );
		$all = '' !== (string) $customer_id ? self::answers_for( (string) $customer_id ) : array();
		if ( ! $all ) {
			return $v;
		}
		// RA answers win for shared fields (signer, mailing); LLC answers fill the rest.
		$a   = array_merge( $all['llc'] ?? array(), array_filter( $all['ra'] ?? array(), static function ( $x ) { return '' !== $x && array() !== $x; } ) );
		$llc = $all['llc'] ?? array();
		$c   = self::choices();
		$v['onboarding.company_name']   = (string) ( ( $a['company_name'] ?? '' ) ?: ( $llc['name1'] ?? '' ) );
		$v['onboarding.entity_type']    = (string) ( $a['entity_type'] ?? '' );
		$v['onboarding.sos_id']         = (string) ( $a['sos_id'] ?? '' );
		$v['onboarding.current_agent']  = (string) ( $a['current_agent'] ?? '' );
		$v['onboarding.current_office'] = self::current_office( $a );
		$v['onboarding.current_office.street'] = (string) ( $a['cur_street'] ?? '' );
		$v['onboarding.current_office.city']   = (string) ( $a['cur_city'] ?? '' );
		$v['onboarding.current_office.zip']    = (string) ( $a['cur_zip'] ?? '' );
		$v['onboarding.current_office.county'] = (string) ( $a['cur_county'] ?? '' );
		$v['onboarding.signer.name']    = (string) ( $a['signer_name'] ?? '' );
		$v['onboarding.signer.title']   = (string) ( $a['title'] ?? '' );
		$v['onboarding.signer.phone']   = (string) ( $a['signer_phone'] ?? '' );
		$v['onboarding.mailing']        = self::mailing( $a );
		$v['onboarding.mailing.line1']  = (string) ( $a['mail_line1'] ?? '' );
		$v['onboarding.mailing.line2']  = (string) ( $a['mail_line2'] ?? '' );
		$v['onboarding.mailing.city']   = (string) ( $a['mail_city'] ?? '' );
		$v['onboarding.mailing.state']  = (string) ( $a['mail_state'] ?? '' );
		$v['onboarding.mailing.zip']    = (string) ( $a['mail_zip'] ?? '' );
		$v['onboarding.mailing.csz']    = trim( $v['onboarding.mailing.city'] . ( '' !== $v['onboarding.mailing.state'] ? ', ' . $v['onboarding.mailing.state'] : '' ) . ' ' . $v['onboarding.mailing.zip'] );
		$v['onboarding.filing']         = (string) ( $c['filing'][ $a['filing'] ?? '' ] ?? '' );
		$v['onboarding.llc.name']       = (string) ( $llc['name1'] ?? '' );
		$v['onboarding.llc.name2']      = (string) ( $llc['name2'] ?? '' );
		$v['onboarding.llc.name3']      = (string) ( $llc['name3'] ?? '' );
		$v['onboarding.llc.management'] = (string) ( $c['management'][ $llc['management'] ?? '' ] ?? '' );
		$v['onboarding.llc.purpose']    = (string) ( $llc['purpose'] ?? '' );
		$members                        = (array) ( ( $all['ra']['members'] ?? array() ) ?: ( $llc['members'] ?? array() ) );
		$v['onboarding.llc.members']    = implode( ', ', array_column( $members, 'name' ) );
		$v['onboarding.llc.members_count'] = $members ? (string) count( $members ) : '';
		foreach ( array_slice( $members, 0, 4 ) as $i => $m ) {
			$v[ 'onboarding.llc.member' . ( $i + 1 ) . '.name' ]    = (string) $m['name'];
			$v[ 'onboarding.llc.member' . ( $i + 1 ) . '.address' ] = (string) $m['address'];
		}
		return $v;
	}

	// ── REST (AJOps panel) ──────────────────────────────────────────────────────

	public static function catalog( $catalog ) {
		$catalog[] = array( 'surface' => 'OPS', 'method' => 'GET', 'path' => '/ops/onboarding/{customer_id}', 'auth' => 'Admin', 'purpose' => 'Registered Agent / LLC Setup onboarding links for one customer: sent, answered, answers as label/value rows.', 'app' => 'OPS customer view' );
		return $catalog;
	}

	public static function register_routes() {
		register_rest_route( AJCore_Extensions::rest_namespace(), '/ops/onboarding/(?P<customer_id>[A-Za-z0-9_\-]+)', array(
			'methods'             => WP_REST_Server::READABLE,
			'callback'            => array( __CLASS__, 'rest_get' ),
			'permission_callback' => array( 'AJCore_Extensions', 'can_manage_ops' ),
		) );
	}

	public static function rest_get( WP_REST_Request $request ) {
		self::maybe_install();
		$customer_id = sanitize_text_field( (string) $request->get_param( 'customer_id' ) );
		$out         = array();
		foreach ( self::kinds() as $kind => $def ) {
			$link = self::link_for( $customer_id, $kind );
			if ( ! $link ) {
				continue;
			}
			$a     = self::answers( $link );
			$out[] = array(
				'kind'         => $kind,
				'label'        => $def['label'],
				'sent_at'      => $link->sent_at ? gmdate( 'c', strtotime( $link->sent_at . ' UTC' ) ) : '',
				'submitted_at' => $link->submitted_at ? gmdate( 'c', strtotime( $link->submitted_at . ' UTC' ) ) : '',
				'filing'       => (string) ( $a['filing'] ?? '' ),
				// Autosaved answers show too (draft = typed but "Send answers" not pressed yet).
				'draft'        => ! $link->submitted_at && $a,
				'rows'         => $a ? self::summary( $a, $kind ) : array(),
			);
		}
		return rest_ensure_response( array( 'onboarding' => $out ) );
	}

	// ── Public page ─────────────────────────────────────────────────────────────

	public static function maybe_render() {
		// phpcs:disable WordPress.Security.NonceVerification -- no login: the unguessable token is the credential.
		if ( ! isset( $_GET[ self::PARAM ] ) || ! is_string( $_GET[ self::PARAM ] ) ) {
			return;
		}
		if ( function_exists( 'ajcore_is_stripe_sync_owner' ) && ! ajcore_is_stripe_sync_owner() ) {
			return; // not the Master: AJCore_Page_Relay answers with the Master's page
		}
		self::maybe_install();
		self::page_headers();
		$token = sanitize_key( wp_unslash( $_GET[ self::PARAM ] ) );
		$db    = self::db();
		$link  = 40 === strlen( $token ) ? $db->get_row( $db->prepare( 'SELECT * FROM `' . self::table() . '` WHERE token = %s AND sent_at IS NOT NULL', $token ) ) : null; // phpcs:ignore WordPress.DB.PreparedSQL
		if ( ! $link || ! self::valid_kind( $link->kind ) || strtotime( $link->sent_at . ' UTC' ) < time() - self::LINK_DAYS * DAY_IN_SECONDS ) {
			status_header( 404 );
			self::render_shell( 'Setup', '<div class="card"><h1>This link is no longer active</h1><p>Text us at ' . self::phone_link() . ' and we will send you a new one.</p></div>' );
			exit;
		}
		$error   = '';
		$answers = self::answers( $link );
		if ( 'POST' === ( $_SERVER['REQUEST_METHOD'] ?? '' ) ) {
			$posted  = wp_unslash( $_POST );
			$posted  = is_array( $posted ) ? $posted : array();
			$answers = self::clean_answers( $posted, $link->kind );
			if ( ! empty( $posted['autosave'] ) ) {
				// Typing in progress: keep what is there, no checks, no email, no Stripe. Plain 200 so a relay passes it on.
				$db->update( self::table(), array( 'answers' => wp_json_encode( $answers ) ), array( 'id' => $link->id ) );
				echo 'saved';
				exit;
			}
			$error   = self::validate( $answers, $link->kind );
			if ( '' === $error ) {
				$db->update( self::table(), array( 'answers' => wp_json_encode( $answers ), 'submitted_at' => gmdate( 'Y-m-d H:i:s' ) ), array( 'id' => $link->id ) );
				self::save_mailing_address( $link->customer_id, $answers, (string) ( $answers['company_name'] ?: $link->customer_name ) );
				self::notify_staff( $link, $answers );
				wp_redirect( add_query_arg( 'saved', '1', self::link_url( $link ) ), 303 ); // phpcs:ignore WordPress.Security.SafeRedirect -- our own link, maybe on the relay site
				exit;
			}
		}
		self::render_page( $link, $answers, $error, isset( $_GET['saved'] ) );
		// phpcs:enable
		exit;
	}

	private static function page_headers() {
		if ( ! defined( 'DONOTCACHEPAGE' ) ) {
			define( 'DONOTCACHEPAGE', true );
		}
		do_action( 'litespeed_control_set_nocache', 'private onboarding link' );
		nocache_headers();
		status_header( 200 );
		header( 'Content-Type: text/html; charset=UTF-8' );
		header( 'X-Robots-Tag: noindex, nofollow' );
		header( 'Referrer-Policy: no-referrer' );
		header( 'X-Frame-Options: DENY' );
		header( 'X-AJCore-Page: 1' );
	}

	private static function phone_link() {
		return '<a href="sms:+1' . esc_attr( preg_replace( '/\D/', '', self::phone() ) ) . '">' . esc_html( self::phone() ) . '</a>';
	}

	private static function input( $name, $label, array $a, $attrs = '' ) {
		return '<label class="field">' . esc_html( $label ) . '<input type="text" name="' . esc_attr( $name ) . '" value="' . esc_attr( (string) ( $a[ $name ] ?? '' ) ) . '" ' . $attrs . '></label>';
	}

	private static function radios( $name, array $a, $required = false ) {
		$html = '';
		foreach ( self::choices()[ $name ] as $value => $label ) {
			$html .= '<label class="choice"><input type="radio" name="' . esc_attr( $name ) . '" value="' . esc_attr( $value ) . '"' . checked( (string) ( $a[ $name ] ?? '' ), $value, false ) . ( $required ? ' required' : '' ) . '><span>' . esc_html( $label ) . '</span></label>';
		}
		return $html;
	}

	private static function select( $name, $label, array $a ) {
		$html = '<label class="field">' . esc_html( $label ) . '<select name="' . esc_attr( $name ) . '"><option value="">Choose one</option>';
		foreach ( self::choices()[ $name ] as $value => $text ) {
			$html .= '<option value="' . esc_attr( $value ) . '"' . selected( (string) ( $a[ $name ] ?? '' ), $value, false ) . '>' . esc_html( $text ) . '</option>';
		}
		return $html . '</select></label>';
	}

	private static function render_page( $link, array $a, $error, $saved ) {
		$ra      = 'ra' === $link->kind;
		$title   = self::kinds()[ $link->kind ]['title'];
		$members = (array) ( $a['members'] ?? array() );
		$count   = max( 1, min( self::MAX_MEMBERS, count( $members ) ) );
		$step    = 0;
		$h2      = static function ( $text, $show = '' ) use ( &$step ) {
			// Numbered in page order; sections that hide (existing entity only) get their number from the script.
			return '<h2' . ( $show ? ' data-num' : '' ) . '>' . ( $show ? '' : ( ++$step ) . '. ' ) . esc_html( $text ) . '</h2>';
		};
		if ( $link->submitted_at ) {
			$status = 'Sent ' . wp_date( 'M j, Y', strtotime( $link->submitted_at . ' UTC' ) ) . '. You can still change your answers and send them again.';
		} elseif ( $a ) {
			$status = 'Your answers so far are saved. Press Send answers when you are done.';
		} else {
			$status = 'Your answers save automatically, so you can stop and come back to this link later.';
		}
		ob_start();
		?>
		<div class="card">
			<p class="brand"><?php echo esc_html( $link->brand_name ); ?></p>
			<h1><?php echo esc_html( $title ); ?></h1>
			<p><?php echo esc_html( $link->customer_name ); ?>, <?php echo $ra ? 'these answers let us prepare your North Carolina registered agent paperwork.' : 'send us up to three times that work for you and we will contact you to confirm one. We also need your name and mobile phone. Answer what you can of the rest and we will go over it at your appointment.'; ?></p>
			<?php if ( $saved && '' === $error ) : ?><p class="ok" role="status"><?php echo $ra ? 'Thank you, we got your answers. We will contact you if anything is missing.' : 'Thank you, we got your times. We will contact you to confirm your appointment.'; ?></p><?php endif; ?>
			<?php if ( '' !== $error ) : ?><p class="error" role="alert"><?php echo esc_html( $error ); ?></p><?php endif; ?>
			<p class="status"><span id="saved-state"><?php echo esc_html( $status ); ?></span></p>
			<p class="help"><b>Questions?</b> Text us at <?php echo self::phone_link(); // phpcs:ignore WordPress.Security.EscapeOutput ?>.</p>
		</div>
		<form method="post" action="<?php echo esc_url( self::link_url( $link ) ); ?>">
			<?php if ( $ra ) : ?>
				<section class="card">
					<?php echo $h2( 'Existing or new entity?' ); // phpcs:ignore WordPress.Security.EscapeOutput ?>
					<?php echo self::radios( 'forming', $a, true ); // phpcs:ignore WordPress.Security.EscapeOutput ?>
				</section>
				<section class="card">
					<?php echo $h2( 'Entity name' ); // phpcs:ignore WordPress.Security.EscapeOutput ?>
					<?php echo self::input( 'company_name', 'Name, exactly as filed (or as you will file it)', $a, 'required' ); // phpcs:ignore WordPress.Security.EscapeOutput ?>
					<?php echo self::select( 'entity_type', 'Type', $a ); // phpcs:ignore WordPress.Security.EscapeOutput ?>
				</section>
			<?php else : ?>
				<section class="card">
					<?php echo $h2( 'Appointment times' ); // phpcs:ignore WordPress.Security.EscapeOutput ?>
					<p class="hint">Eastern time. Your appointment is set once we confirm it with you.</p>
					<?php foreach ( self::time_fields() as $key => $label ) : ?>
						<label class="field"><?php echo esc_html( $label ); ?><input type="datetime-local" name="<?php echo esc_attr( $key ); ?>" value="<?php echo esc_attr( (string) ( $a[ $key ] ?? '' ) ); ?>"<?php echo 'appt1' === $key ? ' required' : ''; ?>></label>
					<?php endforeach; ?>
					<?php echo self::radios( 'meet', $a, true ); // phpcs:ignore WordPress.Security.EscapeOutput ?>
				</section>
				<section class="card">
					<?php echo $h2( 'LLC name' ); // phpcs:ignore WordPress.Security.EscapeOutput ?>
					<p class="hint">It must end with LLC, L.L.C. or Limited Liability Company. We check that it is available before filing.</p>
					<?php echo self::input( 'name1', 'First choice', $a ); // phpcs:ignore WordPress.Security.EscapeOutput ?>
					<?php echo self::input( 'name2', 'Backup 1', $a ); // phpcs:ignore WordPress.Security.EscapeOutput ?>
					<?php echo self::input( 'name3', 'Backup 2', $a ); // phpcs:ignore WordPress.Security.EscapeOutput ?>
					<?php echo self::input( 'purpose', 'What the business does (optional)', $a ); // phpcs:ignore WordPress.Security.EscapeOutput ?>
				</section>
			<?php endif; ?>
			<section class="card">
				<?php echo $h2( 'Members' ); // phpcs:ignore WordPress.Security.EscapeOutput ?>
				<label class="field">How many members?
					<select name="members_count" id="members_count">
						<?php for ( $i = 1; $i <= self::MAX_MEMBERS; $i++ ) : ?><option value="<?php echo (int) $i; ?>" <?php selected( $count, $i ); ?>><?php echo (int) $i; ?></option><?php endfor; ?>
					</select>
				</label>
				<?php for ( $i = 0; $i < self::MAX_MEMBERS; $i++ ) : ?>
					<div class="member" data-member="<?php echo (int) $i; ?>">
						<label class="field">Member <?php echo (int) ( $i + 1 ); ?> full name<input type="text" name="member_name[]" value="<?php echo esc_attr( $members[ $i ]['name'] ?? '' ); ?>"></label>
						<label class="field">Mailing address<input type="text" name="member_address[]" value="<?php echo esc_attr( $members[ $i ]['address'] ?? '' ); ?>" placeholder="Street, city, state ZIP"></label>
					</div>
				<?php endfor; ?>
				<?php if ( ! $ra ) : ?>
					<?php echo self::radios( 'management', $a ); // phpcs:ignore WordPress.Security.EscapeOutput ?>
					<div class="row">
						<?php echo self::input( 'business_email', 'Business email (optional)', $a, 'inputmode="email"' ); // phpcs:ignore WordPress.Security.EscapeOutput ?>
						<?php echo self::input( 'business_phone', 'Business phone (optional)', $a, 'inputmode="tel"' ); // phpcs:ignore WordPress.Security.EscapeOutput ?>
					</div>
				<?php endif; ?>
			</section>
			<?php if ( $ra ) : ?>
				<section class="card" data-show="existing">
					<?php echo $h2( 'Current registered agent', 'existing' ); // phpcs:ignore WordPress.Security.EscapeOutput ?>
					<p class="hint">Find these on the entity’s page at sosnc.gov (Search → Business Registration).</p>
					<?php echo self::input( 'sos_id', 'NC Secretary of State ID', $a, 'inputmode="numeric"' ); // phpcs:ignore WordPress.Security.EscapeOutput ?>
					<?php echo self::input( 'current_agent', 'Current registered agent', $a ); // phpcs:ignore WordPress.Security.EscapeOutput ?>
					<?php echo self::input( 'cur_street', 'Current registered office street address', $a ); // phpcs:ignore WordPress.Security.EscapeOutput ?>
					<div class="row">
						<?php echo self::input( 'cur_city', 'City', $a ); // phpcs:ignore WordPress.Security.EscapeOutput ?>
						<?php echo self::input( 'cur_zip', 'ZIP', $a, 'inputmode="numeric"' ); // phpcs:ignore WordPress.Security.EscapeOutput ?>
						<?php echo self::input( 'cur_county', 'County', $a ); // phpcs:ignore WordPress.Security.EscapeOutput ?>
					</div>
				</section>
			<?php endif; ?>
			<section class="card">
				<?php echo $h2( $ra ? 'Who signs' : 'Your contact details', 'num' ); // phpcs:ignore WordPress.Security.EscapeOutput ?>
				<div class="row">
					<?php echo self::input( 'signer_name', 'Your full name', $a, 'required' ); // phpcs:ignore WordPress.Security.EscapeOutput ?>
					<?php echo self::select( 'title', 'Your title', $a ); // phpcs:ignore WordPress.Security.EscapeOutput ?>
				</div>
				<?php echo self::input( 'signer_phone', 'Mobile phone', $a, ( $ra ? '' : 'required ' ) . 'inputmode="tel"' ); // phpcs:ignore WordPress.Security.EscapeOutput ?>
			</section>
			<section class="card">
				<?php echo $h2( 'Company mailing address', 'num' ); // phpcs:ignore WordPress.Security.EscapeOutput ?>
				<p class="hint">Where the company receives mail. It can be different from the registered office.</p>
				<?php echo self::input( 'mail_line1', 'Street address', $a, ( $ra ? 'required ' : '' ) . 'autocomplete="address-line1"' ); // phpcs:ignore WordPress.Security.EscapeOutput ?>
				<?php echo self::input( 'mail_line2', 'Suite, unit or PMB (optional)', $a, 'autocomplete="address-line2"' ); // phpcs:ignore WordPress.Security.EscapeOutput ?>
				<div class="row">
					<?php echo self::input( 'mail_city', 'City', $a, ( $ra ? 'required ' : '' ) . 'autocomplete="address-level2"' ); // phpcs:ignore WordPress.Security.EscapeOutput ?>
					<?php echo self::input( 'mail_state', 'State', $a, 'maxlength="2" autocomplete="address-level1"' ); // phpcs:ignore WordPress.Security.EscapeOutput ?>
					<?php echo self::input( 'mail_zip', 'ZIP', $a, ( $ra ? 'required ' : '' ) . 'inputmode="numeric" autocomplete="postal-code"' ); // phpcs:ignore WordPress.Security.EscapeOutput ?>
				</div>
			</section>
			<?php if ( $ra ) : ?>
				<section class="card" data-show="existing">
					<?php echo $h2( 'Filing the change form', 'existing' ); // phpcs:ignore WordPress.Security.EscapeOutput ?>
					<p class="hint">We prepare the form and both of us sign it electronically. Then it has to be filed with the NC Secretary of State.</p>
					<?php echo self::radios( 'filing', $a ); // phpcs:ignore WordPress.Security.EscapeOutput ?>
				</section>
			<?php endif; ?>
			<section class="card">
				<label class="field">Anything else we should know? (optional)<textarea name="notes" rows="3"><?php echo esc_textarea( (string) ( $a['notes'] ?? '' ) ); ?></textarea></label>
			</section>
			<button>Send answers</button>
		</form>
		<script>
		(function () {
			var form = document.querySelector('form'), button = form.querySelector('button'), state = document.getElementById('saved-state');
			var sent = false, timer = null, dirty = false;
			function forming() { var r = form.querySelector('input[name=forming]:checked'); return r ? r.value : ''; }
			function sync() {
				var f = forming();
				form.querySelectorAll('[data-show]').forEach(function (el) { el.hidden = el.getAttribute('data-show') !== f; });
				var count = form.querySelector('#members_count');
				form.querySelectorAll('[data-member]').forEach(function (el) { el.hidden = +el.getAttribute('data-member') >= +count.value; });
				// Number the visible sections after the fixed ones.
				var n = form.querySelectorAll('h2:not([data-num])').length;
				form.querySelectorAll('h2[data-num]').forEach(function (h) {
					if (h.closest('[hidden]')) return;
					h.textContent = (++n) + '. ' + h.textContent.replace(/^\d+\.\s*/, '');
				});
			}
			function payload() {
				var data = new FormData(form);
				// Members beyond the chosen count are not kept.
				var keep = +form.querySelector('#members_count').value;
				['member_name[]', 'member_address[]'].forEach(function (key) {
					var all = data.getAll(key).slice(0, keep); data.delete(key); all.forEach(function (v) { data.append(key, v); });
				});
				return data;
			}
			function autosave() {
				timer = null; if (!dirty || sent) return; dirty = false;
				var data = payload(); data.append('autosave', '1');
				state.textContent = 'Saving…';
				fetch(form.action, { method: 'POST', body: data, credentials: 'same-origin' })
					.then(function (r) { state.textContent = r.ok ? 'Saved. You can come back to this link any time.' : 'Not saved yet. Check your connection.'; if (!r.ok) dirty = true; })
					.catch(function () { state.textContent = 'Not saved yet. Check your connection.'; dirty = true; });
			}
			function changed() { dirty = true; clearTimeout(timer); timer = setTimeout(autosave, 1200); }
			form.addEventListener('input', changed);
			form.addEventListener('change', function () { sync(); changed(); });
			document.addEventListener('visibilitychange', function () { if (document.visibilityState === 'hidden' && dirty) autosave(); });
			sync();
			form.addEventListener('submit', function (event) {
				if (sent) { event.preventDefault(); return; }
				clearTimeout(timer);
				var keep = +form.querySelector('#members_count').value;
				form.querySelectorAll('[data-member]').forEach(function (el) { if (+el.getAttribute('data-member') >= keep) el.querySelectorAll('input').forEach(function (i) { i.value = ''; }); });
				// Hidden sections stay out of the browser's required checks.
				form.querySelectorAll('[hidden] [required]').forEach(function (i) { i.required = false; });
				sent = true; button.textContent = 'Sending…';
			});
			window.addEventListener('pageshow', function () { sent = false; button.textContent = 'Send answers'; });
		})();
		</script>
		<?php
		self::render_shell( $title, ob_get_clean() );
	}

	private static function render_shell( $title, $html ) {
		?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="robots" content="noindex, nofollow">
<title><?php echo esc_html( $title ); ?></title>
<style>
*{box-sizing:border-box}
body{margin:0;background:#f3f4f6;color:#1f2937;font:16px/1.5 system-ui,-apple-system,"Segoe UI",sans-serif}
main{max-width:720px;margin:0 auto;padding:16px}
.card{background:#fff;border:1px solid #e5e7eb;border-radius:10px;padding:18px;margin-bottom:16px}
[hidden]{display:none!important}
h1{font-size:24px;line-height:1.3;margin:0 0 8px}h2{font-size:18px;margin:0 0 10px}p{margin:0 0 12px}a{color:#1d4ed8}
.status{font-size:14px;color:#374151;margin:0 0 12px}
.brand{font-size:14px;font-weight:600;color:#4b5563;margin:0 0 4px}.hint{font-size:15px;color:#4b5563}
.help{margin:0;padding:10px 12px;background:#eff6ff;border-radius:8px}
.ok{background:#dcfce7;color:#166534;padding:10px 12px;border-radius:8px}.error{background:#fee2e2;color:#991b1b;padding:10px 12px;border-radius:8px}
.choice{display:flex;gap:10px;align-items:flex-start;padding:12px;margin-bottom:10px;border:1px solid #d1d5db;border-radius:8px;cursor:pointer}.choice input{margin-top:5px}
.field{display:block;font-weight:600;font-size:15px;margin-bottom:12px}
.row{display:grid;grid-template-columns:repeat(auto-fit,minmax(150px,1fr));gap:0 12px}
.member{padding-top:4px;border-top:1px dashed #e5e7eb}
input[type=text],input[type=datetime-local],select,textarea{display:block;width:100%;margin-top:4px;padding:10px;font:inherit;font-weight:400;border:1px solid #9ca3af;border-radius:8px;background:#fff}
button{width:100%;min-height:50px;font:inherit;font-weight:600;border:0;border-radius:8px;background:#15803d;color:#fff;cursor:pointer}
</style>
</head>
<body><main><?php echo $html; // phpcs:ignore WordPress.Security.EscapeOutput -- built and escaped above ?></main></body>
</html>
		<?php
	}
}
