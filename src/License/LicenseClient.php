<?php

namespace SUBandL\License;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use SUBandL\Models\ActivityLog;
use SUBandL\Models\LicenseState;
use SUBandL\Support\DeviceSerial;
use SUBandL\Support\HttpClient;
use SUBandL\Support\NoticeStore;

/**
 * Talks to the provider's licensing API. Endpoints and payload/response shapes
 * must match the provider's /api/verify-license, /api/check-update and
 * /api/{module}-status controllers.
 */
class LicenseClient
{
    public function verify(): array
    {
        $payload = $this->identityPayload(register: true);

        try {
            $response = $this->send('verify-license', $payload, 'license');
        } catch (\Throwable $exception) {
            // Distinct from a genuine "invalid" verdict — LicenseVerifier checks for
            // this status so a network hiccup never overwrites a valid cached state.
            return [
                'ok' => false,
                'status' => 'unreachable',
                'message' => 'Unable to reach license server: ' . $exception->getMessage(),
            ];
        }

        $json = $response->json();

        // Only the provider's own JSON answer is a verdict. Anything else — a 5xx,
        // a proxy/CDN error page, a rate limit, a parked or expired domain serving
        // HTML with 200 — means the license API was not reached, however long that
        // lasts, and must never lock the app. The provider's known failures
        // (invalid, expired, device mismatch) come as 403/404 WITH such a body.
        if (! is_array($json) || (! array_key_exists('status', $json) && ! array_key_exists('license_valid', $json))) {
            return [
                'ok' => false,
                'status' => 'unreachable',
                'message' => 'License server gave no license answer (HTTP ' . $response->status() . ').',
            ];
        }

        // Does this answer come from the provider that holds this install's
        // signing secret? A forged "ok" from a look-alike API carries no valid
        // signature. Either way the verdict becomes "unreachable", never
        // "invalid": an unverifiable answer is an answer we did not get, so the
        // stored state stands and nothing locks (see LicenseVerifier).
        if (($signed = InstallSignature::check($payload, $json)) === false) {
            return [
                'ok' => false,
                'status' => 'unreachable',
                'message' => 'License answer failed its signature check.',
            ];
        }

        if ($signed === null && config('subandl.require_signed_response', false)) {
            return [
                'ok' => false,
                'status' => 'unreachable',
                'message' => 'License answer was not signed.',
            ];
        }

        // Notices come with every answer (also a blocked one), see NoticeStore.
        NoticeStore::recordFrom($json);

        $licenseValid = (bool) ($json['license_valid'] ?? false);
        $apiStatus = $json['status'] ?? 'invalid_license';

        return [
            'ok' => $licenseValid && $apiStatus === 'ok',
            'status' => $this->mapStatus($apiStatus),
            'subscription_type' => $json['subscription_type'] ?? null,
            'expires_at' => $json['expires_at'] ?? null,
            // Only lifetime plans have an update-subscription date; monthly
            // plans get updates for as long as the license is active.
            'update_support_expires_at' => $json['billing']['updates_until'] ?? $json['maintenance_end_date'] ?? null,
            'updates_included' => $json['updates_included'] ?? null,
            'billing' => $json['billing'] ?? null,
            'client_name' => $json['client_name'] ?? null,
            'client_email' => $json['client_email'] ?? null,
            'grace_days' => $json['grace_days'] ?? null,
            'max_branches' => $json['max_branches'] ?? null,
            'in_grace_period' => $json['in_grace_period'] ?? false,
            'grace_ends_at' => $json['grace_ends_at'] ?? null,
            'due_amount' => $json['due_amount'] ?? null,
            'monthly_fee' => $json['monthly_fee'] ?? null,
            'payment_info' => $json['payment_info'] ?? null,
            'code_integrity_ok' => true,
            // Whether this answer's signature was verified against the
            // install's own secret. Only a signed `ok` is allowed to clear a
            // device challenge (see IdentityWatch::adjudicated()); null means
            // the portal does not sign yet.
            'signed' => $signed,
            'message' => $json['message'] ?? null,
            'raw' => $json,
        ];
    }

    public function checkForUpdate(?string $currentVersion = null): array
    {
        $currentVersion ??= (string) config('subandl.version', '1.0.0');

        try {
            $response = $this->send('check-update', $this->identityPayload() + [
                'version' => $currentVersion,
            ], 'update-check');
        } catch (ConnectionException $exception) {
            return ['ok' => false, 'message' => 'Unable to reach update server: ' . $exception->getMessage()];
        }

        $json = $response->json() ?? [];

        if ($json === [] && ! $response->successful()) {
            return ['ok' => false, 'message' => 'Update server returned an error (HTTP ' . $response->status() . ').'];
        }

        NoticeStore::recordFrom($json);

        // The provider refused the LICENSE itself (blocked, unpaid past grace,
        // unknown key, another device/domain). Older providers send these with
        // license_valid: true, which used to read as "up to date": the check
        // said nothing and the app stayed open. It is a verdict on the license,
        // so the caller re-verifies (see licenseRefused()) and the app locks.
        $apiStatus = (string) ($json['status'] ?? '');
        if (in_array($apiStatus, self::LICENSE_REFUSALS, true)) {
            return [
                'ok' => false,
                'license_refused' => true,
                'status' => $this->mapStatus($apiStatus),
                'update_available' => false,
                'latest_version' => null,
                'message' => self::refusalMessage($apiStatus, $json['message'] ?? null),
                'raw' => $json,
            ];
        }

        $latestVersion = $json['latest_version'] ?? null;

        // The provider's `update_available` flag has been observed out of sync with
        // `latest_version`, so fall back to a direct version comparison.
        $updateAvailable = (bool) ($json['update_available'] ?? false);
        $locked = (bool) ($json['update_locked'] ?? false);
        if ($latestVersion) {
            // Version comparison is authoritative. A provider may retain a
            // stale update_available=true flag after this installation has
            // already applied that release; never reapply the same or an
            // older package.
            $updateAvailable = version_compare((string) $latestVersion, $currentVersion, '>');
        }

        return [
            'ok' => (bool) ($json['license_valid'] ?? false),
            'update_available' => $updateAvailable,
            'latest_version' => $latestVersion,
            'download_url' => $locked ? null : ($json['download_url'] ?? null),
            'checksum' => $json['checksum'] ?? $json['sha256'] ?? null,
            'force_update' => (bool) ($json['force_update'] ?? false),
            'changelog' => $json['changelog'] ?? null,
            'version_title' => $json['version_title'] ?? null,
            // Lifetime plan without a paid update subscription: the version is
            // announced, but it cannot be downloaded until the fee is paid.
            'locked' => (bool) ($json['update_locked'] ?? false),
            'monthly_fee' => $json['monthly_fee'] ?? null,
            'commands' => $json['commands'] ?? [],
            'message' => $json['message'] ?? null,
            // Every newer version, oldest first (providers that send
            // pending_versions): their packages are all downloaded ahead.
            'pending' => $locked ? [] : self::pendingVersions($json['pending_versions'] ?? [], $currentVersion),
            'raw' => $json,
        ];
    }

    /** @return list<array{latest_version: string, download_url: string, checksum: ?string, size: ?int, version_title: ?string}> */
    private static function pendingVersions(mixed $list, string $currentVersion): array
    {
        $pending = [];
        foreach (is_array($list) ? $list : [] as $item) {
            $version = is_array($item) ? (string) ($item['version'] ?? '') : '';
            if ($version === '' || empty($item['download_url']) || ! version_compare($version, $currentVersion, '>')) {
                continue;
            }
            $pending[] = [
                'latest_version' => $version,
                'download_url' => (string) $item['download_url'],
                'checksum' => $item['checksum'] ?? $item['sha256'] ?? null,
                'size' => isset($item['size']) ? (int) $item['size'] : null,
                'version_title' => $item['title'] ?? null,
            ];
        }
        usort($pending, fn ($a, $b) => version_compare($a['latest_version'], $b['latest_version']));

        return array_slice($pending, 0, 10);
    }

    /**
     * Live entitlement check for an optional module: POSTs the feature key to
     * /api/feature-status (e.g. checkModule('careflow') → feature=careflow).
     * Meant for the moment an admin turns a module ON; turning one off never
     * needs provider approval.
     *
     * @return array{ok: bool, enabled: bool, message: ?string}
     */
    public function checkModule(string $module): array
    {
        $feature = str_ends_with($module, '-status') ? substr($module, 0, -7) : $module;

        try {
            $response = $this->send('feature-status', InstallSignature::sign([
                'software' => config('subandl.software_slug'),
                'license_key' => LicenseState::resolveLicenseKey(),
                'device_id' => InstallationIdentity::current()->installation_uuid,
                'feature' => $feature,
            ]), 'license');
        } catch (ConnectionException $exception) {
            return [
                'ok' => false,
                'enabled' => false,
                'message' => 'Unable to reach license server: ' . $exception->getMessage(),
            ];
        }

        $json = $response->json() ?? [];

        if ($json === [] && ! $response->successful()) {
            return [
                'ok' => false,
                'enabled' => false,
                'message' => $response->serverError()
                    ? 'License server unavailable (HTTP ' . $response->status() . ').'
                    : 'License server returned an error (HTTP ' . $response->status() . ').',
            ];
        }

        return [
            'ok' => $response->successful() && ($json['status'] ?? null) === 'ok',
            'enabled' => (bool) ($json['enabled'] ?? false),
            'message' => $json['message'] ?? null,
        ];
    }

    /**
     * software + license_key + device binding, shared by every identity-bound call
     * (verify, update check, backup upload).
     */
    public function identityPayload(bool $register = false): array
    {
        $request = app()->runningInConsole() ? null : request();
        $serial = DeviceSerial::get();

        return InstallSignature::sign([
            'software' => config('subandl.software_slug'),
            'license_key' => LicenseState::resolveLicenseKey(),
            'client_name' => (string) config('subandl.client_name', config('app.name', 'Laravel Application')),
            'date' => now()->toDateString(),
            'device_id' => InstallationIdentity::current()->installation_uuid,
            // Where this install considers itself bound: an observed host, else
            // the database's binding. Never APP_URL once bound — see
            // IdentityWatch::bindingDomain(). null on a local install.
            'domain' => IdentityWatch::bindingDomain($request),
            // The host a signed-in user is ACTUALLY on, unfiltered (a local one
            // such as 127.0.0.1 included), or null for a guest page or cron.
            // Observed, not configured, so it cannot be set from .env — this is
            // the field the provider should bind and enforce a domain on.
            'observed_host' => IdentityWatch::trustedHost($request),
            // What APP_URL claims, for the provider's records only. The provider
            // flags a divergence from observed_host rather than rejecting it: a
            // legitimate reverse proxy or CDN produces one too.
            'configured_host' => IdentityWatch::configuredHost(),
            // The binding already stored here, so the provider can see its own
            // record and this install's agree.
            'bound_host' => IdentityWatch::boundHost(),
            // This machine (a hash of its serial, see IdentityWatch::device()),
            // for a provider that binds the device as well as the device_id.
            'device_fingerprint' => IdentityWatch::device(),
            // The serial itself, as the License page shows it: the provider binds
            // a local install to it (a live one to its domain).
            'device_serial' => $serial,
            // No serial could be read (exec disabled, open_basedir, a container
            // image's shared machine-id). This install's own device check is
            // then switched off, by design, so that a tightened-up host never
            // locks a paying customer out -- which also means a copy placed on
            // such a host loses its device check. Carried so the provider can
            // compensate: hold these installs to a strict single-domain
            // binding, and surface them for review.
            'serial_unavailable' => $serial === null,
            'environment' => IdentityWatch::environment(),
            // Something this install noticed but will not rule on alone, for
            // the provider to decide: 'device_changed' = a live domain whose
            // machine is not the bound one (a hosting migration, or a copy —
            // only the portal's own records can tell). Answer `ok` and the
            // device is re-baselined here; answer device_mismatch and it
            // locks. null when there is nothing to settle.
            'challenge' => IdentityWatch::challengeReason(),
            // What the install is bound to, so the provider can see what the
            // challenge is actually about.
            'bound_device_fingerprint' => IdentityWatch::boundDevice(),
            // 3 = signs its payloads and verifies signed answers, and reports
            // observed_host / configured_host / serial_unavailable / challenge.
            'api_version' => 3,
        ], $register);
    }

    public function url(string $endpoint): string
    {
        return rtrim((string) config('subandl.provider_url'), '/') . '/api/' . ltrim($endpoint, '/');
    }

    /**
     * POSTs to the provider, trying config('subandl.live_attempts') times
     * (min 2) before giving up on a connection error or a 5xx. A definite
     * answer (2xx/4xx) is returned at once. Failed attempts are logged.
     *
     * @throws ConnectionException when every attempt failed to connect
     */
    private function send(string $endpoint, array $payload, string $type): \Illuminate\Http\Client\Response
    {
        $attempts = max(2, (int) config('subandl.live_attempts', 2));

        for ($attempt = 1; ; $attempt++) {
            try {
                $response = $this->http()->post($this->url($endpoint), $payload);

                if (! $response->serverError() || $attempt >= $attempts) {
                    if ($attempt > 1) {
                        ActivityLog::record($type, $response->successful() || $response->clientError(), "/{$endpoint} answered on attempt {$attempt} (HTTP {$response->status()}).");
                    }

                    return $response;
                }

                $reason = 'HTTP ' . $response->status();
            } catch (ConnectionException $e) {
                if ($attempt >= $attempts) {
                    ActivityLog::record($type, false, "/{$endpoint} failed after {$attempt} attempts: {$e->getMessage()}");
                    throw $e;
                }
                $reason = $e->getMessage();
            }

            ActivityLog::record($type, false, "/{$endpoint} attempt {$attempt} failed ({$reason}); retrying.");
            sleep((int) config('subandl.live_retry_delay_seconds', 2));
        }
    }

    private function http(): PendingRequest
    {
        return HttpClient::request()->acceptJson()->timeout((int) config('subandl.http_timeout', 15));
    }

    /**
     * Update-check answers that are a verdict on the license, not on updates.
     * maintenance_expired / update_subscription_required are NOT here: they
     * only withhold new versions, the app itself stays usable.
     */
    private const LICENSE_REFUSALS = [
        'access_denied', 'expired', 'invalid_license', 'not_found', 'device_mismatch', 'domain_mismatch',
    ];

    /** The provider's message, unless it is a bare code word such as "access denied". */
    private static function refusalMessage(string $apiStatus, mixed $message): string
    {
        $message = is_string($message) ? trim($message) : '';

        if ($message !== '' && ! in_array(strtolower($message), ['access denied', 'expired', 'access_denied'], true)) {
            return $message;
        }

        return match ($apiStatus) {
            'access_denied' => 'This license has been blocked by the provider. Please contact your provider.',
            'expired' => 'The subscription has expired. Please pay the due amount to continue.',
            'device_mismatch', 'domain_mismatch' => 'This license is bound to another installation.',
            default => 'The license is not valid.',
        };
    }

    private function mapStatus(string $apiStatus): string
    {
        return match ($apiStatus) {
            'ok' => 'active',
            'expired', 'maintenance_expired' => 'expired',
            // A manual block by the provider. Not "tampered": nothing about the
            // install is wrong, the provider switched it off.
            'access_denied' => 'blocked',
            'device_mismatch', 'domain_mismatch' => 'tampered',
            // The provider could not verify our request's signature. That is a
            // failure to establish trust, not a verdict on the license, so it
            // must read as "not reached" and leave the stored state alone — a
            // clock skew or an encoding slip would otherwise lock a paying
            // customer out as "invalid".
            'bad_signature' => 'unreachable',
            default => 'invalid',
        };
    }
}
