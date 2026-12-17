<?php
/**
 * Robo Call Pakistan Platform API client (https://platform.robocall.pk/api/v1). Server-side only; the key is sent
 * as a Bearer header, never in a URL.
 *
 * @package RoboCallWooCommerce
 */

defined( 'ABSPATH' ) || exit;

class RCWC_API {

	public static function base() {
		return rtrim( RCWC_PLATFORM_URL, '/' ) . '/api/v1';
	}

	/**
	 * @return array{ok:bool,status:int,data:mixed,error:string,code:string}
	 */
	public static function request( $method, $path, $body = null, $idempotency_key = null, $key = null ) {
		$key = null === $key ? RCWC_Settings::api_key() : $key;
		$headers = array(
			'Accept'       => 'application/json',
			'Content-Type' => 'application/json',
			'User-Agent'   => 'RoboCallWooCommerce/' . RCWC_VERSION . '; ' . home_url(),
		);
		if ( $key ) {
			$headers['Authorization'] = 'Bearer ' . $key;
		}
		if ( $idempotency_key ) {
			$headers['Idempotency-Key'] = substr( preg_replace( '/[^\x21-\x7E]/', '', $idempotency_key ), 0, 191 );
		}
		$args = array(
			'method'  => $method,
			'headers' => $headers,
			'timeout' => 25,
		);
		if ( null !== $body ) {
			$args['body'] = wp_json_encode( $body );
		}
		$res = wp_remote_request( self::base() . $path, $args );
		if ( is_wp_error( $res ) ) {
			return array( 'ok' => false, 'status' => 0, 'data' => null, 'error' => $res->get_error_message(), 'code' => 'network' );
		}
		$status = (int) wp_remote_retrieve_response_code( $res );
		$json   = json_decode( wp_remote_retrieve_body( $res ), true );
		$ok     = $status >= 200 && $status < 300;
		$error  = '';
		$code   = '';
		if ( ! $ok ) {
			$error = isset( $json['error']['message'] ) ? $json['error']['message'] : ( isset( $json['message'] ) ? $json['message'] : 'HTTP ' . $status );
			$code  = isset( $json['error']['code'] ) ? $json['error']['code'] : ( isset( $json['code'] ) ? (string) $json['code'] : 'http_' . $status );
			if ( isset( $json['errors'] ) && is_array( $json['errors'] ) ) {
				$first = reset( $json['errors'] );
				$error = is_array( $first ) ? $first[0] : $error;
			}
			if ( 401 === $status && in_array( $code, array( 'unauthenticated', 'key_inactive' ), true ) ) {
				update_option( 'rcwc_auth_failed', time(), false ); // shown as a reconnect notice
			}
		}
		return array(
			'ok'     => $ok,
			'status' => $status,
			'data'   => ( $ok && is_array( $json ) && array_key_exists( 'data', $json ) ) ? $json['data'] : $json,
			'error'  => $error,
			'code'   => $code,
		);
	}

	public static function get( $path ) {
		return self::request( 'GET', $path );
	}

	public static function post( $path, $body, $idempotency_key = null ) {
		return self::request( 'POST', $path, $body, $idempotency_key );
	}

	/** Voices, senders, templates, balances (cached 5 minutes). */
	public static function bootstrap( $force = false ) {
		if ( ! RCWC_Settings::is_connected() ) {
			return null;
		}
		$cached = get_transient( 'rcwc_bootstrap' );
		if ( ! $force && is_array( $cached ) ) {
			return $cached;
		}
		$r = self::get( '/integration/bootstrap' );
		if ( ! $r['ok'] ) {
			return is_array( $cached ) ? $cached : null;
		}
		delete_option( 'rcwc_auth_failed' );
		set_transient( 'rcwc_bootstrap', $r['data'], 5 * MINUTE_IN_SECONDS );
		return $r['data'];
	}
}
