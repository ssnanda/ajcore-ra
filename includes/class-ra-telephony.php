<?php
/**
 * Telephony Management: the lease side (AJCore API 28 filters). AJCore owns the engine; this supplies suite-lease scopes,
 * offboarding candidates, the lease recheck before a case runs, and the "another active lease" check.
 *
 * Leases are the Rentec leases Suite Sync tracks as Local Services (AJCore_RA_Suite_Sync::lease_rows()).
 * Scope key: "lease:<local_service_id>".
 */

if ( ! defined( 'WPINC' ) ) {
	die;
}

class AJCore_RA_Telephony {

	public static function init() {
		add_filter( 'ajcore_telephony_assignment_scopes', array( __CLASS__, 'scopes' ), 10, 2 );
		add_filter( 'ajcore_telephony_offboarding_candidates', array( __CLASS__, 'candidates' ), 10, 2 );
		add_filter( 'ajcore_telephony_offboarding_guard', array( __CLASS__, 'guard' ), 10, 2 );
		add_filter( 'ajcore_telephony_resource_in_use', array( __CLASS__, 'in_use' ), 10, 4 );
	}

	private static function leases() {
		return class_exists( 'AJCore_RA_Suite_Sync' ) && method_exists( 'AJCore_RA_Suite_Sync', 'lease_rows' ) ? (array) AJCore_RA_Suite_Sync::lease_rows() : array();
	}

	private static function property() {
		return (string) apply_filters( 'ajcore_ra_suite_property', 'UPOS' );
	}

	private static function scope_for( array $l ) {
		return array(
			'key'        => 'lease:' . $l['service_id'],
			'type'       => 'lease',
			'service_id' => $l['service_id'],
			'property'   => self::property(),
			'suite'      => $l['suite'],
			'lease_end'  => $l['lease_end'],
			'days_left'  => null === $l['days_left'] ? null : (int) $l['days_left'],
			'status'     => isset( $l['status'] ) ? (string) $l['status'] : '',
			'active'     => self::active( $l ),
			'label'      => 'Suite ' . $l['suite'] . ' lease' . ( $l['lease_end'] ? ' (ends ' . $l['lease_end'] . ')' : '' ),
		);
	}

	private static function lease_by_key( $key ) {
		foreach ( self::leases() as $l ) {
			if ( 'lease:' . $l['service_id'] === $key ) {
				return $l;
			}
		}
		return null;
	}

	private static function active( array $l ) {
		return null === $l['days_left'] || (int) $l['days_left'] >= 0;
	}

	/** The customer's suite leases as assignment scopes. */
	public static function scopes( $scopes, $customer_id ) {
		$scopes = (array) $scopes;
		foreach ( self::leases() as $l ) {
			if ( (string) $l['customer_id'] === (string) $customer_id && '' !== $l['service_id'] ) {
				$scopes[] = self::scope_for( $l );
			}
		}
		return $scopes;
	}

	/** Leases ending within $days or already ended. AJCore keeps only customers with active phone services. */
	public static function candidates( $list, $days ) {
		$list = (array) $list;
		foreach ( self::leases() as $l ) {
			if ( null === $l['days_left'] || (int) $l['days_left'] > (int) $days || '' === $l['customer_id'] ) {
				continue;
			}
			$scope  = self::scope_for( $l );
			$list[] = array(
				'customer_id'   => $l['customer_id'],
				'customer_name' => $l['customer_name'],
				'scope'         => $scope,
				'scope_label'   => $scope['label'],
				'end_date'      => $l['lease_end'],
				'days_left'     => (int) $l['days_left'],
				'status'        => $l['status'],
			);
		}
		return $list;
	}

	/**
	 * Before a case runs: if its lease was renewed or extended (end date later than when the case was made, or now open-ended),
	 * or the lease is no longer tracked, stop and send the case back to draft.
	 */
	public static function guard( $ok, $case ) {
		if ( is_wp_error( $ok ) ) {
			return $ok;
		}
		$scope = isset( $case['scope'] ) && is_array( $case['scope'] ) ? $case['scope'] : array();
		if ( empty( $scope['key'] ) || 0 !== strpos( (string) $scope['key'], 'lease:' ) ) {
			return $ok;
		}
		$l = self::lease_by_key( (string) $scope['key'] );
		if ( ! $l ) {
			return new WP_Error( 'ra_lease_missing', 'The lease is no longer tracked (cancelled or removed in Rentec). Review the case.' );
		}
		if ( '' === (string) $l['lease_end'] ) {
			return new WP_Error( 'ra_lease_open', 'The lease now has no end date (renewed or month-to-month). Review the case.' );
		}
		if ( ! empty( $scope['lease_end'] ) && $l['lease_end'] > $scope['lease_end'] ) {
			return new WP_Error( 'ra_lease_extended', 'The lease was extended to ' . $l['lease_end'] . '. Review the case.' );
		}
		return $ok;
	}

	/**
	 * A designation without a lease scope, offboarded under one lease, while the same customer still has another active
	 * lease: keep it (it may serve the other suite).
	 */
	public static function in_use( $reason, $resource, $assignment, $case ) {
		if ( $reason ) {
			return $reason;
		}
		$case_key = isset( $case['scope']['key'] ) ? (string) $case['scope']['key'] : '';
		$asg_key  = isset( $assignment['scope']['key'] ) ? (string) $assignment['scope']['key'] : '';
		if ( '' === $case_key || '' !== $asg_key ) {
			return false;
		}
		foreach ( self::leases() as $l ) {
			if ( (string) $l['customer_id'] === (string) $assignment['customer_id'] && 'lease:' . $l['service_id'] !== $case_key && self::active( $l ) ) {
				return 'customer still has an active lease for suite ' . $l['suite'];
			}
		}
		return false;
	}
}
