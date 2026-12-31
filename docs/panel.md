# Reseller and administration panel

[← Project README](../README.md)

Panel behavior, administration, pricing, access control and manual panel setup. For server deployment and upgrades, start with the [installation guide](install.md); API endpoints and lifecycle behavior are in the [API guide](api.md).

All shell commands and repository paths below assume the repository root as the working directory. Database test settings are documented in the [regression-test instructions](api.md#regression-tests).

In this guide:

- [Foundry reseller panel](#foundry-reseller-panel)
- [Pricing in the control panel](#pricing-in-the-control-panel)
- [Registration and password recovery](#registration-and-password-recovery)
- [Authenticator apps and passkeys](#authenticator-apps-and-passkeys)
- [Reseller account and access](#reseller-account-and-access)
- [Public registrar storefront](#public-registrar-storefront)
- [Stripe payments and domain orders](#stripe-payments-and-domain-orders)
- [Expiry reminders and automatic renewal](#expiry-reminders-and-automatic-renewal)
- [Deposit and job administration](#deposit-and-job-administration)
- [Managing registries, TLDs and permissions](#managing-registries-tlds-and-permissions)
- [Managing resellers](#managing-resellers)
- [Install or upgrade](#install-or-upgrade)
- [TLD administration and enforcement](#tld-administration-and-enforcement)
- [Contacts and domains](#contacts-and-domains)

## Foundry reseller panel

The optional PHP-FPM web panel uses [Argora Foundry](https://github.com/terborahq/foundry)'s
Slim 4 / Twig / Tabler foundation. It shares the **same reseller database and API login**;
there is no second users table, separate balance, or separate password. The panel uses
the existing Argon2id verifier, account lockout and API token revocation, plus a private
server-side session, session ID rotation, idle expiry, HttpOnly/Secure/SameSite cookies
and CSRF protection. The API token stays on the server and is never placed in browser
storage or rendered HTML. Password resets, suspensions and token revocation invalidate
panel sessions on their next request. API and panel logins share a persistent per-IP
rate limit; the panel does not trust client-supplied forwarding headers.

Resellers can view their account, wallet/ledger, deposits, effective global/override
prices, registry/TLD permissions and owned objects. Availability checks accept mixed TLDs
without a registry dropdown. Each domain uses
the longest permitted configured suffix (including multi-label zones); equal matches
across registries are reported as ambiguous. Unsupported, invalid and failed names get
individual results without blocking other registry groups. The panel submits only
`domain.check` through the API with the current reseller's token; results are read
through the API too. They are always free and use a stable idempotency key per form/registry group. Multi-domain checks use `Prefer: respond-async` to queue without waiting for each registry.
A single-domain check uses the normal synchronous API wait and immediately displays the
returned result when complete. If work is still queued/processing, the results table
updates automatically using read-only polling, without reloading the page or losing new
form input. Polling stops when all jobs finish and pauses after repeated network errors;
the Refresh results link remains available. Completed job results are reused during
refreshes, which never submit another check.
The latest 10 batches remain in the current panel session; individual job links remain
in check history. API clients still specify `registry_uuid`; automatic routing is a panel feature.
The reseller Prices page uses a responsive Tabler table with one row per registry/suffix,
exact one-year registration, renewal and incoming-transfer prices, currency labels,
override indicators and per-operation restore prices. Registry-wide defaults have their
own row. TLD search filters rows locally; Export CSV downloads the matching rows only,
with quoted cells and spreadsheet formula protection. Legacy DNSSEC and period-0
transfer prices are excluded from both the table and API price listings.
Filtering `/v1/prices` by `command=domain.create_dnssec` returns shared registration rows.
The Wallet page also submits manual deposit requests through the API in the wallet currency.
Keep the same request/payment reference when retrying; funds are credited only after
administrator approval following independent verification of payment.
The panel offers scoped restoration, restore-report and transfer query/cancellation
follow-ups for existing lifecycle work.

Role **0 is administrator**, role **1 is reseller**. Role 0 has explicit server-side
checks on every administration request and action; roles are reread from MariaDB,
not trusted from the session. The administration pages cover reseller creation,
password resets, suspension, roles, token revocation, encrypted registry configuration,
registry and TLD access, prices, deposit decisions, unknown-job reconciliation and
verified ownership imports. Financial and registry reconciliation require the operator
to independently verify the outcome, as with the CLI. Registry credentials remain encrypted at rest and are loaded only into the administrator-only registry edit form. Use one registry UUID per upstream account as before.
The admin job table links to each reseller's job details, including registry response,
EPP code, timestamps and latest error. Pending/unknown jobs offer the existing verified
resolution controls with the selected job reference filled in. Resellers cannot access
these cross-account investigation pages.

Select a reseller UUID in the admin account table to edit its username, contact name,
company, email, phone, postal address and two-letter country code. Contact fields are
optional; email is a contact address, not a replacement login. Username changes revoke
API tokens and panel sessions, but retain the existing password and reseller UUID.
Wallet currency stays fixed to preserve the meaning of historical amounts. Password,
role and suspension controls remain on the account administration page. Resellers see
their current details on Account and in the `profile` object of `GET /v1/account`.

The equivalent CLI command accepts partial account changes as a JSON object:

```bash
php bin/manage.php user:update RESELLER_UUID account.json
# Or pass the same JSON on stdin with '-' as the file argument.
```

For example: `{"username":"new-login","display_name":"Contact Name","company":"Example Ltd","email":"contact@example.com","phone":"+359 123456789","address":"Street 1, Sofia","country_code":"BG"}`.
Only supplied fields change; an empty string clears an optional contact field. UUID,
currency, password and role are not accepted by this command.

The TLD administration table now has per-row enable/disable and removal controls, and
permission rows offer removal of an assignment. Existing add-TLD, grant/revoke and price
forms remain available. Removing an unused TLD removes its assignments and exact TLD
prices across reseller/global scopes, retaining registry-wide prices and historical data.
Owned domains (including redemption reservations) or any unsettled jobs in that registry
block deletion; disable the TLD instead to preserve the longest-suffix access boundary.
To correct an unused suffix, remove it and add the correct suffix. CLI equivalents are:

```bash
php bin/manage.php tld:delete REGISTRY_UUID TLD
php bin/manage.php tld:unassign RESELLER_UUID REGISTRY_UUID TLD
```

Apply migration `005_account_details` using `php bin/manage.php migrate` before running
the updated API/panel. Existing accounts receive empty optional details. Run
`tests/admin_editing.php` with the documented `TEST_MYSQL_*` settings to verify account
editing, token behavior, CLI commands, migration and safe TLD removal.

### Support tickets

Customers and resellers can open support tickets with normal, high or urgent
priority and a category (General, Domains, Billing, Technical, Abuse or URS).
Administrators can change priority/category and assign tickets in
`/admin/support`; open tickets are ordered by priority, then last activity.
Existing tickets retain their messages and default to General / Normal.

When the existing `PANEL_MAIL_FROM` and `SMTP_*` settings are configured,
new-ticket notices are sent to the ticket owner's account email and to
active administrators with valid account email addresses. These notices
link to the authenticated panel and do not include the encrypted ticket
subject or message. The existing cron service runs
`php bin/manage.php support:notify` every minute after install/upgrade;
database-inserted tickets (including URS automation) are also picked up.
Delivery failures are retried after five minutes; successfully handled
recipient groups are not sent again in a normal retry. Historical tickets
are not mailed on upgrade. Accounts without email addresses are skipped.
Inspect notification errors with `journalctl -t namingo-support`.

The new metadata columns have backward-compatible defaults. An external
ticket creator should explicitly set `category = 'urs'` or `'abuse'`
and the appropriate priority when it knows the notice type; older
integrations continue to create General / Normal tickets.

Run `php8.5 tests/support_notifications.php` and `php8.5 tests/support.php`
with the disposable database test settings.

### Pricing in the control panel

**Administration → Prices** focuses on the paginated price list. The **Add price**
button beside the title opens a large scrollable modal. Choose one registry/TLD, a
global or reseller scope, and currency, then fill the years-by-operation table. All 31 amount fields start blank
and are required: totals for registration, renewal and incoming transfer for years 1–10, plus a
per-operation restore price. DNSSEC registration shares registration pricing; transfer
follow-ups are free and have no price fields.
Enter `0` explicitly for a free operation. A save updates all exact rows for that TLD
and scope in one transaction; missing or invalid fields roll back the entire table.

The price list has one row per registry/TLD, scope and currency, with pagination over
whole groups rather than individual operation/year rows. **Edit** loads the same full
price table with existing amounts prefilled; registry/TLD, scope and currency are fixed
metadata, without selectors. All missing fields remain blank and required. A save updates
the complete supported table in one transaction. Registry-wide restore groups retain a
restore-only editor.

**Delete all** removes every price row in that exact group, including ignored legacy
operations. Other scopes, currencies and TLDs remain unchanged. Normal global/parent-zone
fallbacks apply afterward, or required operations fail with `price_not_configured` when
no price remains. Existing jobs keep their recorded amounts. The editor/deletion checks
whether a group changed since loading and asks for a reload rather than overwriting a
stale table. Legacy-only groups offer deletion only.

If an older TLD table contains supported prices split across currencies, grouped editing
refuses to overwrite the other currency silently. Use **Add price** to explicitly replace
the complete table in the intended currency. Separate DNSSEC registration prices and
transfer follow-up prices remain unsupported. The panel and CLI share validation;
`GET /v1/prices` remains read-only and there is no API price-creation endpoint.

Run `php8.5 tests/prices.php` with the documented `TEST_MYSQL_*` environment to exercise
complete-table saves, validation/rollback and pricing fallback. `php8.5 tests/price_groups.php`
covers grouped edits/deletion, fixed metadata, version checks, currency isolation and
registry-wide restore editing; `node tests/prices.js` checks editor prefilling and reset.
`node tests/customer_prices.js` checks customer TLD filtering and CSV export.

### Registration and password recovery

Configure the existing `SMTP_*` settings and set `PANEL_MAIL_FROM` to enable account
creation and password recovery in both platform modes. Emailed links use
`PANEL_ORIGIN`. Apply the database migration before starting the upgraded panel.

Registration begins with an email link valid for 24 hours. The recipient uses that
link to choose a username and password and accept the terms and privacy policy.
Completing registration creates an active role-1 account and an empty wallet in
`PANEL_REGISTRATION_CURRENCY` (EUR by default). Administration uses role 0.

In registrar mode, new accounts receive grants for enabled TLDs marked **Allow
public signup** whose enabled registry is also marked **Allow public signup**.
Set each flag on **Administration → Registries → Edit registry** and the
registry’s **TLDs** page. Existing entries start with signup disabled. Reseller
mode uses manual grants by default. Set `PANEL_RESELLER_AUTO_ASSIGN=true` to apply the same signup
grants in reseller mode. Changes to these flags apply to future signups.

Edit the live policy text by adding `panel/views/terms.custom.twig` and
`panel/views/privacy.custom.twig`. Start by copying the matching default Twig files
and adapt them to your operation. These are content fragments included in the shared
layout. The standard upgrader preserves both files. Registration records the acceptance
time and SHA-256 hashes of the two policy files.

New accounts use their verified registration email for recovery. Existing users,
including administrators, can verify a recovery address from **Account → Recovery
email** using their current password. Recovery requires the username and verified
recovery email. Reset links expire after 30 minutes, can be used once, and reset the
account’s login lockout while revoking its active API tokens and panel sessions.

`PANEL_AUTH_LIMIT_PER_HOUR` defaults to eight attempts per IP per flow. Email requests
also have a three-per-hour limit per address and flow. The existing `auth:prune`
command removes expired account links and old limit records. Run
`php tests/panel_accounts.php` with the documented `TEST_MYSQL_*` settings to test
registration and recovery.

### Authenticator apps and passkeys

Open **Account → Account security** in either platform mode. Administrators and
customers can set up their own sign-in methods. Sign in or confirm your identity
again to make security changes.

- **Authenticator app** shows a QR code and a manual setup key for Google
  Authenticator or another TOTP app. Enter a current six-digit code to enable it.
  Save the ten recovery codes shown after setup. You can also download them as a
  text file. When signing in with a password, enter an authenticator code or
  an unused recovery code under **Use an authenticator or recovery code**. Each
  recovery code works once and is shown only when generated. To replace a lost
  or depleted set, confirm your identity and select **Generate new recovery
  codes**. This invalidates every previous code. Existing authenticator users
  can use the same button to generate their first set. Passkey sign-in still
  requires a passkey.
- **Passkeys** lets you add named passkeys from supported devices and security keys.
  When the first passkey is saved, use **Sign in with a passkey**. Password sign-in
  is disabled for that account in the panel and the API. You can keep an
  authenticator app configured for use if you remove the last passkey.
- **API credentials** creates a named bearer credential after recent identity
  confirmation. Choose read-only or full account API access and an expiry of
  30, 90, or 365 days. Copy the token when shown, then use the same page to see
  expiry and last use or to revoke it. A job can keep using its credential when
  you sign out or change authenticators. See [API authentication](api.md#api-use)
  for script use.

Use the HTTPS hostname in `PANEL_ORIGIN`. The configured origin and browser
address must match. Passkeys are tied to the panel hostname. Non-production
`http://localhost` also works for development. Apply the normal database migration
when upgrading.

Register a second passkey for recovery. Adding or removing an authenticator
revokes tokens from username/password or passkey sign-ins and renews the
current panel session. Removing the final passkey restores password sign-in with TOTP
if it is enabled. Email password resets preserve enabled authenticators. If all
authenticators are lost, an operator can verify the user's identity and run
`php bin/manage.php user:recover-auth RESELLER_UUID` on the server. This sets a
new password, clears the authenticators and revokes existing tokens.

Run `php tests/authenticators.php` with the documented `TEST_MYSQL_*` settings
to test enrollment, sign-in, replay checks and recovery.

### Reseller account and access

The reseller **Account** page presents all existing account fields in a responsive
Tabler data grid, followed by the full **Registry and TLD access** table. The table
retains registry UUID/profile and all registry/access/TLD permission flags. Both sections
are scoped to the signed-in reseller and remain read-only. The separate Access menu
item is removed, and `/access` redirects to `/account` for existing bookmarks.

### Public registrar storefront

In registrar mode, enable at least one registry and TLD and mark both **Allow public signup**.
Set global registration prices for the terms you want to sell in `PANEL_REGISTRATION_CURRENCY`.
Signed-out visitors then land on **Domain search** at `/search`, with links to **Domain pricing**
at `/pricing` and the cart at `/cart`. The public catalog lists enabled public TLDs and global
pricing in the signup currency. An extension needs a registration price to be searchable and
purchasable. Resolve duplicate public extensions before listing them for sale.

Guest searches check up to five names at a time through the existing EPP service. The worker
prioritizes authenticated jobs, shares short-lived check results and rate-limits guest requests.
Visitors can add up to five domains to the cart and sign in or create an account. The cart stays
in the same browser for up to 24 hours. Configure the account email settings above to offer
sign-up from the cart.

Customers continue one domain at a time through registration details and the existing order
review. Availability, account access, final pricing and tax are checked there. Existing
customers need their normal registry and TLD grants. New signups receive the public grants.
The standard installer and upgrader apply the guest search table migration. Restart the API
service after changing `PLATFORM_MODE` so the worker picks up the new setting.

Run `php8.5 tests/storefront.php` with the usual disposable `TEST_MYSQL_*` settings.

### Public WHOIS and RDAP client

In registrar mode, configure one or both public registration-data services in
`.env` to enable `/whois` on the existing HTTPS panel:

```dotenv
PLATFORM_MODE=registrar
PANEL_WHOIS_HOST=whois.example.com
PANEL_RDAP_URL=https://rdap.example.com/domain/
```

WHOIS uses TCP port 43 and RDAP uses the full HTTPS domain lookup prefix
(the queried A-label domain is appended to it). Leave either setting blank
to hide that protocol; if both are blank or the platform is in reseller
mode, the page and navigation link are unavailable. Public signup and
storefront pricing do not have to be enabled. Restart/reload the panel's
PHP-FPM service after changing configuration.

Visitors can look up a single domain without signing in. Unicode domain
names are converted to A-labels. The page displays the WHOIS response or
the formatted RDAP record, with the original JSON available for inspection.
Only the configured servers are queried; the panel does not follow RDAP
redirects, query arbitrary URLs, connect to EPP or read private registration
data from the ONE database. Configure public, privacy-filtered endpoints
without privileged source-IP access: the client displays the public
response as returned and does not attempt to unredact data. A missing
record is not a guarantee that the domain can be registered.

Lookups reuse the existing panel CSRF and persistent request limits (25
per IP and 400 globally per hour), with connection/read timeouts and a
1 MiB response limit. No registration records are cached in the panel
database. No database migration or additional web server is needed.

Run `php8.5 tests/registration_lookup.php` and
`node tests/whois.js` for the lookup and formatting regressions.

### Thin registry registrants

In either platform mode, open the thin registry section for VRSN registrations
and incoming transfers. Enter the customer's details or confirm the owning
account when it is the registrant. Group bulk requests by holder. Existing
registrations need [operator confirmation](install.md#thin-registry-registrants).

### Public registrant contact relay

In registrar mode or with [registrant services enabled in reseller mode](install.md#registrant-services-in-reseller-mode),
the existing `PANEL_MAIL_FROM` and `SMTP_*` email settings
enable the public `/contact` page, including direct links such as
`https://panel.example.com/contact?domain=example.com`. Visitors can also
follow the contact link from the public WHOIS/RDAP lookup result. No new
database migration, credentials, scheduler or dependency is needed.

Set `contact_uri` in Namingo Registrar's ONE WHOIS and RDAP configuration
to the full HTTPS URL of the form (e.g. `https://panel.example.com/contact`).
The existing ONE drivers append the domain automatically.

The form uses the registrant email from the private registration feed.
Only unambiguous, active registrations in the feed's gTLD scope with
confirmed registration data and an available email are eligible. Missing/incomplete data, disabled
registries, pending domain/contact operations and deleted registrations are not
relayed. The form requires SMTP settings.

The message is sent from the configured registrar address, with the
visitor's validated email as Reply-To and explicitly identified as
unverified. Neither the form nor its responses disclose the private
recipient. A registrant can choose whether to reply and disclose their
own address. No message or address is archived by the relay; successful
submissions redirect back to the form. The existing CSRF and persistent
hashed rate limits are used (5 messages per IP, sender and domain per hour,
and 100 globally). The body is bounded plain text; delivery errors do not
disclose SMTP details.

Run `php8.5 tests/registrant_contact.php` with the disposable database
test settings.

### Stripe payments and domain orders

The Wallet page offers Stripe Checkout in both modes when Stripe is configured.
Set `STRIPE_SECRET_KEY` and `STRIPE_WEBHOOK_SECRET` in `.env`. `STRIPE_CURRENCIES` lists
the wallet currencies you accept through Stripe and defaults to EUR, USD, GBP,
UAH and RON. Stripe must support those currencies for your account. The standard
upgrader installs the Stripe SDK and applies the database changes. Use test
credentials on a separate non-production installation with `APP_ENV=local`.

Configure a Stripe webhook at `PANEL_ORIGIN/payments/stripe/webhook` with snapshot
events enabled. Subscribe to:

- `checkout.session.completed`
- `checkout.session.async_payment_succeeded`
- `checkout.session.expired`
- `refund.created`
- `refund.updated`
- `refund.failed`

The webhook verifies signatures against the raw request body and matches paid
sessions to the local payment reference, amount and currency before settlement.
Returning from Checkout only displays payment status. Stripe Checkout starts with
card payments. If Stripe rejects an amount or the precision cannot be represented
exactly, use a wallet top-up and pay with wallet credit.

In registrar mode, customers can review and pay for one domain at a time.

- **Domains → Register domain** asks the registry to confirm availability.
- **Domains → Renew** quotes a term against the latest synced expiry date.
- **Transfers → Transfer a domain** quotes an incoming transfer. Supply an authorization
  code and any additional fields required by the registry. Use **Transfers** to follow
  pending requests or cancel where supported.

The review shows the configured price and is valid for 20 minutes to start
checkout. Pay the full amount by card via Stripe or use sufficient existing
credit. The verified payment credits the wallet and releases the order to the
EPP worker in one transaction. The worker uses the existing ledger hold and
rechecks the quoted price before queueing the registry write. A price change or
definitive registry rejection leaves the payment available as wallet credit.
An uncertain or pending registry result retains its hold until reconciliation.

Bulk transfers use the existing prepaid workflow, as do domain operations in
reseller mode and administration.

A definitively failed, directly paid order offers a refund to the original
payment method while the payment amount remains available in the wallet.
Request refunds from the order page so the same wallet ledger reserves and
settles the amount. Failed refunds release the reservation. The order page lets
you retry an unconfirmed refund submission within 23 hours using the same
provider request key. Refunds made outside the application, disputes, and older
uncertain submissions require operator reconciliation.

The regression test is `php tests/payments.php` with the documented `TEST_MYSQL_*`
settings. It uses a mocked Stripe API and the SDK's real webhook verification.

### Expiry reminders and automatic renewal

The hourly renewal job refreshes expiry dates for managed domains through the
registry. With `PANEL_MAIL_FROM` and the existing `SMTP_*` settings configured,
it sends renewal reminders around 30 and 7 days before expiry, plus a notice
with renewal and restore instructions within five days after expiry.
In both modes, for gTLDs in the registration feed, the schedule uses the
registrar's expiration timestamp and the registrant's email, not any later
registry auto-renewal date. Pending renewals, suspended customer accounts
and retained deleted registrations do not suppress an applicable expiration
notice. Missing feed data is never replaced with a registry date or a
different contact. The existing notification archive stores sent gTLD
notices, including their recipient, content, expiration and whether a
pre-expiration catch-up notice fell outside the
[ERRP timing window](https://www.icann.org/en/contracted-parties/consensus-policies/expired-registration-recovery-policy/expired-registration-recovery-policy-28-02-2013-en)
(26–35 days and 4–10 days before expiration). Do not schedule Namingo
Registrar's separate ERRP notification job for ONE.
In reseller mode, gTLD notices direct registrants to their domain provider
for renewal or restoration. For other TLDs, the schedule uses the confirmed
registry expiry and account email. Each notice remains deduplicated by expiry cycle.
Late imports or outages receive a catch-up reminder when still possible.
Configure SMTP and monitor successful delivery and feed synchronization.
Use the language of the registration agreement for the notice text.
This implements the expiration **notifications** in ERRP; DNS interruption
and the wider recovery policy remain separate. Run `php tests/errp_reminders.php`
with the usual disposable MariaDB test settings.

In reseller mode, **Account → Renewal and expiration emails** controls
account reminders for other TLDs only. If you turn them off, you must send renewal
and expiration notices for those domains yourself. Registrant notices for gTLDs
remain enabled. Automatic renewal continues to send its own result and funding notices.

In either mode, set **Account → Automatic domain renewal** to **On** to renew
eligible domains for one year from wallet credit during the final seven days
before expiry. It starts off for all accounts. Registrar customers can choose
**On**, **Off**, or **Follow my account default** under **Renew domain** for
each managed domain. Resellers use their account-wide setting.

Namingo rechecks the registry expiry before submitting a paid renewal and
uses the existing wallet hold and EPP job workflow. If credit is insufficient,
Namingo emails the account and retries daily while the domain remains eligible.
A transient connection, login, or expiry-check failure before the renewal write
retries the same job after an hour with the existing wallet hold. A definitive
rejection releases the hold. Pending or uncertain jobs retain their holds for
reconciliation. Successful and failed
automatic renewals appear in **Jobs** and are reported to the account email.
The existing invoicing behavior follows the platform mode.

The standard installer and upgrader install the hourly job. For a manual
installation, schedule `php bin/renewals.php` using the existing API service
account. The default installation logs activity to
`/var/log/namingo-renewals.log`. Run `php tests/renewals.php` with the documented
test database settings to exercise the notification and renewal flows.

### Deposit and job administration

**Administration → Deposits** and **Jobs** focus on their paginated tables, with no
separate action cards or UUID entry. Pending deposits have **Approve** and **Reject**
buttons; decided deposits have none. Pending/unknown jobs have **Approve** (charge the
hold and apply ownership) and **Release** buttons; processing jobs have **Unknown**
(retain the hold). Queued and completed jobs have no manual decision buttons. Job UUIDs
still link to the full investigation page.

Row actions open a Tabler confirmation modal with the selected record's context and
require the existing independent-verification checkbox. Backend permissions, CSRF and
status checks still apply, and actions retain the current pagination page. Deposit
approval requires verified receipt of funds; job decisions require a verified registry
outcome and confirmation that the original worker is no longer running.

Run `php8.5 tests/admin_tables.php` with the documented `TEST_MYSQL_*` environment and
`node tests/admin_actions.js` to exercise row eligibility, confirmations, wallet effects,
pagination and modal state reset.

### Managing registries, TLDs and permissions

**Administration → Registries** focuses on the paginated registry table. Header buttons
open Tabler modals to **Add a registry** (no existing-UUID field) or **Add TLD**. Each
registry row links to **Edit registry**, **TLDs** and **TLD permissions**.

The add and edit registry forms use EPP host/port, username/password and a Debug radio instead of a raw JSON textarea. The edit page loads stored values into the fields, including the password and complete SSL PEM text for administrators, and includes a state toggle plus a separate
reseller access card accepting any reseller UUID. Its paginated permission table contains
only that registry's records, with permit/revoke toggles.

SSL has separate CA certificate, client certificate and private-key textareas plus a key-passphrase field. Paste complete PEM contents; blank PEM fields are saved as JSON `null`, and multiline PEMs are serialized with escaped `\n`. Passwords/passphrases retain their exact spaces. Debug defaults off (`verify_peer=true`, `verify_peer_name=true`, `allow_self_signed=false`); on uses the inverse settings.

On **Update registry** only, enabling Debug with all three SSL PEM fields blank reveals **Generate SSL**. It uses the existing PHP OpenSSL extension to create a 2048-bit RSA key and a SHA-256 self-signed certificate valid for 365 days. If a key passphrase is entered, the generated private key uses it. The pair fills the client certificate/private-key fields only; CA contents are untouched. Click **Save registry** afterward to store the configuration through the normal encrypted save. Generation alone makes no database or filesystem writes. The administrator-only POST action requires CSRF and returns a non-cacheable response; changes typed while generation is running are preserved instead of overwritten. No additional Composer package is needed.

Advanced fields default to prefix `api`, timeout 30 seconds, TLS 1.3 (TLS 1.2 is also selectable), and the object/extension URI lists in `deploy/registry.example.json`. URI lists accept commas or new lines. Blank bind disables binding; an IPv4 address is stored as `IP:0` and IPv6 as `[IP]:0`, replacing a supplied source port with 0. Editing preserves existing settings not represented in the form, and absent URI overrides remain absent so profile defaults still apply. JSON is assembled and validated on the server before the existing encrypted save operation; no schema or API/CLI configuration format changes are required. Registry edit responses are marked private/non-cacheable.

The TLD page lists that registry's suffixes with colored enable/disable buttons, an Add
TLD modal and the existing guarded unused-TLD removal controls. The TLD permissions page
has a **Permit a TLD** modal that selects only resellers already assigned to the registry, a scoped paginated table, colored enable/disable buttons and
permission-removal controls. Grant the reseller access first on **Edit registry → Reseller access**. An empty selector links there, and missing registry/TLD prerequisites return actionable validation messages rather than generic database conflicts. TLD assignment never creates or re-enables registry-level access. Toggles retain the current page. Registry UUIDs come from
the URL on these pages and cannot be redirected by submitted form values.

The standalone TLDs navigation/page is removed; `/admin/tlds` redirects to Registries.
Legacy POST actions at that URL remain accepted for compatibility. Runtime permission
checks and removal safeguards remain unchanged. Run `php8.5 tests/registries.php` with
the documented `TEST_MYSQL_*` environment for the registry-management regression suite.

### Managing resellers

**Administration → Resellers** focuses on the account table (50 accounts per page).
Select a reseller's username to manage it. **Add a reseller** is a button alongside the
page title and opens a Tabler modal with the existing account-creation fields.

Each reseller page has account details followed by three responsive cards for status,
role and password reset. Token/session revocation is also available in the credentials
card. These forms use the account UUID from the URL; no UUID entry is needed, and a
submitted UUID cannot redirect an action to another account. Existing administrator,
CSRF, self-demotion/self-suspension and session-revocation protections still apply.

### Install or upgrade

For the standard demo layout, use `deploy/upgrade.sh` as described in the [upgrade guide](install.md#upgrade-an-installer-created-demo).
The automatic `deploy/install.sh` setup already installs the panel with a dedicated
`namingo-panel` PHP-FPM pool. The steps below are the manual installation/upgrade
alternative; keep the generated dedicated pool and Caddy configuration when upgrading.

1. Stop submissions/workers during the database upgrade and back up the database.
   Run `composer install --no-dev --classmap-authoritative`, then `php8.5 bin/manage.php migrate`.
   Composer installs the panel dependencies and copies just the required Tabler CSS/JS
   into `panel/public/assets`. To recopy them later, run `composer panel-assets`.
2. Migration 003 adds `resellers.role` (default 1), `registry_tlds`, `reseller_tlds`
   and `auth_login_limits` **in the main database**. Existing explicitly priced zones
   are imported and granted to existing registry members to preserve their known
   access. Review these grants; add and permit any unpriced zones before resuming.
   There are no automatic administrator accounts.
3. Create/promote the first administrator from the CLI:

   ```bash
   php8.5 bin/manage.php user:create administrator EUR
   php8.5 bin/manage.php user:role ADMIN_RESELLER_UUID 0
   ```

   Sign in with that account's existing API username/password. New accounts created
   in the panel are resellers until explicitly promoted. Administrators still need
   normal registry/TLD grants for their own availability checks.
4. Configure `PANEL_ORIGIN` (the exact public HTTPS origin), `PANEL_API_URL` (the API
   root URL), optionally `PANEL_API_CA`, and `PANEL_SESSION_DIR` in the same `.env`.
   API HTTPS certificate verification stays enabled. Plain HTTP is permitted for a
   loopback API connection only. Set `PANEL_IDLE_SECONDS` as desired (default 1800).
5. Install PHP 8.5 FPM and configure a separate panel hostname with **only
   `panel/public` as the document root**, for example `deploy/Caddyfile.panel`.
   Never expose the repository root, `.env`, `vendor`, or session directory.
   Allow the PHP-FPM user to read the application/.env and create its private session
   files; for the installation paths and accounts above:

   ```bash
   sudo usermod -aG namingo-api www-data
   sudo install -d -o www-data -g www-data -m 0700 /var/lib/namingo-api/panel-sessions
   sudo systemctl restart php8.5-fpm
   ```

   Caddy handles public TLS and sets FastCGI `HTTPS=on`. With another trusted TLS
   proxy, set the equivalent server parameter; the panel does not trust arbitrary
   `X-Forwarded-Proto` headers. Cookies are host-only. Multiple panel nodes need a
   shared private PHP session store. Keep the session directory outside the web root.
6. Start the API workers and web panel. Add registry/TLD permissions and explicit
   prices as needed. Test an availability check with an actual reseller account.

For a local HTTP smoke test only, use `APP_ENV=local`, a loopback `PANEL_ORIGIN`,
its matching port, and a private writable `PANEL_SESSION_DIR`:

```bash
php8.5 -S 127.0.0.1:8080 -t panel/public panel/public/index.php
```

Serve the generated static assets through your web server in production; the PHP
built-in server is only for local testing.

### TLD administration and enforcement

Registry access alone no longer authorizes every suffix. Domains must match an
enabled `registry_tlds` row and an explicit enabled reseller grant. The longest
configured suffix wins, including disabled/revoked rows; revoking `co.uk` cannot be
bypassed through a broader `uk` grant. Checks accept 1–50 domain names. Both enqueue
and the worker recheck TLD access; the worker also rechecks account/registry access
before connecting. Other object commands retain the existing ownership isolation.

The equivalent CLI commands are:

```bash
php8.5 bin/manage.php tld:add REGISTRY_UUID com
php8.5 bin/manage.php registry:grant RESELLER_UUID REGISTRY_UUID
php8.5 bin/manage.php tld:grant RESELLER_UUID REGISTRY_UUID com
php8.5 bin/manage.php tld:revoke RESELLER_UUID REGISTRY_UUID com
php8.5 bin/manage.php tld:status REGISTRY_UUID com disabled
# Run daily to remove stale rate-limit buckets and expired authentication tokens.
php8.5 bin/manage.php auth:prune
```

TLD permissions and prices are independent: allowing a TLD does not create a price,
and setting a price does not permit that TLD. New TLDs need both where applicable.
Contact/host operations are always free; old prices are ignored and new prices are not supported.

Run the panel suite after Composer installation against a disposable database server:

```bash
TEST_MYSQL_DSN='mysql:host=127.0.0.1;port=3306' \
TEST_MYSQL_USER=root TEST_MYSQL_PASSWORD=secret php tests/panel.php
```

It creates/removes its own randomly named database and uses a mocked HTTP API for
availability. It tests real authentication, HTML views, administrator authorization,
CSRF/origin checks, role changes, session/token revocation, scoped prices and objects,
TLD revocation before EPP execution, and upgrading a v2 database. No live registry
commands are sent. Upstream Foundry attribution is in `panel/UPSTREAM.md` and its MIT
notice is preserved in `panel/LICENSE-FOUNDRY`.

## Contacts and domains

Both menus have **Contacts** and **Domains**. The reseller workspace lists only the signed-in account's records, even when an administrator uses it. Administration lists all owners. Existing ownership-import controls remain available separately.

Contacts use a paginated table (50 contacts per page). **Add contact** beside the title opens the same scrollable Tabler modal used elsewhere. Administrators choose the owning reseller; resellers cannot change ownership. Select one or more registries and complete the contact fields. **Contact Type** offers **Internationalized** and **Localized**, which submit `int` and `loc` respectively. The expandable registry-specific section offers one **VAT Number** and one **National Identification Number**. Their values populate the corresponding registry parameters. Country supplies the identification country and sets the Finnish flag for Finland. Last Name supplies the registry surname. The form preserves previously saved third address lines, fax numbers, and older extra parameters it does not display.

Contact create/edit forms in both workspaces, Manage reseller and billing-profile editing use a shared Tabler country dropdown populated by `league/iso3166`. Country names are sorted alphabetically and the submitted values remain ISO alpha-2 codes. Saved countries are preselected; optional account country fields remain optional. A saved code absent from the library stays selectable to prevent unrelated edits clearing legacy values. Run `php tests/countries.php` for dropdown edge cases. Standard Composer install/upgrade installs the locked dependency; no migration is needed.

The local contact stores registry names and their actual contact IDs in a JSON mapping. Registry-generated IDs, including LT handles, are recorded from confirmed create responses. Contact details, additional values, authorization codes, registry error text and frozen requests are encrypted with the application master key. Existing API/CLI-owned contacts are discovered from verified ownership records when the list is opened; use **Sync** to populate their details. Contacts are not guessed to be the same person merely because handles or names match across registries.

**DNS.PT manual contact verification**

In registrar mode, customers may submit a PT contact draft, but cannot declare
their own contact data verified. An administrator opens that draft under
**Administration → Contacts**, checks the exact identity, contact data, email
and telephone using a DNS.PT-accepted procedure, and enters the actual UTC date
and an external evidence reference in **DNS.PT manual verification**. Saving
queues the existing PT EPP contact create/update with `validated=true` and the
verification timestamp. The approver and evidence reference are retained with
the encrypted, immutable job; no documents should be pasted into the form.

A new contact operation needs a new explicit approval in registrar mode; ordinary
email verification is not sufficient. Approval is valid for at most three years
and the worker checks the date again before dispatch. Existing registered
contacts can be reused for domain registration subject to DNS.PT's registry-side
checks. For contact updates, the current registry VAT must match the submitted
VAT because the PT EPP update cannot change that value. Sync if necessary.
Ordinary registrar transfers remain unchanged; automated SMS and ownership
transfer tooling are not included. Test the procedure in DNS.PT OT&E.

In reseller mode, resellers remain responsible for their own full verification
and can supply `validated=true` and a current UTC `validatedDate` themselves.
No new migration or configuration is needed.

**Update** opens the same form prefilled. Saving submits native contact updates to selected existing links and creates the contact at selected new registries. Unselected links remain unchanged. Known registry IDs are taken from the stored mapping and cannot be retargeted by additional parameters. A stale form must be reloaded before saving over newer data.

The **Sync contact** card at the bottom lists every linked registry, its contact ID and the latest result/EPP code. **Sync from registry** submits `contact.info` and refreshes the editable local fields from that response; other registries change only when you subsequently save. Each row also offers the API's dedicated authorization-code update rather than pretending a normal contact update changes the auth code.

**Delete** on the list requests deletion at every linked registry. There is no local guess about domain associations: registry rejections such as EPP 2305 remain visible, and failed links are retained. Confirmed successful links are removed, and the local contact disappears only after its last link is removed. A definitively rejected create draft with no registry contact can be removed locally.

Actions use the existing durable job ledger, native profile validation, registry grants and object ownership, then the normal dispatcher/workers execute EPP. Admin actions use the contact owner's access rather than granting that owner administrator permissions. Contact operations remain free. Registry errors and unsupported profile errors are displayed per link with job details where available. Queued/processing results refresh automatically, but polling never discards unsaved form edits. Unknown/pending writes must be reconciled before replacement; an interrupted prepared submission can be resumed with its original stored payload/key. FPM contact submissions have a persistent per-actor limit using `API_RATE_LIMIT_PER_MINUTE`.

Apply migration **006_contacts** before enabling the updated panel (the standard upgrade script handles it):

```bash
composer install --no-dev --classmap-authoritative
php8.5 bin/manage.php migrate
```

The migration adds one `panel_contacts` table without changing existing ownership or EPP job tables. Fresh installs include it in `database/schema.sql`. It does not contact any registries or invent contact data during migration.

Run `php8.5 tests/contacts.php` with the same disposable-database `TEST_MYSQL_*` settings as the other suites. It covers authorization, encrypted data/JSON mappings, extra parameters, registry-generated IDs, updates, sync, partial deletion, outstanding-job recovery, discovery, pagination and migration. `node tests/contacts.js` checks polling and unsaved changes; `php8.5 tests/panel_router.php` verifies that the new asset is also served by the documented development router. Registry responses are simulated; no live EPP commands are sent by these tests.


## Domain management

Both menus now open a paginated domain table: `/domains` contains the signed-in account's domains, while `/admin/domains` allows administrators to manage every reseller's domains. Administrators using the reseller menu still see only their own account. Ownership, registry/TLD grants and wholesale billing remain enforced by the existing API ledger, including when an administrator acts for a reseller.

The domain tables show registered/expiry dates from the latest cached successful domain-info result and local state alongside all registry statuses. Unsynced values show a dash; listing does not submit live EPP queries. The Registry column and Operation results panel are shown only in administration; domain pages link to Jobs in reseller mode and Activity in registrar mode.

**Create domain** opens a header modal. Enter one name or up to 50 ASCII/punycode names separated by spaces, commas or lines. Each name is routed by its longest permitted TLD using the same rules as availability checks; unsupported or ambiguous routes produce individual errors. The selected years, registry contact IDs, five nameservers, up to two DS records, and optional registry-specific fields apply to every bulk member. Choose custom nameservers to use an existing nameserver set (nsid) when registrar defaults are offered. Contact roles are optional in the form; the target registry's policy and native serializer decide which are required. Registration generates a separate authorization code for each domain. Supplying DS records selects `domain.create_dnssec`, which uses normal registration pricing.

Open a domain to view synced creation/expiry/update dates, statuses and contact/nameserver data. Separate cards submit the existing API commands for contact/registrant changes, nameserver replacement, DNSSEC add/remove/replace, authorization code changes, statuses, renewal and deletion. Registrant changes use `domain.update_contact` with `contacttype=registrant`. A transfer/restore card accepts the native parameters for transfer follow-ups, restore and restore reports. Jobs and their native EPP codes/messages remain available; a successful HTTP submission is not proof of registry success.

Renewal years are calculated from the synced expiry date: only whole-year additions that fit within ten calendar years from now are offered (with PT still limited to its implicit one-year term). The full date matters, not just the expiry year. At the limit the renewal form is unavailable; an unknown expiry requires Sync domain. New panel submissions enforce the same check before creating a job. Registry-side renewal rules remain authoritative for API requests and stale snapshots; no extra live EPP calls are added.

Additional registry parameters accept a JSON object, using the same field names/types as the API (for example EE documents, IS card fields or an owned FRED `nsid`). The domain name and the structured form fields take precedence. See `GET /v1/commands`, the API guide and `src/ProfileParams.php` for profile contracts.

Nameserver adapters follow the pinned Tembo version:
- EE/EU/FI/GE/HR/IT/LT/LV receive `nss` host attributes, including optional IPv4/IPv6 glue.
- Host-object profiles check each host and create an available host before submitting the domain command. Bulk members wait on the same host reservation and reuse the completed host, even if all availability checks initially reported it available. An existing public host is referenced without importing ownership. Their host-create serializer accepts one glue address per host; supplying both is rejected instead of dropping one.
- FRED creates a two-host NSSET first, unless an existing owned `nsid` is supplied. Its pinned `domainUpdateNS` implementation does not change NSSET associations, so the panel reports this limitation explicitly.
- The library/registry may reject unavailable commands, unsupported terms or glue for an unregistered parent domain. Those errors are retained. A domain with more than five returned nameservers must be edited through the API to preserve its complete set.

One new table, `panel_domain_operations`, stores encrypted immutable command plans, auth codes and results. Saved host/domain sequences continue on the API service's five-second timer even when the browser closes. Stable per-step idempotency keys recover jobs after a crash between ledger commit and local bookkeeping. Outstanding/unknown operations block fresh requests for that domain, except follow-ups explicitly permitted by the API lifecycle rules (including restore reports, permitted sync, and transfer query/cancel). Uncertain outcomes need registrar reconciliation. Each step has its own outcome: later failures do not roll back successful earlier steps. The browser polls for results, retries transient read failures, and preserves unsaved forms. Reseller domain pages also show a concise error summary for rejected requests or steps that never created a job, since these cannot appear on Jobs.

Apply migration **007_panel_domains**, rebuild Composer's authoritative classmap, and restart both services before using the new pages:

```bash
cd /opt/namingo-reseller-api
sudo env COMPOSER_ALLOW_SUPERUSER=1 composer install --no-dev --classmap-authoritative
sudo -u namingo-api php8.5 bin/manage.php migrate
sudo systemctl restart namingo-reseller-api php8.5-fpm
```

Use the normal upgrade script for installer-created installations; it handles dependency generation, schema permissions, migration and service restart. Manual migrations need the documented temporary schema privileges. Migration `database/007_panel_domains.sql` is also supplied separately and is safe to reapply.

Regression checks (use a disposable database with the documented `TEST_MYSQL_*` settings):
```bash
php8.5 tests/domain_params.php
php8.5 tests/domains.php
node tests/domains.js
php8.5 tests/panel_router.php
```

These fixtures simulate registry replies; live registry behavior must be checked in the registrar's test environments.

## Transfers

`/transfers` lists the account's incoming and outgoing transfers, including requests made through the API. `/admin/transfers` lists transfers for all resellers and lets an administrator choose the gaining reseller for a bulk request. Both pages use the domain/contact table layout and pagination.

Use **Request transfer** beside the header. Enter up to 50 ASCII/punycode domains, one per line, as `domain,authorization-code`. Only the first comma separates the fields, so a code can contain commas. A code can be omitted for profiles that support code-free transfers (currently LT); other profiles return a per-domain validation error. The years and optional registry-specific fields apply to the batch. TLD permissions select the registry, and the existing API ledger validates ownership, holds funds, processes the job and settles its configured price. Codes and native request data stay encrypted in the existing saved plans/jobs and are not shown in the transfer list.

Pending incoming transfers offer **Refresh** and **Cancel**. Pending outgoing transfers offer **Refresh**, **Approve** and **Reject**. A confirmation modal offers the registry-specific fields and the authorization code for IT transfers. Decisions are checked against the transfer's direction, account and latest operation; queued, uncertain and terminal decisions do not offer another write. LT exposes requests only. Results retain links to the underlying jobs, and bulk failures are shown separately for each domain.

The reseller Jobs page defaults to **Your requests**, with a **Source** filter for **Background checks** or **All jobs**. The dashboard also excludes these scheduled checks. Admin history retains every job with a Source label, and individual automatic job details explain that they are read-only queries. Registry errors stay recorded as rejected rather than being converted to successful transfers. A negative transfer query can mean there is no transfer to query, but authentication, connectivity or registry-policy errors must still be investigated in the job response. No EPP code means this list alone cannot establish the registry's reason. Existing history is retained and can be retrieved through the filter or API.

The API service discovers external outgoing requests by scheduling read-only `domain.transfer` queries for idle, active managed domains, up to eight every five seconds. Each domain is checked at most once per `API_TRANSFER_CHECK_SECONDS` (default 900; minimum 60). Checks require active account/registry/TLD access and a profile that can query transfers. Profiles needing extra query parameters must be queried through their native API or panel form. This does not consume the registry's shared poll queue. Registry `acID`, `reID`, domain and request date identify outgoing transfers; discovery cannot list domains outside the local ownership inventory or requests the registry does not expose. Confirmed transfers out release local ownership. New request dates create separate history entries.

Run the normal `php bin/manage.php migrate` upgrade before restarting the services. The `domain_transfers` index stores identifiers and statuses, without authorization codes. Migration imports existing transfer-job history without sending EPP commands or changing ownership. Run `php tests/transfers.php` with the same disposable MySQL test setup as the domain workflow tests.

## Invoices and company billing

**Billing → Invoices** lists the signed-in account’s invoices and receipts. Each
document has a detailed view and a private PDF download. **Billing →
Administration → Invoices** lists documents across accounts and shows email
delivery and retry controls.

In reseller mode, save registered company details at **Account → Edit billing
details**. An administrator sets the VAT treatment. Changes to legal identity,
country or VAT ID require a new company tax review. The monthly run uses the
completed UTC calendar month.

In registrar mode, choose **Individual** or **Company** on the same billing page.
Individuals enter their legal name, billing address, country and email. Companies
use the existing administrator-approved VAT treatment. With invoicing enabled,
the application captures the applicable billing details and tax rule at purchase.
Checkout shows net, VAT and the existing VAT-inclusive price. The purchase run
issues a document for each settled service charge. Wallet top-ups and rejected or
unsettled registry operations do not generate purchase documents.

For individual purchases, Namingo looks up the standard VAT rate for the EU
member state in the billing address using [Ibericode VAT](https://github.com/ibericode/vat).
The panel and API cache the public rates in their existing private session and
runtime directories. A cache refresh is attempted on demand after 12 hours. The
library can use a previously cached rate if the feed is temporarily unavailable.

Use `INVOICE_B2C_TAX_RULES` for overrides and countries without an automatic rate.
Set it to a JSON object keyed by the two-letter billing country. An explicit
quoted decimal `rate` takes precedence for any country. A zero rate requires a
tax basis `note`. Set `document` to `invoice` (the default) or `receipt`. An EU
country rule can set the document without overriding the standard rate.
Countries outside the automatic lookup require an explicit rate before
individual purchases can proceed.

```dotenv
INVOICE_B2C_TAX_RULES='{"BG":{"document":"receipt"},"GB":{"rate":"20.00"}}'
```

These are country-level defaults based on the customer-declared billing address.
The operator configures any exceptions, such as reduced rates or special territories.
Any required customer-location evidence, fiscal receipt integration or statutory
reporting belongs to the operator's tax workflow. Rules on the place of taxation
and invoice requirements vary.
[Place of taxation](https://taxation-customs.ec.europa.eu/taxation/vat/vat-directive/place-taxation_en)
and [VAT invoicing](https://taxation-customs.ec.europa.eu/taxation/vat/vat-businesses/invoicing_en).

See [invoice setup and operations](install.md#monthly-invoicing) for the
`INVOICING_ENABLED` flag, cron, SMTP and encrypted storage settings.

## DNS hosting

With a supported `DNS_PROVIDER` set in `.env`, **DNS** lets each account provision
zones for active domains it owns in the panel and edit their managed records.
Use Cardo's provider name, such as `Bind`, `PowerDNS`, or `Cloudflare`, and supply
the corresponding `DNS_<PROVIDER>_*` credentials from `.env.example`. A blank
provider disables hosting. In private deployments, use a DNS provider account or
project dedicated to this panel. Some provider adapters return an existing zone
at creation, so keep zones managed outside the reseller panel in a separate account
or project. Review the provider after a failed or uncertain DNS change.

Set `DNS_NAMESERVERS` to the comma-separated registrar nameserver set.
In registrar mode, customer and administrator registration forms preselect the
configured nameservers and offer custom nameservers and glue. The selector uses
`DNS_NAMESERVERS` even when DNS hosting is disabled. With a supported `DNS_PROVIDER`, both modes
offer these defaults and request a Cardo zone after successful panel registration.
Custom nameservers skip zone creation. If provisioning fails, check the provider
and retry from DNS without registering the domain again. A DNS tab appears when a
domain's synced delegation matches that set. Use **Sync domain** to update the check. The zone editor publishes records through Cardo DNS, and the
domain's existing nameserver controls manage registrar delegation. Provider-generated
and externally maintained records are managed at the provider. Available record
operations and nameserver provisioning depend on the provider.

The normal installer and upgrader install the PHP 8.5 GMP extension required by
Cardo. The upgrader appends missing DNS environment defaults after backing up the
installation and preserves existing values. Migration `011_dns_hosting` creates
the zone and record tables when the normal schema migration runs.

### Registration contact verification

In reseller mode, [enable registrant services](install.md#registrant-services-in-reseller-mode) first.
The public `/validation?token=...` link opens the existing confirmation form.
Confirmation requires a POST and records verification for the current contact.
Use Registrar's existing ONE validation job and configure
`ONE_VALIDATION_URL` with the full HTTPS URL of this panel's `/validation` page.
Customers and administrators can open **Registration contact verification**
from a domain's overview to see its status, deadline and verification date.
Customers can only see the status of their own domains.

The public `/validation` page also explains the email verification procedure
when opened without a link.

Migration `022_registrant_verification` enables opt-in email verification for
ccTLDs. Enable an exact registered suffix such as `de` or
`co.uk` on its registry using ONE's existing CLI:

```sh
php bin/manage.php tld:verify-contacts REGISTRY_UUID de enabled
```

The current ONE registration feed supplies the contact and registration date.
The matching Registrar update requires `SELECT` on
`namingo_api.one_validation_scope` for its automation account. It issues and
tracks the same email challenges for opted-in ccTLDs. Existing gTLD
suspension and restoration rules continue to apply to their own scope.
ccTLDs use email verification and reminders. Review each registry's
requirements for additional checks, deadlines, and enforcement.

### Trademark Claims

For a registry in its Trademark Claims phase, set `TMCH_USERNAME` and
`TMCH_PASSWORD` for the API worker. Set `TMCH_TEST=1` for the CNIS test service.
Include `urn:ietf:params:xml:ns:launch-1.0` in the registry's configured EPP login
extensions, alongside its other extensions. In **Registries → TLDs**, choose
**Enable TMCH Claims** for each applicable suffix. Disable it when the
registry's Claims phase ends.

ONE checks available names in those suffixes for a trademark match. If the
registry returns a lookup key, a single-domain check retrieves the XML notice
from CNIS. Registrar checkout shows the notice and records the customer's
acceptance before payment. ONE sends the notice ID and expiry supplied by
CNIS, together with the recorded UTC acceptance date.

For a delegated registration, run a single-domain availability check, open its
Trademark Claims notice, and present it to the registrant. Enter the check
reference and actual UTC acceptance time under **Trademark Claims acceptance**
when creating the domain. Bulk checks can indicate a match. Run a separate
single-domain check to retrieve its notice. `/tmch` explains the process.

Tembo's Claims create command does not include DNSSEC records. For a matched
name, add DS records after registration. Verify the registry's launch extension,
CNIS credentials and notice display in OT&E before enabling production Claims.

### ICANN MoSAPI Monitor

Apply migration `024_mosapi_sessions`. In registrar mode, set the following in
the panel's `.env` file and open **System → MoSAPI Monitor**. The page is
available to administrators.

```dotenv
MOSAPI_ENABLED=1
MOSAPI_IANA_ID=123
MOSAPI_USERNAME=
MOSAPI_PASSWORD=
MOSAPI_SOURCE_IP=
MOSAPI_TIMEOUT=10
MOSAPI_CACHE_TTL=290
MOSAPI_SHOW_DOMAINS=0
```

Enter your IANA registrar ID and ICANN MoSAPI credentials. The monitor uses
MoSAPI v2 at `https://mosapi.icann.org/rr/<IANA ID>`. Ensure the panel's outbound
IP is permitted by ICANN. If the host has multiple outbound interfaces, set
`MOSAPI_SOURCE_IP` to the local IPv4 or IPv6 address to bind to.

`MOSAPI_TIMEOUT` is the timeout per upstream request in seconds (1 to 15).
Reports are cached in the administrator's session for `MOSAPI_CACHE_TTL` seconds
(0 disables caching). **Refresh now** fetches a fresh report. Set
`MOSAPI_SHOW_DOMAINS=1` to include the domains returned with METRICA reports.
The monitor reports ICANN data when the page is opened or refreshed.
Panel workers connected to the same ONE database share an encrypted ICANN
session and coordinate login attempts per registrar ID. Refreshing a report
reuses the upstream session until ICANN expires or rejects it.

Run `php tests/mosapi.php` with PDO SQLite enabled to exercise report refreshes,
shared sessions, and login rate limiting with mocked ICANN responses.
