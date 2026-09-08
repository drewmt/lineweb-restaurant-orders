<?php
/** Ensure the real app template renders its category list without PHP warnings. */
$snaporder_page = wp_insert_post( array( 'post_type' => 'page', 'post_status' => 'publish', 'post_title' => 'Synthetic menu' ) );
update_post_meta( $snaporder_page, '_wp_page_template', 'snaporder-app-view.php' );
$GLOBALS['wp_query'] = new WP_Query( array( 'page_id' => $snaporder_page ) );
$GLOBALS['post'] = get_post( $snaporder_page );
setup_postdata( $GLOBALS['post'] );
ob_start();
require SNAPORDER_PLUGIN_DIR . 'templates/app-view.php';
$snaporder_html = ob_get_clean();
foreach ( array( 'Warning:', 'Notice:', 'Fatal error:' ) as $snaporder_error ) {
	if ( false !== strpos( $snaporder_html, $snaporder_error ) ) { throw new RuntimeException( 'Menu template emitted a PHP error.' ); }
}
if ( false === strpos( $snaporder_html, 'Synthetic menu category' ) || false === strpos( $snaporder_html, 'snaporder-list-card' ) || false === strpos( $snaporder_html, 'Synthetic pickup meal' ) ) {
	throw new RuntimeException( 'Category menu and its actual product must render.' );
}
file_put_contents( '/snaporder-test-results/menu.txt', 'Real menu category and product rendering passed without PHP warnings.' );
