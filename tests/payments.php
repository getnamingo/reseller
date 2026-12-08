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
use Namingo\ResellerApi\{ApiException, Auth, Crypto, Domains, Ledger, Lifecycle, PanelApi, PanelController, PanelData, PanelSession, StripeGateway, Transfers, Util};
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
        VALUES (?, 'domain.create', 'com', 1, 10, 'EUR'), (?, 'domain.renew', 'com', 2, 18, 'EUR'),
            (?, 'domain.transfer', 'com', 1, 7, 'EUR')")->execute([$registry, $registry, $registry]);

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

    $_ENV['DNS_NAMESERVERS'] = 'NS2.example.net., ns1.example.net';
    check(!str_contains((string) request('/domains')->getBody(), 'name="nameserver_mode"'),
        'Reseller registration keeps its existing form with DNS defaults configured');
    $_ENV['PLATFORM_MODE'] = 'registrar';
    $registration = (string) request('/domains')->getBody();
    check(str_contains($registration, 'name="nameserver_mode" value="registrar" checked')
        && str_contains($registration, 'name="nameserver_mode" value="custom"')
        && str_contains($registration, '<li>ns1.example.net</li>') && str_contains($registration, '<li>ns2.example.net</li>'),
        'Registrar registration shows the normalized defaults and offers a custom option');
    check(str_contains($registration, 'name="registry_fields[reg_pers]"') && str_contains($registration, 'name="registry_fields[nsid]"')
        && !str_contains($registration, 'name="native"'), 'Registration shows dedicated registry fields');

    $dnsOrder = ['key' => Util::uuid(), 'action' => 'create', 'domains' => 'default-dns.com',
        'nameserver_mode' => 'registrar', 'ns1' => 'ignored.example.net', 'ipv4_1' => 'invalid', 'registry_fields' => ['tld' => 'com']];
    check(request('/domains', $dnsOrder)->getHeaderLine('Location') === '/orders/' . $dnsOrder['key'], 'Configured defaults can be submitted for review');
    $steps = Domains::order($pdo, $customer, $dnsOrder['key'])['data']['steps'];
    $params = end($steps)['params'];
    check($params['nss'] === ['ns1.example.net', 'ns2.example.net']
        && $steps[1]['params']['ipaddress'] === '' && $params['tld'] === 'com', 'The saved plan uses configured nameservers and the named registry field');

    $customDns = ['key' => Util::uuid(), 'action' => 'create', 'domains' => 'custom-dns.com',
        'nameserver_mode' => 'custom', 'ns1' => 'custom.example.net', 'ipv4_1' => '192.0.2.10'];
    check(request('/domains', $customDns)->getHeaderLine('Location') === '/orders/' . $customDns['key'], 'Custom nameservers can be submitted for review');
    $steps = Domains::order($pdo, $customer, $customDns['key'])['data']['steps'];
    check(end($steps)['params']['nss'] === ['custom.example.net'] && $steps[1]['params']['ipaddress'] === '192.0.2.10',
        'The custom choice preserves manual nameservers and glue');

    $_ENV['DNS_NAMESERVERS'] = '';
    $registration = (string) request('/domains')->getBody();
    check(!str_contains($registration, 'name="nameserver_mode"') && str_contains($registration, 'name="ns1"'),
        'Without DNS defaults the original manual fields are rendered');
    check(request('/domains', $dnsOrder)->getHeaderLine('Location') === '/orders/' . $dnsOrder['key']
        && request('/domains', array_replace($dnsOrder, ['key' => Util::uuid()]))->getStatusCode() === 422,
        'Existing orders keep their saved nameservers and a new request cannot use removed defaults');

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
    check(str_contains($domainHtml, $expiry) && str_contains($domainHtml, 'Review renewal')
        && str_contains($domainHtml, '/dns/' . $registry . '/direct.com'),
        'The registry snapshot populates expiry, renewal and managed DNS controls');
    check((int) value("SELECT COUNT(*) FROM panel_domain_operations WHERE domainname = 'direct.com' AND order_price IS NULL") === 1,
        'Repeated worker ticks and page visits leave only one post-registration refresh');
    check(signedEvent('checkout.session.completed', sessionEvent($pay, 1000))->getStatusCode() === 204 && balance('2.3400'), 'Webhook replay cannot restart or recredit completed order');

    $domainUrl = '/domains/' . $registry . '/direct.com';
    $renewal = Util::uuid();
    $form = ['action' => 'renew', 'years' => '2', 'key' => $renewal, 'native' => '{"domainname":"other.com","regperiod":1}'];
    $reviewUrl = '/orders/' . $renewal;
    check(request($domainUrl, $form, false)->getStatusCode() === 403, 'Renewal review requires CSRF');
    check(request($domainUrl, $form)->getHeaderLine('Location') === $reviewUrl
        && request($domainUrl, $form)->getHeaderLine('Location') === $reviewUrl, 'Renewal review is durable and idempotent');
    $renewalPage = (string) request($reviewUrl)->getBody();
    check(str_contains($renewalPage, 'Domain renewal') && str_contains($renewalPage, '18.0000 EUR')
        && str_contains($renewalPage, 'Pay by card') && !str_contains($renewalPage, 'Add funds to wallet'),
        'A customer can review the full renewal price and pay by card with insufficient wallet credit');
    $alternative = Util::uuid();
    check(request($domainUrl, array_replace($form, ['key' => $alternative]))->getHeaderLine('Location') === '/orders/' . $alternative,
        'A second browser tab can open a separate review before funding');

    $renewalPay = checkoutOrder($renewal);
    $checkout = end($mock->checkouts)[0]['line_items'][0]['price_data'];
    check($checkout['product_data']['name'] === 'Domain renewal' && $checkout['unit_amount'] === 1800, 'Stripe uses the server-side renewal term price');
    $before = count($mock->checkouts);
    request('/orders/' . $alternative, ['action' => 'stripe']);
    check(count($mock->checkouts) === $before, 'A second quote cannot start payment while the first checkout is open');
    Domains::tick($pdo);
    check((int) value("SELECT COUNT(*) FROM epp_jobs WHERE command = 'domain.renew'") === 0 && balance('2.3400'), 'Renewal has no registry write before verified payment');
    $renewalEvent = sessionEvent($renewalPay, 1800);
    signedEvent('checkout.session.completed', $renewalEvent);
    signedEvent('checkout.session.async_payment_succeeded', $renewalEvent);
    check(balance('20.3400'), 'Renewal payment credits the ledger once');
    finishOrder($renewal, 'succeeded');
    $renewalOrder = Domains::order($pdo, $customer, $renewal);
    $renewalStep = $renewalOrder['data']['steps'][0];
    check($renewalStep['command'] === 'domain.renew' && $renewalStep['params']['regperiod'] === 2
        && $renewalStep['params']['domainname'] === 'direct.com' && balance('2.3400'),
        'A paid renewal charges once for the reviewed term and the owned domain');
    check(str_contains((string) request($reviewUrl)->getBody(), 'Domain renewed'), 'Successful renewal opens the managed domain');
    Domains::tick($pdo);
    $renewalSync = Domains::operations($pdo, $actor, null, $directDomain)[0]['data']['steps'][0];
    Ledger::completeJob($pdo, $renewalSync['job_uuid'], 'rejected', [], 2400);
    Domains::tick($pdo);
    request('/orders/' . $alternative, ['action' => 'stripe']);
    check(count($mock->checkouts) === $before, 'A stale expiry cannot fund another renewal after success, even when the refresh fails');

    $transfer = Util::uuid();
    $transferForm = ['key' => $transfer, 'action' => 'checkout', 'domains' => 'moving.com', 'auth_code' => 'Transfer,Secret',
        'registry_fields' => ['newAuthInfo' => 'Typed-New-Secret', 'tld' => 'com']];
    $transferFormHtml = (string) request('/transfers')->getBody();
    check(str_contains($transferFormHtml, 'Review transfer') && substr_count($transferFormHtml, 'name="registry_fields[newAuthInfo]"') >= 2
        && !str_contains($transferFormHtml, 'name="native"'), 'Registrar checkout and bulk transfer use registry-specific fields');
    check(request('/transfers', array_replace($transferForm, ['auth_code' => '']))->getStatusCode() === 422, 'Required transfer authorization is validated before payment');
    check(request('/transfers', array_replace($transferForm, ['domains' => 'direct.com']))->getStatusCode() === 409, 'An already managed domain cannot be quoted for transfer');
    check(request('/transfers', $transferForm)->getHeaderLine('Location') === '/orders/' . $transfer
        && request('/transfers', $transferForm)->getHeaderLine('Location') === '/orders/' . $transfer, 'Transfer review is idempotent');
    check(request('/transfers', array_replace($transferForm, ['auth_code' => 'Changed']))->getStatusCode() === 409,
        'Reused transfer keys cannot replace the reviewed authorization code');
    $transferPage = (string) request('/orders/' . $transfer)->getBody();
    check(str_contains($transferPage, 'Domain transfer') && str_contains($transferPage, '7.0000 EUR')
        && !str_contains($transferPage, 'Transfer,Secret') && !str_contains($transferPage, 'Typed-New-Secret'),
        'Transfer review shows the configured price and omits authorization codes');
    $transferPay = checkoutOrder($transfer);
    $checkout = end($mock->checkouts)[0]['line_items'][0]['price_data'];
    check($checkout['product_data']['name'] === 'Domain transfer' && $checkout['unit_amount'] === 700, 'Stripe checkout identifies the transfer');
    Domains::tick($pdo);
    check((int) value("SELECT COUNT(*) FROM domain_transfers WHERE domainname = 'moving.com'") === 0, 'Transfer is queued only after the webhook');
    signedEvent('checkout.session.completed', sessionEvent($transferPay, 700));
    Domains::tick($pdo);
    $transferStep = Domains::order($pdo, $customer, $transfer)['data']['steps'][0];
    $transferJob = $transferStep['job_uuid'];
    check($transferStep['params']['authInfoPw'] === 'Transfer,Secret' && $transferStep['params']['newAuthInfo'] === 'Typed-New-Secret'
        && balance('2.3400', '7.0000'), 'Transfer preserves the auth code and registry fields and reserves the full quoted amount');
    $observation = ['code' => 1000, 'name' => 'moving.com', 'reID' => 'REGISTRAR', 'reDate' => gmdate('Y-m-d\TH:i:s\Z')];
    Ledger::completeJob($pdo, $transferJob, 'pending', ['code' => 1001, 'trStatus' => 'pending', 'name' => 'moving.com'], 1001);
    Domains::tick($pdo);
    check(balance('2.3400', '7.0000') && Transfers::actions(Transfers::get($pdo, $actor, $transferJob)) === ['query', 'cancel']
        && str_contains((string) request('/orders/' . $transfer)->getBody(), 'View transfer status'), 'Pending Stripe transfer retains its hold and remains manageable');
    $transferRow = PanelData::rows($pdo, 'SELECT * FROM epp_jobs WHERE id = ?', [$transferJob])[0];
    check(Lifecycle::settle($pdo, $transferRow, $observation + ['trStatus' => 'serverApproved'], 'REGISTRAR'), 'Existing registry reconciliation confirms the transfer');
    Domains::tick($pdo);
    check(balance('2.3400') && Domains::order($pdo, $customer, $transfer)['status'] === 'succeeded'
        && str_contains((string) request('/orders/' . $transfer)->getBody(), 'Domain transferred'), 'Approved transfer settles and appears on the order page');
    check(str_contains((string) request('/orders')->getBody(), 'Domain renewal')
        && str_contains((string) request('/orders')->getBody(), 'Domain transfer'), 'Order history distinguishes purchases');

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
    $pdo->exec("UPDATE registry_prices SET amount = 12 WHERE command = 'domain.create'");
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
    $mock->failCheckout = false;
    $cancelled = Util::uuid();
    check(request('/transfers', array_replace($transferForm, ['key' => $cancelled, 'domains' => 'cancelled.com']))
        ->getHeaderLine('Location') === '/orders/' . $cancelled, 'Another transfer can be reviewed');
    $cancelledPay = checkoutOrder($cancelled);
    signedEvent('checkout.session.completed', sessionEvent($cancelledPay, 700));
    Domains::tick($pdo);
    $cancelledJob = Domains::order($pdo, $customer, $cancelled)['data']['steps'][0]['job_uuid'];
    Ledger::completeJob($pdo, $cancelledJob, 'pending', ['code' => 1001, 'trStatus' => 'pending'], 1001);
    $cancelledRow = PanelData::rows($pdo, 'SELECT * FROM epp_jobs WHERE id = ?', [$cancelledJob])[0];
    Lifecycle::settle($pdo, $cancelledRow, array_replace($observation, ['name' => 'cancelled.com', 'trStatus' => 'clientCancelled']), 'REGISTRAR');
    Domains::tick($pdo);
    check(balance('19.3400') && str_contains((string) request('/orders/' . $cancelled)->getBody(), 'Refund to original payment method'),
        'Definitively cancelled transfer releases the hold and offers a refund');
    request('/payments/' . $cancelledPay, ['action' => 'refund']);
    signedEvent('refund.updated', refundEvent($cancelledPay, 'succeeded', 700));
    check(balance('12.3400') && str_contains((string) request('/orders/' . $cancelled)->getBody(), 'Refunded to the original payment method'),
        'Transfer refund returns funds through the existing settlement path');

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
