# Namingo Reseller

A self-hosted domain reseller platform that enables ICANN-accredited registrars and other domain registrars to launch and manage their own reseller channels.

[![StandWithUkraine](https://raw.githubusercontent.com/vshymanskyy/StandWithUkraine/main/badges/StandWithUkraine.svg)](https://github.com/vshymanskyy/StandWithUkraine/blob/main/docs/README.md)

[![SWUbanner](https://raw.githubusercontent.com/vshymanskyy/StandWithUkraine/main/banner2-direct.svg)](https://github.com/vshymanskyy/StandWithUkraine/blob/main/docs/README.md)

## Introduction

**Namingo Reseller** is a self-hosted domain reseller management platform built for ICANN-accredited and other domain registrars. It helps you expand your distribution network, manage reseller accounts, automate domain provisioning, and control pricing and transactions through an integrated web panel and API.

## Features

- **Reseller Management**: Manages reseller accounts, registry access, TLD permissions, account balances, and administrative roles.

- **Domain Lifecycle Management**: Supports domain registrations, renewals, transfers, deletions, restorations, contact management, nameservers, and DNSSEC, including bulk operations.

- **Multi-Registry EPP Connectivity**: Connects to multiple gTLD and ccTLD registries through [Namingo EPP Client](https://github.com/getnamingo/epp-client), with support for registry-specific extensions.

- **Flexible Pricing**: Configures registration, renewal, transfer, and restoration prices per registry, TLD, registration period, and reseller.

- **Premium Domain Support**: Provides automated premium domain detection, fee quotations, and configurable markups through supported EPP Fee Extensions.

- **Wallet & Payment Management**: Supports prepaid reseller balances, transaction holds, automated settlement, manual deposits, and Stripe payments.

- **Automated Invoicing**: Generates monthly invoices and purchase documents, with PDF downloads, company billing profiles, VAT management, and email delivery.

- **REST API**: Provides authenticated access to domain provisioning, account management, pricing, and transactions for third-party integrations.

- **Billing Platform Integrations**: Includes registrar integrations for [WHMCS](plugins/whmcs/README.md) and [FOSSBilling](plugins/fossbilling/README.md), alongside a standalone [PHP API client](plugins/php-client/README.md).

- **Automated Renewals**: Provides domain expiration monitoring, renewal reminders, and automatic domain renewals.

- **DNS Management**: Supports integrated DNS hosting and record management through multiple DNS providers using Cardo.

- **Trademark Clearinghouse (TMCH) Integration**: Implements TMCH Claims verification and Claims-based domain registration.

- **Registrar Compliance Integration**: Integrates with Namingo Registrar for RDAP, WHOIS, registration data escrow, RDRP, ERRP, and registrant contact verification workflows.

- **Registrant Contact Relay**: Provides a public contact form for communicating with domain registrants without exposing their personal information.

- **Support Ticket System**: Includes integrated customer support with ticket categories, priorities, assignments, and email notifications.

- **Account Security**: Supports authenticator apps, passkeys, recovery codes, dedicated API credentials, rate limiting, and encrypted registry credentials.

- **Transaction Integrity**: Implements idempotent API operations, durable job processing, audit records, and reconciliation of uncertain registry transactions.

- **Registrar Mode (Namingo One)**: Supports direct-to-customer domain sales through an integrated public storefront, domain search, shopping cart, and customer control panel.

- **ICANN MoSAPI Monitoring**: Provides integrated access to ICANN MoSAPI monitoring in registrar mode.

## Documentation

- [Installation and upgrades](docs/install.md) — server setup, registry configuration, pricing, migrations, backups and recovery.
- [API reference and operations](docs/api.md) — authentication, commands, examples, self-service endpoints, deposits, ownership and job lifecycle.
- [Reseller and administration panel](docs/panel.md) — panel setup, reseller accounts, registries/TLDs, prices, deposits and jobs.

### Installation

**Minimum requirement:** a VPS running Ubuntu 26.04 or Debian 13, with at least 1 CPU core, 2 GB RAM, and 10 GB hard drive space.

The recommended way to install Namingo Reseller is with the automated installer:

```bash
bash <(wget -qO- https://namingo.org/reseller-install.sh)
```

For additional help, see the [installation guide](docs/install.md).

### Upgrade

Upgrade Namingo Reseller to the latest release:

```bash
bash <(wget -qO- https://namingo.org/reseller-upgrade.sh)
```

## Support

Need help, found a bug, or have an idea for Namingo Reseller?

- **Email:** [help@namingo.org](mailto:help@namingo.org)
- **Discord:** Join the community on [Discord](https://discord.gg/97R9VCrWgc)
- **GitHub Issues:** Report bugs or request features in [GitHub Issues](https://github.com/getnamingo/reseller/issues)

Questions, feedback, and contributions are always welcome.

## Support This Project

If you find Namingo Reseller useful, consider donating:

- [Donate via Stripe](https://donate.stripe.com/7sI2aI4jV3Offn28ww)
- BTC: `bc1q9jhxjlnzv0x4wzxfp8xzc6w289ewggtds54uqa`
- ETH: `0x330c1b148368EE4B8756B176f1766d52132f0Ea8`

## License

Namingo Reseller is source-available under the
[PolyForm Noncommercial License 1.0.0](LICENSE) (`PolyForm-Noncommercial-1.0.0`).

Noncommercial use, modification, and redistribution are permitted only as
provided by that license. **Commercial use requires separate prior written
authorization from Terbora Ltd.**, including use in a commercial registrar,
reseller, or hosting business. Permission may be granted free of charge or
under paid terms.

See [Commercial licensing](COMMERCIAL-LICENSE.md) for permission requests,
or contact **hello@terbora.com**. See [NOTICE](NOTICE) for copyright notices.
The independently usable PHP adapters and client code under [`plugins/`](plugins/)
are licensed separately under the [Apache License 2.0](LICENSE-APACHE-2.0).
**Apache 2.0 does not apply to the reseller core, API, panel, or root tests.**
Use of the plugins does not grant rights to use the core commercially.

Third-party dependencies remain under their respective licenses.