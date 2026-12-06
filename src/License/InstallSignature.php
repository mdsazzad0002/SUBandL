<?php

namespace SUBandL\License;

use Illuminate\Support\Str;
use SUBandL\Models\ActivityLog;

/**
 * Proves, both ways, that a license answer really passed between THIS install
 * and the real provider — using the per-install `signing_secret` that
 * InstallationIdentity has always generated but nothing used.
 *
 * Why it matters more than any domain check: PROVIDER_URL sits in config, so
 * a copy can be pointed at a look-alike API that answers
 * `{"license_valid": true}` to everything. Domain binding, device serials and
 * tamper checks are all bypassed by that one line, because they only decide
 * what to SEND — the verdict still comes from whoever answers.
 *
 * How it works:
 *
 *  1. Request — every call carries `nonce`, `signed_at` and
 *     `install_signature` = HMAC-SHA256 of the canonical payload, keyed by the
 *     install's secret. The provider recomputes it, so a replayed or edited
 *     payload (someone else's license key, a borrowed device_id) is rejected
 *     at the provider without a database lookup on the body's own claims.
 *
 *  2. Registration — the secret itself is sent ONLY while
 *     `secret_registered_at` is null, i.e. once. The provider stores it
 *     against `device_id` and must refuse to accept a different secret for a
 *     device_id it already knows. An install that has registered never sends
 *     the secret again, so a fake provider never learns it.
 *
 *  3. Response — the provider signs its verdict with the same secret, over
 *     the nonce it was given. A forged "ok" from anywhere else carries no
 *     valid signature. `subandl.require_signed_response` decides what an
 *     unsigned answer means: logged-but-accepted during rollout (default), or
 *     "unreachable" once the portal signs (never "invalid" — see verify()).
 */
class InstallSignature
{
    /** Payload keys that are never part of the signed material. */
    private const UNSIGNED = ['install_signature', 'signing_secret'];

    /**
     * Adds `nonce`, `signed_at` and `install_signature` to an outgoing payload,
     * plus `signing_secret` on the one call that registers it.
     *
     * @param  array<string, mixed>  $payload
     * @param  bool  $register  may carry the secret, if it is not registered
     *                          yet. Only true for /verify-license, the one
     *                          endpoint whose answer is signature-checked and
     *                          so the only one that can confirm registration.
     * @return array<string, mixed>
     */
    public static function sign(array $payload, bool $register = false): array
    {
        try {
            $installation = InstallationIdentity::current();
        } catch (\Throwable $e) {
            // No tables yet (fresh install, before the migration): unsigned.
            return $payload;
        }

        $secret = (string) $installation->signing_secret;

        if ($secret === '') {
            return $payload;
        }

        $payload['nonce'] = Str::random(32);
        $payload['signed_at'] = now()->toIso8601String();

        // Once, and only once: let the provider learn the secret. Anything
        // that already registered stays silent, so a look-alike API that the
        // config was repointed at cannot obtain it.
        if ($register && $installation->secret_registered_at === null) {
            $payload['signing_secret'] = $secret;
        }

        $payload['install_signature'] = self::hmac($secret, self::canonical($payload));

        return $payload;
    }

    /**
     * The provider's answer to a payload we signed.
     *
     * @param  array<string, mixed>  $payload  the payload as sent (for its nonce)
     * @param  mixed  $json  the decoded response body
     * @return bool|null  true signed and genuine, false signed but wrong,
     *                    null unsigned (an older portal, or no secret yet)
     */
    public static function check(array $payload, mixed $json): ?bool
    {
        if (! is_array($json)) {
            return null;
        }

        $given = (string) ($json['signature'] ?? '');
        $nonce = (string) ($payload['nonce'] ?? '');

        try {
            $installation = InstallationIdentity::current();
        } catch (\Throwable $e) {
            return null;
        }

        $secret = (string) $installation->signing_secret;

        if ($secret === '') {
            return null;
        }

        // The provider holds no secret for this install, whatever this install
        // believes. That happens when a registering call was refused and the
        // provider discarded the secret after signing the refusal with it: this
        // install marked itself registered and would never offer one again.
        // Forget the registration so the next call carries the secret.
        if (($json['needs_secret'] ?? false) && $installation->secret_registered_at !== null) {
            $installation->forceFill(['secret_registered_at' => null])->save();
            ActivityLog::record('license', true, 'Provider has no signing secret for this installation; it will be sent again.');

            return null;
        }

        if ($given === '' || $nonce === '') {
            return null;
        }

        $ok = hash_equals(self::hmac($secret, self::responseMaterial($payload, $json)), $given);

        // A signed answer proves the provider holds this install's secret, so
        // the one-time registration is done. Marking it here (not on an
        // unsigned answer) is what makes the secret unobtainable afterwards.
        if ($ok && $installation->secret_registered_at === null) {
            $installation->forceFill(['secret_registered_at' => now()])->save();
        }

        if (! $ok) {
            ActivityLog::record('license', false, 'License answer carried a signature this installation could not verify.');
        }

        return $ok;
    }

    /**
     * What the provider signs: the verdict's deciding fields and the nonce it
     * was given, so a valid signature can neither be replayed onto a later
     * call nor lifted from another install's answer.
     *
     * Kept deliberately narrow — both sides must build this identically, and
     * every optional billing field in the body would be a chance to disagree.
     *
     * @param  array<string, mixed>  $payload
     * @param  array<string, mixed>  $json
     */
    private static function responseMaterial(array $payload, array $json): string
    {
        return self::canonical([
            'nonce' => $payload['nonce'] ?? '',
            'device_id' => $payload['device_id'] ?? '',
            'status' => $json['status'] ?? '',
            'license_valid' => $json['license_valid'] ?? false,
        ]);
    }

    /**
     * Key-sorted `k=v` lines. Booleans become 1/0 and null an empty string, so
     * a provider in any language can rebuild the same bytes from parsed JSON;
     * arrays (billing, payment_info) are left out rather than guessed at.
     *
     * @param  array<string, mixed>  $values
     */
    private static function canonical(array $values): string
    {
        foreach (self::UNSIGNED as $key) {
            unset($values[$key]);
        }

        $values = array_filter($values, fn ($value) => ! is_array($value) && ! is_object($value));
        ksort($values);

        $lines = [];
        foreach ($values as $key => $value) {
            if (is_bool($value)) {
                $value = $value ? '1' : '0';
            }
            $lines[] = $key . '=' . (string) ($value ?? '');
        }

        return implode("\n", $lines);
    }

    private static function hmac(string $secret, string $material): string
    {
        return hash_hmac('sha256', $material, $secret);
    }
}
