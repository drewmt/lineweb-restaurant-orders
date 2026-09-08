<?php
/** Pickup time boundaries, including real DST transitions. @package SnapOrder */

use PHPUnit\Framework\TestCase;

class SnapOrder_Pickup_Schedule_Unit_Test extends TestCase {

	public function test_lead_time_and_wall_clock_intervals_are_enforced() {
		$now = new DateTimeImmutable( '2026-09-08 10:01:20', new DateTimeZone( 'Europe/Athens' ) );
		$slots = SnapOrder_Pickup::generate_slots( $now, array(), 20, 15 );
		$this->assertSame( '10:30', reset( $slots )->format( 'H:i' ) );
		foreach ( $slots as $timestamp => $slot ) {
			$this->assertGreaterThanOrEqual( $now->getTimestamp() + 1200, $timestamp );
			$this->assertLessThanOrEqual( $now->getTimestamp() + 86400, $timestamp );
			$this->assertSame( 0, (int) $slot->format( 'i' ) % 15 );
		}
	}

	public function test_overnight_hours_and_closed_next_day() {
		$hours = array_fill_keys( array( 'monday', 'tuesday', 'wednesday', 'thursday', 'friday', 'saturday', 'sunday' ), array( 'is_open' => '0' ) );
		$hours['friday'] = array( 'is_open' => '1', 'open' => '18:00', 'close' => '02:00' );
		$slots = SnapOrder_Pickup::generate_slots( new DateTimeImmutable( '2026-09-11 23:40', new DateTimeZone( 'Europe/Athens' ) ), $hours, 20, 30 );
		$this->assertCount( 5, $slots );
		$this->assertSame( '2026-09-12 00:00', reset( $slots )->format( 'Y-m-d H:i' ) );
		$this->assertSame( '2026-09-12 02:00', end( $slots )->format( 'Y-m-d H:i' ) );
	}

	public function test_closed_schedule_has_no_slots() {
		$hours = array_fill_keys( array( 'monday', 'tuesday', 'wednesday', 'thursday', 'friday', 'saturday', 'sunday' ), array( 'is_open' => '0' ) );
		$this->assertSame( array(), SnapOrder_Pickup::generate_slots( new DateTimeImmutable( '2026-09-08' ), $hours, 20, 15 ) );
	}

	public function test_spring_forward_never_invents_nonexistent_local_times() {
		$slots = SnapOrder_Pickup::generate_slots( new DateTimeImmutable( '2026-03-29 00:00', new DateTimeZone( 'Europe/Athens' ) ), array(), 20, 30 );
		foreach ( $slots as $slot ) {
			$this->assertNotSame( '2026-03-29 03', $slot->format( 'Y-m-d H' ) );
		}
	}

	public function test_autumn_repeated_hour_has_distinct_instants_and_offsets() {
		$slots = SnapOrder_Pickup::generate_slots( new DateTimeImmutable( '2026-10-25 00:00', new DateTimeZone( 'Europe/Athens' ) ), array(), 20, 30 );
		$repeated = array_filter( $slots, static function ( $slot ) { return '2026-10-25 03:00' === $slot->format( 'Y-m-d H:i' ); } );
		$this->assertCount( 2, $repeated );
		$this->assertSame( array( '+03:00', '+02:00' ), array_values( array_map( static function ( $slot ) { return $slot->format( 'P' ); }, $repeated ) ) );
		$this->assertSame( array( 1792886400, 1792890000 ), array_keys( $repeated ) );
	}

	public function test_preparation_start_during_the_first_repeated_hour_keeps_its_instant() {
		$now = ( new DateTimeImmutable( '@1792886400' ) )->setTimezone( new DateTimeZone( 'Europe/Athens' ) );
		$slots = SnapOrder_Pickup::generate_slots( $now, array(), 20, 30 );
		$this->assertSame( 1792888200, array_key_first( $slots ) );
		$this->assertSame( '2026-10-25 03:30 +03:00', reset( $slots )->format( 'Y-m-d H:i P' ) );
	}
}
