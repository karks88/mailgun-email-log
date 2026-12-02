<?php
/**
 * Plugin Name: Mailgun Email Log
 * Description: Add-on for the official Mailgun plugin (required). Keeps a permanent log of every email it sends, with delivery, open and click status pulled from Mailgun's Events API (Mailgun itself only keeps a few days of logs).
 * Version: 1.0.2
 * Author: Eric Karkovack
 * Author URI: https://karks.com
 * Text Domain: mailgun-email-log
 * Requires at least: 6.5
 * Requires PHP: 7.4
 * Requires Plugins: mailgun
 * License: GPL v3 or later
 * License URI: https://www.gnu.org/licenses/gpl-3.0.html
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

define( 'MGLOG_VERSION', '1.0.2' );
define( 'MGLOG_DB_VERSION', '1.0.0' );
define( 'MGLOG_PLUGIN_FILE', __FILE__ );
define( 'MGLOG_PLUGIN_DIR', plugin_dir_path( __FILE__ ) );
define( 'MGLOG_PLUGIN_URL', plugin_dir_url( __FILE__ ) );

// None of these reference a Mailgun plugin symbol at load time, so they're
// safe to include before the Mailgun plugin's own main file has loaded.
require_once MGLOG_PLUGIN_DIR . 'includes/class-mglog-db.php';
require_once MGLOG_PLUGIN_DIR . 'includes/class-mglog-key.php';
require_once MGLOG_PLUGIN_DIR . 'includes/class-mglog-capture.php';
require_once MGLOG_PLUGIN_DIR . 'includes/class-mglog-poller.php';
require_once MGLOG_PLUGIN_DIR . 'includes/class-mglog-admin.php';

register_activation_hook( __FILE__, array( 'MGLog_DB', 'install' ) );
register_deactivation_hook( __FILE__, array( 'MGLog_Poller', 'unschedule' ) );

/**
 * Boot on plugins_loaded: "mailgun-email-log/..." sorts before "mailgun/..."
 * ('-' < '/'), so this file loads before the Mailgun plugin's and can only
 * check for it once every active plugin has been included.
 */
function mglog_boot() {
	MGLog_DB::maybe_upgrade();
	MGLog_Poller::init();

	if ( is_admin() ) {
		MGLog_Admin::init();
	}

	// Without the Mailgun plugin there are no Mailgun events to match, so
	// don't log (or tag) mail at all.
	if ( class_exists( 'Mailgun' ) ) {
		MGLog_Capture::init();
	}
}
add_action( 'plugins_loaded', 'mglog_boot' );
