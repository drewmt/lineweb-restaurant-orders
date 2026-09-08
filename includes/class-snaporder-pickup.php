<?php
/**
 * Optional, server-validated pickup scheduling.
 *
 * @package SnapOrder
 */

defined( 'ABSPATH' ) || exit;

/** Uses the store timezone and existing weekly opening schedule. */
final class SnapOrder_Pickup {

	/** Register the read-only public availability endpoint. */
	public function __construct() {
		add_action( 'wp_ajax_snaporder_pickup_slots', array( $this, 'availability' ) );
		add_action( 'wp_ajax_nopriv_snaporder_pickup_slots', array( $this, 'availability' ) );
	}

	/**
	 * Enumerate real instants so skipped/repeated DST hours remain unambiguous.
	 *
	 * @param DateTimeImmutable $now      Current time in the store timezone.
	 * @param array             $hours    Existing weekly opening schedule.
	 * @param int               $lead     Minimum preparation minutes.
	 * @param int               $interval Slot interval in minutes.
	 * @return array<int,DateTimeImmutable>
	 */
	public static function generate_slots( DateTimeImmutable $now, array $hours, $lead, $interval ) {
		$lead     = min( 240, max( 0, (int) $lead ) );
		$interval = in_array( (int) $interval, array( 5, 10, 15, 20, 30, 60 ), true ) ? (int) $interval : 15;
		// PHP 7.4 can normalize regional timestamps into the wrong repeated DST hour.
		$epoch    = ( new DateTimeImmutable( $now->format( 'Y-m-d H:i:s.u P' ) ) )->getTimestamp();
		$first    = (int) ceil( ( $epoch + $lead * 60 ) / 60 ) * 60;
		$last     = $epoch + 86400;
		$slots    = array();
		$weekdays = array( 'monday', 'tuesday', 'wednesday', 'thursday', 'friday', 'saturday', 'sunday' );
		for ( $timestamp = $first; $timestamp <= $last; $timestamp += 60 ) {
			$local = ( new DateTimeImmutable( '@' . $timestamp ) )->setTimezone( $now->getTimezone() );
			if ( 0 !== (int) $local->format( 'i' ) % $interval ) {
				continue;
			}
			$previous_day = $weekdays[ ( (int) $local->format( 'N' ) + 5 ) % 7 ];
			if ( SnapOrder_Settings::schedule_is_open( $hours, strtolower( $local->format( 'l' ) ), $previous_day, $local->format( 'H:i' ) ) ) {
				$slots[ $timestamp ] = $local;
			}
		}
		return $slots;
	}

	/**
	 * Return currently selectable instants.
	 *
	 * @return array<int,DateTimeImmutable>
	 */
	public static function slots() {
		if ( '1' !== get_option( 'snaporder_pickup_scheduling' ) || ! SnapOrder_Settings::is_store_open() ) {
			return array();
		}
		return self::generate_slots( current_datetime(), (array) get_option( 'snaporder_opening_hours', array() ), get_option( 'snaporder_pickup_lead_minutes', 20 ), get_option( 'snaporder_pickup_interval_minutes', 15 ) );
	}

	/** Return public scheduling data only, never customer or order data. */
	public function availability() {
		nocache_headers();
		$options = array();
		foreach ( self::slots() as $timestamp => $local ) {
			$options[] = array(
				'value' => (string) $timestamp,
				'label' => wp_date( 'D j M, H:i T', $timestamp, $local->getTimezone() ),
			);
		}
		wp_send_json_success( array( 'slots' => $options ) );
	}

	/**
	 * Validate the submitted instant, then freeze its local and UTC representations.
	 *
	 * @param mixed  $value         Untrusted selected timestamp or empty for ASAP.
	 * @param string $delivery_type Validated delivery type.
	 * @return array|WP_Error
	 */
	public static function validate( $value, $delivery_type ) {
		if ( ! is_string( $value ) ) {
			return self::invalid();
		}
		if ( '' === $value ) {
			return array();
		}
		if ( 'pickup' !== $delivery_type || ! ctype_digit( $value ) || strlen( $value ) > 11 ) {
			return self::invalid();
		}
		$slots = self::slots();
		if ( ! isset( $slots[ $value ] ) ) {
			return self::invalid();
		}
		$local = $slots[ $value ];
		return array(
			'at_gmt'   => ( new DateTimeImmutable( '@' . $value ) )->format( 'Y-m-d H:i:s' ),
			'at_local' => $local->format( 'Y-m-d H:i P' ),
			'timezone' => $local->getTimezone()->getName(),
		);
	}

	/**
	 * Display the stored snapshot without applying a later store timezone change.
	 *
	 * @param int $order_id Order ID.
	 * @return string
	 */
	public static function order_label( $order_id ) {
		$local = get_post_meta( $order_id, '_snaporder_pickup_at_local', true );
		return $local ? $local . ' (' . get_post_meta( $order_id, '_snaporder_pickup_timezone', true ) . ')' : __( 'As soon as possible', 'lineweb-restaurant-orders' );
	}

	/**
	 * Return a safe error without accepting stale or fabricated choices.
	 *
	 * @return WP_Error
	 */
	private static function invalid() {
		return new WP_Error( 'snaporder_pickup_unavailable', __( 'This pickup time is no longer available. Refresh the times and choose again.', 'lineweb-restaurant-orders' ) );
	}
}
