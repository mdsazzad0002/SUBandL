<?php

namespace SUBandL\License;

use Illuminate\Support\Facades\Log;
use SUBandL\Events\LicenseVerified;
use SUBandL\Models\ActivityLog;
use SUBandL\Models\LicenseState;
use SUBandL\Support\MediaCache;

/**
 * Single place that performs a live verification against the provider and
 * persists the result into LicenseState. Called by the background check and
 * by explicit user actions (Save License, Refresh) that pass force: true.
 *
 * Automatic (non-forced) calls self-throttle to config('subandl.verify_cache_minutes')
 * and skip entirely when the browser's last ping says the provider is
 * unreachable. A forced call always attempts the live check.
 */
class LicenseVerifier
{
    public function __construct(
        private readonly LicenseClient $client,
        private readonly ServerHealth $health,
    ) {
    }

    /**
     * Another provider call (the update check) refused the license itself:
     * blocked, unpaid past grace, unknown key, another device. Re-verify now
     * so the stored state — and with it EnsureLicenseValid — follows at once,
     * instead of an update check that "says nothing" while the app stays open.
     *
     * The verdict still comes from the license endpoint, with its signature
     * check, never from the update answer itself. Null when there was no
     * refusal; otherwise the state after the re-verification.
     */
    public function confirmRefusal(array $check): ?LicenseState
    {
        if (! ($check['license_refused'] ?? false)) {
            return null;
        }

        ActivityLog::record('license', false, 'Update check refused the license (' . ($check['message'] ?? 'no reason given') . '); re-verifying.');

        return $this->refresh(force: true);
    }

    public function refresh(bool $force = false): LicenseState
    {
        $state = LicenseState::current();

        if (! $force) {
            // While money is owed or the license is not usable, check far more
            // often, so a payment unlocks (and a lapse locks) within minutes.
            $minInterval = $state->needsAttention()
                ? (int) config('subandl.verify_cache_minutes_when_due', 30)
                : (int) config('subandl.verify_cache_minutes', 2880);
            if ($state->last_verified_at && $state->last_verified_at->gt(now()->subMinutes($minInterval))) {
                return $state;
            }
        }

        // No live check without a healthy provider (2 ping attempts). Automatic
        // checks also wait out the back-off; an explicit action probes anyway.
        $gate = $this->health->gate('license check', respectBackoff: ! $force);
        if (! $gate['ok']) {
            if ($force) {
                $state->last_verification_error = $gate['message'];
            }

            return $state;
        }

        try {
            $result = $this->client->verify();
        } catch (\Throwable $e) {
            report($e);
            $result = ['ok' => false, 'status' => 'unreachable'];
        }

        // A network hiccup or provider outage must never block the app or overwrite a
        // previously-valid cached state — only a genuine verdict from the provider should.
        if (($result['status'] ?? null) === 'unreachable') {
            // Automatic checks wait at least health_retry_minutes before retrying.
            $this->health->backOff();
            Log::info('SUBandL: license check skipped, provider unreachable.');

            return $state;
        }

        // Record which domain first verified this license, purely for display/audit.
        // Enforcement is the provider's device_id binding, which the portal can clear
        // to allow a legitimate migration.
        if (empty($state->domain) && ! app()->runningInConsole() && ($currentHost = IdentityWatch::trustedHost(request()))) {
            $state->domain = $currentHost;
        }

        $state->status = $result['ok'] ? ($result['status'] ?? 'active') : ($result['status'] ?? 'invalid');
        $state->subscription_type = $result['subscription_type'] ?? $state->subscription_type;
        $state->expires_at = $result['expires_at'] ?? $state->expires_at;
        // Set as-is (null included): monthly plans have no such date.
        $state->update_support_expires_at = $result['update_support_expires_at'] ?? null;
        $state->client_name = $result['client_name'] ?? $state->client_name;
        $state->client_email = $result['client_email'] ?? $state->client_email;
        $state->grace_days = $result['grace_days'] ?? $state->grace_days;
        $state->in_grace_period = (bool) ($result['in_grace_period'] ?? false);
        $state->grace_ends_at = $result['grace_ends_at'] ?? $state->grace_ends_at;
        $state->due_amount = $result['due_amount'] ?? $state->due_amount;
        $state->monthly_fee = $result['monthly_fee'] ?? $state->monthly_fee;
        $state->payment_info = $result['payment_info'] ?? $state->payment_info;
        $state->code_integrity_ok = $result['code_integrity_ok'] ?? true;
        $state->last_verified_at = now();
        $state->last_verification_response = $result['raw'] ?? null;
        $state->last_verification_error = $result['ok'] ? null : ($result['message'] ?? 'Verification failed.');
        $state->save();

        // Local copies of the cover image and thumbnails, so showing them never
        // reaches the provider. A failed download only leaves the remote URL.
        try {
            MediaCache::sync($state->mediaUrls());
        } catch (\Throwable $e) {
            report($e);
        }

        // The provider answered for this device + domain: they are the known
        // identity from now on (see IdentityWatch).
        app(IdentityWatch::class)->remember(request());

        // A device challenge was raised on a live domain and the provider said
        // yes, with a signature this install could verify: this machine is the
        // licensed one now (a hosting migration, a rebuilt container, a
        // restored backup). A refusal needs nothing done here -- it arrives as
        // device_mismatch, which maps to `tampered` and locks on its own.
        //
        // The signature is the whole basis for trusting this: without it a
        // look-alike API could clear the device binding by answering "ok".
        if ($result['ok'] && ($result['signed'] ?? null) === true) {
            app(IdentityWatch::class)->adjudicated();
        }

        // The provider accepted this machine as a local installation (the license
        // was revoked and re-bound to "localhost" there): a live domain left in a
        // database copied from the live site is no longer this install's binding.
        $providerDomain = is_array($result['raw'] ?? null) ? ($result['raw']['domain'] ?? null) : null;
        if ($result['ok'] && is_string($providerDomain) && $providerDomain !== ''
            && IdentityWatch::domain($providerDomain) === null
            && ! app()->runningInConsole() && IdentityWatch::isLocal(request()->getHost())
            && IdentityWatch::knownDomain() !== null) {
            app(IdentityWatch::class)->rebind(request());
        }

        ActivityLog::record('license', $result['ok'], $result['ok']
            ? "License verified: {$state->status}."
            : "License check answered: {$state->status}" . ($state->last_verification_error ? " — {$state->last_verification_error}" : '') . '.');

        event(new LicenseVerified($state, $result));

        return $state;
    }
}
