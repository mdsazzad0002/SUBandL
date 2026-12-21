# SUBandL — Software Update, Backup and License

A drop-in Laravel package (Laravel 10–13, PHP 8.1+) that adds the following to any application:

- **License / subscription**: verifies the license with the provider portal and binds it to the device. Access is gated when the license is invalid or expired, with a grace period, and optional modules can be enabled per license.
- **Updater**: one-click, step-by-step version updates. It takes a backup before updating, verifies the checksum, blocks zip-slip paths, protects files that must not be overwritten, runs migrations and removes files that a release lists for deletion.
- **Backup**: chunked, resumable database uploads to the provider. Supports MySQL/MariaDB, PostgreSQL and SQLite.

The folder is self-contained. Put it anywhere (`packages/SUBandL`, `modules/subandl`, `../shared/SUBandL`, …) and point Composer at that folder.

---

## Install in a project

### 1. Tell Composer where the package is

**From GitHub (recommended for new projects).** In the project's `composer.json`:

```json
"repositories": [
    { "type": "vcs", "url": "https://github.com/mdsazzad0002/SUBandL" }
],
```

```bash
composer require subandl/subandl:^1.0
```

**Option A: Composer path repository.** Use this for a normal package install. In the project's `composer.json`:

```json
"repositories": [
    { "type": "path", "url": "packages/SUBandL", "options": { "symlink": false } }
],
```

```bash
composer require subandl/subandl:@dev
```

`symlink: false` copies the package into `vendor/`, so a release zip that ships `vendor/` contains real files and not a symlink. Run `composer update subandl/subandl` after you edit the package.

**Option B: direct autoload.** Use this when the package lives inside the project's repository, which is how this POS project does it. In `composer.json`:

```json
"autoload": { "psr-4": { "SUBandL\\": "packages/SUBandL/src/" } }
```

Then register the provider in `config/app.php` under `providers` (or in `bootstrap/providers.php` on Laravel 11+):

```php
SUBandL\SUBandLServiceProvider::class,
```

Run `composer dump-autoload`.

> Register the provider explicitly even with Option A when `bootstrap/cache/packages.php` is committed or shipped. If a customer's cached manifest was built before SUBandL existed, package discovery will not load it. Registering twice is harmless.

The package also works from a private Git repository (`"type": "vcs"`) or from a zip (`"type": "artifact"`).

### 2. Configure and migrate

```bash
php artisan subandl:install              # publishes config/subandl.php, runs the migration (Blade UI)
php artisan subandl:install --ui=vue     # or --ui=react
```

Add to `.env`:

```dotenv
SUBANDL_SOFTWARE_SLUG=my-product        # the product slug on the portal
SUBANDL_PROVIDER_URL=https://portal.likesoftbd.com
APP_VERSION=1.0.0
# SUBANDL_LICENSE_KEY=...               # optional; only seeds the first install
```

The older `LICENSE_PROVIDER_URL`, `LICENSE_SOFTWARE_SLUG` and `LICENSE_KEY` variables still work as fallbacks.

The migration is **idempotent**. On a fresh database it creates the tables. If the tables already exist (a project that had the license system before it became a package), it only adds the missing columns. Existing license rows, device IDs and history are kept.

### 3. Done

Open `/subscription`. Middleware, routes, the scheduler and the UI all register themselves. You do not need to edit the Kernel or `bootstrap/app.php`.

---

## What gets registered

| Piece | Details |
|---|---|
| Routes | `/subscription`, `/subscription/{license,update,backup}`, `/license/*` JSON endpoints, `/subandl/widget` + `/subandl/assets/*` (widget), `/terms`, `/clear-cache`. Everything except `status` and `health-report` requires `auth`. |
| Middleware | `EnsureLicenseValid` (redirects when the license is unusable), `RunScheduledTasks` (a web-triggered cron for hosts without one) and `InjectWidget` (adds the [global widget](#global-widget) to every HTML page). All three are appended to the `web` group and are also available as the `subandl.license`, `subandl.scheduler` and `subandl.widget` aliases. |
| Scheduler | `subandl:license-check` every 30 minutes, `subandl:update-check` hourly (announces a new version; installs it only with `update_auto_apply`), `subandl:backup` every 15 minutes. Each one self-throttles. |
| Commands | `subandl:install`, `subandl:status`, `subandl:license-check [--force]`, `subandl:update-check [--force]`, `subandl:backup [--force]`, `installergenerate` ([installer packages](#installer-packages)) |
| Events | `SUBandL\Events\LicenseVerified`, `UpdateFinished`, `BackupFinished` |

Add the system cron (`* * * * * php artisan schedule:run`) when you can. Without it, the web scheduler still triggers the checks from page visits.

---

## Runs on any host

Linux (Ubuntu/Debian/CentOS, cPanel, Plesk, CloudLinux, CyberPanel/LiteSpeed), macOS (Homebrew, MAMP, XAMPP) and Windows (XAMPP, WAMP, Laragon, IIS) work without configuration:

| Concern | How it is handled |
|---|---|
| Background tasks | `nohup setsid` on Linux, `nohup` on macOS, `start /B` on Windows. With `exec`/`popen` disabled, the web scheduler runs the check after the response (PHP-FPM / LiteSpeed) and the buttons run inline. |
| CLI `php` | Found automatically, even under php-fpm, Apache mod_php (XAMPP/WAMP, where `PHP_BINARY` is `httpd.exe`) or IIS. Only a binary of the site's own PHP version is used. Override: `SUBANDL_PHP_BINARY`. |
| Database backup | `mysqldump` / `mariadb-dump` / `pg_dump` from the PATH or the stack's own folder (`C:\xampp\mysql\bin`, `C:\wamp64\bin\mysql\*\bin`, Laragon, MAMP, Homebrew, `/opt/lampp`). Without it (or with `proc_open` disabled) MySQL/MariaDB is dumped by the built-in PHP dumper — tables, data, views and triggers, restorable with `mysql` or phpMyAdmin. Override: `SUBANDL_MYSQLDUMP`, `SUBANDL_PG_DUMP`. |
| HTTPS to the provider | php.ini's CA file, else the bundle from `composer/ca-bundle` — XAMPP/WAMP PHP has none and would fail with *cURL error 60*. Override: `SUBANDL_HTTP_VERIFY` (a CA file path). |
| Updates | Need the PHP `zip` extension (`extension=zip` in php.ini — off in a fresh XAMPP); the update screen says so when it is missing. `.env` keeps its own line endings. |
| Backup in the background | "Update now" starts at once. The pre-update backup (only when one is due, as before) runs as a detached process: it dumps the database while the package downloads and merges, and the migrations wait only for that dump, so the backup is always from before the database changes. The upload to the provider continues in the background; should it fail, the dump is kept in the backup staging folder. Without a way to spawn a process, or with `update.background_backup` off, the update waits for the whole backup first as before. `update.prefetch` (off by default) also downloads a new version's package ahead of time. |
| Long updates | The browser applies an update in short requests of about `update.chunk_seconds` (10s) each: the package streams in with one Range request per chunk (hashed on the way in, so no extra pass to verify it), the merge keeps its place between requests, and backup, migrations and each post-update command get a request of their own. No request runs into a FastCGI / proxy timeout (Laragon, WAMP, IIS), and a single-threaded `php artisan serve` on Windows still shows live progress. A request that dies is resent and carries on where it stopped. The scheduler and `SUBandL::update()` run the same steps in one go. |
| An update that breaks the site | Before anything is written the package is checked: damaged PHP files, the PHP version and extensions it needs, free disk space. The files it replaces are kept (`storage/app/update-rescue`) until the update is over. If the new version does not start, a migration fails, or nobody carries the update on (window closed, server restarted), the previous version is put back by itself: by the updater, by the first request that fails (while an update runs `public/index.php` includes a guard), by the update window through `public/subandl-rescue.php`, or by hand with `php subandl-rescue.php` in the project folder (PHP 7.0+, needs neither Laravel nor `vendor/`). The script and the guard only exist while an update runs; in the browser the script needs that update's one-time token, and it restores only the updater's own copies. **Exception:** once migrations have started that change or remove something (anything but new tables, optional columns and indexes), old code may not fit the tables, so the files stay; the database was copied first to `storage/app/update-rescue/database-before-update.sql`, and `php subandl-rescue.php --force` puts the files back. The database is never restored by itself: sales entered since would be lost. Off: `SUBANDL_UPDATE_RESCUE=false`; without the database copy: `SUBANDL_UPDATE_DATABASE_COPY=false`. |
| Restricted hosts | `open_basedir` and `disable_functions` (`exec`, `proc_open`, `set_time_limit`) never cause an error; the package uses whatever is allowed. |

`php artisan subandl:status` ends with an **Environment** table showing what this host will use (CLI php, background method, dump tool, CA bundle, zip, writable storage).

---

## Global widget

`InjectWidget` adds a small edge tab to every page for signed-in users. You don't need to change any layout. It works the same in Blade, Vue and React apps, and it follows Inertia page visits. The tab opens an offcanvas panel (1000px wide, at most 75% of the screen, full width on phones) with two tabs:

- **License.** The payment details (amount due, open invoices, paid-through date, how to pay), then the license status and the license key form (Save & verify, Refresh).
- **Update & Backup.** The installed version, update status and "Check for update"; the last successful backup, the automatic-backup toggle and "Backup now"; and the update and backup history.

With the Blade UI, `/subscription/license` and `/subscription/update` render only a placeholder, and the widget shows the same panel there full screen as the page itself ("page mode": no close button, a Back link instead). The subscription UI therefore exists only once. With `widget.enabled` off, those pages fall back to the standalone Blade markup.

**Payment reminder.** While money is owed, a payment modal pops up on its own. Once the payment is late (the grace period is running) it comes back every `widget.reminder_minutes` (10), and a banner at the bottom of the screen stays until the payment arrives, so "Remind me later" hides only the popup. Before the due date the popup comes back every `widget.due_reminder_hours` (24) instead. While a payment is owed the license is re-verified every `verify_cache_minutes_when_due` (30), so a payment unlocks the app within minutes.

When the provider reports a newer version, a **modal** offers "Update now", which runs the same step-by-step updater as the subscription page: check the provider server, back up and install, then reload. "Later" snoozes that version for `widget.update_snooze_hours`. If the provider sets `force_update`, the modal has no "Later" button.

The License tab follows the `license` access ability (the payment reminder is shown to everyone), and the update and backup sections follow the `update` and `backup` abilities. Everything is configured under `widget` in `config/subandl.php`: `enabled`, `edge_tab` (the floating edge button; turn it off when your UI opens the panel with `data-subandl-open`), `hidden_on`, `reminder_minutes`, `update_snooze_hours` and `payment_greeting`. To open the panel from your own UI, add `data-subandl-open` (optionally `="license"` or `="update"`) to any element or call `window.SUBandLWidget.open(tab)`. On a link, keep the `href` to `/subscription/...` as the fallback: the widget cancels the navigation only when it is loaded.

The widget also sends a tab that was left open to the subscription page once the stored license becomes unusable, so the host application needs no polling of its own.

### Notices from the provider

Notices written on the portal (Admin › Products › Notices) reach the software with no extra request: the provider adds the current list as `notices` to every `/api/verify-license` and `/api/check-update` answer, and `NoticeStore` keeps it (each answer replaces the list, so a notice removed on the portal disappears with the next check). A notice can go to every software, to one software or to one license, with an optional start and end time.

The widget shows them to every signed-in user: a **Notices** tab with an unread count, and, for notices marked *popup*, a popup once per browser ("Got it" marks it read; an edited notice shows again). The payment reminder comes first; the update modal waits until the notice is closed. A notice is plain text (line breaks kept) with an optional `http(s)` button link. New notices arrive within `update_check_hours` (2) while the license is valid. Open the tab from your own UI with `data-subandl-open="notices"` or `SUBandLWidget.open('notices')`.

### Page loads never contact the provider

Every page, the widget's `/subandl/widget` snapshot and the middlewares read only the stored state. License, update and backup checks run as detached background processes (`RunScheduledTasks` or the scheduler), each throttled on its own. A provider that is slow or down therefore never delays a page, and a failed check never overwrites the last good license state. The only calls from the browser to the provider are the reachability ping, which one browser makes at most once every 30 minutes, and actions a user starts explicitly (Save License, Refresh, Check for update, Update now, Backup now).

### Plans: monthly and lifetime

The provider decides, and SUBandL shows it:

- **Monthly.** The license runs to its paid-through date. Every paid monthly fee moves that date one month on. After it passes (or after an unpaid fee's due date), the app keeps working for the grace days with a reminder, then pauses until the fee is paid. Updates are always included.
- **Lifetime.** The license never expires. New versions come only with the monthly **update subscription**. Without it the update modal still announces a new version, marked as locked with its monthly price, but the version can't be installed.

### Health check before every live call

Every live call is preceded by a server-side ping to the provider (`/api/ping`): license checks, update checks (the source of the update popup), backups and updates. While the provider is unhealthy, no live call is made at all. The ping and the live call are each tried at least twice (`health_attempts`, `live_attempts`). If they still fail, automatic work waits `health_retry_minutes` (at least 30) and then tries again by itself. An explicit click (Check for update, Backup now, Update now) probes again right away.

Every step is written to the **activity log** (`license_activity_logs`), which appears in the History table on the Update & Backup page next to backups and updates. For example: "Provider unreachable after 2 attempts (Connection timed out); update check skipped. Next try after 21:48", or "/check-update answered on attempt 2". The Update card also shows whether the provider server is reachable and when the next try is.

### Local or live, device serial and tamper detection

**Local or live.** Only a public domain is *live*. `localhost`, every IP address (private or public), a bare host name and dev names (`*.test`, `*.local`, `*.localhost`, `*.lan`, …) are *local*. The License tab shows which one the site is running on.

**Device serial.** The device is the machine's own serial: the hardware (SMBIOS) UUID on Windows (MachineGuid when the board ships a placeholder), `IOPlatformUUID` on macOS and `/etc/machine-id` on Linux. It is read once and kept in the system temp folder, which is never copied with the project. The stored fingerprint (`license_installations.fingerprint`) is `sn:` + a hash of it. Where no serial can be read (`exec` disabled), host name + install folder is used as before, without enforcement.

**Tampered, or challenged.** Two kinds of verdict, split by who can actually judge.

The install counts as **tampered**, and access pauses with the reason on screen, when:

- it is licensed for a public domain, is browsed locally, **and the machine is not the one it is licensed to** (a copy of the live site opened on `localhost` or an IP elsewhere), or
- it is running **locally** on a device whose serial is another machine's.

Both are cases with no live domain, so the portal has nothing to match the install against and the device must be enforced here. **A local install therefore stays bound to its device, as before.**

**Opening a live-licensed install on a local address is not tampering.** Reaching your own server through `http://bmspos.localhost/`, `127.0.0.1` or a hosts alias is normal for the owner, and on the machine the license is bound to it is plainly the same installation — the portal agrees, letting a domain-less request through on that machine's own serial. So the app keeps working and the widget shows a dialog saying the address is being confirmed. It has no close button, because it is not asking anything — it closes itself: it asks the provider straight away rather than waiting for the five-minute state poll, and goes as soon as the answer arrives. If the provider is slow or unreachable it goes anyway, since nothing is gated on it and a dialog only the provider could dismiss would trap the user; the next page tries again, at most once every five minutes. An accepted answer is remembered for `local_access_confirm_hours` (24, and never less than a day). Only **another** machine makes a local visit a copy, and that still locks at once.

A signature cannot stand in for the serial here: a full copy brings the database, and the signing secret with it. The serial is the one thing a copy cannot carry — `DeviceSerial` keeps it in the system temp folder, never in the project. An install upgraded from before device serials has no `sn:` fingerprint, so nothing can vouch for its machine and a local visit still locks; the first ordinary page load re-baselines it (see `changed()`), after which it behaves as above.

A device change on a **live** domain is not decided here any more — it is raised as a **challenge** (`challenge: "device_changed"`; local-address access is the other one, `local_host_on_live_license`) for the portal, which holds the domain binding and the branch count and so can tell a hosting migration, a rebuilt container or a restored backup from a second copy. The portal's signed `ok` re-baselines the device; its `device_mismatch` locks. Nothing locks while a challenge is open, and it is re-asked at most once per `challenge_retry_minutes` (60). The signature matters here: only an answer the install could verify may clear a device, or a look-alike API would clear it by replying `ok`.

> **During rollout:** until the portal answers `challenge`, a **live** install is not device-locked — the question is asked and never resolves, and an unanswered question must not lock a paying customer out. Local installs are unaffected. See [PROVIDER-SPEC.md](PROVIDER-SPEC.md) §2b.

This is decided on every request and never stored: the provider sees the copied `device_id`, so a provider verdict can't clear it. Upgrading from an older version only records the serial; old host + folder fingerprints are never enforced. To move a site to a new machine on purpose, clear `fingerprint` in `license_installations` there. Every provider call also sends `device_fingerprint` and `environment`, for a provider that binds the device.

When a request comes from a different public domain than the known one, the license is re-verified live right then (`verify_on_identity_change`). The live call gives up after `identity_check_timeout` seconds (5); while the provider is down the page carries on with the stored state. Background checks send the stored domain, so the provider's domain binding applies to them too. **A different public domain is not tampering** — the provider decides, and a genuine site move is approved and remembered.

**APP_URL is not part of any of this.** It is neither the binding, nor the tamper baseline, nor what a domain change is measured against, so a deployment whose `APP_URL` does not match the host it is served on is never flagged, and editing it in `.env` cannot move, hide or claim a domain. The domain a license is bound to is `license_installations.domain` here and the provider's own record there, and it is only ever set from a host a **signed-in user was actually browsing** — observed, not configured. `APP_URL`'s host is still reported, as `configured_host`, purely so the portal can show it and flag a divergence. The one exception is a brand-new install that has never been bound and has no admin logged in yet, where it is the only hint available. `php artisan subandl:status` lists it as "not used for licensing".

Behind a reverse proxy, configure trusted proxies so Laravel sees the public host. Otherwise the internal host or IP counts as local and the site reads as tampered. (`APP_URL` used to paper over this; it no longer does, because the same mechanism let a copy announce the licensed domain.)

### Signed license answers

`provider_url` is config, so a copy can be pointed at a look-alike API that answers `{"license_valid": true}` to everything — which would bypass the domain binding, the device serial and the tamper check at once, since those only decide what is *sent*. So each install has its own `signing_secret` (generated at install, in `license_installations`):

- every call carries `nonce`, `signed_at` and `install_signature`, an HMAC-SHA256 over the key-sorted payload — the provider rejects a replayed or edited one;
- the secret itself reaches the provider **once**, on the first `/api/verify-license`, and never again after the provider's first signed answer (`secret_registered_at`). A `.env` repointed at a fake API on an install that has already registered gets no secret, so it cannot sign a verdict;
- the provider signs its answer, and an answer whose signature is wrong is treated as **unreachable**, never as invalid — a forgery leaves the stored state alone and locks nothing.

Set `SUBANDL_REQUIRE_SIGNED_RESPONSE=true` once the portal signs, to reject unsigned answers too. Leave it off until then. See [PROVIDER-SPEC.md](PROVIDER-SPEC.md) for what the portal must implement.

### Instant refresh from the portal (webhook)

`POST /subandl/webhook` lets the portal say "the license changed — check now"
right after a payment, a due or a block. The app then re-verifies live, so the
change shows at once instead of at the next scheduled check. The request carries
no license data, only a signature: `X-SUBandL-Timestamp` and
`X-SUBandL-Signature` = HMAC-SHA256 of `"{timestamp}.{body}"` keyed with the
license key (max 5 minutes old). Re-checks are throttled to one per
`webhook.throttle_seconds`. The route sits outside the `web` group (no session,
CSRF or license redirect). Turn it off with `webhook.enabled = false`.

### Daily backup guarantee

Automatic backups (customer toggle on) run every `backup_interval_hours` (8, never less than `backup_min_interval_hours`). With `backup_daily_minimum` on (the default), a backup also runs whenever there has been no **successful** backup in the last 24 hours, even when the customer's automatic backup toggle is off. After a failure it retries every `backup_daily_retry_minutes`. It needs a usable license, and it runs from the scheduler, the web scheduler and the widget, so it works without a system cron.

### Updates: notify, then apply

With `update_auto_apply` set to `false` (the default), `subandl:update-check` only records the newest version and the widget's modal asks the customer to apply it. Set it to `true` to install new versions unattended, which is how v1.1 behaved.

---

## Using it in code

```php
use SUBandL\Facades\SUBandL;

SUBandL::isValid();                   // cached, no HTTP call
SUBandL::state()->expires_at;         // the full license row
SUBandL::verify(force: true);         // live check
SUBandL::module('careflow');          // ['ok' => true, 'enabled' => true, 'message' => null] via /api/feature-status
SUBandL::checkUpdate();               // notify only
SUBandL::update();                    // applies the next single version step
SUBandL::backup(force: true);
SUBandL::client()->verify()['max_branches'];
```

Protect a single route group only, instead of the whole `web` group:

```php
// config: 'middleware' => ['auto_register' => false]
Route::middleware(['web', 'auth', 'subandl.license'])->group(...);
```

---

## Customising

Everything lives in `config/subandl.php`:

- **UI**: see [User interface](#user-interface-blade-vue-react) below.
- **Permissions**: set `access.resolver` to any class implementing `SUBandL\Contracts\AccessResolver`. The default allows any logged-in user. If you define a Gate named after an ability (`license`, `licenseUpdate`, `licenseBackup`), that Gate decides instead.
- **Tables**: `tables.*` lets you rename the tables.
- **Updates**: `update.protected_paths`, `update.blocked_commands`, `update.after_update_commands` and `update.remove_manifest`.
- **Backup**: the connection, dump binaries and options, and the chunk size.

> `.env` is never shipped in a release zip. `config/subandl.php` is shipped. Put anything that must reach existing customers in the config file.

---

## User interface: Blade, Vue, React

The package ships three UIs. All of them use one shared core:

```
resources/js/subandl/subandl.js    API calls, update/backup step flows, formatting, terms text
resources/js/subandl/subandl.css   styles, all scoped under .subandl
resources/views/*.blade.php        Blade UI: inlines the core, needs no build step
resources/js/Pages/SUBandL/*.vue   Vue 3 Inertia pages   ┐ presentation only;
resources/js/Pages/SUBandL/*.jsx   React Inertia pages   ┘ they import ../../subandl/
```

Fix a behaviour once in `subandl.js`, or a style once in `subandl.css`, and all three UIs pick it up. The page files only render.

| Driver | Setup | Requires |
|---|---|---|
| `blade` (default) | Nothing to do. | Nothing |
| `vue` | `php artisan subandl:install --ui=vue`, then `npm run build` | Inertia + Vue 3 |
| `react` | `php artisan subandl:install --ui=react`, then `npm run build` | Inertia + React |
| `inertia` | Set your own page names in `ui.pages`. | Inertia |

`--ui=vue` or `--ui=react` publishes the pages to `resources/js/Pages/SUBandL/` and the core to `resources/js/subandl/`, then sets `ui.driver`. Inertia resolves the pages as `SUBandL/Subscription`, `SUBandL/VerificationRequired` and `SUBandL/Terms`. After publishing, you can wrap them in your app layout, for example with `defineOptions({ layout })` in Vue or `Page.layout = …` in React. Re-run the publish with `--force` to pick up package updates. If you do not have Inertia installed, the driver falls back to Blade.

Every page receives the same props: `currentVersion`, `tab`, `canUpdate`, `canBackup`, `licenseKey`, `backupEnabled`, `backupIntervalHours`, `base` and `urls {license, update, terms}`. The verification page gets `status` and `message` instead. Custom `inertia` pages receive these props too.

To restyle the Blade pages: `php artisan vendor:publish --tag=subandl-views`.

## Installer packages

`php artisan installergenerate` packages the project into zips you can hand to a new customer, and builds update zips for the next version. It asks for the version, the packages and the database mode, or takes them as options:

```bash
php artisan installergenerate --release=1.9.0 --all --db=fresh
php artisan installergenerate --release=1.9.0 --variant=minimal --variant=vendor --db=none
php artisan installergenerate --release=1.9.0 --with=vendor --with=uploads         # custom: minimal-vendor-uploads
php artisan installergenerate --release=1.9.0 --update-only --update-from=1.8.9     # update package only
```

**Minimal** is the core: `app`, `bootstrap`, `config`, `database`, `docs`, `public` (with the built assets), `resources` without `js`/`css`, `routes`, the empty `storage` skeleton, `.env.example` and the root files. Every other variant adds parts to it:

| Variant | vendor | resources js/css | uploads | node_modules |
|---|:-:|:-:|:-:|:-:|
| `minimal` | | | | |
| `vendor` | ✓ | | | |
| `extended` | ✓ | ✓ | | |
| `uploads` | ✓ | ✓ | ✓ | |
| `node` | ✓ | ✓ | | ✓ |
| `full` | ✓ | ✓ | ✓ | ✓ |

`--with=vendor|assets|uploads|node` (repeatable) builds any other combination, named `minimal-<parts>`. Uploads (`public/uploads`: logo, favicon, employee documents) are customer files: without the `uploads` part only their empty folders go in.

| `--db` | Database in the installers |
|---|---|
| `fresh` (default) | Migrations and seeders (`--no-seed` to skip them) run into a scratch database, which is dumped and dropped. The project database is never touched. If the DB user can't create databases, pass an empty one with `--fresh-database=name`; otherwise it falls back to `schema`. |
| `schema` | The current structure without data, except the `migrations` rows |
| `current` | The current database with all its data |
| `none` | No database |

The database goes in at `database/installer/database.sql`. Every installer also holds an `INSTALL.txt` with the steps for that variant, an `installer.json` and a `.env.example` with `APP_VERSION` set. `.env`, `.git`, `bootstrap/cache`, symlinks, `subandl-remove.txt` and the files in `storage/` are never packaged.

### Update packages

`--update-from=<version>` compares the project with an earlier build and zips only the files that changed (in the [release package format](#release-package-format-for-the-portal)), with a `subandl-remove.txt` listing the deleted ones. `vendor/` goes in only when it changed: file by file when the earlier build had vendor, otherwise all of it when `composer.lock` changed. Uploads, `node_modules`, `storage/` and the database are never in an update; the updater runs the migrations.

Each build writes `manifest.json` next to its zips for the next update to compare with. `--update-from` also takes the path of an earlier installer zip or `manifest.json`.

Everything goes to `installers/<version>/` in the project root (add `/installers` to `.gitignore`), with a `SHA256SUMS.txt` (use it as the update's `checksum`). The folder itself is never packaged. Paths are under `installer` in the config.

## Release package format (for the portal)

The update zip holds paths relative to the project root, for example `app/...` and `vendor/...`. Optional extras:

- `checksum` / `sha256` in the `/api/check-update` response. The updater rejects the download if its SHA-256 does not match.
- `commands: ["my:command --opt"]` in the response. These run after migrations. Destructive commands (`migrate:fresh`, `db:wipe`, …) are always refused.
- `subandl-remove.txt` at the zip root. It lists one relative path (file or folder) per line to delete after extraction, and `#` starts a comment. Protected paths and `..` are ignored. The file deletes itself afterwards.

## Provider API contract

`POST /api/verify-license`, `/api/check-update`, `/api/{module}-status`, `/api/backup/{initialize,chunk,complete}`. Every call carries `software`, `license_key`, `client_name`, `date`, `device_id` and `domain`, plus — from `api_version` 3 — `observed_host`, `configured_host`, `bound_host`, `serial_unavailable`, `nonce`, `signed_at` and `install_signature`. **[PROVIDER-SPEC.md](PROVIDER-SPEC.md) is the full contract**, including which fields to bind a license to and how to sign an answer.
Set `SUBANDL_CLIENT_NAME` when `APP_NAME` is not the customer's meaningful full name. Database backup filenames include the client name, software slug, database name and timestamp, so a downloaded backup can be identified without opening it.
