<?php
/**
 * Pulls events from Mailgun's Events API on a WP-Cron schedule and applies
 * them to the log.
 *
 * Polling (outbound requests only) rather than webhooks, so it also works on
 * local/dev sites Mailgun can't reach.
 *
 * @package Mailgun_Email_Log
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class MGLog_Poller {

	const SYNC_HOOK  = 'mglog_sync';
	const PURGE_HOOK = 'mglog_purge';
	const LOCK       = 'mglog_sync_lock';

	// Mailgun events can show up in the API up to ~30 minutes late, so each
	// run re-reads that much before the cursor. Duplicates are ignored.
	const OVERLAP   = 1800;
	const MAX_PAGES = 20;
	const PAGE_SIZE = 300;

	public static function init() {
		add_filter( 'cron_schedules', array( __CLASS__, 'add_schedule' ) );
		add_action( self::SYNC_HOOK, array( __CLASS__, 'sync' ) );
		add_action( self::PURGE_HOOK, array( __CLASS__, 'purge' ) );
		add_action( 'init', array( __CLASS__, 'schedule' ) );
	}

	public static function add_schedule( $schedules ) {
		$schedules['mglog_15min'] = array(
			'interval' => 15 * MINUTE_IN_SECONDS,
			'display'  => __( 'Every 15 minutes (Mailgun Email Log)', 'mailgun-email-log' ),
		);
		return $schedules;
	}

	/**
	 * Scheduled on init rather than activation: the custom interval above
	 * isn't registered yet during the activation request.
	 */
	public static function schedule() {
		if ( ! wp_next_scheduled( self::SYNC_HOOK ) ) {
			wp_schedule_event( time() + MINUTE_IN_SECONDS, 'mglog_15min', self::SYNC_HOOK );
		}
		if ( ! wp_next_scheduled( self::PURGE_HOOK ) ) {
			wp_schedule_event( time() + HOUR_IN_SECONDS, 'daily', self::PURGE_HOOK );
		}
	}

	public static function unschedule() {
		wp_clear_scheduled_hook( self::SYNC_HOOK );
		wp_clear_scheduled_hook( self::PURGE_HOOK );
	}

	/**
	 * Mailgun credentials, resolved the same way the Mailgun plugin does
	 * (wp-config constants win over its settings page).
	 *
	 * The API key is the exception: this plugin's own key, when set, wins.
	 * The Mailgun plugin hides its key field in SMTP mode, and the key it
	 * sends with may be a domain sending key, which can't read events.
	 *
	 * @return array|WP_Error
	 */
	public static function config() {
		$options = get_option( 'mailgun' );
		$options = is_array( $options ) ? $options : array();

		$region  = ( defined( 'MAILGUN_REGION' ) && MAILGUN_REGION ) ? MAILGUN_REGION : ( isset( $options['region'] ) ? $options['region'] : '' );
		$domain  = ( defined( 'MAILGUN_DOMAIN' ) && MAILGUN_DOMAIN ) ? MAILGUN_DOMAIN : ( isset( $options['domain'] ) ? $options['domain'] : '' );
		if ( MGLog_Key::is_unreadable() ) {
			return new WP_Error( 'mglog_key_unreadable', __( 'The saved Mailgun API key can’t be decrypted, probably because the site’s security salts changed. Enter the key again under Settings on this page.', 'mailgun-email-log' ) );
		}

		$api_key = MGLog_Key::get();
		if ( '' === $api_key ) {
			$api_key = ( defined( 'MAILGUN_APIKEY' ) && MAILGUN_APIKEY ) ? MAILGUN_APIKEY : ( isset( $options['apiKey'] ) ? $options['apiKey'] : '' );
		}

		if ( empty( $domain ) ) {
			return new WP_Error( 'mglog_no_config', __( 'The Mailgun domain isn’t set in Settings → Mailgun.', 'mailgun-email-log' ) );
		}
		if ( empty( $api_key ) ) {
			return new WP_Error( 'mglog_no_config', __( 'No Mailgun API key is available for reading events. Enter one under Settings on this page (needed when the Mailgun plugin sends via SMTP).', 'mailgun-email-log' ) );
		}

		return array(
			'api_key'  => $api_key,
			'domain'   => $domain,
			'endpoint' => 'eu' === $region ? 'https://api.eu.mailgun.net/v3/' : 'https://api.mailgun.net/v3/',
		);
	}

	/**
	 * Does the Mailgun plugin itself supply an API key?
	 */
	public static function mailgun_has_api_key() {
		if ( defined( 'MAILGUN_APIKEY' ) && MAILGUN_APIKEY ) {
			return true;
		}
		$options = get_option( 'mailgun' );
		return is_array( $options ) && ! empty( $options['apiKey'] );
	}

	/**
	 * @return int|WP_Error Number of new events stored.
	 */
	public static function sync() {
		$config = self::config();
		if ( is_wp_error( $config ) ) {
			self::record( 0, $config->get_error_message() );
			return $config;
		}

		if ( get_transient( self::LOCK ) ) {
			return new WP_Error( 'mglog_locked', __( 'A sync is already running. Try again in a minute.', 'mailgun-email-log' ) );
		}
		set_transient( self::LOCK, 1, 5 * MINUTE_IN_SECONDS );

		$now    = time();
		$cursor = (int) get_option( 'mglog_cursor', 0 );

		if ( ! $cursor ) {
			$oldest = MGLog_DB::oldest_message_time();
			if ( ! $oldest ) {
				// Nothing logged yet, so no events can match.
				update_option( 'mglog_cursor', $now, false );
				delete_transient( self::LOCK );
				self::record( 0, '' );
				return 0;
			}
			$cursor = $oldest - MINUTE_IN_SECONDS;
		}

		$url = $config['endpoint'] . $config['domain'] . '/events?' . http_build_query(
			array(
				'begin'     => $cursor - self::OVERLAP,
				'end'       => $now,
				'ascending' => 'yes',
				'limit'     => self::PAGE_SIZE,
			)
		);

		$new      = 0;
		$pages    = 0;
		$last_ts  = $cursor;
		$complete = false;
		$error    = '';
		$cache    = array();

		while ( $pages < self::MAX_PAGES ) {
			++$pages;
			$response = wp_remote_get(
				$url,
				array(
					'timeout' => 20,
					'headers' => array( 'Authorization' => 'Basic ' . base64_encode( 'api:' . $config['api_key'] ) ), // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- HTTP Basic auth.
				)
			);

			if ( is_wp_error( $response ) ) {
				$error = $response->get_error_message();
				break;
			}

			$code = (int) wp_remote_retrieve_response_code( $response );
			$data = json_decode( wp_remote_retrieve_body( $response ), true );

			if ( 200 !== $code || ! is_array( $data ) ) {
				$detail = is_array( $data ) && ! empty( $data['message'] ) ? $data['message'] : wp_remote_retrieve_response_message( $response );
				/* translators: 1: HTTP status code, 2: error message from Mailgun */
				$error = sprintf( __( 'Mailgun returned HTTP %1$d: %2$s', 'mailgun-email-log' ), $code, $detail );
				if ( 401 === $code || 403 === $code ) {
					$error .= ' ' . __( 'Reading events needs an account API key; domain sending keys only work for sending. You can enter a separate key under Settings on this page.', 'mailgun-email-log' );
				}
				break;
			}

			$items = isset( $data['items'] ) && is_array( $data['items'] ) ? $data['items'] : array();
			if ( ! $items ) {
				$complete = true;
				break;
			}

			foreach ( $items as $item ) {
				$new += self::process_event( $item, $cache );
				if ( ! empty( $item['timestamp'] ) ) {
					$last_ts = max( $last_ts, (int) floor( $item['timestamp'] ) );
				}
			}

			$url = isset( $data['paging']['next'] ) ? $data['paging']['next'] : '';
			if ( ! $url ) {
				$complete = true;
				break;
			}
		}

		// Read to the end: next run starts from now. Otherwise (page limit or
		// error) resume from the last event seen.
		$new_cursor = ( $complete && ! $error ) ? $now : $last_ts;
		if ( $new_cursor > $cursor ) {
			update_option( 'mglog_cursor', $new_cursor, false );
		}

		delete_transient( self::LOCK );
		self::record( $new, $error );

		return $error ? new WP_Error( 'mglog_api', $error ) : $new;
	}

	/**
	 * Store one Mailgun event and roll the message's status forward.
	 *
	 * @return int 1 if the event was new and matched a logged message, else 0.
	 */
	private static function process_event( $item, array &$cache ) {
		$uuid = isset( $item['user-variables']['mglog_id'] ) ? $item['user-variables']['mglog_id'] : '';
		if ( ! is_string( $uuid ) || '' === $uuid || empty( $item['id'] ) || empty( $item['event'] ) ) {
			return 0;
		}

		if ( ! array_key_exists( $uuid, $cache ) ) {
			$cache[ $uuid ] = MGLog_DB::get_message_by_uuid( $uuid );
		}
		$message = $cache[ $uuid ];
		if ( ! $message ) {
			return 0;
		}

		$event    = (string) $item['event'];
		$severity = isset( $item['severity'] ) ? (string) $item['severity'] : '';
		$when     = gmdate( 'Y-m-d H:i:s', (int) floor( isset( $item['timestamp'] ) ? $item['timestamp'] : time() ) );

		$inserted = MGLog_DB::insert_event(
			array(
				'message_ref' => $message->id,
				'mg_event_id' => substr( (string) $item['id'], 0, 64 ),
				'event'       => substr( $event, 0, 20 ),
				'severity'    => substr( $severity, 0, 20 ),
				'recipient'   => isset( $item['recipient'] ) ? substr( (string) $item['recipient'], 0, 255 ) : '',
				'details'     => self::describe( $item ),
				'occurred_at' => $when,
			)
		);
		if ( ! $inserted ) {
			return 0;
		}

		$changes = array();
		$status  = null;

		switch ( $event ) {
			case 'accepted':
				$status = 'accepted';
				break;
			case 'delivered':
				$status = 'delivered';
				if ( empty( $message->delivered_at ) ) {
					$changes['delivered_at'] = $when;
				}
				break;
			case 'failed':
				if ( 'permanent' === $severity ) {
					$status                 = 'failed';
					$changes['has_failure'] = 1;
				} else {
					$status = 'deferred';
				}
				break;
			case 'rejected':
				$status                 = 'failed';
				$changes['has_failure'] = 1;
				break;
			case 'opened':
				$status                = 'opened';
				$changes['open_count'] = (int) $message->open_count + 1;
				if ( empty( $message->opened_at ) ) {
					$changes['opened_at'] = $when;
				}
				break;
			case 'clicked':
				$status                 = 'clicked';
				$changes['click_count'] = (int) $message->click_count + 1;
				if ( empty( $message->clicked_at ) ) {
					$changes['clicked_at'] = $when;
				}
				break;
			case 'unsubscribed':
			case 'complained':
				$status = $event;
				break;
		}

		if ( $status && MGLog_DB::rank( $status ) > MGLog_DB::rank( $message->status ) ) {
			$changes['status'] = $status;
		}

		if ( empty( $message->message_id ) && ! empty( $item['message']['headers']['message-id'] ) ) {
			$changes['message_id'] = substr( (string) $item['message']['headers']['message-id'], 0, 255 );
		}

		if ( $changes ) {
			MGLog_DB::update_message( $message->id, $changes );
			foreach ( $changes as $key => $value ) {
				$message->$key = $value;
			}
		}

		return 1;
	}

	/**
	 * Human-readable one-liner for an event's timeline entry.
	 */
	private static function describe( $item ) {
		$parts = array();

		switch ( $item['event'] ) {
			case 'failed':
				if ( ! empty( $item['reason'] ) ) {
					$parts[] = $item['reason'];
				}
				$status = isset( $item['delivery-status'] ) ? $item['delivery-status'] : array();
				if ( ! empty( $status['code'] ) ) {
					$parts[] = $status['code'];
				}
				if ( ! empty( $status['description'] ) ) {
					$parts[] = $status['description'];
				} elseif ( ! empty( $status['message'] ) ) {
					$parts[] = $status['message'];
				}
				break;
			case 'rejected':
				if ( ! empty( $item['reject']['reason'] ) ) {
					$parts[] = $item['reject']['reason'];
				}
				if ( ! empty( $item['reject']['description'] ) ) {
					$parts[] = $item['reject']['description'];
				}
				break;
			case 'delivered':
				if ( ! empty( $item['delivery-status']['mx-host'] ) ) {
					$parts[] = 'MX: ' . $item['delivery-status']['mx-host'];
				}
				break;
			case 'clicked':
				if ( ! empty( $item['url'] ) ) {
					$parts[] = $item['url'];
				}
				// Fall through to client details.
			case 'opened':
				$client = isset( $item['client-info'] ) ? $item['client-info'] : array();
				$geo    = isset( $item['geolocation'] ) ? $item['geolocation'] : array();
				$who    = array_filter(
					array(
						isset( $client['client-name'] ) ? $client['client-name'] : '',
						isset( $client['device-type'] ) ? $client['device-type'] : '',
						isset( $geo['city'] ) && 'Unknown' !== $geo['city'] ? $geo['city'] : '',
						isset( $geo['country'] ) && 'Unknown' !== $geo['country'] ? $geo['country'] : '',
					)
				);
				if ( $who ) {
					$parts[] = implode( ', ', $who );
				}
				break;
		}

		$parts = array_filter( array_map( 'strval', array_filter( $parts, 'is_scalar' ) ) );
		return substr( implode( ' — ', $parts ), 0, 1000 );
	}

	private static function record( $events, $error ) {
		update_option(
			'mglog_last_sync',
			array(
				'time'   => time(),
				'events' => (int) $events,
				'error'  => (string) $error,
			),
			false
		);
	}

	public static function purge() {
		$days = absint( get_option( 'mglog_retention_days', 0 ) );
		if ( $days ) {
			MGLog_DB::purge_before( gmdate( 'Y-m-d H:i:s', time() - $days * DAY_IN_SECONDS ) );
		}
	}
}
