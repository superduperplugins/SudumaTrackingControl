# Super Duper Tracking Control

## Description

**Super Duper Tracking Control** brings everything that decides *what gets tracked* into one admin page — and lets you clean up the visits that should never have been recorded.

Matomo's exclusions only work going forward. Test visits from `localhost`, pages opened directly from disk (`file://`), your own visits from before you excluded your IP — they all stay in your reports. Tracking Control lets you find and remove them, with a preview and a confirmation step before anything is deleted.

### Features

**Environment**
- Switch each website between *Live* and *Development*. In development mode, visits are excluded on the server side, so test traffic never reaches your reports.
- Opt-out link to exclude your own browser.

**Exclusions**
- Global IP, user agent and URL parameter exclusions in one place.
- One-click helpers: add your current IP, private network ranges, a common bot preset.
- IP anonymisation settings (mask length) right next to the exclusions.
- Changes take effect immediately (tracker cache is refreshed automatically).

**Templates**
- Save exclusion rule sets as templates and apply them with one click.

**Cleanup (retroactive)**
- List visits by quick filter: `localhost`, `file://`, your own IP, test hits — within a date range.
- Tick the visits to remove, review the deletion preview, confirm.
- Every deletion is written to an audit log.
- Deliberately no "delete all" filter: only clearly identifiable unwanted traffic can be selected.

**Tracking codes**
- Code builder: combine cookieless tracking, Do Not Track and consent mode into one snippet.
- Ready-made snippets: standard, opt-out buttons, global on/off switch for other scripts.
- Consent banner generator for sites that only use Matomo: editable texts, optional privacy link, 11 colour settings with live preview, a permanent "cookie settings" link for withdrawing consent.
- Privacy policy text template (German) generated from your actual settings.

**Tracking test**
- Check whether the tracking code embedded on your website really sends hits: the test opens your site, temporarily lifts exclusions for a few minutes and reports success or a concrete reason for failure.

### Permissions

- Standalone: the page is available to super users.
- If the *Super Duper Marketing Suite* core module (`SudumaCore`) is active, site admins additionally get a restricted view for their own websites (dev/live and per-site exclusions). Global settings, templates and deletion always remain super-user only.

### Requirements

- Matomo 6
- PHP 8.1 or newer

### Languages

English, German (Germany and Switzerland), French, Italian, Spanish, Dutch.

## Support

Please report issues on [GitHub](https://github.com/superduperplugins/SudumaTrackingControl/issues).
