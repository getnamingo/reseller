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
use Namingo\ResellerApi\{Admin, ApiException, Auth, Crypto, Domains, InvoiceDocument, InvoiceMailer, Invoices, InvoiceStorage,
    Ledger, PanelApi, PanelController, PanelSession, Util};
use Nyholm\Psr7\{Response, ServerRequest};
use PHPMailer\PHPMailer\PHPMailer;
use Slim\Views\Twig;

$root = dirname(__DIR__);
require $root . '/vendor/autoload.php';
$dsn = getenv('TEST_MYSQL_DSN') ?: 'mysql:host=127.0.0.1;port=3306';
$dbUser = getenv('TEST_MYSQL_USER') ?: 'root';
$dbPassword = getenv('TEST_MYSQL_PASSWORD') ?: '';
$options = [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
    PDO::ATTR_EMULATE_PREPARES => false, PDO::ATTR_STRINGIFY_FETCHES => true];
$adminDb = new PDO($dsn, $dbUser, $dbPassword, $options);
$db = 'reseller_purchases_' . bin2hex(random_bytes(6));
$adminDb->exec("CREATE DATABASE `$db`");
$pdo = new PDO($dsn . ';dbname=' . $db, $dbUser, $dbPassword, $options);
$work = sys_get_temp_dir() . '/' . $db;
mkdir($work, 0750);
mkdir($work . '/data', 0750);
$_ENV = array_replace($_ENV, [
    'APP_MASTER_KEY' => 'base64:' . base64_encode(random_bytes(32)), 'APP_ENV' => 'local', 'PANEL_ORIGIN' => 'http://localhost',
    'PANEL_SESSION_DIR' => $work . '/sessions', 'DATA_DIRECTORY' => $work . '/data', 'PLATFORM_MODE' => 'registrar',
    'INVOICING_ENABLED' => '1', 'INVOICE_SELLER_NAME' => 'Example Registrar', 'INVOICE_SELLER_COMPANY_NUMBER' => '12345',
    'INVOICE_SELLER_VAT_NUMBER' => 'TEST-VAT', 'INVOICE_SELLER_ADDRESS' => '10 Example Street', 'INVOICE_SELLER_CITY' => 'Sofia',
    'INVOICE_SELLER_POSTCODE' => '1000', 'INVOICE_SELLER_COUNTRY' => 'BG', 'INVOICE_SELLER_EMAIL' => 'billing@example.test',
    'INVOICE_SELLER_TAX_CURRENCY' => 'EUR', 'SMTP_HOST' => 'localhost', 'SMTP_SECURITY' => 'none',
    'INVOICE_B2C_TAX_RULES' => '{"BG":{"rate":"20.00","document":"receipt"},"FR":{"rate":"10.00","document":"invoice"}}',
]);
PanelSession::start($root);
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

function request(string $path, ?array $input = null): Response
{
    global $panel;
    if ($input !== null) {
        $input['csrf'] = $_SESSION['csrf'];
    }
    $request = new ServerRequest($input === null ? 'GET' : 'POST', 'http://localhost' . $path, [], '', '1.1', ['REMOTE_ADDR' => '192.0.2.1']);
    return $panel->handle($request->withParsedBody($input), new Response());
}

function denied(callable $action, string $code): void
{
    try {
        $action();
    } catch (ApiException $e) {
        check($e->errorCode === $code, 'Expected ' . $code . ' but got ' . $e->errorCode);
        return;
    }
    check(false, 'Expected ' . $code);
}

function value(string $sql, array $params = []): mixed
{
    global $pdo;
    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);
    return $stmt->fetchColumn();
}

function cli(array $arguments): array
{
    global $root, $dsn, $db, $cliUser, $cliPassword;
    parse_str(str_replace(';', '&', substr($dsn, 6)), $connection);
    $env = array_replace(getenv(), $_ENV, [
        'DB_HOST' => $connection['host'] ?? '127.0.0.1', 'DB_PORT' => $connection['port'] ?? '3306',
        'DB_SOCKET' => $connection['unix_socket'] ?? '', 'DB_NAME' => $db,
        'DB_USER' => $cliUser, 'DB_PASSWORD' => $cliPassword,
        // Reuse the runner's PHP extensions even when PHP_BINARY bypasses a CLI wrapper.
        'PHPRC' => php_ini_loaded_file() ?: '',
    ]);
    $process = proc_open([PHP_BINARY, $root . '/bin/invoicing.php', ...$arguments],
        [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, $root, $env);
    $out = stream_get_contents($pipes[1]);
    $err = stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    return [proc_close($process), $out, $err];
}

$cliUser = $dbUser;
$cliPassword = $dbPassword;
$temporaryUser = null;
try {
    if ($cliPassword === '') {
        // The deployed CLI requires credentials even when a local test root login does not.
        $cliUser = 'invoice_cli_' . bin2hex(random_bytes(5));
        $cliPassword = bin2hex(random_bytes(16));
        $adminDb->exec("CREATE USER '$cliUser'@'%' IDENTIFIED BY '$cliPassword'");
        $temporaryUser = $cliUser;
        $adminDb->exec("GRANT SELECT, INSERT, UPDATE ON `$db`.* TO '$cliUser'@'%'");
    }
    $pdo->exec(file_get_contents($root . '/database/schema.sql'));
    $password = 'purchase-invoice test password';
    $hash = password_hash($password, PASSWORD_ARGON2ID);
    $pdo->beginTransaction();
    $buyer = Auth::createAccount($pdo, 'customer', $hash, 'EUR', 'initial@example.test', 'individual');
    $other = Auth::createAccount($pdo, 'other', $hash, 'EUR');
    $pdo->commit();
    $pdo->prepare('UPDATE wallets SET available_balance = 100 WHERE reseller_id = ?')->execute([$buyer]);
    $registry = Util::uuid();
    [$nonce, $cipher] = Crypto::encrypt('{}', 'registry-config:' . $registry);
    $pdo->prepare("INSERT INTO registries (id, name, profile, config_nonce, config_cipher) VALUES (?, 'Registry', 'generic', ?, ?)")
        ->execute([$registry, $nonce, $cipher]);
    $pdo->prepare("INSERT INTO registry_tlds (registry_id, tld) VALUES (?, 'com')")->execute([$registry]);
    $pdo->prepare('INSERT INTO reseller_registries (reseller_id, registry_id) VALUES (?, ?)')->execute([$buyer, $registry]);
    $pdo->prepare("INSERT INTO reseller_tlds (reseller_id, registry_id, tld) VALUES (?, ?, 'com')")->execute([$buyer, $registry]);
    $pdo->prepare("INSERT INTO registry_prices (registry_id, command, tld, period, amount, currency)
        VALUES (?, 'domain.create', 'com', 1, 12, 'EUR'), (?, 'domain.renew', 'com', 1, 22, 'EUR')")->execute([$registry, $registry]);

    PanelSession::login(Auth::login($pdo, 'customer', $password, '192.0.2.10'));
    $form = (string) request('/account/billing')->getBody();
    check(str_contains($form, 'Individual billing details') && str_contains($form, 'name="display_name"')
        && !str_contains($form, 'name="company"') && str_contains($form, 'initial@example.test'), 'Individual form uses legal name and email with no company fields');
    $actor = ['id' => $buyer, 'role' => 1, 'currency' => 'EUR'];
    denied(fn () => Domains::prepareOrder($pdo, $actor, ['key' => Util::uuid(), 'domains' => 'example.com']), 'billing_incomplete');
    $details = ['billing_type' => 'individual', 'display_name' => 'Test Individual', 'billing_email' => 'buyer@example.test',
        'address' => '21 Personal Street', 'billing_city' => 'Sofia', 'country_code' => 'BG'];
    check(request('/account/billing', $details + ['invoice_tax_mode' => 'reverse_charge', 'invoice_vat_rate' => '0'])->getStatusCode() === 303,
        'Customer saves their individual profile without a company or a postal code');
    check(value('SELECT company FROM resellers WHERE id = ?', [$buyer]) === ''
        && value('SELECT invoice_tax_mode FROM resellers WHERE id = ?', [$buyer]) === 'unconfigured', 'Customer cannot override the tax rule');

    $rules = $_ENV['INVOICE_B2C_TAX_RULES'];
    $ratesFile = session_save_path() . '/eu-vat-rates.json';
    $rateData = Util::json(['BG' => [
        ['effective_from' => '2035-01-01T00:00:00+00:00', 'rates' => ['standard' => 25]],
        ['effective_from' => '2020-01-01T00:00:00+00:00', 'rates' => ['standard' => 19.5]],
    ]]);
    file_put_contents($ratesFile, $rateData);
    $_ENV['INVOICE_B2C_TAX_RULES'] = '{}';
    $billing = Invoices::purchaseBilling($pdo, $buyer);
    check($billing['buyer']['invoice_vat_rate'] === '19.50' && $billing['document_type'] === 'invoice',
        'EU billing uses the effective standard rate and defaults to an invoice');
    $_ENV['INVOICE_B2C_TAX_RULES'] = '{"BG":{"document":"receipt"}}';
    $billing = Invoices::purchaseBilling($pdo, $buyer);
    check($billing['buyer']['invoice_vat_rate'] === '19.50' && $billing['document_type'] === 'receipt',
        'A receipt preference can use the automatic rate');
    $_ENV['INVOICE_B2C_TAX_RULES'] = '{"BG":{"rate":null}}';
    denied(fn () => Invoices::purchaseBilling($pdo, $buyer), 'billing_tax_invalid');

    Admin::updateAccount($pdo, $buyer, ['country_code' => 'GB']);
    $_ENV['INVOICE_B2C_TAX_RULES'] = '{}';
    denied(fn () => Invoices::purchaseBilling($pdo, $buyer), 'billing_country_unconfigured');
    $_ENV['INVOICE_B2C_TAX_RULES'] = '{"GB":{"rate":"20.00"}}';
    check(Invoices::purchaseBilling($pdo, $buyer)['buyer']['invoice_vat_rate'] === '20.00',
        'An explicit rate enables purchases from a non-EU billing country');
    Admin::updateAccount($pdo, $buyer, ['country_code' => 'BG']);

    session_write_close();
    $_ENV['RUNTIME_DIR'] = $work . '/runtime';
    $_ENV['INVOICE_B2C_TAX_RULES'] = '{}';
    denied(fn () => Invoices::purchaseBilling($pdo, $buyer), 'billing_vat_rates_unavailable');
    mkdir($_ENV['RUNTIME_DIR'], 0700);
    file_put_contents($_ENV['RUNTIME_DIR'] . '/eu-vat-rates.json', $rateData);
    check(Invoices::purchaseBilling($pdo, $buyer)['buyer']['invoice_vat_rate'] === '19.50',
        'Non-panel callers use the private runtime cache');
    PanelSession::start($root);

    $_ENV['INVOICE_B2C_TAX_RULES'] = '{"BG":{"rate":"0.00","document":"receipt"}}';
    denied(fn () => Invoices::purchaseBilling($pdo, $buyer), 'billing_tax_invalid');
    $_ENV['INVOICE_B2C_TAX_RULES'] = '{"BG":{"rate":"0.00","document":"receipt","note":"Test zero rate basis"}}';
    check(Invoices::purchaseBilling($pdo, $buyer)['buyer']['invoice_tax_mode'] === 'zero', 'Explicit zero rate requires and retains its tax basis');
    $_ENV['INVOICE_B2C_TAX_RULES'] = $rules;

    $order = Util::uuid();
    check(request('/domains', ['key' => $order, 'action' => 'create', 'domains' => 'example.com'])->getHeaderLine('Location') === '/orders/' . $order,
        'Registrar order opens its billing review');
    $row = Domains::order($pdo, $buyer, $order);
    Ledger::completeJob($pdo, $row['data']['check'], 'succeeded', ['domains' => [['name' => 'example.com', 'avail' => true]]], 1000);
    $review = (string) request('/orders/' . $order)->getBody();
    check(str_contains($review, 'Net 10.0000 EUR') && str_contains($review, 'VAT 20.00%') && str_contains($review, '2.0000 EUR'),
        'Checkout uses the explicit EU rate in preference to the cached standard rate');

    Admin::updateAccount($pdo, $buyer, ['display_name' => 'Updated Buyer', 'billing_email' => 'new@example.test', 'country_code' => 'FR']);
    $_ENV['INVOICE_B2C_TAX_RULES'] = '{"FR":{"rate":"10.00","document":"invoice"}}';
    $_ENV['INVOICE_SELLER_NAME'] = 'Updated Registrar';
    check(request('/orders/' . $order, ['action' => 'wallet'])->getStatusCode() === 303, 'Reviewed purchase can be funded after profile changes');
    Domains::tick($pdo);
    $row = Domains::order($pdo, $buyer, $order);
    $registerJob = $row['data']['steps'][0]['job_uuid'];
    $storage = new InvoiceStorage(true);
    denied(fn () => Invoices::issuePurchase($pdo, $registerJob, $storage), 'purchase_not_billable');
    Ledger::completeJob($pdo, $registerJob, 'succeeded', ['name' => 'example.com'], 1000);
    Domains::tick($pdo);
    Domains::tick($pdo);
    $syncJob = value("SELECT id FROM epp_jobs WHERE command = 'domain.info'");
    Ledger::completeJob($pdo, $syncJob, 'succeeded', ['name' => 'example.com'], 1000);
    Domains::tick($pdo);

    $renew = Ledger::createJob($pdo, $buyer, $registry, 'domain.renew', 'renew-purchase-test',
        ['domainname' => 'example.com', 'regperiod' => 1])['job_id'];
    Ledger::completeJob($pdo, $renew, 'succeeded', ['name' => 'example.com'], 1000);
    $failed = Ledger::createJob($pdo, $buyer, $registry, 'domain.renew', 'failed-purchase-test',
        ['domainname' => 'example.com', 'regperiod' => 1])['job_id'];
    Ledger::completeJob($pdo, $failed, 'rejected', [], 2400);
    denied(fn () => Invoices::issuePurchase($pdo, $failed, $storage), 'purchase_not_billable');
    denied(fn () => Invoices::issuePurchase($pdo, $syncJob, $storage), 'purchase_not_billable');

    [$status, , $error] = cli(['--no-email']);
    check($status === 0 && (int) value('SELECT COUNT(*) FROM invoices') === 0, 'Monthly command skips registrar mode. ' . $error);
    [$status, , $error] = cli(['--purchases', '--no-email']);
    check($status === 0 && (int) value('SELECT COUNT(*) FROM invoices') === 2, 'Purchase cron issues one document per successful charge on the same date. ' . $error);
    $receipt = Invoices::issuePurchase($pdo, $registerJob, $storage);
    $snapshot = Invoices::decode($receipt);
    check($receipt['document_type'] === 'receipt' && $snapshot['customer']['display_name'] === 'Test Individual'
        && $snapshot['seller']['name'] === 'Example Registrar' && !isset($snapshot['customer']['company_number']),
        'Receipt keeps reviewed buyer, issuer and document type without company details');
    check($snapshot['net'] === '10.0000' && $snapshot['vat'] === '2.0000' && $snapshot['total'] === '12.0000'
        && str_starts_with($storage->read($receipt), '%PDF-'), 'Receipt has exact tax totals and a valid PDF');
    check(!str_contains(InvoiceDocument::party($snapshot['customer']), 'Company no.') &&
        str_contains(InvoiceDocument::emailHtml($snapshot), 'Your purchase receipt'), 'Receipt PDF party and email use individual wording');
    $paidRenewal = Invoices::issuePurchase($pdo, $renew, $storage);
    $renewal = Invoices::decode($paidRenewal);
    check($renewal['document_type'] === 'invoice' && $renewal['customer']['display_name'] === 'Updated Buyer'
        && $renewal['vat'] === '2.0000' && $renewal['total'] === '22.0000', 'Renewal uses the current applicable rule and issues a separate invoice');
    [$status] = cli(['--purchases', '--no-email']);
    check($status === 0 && (int) value('SELECT COUNT(*) FROM invoices') === 2, 'Purchase cron rerun keeps the same document numbers');
    check(InvoiceMailer::deliver($pdo, $receipt['id'], $storage, send: static fn (PHPMailer $message): bool =>
        str_starts_with($message->Subject, 'Receipt ') && str_contains($message->Body, 'Test Individual')
            && $message->getToAddresses() === [['buyer@example.test', 'Test Individual']]), 'Receipts use the original personal name and email in the PDF mailer');
    check(str_contains((string) request('/orders/' . $order)->getBody(), 'href="/invoices/' . $receipt['id'] . '">View receipt')
        && str_contains((string) request('/invoices/' . $receipt['id'])->getBody(), 'RECEIPT'), 'Customer can open the document from their order');
    check(value('SELECT available_balance FROM wallets WHERE reseller_id = ?', [$buyer]) === '66.0000', 'Document generation never debits wallet credit');
    PanelSession::login(Auth::login($pdo, 'other', $password, '192.0.2.11'));
    check(request('/invoices/' . $receipt['id'] . '/pdf')->getStatusCode() === 404, 'Other customers cannot download the purchase PDF');

    $_ENV['PLATFORM_MODE'] = 'reseller';
    Admin::updateAccount($pdo, $buyer, ['billing_type' => 'company', 'company' => 'Example Company', 'company_number' => 'ABC',
        'billing_postcode' => '12345', 'invoice_tax_mode' => 'standard', 'invoice_vat_rate' => '10.00']);
    $month = gmdate('Y-m', strtotime('first day of previous month'));
    [$start] = Invoices::period($month);
    $pdo->prepare('UPDATE resellers SET created_at = ? WHERE id = ?')->execute([$start, $buyer]);
    $pdo->prepare("UPDATE ledger_entries SET created_at = ? WHERE job_id = ? AND kind = 'charge'")->execute([$start, $renew]);
    $monthlyJob = Ledger::createJob($pdo, $buyer, $registry, 'domain.renew', 'monthly-renew-test',
        ['domainname' => 'example.com', 'regperiod' => 1])['job_id'];
    Ledger::completeJob($pdo, $monthlyJob, 'succeeded', ['name' => 'example.com'], 1000);
    $pdo->prepare("UPDATE ledger_entries SET created_at = ? WHERE job_id = ? AND kind = 'charge'")->execute([$start, $monthlyJob]);
    $monthly = Invoices::decode(Invoices::issue($pdo, $buyer, $month, $storage));
    check(count($monthly['lines']) === 1 && $monthly['total'] === '22.0000' && $monthly['customer']['company'] === 'Example Company',
        'Reseller monthly invoice includes company charges without duplicating registrar purchases');

    echo "PASS: $checks purchase invoice assertions\n";
} finally {
    $pdo = null;
    $adminDb->exec("DROP DATABASE `$db`");
    if ($temporaryUser !== null) {
        $adminDb->exec("DROP USER '$temporaryUser'@'%'");
    }
    session_destroy();
    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($work, FilesystemIterator::SKIP_DOTS),
        RecursiveIteratorIterator::CHILD_FIRST) as $entry) {
        $entry->isDir() ? rmdir($entry->getPathname()) : unlink($entry->getPathname());
    }
    rmdir($work);
}
