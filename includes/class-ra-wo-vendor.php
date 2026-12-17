<?php
/**
 * Vendor side of Rentec work orders: one private link per vendor + work order, no login.
 *
 * The vendor opens the link from the email and can accept, reject, comment, attach files, mark the job fixed and send
 * the invoice with how to get paid. Everything lands on one timeline, shown on the AJOps work order page.
 *
 *  - Links and timeline rows live in the portal DB; files in uploads/ajcore-ra-wo-files of the Master site.
 *  - The link can carry another site's domain (Client Portal → Rentec → "Vendor link site"): that site's AJCore relays the
 *    page from here (AJCore_Page_Relay).
 *  - Opening the link never changes anything (mail scanners open links): only the page's buttons (POST) do.
 *  - Vendor replies and staff comments to the vendor are also copied to the Rentec work order as private notes, in the
 *    background, so the public page never waits for (or uses up) Rentec's rate limit.
 */

if ( ! defined( 'WPINC' ) ) {
	die;
}

class AJCore_RA_WO_Vendor {

	const DB_VERSION = '2';
	const NOTE_HOOK  = 'ajcore_ra_wo_vendor_note';
	const UPLOAD_DIR = 'ajcore-ra-wo-files';
	const LINK_DAYS  = 180; // since the last email to the vendor
	const DAILY_CAP  = 40;  // vendor submissions per link per day
	const MAX_FILES  = 12;
	const MAX_BYTES  = 15728640; // 15 MB each

	/** Where vendor work-order emails come from and replies go to. Filterable per site. */
	const MAILBOX = 'invoice@intlord.com';

	public static function init() {
		add_action( 'init', array( __CLASS__, 'maybe_install' ) );
		add_action( 'rest_api_init', array( __CLASS__, 'register_routes' ) );
		add_action( 'template_redirect', array( __CLASS__, 'maybe_render' ), 0 );
		add_action( self::NOTE_HOOK, array( __CLASS__, 'push_note' ) );
		add_filter( 'ajcore_endpoint_catalog', array( __CLASS__, 'catalog' ) );
	}

	/** Ways a vendor can ask to be paid: key => label + what the detail box asks for ('' = nothing to type). */
	private static function pay_methods() {
		return array(
			'portal' => array( 'label' => 'Online portal / payment link', 'ask' => 'Payment link (https://…)' ),
			'cashapp' => array( 'label' => 'CashApp', 'ask' => 'Your $Cashtag' ),
			'zelle'  => array( 'label' => 'Zelle', 'ask' => 'Zelle phone or email' ),
			'ach'    => array( 'label' => 'ACH', 'ask' => '' ), // bank numbers stay on the invoice, not in notes
			'check'  => array( 'label' => 'Check', 'ask' => 'Payable to, and mailing address' ),
			'card'   => array( 'label' => 'Credit Card', 'ask' => 'Phone number to call with the card (never send card numbers here)' ),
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

	private static function t( $name ) {
		return self::db()->prefix . 'aj_ra_wo_vendor_' . $name;
	}

	public static function maybe_install() {
		if ( get_option( 'ajcore_ra_wo_vendor_db' ) === self::DB_VERSION ) {
			return;
		}
		require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		// dbDelta writes through the global $wpdb, so point it at the portal DB for the call.
		global $wpdb;
		$original = $wpdb;
		$wpdb     = self::db(); // phpcs:ignore WordPress.WP.GlobalVariablesOverride
		$links    = self::t( 'links' );
		try {
			$cc = $wpdb->get_charset_collate();
			dbDelta( "CREATE TABLE {$links} (
				id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
				token varchar(64) NOT NULL,
				account varchar(8) NOT NULL DEFAULT '1',
				workorder_id bigint(20) unsigned NOT NULL,
				wo_number varchar(40) NOT NULL DEFAULT '',
				vendor_name varchar(190) NOT NULL DEFAULT '',
				to_email varchar(500) NOT NULL DEFAULT '',
				subject varchar(255) NOT NULL DEFAULT '',
				body longtext NOT NULL,
				status varchar(20) NOT NULL DEFAULT 'draft',
				site_url varchar(255) NOT NULL DEFAULT '',
				sent_at datetime NOT NULL,
				updated_at datetime NOT NULL,
				PRIMARY KEY  (id),
				UNIQUE KEY token (token),
				KEY work_order (account,workorder_id)
			) {$cc};" );
			dbDelta( 'CREATE TABLE ' . self::t( 'events' ) . " (
				id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
				link_id bigint(20) unsigned NOT NULL,
				account varchar(8) NOT NULL DEFAULT '1',
				workorder_id bigint(20) unsigned NOT NULL,
				actor varchar(10) NOT NULL DEFAULT 'vendor',
				actor_name varchar(190) NOT NULL DEFAULT '',
				type varchar(20) NOT NULL DEFAULT 'comment',
				body longtext NOT NULL,
				pay_method varchar(20) NOT NULL DEFAULT '',
				pay_detail text NOT NULL,
				files longtext NOT NULL,
				created_at datetime NOT NULL,
				PRIMARY KEY  (id),
				KEY link_id (link_id),
				KEY work_order (account,workorder_id)
			) {$cc};" );
			$notes = self::t( 'notes' );
			dbDelta( "CREATE TABLE {$notes} (
				id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
				account varchar(8) NOT NULL DEFAULT '1',
				workorder_id bigint(20) unsigned NOT NULL,
				note longtext NOT NULL,
				private tinyint(1) NOT NULL DEFAULT 1,
				author varchar(190) NOT NULL DEFAULT '',
				created_at datetime NOT NULL,
				PRIMARY KEY  (id),
				KEY work_order (account,workorder_id)
			) {$cc};" );
			$ok = $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $links ) ) === $links
				&& $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $notes ) ) === $notes;
		} finally {
			$wpdb = $original; // phpcs:ignore WordPress.WP.GlobalVariablesOverride
		}
		if ( $ok ) {
			update_option( 'ajcore_ra_wo_vendor_db', self::DB_VERSION );
		}
	}

	/** Company name vendors see: the From name, and who staff replies come from on the page. */
	public static function sender_name() {
		$name = trim( (string) ( AJCore_RA_Rentec::instance()->get_settings()['rentec_vendor_sender_name'] ?? '' ) );
		return sanitize_text_field( (string) apply_filters( 'ajcore_ra_rentec_vendor_mailbox_name', '' !== $name ? $name : 'Invoices' ) );
	}

	/** "intlord.com" / "https://intlord.com/x" → "https://intlord.com/"; '' when not a site address. */
	public static function normalize_site( $site ) {
		$site = trim( (string) $site );
		$host = (string) wp_parse_url( preg_match( '#^https?://#i', $site ) ? $site : 'https://' . $site, PHP_URL_HOST );
		return preg_match( '/^[a-z0-9.-]+\.[a-z]{2,}$/i', $host ) ? 'https://' . strtolower( $host ) . '/' : '';
	}

	/**
	 * Site new vendor links use: the configured one when it really answers with our page, else this site. The answer is
	 * remembered for a day; a failure is checked again on the next email.
	 */
	public static function link_site( $recheck = false ) {
		$site = self::normalize_site( AJCore_RA_Rentec::instance()->get_settings()['rentec_vendor_link_site'] ?? '' );
		$home = home_url( '/' );
		if ( '' === $site || wp_parse_url( $site, PHP_URL_HOST ) === wp_parse_url( $home, PHP_URL_HOST ) ) {
			return $home;
		}
		if ( ! $recheck && get_transient( 'ajcore_ra_wo_link_site' ) === $site ) {
			return $site;
		}
		// An unknown link, asked through the other site: only a working relay returns both marks.
		$answer = wp_remote_get( add_query_arg( 'ajra_wo', 'check' . wp_rand(), $site ), array( 'timeout' => 10, 'redirection' => 0 ) );
		if ( ! is_wp_error( $answer ) && wp_remote_retrieve_header( $answer, 'x-ajcore-relay' ) && wp_remote_retrieve_header( $answer, 'x-ajcore-page' ) ) {
			set_transient( 'ajcore_ra_wo_link_site', $site, DAY_IN_SECONDS );
			return $site;
		}
		delete_transient( 'ajcore_ra_wo_link_site' );
		return $home;
	}

	private static function link_url( $link ) {
		return add_query_arg( 'ajra_wo', $link->token, trailingslashit( $link->site_url ) );
	}

	/** The work order's live link (the one vendor it is with now), or null. */
	private static function active_link( $account, $workorder_id ) {
		$db = self::db();
		return $db->get_row( $db->prepare( 'SELECT * FROM ' . self::t( 'links' ) . " WHERE account = %s AND workorder_id = %d AND status NOT IN ('draft','revoked') ORDER BY id DESC LIMIT 1", $account, $workorder_id ) );
	}

	private static function add_event( $link, $actor, $actor_name, $type, $body, $files = array(), $pay_method = '', $pay_detail = '' ) {
		$db = self::db();
		$ok = $db->insert( self::t( 'events' ), array(
			'link_id'      => $link->id,
			'account'      => $link->account,
			'workorder_id' => $link->workorder_id,
			'actor'        => $actor,
			'actor_name'   => mb_substr( (string) $actor_name, 0, 190 ),
			'type'         => $type,
			'body'         => (string) $body,
			'pay_method'   => $pay_method,
			'pay_detail'   => (string) $pay_detail,
			'files'        => wp_json_encode( array_values( $files ) ),
			'created_at'   => gmdate( 'Y-m-d H:i:s' ),
		) );
		return $ok ? (int) $db->insert_id : 0;
	}

	private static function set_status( $link, $status ) {
		self::db()->update( self::t( 'links' ), array( 'status' => $status, 'updated_at' => gmdate( 'Y-m-d H:i:s' ) ), array( 'id' => $link->id ) );
		$link->status = $status;
	}

	private static function file_url( $event, $link, $file ) {
		return add_query_arg( array( 'ajra_wo_file' => $event->id, 'k' => $file['key'] ), trailingslashit( $link->site_url ) );
	}

	// ── Used by AJCore_RA_Rentec ────────────────────────────────────────────────

	/**
	 * The link to put in an email to this vendor: the current one when the same vendor's addresses are unchanged or only
	 * added to (the job keeps its accepted state and the emailed button keeps working), otherwise a new draft
	 * that only becomes live (and turns the previous vendor's link off) once the email is sent: see mark_sent().
	 */
	public static function prepare_link( $account, $workorder_id, $wo_number, $vendor_name, array $to ) {
		self::maybe_install();
		$emails = array_map( 'strtolower', $to );
		sort( $emails );
		$emails  = implode( ', ', $emails );
		$current = self::active_link( $account, $workorder_id );
		$site    = self::link_site();
		// Same vendor, no address dropped: an address was added, or staff accepted before any email went out.
		if ( $current && $current->to_email !== $emails && $current->vendor_name === $vendor_name && ! array_diff( self::emails_of( $current->to_email ), self::emails_of( $emails ) ) ) {
			self::db()->update( self::t( 'links' ), array( 'to_email' => $emails ), array( 'id' => $current->id ) );
			$current->to_email = $emails;
		}
		if ( $current && $current->to_email === $emails ) {
			if ( $current->site_url !== $site ) { // same private link, other domain; the old address keeps working
				self::db()->update( self::t( 'links' ), array( 'site_url' => $site ), array( 'id' => $current->id ) );
				$current->site_url = $site;
			}
			$current->vendor_name = $vendor_name ? $vendor_name : $current->vendor_name;
			return $current;
		}
		return self::create_link( $account, $workorder_id, $wo_number, $vendor_name, $emails, $site );
	}

	private static function emails_of( $list ) {
		return array_filter( array_map( 'trim', explode( ',', strtolower( (string) $list ) ) ) );
	}

	/**
	 * The addresses this vendor was last emailed at (Rentec holds only one), so a second address is typed once. Only a
	 * list that still has Rentec's address counts; '' otherwise, also after the address is changed in Rentec.
	 */
	public static function last_emails( $vendor_name, $rentec_email ) {
		$vendor_name  = trim( sanitize_text_field( (string) $vendor_name ) );
		$rentec_email = strtolower( trim( (string) $rentec_email ) );
		if ( '' === $vendor_name || '' === $rentec_email ) {
			return '';
		}
		self::maybe_install();
		$db   = self::db();
		$last = (string) $db->get_var( $db->prepare( 'SELECT to_email FROM ' . self::t( 'links' ) . " WHERE vendor_name = %s AND to_email <> '' AND status <> 'draft' ORDER BY sent_at DESC, id DESC LIMIT 1", $vendor_name ) );
		return in_array( $rentec_email, self::emails_of( $last ), true ) ? $last : '';
	}

	/** New draft link: not live until mark_sent() or staff_accept() gives it a status. */
	private static function create_link( $account, $workorder_id, $wo_number, $vendor_name, $emails, $site ) {
		$db  = self::db();
		$now = gmdate( 'Y-m-d H:i:s' );
		$ok  = $db->insert( self::t( 'links' ), array(
			'token'        => bin2hex( random_bytes( 20 ) ),
			'account'      => $account,
			'workorder_id' => $workorder_id,
			'wo_number'    => $wo_number,
			'vendor_name'  => $vendor_name ? $vendor_name : $emails,
			'to_email'     => $emails,
			'body'         => '',
			'status'       => 'draft',
			'site_url'     => $site,
			'sent_at'      => $now,
			'updated_at'   => $now,
		) );
		if ( ! $ok ) {
			return new WP_Error( 'ajcore_wo_vendor_link', __( 'The vendor link could not be created.', 'ajcore-ra' ), array( 'status' => 500 ) );
		}
		return $db->get_row( $db->prepare( 'SELECT * FROM ' . self::t( 'links' ) . ' WHERE id = %d', $db->insert_id ) );
	}

	/** Puts the link where the message says {link}, or at the end when staff removed the placeholder. */
	public static function insert_link( $body, $link ) {
		$url = self::link_url( $link );
		return false !== strpos( $body, '{link}' ) ? str_replace( '{link}', $url, $body ) : $body . "\n\nAccept, reject or update this work order here (no login needed):\n" . $url;
	}

	/** A work order is with one vendor at a time: every other link to it stops working. */
	private static function revoke_others( $link ) {
		$db = self::db();
		$db->query( $db->prepare( 'UPDATE ' . self::t( 'links' ) . " SET status = 'revoked', updated_at = %s WHERE account = %s AND workorder_id = %d AND id <> %d AND status <> 'revoked'", gmdate( 'Y-m-d H:i:s' ), $link->account, $link->workorder_id, $link->id ) );
	}

	public static function mark_sent( $link, $subject, $body ) {
		$db  = self::db();
		$now = gmdate( 'Y-m-d H:i:s' );
		self::revoke_others( $link );
		// Sent again after a rejection: ask again. Accepted and fixed stay as they are.
		$status = in_array( $link->status, array( 'accepted', 'fixed' ), true ) ? $link->status : 'awaiting';
		$db->update( self::t( 'links' ), array(
			'status'      => $status,
			'vendor_name' => $link->vendor_name,
			'subject'     => mb_substr( $subject, 0, 255 ),
			'body'        => $body,
			'sent_at'     => $now,
			'updated_at'  => $now,
		), array( 'id' => $link->id ) );
		$user = wp_get_current_user();
		self::add_event( $link, 'staff', $user && $user->exists() ? $user->display_name : '', 'sent', $body );
	}

	/** The capitals a section starts with ("PROPERTY", "BILL TO"): that first line is its heading, here and on the page. */
	const HEADING = '/^[A-Z]{2,}(?: [A-Z]{2,})*(?=[:,(\s]|$)/';

	/**
	 * Simple, phone-friendly HTML for a vendor email written as plain text: one block per paragraph, a block starting with
	 * CAPITALS gets that line as its heading, "Label: value" lines get a bold label, and the vendor's link is a button.
	 */
	private static function mail_html( $subject, $body, $link ) {
		$url    = self::link_url( $link );
		$button = in_array( $link->status, array( 'accepted', 'fixed' ), true ) ? 'Open Work Order' : 'Accept or Reject';
		$html   = '';
		foreach ( preg_split( '/\n\s*\n/', trim( str_replace( "\r\n", "\n", $body ) ) ) as $section ) {
			$lines   = explode( "\n", trim( $section ) );
			$heading = preg_match( self::HEADING, $lines[0] ) ? array_shift( $lines ) : '';
			$rows    = '';
			foreach ( $lines as $line ) {
				$line = trim( $line );
				if ( $line === $url ) {
					$rows .= '<div style="margin:12px 0 4px"><a href="' . esc_url( $url ) . '" style="display:inline-block;background:#15803d;color:#ffffff;text-decoration:none;font-weight:bold;font-size:16px;padding:12px 24px;border-radius:6px">' . $button . '</a></div>';
					continue;
				}
				$line  = make_clickable( esc_html( $line ) );
				$line  = preg_replace( '/^([A-Z][A-Za-z ]{1,18}):(?= )/', '<strong>$1:</strong>', $line );
				// Tap to call or text.
				$line  = preg_replace_callback( '/(?<![\w\/=.@-])(?:\+?1[ .-]?)?\(?\d{3}\)?[ .-]?\d{3}[ .-]?\d{4}(?![\w@-])/', static function ( $m ) {
					return '<a href="tel:' . preg_replace( '/[^0-9+]/', '', $m[0] ) . '" style="color:#1d4ed8">' . $m[0] . '</a>';
				}, $line );
				$rows .= '<div>' . $line . '</div>';
			}
			$html .= '' !== $heading
				? '<div style="border-top:1px solid #e5e7eb;padding:14px 0"><div style="font-size:13px;font-weight:bold;color:#4b5563;margin-bottom:4px">' . esc_html( $heading ) . '</div>' . $rows . '</div>'
				: '<div style="padding:0 0 14px">' . $rows . '</div>';
		}
		return '<!DOCTYPE html><html><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"></head>'
			. '<body style="margin:0;padding:16px;background:#ffffff"><div style="max-width:560px;font:16px/1.5 Arial,Helvetica,sans-serif;color:#1f2937">'
			. '<div style="font-size:20px;line-height:1.3;font-weight:bold;padding-bottom:14px">' . esc_html( $subject ) . '</div>'
			. $html . '</div></body></html>';
	}

	/**
	 * Mail from the invoice mailbox through AJCore's mail toolkit (mail profile, Email Log). $body is plain text; it goes
	 * out as HTML (mail_html) with that text as the plain-text copy.
	 *
	 * @return true|WP_Error The provider's own reason when it refuses.
	 */
	public static function send_mail( array $to, $subject, $body, $link ) {
		$mailbox = self::mailbox();
		$name    = self::sender_name();
		$headers = array( 'Content-Type: text/html; charset=UTF-8' );
		$html    = self::mail_html( $subject, $body, $link );
		$plain   = static function ( $phpmailer ) use ( $body ) {
			$phpmailer->AltBody = $body;
		};
		if ( is_email( $mailbox ) ) {
			$headers[] = 'Reply-To: ' . $name . ' <' . $mailbox . '>';
		}
		$kit = null;
		if ( class_exists( 'AJForms_Admin' ) ) {
			$admin = AJForms_Admin::$instance ? AJForms_Admin::$instance : new AJForms_Admin();
			$kit   = method_exists( $admin, 'get_email_toolkit' ) ? $admin->get_email_toolkit() : null;
		}
		// Client Portal → Rentec → Vendor emails → "Send through". The toolkit forces From to the invoice mailbox, so the
		// profile's own From (donotreply@…) is not used; its provider only has to allow the mailbox's domain.
		$profile = AJCore_RA_Rentec::vendor_mail_profile();
		$reason  = '';
		$capture = static function ( $error ) use ( &$reason ) {
			$reason = function_exists( 'ajcore_mail_error_detail' ) ? ajcore_mail_error_detail( $error ) : ( is_wp_error( $error ) ? $error->get_error_message() : '' );
		};
		add_action( 'wp_mail_failed', $capture, 5 );
		add_action( 'phpmailer_init', $plain, 5 );
		$sent = $kit
			? (bool) $kit['send']( $to, $subject, $html, $headers, $mailbox, $name, $profile )
			: (bool) wp_mail( $to, $subject, $html, array_merge( $headers, is_email( $mailbox ) ? array( 'From: ' . $name . ' <' . $mailbox . '>' ) : array() ) );
		remove_action( 'wp_mail_failed', $capture, 5 );
		remove_action( 'phpmailer_init', $plain, 5 );
		if ( $sent ) {
			return true;
		}
		return new WP_Error(
			'ajcore_wo_vendor_mail',
			/* translators: 1: sender address, 2: mail profile and the provider's reason */
			sprintf( __( 'Not sent from %1$s. %2$s', 'ajcore-ra' ), $mailbox, '' !== $reason ? wp_strip_all_tags( $reason ) : __( 'no reason given', 'ajcore-ra' ) ),
			array( 'status' => 424 ) // not 5xx: the live proxy replaces those bodies
		);
	}

	public static function mailbox() {
		return sanitize_email( (string) apply_filters( 'ajcore_ra_rentec_vendor_mailbox', self::MAILBOX ) );
	}

	/** Timeline for the AJOps work order page (staff view): the live link and every event, earlier vendors included. */
	public static function thread( $account, $workorder_id ) {
		self::maybe_install();
		$db    = self::db();
		$links = array();
		foreach ( (array) $db->get_results( $db->prepare( 'SELECT * FROM ' . self::t( 'links' ) . " WHERE account = %s AND workorder_id = %d AND status <> 'draft'", $account, $workorder_id ) ) as $link ) {
			$links[ (int) $link->id ] = $link;
		}
		$events  = array();
		$methods = self::pay_methods();
		foreach ( $links ? (array) $db->get_results( $db->prepare( 'SELECT * FROM ' . self::t( 'events' ) . ' WHERE account = %s AND workorder_id = %d ORDER BY id ASC', $account, $workorder_id ) ) : array() as $event ) {
			$link = $links[ (int) $event->link_id ] ?? null;
			if ( ! $link ) {
				continue;
			}
			$events[] = array(
				'id'         => (int) $event->id,
				'actor'      => $event->actor,
				'name'       => $event->actor_name,
				'vendor'     => $link->vendor_name,
				'type'       => $event->type,
				'body'       => $event->body,
				'pay_method' => $methods[ $event->pay_method ]['label'] ?? '',
				'pay_detail' => $event->pay_detail,
				'files'      => array_map( static function ( $file ) use ( $event, $link ) {
					return array( 'name' => $file['name'], 'kind' => $file['kind'], 'url' => self::file_url( $event, $link, $file ) );
				}, self::files_of( $event ) ),
				'created'    => str_replace( ' ', 'T', $event->created_at ) . 'Z',
			);
		}
		$active = self::active_link( $account, $workorder_id );
		return array(
			'link'    => $active ? array( 'status' => $active->status, 'vendor' => $active->vendor_name, 'to' => $active->to_email, 'expired' => self::expired( $active ) ) : null,
			'events'  => $events,
			'pay_url' => $active ? ( self::pay_urls( array( (int) $active->id ) )[ (int) $active->id ] ?? '' ) : '',
		);
	}

	// ── Work order notes ────────────────────────────────────────────────────────
	// Rentec's API takes notes but never returns them (no `notes` on the work order, 405 on GET …/notes), so every note
	// sent to Rentec is also kept here. Notes typed in Rentec itself cannot be shown.

	/** account => workorder_id => notes, newest first; one query per account and request. */
	private static $notes = array();

	public static function remember_note( $account, $workorder_id, $note, $private ) {
		self::maybe_install();
		$user = wp_get_current_user();
		self::db()->insert( self::t( 'notes' ), array(
			'account'      => (string) $account,
			'workorder_id' => absint( $workorder_id ),
			'note'         => (string) $note,
			'private'      => $private ? 1 : 0,
			'author'       => $user && $user->exists() ? mb_substr( $user->display_name, 0, 190 ) : '',
			'created_at'   => gmdate( 'Y-m-d H:i:s' ),
		) );
		unset( self::$notes[ (string) $account ] );
	}

	/** Every note sent to Rentec for a work order, newest first, with Rentec's field names. */
	public static function notes( $account, $workorder_id ) {
		$account = (string) $account;
		if ( ! isset( self::$notes[ $account ] ) ) {
			self::maybe_install();
			$db                      = self::db();
			self::$notes[ $account ] = array();
			foreach ( (array) $db->get_results( $db->prepare( 'SELECT * FROM ' . self::t( 'notes' ) . ' WHERE account = %s ORDER BY id DESC', $account ) ) as $row ) {
				self::$notes[ $account ][ (int) $row->workorder_id ][] = array(
					'note_id' => (int) $row->id,
					'note'    => $row->note,
					'private' => (bool) $row->private,
					'author'  => $row->author,
					'created' => str_replace( ' ', 'T', $row->created_at ) . 'Z',
				);
			}
		}
		return self::$notes[ $account ][ absint( $workorder_id ) ] ?? array();
	}

	/** Notes and vendor timeline of every work order for the list: workorder_id => newest first (10 at most). */
	public static function list_notes( $account ) {
		self::notes( $account, 0 ); // loads the account
		$out = array();
		foreach ( self::$notes[ (string) $account ] as $id => $notes ) {
			foreach ( $notes as $note ) {
				// Copies of timeline entries: the timeline below has the original.
				if ( ! preg_match( '/^(EMAILED VENDOR|VENDOR UPDATE|TO VENDOR) — /u', $note['note'] ) ) {
					$out[ $id ][] = array( 'text' => $note['note'], 'date' => $note['created'], 'private' => $note['private'], 'by' => $note['author'] );
				}
			}
		}
		$db     = self::db();
		$events = (array) $db->get_results( $db->prepare( 'SELECT e.workorder_id, e.actor, e.actor_name, e.type, e.body, e.created_at, l.vendor_name FROM ' . self::t( 'events' ) . ' e JOIN ' . self::t( 'links' ) . " l ON l.id = e.link_id WHERE e.account = %s AND l.status <> 'draft'", $account ) );
		$verbs  = array( 'accepted' => 'accepted', 'rejected' => 'rejected', 'fixed' => 'marked it fixed', 'comment' => 'commented' );
		foreach ( $events as $event ) {
			if ( 'vendor' === $event->actor ) {
				$text = $event->vendor_name . ' ' . ( $verbs[ $event->type ] ?? $event->type );
			} elseif ( 'comment' === $event->type ) {
				$text = 'To ' . $event->vendor_name;
			} else {
				$text = ( 'sent' === $event->type ? 'Emailed ' : 'Marked accepted for ' ) . $event->vendor_name;
			}
			$out[ (int) $event->workorder_id ][] = array(
				'text'    => $text . ( 'sent' !== $event->type && '' !== $event->body ? ': ' . $event->body : '' ),
				'date'    => str_replace( ' ', 'T', $event->created_at ) . 'Z',
				'private' => true,
				'by'      => 'staff' === $event->actor ? $event->actor_name : '',
			);
		}
		foreach ( $out as $id => $notes ) {
			usort( $notes, static function ( $a, $b ) {
				return strcmp( $b['date'], $a['date'] );
			} );
			$out[ $id ] = array_slice( $notes, 0, 10 );
		}
		return $out;
	}

	/** Vendor state for the Work Orders list: workorder_id => status, vendor, pay_url, reply (last word is the vendor's comment). */
	public static function states( $account ) {
		self::maybe_install();
		$db    = self::db();
		$links = (array) $db->get_results( $db->prepare( 'SELECT id, workorder_id, vendor_name, status FROM ' . self::t( 'links' ) . " WHERE account = %s AND status NOT IN ('draft','revoked') ORDER BY id ASC", $account ) );
		if ( ! $links ) {
			return array();
		}
		$ids   = array_map( static function ( $link ) { return (int) $link->id; }, $links );
		$in    = implode( ',', $ids );
		$last  = array();
		$table = self::t( 'events' );
		foreach ( (array) $db->get_results( "SELECT e.link_id, e.actor, e.type FROM {$table} e JOIN ( SELECT MAX(id) AS id FROM {$table} WHERE link_id IN ({$in}) GROUP BY link_id ) m ON m.id = e.id" ) as $event ) {
			$last[ (int) $event->link_id ] = 'vendor' === $event->actor && 'comment' === $event->type;
		}
		$pay = self::pay_urls( $ids );
		$out = array();
		foreach ( $links as $link ) {
			$out[ (int) $link->workorder_id ] = array(
				'status'  => $link->status,
				'vendor'  => $link->vendor_name,
				'reply'   => ! empty( $last[ (int) $link->id ] ),
				'pay_url' => $pay[ (int) $link->id ] ?? '',
			);
		}
		return $out;
	}

	/** Newest payment link each vendor gave: link id => URL. */
	private static function pay_urls( array $link_ids ) {
		$db  = self::db();
		$in  = implode( ',', array_map( 'absint', $link_ids ) );
		$out = array();
		foreach ( (array) $db->get_results( 'SELECT link_id, pay_method, pay_detail FROM ' . self::t( 'events' ) . " WHERE link_id IN ({$in}) AND pay_method <> '' ORDER BY id ASC" ) as $event ) {
			$out[ (int) $event->link_id ] = 'portal' === $event->pay_method ? $event->pay_detail : '';
		}
		return $out;
	}

	// ── Staff → vendor comment (AJOps) ──────────────────────────────────────────

	public static function register_routes() {
		register_rest_route( AJCore_Extensions::rest_namespace(), '/ops/rentec/work-orders/(?P<id>\d+)/vendor-comment', array(
			'methods'             => WP_REST_Server::CREATABLE,
			'callback'            => array( __CLASS__, 'staff_comment' ),
			'permission_callback' => array( 'AJCore_Extensions', 'can_manage_ops' ),
		) );
		register_rest_route( AJCore_Extensions::rest_namespace(), '/ops/rentec/work-orders/(?P<id>\d+)/vendor-accept', array(
			'methods'             => WP_REST_Server::CREATABLE,
			'callback'            => array( __CLASS__, 'staff_accept' ),
			'permission_callback' => array( 'AJCore_Extensions', 'can_manage_ops' ),
		) );
	}

	public static function catalog( $catalog ) {
		$catalog[] = array( 'surface' => 'OPS', 'method' => 'POST', 'path' => '/ops/rentec/work-orders/{id}/vendor-accept', 'auth' => 'Admin', 'purpose' => 'Marks a work order accepted for the vendor (they said yes by phone or text); emails nobody.', 'app' => 'OPS / Rentec' );
		$catalog[] = array( 'surface' => 'OPS', 'method' => 'POST', 'path' => '/ops/rentec/work-orders/{id}/vendor-comment', 'auth' => 'Admin', 'purpose' => 'Comment the vendor sees on their work order link; emails them.', 'app' => 'OPS / Rentec' );
		return $catalog;
	}

	/**
	 * Staff accept for the vendor. Uses the vendor's live link; when the job is now with another vendor, or nobody was
	 * emailed yet, that vendor gets a new link (and the previous vendor's stops working). Emails nobody.
	 */
	public static function staff_accept( WP_REST_Request $request ) {
		$account = AJCore_RA_Rentec::account_id_for( $request );
		if ( is_wp_error( $account ) ) {
			return $account;
		}
		self::maybe_install();
		$id     = absint( $request->get_param( 'id' ) );
		$vendor = trim( sanitize_text_field( (string) $request->get_param( 'vendor_name' ) ) );
		$emails = array_unique( array_map( 'strtolower', array_filter( array_map( 'sanitize_email', preg_split( '/[,;\s]+/', (string) $request->get_param( 'to' ) ) ), 'is_email' ) ) );
		sort( $emails );
		$emails = implode( ', ', $emails );
		$link   = self::active_link( $account, $id );
		if ( ! $link && '' === $vendor ) {
			return new WP_Error( 'ajcore_wo_vendor_none', __( 'Assign a vendor in Rentec first.', 'ajcore-ra' ), array( 'status' => 409 ) );
		}
		if ( $link && '' !== $vendor && $link->vendor_name !== $vendor && ( '' === $emails || $link->to_email !== $emails ) ) {
			$link = null; // reassigned since the last email
		}
		if ( $link && in_array( $link->status, array( 'accepted', 'fixed' ), true ) ) {
			return new WP_Error( 'ajcore_wo_vendor_done', __( 'Already accepted.', 'ajcore-ra' ), array( 'status' => 409 ) );
		}
		if ( ! $link ) {
			$link = self::create_link( $account, $id, sanitize_text_field( (string) $request->get_param( 'wo_number' ) ), $vendor, $emails, self::link_site() );
			if ( is_wp_error( $link ) ) {
				return $link;
			}
		}
		$user  = wp_get_current_user();
		$event = self::add_event( $link, 'staff', $user && $user->exists() ? $user->display_name : '', 'accepted', '' );
		if ( ! $event ) {
			return new WP_Error( 'ajcore_wo_vendor_save', __( 'That could not be saved.', 'ajcore-ra' ), array( 'status' => 500 ) );
		}
		self::set_status( $link, 'accepted' );
		self::revoke_others( $link );
		self::queue_note( $event );
		return rest_ensure_response( array( 'success' => true, 'vendor_thread' => self::thread( $account, $id ) ) );
	}

	public static function staff_comment( WP_REST_Request $request ) {
		$account = AJCore_RA_Rentec::account_id_for( $request );
		if ( is_wp_error( $account ) ) {
			return $account;
		}
		$id   = absint( $request->get_param( 'id' ) );
		$text = trim( sanitize_textarea_field( (string) $request->get_param( 'comment' ) ) );
		$link = self::active_link( $account, $id );
		if ( '' === $text ) {
			return new WP_Error( 'ajcore_wo_vendor_comment', __( 'Write a comment first.', 'ajcore-ra' ), array( 'status' => 400 ) );
		}
		if ( ! $link || '' === $link->to_email ) {
			return new WP_Error( 'ajcore_wo_vendor_none', __( 'Email the vendor first: no vendor has a link to this work order.', 'ajcore-ra' ), array( 'status' => 409 ) );
		}
		$wo   = 'WO #' . $link->wo_number;
		$sent = self::send_mail(
			array_map( 'trim', explode( ',', $link->to_email ) ),
			'New comment: ' . ( '' !== $link->subject ? $link->subject : $wo ),
			"New comment on {$wo}:\n\n{$text}\n\nReply on the work order page (no login needed):\n" . self::link_url( $link ),
			$link
		);
		if ( is_wp_error( $sent ) ) {
			return $sent; // nothing is added to the timeline
		}
		self::db()->update( self::t( 'links' ), array( 'sent_at' => gmdate( 'Y-m-d H:i:s' ) ), array( 'id' => $link->id ) );
		$user  = wp_get_current_user();
		$event = self::add_event( $link, 'staff', $user && $user->exists() ? $user->display_name : '', 'comment', $text );
		self::queue_note( $event );
		return rest_ensure_response( array( 'success' => true, 'vendor_thread' => self::thread( $account, $id ) ) );
	}

	// ── Copy to Rentec (background) ─────────────────────────────────────────────

	private static function queue_note( $event_id ) {
		if ( $event_id ) {
			wp_schedule_single_event( time(), self::NOTE_HOOK, array( (int) $event_id ) );
		}
	}

	/** AJOps hides notes starting "VENDOR UPDATE —", "TO VENDOR —" and "EMAILED VENDOR —" (the timeline has the original). */
	public static function push_note( $event_id ) {
		$db    = self::db();
		$event = $db->get_row( $db->prepare( 'SELECT * FROM ' . self::t( 'events' ) . ' WHERE id = %d', absint( $event_id ) ) );
		$link  = $event ? $db->get_row( $db->prepare( 'SELECT * FROM ' . self::t( 'links' ) . ' WHERE id = %d', $event->link_id ) ) : null;
		if ( ! $link ) {
			return;
		}
		$labels  = array( 'accepted' => 'ACCEPTED', 'rejected' => 'REJECTED', 'fixed' => 'FIXED', 'comment' => 'comment' );
		$methods = self::pay_methods();
		$lines   = array(
			'vendor' === $event->actor || 'accepted' === $event->type ? sprintf( 'VENDOR UPDATE — %s: %s', $link->vendor_name, $labels[ $event->type ] ?? $event->type ) . ( 'vendor' === $event->actor ? '' : sprintf( ' (marked by %s)', $event->actor_name ) ) : sprintf( 'TO VENDOR — %s (by %s)', $link->vendor_name, $event->actor_name ),
			$event->body,
			$event->pay_method ? 'Pay by: ' . ( $methods[ $event->pay_method ]['label'] ?? $event->pay_method ) . ( '' !== $event->pay_detail ? ' — ' . $event->pay_detail : '' ) : '',
		);
		foreach ( self::files_of( $event ) as $file ) {
			$lines[] = ( 'invoice' === $file['kind'] ? 'Invoice: ' : 'File: ' ) . $file['name'] . ' ' . self::file_url( $event, $link, $file );
		}
		// "Rentec transaction #<id>" in a note links an invoice to the work order: never let typed text do that.
		$note = preg_replace( '/Rentec transaction\s*#/i', 'Rentec transaction no. ', implode( "\n", array_filter( $lines, 'strlen' ) ) );
		AJCore_RA_Rentec::add_private_work_order_note( $link->account, (int) $link->workorder_id, $note );
	}

	// ── Public page ─────────────────────────────────────────────────────────────

	private static function files_of( $event ) {
		$files = json_decode( (string) $event->files, true );
		return is_array( $files ) ? $files : array();
	}

	private static function expired( $link ) {
		return strtotime( $link->sent_at . ' UTC' ) < time() - self::LINK_DAYS * DAY_IN_SECONDS;
	}

	public static function maybe_render() {
		// phpcs:disable WordPress.Security.NonceVerification -- no login: the unguessable token is the credential.
		if ( isset( $_GET['ajra_wo_file'] ) ) {
			self::serve_file( absint( $_GET['ajra_wo_file'] ), sanitize_key( wp_unslash( $_GET['k'] ?? '' ) ) );
		}
		if ( ! isset( $_GET['ajra_wo'] ) || ! is_string( $_GET['ajra_wo'] ) ) {
			return;
		}
		$token = sanitize_key( wp_unslash( $_GET['ajra_wo'] ) );
		self::page_headers();
		$db   = self::db();
		$link = 40 === strlen( $token ) ? $db->get_row( $db->prepare( 'SELECT * FROM ' . self::t( 'links' ) . " WHERE token = %s AND status NOT IN ('draft','revoked')", $token ) ) : null;
		if ( ! $link || self::expired( $link ) ) {
			status_header( 404 );
			self::render_shell( 'Work order', '<div class="card"><h1>This link is no longer active</h1><p>Please contact us at ' . esc_html( self::mailbox() ) . '.</p></div>' );
			exit;
		}
		$error = '';
		$old   = array();
		if ( 'POST' === ( $_SERVER['REQUEST_METHOD'] ?? '' ) ) {
			$old   = wp_unslash( $_POST );
			$error = self::handle_post( $link, $old );
			if ( '' === $error ) {
				wp_redirect( add_query_arg( 'saved', '1', self::link_url( $link ) ), 303 ); // phpcs:ignore WordPress.Security.SafeRedirect -- our own link, maybe on the relay site
				exit;
			}
		}
		self::render_page( $link, $error, $old, isset( $_GET['saved'] ) );
		// phpcs:enable
		exit;
	}

	private static function page_headers() {
		if ( ! defined( 'DONOTCACHEPAGE' ) ) {
			define( 'DONOTCACHEPAGE', true );
		}
		do_action( 'litespeed_control_set_nocache', 'private work order link' );
		nocache_headers();
		status_header( 200 );
		header( 'Content-Type: text/html; charset=UTF-8' );
		header( 'X-Robots-Tag: noindex, nofollow' );
		header( 'Referrer-Policy: no-referrer' );
		header( 'X-Frame-Options: DENY' );
		header( 'X-AJCore-Page: 1' ); // tells a relaying site this is the real page (AJCore_Page_Relay)
	}

	/** @return string Error message, or '' when saved. */
	private static function handle_post( $link, array $post ) {
		if ( ! $post ) {
			return 'The files are too large to send together. Please attach fewer or smaller files.'; // PHP drops the whole form past post_max_size
		}
		$db    = self::db();
		$today = (int) $db->get_var( $db->prepare( 'SELECT COUNT(*) FROM ' . self::t( 'events' ) . " WHERE link_id = %d AND actor = 'vendor' AND created_at > %s", $link->id, gmdate( 'Y-m-d H:i:s', time() - DAY_IN_SECONDS ) ) );
		if ( $today >= self::DAILY_CAP ) {
			return 'Too many updates today. Please email ' . self::mailbox() . '.';
		}
		$do      = is_string( $post['do'] ?? null ) ? sanitize_key( $post['do'] ) : '';
		$allowed = array(
			'awaiting' => array( 'accepted', 'rejected', 'comment' ),
			'rejected' => array( 'accepted', 'comment' ),
			'accepted' => array( 'fixed', 'comment' ),
			'fixed'    => array( 'comment' ),
		);
		if ( ! in_array( $do, $allowed[ $link->status ] ?? array(), true ) ) {
			return 'This work order was already updated. Please check the latest status below.';
		}
		$comment = trim( mb_substr( sanitize_textarea_field( is_string( $post['comment'] ?? null ) ? $post['comment'] : '' ), 0, 5000 ) );
		$uploads = self::collect_uploads();
		if ( is_string( $uploads ) ) {
			return $uploads;
		}
		$has_invoice = in_array( 'invoice', array_column( $uploads, 'kind' ), true );

		$methods = self::pay_methods();
		$method  = is_string( $post['pay_method'] ?? null ) ? sanitize_key( $post['pay_method'] ) : '';
		$method  = isset( $methods[ $method ] ) ? $method : '';
		$detail  = trim( mb_substr( sanitize_textarea_field( is_string( $post['pay_detail'] ?? null ) ? $post['pay_detail'] : '' ), 0, 1000 ) );
		if ( $has_invoice && '' === $method ) {
			return 'Please choose how we should pay you, then attach the invoice again.';
		}
		if ( 'ach' === $method || '' === $method ) {
			$detail = '';
		} elseif ( 'portal' === $method ) {
			$detail = preg_match( '#^https?://#i', $detail ) || '' === $detail ? $detail : 'https://' . $detail;
			$detail = preg_match( '/\s/', $detail ) ? '' : esc_url_raw( $detail, array( 'https', 'http' ) );
			if ( ! wp_http_validate_url( $detail ) ) {
				return 'Please enter your full payment link, for example https://pay.example.com/invoice/123' . ( $uploads ? ' (and attach your files again).' : '.' );
			}
		} elseif ( '' === $detail ) {
			return 'Please fill in "' . $methods[ $method ]['ask'] . '"' . ( $uploads ? ' (and attach your files again).' : '.' );
		}
		if ( 'comment' === $do && '' === $comment && ! $uploads && '' === $method ) {
			return 'Please write a comment or attach a file.';
		}

		$files = self::store_uploads( $uploads );
		if ( is_string( $files ) ) {
			return $files;
		}
		$event = self::add_event( $link, 'vendor', $link->vendor_name, $do, $comment, $files, $method, $detail );
		if ( ! $event ) {
			return 'Sorry, that could not be saved. Please try again or email ' . self::mailbox() . '.';
		}
		if ( 'comment' !== $do ) {
			self::set_status( $link, $do );
		}
		self::queue_note( $event );
		return '';
	}

	/** Checks every attached file (type by content, size, count). Returns the list, or an error message. */
	private static function collect_uploads() {
		$types = array( 'pdf' => 'application/pdf', 'jpg|jpeg' => 'image/jpeg', 'png' => 'image/png', 'webp' => 'image/webp', 'gif' => 'image/gif', 'heic' => 'image/heic' );
		$out   = array();
		if ( ! empty( $_POST['relay_upload_error'] ) && is_string( $_POST['relay_upload_error'] ) ) { // phpcs:ignore WordPress.Security
			return sanitize_file_name( wp_unslash( $_POST['relay_upload_error'] ) ) . ' did not upload (15 MB maximum). Please attach your files again.'; // phpcs:ignore WordPress.Security
		}
		foreach ( array( 'invoice', 'photos' ) as $field ) {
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
				if ( UPLOAD_ERR_INI_SIZE === $code || (int) ( $set['size'][ $i ] ?? 0 ) > self::MAX_BYTES ) {
					return $name . ' is too large (15 MB maximum). Please attach your files again.';
				}
				if ( UPLOAD_ERR_OK !== $code || ! is_uploaded_file( $tmp ) ) {
					return $name . ' did not upload. Please attach your files again.';
				}
				$check = wp_check_filetype_and_ext( $tmp, $name, $types );
				if ( empty( $check['type'] ) || empty( $check['ext'] ) ) {
					return $name . ' is not a PDF or photo. Please attach your files again.';
				}
				$out[] = array( 'kind' => 'invoice' === $field ? 'invoice' : 'photo', 'name' => $name, 'tmp' => $tmp, 'mime' => $check['type'], 'ext' => $check['ext'] );
			}
		}
		return count( $out ) > self::MAX_FILES ? 'Please attach at most ' . self::MAX_FILES . ' files at a time.' : $out;
	}

	private static function upload_base() {
		return trailingslashit( wp_upload_dir( null, false )['basedir'] ) . self::UPLOAD_DIR . '/';
	}

	private static function store_uploads( array $uploads ) {
		if ( ! $uploads ) {
			return array();
		}
		$base = self::upload_base();
		$sub  = gmdate( 'Y-m' ) . '/';
		if ( ! wp_mkdir_p( $base . $sub ) ) {
			return 'Sorry, the files could not be saved. Please email them to ' . self::mailbox() . '.';
		}
		// Not browsable or directly downloadable: files are served only through serve_file() with their key.
		if ( ! file_exists( $base . '.htaccess' ) ) {
			file_put_contents( $base . '.htaccess', "<IfModule mod_authz_core.c>\nRequire all denied\n</IfModule>\n<IfModule !mod_authz_core.c>\nDeny from all\n</IfModule>\n" );
			file_put_contents( $base . 'index.html', '' );
		}
		$out = array();
		foreach ( $uploads as $file ) {
			$path = $sub . bin2hex( random_bytes( 16 ) ) . '.' . $file['ext'];
			if ( ! move_uploaded_file( $file['tmp'], $base . $path ) ) {
				return 'Sorry, ' . $file['name'] . ' could not be saved. Please email it to ' . self::mailbox() . '.';
			}
			$out[] = array( 'key' => bin2hex( random_bytes( 16 ) ), 'name' => $file['name'], 'mime' => $file['mime'], 'kind' => $file['kind'], 'path' => $path );
		}
		return $out;
	}

	private static function serve_file( $event_id, $key ) {
		$db    = self::db();
		$event = $db->get_row( $db->prepare( 'SELECT * FROM ' . self::t( 'events' ) . ' WHERE id = %d', $event_id ) );
		foreach ( $event ? self::files_of( $event ) : array() as $file ) {
			$path = self::upload_base() . $file['path'];
			if ( '' === $key || ! hash_equals( (string) $file['key'], $key ) || ! is_file( $path ) ) {
				continue;
			}
			self::page_headers();
			header( 'Content-Type: ' . $file['mime'] );
			header( 'Content-Length: ' . filesize( $path ) );
			header( 'Content-Disposition: inline; filename="' . str_replace( '"', '', $file['name'] ) . '"' );
			header( 'X-Content-Type-Options: nosniff' );
			while ( ob_get_level() ) {
				ob_end_clean();
			}
			readfile( $path );
			exit;
		}
		status_header( 404 );
		nocache_headers();
		header( 'X-AJCore-Page: 1' );
		exit;
	}

	private static function render_page( $link, $error, array $old, $saved ) {
		$db      = self::db();
		$events  = (array) $db->get_results( $db->prepare( 'SELECT * FROM ' . self::t( 'events' ) . ' WHERE link_id = %d ORDER BY id ASC', $link->id ) );
		$methods = self::pay_methods();
		$value   = static function ( $name ) use ( $old ) {
			return is_string( $old[ $name ] ?? null ) ? $old[ $name ] : '';
		};
		$pills = array( 'awaiting' => 'Waiting for your answer', 'accepted' => 'Accepted', 'rejected' => 'Rejected', 'fixed' => 'Fixed' );
		$title = '' !== $link->subject ? $link->subject : 'WO #' . $link->wo_number;
		// The message as emailed, minus the link back to this page.
		$job = str_replace( "\r\n", "\n", $link->body );
		$job = trim( preg_replace( '/^.*(?:\n)?\S*ajra_wo=' . preg_quote( $link->token, '/' ) . '[ \t]*$/m', '', $job ) );

		ob_start();
		?>
		<div class="card head">
			<span class="pill <?php echo esc_attr( $link->status ); ?>"><?php echo esc_html( $pills[ $link->status ] ?? $link->status ); ?></span>
			<h1><?php echo esc_html( $title ); ?></h1>
			<?php if ( $saved && '' === $error ) : ?><p class="ok">Thank you. Your update was sent.</p><?php endif; ?>
			<?php if ( '' !== $error ) : ?><p class="error" role="alert"><?php echo esc_html( $error ); ?></p><?php endif; ?>
		</div>

		<details class="card job" <?php echo 'fixed' === $link->status ? '' : 'open'; ?>><summary>Work order details</summary><div class="sections"><?php
			// One block per paragraph; a block starting with CAPITALS (PROPERTY, BILL TO…) gets that line as its heading.
			foreach ( preg_split( '/\n\s*\n/', $job ) as $section ) {
				$lines   = explode( "\n", trim( $section ), 2 );
				$heading = (bool) preg_match( self::HEADING, $lines[0] );
				echo '<div class="text' . ( $heading ? ' block' : '' ) . '">' . ( $heading ? '<b>' . make_clickable( esc_html( $lines[0] ) ) . "</b>\n" . make_clickable( esc_html( $lines[1] ?? '' ) ) : make_clickable( esc_html( trim( $section ) ) ) ) . '</div>'; // phpcs:ignore WordPress.Security.EscapeOutput
			}
		?></div></details>

		<form class="card update" id="update" method="post" enctype="multipart/form-data" action="<?php echo esc_url( self::link_url( $link ) ); ?>">
			<?php $can_bill = in_array( $link->status, array( 'accepted', 'fixed' ), true ); ?>
			<h2><?php echo esc_html( 'accepted' === $link->status ? 'Finished? Send us the details' : ( 'fixed' === $link->status ? 'Add a comment or invoice' : 'Can you take this job?' ) ); ?></h2>
			<label>Comment
				<textarea name="comment" rows="4" maxlength="5000" placeholder="<?php echo esc_attr( $can_bill ? 'What was done, parts used, anything we should know' : 'When you can come, questions, or why you can’t take it' ); ?>"><?php echo esc_textarea( $value( 'comment' ) ); ?></textarea>
			</label>
			<label>Photos
				<input type="file" name="photos[]" multiple accept="image/*,application/pdf">
			</label>
			<?php if ( $can_bill ) : ?>
				<label>Your invoice (PDF or photo)
					<input type="file" name="invoice[]" id="invoice" multiple accept="application/pdf,image/*">
				</label>
				<label>How should we pay you?
					<select name="pay_method" id="pay">
						<option value="" data-ask="">Choose…</option>
						<?php foreach ( $methods as $key => $method ) : ?>
							<option value="<?php echo esc_attr( $key ); ?>" data-ask="<?php echo esc_attr( $method['ask'] ); ?>" <?php selected( $value( 'pay_method' ), $key ); ?>><?php echo esc_html( $method['label'] ); ?></option>
						<?php endforeach; ?>
					</select>
				</label>
				<p class="hint" id="ach">Please make sure your bank details are on the invoice.</p>
				<label id="detail"><span id="ask">Payment link or details</span>
					<textarea name="pay_detail" rows="2" maxlength="1000"><?php echo esc_textarea( $value( 'pay_detail' ) ); ?></textarea>
				</label>
			<?php endif; ?>
			<div class="buttons">
				<?php if ( in_array( $link->status, array( 'awaiting', 'rejected' ), true ) ) : ?><button class="go" name="do" value="accepted">Accept</button><?php endif; ?>
				<?php if ( 'awaiting' === $link->status ) : ?><button class="no" name="do" value="rejected">Reject</button><?php endif; ?>
				<?php if ( 'accepted' === $link->status ) : ?><button class="go" name="do" value="fixed">Mark Fixed</button><?php endif; ?>
				<button name="do" value="comment"><?php echo esc_html( 'accepted' === $link->status ? 'Send, not finished yet' : ( 'fixed' === $link->status ? 'Send' : 'Send comment only' ) ); ?></button>
			</div>
		</form>

		<?php if ( 'fixed' !== $link->status ) : // phones: the main buttons stay on screen until the form's own are visible ?>
			<div class="bar" id="bar">
				<?php if ( 'accepted' === $link->status ) : ?><a class="go" href="#update">Mark Fixed / Send Invoice</a><?php else : ?>
					<button class="go" form="update" name="do" value="accepted">Accept</button>
					<?php if ( 'awaiting' === $link->status ) : ?><button class="no" form="update" name="do" value="rejected">Reject</button><?php endif; ?>
				<?php endif; ?>
			</div>
		<?php endif; ?>

		<div class="card timeline">
			<h2>Timeline</h2>
			<ol>
			<?php
			$verbs = array( 'sent' => 'sent this work order', 'accepted' => 'accepted', 'rejected' => 'rejected', 'fixed' => 'marked it fixed', 'comment' => 'commented' );
			foreach ( $events as $event ) :
				// Staff show as the office, not by name; the emailed text is already under Work order details.
				?>
				<li>
					<b><?php echo esc_html( 'vendor' === $event->actor ? $event->actor_name : self::sender_name() ); ?></b> <?php echo esc_html( 'staff' === $event->actor && 'accepted' === $event->type ? 'marked it accepted for you' : ( $verbs[ $event->type ] ?? $event->type ) ); ?>
					<small><?php echo esc_html( get_date_from_gmt( $event->created_at, 'M j, Y g:i A' ) ); ?></small>
					<?php if ( 'sent' !== $event->type && '' !== $event->body ) : ?><div class="text"><?php echo esc_html( $event->body ); ?></div><?php endif; ?>
					<?php if ( '' !== $event->pay_method ) : ?><div class="text">Pay by: <?php echo esc_html( ( $methods[ $event->pay_method ]['label'] ?? '' ) . ( '' !== $event->pay_detail ? ' · ' . $event->pay_detail : '' ) ); ?></div><?php endif; ?>
					<?php foreach ( self::files_of( $event ) as $file ) : ?>
						<div><a href="<?php echo esc_url( self::file_url( $event, $link, $file ) ); ?>" target="_blank" rel="noopener"><?php echo esc_html( ( 'invoice' === $file['kind'] ? 'Invoice: ' : '' ) . $file['name'] ); ?></a></div>
					<?php endforeach; ?>
				</li>
			<?php endforeach; ?>
			</ol>
		</div>
		<script>
		(function () {
			var pay = document.getElementById('pay');
			if (pay) {
				var invoice = document.getElementById('invoice'), detail = document.getElementById('detail');
				var sync = function () {
					var ask = pay.options[pay.selectedIndex].getAttribute('data-ask');
					detail.hidden = !ask;
					detail.querySelector('textarea').required = !!ask;
					document.getElementById('ask').textContent = ask;
					document.getElementById('ach').hidden = pay.value !== 'ach';
					pay.required = invoice.files.length > 0;
				};
				pay.addEventListener('change', sync);
				invoice.addEventListener('change', sync);
				sync();
			}
			var form = document.querySelector('form'), sent = false;
			form.addEventListener('submit', function (event) {
				if (sent) { event.preventDefault(); return; }
				sent = true;
				if (event.submitter) { event.submitter.textContent = 'Sending…'; }
			});
			window.addEventListener('pageshow', function () { sent = false; });
			var bar = document.getElementById('bar');
			if (bar && 'IntersectionObserver' in window) {
				new IntersectionObserver(function (entries) { bar.hidden = entries[0].isIntersecting; }).observe(form.querySelector('.buttons'));
			}
		})();
		</script>
		<?php
		self::render_shell( $title, '<div class="layout">' . ob_get_clean() . '</div>' );
	}

	private static function render_shell( $title, $html ) {
		?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
<meta name="robots" content="noindex, nofollow">
<title><?php echo esc_html( $title ); ?></title>
<style>
*{box-sizing:border-box}[hidden]{display:none!important}
body{margin:0;background:#f3f4f6;color:#1f2937;font:16px/1.5 system-ui,-apple-system,"Segoe UI",sans-serif}
main{max-width:1280px;margin:0 auto;padding:16px}
.layout{display:flex;flex-direction:column;padding-bottom:80px}
.card{background:#fff;border:1px solid #e5e7eb;border-radius:10px;padding:18px;margin-bottom:16px}
h1{font-size:20px;line-height:1.3;margin:10px 0 0}h2{font-size:17px;margin:0 0 12px}
.text{white-space:pre-line;overflow-wrap:anywhere}summary{cursor:pointer;font-weight:600;margin-bottom:8px}
.pill{display:inline-block;border-radius:99px;padding:2px 10px;font-size:13px;font-weight:600;background:#fef3c7;color:#92400e}
.pill.accepted{background:#dbeafe;color:#1e40af}.pill.fixed{background:#dcfce7;color:#166534}.pill.rejected{background:#fee2e2;color:#991b1b}
label{display:block;font-weight:600;font-size:14px;margin-bottom:14px}
textarea,select,input[type=file]{display:block;width:100%;margin-top:4px;padding:10px;font:inherit;font-weight:400;border:1px solid #9ca3af;border-radius:8px;background:#fff;color:inherit}
.hint{font-size:14px;color:#4b5563;margin:-6px 0 14px}
.buttons{display:flex;flex-wrap:wrap;gap:10px}button{flex:1 1 150px;min-height:46px;padding:10px 14px;font:inherit;font-weight:600;border:1px solid #9ca3af;border-radius:8px;background:#fff;color:#1f2937;cursor:pointer}
button.go{background:#15803d;border-color:#15803d;color:#fff}button.no{border-color:#b91c1c;color:#b91c1c}
.ok{background:#dcfce7;color:#166534;padding:10px;border-radius:8px}.error{background:#fee2e2;color:#991b1b;padding:10px;border-radius:8px}
ol{list-style:none;margin:0;padding:0}li{border-left:2px solid #d1d5db;padding:0 0 14px 14px}small{color:#6b7280;margin-left:6px}a{color:#1d4ed8;overflow-wrap:anywhere}

.sections{display:grid;grid-template-columns:repeat(auto-fit,minmax(min(100%,260px),1fr));gap:14px 28px}.sections>.text{grid-column:1/-1}.sections>.block{grid-column:auto}
.bar{position:fixed;left:0;right:0;bottom:0;z-index:5;display:flex;gap:10px;padding:10px 16px calc(10px + env(safe-area-inset-bottom));background:#fff;border-top:1px solid #d1d5db}
.bar a.go{flex:1;text-align:center;min-height:46px;padding:10px 14px;border-radius:8px;background:#15803d;color:#fff;font-weight:600;text-decoration:none}
@media(min-width:900px){main{padding:24px}.bar{display:none}h1{font-size:24px}
.layout{display:grid;grid-template-columns:minmax(0,1fr) 400px;grid-template-rows:auto auto 1fr;grid-template-areas:"head head" "job update" "timeline update";column-gap:20px;align-items:start;padding-bottom:0}
.head{grid-area:head}.job{grid-area:job}.timeline{grid-area:timeline}.update{grid-area:update;position:sticky;top:16px}}
</style>
</head>
<body><main><?php echo $html; // phpcs:ignore WordPress.Security.EscapeOutput -- built and escaped above ?></main></body>
</html>
		<?php
	}
}
