# AzaBazaar Official SDKs & Postman Collection (v43.0)

Official client libraries and Postman collection for the **AzaBazaar Merchant REST API**:
- **Live Base URL:** `https://api.azabazaar.com`
- **Sandbox Base URL:** `https://sandbox.azabazaar.com` *(free ₦100,000 test float)*
- **Documentation:** https://developer.azabazaar.com

## Contents
- `nodejs/azabazaar.js` — Zero-dependency Node.js ESM SDK (`fetch` + `node:crypto`)
- `php/AzaBazaarClient.php` — Lightweight PHP 8.2+ cURL SDK + `AzaBazaarException`
- `php/example.php` — End-to-end PHP usage & webhook verification example
- `postman/AzaBazaar_API.postman_collection.json` — Postman Collection v2.1.0 (with auto-chaining test scripts)

## Features (v43.0)
- **Full Endpoint Coverage:** Wallets & Settlement, VTU (Airtime, Data & **MTN FibreX**), Airtime-to-Cash, Utility Bills, PVA / Email OTP / Travel eSIM / Proxies, Social Media Boost (SMM), Crypto & Giftcards, NIP Banks & NUBAN Transfers, and Webhooks.
- **Duplicate-Order & Cooldown Protection:** Automatic `Idempotency-Key` generation and smart `429 Retry-After` pacing (`ORDER_COOLDOWN_ACTIVE` / `ORDER_SLOWDOWN_BUSY`) while never blindly re-submitting `DUPLICATE_ORDER_COOLDOWN`.
- **Webhook Verification:** Constant-time HMAC-SHA256 verification for `X-AzaBazaar-Signature` (with optional `X-AzaBazaar-Timestamp` replay check).

## Quick Start (Node.js)
```js
import { AzaBazaarClient } from './nodejs/azabazaar.js';

const client = new AzaBazaarClient(process.env.AZABAZAAR_API_KEY);
console.log(await client.getBalance());
console.log(await client.buyData({ phone: '08069309367', serviceId: 'MT-0112', networkId: 1 }));
console.log(await client.verifyFibrex('FN12345'));
```

## Quick Start (PHP 8.2+)
```php
require_once __DIR__ . '/php/AzaBazaarClient.php';

$azb = new AzaBazaarClient(getenv('AZABAZAAR_API_KEY') ?: 'sk_test_YOUR_SANDBOX_KEY');
print_r($azb->getBalance());
print_r($azb->buyData('08069309367', 'MT-0112', 1));
print_r($azb->verifyFibrex('FN12345'));
```
