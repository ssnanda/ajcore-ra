<?php
/**
 * RA records that follow a customer when AJCore merges duplicate Stripe customers
 * (AJCore_Customer_Merge does the moving, logging and undoing).
 */

if ( ! defined( 'WPINC' ) ) {
	die;
}

class AJCore_RA_Customer_Merge {

	public static function init() {
		add_filter( 'ajcore_customer_merge_moves', array( __CLASS__, 'moves' ), 10, 3 );
	}

	/** The customer an ID belongs to; the ID itself with an AJCore that has no merge class. */
	public static function primary( $customer_id ) {
		return class_exists( 'AJCore_Customer_Merge' ) ? AJCore_Customer_Merge::primary( $customer_id ) : $customer_id;
	}

	/** SQL condition: the column holds a merged (non-primary) customer. */
	public static function sql_is_merged( $column ) {
		return class_exists( 'AJCore_Customer_Merge' ) ? AJCore_Customer_Merge::sql_is_merged( $column ) : '0=1';
	}

	public static function moves( $moves, $primary_id, $merged_id ) {
		$p = ajcore_get_portal_db()->prefix;
		foreach ( array( 'ra' => 'Registered Agent onboarding', 'llc' => 'LLC Setup onboarding' ) as $kind => $label ) {
			$moves = array_merge( $moves, AJCore_Customer_Merge::swap_blank( $p . 'aj_ra_onboarding', 'customer_id', $primary_id, $merged_id, $label, "submitted_at IS NULL AND (answers IS NULL OR answers IN ('', '[]', '{}'))", "kind = '{$kind}'" ) );
		}
		return array_merge(
			$moves,
			AJCore_Customer_Merge::swap_blank( $p . 'aj_ra_vo_onboarding', 'customer_id', $primary_id, $merged_id, 'Virtual Office onboarding', "received IS NULL OR received IN ('', '[]', '{}')" ),
			AJCore_Customer_Merge::moves_for( $p . 'aj_ra_cmra_history', 'customer_id', $primary_id, $merged_id, 'Mailbox history' ),
			self::compliance_moves( $p, $primary_id, $merged_id )
		);
	}

	/**
	 * Every Stripe customer got its own compliance record, so a duplicate customer means the same
	 * company twice. The record with more filing history stays visible under the primary (then the
	 * active one, then the primary's own); the other is parked under the merged ID, which Compliance
	 * leaves out. Records for other companies simply move.
	 */
	private static function compliance_moves( $p, $primary_id, $merged_id ) {
		$db       = ajcore_get_portal_db();
		$entities = $p . 'aj_portal_compliance_entities';
		$filings  = $p . 'aj_portal_compliance_filings';
		$incoming = AJCore_Customer_Merge::moves_for( $entities, 'stripe_customer_id', $primary_id, $merged_id, 'Compliance' );
		if ( ! $incoming ) {
			return array();
		}
		$rank = array();
		$own  = array();
		$rows = (array) $db->get_results( $db->prepare( "SELECT e.id, e.stripe_customer_id, e.entity_name, e.entity_status, (SELECT COUNT(*) FROM `{$filings}` f WHERE f.entity_id = e.id AND (f.status <> 'pending' OR f.client_completed = 1)) AS done FROM `{$entities}` e WHERE e.stripe_customer_id IN (%s, %s)", $primary_id, $merged_id ) ); // phpcs:ignore WordPress.DB.PreparedSQL
		$key  = array();
		foreach ( $rows as $row ) {
			$rank[ (int) $row->id ] = 2 * (int) $row->done + ( 'active' === $row->entity_status ? 1 : 0 );
			$key[ (int) $row->id ]  = preg_replace( '/[^a-z0-9]+/', '', strtolower( wp_specialchars_decode( (string) $row->entity_name, ENT_QUOTES ) ) );
			if ( (string) $row->stripe_customer_id === $primary_id ) {
				$own[ $key[ (int) $row->id ] ] = (int) $row->id;
			}
		}
		$moves = array();
		foreach ( $incoming as $move ) {
			$twin = $own[ $key[ $move['id'] ] ?? '' ] ?? 0;
			if ( $twin && $rank[ $move['id'] ] <= $rank[ $twin ] ) {
				continue;
			}
			$moves[] = $move;
			if ( $twin ) {
				$moves[] = array( 'id' => $twin, 'from' => $primary_id, 'to' => $merged_id ) + $move;
				$own[ $key[ $move['id'] ] ] = $move['id'];
			}
		}
		return $moves;
	}
}
AJCore_RA_Customer_Merge::init();
