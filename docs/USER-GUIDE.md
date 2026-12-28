# Goldseam user guide

This guide is for site owners. You don't need to know how to code.

Goldseam does two jobs:

- **Issues** records errors on your live site and tells you which plugin or theme caused each one.
- **Code Health** checks your theme's files for security holes and mistakes when you ask it to.

It doesn't change your theme or plugins. It shows you what is wrong, so you or a developer can fix it.

**In this guide:** [Install](#install-goldseam) · [Your first 10 minutes](#your-first-10-minutes) · [Issues](#issues-errors-on-your-live-site) · [Code Health](#code-health-check-your-theme) · [Settings](#settings) · [Privacy](#privacy) · [Problems and answers](#problems-and-answers) · [Remove](#turn-off-or-remove-goldseam)

## Install Goldseam

You need WordPress 6.3 or later, PHP 7.4 or later, and an administrator account.

1. In your WordPress admin, go to **Plugins > Add Plugin > Upload Plugin**.
2. Choose the Goldseam zip file and click **Install Now**.
3. Click **Activate**.

A **Goldseam** item appears in the admin menu. Error recording starts straight away.

To update from an earlier version, upload the new zip the same way and click **Replace current with uploaded**. Your issues and scan results are kept.

> Use the release zip, which is named like `goldseam-0.2.1.zip`. The "Download ZIP" button on GitHub gives you the source code without the scanner's libraries, so Code Health won't work.

## Your first 10 minutes

1. Open **Goldseam > Code Health** and click **Scan theme**. Leave the page open until it finishes.
2. Look at **Fix first** on the Overview tab. Those are the problems that matter most.
3. Visit a few pages of your site, including your contact form or checkout.
4. Open **Goldseam > Issues** and see whether any errors were recorded.

An empty Issues screen is good news: nothing has gone wrong since you activated the plugin.

## Issues: errors on your live site

![The Issues screen, with errors listed by level and cause](images/issues.png)

Errors with the same cause are grouped into one issue. A warning that happens 500 times is one line that says "Seen 500 times".

### What the levels mean

| Level | What it means | What to do |
| --- | --- | --- |
| **Fatal** | A page stopped working | Deal with it today |
| **Error** | Something failed, often in the visitor's browser | Look at it soon |
| **Warning** | The code hit a problem but carried on | Look at it when you can |
| **Notice** | A small mistake in the code | Usually safe to leave |
| **Deprecated** | The code uses something PHP or WordPress will remove | Check before you upgrade |

### Find an issue

- **Open issues by cause** shows which plugins and themes have the most problems.
- The buttons under it filter by level, and by server (PHP) or browser (JavaScript).
- **Search** looks through the error messages and code locations.

### Read an issue

Click an issue to open it.

![One issue, with the cause, the code and the page it happened on](images/issue-detail.png)

- **Caused by** and **Version** name the plugin or theme to look at.
- **What happened** is the error message.
- **Where in the code** is for developers. It shows the lines around the problem.
- **Request** shows the page it happened on.
- **Older** and **Newer** step through recent examples. Goldseam keeps up to 20 for each issue.

### Fix an issue

1. **Update** the plugin or theme named under **Caused by**. That fixes many errors.
2. If the error comes back, **send the details to its author**. Copy the message, the version and the code location.
3. If the page is broken and you can't wait, deactivate that plugin or switch to another theme until there is a fix.

Then click one of these buttons:

- **Mark as resolved:** you think it is fixed. If the error happens again, the issue reopens and says "Came back after being resolved".
- **Ignore:** you know about it and don't want to see it. It stays ignored even if it happens again.

To change several issues at once, tick their boxes and use the buttons that appear.

## Code Health: check your theme

![The Code Health overview, with a score out of 100](images/code-health.png)

Click **Scan theme**, or **Scan again** after a change. Goldseam checks your active theme, and its parent theme if you use a child theme. It doesn't check plugins.

### The score

The score starts at 100. Each kind of open problem takes points off:

| Severity | Points for each kind of problem |
| --- | --- |
| Critical | 15 |
| High | 8 |
| Medium | 3 |
| Low | 1, up to 10 in total |

Don't aim for 100. Deal with **Critical** and **High** first. Many good themes have some Medium and Low findings.

### Review the findings

![The Findings tab, with filters for severity, type and file](images/findings.png)

Open the **Findings** tab and click a finding to see why it matters and each place it appears. The label tells you what kind of fix it needs:

- **Formatting only:** the layout of the code. Fixing it can't change your site.
- **Code change, needs review:** a developer should make the change and test the page.
- **Needs your decision:** the right fix depends on how your site should work.

### Who should fix it

The **Who owns this code** box on the Overview tab tells you where your theme came from:

- **From WordPress.org** or **Updated by its vendor:** send the findings to the theme's author. If you edit the files yourself, the next update removes your changes.
- **Child theme** or **Custom or bought elsewhere:** the code may be yours. Ask your developer to fix it.

Click **Download CSV** to get a spreadsheet of every finding that you can send to them.

### Ignore a finding

If your developer says a finding is safe:

1. Open the finding. To ignore only some places, tick them.
2. Click **Ignore all places** (the wording changes with how many are ticked).
3. Write a short reason and click **Ignore with this reason**.

Ignored findings no longer affect the score. You can see and reopen them under **Findings > Ignored**.

## Settings

Go to **Goldseam > Issues** and open the **Settings** tab.

![The Settings tab, with deprecation notices turned on and issues kept for 14 days](images/settings.png)

The picture shows changed settings. The table shows what you start with.

| Setting | At first | What it does |
| --- | --- | --- |
| **Record browser errors** | On | Records JavaScript errors from your visitors' browsers |
| **Wait for visitor consent** | Off | Records browser errors only after the visitor accepts statistics cookies. Needs a consent plugin that supports the WP Consent API; without one, no browser errors are recorded |
| **Record deprecation notices** | Off | Adds warnings about code that will stop working in a later version. Useful before an upgrade, noisy the rest of the time |
| **Keep issues for** | 30 days | Deletes issues that haven't happened for this long. You can choose 1 to 365 days |

Click **Save settings** when you're done.

## Privacy

- Everything stays in your own site's database. Goldseam sends nothing to us or anyone else.
- It doesn't store IP addresses, cookies or what people type into forms.
- It stores page addresses without the values after the question mark, and the visitor's browser, system and type of device.
- For errors that happen on your server while someone is logged in, it stores their role, such as "editor", but not their name.
- It removes email addresses, and passwords and keys it recognises, from what it stores. It can't recognise every kind of private text, so don't share screenshots of an issue without reading them first.

If your privacy policy lists what your site collects, consider mentioning browser error reports. You can also turn on **Wait for visitor consent**.

## Problems and answers

**The scan stopped with an error.** Click the scan button again. Goldseam skips a file that crashed the server and carries on. Look under **Scan details > Files the scanner could not finish** to see which file it was.

**It says the server is missing PHP extensions.** Send the message to your hosting company and ask them to turn those extensions on.

**It says another plugin already loaded its own copy.** Deactivate other code-checking plugins, scan, then activate them again.

**It says the scanner libraries are missing.** You installed the source code instead of the release zip. See [Install Goldseam](#install-goldseam).

**I know there was an error, but it isn't listed.** Check that the level and source filters are set to show everything, and look under **Resolved** and **Ignored**. Some errors happen before WordPress loads any plugin, and Goldseam can't see those. Your host's PHP error log can.

**A browser issue blames a plugin I don't have.** Browser reports come from visitors' devices, and anyone can send a false one. If you see it once and never again, ignore it.

**I can't see the Goldseam menu.** Only administrators can. On a multisite network, only network administrators can.

**I run a multisite network.** Each site has its own Issues screen. Code Health is under **Network Admin > Themes** and checks the main site's theme.

**Will it slow down my site?** Error recording does very little until an error happens. The theme scan runs only when you start it.

## Turn off or remove Goldseam

- **Stop recording browser errors only:** turn off **Record browser errors** in Settings.
- **Stop recording PHP errors but keep Code Health:** ask your developer to add `define( 'GOLDSEAM_DISABLE_MONITOR', true );` to `wp-config.php`. Turn off browser errors in Settings as well.
- **Pause everything:** go to **Plugins** and click **Deactivate**. Your recorded issues are kept.
- **Remove everything:** deactivate Goldseam, then click **Delete**. This permanently deletes its recorded issues, scan results and settings.

## Get help

Email **communication@jeemplugins.com** with:

- your WordPress and PHP versions, shown under **Code Health > Scan details**
- your theme's name
- the exact message you see

Found a security problem in Goldseam itself? Follow the [security policy](../SECURITY.md) instead.
