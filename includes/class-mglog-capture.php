<?php
/**
 * Logs each outgoing email and tags it so Mailgun events can be matched
 * back to the log row.
 *
 * The tag is a Mailgun custom variable (mglog_id = row uuid). Mailgun echoes
 * custom variables on every event as `user-variables`, so matching works the
 * same in API and SMTP mode, without needing the Message-Id (which the
 * Mailgun plugin doesn't expose).
 *
 * API mode:  wp_mail filter -> mg_mutate_message_body (add v:mglog_id)
 *            -> http_api_debug (read Mailgun's response).
 * SMTP mode: wp_mail filter -> phpmailer_init (add X-Mailgun-Variables)
 *            -> wp_mail_succeeded / wp_mail_failed.
 *
 * @package Mailgun_Email_Log
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class MGLog_Capture {

	/**
	 * The message currently being sent: array( 'id' => int, 'uuid' => string ).
	 *
	 * @var array|null
	 */
	private static $current = null;

	public static function init() {
		// Late priority so we see the final to/subject after other filters.
		add_filter( 'wp_mail', array( __CLASS__, 'start' ), PHP_INT_MAX );
		add_filter( 'mg_mutate_message_body', array( __CLASS__, 'tag_api_body' ), PHP_INT_MAX );
		add_action( 'http_api_debug', array( __CLASS__, 'api_response' ), 10, 5 );
		add_action( 'phpmailer_init', array( __CLASS__, 'tag_smtp_message' ), PHP_INT_MAX );
		add_action( 'wp_mail_succeeded', array( __CLASS__, 'succeeded' ) );
		add_action( 'wp_mail_failed', array( __CLASS__, 'failed' ) );
	}

	/**
	 * Same test the Mailgun plugin uses to pick its transport.
	 */
	public static function is_api_mode() {
		if ( defined( 'MAILGUN_USEAPI' ) ) {
			return (bool) MAILGUN_USEAPI;
		}
		$options = get_option( 'mailgun' );
		return is_array( $options ) && ! empty( $options['useAPI'] );
	}

	/**
	 * wp_mail filter: create the log row.
	 */
	public static function start( $atts ) {
		self::$current = null;

		$uuid = wp_generate_uuid4();
		$id   = MGLog_DB::insert_message(
			array(
				'uuid'      => $uuid,
				'transport' => self::is_api_mode() ? 'api' : 'smtp',
				'to_addr'   => self::addresses( isset( $atts['to'] ) ? $atts['to'] : '' ),
				'cc'        => '',
				'bcc'       => '',
				'subject'   => isset( $atts['subject'] ) ? (string) $atts['subject'] : '',
				'error'     => '',
				'status'    => 'queued',
			)
		);

		if ( $id ) {
			self::$current = array(
				'id'   => $id,
				'uuid' => $uuid,
			);
		}

		return $atts;
	}

	/**
	 * API mode: record final from/cc/bcc/tags and add the custom variable.
	 */
	public static function tag_api_body( $body ) {
		if ( ! self::$current || ! is_array( $body ) ) {
			return $body;
		}

		$tags = isset( $body['o:tag'] ) ? $body['o:tag'] : array();
		MGLog_DB::update_message(
			self::$current['id'],
			array(
				'from_addr' => isset( $body['from'] ) ? substr( (string) $body['from'], 0, 255 ) : '',
				'cc'        => self::addresses( isset( $body['cc'] ) ? $body['cc'] : '' ),
				'bcc'       => self::addresses( isset( $body['bcc'] ) ? $body['bcc'] : '' ),
				'tags'      => substr( is_array( $tags ) ? implode( ', ', $tags ) : (string) $tags, 0, 255 ),
			)
		);

		$body['v:mglog_id'] = self::$current['uuid'];
		return $body;
	}

	/**
	 * API mode: read Mailgun's response to the /messages POST.
	 */
	public static function api_response( $response, $context, $class, $args, $url ) {
		if ( 'response' !== $context || ! self::$current || ! preg_match( '#mailgun\.net/v3/[^/]+/messages$#', (string) $url ) ) {
			return;
		}

		if ( is_wp_error( $response ) ) {
			MGLog_DB::update_message(
				self::$current['id'],
				array(
					'status' => 'send_error',
					'error'  => $response->get_error_message(),
				)
			);
			return;
		}

		$code = (int) wp_remote_retrieve_response_code( $response );
		$data = json_decode( wp_remote_retrieve_body( $response ), true );

		if ( 200 === $code && ! empty( $data['id'] ) ) {
			MGLog_DB::update_message(
				self::$current['id'],
				array(
					'status'     => 'accepted',
					'message_id' => substr( trim( $data['id'], '<>' ), 0, 255 ),
				)
			);
			self::$current = null;
			return;
		}

		$message = ! empty( $data['message'] ) ? $data['message'] : wp_remote_retrieve_response_message( $response );
		MGLog_DB::update_message(
			self::$current['id'],
			array(
				'status' => 'send_error',
				'error'  => sprintf( 'HTTP %d: %s', $code, $message ),
			)
		);
		// Keep $current: the Mailgun plugin may now retry via its fallback
		// mailer, which reports through wp_mail_succeeded/failed.
	}

	/**
	 * SMTP mode: add the custom variable header and record final addresses.
	 */
	public static function tag_smtp_message( $phpmailer ) {
		// In API mode phpmailer_init only fires for multipart bodies or the
		// non-Mailgun fallback, neither of which is an SMTP send to Mailgun.
		if ( ! self::$current || self::is_api_mode() ) {
			return;
		}

		$phpmailer->addCustomHeader( 'X-Mailgun-Variables', wp_json_encode( array( 'mglog_id' => self::$current['uuid'] ) ) );

		MGLog_DB::update_message(
			self::$current['id'],
			array(
				'from_addr' => substr( trim( $phpmailer->FromName . ' <' . $phpmailer->From . '>' ), 0, 255 ),
				'cc'        => self::addresses( array_column( $phpmailer->getCcAddresses(), 0 ) ),
				'bcc'       => self::addresses( array_column( $phpmailer->getBccAddresses(), 0 ) ),
			)
		);
	}

	public static function succeeded() {
		if ( ! self::$current ) {
			return;
		}

		$message = MGLog_DB::get_message( self::$current['id'] );
		if ( $message && 'send_error' === $message->status ) {
			MGLog_DB::update_message(
				$message->id,
				array(
					'status' => 'fallback',
					'error'  => $message->error . ' ' . __( '(Mailgun failed; sent by the fallback mailer, so it can’t be tracked.)', 'mailgun-email-log' ),
				)
			);
		} elseif ( $message && 'queued' === $message->status ) {
			MGLog_DB::update_message( $message->id, array( 'status' => 'accepted' ) );
		}

		self::$current = null;
	}

	public static function failed( $error ) {
		if ( ! self::$current ) {
			return;
		}

		$text    = is_wp_error( $error ) ? $error->get_error_message() : '';
		$message = MGLog_DB::get_message( self::$current['id'] );
		if ( $message ) {
			MGLog_DB::update_message(
				$message->id,
				array(
					'status' => 'send_error',
					'error'  => trim( ( 'send_error' === $message->status ? $message->error . ' / ' : '' ) . $text ),
				)
			);
		}

		self::$current = null;
	}

	/**
	 * Normalize an address list (array or comma string) to "a, b, c".
	 */
	private static function addresses( $value ) {
		if ( is_array( $value ) ) {
			$value = implode( ', ', array_filter( array_map( 'trim', array_map( 'strval', $value ) ) ) );
		}
		return trim( (string) $value );
	}
}
