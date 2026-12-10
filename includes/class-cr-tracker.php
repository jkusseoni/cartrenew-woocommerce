<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Watches the WooCommerce cart and keeps a snapshot row up to date in the
 * cartrenew_carts table. Marks the cart "recovered" the moment an order is
 * placed, so the cron sweep never sends a message for a completed purchase.
 */
class CartRenew_WC_Tracker {

	/** User meta: id of the order that closed the user's previous cart. */
	const CYCLE_META = 'cartrenew_cart_cycle';

	public static function init() {
		add_action( 'woocommerce_cart_updated', array( __CLASS__, 'save_snapshot' ) );
		add_action( 'woocommerce_add_to_cart', array( __CLASS__, 'save_snapshot' ) );
		add_action( 'woocommerce_after_cart_item_quantity_update', array( __CLASS__, 'save_snapshot' ) );
		add_action( 'woocommerce_cart_item_removed', array( __CLASS__, 'save_snapshot' ) );

		// Login: follow WooCommerce moving the guest session to the user id
		// (WooCommerce 8.8+), with wp_login as the fallback for older versions.
		add_action( 'woocommerce_guest_session_to_user_id', array( __CLASS__, 'migrate_guest_cart' ), 10, 2 );
		add_action( 'wp_login', array( __CLASS__, 'migrate_guest_cart_on_login' ), 10, 2 );

		// Order placed → this cart is recovered, stop any pending send.
		add_action( 'woocommerce_checkout_order_processed', array( __CLASS__, 'mark_recovered' ), 10, 1 );
		add_action( 'woocommerce_thankyou', array( __CLASS__, 'mark_recovered' ), 10, 1 );
	}

	/**
	 * Hook: woocommerce_guest_session_to_user_id( $guest_session_id, $user_session_id ).
	 */
	public static function migrate_guest_cart( $guest_session_id, $user_id ) {
		$user_id = absint( $user_id );
		if ( '' === (string) $guest_session_id || ! $user_id || (string) $guest_session_id === (string) $user_id ) {
			return;
		}
		CartRenew_WC_DB::migrate_cart_key( 'session_' . $guest_session_id, self::user_cart_key( $user_id ) );
	}

	/**
	 * Hook: wp_login( $user_login, $user ). At this point the WooCommerce
	 * session still carries the guest customer id.
	 */
	public static function migrate_guest_cart_on_login( $user_login, $user = null ) {
		if ( ! function_exists( 'WC' ) || ! WC() || ! WC()->session || ! is_object( $user ) || empty( $user->ID ) ) {
			return;
		}
		$guest_session_id = (string) WC()->session->get_customer_id();
		// A numeric customer id is a logged-in user's session, not a guest one.
		if ( '' === $guest_session_id || ctype_digit( $guest_session_id ) ) {
			return;
		}
		self::migrate_guest_cart( $guest_session_id, $user->ID );
	}

	/**
	 * user_<id>, plus the id of the user's last order once they have bought:
	 * each completed order starts a new cart key, so the next abandoned cart
	 * is tracked afresh (the old row stays recovered, and the backend, which
	 * de-duplicates per cart_key, sees a new cart). Page views alone never
	 * re-arm a recovered cart.
	 */
	private static function user_cart_key( $user_id ) {
		$user_id = absint( $user_id );
		$cycle   = absint( get_user_meta( $user_id, self::CYCLE_META, true ) );
		return 'user_' . $user_id . ( $cycle ? '_o' . $cycle : '' );
	}

	/**
	 * Stable identifier for the current shopper's cart, guest or logged-in.
	 */
	private static function get_cart_key() {
		if ( ! WC()->session ) {
			return null;
		}

		if ( is_user_logged_in() ) {
			return self::user_cart_key( get_current_user_id() );
		}

		$customer_id = WC()->session->get_customer_id();
		return 'session_' . $customer_id;
	}

	public static function save_snapshot() {
		$settings = CartRenew_WC_Settings::get_settings();
		if ( empty( $settings['enabled'] ) ) {
			return;
		}

		if ( ! WC()->cart ) {
			return;
		}

		$cart_key = self::get_cart_key();
		if ( ! $cart_key ) {
			return;
		}

		// Emptied cart: nothing left to recover, so stop the pending reminder.
		if ( WC()->cart->is_empty() ) {
			CartRenew_WC_DB::delete_tracking_cart( $cart_key );
			return;
		}

		$items = array();
		foreach ( WC()->cart->get_cart() as $item ) {
			$product = $item['data'];
			if ( ! $product ) {
				continue;
			}
			$items[] = array(
				'name'         => $product->get_name(),
				'quantity'     => $item['quantity'],
				'price'        => $product->get_price(),
				// Needed to rebuild the cart from the WhatsApp restore link.
				'product_id'   => isset( $item['product_id'] ) ? absint( $item['product_id'] ) : 0,
				'variation_id' => isset( $item['variation_id'] ) ? absint( $item['variation_id'] ) : 0,
				'variation'    => ( isset( $item['variation'] ) && is_array( $item['variation'] ) ) ? $item['variation'] : array(),
			);
		}

		$phone   = WC()->session->get( 'cartrenew_phone', '' );
		$consent = WC()->session->get( 'cartrenew_consent', '' );

		// Prefer the first name typed at checkout; fall back to the account name.
		$customer_name = WC()->session->get( 'cartrenew_name', '' );
		if ( '' === $customer_name && is_user_logged_in() ) {
			$user          = wp_get_current_user();
			$customer_name = $user->display_name;
		}

		$data = array(
			'customer_name' => $customer_name,
			'phone_number'  => $phone ? $phone : null,
			'consent'       => ( 'yes' === $consent ) ? 1 : 0,
			'cart_contents' => wp_json_encode( $items ),
			'cart_total'    => WC()->cart->get_total( 'edit' ),
			'checkout_url'  => wc_get_cart_url(),
		);

		CartRenew_WC_DB::upsert_cart( $cart_key, $data );
	}

	public static function mark_recovered( $order_id ) {
		$cart_key = self::get_cart_key();
		if ( ! $cart_key ) {
			return;
		}

		CartRenew_WC_DB::mark_status( $cart_key, 'recovered', array( 'order_id' => absint( $order_id ) ) );

		// Logged-in shopper: their next cart gets a new key (see user_cart_key()).
		if ( is_user_logged_in() && absint( $order_id ) ) {
			update_user_meta( get_current_user_id(), self::CYCLE_META, absint( $order_id ) );
		}

		// The shopper came back through a WhatsApp restore link: the original cart
		// (the one the reminder was sent for) is the one that was recovered.
		$restored_key = WC()->session ? WC()->session->get( 'cartrenew_restored_key', '' ) : '';
		if ( $restored_key && $restored_key !== $cart_key ) {
			CartRenew_WC_DB::mark_status( $restored_key, 'recovered', array( 'order_id' => absint( $order_id ) ) );
		}
	}
}
