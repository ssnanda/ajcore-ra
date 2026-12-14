<?php
/**
 * Eviction court files (filings, SCRA forms and reports) for AJOps' Eviction screen.
 *
 * Objects live in AJCore's storage bucket under Evictions/<label> (<rentec account>-<renter id>)/<file name>,
 * e.g. "Evictions/312-1B Jane Doe (1-12345)/312-1B F1 Complaint.pdf". The label is only for people browsing
 * the bucket; the ID in brackets identifies the tenant, so a corrected name or address keeps the same folder.
 * Nothing depends on the court date, so moving a case to another date moves nothing.
 * Deliberately not media attachments or portal files: they must never reach a customer's file list.
 */

if ( ! defined( 'WPINC' ) ) {
	die;
}

class AJCore_RA_Eviction_Files {

	const PREFIX = 'Evictions/';
	const FOLDER = '(?:[^\x00-\x1f\\\\\/:*?"<>|]+ )?\(([A-Za-z0-9_]+)-([0-9]+)\)';

	public static function init() {
		add_action( 'rest_api_init', array( __CLASS__, 'register_routes' ) );
		add_filter( 'ajcore_endpoint_catalog', array( __CLASS__, 'catalog' ) );
	}

	public static function register_routes() {
		$ops = array( 'AJCore_Extensions', 'can_manage_ops' );
		$ns  = AJCore_Extensions::rest_namespace();
		register_rest_route( $ns, '/ops/rentec/eviction-files', array(
			array( 'methods' => WP_REST_Server::READABLE, 'callback' => array( __CLASS__, 'list_files' ), 'permission_callback' => $ops ),
			array( 'methods' => WP_REST_Server::CREATABLE, 'callback' => array( __CLASS__, 'save_file' ), 'permission_callback' => $ops ),
		) );
		register_rest_route( $ns, '/ops/rentec/eviction-files/link', array( 'methods' => WP_REST_Server::READABLE, 'callback' => array( __CLASS__, 'file_link' ), 'permission_callback' => $ops ) );
		register_rest_route( $ns, '/ops/rentec/eviction-files/remove', array( 'methods' => WP_REST_Server::CREATABLE, 'callback' => array( __CLASS__, 'remove_file' ), 'permission_callback' => $ops ) );
	}

	public static function catalog( $catalog ) {
		$e = static function ( $method, $path, $purpose ) {
			return array( 'surface' => 'OPS', 'method' => $method, 'path' => $path, 'auth' => 'Admin', 'purpose' => $purpose, 'app' => 'OPS eviction' );
		};
		$catalog[] = $e( 'GET', '/ops/rentec/eviction-files', 'Lists stored eviction PDFs (owner = account:renter_id, folder, name, size, saved).' );
		$catalog[] = $e( 'POST', '/ops/rentec/eviction-files', 'Stores an eviction PDF (multipart: file, owner, label, name). The same owner and name replaces the earlier file.' );
		$catalog[] = $e( 'GET', '/ops/rentec/eviction-files/link', 'Short-lived download URL for one eviction PDF (folder, name).' );
		$catalog[] = $e( 'POST', '/ops/rentec/eviction-files/remove', 'Deletes one eviction PDF (folder, name).' );
		return $catalog;
	}

	private static function client() {
		if ( ! class_exists( 'AJCore_Storage_Service' ) || ! AJCore_Storage_Service::is_configured() ) {
			return new WP_Error( 'ajcore_eviction_no_storage', __( 'Remote storage is not configured in AJCore.', 'ajcore-ra' ), array( 'status' => 503 ) );
		}
		return AJCore_Storage_Service::get_client();
	}

	/** Storage errors can carry server detail and upstream statuses; pass on a plain message. */
	private static function failed( $error, $message ) {
		error_log( 'AJCore RA eviction files: ' . $error->get_error_message() );
		return new WP_Error( 'ajcore_eviction_storage_failed', $message, array( 'status' => 424 ) );
	}

	/** @return string|WP_Error */
	private static function file_name( WP_REST_Request $request ) {
		$name = $request->get_param( 'name' );
		if ( ! is_string( $name ) || strlen( $name ) > 200 || ! preg_match( '/\A[^.\x00-\x1f\\\\\/:*?"<>|][^\x00-\x1f\\\\\/:*?"<>|]*\.pdf\z/iu', $name ) ) {
			return new WP_Error( 'ajcore_eviction_bad_name', __( 'Invalid PDF file name.', 'ajcore-ra' ), array( 'status' => 400 ) );
		}
		return $name;
	}

	/** @return string|WP_Error Object key for a listed file (folder and name exactly as list_files() returned them). */
	private static function object_key( WP_REST_Request $request ) {
		$name   = self::file_name( $request );
		$folder = $request->get_param( 'folder' );
		if ( is_wp_error( $name ) ) {
			return $name;
		}
		if ( ! is_string( $folder ) || ! preg_match( '/\A' . self::FOLDER . '\z/u', $folder ) ) {
			return new WP_Error( 'ajcore_eviction_bad_folder', __( 'Unknown folder.', 'ajcore-ra' ), array( 'status' => 400 ) );
		}
		return self::PREFIX . $folder . '/' . $name;
	}

	/** Every stored eviction file. @return array|WP_Error */
	private static function stored( $client ) {
		$objects = $client->list_objects( self::PREFIX );
		if ( is_wp_error( $objects ) ) {
			return self::failed( $objects, __( 'Could not list the stored files.', 'ajcore-ra' ) );
		}
		$files = array();
		foreach ( $objects as $object ) {
			if ( preg_match( '/\AEvictions\/(' . self::FOLDER . ')\/([^\/]+)\z/u', $object['key'], $parts ) ) {
				$files[] = array( 'owner' => $parts[2] . ':' . $parts[3], 'folder' => $parts[1], 'name' => $parts[4], 'size' => $object['size'], 'saved' => $object['modified'] );
			}
		}
		return $files;
	}

	/** The tenant's existing folder, or a new one named after the label. @return string|WP_Error */
	private static function folder_for( $client, WP_REST_Request $request ) {
		$owner = $request->get_param( 'owner' );
		if ( ! is_string( $owner ) || ! preg_match( '/\A([A-Za-z0-9_]+):([0-9]+)\z/', $owner, $parts ) ) {
			return new WP_Error( 'ajcore_eviction_bad_owner', __( 'Unknown tenant.', 'ajcore-ra' ), array( 'status' => 400 ) );
		}
		$files = self::stored( $client );
		if ( is_wp_error( $files ) ) {
			return $files;
		}
		foreach ( $files as $file ) {
			if ( $owner === $file['owner'] ) {
				return $file['folder'];
			}
		}
		$label = $request->get_param( 'label' );
		$label = is_string( $label ) ? (string) preg_replace( '/[\x00-\x1f\\\\\/:*?"<>|]+/u', ' ', $label ) : '';
		$label = trim( mb_substr( $label, 0, 100 ), " ." );
		return ( '' !== $label ? $label . ' ' : '' ) . '(' . $parts[1] . '-' . $parts[2] . ')';
	}

	public static function list_files() {
		$client = self::client();
		if ( is_wp_error( $client ) ) {
			return $client;
		}
		$files = self::stored( $client );
		return is_wp_error( $files ) ? $files : rest_ensure_response( array( 'files' => $files ) );
	}

	public static function save_file( WP_REST_Request $request ) {
		$name = self::file_name( $request );
		if ( is_wp_error( $name ) ) {
			return $name;
		}
		$client = self::client();
		if ( is_wp_error( $client ) ) {
			return $client;
		}
		$files = $request->get_file_params();
		$file  = isset( $files['file'] ) && is_array( $files['file'] ) ? $files['file'] : null;
		if ( ! $file || ! empty( $file['error'] ) || empty( $file['tmp_name'] ) || ! is_string( $file['tmp_name'] ) || ! is_uploaded_file( $file['tmp_name'] ) ) {
			return new WP_Error( 'ajcore_eviction_file_required', __( 'The PDF was not received.', 'ajcore-ra' ), array( 'status' => 400 ) );
		}
		if ( (int) $file['size'] > 20 * MB_IN_BYTES ) {
			return new WP_Error( 'ajcore_eviction_too_large', __( 'Files must be 20 MB or smaller.', 'ajcore-ra' ), array( 'status' => 413 ) );
		}
		$contents = file_get_contents( $file['tmp_name'] );
		if ( false === $contents || false === strpos( substr( $contents, 0, 1024 ), '%PDF-' ) ) {
			return new WP_Error( 'ajcore_eviction_not_pdf', __( 'That file is not a PDF.', 'ajcore-ra' ), array( 'status' => 400 ) );
		}
		$folder = self::folder_for( $client, $request );
		if ( is_wp_error( $folder ) ) {
			return $folder;
		}
		$result = $client->put_object( self::PREFIX . $folder . '/' . $name, $contents, 'application/pdf' );
		if ( is_wp_error( $result ) ) {
			return self::failed( $result, __( 'Could not save the file to storage.', 'ajcore-ra' ) );
		}
		return rest_ensure_response( array( 'file' => array(
			'owner'  => $request->get_param( 'owner' ),
			'folder' => $folder,
			'name'   => $name,
			'size'   => strlen( $contents ),
			'saved'  => gmdate( 'c' ),
		) ) );
	}

	public static function file_link( WP_REST_Request $request ) {
		$key = self::object_key( $request );
		if ( is_wp_error( $key ) ) {
			return $key;
		}
		$client = self::client();
		if ( is_wp_error( $client ) ) {
			return $client;
		}
		return rest_ensure_response( array( 'url' => $client->presigned_url( $key, 60 ) ) );
	}

	public static function remove_file( WP_REST_Request $request ) {
		$key = self::object_key( $request );
		if ( is_wp_error( $key ) ) {
			return $key;
		}
		$client = self::client();
		if ( is_wp_error( $client ) ) {
			return $client;
		}
		$result = $client->delete_object( $key );
		if ( is_wp_error( $result ) ) {
			return self::failed( $result, __( 'Could not delete the file from storage.', 'ajcore-ra' ) );
		}
		return rest_ensure_response( array( 'success' => true ) );
	}
}
