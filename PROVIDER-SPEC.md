# Provider API spec — identity, binding and signed answers

Written for: the developer building the licensing portal (`provider_url`, e.g.
`https://portal.likesoftbd.com`). It covers only what `api_version: 3` adds to
`POST /api/verify-license`; the billing and update fields of the response are
unchanged.

## The problem this solves

`APP_URL` and `provider_url` both live in the customer's `.env`. Anything the
client decides from them is self-declared, so a copy can:

1. set `APP_URL` to the licensed domain and keep reporting that domain from any
   server — defeating domain binding; or
2. point `provider_url` at a look-alike API that answers
   `{"license_valid": true}` — defeating domain binding, device binding and the
   tamper check at once, because those only decide what the client *sends*.

The client no longer reads `APP_URL` for any licensing decision. That closes
(1) on the client side, but the authoritative record must still be yours: the
client can only report, it cannot adjudicate. (2) can only be closed by signing.

## Request fields

| Field | Trust | Meaning |
|---|---|---|
| `software` | claim | product slug |
| `license_key` | claim | the key |
| `device_id` | **bind on this** | UUID generated once, in the install's own DB. Not derivable from `.env`. |
| `observed_host` | **bind on this** | The host a *signed-in* user was actually browsing — `bmspos.dengrweb.com`. `null` for a guest page or a cron run. Cannot be set from `.env`. May be a local host (`127.0.0.1`). |
| `domain` | claim | What the install considers its binding: `observed_host` when there is one, else its stored binding. `null` = local install. |
| `configured_host` | **ignore for decisions** | `APP_URL`'s host. Record and display only. |
| `bound_host` | claim | The binding the install has stored, so you can see yours and its agree. |
| `device_serial` | claim | Hardware serial, `null` when unreadable. |
| `device_fingerprint` | claim | `sn:` + SHA-1 of the serial, else host+folder hash. |
| `serial_unavailable` | claim | `true` when no serial could be read — the install's **own device check is off**. Hold these to a strict single domain and surface them for review. |
| `environment` | claim | `live` / `local` |
| `challenge` | **answer this** | `device_changed`, `local_host_on_live_license`, or `null`. See §2b and §2c. |
| `bound_device_fingerprint` | claim | the device the install still thinks it is bound to |
| `nonce`, `signed_at` | — | per-call, for the signature |
| `install_signature` | — | HMAC over the payload (below) |
| `signing_secret` | **once only** | present only until you first answer with a valid `signature` |

Rule of thumb: decide on `device_id` + `observed_host` + your own stored record.
Everything marked "claim" is for display, logging and flagging.

## 1. Verify `install_signature`

Build the material from the parsed JSON body:

* drop the keys `install_signature` and `signing_secret`;
* drop any value that is an array or object;
* sort the remaining keys with a plain byte sort (`ksort`);
* render each as `key=value` joined by `\n`, where `true`→`1`, `false`→`0`,
  `null`→`""`, everything else cast to string.

Then `hash_hmac('sha256', $material, $storedSecret)` and compare with
`hash_equals`. Reject (HTTP 401, `{"status":"bad_signature","license_valid":false}`)
when it does not match.

`bad_signature` is the one refusal the client treats as **unreachable** rather
than as a verdict: a failure to establish trust leaves the stored state alone,
so a clock skew or an encoding slip cannot lock a paying customer out as
"invalid". Sign that answer anyway — see §3.

```php
function subandl_material(array $payload): string
{
    unset($payload['install_signature'], $payload['signing_secret']);
    $payload = array_filter($payload, fn ($v) => ! is_array($v) && ! is_object($v));
    ksort($payload);

    $lines = [];
    foreach ($payload as $k => $v) {
        if (is_bool($v)) { $v = $v ? '1' : '0'; }
        $lines[] = $k . '=' . (string) ($v ?? '');
    }

    return implode("\n", $lines);
}
```

Also reject a `nonce` already seen for this `device_id` (keep them for, say, 24h)
and a `signed_at` more than a few hours from your clock — that is the replay
defence.

### Secret registration — the part that must not be got wrong

* `signing_secret` present and you have none for this `device_id` → store it.
* `signing_secret` present and you already hold a **different** one for this
  `device_id` → **refuse** (`device_mismatch`). This is a copy trying to
  re-register, or a device_id collision. Never overwrite.
* `signing_secret` absent → you must already hold one. If not, answer
  unsigned; the client will send it on a later call.

The client marks itself registered only after it verifies one of your signed
answers, so an install that never got a signed answer keeps offering the secret.
That is intended: it makes the handshake survive a half-finished rollout.

## 2. Decide the verdict

First activation of a license wins, and it fixes the binding:

```
device_id     := the first one seen for this license
observed_host := the first non-null, non-local observed_host seen
```

Then, per call:

| Condition | Answer |
|---|---|
| `device_id` ≠ the bound one | `device_mismatch` |
| `observed_host` non-null, public, ≠ bound host, and branch quota is full | `domain_mismatch` |
| `observed_host` non-null, public, ≠ bound host, quota free | `ok`, record the new branch |
| `observed_host` null (guest page / cron) | decide on `device_id` alone — do **not** treat a missing host as a mismatch |
| `observed_host` local, bound host public | `ok` is fine; the client already calls this tampered by itself |
| `configured_host` ≠ `observed_host` | **flag only.** A legitimate reverse proxy or CDN produces this too. Never auto-reject. |
| `serial_unavailable: true` | allow, but pin to exactly one domain and raise a review flag |

Count branches against `max_branches`, which you already return.

`device_mismatch` and `domain_mismatch` both map to status `tampered` in the
client, which pauses access with your `message` on screen. Use them only when
you are sure — anything softer should be a flag in your dashboard.

## 2b. Challenges — `challenge: "device_changed"`

**This needs implementing, or live installs lose their device binding.**

The client no longer locks a live install by itself when its machine changes. A
hosting migration, a rebuilt container and a restored backup are
indistinguishable from a second copy *from inside the install*, and locking on
sight turned every one of them into a support call. So it asks instead:

```
challenge: "device_changed"
device_fingerprint: sn:<new>          <- the machine it is on now
bound_device_fingerprint: sn:<old>    <- the machine it was bound to
observed_host: bmspos.dengrweb.com
```

You hold what it does not: the domain binding and the branch count. Decide:

| Situation | Answer |
|---|---|
| `observed_host` is the bound domain, and your branch count for this license is still 1 | `ok` — one machine moved. The client re-baselines to the new device. |
| the old device is still checking in from another `observed_host` | `device_mismatch` — two live installs. The client locks. |
| `observed_host` is a domain you have not bound, quota full | `domain_mismatch` |
| you are not sure | `ok` and raise a flag for review; do not lock on a guess |

Decide on your **own** record of which devices have checked in recently, not on
the fingerprints in the body — a copy controls both of those.

Two consequences worth being explicit about:

* **An `ok` must be signed to have any effect.** The client re-baselines the
  device only for an answer whose `signature` it verified; an unsigned `ok`
  leaves the challenge open. That is deliberate: otherwise a look-alike API
  could clear the device binding by replying `ok`, defeating the point of
  having one.
* **Until you implement this, a live install is not device-locked.** The
  challenge is re-asked every `challenge_retry_minutes` (60) and never
  resolves, and nothing locks meanwhile — an unanswered question must not
  lock a paying customer out. Local installs are unaffected: they are still
  enforced on the device by the client, because there is no live domain for
  you to judge them by.

## 2c. Challenges — `challenge: "local_host_on_live_license"`

**Nothing new to implement; worth logging.**

A live-licensed install opened on a local address (`http://bmspos.localhost/`,
`127.0.0.1`, a hosts alias) from the machine it is licensed to. The client used
to call this tampering and lock on sight, which locked owners out of their own
servers; it now only asks.

`enforceHardware()` already answers it correctly — a domain-less request on a
license bound to a live domain is let through on that machine's own serial, and
refused as `domain_mismatch` otherwise — so no new rule is needed. Log it
though: on a copied database this is the one case the client cannot tell apart
by itself, so a run of them for one license is worth seeing.

The client remembers an accepted answer for `local_access_confirm_hours` (24),
so its dialog stops showing, then asks again.

## 3. Sign the answer

Over a deliberately narrow set of fields, so both sides can rebuild it exactly:

```php
$signature = hash_hmac('sha256', subandl_material([
    'nonce'         => $request->input('nonce'),      // the one you were given
    'device_id'     => $request->input('device_id'),
    'status'        => $status,        // the same string you put in the body
    'license_valid' => $licenseValid, // the same boolean
]), $storedSecret);
```

which is exactly:

```
device_id=<device_id>
license_valid=<1|0>
nonce=<nonce>
status=<status>
```

Return it as `signature` at the top level, **on every answer including a
refusal** — an unsigned refusal is indistinguishable from an outage, and the
client will ignore it rather than lock. Echoing the nonce is what stops a
captured `ok` being replayed onto a later call or another install.

```json
{
  "status": "ok",
  "license_valid": true,
  "signature": "9f2c…",
  "domain": "bmspos.dengrweb.com",
  "subscription_type": "monthly",
  "expires_at": "2027-01-06T00:00:00+06:00",
  "max_branches": 1
}
```

Sign `/api/check-update` answers the same way if you like; the client does not
require it, because update packages are already checked against `checksum`.

## 4. Rollout order

1. Deploy the portal so it **stores** `signing_secret`, **verifies**
   `install_signature`, **answers `challenge`**, and **returns** `signature`.
   Accept unsigned/legacy (`api_version` < 3) calls throughout. Step 1 is the
   one that restores device binding for live installs — do not leave it half
   done, because a portal that signs but ignores `challenge` leaves every live
   install un-device-bound indefinitely.
2. Let installs check in. Each registers its secret on its first call and marks
   itself registered on your first signed answer.
3. Only then set `SUBANDL_REQUIRE_SIGNED_RESPONSE=true` on the client side.

Flipping step 3 early is safe but useless: every answer reads as "unreachable"
and installs simply run on their stored state until the portal catches up.

## What this does and does not stop

Stopped:

* same license on a second server — different `device_id`, or the same one with
  a different secret, both refused;
* `APP_URL` edited to claim the licensed domain — no longer read, and
  `observed_host` cannot be forged from `.env`;
* `provider_url` repointed at a fake API — it has no secret, so it cannot sign;
* a payload edited in flight, or replayed.

Not stopped, and worth knowing:

* a customer running **two sites on one machine from one install directory** —
  same device, same install; this is a `max_branches` question, not a
  fingerprinting one;
* a copy on a live domain, for as long as you do not answer `challenge` — the
  client stopped locking those on its own, by design, and handed you the call;
* a determined attacker **editing the package source** to strip the checks.
  Nothing client-side survives that. It raises the cost; it is not a wall.
* a host where no serial can be read **and** the copy is on a domain you have
  not bound yet — hence the strict single-domain rule for
  `serial_unavailable: true`.
