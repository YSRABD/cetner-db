# The security guide, item by item

The owner's "Backend security guide (Laravel)" (1 Dec 2026), checked against this backend in batch 8.3 (D-057).

The guide is written for an end-to-end encrypted app: each user has a phone and a laptop, the server stores
ciphertext it cannot open, and staff have a separate web panel. This system is different. HR staff use one desktop
computer each, and the server must read the files it checks, counts, prints and imports. So the guide's protections
for the server itself apply, and its encryption, phone and panel parts do not. The owner chose to apply what fits
(2 Dec).

| Mark | Meaning |
| ---- | ------- |
| **Done** | Built in batch 8.3 |
| **Already** | In place before 8.3 (the decision says where) |
| **N/A** | Does not apply to this system, with the reason |
| **App team** | Needs the desktop app to change with the server |
| **Server** | The deployment's or the owner's setup, outside the code |
| **Owner** | A decision or a fact only the owner can give |

## Scope and threat model

| Attacker | Here |
| -------- | ---- |
| Steals the database or a backup | Reads it: the files are stored as given (D-030, encryption later). Backups encrypted and kept apart from the keys: **Server** (section 16.4) |
| Runs code on the app server | Connects as `hr_app`: writes rows, cannot change the schema, rewrite or delete the history, or switch off a guard; `exec`, `system` and the like are disabled. **Done** (D-057) |
| The hosting provider or a court order | Hosting country and provider: **Owner** |
| Phishes an administrator | A login needs the approved device's key and the password (D-013); a new device needs the administrator's approval. **Already** |
| Holds a user's unlocked computer | Revoking the device deletes its tokens at once (D-013). Tokens last until midnight, not minutes: **App team** (below) |

## Decisions

| Guide | Here |
| ----- | ---- |
| Each device signs a challenge; no passwords | **Already**, with a password as well: the device key and the user's password together (D-013). Kept |
| Short tokens, one device each | One device each: **Already** (`personal_access_tokens.staff_device_id`). Until 00:00 Damascus rather than minutes (D-009): **App team** |
| Only a phone links or revokes a device | **N/A** (no phone): the administrator approves and revokes devices (D-013, D-015) |
| Revocation on the next request | **Already**: revoking deletes the device's tokens in the same transaction |
| Sensitive compartment, bulk approvals | **N/A** (no client-side encryption) |
| Bulk downloads alert the user | Not built. Downloads and exports are in the audit log (`documents.downloaded` as a security event, `reports.*`). An alert on volume is a candidate: **Owner** |
| Recovery by code only, no reset by staff | **N/A**: the administrator sets a new password (`access.password_reset`, logged); the device key stays |

## Data model

| Guide | Here |
| ----- | ---- |
| Ciphertext as opaque bytes | **N/A**: the server reads what it stores (D-030) |
| Question each readable column (email, real name, IP) | Names and numbers are the system's purpose. IP addresses kept for auditing (owner, 2 Dec), shown to `audit.view` only: **Done** |
| `APP_KEY` out of the repository and backups | **Already**: `.env` is not committed; section 16.4 keeps `APP_KEY` and `HR_IDENTITY_HASH_KEY` apart from the backups |
| Key versions, compartment key | **N/A** |

## Devices and login

| Guide | Here |
| ----- | ---- |
| Signup rate-limited | Device registration: 20 an hour per address (`device-register`). **Already** |
| Two optional attestations | **N/A** (Windows desktops; the key is protected by the Windows user, D-013) |
| Challenge of 32 random bytes, 60 seconds, once | **Already** (D-014): claimed by one atomic UPDATE |
| Message: label, host name, device id, challenge | Label `hr-staff-login-v1`, device id, challenge, username: **Already**. The host name: **App team**, the desktop app signs the message and must add it in step with the server |
| `openssl_verify(...) === 1`; PEM key, DER signature | **Already** |
| Revoked device refused | **Already**. With the same message as every other failure (D-014), not a `device_revoked` error: the guide's app locks itself on that error, ours shows the login again |
| Tokens of 10 minutes, renewed by signing again | **App team**: the desktop app must sign a new challenge while unlocked. Today: until midnight (D-009) |
| `sanctum:prune-expired` scheduled | **Already** (03:10, D-039) |
| Sanctum abilities on every route | **N/A**: one kind of device. Every route checks the user's permissions instead (`can.any`, the actions' rules) |
| Revocation in one transaction, the user told | Tokens deleted in the revocation's transaction: **Already**. The phone notice: **N/A** |
| Recovery | **N/A** |

## Sync API, release piece, bulk approvals

**N/A**: the desktop app works online against the server; there is no offline copy to sync and no compartment.

## Alerts on bulk downloads

Not built (see "Decisions"). What exists: every document download and every export is in the audit log with its
user, device and address.

## Authorization and input handling

| Guide | Here |
| ----- | ---- |
| Deny by default, a check on every route, tests | **Already**: every route but the login's, the device registration's and the server's is behind `auth:staff`, `staff.active` and a permission; tests per role in every module |
| User and device from the token | **Already** |
| Random UUIDs as public ids | **Already** (D-003) |
| Form Requests for every request | **Already** |
| `$fillable` on every model, never `$request->all()` | **Already**, stricter: `$fillable = []` and `forceFill` from validated values inside the actions |
| Bindings for all SQL | **Already**: the raw clauses bind their values (checked again in 8.3) |
| Uploads: size limit, outside the web root, random name, served as attachment | **Already** (D-049): checked type and size, stored by id under `storage/`, served with their own type, `nosniff`, a sandboxing CSP, attachment unless `inline=1` |
| Rate-limit every route group | **Done**: `staff-api` on every staff route, 300 a minute per user (`HR_API_PER_MINUTE`), 120 per address before signing in, on top of the login's and the device's own |
| No `unserialize` on input, no fetching user URLs | **Already** (none) |
| Same error for "not found" and "not yours" | **Already** where things are someone's own (notifications: 404) |

## Public keys and the key log

**N/A** (no keys shared between users). Its technique is applied to the audit log instead: **Done** (D-057).

| Guide | Here |
| ----- | ---- |
| Append-only table, each entry chained to the previous | `audit_events` append-only (D-017); sealed every minute in a chain (`audit_seals`), checked nightly |
| The app's database user: INSERT and SELECT, no UPDATE or DELETE | `hr_app` on `audit_events`, `audit_seals`, `audit_seal_items` and the other history tables |
| Publish the latest chain hash outside the server | The head written nightly to `storage/logs/seals-*.log`; sending it off the server: **Server** |

## Transport

All **Server** (the reverse proxy, section 16.5): TLS 1.3 with `X25519MLKEM768`, HSTS and preload, CAA, Certificate
Transparency watch, DNSSEC and registrar lock, port 80 redirected. Key pinning in the desktop app: **App team**.
TLS between the application and the database: they share a private Docker network with no published port; TLS there
is a **Server** choice (`DB_SSLMODE`).

## API responses

| Guide | Here |
| ----- | ---- |
| `X-Content-Type-Options: nosniff`, `Cache-Control: no-store` on every response | **Done** (`SecurityHeaders`, global) |
| `config/cors.php`, `allowed_origins` empty | **Done**, with one exception the guide does not foresee: a browser build of the desktop app (feedback item 44) lists its own origins in `CORS_ALLOWED_ORIGINS`; `Content-Disposition` exposed |
| `expose_php = Off`; `server_tokens off` | PHP: **Done** (`docker/php/zz-hardening.ini`). nginx: the proxy in front, **Server** |
| nginx `add_header` inheritance | **N/A**: the application sets its headers itself |

## Admin panel

**N/A**: there is no web panel; administration is in the desktop app, behind the same device-bound login.

## Server and infrastructure

| Guide | Here |
| ----- | ---- |
| `APP_ENV=production`, `APP_DEBUG=false` | **Already**: fixed in `compose.yaml` |
| Secrets from the host at deploy time; no `.env` in the repository | **Already** (`compose.yaml` requires them; `.env` is ignored by git) |
| Document root `public/` only | **Already** (the image) |
| Trusted proxies never `*` | **Done**: an entry with `*` is ignored |
| Disable PHP functions the app never uses | **Done**: `exec`, `passthru`, `system`, `popen`, `pcntl_exec`, `dl`. `proc_open` stays for the scheduler, `shell_exec` for the hidden password prompt of `staff:create-admin` |
| Database on a private network; the app's user with only what it needs | Network: **Already** (`db` not published). User: **Done**, two roles (D-057) |
| SSH by key on hardware tokens, automatic updates, encrypted disks, hosting country, no shared hosting | **Server** / **Owner** |

## Logs and metadata

| Guide | Here |
| ----- | ---- |
| No bodies, tokens, signatures, `Authorization` headers in logs | **Already**: a failed login logs its reason, device, username and address, never the password (D-039). The audit's `info` lines (with each event's context) are not written at the server's `LOG_LEVEL=warning` |
| IP addresses for 7 days, then shortened | Not applied, by the owner's decision (2 Dec): kept for auditing, shown to `audit.view` only, the table protected (D-057) |
| Security events kept longer | **Already**: the audit log is kept for good (D-039) |
| No outside analytics or error tracking | **Already** (none) |
| A privacy policy saying what the server sees | **Owner** |

## Dependencies and deployment

| Guide | Here |
| ----- | ---- |
| `composer.lock` committed; `composer install --no-dev`, optimized autoloader | **Already** (the `Dockerfile`, with an authoritative class map) |
| `composer audit` in CI, failing on an advisory | **Done** (`.github/workflows/ci.yml`) |
| A short package list, first-party first | **Already**: Laravel, Sanctum, Tinker, Scramble, mPDF, OpenSpout |
| Main branch protected: review, signed commits, no force push | **Owner** (the repository's settings) |
| Deploy from CI only | **Server** / **Owner**: today `docker compose up -d --build` on the server (section 16.6) |
| Actions pinned to full commit hashes | **Done** |
| Passkeys or hardware keys on every account that matters | **Owner** |
| The last good release ready for a rollback | **Server**: keep the previous image (`docker image tag`) before each upgrade |

## Detection, backups and incident response

| Guide | Here |
| ----- | ---- |
| Logs shipped off the server as written, to an append-only store | **Server**. First the `seals` log, then `laravel-*.log` (the failed logins) |
| Alerts | Built: a locked identity changed around the application (`identity_check_failed`, D-056); the audit log changed or left unsealed (`audit_chain_broken`, D-057). Admin logins and spikes of failed logins are in the logs; alerting on them is the log store's: **Server** |
| File integrity checks on the deployed code | **Server** |
| Encrypted daily backups, one offline, a timed restore every quarter | **Server** (section 16.4 gives the commands) |
| A one-page incident plan | **Owner**. What it needs from here: new `DB_PASSWORD` and `DB_APP_PASSWORD` (`docker compose run --rm migrate` applies the role's); every token deleted (as the owner: `DELETE FROM personal_access_tokens`); devices revoked from the application; `APP_KEY` encrypts nothing stored today; `HR_IDENTITY_HASH_KEY` must not change |
| `security.txt` with a contact | Waiting for the contact: **Owner** |
| An outside penetration test | **Owner** |

## What the backend needs from the apps

| Guide | Here |
| ----- | ---- |
| Ciphertext, change ids, release piece, key log | **N/A** |
| The apps pin the server's key | **App team** |
| Lock on `device_revoked` | **App team**, if wanted: the server would then answer a revoked device with its own error, which D-014 avoids today |

## Release checklist

| Item | Here |
| ---- | ---- |
| `APP_DEBUG=false`, no `.env` in the repository | Yes |
| A replayed, expired or revoked challenge refused, in tests | Yes (`DeviceLoginTest`) |
| A laptop token cannot link or revoke | **N/A**; a data entry user cannot approve or revoke devices (tests) |
| After a revocation the next request fails | Yes (`DeviceManagementTest`) |
| User A cannot read, change or delete user B's items | Per role and per owner where things are someone's own (tests in every module) |
| Sync conflicts and simultaneous pushes | **N/A** |
| A download limit writes an event and tells the user | Not built (see "Decisions") |
| No reset by email; recovery rate-limited | No reset by email: yes. Recovery: **N/A** |
| TLS scan, CAA, pinned key | **Server** / **App team** |
| Only ports 80 and 443 from outside | **Server** (8082 not opened to the network, section 16.5) |
| Admin panel behind a VPN | **N/A** |
| Logs without bodies, tokens, signatures; the IP retention job | Logs: yes. Retention: not applied (owner) |
| `composer audit` in CI, actions pinned | Yes |
| A backup restored on a clean machine | **Server** |
| An alert drill | **Server** |
| An outside penetration test | **Owner** |
