=== Emerge Mail – SMTP, Newsletters & Email Marketing ===
Contributors: redigit
Tags: smtp, newsletter, email-marketing, gmail, transactional-email
Requires at least: 5.9
Tested up to: 7.1
Requires PHP: 8.1
Stable tag: 2.0.0
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Send WordPress email and newsletters through your own Gmail, Microsoft 365, SES or SMTP with a free Emerge account: 300 emails/day, bounces handled.

== Description ==

Emerge Mail connects your WordPress site to [Emerge](https://emerge-email.com/), an email platform that sends through the email accounts you already own. Your site's email — password resets, WooCommerce receipts, form notifications — and newsletters to your own contacts go out through your Gmail, Microsoft 365, Amazon SES, SMTP, SendGrid, Mailgun or Brevo account. No shared sending servers, no per-contact pricing.

Emerge is a hosted service, so an Emerge account is required to send. It's free for up to 300 emails a day; [paid plans](https://emerge-email.com/pricing) raise the limits. Until you connect, the plugin leaves WordPress's email as it was.

= Site email through your own accounts =

* **Every `wp_mail()` goes out through your senders**, with the SPF, DKIM and DMARC alignment of a real mailbox.
* **Bounces and spam complaints come back to WordPress** from every sender, Gmail included — no webhooks to set up.
* **Email is never lost.** If Emerge can't take an email, WordPress's default mail delivers it.
* **Site email isn't tracked.** Opens and clicks are tracked for campaigns only.

= Newsletters & campaigns =

Formerly the Emerge Campaigns plugin, now built in:

* **Contacts from your WordPress audience** — users, commenters, WooCommerce and Easy Digital Downloads customers, Contact Form 7, Gravity Forms, MailPoet and more — synced to Emerge.
* **Block-editor email templates** with merge tags, and Query Loop blocks for recent posts.
* **Campaigns and recurring newsletters** to your Emerge segments — schedule, pause and resume.
* **Automations** that email a segment when a post is published, or welcome each new user.
* **Subscribe forms** — a shortcode, block or widget, with double opt-in through Emerge.

= Also included, with or without an account =

* **Quiet admin notifications** — stop the WordPress self-notifications you don't want; they're recorded in the Activity Log instead.
* **Activity Log** of fallbacks, send errors, bounces and suppressed notifications.
* **For developers** — every bounce fires `emerge_mail_bounce_received`; set an `X-Emerge-Mail-Ref` header on a send and it comes back as `client_ref`.

Upgrading from Emerge Mail 1.x, or moving from Emerge Campaigns? See the FAQ below.

== Installation ==

1. Install **Emerge Mail** from the Plugins screen (or upload the `emerge-mail` folder to `/wp-content/plugins/`) and activate it.
2. Open **Emerge Mail** in the WordPress admin sidebar.
3. Click **Connect Emerge**, sign in to (or create) a free Emerge account, and approve the connection.
4. In Emerge, add a sender — Gmail, Microsoft 365, Amazon SES, SMTP, SendGrid, Mailgun or Brevo.
5. Back in WordPress, send yourself a test with the send button next to a sender on the **Senders** screen. Every `wp_mail()` now routes through Emerge.
6. Optional: turn on **Newsletters & campaigns** under **Emerge Mail → Settings**.

== Frequently Asked Questions ==

= Do I need an Emerge account? =

Yes, to send. Emerge does the sending, tracking and bounce handling, and it's free for up to 300 emails a day. Without a connection the plugin doesn't touch your site's email — WordPress delivers it as usual — though admin-notification suppression and the Activity Log still work.

= Does Emerge send through its own servers? =

No. Emerge sends through the sender accounts you connect to it — your Gmail, Microsoft 365, SES, SMTP, SendGrid, Mailgun or Brevo account — so your email keeps your own domain's reputation and authentication.

= What happens when I reach my Emerge plan's daily limit? =

Site email falls back to WordPress's default mail, so password resets and receipts still go out. Campaign emails over the limit are held and sent the next day.

= I used SMTP, Gmail or another provider in Emerge Mail 1.x. What changes? =

Nothing breaks in 2.0: your connections keep sending, and once you connect Emerge they become the fallback. You can't add new ones, and 2.1 removes them — so connect Emerge and add the same accounts as senders there before upgrading to 2.1. A notice on your Dashboard reminds you until you do.

= I use Emerge Campaigns. What happens to it? =

Emerge Campaigns is now part of Emerge Mail. Connect Emerge, then click **Switch to Emerge Mail**: it moves your contacts, segments, templates, campaigns, automations and settings, and deactivates Emerge Campaigns. After that it's safe to delete Emerge Campaigns — your data stays with Emerge Mail, and subscribe forms and links in emails you've already sent keep working.

= Can I stop using Emerge later? =

Yes. Disconnect Emerge any time and WordPress's own mail takes over. Your contacts can be exported from Emerge as a CSV, and your templates and campaigns stay in WordPress.

= Does this work with WooCommerce, Contact Form 7, WPForms, etc.? =

Yes. Anything that uses `wp_mail()` — which is virtually every WordPress plugin that sends email — works without modification.

= Can I customize the From name and Reply-To? =

Yes. Set the From name under **Emerge Mail → Senders → Sender settings** (blank uses your site title), and optionally set Reply-To to your admin email. The From address is the Emerge sender's.

= How do I act on a bounce from my own plugin or code? =

Hook the `emerge_mail_bounce_received` action. It fires once per bounce or complaint with a uniform payload: `email`, `disposition` (`hard` / `soft` / `complaint`), `type`, `subject`, `mailbox`, `from`, `provider`, `reason`, `message_id`, `client_ref`, and `source`. To tie a bounce back to your own records, set an `X-Emerge-Mail-Ref` header on the original `wp_mail()` call — its value comes back as `client_ref`.

= Can I suppress noisy WordPress notifications I don't care about? =

Yes, with or without an Emerge account. Open **Emerge Mail → Settings** and tick the notifications you want stopped. Suppressed notifications are recorded in **Emerge Mail → Activity Log** so you still have an audit trail. End-user notifications (password resets, account changes, new-user welcome) are intentionally not listed — users need those.

= Is `wp_mail` still available to other plugins after activation? =

Yes. `wp_mail` continues to function normally. The plugin only changes how the underlying send is performed.

= How do I remove all stored data on uninstall? =

Deleting the plugin from the Plugins screen runs `uninstall.php`, which removes every stored connection and encrypted credential, the per-site encryption key, the Emerge access key, settings, the Activity Log table, the Newsletters & campaigns tables (contacts, segments, campaigns and their history) and settings, and all scheduled jobs. Email templates are WordPress posts and are left in place. Disconnect Emerge first if you also want the site removed from your Emerge account.

== External services ==

Emerge Mail sends through Emerge (1 below). Nothing is contacted until you click **Connect Emerge**. The other services are used only by sites that set up direct connections before version 2.0, for as long as those connections remain (they are removed in 2.1). By installing and using this plugin you agree to use of these services.

= 1. Emerge (app.emerge-email.com) =

**What it is and what it's used for:** Emerge, the email platform operated by the plugin author. Only used if you click **Connect Emerge** — your site's email then sends through the senders in your Emerge account, counted against your Emerge plan.

**What data is sent, when:**

* When you click **Connect Emerge**, your browser opens `https://app.emerge-email.com/connect/wordpress` with your site's URL and name, a return URL in your WordPress admin, a random state and a PKCE code challenge. You sign in to Emerge (or create an account) and approve the connection there.
* Your site then posts the one-time code, the PKCE verifier, your site's URL and name, the WordPress admin email address and the plugin version to `https://app.emerge-email.com/api/wp/v1/link` and receives an access key, stored locally, encrypted, in `wp_options`.
* While connected, each email your site sends is posted to `https://app.emerge-email.com/api/wp/v1/messages` — recipients, subject, body, attachments, From name and your `X-Emerge-Mail-Ref` header if set — so Emerge can deliver it. Emerge keeps a record of each message (recipient, subject, status) as described in its privacy policy. Your site also reads your plan, usage and senders from `https://app.emerge-email.com/api/wp/v1/account` to show them on the Senders screen, and a sender's send-test button posts your admin email address to `https://app.emerge-email.com/api/wp/v1/senders/{id}/test`.
* Every 10 minutes while connected, your site reads bounces, complaints and unsubscribes for its email and contacts from `https://app.emerge-email.com/api/wp/v1/changes`.
* If you turn on **Newsletters & campaigns**:
  * Your contacts — email address, subscription status, first and last name, and tags for where they came from and the segments they're in — are synced to `https://app.emerge-email.com/api/wp/v1/contacts` (a first full sync, then changes every 10 minutes). The Contacts screen reads them back from there, and audience pickers read your segments from `https://app.emerge-email.com/api/wp/v1/segments`.
  * When a campaign or newsletter sends, its rendered email and the Emerge segment it's addressed to are sent to `https://app.emerge-email.com/api/wp/v1/campaigns`; Emerge picks the recipients, delivers it and records opens, clicks, bounces and unsubscribes, and the plugin reads the campaign's stats back from there.
  * Automations are created and updated at `https://app.emerge-email.com/api/wp/v1/automations` with their name and email content. When a user registers, their email address and name are sent there to enroll them in a "new user registered" automation; when a post is published, a "new post published" automation's rendered email is sent there as a run.
  * If you send subscribe-form signups to an Emerge signup form, each signup's email address is posted to `https://app.emerge-email.com/api/wp/v1/forms/{id}/submit`, and Settings reads your forms from `https://app.emerge-email.com/api/wp/v1/forms`.
  * Emerge acts as your processor for this contact data, under its privacy policy.
* **Disconnect** (in the plugin or in your Emerge account) revokes the key; after that nothing is sent to Emerge.

**Terms and privacy:**

* Terms of Service: <https://emerge-email.com/terms-of-service>
* Privacy Policy: <https://emerge-email.com/privacy-policy>

= 2. Emerge OAuth service (app.emerge-email.com) — direct connections made before 2.0 =

**What it is and what it's used for:** A stateless OAuth proxy operated by the plugin author, used only to keep a Gmail or Microsoft mailbox connected that was set up on the site before 2.0. It brokers the OAuth handshake between your WordPress site and Google or Microsoft, holding the OAuth client secrets that Google and Microsoft would otherwise require every site to register individually.

**What data is sent, when:**

* When you reconnect a Gmail or Microsoft mailbox, your browser is redirected to `https://app.emerge-email.com/oauth/{provider}/authorize` with a PKCE code challenge and a state token generated by your site. No personal data is sent.
* When the provider redirects back, your site posts the authorization code and PKCE verifier to `https://app.emerge-email.com/oauth/{provider}/token` to receive the access and refresh tokens. The tokens are returned directly to your site and stored locally, encrypted, in `wp_options`. The proxy does not persist them.
* When an access token nears expiry, your site posts the refresh token to `https://app.emerge-email.com/oauth/{provider}/refresh` to obtain a new access token. Again, nothing is persisted on the proxy.
* No email content, recipient lists, or message metadata is ever sent to the proxy.

**Terms and privacy:**

* Terms of Service: <https://emerge-email.com/wp-mail/terms-of-service>
* Privacy Policy: <https://emerge-email.com/wp-mail/privacy-policy>

= 3. Google APIs (Gmail) — direct connections made before 2.0 =

**What it is and what it's used for:** Used only by a Gmail mailbox connected on the site before 2.0. While it remains, the plugin sends every `wp_mail()` message directly to the Gmail API (`gmail.googleapis.com`) from your WordPress site. Periodically the plugin also calls the Google OAuth userinfo endpoint (`www.googleapis.com/oauth2/v2/userinfo`) to verify the access token is still valid.

**What data is sent, when:**

* On each `wp_mail()` call routed through a Gmail connection: the full outbound message (To/Cc/Bcc, subject, body, attachments, custom headers) is POSTed to `https://gmail.googleapis.com/gmail/v1/users/me/messages/send` as a base64-encoded RFC822 message. This is what's required for the message to reach the recipient.
* On token validation: a Bearer token is sent to `https://www.googleapis.com/oauth2/v2/userinfo`. No message data is included.

**Terms and privacy:**

* Google Terms of Service: <https://policies.google.com/terms>
* Google Privacy Policy: <https://policies.google.com/privacy>
* Google API Services User Data Policy: <https://developers.google.com/terms/api-services-user-data-policy>

= 4. Microsoft Graph (Outlook / Microsoft 365) — direct connections made before 2.0 =

**What it is and what it's used for:** Used only by a Microsoft mailbox connected on the site before 2.0. While it remains, the plugin sends every `wp_mail()` message directly to Microsoft Graph (`graph.microsoft.com`) from your WordPress site. Periodically the plugin also calls Graph's `/me` endpoint to verify the access token is still valid.

**What data is sent, when:**

* On each `wp_mail()` call routed through a Microsoft connection: the full outbound message (To/Cc/Bcc, subject, body, attachments, custom headers) is POSTed to `https://graph.microsoft.com/v1.0/me/sendMail` as a JSON payload. This is what's required for the message to reach the recipient.
* On token validation: a Bearer token is sent to `https://graph.microsoft.com/v1.0/me`. No message data is included.

**Terms and privacy:**

* Microsoft Services Agreement: <https://www.microsoft.com/en/servicesagreement>
* Microsoft Privacy Statement: <https://privacy.microsoft.com/en-us/privacystatement>

= 5. SendGrid (api.sendgrid.com) — direct connections made before 2.0 =

**What it is and what it's used for:** Used only by a SendGrid connection added on the site before 2.0. The plugin sends every `wp_mail()` message routed through that connection directly to the SendGrid Mail Send API. The connect-time validation also calls SendGrid's `/v3/user/profile` to confirm the API key works.

**What data is sent, when:**

* On each `wp_mail()` call routed through a SendGrid connection: the outbound message (recipients, subject, body, attachments, custom headers) is POSTed to `https://api.sendgrid.com/v3/mail/send` as a JSON payload.
* On connect: an authenticated GET is sent to `https://api.sendgrid.com/v3/user/profile` to validate the API key. No message data is included.

**Terms and privacy:**

* SendGrid Terms: <https://www.twilio.com/legal/tos>
* SendGrid Privacy Statement: <https://www.twilio.com/legal/privacy>

= 6. Mailgun (api.mailgun.net or api.eu.mailgun.net) — direct connections made before 2.0 =

**What it is and what it's used for:** Used only by a Mailgun connection added on the site before 2.0. The plugin sends every `wp_mail()` message routed through that connection directly to the Mailgun Messages API on the region (US or EU) you select at connect time.

**What data is sent, when:**

* On each `wp_mail()` call routed through a Mailgun connection: the outbound message (recipients, subject, body, attachments, custom headers) is POSTed as multipart/form-data to `https://api.mailgun.net/v3/{your-domain}/messages` (or the EU equivalent).
* On connect: an authenticated GET is sent to `/v3/domains/{your-domain}` to validate the API key + domain pairing. No message data is included.

**Terms and privacy:**

* Mailgun Terms of Service: <https://www.mailgun.com/legal/terms/>
* Mailgun Privacy Policy: <https://www.mailgun.com/legal/privacy-policy/>

= 7. Amazon SES (email.{region}.amazonaws.com) — direct connections made before 2.0 =

**What it is and what it's used for:** Used only by an Amazon SES connection added on the site before 2.0. The plugin sends every `wp_mail()` message routed through that connection directly to the SES v2 SendEmail API in the AWS region you select at connect time. Requests are signed with AWS Signature V4 using the IAM credentials you provided.

**What data is sent, when:**

* On each `wp_mail()` call routed through a SES connection: the outbound message (recipients, subject, body, custom headers) is POSTed to `https://email.{region}.amazonaws.com/v2/email/outbound-emails` as a JSON payload.
* On connect: a signed GET is sent to `/v2/email/account` in the same region to validate the credentials. No message data is included.
* If you enable bounce handling for SES: when Amazon SNS posts its one-time subscription confirmation to your site's webhook endpoint, the plugin completes the handshake by sending a GET to the `SubscribeURL` that Amazon includes (validated to only ever request `amazonaws.com` hosts). No message data is included. Thereafter SNS posts bounce/complaint notifications to your endpoint; the plugin does not initiate those.

**Terms and privacy:**

* AWS Customer Agreement: <https://aws.amazon.com/agreement/>
* AWS Privacy Notice: <https://aws.amazon.com/privacy/>

= 8. Brevo (api.brevo.com) — direct connections made before 2.0 =

**What it is and what it's used for:** Used only by a Brevo connection added on the site before 2.0. The plugin sends every `wp_mail()` message routed through that connection directly to the Brevo Transactional Email API.

**What data is sent, when:**

* On each `wp_mail()` call routed through a Brevo connection: the outbound message (recipients, subject, body, attachments, custom headers) is POSTed to `https://api.brevo.com/v3/smtp/email` as a JSON payload.
* On connect: an authenticated GET is sent to `https://api.brevo.com/v3/account` to validate the API key. No message data is included.

**Terms and privacy:**

* Brevo Terms of Use: <https://www.brevo.com/legal/termsofuse/>
* Brevo Privacy Policy: <https://www.brevo.com/legal/privacypolicy/>

= 9. Your own SMTP server (Generic SMTP) — direct connections made before 2.0 =

**What it is and what it's used for:** Used only by a Generic SMTP connection added on the site before 2.0. The plugin opens an SMTP connection to whatever host:port you specify, authenticates with the username and password you provide, and sends `wp_mail()` messages via SMTP. WordPress's bundled PHPMailer library handles the SMTP protocol.

**What data is sent, when:**

* On each `wp_mail()` call routed through this connection: the outbound message (recipients, subject, body, attachments, custom headers) is transmitted over SMTP to your configured host.
* On connect: PHPMailer opens the SMTP connection, runs EHLO + STARTTLS (if enabled), and authenticates — no message is sent.

**Terms and privacy:** Determined by whichever SMTP server you choose to connect to. This plugin does not introduce any third-party SMTP relay; you control the destination.

== Screenshots ==

1. Senders: your Emerge account (workspace, plan and usage) and its senders, each with a send-test button.
2. Connect Emerge: sign in to or create a free Emerge account and approve the connection.
3. Settings: Newsletters & campaigns, admin-notification suppression, and bounces & complaints.
4. Campaigns: one-time campaigns and recurring newsletters, sent to Emerge segments.
5. Contacts: your Emerge contacts, searchable and filterable by status and segment.
6. Activity Log: fallbacks, send errors, bounces and suppressed notifications, with filters and search.

== Changelog ==

= 2.0.0 =
Emerge Mail now sends through Emerge — a free account covers up to 300 emails a day — and Emerge Campaigns is built in.

* New: **Connect Emerge.** Your site's email goes out through the senders in your Emerge account (Gmail, Microsoft 365, Amazon SES, SMTP, SendGrid, Mailgun or Brevo). The Senders screen shows your plan, usage and senders, each with its own send-test button. If Emerge can't take an email — plan limit reached, sending paused, no sender yet, or Emerge unreachable — WordPress's default mail delivers it, and the Activity Log records that it did.
* New: bounces and spam complaints for email Emerge sends come back to WordPress every 10 minutes, from every sender, Gmail included — no webhooks to set up. They're logged in the Activity Log and fired through `emerge_mail_bounce_received`, with your `X-Emerge-Mail-Ref` returned as `client_ref`.
* New: **Newsletters & campaigns** — formerly the Emerge Campaigns plugin. Once connected, turn it on under Settings: contacts from your site sync to Emerge; block-editor templates; one-time campaigns and recurring newsletters sent to Emerge segments; "new post published" and "new user registered" automations that run in Emerge; subscribe forms and blocks that can send signups to an Emerge signup form with double opt-in; and a Contacts screen listing your Emerge contacts.
* New: **Switch from Emerge Campaigns.** On sites with the Emerge Campaigns plugin, one click (after connecting Emerge) moves its contacts, segments, templates, campaigns, automations and settings into Emerge Mail and deactivates it; afterwards it's safe to delete. Your subscribe forms and blocks, and the links in emails you've already sent, keep working.
* Changed: **sending now needs an Emerge account.** Direct connections set up in earlier versions (Gmail, Microsoft, SendGrid, Mailgun, Amazon SES, Brevo, SMTP) keep sending — as the fallback once Emerge is connected, or on their own until it is — but new ones can't be added, and **version 2.1 removes them**. A Dashboard notice says so until you connect.
* Changed: without an Emerge connection, the plugin doesn't change how WordPress sends email. Admin-notification suppression and the Activity Log work either way.
* Changed: email Emerge sends is listed in Emerge (Messages) with its delivery status. The Activity Log keeps what only your site knows — fallbacks, send errors, bounces and suppressed notifications — and links to Messages.
* Changed: Settings has one **Bounces & complaints** section. With Emerge connected, Emerge decides which addresses are suppressed; the "stop sending to undeliverable addresses" option applies to email sent without Emerge. Provider bounce-webhook and Gmail-script setup now lives on the Senders page in Emerge.
* Removed: the daily usage report the plugin sent to redigit.net.
* For Emerge Campaigns users: segments are tags on Emerge contacts (the Segments screen is gone; `emerge_campaigns_add_to_segment` and `emerge_campaigns_remove_from_segment` take a tag name as well as a segment id); the subscribe webhook and its API key are gone (use Emerge's contacts API, `POST /api/v1/contacts`, or a webhook-triggered automation in Emerge); opens and clicks are tracked by Emerge (tracking links in emails sent earlier still work but no longer record); sending speed is set in Emerge, replacing the per-minute cap and auto-pause; and the "add new contacts to the current issue when unchanged" newsletter rule is gone.
* Fix: plain-text emails no longer lose `<https://…>` links — WordPress wraps password-reset links that way, and they were being stripped as if they were HTML tags.

= 1.5.9 =
* New: Throttle now has two modes — **Always** (rotate on every email, as before) and **Only when bulk sending** (rotate only when emails go out less than 10 seconds apart, so occasional emails keep using the first connection; adjustable with the `emerge_mail_bulk_interval` filter). Existing throttle settings keep the Always behaviour.
* Changed: minimum WordPress version lowered to 5.9 (the first release compatible with the plugin's PHP 8.1 requirement); tested up to WordPress 7.1.3.

= 1.5.8 =
* Changed: moved documentation, terms, and privacy policy links to emerge-email.com, and the OAuth proxy to app.emerge-email.com.

= 1.5.7 =
* Fix: the Gmail bounce-forwarder Apps Script no longer reports policy/spam rejections ("message rejected / blocked", status class 5.7.x) as hard bounces — only clear 4.x (soft) and 5.x (hard) delivery failures are forwarded, so a valid address blocked on reputation grounds isn't wrongly suppressed or deleted.
* Fix: the Gmail bounce-forwarder Apps Script now also records delivery-delay notifications (transient "delivery incomplete" DSNs, e.g. a recipient server timing out) as soft bounces — previously only final failures were logged, so these transient problems never appeared in the Activity Log.
* Fix: repeated soft bounces now reliably promote to a hard bounce. Promotion counts soft bounces within a trailing 30-day window instead of a streak since the last successful send — the streak never accumulated for Gmail and other transports that accept a message before bouncing it, so persistently failing addresses were never suppressed.
* Note: re-paste the Gmail script from Email Settings → Bounce handling to pick up both Gmail changes above.

= 1.5.6 =
* Fix: connecting Gmail or Microsoft via the popup now reliably saves the connection and refreshes the settings page. The popup completes on your own site (same origin) instead of a cross-origin bridge, so it survives the provider consent screen severing the popup's link to the opener.

= 1.5.5 =
* Changed: prepared the Gmail and Microsoft OAuth sign-in flow for forward-compatibility with an updated shared OAuth proxy.
* New: an optional, dismissible tip about the companion plugin Emerge Campaigns, shown only when it isn't already installed.

= 1.5.4 =
* New: search the Activity Log by recipient address — a "Search email" box that matches on the Recipient column, alongside the existing severity/type/provider filters.
* Fix: the Gmail bounce-forwarder Apps Script now records one bounce per recipient per run and skips threads it has already processed, so Gmail's repeated delivery retries for a soft-bounced address no longer log several soft bounces (which reached the repeated-soft threshold too quickly). Re-paste the script from Email Settings → Bounce handling to pick up the change.

= 1.5.3 =
* Fix: reconnecting an OAuth account no longer resets its From email, label, or Enabled state.
* Fix: a transient API auth error (401/403) no longer parks an API-key connection as Expired on the first failure — it cools down and retries, and is marked Expired only after repeated failures (`emerge_mail_max_auth_failures`, default 3).

= 1.5.2 =
* New: repeated soft bounces are promoted to a hard bounce — after 5 in a row (by default) with no delivery in between, so the address joins the suppression set. Resets on any success; tune or disable via `emerge_mail_soft_bounce_promotion_threshold`.
* New: an "Un-mark" link on the promotion row in the Activity Log reverses it, so a wrongly-suppressed address can send again.

= 1.5.1 =
* New: opt-in delivery suppression — block `wp_mail()` to hard-bounced or complained addresses (returns false via `wp_mail_failed`). Off by default.
* Changed: Connections "Active" radio is now a per-connection Enabled checkbox.
* Changed: two-tier log retention — general rows 30 days, hard bounces and complaints 365 days.
* Changed: inbound bounces are recorded only when they correlate to a logged send (`emerge_mail_record_uncorrelated_bounces` to override).
* Fix: Throttle toggle hidden below two enabled connections; OAuth popup self-closes and refreshes reliably.

= 1.5.0 =
* New: bounce & complaint tracking for SendGrid, Mailgun, Brevo, Amazon SES, and Gmail via one auto-detecting webhook (SES over SNS; Gmail via an Apps Script), classified and recorded in the Activity Log.
* New: `emerge_mail_bounce_received` action fires for send-time and webhook bounces with a uniform payload; set an `X-Emerge-Mail-Ref` header to correlate a bounce to your own record.
* Changed: "Email Controls" renamed to "Email Settings".
* Changed: options and cron jobs renamed from `emerge_` to `emerge_mail_` — migrated in place on upgrade.

= 1.4.0 =
* New: Activity Log unifies all mail activity — successful sends logged alongside suppressions, send errors, and bounces, with Provider/Mailbox/From columns and a provider filter.
* New: `emerge_mail_log_sends` filter to disable logging of successful sends.
* New: Reconnect on an Expired API-key connection re-validates the saved key in place and reactivates it if valid.
* Changed: "Bulk sending" renamed to "Throttle connections" — rotates across all mailboxes when on; burst detection removed.
* Changed: post-error connection cooldown raised from 10 minutes to 1 hour.
* Changed: default log retention lowered from 30 days to 10 days (`emerge_mail_log_retention_days`).
* Changed: send-error/bounce logging and the bounce classifier are now standard; the `EMERGE_MAIL_PRO` gate is removed.
* Fix: a successful send (including Send test) clears a stuck "Expired" status back to "Active".
* Fix: the dashboard failure notice names the provider and auth type, so failures are unambiguous when connections share an email.
* Removed: the unsafe "Other admin notices" catch-all in Email Controls (it could suppress admin password resets).

= 1.3.0 =
* New: SendGrid, Mailgun, Amazon SES (Sigv4, no AWS SDK), Brevo, and Generic SMTP (PHPMailer) providers.
* New: per-provider connect forms — credentials are validated against the provider before being persisted.
* Changed: failover and throttle mix-and-match freely across OAuth and API-key providers.
* Changed: bounce classifier extended with provider-specific patterns for all five new providers.
* Changed: token-refresh scheduler skips API-key connections; they're marked `expired` on 401/403.

= 1.2.0 =
* New: Status column on the connections list (Active / Cooldown / Expired).
* New: Reconnect action on expired connections — re-runs OAuth and upserts tokens in place.
* Fix: settings form "link expired" error on sites also running Emerge Campaigns; admin handlers are now page-scoped.
* Changed: form-submit triggers and nonce actions renamed from `emerge_*` to `emerge_mail_*` to avoid collisions.

= 1.1.0 =
* New: "Other admin notices" catch-all suppression in Email Controls (`emerge_mail_suppress_other_admin` filter).
* New: unified Activity Log replaces the Suppression Log (suppressions, send errors, bounces in one table).
* New (pro): synchronous bounce detection and provider send-error logging (`send.bounce.*` / `send.error.*`).
* New: `emerge_mail_event_logged` and `emerge_mail_after_send_attempt` actions; pro gate via `EMERGE_MAIL_PRO`.
* Changed: `wp_mail()` return reflects failure type — transport errors fall back to default mail, recipient bounces return `false` (`emerge_mail_fallback_on_failure` filter).
* Changed: connection-failure admin notice scoped to Dashboard and Plugins screens.
* Schema: `emerge_suppression_log` renamed to `emerge_mail_event_log` with new columns; migrated in place.

= 1.0.0 =
* Initial release.
* OAuth connections to Gmail and all Microsoft account types.
* Multiple mailboxes with active-first routing, automatic failover, and per-connection cooldown.
* Optional throttle that rotates connections, per-connection From override, configurable Sender settings.
* Full `wp_mail` mapping (attachments, Cc/Bcc, multipart, address lists, non-UTF-8, RFC 2047).
* Send-test per connection; Email Controls page; Suppression Log with 30-day pruning.
* Hourly token maintenance (Action Scheduler / WP-Cron); safe fallback to default mail.
* Filter hooks for cooldown, HTTP timeouts, token refresh, MIME output, suppression catalog, and log retention.

== Upgrade Notice ==

= 2.0.0 =
Sending now goes through a free Emerge account (up to 300 emails/day). Existing email connections keep working until 2.1 removes them — connect Emerge and add them as senders there. Emerge Campaigns is built in: connect Emerge, then switch.

= 1.5.9 =
Adds an "Only when bulk sending" throttle mode. Existing throttle settings are unchanged. No action needed.