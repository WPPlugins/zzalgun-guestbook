=== ZZALGUN Guestbook ===
Contributors: akimax
Tags: guestbook, guest book, messages, anti-spam, turnstile
Requires at least: 7.1
Tested up to: 7.2
Requires PHP: 8.4
Stable tag: 1.1.2
License: GPL-2.0-or-later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

A free, lightweight guestbook for WordPress pages, with easy setup, simple moderation and built-in spam protection.

== Description ==

ZZALGUN Guestbook adds a simple guestbook to a WordPress page. Visitors leave their name and a short message without an account, and administrators manage the entries from one screen.

**For visitors**

* A message form (name up to 30 characters, message up to 1,000 characters) and a list of public entries, newest first.
* 5, 10 or 20 entries per page with page links: first, previous, up to five page numbers, next and last.
* A short notice that says whether messages are shown right away or after review, and that the name and message may be shown publicly.

**For administrators**

* ZZALGUN > Guestbook menu with Entries, Settings and User Guide tabs.
* Filter entries by All, Public and Private. Show 30, 60 or 100 entries per page with page numbers.
* Publish new messages right away (default) or only after review. Messages waiting for review are private entries until you make them public.
* Make entries public or private, or delete them permanently, one at a time or up to 100 at once. Every action has a confirmation screen.
* Optional: hide the title of the guestbook page, and show a small plugin credit link (off by default).
* Date format: the WordPress date format, YYYY.MM.DD (default for new installations), YYYY-MM-DD, YYYY/MM/DD, YYYY년 MM월 DD일 or MM.DD.
* Recent Guestbook classic widget and `[zzalgun_guestbook_recent]` shortcode.
* A built-in User Guide that works without an internet connection.
* Translation ready. Translations are delivered as WordPress.org language packs and follow your site and user language.

**Spam protection**

* Built in and always active: a hidden trap field, a WordPress nonce, a signed form token with a minimum time, best-effort posting limits per connection (one per minute, five per hour), duplicate message checks and strict input validation. No spam protection blocks all spam.
* Optional: Cloudflare Turnstile (off by default). The guestbook works normally without it; the built-in protection is always on. See "External services" below.

**Privacy**

* Entries store only the name, the message, the posting date and time, and the public or private status.
* No email address, no account link and no IP address is stored with an entry. The guestbook sets no cookies.
* Suggested privacy policy text is added to the WordPress Privacy Policy Guide.

The guestbook is shown only in the content of a published page. Network activation on WordPress Multisite is not supported.

Official page: [https://www.zzalgun.com/projects/guestbook/](https://www.zzalgun.com/projects/guestbook/)
All ZZALGUN projects: [https://www.zzalgun.com/projects/](https://www.zzalgun.com/projects/)

== Installation ==

1. Upload the plugin from Plugins > Add New Plugin > Upload Plugin, or copy the `zzalgun-guestbook` folder into `wp-content/plugins`.
2. Activate the plugin. Activation creates the guestbook table. Existing entries are never removed by activation.
3. Create a page (Pages > Add New Page), add the shortcode `[zzalgun_guestbook]` (in the block editor, use a Shortcode block) and publish the page.
4. Go to ZZALGUN > Guestbook to manage entries and settings. The User Guide tab explains every feature.

== Frequently Asked Questions ==

= Where can I use the guestbook? =

In the content of a published page that is not password protected. The guestbook is not shown in posts, widgets or templates. Page builders that do not render the page content in the standard way may not display it; this has not been tested.

= What are the Recent Guestbook shortcode options? =

`[zzalgun_guestbook_recent title="Recent Guestbook" count="5" author="yes" date="yes" excerpt="yes" page_id="123"]`

* `title`: heading text. `title=""` hides the heading. Default: "Recent Guestbook".
* `count`: 3, 5 or 10. Default: 5.
* `author`, `date`, `excerpt`: `yes` or `no`. Default: `yes`. The excerpt is the first 60 characters.
* `page_id`: ID of the published page with `[zzalgun_guestbook]` to link to. Default: no link.

= A deleted or private entry is still visible, or a new message does not appear. =

The guestbook page tells page cache plugins not to store it (DONOTCACHEPAGE and no-cache headers), and after a message is posted, an entry is changed or the settings are saved the plugin asks them to refresh the guestbook pages and the pages with the Recent Guestbook shortcode. A copy cached before version 1.0.1, or a cache that answers before WordPress runs (a CDN, a hosting cache or a static file served by the web server), can still show old content: delete that cache once and exclude the actual guestbook page URL from it. Not every external cache can be refreshed by the plugin.

= I use WP Super Cache. =

No extra setting is needed in Simple or Expert mode. After updating the plugin, delete the cache once (Settings > WP Super Cache > Delete Cache). If you add the page to "Rejected URL Strings", use the path of the actual guestbook page as it appears in the address bar. Pages that show the Recent Guestbook widget in a sidebar are not refreshed automatically; exclude them from the cache if they must always be current.

= The Turnstile check succeeds but messages are refused. =

Most often the saved secret key is wrong or belongs to another widget. Copy the secret key again from the same Turnstile widget as the site key, enter it and save. Also check that the widget's hostnames include your site's domain.

= The page title is still shown after turning on "Hide page title". =

The option hides the Post Title block in block themes and the usual title elements in classic themes. Some themes print the title differently; use the theme's own option in that case.

= What happens to my data when I delete the plugin? =

Deactivating and updating keep everything. Choose what deleting does in Settings > Data management:

* Delete all guestbook data (the default for new installations): deleting the plugin removes the guestbook table with all entries, the plugin settings including the Turnstile keys, the Recent Guestbook widget settings and placements, and the temporary spam protection data. This cannot be undone, so back up your database first.
* Keep guestbook entries: the entries stay in the database and appear again if you install and activate the plugin later. The settings, including the Turnstile keys, and the temporary spam protection data are removed.

Sites updated from version 1.0.1 or earlier keep their previous choice; if no choice was saved, the entries are kept.

Temporary spam protection data kept in an external object cache cannot be listed, so it is left for that cache to remove. Widget placements that WordPress saved for inactive themes lose only this widget. If the settings cannot be deleted (for example because the database stops responding), the Turnstile keys are cleared first and only the data management choice is left; WordPress still removes the plugin files. Install the plugin again to see a notice, then delete it again to retry, or remove the leftover setting with WP-CLI: `wp option delete zzalgun_gbook_settings`.

= How do I change the date format? =

In Settings > Display > Date format. The choice applies to the guestbook, the Recent Guestbook shortcode and widget, and the Entries list, and dates follow the site time zone. Choices: the WordPress date format from Settings > General, YYYY.MM.DD such as 2026.12.08 (the default for new installations, recommended by ZZALGUN), YYYY-MM-DD, YYYY/MM/DD, YYYY년 MM월 DD일 and MM.DD. Sites updated from an earlier version keep the WordPress date format until you choose another one. Only the date part changes; times are shown as before. The Entries list always shows the year and the time.

= Can I review messages before they are shown? =

Yes. Choose "Publish after review" in Settings > Publishing. New messages are then saved as private entries and are shown only after you make them public in the Entries tab (Private filter). The setting applies to messages posted after you save it.

= How do I handle a request to delete someone's message? =

Entries are not linked to email addresses, so the plugin does not register a WordPress personal data exporter or eraser. Verify the identity of the person making the request, find the entries in ZZALGUN > Guestbook > Entries and make them private or delete them permanently.

= Do I need Cloudflare Turnstile? =

No. Turnstile is optional and off by default. The built-in spam protection works without any setup, and the guestbook works normally without Turnstile. Turn it on only if you need extra spam blocking.

= Does the plugin send emails or connect to other services? =

It sends no emails. It connects only to Cloudflare, and only when you turn on Turnstile.

== Screenshots ==

1. The guestbook on a page: message form, public posting notice and the latest public entries.
2. Entries tab: filters, bulk actions and per-entry actions with confirmation.
3. Settings tab: entries per page, display options, publishing, built-in spam protection, optional Cloudflare Turnstile and data management.
4. The built-in User Guide.
5. The Recent Guestbook shortcode.

== Changelog ==

= 1.1.2 =
* Privacy text, User Guide and readme: clarified that the 60-second and one-hour times of the temporary spam protection data are expiration times, and that expired records may remain stored until WordPress or the object cache removes them. No change to how the plugin works.

= 1.1.1 =
* Security: the guestbook form now includes a WordPress nonce tied to the guestbook page, checked before anything is saved. The signed form token and the other spam checks still apply. If a form has been left open too long, the visitor is asked to submit it again; the message is kept.
* Translations are no longer bundled with the plugin and are no longer loaded by the plugin itself. WordPress loads translations from WordPress.org language packs; until a language pack is available, the plugin is shown in English.

= 1.1.0 =
* New: Publishing setting. Publish new messages right away (default) or after review; messages waiting for review are private entries and are not shown or counted publicly.
* New: numeric page links on the guestbook (first, previous, up to five page numbers, next, last). Page counts include public entries only and stop at the browsable range.
* New: visitors see whether their message was posted or is waiting for review after submitting.
* New: Date format setting (Settings > Display) for the guestbook, the Recent Guestbook shortcode and widget, and the Entries list. New installations use YYYY.MM.DD; sites updated from an earlier version keep the WordPress date format, so they look the same.
* Settings reorganized: Basic, Display, Publishing, Built-in spam protection, Additional spam protection (Cloudflare Turnstile) and Data management.
* Changed: new installations delete all guestbook data on uninstall by default. Existing installations keep their saved choice, and keep entries if no choice was saved.
* Uninstall in delete mode also removes the Recent Guestbook widget from widget areas, including placements saved for inactive themes, and keeps the information needed to retry if the table cannot be deleted. The Turnstile keys are cleared before the settings are deleted.
* User Guide, FAQ, privacy text and Korean translation updated.

= 1.0.1 =
* Fixed: with page caching (for example WP Super Cache) the guestbook page could show an old list after a new message. Guestbook pages are now marked as not cacheable (DONOTCACHEPAGE, no-cache headers), and guestbook pages and pages with the Recent Guestbook shortcode are refreshed through clean_post_cache() after a successful post, an entry change or a settings change.
* User Guide and FAQ: cache plugin notes and how to check Turnstile key errors.
* Uninstall also removes temporary data left by the 1.0.0 diagnostic test builds.

= 1.0.0 =
* Initial release.
* Guestbook shortcode for pages: message form and public list with pagination (5 / 10 / 20 per page).
* Admin screens: entries list with filters, 30 / 60 / 100 per page, single and bulk actions with confirmation, settings and a built-in User Guide.
* Built-in spam protection; optional Cloudflare Turnstile (off by default).
* Recent Guestbook classic widget and shortcode.
* Privacy policy suggested text; entries are kept on uninstall unless data deletion is turned on.
* English and Korean translations.

== Upgrade Notice ==

= 1.1.2 =
Clarifies the privacy text about how long temporary spam protection data is valid and how expired records are removed. No change to how the plugin works.

= 1.1.1 =
Adds a WordPress nonce to the guestbook form and removes the bundled translation files. Until a WordPress.org language pack is available for your language, the plugin is shown in English.

= 1.1.0 =
Adds a Publishing setting (right away or after review), numeric page links and a Date format setting. Your saved data deletion choice is kept; if none was saved, entries stay kept on uninstall.

== External services ==

This plugin can connect to **Cloudflare Turnstile**, a service by Cloudflare, Inc. that checks whether a visitor is a human, to block automated spam on the guestbook form.

Turnstile is **off by default**. Nothing is sent to Cloudflare unless an administrator turns it on in ZZALGUN > Guestbook > Settings and saves both a site key and a secret key.

When Turnstile is on:

* When a visitor opens the guestbook page, the visitor's browser loads the Turnstile script from `https://challenges.cloudflare.com/turnstile/v0/api.js`. Cloudflare may receive the visitor's IP address, browser and device information and data from the security check.
* When a visitor submits a message, the site sends the Turnstile response token and the site's secret key to `https://challenges.cloudflare.com/turnstile/v0/siteverify` to verify the check. The visitor's IP address, name and message are not sent by the site.

Cloudflare Website Terms of Use: [https://www.cloudflare.com/website-terms/](https://www.cloudflare.com/website-terms/)
Cloudflare Privacy Policy: [https://www.cloudflare.com/privacypolicy/](https://www.cloudflare.com/privacypolicy/)

== Privacy ==

Stored with each entry: the name, the message, the date and time it was posted (UTC) and whether it is public. New entries are public right away or after review, depending on the Publishing setting.

For posting limits, the plugin stores a keyed hash (HMAC) of the visitor's IP address (for IPv6, of the /64 network) as WordPress transients. The interval record has an expiration time of 60 seconds, and the hourly record expires one hour after the first message it counts. Expired transients are no longer used, but expired records in the database may remain stored until WordPress removes them, for example when they are read again or during its cleanup of expired transients. With an external object cache, when expired data is actually removed depends on that cache. Deleting the plugin removes these transients from the database; transients in an external object cache cannot be listed and are left for that cache to remove. The raw IP address is not stored. This identifier is pseudonymous, not anonymous. The signed form token is not stored on the server.

The plugin adds suggested text to Settings > Privacy > Policy Guide. It does not change your privacy policy page. Whether your site meets the privacy laws that apply to it depends on your site.

== Support ==

Documentation and updates: [https://www.zzalgun.com/projects/guestbook/](https://www.zzalgun.com/projects/guestbook/)

== License ==

ZZALGUN Guestbook is free software: you can redistribute it and/or modify it under the terms of the GNU General Public License as published by the Free Software Foundation, either version 2 of the License, or (at your option) any later version. See the LICENSE file for the full text.

Designed & Developed by ZZALGUN. Copyright (C) 2026 ZZALGUN.
