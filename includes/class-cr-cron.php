<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Runs every 5 minutes (registered in the main plugin file). Finds carts
 * that have gone quiet past the configured wait time, with phone + consent
 * present, and hands each one to CartRenew_WC_API. Each cart is claimed
 * atomically (tracking -> pending_send) before sending, so overlapping runs
 * never send the same cart twice. It then ends as 'sent' or 'send_failed';
 * transient failures (network, 408/425/429/5xx) return it to 'tracking' for
 * a later sweep, up to CartRenew_WC_DB::MAX_SEND_ATTEMPTS times.
 */
class CartRenew_WC_Cron {

	public static function init() {
		add_action( 'cartrenew_wc_check_abandoned', array( __CLASS__, 'run' ) );
	}

	public static function run() {
		$settings = CartRenew_WC_Settings::get_settings();
		if ( empty( $settings['enabled'] ) ) {
			return;
		}

		// Not connected yet: leave carts in "tracking" so they are sent once the
		// merchant saves their Store ID + API key (instead of burning them as failed).
		if ( empty( $settings['store_id'] ) || empty( $settings['api_key'] ) ) {
			return;
		}

		// Free message limit already hit: stop calling the API until it is lifted
		// (the flag expires on its own, so sending resumes after an upgrade).
		if ( get_transient( CartRenew_WC_Settings::LIMIT_FLAG ) ) {
			return;
		}

		$minutes = ! empty( $settings['abandon_minutes'] ) ? absint( $settings['abandon_minutes'] ) : 20;
		$carts   = CartRenew_WC_DB::get_abandoned_carts( $minutes );

		foreach ( $carts as $cart ) {
			// Another run (or an order / emptied cart) got there first.
			if ( ! CartRenew_WC_DB::claim_for_send( $cart->cart_key ) ) {
				continue;
			}

			$result = CartRenew_WC_API::send_abandoned_cart( $cart );

			if ( is_wp_error( $result ) && 'cartrenew_trial_limit' === $result->get_error_code() ) {
				// Give this cart back (the rest are untouched); only pause sending.
				CartRenew_WC_DB::mark_status( $cart->cart_key, 'tracking', array(), 'pending_send' );
				set_transient( CartRenew_WC_Settings::LIMIT_FLAG, 1, 6 * HOUR_IN_SECONDS );
				break;
			}

			if ( is_wp_error( $result ) ) {
				// Timeouts, 429 and 5xx go back to the queue (with a cap); the rest are final.
				$retrying = false;
				if ( CartRenew_WC_API::is_retryable_error( $result ) ) {
					$retrying = CartRenew_WC_DB::release_for_retry( $cart );
				} else {
					CartRenew_WC_DB::mark_status(
						$cart->cart_key,
						'send_failed',
						array( 'sent_at' => current_time( 'mysql' ) ),
						'pending_send'
					);
				}
				// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- intentional debug trail during dev.
				error_log( 'CartRenew WC send failed for cart ' . $cart->cart_key . ( $retrying ? ' (will retry)' : '' ) . ': ' . $result->get_error_message() );
				continue;
			}

			CartRenew_WC_DB::mark_status(
				$cart->cart_key,
				'sent',
				array( 'sent_at' => current_time( 'mysql' ) ),
				'pending_send'
			);
		}
	}
}
