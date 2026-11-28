=== ShivBodh Mail ===
Contributors: shivbodh
Tags: smtp, email, email log, mail, failover
Requires at least: 6.2
Tested up to: 7.1
Requires PHP: 7.4
Stable tag: 1.0.0
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Reliable email delivery for WordPress: SMTP and 20 email services, backup connections, smart routing, retry queue, email log, reports and instant alerts.

== Description ==

ShivBodh Mail replaces how WordPress hands over email (wp_mail) without touching WordPress core, WooCommerce, Elementor or form plugins. They keep building their emails as before; ShivBodh Mail only changes how the finished email leaves the site.

= Sending =
* Mailers: Other SMTP (with presets), PHP mail, Zoho ZeptoMail, Brevo, Amazon SES, Gmail / Google Workspace (API), Microsoft 365 / Outlook (Graph), Zoho Mail (API), Mailgun, SendGrid, Postmark, Resend, SMTP2GO, Mailjet, SparkPost, Elastic Email, MailerSend, Mandrill, SendLayer, SMTP.com.
* Multiple connections with a primary and ordered backup connections (automatic failover).
* Smart routing: send emails by type, sender plugin, recipient domain, subject, header and more through different connections.
* Retry queue with growing delays, optimized background sending, per-connection rate limits and an automatic pause for failing connections.
* Never sends an email twice when a server accepted it for some recipients.
* From address/name control, Return-Path, Reply-To preservation, plain-text part, Message-ID on your domain.

= Visibility =
* Email log with content, attachments metadata, source plugin, every delivery attempt, SMTP conversation on failures, resend (to the same or another address) and CSV / EML export.
* Delivery events from providers (delivered, bounced, complaints) through webhooks.
* Optional open and click tracking.
* Reports with daily chart, per-connection and per-source numbers, most common errors.
* Weekly summary email and dashboard widget; admin bar warning when emails fail.
* Instant alerts by email, Slack, Microsoft Teams, Discord, Telegram, SMS (Twilio), WhatsApp (Cloud API) and custom webhooks.

= Control =
* Email controls for WordPress core notifications.
* Domain checker for SPF, DKIM, DMARC, MX and reverse DNS.
* One-click import from WP Mail SMTP; settings export/import between sites.
* WP-CLI: `wp sbmail status|connections|test|check|log|log-show|retry|queue-run|import-wpms|mode|chain|purge|domain-check|summary|alert-test`.

= Privacy and security =
* API keys, passwords and tokens are stored encrypted (libsodium) and can be defined in wp-config.php instead.
* Emails with login links, one-time codes or password resets are logged without content and never tracked.
* Integrates with Tools > Export / Erase Personal Data.

== Frequently Asked Questions ==

= Can I keep WP Mail SMTP installed? =
Yes. Import its settings, send a test email, then switch ShivBodh Mail on and deactivate WP Mail SMTP. To go back, switch ShivBodh Mail off and activate WP Mail SMTP again.

= Will updates of WordPress, WooCommerce or Elementor break it? =
ShivBodh Mail uses only the public wp_mail() hooks and WordPress' bundled PHPMailer. It does not change or copy their code.

= Constants =
* `SBM_DISABLE` — switch the plugin off completely.
* `SBM_MODE` — 'on' or 'off', overrides the setting.
* `SBM_CRYPTO_KEY` — own encryption key for stored secrets.
* `SBM_STORAGE_DIR` — folder for attachment copies (outside the web root).
* `SBM_<CONNECTION>_<FIELD>` — any connection setting, e.g. `SBM_ZEPTOMAIL_TOKEN`.

== Changelog ==

= 1.0.0 =
* First release.
