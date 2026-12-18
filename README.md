<h1 align="center">fake-montonio</h1>

<p align="center">
  <b>Montonio's payments API, on your own machine.</b><br>
  Build and test your checkout today, without waiting for sandbox keys.<br>
  One Docker command. No account. No money moves.
</p>

<p align="center">
  <a href="https://github.com/kallevaravas/fake-montonio/actions/workflows/ci.yml"><img src="https://github.com/kallevaravas/fake-montonio/actions/workflows/ci.yml/badge.svg" alt="CI"></a>
  <a href="https://github.com/kallevaravas/fake-montonio/pkgs/container/fake-montonio"><img src="https://img.shields.io/badge/docker-ghcr.io%2Fkallevaravas%2Ffake--montonio-161a26?logo=docker&logoColor=white" alt="Docker image"></a>
  <img src="https://img.shields.io/badge/Montonio-Stargate%20API-3d4f8c" alt="Montonio Stargate API">
  <img src="https://img.shields.io/badge/PHP-8.3%20to%208.5-777bb4?logo=php&logoColor=white" alt="PHP 8.3 to 8.5">
  <a href="LICENSE"><img src="https://img.shields.io/badge/license-MIT-faca4b" alt="MIT license"></a>
</p>

<p align="center">
  <img src="docs/images/payment-page.png" width="300" alt="The payment page: the order's amount, then the banks of Estonia, Latvia and Lithuania">
  &nbsp;&nbsp;&nbsp;
  <img src="docs/images/bank-page.png" width="300" alt="A bank's page: pay, let the bank settle or void it later, or cancel">
</p>

---

Your shop talks to fake-montonio exactly as it would talk to [Montonio](https://montonio.com)'s Stargate API: the same endpoints, the same signed tokens, the same webhooks. The payment page lets you decide what happens to each order, and the fake sends the order token to your `notificationUrl` and your `returnUrl` the way Montonio does. Point your shop at it, run your checkout end to end, and switch to the real thing when your keys arrive.

## What you can test

- **Every status.** PAID, and the slow ones: a bank that authorizes now and pays ten seconds later, a paid order the bank voids later, an order nobody pays before it expires (ABANDONED).
- **Tokens the way Montonio signs them.** HS256 with your secret key, both ways: the fake checks your requests' tokens and signs the order and refund tokens it sends back.
- **Webhooks the way Montonio sends them.** A JSON POST with `orderToken` or `refundToken`, before the customer is back, tried again when your shop answers anything but 200 or 201.
- **The mistakes Montonio refuses.** Another store's access key, a wrong secret, an expired token, a payment amount that is not the grand total, a bank of another currency, a merchant reference that is already paid for. You meet them on your laptop, not on launch day.
- **Refunds and payment links.** Partial and full refunds with Montonio's limits, and payment links with their own page.
- **End-to-end tests.** Stable `data-*` hooks for Playwright and Cypress, a `/_fake` control API, and a dashboard of every order and webhook.

## Quick start

```bash
docker run --rm -p 8080:80 ghcr.io/kallevaravas/fake-montonio
```

Point your shop at it:

| Setting | Value |
|---|---|
| API base URL | `http://localhost:8080/api` |
| Access key | `fake-montonio-access-key` |
| Secret key | `fake-montonio-secret-key-0123456789` |

Create an order the way Montonio's guide does, with the API base URL above. In PHP, without a library:

```php
$b64 = fn (string $s): string => rtrim(strtr(base64_encode($s), '+/', '-_'), '=');
$head = $b64(json_encode(['alg' => 'HS256', 'typ' => 'JWT']));
$body = $b64(json_encode([
    'accessKey' => 'fake-montonio-access-key',
    'exp' => time() + 600,
    'merchantReference' => 'order-1',
    'returnUrl' => 'https://shop.example.com/return',
    'notificationUrl' => 'https://shop.example.com/montonio/notify',
    'grandTotal' => 12.50,
    'currency' => 'EUR',
    'locale' => 'et',
    'payment' => ['method' => 'paymentInitiation', 'amount' => 12.50, 'currency' => 'EUR'],
]));
$token = "$head.$body." . $b64(hash_hmac('sha256', "$head.$body", 'fake-montonio-secret-key-0123456789', true));
// POST {"data": "<token>"} to http://localhost:8080/api/orders, then send the customer to the answer's paymentUrl
```

Beside your shop in Docker Compose:

```yaml
services:
  montonio:
    image: ghcr.io/kallevaravas/fake-montonio
    ports:
      - "8080:80"
    environment:
      # The fake as the customer's browser reaches it, for paymentUrl and the logos
      FAKE_MONTONIO_PUBLIC_URL: http://localhost:8080
```

Your shop calls the fake by its Compose name (`http://montonio/api`), and the fake sends the webhooks to the `notificationUrl` your shop gives in each order, so that address must reach your shop from inside the fake's container.

## How a payment goes

```mermaid
sequenceDiagram
    autonumber
    participant Shop
    participant Browser as Customer's browser
    participant Fake as fake-montonio
    Shop->>Fake: GET /api/stores/payment-methods (Bearer token)
    Shop->>Fake: POST /api/orders {"data": token}
    Fake-->>Shop: uuid, paymentStatus PENDING, paymentUrl
    Shop->>Browser: redirect to paymentUrl
    Browser->>Fake: picks a bank, presses Pay
    Fake->>Shop: POST notificationUrl {"orderToken": ...}
    Fake-->>Browser: redirect to returnUrl?order-token=...
    Shop->>Fake: GET /api/orders/{uuid}
    Fake-->>Shop: paymentStatus PAID
```

Check the token's signature, its `uuid` and `accessKey`, and its `paymentStatus`, as you must with Montonio too. An order with `methodOptions.preferredProvider` opens that bank's page at once; without it the customer picks a bank first.

| Button | Methods | The order becomes | Webhooks |
|---|---|---|---|
| **Pay** | all | PAID | PAID |
| **Pay, the bank settles later** | bank payments | AUTHORIZED, then PAID | AUTHORIZED, then PAID |
| **Pay, the bank voids it later** | bank payments | PAID, then VOIDED | PAID, then VOIDED |
| **Cancel** | all | stays PENDING, then ABANDONED when it expires | ABANDONED at expiry |

A cancelled customer goes back to your `returnUrl` with a token whose `paymentStatus` is PENDING, as at Montonio. An order expires `expiresIn` minutes after it was created (30 by default). A second click on an order that is done changes nothing and sends no second webhook.

The methods: bank payments (`paymentInitiation`) with the banks Montonio lists for Estonia, Latvia, Lithuania, Finland and Poland, card payments, Apple Pay, Google Pay, MobilePay and BLIK. Their logos are plain grey badges with the name, because the real logos belong to their owners.

## Use it in your tests

The pages carry hooks that do not change: `[data-provider="LHVBEE22"]` on each bank, `[data-outcome="pay"]` (and `authorize`, `void_later`, `cancel`) on the buttons, `[data-method]` on a payment link's methods, `[data-status]` and `[data-return]` on the page of an order that is done.

```ts
// Pay with LHV, the way a customer would
await page.click('[data-provider="LHVBEE22"]');
await page.click('[data-outcome="pay"]');
await page.waitForURL(/\/return\?order-token=/);
```

```ts
// The bank voids an order your shop already marked paid
const { orders } = await (await request.get(`${FAKE}/_fake/orders?merchantReference=T-4150`)).json();
await request.post(`${FAKE}/_fake/orders/${orders[0].uuid}/status`, { data: { status: 'VOIDED' } });
```

### The control API

`/_fake` belongs to fake-montonio alone; Montonio has nothing like it.

| Endpoint | What it does |
|---|---|
| `GET /_fake/health` | `{"ok": true, "version": "..."}` |
| `GET /_fake/orders?merchantReference=&status=&limit=` | Orders, newest first, as the API shows them, plus the token's contents, the request as sent and the webhooks |
| `GET /_fake/orders/{uuid}` | One order the same way |
| `POST /_fake/orders/{uuid}/status` | Any status: `{"status": "PAID"}`, with `"webhook": false` for none |
| `POST /_fake/orders/{uuid}/webhook` | The order's webhook again, now |
| `POST /_fake/refunds/{uuid}/status` | A refund's status: `{"status": "REJECTED", "description": "INSUFFICIENT_FUNDS"}` |
| `GET /_fake/webhooks?order_uuid=` | Webhooks with their tokens and every try |
| `GET /_fake/links` | Payment links |
| `POST /_fake/tick` | The worker's round now: later bank answers, expiries, refunds, due webhooks |
| `POST /_fake/reset` | Forget every order, refund, link and webhook |

## See what happened

Open http://localhost:8080 for the address and keys to give your shop, every order with its status, and every webhook with the answer your shop gave.

<p align="center">
  <img src="docs/images/dashboard.png" width="860" alt="The dashboard: the API settings, then the orders with their statuses (PAID, PENDING, ABANDONED, VOIDED)">
</p>

## Webhooks

Each order's webhooks go to the `notificationUrl` in that order, signed with your secret key.

- **`sync`** (the default): the payment page sends the webhook before it sends the customer back, so a test knows your shop heard of the payment by the time the browser returns.
- **`async`**: the worker sends it within a second, so the customer may be back first, as can happen with Montonio.
- **Retries**: a webhook without a 200 or 201 answer is tried again after each of `FAKE_MONTONIO_WEBHOOK_RETRY_SECONDS` (Montonio retries 13 times over 48 hours), then marked failed. Each try signs a fresh token.
- **Reaching your shop**: the fake must reach the `notificationUrl`. For a shop on your own machine use `host.docker.internal` (Docker Desktop, OrbStack), or put both in one Compose network.

<details>
<summary><b>The API</b>: endpoints and the checks the fake makes</summary>

<br>

Everything under `/api`. A GET carries its token in `Authorization: Bearer`; a POST is `{"data": "<token>"}` with the request inside the token. Every token carries `accessKey` and `exp` and is signed with HS256.

| Endpoint | What it does |
|---|---|
| `GET /stores/payment-methods` | The store, its methods and the banks per country with their codes and logos |
| `POST /orders` | Creates an order; answers 201 with `uuid`, `paymentStatus` and `paymentUrl`. The store's order with the same `merchantReference` is updated instead, and refused with 409 `ALREADY_PAID_FOR` once it is paid |
| `GET /orders/{uuid}` | The order with `paymentStatus`, its payment intent, `refunds` and `availableForRefund` |
| `POST /refunds` | Refunds a paid order in full or in part: PENDING, then SUCCESSFUL after `FAKE_MONTONIO_PROCESSING_SECONDS` |
| `POST /payment-links` | Creates a payment link; answers with `uuid`, `url` and `shortUrl` |

`POST /sessions` (embedded cards and BLIK) and the payout reports answer 501.

The checks: the access key (401 `STORE_NOT_FOUND`), the signature and `alg` (403 `INVALID_TOKEN`), `exp` (403 `TOKEN_EXPIRED`); for an order the required fields, a `grandTotal` above zero with at most 2 decimals, `payment.amount` equal to it, the currency (`EUR`, `PLN`) and the method's currencies, `locale`, `expiresIn` (5 to 44640 minutes), and a `preferredProvider` that is one of the store's banks for the currency. Refunds keep Montonio's limits: a paid order, at least 0.05, no more than is left, one refund per `idempotencyKey`, and bank payments only in EUR. Errors come in Montonio's shape, `{"statusCode": 400, "message": [...], "error": "Bad Request"}`.

</details>

<details>
<summary><b>Payment links</b></summary>

<br>

A link's page (`url` or `shortUrl`) shows its description and amount, asks the customer's first name, last name and email when `askAdditionalInfo` is true, and offers the store's methods for its currency. The customer's choice makes an order of the link and sends the customer to its payment page; the order's tokens carry `paymentLinkUuid`. A `one_time` link closes once paid, any link once `expiresAt` has passed. Without a `returnUrl` the customer ends on the order's own page, as on Montonio's thank-you page.

</details>

<details>
<summary><b>Settings</b>: every environment variable</summary>

<br>

| Variable | Default | What it does |
|---|---|---|
| `FAKE_MONTONIO_ACCESS_KEY` | `fake-montonio-access-key` | The store's access key |
| `FAKE_MONTONIO_SECRET_KEY` | `fake-montonio-secret-key-0123456789` | The store's secret key; the dashboard shows it only while it is the default |
| `FAKE_MONTONIO_STORE_NAME` | `fake-montonio store` | `storeName`, and the payment pages |
| `FAKE_MONTONIO_BUSINESS_NAME` | `fake-montonio` | `businessName` |
| `FAKE_MONTONIO_METHODS` | (all) | Methods to offer: `paymentInitiation,cardPayments,applePay,googlePay,mobilePay,blik` |
| `FAKE_MONTONIO_COUNTRIES` | `EE,LV,LT,FI,PL` | Countries whose banks to offer |
| `FAKE_MONTONIO_BANK_REFUNDS` | `1` | `0`: bank payments cannot be refunded, as at Montonio until you switch them on |
| `FAKE_MONTONIO_WEBHOOK_MODE` | `sync` | `sync` or `async` |
| `FAKE_MONTONIO_WEBHOOK_RETRY_SECONDS` | `5,30,120` | Seconds before each new try; `none` for no retries |
| `FAKE_MONTONIO_WEBHOOK_TIMEOUT` | `10` | Seconds a webhook may take |
| `FAKE_MONTONIO_WEBHOOK_VERIFY_TLS` | `1` | `0` accepts a shop's self-signed certificate |
| `FAKE_MONTONIO_PUBLIC_URL` | (the address the shop called) | The fake as the browser reaches it, for `paymentUrl`, the links and the logos; set it when your shop calls the fake by an internal name |
| `FAKE_MONTONIO_PROCESSING_SECONDS` | `10` | How long a later bank answer and a refund take |
| `FAKE_MONTONIO_DATABASE` | `/data/fake-montonio.sqlite` | The SQLite file; mount `/data` to keep orders over a restart |

</details>

<details>
<summary><b>Not like Montonio</b>: what the fake leaves out</summary>

<br>

- No embedded cards or BLIK (`POST /sessions` answers 501), no payout reports, no financing (`bnpl`, `hirePurchase`), and no shipping options on payment links.
- No real bank login, card form or wallet: one page with buttons stands for all of it. A card that is declined, where Montonio lets the customer try again, is left out; Cancel sends the customer back.
- The sender's IBAN is the bank's country and zeros; the sender's name is the billing name, or Test Customer.
- A refund of the whole grand total has the type `FULL_REFUND`; Montonio's documentation only shows `PARTIAL_REFUND`.
- An order updated through the same `merchantReference` keeps its `uuid`. Montonio says the existing order is updated, but not whether its UUID stays.
- The messages for wrong fields, an unknown bank, an unpaid order's refund and an expired token are the fake's own; Montonio documents only some of them.
- Order tokens in webhooks are valid for 4 hours and refund tokens for 7 days, as in Montonio's examples; the token on the return address for 1 hour.
- The webhooks do not come from Montonio's IP addresses.

</details>

<details>
<summary><b>Without Docker</b></summary>

<br>

PHP 8.3 or newer with `pdo_sqlite`, `curl` and `gd`:

```bash
composer install
composer serve     # http://127.0.0.1:8080, PHP's built-in server with 4 workers
composer worker    # in a second terminal: later bank answers, expiries, refunds, webhook retries
```

The built-in server needs more than one worker (`PHP_CLI_SERVER_WORKERS`, set by `composer serve`): your shop's webhook handler may call the fake back while the payment page is still waiting for it.

On Apache (shared hosting), serve `public/` as the site's root; its `.htaccess` sends every path to the fake and passes the `Authorization` header to PHP. Run `php bin/worker` beside it as a long-running process.

</details>

## Development

```bash
composer test       # PHPUnit, the fake in the test's own process
composer analyse    # PHPStan

# One real payment through the Docker image, webhook included
docker build -t fake-montonio:dev . && tests/smoke.sh fake-montonio:dev
```

CI runs all three on PHP 8.3, 8.4 and 8.5. A `v*` tag publishes the image to `ghcr.io/kallevaravas/fake-montonio` for amd64 and arm64 and makes the GitHub release.

Issues and pull requests are welcome, most of all where the fake answers differently from the real Montonio.

## Good to know

fake-montonio is not made by or affiliated with Montonio Finance or any of the banks it lists; it follows Montonio's public API documentation. Use it for development and tests only. Its dashboard and control API show every order's customer details and can change any order, so on a public address put everything but `/api` and `/logos` behind a password. Before you go live, run your shop once against Montonio's real sandbox.

## License

MIT, see [LICENSE](LICENSE).
