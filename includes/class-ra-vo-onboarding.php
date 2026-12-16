<?php
/**
 * Virtual Office onboarding: one private link per customer, no login (same idea as the vendor work-order link).
 *
 * AJOps → customer → Onboard Virtual Office emails the link. On the page the customer uploads a photo ID, a proof of
 * address and the signed USPS Form 1583, or says they will sign the form at the office (no notary needed then).
 *
 *  - Uploads become normal customer Files (ID Proof / Address Proof / USPS Form 1583) and are linked on the Mailbox / VO
 *    Profile. Form 1583 becomes "Received"; staff check it and set "Notarized / complete" themselves.
 *  - The email is sent by the customer's own site, so the link carries that site's domain. Links live in the portal DB;
 *    the page and the files are always handled by the Master (AJOps reads Files there), reached from the other sites
 *    through AJCore_Page_Relay.
 *  - Opening the link never changes anything (mail scanners open links): only submitting the form does.
 */

if ( ! defined( 'WPINC' ) ) {
	die;
}

class AJCore_RA_VO_Onboarding {

	const DB_VERSION = '1';
	const PARAM      = 'ajra_vo';
	const FORM_URL   = 'https://about.usps.com/forms/ps1583.pdf';
	const PHONE      = '704-307-2135';
	const OFFICE     = '1914 J N Pease Pl., Charlotte, NC 28262';
	const LINK_DAYS  = 90;       // since the last email
	const MAX_FILES  = 4;        // per document (front, back, extra pages)
	const DAILY_CAP  = 30;       // files per link per day
	const MAX_BYTES  = 15728640; // 15 MB each

	public static function init() {
		add_action( 'template_redirect', array( __CLASS__, 'maybe_render' ), 0 );
		add_filter( 'ajcore_relay_routes', array( __CLASS__, 'relay_route' ) );
		add_filter( 'ajcore_vo_onboarding_build', array( __CLASS__, 'build_for_preview' ), 10, 2 );
		add_filter( 'ajcore_vo_onboarding_send', array( __CLASS__, 'send' ), 10, 2 );
		add_filter( 'ajcore_additional_branded_email_templates', array( __CLASS__, 'add_templates' ) );
		// Saved overrides must survive AJCore's settings save on requests where the template isn't listed.
		add_filter( 'ajcore_preserved_setting_prefixes', array( __CLASS__, 'preserved_prefixes' ) );
	}

	public static function relay_route( $routes ) {
		$routes[ self::PARAM ] = array( 'saved' );
		return $routes;
	}

	public static function preserved_prefixes( $prefixes ) {
		$prefixes[] = 'wp_vo_onboarding_';
		return $prefixes;
	}

	/**
	 * What the customer sends: form field => Files category, profile column, and the wording on the page. The accepted
	 * documents are the ones printed on PS Form 1583 (June 2024), items 8e and 9g: profile value (50 characters at most,
	 * the same as the staff dropdowns in AJCore and AJOps) => wording on the page. The choice is saved in column `type`.
	 */
	private static function documents() {
		return array(
			'photo_id'  => array(
				'category' => 'ID Proof',
				'column'   => 'id_file_id',
				'title'    => 'Photo ID',
				'hint'     => '',
				'type'     => 'id_type',
				'accepted' => array(
					'Foreign Passport' => 'Foreign Passport',
					'Matricula Consular' => 'Matricula Consular',
					'NEXUS Card' => 'NEXUS Card',
					'U.S. Access Card / CAC / PIV Card' => 'U.S. Access Card/DOD Common Access Card (CAC)/PIV Card',
					'U.S. Certificate of Citizenship or Naturalization' => 'U.S. Certificate of Citizenship or Naturalization',
					'U.S. Passport' => 'U.S. Passport',
					'U.S. Permanent Resident Card' => 'U.S. Permanent Resident Card',
					'Driver\'s License / State ID' => 'U.S. State/Territory Driver’s/Non-Driver’s ID',
					'U.S. Tribal ID Card' => 'U.S. Tribal ID Card',
					'U.S. Uniformed Service ID Card' => 'U.S. Uniformed Service ID Card',
					'U.S. University Identification' => 'U.S. University Identification',
				),
			),
			'address'   => array(
				'category' => 'Address Proof',
				'column'   => 'address_proof_file_id',
				'title'    => 'Proof of home address',
				'hint'     => 'Use a different document from your photo ID. It must be current and show the home address you write on the form. USPS does not accept utility bills.',
				'type'     => 'address_proof_type',
				'accepted' => array(
					'Deed of Trust' => 'Deed of Trust',
					'Insurance Policy (Home or Vehicle)' => 'Insurance Policy (Home or Vehicle)',
					'Lease' => 'Lease',
					'Mortgage' => 'Mortgage',
					'Driver\'s License / State ID' => 'U.S. State/Territory/Tribal Driver’s or Non-Driver’s ID Card',
					'Vehicle Registration Card' => 'Vehicle Registration Card',
					'Voter ID' => 'Voter ID',
				),
			),
			'form_1583' => array(
				'category' => 'USPS Form 1583',
				'column'   => 'form_1583_file_id',
				'title'    => 'USPS Form 1583',
				'hint'     => '',
				'accepted' => array(),
			),
		);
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
		return self::db()->prefix . 'aj_ra_vo_onboarding';
	}

	private static function maybe_install() {
		if ( get_option( 'ajcore_ra_vo_onboarding_db' ) === self::DB_VERSION ) {
			return;
		}
		$db    = self::db();
		$table = self::table();
		$db->query( "CREATE TABLE IF NOT EXISTS `{$table}` (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			token varchar(64) NOT NULL,
			customer_id varchar(100) NOT NULL,
			customer_name varchar(190) NOT NULL DEFAULT '',
			brand_name varchar(190) NOT NULL DEFAULT '',
			site_url varchar(255) NOT NULL DEFAULT '',
			signing varchar(20) NOT NULL DEFAULT '',
			received longtext NULL,
			sent_at datetime NULL,
			created_at datetime NOT NULL,
			PRIMARY KEY  (id), UNIQUE KEY token (token), UNIQUE KEY customer_id (customer_id)
		) " . $db->get_charset_collate() ); // phpcs:ignore WordPress.DB.PreparedSQL
		if ( $db->get_var( $db->prepare( 'SHOW TABLES LIKE %s', $table ) ) === $table ) {
			update_option( 'ajcore_ra_vo_onboarding_db', self::DB_VERSION );
		}
	}

	private static function link_for( $customer_id ) {
		$db = self::db();
		return $db->get_row( $db->prepare( 'SELECT * FROM `' . self::table() . '` WHERE customer_id = %s', $customer_id ) ); // phpcs:ignore WordPress.DB.PreparedSQL
	}

	private static function link_url( $link ) {
		return add_query_arg( self::PARAM, $link->token, trailingslashit( $link->site_url ) );
	}

	/** Uploads so far: field => list of { id, at }. */
	private static function received( $link ) {
		$received = json_decode( (string) $link->received, true );
		return is_array( $received ) ? $received : array();
	}

	/** Writes the given columns of the customer's Mailbox / VO Profile, creating the profile when there is none. */
	private static function update_profile( $customer_id, callable $changes ) {
		$kit   = AJCore_Extensions::rest_toolkit();
		$db    = self::db();
		$table = $kit['portal_table']( 'aj_portal_customer_profiles' );
		if ( ! $kit['table_exists']( $db, $table ) ) {
			return;
		}
		$row  = $db->get_row( $db->prepare( "SELECT id, form_1583_status FROM `{$table}` WHERE customer_id = %s", $customer_id ) ); // phpcs:ignore WordPress.DB.PreparedSQL
		$data = $changes( $row ? (string) $row->form_1583_status : 'none' );
		if ( ! $data ) {
			return;
		}
		if ( $row ) {
			$db->update( $table, $data, array( 'id' => (int) $row->id ) );
		} else {
			$db->insert( $table, array_merge( array( 'customer_id' => $customer_id ), $data ) );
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
		$templates['vo_onboarding'] = self::template();
		return $templates;
	}

	private static function template() {
		return array(
			'label'           => __( 'Virtual Office Onboarding', 'ajcore-ra' ),
			'key'             => 'wp_vo_onboarding',
			'sender_key'      => 'wp_vo_onboarding',
			'brand_variants'  => false,
			'to'              => __( 'Email on the customer record.', 'ajcore-ra' ),
			'fixed'           => __( 'Sent from AJOps with Onboard Virtual Office. Always has the Upload Documents button (private link, no login) and the text-us help box. Lines starting with "- " become the checklist. Tokens: {name}, {site_name}, {form_url}, {office}, {phone}.', 'ajcore-ra' ),
			'default_subject' => __( 'Set up your virtual office: 3 documents needed', 'ajcore-ra' ),
			'default_heading' => __( 'Let’s set up your virtual office', 'ajcore-ra' ),
			'default_body'    => array(
				__( 'Hi {name},', 'ajcore-ra' ),
				__( 'Thank you for choosing {site_name}. USPS requires the documents below before we can receive mail for you. Use the button to upload them. No login is needed, and you can send them one at a time.', 'ajcore-ra' ),
				__( 'Download the blank USPS Form 1583 here: {form_url}', 'ajcore-ra' ),
				__( '- Photo ID, such as a driver’s license or passport. The upload page lists every ID USPS accepts.', 'ajcore-ra' ),
				__( '- Proof of your home address, such as a current lease, vehicle registration or insurance policy. It must be a different document from your photo ID.', 'ajcore-ra' ),
				__( '- USPS Form 1583. Sign it in person at our office, {office} (no notary needed, bring both IDs), or have it notarized and upload it.', 'ajcore-ra' ),
			),
		);
	}

	/** @return array|WP_Error Assembled email, not sent. $url is the customer's link. */
	private static function build( $customer_id, $url ) {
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
		$settings = $kit['settings']();
		$template = self::template();
		$brand    = $kit['brand']( $customer_id, (string) $customer->email );
		$sender   = $kit['sender']( $settings, 'wp_vo_onboarding_from_email', 'wp_vo_onboarding_from_name' );
		if ( $kit['is_brand_variant']( $brand ) ) {
			$sender['from_name'] = $brand['site_name'];
		}
		$name   = '' !== trim( (string) $customer->name ) ? (string) $customer->name : (string) $customer->email;
		$tokens = array(
			'{name}'      => $name,
			'{site_name}' => $brand['entity_name'],
			'{form_url}'  => self::FORM_URL,
			'{office}'    => self::OFFICE,
			'{phone}'     => self::PHONE,
		);
		$subject = ! empty( $settings['wp_vo_onboarding_subject'] ) ? sanitize_text_field( (string) $settings['wp_vo_onboarding_subject'] ) : $template['default_subject'];
		$copy    = $kit['copy']( $settings, 'wp_vo_onboarding_heading', 'wp_vo_onboarding_body', $template['default_heading'], $template['default_body'], $tokens );
		$message = $kit['render'](
			array_merge(
				array(
					'kicker'          => $brand['entity_name'],
					'heading'         => $copy['heading'],
					'paragraphs'      => $copy['paragraphs'],
					'info_box_label'  => __( 'Need help with the form?', 'ajcore-ra' ),
					'info_box_value'  => sprintf( __( 'Text us at %s and we will help you fill it in.', 'ajcore-ra' ), self::PHONE ),
					'info_box_layout' => 'stacked',
					'checklist_title' => __( 'What we need', 'ajcore-ra' ),
					'checklist_items' => $copy['checklist_items'],
					'cta_text'        => __( 'Upload Documents', 'ajcore-ra' ),
					'cta_url'         => $url,
					'fallback_note'   => __( 'If the button does not work, copy and paste this link into your browser:', 'ajcore-ra' ),
					'footer_note'     => __( 'This link is private to you. Please do not forward it, and do not email copies of your ID.', 'ajcore-ra' ),
				),
				$kit['footer_parts']( $brand, __( 'You received this because you signed up for a virtual office.', 'ajcore-ra' ) )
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

	/** Preview for AJOps. Creates nothing: before the first send the link in it is a stand-in. */
	public static function build_for_preview( $built, $customer_id ) {
		self::maybe_install();
		$link = self::link_for( $customer_id );
		return self::build( $customer_id, add_query_arg( self::PARAM, $link ? $link->token : 'preview', home_url( '/' ) ) );
	}

	/** @return true|WP_Error Sending again keeps the same link, so an earlier email still works. */
	public static function send( $result, $customer_id ) {
		self::maybe_install();
		$db   = self::db();
		$link = self::link_for( $customer_id );
		if ( ! $link ) {
			$db->insert( self::table(), array(
				'token'       => bin2hex( random_bytes( 20 ) ),
				'customer_id' => $customer_id,
				'site_url'    => home_url( '/' ),
				'created_at'  => gmdate( 'Y-m-d H:i:s' ),
			) );
			$link = self::link_for( $customer_id );
		}
		if ( ! $link ) {
			return new WP_Error( 'vo_onboarding_link', __( 'The onboarding link could not be created.', 'ajcore-ra' ) );
		}
		$link->site_url = home_url( '/' ); // the customer may have moved to another site since the last email
		$built          = self::build( $customer_id, self::link_url( $link ) );
		if ( is_wp_error( $built ) ) {
			return $built;
		}
		// Live before the email goes out, so the link works the moment it arrives.
		$db->update( self::table(), array(
			'site_url'      => $link->site_url,
			'customer_name' => mb_substr( $built['name'], 0, 190 ),
			'brand_name'    => mb_substr( $built['brand_name'], 0, 190 ),
			'sent_at'       => gmdate( 'Y-m-d H:i:s' ),
		), array( 'id' => $link->id ) );
		$kit = self::admin()->get_email_toolkit();
		if ( ! $kit['send']( $built['to'], $built['subject'], $built['message'], $built['headers'], $built['from_email'], $built['from_name'], $built['profile'] ) ) {
			$db->update( self::table(), array( 'sent_at' => $link->sent_at ), array( 'id' => $link->id ) );
			return new WP_Error( 'vo_onboarding_failed', __( 'The onboarding email could not be sent.', 'ajcore-ra' ) );
		}
		self::update_profile( $customer_id, static function ( $status ) {
			return 'none' === $status || '' === $status ? array( 'form_1583_status' => 'sent', 'form_1583_date' => current_time( 'Y-m-d' ) ) : array();
		} );
		return true;
	}

	/** Tells the office what arrived. Names only: the documents stay in Files. */
	private static function notify_staff( $link, array $lines ) {
		$contact = ajcore_ra_business_contact( array() );
		$to      = sanitize_email( (string) apply_filters( 'ajcore_ra_vo_onboarding_notify', isset( $contact['email'] ) ? $contact['email'] : get_option( 'admin_email' ) ) );
		if ( is_email( $to ) ) {
			wp_mail( $to, 'Virtual office documents: ' . $link->customer_name, $link->customer_name . " (virtual office onboarding)\n\n- " . implode( "\n- ", $lines ) . "\n\nReview them in AJOps: open the customer, then Files and Mailbox / VO Profile.\nCustomer ID: " . $link->customer_id );
		}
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
		if ( ! $link || strtotime( $link->sent_at . ' UTC' ) < time() - self::LINK_DAYS * DAY_IN_SECONDS ) {
			status_header( 404 );
			self::render_shell( 'Virtual office setup', '<div class="card"><h1>This link is no longer active</h1><p>Text us at ' . self::phone_link() . ' and we will send you a new one.</p></div>' );
			exit;
		}
		$error = '';
		$types = array();
		if ( 'POST' === ( $_SERVER['REQUEST_METHOD'] ?? '' ) ) {
			$error = self::handle_post( $link, wp_unslash( $_POST ) );
			if ( '' === $error ) {
				wp_redirect( add_query_arg( 'saved', '1', self::link_url( $link ) ), 303 ); // phpcs:ignore WordPress.Security.SafeRedirect -- our own link, maybe on the relay site
				exit;
			}
			$types = self::chosen_types( wp_unslash( $_POST ) );
			$link  = self::link_for( $link->customer_id ); // some documents may have been saved before the error
		}
		self::render_page( $link, $error, isset( $_GET['saved'] ), $types );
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
		header( 'X-AJCore-Page: 1' ); // tells a relaying site this is the real page (AJCore_Page_Relay)
	}

	/** Which accepted document the customer says each upload is. @return array field => profile value */
	private static function chosen_types( array $post ) {
		$types = array();
		foreach ( self::documents() as $field => $document ) {
			$value = $post[ $field . '_type' ] ?? '';
			if ( is_string( $value ) && isset( $document['accepted'][ $value ] ) ) {
				$types[ $field ] = $value;
			}
		}
		return $types;
	}

	/** @return string Error message, or '' when saved. */
	private static function handle_post( $link, array $post ) {
		if ( ! $post ) {
			return 'The files are too large to send together. Please send one document at a time.'; // PHP drops the whole form past post_max_size
		}
		$uploads = self::collect_uploads();
		if ( is_string( $uploads ) ) {
			return $uploads;
		}
		$signing = isset( $post['signing'] ) && in_array( $post['signing'], array( 'office', 'notary' ), true ) ? $post['signing'] : $link->signing;
		if ( ! $uploads && $signing === $link->signing ) {
			return 'Please choose a file to upload.';
		}
		$types = self::chosen_types( $post );
		foreach ( self::documents() as $field => $document ) {
			if ( $document['accepted'] && ! empty( $uploads[ $field ] ) && ! isset( $types[ $field ] ) ) {
				return $document['title'] . ': please choose which document it is, then choose your files again.';
			}
		}
		$received = self::received( $link );
		$today    = 0;
		foreach ( $received as $files ) {
			foreach ( $files as $file ) {
				$today += (int) $file['at'] > time() - DAY_IN_SECONDS ? 1 : 0;
			}
		}
		if ( $today + array_sum( array_map( 'count', $uploads ) ) > self::DAILY_CAP ) {
			return 'Too many files today. Please text us at ' . self::PHONE . '.';
		}

		$lines  = array();
		$failed = array();
		foreach ( self::documents() as $field => $document ) {
			if ( empty( $uploads[ $field ] ) ) {
				continue;
			}
			$ids = self::store( $link, $document, $uploads[ $field ], $types[ $field ] ?? '' );
			if ( count( $ids ) < count( $uploads[ $field ] ) ) {
				$failed[] = $document['title'] . ( $ids ? ' (some files)' : '' );
			}
			if ( ! $ids ) {
				continue;
			}
			foreach ( $ids as $id ) {
				$received[ $field ][] = array( 'id' => $id, 'at' => time() );
			}
			$lines[] = $document['title'] . ' uploaded (' . count( $ids ) . ')' . ( isset( $types[ $field ] ) ? ': ' . $types[ $field ] : '' );
			self::update_profile( $link->customer_id, static function ( $status ) use ( $field, $document, $ids, $types ) {
				if ( 'form_1583' !== $field ) {
					return array( $document['column'] => $ids[0], $document['type'] => $types[ $field ] );
				}
				// A form staff already marked complete stays the one on file.
				return 'notarized' === $status ? array() : array( 'form_1583_file_id' => $ids[0], 'form_1583_status' => 'received', 'form_1583_date' => current_time( 'Y-m-d' ) );
			} );
		}
		if ( $signing !== $link->signing ) {
			$lines[] = 'office' === $signing ? 'Will sign Form 1583 at our office' : 'Will have Form 1583 notarized';
		}
		self::db()->update( self::table(), array( 'signing' => $signing, 'received' => wp_json_encode( $received ) ), array( 'id' => $link->id ) );
		if ( $lines ) {
			self::notify_staff( $link, $lines );
		}
		return $failed ? 'We could not save: ' . implode( ', ', $failed ) . '. Please try again or text us at ' . self::PHONE . '.' : '';
	}

	/** Checks every attached file (type by content, size, count). Returns field => files, or an error message. */
	private static function collect_uploads() {
		$types = array( 'pdf' => 'application/pdf', 'jpg|jpeg' => 'image/jpeg', 'png' => 'image/png', 'webp' => 'image/webp', 'heic' => 'image/heic' );
		$out   = array();
		if ( ! empty( $_POST['relay_upload_error'] ) && is_string( $_POST['relay_upload_error'] ) ) { // phpcs:ignore WordPress.Security
			return sanitize_file_name( wp_unslash( $_POST['relay_upload_error'] ) ) . ' did not upload (15 MB maximum). Please choose your files again.'; // phpcs:ignore WordPress.Security
		}
		foreach ( array_keys( self::documents() ) as $field ) {
			$set = $_FILES[ $field ] ?? null; // phpcs:ignore WordPress.Security
			if ( ! is_array( $set ) || ! is_array( $set['name'] ?? null ) ) {
				continue;
			}
			foreach ( $set['name'] as $i => $name ) {
				$code = (int) ( $set['error'][ $i ] ?? UPLOAD_ERR_NO_FILE );
				if ( UPLOAD_ERR_NO_FILE === $code ) {
					continue;
				}
				$name = sanitize_file_name( wp_unslash( (string) $name ) );
				$tmp  = (string) ( $set['tmp_name'][ $i ] ?? '' );
				$size = (int) ( $set['size'][ $i ] ?? 0 );
				if ( UPLOAD_ERR_INI_SIZE === $code || $size > self::MAX_BYTES ) {
					return $name . ' is too large (15 MB maximum). Please choose your files again.';
				}
				if ( UPLOAD_ERR_OK !== $code || ! is_uploaded_file( $tmp ) ) {
					return $name . ' did not upload. Please choose your files again.';
				}
				$check = wp_check_filetype_and_ext( $tmp, $name, $types );
				if ( empty( $check['type'] ) || empty( $check['ext'] ) ) {
					return $name . ' is not a PDF or photo. Please choose your files again.';
				}
				$out[ $field ][] = array( 'name' => $name, 'tmp' => $tmp, 'size' => $size, 'type' => $check['type'], 'ext' => $check['ext'] );
			}
			if ( count( $out[ $field ] ?? array() ) > self::MAX_FILES ) {
				return 'Please choose at most ' . self::MAX_FILES . ' files per document.';
			}
		}
		return $out;
	}

	/** The site's own slug for the VirtualOffice tag: saved tags may spell it differently (ajcore_ra_portal_file_settings()). */
	private static function file_tag() {
		foreach ( (array) ajcore_get_portal_file_settings()['tags'] as $slug => $label ) {
			foreach ( array( $slug, $label ) as $name ) {
				if ( 'virtualoffice' === strtolower( preg_replace( '/[^a-z0-9]/i', '', (string) $name ) ) ) {
					return (string) $slug;
				}
			}
		}
		return '';
	}

	/** Adds the files to the customer's Files. @return int[] File record IDs; empty when nothing was saved. */
	private static function store( $link, array $document, array $files, $type ) {
		global $wpdb;
		$admin = self::admin();
		if ( ! $admin ) {
			return array();
		}
		$set = array( 'name' => array(), 'type' => array(), 'tmp_name' => array(), 'error' => array(), 'size' => array() );
		foreach ( $files as $file ) {
			// A random name: these are identity documents, so their address must not be guessable.
			$set['name'][]     = sanitize_file_name( $document['category'] . ' ' . bin2hex( random_bytes( 12 ) ) . '.' . $file['ext'] );
			$set['type'][]     = $file['type'];
			$set['tmp_name'][] = $file['tmp'];
			$set['error'][]    = UPLOAD_ERR_OK;
			$set['size'][]     = $file['size'];
		}
		$ids    = array();
		$result = $admin->upload_files_for_portal_customer( $link->customer_id, $set, $document['category'], self::file_tag(), $ids );
		if ( is_wp_error( $result ) ) {
			return array();
		}
		foreach ( $ids as $number => $id ) {
			$wpdb->update( $wpdb->prefix . 'aj_portal_files', array(
				'title'       => $document['category'] . ' - ' . $link->customer_name . ( $number ? ' (' . ( $number + 1 ) . ')' : '' ),
				'description' => ( '' !== $type ? $type . '. ' : '' ) . 'Uploaded by the customer from the virtual office onboarding link.',
			), array( 'id' => $id ) );
		}
		return $ids;
	}

	private static function phone_link() {
		return '<a href="sms:+1' . esc_attr( preg_replace( '/\D/', '', self::PHONE ) ) . '">' . esc_html( self::PHONE ) . '</a>';
	}

	/** @param array $types Document types picked in a form that was not saved: field => profile value. */
	private static function render_page( $link, $error, $saved, array $types = array() ) {
		$received = self::received( $link );
		$missing  = array_diff( array_keys( self::documents() ), array_keys( array_filter( $received ) ) );
		ob_start();
		?>
		<div class="card">
			<p class="brand"><?php echo esc_html( $link->brand_name ); ?></p>
			<h1>Set up your virtual office</h1>
			<p><?php echo esc_html( $link->customer_name ); ?>, USPS requires these three documents before we can receive mail for you. You can send them one at a time and come back to this page later.</p>
			<?php if ( $saved && '' === $error ) : ?><p class="ok" role="status"><?php echo $missing ? 'Thank you, we got it.' : 'Thank you, we have all three documents. We will review them and contact you if anything is missing.'; ?></p><?php endif; ?>
			<?php if ( '' !== $error ) : ?><p class="error" role="alert"><?php echo esc_html( $error ); ?></p><?php endif; ?>
			<p class="help"><b>Need help with the form?</b> Text us at <?php echo self::phone_link(); // phpcs:ignore WordPress.Security.EscapeOutput ?>.</p>
		</div>
		<form method="post" enctype="multipart/form-data" action="<?php echo esc_url( self::link_url( $link ) ); ?>">
			<input type="hidden" name="do" value="send">
			<?php $step = 0; foreach ( self::documents() as $field => $document ) : $step++; $done = ! empty( $received[ $field ] ); ?>
				<section class="card">
					<h2><?php echo esc_html( $step . '. ' . $document['title'] ); ?> <?php if ( $done ) : ?><span class="pill">Received</span><?php endif; ?></h2>
					<?php if ( 'form_1583' === $field ) : ?>
						<p><a class="button" href="<?php echo esc_url( self::FORM_URL ); ?>" target="_blank" rel="noopener">Download the blank form (PDF)</a></p>
						<p>Fill in the form, but <b>do not sign it yet</b>. Leave items 2 and 14 for us. How will you sign it?</p>
						<label class="choice"><input type="radio" name="signing" value="office" <?php checked( $link->signing, 'office' ); ?>><span><b>At our office, no notary needed</b><br>Bring the form and your two original documents to <?php echo esc_html( self::OFFICE ); ?>. Please text us first so someone is there to meet you.</span></label>
						<label class="choice"><input type="radio" name="signing" value="notary" <?php checked( $link->signing, 'notary' ); ?>><span><b>With a notary</b><br>Sign in front of a U.S. notary, in person or by live video. The notary completes the box on page 2. Then upload both pages here.</span></label>
					<?php else : ?>
						<?php if ( '' !== $document['hint'] ) : ?><p class="hint"><?php echo esc_html( $document['hint'] ); ?></p><?php endif; ?>
						<label class="file">Which document are you uploading?
							<select name="<?php echo esc_attr( $field ); ?>_type" data-for="<?php echo esc_attr( $field ); ?>[]">
								<option value="">Choose one</option>
								<?php foreach ( $document['accepted'] as $value => $label ) : ?><option value="<?php echo esc_attr( $value ); ?>" <?php selected( $types[ $field ] ?? '', $value ); ?>><?php echo esc_html( $label ); ?></option><?php endforeach; ?>
							</select>
						</label>
					<?php endif; ?>
					<label class="file"><?php echo esc_html( $done ? 'Send another copy' : ( 'form_1583' === $field ? 'Upload the signed form' : 'Upload a PDF or clear photo' ) ); ?>
						<input type="file" name="<?php echo esc_attr( $field ); ?>[]" multiple accept="application/pdf,image/*">
					</label>
				</section>
			<?php endforeach; ?>
			<button>Send</button>
		</form>
		<script>
		(function () {
			var form = document.querySelector('form'), button = form.querySelector('button'), sent = false;
			// A chosen file needs its document type.
			form.querySelectorAll('select').forEach(function (select) {
				var file = form.elements[select.getAttribute('data-for')];
				file.addEventListener('change', function () { select.required = file.files.length > 0; });
			});
			form.addEventListener('submit', function (event) {
				if (sent) { event.preventDefault(); return; }
				sent = true;
				button.textContent = 'Sending…';
			});
			window.addEventListener('pageshow', function () { sent = false; button.textContent = 'Send'; });
		})();
		</script>
		<?php
		self::render_shell( 'Set up your virtual office', ob_get_clean() );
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
h1{font-size:24px;line-height:1.3;margin:0 0 8px}h2{font-size:18px;margin:0 0 8px}p{margin:0 0 12px}a{color:#1d4ed8}
.brand{font-size:14px;font-weight:600;color:#4b5563;margin:0 0 4px}.hint{font-size:15px;color:#4b5563}
.help{margin:0;padding:10px 12px;background:#eff6ff;border-radius:8px}
.pill{display:inline-block;border-radius:99px;padding:2px 10px;font-size:13px;font-weight:600;background:#dcfce7;color:#166534;vertical-align:middle}
.ok{background:#dcfce7;color:#166534;padding:10px 12px;border-radius:8px}.error{background:#fee2e2;color:#991b1b;padding:10px 12px;border-radius:8px}
.button{display:inline-block;padding:10px 16px;border:1px solid #1d4ed8;border-radius:8px;font-weight:600;text-decoration:none}
.choice{display:flex;gap:10px;align-items:flex-start;padding:12px;margin-bottom:10px;border:1px solid #d1d5db;border-radius:8px;cursor:pointer}.choice input{margin-top:5px}
.file{display:block;font-weight:600;font-size:15px}.file+.file{margin-top:14px}
input[type=file],select{display:block;width:100%;margin-top:4px;padding:10px;font:inherit;font-weight:400;border:1px solid #9ca3af;border-radius:8px;background:#fff}
button{width:100%;min-height:50px;font:inherit;font-weight:600;border:0;border-radius:8px;background:#15803d;color:#fff;cursor:pointer}
</style>
</head>
<body><main><?php echo $html; // phpcs:ignore WordPress.Security.EscapeOutput -- built and escaped above ?></main></body>
</html>
		<?php
	}
}
