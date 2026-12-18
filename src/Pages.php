<?php

declare(strict_types=1);

namespace FakeMontonio;

/**
 * The pages a person sees: the order's payment page (/{uuid}) with the bank choice and a page per bank or method whose
 * buttons decide what happens to the order, the payment links' pages (/pl/{id}), the logos, and the dashboard (/) with
 * the latest orders, payment links and webhooks. The buttons carry data-provider and data-outcome attributes for
 * end-to-end tests.
 */
final class Pages
{
    /**
     * @param Gateway $gateway
     * @param Store $store
     * @param Webhooks $webhooks
     * @param Config $config
     */
    public function __construct(
        private readonly Gateway $gateway,
        private readonly Store $store,
        private readonly Webhooks $webhooks,
        private readonly Config $config,
    ) {
    }

    /**
     * Answers a request for a page.
     *
     * @param Request $request
     * @return Response
     */
    public function handle(Request $request): Response
    {
        $path = $request->path;
        $method = $request->method;
        if ($method === 'GET' && $path === '/') {
            return $this->dashboard($request);
        }
        if (preg_match('~^/([0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12})/?$~', $path, $match) === 1) {
            if ($method === 'POST') {
                return $this->act($request, $match[1]);
            }
            if ($method === 'GET') {
                return $this->show($request, $match[1]);
            }
        }
        if (preg_match('~^/pl/([0-9a-z-]{11,36})/?$~', $path, $match) === 1 && in_array($method, ['GET', 'POST'], true)) {
            return $this->link($request, $match[1]);
        }
        if ($method === 'GET' && preg_match('~^/logos/([A-Za-z0-9]{2,32})\.png$~', $path, $match) === 1) {
            $label = $this->gateway->methods->logoLabel($match[1]);
            if ($label !== null) {
                return new Response(200, Logo::png($label), ['Content-Type' => 'image/png', 'Cache-Control' => 'public, max-age=3600']);
            }
        }

        return $this->error($this->config->baseUrl($request), 404, 'Not found', 'There is no page at this address.');
    }

    /**
     * GET /{uuid}: the bank choice, a bank's page (?provider= or the order's preferred bank), the page of a card or
     * other method, or the result of an order that is done. ?choose=1 shows the bank choice even with a preferred bank.
     *
     * @param Request $request
     * @param string $uuid
     * @return Response
     */
    private function show(Request $request, string $uuid): Response
    {
        $this->gateway->advance();
        $order = $this->store->order($uuid);
        if ($order === null) {
            return $this->error($this->config->baseUrl($request), 404, 'Order not found', 'There is no order at this address.');
        }
        if ($order['status'] !== 'PENDING') {
            return $this->finished($order);
        }
        if ($order['method'] !== 'paymentInitiation') {
            return $this->method($order);
        }
        $asked = $request->query['provider'] ?? null;
        $bank = is_string($asked) && $asked !== '' ? $asked : (($request->query['choose'] ?? '') === '' ? $order['provider_code'] : null);
        if (is_string($bank)) {
            $country = $this->gateway->bankCountry($order, $bank);
            if ($country === null) {
                return $this->error((string)$order['base_url'], 404, 'Unknown bank', 'This store has no bank ' . $bank . ' for ' . $order['currency'] . '.');
            }

            return $this->bank($order, $bank, $country);
        }

        return $this->choice($order);
    }

    /**
     * POST /{uuid}: the customer's button. The order takes the outcome, its webhook goes out (sync mode) and the
     * customer goes back to the shop with the order token, as Montonio sends them back.
     *
     * @param Request $request
     * @param string $uuid
     * @return Response
     */
    private function act(Request $request, string $uuid): Response
    {
        $order = $this->store->order($uuid);
        if ($order === null) {
            return $this->error($this->config->baseUrl($request), 404, 'Order not found', 'There is no order at this address.');
        }
        $base = (string)$order['base_url'];
        $outcome = $request->form['outcome'] ?? '';
        $bank = $request->form['provider'] ?? '';
        $bank = is_string($bank) && $bank !== '' ? $bank : null;
        if (!is_string($outcome) || !in_array($outcome, Gateway::OUTCOMES, true)) {
            return $this->error($base, 400, 'Unknown outcome', 'The form sent no outcome this page knows.');
        }
        $isBank = $order['method'] === 'paymentInitiation';
        if (!$isBank && !in_array($outcome, ['pay', 'cancel'], true)) {
            return $this->error($base, 400, 'Not possible', 'Only a bank can authorize a payment or void it later.');
        }
        if ($isBank && $outcome !== 'cancel' && ($bank === null || $this->gateway->bankCountry($order, $bank) === null)) {
            return $this->error($base, 400, 'Choose a bank', 'This outcome needs one of the store\'s banks.');
        }
        $result = $this->gateway->outcome($order, $outcome, $bank);
        if ($result['deliver'] !== null) {
            $this->webhooks->deliver($result['deliver']);
        }

        return Response::redirect($this->gateway->returnUrl($result['order']));
    }

    /**
     * The bank choice: the banks for the order's currency by country, the order's preferred country first.
     *
     * @param array<string, mixed> $order
     * @return Response
     */
    private function choice(array $order): Response
    {
        $page = $this->gateway->paymentUrl($order);
        $countries = $this->gateway->methods->banksFor((string)$order['currency']);
        $preferred = strtoupper((string)(json_decode((string)$order['method_options'], true)['preferredCountry'] ?? ''));
        uksort($countries, static fn (string $a, string $b): int => ($b === $preferred) <=> ($a === $preferred));

        $body = $this->summary($order);
        foreach ($countries as $country => $banks) {
            $body .= '<h2>Banks in ' . self::h(Methods::COUNTRY_NAMES[$country] ?? $country) . '</h2><div class="methods">';
            foreach ($banks as $code => $name) {
                $body .= '<a class="method" data-provider="' . self::h($code) . '" data-country="' . self::h($country) . '" href="' . self::h(Url::withQuery($page, ['provider' => $code])) . '">' . self::h($name) . '</a>';
            }
            $body .= '</div>';
        }
        if ($countries === []) {
            $body .= '<p>This store has no banks for ' . self::h((string)$order['currency']) . '.</p>';
        }
        $body .= $this->cancel($order);

        return $this->page((string)$order['base_url'], 'Choose your bank', '<section class="card">' . $body . '</section>');
    }

    /**
     * A bank's page: what the customer would see at the bank, as buttons for each outcome.
     *
     * @param array<string, mixed> $order
     * @param string $bank
     * @param string $country
     * @return Response
     */
    private function bank(array $order, string $bank, string $country): Response
    {
        $name = (string)$this->gateway->methods->bankName($bank, $country);
        $seconds = $this->config->processingSeconds;
        $actions = self::button('pay', 'Pay ' . $this->amount($order), 'The order is PAID.', 'primary')
            . self::button('authorize', 'Pay, the bank settles later', "AUTHORIZED now, PAID in {$seconds} s.")
            . self::button('void_later', 'Pay, the bank voids it later', "PAID now, VOIDED in {$seconds} s.")
            . self::button('cancel', 'Cancel', 'Back to the shop; the order stays PENDING until it expires.', 'danger');

        $body = $this->summary($order)
            . '<h1>' . self::h($name) . '</h1>'
            . '<p class="muted">This is the bank. Choose what the bank answers.</p>'
            . '<form method="post" action="' . self::h($this->gateway->paymentUrl($order)) . '"><input type="hidden" name="provider" value="' . self::h($bank) . '">'
            . '<div class="actions">' . $actions . '</div></form>'
            . '<p><a href="' . self::h(Url::withQuery($this->gateway->paymentUrl($order), ['choose' => '1'])) . '" data-back>Choose another bank</a></p>';

        return $this->page((string)$order['base_url'], $name, '<section class="card">' . $body . '</section>');
    }

    /**
     * The page of a card, wallet or BLIK payment: the card form, the wallet or the BLIK code are this one step.
     *
     * @param array<string, mixed> $order
     * @return Response
     */
    private function method(array $order): Response
    {
        $method = Methods::METHODS[(string)$order['method']] ?? ['name' => (string)$order['method'], 'kind' => 'card'];
        $intro = $method['kind'] === 'blik'
            ? 'The BLIK code and its confirmation in the bank app are this one step.'
            : 'The card form and 3-D Secure are this one step. No card details are asked.';
        $actions = self::button('pay', 'Pay ' . $this->amount($order), 'The order is PAID.', 'primary')
            . self::button('cancel', 'Cancel', 'Back to the shop; the order stays PENDING until it expires.', 'danger');

        $body = $this->summary($order)
            . '<h1>' . self::h($method['name']) . '</h1>'
            . '<p class="muted">' . self::h($intro) . '</p>'
            . '<form method="post" action="' . self::h($this->gateway->paymentUrl($order)) . '"><div class="actions">' . $actions . '</div></form>';

        return $this->page((string)$order['base_url'], $method['name'], '<section class="card">' . $body . '</section>');
    }

    /**
     * An order that is done: its status and the way back to the shop.
     *
     * @param array<string, mixed> $order
     * @return Response
     */
    private function finished(array $order): Response
    {
        $status = (string)$order['status'];
        $body = $this->summary($order)
            . '<p>This order is <b class="state" data-status="' . self::h($status) . '">' . self::h($status) . '</b>.</p>';
        if (is_string($order['return_url']) && $order['return_url'] !== '') {
            $body .= '<p><a class="button" href="' . self::h($this->gateway->returnUrl($order)) . '" data-return>Return to the shop</a></p>';
        }

        return $this->page((string)$order['base_url'], 'Order ' . $status, '<section class="card">' . $body . '</section>');
    }

    /**
     * GET and POST /pl/{id}: a payment link's page. The customer gives their details when the link asks for them and
     * picks a method; the link then makes an order and sends the customer to its payment page.
     *
     * @param Request $request
     * @param string $id the link's UUID or short id
     * @return Response
     */
    private function link(Request $request, string $id): Response
    {
        $link = $this->store->link($id);
        if ($link === null) {
            return $this->error($this->config->baseUrl($request), 404, 'Payment link not found', 'There is no payment link at this address.');
        }
        $base = (string)$link['base_url'];
        $closed = $this->gateway->linkClosed($link);
        if ($closed !== null) {
            return $this->error($base, 410, 'Payment link closed', $closed);
        }
        $offered = array_values(array_filter($this->config->methods, static fn (string $method): bool => in_array($link['currency'], Methods::METHODS[$method]['currencies'], true)));
        $fields = ['firstName' => '', 'lastName' => '', 'email' => ''];
        $problem = '';
        if ($request->method === 'POST') {
            foreach ($fields as $key => $value) {
                $fields[$key] = trim(is_string($request->form[$key] ?? null) ? $request->form[$key] : '');
            }
            $method = $request->form['method'] ?? '';
            if (!is_string($method) || !in_array($method, $offered, true)) {
                $problem = 'Choose a payment method.';
            } elseif ((int)$link['ask_info'] === 1 && ($fields['firstName'] === '' || $fields['lastName'] === '' || filter_var($fields['email'], FILTER_VALIDATE_EMAIL) === false)) {
                $problem = 'Fill in your first name, last name and email.';
            } else {
                $order = $this->gateway->linkOrder($link, $method, (int)$link['ask_info'] === 1 ? $fields : null);

                return Response::redirect($this->gateway->paymentUrl($order));
            }
        }

        $body = '<div class="summary"><p class="muted" data-description>' . self::h((string)$link['description']) . '</p>'
            . '<p class="amount">' . self::h(Money::text((int)$link['amount']) . ' ' . $link['currency']) . '</p></div>';
        if ($problem !== '') {
            $body .= '<p class="problem" role="alert">' . self::h($problem) . '</p>';
        }
        $body .= '<form method="post" action="' . self::h($base . '/pl/' . $link['uuid']) . '">';
        if ((int)$link['ask_info'] === 1) {
            foreach (['firstName' => 'First name', 'lastName' => 'Last name', 'email' => 'Email'] as $key => $label) {
                $body .= '<label class="field">' . self::h($label) . '<input name="' . $key . '" type="' . ($key === 'email' ? 'email' : 'text') . '" required value="' . self::h($fields[$key]) . '" autocomplete="' . ['firstName' => 'given-name', 'lastName' => 'family-name', 'email' => 'email'][$key] . '"></label>';
            }
        }
        $body .= '<div class="actions">';
        foreach ($offered as $i => $method) {
            $body .= '<button type="submit" name="method" value="' . self::h($method) . '" data-method="' . self::h($method) . '"' . ($i === 0 ? ' class="primary"' : '') . '>'
                . self::h(Methods::METHODS[$method]['name']) . '<small>' . self::h($method) . '</small></button>';
        }
        $body .= '</div></form>';

        return $this->page($base, 'Pay ' . $link['description'], '<section class="card">' . $body . '</section>');
    }

    /**
     * GET /: the address and keys to give a shop, the latest orders, payment links and webhooks.
     *
     * @param Request $request
     * @return Response
     */
    private function dashboard(Request $request): Response
    {
        $base = $this->config->baseUrl($request);
        $secret = $this->config->secretKey === (new Config())->secretKey ? '<code>' . self::h($this->config->secretKey) . '</code>' : 'set (FAKE_MONTONIO_SECRET_KEY)';
        $settings = '<dl>'
            . '<dt>API base URL</dt><dd><code>' . self::h($base . '/api') . '</code></dd>'
            . '<dt>Access key</dt><dd><code>' . self::h($this->config->accessKey) . '</code></dd>'
            . '<dt>Secret key</dt><dd>' . $secret . '</dd>'
            . '<dt>Methods</dt><dd>' . self::h(implode(', ', $this->config->methods)) . '</dd>'
            . '<dt>Webhooks</dt><dd>' . self::h($this->config->webhookMode) . ', to each order\'s notificationUrl</dd>'
            . '</dl>';

        $rows = '';
        // The order names the row and its payment page acts on it, so the two lead (on a phone both stay in view)
        foreach ($this->store->orders(null, null, null, 50) as $order) {
            $bank = is_string($order['provider_code']) ? (string)$this->gateway->methods->bankName($order['provider_code'], $order['provider_country']) : '';
            $rows .= '<tr><td>' . self::h((string)$order['merchant_reference']) . '</td>'
                . '<td><a href="' . self::h($this->gateway->paymentUrl($order)) . '">payment page</a></td>'
                . '<td>' . self::h($this->amount($order)) . '</td>'
                . '<td class="state" data-status="' . self::h((string)$order['status']) . '">' . self::h((string)$order['status']) . '</td>'
                . '<td>' . self::h((string)$order['method']) . '</td><td>' . self::h($bank) . '</td>'
                . '<td>' . self::h((string)$order['created_at']) . '</td>'
                . '<td><code>' . self::h(substr((string)$order['uuid'], 0, 8)) . '</code></td></tr>';
        }
        $orders = $rows !== ''
            ? '<div class="scroll"><table><thead><tr><th>Order</th><th></th><th>Amount</th><th>Status</th><th>Method</th><th>Bank</th><th>Created</th><th>UUID</th></tr></thead><tbody>' . $rows . '</tbody></table></div>'
            : '<p class="muted">No orders yet.</p>';

        $rows = '';
        foreach ($this->store->links(20) as $link) {
            $rows .= '<tr><td>' . self::h((string)$link['description']) . '</td>'
                . '<td><a href="' . self::h($link['base_url'] . '/pl/' . $link['uuid']) . '">link page</a></td>'
                . '<td>' . self::h(Money::text((int)$link['amount']) . ' ' . $link['currency']) . '</td>'
                . '<td>' . self::h((string)$link['type']) . '</td><td>' . self::h((string)$link['expires_at']) . '</td></tr>';
        }
        $links = $rows !== ''
            ? '<section class="card"><h2>Payment links</h2><div class="scroll"><table><thead><tr><th>Description</th><th></th><th>Amount</th><th>Type</th><th>Expires</th></tr></thead><tbody>' . $rows . '</tbody></table></div></section>'
            : '';

        $rows = '';
        foreach ($this->store->webhooks(null, 50) as $webhook) {
            $order = $this->store->order((string)$webhook['order_uuid']);
            $rows .= '<tr><td>' . self::h((string)($order['merchant_reference'] ?? '')) . '</td>'
                . '<td>' . self::h((string)$webhook['kind']) . '</td><td>' . self::h((string)$webhook['event']) . '</td>'
                . '<td class="state" data-status="' . self::h((string)$webhook['status']) . '">' . self::h((string)$webhook['status']) . '</td>'
                . '<td>' . (int)$webhook['attempts'] . '</td><td>' . self::h($webhook['last_status'] !== null ? (string)$webhook['last_status'] : (string)$webhook['last_error']) . '</td>'
                . '<td>' . self::h((string)$webhook['created_at']) . '</td></tr>';
        }
        $webhooks = $rows !== ''
            ? '<div class="scroll"><table><thead><tr><th>Order</th><th>Token</th><th>Status sent</th><th>Delivery</th><th>Tries</th><th>Last answer</th><th>Created</th></tr></thead><tbody>' . $rows . '</tbody></table></div>'
            : '<p class="muted">No webhooks yet.</p>';

        return $this->page($base, 'Dashboard', '<section class="card"><h1>fake-montonio</h1><p class="muted">A stand-in for Montonio\'s Stargate payments API. Point a shop at the address below.</p>' . $settings . '</section>'
            . '<section class="card"><h2>Orders</h2>' . $orders . '</section>' . $links . '<section class="card"><h2>Webhooks</h2>' . $webhooks . '</section>', true);
    }

    /**
     * The cancel button under the bank choice.
     *
     * @param array<string, mixed> $order
     * @return string
     */
    private function cancel(array $order): string
    {
        return '<form method="post" action="' . self::h($this->gateway->paymentUrl($order)) . '" class="cancel"><input type="hidden" name="outcome" value="cancel">'
            . '<button type="submit" class="link" data-outcome="cancel">Cancel and return to the shop</button></form>';
    }

    /**
     * One outcome button: its label, and on a second line what the order becomes.
     *
     * @param string $outcome
     * @param string $label
     * @param string $note
     * @param string $class
     * @return string
     */
    private static function button(string $outcome, string $label, string $note, string $class = ''): string
    {
        return '<button type="submit" name="outcome" value="' . $outcome . '" data-outcome="' . $outcome . '"' . ($class !== '' ? ' class="' . $class . '"' : '') . '>'
            . self::h($label) . '<small>' . self::h($note) . '</small></button>';
    }

    /**
     * The order's amount with its currency.
     *
     * @param array<string, mixed> $order
     * @return string
     */
    private function amount(array $order): string
    {
        return Money::text((int)$order['grand_total']) . ' ' . $order['currency'];
    }

    /**
     * The store, the order's merchant reference and amount, at the top of its pages.
     *
     * @param array<string, mixed> $order
     * @return string
     */
    private function summary(array $order): string
    {
        return '<div class="summary"><p class="muted">' . self::h($this->config->storeName) . ', order <span data-merchant-reference>' . self::h((string)$order['merchant_reference']) . '</span></p>'
            . '<p class="amount">' . self::h($this->amount($order)) . '</p></div>';
    }

    /**
     * An error page.
     *
     * @param string $base
     * @param int $status
     * @param string $title
     * @param string $message
     * @return Response
     */
    private function error(string $base, int $status, string $title, string $message): Response
    {
        return $this->page($base, $title, '<section class="card"><h1>' . self::h($title) . '</h1><p>' . self::h($message) . '</p></section>', false, $status);
    }

    /**
     * A page in the fake's layout, with the bar that says no money moves.
     *
     * @param string $base
     * @param string $title
     * @param string $main
     * @param bool $wide
     * @param int $status
     * @return Response
     */
    private function page(string $base, string $title, string $main, bool $wide = false, int $status = 200): Response
    {
        return Response::html('<!doctype html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">'
            . '<meta name="robots" content="noindex"><meta name="description" content="fake-montonio, a stand-in for Montonio\'s payment pages, for tests. No money moves.">'
            . '<title>' . self::h($title) . ' | fake-montonio</title>'
            . '<link rel="stylesheet" href="' . self::h($base . '/assets/fake-montonio.css?v=' . self::styleVersion()) . '"></head><body>'
            . '<header class="bar"><a class="brand" href="' . self::h($base . '/') . '">fake-montonio</a><span class="tag">Test payments, no money moves</span></header>'
            . '<main' . ($wide ? ' class="wide"' : '') . '>' . $main . '</main></body></html>', $status);
    }

    /**
     * The stylesheet's short hash for its address, so a browser never keeps an old copy after the file changes.
     *
     * @return string
     */
    private static function styleVersion(): string
    {
        $file = __DIR__ . '/../public/assets/fake-montonio.css';

        return is_file($file) ? (string)hash_file('crc32b', $file) : App::VERSION;
    }

    /**
     * Text escaped for HTML.
     *
     * @param string $text
     * @return string
     */
    private static function h(string $text): string
    {
        return htmlspecialchars($text, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }
}
