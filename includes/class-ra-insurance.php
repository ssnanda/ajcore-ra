<?php
/**
 * Rentec side of AJCore's Insurance module (AJCore modules/insurance): who needs a policy.
 *
 *  - tenants:    current residential, UPOS, SCPB and other commercial tenants, excluding service programs.
 *  - owners:     every Rentec owner with the homes and buildings they own.
 *  - properties: every home and building (units collapse to their building: a policy covers the building), with its owner.
 *  - former:     tenants who moved out or were archived, with the last home they had (same programs left out as for tenants).
 *  - places:     every home, building and unit on its own, so a policy of a former tenant can be filed on the unit.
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
		add_filter( 'ajcore_insurance_files', static function () {
			return AJCore_RA_Rentec::insurance_files();
		} );
		add_filter( 'ajcore_insurance_file_bytes', static function ( $bytes, $account, $file_id ) {
			return AJCore_RA_Rentec::file_bytes( (string) $account, $file_id );
		}, 10, 3 );
		add_filter( 'ajcore_insurance_match', array( __CLASS__, 'match' ), 10, 2 );
		add_filter( 'ajcore_insurance_mail_profile', array( __CLASS__, 'mail_profile' ) );
	}

	public static function mail_profile( $profile ) {
		return '' !== (string) $profile ? $profile : AJCore_RA_Rentec::vendor_mail_profile();
	}

	/**
	 * Who a policy paper is about: the Rentec tenant (sender's email, else the named insured) and the property (the
	 * insured address, else the tenant's unit). Only a single clear match counts; several give ''.
	 *
	 * @param array $q name, address, email
	 * @return array renter_id, property_id ('' when not found)
	 */
	public static function match( $hit, $q ) {
		if ( ! class_exists( 'AJCore_RA_Property_Match' ) ) {
			return $hit;
		}
		$name = trim( (string) ( $q['name'] ?? '' ) );
		$addr = trim( (string) ( $q['address'] ?? '' ) );
		$prop = '' !== $addr ? AJCore_RA_Property_Match::find_in_text( $addr ) : null;
		$ten  = '' !== $name ? AJCore_RA_Property_Match::tenant_in_text( $name ) : null;
		$ten  = ! $ten && '' !== $name ? AJCore_RA_Property_Match::tenant_by_name( $name ) : $ten;
		if ( ! $ten && '' === $name ) { // no name on the paper: the tenant who sent it
			$ten = AJCore_RA_Property_Match::tenant_by_email( (string) ( $q['email'] ?? '' ) );
		}
		return array(
			'renter_id'   => $ten ? (string) $ten['renter_id'] : '',
			'property_id' => $prop ? (string) $prop['id'] : ( $ten ? (string) $ten['property_id'] : '' ),
		);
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

	/**
	 * Rentec's property list as one flat map id => row. The list may be flat (units carry sub_of) or nested
	 * (include_subunits: units also under 'subunits'); both are read, each unit once, sub_of filled from the nesting.
	 */
	private static function flat( array $rows, $parent = '', array &$out = array() ) {
		foreach ( $rows as $p ) {
			if ( ! is_array( $p ) || empty( $p['property_id'] ) ) {
				continue;
			}
			$id   = (string) $p['property_id'];
			$subs = isset( $p['subunits'] ) && is_array( $p['subunits'] ) ? $p['subunits'] : array();
			unset( $p['subunits'] );
			if ( '' !== $parent && '' === self::sub_of( $p ) ) {
				$p['sub_of'] = $parent;
			}
			if ( ! isset( $out[ $id ] ) ) {
				$out[ $id ] = $p;
			}
			self::flat( $subs, $id, $out );
		}
		return $out;
	}

	/** Group UPOS and SCPB together and keep other commercial rentals separate. */
	private static function kind( array $raw, $pid ) {
		if ( self::hidden( $raw, $pid ) ) {
			return '';
		}
		$key   = static function ( $name ) {
			return preg_replace( '/[^a-z0-9]/', '', strtolower( (string) $name ) );
		};
		$suite = $key( apply_filters( 'ajcore_ra_suite_property', 'UPOS' ) );
		$named = array();
		foreach ( array_merge( (array) apply_filters( 'ajcore_ra_rentec_picker_groups', AJCore_RA_Rentec::RENTEC_PICKER_GROUPS ), (array) apply_filters( 'ajcore_ra_rentec_picker_hidden', AJCore_RA_Rentec::RENTEC_PICKER_HIDDEN ) ) as $name ) {
			$named[ $key( $name ) ] = true;
		}
		$commercial = false;
		for ( $up = (string) $pid, $depth = 0; '' !== $up && isset( $raw[ $up ] ) && $depth < 10; $up = self::sub_of( $raw[ $up ] ), $depth++ ) {
			$name = $key( $raw[ $up ]['nickname'] ?? '' );
			if ( 'scpb' === $name || ( '' !== $suite && $name === $suite ) ) {
				return 'commercial';
			}
			if ( isset( $named[ $name ] ) ) {
				return '';
			}
			if ( 'commercial' === strtolower( trim( (string) ( $raw[ $up ]['ptype'] ?? '' ) ) ) ) {
				$commercial = true;
			}
		}
		return $commercial ? 'commercial_other' : 'residential';
	}

	/**
	 * True when the property or a parent is a program, not a building we insure: the Tenants tab's hidden names
	 * (UPOS_VO, Alliance Virtual Offices, OPUS_VO, Registered Agent, Wozig, conference rooms).
	 */
	private static function hidden( array $raw, $pid ) {
		$key    = static function ( $name ) {
			return preg_replace( '/[^a-z0-9]/', '', strtolower( (string) $name ) );
		};
		$hidden = array_map( $key, (array) apply_filters( 'ajcore_ra_rentec_picker_hidden', AJCore_RA_Rentec::RENTEC_PICKER_HIDDEN ) );
		for ( $up = (string) $pid, $depth = 0; '' !== $up && isset( $raw[ $up ] ) && $depth < 10; $up = self::sub_of( $raw[ $up ] ), $depth++ ) {
			$nick = (string) ( $raw[ $up ]['nickname'] ?? '' );
			if ( in_array( $key( $nick ), $hidden, true ) ) {
				return true;
			}
			foreach ( AJCore_RA_Rentec::RENTEC_PICKER_HIDDEN_CONTAINS as $part ) {
				if ( false !== stripos( $nick, $part ) ) {
					return true;
				}
			}
		}
		return false;
	}

	/** Adds a tenant who moved out to $out['former'], with their last home ($lease_pid: from their newest lease, the fallback). */
	private static function add_former( array &$out, $acct, array $raw, array $info, array $t, $lease_pid ) {
		$pid  = '';
		$best = '';
		foreach ( (array) ( $t['properties'] ?? array() ) as $tp ) {
			if ( is_array( $tp ) && ! empty( $tp['property_id'] ) && ( '' === $pid || strcmp( (string) ( $tp['move_in'] ?? '' ), $best ) > 0 ) ) {
				$best = (string) ( $tp['move_in'] ?? '' );
				$pid  = (string) $tp['property_id'];
			}
		}
		$pid = '' !== $pid ? $pid : (string) $lease_pid;
		if ( '' === $pid || ! isset( $info[ $pid ] ) || '' === self::kind( $raw, $pid ) ) {
			return;
		}
		$out['former'][] = array(
			'key'            => 'renter:' . $acct . ':' . $t['renter_id'],
			'name'           => self::name( $t ),
			'property_key'   => $acct . ':' . $pid,
			'property_label' => $info[ $pid ]['label'],
		);
	}

	public static function parties( $in ) {
		$out = array( 'tenants' => array(), 'owners' => array(), 'properties' => array(), 'former' => array(), 'places' => array(), 'note' => '' );
		try {
			$props_by_acct  = AJCore_RA_Rentec::rows_for_sync( 'properties' );
			$tenant_accts   = AJCore_RA_Rentec::rows_for_sync( 'tenants' );
			$owner_accts    = AJCore_RA_Rentec::rows_for_sync( 'owners' );
			$lease_accts    = AJCore_RA_Rentec::rows_for_sync( 'leases' );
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
		$lease_accts = is_wp_error( $lease_accts ) ? array() : (array) $lease_accts;
		$today       = current_time( 'Y-m-d' );

		foreach ( $props_by_acct as $acct => $data ) {
			$acct = (string) $acct;
			$raw  = self::flat( (array) ( $data['rows'] ?? array() ) );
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
			$ids = array(); // building => its own Rentec id and its units' (mail matched to a unit counts for the building)
			foreach ( $info as $id => $i ) {
				$ids[ $i['building'] ][] = (string) $id;
			}
			foreach ( $info as $id => $i ) {
				if ( ! $i['is_unit'] && ! self::hidden( $raw, $id ) ) { // every building except VO / Alliance / Registered Agent programs
					$out['properties'][] = array( 'key' => $acct . ':' . $id, 'label' => $i['label'], 'owner_key' => $i['owner'], 'ids' => $ids[ $id ] ?? array( (string) $id ) );
				}
				if ( ! self::hidden( $raw, $id ) ) { // multi: a building with units, so not one home
					$out['places'][] = array( 'key' => $acct . ':' . $id, 'label' => $i['label'], 'building' => $acct . ':' . $i['building'], 'multi' => ! $i['is_unit'] && count( $ids[ $id ] ?? array() ) > 1 );
				}
			}

			// Current leases by tenant (the fallback when the tenant record lists no unit).
			$leases = array();
			$past   = array(); // renter id => array( lease start, property id ): the newest lease, also when it has ended
			foreach ( (array) ( $lease_accts[ $acct ]['rows'] ?? array() ) as $l ) {
				$end = substr( (string) ( $l['lease_end'] ?? '' ), 0, 10 );
				if ( is_array( $l ) && ! empty( $l['renter_id'] ) && ! empty( $l['property_id'] ) ) {
					$begin = (string) ( $l['lease_begin'] ?? '' );
					if ( ! isset( $past[ (string) $l['renter_id'] ] ) || strcmp( $begin, $past[ (string) $l['renter_id'] ][0] ) > 0 ) {
						$past[ (string) $l['renter_id'] ] = array( $begin, (string) $l['property_id'] );
					}
				}
				if ( is_array( $l ) && ! empty( $l['renter_id'] ) && ! empty( $l['property_id'] ) && ( '' === $end || $end >= $today ) ) {
					$leases[ (string) $l['renter_id'] ] = (string) $l['property_id'];
				}
			}
			foreach ( (array) ( $tenant_accts[ $acct ]['rows'] ?? array() ) as $t ) {
				if ( ! is_array( $t ) || empty( $t['renter_id'] ) ) {
					continue;
				}
				$rid  = (string) $t['renter_id'];
				if ( ! empty( $t['archived'] ) ) {
					self::add_former( $out, $acct, $raw, $info, $t, $past[ $rid ][1] ?? '' );
					continue;
				}
				$pid  = '';
				$best = '';
				foreach ( (array) ( $t['properties'] ?? array() ) as $tp ) {
					if ( ! is_array( $tp ) || empty( $tp['property_id'] ) ) {
						continue;
					}
					// Same occupancy rule as Rentec Tenants. Lease expiry alone does not mean moved out.
					$out_date = substr( (string) ( $tp['move_out'] ?? '' ), 0, 10 );
					if ( ! empty( $out_date ) && '0000-00-00' !== $out_date && $out_date < $today ) {
						continue;
					}
					if ( '' === $pid || strcmp( (string) ( $tp['move_in'] ?? '' ), $best ) > 0 ) {
						$best = (string) ( $tp['move_in'] ?? '' );
						$pid  = (string) $tp['property_id'];
					}
				}
				if ( '' === $pid ) {
					$pid = $leases[ $rid ] ?? '';
				}
				if ( '' === $pid ) { // not living anywhere now
					self::add_former( $out, $acct, $raw, $info, $t, $past[ $rid ][1] ?? '' );
					continue;
				}
				$kind = self::kind( $raw, $pid );
				if ( '' === $kind ) {
					continue; // Excluded Rentec program.
				}
				// Rentec Tenants uses address2 or the unit nickname even when the unit has a street.
				$suite = '';
				if ( 'commercial' === $kind && preg_match( '/^1914\s+J\.?\s*N\.?\s+PEASE\s+PL(?:ACE)?\b/i', $info[ $pid ]['label'] ?? '' ) ) {
					foreach ( array( 'address2', 'nickname' ) as $field ) {
						$value = trim( (string) ( $raw[ $pid ][ $field ] ?? '' ) );
						if ( preg_match( '/^(?:(?:UPOS|1914)[\s-]+)?(?:(?:suite|ste|unit)[.\s#-]*)?#?\s*([a-z]*\d[\w-]*)$/i', $value, $match ) ) {
							$suite = 'Suite #' . $match[1];
							break;
						}
					}
				}
				$out['tenants'][] = array(
					'suite_label'    => $suite,
					'key'            => 'renter:' . $acct . ':' . $rid,
					'name'           => self::name( $t ),
					'email'          => strtolower( trim( (string) ( $t['email'] ?? '' ) ) ),
					'property_key'   => $acct . ':' . $pid,
					'property_label' => $info[ $pid ]['label'] ?? ( 'Property ' . $pid ),
					'kind'           => $kind,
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
