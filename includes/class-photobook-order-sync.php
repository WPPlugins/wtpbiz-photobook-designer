<?php
/**
 * Order sync: send orders that contain a personalised design (Project) to the Photobook admin.
 *
 * POST {app}/api/project/order
 *   x-shop-id:               shop name
 *   x-store-url:             store URL        ) identify + authenticate the store
 *   Authorization: Bearer …  Photobook key   )
 *   X-WC-Webhook-Signature:  base64(HMAC-SHA256(raw body, Photobook key without "pbk_"))  — seals the order
 *   X-WC-Webhook-Source:     store URL
 *
 * Sent in the background (WooCommerce Action Scheduler) so checkout is never slowed down,
 * retried on failure, and every result is written as an order note.
 *
 * @package Photobook
 */

defined( 'ABSPATH' ) || exit;

class Photobook_Order_Sync {

	const HOOK         = 'photobook_sync_order';
	const GROUP        = 'photobook';
	const MAX_ATTEMPTS = 5;

	const META_STATUS   = '_photobook_sync_status'; // pending | sent | failed.
	const META_ATTEMPTS = '_photobook_sync_attempts';
	const META_ERROR    = '_photobook_sync_error';
	const META_SENT_AT  = '_photobook_synced_at';

	public function __construct() {
		foreach ( self::trigger_statuses() as $status ) {
			add_action( 'woocommerce_order_status_' . $status, array( $this, 'queue' ), 20 );
		}
		add_action( self::HOOK, array( $this, 'process' ) );

		// Admin: Order actions → "Send order to Photobook".
		add_filter( 'woocommerce_order_actions', array( $this, 'add_order_action' ), 10, 2 );
		add_action( 'woocommerce_order_action_photobook_send_order', array( $this, 'manual_send' ) );
	}

	/**
	 * Order statuses that mean "placed successfully" (paid, or Cash on delivery).
	 * Bank transfer / cheque orders (on-hold) are sent once they are marked Processing.
	 */
	private static function trigger_statuses() {
		return (array) apply_filters( 'photobook_sync_order_statuses', array( 'processing', 'completed' ) );
	}

	/**
	 * Does the order contain at least one personalised item?
	 *
	 * @param WC_Order $order Order.
	 */
	public static function has_projects( $order ) {
		foreach ( $order->get_items() as $item ) {
			if ( '' !== (string) $item->get_meta( Photobook_Cart::ORDER_META_KEY ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Queue the order for sending (once).
	 *
	 * @param int $order_id Order ID.
	 */
	public function queue( $order_id ) {
		$order = wc_get_order( $order_id );
		if ( ! $order || ! self::has_projects( $order ) ) {
			return;
		}

		$status = $order->get_meta( self::META_STATUS );
		if ( 'sent' === $status || 'failed' === $status ) {
			return; // Already handled ("failed" can be retried from the order screen).
		}
		if ( function_exists( 'as_has_scheduled_action' ) && as_has_scheduled_action( self::HOOK, array( $order_id ), self::GROUP ) ) {
			return;
		}

		$order->update_meta_data( self::META_STATUS, 'pending' );
		$order->save_meta_data();

		if ( function_exists( 'as_enqueue_async_action' ) ) {
			as_enqueue_async_action( self::HOOK, array( $order_id ), self::GROUP );
		} else {
			$this->process( $order_id );
		}
	}

	/**
	 * Send the order (runs in the background).
	 *
	 * @param int  $order_id Order ID.
	 * @param bool $force    Send again even if already sent (manual action).
	 */
	public function process( $order_id, $force = false ) {
		$order = wc_get_order( $order_id );
		if ( ! $order || ! self::has_projects( $order ) ) {
			return;
		}
		if ( ! $force && 'sent' === $order->get_meta( self::META_STATUS ) ) {
			return;
		}

		if ( ! Photobook_Connection::is_connected() ) {
			$this->mark_failed( $order, __( 'Store is not connected to Photobook.', 'wtpbiz-photobook-designer' ) );
			return;
		}

		$result = self::send( $order );

		if ( true === $result ) {
			$order->update_meta_data( self::META_STATUS, 'sent' );
			$order->update_meta_data( self::META_SENT_AT, time() );
			$order->delete_meta_data( self::META_ERROR );
			$order->delete_meta_data( self::META_ATTEMPTS );
			$order->save_meta_data();
			$order->add_order_note( __( 'Order sent to Photobook.', 'wtpbiz-photobook-designer' ) );
			return;
		}

		$attempts = (int) $order->get_meta( self::META_ATTEMPTS ) + 1;
		$order->update_meta_data( self::META_ATTEMPTS, $attempts );

		if ( ! $force && $attempts < self::MAX_ATTEMPTS && function_exists( 'as_schedule_single_action' ) ) {
			// Retry after 5, 10, 20, 40 minutes.
			$delay = 5 * MINUTE_IN_SECONDS * ( 2 ** ( $attempts - 1 ) );
			$order->update_meta_data( self::META_STATUS, 'pending' );
			$order->update_meta_data( self::META_ERROR, $result->get_error_message() );
			$order->save_meta_data();
			as_schedule_single_action( time() + $delay, self::HOOK, array( $order_id ), self::GROUP );
			$order->add_order_note(
				sprintf(
					/* translators: 1: error message, 2: minutes */
					__( 'Could not send order to Photobook: %1$s — retrying in %2$d minutes.', 'wtpbiz-photobook-designer' ),
					$result->get_error_message(),
					$delay / MINUTE_IN_SECONDS
				)
			);
			return;
		}
		$this->mark_failed( $order, $result->get_error_message() );
	}

	private function mark_failed( $order, $message ) {
		$order->update_meta_data( self::META_STATUS, 'failed' );
		$order->update_meta_data( self::META_ERROR, $message );
		$order->save_meta_data();
		$order->add_order_note(
			sprintf(
				/* translators: %s: error message */
				__( 'Could not send order to Photobook: %s. Use Order actions → "Send order to Photobook" to try again.', 'wtpbiz-photobook-designer' ),
				$message
			)
		);
	}

	/**
	 * POST the order to the Photobook admin.
	 *
	 * @param WC_Order $order Order.
	 * @return true|WP_Error
	 */
	public static function send( $order ) {
		$url      = Photobook_Connection::app_url() . '/api/project/order';
		$shop     = Photobook_Connection::shop_name();
		$json     = wp_json_encode( self::build_payload( $order ), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES );
		$headers  = array(
			'Content-Type' => 'application/json',
			'Accept'       => 'application/json',
			'x-shop-id'    => $shop,
		);
		$headers += Photobook_Secure::auth_headers(); // x-store-url + Bearer Photobook key.

		// Seal the order (flow Step 3): HMAC-SHA256 of the exact raw body with the Photobook key
		// (the single key, raw — without its "pbk_" prefix — which is what Photobook verifies against).
		// Photobook rejects any order whose signature does not match, so fake orders are refused.
		$secret = Photobook_Secure::signing_secret();
		if ( '' !== $secret ) {
			$headers['X-WC-Webhook-Signature'] = base64_encode( hash_hmac( 'sha256', $json, $secret, true ) ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions
			$headers['X-WC-Webhook-Source']    = Photobook_Secure::store_url();
		}

		$response = wp_remote_post(
			$url,
			array(
				'timeout' => 20,
				'headers' => $headers,
				'body'    => $json,
			)
		);

		if ( is_wp_error( $response ) ) {
			return $response;
		}

		$code     = (int) wp_remote_retrieve_response_code( $response );
		$raw_body = wp_remote_retrieve_body( $response );
		$body     = json_decode( $raw_body, true );

		if ( $code >= 200 && $code < 300 && ( ! is_array( $body ) || ! isset( $body['success'] ) || $body['success'] ) ) {
			return true;
		}

		$message = is_array( $body ) && ! empty( $body['message'] ) ? sanitize_text_field( $body['message'] ) : wp_remote_retrieve_response_message( $response );
		return new WP_Error( 'photobook_order_sync', sprintf( 'HTTP %d %s', $code, $message ) );
	}

	/**
	 * Order data in the format the Photobook admin expects.
	 *
	 * @param WC_Order $order Order.
	 * @return array
	 */
	public static function build_payload( $order ) {
		$created   = $order->get_date_created();
		$incl_tax  = wc_prices_include_tax();
		$decimals  = wc_get_price_decimals();
		$line_items = array();

		foreach ( $order->get_items() as $item ) {
			/** @var WC_Order_Item_Product $item */
			$product    = $item->get_product();
			$project_id = (string) $item->get_meta( Photobook_Cart::ORDER_META_KEY );
			$properties = array();

			if ( '' !== $project_id ) {
				$properties[] = array(
					'name'  => 'Project',
					'value' => $project_id,
				);
			}

			$line_items[] = array(
				'id'         => $item->get_id(),
				'product_id' => $item->get_product_id(),
				'variant_id' => $item->get_variation_id() ? $item->get_variation_id() : $item->get_product_id(),
				'title'      => $item->get_name(),
				'sku'        => $product ? $product->get_sku() : '',
				'quantity'   => $item->get_quantity(),
				'price'      => wc_format_decimal( $order->get_item_subtotal( $item, $incl_tax, false ), $decimals ),
				'properties' => $properties,
			);
		}

		$shipping_lines = array();
		foreach ( $order->get_shipping_methods() as $shipping ) {
			$shipping_lines[] = array(
				'id'    => $shipping->get_id(),
				'title' => $shipping->get_name(),
				'code'  => $shipping->get_method_id(),
				'price' => wc_format_decimal( $shipping->get_total(), $decimals ),
			);
		}

		$billing  = self::address( $order, 'billing' );
		$shipping = $order->has_shipping_address() ? self::address( $order, 'shipping' ) : $billing;

		$payload = array(
			'id'               => $order->get_id(),
			'order_number'     => (string) $order->get_order_number(),
			'name'             => '#' . $order->get_order_number(),
			'email'            => $order->get_billing_email(),
			'currency'         => $order->get_currency(),
			'currency_symbol'  => html_entity_decode( get_woocommerce_currency_symbol( $order->get_currency() ), ENT_QUOTES, 'UTF-8' ),
			'language'         => Photobook_Connection::language( get_locale() ), // Site language, e.g. "en" (same as skuData.lang in the editor link).
			'locale'           => get_locale(),                 // Full site locale, e.g. "en_US", "hi_IN".
			'created_at'       => $created ? $created->date( 'c' ) : gmdate( 'c' ),
			'total_price'      => wc_format_decimal( $order->get_total(), $decimals ),
			'subtotal_price'   => wc_format_decimal( $order->get_subtotal(), $decimals ),
			'total_tax'        => wc_format_decimal( $order->get_total_tax(), $decimals ),
			'line_items'       => $line_items,
			'billing_address'  => $billing,
			'shipping_address' => $shipping,
			'shipping_lines'   => $shipping_lines,
		);

		return apply_filters( 'photobook_order_payload', $payload, $order );
	}

	/**
	 * @param WC_Order $order Order.
	 * @param string   $type  billing|shipping.
	 */
	private static function address( $order, $type ) {
		$get = static function ( $field ) use ( $order, $type ) {
			$method = "get_{$type}_{$field}";
			return method_exists( $order, $method ) ? (string) $order->$method() : '';
		};

		$country_code  = $get( 'country' );
		$province_code = $get( 'state' );
		$countries     = WC()->countries;
		$states        = $country_code ? (array) $countries->get_states( $country_code ) : array();

		$phone = $get( 'phone' );
		if ( '' === $phone && 'shipping' === $type ) {
			$phone = $order->get_billing_phone();
		}

		return array(
			'first_name'    => $get( 'first_name' ),
			'last_name'     => $get( 'last_name' ),
			'name'          => trim( $get( 'first_name' ) . ' ' . $get( 'last_name' ) ),
			'company'       => $get( 'company' ),
			'phone'         => $phone,
			'address1'      => $get( 'address_1' ),
			'address2'      => $get( 'address_2' ),
			'city'          => $get( 'city' ),
			'province'      => isset( $states[ $province_code ] ) ? html_entity_decode( $states[ $province_code ], ENT_QUOTES, 'UTF-8' ) : $province_code,
			'province_code' => $province_code,
			'country'       => $country_code ? html_entity_decode( $countries->countries[ $country_code ] ?? $country_code, ENT_QUOTES, 'UTF-8' ) : '',
			'country_code'  => $country_code,
			'zip'           => $get( 'postcode' ),
		);
	}

	/**
	 * @param array    $actions Order actions.
	 * @param WC_Order $order   Order.
	 */
	public function add_order_action( $actions, $order = null ) {
		if ( $order instanceof WC_Order && self::has_projects( $order ) ) {
			$actions['photobook_send_order'] = __( 'Send order to Photobook', 'wtpbiz-photobook-designer' );
		}
		return $actions;
	}

	/**
	 * @param WC_Order $order Order.
	 */
	public function manual_send( $order ) {
		$order->delete_meta_data( self::META_ATTEMPTS );
		$order->save_meta_data();
		$this->process( $order->get_id(), true );
	}
}
