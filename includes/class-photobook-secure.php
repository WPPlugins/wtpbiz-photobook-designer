<?php
/**
 * Secure connection with the Photobook server.
 *
 * Connect flow:
 *  1. Admin clicks Connect → the plugin opens a 15-minute "connecting" window, mints a one-time
 *     state token, and opens {app}/auth/register?shop_id=…&website=…&state=… in a new tab.
 *  2. The owner registers / logs in on Photobook, which links this store (by shop name + website)
 *     and creates two secret keys for it: a Photobook key and a webhook secret.
 *  3. Photobook pushes the keys straight to this store:
 *     POST {store}/wp-json/photobook/v1/keys { photobook_key, webhook_secret, shop_name, state }.
 *     The plugin accepts the push only while the connecting window is open, the store is not already
 *     connected, and the returned state token matches the one it issued — then stores the keys
 *     encrypted and shows "Connected". The state token stops an attacker racing the open window.
 *  4. From then on every call to Photobook carries x-store-url + Authorization: Bearer <photobook key>,
 *     and every order is signed with the webhook secret.
 *
 * Nothing to configure: this is the only way to connect.
 *
 * @package Photobook
 */

defined( 'ABSPATH' ) || exit;

class Photobook_Secure {

	const OPTION         = 'photobook_secure';      // Encrypted keys.
	const CONNECT        = 'photobook_connecting';  // Transient: the connecting window is open.
	const CONNECT_TTL    = 900;                     // 15 minutes to finish registering.
	const REST_NAMESPACE = 'photobook/v1';

	public function __construct() {
		add_action( 'rest_api_init', array( $this, 'register_routes' ) );
	}

	/**
	 * This store's address, as Photobook identifies it (no trailing slash).
	 */
	public static function store_url() {
		return untrailingslashit( home_url() );
	}

	/* ---------------------------------------------------------------------
	 * Encrypted storage (sodium secretbox, key derived from this site's salts in wp-config.php)
	 * ------------------------------------------------------------------- */

	private static function crypto_key() {
		return sodium_crypto_generichash( wp_salt( 'auth' ) . '|photobook', '', SODIUM_CRYPTO_SECRETBOX_KEYBYTES );
	}

	public static function encrypt( $plain ) {
		$nonce = random_bytes( SODIUM_CRYPTO_SECRETBOX_NONCEBYTES );
		return base64_encode( $nonce . sodium_crypto_secretbox( (string) $plain, $nonce, self::crypto_key() ) ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions
	}

	public static function decrypt( $stored ) {
		$raw = base64_decode( (string) $stored, true ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions
		if ( false === $raw || strlen( $raw ) <= SODIUM_CRYPTO_SECRETBOX_NONCEBYTES ) {
			return '';
		}
		$nonce = substr( $raw, 0, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES );
		$plain = sodium_crypto_secretbox_open( substr( $raw, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES ), $nonce, self::crypto_key() );
		return false === $plain ? '' : $plain;
	}

	private static function stored() {
		$data = get_option( self::OPTION, array() );
		return is_array( $data ) ? $data : array();
	}

	/**
	 * Photobook key (plugin → Photobook calls). '' when not connected securely.
	 */
	public static function photobook_key() {
		$data = self::stored();
		return ! empty( $data['photobook_key'] ) ? self::decrypt( $data['photobook_key'] ) : '';
	}

	/**
	 * Webhook secret as pushed by Photobook (kept for reference; order signing uses signing_secret()).
	 */
	public static function webhook_secret() {
		$data = self::stored();
		return ! empty( $data['webhook_secret'] ) ? self::decrypt( $data['webhook_secret'] ) : '';
	}

	/**
	 * Secret used to sign orders (HMAC-SHA256).
	 *
	 * Photobook uses a single key: the raw key it stores as shop.key and sends to this store
	 * as the Photobook key "pbk_<raw>". The order signature is verified against that raw value,
	 * so we sign with the Photobook key minus its "pbk_" prefix.
	 */
	public static function signing_secret() {
		$key = self::photobook_key();
		return 0 === strpos( $key, 'pbk_' ) ? substr( $key, 4 ) : $key;
	}

	/**
	 * Last 4 characters of the Photobook key, for display only.
	 */
	public static function key_hint() {
		$data = self::stored();
		return (string) ( $data['key_last4'] ?? '' );
	}

	public static function has_key() {
		return '' !== self::photobook_key();
	}

	private static function save_keys( $photobook_key, $webhook_secret ) {
		update_option(
			self::OPTION,
			array(
				'photobook_key'  => self::encrypt( $photobook_key ),
				'webhook_secret' => '' !== $webhook_secret ? self::encrypt( $webhook_secret ) : '',
				'key_last4'      => substr( $photobook_key, -4 ),
				'store_url'      => self::store_url(),
				'saved_at'       => time(),
			),
			false // Not autoloaded.
		);
	}

	public static function clear_keys() {
		delete_option( self::OPTION );
		delete_transient( self::CONNECT );
	}

	/**
	 * Headers that identify and authenticate this store on every call to Photobook.
	 * Empty when there is no key yet (legacy connection).
	 */
	public static function auth_headers() {
		$key = self::photobook_key();
		if ( '' === $key ) {
			return array();
		}
		return array(
			'x-store-url'   => self::store_url(),
			'Authorization' => 'Bearer ' . $key,
		);
	}

	/* ---------------------------------------------------------------------
	 * Connect: open the register page; Photobook pushes the keys back
	 * ------------------------------------------------------------------- */

	/**
	 * Start connecting: open the 15-minute connecting window and return the register page URL
	 * (opened in a new tab). Photobook pushes the keys back while this window is open.
	 */
	public static function start_connect() {
		// One-time token: generated here, handed to Photobook through the register URL, and required
		// back with the keys. Only the backend that received it can complete the connection, so an
		// attacker cannot race the open window and push their own keys.
		$state = bin2hex( random_bytes( 32 ) );

		set_transient(
			self::CONNECT,
			array(
				'user_id' => get_current_user_id(),
				'created' => time(),
				'state'   => $state,
			),
			self::CONNECT_TTL
		);

		return add_query_arg(
			array(
				'shop_id' => rawurlencode( Photobook_Connection::shop_id() ), // Existing param (base64 shop name).
				'website' => rawurlencode( self::store_url() ),               // Store URL (where Photobook pushes the keys).
				'state'   => rawurlencode( $state ),                          // One-time token echoed back with the keys.
			),
			Photobook_Connection::app_url() . '/auth/register'
		);
	}

	/**
	 * Is the connecting window open (admin clicked Connect in the last 15 minutes)?
	 */
	public static function connecting() {
		return is_array( get_transient( self::CONNECT ) );
	}

	public function register_routes() {
		register_rest_route(
			self::REST_NAMESPACE,
			'/keys',
			array(
				'methods'             => 'POST',
				'callback'            => array( $this, 'rest_receive_keys' ),
				'permission_callback' => '__return_true', // Public; guarded by the connecting window + one-time state token (see rest_receive_keys).
				'args'                => array(
					'photobook_key'  => array( 'type' => 'string', 'required' => true ),
					'webhook_secret' => array( 'type' => 'string', 'required' => false ),
					'shop_name'      => array( 'type' => 'string', 'required' => false ),
					'state'          => array( 'type' => 'string', 'required' => true ),
				),
			)
		);
	}

	/**
	 * POST /wp-json/photobook/v1/keys — Photobook pushes this store's keys after registration.
	 *
	 * Accepted only when (a) the connecting window is open (admin clicked Connect in the last 15 min)
	 * and (b) the store is not already connected — so an established store can never be overwritten.
	 *
	 * @param WP_REST_Request $request Request.
	 */
	public function rest_receive_keys( $request ) {
		if ( self::has_key() ) {
			return new WP_REST_Response( array( 'success' => false, 'message' => 'Already connected' ), 409 );
		}

		$window = get_transient( self::CONNECT );
		if ( ! is_array( $window ) ) {
			return new WP_REST_Response( array( 'success' => false, 'message' => 'Connect was not started on this store' ), 403 );
		}

		// The push must carry back the one-time token issued in start_connect(). Only the backend that
		// received it from the register URL can know it, so this blocks an attacker racing the window.
		$sent_state = (string) $request->get_param( 'state' );
		if ( empty( $window['state'] ) || ! hash_equals( (string) $window['state'], $sent_state ) ) {
			return new WP_REST_Response( array( 'success' => false, 'message' => 'Invalid or missing state token' ), 403 );
		}

		$key    = (string) $request->get_param( 'photobook_key' );
		$secret = (string) $request->get_param( 'webhook_secret' );

		if ( strlen( $key ) < 32 ) {
			return new WP_REST_Response( array( 'success' => false, 'message' => 'Invalid key' ), 400 );
		}

		self::save_keys( $key, $secret );

		$shop_name = sanitize_text_field( (string) $request->get_param( 'shop_name' ) );
		Photobook_Connection::save( $shop_name );

		delete_transient( self::CONNECT ); // Window closes once the keys are received.

		return new WP_REST_Response( array( 'success' => true ), 200 );
	}

	/**
	 * Disconnect: forget the keys locally (no server call — no new endpoint needed).
	 * The Photobook server can revoke the key on its side whenever it needs to.
	 */
	public static function disconnect() {
		self::clear_keys();
	}
}
