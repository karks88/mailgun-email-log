<?php
/**
 * Tools → Mailgun Log screen: list, per-email detail, sync button, settings.
 *
 * @package Mailgun_Email_Log
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class MGLog_Admin {

	const SLUG = 'mailgun-email-log';

	public static function init() {
		add_action( 'admin_menu', array( __CLASS__, 'menu' ) );
		add_action( 'wp_dashboard_setup', array( __CLASS__, 'dashboard_setup' ) );
		add_action( 'admin_enqueue_scripts', array( __CLASS__, 'assets' ) );
		add_action( 'admin_post_mglog_sync_now', array( __CLASS__, 'handle_sync' ) );
		add_action( 'admin_post_mglog_save_settings', array( __CLASS__, 'handle_settings' ) );
		add_filter( 'plugin_action_links_' . plugin_basename( MGLOG_PLUGIN_FILE ), array( __CLASS__, 'action_links' ) );
	}

	public static function page_url() {
		return admin_url( 'tools.php?page=' . self::SLUG );
	}

	public static function menu() {
		add_management_page(
			__( 'Mailgun Email Log', 'mailgun-email-log' ),
			__( 'Mailgun Log', 'mailgun-email-log' ),
			'manage_options',
			self::SLUG,
			array( __CLASS__, 'render' )
		);
	}

	public static function action_links( $links ) {
		array_unshift( $links, sprintf( '<a href="%s">%s</a>', esc_url( self::page_url() ), esc_html__( 'View log', 'mailgun-email-log' ) ) );
		return $links;
	}

	public static function assets( $hook ) {
		if ( 'tools_page_' . self::SLUG === $hook || 'index.php' === $hook ) {
			wp_enqueue_style( 'mglog-admin', MGLOG_PLUGIN_URL . 'assets/admin.css', array(), MGLOG_VERSION );
		}
	}

	/**
	 * Registered with wp_add_dashboard_widget(), so Screen Options can hide it.
	 */
	public static function dashboard_setup() {
		if ( current_user_can( 'manage_options' ) ) {
			wp_add_dashboard_widget( 'mglog_recent_emails', __( 'Recent Emails (Mailgun)', 'mailgun-email-log' ), array( __CLASS__, 'render_dashboard_widget' ) );
		}
	}

	/**
	 * The 10 most recent emails. One log row per email, so each appears once
	 * with its latest status.
	 */
	public static function render_dashboard_widget() {
		list( $messages ) = MGLog_DB::query_messages( array( 'per_page' => 10 ) );

		if ( ! $messages ) {
			echo '<p>' . esc_html__( 'No emails logged yet.', 'mailgun-email-log' ) . '</p>';
		} else {
			?>
			<table class="mglog-widget">
				<tbody>
				<?php foreach ( $messages as $message ) : ?>
					<?php $subject = '' !== (string) $message->subject ? $message->subject : __( '(no subject)', 'mailgun-email-log' ); ?>
					<tr>
						<td class="mglog-widget__email">
							<a href="<?php echo esc_url( add_query_arg( 'message', $message->id, self::page_url() ) ); ?>"><?php echo esc_html( $subject ); ?></a>
							<span class="mglog-widget__meta">
								<?php
								/* translators: 1: recipient address(es), 2: human time difference */
								printf( esc_html__( 'To %1$s · %2$s ago', 'mailgun-email-log' ), esc_html( $message->to_addr ), esc_html( human_time_diff( strtotime( $message->created_at . ' UTC' ) ) ) );
								?>
							</span>
						</td>
						<td class="mglog-widget__status"><?php echo self::status_badge( $message ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped in status_badge(). ?></td>
					</tr>
				<?php endforeach; ?>
				</tbody>
			</table>
			<?php
		}

		$last = get_option( 'mglog_last_sync' );
		?>
		<p class="mglog-widget__footer">
			<a href="<?php echo esc_url( self::page_url() ); ?>"><?php esc_html_e( 'View full log', 'mailgun-email-log' ); ?></a>
			<span>
				<?php
				if ( is_array( $last ) && ! empty( $last['error'] ) ) {
					esc_html_e( 'Last sync failed. See the log for details.', 'mailgun-email-log' );
				} elseif ( is_array( $last ) && ! empty( $last['time'] ) ) {
					/* translators: %s: human time difference */
					printf( esc_html__( 'Synced %s ago', 'mailgun-email-log' ), esc_html( human_time_diff( (int) $last['time'] ) ) );
				}
				?>
			</span>
		</p>
		<?php
	}

	/**
	 * UTC datetime string → site-local display string.
	 */
	public static function format_time( $utc ) {
		if ( empty( $utc ) ) {
			return '—';
		}
		return wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), strtotime( $utc . ' UTC' ) );
	}

	public static function status_badge( $message ) {
		$html = sprintf(
			'<span class="mglog-status mglog-status--%s">%s</span>',
			esc_attr( $message->status ),
			esc_html( MGLog_DB::label( $message->status ) )
		);

		if ( $message->has_failure && 'failed' !== $message->status ) {
			$html .= ' <span class="mglog-warning">' . esc_html__( 'some recipients failed', 'mailgun-email-log' ) . '</span>';
		}

		return $html;
	}

	public static function handle_sync() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'Sorry, you are not allowed to do that.', 'mailgun-email-log' ) );
		}
		check_admin_referer( 'mglog_sync_now' );

		$result = MGLog_Poller::sync();
		$args   = is_wp_error( $result )
			? array( 'mglog_notice' => 'sync_error' )
			: array(
				'mglog_notice' => 'synced',
				'mglog_count'  => (int) $result,
			);

		wp_safe_redirect( add_query_arg( $args, self::page_url() ) );
		exit;
	}

	public static function handle_settings() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'Sorry, you are not allowed to do that.', 'mailgun-email-log' ) );
		}
		check_admin_referer( 'mglog_save_settings' );

		$days = isset( $_POST['mglog_retention_days'] ) ? absint( wp_unslash( $_POST['mglog_retention_days'] ) ) : 0;
		update_option( 'mglog_retention_days', $days, false );

		// The key field is write-only: blank means "keep the saved key".
		if ( ! MGLog_Key::from_constant() ) {
			if ( ! empty( $_POST['mglog_api_key_remove'] ) ) {
				MGLog_Key::delete();
			} elseif ( isset( $_POST['mglog_api_key'] ) ) {
				// Mailgun keys are letters, digits and dashes; drop anything else (stray spaces etc.).
				MGLog_Key::save( preg_replace( '/[^A-Za-z0-9_-]/', '', wp_unslash( $_POST['mglog_api_key'] ) ) ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Sanitized by the character whitelist.
			}
		}

		wp_safe_redirect( add_query_arg( 'mglog_notice', 'saved', self::page_url() ) );
		exit;
	}

	public static function render() {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only view param.
		$message_id = isset( $_GET['message'] ) ? absint( $_GET['message'] ) : 0;

		echo '<div class="wrap mglog">';
		if ( $message_id ) {
			self::render_detail( $message_id );
		} else {
			self::render_list();
		}
		echo '</div>';
	}

	private static function render_notices() {
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- Display-only params set by our own redirects.
		$notice = isset( $_GET['mglog_notice'] ) ? sanitize_key( wp_unslash( $_GET['mglog_notice'] ) ) : '';
		$count  = isset( $_GET['mglog_count'] ) ? absint( $_GET['mglog_count'] ) : 0;
		// phpcs:enable

		$last = get_option( 'mglog_last_sync' );

		if ( 'synced' === $notice ) {
			/* translators: %s: number of events */
			$text = sprintf( _n( 'Sync complete: %s new event.', 'Sync complete: %s new events.', $count, 'mailgun-email-log' ), number_format_i18n( $count ) );
			printf( '<div class="notice notice-success is-dismissible"><p>%s</p></div>', esc_html( $text ) );
		} elseif ( 'saved' === $notice ) {
			printf( '<div class="notice notice-success is-dismissible"><p>%s</p></div>', esc_html__( 'Settings saved.', 'mailgun-email-log' ) );
		}

		if ( 'sync_error' === $notice && ( ! is_array( $last ) || empty( $last['error'] ) ) ) {
			printf( '<div class="notice notice-warning is-dismissible"><p>%s</p></div>', esc_html__( 'Sync didn’t run because another sync is already in progress. Try again in a minute.', 'mailgun-email-log' ) );
		}

		if ( is_array( $last ) && ! empty( $last['error'] ) ) {
			printf(
				'<div class="notice notice-error"><p><strong>%s</strong> %s</p></div>',
				esc_html__( 'Last sync failed:', 'mailgun-email-log' ),
				esc_html( $last['error'] )
			);
		}

		if ( MGLog_Capture::is_api_mode() && ! self::open_tracking_enabled() ) {
			printf(
				'<div class="notice notice-info"><p>%s</p></div>',
				esc_html__( 'Open tracking is turned off in Settings → Mailgun, so opens won’t be recorded. Delivery and failures are still tracked.', 'mailgun-email-log' )
			);
		}
	}

	/**
	 * Mirrors how the Mailgun plugin sets o:tracking-opens in API mode.
	 */
	private static function open_tracking_enabled() {
		if ( defined( 'MAILGUN_TRACK_OPENS' ) ) {
			return in_array( strtolower( (string) MAILGUN_TRACK_OPENS ), array( '1', 'yes', 'true', 'htmlonly' ), true );
		}
		$options = get_option( 'mailgun' );
		return is_array( $options ) && ! empty( $options['track-opens'] );
	}

	private static function render_list() {
		require_once MGLOG_PLUGIN_DIR . 'includes/class-mglog-list-table.php';

		$table = new MGLog_List_Table();
		$table->prepare_items();

		$last      = get_option( 'mglog_last_sync' );
		$last_time = is_array( $last ) && ! empty( $last['time'] ) ? (int) $last['time'] : 0;
		$next_time = wp_next_scheduled( MGLog_Poller::SYNC_HOOK );
		?>
		<h1 class="wp-heading-inline"><?php esc_html_e( 'Mailgun Email Log', 'mailgun-email-log' ); ?></h1>
		<hr class="wp-header-end">
		<?php self::render_notices(); ?>

		<div class="mglog-sync">
			<p>
				<?php
				if ( $last_time ) {
					/* translators: %s: human time difference, e.g. "5 mins" */
					printf( esc_html__( 'Last synced with Mailgun %s ago.', 'mailgun-email-log' ), esc_html( human_time_diff( $last_time ) ) );
				} else {
					esc_html_e( 'Not synced with Mailgun yet.', 'mailgun-email-log' );
				}
				if ( $next_time ) {
					echo ' ';
					/* translators: %s: human time difference */
					printf( esc_html__( 'Next automatic sync in %s.', 'mailgun-email-log' ), esc_html( human_time_diff( $next_time ) ) );
				}
				?>
			</p>
			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
				<input type="hidden" name="action" value="mglog_sync_now">
				<?php wp_nonce_field( 'mglog_sync_now' ); ?>
				<?php submit_button( __( 'Sync now', 'mailgun-email-log' ), 'secondary', 'submit', false ); ?>
			</form>
		</div>

		<?php $table->views(); ?>
		<form method="get">
			<input type="hidden" name="page" value="<?php echo esc_attr( self::SLUG ); ?>">
			<?php
			// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Preserve the current view tab when searching.
			$view = isset( $_GET['view'] ) ? sanitize_key( wp_unslash( $_GET['view'] ) ) : '';
			if ( $view ) {
				printf( '<input type="hidden" name="view" value="%s">', esc_attr( $view ) );
			}
			$table->search_box( __( 'Search emails', 'mailgun-email-log' ), 'mglog-search' );
			$table->display();
			?>
		</form>

		<h2><?php esc_html_e( 'Settings', 'mailgun-email-log' ); ?></h2>
		<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
			<input type="hidden" name="action" value="mglog_save_settings">
			<?php wp_nonce_field( 'mglog_save_settings' ); ?>
			<table class="form-table" role="presentation">
				<tr>
					<th scope="row"><label for="mglog_api_key"><?php esc_html_e( 'API key for reading events', 'mailgun-email-log' ); ?></label></th>
					<td><?php self::render_api_key_field(); ?></td>
				</tr>
				<tr>
					<th scope="row"><label for="mglog_retention_days"><?php esc_html_e( 'Keep log entries for', 'mailgun-email-log' ); ?></label></th>
					<td>
						<input type="number" min="0" step="1" class="small-text" id="mglog_retention_days" name="mglog_retention_days" value="<?php echo esc_attr( absint( get_option( 'mglog_retention_days', 0 ) ) ); ?>">
						<?php esc_html_e( 'days', 'mailgun-email-log' ); ?>
						<p class="description"><?php esc_html_e( '0 keeps everything forever. Older entries are deleted once a day.', 'mailgun-email-log' ); ?></p>
					</td>
				</tr>
			</table>
			<?php submit_button( __( 'Save settings', 'mailgun-email-log' ) ); ?>
		</form>
		<?php
	}

	/**
	 * Write-only key field: the saved key is never echoed back, only its
	 * last 4 characters.
	 */
	private static function render_api_key_field() {
		if ( MGLog_Key::from_constant() ) {
			echo '<p>';
			/* translators: %s: last 4 characters of the key */
			printf( esc_html__( 'Set by the MGLOG_APIKEY constant in wp-config.php (ending in %s).', 'mailgun-email-log' ), '<code>' . esc_html( MGLog_Key::hint() ) . '</code>' );
			echo '</p>';
			return;
		}

		$saved = MGLog_Key::is_saved();
		?>
		<input type="password" class="regular-text" id="mglog_api_key" name="mglog_api_key" value="" autocomplete="new-password" spellcheck="false"
			placeholder="<?php echo esc_attr( $saved ? __( 'Leave blank to keep the saved key', 'mailgun-email-log' ) : __( 'Optional', 'mailgun-email-log' ) ); ?>">
		<?php if ( $saved && MGLog_Key::is_unreadable() ) : ?>
			<p class="mglog-warning"><?php esc_html_e( 'The saved key can’t be decrypted (the site’s security salts probably changed). Enter it again.', 'mailgun-email-log' ); ?></p>
		<?php elseif ( $saved ) : ?>
			<p>
				<?php
				/* translators: %s: last 4 characters of the key */
				printf( esc_html__( 'A key ending in %s is saved (encrypted).', 'mailgun-email-log' ), '<code>' . esc_html( MGLog_Key::hint() ) . '</code>' );
				?>
				<label><input type="checkbox" name="mglog_api_key_remove" value="1"> <?php esc_html_e( 'Remove it', 'mailgun-email-log' ); ?></label>
			</p>
		<?php endif; ?>
		<p class="description">
			<?php
			if ( MGLog_Poller::mailgun_has_api_key() ) {
				esc_html_e( 'Not needed: the key from Settings → Mailgun is used. Enter one here only if that key can’t read events (e.g. it’s a domain sending key).', 'mailgun-email-log' );
			} else {
				esc_html_e( 'Required to sync statuses: the Mailgun plugin has no API key (it’s sending via SMTP).', 'mailgun-email-log' );
			}
			echo ' ';
			esc_html_e( 'Use a Mailgun account API key. A key entered here overrides the Mailgun plugin’s key for reading events only. Most secure: put define( \'MGLOG_APIKEY\', \'…\' ); in wp-config.php instead, which keeps it out of the database.', 'mailgun-email-log' );
			?>
		</p>
		<?php
	}

	private static function render_detail( $id ) {
		$message = MGLog_DB::get_message( $id );
		?>
		<p><a href="<?php echo esc_url( self::page_url() ); ?>">&larr; <?php esc_html_e( 'Back to the log', 'mailgun-email-log' ); ?></a></p>
		<?php
		if ( ! $message ) {
			printf( '<div class="notice notice-error"><p>%s</p></div>', esc_html__( 'That log entry no longer exists.', 'mailgun-email-log' ) );
			return;
		}

		$subject = '' !== (string) $message->subject ? $message->subject : __( '(no subject)', 'mailgun-email-log' );
		$rows    = array(
			__( 'Sent', 'mailgun-email-log' )               => esc_html( self::format_time( $message->created_at ) ),
			__( 'Status', 'mailgun-email-log' )             => self::status_badge( $message ),
			__( 'From', 'mailgun-email-log' )               => esc_html( $message->from_addr ),
			__( 'To', 'mailgun-email-log' )                 => esc_html( $message->to_addr ),
			__( 'Cc', 'mailgun-email-log' )                 => esc_html( $message->cc ),
			__( 'Bcc', 'mailgun-email-log' )                => esc_html( $message->bcc ),
			__( 'Tags', 'mailgun-email-log' )               => esc_html( $message->tags ),
			__( 'Delivered', 'mailgun-email-log' )          => esc_html( $message->delivered_at ? self::format_time( $message->delivered_at ) : '' ),
			__( 'First opened', 'mailgun-email-log' )       => esc_html( $message->opened_at ? self::format_time( $message->opened_at ) . ' (' . number_format_i18n( $message->open_count ) . ' total)' : '' ),
			__( 'First clicked', 'mailgun-email-log' )      => esc_html( $message->clicked_at ? self::format_time( $message->clicked_at ) . ' (' . number_format_i18n( $message->click_count ) . ' total)' : '' ),
			__( 'Error', 'mailgun-email-log' )              => esc_html( $message->error ),
			__( 'Sent via', 'mailgun-email-log' )           => esc_html( strtoupper( $message->transport ) ),
			__( 'Mailgun Message-ID', 'mailgun-email-log' ) => '<code>' . esc_html( $message->message_id ) . '</code>',
		);
		?>
		<h1><?php echo esc_html( $subject ); ?></h1>
		<table class="widefat striped mglog-detail">
			<tbody>
			<?php foreach ( $rows as $label => $value ) : ?>
				<?php
				if ( '' === $value || '<code></code>' === $value ) {
					continue;
				}
				?>
				<tr>
					<th scope="row"><?php echo esc_html( $label ); ?></th>
					<td><?php echo $value; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Each value escaped above. ?></td>
				</tr>
			<?php endforeach; ?>
			</tbody>
		</table>

		<h2><?php esc_html_e( 'Mailgun events', 'mailgun-email-log' ); ?></h2>
		<?php
		$events = MGLog_DB::get_events( $message->id );
		if ( ! $events ) {
			echo '<p>' . esc_html__( 'No events from Mailgun yet. They’re pulled every 15 minutes, or use “Sync now” on the log page.', 'mailgun-email-log' ) . '</p>';
			return;
		}
		?>
		<table class="widefat striped">
			<thead>
				<tr>
					<th><?php esc_html_e( 'Time', 'mailgun-email-log' ); ?></th>
					<th><?php esc_html_e( 'Event', 'mailgun-email-log' ); ?></th>
					<th><?php esc_html_e( 'Recipient', 'mailgun-email-log' ); ?></th>
					<th><?php esc_html_e( 'Details', 'mailgun-email-log' ); ?></th>
				</tr>
			</thead>
			<tbody>
			<?php foreach ( $events as $event ) : ?>
				<tr>
					<td><?php echo esc_html( self::format_time( $event->occurred_at ) ); ?></td>
					<td>
						<span class="mglog-event mglog-event--<?php echo esc_attr( $event->event ); ?>"><?php echo esc_html( ucfirst( $event->event ) ); ?></span>
						<?php if ( $event->severity ) : ?>
							<span class="description">(<?php echo esc_html( $event->severity ); ?>)</span>
						<?php endif; ?>
					</td>
					<td><?php echo esc_html( $event->recipient ); ?></td>
					<td><?php echo esc_html( $event->details ); ?></td>
				</tr>
			<?php endforeach; ?>
			</tbody>
		</table>
		<?php
	}
}
