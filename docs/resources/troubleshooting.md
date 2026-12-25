# Troubleshooting

Start here when redirects, analytics, scheduled jobs, or settings behave differently than expected. Each section gives quick checks first, then the likely cause.

For redirect matching and JSON API checks, start with [Testing tools](testing-tools.md). **Redirect Manager → Settings → Test** shows which redirect wins, which lower-priority rules also match, whether the JSON API is ready, and the exact API response body and headers.

## Why did Excel shorten a browser version?

Older exports could drop trailing zeros when a version looked like a decimal number. Update the plugin and its LindemannRock Base dependency together, then download a fresh Excel file. Older workbooks cannot recover the original text. If Excel export rejects a value it cannot preserve, use JSON if enabled.

## Why are some labels still in English after I select Bokmål?

Check that your account **Language** is Norwegian Bokmål. Changing the formatting locale alone leaves the interface language unchanged. If you use custom translations, check the [Bokmål override path](translations.md) for this plugin. Shared controls use `translations/nb/lindemannrock-base.php`.

## A permitted page or record is missing

Redirect Manager applies Craft's current editable-site permissions to rule-bearing tools, widgets, utilities, and mutations. If a page, site, or record is unavailable:

1. For **Settings → Test**, grant both `redirectManager:manageSettings` and `redirectManager:manageRedirects`. Direct URL and API tester requests enforce the same pair. The placeholder Postman download needs only settings access.
2. In the API tester, choose one of the sites the account can currently edit. All-sites and non-editable-site diagnostic requests are intentionally unavailable.
3. If a saved dashboard widget site has since been revoked, restore that site permission or edit the widget to select an accessible site or **All Sites**. The widget does not query the stale site while access is missing.
4. Utility redirect totals include global rules plus editable sites. Utility analytics totals and the displayed clear count include editable sites only.
5. For backups, `redirectManager:manageBackups` opens the section, but create, download, restore, and delete each require their corresponding child permission.

These checks are repeated on direct actions, so changing a URL or submitting a different site does not bypass the visible Control Panel scope.

## JSON API returns 503 Service Unavailable

The JSON endpoint rejects a request with `503` when it cannot make and persist a coordinated rate-limit decision. This keeps an unrecorded request from proceeding and is different from `429`, which means the configured token has truthfully exhausted its current 60-second window.

If the endpoint returns `503`:

1. Check that Craft's configured cache component is reachable and writable.
2. Check that Craft's mutex component can acquire and release locks. On multi-node deployments, confirm every web node uses the same shared cache and coordination backend.
3. If Craft uses Redis for cache or mutex storage, check Redis connectivity and permissions from every web node.
4. Retry after the backend is healthy. Redirect Manager does not load or serialize the redirect table for the failed request.

Setting `apiEndpointRateLimit` to `0` intentionally disables all rate-limit cache and mutex work. Use that only when disabling the endpoint's request limit is an explicit deployment decision, not as a substitute for repairing shared infrastructure.

## A security command cannot update `.env`

The salt and API-token generators print the generated environment assignment even when they cannot update the project `.env` file. If either command reports a write error:

1. Copy the printed `REDIRECT_MANAGER_IP_SALT=...` or `REDIRECT_MANAGER_API_TOKEN=...` assignment to your deployment's environment configuration.
2. Check that `.env` exists, is readable and writable by the console process, and that its directory permits creation and replacement of a temporary file.
3. Retry the command after correcting the filesystem permissions if you want Redirect Manager to manage the assignment.

Redirect Manager verifies the complete candidate before replacing `.env`. A failed write, verification, permission copy, or replacement leaves the existing `.env` contents and permissions unchanged; the command does not report a successful update in that case.

## Redirects not working

A redirect exists in the CP but visiting the URL does not redirect.

**Quick checks:**

1. **Is the plugin installed and enabled?**

   ```bash title="PHP"
   php craft plugin/list
   ```

   ```bash title="DDEV"
   ddev craft plugin/list
   ```

2. **Are the database tables present?**

   ```bash title="PHP"
   php craft migrate/all --plugin=redirect-manager
   ```

   ```bash title="DDEV"
   ddev craft migrate/all --plugin=redirect-manager
   ```

3. **Is the redirect enabled?** Go to **Redirect Manager > Redirects** and check that the redirect row shows as enabled (not greyed out).

4. **Is the source URL correct?** By default, the plugin matches by path only. If the redirect source is `/old-page`, it matches the path `/old-page` — not `https://example.com/old-page`. If you need domain-specific matching, switch to `redirectSrcMatch = 'fullurl'`. For URLs carrying `utm_*`, `fbclid`, or similar parameters, enable **Strip Query String** so those parameters do not prevent an exact path match. Frontend, GraphQL, the tester, and plugin integrations all apply the same effective setting.

5. **Is another site scope winning?** A rule assigned to the requested site is considered before every global rule. Priority and rule ID apply within the site-specific and global ranks. Use **Settings → Test** to see the ordered result.

6. **Is the redirect cache stale?** Clear caches:

   ```bash title="PHP"
   php craft clear-caches/all
   ```

   ```bash title="DDEV"
   ddev craft clear-caches/all
   ```

   Then open **Redirect Manager → Settings → Cache** and check the effective storage message. On durable hosts, `file` uses plugin-owned files. On ephemeral hosts it automatically uses a suitable Craft application cache. The `redis` compatibility token and `craft` both request a suitable cross-request application cache. If Craft's cache component is unavailable or unsuitable for cross-request use, Redirect Manager disables disposable caching and logs the reason instead of falling back to ephemeral files.

7. **Check the logs.** Go to **Redirect Manager > Logs** or enable debug logging temporarily:

   ```php
   // config/redirect-manager.php
   'logLevel' => 'debug',
   ```

   Debug logging requires `devMode` to be enabled.

**Why it happens:** The redirect cache may contain an outdated version of the redirect list, the source URL may not match what the plugin is receiving, or the first matching rule may be ineligible because its destination is unsafe or its chain cycles or exceeds the depth limit. Ineligible rules receive no hit, handled analytics, `Location` header, or positive cache entry; Redirect Manager tries the next matching rule and returns a normal unhandled result when none is safe.

---

## Analytics not recording

404s are happening but nothing appears in the analytics dashboard.

**Quick checks:**

1. **Is analytics enabled?** Check `enableAnalytics` is `true` in settings (it is the master switch — disabling it stops all tracking).

2. **Is the URL excluded?** Exclude patterns skip both redirect handling and analytics. Review **Settings → Advanced → URL Filtering** if only certain paths are missing.

3. **Is the IP hash salt configured?** An error banner appears in settings when the salt is missing. Open **Redirect Manager → Setup**, or generate one from the terminal:

   ```bash title="PHP"
   php craft redirect-manager/security/generate-salt
   ```

   ```bash title="DDEV"
   ddev craft redirect-manager/security/generate-salt
   ```

4. **Check the database directly:**

   ```sql
   SELECT COUNT(*) FROM redirectmanager_analytics;
   SELECT COUNT(*) FROM redirectmanager_analytics_daily;
   ```

The first table is the bounded URL/site summary. The second contains truthful
post-cutover daily dimensions used by charts, breakdowns, redirect analytics,
percentages, and exports. After upgrading to schema 1.2.0, an existing summary
can have rows while the daily table is still empty; this is expected until new
404 requests arrive. Redirect Manager does not reconstruct dimensions that
were never stored.

**Why it happens:** Analytics requires `enableAnalytics = true`, a configured salt, and a URL that is not excluded. `analyticsLimit` does not reject incoming events; it is enforced later by scheduled cleanup.

---

## Analytics temporarily exceeds the configured limit

`analyticsLimit` is a scheduled convergence target rather than a hard request-time cap. Redirect Manager records each handled or unhandled event immediately, then the recurring cleanup job trims the oldest, lowest-hit rows back to the configured limit.

If the row count stays above the limit:

1. Confirm `enableAnalytics` and `autoTrimAnalytics` are both `true`.
2. Confirm a Craft queue worker is running.
3. Run the queue manually to process pending cleanup work:

   ```bash title="PHP"
   php craft queue/run
   ```

   ```bash title="DDEV"
   ddev craft queue/run
   ```

Setting `analyticsRetention` to `0` only disables age-based deletion. It does not disable limit cleanup while `autoTrimAnalytics` is enabled. Retention-only cleanup also remains available by setting a positive retention period with auto-trim disabled. Cleanup removes the daily history owned by each deleted URL summary. You can clear analytics manually from **Redirect Manager > Analytics** or the Redirect Manager Craft utility if you need immediate removal rather than scheduled convergence.

---

## Scheduled cleanup or backups do not reappear

Redirect Manager schedules recurring queue jobs for analytics cleanup and automatic backups. If the queue is empty after one of those jobs runs:

- Confirm the queue worker is running.
- Visit any CP page to let Redirect Manager bootstrap initial jobs.
- Check that `enableAnalytics` is on and either `analyticsRetention` is greater than `0` or `autoTrimAnalytics` is enabled.
- Check that `backupEnabled` is on and `backupSchedule` is not `disabled` for scheduled backups.

The queued job description shows when that specific queued row is due to run. Craft stores that description when the row is queued, so date/time format changes apply to newly queued rows. Existing delayed rows keep their old label until they run or are requeued. Queue labels stay compact: numeric months render numerically, while short and long month settings both render as short month names.

## A scheduled backup worker stopped during deployment

If the interrupted worker was running the previous plugin version, pause queue processing while you check its job ID, due time, and the scheduled backups in the configured storage. Older workers used a random directory name on every attempt. The new worker cannot automatically associate one of those directories with a specific queue row.

- **If you can confirm publication**, keep that backup. Check the worker log for the path, verify that `metadata.json` identifies a scheduled backup, and compare its `checksum` with the SHA-256 of `redirects.json`. With the old worker stopped, release only that interrupted job ID from Craft’s queue. Load a CP page and verify that one future scheduled backup is pending before resuming workers.
- **If publication is uncertain or no complete backup exists**, keep any existing files and allow the row to run on the updated worker. This may leave one additional snapshot for the transition. Verify the resulting backup and the next pending job before removing any duplicate through the Backups page.

## A scheduled backup shows System as its creator

This is expected. Scheduled backups belong to Redirect Manager's scheduler rather than the account whose request happens to process Craft's queue, so the Backups page shows **System** in the **Created By** column. Control Panel manual backups and backups triggered by a user import or restore keep that account's attribution.

Backups created by older plugin versions may contain a username in their stored `metadata.json`. Redirect Manager presents those scheduled entries as **System** without changing the file, checksum, restore behavior, or downloaded backup contents.

## Scheduled-backup reconciliation is deferred

With debug logging enabled, the logs can show that scheduled-backup bootstrap reconciliation was deferred because the lifecycle or portable queue lock is busy.

This debug message is expected when a scheduled backup or another scheduling operation already owns the lock. Redirect Manager leaves the queue unchanged, allows the request to continue, and retries reconciliation during a later Craft bootstrap.

These diagnostics require Craft’s `devMode` and debug logging; they are not warnings. If the message continues after the backup or settings operation has finished, confirm the queue worker is healthy and check for a stuck scheduled-backup job before restarting the worker.

## A scheduled backup still shows the previous cadence

Values in `config/redirect-manager.php` override the Control Panel. If a queued backup appears to use the wrong cadence:

1. Confirm the effective `backupEnabled` and `backupSchedule` values in the config file for the current environment.
2. Load any Craft request or run a Craft command so Redirect Manager can bootstrap. The plugin replaces a healthy pending occurrence from the previous cadence with the new daily, weekly, or monthly timing; no Control Panel resave is required.
3. Confirm a queue worker is running. A row that is already executing is allowed to finish, and its successor uses the current effective cadence.
4. Check the queue again after bootstrap. Repeated requests with an unchanged cadence retain one pending occurrence rather than creating duplicates.

If the old timing remains after these checks, review the Redirect Manager and Craft logs for queue mutex or database errors. A temporary lock conflict defers reconciliation to a later bootstrap instead of blocking the request.

## Duplicate scheduled backup jobs keep appearing

Scheduled backups and analytics cleanup should normally have one delayed queue row per next run. Redirect Manager checks for existing pending rows during bootstrap, collapses duplicate pending rows automatically, and keeps one row for the next scheduled run.

If duplicates keep returning after a deployment, check whether multiple app instances are running different plugin versions or whether scheduling settings are overridden in `config/redirect-manager.php`. For analytics, check `enableAnalytics`, `analyticsRetention`, and `autoTrimAnalytics`; for backups, check `backupSchedule` and `backupEnabled`. Config overrides prevent CP changes from taking effect, so update the config value directly.

---

## Settings save shows a validation error

Numeric settings such as cache duration, analytics limits, and backup retention must be whole numbers within the field's allowed range. If a value is invalid, Redirect Manager keeps you on the same settings page and shows the field error inline.

When a setting is overridden in `config/redirect-manager.php`, the Control Panel field is skipped during save. Change the config file value instead.

---

## Auto-redirects not being created

Entry URIs change but no redirects appear in the redirect list.

**Quick checks:**

1. **Is auto-redirect creation enabled?** Check **Redirect Manager > Settings > Auto Create Redirects** is on, or in config:

   ```php
   'autoCreateRedirects' => true,
   ```

2. **Does the entry have a URI?** Entries in sections with no URI template (or with URIs disabled) will not trigger auto-redirects. Check that the entry's section has a URI format set.

3. **Was this a new entry?** Auto-redirects are only created when an existing URI changes, not on first publish.

4. **Check the logs** for any errors during the save event.

5. **Check the source match mode.** Path-only mode creates `/old-uri → /new-uri`. Full-URL mode uses the old and new URLs for the entry's explicit site, including that site's configured domain and base path.

**Why it happens:** The plugin hooks into Craft's element save events. If the entry has no previous URI, either side is not routable, URIs are disabled for the section, or the save is a draft/revision, no redirect is created.

---

## Debug logging not showing up

Set `logLevel` to `debug` but debug entries are not appearing.

**Cause:** Debug logging requires `devMode` to be enabled in Craft's general config. When `logLevel` is set to `debug` but `devMode` is `false`, the level automatically falls back to `info`.

```php
// config/general.php
'devMode' => true, // required for debug log level
```

**Fix:** Enable `devMode` in your development environment, or use `info` or `warning` as the log level in production.

---

## Redirect creates a loop

A redirect is skipped, or an independently configured redirect outside Redirect Manager sends the browser back to the source.

**Common causes:**

- The destination URL matches the source URL (e.g., `/page` → `/page`)
- A wildcard or prefix redirect accidentally matches its own destination
- A chain of redirects creates a cycle (A → B → C → A)

**Fix:**

1. Review the redirect in the CP for obvious source/destination overlap
2. Enable debug logging and check logs for the redirect chain
3. Use **Settings → Test** to see whether a later safe candidate wins or every match is rejected
4. Use `exact` match type for specific pages instead of `wildcard` or `prefix` to avoid unintended matches

Redirect Manager detects direct, multi-hop, wildcard, prefix, and RegEx cycles before issuing a response. A cycle-producing or depth-exhausted candidate is skipped, so it cannot emit the repeated destination. If no later safe match exists, the request remains a normal unhandled 404.

---

## Geo-location showing the wrong country

All 404s show the same country or show "Unknown" in the geographic breakdown.

**In local development:** Private IP addresses (127.0.0.1, 192.168.x.x, 10.x.x.x) cannot be geolocated automatically. Redirect Manager leaves geo fields empty unless you set both defaults:

```php
// config/redirect-manager.php
'defaultCountry' => 'US',
'defaultCity'    => 'New York',
```

If either value is missing or does not match a supported location, Redirect Manager leaves the geo fields empty instead of inventing a fallback location.

**In production:** Verify that:

1. `enableGeoDetection` is `true`
2. The geo provider (`ip-api.com` by default) is accessible from your server
3. If using the free `ip-api.com` tier, check that you have not exceeded the rate limit. Consider adding a `geoApiKey` for a paid tier.

---

## Import fails or produces unexpected redirects

A CSV import completed but some redirects are wrong or missing.

**Quick checks:**

1. **Check the import count.** The import summary shows how many rows succeeded vs. failed.
2. **Review the CSV format.** Column mapping happens during the import wizard — verify the mapping was correct.
3. **Check the file size and row count.** A CSV with more than 4000 data rows is rejected as a whole; split it into smaller files and upload each separately. In `devMode`, the failure includes the row-limit detail. Outside `devMode`, the CP reports a generic parse failure and the specific reason is written to the Redirect Manager logs.
4. **Check site permissions.** Rows whose **Site ID** points at a site your account cannot edit are skipped and counted as failures. Ask an admin to grant edit access to those sites, or import as a user who has it. Rows with a blank Site ID (all sites) are unaffected.
5. **Restore from backup.** If `backupOnImport` is `true` (default), a backup was created before the import. Go to **Redirect Manager > Backups** and restore the pre-import snapshot.

---

## Redirect or import rejected as an invalid URL

Saving a redirect or importing a row fails with an invalid destination/source URL or a capture-reference error.

**Quick checks:**

1. **Use a complete URL.** A bare scheme like `https://` (no host) is rejected — enter a full URL with a host (`https://example.com/page`) or a relative path (`/page`).
2. **Avoid protocol-relative URLs.** `//host` is rejected because the browser resolves it to an external origin. Use a path (`/host`) or a full `https://` URL.
3. **Check capture references.** `$1`, `$2` only work where the match type produces captures: Wildcard (one per `*`), Prefix (`$1` = the part after the prefix), and Regex (one per capturing group). Exact Match supports only `$0`, the full matched URL. Referencing more captures than the source defines is rejected. See [Match Types](../feature-tour/redirects.md#match-types).
4. **Contact links are allowed.** `mailto:`, `tel:`, `whatsapp:`, `sms:`, `fax:`, `skype://`, `slack:`, and `msteams:` destinations are valid; executable schemes (`javascript:`, `data:`) are not.
5. **Keep captures inside a fixed destination.** Use `/new/$1` or `https://example.com/$1?from=$2`. A bare `$1`, `https://$1/path`, or a capture in the user-info or port portion of an HTTP(S) URL is rejected because the request value would control the destination's trust boundary.
6. **Check the source mode and match type.** In path-only mode, an HTTP(S) source is accepted for Exact and Prefix rules and saved as its path; the host, query string, and fragment are discarded. Regex and Wildcard source patterns are kept exactly as entered. Full-URL mode still requires a complete HTTP(S) source with a host.

If an older published redirect or an integration-created row contains an unsafe template, it remains in the database but cannot win resolution. Redirect Manager skips it and continues to the next matching safe rule in normal site-rank, priority, and rule-ID order. If every matching rule is unsafe, no redirect is issued and the request is recorded as unhandled. Skipped rules do not receive hits, handled analytics, or positive cache entries. Edit or replace the unsafe row; do not raise its priority to work around the protection.

---

## Craft Cloud warns about local backup storage

Craft Cloud's application filesystem is ephemeral: files under a custom/local backup path can disappear during deployments, restarts, or environment replacement. A selected Craft volume is also unsafe for persistent Craft Cloud backups when its underlying filesystem is local. Choose a volume using Craft Cloud's **Cloud** filesystem type and review Craft's [local filesystem migration guidance](https://craftcms.com/docs/cloud/assets.html#local).

The warning uses the effective `backupPath` and `backupVolumeUid` after `config/redirect-manager.php` overrides, so check the config file when the CP fields are disabled or differ from the warning. A valid, successfully resolved non-local filesystem suppresses this one warning, but that suppression does not certify third-party Craft Cloud compatibility.

This notice is informational and does not change backup behavior or save different settings. A missing, validation-invalid, or unresolved configured volume shows a separate unavailable-volume error instead of the Cloud warning. Redirect Manager blocks backup operations and does not write a local fallback under `backupPath` or `@storage`. Restore the configured volume, or change the effective `backupVolumeUid` in `config/redirect-manager.php` or the CP when the field is not config-controlled.

## Backup or restore stops because storage is unavailable

If Redirect Manager reports that the configured backup volume cannot be used, verify that the volume UID still exists, its filesystem component loads, and the filesystem permits the requested read or write. The configured UID remains unchanged so service resumes automatically when the same volume becomes healthy again.

Redirect Manager honors the subpath configured on the selected Craft volume. New backups and all normal backup operations use `{volume subpath}/redirect-manager/backups`. If backups created by an earlier version appear at the filesystem-root prefix `redirect-manager/backups`, they remain available in the Backups page and are labelled with that historical location. Redirect Manager checks only this exact compatibility location and does not move it automatically. When both locations contain the same backup name, the copy beneath the configured volume subpath is used first; deleting it does not also delete the historical duplicate.

A restore can also stop after its selected backup passes validation when Redirect Manager cannot create the required safety backup of the current redirects. This happens before the current redirect table is replaced. Restore volume access or permissions, confirm a backup can be created, and retry the restore. When the current redirect library is already empty, no meaningless safety artifact is required.

Creating a backup while the redirect library is empty is a successful no-op. The CP and console report that there was nothing to back up, scheduled recurrence continues, and no empty backup folder is created.

---

## Getting help

- Enable debug logging and check **Redirect Manager > Logs**
- Check Craft's general log at `storage/logs/web.log`
- For persistent issues, include your Redirect Manager version, Craft version, and relevant log entries

## SQL errors on PostgreSQL (column does not exist or is ambiguous)

```text
SQLSTATE[42703]: column "..." does not exist
SQLSTATE[42702]: column reference "..." is ambiguous
```

Either of these on a PostgreSQL install — in analytics pages, dashboards, or tracking — means you're on a version whose SQL was only exercised on MySQL. PostgreSQL folds unquoted identifiers to lowercase and resolves upsert column references differently; MySQL surfaces neither, so the issues were invisible there.

**Fix:** Update to the latest version. All plugin SQL is now dialect-safe on both MySQL and PostgreSQL.
