<?php
/**
 * Client Portal > CMRA: the commercial mail receiving agency side of the business (private mailboxes).
 * The one place where staff check a mailbox customer's documents and fill in PS Form 1583 (field set ported from the old
 * NAC Insiders CMRA screens). The customer page in AJOps only shows a summary of the same record; see
 * AJCore_RA_CMRA_Record for how it is stored, its history and the file names.
 * USPS has no public API for the CMRA Customer Registration Database, so entering it there is done by hand and dated here.
 */

if ( ! defined( 'WPINC' ) ) {
	die;
}

class AJCore_RA_CMRA {

	const TAB = 'ra-cmra';

	public static function init() {
		add_filter( 'ajcore_admin_portal_tabs', array( __CLASS__, 'admin_tab' ), 9 );
		add_action( 'ajcore_admin_portal_tab_render', array( __CLASS__, 'render_admin_tab' ) );
		add_action( 'admin_post_ajcore_ra_cmra_save', array( __CLASS__, 'handle_save' ) );
		add_action( 'rest_api_init', array( __CLASS__, 'register_routes' ) );
		add_filter( 'ajcore_ops_counts', array( __CLASS__, 'filter_counts' ) );
		add_filter( 'ajcore_endpoint_catalog', array( __CLASS__, 'catalog' ) );
	}

	const STATUSES = array( 'none' => 'Not on file', 'sent' => 'Sent', 'received' => 'Received', 'notarized' => 'Notarized / complete' );

	/** Where a mailbox stands, in the order staff work through them. */
	const STAGES = array(
		'review'  => 'Review documents',
		'update'  => 'Update at USPS',
		'ready'   => 'Ready for USPS',
		'missing' => 'Information missing',
		'done'    => 'Entered at USPS',
		'closed'  => 'Closed',
	);

	/** Fields picked from the documents USPS accepts. */
	private static function options( $key ) {
		return preg_match( '/_photo_id_type$/', $key ) ? AJCore_RA_VO_Onboarding::accepted( 'photo_id' ) : ( preg_match( '/_address_id_type$/', $key ) ? AJCore_RA_VO_Onboarding::accepted( 'address' ) : array() );
	}

	/** PS Form 1583 fields by section: key => label override or '' (label is derived from the key). 'type': date|check|area|text. */
	private static function sections() {
		$f = static function ( array $keys ) {
			$out = array();
			foreach ( $keys as $k ) {
				$type = 'text';
				if ( preg_match( '/(_date|_expiration|_expires|pmb_opened_date|pmb_closed_date)$/', $k ) ) {
					$type = 'date';
				} elseif ( preg_match( '/court_order|seal_present/', $k ) ) {
					$type = 'check';
				} elseif ( 'additional_recipients' === $k ) {
					$type = 'area';
				}
				$out[ $k ] = $type;
			}
			return $out;
		};
		return array(
			'Mailbox'            => $f( array( 'pmb_opened_date', 'pmb_closed_date', 'cmra_pmb_number', 'cmra_delivery_street', 'cmra_city', 'cmra_state', 'cmra_zip4', 'service_type' ) ),
			'Applicant'          => $f( array( 'applicant_last_name', 'applicant_first_name', 'applicant_middle_initial', 'applicant_phone', 'applicant_email', 'applicant_home_street', 'applicant_home_city', 'applicant_home_state', 'applicant_home_zip4', 'applicant_home_country', 'applicant_court_order_protected', 'applicant_court_order_attached' ) ),
			'Authorized person'  => $f( array( 'authorized_last_name', 'authorized_first_name', 'authorized_middle_initial', 'authorized_phone', 'authorized_email', 'authorized_home_street', 'authorized_home_city', 'authorized_home_state', 'authorized_home_zip4', 'authorized_home_country' ) ),
			'Mail transfer'      => $f( array( 'mail_transfer_street', 'mail_transfer_city', 'mail_transfer_state', 'mail_transfer_zip4', 'mail_transfer_country', 'mail_transfer_phone', 'mail_transfer_email' ) ),
			'Business'           => $f( array( 'business_name', 'business_type', 'business_street', 'business_city', 'business_state', 'business_zip4', 'business_country', 'business_phone', 'business_place_of_registration' ) ),
			'Applicant ID'       => $f( array( 'applicant_photo_id_name', 'applicant_photo_id_number', 'applicant_photo_id_issuing_entity', 'applicant_photo_id_expiration', 'applicant_photo_id_type', 'applicant_address_id_name', 'applicant_address_id_street', 'applicant_address_id_city', 'applicant_address_id_state', 'applicant_address_id_zip4', 'applicant_address_id_country', 'applicant_address_id_type' ) ),
			'Authorized person ID' => $f( array( 'authorized_photo_id_name', 'authorized_photo_id_number', 'authorized_photo_id_issuing_entity', 'authorized_photo_id_expiration', 'authorized_photo_id_type', 'authorized_address_id_name', 'authorized_address_id_street', 'authorized_address_id_city', 'authorized_address_id_state', 'authorized_address_id_zip4', 'authorized_address_id_country', 'authorized_address_id_type' ) ),
			'Other recipients'   => $f( array( 'additional_recipients' ) ),
			'Signatures'         => $f( array( 'applicant_signature', 'applicant_signature_date', 'cmra_signature', 'cmra_signature_date' ) ),
			'Notary'             => $f( array( 'notary_state', 'notary_county', 'notary_date', 'notary_applicant_name', 'notary_signature', 'notary_commission_expires', 'notary_official_seal_present' ) ),
		);
	}

	private static function label( $key ) {
		$words = array_map( static function ( $w ) {
			return in_array( $w, array( 'cmra', 'pmb', 'id', 'zip4' ), true ) ? strtoupper( $w ) : ucfirst( $w );
		}, explode( '_', $key ) );
		return implode( ' ', $words );
	}

	private static function url( $args = array() ) {
		return add_query_arg( array_merge( array( 'page' => 'ajforms-client-portal', 'tab' => self::TAB ), $args ), admin_url( 'admin.php' ) );
	}

	/**
	 * Saves a mailbox. $input:
	 *   fields            key => value for every field in sections()
	 *   form_1583_status, form_1583_date
	 *   files             optional: document column => file ID, for a different current file
	 *   reviewed          optional: document column => file ID the reviewer had on screen
	 *   usps_date         optional: the day it was entered at USPS; '' clears it
	 *
	 * @return true|WP_Error
	 */
	public static function save_record( $cid, array $input ) {
		$ctx      = AJCore_RA_CMRA_Record::ctx();
		$customer = $ctx ? AJCore_RA_CMRA_Record::customer( $cid ) : null;
		$row      = $ctx ? AJCore_RA_CMRA_Record::row( $cid ) : null;
		if ( ! $ctx ) {
			return new WP_Error( 'unavailable', 'Mailboxes are not available.', array( 'status' => 500 ) );
		}
		if ( ! $customer && ! $row ) {
			return new WP_Error( 'not_found', 'Customer not found.', array( 'status' => 404 ) );
		}
		$fields = is_array( $input['fields'] ?? null ) ? $input['fields'] : array();
		$rec    = array();
		$labels = array();
		foreach ( self::sections() as $sec ) {
			foreach ( $sec as $key => $type ) {
				$raw = is_scalar( $fields[ $key ] ?? '' ) ? (string) ( $fields[ $key ] ?? '' ) : '';
				if ( 'check' === $type ) {
					$rec[ $key ] = $raw ? '1' : '';
				} elseif ( 'area' === $type ) {
					$rec[ $key ] = sanitize_textarea_field( $raw );
				} elseif ( 'date' === $type ) {
					$rec[ $key ] = preg_match( '/^\d{4}-\d{2}-\d{2}$/', $raw ) ? $raw : '';
				} else {
					$rec[ $key ] = sanitize_text_field( $raw );
				}
				$labels[ $key ] = self::label( $key );
			}
		}
		$status = sanitize_key( (string) ( $input['form_1583_status'] ?? '' ) );
		$date   = (string) ( $input['form_1583_date'] ?? '' );
		$data   = array(
			'form_1583_status' => isset( self::STATUSES[ $status ] ) ? $status : 'none',
			'form_1583_date'   => preg_match( '/^\d{4}-\d{2}-\d{2}$/', $date ) ? $date : null,
		);
		// Fields with a column are saved there and nowhere else.
		foreach ( AJCore_RA_CMRA_Record::COLUMNS as $field => $col ) {
			$data[ $col ] = '' === $rec[ $field ] && preg_match( '/_date$/', $col ) ? null : $rec[ $field ];
			unset( $rec[ $field ], $labels[ $field ] );
		}
		if ( is_array( $input['files'] ?? null ) && $input['files'] ) {
			$own = $customer ? array_column( AJCore_RA_CMRA_Record::files( $customer['email'] ), 'category', 'id' ) : array();
			foreach ( AJCore_RA_CMRA_Record::documents() as $column => $document ) {
				if ( ! isset( $input['files'][ $column ] ) ) {
					continue;
				}
				$file_id = absint( $input['files'][ $column ] );
				if ( $file_id && ( $own[ $file_id ] ?? '' ) !== $document['category'] ) {
					return new WP_Error( 'invalid_file', $document['label'] . ': that file does not belong to this customer.', array( 'status' => 400 ) );
				}
				$data[ $column ] = $file_id;
			}
		}
		$extra              = $row ? $row['extra'] : array();
		$extra['form_1583'] = array_filter( $rec, 'strlen' );
		if ( is_array( $input['reviewed'] ?? null ) ) {
			$extra = AJCore_RA_CMRA_Record::mark_reviewed( $extra, $input['reviewed'], AJCore_RA_CMRA_Record::who() );
		}
		$data['extra'] = wp_json_encode( $extra );
		$saved         = $row ? $ctx['db']->update( $ctx['table'], $data, array( 'customer_id' => $cid ) ) : $ctx['db']->insert( $ctx['table'], array( 'customer_id' => $cid ) + $data );
		if ( false === $saved ) {
			return new WP_Error( 'save_failed', 'Could not save the mailbox.', array( 'status' => 500 ) );
		}
		AJCore_RA_CMRA_Record::changed( $cid, $row ? $row : array(), null, $labels );
		if ( is_array( $input['reviewed'] ?? null ) ) {
			AJCore_RA_CMRA_Record::log( $cid, 'change', 'Documents reviewed' );
		}
		if ( isset( $input['usps_date'] ) ) {
			$usps  = preg_match( '/^\d{4}-\d{2}-\d{2}$/', (string) $input['usps_date'] ) ? (string) $input['usps_date'] : '';
			$after = AJCore_RA_CMRA_Record::row( $cid );
			$extra = AJCore_RA_CMRA_Record::mark_usps( $after, AJCore_RA_CMRA_Record::form( $after ), $usps, AJCore_RA_CMRA_Record::who() );
			$ctx['db']->update( $ctx['table'], array( 'extra' => wp_json_encode( $extra ) ), array( 'customer_id' => $cid ) );
			AJCore_RA_CMRA_Record::log( $cid, 'change', $usps ? 'Entered at USPS on ' . mysql2date( 'm/d/Y', $usps ) : 'USPS entry date cleared' );
		}
		return true;
	}

	public static function handle_save() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'Not allowed.', 'ajcore-ra' ) );
		}
		check_admin_referer( 'ajcore_ra_cmra_save' );
		$post  = wp_unslash( $_POST ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput -- save_record() cleans each field.
		$cid   = sanitize_text_field( (string) ( $post['customer_id'] ?? '' ) );
		$input = array( 'fields' => $post['f'] ?? array(), 'form_1583_status' => $post['form_1583_status'] ?? '', 'form_1583_date' => $post['form_1583_date'] ?? '' );
		if ( ! empty( $post['reviewed'] ) ) {
			$input['reviewed'] = (array) ( $post['seen'] ?? array() );
		}
		if ( ( $post['usps_date'] ?? '' ) !== ( $post['usps_was'] ?? '' ) || ! empty( $post['usps_again'] ) ) {
			$input['usps_date'] = (string) ( $post['usps_date'] ?? '' );
		}
		$res = self::save_record( $cid, $input );
		if ( ! is_wp_error( $res ) && ! empty( $post['note'] ) ) {
			AJCore_RA_CMRA_Record::log( $cid, 'note', sanitize_textarea_field( (string) $post['note'] ) );
		}
		wp_safe_redirect( self::url( is_wp_error( $res ) ? array( 'pmb' => $cid, 'failed' => rawurlencode( $res->get_error_message() ) ) : array( 'pmb' => $cid, 'saved' => 1 ) ) );
		exit;
	}

	// ------------------------------------------------------------------ REST + counts (AJOps, iOS)

	/** @return array<int,array<string,mixed>> Customers with a mailbox, or with its paperwork under way; those needing work first. */
	private static function mailbox_summaries() {
		$ctx = AJCore_RA_CMRA_Record::ctx();
		if ( ! $ctx ) {
			return array();
		}
		$rows  = (array) $ctx['db']->get_results( "SELECT * FROM `{$ctx['table']}` WHERE pmb_number <> '' OR id_file_id > 0 OR address_proof_file_id > 0 OR form_1583_file_id > 0 OR form_1583_status NOT IN ('', 'none') ORDER BY pmb_number = '', CAST(pmb_number AS UNSIGNED), pmb_number", ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL
		$names = class_exists( 'AJCore_RA_Website' ) ? AJCore_RA_Website::customers() : array();
		$today = current_time( 'Y-m-d' );
		$soon  = gmdate( 'Y-m-d', strtotime( $today . ' +60 days' ) );
		$order = array_flip( array_keys( self::STAGES ) );
		$out   = array();
		foreach ( $rows as $i => $row ) {
			$r    = AJCore_RA_CMRA_Record::decoded( $row );
			$cid  = (string) $r['customer_id'];
			$name = (string) ( $names[ $cid ]['name'] ?? '' );
			if ( '' === $name ) {
				$customer = AJCore_RA_CMRA_Record::customer( $cid );
				$name     = $customer ? $customer['name'] : $cid;
			}
			$form  = AJCore_RA_CMRA_Record::form( $r );
			$stage = AJCore_RA_CMRA_Record::stage( $r, $form );
			$e     = (string) ( $form['applicant_photo_id_expiration'] ?? '' );
			$out[] = array(
				'customer_id'      => $cid,
				'name'             => $name,
				'pmb'              => (string) $r['pmb_number'],
				'mailbox_since'    => (string) ( $form['pmb_opened_date'] ?? '' ),
				'id_type'          => (string) $r['id_type'],
				'id_issuer'        => (string) $r['id_issuer'],
				'id_expires'       => $e,
				'id_expired'       => '' !== $e && $e < $today,
				'id_expiring_soon' => '' !== $e && $e >= $today && $e <= $soon,
				'form_1583_status' => (string) ( $r['form_1583_status'] ?: 'none' ),
				'form_1583_date'   => (string) $r['form_1583_date'],
				'stage'            => $stage,
				'stage_label'      => self::STAGES[ $stage ],
				'missing'          => AJCore_RA_CMRA_Record::missing( $r, $form ),
				'_sort'            => $order[ $stage ] * 100000 + $i,
			);
		}
		usort( $out, static function ( $a, $b ) {
			return $a['_sort'] <=> $b['_sort'];
		} );
		return array_map( static function ( $m ) {
			unset( $m['_sort'] );
			return $m;
		}, $out );
	}

	/** Values already known from the customer record; shown for staff to confirm, never saved by themselves. */
	private static function suggestions( $customer ) {
		if ( ! $customer ) {
			return array();
		}
		$person = '' !== $customer['person'] ? $customer['person'] : ( '' === $customer['business'] ? $customer['name'] : '' );
		$words  = array_values( array_filter( explode( ' ', $person ) ) );
		$last   = count( $words ) > 1 ? array_pop( $words ) : '';
		$middle = count( $words ) > 1 && preg_match( '/^[A-Za-z]\.?$/', end( $words ) ) ? rtrim( array_pop( $words ), '.' ) : '';
		// "1914 J N Pease Pl., Charlotte, NC 28262"
		$office = preg_match( '/^(.+), ([^,]+), ([A-Z]{2}) ([\d-]+)$/', AJCore_RA_VO_Onboarding::OFFICE, $m ) ? $m : array_fill( 0, 5, '' );
		return array_filter( array(
			'cmra_delivery_street'     => $office[1],
			'cmra_city'                => $office[2],
			'cmra_state'               => $office[3],
			'cmra_zip4'                => $office[4],
			'applicant_first_name'     => implode( ' ', $words ),
			'applicant_middle_initial' => $middle,
			'applicant_last_name'      => $last,
			'applicant_email'          => $customer['email'],
			'applicant_phone'          => $customer['phone'],
			'business_name'            => $customer['business'],
		), 'strlen' );
	}

	/** Everything the record page shows; null when there is no such customer. */
	private static function record( $cid ) {
		$row      = AJCore_RA_CMRA_Record::row( $cid );
		$customer = AJCore_RA_CMRA_Record::customer( $cid );
		if ( ! $row && ! $customer ) {
			return null;
		}
		$row     = $row ? $row : array( 'customer_id' => $cid, 'extra' => array() );
		$form    = AJCore_RA_CMRA_Record::form( $row );
		$name    = $customer ? $customer['name'] : $cid;
		$suggest = self::suggestions( $customer );

		$sections = array();
		foreach ( self::sections() as $title => $fields ) {
			$list = array();
			foreach ( $fields as $key => $type ) {
				$value   = (string) ( $form[ $key ] ?? '' );
				$options = self::options( $key );
				$field   = array( 'key' => $key, 'label' => self::label( $key ), 'type' => $options ? 'select' : $type, 'value' => $value );
				if ( $options ) {
					$field['options'] = '' === $value || in_array( $value, $options, true ) ? $options : array_merge( $options, array( $value ) );
				}
				if ( '' === $value && isset( $suggest[ $key ] ) ) {
					$field['suggest'] = $suggest[ $key ];
				}
				$list[] = $field;
			}
			$sections[] = array( 'title' => $title, 'fields' => $list );
		}

		$files      = $customer ? AJCore_RA_CMRA_Record::files( $customer['email'] ) : array();
		$titles     = AJCore_RA_CMRA_Record::titles( $row, $name, $files );
		$unreviewed = AJCore_RA_CMRA_Record::unreviewed( $row );
		$documents  = array();
		foreach ( AJCore_RA_CMRA_Record::documents() as $column => $document ) {
			$list = array();
			foreach ( array_reverse( $files ) as $file ) {
				if ( $file['category'] !== $document['category'] ) {
					continue;
				}
				$id     = (int) $file['id'];
				$list[] = array(
					'id'       => $id,
					'title'    => (string) $file['title'],
					'url'      => (string) wp_get_attachment_url( (int) $file['attachment_id'] ),
					'mime'     => (string) get_post_mime_type( (int) $file['attachment_id'] ),
					'uploaded' => substr( (string) $file['created_at'], 0, 10 ),
					'old'      => 0 === strpos( $titles[ $id ], 'OLD - ' ),
					'info'     => AJCore_RA_CMRA_Record::describe( (array) ( $row['extra']['docs'][ $id ] ?? array() ) ),
				);
			}
			$documents[] = array(
				'column'     => $column,
				'label'      => $document['label'],
				'current_id' => (int) ( $row[ $column ] ?? 0 ),
				'reviewed'   => ! in_array( $column, $unreviewed, true ),
				'files'      => $list,
			);
		}

		$stage = AJCore_RA_CMRA_Record::stage( $row, $form );
		return array(
			'mailbox'   => array(
				'customer_id'      => $cid,
				'name'             => $name,
				'pmb'              => (string) ( $form['cmra_pmb_number'] ?? '' ),
				'form_1583_status' => (string) ( ( $row['form_1583_status'] ?? '' ) ?: 'none' ),
				'form_1583_date'   => (string) ( $row['form_1583_date'] ?? '' ),
				'stage'            => $stage,
				'stage_label'      => self::STAGES[ $stage ],
				'missing'          => AJCore_RA_CMRA_Record::missing( $row, $form ),
				'profile_note'     => (string) ( $row['notes'] ?? '' ),
				'reviewed_at'      => (string) ( $row['extra']['review']['at'] ?? '' ),
				'reviewed_by'      => (string) ( $row['extra']['review']['by'] ?? '' ),
				'usps_date'        => (string) ( $row['extra']['usps']['date'] ?? '' ),
				'usps_by'          => (string) ( $row['extra']['usps']['by'] ?? '' ),
			),
			'sections'  => $sections,
			'documents' => $documents,
			'history'   => self::history( $cid ),
		);
	}

	private static function history( $cid ) {
		return array_map( static function ( $h ) {
			return array( 'id' => (int) $h['id'], 'kind' => $h['kind'], 'body' => $h['body'], 'user' => $h['user_name'], 'at' => str_replace( ' ', 'T', $h['created_at'] ) . 'Z' );
		}, AJCore_RA_CMRA_Record::history( $cid ) );
	}

	public static function rest_list() {
		return rest_ensure_response( array( 'mailboxes' => self::mailbox_summaries() ) );
	}

	public static function rest_record( WP_REST_Request $request ) {
		$record = self::record( sanitize_text_field( (string) $request['id'] ) );
		return $record ? rest_ensure_response( $record ) : new WP_Error( 'not_found', 'Customer not found.', array( 'status' => 404 ) );
	}

	public static function rest_save( WP_REST_Request $request ) {
		$input = array();
		foreach ( array( 'fields', 'form_1583_status', 'form_1583_date', 'files', 'reviewed', 'usps_date' ) as $key ) {
			if ( null !== $request->get_param( $key ) ) {
				$input[ $key ] = $request->get_param( $key );
			}
		}
		if ( ! is_array( $input['fields'] ?? null ) ) {
			return new WP_Error( 'missing_fields', 'The form fields are missing.', array( 'status' => 400 ) ); // saving without them would empty the form
		}
		$res = self::save_record( sanitize_text_field( (string) $request['id'] ), $input );
		return is_wp_error( $res ) ? $res : rest_ensure_response( array( 'success' => true ) );
	}

	public static function rest_note( WP_REST_Request $request ) {
		$cid  = sanitize_text_field( (string) $request['id'] );
		$note = sanitize_textarea_field( (string) $request->get_param( 'note' ) );
		if ( '' === trim( $note ) || ! ( AJCore_RA_CMRA_Record::customer( $cid ) || AJCore_RA_CMRA_Record::row( $cid ) ) ) {
			return new WP_Error( 'invalid_note', 'Write a note first.', array( 'status' => 400 ) );
		}
		if ( ! AJCore_RA_CMRA_Record::log( $cid, 'note', $note ) ) {
			return new WP_Error( 'note_failed', 'Could not save the note.', array( 'status' => 500 ) );
		}
		return rest_ensure_response( array( 'history' => self::history( $cid ) ) );
	}

	public static function register_routes() {
		$ns  = AJCore_Extensions::rest_namespace();
		$ops = array( 'AJCore_Extensions', 'can_manage_ops' );
		register_rest_route( $ns, '/ops/cmra/mailboxes', array( 'methods' => WP_REST_Server::READABLE, 'callback' => array( __CLASS__, 'rest_list' ), 'permission_callback' => $ops ) );
		register_rest_route( $ns, '/ops/cmra/mailboxes/(?P<id>[A-Za-z0-9_\-]+)', array(
			array( 'methods' => WP_REST_Server::READABLE, 'callback' => array( __CLASS__, 'rest_record' ), 'permission_callback' => $ops ),
			array( 'methods' => WP_REST_Server::CREATABLE, 'callback' => array( __CLASS__, 'rest_save' ), 'permission_callback' => $ops ),
		) );
		register_rest_route( $ns, '/ops/cmra/mailboxes/(?P<id>[A-Za-z0-9_\-]+)/notes', array( 'methods' => WP_REST_Server::CREATABLE, 'callback' => array( __CLASS__, 'rest_note' ), 'permission_callback' => $ops ) );
	}

	public static function catalog( $catalog ) {
		foreach ( array(
			array( 'GET', '/ops/cmra/mailboxes', 'Mailbox customers with their next step.' ),
			array( 'GET', '/ops/cmra/mailboxes/{id}', 'One mailbox: PS Form 1583 fields, documents, history.' ),
			array( 'POST', '/ops/cmra/mailboxes/{id}', 'Save the form, current files, review and USPS entry date.' ),
			array( 'POST', '/ops/cmra/mailboxes/{id}/notes', 'Add a note to the history.' ),
		) as $r ) {
			$catalog[] = array( 'surface' => 'OPS', 'method' => $r[0], 'path' => $r[1], 'auth' => 'Admin', 'purpose' => $r[2], 'app' => 'AJOps CMRA' );
		}
		return $catalog;
	}

	/** AJOps menu number: mailboxes with documents to review. */
	public static function filter_counts( $counts ) {
		$counts['cmra'] = array( 'value' => count( wp_list_filter( self::mailbox_summaries(), array( 'stage' => 'review' ) ) ), 'label' => 'Documents to review', 'alert' => true );
		return $counts;
	}

	public static function admin_tab( $tabs ) {
		$tabs[ self::TAB ] = array( 'label' => __( 'CMRA', 'ajcore-ra' ) );
		return $tabs;
	}

	public static function render_admin_tab( $tab ) {
		if ( self::TAB === $tab ) {
			self::render();
		}
	}

	private static function shown_date( $date ) {
		return '' !== (string) $date ? mysql2date( get_option( 'date_format' ), (string) $date ) : '—';
	}

	private static function render() {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}
		if ( ! empty( $_GET['pmb'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification
			self::render_detail( sanitize_text_field( wp_unslash( $_GET['pmb'] ) ) ); // phpcs:ignore WordPress.Security.NonceVerification
			return;
		}
		$rows   = self::mailbox_summaries();
		$stages = array_count_values( array_column( $rows, 'stage' ) );
		$colors = array( 'review' => '#b32d2e', 'update' => '#996800', 'ready' => '#2271b1', 'missing' => '#996800', 'done' => '#00a32a', 'closed' => '#646970' );
		$chip   = static function ( $n, $label, $color ) {
			echo '<span style="display:inline-block;margin:0 8px 6px 0;padding:4px 10px;border-radius:8px;background:#f6f7f7;border:1px solid #dcdcde"><b style="font-size:15px;color:' . esc_attr( $n ? $color : '#1d2327' ) . '">' . (int) $n . '</b> ' . esc_html( $label ) . '</span>';
		};

		echo '<div style="max-width:1200px"><p style="margin:12px 0">';
		foreach ( self::STAGES as $key => $label ) {
			$chip( $stages[ $key ] ?? 0, $label, $colors[ $key ] );
		}
		$chip( count( array_filter( array_column( $rows, 'id_expired' ) ) ), 'ID expired', '#b32d2e' );
		$chip( count( array_filter( array_column( $rows, 'id_expiring_soon' ) ) ), 'ID expires in 60 days', '#996800' );
		echo '</p>';
		if ( ! $rows ) {
			echo '<p style="color:#646970">' . esc_html__( 'No mailboxes yet.', 'ajcore-ra' ) . '</p></div>';
			return;
		}
		echo '<table class="widefat striped" style="font-size:13px"><thead><tr>';
		foreach ( array( 'PMB', 'Customer', 'Next step', 'Mailbox since', 'ID', 'ID expires', 'Form 1583' ) as $h ) {
			echo '<th>' . esc_html( $h ) . '</th>';
		}
		echo '</tr></thead><tbody>';
		foreach ( $rows as $r ) {
			echo '<tr><td><b><a href="' . esc_url( self::url( array( 'pmb' => $r['customer_id'] ) ) ) . '">' . esc_html( $r['pmb'] ?: 'Not assigned' ) . '</a></b></td><td>' . esc_html( $r['name'] ) . '</td>';
			echo '<td title="' . esc_attr( implode( ', ', $r['missing'] ) ) . '" style="color:' . esc_attr( $colors[ $r['stage'] ] ) . ';font-weight:600">' . esc_html( $r['stage_label'] . ( 'missing' === $r['stage'] ? ' (' . count( $r['missing'] ) . ')' : '' ) ) . '</td>';
			echo '<td>' . esc_html( self::shown_date( $r['mailbox_since'] ) ) . '</td><td>' . esc_html( implode( ' · ', array_filter( array( $r['id_type'], $r['id_issuer'] ) ) ) ?: '—' ) . '</td>';
			echo '<td style="' . ( $r['id_expired'] ? 'color:#b32d2e;font-weight:600' : ( $r['id_expiring_soon'] ? 'color:#996800;font-weight:600' : '' ) ) . '">' . esc_html( self::shown_date( $r['id_expires'] ) . ( $r['id_expired'] ? ' · expired' : '' ) ) . '</td>';
			echo '<td>' . esc_html( ( self::STATUSES[ $r['form_1583_status'] ] ?? $r['form_1583_status'] ) . ( $r['form_1583_date'] ? ' · ' . self::shown_date( $r['form_1583_date'] ) : '' ) ) . '</td></tr>';
		}
		echo '</tbody></table></div>';
	}

	private static function render_detail( $cid ) {
		$record = self::record( $cid );
		echo '<div style="max-width:1100px">';
		echo '<p style="margin:12px 0"><a href="' . esc_url( self::url() ) . '">&larr; ' . esc_html__( 'All mailboxes', 'ajcore-ra' ) . '</a></p>';
		if ( ! $record ) {
			echo '<p>' . esc_html__( 'Customer not found.', 'ajcore-ra' ) . '</p></div>';
			return;
		}
		$m = $record['mailbox'];
		// phpcs:disable WordPress.Security.NonceVerification
		if ( ! empty( $_GET['saved'] ) ) {
			echo '<div class="notice notice-success inline"><p>' . esc_html__( 'Saved.', 'ajcore-ra' ) . '</p></div>';
		} elseif ( ! empty( $_GET['failed'] ) ) {
			echo '<div class="notice notice-error inline"><p>' . esc_html( sanitize_text_field( wp_unslash( $_GET['failed'] ) ) ) . '</p></div>';
		}
		// phpcs:enable
		echo '<h2 style="margin:6px 0">' . esc_html( ( '' !== $m['pmb'] ? 'PMB ' . preg_replace( '/^\s*pmb[\s#:.-]*/i', '', $m['pmb'] ) . ' · ' : '' ) . $m['name'] ) . '</h2>';
		echo '<p style="margin:0 0 12px"><b>' . esc_html( $m['stage_label'] ) . '</b>' . ( $m['missing'] ? ' · Missing: ' . esc_html( implode( ', ', $m['missing'] ) ) : '' ) . '</p>';
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
		wp_nonce_field( 'ajcore_ra_cmra_save' );
		echo '<input type="hidden" name="action" value="ajcore_ra_cmra_save"><input type="hidden" name="customer_id" value="' . esc_attr( $cid ) . '">';

		echo '<table class="widefat" style="margin-bottom:10px"><tbody>';
		foreach ( $record['documents'] as $d ) {
			echo '<tr><td style="width:130px"><b>' . esc_html( $d['label'] ) . '</b><input type="hidden" name="seen[' . esc_attr( $d['column'] ) . ']" value="' . (int) $d['current_id'] . '">' . ( $d['reviewed'] ? '' : '<br><span style="color:#b32d2e;font-weight:600">New</span>' ) . '</td><td>';
			foreach ( $d['files'] as $f ) {
				echo '<div' . ( $f['old'] ? ' style="opacity:.65"' : '' ) . '><a href="' . esc_url( $f['url'] ) . '" target="_blank" rel="noopener">' . esc_html( $f['title'] ) . '</a>' . ( $f['info'] ? ' <small>' . esc_html( $f['info'] ) . '</small>' : '' ) . '</div>';
			}
			echo $d['files'] ? '</td></tr>' : '—</td></tr>';
		}
		echo '</tbody></table>';

		echo '<p style="display:flex;gap:16px;align-items:center;flex-wrap:wrap"><label><b>' . esc_html__( 'Form 1583', 'ajcore-ra' ) . '</b> <select name="form_1583_status">';
		foreach ( self::STATUSES as $k => $v ) {
			echo '<option value="' . esc_attr( $k ) . '"' . selected( $m['form_1583_status'], $k, false ) . '>' . esc_html( $v ) . '</option>';
		}
		echo '</select></label><label>' . esc_html__( 'Date', 'ajcore-ra' ) . ' <input type="date" name="form_1583_date" value="' . esc_attr( $m['form_1583_date'] ) . '"></label>';
		echo '<label><input type="checkbox" name="reviewed" value="1"> ' . esc_html__( 'Documents reviewed', 'ajcore-ra' ) . ( $m['reviewed_at'] ? ' <small>' . esc_html( 'last ' . self::shown_date( $m['reviewed_at'] ) . ', ' . $m['reviewed_by'] ) . '</small>' : '' ) . '</label>';
		echo '<label>' . esc_html__( 'Entered at USPS', 'ajcore-ra' ) . ' <input type="date" name="usps_date" value="' . esc_attr( $m['usps_date'] ) . '"><input type="hidden" name="usps_was" value="' . esc_attr( $m['usps_date'] ) . '"></label>';
		if ( 'update' === $m['stage'] ) {
			echo '<label><input type="checkbox" name="usps_again" value="1"> ' . esc_html__( 'Changes entered too', 'ajcore-ra' ) . '</label>';
		}
		echo '</p>';

		foreach ( $record['sections'] as $i => $section ) {
			echo '<details' . ( $i < 2 || 'Applicant ID' === $section['title'] ? ' open' : '' ) . ' style="margin:8px 0;border:1px solid #dcdcde;border-radius:6px;background:#fff"><summary style="cursor:pointer;padding:8px 12px;font-weight:600">' . esc_html( $section['title'] ) . '</summary>';
			echo '<div style="display:grid;grid-template-columns:repeat(auto-fill,minmax(240px,1fr));gap:8px 12px;padding:4px 12px 12px">';
			foreach ( $section['fields'] as $f ) {
				$n = 'f[' . esc_attr( $f['key'] ) . ']';
				echo '<label style="display:block;font-size:12px;color:#50575e' . ( 'area' === $f['type'] ? ';grid-column:1/-1' : '' ) . '">' . esc_html( $f['label'] ) . '<br>';
				// phpcs:disable WordPress.Security.EscapeOutput -- $n is escaped above.
				if ( 'check' === $f['type'] ) {
					echo '<input type="checkbox" name="' . $n . '" value="1"' . checked( '1', $f['value'], false ) . '>';
				} elseif ( 'area' === $f['type'] ) {
					echo '<textarea name="' . $n . '" rows="3" style="width:100%">' . esc_textarea( $f['value'] ) . '</textarea>';
				} elseif ( 'select' === $f['type'] ) {
					echo '<select name="' . $n . '" style="width:100%"><option value="">—</option>';
					foreach ( $f['options'] as $option ) {
						echo '<option' . selected( $f['value'], $option, false ) . '>' . esc_html( $option ) . '</option>';
					}
					echo '</select>';
				} else {
					echo '<input type="' . ( 'date' === $f['type'] ? 'date' : 'text' ) . '" name="' . $n . '" value="' . esc_attr( $f['value'] ) . '" placeholder="' . esc_attr( $f['suggest'] ?? '' ) . '" style="width:100%">';
				}
				// phpcs:enable
				echo '</label>';
			}
			echo '</div></details>';
		}
		echo '<p><textarea name="note" rows="2" style="width:100%" placeholder="' . esc_attr__( 'Add a note', 'ajcore-ra' ) . '"></textarea></p>';
		echo '<p><button type="submit" class="button button-primary">' . esc_html__( 'Save', 'ajcore-ra' ) . '</button></p></form>';

		echo '<h3>' . esc_html__( 'Notes and history', 'ajcore-ra' ) . '</h3>';
		if ( '' !== $m['profile_note'] ) {
			echo '<p>' . esc_html( $m['profile_note'] ) . ' <small style="color:#646970">' . esc_html__( 'Profile note', 'ajcore-ra' ) . '</small></p>';
		}
		foreach ( $record['history'] as $h ) {
			echo '<p style="margin:6px 0">' . nl2br( esc_html( $h['body'] ) ) . '<br><small style="color:#646970">' . esc_html( wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), strtotime( $h['at'] ) ) . ' · ' . $h['user'] ) . '</small></p>';
		}
		echo '</div>';
	}
}
