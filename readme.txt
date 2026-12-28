=== Goldseam – Code Health & Error Monitoring ===
Tags: error monitoring, debugging, code quality, security, php errors
Requires at least: 6.3
Tested up to: 7.1
Requires PHP: 7.4
Stable tag: 0.2.1
License: GPL-2.0-or-later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Find what breaks your site and mend it: PHP and browser errors grouped by plugin or theme, plus a theme code scanner.

== Description ==

Plugin page and manual: https://jeemplugins.com/goldseam
Support: communication@jeemplugins.com

Goldseam does two jobs, and keeps everything on your own server.

= Issues: errors as they happen =

Goldseam records PHP warnings, fatal errors and uncaught exceptions, and JavaScript errors from your visitors' browsers (on by default; you can turn this off). Errors that have the same cause are grouped into one issue, so a warning that happens 500 times is one line, not 500.

* **Who caused it.** Every issue names the plugin, theme or must-use plugin whose code raised it, and that component's version.
* **Where in the code.** The stack trace, with the lines of code around the failing line, and WordPress core and library frames folded away.
* **When and how often.** First seen, last seen, how many times, and up to 20 recent examples with the page, kind of request and visitor's browser, system and device.
* **Mark as resolved, ignore or reopen**, one at a time or in bulk. A resolved issue reopens by itself if the error comes back, so you know an update did not really fix it.
* **Filters** by level, by server or browser, by cause, and search.

= Code Health: scan your theme =

Goldseam reads every PHP, CSS and JavaScript file in your active theme, and its parent theme if you use a child theme, and tells you in plain language what is wrong, how serious it is, and where. The scan only reads files; it never changes one.

**What it finds**

* Security holes: SQL built from unprepared values, request data printed without escaping, missing nonce checks, AJAX handlers that let logged-out visitors or subscribers change site data, include paths and unserialize() fed by request data, eval() of decoded text (a common sign of a hacked or nulled theme).
* Errors: PHP syntax errors for your server's PHP version, functions removed from PHP (create_function(), each() and others), deprecated WordPress functions, CSS and JavaScript syntax errors.
* Poor structure: scripts hardcoded instead of enqueued, global names without a theme prefix, overly complex or deeply nested functions, query_posts(), @import in stylesheets.
* Standards: the WordPress PHP Coding Standards (through PHP_CodeSniffer and WordPressCS) and a subset of the WordPress CSS and JavaScript standards.

**How it works**

* Runs entirely on your server. No code or site data is sent anywhere.
* Uses PHP_CodeSniffer with WordPress Coding Standards, PHP-Parser, PHP-CSS-Parser and Peast, all running inside PHP. No shell commands, no Node.js.
* Scans in small batches, so it finishes on shared hosting. Unchanged files are not re-analysed.
* Ignores `phpcs:ignore` comments in the scanned theme, so a theme cannot hide its own problems.
* Groups findings by issue, shows the code around each one, and lets you ignore a finding with a written reason.
* Adds a "Theme code health" test to Tools > Site Health.
* WP-CLI: `wp goldseam scan` and `wp goldseam report`.

**How error recording works**

* Starts as soon as WordPress loads the plugin, early in every page load, without waiting for the rest of WordPress to start.
* Works alongside other error handlers and WordPress's own fatal error protection instead of replacing them.
* Respects the `@` operator, and leaves deprecation notices off by default because many plugins raise them on every page.
* Limits itself to 300 PHP errors a minute, and separately to 60 browser reports a minute (20 per visitor) and 1,000 different browser issues, so an error storm cannot fill your database.

= Privacy =

* Nothing is sent anywhere. Errors are stored in your site's database.
* No IP addresses, cookies or form values are stored. Query strings keep their keys only (`?step=…`), never their values. For logged-in users only the role is kept.
* Email addresses, and credentials Goldseam recognises, are removed from error messages and source lines. This works by pattern, so an unusual secret can still be stored.
* Browser error reporting can wait for visitor consent through the WP Consent API.
* Issues not seen for 30 days are deleted automatically (you can choose 1 to 365 days).

**What it does not do (yet)**

It does not fix code automatically, back up your site, or change your design.

== Installation ==

1. Upload the plugin and activate it. Error recording starts straight away.
2. Open **Goldseam > Issues** to see errors. Browser errors are on by default; you can change this under Goldseam > Issues > Settings.
3. Open **Goldseam > Code Health** and click Scan theme.

On multisite, each site has its own Goldseam > Issues screen; Code Health is under Network Admin > Themes and scans the main site's active theme.

To turn PHP error recording off without deactivating the plugin, add `define( 'GOLDSEAM_DISABLE_MONITOR', true );` to wp-config.php.

== Frequently Asked Questions ==

= Will it slow down my site? =

The error recorder does nothing until an error happens. When one does, it is grouped in memory and written once, at the end of the request. The browser script is about 3 KB, printed inline (no extra request), does nothing until an error happens, and sends reports in the background.

The theme scan runs only when an administrator starts it, in batches of about eight seconds.

= Can it break my site? =

It never writes to your theme or any other code file. It writes only to its own database tables. If recording an error fails, it gives up silently and your site carries on as it would without Goldseam.

= Why does my theme from WordPress.org have findings? =

The WordPress Coding Standards are strict, and many well-made themes print values that were escaped earlier in the code, which a scanner cannot always see. Each finding explains why it matters so you can judge it. You can ignore findings with a reason.

= Who can use it? =

Administrators (the manage_options capability; network admins on multisite). Developers can change this with the `goldseam_capability` filter.

= Where is the user manual? =

The full manual is at https://jeemplugins.com/goldseam.

= How do I get help? =

Email communication@jeemplugins.com. Include your WordPress and PHP versions (shown on the Scan details tab), your theme name and the exact message you see.

== Copyright and trademarks ==

Copyright (C) 2026 Jassim Mohammad, Jeem Plugins. Goldseam is licensed under the GPL-2.0-or-later. "Goldseam" and the Goldseam logo are trademarks of Jeem Plugins and are not covered by the GPL; changed versions must use a different name and branding.

== Screenshots ==

1. Issues: open errors grouped by cause, with level and source filters.
2. An issue: who caused it, the stack trace with the code around the failing line, and the request.
3. Issue settings: browser errors, consent, deprecations and how long to keep issues.
4. Code Health: the theme scan overview.

== Changelog ==

= 0.2.1 =

* Security: visitors' browser reports have their own rate limit and storage limit, so they can't crowd out PHP errors or fill the database.
* Security: names sent in browser reports are never used to look up files.
* Privacy: query-string values, credentials in web addresses, and email addresses are removed from error messages, and quoted secrets are hidden in source lines.
* Fixed: a theme file that crashes the server no longer blocks every scan. It is skipped and listed under Scan details.
* Fixed: a theme folder PHP can't read no longer stops the scan.
* Fixed: browser issues show the page the visitor was on.
* Fixed: ignored findings could come back after a new scan.
* Fixed: browser errors are recorded in the admin area when it has a different address from the site.

= 0.2.0 =
* New name: Goldseam (was Mendwright during development).
* New: Issues. Records PHP and browser errors, grouped by cause, with stack traces, source lines, versions and bulk actions.
* New: top-level Goldseam menu with Issues and Code Health.
* New: issue settings and a daily clean-up of old issues.

= 0.1.0 =
* First release: read-only scanner for PHP, CSS and JavaScript in the active theme.
