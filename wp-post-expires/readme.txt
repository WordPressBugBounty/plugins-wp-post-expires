=== Post Expiration, Unpublish & Redirect – WP Post Expires ===
Contributors: speitzako
Tags: post expiration, expire posts, unpublish, expiration date, expiry
Requires at least: 6.0
Tested up to: 7.2
Requires PHP: 7.4
Stable tag: 2.2.0
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Set an expiration date on posts, pages and custom post types, then unpublish, redirect (301/302), return 410 Gone, trash or delete them automatically.

== Description ==

**WP Post Expires** adds an expiration date to your posts, pages and custom post types. When the date is reached, the post expires on its own: it can be unpublished (moved to draft or made private), redirected to another page with a 301 or 302, answered with a "410 Gone" page, moved to the trash, deleted, re-categorised, or simply given a prefix such as "Expired:" in its title.

Expiry runs as a scheduled background task, so a post expires on time even if nobody visits it.

Typical uses:

* Limited offers, sales and promotions that must end on a given day
* Job vacancies, classified ads, property listings and event pages
* Notices and announcements with a legal or practical end date
* Any content you meant to unpublish later and would otherwise forget

= Features =

* Expiration date and time on posts, pages and any public custom post type you enable
* 13 expiration actions: move to drafts, make private, change to any registered status, redirect visitors (301 or 302), show a "no longer available" page (410 Gone), move to trash, delete permanently, add categories, remove categories, replace categories, add a prefix to the title, stick to the front page, unstick
* Category actions work with custom taxonomies, including hierarchical ones
* Works in the block editor (sidebar panel) and in the classic editor (meta box)
* A sortable "Expires" column in the posts list, and Quick Edit support
* Bulk Edit: set, shift by a number of days, or clear the expiration date of many posts at once
* An "Upcoming" screen listing everything scheduled, with "Expire now" and "Cancel expiration" links
* Optional e-mails to the author, the site administrator or a list of addresses: when content expires, and a set number of days before
* An expiration log of every run, with its result and a message
* Site Health tests and a "Run overdue now" button when scheduled tasks fall behind
* WP-CLI commands
* Your site's time zone is respected, including daylight saving time changes
* French, Italian and Russian translations included

= Unpublish a post automatically =

Edit the post, open the "Expiration" panel in the sidebar, pick a date and time, and choose "Move to drafts" or "Make private". That is all: when the date passes, the post is unpublished and the run is written to the log.

= Redirect expired posts (301 or 302) =

Choose "Redirect visitors", then pick a published page or type an address (a full URL or a path starting with `/`), and choose 301 (permanent) or 302 (temporary). The post stays published in your dashboard, and visitors who open it are sent to the new address. If expired posts redirect to each other in a loop, the redirect is not followed and the post is shown instead.

= Return "410 Gone" =

Choose this when the content is over and nothing replaces it. Visitors get a short "Sorry, this content is no longer available." page with the 410 status code and a noindex instruction. Your theme can replace that page with its own `410.php` template.

For both redirect and 410, the expired post is also left out of the home page, archives, search results, feeds and REST API lists for visitors who cannot edit posts, and it is removed from the WordPress core XML sitemap. People who can edit the post still see it normally. Menus, links you added by hand and sitemaps made by other plugins are not changed. If you use a page cache, clear it if an old copy of the page is still served.

= Missed expirations are caught up =

Scheduled tasks can be delayed or lost. Every five minutes the plugin looks for expiration dates that have passed without being applied, and applies them. If WP-Cron does not run at all, ordinary page views take over, after the page has been sent to the visitor.

= Reliable by design =

* Uses Action Scheduler (bundled; the copy loaded by WooCommerce or another plugin is reused if present), with WP-Cron as a fallback
* Each expiration is applied once. A task that has already been applied is skipped, not repeated
* Nothing is loaded from a third-party server: no CDN, no external fonts, and no usage data is shared unless you opt in
* Admin scripts and styles load only on the screens that need them
* Data stays in your database: post meta and one log table

= Switching from PublishPress Future =

If PublishPress Future was used on your site, its expiration dates can be imported with WP-CLI. Start with a dry run:

`wp post-expires import-future --dry-run`

The import only adds dates to WP Post Expires. PublishPress Future is never deactivated and its data is not modified.

= WP-CLI =

* `wp post-expires list` – list content that has an expiration date
* `wp post-expires set` – set the expiration date of a post
* `wp post-expires clear` – remove the expiration date of a post
* `wp post-expires run` – apply due expirations now, or one post's expiration
* `wp post-expires migrate` – convert data from version 1.2.5
* `wp post-expires import-future` – import dates from PublishPress Future

= For developers =

Filters: `wppe_actions`, `wppe_should_expire`, `wppe_expiration_date`, `wppe_supported_post_types`, `wppe_hide_expired_from_listings`, `wppe_gone_message`, `wppe_title_prefix`, `wppe_notification_recipients`, `wppe_notification_subject`, `wppe_notification_headers`, `wppe_notification_messages`, `wppe_notification_template`, `wppe_log_retention_days`, `wppe_future_map_options`.

Actions: `wppe_before_expire`, `wppe_after_expire`, `wppe_notification_sent`, `wppe_booted`.

The helper functions from version 1.x still work in themes: `XNPostExpires::isExpired( $post_id )` and `XNPostExpires::dateExpiration( $post_id, $date_format )`. Expired content still carries the `post-expired` CSS class.

= Free and Pro =

Everything described above is free. An optional paid version, WP Post Expires Pro, adds:

* Automatic rules: new content of a chosen type or category gets its expiration date when it is published
* One-click renewal: authors extend a date from the reminder e-mail, without logging in
* WooCommerce actions: end a sale, hide a product from the catalog, or mark it out of stock on a date
* Expired traffic report: see which expired pages visitors still open

= A plugin picked back up =

WP Post Expires was written by X-NicON and last updated in 2020. It was adopted in 2026, and version 2.0.0 rewrites the part that was broken.

In 1.2.5 nothing was ever scheduled: the expiry was checked while a post was being displayed. A post nobody visited never expired, and a visited post could be changed in the middle of rendering a page. That is the cause behind most of the older reviews, and it is gone. Your 1.2.5 dates are migrated automatically on update.

== Installation ==

1. Install from Plugins → Add New, or upload the folder to `/wp-content/plugins/`.
2. Activate it.
3. Go to Expirations → Settings to choose which content types can expire, the default action, and whether e-mails are sent.
4. Edit a post. The "Expiration" panel is in the sidebar.
5. Expirations → Upcoming lists everything scheduled, and lets you expire a post now or cancel its date.

Updating from 1.2.5 needs no action from you: the migration runs by itself.

== Frequently Asked Questions ==

= How do I automatically unpublish a WordPress post on a certain date? =

Edit the post, open the "Expiration" panel in the sidebar, pick a date and choose "Move to drafts" (or "Make private"). A background task unpublishes the post when the date is reached. No code is needed.

= How do I redirect an expired post to another page? =

Set the expiration date, choose "Redirect visitors", then select a page or type an address, and pick 301 or 302. Use 301 when the move is permanent and 302 when the content may come back.

= Should an expired page redirect or return 410 Gone? =

Redirect when there is a useful replacement, such as a newer offer or a parent page. Return 410 Gone when nothing replaces it: it tells search engines the page was removed on purpose.

= Can I automatically delete posts after a date? =

Yes. Choose "Delete permanently". If you would rather keep a way back, "Move to trash" does the same thing reversibly.

= Can I expire a post without removing it? =

Yes. A post can stay online and just get a title prefix, gain or lose a category, or stop being sticky. Expiry decides what happens; it does not have to mean removal.

= Can I set an expiration date on many posts at once? =

Yes. Select them in the posts list, choose Edit in the bulk actions, and set a date. You can also shift the selected dates by a number of days, or clear them. Above 50 posts the work is handed to a background task so the screen does not time out.

= Does it work with custom post types? =

Yes. Enable any public post type in Expirations → Settings, or add post types in code with the `wppe_supported_post_types` filter. The category actions also work with custom taxonomies.

= Does it work with WooCommerce products? =

Products are a public post type, so you can enable them in the settings and use the standard actions, such as moving a product to drafts or making it private. Actions made for WooCommerce (ending a sale, hiding from the catalog, marking out of stock) are part of the Pro version. Please test on a copy of your site first.

= Does it e-mail me when something expires? =

It can. Turn on notifications in Expirations → Settings and choose the recipients: the author, the site administrator, and/or addresses you list. An e-mail is sent when content expires, and you can add a warning a set number of days before.

= Does it work if nobody visits the post? =

Yes, that is the main change in 2.0.0. Expiry runs as a scheduled task. Like all WordPress scheduled tasks, it is normally triggered by traffic to the site as a whole. If your site gets very little traffic and the minute matters, set up a server cron job that calls `wp-cron.php`.

= Why did my post not expire on time? =

Check Tools → Site Health and Expirations → Log. Late scheduled tasks and overdue dates are reported there, and overdue dates are applied automatically. The plugin screens also offer a "Run overdue now" button.

= How do I see whether an expiration actually ran? =

Open Expirations → Log. Every run is recorded with its date, action, result and a message. Entries are kept for 90 days by default; you can change this in the settings.

= I am updating from 1.2.5. What happens? =

Your existing dates, actions and prefixes are converted automatically in the background, in batches of 200 posts. Every date still in the future gets a scheduled task, which 1.2.5 never created. You do not have to re-enter anything.

= Can I go back to 1.2.5? =

Yes. The migration leaves the old `xn-wppe-*` meta keys in place, so 1.2.5 finds its data again. Dates you create or change in 2.0.0 are not copied back to the old format, and a date you remove in 2.0.0 is removed for both versions. Deactivating 2.0.0 cancels its scheduled tasks.

= Does it send my data anywhere? =

Not unless you agree to it. The expiration data itself never leaves your server, and no file is loaded from a third-party host.

From version 2.1.0, the plugin uses the Freemius SDK. When you activate the plugin you are asked whether you want to share basic usage data to help improve it and to receive security and feature updates. If you click "Skip", nothing is sent. If you opt in, the following is shared with Freemius: your site URL, WordPress and PHP versions, the plugin version, your admin name and e-mail address, and the list of active plugins and theme. You can opt out at any time from the plugin's Account page. See the [Freemius privacy policy](https://freemius.com/privacy/).

The same SDK powers the in-dashboard upgrade page and lets Pro customers activate their licence without downloading anything by hand.

= Can I stop a specific post from expiring in code? =

Yes, with the `wppe_should_expire` filter:

`add_filter( 'wppe_should_expire', function ( $should, $post_id ) { return get_post_meta( $post_id, 'keep_forever', true ) ? false : $should; }, 10, 2 );`

== Screenshots ==

1. The "Expiration" panel in the block editor: a plain-language summary, date shortcuts and a clear choice of what happens.
2. The "Expires" column in the posts list, with colour badges and the "Expiring within 7 days" view.
3. The Overview: summary cards and everything that expires, grouped by day, with one-click actions (postpone, run now, remove the date).
4. Settings in clear sections: what can expire, the default action and e-mail reminders.
5. Redirecting an expired post: page or address, and redirect type (301 or 302).

== Changelog ==

= 2.2.0 =
* New: Overview screen with summary cards (overdue, next 7 and 30 days, content without a date, failures), the expirations grouped by day and one-click actions: postpone by 7 days, run now, remove the date
* New: getting started checklist (3 steps, computed from your real setup, can be hidden)
* New: block editor panel with a plain-language summary ("This content will be moved to drafts on…"), date shortcuts (in 1 week, in 1 month, end of month), a grouped action list and a warning when the date is in the past
* New: "Expires" line in the Summary panel of the block editor, which opens the Expiration panel
* New: classic editor box with the same summary and shortcuts, now shown at the top of the sidebar
* New: "Expiring within 7 days" and "Scheduled to expire" views in the post lists; colour badges in the "Expires" column
* Improved: activity log with result tabs and counts, readable action names (even for Pro actions), relative dates and explanations for skipped entries
* Improved: settings in clear sections; reminder options only appear when reminders are on
* Improved: shared header and navigation on every plugin screen, layouts that work on phones, clearer wording everywhere
* Improved: French translation updated
* No data change: dates, actions and settings are kept as they are

= 2.1.1 =
* Improved: "Go Pro" now opens the plans page inside the dashboard, with the free trial and checkout; Pro installs itself after payment

= 2.1.0 =
* New: optional usage data sharing (opt-in, via the Freemius SDK). Nothing is sent if you skip the prompt shown on activation
* New: upgrade to Pro, 14-day free trial and licence activation from inside the WordPress dashboard
* New: optional feedback form when the plugin is deactivated

= 2.0.0 =

Maintenance of this plugin resumed in 2026. This release rewrites the scheduling layer and answers the problems reported against 1.2.5.

Fixed:

* Expiry no longer depends on someone visiting the post. Every date gets a real background task (Action Scheduler, or WP-Cron as a fallback).
* Posts are no longer modified while a page is being rendered. 1.2.5 acted from the `the_post` hook.
* Each expiration runs once. A repeated run is skipped instead of applying the action again, so titles no longer pile up prefixes.
* The date field is now the browser's native date-time control. 1.2.5 loaded a jQuery UI stylesheet from a public CDN, which broke the picker on sites without outside network access.
* Dates are stored as UTC timestamps and converted through the site time zone, so daylight saving changes no longer shift them.
* Custom post types are supported in the settings, the editor, Quick Edit and Bulk Edit.
* Admin assets are only loaded on the screens that use them.

Added:

* 13 expiration actions: draft, private, any registered status, redirect (301/302), 410 Gone, trash, delete, add / remove / replace taxonomy terms, title prefix, stick, unstick
* Redirected and 410 content is hidden from listings, search, feeds and REST API lists for visitors, and left out of the core XML sitemap
* Automatic catch-up of missed expirations, two Site Health tests and a "Run overdue now" button
* Block editor panel, Quick Edit and Bulk Edit (set, shift or clear dates)
* A sortable "Expires" column in the posts list
* Upcoming screen with "Expire now" and "Cancel expiration"
* E-mail when content expires, and an optional advance notice
* Expiration log with its own screen and a configurable retention period (90 days by default)
* WP-CLI commands: `wp post-expires list`, `set`, `clear`, `run`, `migrate`, `import-future`
* One-way import of PublishPress Future dates (WP-CLI)
* French, Italian and Russian translations
* Developer filters and actions (see the Description)

Changed:

* Requires PHP 7.4 and WordPress 6.0
* Data is stored under `_wppe_*` meta keys; 1.2.5 data is migrated automatically in the background and the old keys are kept

Compatibility:

* `XNPostExpires::isExpired()` and `XNPostExpires::dateExpiration()` still work, including the "never" string
* The `post-expired` CSS class is still added to expired content

= 1.2.5 =

* Fixed an expiry loop. Thanks @d79.
* Tested with WordPress 5.5.3.

= 1.2.4 =

* Fixed classic editor and block editor scripts. Thanks @micahjsharp.

= 1.2.3 =

* Added the expired state in the posts list.
* Changed the draft and trash logic. Thanks @micahjsharp.
* Used the local WordPress timezone.

= 1.2.2 =

* Classic editor support on WordPress 5.0+.

= 1.2.1 =

* Small fixes.

= 1.2 =

* jQuery UI date-time picker, refactoring.

= 1.1 =

* Conflicts resolved, date picker fixes.

= 1.0 =

* First release.

== Upgrade Notice ==

= 2.2.0 =

A friendlier interface: overview with one-click actions, plain-language summaries and date shortcuts in the editor. Your dates and settings are kept.

= 2.1.0 =

Adds an optional, opt-in usage data prompt and in-dashboard upgrade to Pro. Nothing is shared unless you agree.

= 2.0.0 =

Maintained again: expiry now runs on a real schedule, with redirect, 410 Gone and missed-date catch-up. Existing dates are migrated automatically. Requires PHP 7.4 and WordPress 6.0.
