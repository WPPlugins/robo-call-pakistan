<?php
/**
 * Local activity log: every call/SMS the plugin requested, with its latest result from the platform.
 *
 * @package RoboCallWooCommerce
 */

defined( 'ABSPATH' ) || exit;

class RCWC_Log {

	public static function table() {
		global $wpdb;
		return $wpdb->prefix . 'rcwc_log';
	}

	public static function install() {
		global $wpdb;
		require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		$charset = $wpdb->get_charset_collate();
		$log     = self::table();
		$chk     = $wpdb->prefix . 'rcwc_checkouts';
		dbDelta(
			"CREATE TABLE {$log} (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			order_id bigint(20) unsigned NULL,
			channel varchar(8) NOT NULL,
			source varchar(20) NOT NULL DEFAULT 'automation',
			rule_id varchar(40) NULL,
			trigger_status varchar(60) NULL,
			phone varchar(20) NULL,
			platform_id varchar(26) NULL,
			batch_id varchar(26) NULL,
			status varchar(20) NOT NULL DEFAULT 'queued',
			dtmf varchar(4) NULL,
			dtmf_label varchar(80) NULL,
			action_taken varchar(120) NULL,
			order_status varchar(40) NULL,
			applied_status varchar(40) NULL,
			attempt tinyint(3) unsigned NULL,
			units int(10) unsigned NULL,
			error varchar(255) NULL,
			created_at datetime NOT NULL,
			updated_at datetime NOT NULL,
			PRIMARY KEY  (id),
			KEY order_id (order_id),
			KEY platform_id (platform_id),
			KEY status (status),
			KEY created_at (created_at)
			) {$charset};"
		);
		dbDelta(
			"CREATE TABLE {$chk} (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			session_key varchar(64) NOT NULL,
			phone varchar(20) NULL,
			email varchar(190) NULL,
			name varchar(120) NULL,
			city varchar(80) NULL,
			cart_total decimal(14,2) NULL,
			items text NULL,
			status varchar(20) NOT NULL DEFAULT 'open',
			order_id bigint(20) unsigned NULL,
			contacted_at datetime NULL,
			created_at datetime NOT NULL,
			updated_at datetime NOT NULL,
			PRIMARY KEY  (id),
			UNIQUE KEY session_key (session_key),
			KEY phone (phone),
			KEY status (status)
			) {$charset};"
		);
	}

	public static function add( array $row ) {
		global $wpdb;
		$now = current_time( 'mysql', true );
		$wpdb->insert( self::table(), array_merge( array( 'created_at' => $now, 'updated_at' => $now ), $row ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		return (int) $wpdb->insert_id;
	}

	public static function update( $id, array $row ) {
		global $wpdb;
		$row['updated_at'] = current_time( 'mysql', true );
		$wpdb->update( self::table(), $row, array( 'id' => (int) $id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
	}

	public static function by_id( $id ) {
		global $wpdb;
		return $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM ' . self::table() . ' WHERE id = %d', $id ), ARRAY_A ); // phpcs:ignore
	}

	public static function by_platform_id( $platform_id ) {
		global $wpdb;
		return $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM ' . self::table() . ' WHERE platform_id = %s ORDER BY id DESC LIMIT 1', $platform_id ), ARRAY_A ); // phpcs:ignore
	}

	public static function for_order( $order_id ) {
		global $wpdb;
		return $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM ' . self::table() . ' WHERE order_id = %d ORDER BY id DESC LIMIT 50', $order_id ), ARRAY_A ); // phpcs:ignore
	}

	public static function recent( $limit = 20, $offset = 0, $channel = '' ) {
		global $wpdb;
		$where = $channel ? $wpdb->prepare( ' WHERE channel = %s', $channel ) : '';
		return $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM ' . self::table() . $where . ' ORDER BY id DESC LIMIT %d OFFSET %d', $limit, $offset ), ARRAY_A ); // phpcs:ignore
	}

	/**
	 * Filtered list for the Activity page.
	 *
	 * @param array $f channel, group (answered|no_key|not_reached|pending|failed), q (order number or phone).
	 */
	public static function search( array $f, $limit, $offset ) {
		global $wpdb;
		$w = array( '1=1' );
		if ( ! empty( $f['channel'] ) ) {
			$w[] = $wpdb->prepare( 'channel = %s', $f['channel'] );
		}
		$groups = array(
			'answered'    => "status = 'answered' AND dtmf IS NOT NULL AND dtmf <> ''",
			'no_key'      => "status = 'answered' AND (dtmf IS NULL OR dtmf = '')",
			'not_reached' => "status IN ('no_answer','busy','retrying')",
			'pending'     => "status IN ('queued','processing','ringing','submitting','pending','submitted')",
			'failed'      => "status IN ('failed','unknown','cancelled')",
		);
		if ( ! empty( $f['group'] ) && isset( $groups[ $f['group'] ] ) ) {
			$w[] = '(' . $groups[ $f['group'] ] . ')';
		}
		if ( ! empty( $f['q'] ) ) {
			$q     = trim( (string) $f['q'] );
			$phone = RCWC_Orders::normalize_phone( $q );
			$ids   = array();
			if ( ctype_digit( ltrim( $q, '#' ) ) && strlen( ltrim( $q, '#' ) ) < 10 ) {
				$ids[] = (int) ltrim( $q, '#' );
			}
			$or = array();
			if ( $ids ) {
				$or[] = 'order_id IN (' . implode( ',', array_map( 'intval', $ids ) ) . ')';
			}
			if ( $phone ) {
				$or[] = $wpdb->prepare( 'phone = %s', $phone );
			}
			$w[] = $or ? '(' . implode( ' OR ', $or ) . ')' : '1=0';
		}
		$where = implode( ' AND ', $w );
		$rows  = $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM ' . self::table() . " WHERE {$where} ORDER BY id DESC LIMIT %d OFFSET %d", $limit, $offset ), ARRAY_A ); // phpcs:ignore
		$total = (int) $wpdb->get_var( 'SELECT COUNT(*) FROM ' . self::table() . " WHERE {$where}" ); // phpcs:ignore
		return array( $rows, $total );
	}

	/**
	 * Numbers for the dashboard charts over the last $days days (site time zone). Only calls/SMS that reached the
	 * platform count; amounts come from the orders the keypresses confirmed or cancelled.
	 */
	public static function dashboard( $days ) {
		global $wpdb;
		$days   = in_array( (int) $days, array( 7, 30, 90 ), true ) ? (int) $days : 30;
		$offset = (int) round( (float) get_option( 'gmt_offset' ) * 3600 );
		$tz     = wp_timezone();
		$start  = new DateTime( 'today', $tz );
		$start->modify( '-' . ( $days - 1 ) . ' days' );
		$since  = gmdate( 'Y-m-d H:i:s', $start->getTimestamp() );
		$t      = self::table();
		$rows   = $wpdb->get_results( $wpdb->prepare( "SELECT channel, status, dtmf, action_taken, order_id, DATE(DATE_ADD(created_at, INTERVAL %d SECOND)) d, HOUR(DATE_ADD(created_at, INTERVAL %d SECOND)) h FROM {$t} WHERE platform_id IS NOT NULL AND created_at >= %s ORDER BY created_at ASC, id ASC", $offset, $offset, $since ), ARRAY_A ); // phpcs:ignore

		$daily = array();
		$cur   = clone $start;
		for ( $i = 0; $i < $days; $i++ ) {
			$daily[ $cur->format( 'Y-m-d' ) ] = array( 'date' => $cur->format( 'Y-m-d' ), 'answered' => 0, 'not_reached' => 0, 'in_progress' => 0, 'confirmed' => 0, 'cancelled' => 0, 'sms' => 0 );
			$cur->modify( '+1 day' );
		}
		$hours    = array_fill( 0, 24, array( 'placed' => 0, 'answered' => 0 ) );
		$outcomes = array( 'confirmed' => 0, 'cancelled' => 0, 'no_key' => 0, 'not_reached' => 0 );
		$orders   = array( 'confirmed' => array(), 'cancelled' => array() );
		$pending  = array( 'queued', 'processing', 'ringing', 'submitting', 'pending', 'submitted', 'retrying' );
		foreach ( $rows as $r ) {
			$d = $r['d'];
			if ( ! isset( $daily[ $d ] ) ) {
				continue;
			}
			if ( 'sms' === $r['channel'] ) {
				++$daily[ $d ]['sms'];
				continue;
			}
			$h      = (int) $r['h'];
			$action = (string) $r['action_taken'];
			if ( in_array( $r['status'], $pending, true ) ) {
				++$daily[ $d ]['in_progress'];
				continue;
			}
			if ( 'not placed' === $action ) {
				continue;
			}
			++$hours[ $h ]['placed'];
			if ( 'answered' === $r['status'] ) {
				++$daily[ $d ]['answered'];
				++$hours[ $h ]['answered'];
				if ( 0 === strpos( $action, 'confirm' ) ) {
					++$daily[ $d ]['confirmed'];
					++$outcomes['confirmed'];
					$orders['confirmed'][ (int) $r['order_id'] ] = true; // the latest decision per order wins
					unset( $orders['cancelled'][ (int) $r['order_id'] ] );
				} elseif ( 0 === strpos( $action, 'cancel' ) ) {
					++$daily[ $d ]['cancelled'];
					++$outcomes['cancelled'];
					$orders['cancelled'][ (int) $r['order_id'] ] = true;
					unset( $orders['confirmed'][ (int) $r['order_id'] ] );
				} else { // answered but no confirm/cancel decision (no key, or a key with another action)
					++$outcomes['no_key'];
				}
			} elseif ( in_array( $r['status'], array( 'no_answer', 'busy', 'failed' ), true ) ) {
				++$daily[ $d ]['not_reached'];
				++$outcomes['not_reached'];
			}
		}
		$value = array( 'confirmed' => 0.0, 'cancelled' => 0.0 );
		$order_count = array( 'confirmed' => 0, 'cancelled' => 0 );
		foreach ( $orders as $k => $ids ) {
			unset( $ids[0] );
			$order_count[ $k ] = count( $ids );
			foreach ( array_slice( array_keys( $ids ), 0, 3000 ) as $id ) {
				$o = wc_get_order( $id );
				if ( $o ) {
					$value[ $k ] += (float) $o->get_total();
				}
			}
		}
		$placed   = array_sum( wp_list_pluck( $hours, 'placed' ) );
		$answered = array_sum( wp_list_pluck( $hours, 'answered' ) );
		return array(
			'days'     => $days,
			'daily'    => array_values( $daily ),
			'hours'    => $hours,
			'outcomes' => $outcomes,
			'value'    => $value,
			'orders'   => $order_count,
			'currency' => html_entity_decode( get_woocommerce_currency_symbol(), ENT_QUOTES ),
			'totals'   => array(
				'placed'      => $placed,
				'answered'    => $answered,
				'answer_rate' => $placed ? round( 100 * $answered / $placed ) : null,
				'confirm_rate'=> ( $outcomes['confirmed'] + $outcomes['cancelled'] ) ? round( 100 * $outcomes['confirmed'] / ( $outcomes['confirmed'] + $outcomes['cancelled'] ) ) : null,
				'sms'         => array_sum( wp_list_pluck( $daily, 'sms' ) ),
				'in_progress' => array_sum( wp_list_pluck( $daily, 'in_progress' ) ),
			),
		);
	}

	/** Calls/SMS that actually reached the platform (any result). */
	public static function count_sent() {
		global $wpdb;
		return (int) $wpdb->get_var( 'SELECT COUNT(*) FROM ' . self::table() . ' WHERE platform_id IS NOT NULL' ); // phpcs:ignore
	}

	public static function count( $channel = '' ) {
		global $wpdb;
		$where = $channel ? $wpdb->prepare( ' WHERE channel = %s', $channel ) : '';
		return (int) $wpdb->get_var( 'SELECT COUNT(*) FROM ' . self::table() . $where ); // phpcs:ignore
	}

	/** Totals for the dashboard (last N days). */
	public static function stats( $days = 30 ) {
		global $wpdb;
		$since = gmdate( 'Y-m-d H:i:s', time() - $days * DAY_IN_SECONDS );
		// rows that never reached the platform (no balance, invalid number, skipped) are not "placed" or "sent"
		$rows  = $wpdb->get_results( $wpdb->prepare( 'SELECT channel, status, COUNT(*) n FROM ' . self::table() . ' WHERE created_at >= %s AND platform_id IS NOT NULL GROUP BY channel, status', $since ), ARRAY_A ); // phpcs:ignore
		$out   = array( 'calls' => 0, 'answered' => 0, 'no_answer' => 0, 'sms' => 0, 'sms_failed' => 0, 'confirmed' => 0, 'cancelled' => 0, 'pending' => 0 );
		foreach ( $rows as $r ) {
			$n = (int) $r['n'];
			if ( 'call' === $r['channel'] ) {
				if ( 'skipped' === $r['status'] ) {
					continue;
				}
				$out['calls'] += $n;
				if ( 'answered' === $r['status'] ) {
					$out['answered'] += $n;
				} elseif ( in_array( $r['status'], array( 'no_answer', 'busy', 'failed' ), true ) ) {
					$out['no_answer'] += $n;
				} elseif ( in_array( $r['status'], array( 'queued', 'processing', 'ringing', 'submitting', 'pending', 'submitted', 'retrying' ), true ) ) {
					$out['pending'] += $n;
				}
			} else {
				if ( 'skipped' === $r['status'] ) {
					continue;
				}
				$out['sms'] += $n;
				if ( 'failed' === $r['status'] ) {
					$out['sms_failed'] += $n;
				}
			}
		}
		$out['confirmed'] = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM ' . self::table() . " WHERE created_at >= %s AND action_taken LIKE %s", $since, 'confirm%' ) ); // phpcs:ignore
		$out['cancelled'] = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM ' . self::table() . " WHERE created_at >= %s AND action_taken LIKE %s", $since, 'cancel%' ) ); // phpcs:ignore
		return $out;
	}

	/** Pending rows to re-check when webhooks can't reach this site. */
	public static function pending( $older_than_minutes = 5, $limit = 40 ) {
		global $wpdb;
		$before = gmdate( 'Y-m-d H:i:s', time() - $older_than_minutes * MINUTE_IN_SECONDS );
		$after  = gmdate( 'Y-m-d H:i:s', time() - 3 * DAY_IN_SECONDS );
		return $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM ' . self::table() . " WHERE platform_id IS NOT NULL AND status IN ('queued','processing','ringing','submitting','pending','submitted','retrying') AND updated_at < %s AND created_at > %s ORDER BY updated_at ASC, id ASC LIMIT %d", $before, $after, $limit ), ARRAY_A ); // phpcs:ignore
	}
}
