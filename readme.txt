=== Mailgun Email Log ===
Contributors: karks
Requires at least: 6.5
Tested up to: 7.1
Requires PHP: 7.4
Stable tag: 1.0.0
License: GPLv3 or later
License URI: https://www.gnu.org/licenses/gpl-3.0.html

Keeps a permanent log of emails sent through the Mailgun plugin, with delivered / opened / clicked / failed status.

== Description ==

Mailgun keeps only a few days of event logs. This plugin records every email sent through the Mailgun plugin (API or SMTP mode) in your own database, and every 15 minutes pulls delivery, open, click, failure, unsubscribe and spam-complaint events from Mailgun's Events API.

* Tools → Mailgun Log lists every email with its current status, open and click counts, plus search and filters.
* Click a subject to see that email's full Mailgun event timeline.
* "Sync now" pulls events immediately.
* Optional retention period (default: keep forever).

Events are matched with a Mailgun custom variable (`mglog_id`) added to each outgoing message. Mailgun only reports opens and clicks when tracking is turned on in Settings → Mailgun or on the Mailgun domain.

Status sync is polling only (no webhooks), so it also works on local and development sites.

== Changelog ==

= 1.0.0 =
* Initial release.
