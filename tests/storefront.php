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
use Namingo\ResellerApi\{Admin, Auth, CommandCatalog, Domains, PanelApi, PanelController, PanelSession, PublicDomainChecks, Queue, Storefront, Util};
use Nyholm\Psr7\{Response, ServerRequest};
use PHPMailer\PHPMailer\PHPMailer;
use Slim\Views\Twig;

$root = dirname(__DIR__);
require $root . '/vendor/autoload.php';
$dsn = getenv('TEST_MYSQL_DSN') ?: 'mysql:host=127.0.0.1;port=3306';
$user = getenv('TEST_MYSQL_USER') ?: 'root';
$pass = getenv('TEST_MYSQL_PASSWORD') ?: '';
$options = [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC, PDO::ATTR_EMULATE_PREPARES => false];
$adminDb = new PDO($dsn, $user, $pass, $options);
$db = 'reseller_storefront_' . bin2hex(random_bytes(6));
$adminDb->exec("CREATE DATABASE `$db`");
$pdo = new PDO($dsn . ';dbname=' . $db, $user, $pass, $options);
$sessionDir = sys_get_temp_dir() . '/' . $db;
$_ENV['APP_MASTER_KEY'] = 'base64:' . base64_encode(random_bytes(32));
$_ENV['APP_ENV'] = 'local';
$_ENV['PANEL_ORIGIN'] = 'http://localhost';
$_ENV['PANEL_SESSION_DIR'] = $sessionDir;
$_ENV['PANEL_MAIL_FROM'] = 'panel@example.test';
$_ENV['SMTP_HOST'] = 'localhost';
$_ENV['SMTP_SECURITY'] = 'none';
$_ENV['PANEL_REGISTRATION_CURRENCY'] = 'EUR';
$_ENV['INVOICING_ENABLED'] = '0';
PanelSession::start($root);

$checks = 0;
$cookie = [];
$mailBody = '';
$password = 'storefront customer password';
$view = Twig::create($root . '/panel/views');

function check(bool $condition, string $message): void
{
    global $checks;
    if (!$condition) {
        throw new RuntimeException($message);
    }
    ++$checks;
}

function request(string $url, ?array $form = null, bool $csrf = true): Response
{
    global $pdo, $view, $cookie, $mailBody;
    $panel = new PanelController($pdo, $view, new PanelApi(new Client()), static function (PHPMailer $mail) use (&$mailBody): bool {
        $mailBody = $mail->Body;
        return true;
    });
    parse_str((string) parse_url($url, PHP_URL_QUERY), $query);
    if ($form !== null && $csrf) {
        $form['csrf'] = $_SESSION['csrf'];
    }
    $req = (new ServerRequest($form === null ? 'GET' : 'POST', 'http://localhost' . $url,
        $form === null ? [] : ['Origin' => 'http://localhost'], '', '1.1', ['REMOTE_ADDR' => '192.0.2.25']))
        ->withQueryParams($query)->withParsedBody($form)->withCookieParams($cookie);
    return $panel->handle($req, new Response());
}

function field(Response $response, string $name): string
{
    preg_match('/name="' . preg_quote($name, '/') . '"[^>]* value="([^"]*)"/', (string) $response->getBody(), $match);
    return $match[1] ?? '';
}

try {
    $pdo->exec(file_get_contents($root . '/database/schema.sql'));
    $_ENV['PLATFORM_MODE'] = 'reseller';
    check(request('/')->getHeaderLine('Location') === '/login' && request('/search')->getStatusCode() === 404,
        'Reseller mode retains the private panel');
    $_ENV['PLATFORM_MODE'] = 'registrar';
    check(request('/search')->getStatusCode() === 404 && request('/pricing')->getStatusCode() === 404
        && request('/cart')->getStatusCode() === 404, 'Registrar storefront is gated on enabled public TLDs');

    $pdo->beginTransaction();
    $admin = Auth::createAccount($pdo, 'registrar-admin', password_hash($password, PASSWORD_ARGON2ID), 'EUR', 'admin@example.test');
    $pdo->prepare('UPDATE resellers SET role = 0 WHERE id = ?')->execute([$admin]);
    $pdo->commit();
    $config = '{"connection":{"host":"registry.invalid"},"login":{"clID":"test","pw":"test"}}';
    $registry = Admin::perform($pdo, $admin, 'registry.save', ['profile' => 'generic', 'name' => 'Storefront registry', 'config_json' => $config], '192.0.2.26');
    foreach (['test', 'co.test', 'hidden.test'] as $tld) {
        Admin::perform($pdo, $admin, 'tld.save', ['registry_id' => $registry, 'tld' => $tld, 'enabled' => '1'], '192.0.2.26');
    }
    $global = CommandCatalog::GLOBAL_PRICE_UUID;
    Admin::savePrice($pdo, $registry, $global, 'domain.create', 'test', 1, '12.50', 'EUR');
    Admin::savePrice($pdo, $registry, $global, 'domain.create', 'co.test', 2, '21.50', 'EUR');
    Admin::savePrice($pdo, $registry, $global, 'domain.create', 'hidden.test', 1, '17.50', 'EUR');
    Admin::savePrice($pdo, $registry, $global, 'domain.renew', 'test', 1, '14.50', 'EUR');
    Admin::savePrice($pdo, $registry, $admin, 'domain.create', 'test', 1, '19.99', 'EUR');
    $pdo->exec("UPDATE registries SET signup_public = 1; UPDATE registry_tlds SET signup_public = 1 WHERE tld <> 'hidden.test'");
    check(request('/')->getHeaderLine('Location') === '/search', 'Guests land on search after publishing a TLD');
    $pricing = (string) request('/pricing')->getBody();
    check(str_contains($pricing, '1, 2 years') && str_contains($pricing, '12.50 EUR') && str_contains($pricing, '14.50 EUR')
        && !str_contains($pricing, 'hidden.test') && !str_contains($pricing, '19.99'), 'Pricing shows public global rates with suffix fallback');
    check(request('/search', ['domain' => 'acme.co.test'], csrf: false)->getStatusCode() === 403, 'Guest search requires CSRF');
    check(request('/search', ['domain' => 'acme.co.test'])->getHeaderLine('Location') === '/search', 'Guest can search an exact domain and suggestions');
    $statuses = json_decode((string) request('/search?status=1')->getBody(), true);
    check($statuses === ['acme.co.test' => 'pending', 'acme.test' => 'pending'], 'Only public priced names are queued');
    check(request('/cart', ['action' => 'add', 'domain' => 'acme.co.test', 'years' => '2'])->getStatusCode() === 422,
        'Cart requires a confirmed public availability check');
    $task = null;
    check(Queue::tick($pdo, static function (array $job) use (&$task): int {
        $task = $job;
        return 1;
    }) === 1 && $task['kind'] === 'public-domain-check' && PublicDomainChecks::inflight($pdo),
        'Queue batches guest name checks in a bounded read-only task');

    // Simulated registry availability for the cart and logged-in registration flow.
    $pdo->exec("UPDATE public_domain_checks SET result = 'available', dispatch_id = NULL, dispatched_until = NULL");
    check(str_contains((string) request('/search')->getBody(), '21.50 EUR'), 'Search shows the exact price for each supported term');
    check(str_contains((string) request('/search')->getBody(), 'Add to cart'), 'Available search results render the cart action');
    $added = request('/cart', ['action' => 'add', 'domain' => 'acme.co.test', 'years' => '2']);
    check($added->getHeaderLine('Location') === '/cart' && str_contains($added->getHeaderLine('Set-Cookie'), 'SameSite=Lax'),
        'Guest cart can be used after an email verification navigation');
    $cartToken = explode('=', explode(';', $added->getHeaderLine('Set-Cookie'))[0], 2)[1];
    check(Storefront::readCart('x' . $cartToken) === [], 'Cart cookie rejects tampering');
    $cookie = [Storefront::cookieName() => $cartToken];
    check(str_contains((string) request('/cart')->getBody(), 'Create an account'), 'Guest cart offers new account and sign-in paths');

    check(request('/register', ['email' => 'acme@example.test'])->getStatusCode() === 303, 'Signup sends verification email');
    preg_match('/[?]token=([A-Za-z0-9_-]+)/', $mailBody, $match);
    PanelSession::clear(); // Opening an email link can start a new strict authentication session.
    $verify = '/verify-email?token=' . $match[1];
    $form = request($verify);
    $verified = request('/verify-email', ['token' => $match[1], 'username' => 'acmecustomer',
        'password' => $password, 'password_confirm' => $password, 'accepted_terms' => '1', 'accepted_privacy' => '1',
        'policy_revision' => field($form, 'policy_revision')]);
    check($verified->getHeaderLine('Location') === '/login', 'Verification leaves the existing signup flow intact');
    check(request('/login', ['username' => 'acmecustomer', 'password' => $password])->getHeaderLine('Location') === '/cart',
        'New customer signs in and returns to the same cart');

    $register = request('/domains?cart=acme.co.test');
    check(field($register, 'domains') === 'acme.co.test' && field($register, 'years') === '2', 'Cart prefills the domain and selected term');
    $key = field($register, 'key');
    $prepared = request('/domains', ['key' => $key, 'action' => 'create', 'cart_domain' => 'acme.co.test', 'domains' => 'tampered.test', 'years' => '1']);
    check($prepared->getHeaderLine('Location') === '/orders/' . $key, 'Cart hands off to the existing order review');
    $owner = PanelSession::user($pdo);
    $order = Domains::order($pdo, $owner['id'], $key);
    check($order['domainname'] === 'acme.co.test' && (int) $order['data']['years'] === 2 && $order['order_price'] === '21.5000',
        'Authenticated quote uses the cart selection and the ledger price');
    check(str_contains($prepared->getHeaderLine('Set-Cookie'), 'Max-Age=0'), 'Reviewed domain is removed from the cart');

    PanelSession::clear();
    for ($i = 0; $i < 24; $i++) {
        request('/search', ['domain' => 'acme.co.test']);
    }
    check(request('/search', ['domain' => 'acme.co.test'])->getStatusCode() === 429, 'Repeat searches are rate limited');
    $_ENV['PLATFORM_MODE'] = 'reseller';
    check(request('/pricing')->getStatusCode() === 404 && request('/cart')->getStatusCode() === 404, 'Storefront closes in reseller mode even with a populated cart');
} finally {
    session_write_close();
    foreach (glob($sessionDir . '/sess_*') ?: [] as $file) {
        unlink($file);
    }
    rmdir($sessionDir);
    $adminDb->exec("DROP DATABASE `$db`");
}
echo "PASS: $checks public storefront assertions\n";
