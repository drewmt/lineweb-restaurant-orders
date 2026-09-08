<?php
/**
 * Order registration, AJAX handlers, and admin columns.
 *
 * Security improvements over original:
 *  - Order token system prevents enumeration of order IDs on status checks.
 *  - Rate limiting (10 submissions per IP per hour) via transients.
 *  - Nonce + capability check on ajax_get_order_details.
 *  - wp_date() used instead of date() to respect WP timezone.
 *  - Removed duplicate variable assignments.
 *
 * @package SnapOrder
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Handles order creation, payment state, tracking, and administration.
 */
class SnapOrder_Orders {

	/**
	 * Registers order hooks.
	 */
	public function __construct() {
		add_action( 'init', array( $this, 'register_order_cpt' ) );
		add_action( 'wp_ajax_snaporder_submit_order', array( $this, 'handle_order_submission' ) );
		add_action( 'wp_ajax_nopriv_snaporder_submit_order', array( $this, 'handle_order_submission' ) );
		add_action( 'wp_ajax_snaporder_check_status', array( $this, 'handle_check_status' ) );
		add_action( 'wp_ajax_nopriv_snaporder_check_status', array( $this, 'handle_check_status' ) );
		add_action( 'wp_ajax_snaporder_confirm_stripe_payment', array( $this, 'handle_confirm_stripe_payment' ) );
		add_action( 'wp_ajax_nopriv_snaporder_confirm_stripe_payment', array( $this, 'handle_confirm_stripe_payment' ) );
		add_action( 'snaporder_stripe_payment_succeeded', array( $this, 'complete_stripe_order' ), 10, 2 );
		add_action( 'snaporder_stripe_payment_failed', array( $this, 'fail_stripe_order' ), 10, 2 );
		add_action( 'snaporder_cleanup_request_lock', array( $this, 'cleanup_request_lock' ) );
		add_action( 'add_meta_boxes', array( $this, 'add_order_meta_boxes' ) );
		add_action( 'save_post', array( $this, 'save_order_meta_boxes' ) );

		add_filter( 'manage_snaporder_order_posts_columns', array( $this, 'add_order_columns' ) );
		add_action( 'manage_snaporder_order_posts_custom_column', array( $this, 'render_order_columns' ), 10, 2 );
		add_action( 'admin_menu', array( $this, 'add_pending_orders_bubble' ), 999 );
		add_action( 'admin_menu', array( $this, 'add_statistics_menu' ) );
		add_action( 'admin_menu', array( $this, 'add_orders_management_page' ) );
		add_action( 'admin_init', array( $this, 'redirect_to_custom_orders_page' ) );

		add_action( 'wp_ajax_snaporder_get_order_details', array( $this, 'ajax_get_order_details' ) );
		add_action( 'wp_ajax_snaporder_update_order_status', array( $this, 'ajax_update_order_status' ) );
		add_action( 'wp_ajax_snaporder_delete_order', array( $this, 'ajax_delete_order' ) );
	}

	/**
	 * Registers the private order post type.
	 */
	public function register_order_cpt() {
		$labels = array(
			'name'               => _x( 'Orders', 'post type general name', 'lineweb-restaurant-orders' ),
			'singular_name'      => _x( 'Order', 'post type singular name', 'lineweb-restaurant-orders' ),
			'menu_name'          => _x( 'Orders', 'admin menu', 'lineweb-restaurant-orders' ),
			'name_admin_bar'     => _x( 'Order', 'add new on admin bar', 'lineweb-restaurant-orders' ),
			'add_new'            => _x( 'Add New', 'order', 'lineweb-restaurant-orders' ),
			'add_new_item'       => __( 'Add New Order', 'lineweb-restaurant-orders' ),
			'new_item'           => __( 'New Order', 'lineweb-restaurant-orders' ),
			'edit_item'          => __( 'Edit Order', 'lineweb-restaurant-orders' ),
			'view_item'          => __( 'View Order', 'lineweb-restaurant-orders' ),
			'all_items'          => __( 'Manage Orders', 'lineweb-restaurant-orders' ),
			'search_items'       => __( 'Search Orders', 'lineweb-restaurant-orders' ),
			'not_found'          => __( 'No orders found.', 'lineweb-restaurant-orders' ),
			'not_found_in_trash' => __( 'No orders found in Trash.', 'lineweb-restaurant-orders' ),
		);

		register_post_type(
			'snaporder_order',
			array(
				'labels'             => $labels,
				'public'             => false,
				'publicly_queryable' => false,
				'show_ui'            => true,
				'show_in_menu'       => true,
				'query_var'          => true,
				'rewrite'            => array( 'slug' => 'snaporder-order' ),
				'capability_type'    => 'post',
				'capabilities'       => array( 'create_posts' => 'do_not_allow' ),
				'map_meta_cap'       => true,
				'has_archive'        => false,
				'hierarchical'       => false,
				'menu_position'      => null,
				'menu_icon'          => 'dashicons-cart',
				'supports'           => array( 'title' ),
			)
		);
	}

	/**
	 * Adds the custom order-management page.
	 */
	public function add_orders_management_page() {
		global $submenu;
		if ( isset( $submenu['edit.php?post_type=snaporder_order'] ) ) {
			unset( $submenu['edit.php?post_type=snaporder_order'][5] );
		}
		add_submenu_page(
			'edit.php?post_type=snaporder_order',
			__( 'Manage Orders', 'lineweb-restaurant-orders' ),
			__( 'Manage Orders', 'lineweb-restaurant-orders' ),
			'manage_options',
			'snaporder-manage-orders',
			array( $this, 'render_orders_management_page' ),
			0
		);
	}

	/**
	 * Redirects the default order list to the custom management screen.
	 */
	public function redirect_to_custom_orders_page() {
		global $pagenow;
		// Read-only routing check in wp-admin; no state is changed.
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		if ( 'edit.php' === $pagenow && isset( $_GET['post_type'] ) && 'snaporder_order' === $_GET['post_type'] && ! isset( $_GET['page'] ) ) {
			wp_safe_redirect( admin_url( 'edit.php?post_type=snaporder_order&page=snaporder-manage-orders' ) );
			exit;
		}
	}

	/**
	 * Adds the pending-order count to the admin menu.
	 */
	public function add_pending_orders_bubble() {
		global $menu, $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Admin menu badge must reflect current actionable orders.
		$pending_count = (int) $wpdb->get_var(
			"SELECT COUNT(*) FROM {$wpdb->posts} p
			 INNER JOIN {$wpdb->postmeta} pm ON p.ID = pm.post_id
			 WHERE p.post_type = 'snaporder_order'
			   AND p.post_status = 'publish'
			   AND pm.meta_key = '_snaporder_order_status'
			   AND pm.meta_value = 'pending'"
		);
		if ( $pending_count > 0 ) {
			foreach ( $menu as $key => $item ) {
				if ( 'edit.php?post_type=snaporder_order' === $item[2] ) {
					// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- WordPress requires updating its global admin-menu array.
					$menu[ $key ][0] .= ' <span class="update-plugins count-' . $pending_count . '"><span class="plugin-count">' . number_format_i18n( $pending_count ) . '</span></span>';
					break;
				}
			}
		}
	}

	/**
	 * Adds the order statistics submenu.
	 */
	public function add_statistics_menu() {
		add_submenu_page(
			'edit.php?post_type=snaporder_order',
			__( 'Order Statistics', 'lineweb-restaurant-orders' ),
			__( 'Statistics', 'lineweb-restaurant-orders' ),
			'manage_options',
			'snaporder-order-statistics',
			array( $this, 'render_statistics_page' )
		);
	}

	/**
	 * Handle new order submission.
	 *
	 * Rate limited: 10 orders per IP per hour.
	 * Generates an opaque order token to avoid enumeration on status checks.
	 */
	public function handle_order_submission() {
		check_ajax_referer( 'snaporder_order_nonce', 'nonce' );

		// Rate limiting — 10 orders per IP per hour.
		$remote_ip = isset( $_SERVER['REMOTE_ADDR'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REMOTE_ADDR'] ) ) : '';
		$rate_key  = 'snaporder_rate_' . substr( wp_hash( wp_privacy_anonymize_ip( $remote_ip ) ), 0, 32 );
		$attempts  = (int) get_transient( $rate_key );
		if ( $attempts >= 10 ) {
			wp_send_json_error( array( 'message' => __( 'Too many orders submitted. Please wait before trying again.', 'lineweb-restaurant-orders' ) ) );
		}
		set_transient( $rate_key, $attempts + 1, HOUR_IN_SECONDS );

		$delivery_type = $this->limited_text_field( 'deliveryType', 20 );
		$payment       = $this->limited_text_field( 'payment', 20 );
		$request_id    = $this->limited_text_field( 'request_id', 64 );

		$allowed_delivery_types = array( 'delivery', 'pickup' );
		if ( '1' === get_option( 'snaporder_dinein_enabled' ) ) {
			$allowed_delivery_types[] = 'dinein';
		}
		if ( ! in_array( $delivery_type, $allowed_delivery_types, true ) ) {
			wp_send_json_error( array( 'message' => __( 'The selected order type is unavailable.', 'lineweb-restaurant-orders' ) ), 400 );
		}

		if ( ! in_array( $payment, SnapOrder_Settings::get_enabled_payment_methods(), true ) ) {
			wp_send_json_error( array( 'message' => __( 'The selected payment method is unavailable.', 'lineweb-restaurant-orders' ) ), 400 );
		}

		if ( ! preg_match( '/^[a-f0-9]{8}-[a-f0-9]{4}-4[a-f0-9]{3}-[89ab][a-f0-9]{3}-[a-f0-9]{12}$/i', $request_id ) ) {
			wp_send_json_error( array( 'message' => __( 'The order request is invalid. Please refresh and try again.', 'lineweb-restaurant-orders' ) ), 400 );
		}

		$customer = $this->validate_customer_fields( $delivery_type );
		if ( is_wp_error( $customer ) ) {
			wp_send_json_error( array( 'message' => $customer->get_error_message() ), 400 );
		}

		// Raw JSON is unslashed, bounded, decoded, and validated by the calculator.
		// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
		$raw_cart_json = isset( $_POST['cart'] ) ? wp_unslash( $_POST['cart'] ) : '[]';
		if ( ! is_string( $raw_cart_json ) || strlen( $raw_cart_json ) > 65535 ) {
			wp_send_json_error( array( 'message' => __( 'The cart payload is too large.', 'lineweb-restaurant-orders' ) ), 400 );
		}

		$raw_cart = json_decode( $raw_cart_json, true );
		if ( JSON_ERROR_NONE !== json_last_error() ) {
			wp_send_json_error( array( 'message' => __( 'The cart payload is invalid.', 'lineweb-restaurant-orders' ) ), 400 );
		}

		$calculator  = new SnapOrder_Order_Calculator();
		$calculation = $calculator->calculate(
			$raw_cart,
			// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Validated as decimal money by the calculator.
			isset( $_POST['tip_amount'] ) ? wp_unslash( $_POST['tip_amount'] ) : '0',
			'1' === get_option( 'snaporder_tipping_enabled' )
		);
		if ( is_wp_error( $calculation ) ) {
			wp_send_json_error( array( 'message' => $calculation->get_error_message() ), 400 );
		}

		$lock_name = 'snaporder_request_' . hash( 'sha256', $request_id );
		$lock      = get_option( $lock_name );
		if ( is_array( $lock ) && ! empty( $lock['order_id'] ) ) {
			$this->send_existing_order_response( (int) $lock['order_id'] );
		}
		// Availability affects new orders, not idempotent retries or payment confirmation.
		if ( ! SnapOrder_Settings::is_store_open() ) {
			wp_send_json_error(
				array(
					'message' => '1' === get_option( 'snaporder_ordering_paused' ) ? __( 'Online ordering is temporarily paused. Please try again later.', 'lineweb-restaurant-orders' ) : __( 'We are currently closed. Please order during opening hours.', 'lineweb-restaurant-orders' ),
				)
			);
		}
		// Validate scheduling only for new orders, preserving retries of an existing order.
		// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- validate requires a string matching one of the current server-generated instants.
		$pickup = SnapOrder_Pickup::validate( isset( $_POST['pickup_time'] ) ? wp_unslash( $_POST['pickup_time'] ) : '', $delivery_type );
		if ( is_wp_error( $pickup ) ) {
			wp_send_json_error( array( 'message' => $pickup->get_error_message() ), 400 );
		}
		if ( is_array( $lock ) && ! empty( $lock['expires'] ) && (int) $lock['expires'] < time() ) {
			delete_option( $lock_name );
		}
		if ( ! add_option(
			$lock_name,
			array(
				'state'   => 'processing',
				'expires' => time() + 60,
			),
			'',
			false
		) ) {
			wp_send_json_error( array( 'message' => __( 'This order is already being processed. Please wait a moment.', 'lineweb-restaurant-orders' ) ), 409 );
		}

		$name         = $customer['name'];
		$phone        = $customer['phone'];
		$table_number = $customer['table_number'];
		$street       = $customer['street'];
		$house_number = $customer['house_number'];
		$city         = $customer['city'];
		$zip          = $customer['zip'];
		$order_notes  = $customer['order_notes'];
		$cart         = $calculation['items'];
		$tip_amount   = $calculation['tip'];
		$total        = $calculation['total'];

		if ( 'dinein' === $delivery_type ) {
			$post_title = sprintf( 'Order #%s - Table %s', wp_date( 'Ymd-His' ), $table_number );
		} else {
			$post_title = sprintf( 'Order #%s - %s', wp_date( 'Ymd-His' ), $name );
		}

		$post_id = wp_insert_post(
			array(
				'post_title'  => $post_title,
				'post_type'   => 'snaporder_order',
				'post_status' => 'publish',
			)
		);

		if ( is_wp_error( $post_id ) || ! $post_id ) {
			delete_option( $lock_name );
			wp_send_json_error( array( 'message' => __( 'Failed to create order.', 'lineweb-restaurant-orders' ) ) );
		}

		// Generate opaque token to allow status polling without ID enumeration.
		$order_token = wp_generate_password( 32, false, false );

		update_post_meta( $post_id, '_snaporder_customer_name', $name );
		update_post_meta( $post_id, '_snaporder_customer_phone', $phone );
		update_post_meta( $post_id, '_snaporder_delivery_type', $delivery_type );
		foreach ( $pickup as $key => $value ) {
			update_post_meta( $post_id, '_snaporder_pickup_' . $key, $value );
		}
		update_post_meta( $post_id, '_snaporder_table_number', $table_number );
		update_post_meta( $post_id, '_snaporder_tip_amount', $tip_amount );
		update_post_meta( $post_id, '_snaporder_address', trim( $street . ' ' . $house_number ) );
		update_post_meta( $post_id, '_snaporder_street', $street );
		update_post_meta( $post_id, '_snaporder_house_number', $house_number );
		update_post_meta( $post_id, '_snaporder_city', $city );
		update_post_meta( $post_id, '_snaporder_zip', $zip );
		update_post_meta( $post_id, '_snaporder_payment_method', $payment );
		update_post_meta( $post_id, '_snaporder_order_total', $total );
		update_post_meta( $post_id, '_snaporder_cart_items', $cart );
		update_post_meta( $post_id, '_snaporder_order_status', 'stripe' === $payment ? 'awaiting_payment' : 'pending' );
		update_post_meta( $post_id, '_snaporder_order_notes', $order_notes );
		update_post_meta( $post_id, '_snaporder_order_token', $order_token );
		update_post_meta( $post_id, '_snaporder_subtotal_cents', $calculation['subtotal_cents'] );
		update_post_meta( $post_id, '_snaporder_tip_cents', $calculation['tip_cents'] );
		update_post_meta( $post_id, '_snaporder_order_total_cents', $calculation['total_cents'] );
		update_post_meta( $post_id, '_snaporder_currency', SnapOrder_Settings::get_currency_code() );
		update_post_meta( $post_id, '_snaporder_request_id', $request_id );

		update_option(
			$lock_name,
			array(
				'order_id' => $post_id,
				'expires'  => time() + DAY_IN_SECONDS,
			),
			false
		);
		wp_schedule_single_event( time() + DAY_IN_SECONDS, 'snaporder_cleanup_request_lock', array( $lock_name ) );

		if ( 'cod' === $payment ) {
			update_post_meta( $post_id, '_snaporder_payment_status', 'pending' );
			$this->notify_new_order( $post_id );
			wp_send_json_success(
				array(
					'message'  => __( 'Order placed successfully!', 'lineweb-restaurant-orders' ),
					'order_id' => $post_id,
					'token'    => $order_token,
				)
			);
		}

		$gateway = new SnapOrder_Stripe_Gateway();
		$intent  = $gateway->create_payment_intent(
			$post_id,
			$calculation['total_cents'],
			SnapOrder_Settings::get_currency_code(),
			$request_id
		);
		if ( is_wp_error( $intent ) ) {
			delete_option( $lock_name );
			wp_delete_post( $post_id, true );
			wp_send_json_error( array( 'message' => $intent->get_error_message() ), 502 );
		}

		update_post_meta( $post_id, '_snaporder_payment_status', 'pending' );
		update_post_meta( $post_id, '_snaporder_stripe_intent_id', $intent['id'] );
		update_post_meta( $post_id, '_snaporder_stripe_client_secret', $intent['client_secret'] );

		wp_send_json_success(
			array(
				'payment_required' => true,
				'client_secret'    => $intent['client_secret'],
				'order_id'         => $post_id,
				'token'            => $order_token,
			)
		);
	}

	/**
	 * Validates customer fields required by the selected order type.
	 *
	 * @param string $delivery_type Delivery, pickup, or dine-in.
	 * @return array|WP_Error
	 */
	private function validate_customer_fields( $delivery_type ) {
		// The public handler verifies the order nonce before calling this method.
		// phpcs:ignore WordPress.Security.NonceVerification.Missing
		$data = array(
			'name'         => $this->limited_text_field( 'name', 100 ),
			'phone'        => $this->limited_text_field( 'phone', 30 ),
			'table_number' => $this->limited_text_field( 'table_number', 10 ),
			'street'       => $this->limited_text_field( 'street', 120 ),
			'house_number' => $this->limited_text_field( 'number', 20 ),
			'city'         => $this->limited_text_field( 'city', 100 ),
			'zip'          => $this->limited_text_field( 'zip', 20 ),
			// phpcs:ignore WordPress.Security.NonceVerification.Missing -- The public handler verifies the nonce before calling this method.
			'order_notes'  => isset( $_POST['order_notes'] ) ? sanitize_textarea_field( wp_unslash( $_POST['order_notes'] ) ) : '',
		);

		$data['order_notes'] = function_exists( 'mb_substr' ) ? mb_substr( $data['order_notes'], 0, 500 ) : substr( $data['order_notes'], 0, 500 );

		if ( 'dinein' === $delivery_type ) {
			$table_number = (int) $data['table_number'];
			if ( $table_number < 1 || $table_number > 9999 ) {
				return new WP_Error( 'snaporder_invalid_table', __( 'Please enter a valid table number.', 'lineweb-restaurant-orders' ) );
			}
			$data['table_number'] = (string) $table_number;
			return $data;
		}

		if ( '' === $data['name'] || ! preg_match( '/^[0-9+() .-]{6,30}$/', $data['phone'] ) ) {
			return new WP_Error( 'snaporder_invalid_contact', __( 'Please enter a valid name and phone number.', 'lineweb-restaurant-orders' ) );
		}

		if ( 'delivery' === $delivery_type && ( '' === $data['street'] || '' === $data['house_number'] || '' === $data['city'] || '' === $data['zip'] ) ) {
			return new WP_Error( 'snaporder_invalid_address', __( 'Please complete the delivery address.', 'lineweb-restaurant-orders' ) );
		}

		return $data;
	}

	/**
	 * Reads, sanitizes, and bounds one submitted text field.
	 *
	 * @param string $key        Form field key.
	 * @param int    $max_length Maximum character length.
	 * @return string
	 */
	private function limited_text_field( $key, $max_length ) {
		// All callers verify either the public order nonce or an admin nonce.
		// phpcs:ignore WordPress.Security.NonceVerification.Missing
		$value = isset( $_POST[ $key ] ) ? sanitize_text_field( wp_unslash( $_POST[ $key ] ) ) : '';
		return function_exists( 'mb_substr' ) ? mb_substr( $value, 0, $max_length ) : substr( $value, 0, $max_length );
	}

	/**
	 * Returns the prior result for an idempotent request retry.
	 *
	 * @param int $order_id Order post ID.
	 */
	private function send_existing_order_response( $order_id ) {
		if ( 'snaporder_order' !== get_post_type( $order_id ) ) {
			wp_send_json_error( array( 'message' => __( 'The existing order could not be resumed.', 'lineweb-restaurant-orders' ) ), 409 );
		}

		$token          = (string) get_post_meta( $order_id, '_snaporder_order_token', true );
		$payment_method = (string) get_post_meta( $order_id, '_snaporder_payment_method', true );
		$payment_status = (string) get_post_meta( $order_id, '_snaporder_payment_status', true );

		if ( 'stripe' === $payment_method && 'paid' !== $payment_status ) {
			wp_send_json_success(
				array(
					'payment_required' => true,
					'client_secret'    => (string) get_post_meta( $order_id, '_snaporder_stripe_client_secret', true ),
					'order_id'         => $order_id,
					'token'            => $token,
				)
			);
		}

		wp_send_json_success(
			array(
				'message'  => __( 'Order placed successfully!', 'lineweb-restaurant-orders' ),
				'order_id' => $order_id,
				'token'    => $token,
			)
		);
	}

	/**
	 * Removes an expired request-id lock.
	 *
	 * @param string $lock_name Option name to remove.
	 */
	public function cleanup_request_lock( $lock_name ) {
		if ( is_string( $lock_name ) && 0 === strpos( $lock_name, 'snaporder_request_' ) ) {
			delete_option( $lock_name );
		}
	}

	/**
	 * Verifies a client-confirmed Stripe payment with Stripe's API.
	 */
	public function handle_confirm_stripe_payment() {
		check_ajax_referer( 'snaporder_order_nonce', 'nonce' );

		$order_id  = isset( $_POST['order_id'] ) ? absint( $_POST['order_id'] ) : 0;
		$token     = $this->limited_text_field( 'token', 64 );
		$intent_id = $this->limited_text_field( 'payment_intent', 128 );

		if ( ! $order_id || 'snaporder_order' !== get_post_type( $order_id ) || ! $this->order_token_matches( $order_id, $token ) ) {
			wp_send_json_error( array( 'message' => __( 'The order could not be verified.', 'lineweb-restaurant-orders' ) ), 403 );
		}

		$gateway = new SnapOrder_Stripe_Gateway();
		$intent  = $gateway->verify_order_payment( $order_id, $intent_id );
		if ( is_wp_error( $intent ) ) {
			wp_send_json_error( array( 'message' => $intent->get_error_message() ), 402 );
		}

		$this->complete_stripe_order( $order_id, $intent );
		wp_send_json_success(
			array(
				'message'  => __( 'Payment confirmed and order placed!', 'lineweb-restaurant-orders' ),
				'order_id' => $order_id,
				'token'    => $token,
			)
		);
	}

	/**
	 * Marks a verified Stripe order as paid and actionable.
	 *
	 * @param int   $order_id Order post ID.
	 * @param array $intent   Verified Stripe PaymentIntent.
	 */
	public function complete_stripe_order( $order_id, $intent ) {
		$expected_intent = (string) get_post_meta( $order_id, '_snaporder_stripe_intent_id', true );
		$received_intent = is_array( $intent ) && isset( $intent['id'] ) ? (string) $intent['id'] : '';
		if (
			'snaporder_order' !== get_post_type( $order_id ) ||
			'stripe' !== get_post_meta( $order_id, '_snaporder_payment_method', true ) ||
			'paid' === get_post_meta( $order_id, '_snaporder_payment_status', true ) ||
			'' === $expected_intent ||
			'' === $received_intent ||
			! hash_equals( $expected_intent, $received_intent )
		) {
			return;
		}

		update_post_meta( $order_id, '_snaporder_transaction_id', sanitize_text_field( $received_intent ) );
		update_post_meta( $order_id, '_snaporder_payment_status', 'paid' );
		update_post_meta( $order_id, '_snaporder_order_status', 'pending' );
		delete_post_meta( $order_id, '_snaporder_stripe_client_secret' );
		$this->notify_new_order( $order_id );
	}

	/**
	 * Marks a matching failed Stripe payment and releases its retry lock.
	 *
	 * @param int   $order_id Order post ID.
	 * @param array $intent   Signed Stripe PaymentIntent payload.
	 */
	public function fail_stripe_order( $order_id, $intent ) {
		$expected_intent = (string) get_post_meta( $order_id, '_snaporder_stripe_intent_id', true );
		$received_intent = is_array( $intent ) && isset( $intent['id'] ) ? (string) $intent['id'] : '';
		if (
			'snaporder_order' === get_post_type( $order_id ) &&
			'stripe' === get_post_meta( $order_id, '_snaporder_payment_method', true ) &&
			'paid' !== get_post_meta( $order_id, '_snaporder_payment_status', true ) &&
			'' !== $expected_intent &&
			'' !== $received_intent &&
			hash_equals( $expected_intent, $received_intent )
		) {
			update_post_meta( $order_id, '_snaporder_payment_status', 'failed' );
			update_post_meta( $order_id, '_snaporder_order_status', 'payment_failed' );
			delete_post_meta( $order_id, '_snaporder_stripe_client_secret' );

			$request_id = (string) get_post_meta( $order_id, '_snaporder_request_id', true );
			if ( preg_match( '/^[a-f0-9-]{36}$/i', $request_id ) ) {
				delete_option( 'snaporder_request_' . hash( 'sha256', $request_id ) );
			}
		}
	}

	/**
	 * Emits a new-order event once for an actionable order.
	 *
	 * @param int $order_id Order post ID.
	 */
	private function notify_new_order( $order_id ) {
		if ( ! add_post_meta( $order_id, '_snaporder_new_order_notified', wp_date( 'c' ), true ) ) {
			return;
		}

		do_action(
			'snaporder_new_order_placed',
			$order_id,
			array(
				'name'  => get_post_meta( $order_id, '_snaporder_customer_name', true ),
				'phone' => get_post_meta( $order_id, '_snaporder_customer_phone', true ),
				'total' => get_post_meta( $order_id, '_snaporder_order_total', true ),
				'items' => get_post_meta( $order_id, '_snaporder_cart_items', true ),
			)
		);
	}

	/**
	 * Compares an order tracking token in constant time.
	 *
	 * @param int    $order_id Order post ID.
	 * @param string $token    Submitted opaque token.
	 * @return bool
	 */
	private function order_token_matches( $order_id, $token ) {
		$stored_token = (string) get_post_meta( $order_id, '_snaporder_order_token', true );
		return '' !== $stored_token && '' !== $token && hash_equals( $stored_token, $token );
	}

	/**
	 * Status check — requires the opaque order token issued at order creation.
	 */
	public function handle_check_status() {
		check_ajax_referer( 'snaporder_order_nonce', 'nonce' );

		$order_id = isset( $_POST['order_id'] ) ? absint( $_POST['order_id'] ) : 0;
		$token    = isset( $_POST['token'] ) ? sanitize_text_field( wp_unslash( $_POST['token'] ) ) : '';

		if ( ! $order_id || ! $token || 'snaporder_order' !== get_post_type( $order_id ) ) {
			wp_send_json_error( array( 'message' => __( 'Invalid request.', 'lineweb-restaurant-orders' ) ) );
		}

		$stored_token = get_post_meta( $order_id, '_snaporder_order_token', true );

		// Constant-time comparison to prevent timing attacks.
		if ( ! hash_equals( (string) $stored_token, $token ) ) {
			wp_send_json_error( array( 'message' => __( 'Invalid order token.', 'lineweb-restaurant-orders' ) ) );
		}

		$status = get_post_meta( $order_id, '_snaporder_order_status', true );
		$status = $status ? $status : 'pending';
		$cart   = get_post_meta( $order_id, '_snaporder_cart_items', true );
		$items  = array();
		foreach ( is_array( $cart ) ? $cart : array() as $item ) {
			$items[] = array(
				'title'      => isset( $item['title'] ) ? (string) $item['title'] : '',
				'qty'        => isset( $item['qty'] ) ? (int) $item['qty'] : 0,
				'line_total' => isset( $item['line_total'] ) ? (string) $item['line_total'] : number_format( (float) ( $item['price'] ?? 0 ) * (int) ( $item['qty'] ?? 0 ), 2, '.', '' ),
			);
		}

		wp_send_json_success(
			array(
				'status'      => $status,
				'items'       => $items,
				'total'       => (string) get_post_meta( $order_id, '_snaporder_order_total', true ),
				'currency'    => SnapOrder_Settings::get_currency_symbol( get_post_meta( $order_id, '_snaporder_currency', true ) ),
				'pickup_time' => 'pickup' === get_post_meta( $order_id, '_snaporder_delivery_type', true ) ? SnapOrder_Pickup::order_label( $order_id ) : '',
			)
		);
	}

	/**
	 * Returns an escaped order-details fragment to administrators.
	 */
	public function ajax_get_order_details() {
		check_ajax_referer( 'snaporder_nonce', 'nonce' );
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( array( 'message' => __( 'Permission denied.', 'lineweb-restaurant-orders' ) ) );
		}

		$order_id = intval( $_POST['order_id'] ?? 0 );

		if ( ! $order_id ) {
			wp_send_json_error( array( 'message' => __( 'Invalid order ID', 'lineweb-restaurant-orders' ) ) );
		}

		$order = get_post( $order_id );
		if ( ! $order || 'snaporder_order' !== $order->post_type ) {
			wp_send_json_error( array( 'message' => __( 'Order not found', 'lineweb-restaurant-orders' ) ) );
		}

		$customer_name  = get_post_meta( $order_id, '_snaporder_customer_name', true );
		$customer_name  = $customer_name ? $customer_name : __( 'Guest', 'lineweb-restaurant-orders' );
		$customer_phone = get_post_meta( $order_id, '_snaporder_customer_phone', true );
		$delivery_type  = get_post_meta( $order_id, '_snaporder_delivery_type', true );
		$table_number   = get_post_meta( $order_id, '_snaporder_table_number', true );
		$tip_amount     = get_post_meta( $order_id, '_snaporder_tip_amount', true );
		$address        = get_post_meta( $order_id, '_snaporder_address', true );
		$city           = get_post_meta( $order_id, '_snaporder_city', true );
		$zip            = get_post_meta( $order_id, '_snaporder_zip', true );
		$payment        = get_post_meta( $order_id, '_snaporder_payment_method', true );
		$total          = get_post_meta( $order_id, '_snaporder_order_total', true );
		$cart           = get_post_meta( $order_id, '_snaporder_cart_items', true );
		$status         = get_post_meta( $order_id, '_snaporder_order_status', true );
		$status         = $status ? $status : 'pending';
		$order_notes    = get_post_meta( $order_id, '_snaporder_order_notes', true );

		ob_start();
		?>
		<div class="snaporder-modal-header">
			<h2 class="snaporder-modal-title"><?php echo esc_html( $order->post_title ); ?></h2>
			<button onclick="closeOrderModal()" class="snaporder-modal-close">&times; <?php esc_html_e( 'Close', 'lineweb-restaurant-orders' ); ?></button>
		</div>
		<div class="snaporder-modal-grid">
			<div>
				<h3 class="snaporder-modal-section-title"><?php esc_html_e( 'Customer Info', 'lineweb-restaurant-orders' ); ?></h3>
				<p class="snaporder-info-row"><strong><?php esc_html_e( 'Name:', 'lineweb-restaurant-orders' ); ?></strong> <?php echo esc_html( $customer_name ); ?></p>
				<p class="snaporder-info-row"><strong><?php esc_html_e( 'Phone:', 'lineweb-restaurant-orders' ); ?></strong> <a href="tel:<?php echo esc_attr( $customer_phone ); ?>" class="snaporder-phone-link"><?php echo esc_html( $customer_phone ); ?></a></p>
				<p class="snaporder-info-row"><strong><?php esc_html_e( 'Type:', 'lineweb-restaurant-orders' ); ?></strong> <?php echo esc_html( ucfirst( (string) $delivery_type ) ); ?></p>
				<?php if ( 'pickup' === $delivery_type ) : ?>
					<p class="snaporder-info-row"><strong><?php esc_html_e( 'Pickup time:', 'lineweb-restaurant-orders' ); ?></strong> <?php echo esc_html( SnapOrder_Pickup::order_label( $order_id ) ); ?></p>
				<?php endif; ?>
				<?php if ( 'delivery' === $delivery_type ) : ?>
					<p class="snaporder-info-row"><strong><?php esc_html_e( 'Address:', 'lineweb-restaurant-orders' ); ?></strong> <?php echo esc_html( "{$address}, {$city} {$zip}" ); ?></p>
				<?php elseif ( 'dinein' === $delivery_type ) : ?>
					<p class="snaporder-info-row"><strong><?php esc_html_e( 'Table Number:', 'lineweb-restaurant-orders' ); ?></strong> <?php echo esc_html( $table_number ); ?></p>
				<?php endif; ?>
				<p class="snaporder-info-row"><strong><?php esc_html_e( 'Payment:', 'lineweb-restaurant-orders' ); ?></strong> <?php echo esc_html( ucfirst( (string) $payment ) ); ?></p>
			</div>
			<div>
				<h3 class="snaporder-modal-section-title"><?php esc_html_e( 'Order Status', 'lineweb-restaurant-orders' ); ?></h3>
				<select onchange="updateOrderStatus(<?php echo (int) $order_id; ?>, this.value)" class="snaporder-modal-select">
					<?php
					$statuses = array(
						'pending'   => __( 'Pending', 'lineweb-restaurant-orders' ),
						'accepted'  => __( 'Accepted', 'lineweb-restaurant-orders' ),
						'cooking'   => __( 'Cooking', 'lineweb-restaurant-orders' ),
						'ready'     => __( 'Ready', 'lineweb-restaurant-orders' ),
						'completed' => __( 'Completed', 'lineweb-restaurant-orders' ),
						'rejected'  => __( 'Rejected', 'lineweb-restaurant-orders' ),
					);
					foreach ( $statuses as $key => $label ) {
						printf(
							'<option value="%s" %s>%s</option>',
							esc_attr( $key ),
							selected( $status, $key, false ),
							esc_html( $label )
						);
					}
					?>
				</select>
				<p class="snaporder-modal-date"><?php esc_html_e( 'Order placed:', 'lineweb-restaurant-orders' ); ?> <?php echo esc_html( get_the_date( 'F j, Y g:i a', $order ) ); ?></p>
			</div>
		</div>

		<h3 class="snaporder-modal-section-title"><?php esc_html_e( 'Order Items', 'lineweb-restaurant-orders' ); ?></h3>
		<div class="snaporder-order-items-box">
			<?php
			if ( is_array( $cart ) ) :
				foreach ( $cart as $item ) :
					?>
				<div class="snaporder-modal-item-row">
					<div class="snaporder-modal-item-content">
						<div>
							<strong><?php echo esc_html( $item['qty'] ); ?>x <?php echo esc_html( $item['title'] ); ?></strong>
											<?php if ( ! empty( $item['extras'] ) ) : ?>
								<br><small class="snaporder-item-extras"><?php esc_html_e( 'Extras:', 'lineweb-restaurant-orders' ); ?> <?php echo esc_html( implode( ', ', array_column( $item['extras'], 'name' ) ) ); ?></small>
							<?php endif; ?>
											<?php if ( ! empty( $item['variant'] ) ) : ?>
								<br><small class="snaporder-item-variant"><?php esc_html_e( 'Variant:', 'lineweb-restaurant-orders' ); ?> <?php echo esc_html( $item['variant']['name'] ); ?></small>
							<?php endif; ?>
											<?php if ( ! empty( $item['notes'] ) ) : ?>
								<br><small class="snaporder-item-notes">&#9881; <?php echo esc_html( $item['notes'] ); ?></small>
							<?php endif; ?>
						</div>
						<span class="snaporder-font-bold"><?php echo esc_html( SnapOrder_Settings::get_currency_symbol() . number_format( (float) $item['price'], 2 ) ); ?></span>
					</div>
				</div>
							<?php
			endforeach;
endif;
			?>
			<div class="snaporder-modal-total-row">
				<span><?php esc_html_e( 'Total:', 'lineweb-restaurant-orders' ); ?></span>
				<span><?php echo esc_html( SnapOrder_Settings::get_currency_symbol() . number_format( (float) $total, 2 ) ); ?></span>
			</div>
			<?php if ( $tip_amount > 0 ) : ?>
				<div class="snaporder-modal-total-row" style="font-size:0.9em;color:#666;margin-top:5px;">
					<span><?php esc_html_e( 'Tip included:', 'lineweb-restaurant-orders' ); ?></span>
					<span><?php echo esc_html( SnapOrder_Settings::get_currency_symbol() . number_format( (float) $tip_amount, 2 ) ); ?></span>
				</div>
			<?php endif; ?>
		</div>

		<?php if ( ! empty( $order_notes ) ) : ?>
			<h3 class="snaporder-modal-section-title"><?php esc_html_e( 'Order Notes', 'lineweb-restaurant-orders' ); ?></h3>
			<div class="snaporder-notes-box snaporder-mb-20">
				<p class="snaporder-notes-text-modal"><?php echo nl2br( esc_html( $order_notes ) ); ?></p>
			</div>
		<?php endif; ?>

		<div class="snaporder-delete-btn-wrap">
			<?php do_action( 'snaporder_order_details_actions', $order_id ); ?>
			<button onclick="deleteOrder(<?php echo (int) $order_id; ?>)" class="snaporder-delete-btn">
				<span class="dashicons dashicons-trash snaporder-trash-icon"></span>
				<?php esc_html_e( 'Delete Order', 'lineweb-restaurant-orders' ); ?>
			</button>
		</div>
		<?php
		wp_send_json_success( array( 'html' => ob_get_clean() ) );
	}

	/**
	 * Validates and updates an order status.
	 */
	public function ajax_update_order_status() {
		check_ajax_referer( 'snaporder_nonce', 'nonce' );
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( array( 'message' => __( 'Permission denied.', 'lineweb-restaurant-orders' ) ) );
		}

		$order_id   = intval( $_POST['order_id'] ?? 0 );
		$new_status = sanitize_text_field( wp_unslash( $_POST['status'] ?? '' ) );

		$valid_statuses = array( 'pending', 'accepted', 'cooking', 'ready', 'completed', 'rejected' );
		if ( ! $order_id || 'snaporder_order' !== get_post_type( $order_id ) || ! in_array( $new_status, $valid_statuses, true ) ) {
			wp_send_json_error( array( 'message' => __( 'Invalid parameters.', 'lineweb-restaurant-orders' ) ) );
		}

		update_post_meta( $order_id, '_snaporder_order_status', $new_status );
		do_action( 'snaporder_order_status_updated', $order_id, $new_status );

		wp_send_json_success( array( 'message' => __( 'Status updated successfully.', 'lineweb-restaurant-orders' ) ) );
	}

	/**
	 * Permanently deletes a validated order.
	 */
	public function ajax_delete_order() {
		check_ajax_referer( 'snaporder_nonce', 'nonce' );
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( array( 'message' => __( 'Unauthorized.', 'lineweb-restaurant-orders' ) ) );
		}

		$order_id = intval( $_POST['order_id'] ?? 0 );
		if ( ! $order_id || 'snaporder_order' !== get_post_type( $order_id ) ) {
			wp_send_json_error( array( 'message' => __( 'Invalid order ID.', 'lineweb-restaurant-orders' ) ) );
		}

		if ( wp_delete_post( $order_id, true ) ) {
			wp_send_json_success();
		} else {
			wp_send_json_error( array( 'message' => __( 'Failed to delete order.', 'lineweb-restaurant-orders' ) ) );
		}
	}

	/**
	 * Registers order status and detail metaboxes.
	 */
	public function add_order_meta_boxes() {
		add_meta_box(
			'snaporder_order_status_box',
			__( 'Order Status', 'lineweb-restaurant-orders' ),
			array( $this, 'render_order_status_meta_box' ),
			'snaporder_order',
			'side',
			'high'
		);
		add_meta_box(
			'snaporder_order_details',
			__( 'Order Details', 'lineweb-restaurant-orders' ),
			array( $this, 'render_order_details_meta_box' ),
			'snaporder_order',
			'normal',
			'high'
		);
	}

	/**
	 * Renders the order-status selector.
	 *
	 * @param WP_Post $post Order post.
	 */
	public function render_order_status_meta_box( $post ) {
		wp_nonce_field( 'snaporder_save_order_status', 'snaporder_order_status_nonce' );
		$status   = get_post_meta( $post->ID, '_snaporder_order_status', true );
		$status   = $status ? $status : 'pending';
		$statuses = array(
			'pending'   => __( 'Pending', 'lineweb-restaurant-orders' ),
			'accepted'  => __( 'Accepted', 'lineweb-restaurant-orders' ),
			'cooking'   => __( 'Cooking', 'lineweb-restaurant-orders' ),
			'ready'     => __( 'Ready', 'lineweb-restaurant-orders' ),
			'completed' => __( 'Completed', 'lineweb-restaurant-orders' ),
			'rejected'  => __( 'Rejected', 'lineweb-restaurant-orders' ),
		);
		echo '<select name="snaporder_order_status" class="snaporder-status-select snaporder-mb-10">';
		foreach ( $statuses as $key => $label ) {
			printf(
				'<option value="%s" %s>%s</option>',
				esc_attr( $key ),
				selected( $status, $key, false ),
				esc_html( $label )
			);
		}
		echo '</select>';
		echo '<p class="description">' . esc_html__( 'Change the status of this order.', 'lineweb-restaurant-orders' ) . '</p>';
	}

	/**
	 * Validates and saves the order-status metabox.
	 *
	 * @param int $post_id Order post ID.
	 */
	public function save_order_meta_boxes( $post_id ) {
		if ( ! isset( $_POST['snaporder_order_status_nonce'] ) ) {
			return;
		}
		if ( ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['snaporder_order_status_nonce'] ) ), 'snaporder_save_order_status' ) ) {
			return;
		}
		if ( defined( 'DOING_AUTOSAVE' ) && DOING_AUTOSAVE ) {
			return;
		}
		if ( ! current_user_can( 'edit_post', $post_id ) ) {
			return;
		}
		if ( isset( $_POST['snaporder_order_status'] ) ) {
			$status = sanitize_key( wp_unslash( $_POST['snaporder_order_status'] ) );
			if ( in_array( $status, array( 'pending', 'accepted', 'cooking', 'ready', 'completed', 'rejected' ), true ) ) {
				update_post_meta( $post_id, '_snaporder_order_status', $status );
			}
		}
	}

	/**
	 * Renders read-only order details.
	 *
	 * @param WP_Post $post Order post.
	 */
	public function render_order_details_meta_box( $post ) {
		$name          = get_post_meta( $post->ID, '_snaporder_customer_name', true );
		$phone         = get_post_meta( $post->ID, '_snaporder_customer_phone', true );
		$delivery_type = get_post_meta( $post->ID, '_snaporder_delivery_type', true );
		$table_number  = get_post_meta( $post->ID, '_snaporder_table_number', true );
		$address       = get_post_meta( $post->ID, '_snaporder_address', true );
		$city          = get_post_meta( $post->ID, '_snaporder_city', true );
		$zip           = get_post_meta( $post->ID, '_snaporder_zip', true );
		$payment       = get_post_meta( $post->ID, '_snaporder_payment_method', true );
		$total         = get_post_meta( $post->ID, '_snaporder_order_total', true );
		$cart          = get_post_meta( $post->ID, '_snaporder_cart_items', true );
		?>
		<div class="snaporder-order-details">
			<p><strong><?php esc_html_e( 'Customer:', 'lineweb-restaurant-orders' ); ?></strong> <?php echo esc_html( $name ); ?></p>
			<p><strong><?php esc_html_e( 'Phone:', 'lineweb-restaurant-orders' ); ?></strong> <?php echo esc_html( $phone ); ?></p>
			<p><strong><?php esc_html_e( 'Type:', 'lineweb-restaurant-orders' ); ?></strong> <?php echo esc_html( ucfirst( (string) $delivery_type ) ); ?></p>
			<?php if ( 'pickup' === $delivery_type ) : ?>
				<p><strong><?php esc_html_e( 'Pickup time:', 'lineweb-restaurant-orders' ); ?></strong> <?php echo esc_html( SnapOrder_Pickup::order_label( $post->ID ) ); ?></p>
			<?php endif; ?>
			<?php if ( 'delivery' === $delivery_type ) : ?>
				<p><strong><?php esc_html_e( 'Address:', 'lineweb-restaurant-orders' ); ?></strong> <?php echo esc_html( "{$address}, {$city} {$zip}" ); ?></p>
			<?php elseif ( 'dinein' === $delivery_type ) : ?>
				<p><strong><?php esc_html_e( 'Table:', 'lineweb-restaurant-orders' ); ?></strong> <?php echo esc_html( $table_number ); ?></p>
			<?php endif; ?>
			<p><strong><?php esc_html_e( 'Payment:', 'lineweb-restaurant-orders' ); ?></strong> <?php echo esc_html( ucfirst( (string) $payment ) ); ?></p>
			<?php
			$payment_status = get_post_meta( $post->ID, '_snaporder_payment_status', true );
			$transaction_id = get_post_meta( $post->ID, '_snaporder_transaction_id', true );
			if ( $payment_status ) :
				?>
				<p><strong><?php esc_html_e( 'Payment Status:', 'lineweb-restaurant-orders' ); ?></strong>
					<?php echo esc_html( ucfirst( $payment_status ) ); ?>
				</p>
			<?php endif; ?>
			<?php if ( $transaction_id ) : ?>
				<p><strong><?php esc_html_e( 'Transaction ID:', 'lineweb-restaurant-orders' ); ?></strong> <code><?php echo esc_html( $transaction_id ); ?></code></p>
			<?php endif; ?>
			<hr>
			<h3><?php esc_html_e( 'Items', 'lineweb-restaurant-orders' ); ?></h3>
			<ul>
				<?php
				if ( is_array( $cart ) ) :
					foreach ( $cart as $item ) :
						?>
					<li class="snaporder-item-row">
						<strong><?php echo esc_html( $item['qty'] ); ?>x <?php echo esc_html( $item['title'] ); ?></strong>
						&mdash; <?php echo esc_html( SnapOrder_Settings::get_currency_symbol() . number_format( (float) $item['price'], 2 ) ); ?>
											<?php if ( ! empty( $item['extras'] ) ) : ?>
							<br><small><?php esc_html_e( 'Extras:', 'lineweb-restaurant-orders' ); ?> <?php echo esc_html( implode( ', ', array_column( $item['extras'], 'name' ) ) ); ?></small>
						<?php endif; ?>
											<?php if ( ! empty( $item['variant'] ) ) : ?>
							<br><small><?php esc_html_e( 'Variant:', 'lineweb-restaurant-orders' ); ?> <?php echo esc_html( $item['variant']['name'] ); ?></small>
						<?php endif; ?>
					</li>
									<?php
				endforeach;
endif;
				?>
			</ul>
			<hr>
			<p><strong><?php esc_html_e( 'Total:', 'lineweb-restaurant-orders' ); ?> <?php echo esc_html( SnapOrder_Settings::get_currency_symbol() . number_format( (float) $total, 2 ) ); ?></strong></p>
		</div>
		<?php
	}

	/**
	 * Defines columns for the fallback order list table.
	 *
	 * @param array $columns Existing columns.
	 * @return array
	 */
	public function add_order_columns( $columns ) {
		return array(
			'cb'           => $columns['cb'],
			'title'        => __( 'Order ID', 'lineweb-restaurant-orders' ),
			'customer'     => __( 'Customer', 'lineweb-restaurant-orders' ),
			'order_status' => __( 'Status', 'lineweb-restaurant-orders' ),
			'order_total'  => __( 'Total', 'lineweb-restaurant-orders' ),
			'phone'        => __( 'Phone', 'lineweb-restaurant-orders' ),
			'date'         => $columns['date'],
		);
	}

	/**
	 * Renders one fallback order-list column.
	 *
	 * @param string $column  Column key.
	 * @param int    $post_id Order post ID.
	 */
	public function render_order_columns( $column, $post_id ) {
		switch ( $column ) {
			case 'order_status':
				$status = get_post_meta( $post_id, '_snaporder_order_status', true );
				$status = $status ? $status : 'pending';
				echo '<span class="snaporder-status-badge snaporder-status-' . esc_attr( $status ) . '">' . esc_html( ucfirst( $status ) ) . '</span>';
				break;

			case 'order_total':
				$total = get_post_meta( $post_id, '_snaporder_order_total', true );
				if ( $total ) {
					echo '<span class="snaporder-order-total">' . esc_html( SnapOrder_Settings::get_currency_symbol() . number_format( (float) $total, 2 ) ) . '</span>';
				} else {
					echo '<span class="snaporder-empty-cell">-</span>';
				}
				break;

			case 'customer':
				$name          = get_post_meta( $post_id, '_snaporder_customer_name', true );
				$delivery_type = get_post_meta( $post_id, '_snaporder_delivery_type', true );
				$table_number  = get_post_meta( $post_id, '_snaporder_table_number', true );
				if ( $name || ( 'dinein' === $delivery_type && $table_number ) ) {
					echo '<div class="snaporder-customer-cell">';
					if ( 'delivery' === $delivery_type ) {
						echo '<span class="dashicons dashicons-car snaporder-delivery-icon"></span>';
					} elseif ( 'dinein' === $delivery_type ) {
						echo '<span class="dashicons dashicons-universal-access snaporder-pickup-icon"></span>';
					} else {
						echo '<span class="dashicons dashicons-store snaporder-pickup-icon"></span>';
					}
					echo '<span class="snaporder-customer-name">' . esc_html( $name ? $name : __( 'Guest', 'lineweb-restaurant-orders' ) );
					if ( 'dinein' === $delivery_type && $table_number ) {
						echo ' <span style="color:#888;font-size:12px;">(Table ' . esc_html( $table_number ) . ')</span>';
					}
					echo '</span></div>';
				} else {
					echo '<span class="snaporder-empty-cell">-</span>';
				}
				break;

			case 'phone':
				$phone = get_post_meta( $post_id, '_snaporder_customer_phone', true );
				if ( $phone ) {
					echo '<a href="tel:' . esc_attr( $phone ) . '" class="snaporder-phone-link">' . esc_html( $phone ) . '</a>';
				} else {
					echo '<span class="snaporder-empty-cell">-</span>';
				}
				break;
		}
	}

	/**
	 * Renders the custom order-management view.
	 */
	public function render_orders_management_page() {
		include SNAPORDER_PLUGIN_DIR . 'includes/snaporder-orders-page.php';
	}

	/**
	 * Renders paid and cash order statistics.
	 */
	public function render_statistics_page() {
		global $wpdb;

		// Read-only report filter; value is restricted to an explicit allowlist.
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$days       = isset( $_GET['days'] ) ? intval( $_GET['days'] ) : 30;
		$days       = in_array( $days, array( 1, 7, 30, 90, 365 ), true ) ? $days : 30;
		$date_limit = current_datetime()->modify( '-' . $days . ' days' )->format( 'Y-m-d H:i:s' );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Current aggregate order report; stale cached revenue is undesirable.
		$order_stats = $wpdb->get_row(
			$wpdb->prepare(
				"SELECT COUNT(p.ID) as count, SUM(pm.meta_value) as revenue
			 FROM {$wpdb->posts} p
			 JOIN {$wpdb->postmeta} pm ON p.ID = pm.post_id
			 WHERE p.post_type = 'snaporder_order'
			   AND p.post_status = 'publish'
			   AND pm.meta_key = '_snaporder_order_total'
			   AND (
				EXISTS (SELECT 1 FROM {$wpdb->postmeta} pay_method WHERE pay_method.post_id = p.ID AND pay_method.meta_key = '_snaporder_payment_method' AND pay_method.meta_value = 'cod')
				OR EXISTS (SELECT 1 FROM {$wpdb->postmeta} pay_status WHERE pay_status.post_id = p.ID AND pay_status.meta_key = '_snaporder_payment_status' AND pay_status.meta_value = 'paid')
			   )
			   AND p.post_date >= %s",
				$date_limit
			)
		);

		$avg_order = ( $order_stats && $order_stats->count > 0 )
			? $order_stats->revenue / $order_stats->count
			: 0;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Current paid-order lines are required for product totals.
		$orders = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT pm.meta_value as cart_items
			 FROM {$wpdb->posts} p
			 JOIN {$wpdb->postmeta} pm ON p.ID = pm.post_id
			 WHERE p.post_type = 'snaporder_order'
			   AND p.post_status = 'publish'
			   AND pm.meta_key = '_snaporder_cart_items'
			   AND (
				EXISTS (SELECT 1 FROM {$wpdb->postmeta} pay_method WHERE pay_method.post_id = p.ID AND pay_method.meta_key = '_snaporder_payment_method' AND pay_method.meta_value = 'cod')
				OR EXISTS (SELECT 1 FROM {$wpdb->postmeta} pay_status WHERE pay_status.post_id = p.ID AND pay_status.meta_key = '_snaporder_payment_status' AND pay_status.meta_value = 'paid')
			   )
			   AND p.post_date >= %s",
				$date_limit
			)
		);

		$product_sales = array();
		foreach ( $orders as $order ) {
			$cart = maybe_unserialize( $order->cart_items );
			if ( is_array( $cart ) ) {
				foreach ( $cart as $item ) {
					$title = $item['title'] ?? 'Unknown';
					if ( ! isset( $product_sales[ $title ] ) ) {
						$product_sales[ $title ] = array(
							'qty'     => 0,
							'revenue' => 0,
						);
					}
					$product_sales[ $title ]['qty']     += $item['qty'] ?? 0;
					$product_sales[ $title ]['revenue'] += ( $item['price'] ?? 0 ) * ( $item['qty'] ?? 0 );
				}
			}
		}
		uasort( $product_sales, fn( $a, $b ) => $b['qty'] - $a['qty'] );
		$top_products = array_slice( $product_sales, 0, 10, true );
		?>
		<div class="wrap snaporder-stats-wrap">
			<h1 class="snaporder-page-header">
				<span class="dashicons dashicons-chart-line snaporder-header-icon"></span>
				<?php esc_html_e( 'Order Statistics', 'lineweb-restaurant-orders' ); ?>
			</h1>
			<form method="get" class="snaporder-filter-form">
				<input type="hidden" name="post_type" value="snaporder_order">
				<input type="hidden" name="page" value="snaporder-order-statistics">
				<select name="days" onchange="this.form.submit()" class="snaporder-date-select">
					<?php
					$period_options = array(
						1   => __( 'Today', 'lineweb-restaurant-orders' ),
						7   => __( 'Last 7 Days', 'lineweb-restaurant-orders' ),
						30  => __( 'Last 30 Days', 'lineweb-restaurant-orders' ),
						90  => __( 'Last 90 Days', 'lineweb-restaurant-orders' ),
						365 => __( 'Last Year', 'lineweb-restaurant-orders' ),
					);
					foreach ( $period_options as $value => $label ) {
							printf( '<option value="%d" %s>%s</option>', (int) $value, selected( $days, $value, false ), esc_html( $label ) );
					}
					?>
				</select>
			</form>
			<div class="snaporder-stats-grid">
				<div class="snaporder-stat-card snaporder-card-orders">
					<div class="snaporder-card-content">
						<span class="dashicons dashicons-cart snaporder-card-icon"></span>
						<div>
							<p class="snaporder-card-label"><?php esc_html_e( 'Total Orders', 'lineweb-restaurant-orders' ); ?></p>
							<p class="snaporder-card-value"><?php echo $order_stats ? number_format( intval( $order_stats->count ) ) : 0; ?></p>
						</div>
					</div>
				</div>
				<div class="snaporder-stat-card snaporder-card-revenue">
					<div class="snaporder-card-content">
						<span class="dashicons dashicons-money-alt snaporder-card-icon"></span>
						<div>
							<p class="snaporder-card-label"><?php esc_html_e( 'Total Revenue', 'lineweb-restaurant-orders' ); ?></p>
							<p class="snaporder-card-value"><?php echo esc_html( SnapOrder_Settings::get_currency_symbol() . ( $order_stats ? number_format( (float) $order_stats->revenue, 2 ) : '0.00' ) ); ?></p>
						</div>
					</div>
				</div>
				<div class="snaporder-stat-card snaporder-card-avg">
					<div class="snaporder-card-content">
						<span class="dashicons dashicons-chart-area snaporder-card-icon"></span>
						<div>
							<p class="snaporder-card-label"><?php esc_html_e( 'Average Order Value', 'lineweb-restaurant-orders' ); ?></p>
							<p class="snaporder-card-value"><?php echo esc_html( SnapOrder_Settings::get_currency_symbol() . number_format( $avg_order, 2 ) ); ?></p>
						</div>
					</div>
				</div>
			</div>
			<div class="snaporder-top-products-box">
				<h2 class="snaporder-box-title"><?php esc_html_e( 'Top Selling Products', 'lineweb-restaurant-orders' ); ?></h2>
				<table class="widefat">
					<thead>
						<tr>
							<th><?php esc_html_e( 'Product', 'lineweb-restaurant-orders' ); ?></th>
							<th style="text-align:right;"><?php esc_html_e( 'Quantity Sold', 'lineweb-restaurant-orders' ); ?></th>
							<th style="text-align:right;"><?php esc_html_e( 'Revenue', 'lineweb-restaurant-orders' ); ?></th>
						</tr>
					</thead>
					<tbody>
						<?php
						if ( ! empty( $top_products ) ) :
							foreach ( $top_products as $product_name => $data ) :
								?>
								<tr>
									<td><?php echo esc_html( $product_name ); ?></td>
									<td style="text-align:right;"><?php echo number_format( $data['qty'] ); ?></td>
									<td style="text-align:right;"><?php echo esc_html( SnapOrder_Settings::get_currency_symbol() . number_format( $data['revenue'], 2 ) ); ?></td>
								</tr>
								<?php
							endforeach;
						else :
							?>
							<tr><td colspan="3" style="padding:20px;text-align:center;color:#9ca3af;"><?php esc_html_e( 'No data found.', 'lineweb-restaurant-orders' ); ?></td></tr>
						<?php endif; ?>
					</tbody>
				</table>
			</div>
		</div>
		<?php
	}
}
