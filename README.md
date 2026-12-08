# TOSLA Payment Module v1.0

**Developer:** 7byte.dev
**Release:** 1.0.0
**WHMCS module IDs:** `sevenbytetosla` (gateway), `sevenbytetosla_admin` (admin addon)
**Supported invoice currencies:** TRY, USD, EUR, GBP (sent to TOSLA as numeric ISO 4217 -- 949/840/978/826; no conversion -- your TOSLA account must be enabled for the currency; instalments are TRY-only)

> Release candidate. Do not enable live charging until the sandbox checklist is complete. This workspace has no TOSLA merchant credentials and ran no live transaction.

## Screenshots

Admin addon (WHMCS -> Addons -> TOSLA Payment Module). Sample data; test environment.

| Dashboard | Gateway Settings | Transaction detail |
|---|---|---|
| ![Dashboard](docs/screenshots/01-dashboard.png) | ![Gateway Settings](docs/screenshots/02-gateway-settings.png) | ![Transaction detail](docs/screenshots/03-transaction-detail.png) |

## Integration flow

The gateway uses TOSLA's (Aktif Bank) hosted 3-D Secure flow:

1. Every API call carries the auth hash `Base64(SHA512(apiPass + clientId + apiUser + rnd + timeSpan))` (timeSpan `yyyyMMddHHmmss`, GMT+3, max 1h skew).
2. `checkout.php` POSTs `ThreeDPayment` to open a 3-D session (orderId, amount in kurus, numeric currency, installmentCount, callbackUrl). On `Code==0` it receives a `ThreeDSessionId` and redirects the customer top-level to the hosted page `{{base}}/api/Payment/ThreeDSecure/{ThreeDSessionId}`.
3. After 3-D Secure, TOSLA POSTs the result to the module's callback URL. The module verifies the TOSLA hash (`Base64(SHA512(apiPass + HashParameters))`, or the documented field order), and settles the invoice idempotently (keyed on `orderId`) **only when `MdStatus == "1"` and `BankResponseCode == "00"`**. The invoice is credited with the amount this module initiated (stored `expected_amount`).

Amounts to TOSLA are integer minor units (kurus; the last two digits are kurus, 1522 = 15.22 TL). `orderId` is merchant-generated (<= 20 chars) and is the settlement key.

## Environments

- Test: `https://prepentegrasyon.tosla.com/api/Payment/`
- Live: `https://entegrasyon.tosla.com/api/Payment/`

Test mode is enabled by default; live charging is off. Live is enabled only when an authorized credential manager checks **I explicitly enable LIVE charging** and saves.

## Credentials

From your TOSLA merchant panel: **clientId**, **apiUser**, **apiPass**. `clientId` and `apiUser` are stored as-is; `apiPass` is stored AES-256-GCM encrypted with a key derived from WHMCS `$cc_encryption_hash`.

## Install

1. Back up the WHMCS database and files.
2. Extract into the WHMCS root, preserving the `modules/` directories.
3. **Payment Gateways** -> activate **Pay with TOSLA**.
4. **Addon Modules** -> activate **TOSLA Payment Module v1.0**; restrict access to trusted admin roles.
5. In the addon, enter **clientId / apiUser / apiPass**, choose the instalment count, and save. Test mode is on by default.
6. Set your TOSLA 3-D result/callback URL to the address the addon shows:
   `https://<your-whmcs>/modules/gateways/sevenbytetosla/callback.php` (publicly reachable over HTTPS).
7. Run a sandbox invoice end-to-end before enabling live charging.

Activation creates versioned `mod_sevenbytetosla_*` tables. Deactivation/upgrade preserve payment records.

## Refunds

The gateway implements WHMCS's native refund callback and calls the TOSLA `refund` API (minor units). Partial refunds are supported. Use the normal WHMCS invoice transaction refund action; addon-initiated reversals are disabled. The TOSLA `void` and `inquiry` endpoints are also wired in the client for reconciliation.

## Tests

`php tests/run.php` runs offline checks (money/kurus, encrypted-credential integrity + tamper detection, currency mapping, hosted URL, and the SHA-512 callback-hash verification in both the HashParameters and field-order forms). They are unit checks, not live sandbox payments; sandbox acceptance needs official TOSLA test credentials and a licensed WHMCS staging install.

## Notes

- Approval requires `MdStatus=="1"` AND `BankResponseCode=="00"`; any other result is treated as failed.
- No automated reconciliation worker; resolve `reconciliation_required` rows against the TOSLA panel (inquiry) and the WHMCS ledger.
- 3-D Secure / fraud rules are enforced by TOSLA on its hosted page; this module does not re-implement them.
