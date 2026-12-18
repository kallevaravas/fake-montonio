# Changelog

All notable changes to this project are written down here. Versions follow [Semantic Versioning](https://semver.org).

## [0.1.0] - 2026-12-18

The first release.

- Montonio's Stargate payments API: the store's payment methods with the banks per country, orders (with Montonio's update of an order by its merchant reference and 409 `ALREADY_PAID_FOR`), refunds and payment links. Embedded sessions and payout reports answer 501.
- Montonio's tokens both ways: the requests' HS256 tokens are checked for the access key, the signature and `exp`; the order and refund tokens the fake sends are signed with the store's secret key.
- Montonio's checks on orders and refunds, with its error shape.
- A payment page with the banks of Estonia, Latvia, Lithuania, Finland and Poland, and pages for cards, wallets and BLIK. Its buttons pay, let a bank settle or void the payment later, or cancel; an unpaid order is abandoned when it expires.
- Webhooks as Montonio sends them, before the customer returns (`sync`) or after (`async`), with retries.
- Payment links with their own page, the customer's details and one-time links.
- A test control API under `/_fake`: find orders, put an order or a refund in any status, send a webhook again, run the worker's round, reset.
- A dashboard with the latest orders, payment links and webhooks.
- A Docker image with the worker built in.

[0.1.0]: https://github.com/kallevaravas/fake-montonio/releases/tag/v0.1.0
