<p align="center">
  <img src="assets/goldseam-logo-300x300.png" width="150" height="150" alt="Goldseam logo: a bowl mended with a gold seam">
</p>

# Goldseam: WordPress Error Monitoring and Theme Code Health

**Find what breaks your site. Mend it.**

Goldseam is a WordPress error monitoring plugin that records PHP and browser errors as they happen, shows which plugin or theme caused each one, and scans your theme's code for security holes and standards problems. Everything stays on your own server.

## Plugin details

| | |
| --- | --- |
| **Plugin name** | Goldseam – Code Health & Error Monitoring |
| **Plugin URI** | https://jeemplugins.com/goldseam |
| **Description** | Finds what breaks your site and shows how to mend it. Scans your theme's PHP, CSS and JavaScript for security holes and standards problems, and records PHP and browser errors, grouped by the plugin or theme that caused them. Your data stays on your server. |
| **Version** | 0.2.1 |
| **Requires WordPress** | 6.3 or later |
| **Tested up to** | WordPress 7.1 |
| **Requires PHP** | 7.4 or later |
| **Author** | Jassim Mohammad |
| **Author URI** | https://jeemplugins.com/ |
| **Support** | communication@jeemplugins.com |
| **License** | GPL-2.0-or-later ([license text](https://www.gnu.org/licenses/gpl-2.0.html)) |
| **Text domain** | `goldseam` |
| **Domain path** | `/languages` |

## What Goldseam does

Most sites fail quietly. A plugin update raises a PHP warning on every checkout page, a script breaks the contact form on iPhones, and no one notices until a customer complains. Goldseam catches these errors, groups them, and points you at the code that caused them.

It does two jobs:

| | Issues | Code Health |
| --- | --- | --- |
| **What it checks** | Errors on your live site | Your active theme's files |
| **When it runs** | All the time, as errors happen | When you click Scan theme |
| **What it finds** | PHP warnings, fatal errors, uncaught exceptions, JavaScript errors | Security holes, PHP errors, broken CSS and JavaScript, coding standards problems |
| **Changes your files** | No | No |

## Track PHP and JavaScript errors in WordPress

Goldseam starts recording as soon as WordPress loads it, early in every page load, and keeps going until the page is sent. Errors with the same cause are grouped into one issue, so a warning that happens 500 times is one line in your list, not 500.

For each issue you see:

- **Who caused it:** the plugin, theme or must-use plugin whose code raised the error, and its version.
- **Where in the code:** the stack trace, with the lines of code around the failing line. WordPress core and library code is folded away so your eye lands on the part that matters.
- **When and how often:** first seen, last seen, how many times, and up to 20 recent examples.
- **The visit behind it:** the page, the kind of request, and for browser errors the visitor's browser, system and device.

You can mark an issue as resolved, ignore it or reopen it, one at a time or in bulk. **A resolved issue reopens by itself if the error comes back**, so you know when an update didn't really fix it.

## Scan your theme for security holes and coding standards problems

Code Health reads every PHP, CSS and JavaScript file in your active theme, and in its parent theme if you use a child theme. It reports each problem in plain language: what is wrong, how serious it is, and where.

It looks for:

- **Security holes:** database queries built from unchecked values, visitor input printed without escaping, missing nonce checks, and code often found in hacked themes.
- **Errors:** PHP syntax errors for your server's PHP version, functions removed from PHP, deprecated WordPress functions, and CSS and JavaScript syntax errors.
- **Poor structure:** scripts added without enqueueing, global names without a prefix, and overly complex functions.
- **Standards:** the WordPress Coding Standards for PHP, and a subset of the CSS and JavaScript standards.

The scan runs in short batches, so it finishes on shared hosting, and files that haven't changed aren't scanned again.

## Your data stays on your server

- Nothing is sent anywhere. Errors are stored in your site's own database.
- No IP addresses, cookies or form values are stored. Web addresses keep their query keys but not the values (`?step=…`). For logged-in users, only the role is kept. Email addresses, and credentials Goldseam recognises, are removed before an error is stored. This works by pattern, so an unusual secret can still be kept.
- Browser error reporting can wait for visitor consent through the WP Consent API.
- Issues not seen for 30 days are deleted automatically. You can choose anywhere from 1 to 365 days.

## Install Goldseam

1. In your WordPress admin, go to **Plugins > Add Plugin > Upload Plugin** and upload `goldseam-0.2.1.zip`.
2. Click **Activate**. Error recording starts straight away.
3. Open **Goldseam > Issues** to see errors as they happen.
4. Open **Goldseam > Code Health** and click **Scan theme**.

To change what Goldseam records, go to **Goldseam > Issues > Settings**.

The [user guide](https://github.com/jeemplugins/goldseam/blob/main/docs/USER-GUIDE.md) explains every screen and setting.

On multisite, each site has its own Issues screen. Code Health is under **Network Admin > Themes**.

## Questions

### Will Goldseam slow down my site?

No. The error recorder does nothing until an error happens. When one does, it is grouped in memory and saved once, at the end of the page load. The browser script is about 3 KB, is printed inside the page so it adds no extra download, and sends its reports in the background. The theme scan runs only when an administrator starts it.

### Can Goldseam break my site?

It never writes to your theme or any other code file, only to its own database tables. If recording an error fails, Goldseam gives up quietly and your site carries on as it would without it.

### How is this different from the PHP error log?

The PHP error log is a long text file on your server with every error in order, repeated each time it happens. Goldseam groups repeats into one issue, names the plugin or theme responsible, shows the code around the error, and adds the JavaScript errors that never reach the server log. It also tells you when an error you fixed comes back.

### What happens to errors from other plugins?

They are recorded and named. Goldseam shows you that, for example, the "Shop" plugin version 2.3.0 called a function that doesn't exist. You can then update that plugin or send the issue details to its author.

### Can I turn off error recording?

Yes. Turn off browser errors under **Goldseam > Issues > Settings**. To stop recording PHP errors without deactivating the plugin, add this line to `wp-config.php`:

```php
define( 'GOLDSEAM_DISABLE_MONITOR', true );
```

### Who can see the Issues and Code Health screens?

Administrators only. On multisite, that means network administrators. Developers can change this with the `goldseam_capability` filter.

## Get help

- **User guide:** [docs/USER-GUIDE.md](https://github.com/jeemplugins/goldseam/blob/main/docs/USER-GUIDE.md)
- **Plugin page:** https://jeemplugins.com/goldseam
- **Email support:** communication@jeemplugins.com. Include your WordPress and PHP versions (shown on the Code Health > Scan details tab), your theme name and the exact message you see.
- **Developer notes:** architecture, REST API, hooks and tests are in `DEVELOPERS.md` in the source repository.

## Changelog

### 0.2.1

- Security: visitors' browser reports have their own rate limit and storage limit, so they can't crowd out PHP errors or fill the database.
- Security: names sent in browser reports are never used to look up files.
- Privacy: query-string values, credentials in web addresses, and email addresses are removed from error messages, and quoted secrets are hidden in source lines.
- Fixed: a theme file that crashes the server no longer blocks every scan. It is skipped and listed under Scan details.
- Fixed: a theme folder PHP can't read no longer stops the scan.
- Fixed: browser issues show the page the visitor was on.
- Fixed: ignored findings could come back after a new scan.
- Fixed: browser errors are recorded in the admin area when it has a different address from the site.

### 0.2.0

- New name: Goldseam (called Mendwright during development).
- New: Issues. Records PHP and browser errors, grouped by cause, with stack traces, source lines, versions and bulk actions.
- New: a Goldseam menu with Issues and Code Health.
- New: Issues settings and a daily clean-up of old issues.

### 0.1.0

- First release: a read-only scanner for PHP, CSS and JavaScript in the active theme.

## License

Goldseam is free software under the [GNU General Public License v2.0 or later](https://www.gnu.org/licenses/gpl-2.0.html); see `LICENSE` and `COPYRIGHT.md`. Copyright © 2026 Jassim Mohammad, [Jeem Plugins](https://jeemplugins.com/).

"Goldseam" and the Goldseam logo are trademarks of Jeem Plugins and are not licensed under the GPL. Changed versions must use a different name and branding; see `TRADEMARKS.md`.

To report a security problem, see `SECURITY.md`.
