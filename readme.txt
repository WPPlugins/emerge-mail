=== Emerge Mail – SMTP, Newsletters & Email Marketing ===
Contributors: redigit
Tags: smtp, newsletter, email-marketing, gmail, transactional-email
Requires at least: 5.9
Tested up to: 7.2
Requires PHP: 8.1
Stable tag: 2.7.1
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Send WordPress email and newsletters through your own Gmail, Microsoft 365, SES or SMTP with a free Emerge account: 300 emails/day, bounces handled.

== Description ==

**Your WordPress email, delivered — and your newsletters, done.**

Emerge Mail connects your site to [Emerge](https://emerge-email.com/), the email platform that sends through the email accounts you already own. Password resets, WooCommerce receipts and form notifications land in the inbox, and newsletters to your own contacts go out from your own address — no shared sending servers, no per-contact pricing.

Connect a free Emerge account in about a minute and you're sending: up to 300 emails a day, free. [Paid plans](https://emerge-email.com/pricing) raise the limits when you grow.

= Email that arrives =

WordPress's built-in mail is often flagged as spam or never arrives. Emerge Mail sends every email your site writes through a real mailbox or email provider — Gmail, Microsoft 365, Amazon SES, SMTP, SendGrid, Mailgun, Brevo, Postmark, Resend, Mailjet, ZeptoMail or Zoho Mail — so it carries your domain's own authentication and reputation.

* **Works with everything.** WooCommerce, Contact Form 7, WPForms, membership plugins — anything that sends email just works.
* **Never lose an email.** If Emerge can't send something, WordPress's own mail delivers it instead.
* **Bounces handled for you.** Bounces and spam complaints come back to your site automatically, from every sender, Gmail included.
* **Private by default.** Your site's own email is never tracked.

= Newsletters and campaigns, built in =

Turn on Newsletters & campaigns and grow an audience from the people already on your site.

* **Contacts from your site** — users, commenters, WooCommerce and Easy Digital Downloads customers, and form plugins like Contact Form 7, Gravity Forms and MailPoet.
* **Design in the block editor** — write emails the way you write posts, with merge tags and your latest posts pulled in.
* **One-time and recurring campaigns** — send now, schedule for later, or set a weekly or monthly newsletter.
* **Live results** — see each campaign go out, with opens, clicks and bounces as they happen.
* **Automations** — email your list when you publish a post, or welcome every new user.
* **Subscribe forms** — a block, shortcode or widget, with double opt-in.
* **Privacy requests handled** — WordPress's Export and Erase Personal Data tools cover your contacts, their email history and what Emerge holds for your site.

= Quieter inbox for you =

Stop the WordPress notifications you don't need — comment moderation, auto-update notices and more. Each one you switch off is kept in the Activity Log instead, with or without an Emerge account.

= Built for developers too =

Every bounce fires the `emerge_mail_bounce_received` action, and an `X-Emerge-Mail-Ref` header on a send comes back with it as `client_ref` — so your own code can act on undeliverable addresses.

A login plugin that gives accounts a placeholder address (for example a social login that shares no email) can flag it with the `emerge_mail_is_placeholder_address` filter (`bool $is_placeholder, string $email`): such an address never becomes a contact, is never sent to Emerge, enrolled in an automation or included in a campaign, and its bounces never delete the account. The `emerge_mail_delete_bounced_user` filter (`bool $delete, WP_User $user, string $email`) can keep an account the hard-bounce cleanup would delete.

== Installation ==

1. Install **Emerge Mail** from the Plugins screen and activate it.
2. Open **Emerge Mail** in your admin sidebar and click **Connect Emerge**.
3. Sign in to Emerge, or create a free account, and approve the connection.
4. Add a sender in Emerge — your Gmail, Microsoft 365, SES, SMTP or email-provider account.
5. Back in WordPress, send yourself a test from **Emerge Mail → Settings** (Sender settings → Send a test email). That's it — your site's email now goes through Emerge.

Want newsletters? Turn on **Newsletters & campaigns** under **Emerge Mail → Settings**.

== Frequently Asked Questions ==

= Do I need an Emerge account? =

Yes, to send — it's free for up to 300 emails a day. Without one, the plugin leaves your site's email as it is, and admin-notification suppression and the Activity Log still work.

= Does Emerge send from its own servers? =

No. Emerge sends through the accounts you connect to it, so your email comes from your own address and keeps your domain's reputation.

= What happens when I reach my daily limit? =

Your site's email falls back to WordPress's own mail, so password resets and receipts still go out. Campaign emails wait and send when there's room.

= Why does a campaign say "Sending" after I've sent it? =

Emerge sends campaigns gradually, at your workspace's sending speed, which keeps your sending accounts in good standing. The campaign screen shows how far it's got, and you can pause or resume it any time.

= Where do I see who opened or clicked? =

Each campaign shows its totals in WordPress, and every number links to the full list of recipients in Emerge.

= Can I customize the From name and Reply-To? =

Yes, under **Emerge Mail → Settings → Sender settings**. The From address is your Emerge sender's.

= Can I stop using Emerge later? =

Any time. Disconnect and WordPress's own mail takes over. You can export your contacts from Emerge, and your templates and campaigns stay in WordPress.

= How do I handle a GDPR data request? =

Use WordPress's own tools: Tools › Export Personal Data and Erase Personal Data. They include everything Emerge Mail keeps on your site — the contact, the newsletters sent to them with opens and clicks, bounces and the Activity Log — and, when your site is connected, what Emerge holds for it. Someone who unsubscribed or bounced is kept as a bare address, so they're never emailed again, and an erased person isn't added back from your users, orders or forms unless they sign up again. Emerge's dashboard has the same under Contacts › Data request. Settings › Privacy has suggested text for your privacy policy.

= What's removed when I delete the plugin? =

Deleting Emerge Mail removes its settings, its connection to Emerge, the Activity Log and its campaign data. Your email templates are WordPress posts and stay. Disconnect first if you also want the site removed from your Emerge account.

== External services ==

Emerge Mail works with [Emerge](https://emerge-email.com/) (app.emerge-email.com), the email platform run by the plugin's author. Nothing is sent anywhere until you click **Connect Emerge**.

Connecting is a one-time, secure sign-in: you approve the connection in Emerge, and your site receives its own access key, stored encrypted. After that your site talks to Emerge over its secure API to:

* send your site's email — recipients, subject, content and attachments — through your Emerge senders;
* show your plan, usage and senders, and bring back bounces, complaints and unsubscribes;
* if you turn on Newsletters & campaigns, keep your contacts (email address, name, subscription status and where they came from) in sync, and send and report on your campaigns, automations and subscribe-form signups.

When you connect, Emerge also receives your site's address and name and the admin email address. Disconnecting revokes the key, and nothing more is sent. Emerge handles this data as your processor: [Terms of Service](https://emerge-email.com/terms-of-service), [Privacy Policy](https://emerge-email.com/privacy-policy).

Requests from the people you email are handled with WordPress's own tools: Tools › Export Personal Data and Erase Personal Data cover what Emerge Mail keeps on your site (newsletter contacts, sends, opens and clicks, bounces, the email log) and, when connected, what Emerge holds for your site. An address that unsubscribed or bounced is kept bare, so it isn't emailed again. Settings › Privacy includes suggested text for your privacy policy.

If a mailbox is connected directly on your site rather than through Emerge, email for it goes straight to that provider — Google, Microsoft, SendGrid, Mailgun, Amazon SES, Brevo or your SMTP server — under that provider's terms; Google and Microsoft sign-ins go through Emerge's sign-in service, which keeps nothing ([terms](https://emerge-email.com/wp-mail/terms-of-service), [privacy](https://emerge-email.com/wp-mail/privacy-policy)).

== Screenshots ==

1. Settings: your Emerge account, sender settings, newsletters & campaigns, quiet admin notifications and bounce handling — all saved with one button.
2. Connect Emerge: sign in to or create a free account and approve the connection.
3. Sender settings: From name, Reply-To and From header, with a link to manage your senders in Emerge.
4. Campaigns: one-time and recurring campaigns, with each one's live progress.
5. Contacts: your audience at a glance, by status and segment.
6. Activity Log: fallbacks, errors, bounces and suppressed notifications.

== Changelog ==

= 2.7.1 =
* Fixed: the optional "Delete the linked WordPress user" hard-bounce cleanup only deletes an account whose current email is the address that bounced. Before, a member who had changed their email could lose their account when their old address bounced.
* Added: the `emerge_mail_is_placeholder_address` filter, for login plugins that give accounts a placeholder address with no mailbox (for example a social login that shares no email). A flagged address is never added as a contact, sent to Emerge, enrolled in an automation or included in a campaign, and its bounces never delete the account or reassign its comments. When the member sets a real email, the regular sync adds them.
* Added: the `emerge_mail_delete_bounced_user` filter, to keep an account the hard-bounce cleanup would delete. The contact is still marked bounced.
* Fixed: the subscribe form no longer fires `emerge_campaigns_subscribed` when the contact couldn't be saved.
* Fixed: HTML email from plugins that set the format with WordPress's `wp_mail_content_type` filter (for example Better Messages' unread-message emails) arrived as raw HTML source. Emerge Mail now decides the format and character set as WordPress does, applying `wp_mail_content_type` and `wp_mail_charset`.
* Fixed: a From address or name set through WordPress's `wp_mail_from` and `wp_mail_from_name` filters (WooCommerce sets the store name this way) is now used, like a From header. WordPress's own defaults still give way to your sender and From name setting, and "Ignore From set by other plugins" covers these filters too.
* Improved: on a direct connection, an HTML-only email now also carries a plain-text version derived from it, as email sent through Emerge already does.

= 2.7.0 =
* Added: Tools › Export Personal Data and Erase Personal Data now include Emerge Mail — the newsletter contact, its segments, campaign emails with opens and clicks, bounces, recurring-series opt-outs and the Activity Log — and, on a site connected to Emerge, everything Emerge holds about the address for this site (contact, consent records, campaign, automation and site emails, bounces, sign-up forms, opens and clicks). Needs the current version of Emerge.
* Added: an address that unsubscribed, bounced or complained is kept bare on erasure (address and status only), on the site and on Emerge, so it isn't emailed again; WordPress reports it as retained.
* Added: an erased person isn't added back to your contacts from users, orders, comments or form plugins; signing up again, or an admin adding them, brings them back.
* Added: suggested privacy policy text under Settings › Privacy.

= 2.6.1 =
* Changed: the "New user registered" welcome email is now sent as a transactional email, not a campaign: no unsubscribe link (in test sends too) or List-Unsubscribe header, and marked as automated (Auto-Submitted, X-Emerge-Type: transactional). Mail relays and plugins that hold back bulk mail now deliver it. It also reaches someone who unsubscribed from campaigns; addresses that bounced or complained are still skipped. Existing welcome automations switch over the next time they send. Needs the current version of Emerge.
* Changed: direct email connections set up on the site before 2.0 stop working on February 1, 2027, and the warning on sites still using them now says so. Connect a free Emerge account and add the same mailboxes as senders there to keep sending from them. On a site already connected to Emerge, direct Gmail and Microsoft connections are removed now: Emerge sends the site's email, and they were only a fallback.
* Tested with WordPress 7.2.
* Fixed: a hard bounce or spam complaint from Emerge is now recorded on a contact who had already unsubscribed.
* Fixed: deleting the plugin now also clears its pending welcome-email and segment-update jobs, and the expiry entries of its temporary data.

= 2.6.0 =
* New: "Comment & WooCommerce reviewer content" in Settings → Campaign contacts → Sync from. When ticked, email addresses written inside the text of approved and pending comments and product reviews are added as subscribed contacts (spam and trash are skipped). It's off until you turn it on.
* Changed: on a site connected to Emerge, Reply-To is now set in Emerge (Senders → Sender settings → Default Reply-To: your account email, another address, or none), for this site's email as well as campaigns and automations. The Reply-To setting here only shows while the site isn't connected; a Reply-To another plugin sets on its own email (a contact form's, say) is still kept. Emerge never adds a Reply-To that's the sending address itself.
* Fixed: on a direct connection, the "Set Reply-To to your WordPress admin email" setting now compares against the From address the email actually goes out with, including one another plugin sets.

= 2.5.0 =
* New: a {{post_title}} merge tag for templates — the title of the new post, in emails sent by a "New post published" automation. It's empty in any other email, and test sends show "Example post title". The automation screen now mentions it.
* Fixed: a campaign sent to an Emerge segment could be marked Sent before Emerge had sent it, when its hand-off was waiting on a retry. It now stays Sending until Emerge takes it.
* Fixed: a campaign whose template was deleted now ends as Failed instead of Sent.
* Fixed: a source segment you deleted in Emerge (like "Jetpack contact form submissions" or an integration's own) no longer comes back. A contact's source is now added as a segment only the first time the contact goes to Emerge, not every time it changes on the site.
* Fixed: syncing contacts (for example from WooCommerce orders without a name) no longer blanks names already saved, and contacts that haven't changed aren't sent to Emerge again every day.
* Fixed: bulk actions on the Contacts screen (before connecting Emerge) no longer stop at "The link you followed has expired".
* Fixed: automation emails used the site title with HTML entities (like "&amp;") as the sender name.
* Fixed: test sends of campaigns and automations now use the Reply-to email as the reply address, as real sends do, instead of as the From address. The automation screen's "From email" is now labelled "Reply-to email", like the campaign screen's.
* Fixed: attachments passed to wp_mail() as a string with one path per line (as WordPress takes them) are attached.
* Fixed: wp_mail_failed now fires for every failed send.
* Fixed: deactivating the plugin now also cancels queued campaign batches and the recovery check.
* Changed: the Campaigns list shows scheduled and finished times in your site's date format and timezone.
* Changed: the Dashboard no longer warns about direct connections once Emerge is connected, and messages that pointed to a Reconnect button that no longer exists now say what to do instead.
* Changed: "Last run" on the Automations list shows "—" for "New user registered" automations, whose signups are counted in Emerge.
* Changed: removed code left over from features that moved to Emerge (the local segment editor, the old connect screens and usage reports).

= 2.4.0 =
* Changed: a direct Gmail or Microsoft connection made before 2.0 can no longer be reconnected on the site once its sign-in expires — connect Emerge and add the mailbox as a sender there. Connections that still work keep sending for now; they stop in a later update.
* Changed: the Settings screen no longer prepares Gmail and Microsoft sign-in links on every visit.
* Changed: segment membership lives only in Emerge. A contact added to or taken out of a segment by another plugin (the `emerge_campaigns_add_to_segment` / `emerge_campaigns_remove_from_segment` actions) is changed in Emerge right away, and the site no longer keeps its own copy — so a contact you take out of a segment in Emerge stays out. Membership recorded before the site was connected goes up once, with the first sync.

= 2.3.0 =
* Changed: Settings is now the plugin's main screen. It starts with your Emerge account, then Sender settings, followed by newsletters & campaigns, admin notifications and bounces.
* Changed: one Save button for the whole Settings screen, instead of separate buttons for email and campaign settings.
* Changed: the Senders screen and its list of senders are gone — your senders are managed in Emerge. Sender settings links straight there, and has a "Send a test email" button.
* Changed: when Emerge lifts a bounce it recorded without sending (the address's domain takes mail again), the contact is subscribed again here too. Unsubscribes and complaints are never undone.
* Fixed: the Contacts screen's count of contacts from this site now counts only those that sync to Emerge, and says how many bounced or reported spam and stay on the site.
* Changed: Campaign contacts only lists the sources whose plugin is active on your site (WooCommerce, MailPoet, Gravity Forms…). A source you'd turned on keeps that setting for when its plugin is active again.
* Changed: newsletters & campaigns are turned on or off with a checkbox in Settings, saved with the rest of the screen, instead of their own button. Settings no longer shows the contact sync count.
* Old links and bookmarks to the previous Settings screen still work.

= 2.2.0 =
* Changed: connecting to Emerge uses Emerge Connect, the same secure sign-in every Emerge integration uses. Sites already connected stay connected.
* Changed: cancelling on Emerge's approval screen brings you back with a clear message.
* Changed: the Activity Log drops its Mailbox and From columns — your Emerge senders and their delivery details are in Emerge.
* Removed: the site's own bounce webhook (for providers and the Gmail bounce script set up before Emerge). Emerge reports bounces and complaints of the email it sends, and they still show in the Activity Log.

= 2.1.0 =
* New: campaigns show their real progress from Emerge — sending, paused (and why) or sent — with live counts of sent, waiting, opened, clicked and bounced, on the campaign screen, the Campaigns list, newsletter issues and the Dashboard widget.
* New: pause and resume a campaign while Emerge is sending it.
* New: campaigns, automations and contacts link straight to their pages in Emerge for every recipient's details; automations show what they've sent.
* Changed: the Contacts screen is a summary of your audience by status and segment.
* Changed: the plugin uses Emerge's public API for everything it does.
* Changed: newly supported senders — Postmark, Resend, Mailjet, ZeptoMail and Zoho Mail.
* Changed: simpler readme, settings and notices.

= 2.0.0 =
* New: send your site's email and newsletters through a free Emerge account, with bounce handling and newsletters & campaigns built in.

== Upgrade Notice ==

= 2.7.1 =
Fixes the optional hard-bounce user cleanup, which could delete a member who had changed their email. Adds filters for placeholder addresses and for keeping bounced accounts. Fixes HTML email from plugins using the `wp_mail_content_type` filter arriving as raw HTML, and honours From set through `wp_mail_from` / `wp_mail_from_name`.
