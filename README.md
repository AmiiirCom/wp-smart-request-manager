# Smart Request Manager

![WordPress](https://img.shields.io/badge/WordPress-6.6%2B-21759b?logo=wordpress&logoColor=white)
![PHP](https://img.shields.io/badge/PHP-8.1%2B-777bb4?logo=php&logoColor=white)
![License](https://img.shields.io/badge/License-GPL--2.0--or--later-blue.svg)
![Release](https://img.shields.io/github/v/release/AmiiirCom/wp-smart-request-manager?label=Release)

**Smart Request Manager** is a lightweight, zero-dependency WordPress plugin for discovering, tracing, analyzing, and controlling **outbound external HTTP requests** with minimal runtime overhead and zero autoloaded database options.

It identifies the exact originating component (plugin, must-use plugin, theme, drop-in, snippet, or core subsystem), captures the trigger and hook chain, detects performance bottlenecks (timeouts, slow responses, N+1 bursts), and lets administrators allow, cap timeouts, or block endpoints safely by execution context.

---

## Features

- **External-Only Interception:** Automatically ignores internal loopback requests, same-site hosts (`home_url` / `site_url` / `www` equivalents), `localhost`, private/reserved IPv4 & IPv6 ranges, single-label intranet hosts, and the plugin's own GitHub update traffic.
- **Root-Cause Origin Tracking:** Captures the owning component, file and line number, Composer/vendor library, direct caller, initiator, trigger (`admin` screen, `AJAX`, `wc-ajax`, `REST` route, `Cron` hook, frontend path), active hook chain, and expandable stack trace—only on newly discovered or explicitly refreshed endpoints.
- **Performance & Reliability Telemetry:** Tracks hit counts, blocked counts, error counts, average/max latency, response byte size, blocking vs. non-blocking flag, requested timeout, repeated calls per page load (N+1 detection), and exact cURL/HTTP error codes.
- **Granular Rule Controls:** Match exact paths, prefix wildcards (`/api/v1/*`), or whole domains (`*`). Apply **Allow**, **Block**, or **Timeout Cap** (never increases already-shorter timeouts) scoped to `All`, `Admin`, `Frontend`, `Cron`, or `REST`.
- **Temporary Global Bypass:** Pause all blocking and timeout caps for 30 or 60 minutes with an admin bar indicator for safe troubleshooting.
- **Zero-Autoload Architecture:** Stores records in a dedicated indexed custom table (`{prefix}srm_requests`) and keeps the compact runtime rule index and settings strictly non-autoloaded (`autoload = false`).
- **Privacy & Secret Redaction:** Redacts sensitive query parameter values in sample URLs and records only top-level POST body key names/byte sizes—never raw secret values.
- **Native WordPress Screen Options:** Each administrator can toggle visible columns, rows per page (5–200), UI sections, and compact row density natively via WordPress Screen Options.
- **Signed Remote Rules Database:** Fetches endpoint classifications and cURL/HTTP error diagnostics from the `rules-data` branch using `ETag` conditional requests, validated against schema rules and **SHA-256 + Ed25519** signatures, with a bundled offline fallback (`data/rules.json`).
- **Signed Built-In GitHub Updates:** Integrates directly with WordPress's native plugin upgrader via GitHub Releases (`update.json`), enforcing an HTTPS GitHub host allowlist, **SHA-256 + Ed25519** package verification before extraction, PHP/WP compatibility checks, and downgrade protection.
- **One-Click Contribution Helper:** Copies a redacted JSON rule template for any unclassified endpoint to easily expand the rules database.

---

## Requirements

- **WordPress:** `6.6` or higher
- **PHP:** `8.1` or higher
- **PHP Extensions:** `sodium` (required for Ed25519 signature verification of remote updates and rules), `json`

---

## Installation

### From GitHub Releases (Recommended)
1. Download the latest `smart-request-manager.zip` from the [Releases](https://github.com/AmiiirCom/wp-smart-request-manager/releases) page.
2. In WordPress admin, navigate to **Plugins → Add New Plugin → Upload Plugin**.
3. Upload `smart-request-manager.zip`, install, and activate it.
4. Go to **Settings → Smart Request Manager** (`options-general.php?page=srm-manager`).

### Manual Installation
Extract the release archive so the plugin directory is exactly:

```text
wp-content/plugins/smart-request-manager/
```

> **Note:** All newly discovered external endpoints default to **Allow**. The plugin never blocks traffic automatically.

---

## Updating Rules Database

Analysis rules and error diagnoses live on the dedicated `rules-data` branch inside categorized JSON files under `rules/`:

- `rules/payments-sms.json` — Payment gateways, BNPL services, SMS/OTP providers
- `rules/iran-business.json` — Accounting, shipping, marketplaces, maps, licensing, KYC, bots, CRM
- `rules/wordpress-core.json` — WordPress.org APIs, translations, GitHub updaters, Automattic
- `rules/plugins-services.json` — Themes, page builders, WooCommerce, SEO, CDNs, security, captcha, email/SMTP, AI, telemetry
- `rules/errors.json` — cURL, HTTP, and Cloudflare error explanations

Whenever changes are pushed to `rules/` on `rules-data`, GitHub Actions automatically validates schemas and regex safety, compiles a deterministic `dist/rules.json`, computes its SHA-256 digest, signs it with Ed25519, and publishes `dist/rules-manifest.json`.

---

## Repository Branches

| Branch | Purpose |
| --- | --- |
| `main` | Plugin source code, release builder, and bundled offline rules (`data/rules.json`) |
| `rules-data` | Modular analysis rules (`rules/*.json`), compiler script, and signed compiled bundle (`dist/`) |

---

## Security Model

- **Cryptographic Verification:** Both plugin release ZIPs and remote `rules.json` bundles are signed in GitHub Actions with an Ed25519 private key stored in repository secrets (`SRM_SIGNING_PRIVATE_KEY`). The plugin embeds only the public key and rejects any update or rules payload that fails SHA-256 or Ed25519 verification.
- **Host Allowlist:** Remote downloads are strictly restricted to HTTPS URLs hosted on `github.com`, `objects.githubusercontent.com`, `raw.githubusercontent.com`, and `api.github.com`.
- **No Arbitrary Code Execution:** Remote analysis rules are purely declarative JSON validated before storage.
- **Clean Uninstall:** Deleting the plugin removes the custom database table, all plugin options, and update transients across single-site and multisite installations.

---

## Developer Hooks

### Filters
| Hook | Description |
| --- | --- |
| `srm_should_intercept` | `( bool $intercept, string $url, array $args )` — Return `false` to skip tracking/enforcing a specific URL. |
| `srm_is_internal_host` | `( bool $is_internal, string $host )` — Customize which hostnames are classified as internal and ignored. |
| `srm_origin_resolved` | `( array $origin )` — Filter resolved origin metadata before persistence. |
| `srm_hint_explanation` | `( array $hint, array $row )` — Customize or override analysis title, description, risk, and guidance. |
| `srm_default_settings` | `( array $defaults )` — Filter default plugin settings. |
| `srm_sensitive_query_keys` | `( list<string> $keys )` — Add query parameter substrings to redact from sample URLs. |

### Actions
| Hook | Description |
| --- | --- |
| `srm_new_request_discovered` | `( array $entry )` — Fires when a new external endpoint is discovered. |
| `srm_request_blocked` | `( array $endpoint, string $context, array $args )` — Fires right before an outbound request is blocked. |

---

## Releasing a New Version

1. Update both the `Version:` plugin header and `SRM_VERSION` constant in `smart-request-manager.php`.
2. Commit and push to `main`.
3. Create and push a matching Git tag:
   ```bash
   git tag v0.3.2
   git push origin v0.3.2
   ```
4. GitHub Actions automatically builds a clean `smart-request-manager.zip`, signs it with Ed25519, generates `update.json`, and publishes the GitHub Release.

---

## License

Licensed under the [GPL-2.0-or-later](https://www.gnu.org/licenses/gpl-2.0.html).

Developed by **Amir Esmaeili** — [itamir7.ir](https://itamir7.ir)
