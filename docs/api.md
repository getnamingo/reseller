# API reference and operations

[← Project README](../README.md)

Authentication, commands, pricing/ownership behavior, wallet settlement, self-service listings and job lifecycle. For registry and price setup, see [initial reseller and registry configuration](install.md#initial-reseller-and-registry); for web controls, see the [panel guide](panel.md).

All shell commands and repository paths below assume the repository root as the working directory.

In this guide:

- [Overview](#overview)
- [What is implemented](#what-is-implemented)
- [Upstream EPP compatibility](#upstream-epp-compatibility)
- [API use](#api-use)
- [Private registrar escrow export](#private-registrar-escrow-export)
- [Private registrar RDDS export](#private-registrar-rdds-export)
- [Deposits and reconciliation](#deposits-and-reconciliation)
- [Regression tests](#regression-tests)
- [Reseller self-service API](#reseller-self-service-api)
- [Deletion, restoration, transfers and durable dispatch](#deletion-restoration-transfers-and-durable-dispatch)
- [Dispatch and recovery](#dispatch-and-recovery)
- [Delete and restore](#delete-and-restore)
- [Pending transfers](#pending-transfers)

## Overview

A compact PHP 8.5/Swoole JSON API for domain resellers. It authenticates resellers, keeps a MariaDB wallet and append-only ledger, encrypts registry credentials and job payloads, and runs each blocking EPP operation in a Swoole task worker using [Namingo EPP Client](https://github.com/getnamingo/epp-client).

The API keeps a compact core, with one HTTP entry point, one administration CLI and a Guzzle client example. An optional Foundry-based reseller panel uses the same database.

## What is implemented

- Opaque, short-lived bearer tokens; Argon2id reseller passwords; login lockout and shared-memory rate limits.
- A UUID for every reseller, registry, job, deposit, ledger entry, and token.
- XChaCha20-Poly1305 authenticated encryption for registry configuration, EPP requests, and EPP results. The key is kept outside MariaDB.
- Reseller-to-registry access control. Registry credentials and certificate PEMs are never returned by the API.
- Swoole task workers for synchronous EPP-over-TLS or the HTTPS profiles; one MariaDB advisory lock per registry prevents excess parallel EPP sessions.
- Idempotency-Key enforcement for every mutating operation.
- Wallet holds, final charges, releases, manual deposits, per-registry pricing, and per-reseller price overrides.
- Safe ambiguous-outcome handling. A network failure after an EPP command starts leaves its money on hold as `unknown`; it is not automatically refunded.
- Encrypted idempotent job results and polling when a registry takes longer than the HTTP wait window.
- No raw EPP XML logging and no secrets or request bodies in application logs.
- Direct Swoole TLS, or plaintext on loopback only for a TLS reverse proxy. Registry credentials are sent only after the worker verifies that TCP profiles negotiated TLS 1.2/1.3; HTTPS profiles have their minimum cURL TLS version enforced before login.

This is a working base, not a payment gateway. A reseller may request a deposit, but only the local administrator can approve it after funds are actually received.

## Upstream EPP compatibility

The API exposes these commands:

| API command | Namingo method |
| --- | --- |
| `contact.check` | `contactCheck` |
| `contact.create` | `contactCreate` |
| `contact.delete` | `contactDelete` |
| `contact.info` | `contactInfo` |
| `contact.update` | `contactUpdate` |
| `contact.update_authinfo` | `contactUpdateAuthinfo` |
| `domain.check` | `domainCheck` |
| `domain.create` | `domainCreate` |
| `domain.create_dnssec` | `domainCreateDNSSEC` |
| `domain.delete` | `domainDelete` |
| `domain.info` | `domainInfo` |
| `domain.renew` | `domainRenew` |
| `domain.restore` | `domainRestore` |
| `domain.restore_report` | Validated RFC 3915 report adapter |
| `domain.transfer` | `domainTransfer` |
| `domain.update_authinfo` | `domainUpdateAuthinfo` |
| `domain.update_contact` | `domainUpdateContact` |
| `domain.update_dnssec` | `domainUpdateDNSSEC` |
| `domain.update_ns` | `domainUpdateNS` |
| `domain.update_status` | `domainUpdateStatus` |
| `hello` | `hello` |
| `host.check` | `hostCheck` |
| `host.create` | `hostCreate` |
| `host.delete` | `hostDelete` |
| `host.info` | `hostInfo` |
| `host.update` | `hostUpdate` |

**PT profile:** Contact create/update accepts a truthful full DNS.PT declaration
(`validated: "true"`, `validatedDate` as a current UTC ISO 8601 timestamp such as
`2026-01-15T00:00:00Z`). The approval must be less than three years old; an email
confirmation alone is not sufficient. For an update include the existing registry
`vat` value, which is checked before sending the command. In reseller mode the
reseller is responsible for completing and recording all required checks. In registrar
mode customer API requests cannot self-attest: an administrator must approve and
submit the exact contact operation in the admin contact panel. Use the resulting
owned contact handle for domain operations.

Reseller tokens can use `domain.update_status` on their own domains with `status: "clientTransferProhibited"`. Set `command` to `"add"` to turn the transfer lock on or `"rem"` to turn it off. Other status changes return HTTP 403 for resellers. Administrator tokens retain the existing status editor permissions, subject to registry rules and account ownership. Domain info continues to return registry statuses.

An exposed command can still be unsupported by a particular registry protocol—for example, EURid does not support host objects. That registry rejection is returned as a rejected job.

## API use

Accounts without additional sign-in methods use username and password. If an
authenticator app is enabled, include its current six-digit code or a single-use
recovery code as a string in the `totp` field. If any passkey is enabled,
password exchange is disabled for that account.

Scheduled jobs can use a named bearer credential created from **Account →
Account security → API credentials**. Send the credential directly in the
`Authorization: Bearer <token>` header. Read-only credentials allow GET
requests and can revoke themselves with `POST /v1/logout`. Full-access
credentials use the account's API permissions.

Credentials expire after the selected 30, 90, or 365 days. For rotation, create
a replacement, update the job, then revoke the old credential in the same panel.
Factor changes leave dedicated credentials active. Password changes, account
suspension, and revoking all tokens also revoke the dedicated credentials.

Login:

```http
POST /v1/login
Content-Type: application/json

{"username":"reseller1","password":"correct horse battery staple"}
```

Submit a read command (replace `.test` examples with names under an enabled TLD granted to your account):

```http
POST /v1/epp/domain.check
Authorization: Bearer TOKEN
Content-Type: application/json

{
  "registry_uuid": "REGISTRY_UUID",
  "params": {"domains": ["example.test"]}
}
```

Submit a mutating command. Reuse the same idempotency key when retrying the same logical request:

```http
POST /v1/epp/domain.create
Authorization: Bearer TOKEN
Idempotency-Key: order-2026-00001234
Content-Type: application/json

{
  "registry_uuid": "REGISTRY_UUID",
  "params": {
    "domainname": "example.test",
    "period": 1,
    "nss": ["ns1.example.net", "ns2.example.net"],
    "registrant": "contact-123",
    "contacts": {
      "admin": "contact-123",
      "tech": "contact-123",
      "billing": "contact-123"
    },
    "authInfoPw": "generated-domain-authinfo"
  }
}
```

A completed call returns its job. A slow call returns HTTP `202`; poll `GET /v1/jobs/JOB_UUID`. A registry rejection is a completed HTTP response with `status: rejected`. Only API validation and transport-level API errors use an HTTP error response.

Command submission validates the selected profile's local serializer requirements before
committing a job, hold or ownership reservation. Missing fields return HTTP `422` with
the parameter name; for example, generic registration requires `authInfoPw` as well as
`domainname` and `period`. Profile-specific contact fields, transfer operation/fields,
DNSSEC record fields and parameter types are checked too. Optional contact address
fields read unconditionally by the client must be supplied as strings (empty when
appropriate). Profiles with unimplemented methods reject the command before queueing.
The local contracts are in `src/ProfileParams.php` and track the pinned client version;
the registry still validates its own policies and extensions. Check these contracts when
upgrading the client. Existing queued jobs are revalidated before connection: local
validation failures reject the job and release its reservation, while uncertain writes
continue to require reconciliation. Linked transfer follow-ups inherit required original
parameters server-side, so the panel need not expose the request's authInfo.

Other endpoints:

- `GET /v1/jobs`, `GET /v1/prices`, and `GET /v1/domains` (paginated; see self-service below)
- `GET /v1/account`
- `GET /v1/registries`
- `GET /v1/commands`
- `GET /v1/ledger?limit=50`
- `POST /v1/deposits` and `GET /v1/deposits`
- `GET /v1/jobs/{uuid}`
- `POST /v1/logout`

Use the [standalone PHP client](../plugins/php-client/README.md) from your own applications or run its availability example:

```bash
export API_BASE_URL=https://api.example.test
export NAMINGO_API_URL="$API_BASE_URL"
export NAMINGO_USERNAME=reseller1
export NAMINGO_API_PASSWORD='reseller-api-password'
export NAMINGO_REGISTRY_UUID=REGISTRY_UUID

php plugins/php-client/examples/check.php example.test
```

The client requires PHP 8.2+, JSON and cURL, independently of the server's Composer project. Use an HTTPS API endpoint. For a private CA, configure `CurlTransport(caFile: '/path/to/private-ca.pem')` as shown in the [transport documentation](../plugins/php-client/README.md#transport-and-low-level-requests); certificate verification stays enabled.

The client supports all exposed commands through `epp()`, job polling, account/price access and deposit requests. For writes, persist the exact payload and idempotency key before submitting, and reuse them on retries; see the [write and retry guidance](../plugins/php-client/README.md#writes-paid-operations-and-retries).

### Thin registry registrants

In both platform modes, `GET /v1/registries` advertises `requires_thin_registrant: true`
for VRSN. For that route, supply `thin_registrant` alongside `params` on
`domain.create`, `domain.create_dnssec` and incoming `domain.transfer` requests.
The PHP client accepts the named argument `thinRegistrant`. For example:

```json
{
  "registry_uuid": "REGISTRY_UUID",
  "thin_registrant": {
    "name": "Alex Example", "org": "Example Ltd", "street1": "10 Example Street",
    "city": "Sofia", "state": "Sofia", "postal": "1000", "country": "BG",
    "voice": "+359.21234567", "email": "alex@example.test"
  },
  "params": {"domainname": "example.com", "period": 1, "authInfoPw": "generated-domain-authinfo"}
}
```

Include the actual holder's name, street, city, two-letter country code,
international phone and email. Include `org`, `street2`, `street3`, `state` and
`postal` where applicable. Only use `"thin_registrant": "account"` if the
owning account itself is the registrant. Keep this value identical on retries.
Missing or invalid data returns HTTP 422 before a job can be queued.

The holder record stays out of EPP parameters. The [RDDS feed](#private-registrar-rdds-export)
includes only its country and state or province. The bundled billing adapters
supply the holder for new registrations and transfers. For existing
domains or subsequent corrections, follow the [operator instructions](install.md#thin-registry-registrants).

## Private registrar escrow export

`GET /v1/escrow` provides a full JSON snapshot for a separate Namingo Registrar
installation using WHMCS, FOSSBilling or another billing backend. The existing
ONE database driver does not need this endpoint. No registry calls are made.

Both **reseller** and **registrar** modes support this export. Enable it only
when the entire escrow portfolio belongs to one accredited registrar. The
configured IANA ID labels every row. There is no per-account filter.
Confirm the [registration feed](install.md#registrar-registration-data-feed)
is populated, including any IDN gTLDs, and restrict the route to the Registrar
host. Use direct API TLS or an HTTPS proxy with a loopback upstream. Disable
proxy caching, response buffering to disk and logging of authorization headers.

Run `php bin/manage.php escrow:token` in a private terminal. Save the first
value in the Registrar's secret store. Copy only the second line (the SHA-256
digest) into this API's `.env` and set your own positive IANA ID. For example,

```dotenv
ESCROW_API_IANA_ID=1234
ESCROW_API_TOKEN_SHA256=<64 lowercase hex characters from the command>
```

Refresh the Composer class map with `composer dump-autoload -o` and restart
`namingo-reseller-api`. Send the original token in `Authorization: Bearer <token>`.
Ordinary account tokens cannot export escrow data. To rotate, generate a new
pair, replace the digest and restart the API, then update the consumer. To
revoke, clear the digest and restart. The command alone changes no settings.

The response is one JSON document, streamed after validation. Example with synthetic data:

```json
{
  "data": [{
    "domain": "example.com", "expiration-date": "2030-07-08T17:15:00Z", "iana": 1234,
    "rt-name": "Alex Example", "rt-street": "1 Example St", "rt-city": "Sofia",
    "rt-state": "Sofia", "rt-zip": "1000", "rt-country": "BG", "rt-phone": "+359.21234567",
    "rt-email": "alex@example.test", "bc-name": "Alex Example", "rt-org": "Example Ltd"
  }],
  "meta": {"version": 1, "snapshot_id": "859c5048-0822-4593-b710-e109770c127b",
           "generated_at": "2026-12-27T00:00:00Z", "iana": 1234, "count": 1},
  "request_id": "example-request"
}
```

Map rows by **field name** to the configured RDE header. `bc-name` falls back to
`rt-name` because the feed has no separate billing contact. If any record
contains an organization, configure Namingo Registrar's full escrow header
with trailing `rt-org` to match the deposit format. Registrar rejects the
snapshot if the header would discard an organization.

The expiry is the registrar term in UTC. The snapshot time marks
the export, not the last registry refresh. Large snapshots use private temporary
storage on the API host. Allow enough space for the serialized portfolio.

Only accept a complete HTTP 200 document with the expected version, IANA ID and
matching record count. An empty portfolio returns an empty array and count zero.
Missing required fields or duplicate domains return 409. Disabled exports return
404, invalid credentials 401, and throttled requests 429. Treat any error or
interrupted response as a failed fetch. Never interpret it as a deletion.
The Registrar must merge and validate records before submission.

## Private registrar RDDS export

`GET /v1/rdds` supplies a separate Namingo Registrar installation with a full
snapshot for WHOIS and RDAP. It uses the [registration feed](install.md#registrar-registration-data-feed)
without making registry calls. It includes active domains in feed scope
(including opted-in ccTLDs) and excludes deleted domains. Use one registrar
IANA ID per installation. Both platform modes support this export independently of escrow.

Run `php bin/manage.php rdds:token` in a private terminal. Store the first
value on Registrar and send it as `Authorization: Bearer <token>` over HTTPS.
Copy the second line into Reseller's `.env`. Generate a separate token for
escrow. Restrict both routes to the Registrar host and disable proxy caching
and logging of authorization headers.

```dotenv
RDDS_API_IANA_ID=1234
RDDS_API_TOKEN_SHA256=<64 lowercase hex characters from the command>
RDDS_API_RESELLER_NAMES='{"859c5048-0822-4593-b710-e109770c127b":"Example Hosting Ltd"}'
```

Only list reseller UUIDs and exact company names approved for publication.
Leave the map empty (`{}`) to publish no names. The `reseller` value is
`null` for unlisted accounts, individuals, administrators or a changed
company name. Approval of a reseller name is independent of registrant location.
Refresh the class map with `composer dump-autoload -o` after upgrading and
restart `namingo-reseller-api` after configuration changes. Clear the RDDS
digest and restart to disable this endpoint independently.

The response uses the [escrow snapshot envelope](#private-registrar-escrow-export).
An example entry in `data` follows.

```json
{
  "domain": "example.com", "iana": 1234, "reseller": "Example Hosting Ltd",
  "registrarExpirationDate": "2030-07-08T17:15:00Z",
  "registrantCountry": "BG", "registrantState": "Plovdiv",
  "public_rdds": {
    "handle": "EXAMPLE-123", "creationDate": "2025-07-08T17:15:00Z",
    "expirationDate": "2030-07-08T17:15:00Z", "status": ["ok"],
    "nameservers": ["ns1.example.com", "ns2.example.com"]
  }
}
```

In both modes, `registrantCountry` (uppercase two-letter code) and
`registrantState` (state or province) come from the domain's registrant.
The owning account supplies these fields only when explicitly selected as the
thin registrant. Missing or invalid values are `null`. These optional fields
sit alongside `public_rdds` so existing consumers can ignore them. No other
registrant contact fields are exported.

Registry dates, handle and DNSSEC data appear when available. Apply the
Registrar's publication and redaction rules before serving public responses.
Replace the local cache only after validating the complete HTTP 200 response,
version, IANA ID, snapshot time and count. A missing public snapshot or duplicate
domain returns 409. Retain the last valid snapshot on failure and retry after
the feed refreshes. An empty portfolio returns an empty array and count zero.

## Deposits and reconciliation

A reseller creates a pending request:

```json
{"amount":"100.00","currency":"EUR","reference":"wire-2026-00042"}
```

After independently confirming receipt, an administrator credits it once:

```bash
sudo -u namingo-api php8.5 bin/manage.php deposit:approve DEPOSIT_UUID
```

Ledger behavior for a priced EPP job is:

1. `hold`: move money from available to held before dispatch.
2. `charge`: remove held money after confirmed successful completion.
3. `release`: return held money after a definite rejection before/at the registry.
4. `pending`: retain the hold after registry acceptance while completion is checked.
5. `unknown`: retain the hold after an ambiguous transport failure.

For an ambiguous job, check the registry or poll data first, then resolve exactly once:

```bash
sudo -u namingo-api php8.5 bin/manage.php job:resolve JOB_UUID charge
# or
sudo -u namingo-api php8.5 bin/manage.php job:resolve JOB_UUID release
```

If a process or host crash leaves an old job in `processing`, an operator may first run `job:mark-unknown JOB_UUID`; this deliberately keeps its hold for reconciliation. Queued jobs are dispatched automatically by API worker 0. Retrying the identical request
with the identical Idempotency-Key remains safe; do not submit uncertain writes under a new key.

## Regression tests

Run with PHP CLI, PDO MySQL, mbstring and sodium against a disposable local MariaDB/MySQL
server. The test account needs CREATE/DROP DATABASE privileges; the script creates and
removes only its own randomly named database, and sends no EPP commands.

```bash
TEST_MYSQL_DSN='mysql:host=127.0.0.1;port=3306' \
TEST_MYSQL_USER=root TEST_MYSQL_PASSWORD=secret php tests/isolation_pricing.php
```

Run `tests/validation.php` with the same settings for profile parameter validation,
zero-write reproduction of the missing-authInfo failure, submission rollback and
worker rejection/release of invalid jobs queued by an older version.

The suite covers ownership and contact references, concurrent create reservations,
unknown/rejected/deleted objects, idempotency, FRED/LT identifiers, pricing by zone and
term, longest-zone precedence, explicit free operations, wallet rollback and schema upgrade.

## Reseller self-service API

These authenticated, read-only endpoints use the bearer token's reseller identity.
Role 0 accounts also receive only their own data through these endpoints. A query
parameter cannot select another reseller. No database migration is needed.

| Endpoint | Optional filters | Returned data |
| --- | --- | --- |
| `GET /v1/jobs` | `registry_uuid`, `command`, `status`, `source` | All historical job metadata: UUID, registry, command, status, price/currency, EPP code and timestamps. Request/response payloads and secrets are excluded; use the existing `GET /v1/jobs/{uuid}` for a permitted individual result. |
| `GET /v1/prices` | `registry_uuid`, `command`, `tld`, `period` | Effective global/reseller price rows for enabled registry/TLD access, with registry UUID/name, command, TLD, exact term, total amount/currency and scope. Own overrides replace matching global rows. |
| `GET /v1/domains` | `registry_uuid`, `name`, `active` | Currently owned or reserved domains, registry UUID/name, boolean active flag and optional pending-job UUID. Contacts and hosts are excluded. |

`GET /v1/jobs` includes automatic discovery checks by default. Optional `source=requested`, `source=automatic`, or `source=all` filters job origin; each row exposes `source`. Single-job details identify scheduled discovery queries with `automatic_transfer_check`. Recorded statuses and registry responses are unchanged.

All three accept `limit` (1–100, default 50) and `offset` (0–1000000, default 0).
Responses follow this shape, plus the normal `request_id`:

```json
{
  "data": [],
  "pagination": {
    "limit": 50,
    "offset": 0,
    "has_more": false,
    "next_offset": null
  }
}
```

Use `next_offset` while `has_more` is true. Jobs sort newest first with a UUID
tie-breaker; domains sort by name and registry UUID. Offset pages reflect current
data, so newly submitted jobs may shift page boundaries between requests. Amounts
remain exact decimal strings. `status` accepts `queued`, `processing`, `succeeded`,
`rejected`, `pending` or `unknown`; `command` must be an exposed command. Domain `name` is a
case-insensitive literal ASCII fragment (no wildcards); `active` accepts `1` or `0`.
Price `period` accepts 0–10 (0 means per operation) and `tld` is an exact configured
price suffix, optionally with a leading dot. Missing prices are never synthesized.
Price rows retain the existing longest-zone and reseller-override semantics; this is
a price list rather than a live registry premium-domain quote.

```bash
curl -H "Authorization: Bearer $TOKEN" "$API_BASE_URL/v1/jobs?status=succeeded&limit=50"
curl -H "Authorization: Bearer $TOKEN" "$API_BASE_URL/v1/prices?command=domain.create&tld=com&period=1"
curl -H "Authorization: Bearer $TOKEN" "$API_BASE_URL/v1/domains?name=example&active=1"
```

Own historical jobs and ownership records remain visible after registry access is
revoked; unavailable current prices are hidden. None of these listings sends an EPP
command, creates a charge or reveals registry credentials.

The panel's **Jobs** page provides paginated history with status, command and registry
filters. Its existing **Prices** and **Domains** pages already provide the other two
browsing functions; availability jobs link to their existing result page. No domain
provisioning controls are added.

Run `tests/self_service.php` with the same `TEST_MYSQL_*` settings as the other suites.
It creates/removes its own test database and checks cross-reseller/admin isolation,
stable pagination, filters, effective pricing, pending domains, revoked access and
payload redaction without sending registry commands.

## Deletion, restoration, transfers and durable dispatch

Apply migration **004** with `php8.5 bin/manage.php migrate` before starting the new API
or panel. Stop both during the upgrade and back up the database. Migration 004 adds queue
leases/due dates, parent-job references, retained deletion state and the `pending` job
status. Historical `unknown` jobs carrying an explicit EPP `1001` are promoted to accepted
`pending`; transport uncertainty is not promoted or replayed. Ownership already removed
by the old implementation cannot be reconstructed safely from deletion history alone:
independently verify and import any still-redeemable legacy domains with
`object:assign REGISTRY_UUID domain example.com RESELLER_UUID deleted` (or choose Deleted
in the administrator ownership-import form). Existing mappings are never overwritten.

### Dispatch and recovery

API worker 0 runs a database dispatcher every second. It leases due queued jobs and sends
them to the existing task workers. Claims at execution are atomic, so duplicate/lost task
delivery cannot execute the same queued job twice. A busy registry defers a never-attempted
job for five seconds; the dispatcher retries it without needing the client to POST again.
Expired delivery leases make lost queued tasks eligible again. A database advisory lock
coordinates dispatchers across API instances and the in-flight budget prevents an
unbounded background task backlog.

A processing job older than `API_JOB_STALE_SECONDS` becomes `unknown` only after recovery
can acquire its registry session lock. Its wallet hold/reservation remain. It is **never
replayed automatically**. The original worker also rechecks its job state before executing,
so an interrupted pre-lock worker cannot proceed after recovery. Operators must still stop
an original worker and verify the registry outcome before manual reconciliation.

| Setting | Default | Purpose |
| --- | --- | --- |
| `API_QUEUE_TICK_MS` | 1000 | Dispatcher interval |
| `API_QUEUE_BATCH` | 8 | Maximum background tasks selected per tick |
| `API_QUEUE_MAX_INFLIGHT` | 8 | Background/processing task budget; omit to derive it as twice the configured task-worker count |
| `API_DISPATCH_LEASE_SECONDS` | 60 | Lost-delivery retry lease |
| `API_JOB_STALE_SECONDS` | 900 | Stale-processing recovery threshold |
| `API_RECONCILE_SECONDS` | 30 | Accepted-pending observation retry interval |
| `API_PURGE_CHECK_SECONDS` | 300 | Retained deleted-domain purge-check interval |

A job in `pending` was accepted by the registry; a job in `unknown` has an uncertain write
outcome. Both retain funds until confirmed settlement. Pending domain creation, deletion,
restoration and transfer operations are observed using read-only registry queries.
Transient query errors retain holds; they do not become rejection/refund evidence.
Pending commands whose effects cannot be proved through the available profile parser need
operator reconciliation. Background observations do not add reseller job charges.

`GET /v1/jobs` can filter `status=pending`. Single-job details also expose the domain,
transfer operation, parent-job UUID, next attempt/reconciliation time and last observation
error, without exposing request authInfo or registry credentials. To request an earlier
safe check of an owned pending job, or reschedule an owned queued job:

```http
POST /v1/jobs/JOB_UUID/reconcile
Authorization: Bearer TOKEN
```

This returns HTTP 202 with the current job. It schedules work; GET polling stays read-only.
The endpoint refuses unknown writes and cannot select another reseller's job.

### Delete and restore

A successful deletion retains the domain's owner with `domain_state=deleted`. It remains
visible in `GET /v1/domains` and the panel's Domains page. Its `active` flag describes
confirmed ownership, not whether the domain resolves or is outside redemption. Ordinary
updates/renewals/new creates are blocked on retained deleted names; owner info and restore
operations remain available. Background info checks remove the retained mapping only after
registry code 2303 confirms absence. Transient failures never release the name to another
reseller. Profiles hiding absence or returning insufficient lifecycle information require
operator verification; no fixed redemption duration is guessed.

Request restoration through the existing command with its configured restore price:

```http
POST /v1/epp/domain.restore
Authorization: Bearer TOKEN
Idempotency-Key: restore-example-0001
Content-Type: application/json

{"registry_uuid":"REGISTRY_UUID","params":{"domainname":"example.com"}}
```

Restoration remains pending until an observation confirms completion, so a report-required
restore is not charged/completed prematurely. The original restore job stays reserved while
its report is submitted as a linked follow-up. Reports are always free; old report prices are
ignored and new report prices are not supported.

The new `domain.restore_report` command supports RFC 3915 reports for **generic/VRSN**
profiles. It builds XML from validated actual data; it does not call the pinned client's
report method containing sample registration data/dates. Other profiles are rejected for
this report adapter until an appropriate profile-specific mapping is implemented.

```json
{
  "registry_uuid": "REGISTRY_UUID",
  "params": {
    "domainname": "example.com",
    "pre_data": "Verified registration data before deletion",
    "post_data": "Verified registration data after restoration",
    "deleted_at": "2026-11-01T12:00:00Z",
    "restored_at": "2026-11-13T12:00:00Z",
    "reason": "Registrant requested restoration",
    "statements": ["Actual first registrar statement required by the registry", "Actual second registrar statement required by the registry"],
    "other": "Optional supporting information"
  }
}
```

Send this to `POST /v1/epp/domain.restore_report` with the normal bearer token and a fresh
Idempotency-Key. Dates must be UTC `YYYY-MM-DDTHH:MM:SSZ`, with deletion no later than
restoration. Supply accurate free-text data and the two registry-required statements.
Completion reactivates retained ownership and settles the original restore hold once.

### Pending transfers

An incoming transfer request keeps the original reservation/hold while pending. Its owner
can submit `domain.transfer` with `op=query` or, while acceptance is known, `op=cancel`.
These linked follow-ups do not take ownership of the original reservation or release its
funds merely because a query succeeded. Query/cancel operations are always free, even if
legacy period-0 transfer prices exist; the original request uses its term price.

Automatic transfer observations correlate the domain, gaining/losing client ID and transfer
request date before settling. Approval activates incoming ownership and charges the original
hold once; a confirmed cancellation/rejection releases it and removes only the incoming
reservation. Stale/mismatched/unsupported observations leave the original pending. A queued
query remains authorized if its original transfer completes before the query executes.
For profile methods requiring original request parameters, workers merge them server-side;
the panel never receives stored authInfo.

A transport-unknown incoming request may be queried for diagnosis, but is not silently
finalized from an ambiguous observation. Cancellation of such an uncertain request remains
blocked until an operator verifies it. No registry mutation is automatically retried.
This uses transfer-query reconciliation rather than consuming or acknowledging a shared
upstream poll queue, avoiding accidental loss of unrelated registry notifications.

The panel links every history row to scoped job details. Pending jobs offer **Check registry
outcome**, transfers offer query/cancellation, retained deleted objects offer restore, and
pending restores offer the validated report form. The domain page supports registration;
the dedicated transfers page supports bulk transfer requests and direction-scoped decisions. Administrators can manually resolve verified pending or unknown
jobs using the existing reconciliation controls/CLI.

Run `tests/lifecycle.php` with the same `TEST_MYSQL_*` settings as the other suites. It tests
real database reservations/ledger transitions, queue leases, registry-lock recovery,
transfer correlation, cancellation, purge retention, report XML and v3-to-v4 migration.
Registry observations are simulated; no live registry commands are sent.

The dedicated panel transfer pages now support bulk incoming requests and direction-scoped decisions; see the Transfers section in `docs/panel.md`. API transfer jobs are included in the same transfer index. Idle managed domains are periodically queried to discover outgoing requests without consuming the shared poll queue.

### Trademark Claims

For a TLD with `use_tmch` enabled, an available result from `domain.check` may
include `tmch_required`. A single-domain check adds `tmch_notice` with the CNIS
notice details. Display the notice and record the prospective registrant's
affirmative acceptance. In `domain.create` params, supply `tmch_check` (the
original check job UUID) and `acceptedDate` (UTC, e.g. `2026-12-13T12:00:00Z`).
ONE verifies the check belongs to the same account, registry and domain and
copies `noticeID` and `notAfter` from CNIS. If the check reports `tmch_error`,
retry before committing to the registration. For a matched domain, add DS
records after Claims registration.

## Premium domains

Enable **Premium domains** on the registry's TLD page only for a generic EPP
registry that supports fee-1.0 or fee-0.9. Keep the usual price rows for each
offered operation and term. The most specific TLD controls the fee version
and percentage markup. Settings default to off, 1.0 and 0%.

Send a normal `POST /v1/epp/domain.check` request with the following params.

```json
{"domains":["example.test"],"fee_operation":"create","years":1}
```

The defaults are `create` and one year. Use `renew`, `transfer` or `restore`
to quote those operations. Restore is per operation. Availability refers to
registration, so an already registered name can still return a renewal quote.

For a premium result, show `result.domains[].premium.amount`, `currency` and
the annual `renewal` amount when present. After approval pass its `token`
as `params.premium_quote` on the corresponding write, including DNSSEC creates.
The token binds the selling price to the account, registry, domain, operation,
term and currency. Only registry fees are acknowledged upstream. Never supply
`feeAmount` or `feeVersion` directly. On a price change, check again and use
a new idempotency key after approval. A failed check or per-name `fee_error`
does not establish a standard price.

Test the registry's fee classes before enabling the TLD. Explicit `standard`,
`normal`, `regular` and `default` use configured account prices. Other nonempty
classes are priced as premium. Missing classes, missing fees and currency
mismatches block the write. ONE sums fee lines for the requested term, adds
the markup once and rounds half up to two decimal places.

The storefront quotes one year and confirms other terms at checkout. To
authorize an automatic premium renewal, review the annual fee on the domain
page. Automatic renewal pauses if the approved price changes.
