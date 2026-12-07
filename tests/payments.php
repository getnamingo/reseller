<?php

/*
 * Namingo Reseller
 *
 * Copyright (c) 2026 Terbora Ltd.
 *
 * Licensed under the PolyForm Noncommercial License 1.0.0.
 * Commercial use requires separate written authorization.
 * For licensing inquiries, contact hello@terbora.com.
 *
 * See the LICENSE file distributed with this software
 * for the full license terms.
 *
 * SPDX-License-Identifier: PolyForm-Noncommercial-1.0.0
 */

declare(strict_types=1);


use GuzzleHttp\Client;
use Namingo\ResellerApi\{ApiException, Auth, Crypto, Domains, Ledger, PanelApi, PanelController, PanelSession, StripeGateway, Util};
use Nyholm\Psr7\{Response, ServerRequest};
use Slim\Views\Twig;
use Stripe\ApiRequestor;
use Stripe\HttpClient\ClientInterface;

$root = dirname(__DIR__);
require $root . '/vendor/autoload.php';
$dsn = getenv('TEST_MYSQL_DSN') ?: 'mysql:host=127.0.0.1;port=3306';
$user = getenv('TEST_MYSQL_USER') ?: 'root';
$pass = getenv('TEST_MYSQL_PASSWORD') ?: '';
$options = [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC, PDO::ATTR_EMULATE_PREPARES => false];
$adminDb = new PDO($dsn, $user, $pass, $options);
$db = 'reseller_payments_' . bin2hex(random_bytes(6));
$adminDb->exec("CREATE DATABASE `$db`");
$pdo = new PDO($dsn . ';dbname=' . $db, $user, $pass, $options);
$_ENV['APP_MASTER_KEY'] = 'base64:' . base64_encode(random_bytes(32));
$_ENV['APP_ENV'] = 'local';
$_ENV['PANEL_ORIGIN'] = 'http://localhost';
$_ENV['STRIPE_SECRET_KEY'] = 'sk_test_mock';
$_ENV['STRIPE_WEBHOOK_SECRET'] = 'whsec_mock';
$_ENV['STRIPE_CURRENCIES'] = 'EUR,JPY';
$_ENV['PLATFORM_MODE'] = 'reseller';
$sessionRoot = sys_get_temp_dir() . '/' . $db;
$_ENV['PANEL_SESSION_DIR'] = $sessionRoot;
PanelSession::start($root);

$mock = new class implements ClientInterface {
    public array $checkouts = [];
    public array $refunds = [];
    public bool $failCheckout = false;

    public function request($method, $absUrl, $headers, $params, $hasFile, $apiMode = 'v1', $maxNetworkRetries = null): array
    {
        if ($method === 'post' && $absUrl === 'https://api.stripe.com/v1/checkout/sessions') {
            $id = $params['client_reference_id'];
            $this->checkouts[] = [$params, $headers];
            if ($this->failCheckout) {
                return [json_encode(['error' => ['type' => 'invalid_request_error', 'code' => 'amount_too_small', 'message' => 'Fixture amount too small']]), 400, []];
            }
            return [json_encode(['id' => 'cs_test_' . $id, 'object' => 'checkout.session',
                'url' => 'https://checkout.stripe.com/c/pay/cs_test_' . $id]), 200, []];
        }
        if ($method === 'post' && $absUrl === 'https://api.stripe.com/v1/refunds') {
            $this->refunds[] = [$params, $headers];
            return [json_encode(refundEvent($params['metadata']['namingo_payment'], 'pending', $params['amount'])), 200, []];
        }
        throw new RuntimeException('Unexpected Stripe API call.');
    }
};
ApiRequestor::setHttpClient($mock);
$panel = new PanelController($pdo, Twig::create($root . '/panel/views'), new PanelApi(new Client()));
$checks = 0;

function check(bool $condition, string $message): void
{
    global $checks;
    if (!$condition) {
        throw new RuntimeException($message);
    }
    ++$checks;
}

function request(string $path, ?array $form = null, bool $csrf = true): Response
{
    global $panel;
    if ($form !== null && $csrf) {
        $form['csrf'] = $_SESSION['csrf'];
    }
    $request = (new ServerRequest($form === null ? 'GET' : 'POST', 'http://localhost' . $path, [], '', '1.1', ['REMOTE_ADDR' => '192.0.2.10']))
        ->withParsedBody($form);
    return $panel->handle($request, new Response());
}

function signedEvent(string $type, array $object, bool $valid = true, bool $live = false): Response
{
    global $panel;
    $payload = Util::json(['id' => 'evt_' . Util::uuid(), 'object' => 'event', 'type' => $type,
        'livemode' => $live, 'data' => ['object' => $object]]);
    $timestamp = time();
    $signature = 't=' . $timestamp . ',v1=' . hash_hmac('sha256', $timestamp . '.' . $payload, $valid ? 'whsec_mock' : 'wrong');
    $request = new ServerRequest('POST', 'http://localhost/payments/stripe/webhook', [
        'Content-Type' => 'application/json', 'Stripe-Signature' => $signature,
    ], $payload);
    // Simulate Slim inspecting the JSON without changing the raw request bytes.
    (string) $request->getBody();
    return $panel->handle($request, new Response());
}

function sessionEvent(string $id, int $minor, string $status = 'paid'): array
{
    return ['id' => 'cs_test_' . $id, 'object' => 'checkout.session', 'mode' => 'payment', 'client_reference_id' => $id,
        'payment_intent' => 'pi_' . $id, 'metadata' => ['namingo_payment' => $id], 'payment_status' => $status,
        'amount_total' => $minor, 'currency' => 'eur'];
}

function refundEvent(string $id, string $status, int $minor): array
{
    return ['id' => 're_' . $id, 'object' => 'refund', 'payment_intent' => 'pi_' . $id,
        'metadata' => ['namingo_payment' => $id], 'status' => $status, 'amount' => $minor, 'currency' => 'eur'];
}

function value(string $sql, array $params = []): mixed
{
    global $pdo;
    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);
    return $stmt->fetchColumn();
}

function balance(string $credit, string $held = '0.0000'): bool
{
    global $customer;
    return value("SELECT CONCAT(available_balance, ':', held_balance) FROM wallets WHERE reseller_id = ?", [$customer]) === $credit . ':' . $held;
}

function order(string $name, bool $available = true): string
{
    global $pdo, $customer;
    $id = Util::uuid();
    $form = ['key' => $id, 'action' => 'create', 'domains' => $name];
    check(request('/domains', $form)->getHeaderLine('Location') === '/orders/' . $id, 'Registration opens a durable review');
    check(request('/domains', $form)->getHeaderLine('Location') === '/orders/' . $id, 'Registration submit is idempotent');
    $review = Domains::order($pdo, $customer, $id);
    Ledger::completeJob($pdo, $review['data']['check'], 'succeeded',
        ['domains' => [['name' => $name, 'avail' => $available]]], 1000);
    return $id;
}

function checkoutOrder(string $id): string
{
    check(str_starts_with(request('/orders/' . $id, ['action' => 'stripe'])->getHeaderLine('Location'), 'https://checkout.stripe.com/'), 'Order redirects to hosted Stripe Checkout');
    return value('SELECT id FROM wallet_payments WHERE order_id = ?', [$id]);
}

function finishOrder(string $id, string $status): void
{
    global $pdo, $customer;
    Domains::tick($pdo);
    $row = Domains::order($pdo, $customer, $id);
    $step = end($row['data']['steps']);
    Ledger::completeJob($pdo, $step['job_uuid'], $status, ['name' => $row['domainname']], $status === 'succeeded' ? 1000 : 2302);
    Domains::tick($pdo);
}

try {
    $pdo->exec(file_get_contents($root . '/database/schema.sql'));
    $password = 'test wallet payment password';
    $hash = password_hash($password, PASSWORD_ARGON2ID);
    $pdo->beginTransaction();
    $customer = Auth::createAccount($pdo, 'customer', $hash, 'EUR');
    $other = Auth::createAccount($pdo, 'other', $hash, 'EUR');
    $pdo->commit();
    $registry = Util::uuid();
    [$nonce, $cipher] = Crypto::encrypt('{}', 'registry-config:' . $registry);
    $pdo->prepare("INSERT INTO registries (id, name, profile, config_nonce, config_cipher) VALUES (?, 'Test registry', 'generic', ?, ?)")
        ->execute([$registry, $nonce, $cipher]);
    $pdo->prepare("INSERT INTO registry_tlds (registry_id, tld) VALUES (?, 'com')")->execute([$registry]);
    $pdo->prepare('INSERT INTO reseller_registries (reseller_id, registry_id) VALUES (?, ?)')->execute([$customer, $registry]);
    $pdo->prepare("INSERT INTO reseller_tlds (reseller_id, registry_id, tld) VALUES (?, ?, 'com')")->execute([$customer, $registry]);
    $pdo->prepare("INSERT INTO registry_prices (registry_id, command, tld, period, amount, currency)
        VALUES (?, 'domain.create', 'com', 1, 10, 'EUR')")->execute([$registry]);

    PanelSession::login(Auth::login($pdo, 'customer', $password, '192.0.2.1'));
    check(str_contains((string) request('/wallet')->getBody(), 'Add funds with Stripe'), 'Reseller sees Stripe top-ups');
    check(str_contains((string) request('/domains')->getBody(), 'Create at configured prices'), 'Reseller keeps existing direct provisioning form');
    $gateway = new StripeGateway('sk_test_mock', 'whsec_mock');
    check($gateway->minorUnits('12.3400', 'EUR') === 1234 && $gateway->minorUnits('500.0000', 'JPY') === 500, 'Exact minor-unit conversion for standard and zero-decimal currencies');
    try {
        $gateway->minorUnits('1.0001', 'EUR');
        throw new RuntimeException('Fractional Stripe units accepted');
    } catch (ApiException $e) {
        check($e->errorCode === 'checkout_precision', 'Fractional Stripe units rejected without rounding');
    }
    $_ENV['APP_ENV'] = 'production';
    check(!StripeGateway::enabled(), 'Test Stripe payments cannot credit a production wallet');
    $_ENV['APP_ENV'] = 'local';

    $deposit = Util::uuid();
    $topup = ['reference' => $deposit, 'amount' => '12.34'];
    check(request('/wallet/checkout', $topup, false)->getStatusCode() === 403, 'Deposit requires CSRF');
    check(str_starts_with(request('/wallet/checkout', $topup)->getHeaderLine('Location'), 'https://checkout.stripe.com/'), 'Wallet payment opens Stripe Checkout');
    check(request('/wallet/checkout', $topup)->getStatusCode() === 303 && count($mock->checkouts) === 1, 'Repeated submission reuses the same session');
    check($mock->checkouts[0][0]['line_items'][0]['price_data']['unit_amount'] === 1234, 'Gateway receives server-side amount');
    check(str_contains(implode(' ', $mock->checkouts[0][1]), 'namingo-checkout-' . $deposit), 'Checkout retries use a stable Stripe key');
    check(request('/wallet/checkout', array_replace($topup, ['amount' => '15']))->getStatusCode() === 409, 'Payment reference cannot change amount');
    check(request('/payments/' . $deposit)->getStatusCode() === 200 && balance('0.0000'), 'Browser return does not credit funds');
    $event = sessionEvent($deposit, 1234);
    check(signedEvent('checkout.session.completed', $event, valid: false)->getStatusCode() === 400 && balance('0.0000'), 'Invalid webhook signature does not credit funds');
    check(signedEvent('checkout.session.completed', $event, live: true)->getStatusCode() === 400, 'Live and test events cannot cross');
    check(signedEvent('checkout.session.completed', sessionEvent($deposit, 1234, 'unpaid'))->getStatusCode() === 204 && balance('0.0000'), 'Unpaid completion does not credit funds');
    check(signedEvent('checkout.session.completed', sessionEvent($deposit, 4500))->getStatusCode() === 409 && balance('0.0000'), 'Webhook amount must match');
    check(signedEvent('checkout.session.completed', array_replace($event, ['id' => 'cs_test_wrong']))->getStatusCode() === 409, 'Webhook session must match');
    check(signedEvent('checkout.session.completed', $event)->getStatusCode() === 204 && balance('12.3400'), 'Verified Checkout payment credits the wallet');
    check(signedEvent('checkout.session.async_payment_succeeded', $event)->getStatusCode() === 204 && balance('12.3400')
        && (int) value("SELECT COUNT(*) FROM ledger_entries WHERE deposit_id = ? AND kind = 'deposit'", [$deposit]) === 1, 'Different success events credit exactly once');

    $_ENV['PLATFORM_MODE'] = 'registrar';
    $walletOrder = order('wallet.com');
    check(request('/orders/' . $walletOrder, ['action' => 'wallet'])->getStatusCode() === 303, 'Customer can buy directly with existing wallet credit');
    finishOrder($walletOrder, 'succeeded');
    check(balance('2.3400') && Domains::order($pdo, $customer, $walletOrder)['status'] === 'succeeded', 'Successful wallet-funded order charges the existing ledger');
    $actor = ['id' => $customer, 'role' => 1];
    Domains::tick($pdo);
    $walletDomain = Domains::owned($pdo, $actor, $registry, 'wallet.com');
    $walletOps = Domains::operations($pdo, $actor, null, $walletDomain);
    $walletSync = $walletOps[0];
    check($walletSync['data']['action'] === 'sync' && $walletSync['status'] === 'queued',
        'The worker queues a separate info refresh without a domain page visit');
    Ledger::completeJob($pdo, $walletSync['data']['steps'][0]['job_uuid'], 'rejected', ['message' => 'Info temporarily unavailable'], 2400);
    Domains::tick($pdo);
    check(Domains::order($pdo, $customer, $walletOrder)['status'] === 'succeeded' && balance('2.3400'),
        'An info refresh rejection cannot fail the order or alter its wallet charge');
    check(!Domains::needsInitialSync(Domains::operations($pdo, $actor, null, $walletDomain)),
        'An attempted refresh prevents another automatic lookup on each visit');

    $pdo->prepare('DELETE FROM panel_domain_operations WHERE id = ?')->execute([$walletSync['id']]);
    check(request('/domains/' . $registry . '/wallet.com')->getStatusCode() === 200
        && (int) value("SELECT COUNT(*) FROM panel_domain_operations WHERE domainname = 'wallet.com' AND order_price IS NULL") === 1,
        'Opening a domain registered before this change queues its missing refresh');

    $unavailable = order('unavailable.com', false);
    $before = count($mock->checkouts);
    request('/orders/' . $unavailable, ['action' => 'stripe']);
    check(count($mock->checkouts) === $before, 'Unavailable names cannot open Checkout');
    $direct = order('direct.com');
    request('/orders/' . $direct, ['action' => 'wallet']);
    check(Domains::order($pdo, $customer, $direct)['status'] === 'review', 'Insufficient wallet leaves the order reviewable');
    $pay = checkoutOrder($direct);
    Domains::tick($pdo);
    check(Domains::order($pdo, $customer, $direct)['status'] === 'checkout' && balance('2.3400'), 'Checkout requires verified funding before provisioning');
    check(signedEvent('checkout.session.completed', sessionEvent($pay, 1000))->getStatusCode() === 204 && balance('12.3400'), 'Order payment credits wallet before EPP work');
    finishOrder($direct, 'succeeded');
    check(balance('2.3400') && (int) value("SELECT COUNT(*) FROM object_ownership WHERE object_name = 'direct.com' AND active = 1") === 1, 'Paid order uses the existing domain registration job');
    Domains::tick($pdo);
    $directDomain = Domains::owned($pdo, $actor, $registry, 'direct.com');
    $directOps = Domains::operations($pdo, $actor, null, $directDomain);
    $directInfo = $directOps[0]['data']['steps'][0];
    check($directInfo['command'] === 'domain.info' && $directInfo['status'] === 'queued',
        'Stripe-funded orders also queue the info refresh');
    $expiry = (new DateTimeImmutable('now', new DateTimeZone('UTC')))->modify('+1 year')->format('Y-m-d');
    $_ENV['DNS_PROVIDER'] = 'Bunny';
    $_ENV['DNS_NAMESERVERS'] = 'ns1.example.net,ns2.example.net';
    Ledger::completeJob($pdo, $directInfo['job_uuid'], 'succeeded', [
        'name' => 'direct.com', 'exDate' => $expiry, 'ns' => ['ns1.example.net', 'ns2.example.net'],
    ], 1000);
    Domains::tick($pdo);
    Domains::tick($pdo);
    $domainHtml = (string) request('/domains/' . $registry . '/direct.com')->getBody();
    check(str_contains($domainHtml, $expiry) && str_contains($domainHtml, 'Renew at configured price')
        && str_contains($domainHtml, '/dns/' . $registry . '/direct.com'),
        'The registry snapshot populates expiry, renewal and managed DNS controls');
    check((int) value("SELECT COUNT(*) FROM panel_domain_operations WHERE domainname = 'direct.com' AND order_price IS NULL") === 1,
        'Repeated worker ticks and page visits leave only one post-registration refresh');
    check(signedEvent('checkout.session.completed', sessionEvent($pay, 1000))->getStatusCode() === 204 && balance('2.3400'), 'Webhook replay cannot restart or recredit completed order');

    $failed = order('taken-later.com');
    $failedPay = checkoutOrder($failed);
    signedEvent('checkout.session.completed', sessionEvent($failedPay, 1000));
    finishOrder($failed, 'rejected');
    check((int) value("SELECT COUNT(*) FROM panel_domain_operations WHERE domainname = 'taken-later.com' AND order_price IS NULL") === 0,
        'A rejected registration never schedules a registry-info refresh');
    check(balance('12.3400') && str_contains((string) request('/orders/' . $failed)->getBody(), 'Refund to original payment method'), 'Definitive rejection releases funds and offers original-payment refund');
    request('/payments/' . $failedPay, ['action' => 'refund']);
    check(count($mock->refunds) === 1 && balance('2.3400', '10.0000'), 'Pending refund reserves credit before contacting Stripe');
    request('/payments/' . $failedPay, ['action' => 'refund']);
    check(count($mock->refunds) === 1, 'Known pending refund is never submitted again');
    $refund = refundEvent($failedPay, 'succeeded', 1000);
    check(signedEvent('refund.updated', $refund)->getStatusCode() === 204 && balance('2.3400'), 'Confirmed refund settles the wallet hold');
    check(signedEvent('refund.updated', $refund)->getStatusCode() === 204 && balance('2.3400')
        && (int) value("SELECT COUNT(*) FROM ledger_entries WHERE deposit_id = ? AND kind = 'charge'", [$failedPay]) === 0, 'Refund replay is safe and excluded from domain invoices');

    $repriced = order('repriced.com');
    $repricedPay = checkoutOrder($repriced);
    $pdo->exec('UPDATE registry_prices SET amount = 12');
    signedEvent('checkout.session.completed', sessionEvent($repricedPay, 1000));
    Domains::tick($pdo);
    check(Domains::order($pdo, $customer, $repriced)['status'] === 'rejected' && balance('12.3400'), 'A changed price neither charges extra nor loses the payment');
    request('/payments/' . $repricedPay, ['action' => 'refund']);
    check(signedEvent('refund.failed', refundEvent($repricedPay, 'failed', 1000))->getStatusCode() === 204 && balance('12.3400'), 'Failed gateway refund releases its wallet reservation');

    $expired = order('expired.com');
    $expiredPay = checkoutOrder($expired);
    check(signedEvent('checkout.session.expired', sessionEvent($expiredPay, 1200, 'unpaid'))->getStatusCode() === 204
        && Domains::order($pdo, $customer, $expired)['status'] === 'review' && balance('12.3400'), 'Expired checkout can be replaced and never credits the wallet');
    $mock->failCheckout = true;
    request('/orders/' . $expired, ['action' => 'stripe']);
    check(Domains::order($pdo, $customer, $expired)['status'] === 'review', 'Definitively invalid Checkout amount does not strand the order in payment');
    PanelSession::login(Auth::login($pdo, 'other', $password, '192.0.2.2'));
    check(request('/orders/' . $failed)->getStatusCode() === 404 && request('/payments/' . $deposit)->getStatusCode() === 404, 'Other accounts cannot read orders or payments');
    echo "PASS: $checks payment assertions\n";
} finally {
    $pdo = null;
    $adminDb->exec("DROP DATABASE `$db`");
    session_destroy();
    foreach (glob($sessionRoot . '/*') ?: [] as $file) {
        unlink($file);
    }
    rmdir($sessionRoot);
}
