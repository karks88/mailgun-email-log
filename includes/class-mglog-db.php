<?php
/**
 * Schema and queries for the email log.
 *
 * Two tables: one row per wp_mail() call in mglog_messages, and one row per
 * Mailgun event (delivered, opened, ...) in mglog_events. All datetimes are
 * stored in UTC.
 *
 * @package Mailgun_Email_Log
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

// phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Custom tables; only dbDelta() interpolates table names (from $wpdb->prefix).

class MGLog_DB {

	public static function messages_table() {
		global $wpdb;
		return $wpdb->prefix . 'mglog_messages';
	}

	public static function events_table() {
		global $wpdb;
		return $wpdb->prefix . 'mglog_events';
	}

	/**
	 * Status => label + rank. A message's status only ever moves to a
	 * higher rank, so a late "delivered" event can't overwrite "opened".
	 */
	public static function statuses() {
		return array(
			'queued'       => array( 'label' => __( 'Queued', 'mailgun-email-log' ), 'rank' => 0 ),
			'send_error'   => array( 'label' => __( 'Send error', 'mailgun-email-log' ), 'rank' => 0 ),
			'fallback'     => array( 'label' => __( 'Sent via fallback', 'mailgun-email-log' ), 'rank' => 0 ),
			'accepted'     => array( 'label' => __( 'Accepted', 'mailgun-email-log' ), 'rank' => 1 ),
			'deferred'     => array( 'label' => __( 'Deferred', 'mailgun-email-log' ), 'rank' => 2 ),
			'failed'       => array( 'label' => __( 'Failed', 'mailgun-email-log' ), 'rank' => 3 ),
			'delivered'    => array( 'label' => __( 'Delivered', 'mailgun-email-log' ), 'rank' => 4 ),
			'opened'       => array( 'label' => __( 'Opened', 'mailgun-email-log' ), 'rank' => 5 ),
			'clicked'      => array( 'label' => __( 'Clicked', 'mailgun-email-log' ), 'rank' => 6 ),
			'unsubscribed' => array( 'label' => __( 'Unsubscribed', 'mailgun-email-log' ), 'rank' => 7 ),
			'complained'   => array( 'label' => __( 'Spam complaint', 'mailgun-email-log' ), 'rank' => 8 ),
		);
	}

	public static function rank( $status ) {
		$statuses = self::statuses();
		return isset( $statuses[ $status ] ) ? $statuses[ $status ]['rank'] : 0;
	}

	public static function label( $status ) {
		$statuses = self::statuses();
		return isset( $statuses[ $status ] ) ? $statuses[ $status ]['label'] : $status;
	}

	public static function install() {
		global $wpdb;
		require_once ABSPATH . 'wp-admin/includes/upgrade.php';

		$charset  = $wpdb->get_charset_collate();
		$messages = self::messages_table();
		$events   = self::events_table();

		dbDelta(
			"CREATE TABLE {$messages} (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			uuid char(36) NOT NULL,
			message_id varchar(255) NOT NULL DEFAULT '',
			transport varchar(10) NOT NULL DEFAULT '',
			from_addr varchar(255) NOT NULL DEFAULT '',
			to_addr text,
			cc text,
			bcc text,
			subject text,
			tags varchar(255) NOT NULL DEFAULT '',
			status varchar(20) NOT NULL DEFAULT 'queued',
			has_failure tinyint(1) NOT NULL DEFAULT 0,
			error text,
			open_count int(10) unsigned NOT NULL DEFAULT 0,
			click_count int(10) unsigned NOT NULL DEFAULT 0,
			delivered_at datetime DEFAULT NULL,
			opened_at datetime DEFAULT NULL,
			clicked_at datetime DEFAULT NULL,
			created_at datetime NOT NULL,
			updated_at datetime NOT NULL,
			PRIMARY KEY  (id),
			UNIQUE KEY uuid (uuid),
			KEY status (status),
			KEY created_at (created_at)
			) {$charset};"
		);

		dbDelta(
			"CREATE TABLE {$events} (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			message_ref bigint(20) unsigned NOT NULL,
			mg_event_id varchar(64) NOT NULL,
			event varchar(20) NOT NULL,
			severity varchar(20) NOT NULL DEFAULT '',
			recipient varchar(255) NOT NULL DEFAULT '',
			details text,
			occurred_at datetime NOT NULL,
			PRIMARY KEY  (id),
			UNIQUE KEY mg_event_id (mg_event_id),
			KEY message_ref (message_ref)
			) {$charset};"
		);

		update_option( 'mglog_db_version', MGLOG_DB_VERSION, false );
	}

	public static function maybe_upgrade() {
		if ( get_option( 'mglog_db_version' ) !== MGLOG_DB_VERSION ) {
			self::install();
		}
	}

	/**
	 * @return int|false Inserted row id.
	 */
	public static function insert_message( array $data ) {
		global $wpdb;
		$now  = current_time( 'mysql', true );
		$data = array_merge(
			array(
				'created_at' => $now,
				'updated_at' => $now,
			),
			$data
		);

		return $wpdb->insert( self::messages_table(), $data ) ? (int) $wpdb->insert_id : false;
	}

	public static function update_message( $id, array $data ) {
		global $wpdb;
		$data['updated_at'] = current_time( 'mysql', true );
		return $wpdb->update( self::messages_table(), $data, array( 'id' => (int) $id ) );
	}

	public static function get_message( $id ) {
		global $wpdb;
		return $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM %i WHERE id = %d', self::messages_table(), $id ) );
	}

	public static function get_message_by_uuid( $uuid ) {
		global $wpdb;
		return $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM %i WHERE uuid = %s', self::messages_table(), $uuid ) );
	}

	/**
	 * @return int|null Unix timestamp of the oldest logged message.
	 */
	public static function oldest_message_time() {
		global $wpdb;
		$oldest = $wpdb->get_var( $wpdb->prepare( 'SELECT MIN(created_at) FROM %i', self::messages_table() ) );
		return $oldest ? strtotime( $oldest . ' UTC' ) : null;
	}

	/**
	 * Insert an event, ignoring Mailgun event ids already stored (polling
	 * windows overlap on purpose).
	 *
	 * @return bool True if this event was new.
	 */
	public static function insert_event( array $e ) {
		global $wpdb;
		$rows = $wpdb->query(
			$wpdb->prepare(
				'INSERT IGNORE INTO %i (message_ref, mg_event_id, event, severity, recipient, details, occurred_at) VALUES (%d, %s, %s, %s, %s, %s, %s)',
				self::events_table(),
				$e['message_ref'],
				$e['mg_event_id'],
				$e['event'],
				$e['severity'],
				$e['recipient'],
				$e['details'],
				$e['occurred_at']
			)
		);
		return 1 === $rows;
	}

	public static function get_events( $message_ref ) {
		global $wpdb;
		return $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM %i WHERE message_ref = %d ORDER BY occurred_at ASC, id ASC', self::events_table(), $message_ref ) );
	}

	/**
	 * List-table filter tabs. Values are fixed SQL fragments, never user input.
	 */
	public static function views() {
		return array(
			'all'       => array( __( 'All', 'mailgun-email-log' ), '1=1' ),
			'pending'   => array( __( 'Not yet delivered', 'mailgun-email-log' ), "status IN ('queued','accepted','deferred')" ),
			'delivered' => array( __( 'Delivered', 'mailgun-email-log' ), 'delivered_at IS NOT NULL' ),
			'opened'    => array( __( 'Opened', 'mailgun-email-log' ), 'open_count > 0' ),
			'clicked'   => array( __( 'Clicked', 'mailgun-email-log' ), 'click_count > 0' ),
			'problems'  => array( __( 'Problems', 'mailgun-email-log' ), "( has_failure = 1 OR status IN ('send_error','failed','complained','fallback') )" ),
		);
	}

	public static function count_view( $view ) {
		global $wpdb;
		$views = self::views();
		$where = isset( $views[ $view ] ) ? $views[ $view ][1] : '1=1';
		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- $where is a fixed fragment from views(), never user input.
		return (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE ' . $where, self::messages_table() ) );
	}

	/**
	 * @return array{0: object[], 1: int} Rows for the requested page, and the total.
	 */
	public static function query_messages( array $args ) {
		global $wpdb;
		$args = wp_parse_args(
			$args,
			array(
				'view'     => 'all',
				'search'   => '',
				'orderby'  => 'created_at',
				'order'    => 'DESC',
				'per_page' => 50,
				'page'     => 1,
			)
		);

		$views  = self::views();
		$where  = array( isset( $views[ $args['view'] ] ) ? $views[ $args['view'] ][1] : '1=1' );
		$params = array();

		if ( '' !== $args['search'] ) {
			$like     = '%' . $wpdb->esc_like( $args['search'] ) . '%';
			$where[]  = '( to_addr LIKE %s OR cc LIKE %s OR bcc LIKE %s OR subject LIKE %s )';
			$params[] = $like;
			$params[] = $like;
			$params[] = $like;
			$params[] = $like;
		}

		$orderby = in_array( $args['orderby'], array( 'created_at', 'open_count', 'click_count' ), true ) ? $args['orderby'] : 'created_at';
		$order   = 'ASC' === strtoupper( $args['order'] ) ? 'ASC' : 'DESC';
		$where   = implode( ' AND ', $where );
		$params  = array_merge( array( self::messages_table() ), $params );

		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- $where is fixed fragments plus %s placeholders, filled in via $wpdb->prepare() on the same line.
		$total = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE ' . $where, $params ) );

		$per_page = max( 1, (int) $args['per_page'] );
		$offset   = max( 0, ( (int) $args['page'] - 1 ) * $per_page );
		$sql      = 'SELECT * FROM %i WHERE ' . $where . " ORDER BY {$orderby} {$order}, id {$order} LIMIT %d OFFSET %d";

		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- placeholders only; $orderby/$order are whitelisted above.
		$rows = $wpdb->get_results( $wpdb->prepare( $sql, array_merge( $params, array( $per_page, $offset ) ) ) );

		return array( $rows, $total );
	}

	/**
	 * Delete messages (and their events) logged before $cutoff_utc.
	 */
	public static function purge_before( $cutoff_utc ) {
		global $wpdb;
		$wpdb->query( $wpdb->prepare( 'DELETE e FROM %i e INNER JOIN %i m ON e.message_ref = m.id WHERE m.created_at < %s', self::events_table(), self::messages_table(), $cutoff_utc ) );
		$wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE created_at < %s', self::messages_table(), $cutoff_utc ) );
	}
}
