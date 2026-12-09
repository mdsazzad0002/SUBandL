<?php

namespace SUBandL\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Illuminate\Support\Facades\Cache;
use SUBandL\License\LicenseVerifier;
use SUBandL\Models\ActivityLog;
use SUBandL\Models\LicenseState;

/**
 * The provider calls this when it changes something about the license —
 * a payment, a due, a block — so the app re-verifies at once instead of
 * waiting for its next scheduled check.
 *
 * The request carries no license data: it only says "check now", and the
 * app then asks the provider itself (LicenseVerifier), whose answer is
 * signature-checked on its own. So a forged call can at most trigger an extra
 * verification. A signed call (HMAC-SHA256 of "timestamp.body" keyed with the
 * license key) re-checks within throttle_seconds; one whose signature does
 * not match still re-checks, but at most once per unsigned_refresh_minutes —
 * a license key saved here with different case or stray spaces must not stop
 * a block from arriving.
 */
class WebhookController extends Controller
{
    private const MAX_CLOCK_SKEW_SECONDS = 300;

    public function handle(Request $request, LicenseVerifier $verifier): JsonResponse
    {
        $licenseKey = (string) LicenseState::resolveLicenseKey();
        $timestamp = (string) $request->header('X-SUBandL-Timestamp', '');
        $signature = (string) $request->header('X-SUBandL-Signature', '');

        if ($licenseKey === '' || $timestamp === '' || $signature === ''
            || abs(time() - (int) $timestamp) > self::MAX_CLOCK_SKEW_SECONDS) {
            return response()->json(['ok' => false, 'message' => 'Invalid webhook request.'], 401);
        }

        $signed = $this->signatureMatches($licenseKey, $timestamp . '.' . $request->getContent(), $signature);
        $event = (string) $request->input('event', 'license.changed');

        if (! $signed) {
            $minutes = (int) config('subandl.webhook.unsigned_refresh_minutes', 5);

            if ($minutes <= 0 || ! Cache::add('subandl:webhook-unsigned', true, now()->addMinutes($minutes))) {
                return response()->json(['ok' => false, 'message' => 'Invalid webhook signature.'], 401);
            }

            ActivityLog::record('license', false, "Provider webhook ({$event}) had a signature that does not match this install's license key — re-verifying anyway. Check that the saved license key matches the provider's.");
        } elseif (! Cache::add('subandl:webhook-refresh', true, (int) config('subandl.webhook.throttle_seconds', 10))) {
            // Several changes in a row (invoice + payment + status) need one check.
            return response()->json(['ok' => true, 'message' => 'Refresh already ran moments ago.']);
        }

        $before = LicenseState::current()->last_verified_at;
        $state = $verifier->refresh(force: true);

        // refresh() leaves the stored state alone when the provider could not
        // be reached (or its answer failed the signature check). Saying "ok,
        // status active" then would tell the provider a block had arrived when
        // it had not.
        $verified = $state->last_verified_at !== null
            && ($before === null || $state->last_verified_at->gt($before));

        ActivityLog::record('license', $verified && $state->last_verification_error === null, $verified
            ? "Provider webhook ({$event}): license re-verified, status {$state->effectiveStatus()}."
            : "Provider webhook ({$event}): re-verification did not complete — " . ($state->last_verification_error ?? 'license server not reached') . '.');

        return response()->json([
            'ok' => $verified,
            'signed' => $signed,
            'status' => $state->effectiveStatus(),
            'usable' => $state->isUsable(),
            'due_amount' => $state->due_amount,
            'verified_at' => $state->last_verified_at?->toIso8601String(),
            'message' => $verified
                ? ($signed ? null : 'Signature mismatch: the license key saved in the app differs from the provider\'s.')
                : 'Re-verification did not complete: ' . ($state->last_verification_error ?? 'license server not reached') . '.',
        ], $verified ? 200 : 503);
    }

    /**
     * The key as saved, and the same key trimmed / upper-cased: the provider's
     * key lookup ignores case and trailing spaces (MySQL collation), so a key
     * typed in lower case verifies fine — and must sign the same way.
     */
    private function signatureMatches(string $licenseKey, string $payload, string $signature): bool
    {
        $keys = array_unique([$licenseKey, trim($licenseKey), strtoupper(trim($licenseKey))]);

        foreach ($keys as $key) {
            if ($key !== '' && hash_equals(hash_hmac('sha256', $payload, $key), $signature)) {
                return true;
            }
        }

        return false;
    }
}
