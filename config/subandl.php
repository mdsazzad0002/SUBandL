<?php

/*
|--------------------------------------------------------------------------
| SUBandL — Software Update, Backup and License
|--------------------------------------------------------------------------
|
| Every value here has a working default, so a new project only needs
| SUBANDL_SOFTWARE_SLUG (and optionally SUBANDL_LICENSE_KEY) in .env.
|
| Publish this file with `php artisan subandl:install` when a project needs
| project-specific values. Remember that a published config/subandl.php
| ships inside release packages, while .env never does — anything that
| must reach already-installed customers belongs here, not in .env.
|
*/

return [

    // Base URL of the vendor's license/update/backup server.
    'provider_url' => env('SUBANDL_PROVIDER_URL', env('LICENSE_PROVIDER_URL', 'https://portal.likesoftbd.com')),

    // Slug identifying this software product to the provider.
    'software_slug' => env('SUBANDL_SOFTWARE_SLUG', env('LICENSE_SOFTWARE_SLUG', 'pos-software')),

    // Human-readable customer/application name sent with every provider call
    // and included in backup filenames. Override per installation when APP_NAME
    // is a generic framework name.
    'client_name' => env('SUBANDL_CLIENT_NAME', env('APP_NAME', 'Laravel Application')),

    // Only used ONCE, to seed the license row on a brand-new install. After
    // that the database row is the single source of truth (see LicenseState).
    'license_key' => env('SUBANDL_LICENSE_KEY', env('LICENSE_KEY')),

    // The installed version sent to the update server, and the .env key the
    // updater rewrites after a successful update.
    'version' => env('APP_VERSION', '1.0.0'),
    'version_env_key' => 'APP_VERSION',

    'http_timeout' => 15,

    // HTTPS certificate check for provider calls. null = automatic (php.ini's
    // curl.cainfo, else the bundle from composer/ca-bundle — needed on XAMPP /
    // WAMP, whose PHP has none). A path uses that CA file; false disables
    // verification (not recommended).
    'http' => [
        'verify' => env('SUBANDL_HTTP_VERIFY'),
    ],

    // The CLI php used for background tasks and post-update commands. Empty =
    // found automatically (Linux distros, cPanel/Plesk/CloudLinux/LiteSpeed,
    // Homebrew, MAMP, XAMPP, WAMP, Laragon). Set it when the host keeps php
    // somewhere unusual, e.g. C:\php\php.exe or /opt/php83/bin/php.
    'php_binary' => env('SUBANDL_PHP_BINARY', ''),

    // How long a cached verification is trusted before an automatic
    // (non-forced) refresh attempts another live check. 2880 = once every 2 days.
    // Explicit user actions (Save License, Refresh) always check live.
    'verify_cache_minutes' => (int) env('SUBANDL_VERIFY_CACHE_MINUTES', env('LICENSE_VERIFY_CACHE_MINUTES', 2880)),

    // While money is owed, the grace period runs or the license is unusable,
    // verify this often instead — a payment unlocks within minutes.
    'verify_cache_minutes_when_due' => 30,

    // After the provider could not be reached from the server, automatic
    // license/update/backup work waits this long (minimum 30) before retrying.
    'health_retry_minutes' => 30,

    // Every live call (license, update check, backup, update download) is
    // preceded by a health ping to /api/ping. The ping and the call itself are
    // each tried health_attempts / live_attempts times (min 2) before counting
    // as failed; then the task waits health_retry_minutes and tries again.
    // Everything is written to the activity log on the Update & Backup page.
    'health_attempts' => 2,
    'health_timeout' => 8,
    'health_retry_delay_seconds' => 3,
    'live_attempts' => 2,
    'live_retry_delay_seconds' => 2,

    // Verify the license live, right away, when the site is opened on a
    // domain or runs on a device (machine + folder) other than the one stored
    // in the database — instead of waiting for the next scheduled check. A
    // first visit only stores the baseline. The live call gives up after
    // identity_check_timeout seconds so a provider outage can't hang a page.
    'verify_on_identity_change' => true,
    'identity_check_timeout' => 5,

    // Reject a license answer that carries no HMAC signature (see
    // InstallSignature). An answer whose signature is WRONG is always
    // rejected, whatever this is set to.
    //
    // Keep it false until the portal signs its answers — otherwise every
    // check reads as "unreachable" and installs run on their stored state.
    // Turn it on once /api/verify-license returns `signature`, and a copy can
    // no longer be freed by pointing provider_url at a look-alike API that
    // answers `{"license_valid": true}`.
    'require_signed_response' => env('SUBANDL_REQUIRE_SIGNED_RESPONSE', false),

    // How long to wait before putting an open challenge to the portal again.
    // A challenge is raised when a LIVE install runs on a device other than the
    // one it is bound to: a hosting migration and a second copy look identical
    // from here, so the portal rules on it instead of this code locking.
    //
    // Nothing locks while a challenge is open, and a portal that does not sign
    // its answers can never close one, so this is the floor on how often a page
    // load may become a provider call. Minimum 5.
    'challenge_retry_minutes' => 60,

    // How long the provider's acceptance of local access counts for, before it
    // is asked again. A live-licensed install opened on a local address
    // (http://bmspos.localhost/, 127.0.0.1, a hosts alias) from the machine it
    // is bound to is not tampering -- the provider confirms it, and this is
    // only how long that answer is remembered so the dialog stops showing.
    //
    // Minimum 24: a lower value is raised to a day. Nothing is gated on this,
    // so asking again sooner would only interrupt a working owner for an
    // answer that has not changed.
    'local_access_confirm_hours' => 24,

    // POST /subandl/webhook: the provider calls it right after a payment, due
    // or block changes, and the app re-verifies the license at once. Signed
    // with the license key; throttled to one re-check per throttle_seconds.
    // A call whose signature does not match the saved key (typed in another
    // case, stray spaces) still re-checks, at most once per
    // unsigned_refresh_minutes (0 = refuse it). The call carries no data, and
    // the provider's answer is signature-checked on its own, so the worst a
    // forged call can do is cause one extra check per interval.
    'webhook' => [
        'enabled' => true,
        'throttle_seconds' => 10,
        'unsigned_refresh_minutes' => 5,
    ],

    // Minimum gap between two automatic update checks.
    'update_check_hours' => 2,

    // Automatic backups (customer toggle on) run this many hours apart; never
    // closer than backup_min_interval_hours. With the toggle off, one backup a
    // day still goes out (backup_daily_minimum). Both are triggered by any
    // page visit, so no system cron is required.
    'backup_interval_hours' => 8,
    'backup_min_interval_hours' => 8,

    // A running backup/update flag older than this is treated as a dead run.
    'stale_minutes' => 30,

    // Guarantee at least one successful backup every 24 hours, even when the
    // customer's automatic backup toggle is off. While overdue, a failed
    // attempt is retried every backup_daily_retry_minutes.
    'backup_daily_minimum' => true,
    'backup_daily_retry_minutes' => 60,

    // false: the scheduler only CHECKS for a new version and the widget's
    // modal lets the customer apply it. true: install it unattended.
    'update_auto_apply' => false,

    /*
    |--------------------------------------------------------------------------
    | Global widget
    |--------------------------------------------------------------------------
    | Injected into every HTML page of the web group (no host code needed): an
    | edge tab that opens an offcanvas panel with the payment reminder (only
    | while an amount is due), the version/update status and the backup
    | status, plus a modal whenever a newer version is available.
    */
    'widget' => [
        'enabled' => true,

        // The floating tab on the screen edge that opens the panel. Turn it off
        // when the app opens the panel itself (data-subandl-open links); the
        // panel still opens on its own for a payment due or a new version.
        'edge_tab' => true,

        // Request::is patterns where the widget stays hidden.
        'hidden_on' => ['login', 'register', 'password/*', 'subscription', 'subscription/*', 'license/*', 'terms'],

        // "Remind me later" on the payment reminder hides it for this long.
        // Payment reminder popup: every reminder_minutes once payment is late
        // (grace period running) — "Later" only hides it that long, and a
        // banner stays on screen until it is paid. Before the due date it
        // pops up every due_reminder_hours instead.
        'reminder_minutes' => 10,
        'due_reminder_hours' => 24,

        // "Later" on the update modal hides it for this long (per version).
        'update_snooze_hours' => 6,

        // Optional lines shown above the amount due, e.g. a greeting.
        'payment_greeting' => [],
    ],

    /*
    |--------------------------------------------------------------------------
    | Database tables
    |--------------------------------------------------------------------------
    */
    'tables' => [
        'states' => 'license_states',
        'installations' => 'license_installations',
        'backup_histories' => 'backup_histories',
        'update_histories' => 'update_histories',
        'activity_logs' => 'license_activity_logs',
    ],

    /*
    |--------------------------------------------------------------------------
    | Routes
    |--------------------------------------------------------------------------
    | The endpoint paths (/license/*, /subscription/*) are fixed so any
    | frontend written against them keeps working; `prefix` moves them all.
    */
    'routes' => [
        'enabled' => true,
        'prefix' => '',
        'middleware' => ['web'],
        // Adds POST /clear-cache (auth only): clears caches and re-verifies.
        'clear_cache' => true,
    ],

    /*
    |--------------------------------------------------------------------------
    | Middleware
    |--------------------------------------------------------------------------
    | With auto_register on, both middlewares are appended to `group`, so no
    | Kernel / bootstrap/app.php edit is needed. They are also available as
    | the aliases `subandl.license` and `subandl.scheduler`.
    */
    'middleware' => [
        'auto_register' => true,
        'group' => 'web',
        // Redirect authenticated users to the subscription page when the
        // license is unusable.
        'enforce_license' => true,
        // Poor-man's cron: trigger license/update/backup checks from web
        // traffic for hosts without a system cron.
        'web_scheduler' => true,
    ],

    // Paths (Request::is patterns) that stay reachable with an invalid license.
    'allowed_when_invalid' => [
        'license/*',
        'subscription',
        'subscription/*',
        'terms',
        'logout',
        'login',
        '/',
    ],

    // Where a user with a valid license is sent from the verification page.
    // A route name; falls back to '/' when the route does not exist.
    'home_route' => 'dashboard',

    /*
    |--------------------------------------------------------------------------
    | Access control
    |--------------------------------------------------------------------------
    | `resolver` decides who may open the license / update / backup pages. It
    | must implement SUBandL\Contracts\AccessResolver. The default allows any
    | authenticated user, unless a Gate with the ability name is defined — then
    | the Gate decides.
    */
    'access' => [
        'resolver' => SUBandL\Support\DefaultAccessResolver::class,
        'abilities' => [
            'license' => 'license',
            'update' => 'licenseUpdate',
            'backup' => 'licenseBackup',
        ],
    ],

    /*
    |--------------------------------------------------------------------------
    | User interface
    |--------------------------------------------------------------------------
    | `blade`   — the package's own standalone pages; no build step (default).
    | `vue`     — bundled Vue 3 Inertia pages (SUBandL/*), published with
    |             `php artisan subandl:install --ui=vue`.
    | `react`   — bundled React Inertia pages (SUBandL/*), published with
    |             `php artisan subandl:install --ui=react`.
    | `inertia` — your own Inertia components, named in `pages` below.
    |
    | All three bundled UIs share resources/js/subandl/{subandl.js,subandl.css}
    | for API calls, the update/backup flows and styling.
    */
    'ui' => [
        'driver' => 'blade',
        'pages' => [
            'verification_required' => 'License/VerificationRequired',
            'terms' => 'License/Terms',
            'license' => 'Subscription/License',
            'update' => 'Subscription/Update',
            'forbidden' => 'Error/Forbidden',
        ],
    ],

    /*
    |--------------------------------------------------------------------------
    | Scheduler
    |--------------------------------------------------------------------------
    | Registers subandl:license-check, subandl:update-check and subandl:backup
    | on Laravel's scheduler. Each command self-throttles, so these are just
    | "often enough to notice when due".
    */
    'schedule' => [
        'enabled' => true,
    ],

    /*
    |--------------------------------------------------------------------------
    | Backup
    |--------------------------------------------------------------------------
    */
    'backup' => [
        // null = the default database connection.
        'connection' => null,
        'staging_path' => storage_path('app/backup-staging'),
        'chunk_size' => 2 * 1024 * 1024,
        'chunk_retry_attempts' => 5,
        // A name is looked up on the PATH and in the usual XAMPP / WAMP /
        // Laragon / MAMP / Homebrew folders; a full path is used as-is.
        'mysqldump_binary' => env('SUBANDL_MYSQLDUMP', 'mysqldump'),
        'mysqldump_options' => ['--single-transaction', '--quick'],
        // When mysqldump is missing or can't run (proc_open disabled), dump
        // MySQL / MariaDB with the built-in PHP dumper instead.
        'php_fallback' => true,
        'pg_dump_binary' => env('SUBANDL_PG_DUMP', 'pg_dump'),
    ],

    /*
    |--------------------------------------------------------------------------
    | Update
    |--------------------------------------------------------------------------
    */
    'update' => [
        'staging_path' => storage_path('app/update-staging'),
        'download_timeout' => 300,
        'run_migrations' => true,

        // The browser applies an update in short requests of about this many
        // seconds each (download slices, merge, migrations, commands), so no
        // request runs into a web server / FastCGI timeout (Laragon, WAMP,
        // IIS: 30-60s) and a single-threaded `php artisan serve` on Windows
        // can still answer the progress bar. The CLI/scheduler runs in one go.
        'chunk_seconds' => (int) env('SUBANDL_UPDATE_CHUNK_SECONDS', 10),

        // The pre-update backup runs in the background: the database is dumped
        // by a detached process while the package downloads and merges, the
        // migrations wait only for that dump, and the upload to the provider
        // continues in the background. false: the update waits for the whole
        // backup (dump + upload) first, as before.
        'background_backup' => (bool) env('SUBANDL_UPDATE_BACKGROUND_BACKUP', true),

        // Also download a new version's package in the background as soon as
        // an update check finds it (the update then skips the download). Only
        // for providers that send a checksum: without one a corrected release
        // of the same version could not be told from the old download.
        'prefetch' => (bool) env('SUBANDL_UPDATE_PREFETCH', false),

        // Keep the files an update replaces until the new version has started.
        // If it does not start, or nobody carries the update on, they are put
        // back by themselves: by the updater, by the first request that fails
        // (a line in public/index.php while the update runs), by the update
        // window through public/subandl-rescue.php, or by
        // `php subandl-rescue.php` in the project folder.
        'rescue' => (bool) env('SUBANDL_UPDATE_RESCUE', true),

        // Migrations that do more than add tables and optional columns cannot
        // be undone by putting files back. Before those the database is copied
        // to storage/app/update-rescue/database-before-update.sql, kept until
        // an update succeeds. No copy, no update; false skips it.
        'database_copy' => (bool) env('SUBANDL_UPDATE_DATABASE_COPY', true),

        // A backup already running when an update starts (scheduler, the
        // "Backup now" button) is waited for this long instead of rejecting
        // the update; when it succeeds it counts as the pre-update backup.
        'backup_wait_minutes' => 10,

        // Paths (relative to base_path) a release package may never overwrite.
        'protected_paths' => [
            '.env',
            '.git/',
            'storage/',
            'database/database.sqlite',
            'node_modules/',
        ],

        // Artisan commands the update server may never run on a live install.
        'blocked_commands' => [
            'migrate:fresh',
            'migrate:refresh',
            'migrate:reset',
            'migrate:rollback',
            'db:wipe',
            'db:seed',
        ],

        // A file at the root of a release zip listing (one per line) files or
        // folders to delete after extraction — lets a release remove code
        // that an extract-only update would otherwise leave behind.
        'remove_manifest' => 'subandl-remove.txt',

        // Run after every successful update.
        'after_update_commands' => ['config:clear', 'cache:clear', 'view:clear'],
    ],

    /*
    |--------------------------------------------------------------------------
    | Installer packages (php artisan installergenerate)
    |--------------------------------------------------------------------------
    | .env, .git, the root .htaccess, the contents of storage/ and bootstrap/cache
    | are always left out.
    */
    'installer' => [
        // In the project root; never packaged itself (add /installers to .gitignore).
        'output_path' => base_path('installers'),
        // The frontend sources only the extended / node / full packages carry (public/build is always in).
        'asset_paths' => ['resources/js', 'resources/css'],
        // Customer files (logo, favicon, employee documents…): only the
        // uploads / full packages carry them; the others get the folders empty.
        'upload_paths' => ['public/uploads'],
        // Extra paths (relative to the project root) never packaged at all.
        'exclude' => [],
        // Where the database file goes inside the zip (.sqlite for SQLite).
        'database_path' => 'database/installer/database.sql',
        // With --db=schema: tables whose rows are kept.
        'schema_data_tables' => ['migrations'],
    ],

];
