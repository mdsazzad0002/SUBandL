<?php

namespace SUBandL\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use SUBandL\License\IdentityWatch;
use SUBandL\License\LicenseVerifier;
use SUBandL\License\ServerHealth;
use SUBandL\Models\LicenseState;

/**
 * Sends authenticated users to the subscription / verification page while the
 * cached license state is unusable. Non-destructive: it only gates access, and
 * it only ever reads the cached state — a page load never waits on the
 * license server. Keeping that cache fresh is the scheduler's job.
 */
class EnsureLicenseValid
{
    public function handle(Request $request, Closure $next)
    {
        if (! config('subandl.middleware.enforce_license', true)) {
            return $next($request);
        }

        $this->verifyLiveWhenNeeded($request);

        // The widget's static files and its state endpoint — a blocked client
        // must still see what to pay. A published config's allowed_when_invalid
        // predates them, so they are exempted here rather than in the config.
        if ($request->routeIs('subandl.asset', 'subandl.widget')) {
            return $next($request);
        }

        foreach ((array) config('subandl.allowed_when_invalid', []) as $allowed) {
            if ($request->is($allowed)) {
                return $next($request);
            }
        }

        // An invalid license must never block the login page itself.
        if (! $request->user()) {
            return $next($request);
        }

        $state = LicenseState::current();

        if (! $state->needsSubscriptionRedirect()) {
            return $next($request);
        }

        if ($request->expectsJson() || $request->is('api/*')) {
            return response()->json([
                'status' => false,
                'reason' => $state->effectiveStatus(),
                'message' => 'License verification failed. Please contact your provider.',
            ], 403);
        }

        return redirect()->route($state->redirectRouteName());
    }

    /**
     * The exceptions to "page loads never contact the provider", each verified
     * live right now:
     *  - the site is opened on a domain other than the one in the database, so
     *    a copied or moved install is caught (or a legitimate move confirmed)
     *    immediately. A first visit only records the baseline.
     *  - a challenge is open: this install runs on a live domain but not on the
     *    device it is bound to, and only the portal can tell a hosting
     *    migration from a second copy (see IdentityWatch::challengeReason()).
     *    Throttled to one ask per challenge_retry_minutes, since a portal that
     *    does not sign its answers can never close the challenge and a page
     *    load must not turn into a provider call every time.
     *  - the license has never had a verdict (unverified), so a fresh install
     *    learns whether its license exists on the first open instead of waiting
     *    for the scheduler.
     * The call uses a short timeout; if the provider is down the page carries on
     * with the stored state and the check is retried after the health back-off.
     */
    private function verifyLiveWhenNeeded(Request $request): void
    {
        if ($request->routeIs('subandl.asset') || app(ServerHealth::class)->backoffUntil()) {
            return;
        }

        $state = LicenseState::current();
        $unverified = $state->status === 'unverified' && filled($state->license_key);
        $identityChanged = config('subandl.verify_on_identity_change', true)
            && app(IdentityWatch::class)->changed($request);

        if (! $unverified && ! $identityChanged && ! $this->challengeDue()) {
            return;
        }

        $lock = Cache::lock('subandl:identity-verify', 30);

        if (! $lock->get()) {
            return;
        }

        // Short timeouts on a page load: the health ping (2 attempts) and the
        // license call together stay within seconds even with the provider down.
        $timeout = config('subandl.http_timeout', 15);
        $short = (int) config('subandl.identity_check_timeout', 5);
        $saved = [
            'subandl.http_timeout' => $timeout,
            'subandl.health_timeout' => config('subandl.health_timeout', 8),
            'subandl.health_retry_delay_seconds' => config('subandl.health_retry_delay_seconds', 3),
            'subandl.live_retry_delay_seconds' => config('subandl.live_retry_delay_seconds', 2),
        ];
        config([
            'subandl.http_timeout' => min((int) $timeout, $short),
            'subandl.health_timeout' => min(3, $short),
            'subandl.health_retry_delay_seconds' => 1,
            'subandl.live_retry_delay_seconds' => 1,
        ]);

        try {
            app(LicenseVerifier::class)->refresh(force: true);
        } catch (\Throwable $e) {
            report($e);
        } finally {
            config($saved);
            $lock->release();
        }
    }

    /**
     * An open challenge that has not been put to the provider recently.
     *
     * The marker is keyed by the challenge AND this machine, so a different
     * device raises a fresh question instead of inheriting the last one's
     * back-off. Set before the call, not after, so a provider that never
     * answers still costs one call per interval.
     */
    private function challengeDue(): bool
    {
        $challenge = IdentityWatch::challengeReason();

        if ($challenge === null) {
            return false;
        }

        $key = 'subandl:challenge:' . sha1($challenge . '|' . IdentityWatch::device());

        if (Cache::get($key)) {
            return false;
        }

        Cache::put($key, true, now()->addMinutes(max(5, (int) config('subandl.challenge_retry_minutes', 60))));

        return true;
    }
}
