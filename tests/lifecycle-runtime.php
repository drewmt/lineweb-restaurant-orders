<?php
/** Lifecycle regression on a disposable WordPress installation only. */

require_once ABSPATH . 'wp-admin/includes/plugin.php';
$snaporder_checks = 0;
$snaporder_check = static function ( $condition, $message ) use ( &$snaporder_checks ) {
	++$snaporder_checks;
	if ( ! $condition ) { throw new RuntimeException( $message ); }
};
$snaporder_plugin = 'lineweb-restaurant-orders/snaporder.php';
$snaporder_check( is_plugin_active( $snaporder_plugin ), 'Clean activation must succeed.' );
$snaporder_existing = get_posts( array( 'post_type' => 'snaporder_order', 'numberposts' => 1 ) )[0]->ID;
$snaporder_meta = get_post_meta( $snaporder_existing );
update_option( 'snaporder_version', '1.0.2' );
update_option( 'snaporder_store_title', 'Existing restaurant' );
SnapOrder_Lifecycle::maybe_upgrade();
$snaporder_header = get_file_data( WP_PLUGIN_DIR . '/' . $snaporder_plugin, array( 'version' => 'Version' ) );
$snaporder_check(
	version_compare( SNAPORDER_VERSION, '1.0.2', '>' ) &&
	$snaporder_header['version'] === SNAPORDER_VERSION &&
	SNAPORDER_VERSION === get_option( 'snaporder_version' ),
	'Upgrade must advance the version marker to the installed release.'
);
$snaporder_check( 'Existing restaurant' === get_option( 'snaporder_store_title' ) && $snaporder_meta === get_post_meta( $snaporder_existing ), 'Upgrade must preserve existing settings and order metadata.' );
deactivate_plugins( $snaporder_plugin );
$snaporder_check( ! is_plugin_active( $snaporder_plugin ) && null !== get_post( $snaporder_existing ), 'Deactivation must preserve orders.' );
define( 'WP_UNINSTALL_PLUGIN', $snaporder_plugin );
update_option( 'snaporder_delete_data_on_uninstall', '0' );
require SNAPORDER_PLUGIN_DIR . 'uninstall.php';
$snaporder_check( null !== get_post( $snaporder_existing ) && '1' === get_option( 'snaporder_pickup_scheduling' ), 'Default uninstall must preserve orders and scheduling settings.' );
update_option( 'snaporder_delete_data_on_uninstall', '1' );
require SNAPORDER_PLUGIN_DIR . 'uninstall.php';
$snaporder_check( null === get_post( $snaporder_existing ), 'Explicit cleanup must remove plugin orders.' );
foreach ( array( 'ordering_paused', 'pickup_scheduling', 'pickup_lead_minutes', 'pickup_interval_minutes' ) as $snaporder_suffix ) {
	$snaporder_check( false === get_option( 'snaporder_' . $snaporder_suffix ), 'Explicit cleanup must remove each new setting.' );
}
$snaporder_check( get_post( 1 ) instanceof WP_Post, 'Cleanup must preserve unrelated WordPress content.' );
file_put_contents( '/snaporder-test-results/lifecycle.json', wp_json_encode( array( 'assertions' => $snaporder_checks ) ) );
