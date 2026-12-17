<?php
/**
 * Late rent notice (Demand for Possession) to residential tenants, sent by staff from AJOps → Tenants.
 *
 * AJOps sends one request per household after staff review it. The notice is a PDF with the owner's wording
 * ("demand for possession notice.pdf", 2026-12-16), attached to a short email from sandip@. Each tenant and dyuti@ get their
 * own email, so the Email Log shows who opened it and how often. The PDF is kept in Rentec as the tenant's current notice.
 * The balance is read from Rentec again before anything is sent, so a tenant who just paid is not served.
 *
 *   POST /ops/rentec/tenants/{id}/late-notice   preview=1 returns the PDF only
 */

if ( ! defined( 'WPINC' ) ) {
	die;
}

class AJCore_RA_Late_Notice {

	const FROM = 'sandip@intlord.com';
	const NAME = 'Sandip Nanda';
	const COPY = 'dyuti@intlord.com';

	/** Last notice per tenant: [ account => [ renter_id => [ sent, by, to, amount, surrender_by ] ] ]. The Email Log has every one. */
	const OPTION = 'ajcore_ra_late_notices';

	public static function init() {
		add_action( 'rest_api_init', array( __CLASS__, 'register_routes' ) );
		add_filter( 'ajcore_endpoint_catalog', array( __CLASS__, 'catalog' ) );
	}

	public static function register_routes() {
		register_rest_route( AJCore_Extensions::rest_namespace(), '/ops/rentec/tenants/(?P<id>\d+)/late-notice', array(
			'methods'             => WP_REST_Server::CREATABLE,
			'callback'            => array( __CLASS__, 'rest_send' ),
			'permission_callback' => array( 'AJCore_Extensions', 'can_manage_ops' ),
		) );
	}

	public static function catalog( $catalog ) {
		$catalog[] = array( 'surface' => 'OPS', 'method' => 'POST', 'path' => '/ops/rentec/tenants/{id}/late-notice', 'auth' => 'Admin', 'purpose' => 'Emails a late rent notice (Demand for Possession PDF) to a tenant household, or returns the PDF with preview=1.', 'app' => 'OPS rentec' );
		return $catalog;
	}

	/** renter_id => date of the last notice (Y-m-d), for the Tenants list. */
	public static function last_sent( $account ) {
		$all = get_option( self::OPTION, array() );
		return array_map( static function ( $notice ) {
			return substr( (string) ( $notice['sent'] ?? '' ), 0, 10 );
		}, is_array( $all ) ? (array) ( $all[ (string) $account ] ?? array() ) : array() );
	}

	public static function rest_send( WP_REST_Request $request ) {
		$account = AJCore_RA_Rentec::account_id_for( $request );
		if ( is_wp_error( $account ) ) {
			return $account;
		}
		$text   = static function ( $field ) use ( $request ) {
			return trim( sanitize_text_field( (string) $request->get_param( $field ) ) );
		};
		$notice = array(
			'date'     => current_time( 'Y-m-d' ),
			'names'    => $text( 'names' ),
			'premises' => $text( 'premises' ),
			'landlord' => $text( 'landlord' ),
			'amount'   => round( (float) $request->get_param( 'amount' ), 2 ),
			'by'       => $text( 'surrender_by' ),
		);
		if ( '' === $notice['names'] || '' === $notice['premises'] || '' === $notice['landlord'] || $notice['amount'] <= 0 ) {
			return new WP_Error( 'ajcore_late_notice_fields', __( 'Tenant, premises, rent balance and signer are required.', 'ajcore-ra' ), array( 'status' => 400 ) );
		}
		$day = DateTime::createFromFormat( '!Y-m-d', $notice['by'] );
		if ( ! $day || $day->format( 'Y-m-d' ) !== $notice['by'] || $notice['by'] <= $notice['date'] ) {
			return new WP_Error( 'ajcore_late_notice_date', __( 'The surrender date must be after today.', 'ajcore-ra' ), array( 'status' => 400 ) );
		}
		if ( rest_sanitize_boolean( $request->get_param( 'preview' ) ) ) {
			$pdf = self::pdf( $notice );
			return is_wp_error( $pdf ) ? $pdf : rest_ensure_response( array(
				'success' => true,
				'pdf'     => base64_encode( $pdf ), // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions
				'subject' => self::subject( $notice ),
				'message' => implode( "\n\n", self::email_lines( $notice ) ),
			) );
		}

		$to = array_values( array_unique( array_filter( array_map( 'sanitize_email', preg_split( '/[,;\s]+/', (string) $request->get_param( 'to' ) ) ), 'is_email' ) ) );
		if ( ! $to ) {
			return new WP_Error( 'ajcore_late_notice_to', __( 'Enter the tenant email address.', 'ajcore-ra' ), array( 'status' => 400 ) );
		}
		$renters = array_values( array_unique( array_filter( array_map( 'absint', array_merge( array( $request->get_param( 'id' ) ), (array) $request->get_param( 'renter_ids' ) ) ) ) ) );
		$owed    = self::owed_now( $account, $renters );
		if ( is_wp_error( $owed ) ) {
			return $owed;
		}
		if ( $owed <= 0.01 ) {
			return new WP_Error( 'ajcore_late_notice_paid', __( 'Not sent: nothing is overdue in Rentec now.', 'ajcore-ra' ), array( 'status' => 409 ) );
		}
		if ( abs( $owed - (float) $request->get_param( 'balance' ) ) > 0.01 ) {
			/* translators: %s: amount */
			return new WP_Error( 'ajcore_late_notice_changed', sprintf( __( 'Not sent: the balance is now $%s. Close this and click Send Late Rent Notice again.', 'ajcore-ra' ), number_format( $owed, 2 ) ), array( 'status' => 409 ) );
		}
		$pdf = self::pdf( $notice );
		if ( is_wp_error( $pdf ) ) {
			return $pdf;
		}
		$sent = self::mail( $to, $notice, $pdf );
		if ( is_wp_error( $sent ) ) {
			return $sent;
		}

		$user = wp_get_current_user();
		$all  = get_option( self::OPTION, array() );
		$all  = is_array( $all ) ? $all : array();
		foreach ( $renters as $renter ) {
			$all[ $account ][ $renter ] = array( 'sent' => current_time( 'mysql' ), 'by' => $user && $user->exists() ? $user->display_name : '', 'to' => implode( ', ', $sent['sent'] ), 'amount' => $notice['amount'], 'surrender_by' => $notice['by'] );
		}
		update_option( self::OPTION, $all, false );
		// The notice is out: from here on a problem is reported, never an error that would have it sent twice.
		$failed = array_values( array_diff( $to, $sent['sent'] ) );
		$warn   = $failed ? array( 'Not sent to ' . implode( ', ', $failed ) . ': ' . $sent['reason'] ) : array();
		if ( ! $sent['copy'] ) {
			$warn[] = 'The copy to ' . self::COPY . ' was not sent.';
		}
		// The name Files folds under the newest one. Once, on the main tenant: Rentec keeps identical files only once.
		$saved = AJCore_RA_Rentec::instance()->save_current_notice( $account, absint( $request->get_param( 'id' ) ), 'Late Rent Demand for Possession ' . $notice['date'] . '.pdf', $pdf );
		if ( is_wp_error( $saved ) ) {
			$warn[] = 'The copy was not saved in Files: ' . $saved->get_error_message();
		}
		return rest_ensure_response( array( 'success' => true, 'sent' => $sent['sent'], 'date' => $notice['date'], 'warning' => implode( ' ', $warn ) ) );
	}

	/** What the household owes by its dated ledgers right now. @return float|WP_Error */
	private static function owed_now( $account, array $renters ) {
		$ask = new WP_REST_Request( 'POST' );
		$ask->set_param( 'account', $account );
		$ask->set_param( 'renter_ids', $renters );
		$answer = AJCore_RA_Rentec::instance()->get_ops_rentec_tenants_overdue( $ask );
		if ( is_wp_error( $answer ) ) {
			return $answer;
		}
		$results = (array) ( $answer->get_data()['results'] ?? array() );
		if ( count( $results ) < count( $renters ) ) {
			return new WP_Error( 'ajcore_late_notice_unchecked', __( 'Not sent: Rentec did not confirm the balance. Try again in a minute.', 'ajcore-ra' ), array( 'status' => 424 ) );
		}
		$owed = 0.0;
		foreach ( $results as $result ) {
			$owed += ! empty( $result['overdue'] ) ? -(float) $result['true_balance'] : 0.0;
		}
		return round( $owed, 2 );
	}

	private static function long_date( $date ) {
		return DateTime::createFromFormat( '!Y-m-d', $date )->format( 'F j, Y' );
	}

	/** The notice. Wording is the owner's; only the filled-in parts change. */
	private static function notice_html( array $n ) {
		$names = esc_html( $n['names'] );
		$place = esc_html( $n['premises'] );
		$owed  = '$' . number_format( $n['amount'], 2 );
		$date  = DateTime::createFromFormat( '!Y-m-d', $n['date'] )->format( 'm/d/Y' );
		$by    = self::long_date( $n['by'] );
		$sign  = esc_html( $n['landlord'] );
		return '<!doctype html><html><head><meta charset="utf-8"><style>'
			. '@page{margin:0.55in}body{font-family:"DejaVu Sans",sans-serif;font-size:9.5pt;line-height:1.3;color:#000}h1{font-size:13pt;font-weight:normal;text-align:center;margin:0 0 14pt}p{margin:0 0 11pt}ul{margin:0 0 11pt;padding-left:14pt}.lead{margin-bottom:0}.who{font-size:12pt;margin:0}'
			. '</style></head><body><h1>DEMAND FOR POSSESSION</h1>'
			. "<p>Date <u>{$date}</u></p>"
			. "<p class=\"who\"><b>TENANT</b>: <u>{$names}</u></p><p class=\"who\"><b>PREMISES</b>: {$place}</p><p><b>RENT BALANCE</b>: <u>{$owed}</u></p>"
			. "<p>Landlord and Tenant entered into a Residential Rental Contract for the Premises. Tenant is in breach of the Lease or is holding over after the expiration of the Lease. The purposes of this Notice are to terminate the Lease or terminate Tenant's right to possession of the Premises, if applicable, and to demand possession of the Premises.</p>"
			. '<p class="lead"><b>TENANT BREACH/TERMINATION</b> (PARAGRAPH 17)<br><b>DESCRIPTION OF BREACH</b>: Tenant is in breach of the Lease, as follows:</p>'
			. "<ul><li>Tenant's failure to pay the full amount of rent due under the Lease, OR</li><li>Tenant's continuous or reoccurring failure to perform a promise, duty or obligation agreed to by Tenant in the Lease or imposed upon Tenant by law for a period of five (5) days from the date Landlord notified Tenant in writing of such failure</li></ul>"
			. "<p class=\"lead\"><b>TERMINATION</b>: Based on Tenant's breach of the Lease, and in accordance with the Lease, Landlord hereby:</p>"
			. "<ul><li>Terminates Tenant's right to possession of the Premises without terminating the Lease</li></ul>"
			. "<p><b>DEMAND FOR POSSESSION</b>: LANDLORD HEREBY DEMANDS THAT TENANT SURRENDER POSSESSION OF THE PREMISES:<br>ON OR BEFORE <b>{$by}</b>, before 5pm EST</p>"
			. '<p class="lead"><b>CONSEQUENCES FOR FAILING TO SURRENDER POSSESSION</b>: If Tenant fails or refuses to timely surrender possession of the Premises, Landlord shall be entitled to reenter and retake possession of the Premises through a summary ejectment proceeding. If a summary ejectment proceeding is instituted against Tenant, Landlord shall be entitled to recover from Tenant the following fees/costs in accordance with NC General Statutes §42-46:</p>'
			. "<ul><li>filing fees charged by the court</li><li>costs for service of process</li><li>the relevant Complaint-Filing Fee, Court Appearance Fee or Second Trial Fee</li><li>reasonable attorneys' fees</li></ul>"
			. "<p style=\"margin-top:24pt\"><b>{$sign}</b></p></body></html>";
	}

	/** @return string|WP_Error PDF bytes */
	private static function pdf( array $notice ) {
		$autoload = __DIR__ . '/lib/dompdf/vendor/autoload.php';
		if ( ! file_exists( $autoload ) ) {
			return new WP_Error( 'ajcore_late_notice_pdf', __( 'The PDF library is missing from AJCore-RA.', 'ajcore-ra' ), array( 'status' => 424 ) );
		}
		require_once $autoload;
		$cache = trailingslashit( get_temp_dir() ) . 'ajcore-ra-pdf';
		wp_mkdir_p( $cache );
		try {
			$options = new \Dompdf\Options();
			$options->set( 'isRemoteEnabled', false );
			$options->set( 'isPhpEnabled', false );
			$options->set( 'isJavascriptEnabled', false );
			$options->set( 'tempDir', $cache );
			$options->set( 'fontCache', $cache );
			$dompdf = new \Dompdf\Dompdf( $options );
			$dompdf->loadHtml( self::notice_html( $notice ), 'UTF-8' );
			$dompdf->setPaper( 'letter' );
			$dompdf->render();
			return (string) $dompdf->output();
		} catch ( \Throwable $e ) {
			return new WP_Error( 'ajcore_late_notice_pdf', 'PDF: ' . $e->getMessage(), array( 'status' => 424 ) );
		}
	}

	private static function subject( array $n ) {
		return 'Late Rent Notice: Demand for Possession, ' . $n['premises'];
	}

	/** The email's paragraphs. */
	private static function email_lines( array $n ) {
		return array(
			$n['names'] . ',',
			'Your rent is past due. The attached Demand for Possession is for ' . $n['premises'] . '.',
			'Rent balance: $' . number_format( $n['amount'], 2 ) . "\nSurrender possession by: " . self::long_date( $n['by'] ) . ', before 5pm EST',
			'Please read the attached notice. Reply to this email with any questions.',
			$n['landlord'],
		);
	}

	/** One email each. @return array{sent:string[],copy:bool,reason:string}|WP_Error when no tenant got it */
	private static function mail( array $to, array $n, $pdf ) {
		$dir  = trailingslashit( get_temp_dir() ) . 'ajcore-ra-notice-' . wp_generate_password( 12, false, false );
		$file = $dir . '/Demand for Possession ' . $n['date'] . '.pdf'; // the name the tenant sees
		if ( ! wp_mkdir_p( $dir ) || false === file_put_contents( $file, $pdf ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions
			return new WP_Error( 'ajcore_late_notice_file', __( 'Not sent: the PDF could not be written.', 'ajcore-ra' ), array( 'status' => 424 ) );
		}
		$subject = self::subject( $n );
		$lines   = self::email_lines( $n );
		$html    = '<div style="max-width:560px;font:16px/1.5 Arial,Helvetica,sans-serif;color:#1f2937">' . implode( '', array_map( static function ( $line ) {
			return '<p style="margin:0 0 14px">' . nl2br( esc_html( $line ) ) . '</p>';
		}, $lines ) ) . '</div>';
		$headers = array( 'Content-Type: text/html; charset=UTF-8', 'Reply-To: ' . self::NAME . ' <' . self::FROM . '>' );
		$reason  = '';
		$capture = static function ( $error ) use ( &$reason ) {
			$reason = function_exists( 'ajcore_mail_error_detail' ) ? ajcore_mail_error_detail( $error ) : ( is_wp_error( $error ) ? $error->get_error_message() : '' );
		};
		$note    = '';
		$plain   = static function ( $phpmailer ) use ( $lines, &$note ) {
			$phpmailer->AltBody = ( '' !== $note ? $note . "\n\n" : '' ) . implode( "\n\n", $lines );
		};
		$kit = null;
		if ( class_exists( 'AJForms_Admin' ) ) {
			$admin = AJForms_Admin::$instance ? AJForms_Admin::$instance : new AJForms_Admin();
			$kit   = $admin->get_email_toolkit();
		}
		add_action( 'wp_mail_failed', $capture, 5 );
		add_action( 'phpmailer_init', $plain, 5 );
		// Same mail profile as the vendor emails, which also go out as @intlord.com.
		$send = static function ( $address, $subject, $html ) use ( $kit, $headers, $file ) {
			return $kit && $kit['send']( array( $address ), $subject, $html, $headers, self::FROM, self::NAME, AJCore_RA_Rentec::vendor_mail_profile(), array( $file ) );
		};
		$sent = array();
		foreach ( $to as $address ) {
			if ( $send( $address, $subject, $html ) ) {
				$sent[] = $address;
			}
		}
		$why  = '' !== $reason ? wp_strip_all_tags( $reason ) : __( 'no reason given', 'ajcore-ra' );
		$note = 'Copy of the notice sent to ' . implode( ', ', $sent ) . '.';
		$copy = $sent && $send( self::COPY, 'Copy: ' . $subject, '<p style="font:14px Arial,Helvetica,sans-serif;color:#6b7280">' . esc_html( $note ) . '</p>' . $html );
		remove_action( 'wp_mail_failed', $capture, 5 );
		remove_action( 'phpmailer_init', $plain, 5 );
		wp_delete_file( $file );
		@rmdir( $dir ); // phpcs:ignore WordPress.PHP.NoSilencedErrors, WordPress.WP.AlternativeFunctions
		/* translators: 1: sender address, 2: the mail provider's reason */
		return $sent ? array( 'sent' => $sent, 'copy' => (bool) $copy, 'reason' => $why ) : new WP_Error( 'ajcore_late_notice_mail', sprintf( __( 'Not sent from %1$s. %2$s', 'ajcore-ra' ), self::FROM, $why ), array( 'status' => 424 ) );
	}
}
