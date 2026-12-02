<?php
/**
 * Email log list table.
 *
 * @package Mailgun_Email_Log
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( ! class_exists( 'WP_List_Table' ) ) {
	require_once ABSPATH . 'wp-admin/includes/class-wp-list-table.php';
}

class MGLog_List_Table extends WP_List_Table {

	public function __construct() {
		parent::__construct(
			array(
				'singular' => 'email',
				'plural'   => 'emails',
				'ajax'     => false,
			)
		);
	}

	public function get_columns() {
		return array(
			'created_at'  => __( 'Sent', 'mailgun-email-log' ),
			'to_addr'     => __( 'To', 'mailgun-email-log' ),
			'subject'     => __( 'Subject', 'mailgun-email-log' ),
			'status'      => __( 'Status', 'mailgun-email-log' ),
			'open_count'  => __( 'Opens', 'mailgun-email-log' ),
			'click_count' => __( 'Clicks', 'mailgun-email-log' ),
		);
	}

	protected function get_sortable_columns() {
		return array(
			'created_at'  => array( 'created_at', true ),
			'open_count'  => array( 'open_count', true ),
			'click_count' => array( 'click_count', true ),
		);
	}

	// phpcs:disable WordPress.Security.NonceVerification.Recommended -- Read-only view/search/sort params.
	private function current_view() {
		$view = isset( $_GET['view'] ) ? sanitize_key( wp_unslash( $_GET['view'] ) ) : 'all';
		return array_key_exists( $view, MGLog_DB::views() ) ? $view : 'all';
	}

	public function prepare_items() {
		$per_page = 50;

		list( $this->items, $total ) = MGLog_DB::query_messages(
			array(
				'view'     => $this->current_view(),
				'search'   => isset( $_GET['s'] ) ? sanitize_text_field( wp_unslash( $_GET['s'] ) ) : '',
				'orderby'  => isset( $_GET['orderby'] ) ? sanitize_key( wp_unslash( $_GET['orderby'] ) ) : 'created_at',
				'order'    => isset( $_GET['order'] ) ? sanitize_key( wp_unslash( $_GET['order'] ) ) : 'desc',
				'per_page' => $per_page,
				'page'     => $this->get_pagenum(),
			)
		);

		$this->_column_headers = array( $this->get_columns(), array(), $this->get_sortable_columns(), 'subject' );
		$this->set_pagination_args(
			array(
				'total_items' => $total,
				'per_page'    => $per_page,
			)
		);
	}
	// phpcs:enable

	protected function get_views() {
		$current = $this->current_view();
		$links   = array();

		foreach ( MGLog_DB::views() as $key => $view ) {
			$url           = add_query_arg( 'view', $key, MGLog_Admin::page_url() );
			$links[ $key ] = sprintf(
				'<a href="%s"%s>%s <span class="count">(%s)</span></a>',
				esc_url( $url ),
				$key === $current ? ' class="current" aria-current="page"' : '',
				esc_html( $view[0] ),
				number_format_i18n( MGLog_DB::count_view( $key ) )
			);
		}

		return $links;
	}

	public function no_items() {
		esc_html_e( 'No emails logged yet.', 'mailgun-email-log' );
	}

	protected function column_created_at( $item ) {
		return esc_html( MGLog_Admin::format_time( $item->created_at ) );
	}

	protected function column_to_addr( $item ) {
		return esc_html( $item->to_addr );
	}

	protected function column_subject( $item ) {
		$url     = add_query_arg( 'message', $item->id, MGLog_Admin::page_url() );
		$subject = '' !== (string) $item->subject ? $item->subject : __( '(no subject)', 'mailgun-email-log' );
		return sprintf( '<strong><a class="row-title" href="%s">%s</a></strong>', esc_url( $url ), esc_html( $subject ) );
	}

	protected function column_status( $item ) {
		return MGLog_Admin::status_badge( $item );
	}

	protected function column_open_count( $item ) {
		return $item->open_count ? number_format_i18n( $item->open_count ) : '—';
	}

	protected function column_click_count( $item ) {
		return $item->click_count ? number_format_i18n( $item->click_count ) : '—';
	}
}
