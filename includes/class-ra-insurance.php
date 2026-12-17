<?php
/**
 * Rentec side of AJCore's Insurance module (AJCore modules/insurance): who needs a policy.
 *
 *  - tenants:    every current tenant (not archived, living in a unit now), with the unit and residential / commercial.
 *  - owners:     every Rentec owner with the homes and buildings they own.
 *  - properties: every home and building (units collapse to their building: a policy covers the building), with its owner.
 *
 * Each tenant also carries owner_key (the owner of their unit), so the upload link can use that owner's domain.
 * Keys: tenant "renter:<account>:<renter_id>", owner "owner:<account>:<owner_id>", property "<account>:<property_id>".
 * Read-only, from the local Rentec copy (AJCore_RA_Rentec::rows_for_sync): a page load never calls Rentec.
 * Also picks the mail profile the upload-link emails use: the Rentec vendor profile, which already sends as @intlord.com.
 *
 * @package AJCore_RA
 */

defined( 'ABSPATH' ) || exit;

class AJCore_RA_Insurance {

	public static function init() {
		add_filter( 'ajcore_insurance_parties', array( __CLASS__, 'parties' ) );
		add_filter( 'ajcore_insurance_mail_profile', array( __CLASS__, 'mail_profile' ) );
	}

	public static function mail_profile( $profile ) {
		return '' !== (string) $profile ? $profile : AJCore_RA_Rentec::vendor_mail_profile();
	}

	private static function sub_of( array $row ) {
		$s = $row['sub_of'] ?? '';
		if ( is_array( $s ) ) {
			$s = $s['property_id'] ?? '';
		}
		return ( '' === (string) $s || '0' === (string) $s ) ? '' : (string) $s;
	}

	private static function name( array $r ) {
		$person = trim( (string) ( $r['f_name'] ?? '' ) . ' ' . (string) ( $r['l_name'] ?? '' ) );
		$co     = trim( (string) ( $r['company'] ?? '' ) );
		return '' !== $co ? $co . ( '' !== $person && $person !== $co ? ' (' . $person . ')' : '' ) : $person;
	}

	public static function parties( $in ) {
		$out = array( 'tenants' => array(), 'owners' => array(), 'properties' => array(), 'note' => '' );
		try {
			$props_by_acct  = AJCore_RA_Rentec::rows_for_sync( 'properties' );
			$tenant_accts   = AJCore_RA_Rentec::rows_for_sync( 'tenants' );
			$owner_accts    = AJCore_RA_Rentec::rows_for_sync( 'owners' );
			$lease_accts    = AJCore_RA_Rentec::rows_for_sync( 'leases' );
			$residential    = AJCore_RA_Rentec::residential_units();
		} catch ( \Throwable $e ) {
			$out['note'] = 'Rentec: ' . $e->getMessage();
			return $out;
		}
		foreach ( array( $props_by_acct, $tenant_accts, $owner_accts ) as $res ) {
			if ( is_wp_error( $res ) ) {
				$out['note'] = 'Rentec: ' . $res->get_error_message();
				return $out;
			}
		}
		$residential = is_wp_error( $residential ) ? array() : (array) $residential;
		$lease_accts = is_wp_error( $lease_accts ) ? array() : (array) $lease_accts;
		$today       = current_time( 'Y-m-d' );

		foreach ( $props_by_acct as $acct => $data ) {
			$acct = (string) $acct;
			$raw  = array();
			foreach ( (array) ( $data['rows'] ?? array() ) as $p ) {
				if ( is_array( $p ) && ! empty( $p['property_id'] ) ) {
					$raw[ (string) $p['property_id'] ] = $p;
				}
			}
			// Each property: its building (itself, or the addressed parent of a unit) and a label.
			$info = array();
			foreach ( $raw as $id => $p ) {
				$parent_id = self::sub_of( $p );
				$parent    = '' !== $parent_id && isset( $raw[ $parent_id ] ) ? $raw[ $parent_id ] : null;
				$addr      = trim( (string) ( $p['address'] ?? '' ) );
				$nick      = trim( (string) ( $p['nickname'] ?? '' ) );
				$is_unit   = '' === $addr && $parent && '' !== trim( (string) ( $parent['address'] ?? '' ) );
				$src       = $is_unit ? $parent : $p;
				$street    = $is_unit ? trim( (string) $parent['address'] ) : $addr;
				if ( '' === $street || ! preg_match( '/\d/', $street ) ) {
					continue; // a community / group with no street address
				}
				$city  = trim( (string) ( $src['city'] ?? '' ) );
				$label = $street . ( '' !== $city ? ', ' . $city : '' );
				$owner = (string) ( $p['owner_id'] ?? '' );
				if ( ( '' === $owner || '0' === $owner ) && $is_unit ) {
					$owner = (string) ( $parent['owner_id'] ?? '' );
				}
				$info[ $id ] = array(
					'building' => $is_unit ? $parent_id : $id,
					'label'    => $is_unit && '' !== $nick ? $label . ' · Unit ' . $nick : $label,
					'owner'    => '' === $owner || '0' === $owner ? '' : 'owner:' . $acct . ':' . $owner,
					'is_unit'  => $is_unit,
				);
			}
			foreach ( $info as $id => $i ) {
				if ( ! $i['is_unit'] ) {
					$out['properties'][] = array( 'key' => $acct . ':' . $id, 'label' => $i['label'], 'owner_key' => $i['owner'] );
				}
			}

			// Current leases by tenant (the fallback when the tenant record lists no unit).
			$leases = array();
			foreach ( (array) ( $lease_accts[ $acct ]['rows'] ?? array() ) as $l ) {
				$end = substr( (string) ( $l['lease_end'] ?? '' ), 0, 10 );
				if ( is_array( $l ) && ! empty( $l['renter_id'] ) && ! empty( $l['property_id'] ) && ( '' === $end || $end >= $today ) ) {
					$leases[ (string) $l['renter_id'] ] = (string) $l['property_id'];
				}
			}
			foreach ( (array) ( $tenant_accts[ $acct ]['rows'] ?? array() ) as $t ) {
				if ( ! is_array( $t ) || empty( $t['renter_id'] ) || ! empty( $t['archived'] ) ) {
					continue;
				}
				$rid  = (string) $t['renter_id'];
				$pid  = '';
				$best = '';
				foreach ( (array) ( $t['properties'] ?? array() ) as $tp ) {
					if ( is_array( $tp ) && ! empty( $tp['property_id'] ) && empty( $tp['move_out'] ) && ( '' === $pid || strcmp( (string) ( $tp['move_in'] ?? '' ), $best ) > 0 ) ) {
						$best = (string) ( $tp['move_in'] ?? '' );
						$pid  = (string) $tp['property_id'];
					}
				}
				if ( '' === $pid ) {
					$pid = $leases[ $rid ] ?? '';
				}
				if ( '' === $pid ) {
					continue; // not living anywhere now
				}
				$out['tenants'][] = array(
					'key'            => 'renter:' . $acct . ':' . $rid,
					'name'           => self::name( $t ),
					'email'          => strtolower( trim( (string) ( $t['email'] ?? '' ) ) ),
					'property_key'   => $acct . ':' . $pid,
					'property_label' => $info[ $pid ]['label'] ?? ( 'Property ' . $pid ),
					'kind'           => isset( $residential[ $acct ][ (int) $pid ] ) ? 'residential' : 'commercial',
					'owner_key'      => $info[ $pid ]['owner'] ?? '',
				);
			}

			$owned = array();
			foreach ( $info as $id => $i ) {
				if ( ! $i['is_unit'] && '' !== $i['owner'] ) {
					$owned[ $i['owner'] ][] = array( 'key' => $acct . ':' . $id, 'label' => $i['label'] );
				}
			}
			foreach ( (array) ( $owner_accts[ $acct ]['rows'] ?? array() ) as $o ) {
				if ( ! is_array( $o ) || empty( $o['owner_id'] ) || ! empty( $o['archived'] ) ) {
					continue;
				}
				$key             = 'owner:' . $acct . ':' . $o['owner_id'];
				$out['owners'][] = array(
					'key'        => $key,
					'name'       => self::name( $o ),
					'email'      => strtolower( trim( (string) ( $o['email'] ?? '' ) ) ),
					'properties' => $owned[ $key ] ?? array(),
				);
			}
		}
		usort( $out['tenants'], static function ( $a, $b ) {
			return strcasecmp( $a['property_label'], $b['property_label'] );
		} );
		usort( $out['owners'], static function ( $a, $b ) {
			return strcasecmp( $a['name'], $b['name'] );
		} );
		if ( ! $out['tenants'] && ! $out['owners'] ) {
			$out['note'] = 'The Rentec copy has no current tenants or owners yet (Rentec Sync fills it).';
		}
		return $out;
	}
}
