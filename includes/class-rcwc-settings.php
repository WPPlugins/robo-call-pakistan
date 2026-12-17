<?php
/**
 * Options storage. The API key and webhook secret are stored encrypted with this site's WordPress salts.
 *
 * @package RoboCallWooCommerce
 */

defined( 'ABSPATH' ) || exit;

class RCWC_Settings {

	const CONNECTION = 'rcwc_connection';
	const RULES      = 'rcwc_rules';
	const OPTIONS    = 'rcwc_settings';

	/** Default store options. */
	public static function defaults() {
		return array(
			'intel'     => array(
				'enabled'         => true,
				'ai_mode'         => 'flagged', // off | flagged | all
				'duplicate_hours' => 24,
				'hold_high_risk'  => false,
				'cod_high_value'  => 25000,
				'history_check'   => true,
			),
			'checkouts' => array(
				'enabled'         => false,
				'abandon_minutes' => 30,
				'auto_recover'    => false,
				'channel'         => 'sms',
				'voice_id'        => 0,
				'mask'            => '',
				'body'            => '',
			),
			'otp'       => array(
				'mode'        => 'off', // off | cod | all
				'sender'      => '',
				'template_id' => 0,
				'length'      => 6,
				'expires'     => 5,
			),
			'tracking'  => array(
				'number_meta_key'  => '',
				'url_meta_key'     => '',
				'courier_meta_key' => '',
				'url_pattern'      => '',
			),
			'store_name' => '',
			'test_phone' => '',
			'onboarded'  => false,
		);
	}

	public static function get() {
		$saved = get_option( self::OPTIONS, array() );
		$d     = self::defaults();
		$out   = array_replace_recursive( $d, is_array( $saved ) ? $saved : array() );
		return $out;
	}

	public static function update( array $values ) {
		update_option( self::OPTIONS, array_replace_recursive( self::get(), $values ), false );
	}

	// ------------------------------------------------------------------ connection

	public static function connection() {
		$c = get_option( self::CONNECTION, array() );
		return is_array( $c ) ? $c : array();
	}

	public static function is_connected() {
		$c = self::connection();
		return ! empty( $c['api_key'] );
	}

	public static function api_key() {
		$c = self::connection();
		return empty( $c['api_key'] ) ? '' : self::decrypt( $c['api_key'] );
	}

	public static function webhook_secret() {
		$c = self::connection();
		return empty( $c['webhook_secret'] ) ? '' : self::decrypt( $c['webhook_secret'] );
	}

	public static function save_connection( array $data ) {
		$c = self::connection();
		foreach ( array( 'api_key', 'webhook_secret' ) as $secret ) {
			if ( array_key_exists( $secret, $data ) ) {
				$data[ $secret ] = '' === $data[ $secret ] ? '' : self::encrypt( $data[ $secret ] );
			}
		}
		update_option( self::CONNECTION, array_merge( $c, $data ), false );
	}

	public static function clear_connection() {
		delete_option( self::CONNECTION );
		delete_transient( 'rcwc_bootstrap' );
	}

	/** Masked key for display: rs_live_abcd…wxyz */
	public static function masked_key() {
		$k = self::api_key();
		return $k ? substr( $k, 0, 12 ) . '…' . substr( $k, -4 ) : '';
	}

	// ------------------------------------------------------------------ automation rules

	public static function rules() {
		$r = get_option( self::RULES, array() );
		return is_array( $r ) ? array_values( $r ) : array();
	}

	public static function save_rules( array $rules ) {
		update_option( self::RULES, array_values( $rules ), false );
	}

	// ------------------------------------------------------------------ crypto

	private static function key() {
		$material = ( defined( 'AUTH_KEY' ) ? AUTH_KEY : '' ) . ( defined( 'SECURE_AUTH_SALT' ) ? SECURE_AUTH_SALT : '' ) . 'rcwc';
		return hash( 'sha256', $material, true );
	}

	public static function encrypt( $plain ) {
		if ( ! function_exists( 'openssl_encrypt' ) ) {
			return 'b64:' . base64_encode( $plain ); // phpcs:ignore -- fallback only when OpenSSL is missing
		}
		$iv  = random_bytes( 16 );
		$enc = openssl_encrypt( $plain, 'aes-256-cbc', self::key(), OPENSSL_RAW_DATA, $iv );
		$mac = hash_hmac( 'sha256', $iv . $enc, self::key(), true );
		return 'v1:' . base64_encode( $iv . $mac . $enc );
	}

	public static function decrypt( $stored ) {
		if ( 0 === strpos( $stored, 'b64:' ) ) {
			return (string) base64_decode( substr( $stored, 4 ) ); // phpcs:ignore
		}
		if ( 0 !== strpos( $stored, 'v1:' ) ) {
			return '';
		}
		$raw = base64_decode( substr( $stored, 3 ) ); // phpcs:ignore
		if ( strlen( $raw ) < 49 ) {
			return '';
		}
		$iv  = substr( $raw, 0, 16 );
		$mac = substr( $raw, 16, 32 );
		$enc = substr( $raw, 48 );
		if ( ! hash_equals( hash_hmac( 'sha256', $iv . $enc, self::key(), true ), $mac ) ) {
			return ''; // salts changed: the user reconnects
		}
		$plain = openssl_decrypt( $enc, 'aes-256-cbc', self::key(), OPENSSL_RAW_DATA, $iv );
		return false === $plain ? '' : $plain;
	}
}
