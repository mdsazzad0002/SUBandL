<?php

namespace SUBandL\License;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Schema;
use SUBandL\Models\ActivityLog;
use SUBandL\Models\LicenseInstallation;
use SUBandL\Support\DeviceSerial;

/**
 * Knows where this installation runs and whether that is where it is licensed:
 *
 *  - environment — "live" on a public domain; "local" on localhost, any IP
 *    (private or public) and dev names (a bare host name, *.test, *.local …);
 *  - domain — the public domain the install was verified on;
 *  - device — the machine's own serial (see DeviceSerial).
 *
 * Two kinds of verdict, split by who is able to judge:
 *
 *  - TAMPERED (tamperReason) — decided here, on every request, never stored:
 *    licensed for a public domain but opened locally, or running locally on
 *    another device. In both the install has no live domain, so the portal has
 *    nothing to match it against and the device must be enforced on the spot.
 *  - CHALLENGED (challengeReason) — a device change on a live domain. The
 *    portal owns the domain binding and the branch count, so it rules on this
 *    one; its signed `ok` re-baselines the device (adjudicated()) and its
 *    device_mismatch locks. Until something answers, the install keeps
 *    running: an unreachable portal must never lock.
 *
 * Only a SIGNED provider answer may clear a device (see InstallSignature) —
 * unsigned, a look-alike API would clear it just by saying "ok".
 *
 * The known device and domain live in the database (license_installations:
 * fingerprint + domain). Nothing known yet is NOT a change: the current
 * device/domain become the baseline, without contacting the provider.
 *
 * A request's Host header is set by whoever sends it, so it is only trusted
 * from a signed-in user (see trustedHost()). A guest request -- an internet
 * bot probing the server as an open proxy with "Host: azenv.net", say -- must
 * never become the install's domain: on a local install that domain then
 * reads as "licensed for azenv.net but running on localhost" and locks it.
 */
class IdentityWatch
{
    /** Marks a fingerprint taken from the device serial; older ones hash host name + folder. */
    private const SERIAL_PREFIX = 'sn:';

    /** Top-level names that never reach the public internet. */
    private const LOCAL_TLDS = ['localhost', 'test', 'local', 'lan', 'internal', 'home', 'corp', 'intranet', 'private', 'invalid', 'example', 'arpa'];

    private static ?string $tamper = null;

    private static bool $tamperChecked = false;

    private static ?string $challenge = null;

    private static bool $challengeChecked = false;

    /** A public domain (lowercase, keeps a non-standard port), or null when the host is local. */
    public static function domain(?string $host): ?string
    {
        $host = strtolower(trim((string) $host, ' .'));
        $bare = preg_replace('/:\d+$/', '', $host);

        if ($host === ''
            || filter_var(trim($bare, '[]'), FILTER_VALIDATE_IP) !== false
            || filter_var(trim($host, '[]'), FILTER_VALIDATE_IP) !== false
            || ! str_contains($bare, '.')
            || in_array(substr((string) strrchr($bare, '.'), 1), self::LOCAL_TLDS, true)) {
            return null;
        }

        return $host;
    }

    /**
     * The request's host, only when a signed-in user sent it; null for guests,
     * console runs and when the session can't be read. Anything that stores or
     * sends the browsed host as this install's domain goes through here.
     */
    public static function trustedHost(?Request $request): ?string
    {
        if (! $request) {
            return null;
        }

        try {
            if (! $request->user()) {
                return null;
            }
        } catch (\Throwable $e) {
            return null;
        }

        $host = strtolower((string) $request->getHttpHost());

        return $host !== '' ? $host : null;
    }

    public static function isLocal(?string $host): bool
    {
        return self::domain($host) === null;
    }

    /**
     * "live" or "local" for the host the site is browsed on. Console runs have
     * none, so they go by the known domain.
     */
    public static function environment(): string
    {
        $request = self::browserRequest();

        return self::bindingDomain($request) === null ? 'local' : 'live';
    }

    /**
     * The domain this installation runs on, as sent to the provider:
     *
     *  1. the host a signed-in user is actually browsing, when there is one —
     *     authoritative whether it is live or local, because it is observed,
     *     not configured (null here means "genuinely on localhost now");
     *  2. else (a guest page, or a console/cron run, which have no host of
     *     their own) whatever the database says this install is bound to;
     *  3. else, and only while nothing is bound at all, APP_URL's host — the
     *     one hint a brand-new install has before its first admin login.
     *
     * APP_URL is deliberately LAST and is never consulted once a binding
     * exists, so editing it in .env cannot move, hide or fake this install's
     * domain. It used to come first, as the canonical host; that made the
     * domain self-declared, so a copy could announce the licensed domain just
     * by setting APP_URL to it. The binding now lives only in the database
     * and in the provider's own record.
     *
     * Behind a reverse proxy this needs trusted proxies configured, so that
     * Laravel sees the public host instead of an internal one.
     */
    public static function bindingDomain(?Request $request = null): ?string
    {
        if (($trusted = self::trustedHost($request)) !== null) {
            return self::domain($trusted);
        }

        if (self::boundHost() !== null) {
            return self::knownDomain();
        }

        return self::domain(parse_url((string) config('app.url'), PHP_URL_HOST));
    }

    /**
     * APP_URL's host, reported to the provider for its records only — never
     * used to decide anything here. The provider flags an install whose
     * configured host diverges from the host it is actually browsed on.
     */
    public static function configuredHost(): ?string
    {
        $host = strtolower((string) parse_url((string) config('app.url'), PHP_URL_HOST));

        return $host !== '' ? $host : null;
    }

    /**
     * This machine: its serial when one can be read, else host name + install
     * folder (symlinks resolved, forward slashes, case-folded on Windows).
     */
    public static function device(): string
    {
        $serial = DeviceSerial::get();

        return $serial !== null ? self::SERIAL_PREFIX . sha1($serial) : self::hostFolderDevice();
    }

    private static function hostFolderDevice(): string
    {
        $path = @realpath(base_path()) ?: base_path();
        $path = rtrim(str_replace('\\', '/', $path), '/');
        $host = php_uname('n');

        if (PHP_OS_FAMILY === 'Windows') {
            $path = strtolower($path);
            $host = strtolower($host);
        }

        return sha1($host . '|' . $path);
    }

    /**
     * The known public domain — sent as the binding domain by background
     * (console) checks, which have no request of their own.
     */
    public static function knownDomain(): ?string
    {
        return self::domain(self::boundHost());
    }

    /**
     * Where the install is bound, as stored — a public domain, or a local host
     * such as 127.0.0.1; null when nothing is bound yet.
     *
     * On the binding path for every request now (see bindingDomain()), so a
     * database that cannot answer — no tables on a fresh install, before the
     * package migration — must read as "not bound", never throw.
     */
    public static function boundHost(): ?string
    {
        try {
            return InstallationIdentity::current()->domain ?: null;
        } catch (\Throwable $e) {
            return null;
        }
    }

    /**
     * Why this install looks like a copy, or null — decided here, locally,
     * with no provider involved. Worked out once per request (or console run).
     *
     * Only cases the provider CANNOT adjudicate are judged here:
     *
     *  - licensed for a public domain but browsed locally. A copy opened on
     *    localhost has no domain for the portal to go by, so the device is the
     *    only anchor left and it has to be enforced on the spot; and
     *  - running locally on a device other than the one it is bound to — same
     *    reason.
     *
     * A device change on a LIVE domain is deliberately not decided here any
     * more: it is raised as a challenge for the portal instead (see
     * challengeReason()). The portal holds the domain binding and the branch
     * count, so it can tell a hosting migration — same bound domain, one
     * branch, new machine — from a second copy, which this code cannot. It
     * used to lock immediately, which turned every VM move, container rebuild
     * or restore-from-backup into a support call.
     */
    public static function tamperReason(): ?string
    {
        if (self::$tamperChecked) {
            return self::$tamper;
        }
        self::$tamperChecked = true;

        try {
            if (! self::ready()) {
                return self::$tamper = null;
            }
            $installation = InstallationIdentity::current();
        } catch (\Throwable $e) {
            // No tables yet (fresh install, before the migration).
            return self::$tamper = null;
        }

        $known = self::domain($installation->domain);
        $request = self::browserRequest();
        if ($known !== null && $request && self::isLocal($request->getHost()) && ! self::deviceVouched($installation)) {
            // Licensed for a live domain and opened on a local host. On the
            // machine it is bound to that is the same installation reached
            // through a local address (http://bmspos.localhost/, 127.0.0.1, a
            // hosts alias) -- normal for the owner, and the provider agrees:
            // it lets a domain-less request through on the bound machine's own
            // serial. Only ANOTHER machine makes it a copy, and that is what
            // deviceVouched() distinguishes. When the serial cannot be read
            // nothing can vouch for the machine, so it still locks.
            //
            // A signature cannot stand in for this: a full copy carries the
            // database, and the signing secret with it. The serial is what a
            // copy cannot bring along (DeviceSerial keeps it in the system
            // temp folder, never in the project).
            return self::$tamper = "This installation is licensed for {$known}, but it is running on {$request->getHost()} (local).";
        }

        // Enforced locally only where there is no live domain for the portal to
        // judge by. On a live domain the same condition becomes a challenge.
        if (self::deviceChanged($installation) && self::environment() === 'local') {
            return self::$tamper = 'This installation is licensed to another device.';
        }

        return self::$tamper = null;
    }

    /**
     * Something the portal — not this code — has to rule on, or null.
     *
     * Returned as a short machine-readable key, sent to the provider as
     * `challenge` so it can answer with `ok` (and re-baseline the device here)
     * or with `device_mismatch` / `domain_mismatch` (which lock, via
     * LicenseClient::mapStatus). While nothing answers, the install keeps
     * running on its stored state: an unreachable portal must never lock, and
     * a challenge is a question, not a verdict.
     */
    public static function challengeReason(): ?string
    {
        if (self::$challengeChecked) {
            return self::$challenge;
        }
        self::$challengeChecked = true;

        try {
            if (! self::ready()) {
                return self::$challenge = null;
            }
            $installation = InstallationIdentity::current();
        } catch (\Throwable $e) {
            return self::$challenge = null;
        }

        // A live domain: the portal can match this device against its own
        // record of the domain, so let it decide instead of locking here.
        if (self::deviceChanged($installation) && self::environment() === 'live') {
            return self::$challenge = 'device_changed';
        }

        // Licensed live, opened on a local address, on the bound machine. Not
        // tampering (see tamperReason()), but worth the provider's confirmation
        // -- and worth telling the user, since on a copied database this is the
        // one case that looks identical from here. Nothing is blocked while it
        // is open; once the provider answers, confirmedLocalAccess() stops it
        // being asked again so the notice does not nag.
        $request = self::browserRequest();
        if (self::domain($installation->domain) !== null
            && $request
            && self::isLocal($request->getHost())
            && self::deviceVouched($installation)
            && ! self::confirmedLocalAccess($request)) {
            return self::$challenge = 'local_host_on_live_license';
        }

        return self::$challenge = null;
    }

    /** Cache key for "the provider accepted local access from this machine on this host". */
    private static function localAccessKey(Request $request): string
    {
        return 'subandl:local-access:' . sha1(self::device() . '|' . strtolower($request->getHost()));
    }

    private static function confirmedLocalAccess(Request $request): bool
    {
        return (bool) Cache::get(self::localAccessKey($request));
    }

    /** The device fingerprint the install is bound to, as stored; null if none. */
    public static function boundDevice(): ?string
    {
        try {
            return InstallationIdentity::current()->fingerprint ?: null;
        } catch (\Throwable $e) {
            return null;
        }
    }

    /**
     * This machine is not the one the install is bound to.
     *
     * Only a serial fingerprint counts, and only while this machine's serial
     * can be read: a host that later disables exec must not lock out, and an
     * old host + folder hash was never enforced.
     */
    private static function deviceChanged(LicenseInstallation $installation): bool
    {
        $stored = (string) $installation->fingerprint;

        return str_starts_with($stored, self::SERIAL_PREFIX)
            && DeviceSerial::get() !== null
            && $stored !== self::device();
    }

    /**
     * This machine can be positively confirmed as the one the install is bound
     * to -- the opposite of deviceChanged(), and not merely its negation: both
     * are false when no serial can be read, because then nothing is known
     * either way.
     */
    private static function deviceVouched(LicenseInstallation $installation): bool
    {
        $stored = (string) $installation->fingerprint;

        return str_starts_with($stored, self::SERIAL_PREFIX)
            && DeviceSerial::get() !== null
            && $stored === self::device();
    }

    /**
     * The portal answered `ok` to a challenge, with a signature this install
     * could verify: this machine is the licensed one from now on.
     *
     * Only ever called for a SIGNED answer (see LicenseVerifier) — otherwise a
     * look-alike API could clear the device binding just by replying "ok",
     * which is exactly what the device binding exists to prevent.
     */
    public function adjudicated(): void
    {
        if (! self::ready()) {
            return;
        }

        $challenge = self::challengeReason();

        if ($challenge === null) {
            return;
        }

        $installation = InstallationIdentity::current();

        if ($challenge === 'device_changed' && self::deviceChanged($installation)) {
            $previous = (string) $installation->fingerprint;
            $installation->forceFill(['fingerprint' => self::device()])->save();

            ActivityLog::record('license', true, "Provider approved this device for the license (was {$previous}).");
        }

        if ($challenge === 'local_host_on_live_license' && ($request = self::browserRequest())) {
            // Remember the answer, or every page load would ask again and the
            // notice would never clear. Only how often we ASK -- the provider
            // still decides, on each call it does get.
            // At least a day, whatever the config says: the provider has just
            // confirmed this machine may be reached on this address, and
            // re-asking more often than daily only puts the dialog back in a
            // working owner's face for an answer that has not changed.
            Cache::put(
                self::localAccessKey($request),
                true,
                now()->addHours(max(24, (int) config('subandl.local_access_confirm_hours', 24)))
            );

            ActivityLog::record('license', true, "Provider accepted local access from {$request->getHost()} on the licensed machine.");
        }

        self::$tamperChecked = false;
        self::$challengeChecked = false;
    }

    /**
     * Whether this request comes from a public domain other than the known
     * one, so the provider should confirm the move. Records a baseline device
     * and domain when none is known. A different device is not a "change" to
     * re-verify — the provider can't tell a copy apart — see tamperReason().
     */
    public function changed(Request $request): bool
    {
        if (! self::ready()) {
            return false;
        }

        $installation = InstallationIdentity::current();
        // The observed host of a signed-in user, and nothing else. APP_URL used
        // to override this, which meant a domain move could be hidden -- or
        // invented -- from .env. Behind a reverse proxy, trusted proxies must
        // be configured so this is the public host (see bindingDomain()).
        $domain = self::domain(self::trustedHost($request));
        $knownDomain = self::domain($installation->domain);

        $baseline = [];
        $device = self::device();
        $stored = (string) $installation->fingerprint;
        // No device yet, or one from before device serials: this device becomes
        // the baseline. An old host + folder hash is not enforced — a genuine
        // site whose host name changed would be locked out, and the old code
        // re-accepted those anyway.
        if ($stored === '' || (! str_starts_with($stored, self::SERIAL_PREFIX) && $stored !== $device)) {
            $baseline['fingerprint'] = $device;
        }
        if ($knownDomain === null && $domain !== null) {
            $baseline['domain'] = $domain;
        }
        if ($baseline) {
            $installation->forceFill($baseline)->save();
        }

        return $domain !== null && $knownDomain !== null && $domain !== $knownDomain;
    }

    /**
     * The provider answered a verification on this public domain: it is the
     * known one from now on. The device is only filled in when none is known —
     * never replaced, since the provider's answer can't vouch for a machine.
     */
    public function remember(?Request $request = null): void
    {
        if (! self::ready()) {
            return;
        }

        $installation = InstallationIdentity::current();
        // Only the host the verification was actually made from: APP_URL must
        // not be able to nominate the domain a license gets bound to.
        $domain = self::domain(self::trustedHost($request));

        $installation->forceFill(array_filter([
            'fingerprint' => $installation->fingerprint ? null : self::device(),
            'domain' => $domain,
        ]))->save();
    }

    /**
     * A new license key was just accepted: this install now belongs where it
     * runs — this device, and the host it is browsed on. A local host
     * (localhost, 127.0.0.1) replaces a live domain from before; domain()
     * still reads it as local, so it is never enforced or sent as a domain.
     */
    public function rebind(Request $request): void
    {
        if (! self::ready()) {
            return;
        }

        $host = strtolower($request->getHost());

        InstallationIdentity::current()->forceFill([
            'fingerprint' => self::device(),
            'domain' => self::domain($host) ?? ($host !== '' ? $host : null),
        ])->save();

        self::$tamperChecked = false;
        self::$challengeChecked = false;
    }

    private static function browserRequest(): ?Request
    {
        return app()->runningInConsole() ? null : request();
    }

    /** The fingerprint column exists (the package migration has run). */
    private static function ready(): bool
    {
        if (Cache::get('subandl:identity-ready')) {
            return true;
        }

        $ready = Schema::hasColumn(config('subandl.tables.installations', 'license_installations'), 'fingerprint');

        if ($ready) {
            Cache::forever('subandl:identity-ready', true);
        }

        return $ready;
    }
}
