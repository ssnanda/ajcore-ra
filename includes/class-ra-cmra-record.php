<?php
/**
 * One mailbox record per customer, shared by every screen that touches it.
 *
 * The row in aj_portal_customer_profiles is the only copy. AJOps' customer page, the CMRA screens, wp-admin's profile
 * form and the customer's upload link all read and write it; fields that have a column are never stored a second time in
 * the Form 1583 JSON (extra.form_1583). extra also holds:
 *   docs    file ID => the ID details that file showed, kept when a newer file replaces it
 *   review  which files staff have checked, so a new upload asks for a review again by itself
 *   usps    when the record was entered at USPS, and a fingerprint to notice later changes
 *
 * Every change to the row passes through changed(): it keeps the old values in the history table, and gives the ID,
 * address proof and Form 1583 files their standard names. Files are local to the Master, where AJOps reads them.
 */

if ( ! defined( 'WPINC' ) ) {
	die;
}

class AJCore_RA_CMRA_Record {

	const DB_VERSION = '1';
	/** Form 1583 field => the profile column that holds it. */
	const COLUMNS = array(
		'cmra_pmb_number'                   => 'pmb_number',
		'pmb_opened_date'                   => 'mailbox_start_date',
		'applicant_photo_id_type'           => 'id_type',
		'applicant_photo_id_issuing_entity' => 'id_issuer',
		'applicant_photo_id_expiration'     => 'id_expiration_date',
		'applicant_address_id_type'         => 'address_proof_type',
	);
	/** Files sent together (front and back of an ID) are one document. */
	const SAME_UPLOAD = 600;

	/** True while the upload link stores files: it links them to the record itself, once, when all are in. */
	public static $paused = false;

	public static function init() {
		add_action( 'ajcore_customer_profile_saved', array( __CLASS__, 'on_profile_saved' ), 10, 2 );
		add_action( 'ajcore_customer_file_filed', array( __CLASS__, 'on_file_filed' ), 10, 2 );
	}

	/** Profile file column => Files category, name in file names, and the column with the kind of document. */
	public static function documents() {
		return array(
			'id_file_id'            => array( 'category' => 'ID Proof', 'label' => 'Photo ID', 'type' => 'id_type' ),
			'address_proof_file_id' => array( 'category' => 'Address Proof', 'label' => 'Address Proof', 'type' => 'address_proof_type' ),
			'form_1583_file_id'     => array( 'category' => 'USPS Form 1583', 'label' => 'USPS Form 1583', 'type' => '' ),
		);
	}

	// ── Reading ─────────────────────────────────────────────────────────────────

	/** @return array{db:wpdb,table:string,kit:array}|null */
	public static function ctx() {
		if ( ! class_exists( 'AJCore_Extensions' ) ) {
			return null;
		}
		$kit = AJCore_Extensions::rest_toolkit();
		$db  = isset( $kit['portal_db'] ) ? $kit['portal_db']() : null;
		if ( ! $db ) {
			return null;
		}
		$table = $kit['portal_table']( 'aj_portal_customer_profiles' );
		return $kit['table_exists']( $db, $table ) ? array( 'db' => $db, 'table' => $table, 'kit' => $kit ) : null;
	}

	/** @return array|null The customer's row, with `extra` decoded. */
	public static function row( $customer_id ) {
		$ctx = self::ctx();
		$row = $ctx ? $ctx['db']->get_row( $ctx['db']->prepare( "SELECT * FROM `{$ctx['table']}` WHERE customer_id = %s", $customer_id ), ARRAY_A ) : null; // phpcs:ignore WordPress.DB.PreparedSQL
		return $row ? self::decoded( $row ) : null;
	}

	public static function decoded( array $row ) {
		$extra        = is_array( $row['extra'] ?? null ) ? $row['extra'] : json_decode( (string) ( $row['extra'] ?? '' ), true );
		$row['extra'] = is_array( $extra ) ? $extra : array();
		return $row;
	}

	/** @return array|null name, email, phone, business, person. */
	public static function customer( $customer_id ) {
		$ctx = self::ctx();
		if ( ! $ctx ) {
			return null;
		}
		$local = 0 === strpos( $customer_id, 'local_' );
		$table = $ctx['kit']['portal_table']( $local ? 'aj_portal_local_customers' : 'aj_portal_stripe_customers' );
		$field = $local ? 'local_customer_id' : 'stripe_customer_id';
		$row   = $ctx['kit']['table_exists']( $ctx['db'], $table ) ? $ctx['db']->get_row( $ctx['db']->prepare( "SELECT * FROM `{$table}` WHERE `{$field}` = %s LIMIT 1", $customer_id ), ARRAY_A ) : null; // phpcs:ignore WordPress.DB.PreparedSQL
		if ( ! $row ) {
			return null;
		}
		$meta = json_decode( (string) ( $row['metadata'] ?? '' ), true );
		$meta = is_array( $meta ) ? $meta : array();
		return array(
			'name'     => '' !== trim( (string) $row['name'] ) ? trim( (string) $row['name'] ) : (string) $row['email'],
			'email'    => strtolower( trim( (string) $row['email'] ) ),
			'phone'    => (string) ( $row['phone'] ?? '' ),
			'business' => is_string( $meta['business_name'] ?? null ) ? trim( $meta['business_name'] ) : '',
			'person'   => is_string( $meta['individual_name'] ?? null ) ? trim( $meta['individual_name'] ) : '',
		);
	}

	/** The customer's ID, address proof and Form 1583 files, oldest first. */
	public static function files( $email ) {
		global $wpdb;
		$files = $wpdb->prefix . 'aj_portal_files';
		$users = $wpdb->prefix . 'aj_portal_file_users';
		if ( '' === $email || $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $files ) ) !== $files ) {
			return array();
		}
		$categories = wp_list_pluck( self::documents(), 'category' );
		$user       = get_user_by( 'email', $email );
		return (array) $wpdb->get_results( $wpdb->prepare(
			"SELECT DISTINCT f.id, f.attachment_id, f.title, f.category, f.created_at FROM `{$files}` f INNER JOIN `{$users}` u ON u.file_id = f.id
			 WHERE ( LOWER(u.user_email) = %s OR ( u.user_id > 0 AND u.user_id = %d ) ) AND f.category IN (%s, %s, %s) ORDER BY f.created_at, f.id", // phpcs:ignore WordPress.DB.PreparedSQL
			array_merge( array( $email, $user ? (int) $user->ID : 0 ), array_values( $categories ) )
		), ARRAY_A );
	}

	// ── Where a mailbox stands ──────────────────────────────────────────────────

	/** The Form 1583 values, with those that have a column taken from it. A record saved before 2026-12 may still hold a copy: used only while the column is empty. */
	public static function form( array $row ) {
		$form = is_array( $row['extra']['form_1583'] ?? null ) ? $row['extra']['form_1583'] : array();
		foreach ( self::COLUMNS as $field => $column ) {
			$value = (string) ( $row[ $column ] ?? '' );
			if ( '' !== $value && '0000-00-00' !== $value ) {
				$form[ $field ] = $value;
			}
		}
		return $form;
	}

	/** Document columns whose current file nobody has checked yet. */
	public static function unreviewed( array $row ) {
		$seen = (array) ( $row['extra']['review']['files'] ?? array() );
		return array_values( array_filter( array_keys( self::documents() ), static function ( $column ) use ( $row, $seen ) {
			return (int) ( $row[ $column ] ?? 0 ) > 0 && (int) $row[ $column ] !== (int) ( $seen[ $column ] ?? 0 );
		} ) );
	}

	/** What still has to be filled in before the mailbox can be entered at USPS. Based on PS Form 1583, not on a USPS file layout. */
	public static function missing( array $row, array $form ) {
		$need = array(
			'PMB' => 'cmra_pmb_number', 'Opened date' => 'pmb_opened_date', 'Applicant first name' => 'applicant_first_name', 'Applicant last name' => 'applicant_last_name',
			'Home street' => 'applicant_home_street', 'Home city' => 'applicant_home_city', 'Home country' => 'applicant_home_country',
			'Photo ID type' => 'applicant_photo_id_type', 'Photo ID number' => 'applicant_photo_id_number', 'Photo ID issuer' => 'applicant_photo_id_issuing_entity',
			'Address proof type' => 'applicant_address_id_type',
		);
		$out = array();
		foreach ( self::documents() as $column => $document ) {
			if ( (int) ( $row[ $column ] ?? 0 ) < 1 ) {
				$out[] = $document['label'] . ' file';
			}
		}
		foreach ( $need as $label => $field ) {
			if ( '' === trim( (string) ( $form[ $field ] ?? '' ) ) ) {
				$out[] = $label;
			}
		}
		$expires = (string) ( $form['applicant_photo_id_expiration'] ?? '' );
		// These can be issued without an expiration date.
		if ( '' === $expires && ! preg_match( '/Certificate|Tribal|University/', (string) ( $form['applicant_photo_id_type'] ?? '' ) ) ) {
			$out[] = 'Photo ID expiration';
		} elseif ( '' !== $expires && $expires < current_time( 'Y-m-d' ) ) {
			$out[] = 'Photo ID expired';
		}
		if ( 'notarized' !== (string) ( $row['form_1583_status'] ?? '' ) ) {
			$out[] = 'Form 1583 not complete';
		}
		return $out;
	}

	private static function fingerprint( array $row, array $form ) {
		ksort( $form );
		$files = array();
		foreach ( array_keys( self::documents() ) as $column ) {
			$files[] = (int) ( $row[ $column ] ?? 0 );
		}
		return md5( wp_json_encode( array( array_filter( array_map( 'strval', $form ), 'strlen' ), $files ) ) );
	}

	/** review → missing → ready → done; update = changed since it was entered at USPS; closed = PMB closed. */
	public static function stage( array $row, array $form ) {
		$closed = (string) ( $form['pmb_closed_date'] ?? '' );
		$usps   = (array) ( $row['extra']['usps'] ?? array() );
		$same   = ! empty( $usps['date'] ) && self::fingerprint( $row, $form ) === ( $usps['fingerprint'] ?? '' );
		if ( '' !== $closed && $closed <= current_time( 'Y-m-d' ) && ( $same || empty( $usps['date'] ) ) ) {
			return 'closed';
		}
		if ( self::unreviewed( $row ) ) {
			return 'review';
		}
		if ( $same ) {
			return in_array( 'Photo ID expired', self::missing( $row, $form ), true ) ? 'missing' : 'done';
		}
		if ( ! empty( $usps['date'] ) ) {
			return 'update';
		}
		return self::missing( $row, $form ) ? 'missing' : 'ready';
	}

	/** Remembers which files were checked; $files is what the reviewer had on screen, so a later upload still shows as new. */
	public static function mark_reviewed( array $extra, array $files, $who ) {
		$seen = array();
		foreach ( array_keys( self::documents() ) as $column ) {
			$seen[ $column ] = absint( $files[ $column ] ?? 0 );
		}
		$extra['review'] = array( 'at' => current_time( 'Y-m-d' ), 'by' => $who, 'files' => $seen );
		return $extra;
	}

	public static function mark_usps( array $row, array $form, $date, $who ) {
		$extra = $row['extra'];
		if ( '' === $date ) {
			unset( $extra['usps'] );
		} else {
			$extra['usps'] = array( 'date' => $date, 'by' => $who, 'fingerprint' => self::fingerprint( $row, $form ) );
		}
		return $extra;
	}

	// ── History ─────────────────────────────────────────────────────────────────

	private static function history_table( $db ) {
		$table = $db->prefix . 'aj_ra_cmra_history';
		if ( get_option( 'ajcore_ra_cmra_history_db' ) !== self::DB_VERSION ) {
			$db->query( "CREATE TABLE IF NOT EXISTS `{$table}` (
				id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
				customer_id varchar(100) NOT NULL,
				kind varchar(20) NOT NULL DEFAULT 'note',
				body longtext NOT NULL,
				file_id bigint(20) unsigned NOT NULL DEFAULT 0,
				user_name varchar(190) NOT NULL DEFAULT '',
				created_at datetime NOT NULL,
				PRIMARY KEY  (id), KEY customer_id (customer_id)
			) " . $db->get_charset_collate() ); // phpcs:ignore WordPress.DB.PreparedSQL
			if ( $db->get_var( $db->prepare( 'SHOW TABLES LIKE %s', $table ) ) === $table ) {
				update_option( 'ajcore_ra_cmra_history_db', self::DB_VERSION );
			}
		}
		return $table;
	}

	/** @param string $kind note | change | document. @return bool */
	public static function log( $customer_id, $kind, $body, $file_id = 0, $who = null ) {
		$ctx = self::ctx();
		if ( ! $ctx || '' === trim( $body ) ) {
			return false;
		}
		return (bool) $ctx['db']->insert( self::history_table( $ctx['db'] ), array(
			'customer_id' => $customer_id, 'kind' => $kind, 'body' => $body, 'file_id' => (int) $file_id,
			'user_name' => null === $who ? self::who() : $who, 'created_at' => gmdate( 'Y-m-d H:i:s' ),
		) );
	}

	/** Newest first; times are UTC. */
	public static function history( $customer_id ) {
		$ctx = self::ctx();
		if ( ! $ctx ) {
			return array();
		}
		$table = self::history_table( $ctx['db'] );
		return (array) $ctx['db']->get_results( $ctx['db']->prepare( "SELECT id, kind, body, file_id, user_name, created_at FROM `{$table}` WHERE customer_id = %s ORDER BY id DESC LIMIT 300", $customer_id ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL
	}

	public static function who() {
		$user = wp_get_current_user();
		return $user && $user->ID ? (string) $user->display_name : 'System';
	}

	private static function shown( $field, $value ) {
		$value = trim( (string) $value );
		if ( '' === $value || '0000-00-00' === $value ) {
			return '—';
		}
		// ID numbers stay out of the readable history.
		return preg_match( '/id_number$/', $field ) ? '…' . substr( $value, -4 ) : ( preg_match( '/^(\d{4})-(\d\d)-(\d\d)$/', $value, $d ) ? "{$d[2]}/{$d[3]}/{$d[1]}" : $value );
	}

	/** "Driver's License / State ID · NC · expires 10/31/2025" */
	public static function describe( array $doc ) {
		return implode( ' · ', array_filter( array( $doc['type'] ?? '', $doc['issuer'] ?? '', ! empty( $doc['expires'] ) ? 'expires ' . self::shown( '', $doc['expires'] ) : '' ) ) );
	}

	// ── Changes ─────────────────────────────────────────────────────────────────

	/**
	 * Call after any write to the row. Keeps what the replaced documents showed, logs the changes and names the files.
	 *
	 * @param array $before Row before the write; empty array when there was none.
	 * @param array $labels Form field => label, for changes in the Form 1583 JSON.
	 */
	public static function changed( $customer_id, array $before, $who = null, array $labels = array() ) {
		$after = self::row( $customer_id );
		$ctx   = self::ctx();
		if ( ! $after || ! $ctx ) {
			return;
		}
		$before = self::decoded( $before );
		$who    = null === $who ? self::who() : $who;
		$extra  = $after['extra'];
		foreach ( self::documents() as $column => $document ) {
			$old = (int) ( $before[ $column ] ?? 0 );
			$new = (int) ( $after[ $column ] ?? 0 );
			if ( $old === $new ) {
				continue;
			}
			if ( $old ) {
				$doc = array( 'type' => $document['type'] ? (string) ( $before[ $document['type'] ] ?? '' ) : '', 'replaced' => current_time( 'Y-m-d' ) );
				if ( 'id_file_id' === $column ) {
					$doc += array(
						'issuer'  => (string) ( $before['id_issuer'] ?? '' ),
						'expires' => (string) ( $before['id_expiration_date'] ?? '' ),
						'number'  => (string) ( $before['extra']['form_1583']['applicant_photo_id_number'] ?? '' ),
					);
				}
				$extra['docs'][ $old ] = $doc;
				$was                   = self::describe( $doc );
				self::log( $customer_id, 'document', $document['label'] . ( $new ? ' replaced.' : ' removed.' ) . ( $was ? ' Previous: ' . $was : '' ), $old, $who );
			}
			if ( $new ) {
				self::log( $customer_id, 'document', $document['label'] . ( $old ? ': new file' : ' added' ), $new, $who );
				unset( $extra['docs'][ $new ] ); // staff went back to an earlier file
			}
		}
		// A copy of a column left in the form by an older version would bring back a value that was cleared.
		foreach ( self::COLUMNS as $field => $column ) {
			if ( isset( $extra['form_1583'][ $field ] ) && array_filter( array( (string) ( $before[ $column ] ?? '' ), (string) ( $after[ $column ] ?? '' ) ), 'strlen' ) ) {
				unset( $extra['form_1583'][ $field ] );
			}
		}
		if ( $extra !== $after['extra'] ) {
			$ctx['db']->update( $ctx['table'], array( 'extra' => wp_json_encode( $extra ) ), array( 'customer_id' => $customer_id ) );
		}

		$lines   = array();
		$columns = array(
			'pmb_number' => 'PMB', 'mailbox_start_date' => 'Mailbox opened', 'id_type' => 'Photo ID type', 'id_issuer' => 'Photo ID issuer', 'id_expiration_date' => 'Photo ID expires',
			'address_proof_type' => 'Address proof type', 'form_1583_status' => 'Form 1583', 'form_1583_date' => 'Form 1583 date', 'notes' => 'Profile note',
		);
		foreach ( $columns as $column => $label ) {
			$old = self::shown( $column, $before[ $column ] ?? ( 'form_1583_status' === $column ? 'none' : '' ) );
			$new = self::shown( $column, $after[ $column ] ?? '' );
			if ( $old !== $new ) {
				$lines[] = "{$label}: {$old} → {$new}";
			}
		}
		$was = (array) ( $before['extra']['form_1583'] ?? array() );
		$now = (array) ( $after['extra']['form_1583'] ?? array() );
		foreach ( $labels as $field => $label ) {
			if ( (string) ( $was[ $field ] ?? '' ) !== (string) ( $now[ $field ] ?? '' ) ) {
				$lines[] = $label . ': ' . self::shown( $field, $was[ $field ] ?? '' ) . ' → ' . self::shown( $field, $now[ $field ] ?? '' );
			}
		}
		self::log( $customer_id, 'change', implode( "\n", $lines ), 0, $who );
		self::name_files( $customer_id );
	}

	/** AJCore's own profile forms (AJOps customer page, wp-admin). */
	public static function on_profile_saved( $customer_id, $before ) {
		self::changed( (string) $customer_id, is_array( $before ) ? $before : array() );
	}

	/** A file was added or re-filed outside the upload link: it belongs to the record when the customer has one. */
	public static function on_file_filed( $file_id, $emails ) {
		if ( self::$paused ) {
			return;
		}
		global $wpdb;
		$category = (string) $wpdb->get_var( $wpdb->prepare( "SELECT category FROM `{$wpdb->prefix}aj_portal_files` WHERE id = %d", $file_id ) );
		$column   = array_search( $category, wp_list_pluck( self::documents(), 'category' ), true );
		$id       = $column ? self::customer_for( (array) $emails ) : '';
		if ( '' !== $id ) {
			self::add_file( $id, $column, (int) $file_id );
		}
	}

	/**
	 * A new ID, address proof or Form 1583. It becomes the current one when it is the newest; the one before it stays in
	 * Files, marked OLD, and what was typed from it moves to the history so it cannot pass for the new document's details.
	 */
	public static function add_file( $customer_id, $column, $file_id, $type = '', $who = null ) {
		global $wpdb;
		$ctx = self::ctx();
		if ( ! $ctx ) {
			return;
		}
		$type_column = self::documents()[ $column ]['type'];
		$row         = self::row( $customer_id );
		$before      = $row ? $row : array();
		$current     = (int) ( $before[ $column ] ?? 0 );
		$data        = $type_column && '' !== $type ? array( $type_column => $type ) : array();
		$time        = static function ( $id ) use ( $wpdb ) {
			return $id ? (int) strtotime( (string) $wpdb->get_var( $wpdb->prepare( "SELECT created_at FROM `{$wpdb->prefix}aj_portal_files` WHERE id = %d", $id ) ) ) : 0;
		};
		// The other side of the same ID, or a file older than the current one: the current one stays.
		if ( $current !== $file_id && $time( $file_id ) - $time( $current ) > self::SAME_UPLOAD ) {
			$data[ $column ] = $file_id;
			if ( $current && 'id_file_id' === $column ) {
				$extra = $before['extra'];
				unset( $extra['form_1583']['applicant_photo_id_number'] );
				$data += array( 'id_type' => '', 'id_issuer' => '', 'id_expiration_date' => null, 'extra' => wp_json_encode( $extra ) );
			} elseif ( $current && $type_column ) {
				$data += array( $type_column => '' );
			}
			if ( 'form_1583_file_id' === $column && ( $current || 'notarized' !== ( $before['form_1583_status'] ?? '' ) ) ) {
				$data += array( 'form_1583_status' => 'received', 'form_1583_date' => current_time( 'Y-m-d' ) );
			}
		}
		if ( $data && $row ) {
			$ctx['db']->update( $ctx['table'], $data, array( 'customer_id' => $customer_id ) );
		} elseif ( $data ) {
			$ctx['db']->insert( $ctx['table'], array( 'customer_id' => $customer_id ) + $data );
		}
		self::changed( $customer_id, $before, $who );
	}

	/** The one mailbox customer with one of these emails; '' when there is none or more than one. */
	private static function customer_for( array $emails ) {
		$ctx    = self::ctx();
		$emails = array_filter( array_map( 'strtolower', array_map( 'trim', array_map( 'strval', $emails ) ) ) );
		if ( ! $ctx || 1 !== count( $emails ) ) {
			return '';
		}
		$found = array();
		foreach ( array( 'aj_portal_stripe_customers' => 'stripe_customer_id', 'aj_portal_local_customers' => 'local_customer_id' ) as $name => $field ) {
			$table = $ctx['kit']['portal_table']( $name );
			if ( $ctx['kit']['table_exists']( $ctx['db'], $table ) ) {
				$found = array_merge( $found, (array) $ctx['db']->get_col( $ctx['db']->prepare( "SELECT c.`{$field}` FROM `{$table}` c INNER JOIN `{$ctx['table']}` p ON p.customer_id = c.`{$field}` WHERE LOWER(c.email) = %s", reset( $emails ) ) ) ); // phpcs:ignore WordPress.DB.PreparedSQL
			}
		}
		$found = array_values( array_unique( $found ) );
		return 1 === count( $found ) ? (string) $found[0] : '';
	}

	// ── File names ──────────────────────────────────────────────────────────────

	/**
	 * Standard names, whatever the upload was called:
	 *   PMB 1201 - Siliot Coffee - Photo ID - U.S. Passport - 2026-12-16
	 *   OLD - PMB 1201 - Siliot Coffee - Photo ID - Driver's License - expired 2025-10-31
	 * Works them out again from the record each time, so a new PMB, type or ID renames the files that need it.
	 *
	 * @return array<int,string> file ID => title
	 */
	public static function titles( array $row, $name, array $files ) {
		$pmb    = trim( (string) preg_replace( '/^\s*pmb[\s#:.-]*/i', '', (string) ( $row['pmb_number'] ?? '' ) ) );
		$docs   = (array) ( $row['extra']['docs'] ?? array() );
		$titles = array();
		$used   = array();
		foreach ( self::documents() as $column => $document ) {
			$list = array_values( array_filter( $files, static function ( $file ) use ( $document ) {
				return $file['category'] === $document['category'];
			} ) );
			if ( ! $list ) {
				continue;
			}
			$times   = array_map( 'strtotime', array_column( $list, 'created_at', 'id' ) );
			$current = (int) ( $row[ $column ] ?? 0 );
			$since   = ( $times[ $current ] ?? max( $times ) ) - self::SAME_UPLOAD;
			foreach ( $list as $file ) {
				$id    = (int) $file['id'];
				$old   = $id !== $current && $times[ $id ] < $since;
				$parts = array( $old ? 'OLD' : '', '' !== $pmb ? "PMB {$pmb}" : '', $name, $document['label'] );
				if ( $old ) {
					// The back of an old ID has no details of its own: use those of the file it came with.
					$doc = $docs[ $id ] ?? array();
					foreach ( $doc ? array() : $docs as $other => $details ) {
						if ( isset( $times[ $other ] ) && abs( $times[ $other ] - $times[ $id ] ) <= self::SAME_UPLOAD ) {
							$doc = $details;
						}
					}
					$parts[] = $doc['type'] ?? '';
					$expires = (string) ( $doc['expires'] ?? '' );
					$parts[] = '' !== $expires && $expires <= ( $doc['replaced'] ?? '' ) ? "expired {$expires}"
						: ( ! empty( $doc['replaced'] ) ? "replaced {$doc['replaced']}" : 'uploaded ' . substr( $file['created_at'], 0, 10 ) );
				} else {
					$parts[] = $document['type'] ? (string) ( $row[ $document['type'] ] ?? '' ) : '';
					$parts[] = substr( $file['created_at'], 0, 10 );
				}
				$title          = implode( ' - ', array_filter( array_map( 'trim', $parts ), 'strlen' ) );
				$used[ $title ] = ( $used[ $title ] ?? 0 ) + 1;
				$titles[ $id ]  = $title . ( $used[ $title ] > 1 ? " ({$used[ $title ]})" : '' );
			}
		}
		return $titles;
	}

	/** Names the customer's documents and keeps them in remote storage (RustFS). A failed rename leaves the file as it was. */
	public static function name_files( $customer_id ) {
		global $wpdb;
		if ( ajcore_is_shared_db_enabled() && ! ajcore_is_stripe_sync_owner() ) {
			return; // the record's files are on the Master
		}
		$row      = self::row( $customer_id );
		$customer = $row ? self::customer( $customer_id ) : null;
		$files    = $customer ? self::files( $customer['email'] ) : array();
		if ( ! $files ) {
			return;
		}
		$storage = class_exists( 'AJCore_Storage_Service' ) && AJCore_Storage_Service::is_configured();
		foreach ( self::titles( $row, $customer['name'], $files ) as $id => $title ) {
			$file = null;
			foreach ( $files as $candidate ) {
				$file = (int) $candidate['id'] === $id ? $candidate : $file;
			}
			$attachment = (int) $file['attachment_id'];
			if ( $title !== $file['title'] ) {
				$wpdb->update( $wpdb->prefix . 'aj_portal_files', array( 'title' => $title, 'updated_at' => current_time( 'mysql' ) ), array( 'id' => $id ) );
			}
			if ( ! $storage ) {
				continue; // on the website's own disk a readable name could be guessed
			}
			// Photos are normally left on the website's disk; an ID must not be.
			if ( ! AJCore_Storage_Service::get_remote_record( $attachment ) ) {
				AJCore_Storage_Service::migrate_attachment_ids( array( $attachment ) );
			}
			if ( AJCore_Storage_Service::get_remote_record( $attachment ) ) {
				// Dots and slashes inside "U.S. Passport" or "License / State ID" do not belong in a file name.
				$done = AJCore_Storage_Service::rename_attachment_filename( $attachment, trim( (string) preg_replace( '/[^\pL\pN]+/u', '-', str_replace( array( '.', "'", '’' ), '', $title ) ), '-' ) );
				if ( is_wp_error( $done ) ) {
					error_log( 'AJCore RA CMRA file name: ' . $done->get_error_message() );
				}
			}
		}
	}
}
