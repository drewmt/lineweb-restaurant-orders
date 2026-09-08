<?php
/** Real WordPress ordering regressions. Disposable site and synthetic data only. */

add_filter( 'pre_wp_mail', '__return_true' );
$snaporder_assertions = 0;
$snaporder_assert = static function ( $condition, $message ) use ( &$snaporder_assertions ) {
	++$snaporder_assertions;
	if ( ! $condition ) { throw new RuntimeException( $message ); }
};
update_option( 'timezone_string', 'Europe/Athens' );
update_option( 'snaporder_enable_cod', '1' );
update_option( 'snaporder_enable_stripe', '0' );
update_option( 'snaporder_whatsapp_enabled', '0' );
update_option( 'snaporder_pickup_scheduling', '1' );
update_option( 'snaporder_pickup_lead_minutes', 20 );
update_option( 'snaporder_pickup_interval_minutes', 15 );
update_option( 'snaporder_opening_hours', array() );
update_option( 'snaporder_ordering_paused', '0' );
wp_set_current_user( 0 );
$snaporder_slots = SnapOrder_Pickup::slots();
$snaporder_selected = (string) array_keys( $snaporder_slots )[2];
$snaporder_snapshot = SnapOrder_Pickup::validate( $snaporder_selected, 'pickup' );
$snaporder_assert( ! is_wp_error( $snaporder_snapshot ) && 'Europe/Athens' === $snaporder_snapshot['timezone'], 'Valid slot must have an explicit store timezone.' );
foreach ( array( array(), 'yesterday', (string) ( time() - 60 ), '99999999999', '0' . $snaporder_selected ) as $snaporder_invalid ) {
	$snaporder_assert( is_wp_error( SnapOrder_Pickup::validate( $snaporder_invalid, 'pickup' ) ), 'Malformed, stale and fabricated slots must fail.' );
}
$snaporder_assert( is_wp_error( SnapOrder_Pickup::validate( $snaporder_selected, 'delivery' ) ), 'Scheduled pickup is not a delivery feature.' );
update_option( 'snaporder_pickup_scheduling', '0' );
$snaporder_assert( array() === SnapOrder_Pickup::slots() && is_wp_error( SnapOrder_Pickup::validate( $snaporder_selected, 'pickup' ) ), 'Disabled scheduling must not accept forged slots.' );
$snaporder_assert( array() === SnapOrder_Pickup::validate( '', 'pickup' ), 'Existing ASAP behavior must remain available.' );
update_option( 'snaporder_pickup_scheduling', '1' );

final class SnapOrder_Test_Ajax_Stop extends RuntimeException {}
add_filter( 'wp_die_ajax_handler', static function () { return static function () { throw new SnapOrder_Test_Ajax_Stop(); }; } );
$snaporder_orders = ( new ReflectionClass( 'SnapOrder_Orders' ) )->newInstanceWithoutConstructor();
$snaporder_product = wp_insert_post( array( 'post_type' => 'snaporder_item', 'post_status' => 'publish', 'post_title' => 'Synthetic pickup meal' ) );
update_post_meta( $snaporder_product, '_snaporder_price', '10.00' );
$snaporder_category = wp_insert_term( 'Synthetic menu category', 'snaporder_category' );
wp_set_object_terms( $snaporder_product, array( (int) $snaporder_category['term_id'] ), 'snaporder_category' );
$snaporder_submit = static function ( array $overrides = array() ) use ( $snaporder_orders, $snaporder_product, $snaporder_selected ) {
	$_SERVER['REMOTE_ADDR'] = '192.0.2.' . wp_rand( 1, 254 );
	$_SERVER['REQUEST_METHOD'] = 'POST';
	$_POST = array_merge( array(
		'nonce' => wp_create_nonce( 'snaporder_order_nonce' ), 'deliveryType' => 'pickup', 'payment' => 'cod',
		'request_id' => wp_generate_uuid4(), 'name' => 'Synthetic Customer', 'phone' => '+302310123456',
		'pickup_time' => $snaporder_selected,
		'cart' => wp_json_encode( array( array( 'id' => $snaporder_product, 'qty' => 1, 'price' => '0.01' ) ) ),
	), $overrides );
	$_REQUEST = $_POST;
	ob_start();
	try { $snaporder_orders->handle_order_submission(); } catch ( SnapOrder_Test_Ajax_Stop $error ) {}
	return json_decode( ob_get_clean(), true );
};
$snaporder_request = wp_generate_uuid4();
$snaporder_result = $snaporder_submit( array( 'request_id' => $snaporder_request ) );
$snaporder_assert( ! empty( $snaporder_result['success'] ), 'A scheduled COD pickup must be accepted.' );
$snaporder_order = $snaporder_result['data']['order_id'];
$snaporder_token = $snaporder_result['data']['token'];
$snaporder_assert( '10.00' === get_post_meta( $snaporder_order, '_snaporder_order_total', true ), 'Server-authoritative pricing is unchanged.' );
foreach ( $snaporder_snapshot as $key => $value ) {
	$snaporder_assert( $value === get_post_meta( $snaporder_order, '_snaporder_pickup_' . $key, true ), 'Store the validated pickup snapshot only.' );
}
$snaporder_label = SnapOrder_Pickup::order_label( $snaporder_order );
update_option( 'timezone_string', 'UTC' );
$snaporder_assert( $snaporder_label === SnapOrder_Pickup::order_label( $snaporder_order ), 'Later timezone changes must not rewrite accepted pickup labels.' );
update_option( 'timezone_string', 'Europe/Athens' );
update_option( 'snaporder_ordering_paused', '1' );
$snaporder_assert( ! SnapOrder_Settings::is_store_open() && array() === SnapOrder_Pickup::slots(), 'Pause must hide availability.' );
$snaporder_count = wp_count_posts( 'snaporder_order' )->publish;
$snaporder_assert( empty( $snaporder_submit()['success'] ), 'Pause must reject new orders at the actual handler.' );
$snaporder_retry = $snaporder_submit( array( 'request_id' => $snaporder_request, 'pickup_time' => 'expired' ) );
$snaporder_assert( ! empty( $snaporder_retry['success'] ) && $snaporder_order === $snaporder_retry['data']['order_id'], 'A retry must return the existing order while paused, even if the time selection expired.' );
$snaporder_assert( $snaporder_count === wp_count_posts( 'snaporder_order' )->publish, 'Denied and repeated requests must not create duplicates.' );
update_option( 'snaporder_ordering_paused', '0' );
$snaporder_assert( empty( $snaporder_submit( array( 'pickup_time' => '1' ) )['success'] ), 'Forged time must be rejected at the actual handler.' );
$snaporder_asap = $snaporder_submit( array( 'pickup_time' => '' ) );
$snaporder_assert( ! empty( $snaporder_asap['success'] ) && '' === get_post_meta( $snaporder_asap['data']['order_id'], '_snaporder_pickup_at_gmt', true ), 'ASAP orders must not invent a scheduled timestamp.' );
foreach ( array( 'wrong-token', $snaporder_token ) as $snaporder_tracking_token ) {
	$_POST = array( 'nonce' => wp_create_nonce( 'snaporder_order_nonce' ), 'order_id' => $snaporder_order, 'token' => $snaporder_tracking_token );
	$_REQUEST = $_POST;
	ob_start();
	try { $snaporder_orders->handle_check_status(); } catch ( SnapOrder_Test_Ajax_Stop $error ) {}
	$snaporder_tracking = json_decode( ob_get_clean(), true );
	$snaporder_assert( ( $snaporder_tracking_token === $snaporder_token ) === $snaporder_tracking['success'], 'Tracking still requires the opaque order token.' );
	if ( $snaporder_tracking['success'] ) { $snaporder_assert( $snaporder_label === $snaporder_tracking['data']['pickup_time'], 'Authorized customer tracking must show the accepted pickup snapshot.' ); }
}
file_put_contents( '/snaporder-test-results/pickup.json', wp_json_encode( array( 'assertions' => $snaporder_assertions, 'wordpress' => $wp_version, 'php' => PHP_VERSION ) ) );
