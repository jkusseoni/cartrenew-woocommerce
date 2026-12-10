<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Handles the custom table that stores cart snapshots.
 *
 * Table: {prefix}cartrenew_carts
 * One row per tracked cart (keyed by session/cart hash). Status moves:
 *   tracking -> pending_send (claimed by cron) -> sent | send_failed,
 *   and any of them -> recovered (or opted_out)
 */
class CartRenew_WC_DB {

	/** Sends that may fail transiently before a cart is given up as send_failed. */
	const MAX_SEND_ATTEMPTS = 5;

	public static function table_name() {
		global $wpdb;
		return $wpdb->prefix . 'cartrenew_carts';
	}

	public static function create_table() {
		global $wpdb;

		$table_name      = self::table_name();
		$charset_collate = $wpdb->get_charset_collate();

		require_once ABSPATH . 'wp-admin/includes/upgrade.php';

		$sql = "CREATE TABLE {$table_name} (
			id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
			cart_key VARCHAR(191) NOT NULL,
			customer_name VARCHAR(191) NULL,
			phone_number VARCHAR(32) NULL,
			consent TINYINT(1) NOT NULL DEFAULT 0,
			cart_contents LONGTEXT NULL,
			cart_total DECIMAL(12,2) NULL,
			checkout_url TEXT NULL,
			status VARCHAR(20) NOT NULL DEFAULT 'tracking',
			order_id BIGINT UNSIGNED NULL,
			last_activity DATETIME NOT NULL,
			created_at DATETIME NOT NULL,
			sent_at DATETIME NULL,
			restore_token VARCHAR(64) NULL,
			send_attempts SMALLINT UNSIGNED NOT NULL DEFAULT 0,
			PRIMARY KEY  (id),
			KEY cart_key (cart_key),
			KEY restore_token (restore_token),
			KEY status (status),
			KEY phone_number (phone_number)
		) {$charset_collate};";

		dbDelta( $sql );
	}

	/**
	 * Insert or update the tracking row for a given cart_key.
	 */
	public static function upsert_cart( $cart_key, $data ) {
		global $wpdb;
		$table = self::table_name();

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- custom table, no core API available
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.NoCaching -- transient cart data, caching not beneficial
		$existing = $wpdb->get_row(
			$wpdb->prepare(
				"SELECT id, status FROM {$wpdb->prefix}cartrenew_carts WHERE cart_key = %s",
				$cart_key
			)
		);

		$now = current_time( 'mysql' );

		if ( $existing ) {
			// Don't overwrite a cart that's already sent/recovered/opted_out back to "tracking".
			$protected_statuses = array( 'sent', 'recovered', 'opted_out' );
			if ( in_array( $existing->status, $protected_statuses, true ) && empty( $data['status'] ) ) {
				unset( $data['status'] );
			}

			$data['last_activity'] = $now;
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- custom table, no core API available
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.NoCaching -- transient cart data, caching not beneficial
			$wpdb->update( $table, $data, array( 'id' => $existing->id ) );
			return $existing->id;
		}

		$data['cart_key']      = $cart_key;
		$data['restore_token'] = wp_generate_password( 32, false );
		$data['last_activity'] = $now;
		$data['created_at']    = $now;
		if ( empty( $data['status'] ) ) {
			$data['status'] = 'tracking';
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- custom table, no core API available
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.NoCaching -- transient cart data, caching not beneficial
		$wpdb->insert( $table, $data );
		return $wpdb->insert_id;
	}

	/**
	 * The shopper logged in: WooCommerce moved their guest session to their
	 * user id, so move the guest snapshot (session_<id>) to the user's key.
	 * Otherwise the guest row stays "tracking" while the order is recorded
	 * against the user key, and a reminder goes out after the purchase.
	 */
	public static function migrate_cart_key( $old_cart_key, $new_cart_key ) {
		global $wpdb;

		if ( ! $old_cart_key || ! $new_cart_key || $old_cart_key === $new_cart_key ) {
			return;
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- custom table, no core API available
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.NoCaching -- transient cart data, caching not beneficial
		$old = $wpdb->get_row(
			$wpdb->prepare(
				"SELECT id, status FROM {$wpdb->prefix}cartrenew_carts WHERE cart_key = %s",
				$old_cart_key
			)
		);
		if ( ! $old ) {
			return;
		}

		// An older still-tracking snapshot under the user key is superseded by
		// the cart the shopper is using now (WooCommerce carries it over on login).
		self::delete_tracking_cart( $new_cart_key );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- custom table, no core API available
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.NoCaching -- transient cart data, caching not beneficial
		$taken = $wpdb->get_var(
			$wpdb->prepare(
				"SELECT COUNT(*) FROM {$wpdb->prefix}cartrenew_carts WHERE cart_key = %s",
				$new_cart_key
			)
		);

		if ( ! (int) $taken ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- custom table, no core API available
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.NoCaching -- transient cart data, caching not beneficial
			$wpdb->update(
				self::table_name(),
				array(
					'cart_key'      => $new_cart_key,
					'last_activity' => current_time( 'mysql' ),
				),
				array( 'id' => $old->id )
			);
			return;
		}

		// The user key already has history (sent / recovered / ...): keep one row
		// per key and drop the orphaned guest snapshot so it is never messaged.
		self::delete_tracking_cart( $old_cart_key );
	}

	/**
	 * Update a cart's status. With $expected_status the update only applies
	 * while the row is still in that status (compare-and-set), so a concurrent
	 * transition (e.g. recovered by an order) is never overwritten.
	 * Returns the number of rows updated.
	 */
	public static function mark_status( $cart_key, $status, $extra = array(), $expected_status = null ) {
		global $wpdb;
		$table = self::table_name();

		$data  = array_merge( array( 'status' => $status ), $extra );
		$where = array( 'cart_key' => $cart_key );
		if ( null !== $expected_status ) {
			$where['status'] = $expected_status;
		}
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- custom table, no core API available
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.NoCaching -- transient cart data, caching not beneficial
		return (int) $wpdb->update( $table, $data, $where );
	}

	/**
	 * Atomically claim a tracking cart for sending (tracking -> pending_send).
	 * Only one of two overlapping cron runs can win the claim.
	 */
	public static function claim_for_send( $cart_key ) {
		return 0 < self::mark_status( $cart_key, 'pending_send', array(), 'tracking' );
	}

	/**
	 * A claimed cart failed transiently: hand it back to "tracking" so the next
	 * sweep retries it, until MAX_SEND_ATTEMPTS failures, then send_failed.
	 * Returns true when the cart will be retried.
	 */
	public static function release_for_retry( $cart_row ) {
		$attempts = ( isset( $cart_row->send_attempts ) ? (int) $cart_row->send_attempts : 0 ) + 1;

		if ( $attempts >= self::MAX_SEND_ATTEMPTS ) {
			self::mark_status(
				$cart_row->cart_key,
				'send_failed',
				array(
					'sent_at'       => current_time( 'mysql' ),
					'send_attempts' => $attempts,
				),
				'pending_send'
			);
			return false;
		}

		self::mark_status( $cart_row->cart_key, 'tracking', array( 'send_attempts' => $attempts ), 'pending_send' );
		return true;
	}

	/**
	 * The shopper emptied the cart: drop the still-tracking snapshot so it is
	 * never messaged. Sent / recovered / opted-out history is kept, and a row
	 * claimed by a running cron sweep (pending_send) is left to it.
	 */
	public static function delete_tracking_cart( $cart_key ) {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- custom table, no core API available
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.NoCaching -- transient cart data, caching not beneficial
		return $wpdb->delete(
			self::table_name(),
			array(
				'cart_key' => $cart_key,
				'status'   => 'tracking',
			),
			array( '%s', '%s' )
		);
	}

	/**
	 * "$seconds ago" as a DATETIME string in the site's local time.
	 *
	 * last_activity is stored with current_time( 'mysql' ), i.e. local time
	 * (UTC + gmt_offset), so the offset is ADDED to the UTC timestamp.
	 */
	public static function local_cutoff( $seconds ) {
		$offset = (int) round( (float) get_option( 'gmt_offset' ) * HOUR_IN_SECONDS );
		return gmdate( 'Y-m-d H:i:s', time() + $offset - (int) $seconds );
	}

	public static function get_by_token( $token ) {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- custom table, no core API available
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.NoCaching -- transient cart data, caching not beneficial
		return $wpdb->get_row(
			$wpdb->prepare(
				"SELECT * FROM {$wpdb->prefix}cartrenew_carts WHERE restore_token = %s LIMIT 1",
				$token
			)
		);
	}

	/**
	 * Rows created before restore links existed have no token yet.
	 */
	public static function ensure_token( $cart_row ) {
		global $wpdb;

		if ( ! empty( $cart_row->restore_token ) ) {
			return $cart_row->restore_token;
		}

		$token = wp_generate_password( 32, false );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- custom table, no core API available
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.NoCaching -- transient cart data, caching not beneficial
		$wpdb->update( self::table_name(), array( 'restore_token' => $token ), array( 'id' => $cart_row->id ) );
		return $token;
	}

	/**
	 * Carts eligible for the abandonment webhook:
	 * has phone + consent, still "tracking", inactive for >= $minutes.
	 */
	public static function get_abandoned_carts( $minutes = 20, $limit = 50 ) {
		global $wpdb;

		$cutoff = self::local_cutoff( $minutes * 60 );

		// Don't message very old carts (e.g. after a paused period or an outage).
		$oldest = self::local_cutoff( 2 * DAY_IN_SECONDS );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- custom table, no core API available
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.NoCaching -- transient cart data, caching not beneficial
		return $wpdb->get_results(
			$wpdb->prepare(
				"SELECT * FROM {$wpdb->prefix}cartrenew_carts
				 WHERE status = %s
				 AND consent = %d
				 AND phone_number IS NOT NULL AND phone_number != %s
				 AND last_activity <= %s
				 AND last_activity >= %s
				 ORDER BY last_activity ASC
				 LIMIT %d",
				'tracking',
				1,
				'',
				$cutoff,
				$oldest,
				$limit
			)
		);
	}
}
