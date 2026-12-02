=== Mailgun Email Log ===
Contributors: karks
Requires at least: 6.5
Tested up to: 7.1
Requires PHP: 7.4
Stable tag: 1.0.2
License: GPLv3 or later
License URI: https://www.gnu.org/licenses/gpl-3.0.html

An add-on for the official Mailgun plugin: keeps a permanent log of the emails it sends, with delivered, opened, clicked and failed status.

== Description ==

**Requires the official Mailgun for WordPress plugin:** https://wordpress.org/plugins/mailgun/

This is an add-on, not a mailer. It doesn't send email or connect to Mailgun by itself. It logs the emails the Mailgun plugin sends and reads your Mailgun API key, domain and region from that plugin's settings (Settings → Mailgun) or its `MAILGUN_*` wp-config constants. WordPress won't let you activate this plugin unless the Mailgun plugin is installed and active.

Mailgun keeps only a few days of event logs. This plugin records every email sent through the Mailgun plugin (API or SMTP mode) in your own database. Every 15 minutes it pulls delivery, open, click, failure, unsubscribe and spam-complaint events from Mailgun's Events API.

* Tools → Mailgun Log lists every email with its current status and open/click counts, with search and filters.
* Click a subject to see that email's full Mailgun event timeline.
* A dashboard widget shows the 10 most recent emails and their status (it can be hidden in Screen Options).
* "Sync now" pulls events immediately.
* Optional retention period (default: keep forever).

Events are matched with a Mailgun custom variable (`mglog_id`) added to each outgoing message. Mailgun only reports opens and clicks when tracking is turned on in Settings → Mailgun or on the Mailgun domain.

Status sync uses polling only (no webhooks), so it also works on local and development sites.

== Installation ==

1. Install, activate and configure the official Mailgun plugin (https://wordpress.org/plugins/mailgun/).
2. Upload and activate Mailgun Email Log.
3. Send an email. It appears under Tools → Mailgun Log, and its status updates as Mailgun reports events.

= API key =

Reading events needs a Mailgun account API key. If the Mailgun plugin sends via the HTTP API, its key is used automatically. If it sends via SMTP (which has no API key), or its key is a domain sending key (send-only), provide a key for reading events in one of two ways:

* Most secure: add `define( 'MGLOG_APIKEY', 'your-key' );` to wp-config.php. The key never touches the database.
* Or enter it under Tools → Mailgun Log → Settings. It's stored encrypted with a key derived from your site's security salts, so a database export or backup alone doesn't reveal it. The saved key is never shown again; only its last 4 characters are. If the salts change, re-enter the key.

The key is only ever sent to Mailgun's own API (api.mailgun.net or api.eu.mailgun.net) over HTTPS.

Only emails sent after activation are logged.

== Changelog ==

= 1.0.2 =
* New: an API key for reading events can be set under Tools → Mailgun Log → Settings (stored encrypted) or with the MGLOG_APIKEY constant. This makes status syncing work when the Mailgun plugin sends via SMTP, or uses a send-only key.
* Sync errors caused by a rejected key now explain which kind of key is needed.

= 1.0.1 =
* Readme and plugin description now make clear that the official Mailgun plugin is required.
* Readme: added an Installation section and documented the dashboard widget.

= 1.0.0 =
* Initial release.
