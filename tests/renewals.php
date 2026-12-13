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
use Namingo\ResellerApi\{ApiException, Auth, Crypto, Db, DomainRenewals, Domains, EppWorker, Ledger, PanelApi, PanelController, PanelSession, Util};
use Nyholm\Psr7\{Response, ServerRequest};
use PHPMailer\PHPMailer\PHPMailer;
use Slim\Views\Twig;

$root = dirname(__DIR__);
require $root . '/vendor/autoload.php';
$dsn = getenv('TEST_MYSQL_DSN') ?: 'mysql:host=127.0.0.1;port=3306';
$dbUser = getenv('TEST_MYSQL_USER') ?: 'root';
$dbPassword = getenv('TEST_MYSQL_PASSWORD') ?: '';
$options = [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC, PDO::ATTR_EMULATE_PREPARES => false];
$adminDb = new PDO($dsn, $dbUser, $dbPassword, $options);
$db = 'reseller_renewals_' . bin2hex(random_bytes(6));
$adminDb->exec("CREATE DATABASE `$db`");
$pdo = new PDO($dsn . ';dbname=' . $db, $dbUser, $dbPassword, $options);
$sessionRoot = sys_get_temp_dir() . '/' . $db;
$_ENV = array_replace($_ENV, [
    'APP_ENV' => 'local', 'PANEL_ORIGIN' => 'http://localhost:8100', 'PANEL_SESSION_DIR' => $sessionRoot,
    'APP_MASTER_KEY' => 'base64:' . base64_encode(random_bytes(32)), 'PLATFORM_MODE' => 'reseller',
    'PANEL_MAIL_FROM' => 'renewals@example.test', 'SMTP_HOST' => 'localhost', 'SMTP_SECURITY' => 'none', 'INVOICING_ENABLED' => '0',
]);
PanelSession::start($root);
$panel = new PanelController($pdo, Twig::create($root . '/panel/views'), new PanelApi(new Client()));
$checks = 0;
$mail = [];
$logs = [];
$failMonth = true;
$renewals = new DomainRenewals($pdo, static function (PHPMailer $message) use (&$mail, &$failMonth): bool {
    if ($failMonth && str_contains($message->Subject, 'month.com')) {
        $failMonth = false;
        return false;
    }
    $mail[$message->Subject][] = [$message->getToAddresses()[0][0], $message->Body];
    return true;
}, static function (array $entry) use (&$logs): void {
    $logs[] = $entry;
});

function check(bool $ok, string $message): void
{
    global $checks;
    if (!$ok) {
        throw new RuntimeException($message);
    }
    ++$checks;
}

function value(string $sql, array $params = []): mixed
{
    global $pdo;
    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);
    return $stmt->fetchColumn();
}

function request(string $path, ?array $form = null, bool $csrf = true): Response
{
    global $panel;
    if ($form !== null && $csrf) {
        $form['csrf'] = $_SESSION['csrf'];
    }
    return $panel->handle((new ServerRequest($form === null ? 'GET' : 'POST', 'http://localhost:8100' . $path))
        ->withParsedBody($form), new Response());
}

function registerFixture(string $owner, string $name, ?int $daysToExpiry = null): ?string
{
    global $pdo, $registry;
    $pdo->prepare("INSERT INTO object_ownership (reseller_id, registry_id, object_type, object_name, active)
        VALUES (?, ?, 'domain', ?, 1)")->execute([$owner, $registry, $name]);
    if ($daysToExpiry === null) {
        return null;
    }
    $expiry = gmdate('Y-m-d', time() + $daysToExpiry * 86400);
    $job = Ledger::createJob($pdo, $owner, $registry, 'domain.info', 'fixture-' . Util::uuid(), ['domainname' => $name]);
    Ledger::completeJob($pdo, $job['job_id'], 'succeeded', ['name' => $name, 'exDate' => $expiry . 'T00:00:00Z'], 1000);
    return $expiry;
}

try {
    $schema = file_get_contents($root . '/database/schema.sql');
    $previousSchema = strstr($schema, "ALTER TABLE resellers\n    ADD COLUMN IF NOT EXISTS auto_renew_domains", true);
    check(is_string($previousSchema), 'Fixture can install the previous schema without renewal automation');
    $pdo->exec($previousSchema);
    $password = 'fixture renewal password';
    $pdo->beginTransaction();
    $owner = Auth::createAccount($pdo, 'owner-user', password_hash($password, PASSWORD_ARGON2ID), 'EUR', 'owner@example.test');
    $poor = Auth::createAccount($pdo, 'other-user', password_hash($password, PASSWORD_ARGON2ID), 'EUR', 'other@example.test');
    $pdo->commit();
    $pdo->exec($schema);
    $pdo->exec($schema);
    check((int) value("SELECT COUNT(*) FROM schema_migrations WHERE version = '017_domain_renewals'") === 1,
        'The renewal schema upgrade can be repeated');
    $registry = Util::uuid();
    // Reserve a local port without listening so connection attempts fail before an EPP write.
    $closedEndpoint = stream_socket_server('tcp://127.0.0.1:0', $errno, $error, STREAM_SERVER_BIND);
    if ($closedEndpoint === false) {
        throw new RuntimeException($error);
    }
    $port = (int) substr(strrchr(stream_socket_get_name($closedEndpoint, false), ':'), 1);
    [$nonce, $cipher] = Crypto::encrypt(Util::json([
        'connection' => ['host' => '127.0.0.1', 'port' => $port, 'timeout' => 3],
        'login' => ['clID' => 'fixture', 'pw' => 'fixture'],
    ]), 'registry-config:' . $registry);
    (new ReflectionProperty(Db::class, 'pdo'))->setValue(null, $pdo);
    $pdo->prepare("INSERT INTO registries (id, name, profile, config_nonce, config_cipher) VALUES (?, 'Test registry', 'generic', ?, ?)")
        ->execute([$registry, $nonce, $cipher]);
    $pdo->prepare("INSERT INTO registry_tlds (registry_id, tld) VALUES (?, 'com')")->execute([$registry]);
    foreach ([$owner, $poor] as $account) {
        $pdo->prepare('INSERT INTO reseller_registries (registry_id, reseller_id) VALUES (?, ?)')->execute([$registry, $account]);
        $pdo->prepare("INSERT INTO reseller_tlds (registry_id, reseller_id, tld) VALUES (?, ?, 'com')")->execute([$registry, $account]);
    }
    $pdo->prepare("INSERT INTO registry_prices (registry_id, command, tld, period, amount, currency)
        VALUES (?, 'domain.renew', 'com', 1, 10, 'EUR')")->execute([$registry]);
    $pdo->prepare('UPDATE wallets SET available_balance = 30 WHERE reseller_id = ?')->execute([$owner]);
    $expiry = registerFixture($owner, 'renew.com', 5);
    registerFixture($owner, 'month.com', 30);
    registerFixture($owner, 'expired.com', -1);
    registerFixture($owner, 'unknown-expiry.com');
    registerFixture($poor, 'poor.com', 6);

    PanelSession::login(Auth::login($pdo, 'owner-user', $password, '192.0.2.1'));
    $url = '/domains/' . $registry . '/renew.com';
    check((int) value('SELECT auto_renew_domains FROM resellers WHERE id = ?', [$owner]) === 0, 'Renewal is opt-in for existing or new accounts');
    check(request('/account', ['auto_renew' => '1'], false)->getStatusCode() === 403, 'Changing account preferences requires CSRF');
    check(str_contains((string) request('/account')->getBody(), 'Automatic domain renewal')
        && request('/account', ['auto_renew' => '1'])->getStatusCode() === 303, 'Resellers can choose their account-wide default');
    check(request($url, ['action' => 'auto-renew', 'auto_renew' => '0'])->getStatusCode() === 403, 'Reseller mode rejects a per-domain override');
    $pdo->exec("UPDATE object_ownership SET auto_renew_override = 0 WHERE object_name = 'renew.com'");
    $pdo->prepare('UPDATE resellers SET auto_renew_domains = 1 WHERE id = ?')->execute([$poor]);

    $renewals->run();
    $job = value("SELECT job_id FROM domain_renewal_cycles WHERE domainname = 'renew.com'");
    check(is_string($job) && Ledger::fetchJob($pdo, $job, $owner)['price'] === '10.0000', 'Reseller auto-renewal ignores a stored registrar override and queues the configured one-year price');
    check(value('SELECT held_balance FROM wallets WHERE reseller_id = ?', [$owner]) === '10.0000'
        && value('SELECT billing_cycle FROM epp_jobs WHERE id = ?', [$job]) === 'monthly', 'Automatic reseller renewal makes a wallet hold for monthly accounting');
    check((int) value("SELECT COUNT(*) FROM epp_jobs WHERE idempotency_key LIKE 'expiry-refresh-%'") === 1, 'Cron queues a read-only sync for an existing domain with no tracked expiry');
    check(value("SELECT failure_code FROM domain_renewal_cycles WHERE domainname = 'poor.com'") === 'insufficient_funds'
        && value("SELECT job_id FROM domain_renewal_cycles WHERE domainname = 'poor.com'") === null,
        'Insufficient funds never queue a registry write');
    check(isset($mail['Domain expired · expired.com'], $mail['Domain renewal reminder · poor.com'], $mail['Automatic renewal postponed · poor.com'])
        && $mail['Domain expired · expired.com'][0][0] === 'owner@example.test', 'Before-expiry and expired notices go to the domain account, with a separate low-balance notice');
    check(!isset($mail['Domain renewal reminder · month.com'])
        && value("SELECT month_notice_at FROM domain_renewal_cycles WHERE domainname = 'month.com'") === null,
        'A failed SMTP attempt leaves the reminder eligible for retry');
    $pdo->exec("UPDATE domain_renewal_cycles SET notice_retry_at = UTC_TIMESTAMP(6) WHERE domainname = 'month.com'");
    $renewals->run();
    $renewals->run();
    check(count($mail['Domain renewal reminder · month.com']) === 1 && count($mail['Domain renewal reminder · poor.com']) === 1,
        'Repeated cron runs retry failed delivery and skip sent reminders');
    check(count(array_filter($logs, static fn (array $log): bool => $log['event'] === 'automatic_renewal_deferred'
        && $log['reason'] === 'insufficient_funds')) === 1, 'A wallet failure is logged and delayed before retry');

    check(EppWorker::process($job)['status'] === 'queued'
        && (int) value('SELECT TIMESTAMPDIFF(MINUTE, UTC_TIMESTAMP(6), next_attempt_at) FROM epp_jobs WHERE id = ?', [$job]) >= 55
        && value('SELECT last_error FROM epp_jobs WHERE id = ?', [$job]) === 'registry_connection_failed',
        'The EPP worker requeues the same automatic renewal after a confirmed pre-write connection failure');
    $renewals->run();
    check(value("SELECT job_id FROM domain_renewal_cycles WHERE domainname = 'renew.com'") === $job
        && (int) value("SELECT COUNT(*) FROM epp_jobs WHERE command = 'domain.renew' AND reseller_id = ?", [$owner]) === 1
        && value('SELECT held_balance FROM wallets WHERE reseller_id = ?', [$owner]) === '10.0000',
        'Retrying reuses the same cycle, job and wallet hold without reserving funds twice');
    $pdo->prepare('UPDATE epp_jobs SET next_attempt_at = UTC_TIMESTAMP(6) WHERE id = ?')->execute([$job]);
    check(EppWorker::process($job)['status'] === 'queued', 'The same attempt remains retryable after a second pre-write failure');

    $later = gmdate('Y-m-d', strtotime($expiry . ' +1 year UTC'));
    Ledger::completeJob($pdo, $job, 'succeeded', ['name' => 'renew.com', 'exDate' => $later], 1000);
    $renewals->run();
    check(count($mail['Domain renewed · renew.com']) === 1
        && value("SELECT domain_expires_on FROM object_ownership WHERE object_name = 'renew.com'") === $later
        && value('SELECT available_balance FROM wallets WHERE reseller_id = ?', [$owner]) === '20.0000',
        'Successful renewal charges once and stores the confirmed new expiry');
    check(str_contains((string) request($url)->getBody(), $later), 'The panel displays a renewal expiry from the ledger job');
    $pdo->prepare('UPDATE wallets SET available_balance = 15 WHERE reseller_id = ?')->execute([$poor]);
    $pdo->exec("UPDATE domain_renewal_cycles SET retry_at = UTC_TIMESTAMP(6) WHERE domainname = 'poor.com'");
    $renewals->run();
    $rejected = value("SELECT job_id FROM domain_renewal_cycles WHERE domainname = 'poor.com'");
    Ledger::completeJob($pdo, $rejected, 'rejected', ['error' => 'fixture_registry_rejection'], 2304);
    $renewals->run();
    $renewals->run();
    check(count($mail['Automatic renewal failed · poor.com']) === 1 && value('SELECT available_balance FROM wallets WHERE reseller_id = ?', [$poor]) === '15.0000'
        && (int) value("SELECT COUNT(*) FROM epp_jobs WHERE command = 'domain.renew' AND reseller_id = ?", [$poor]) === 1,
        'Registry rejection is reported, releases the hold and never retries the same expiry');

    check((int) value('SELECT renewal_reminders FROM resellers WHERE id = ?', [$owner]) === 1
        && str_contains((string) request('/account')->getBody(), 'send renewal and expiration notices to your customers yourself'),
        'Reminder emails default on and resellers see the responsibility warning');
    check(request('/account', ['renewal_reminders' => '0'], false)->getStatusCode() === 403
        && request('/account', ['renewal_reminders' => '0'])->getStatusCode() === 303,
        'Only a valid reseller form can turn off reminders');
    registerFixture($owner, 'muted-reminder.com', 12);
    registerFixture($owner, 'muted-expiry.com', -1);
    $mutedRenewExpiry = registerFixture($owner, 'muted-renewal.com', 4);
    registerFixture($poor, 'other-expiry.com', -1);
    $renewals->run();
    $mutedRenew = value("SELECT job_id FROM domain_renewal_cycles WHERE domainname = 'muted-renewal.com'");
    check(!isset($mail['Domain renewal reminder · muted-reminder.com'], $mail['Domain expired · muted-expiry.com'])
        && isset($mail['Domain expired · other-expiry.com']) && is_string($mutedRenew),
        'Opt-out suppresses only the reseller’s scheduled reminders and preserves auto-renewal');
    Ledger::completeJob($pdo, $mutedRenew, 'succeeded', ['name' => 'muted-renewal.com',
        'exDate' => gmdate('Y-m-d', strtotime($mutedRenewExpiry . ' +1 year UTC'))], 1000);
    $renewals->run();
    check(isset($mail['Domain renewed · muted-renewal.com']), 'Operational renewal results still go to the account');

    $_ENV['PLATFORM_MODE'] = 'registrar';
    check(!str_contains((string) request('/account')->getBody(), 'id="renewal-reminders"')
        && request('/account', ['renewal_reminders' => '0'])->getStatusCode() === 403,
        'Registrar mode neither displays nor accepts the reseller reminder switch');
    $renewals->run();
    check(isset($mail['Domain renewal reminder · muted-reminder.com'], $mail['Domain expired · muted-expiry.com']),
        'Registrar reminders ignore an opt-out stored in reseller mode');
    $switchUrl = '/domains/' . $registry . '/override.com';
    $otherUrl = '/domains/' . $registry . '/exception.com';
    $overrideExpiry = registerFixture($owner, 'override.com', 4);
    registerFixture($owner, 'exception.com', 4);
    check(str_contains((string) request($switchUrl)->getBody(), 'Follow my account default')
        && request($otherUrl, ['action' => 'auto-renew', 'auto_renew' => '0'])->getStatusCode() === 303,
        'Registrar customers can turn off auto-renewal for one domain');
    // Opening the domain also starts the panel's existing full details sync.
    $panelSync = value("SELECT job_id FROM object_ownership WHERE object_name = 'override.com'");
    Ledger::completeJob($pdo, $panelSync, 'succeeded', ['name' => 'override.com', 'exDate' => $overrideExpiry], 1000);
    Domains::tick($pdo);
    check(request($switchUrl, ['action' => 'auto-renew', 'auto_renew' => 'default'])->getStatusCode() === 303
        && value("SELECT auto_renew_override FROM object_ownership WHERE object_name = 'override.com'") === null,
        'Registrar customers can restore the inherited preference');
    check(request('/account', ['auto_renew' => '0'])->getStatusCode() === 303
        && request($switchUrl, ['action' => 'auto-renew', 'auto_renew' => '1'])->getStatusCode() === 303,
        'A registrar domain can opt in even when the account default is off');
    registerFixture($owner, 'checkout.com', 3);
    $checkoutUrl = '/domains/' . $registry . '/checkout.com';
    $checkout = Util::uuid();
    request($checkoutUrl, ['action' => 'auto-renew', 'auto_renew' => '1']);
    check(request($checkoutUrl, ['key' => $checkout, 'action' => 'renew', 'years' => '1'])->getHeaderLine('Location') === '/orders/' . $checkout,
        'Customer can open a manual checkout for an auto-renewing domain');
    $pdo->prepare("UPDATE panel_domain_operations SET status = 'checkout' WHERE id = ?")->execute([$checkout]);
    $pdo->exec("UPDATE object_ownership SET expiry_refresh_at = NULL WHERE object_name = 'checkout.com'");
    $renewals->run();
    check(value("SELECT job_id FROM object_ownership WHERE object_name = 'checkout.com'") === null
        && value("SELECT job_id FROM domain_renewal_cycles WHERE domainname = 'checkout.com'") === null,
        'Checkout blocks both an automatic renewal and a background expiry refresh');
    $pending = value("SELECT job_id FROM domain_renewal_cycles WHERE domainname = 'override.com'");
    check(is_string($pending) && value('SELECT billing_cycle FROM epp_jobs WHERE id = ?', [$pending]) === 'purchase'
        && value("SELECT job_id FROM domain_renewal_cycles WHERE domainname = 'exception.com'") === null,
        'Registrar schedules only the enabled domain and preserves purchase billing');
    $pdo->prepare("UPDATE epp_jobs SET status = 'processing' WHERE id = ?")->execute([$pending]);
    Ledger::completeJob($pdo, $pending, 'rejected', ['error' => 'price_changed'], null, renewalNotSent: true);
    $renewals->run();
    check(value("SELECT job_id FROM domain_renewal_cycles WHERE domainname = 'override.com'") === null
        && value('SELECT held_balance FROM wallets WHERE reseller_id = ?', [$owner]) === '0.0000',
        'A pre-write price rejection releases the hold and waits for approval');
    request($switchUrl, ['action' => 'auto-renew', 'auto_renew' => '1']);
    $renewals->run();
    $previous = $pending;
    $pending = value("SELECT job_id FROM domain_renewal_cycles WHERE domainname = 'override.com'");
    $renewals->run();
    check(is_string($pending) && $pending !== $previous
        && value("SELECT job_id FROM domain_renewal_cycles WHERE domainname = 'override.com'") === $pending
        && value('SELECT held_balance FROM wallets WHERE reseller_id = ?', [$owner]) === '10.0000',
        'Reapproval queues a fresh renewal exactly once for the same expiry');
    $jobRecord = ['id' => $pending, 'reseller_id' => $owner, 'registry_id' => $registry];
    try {
        DomainRenewals::confirmDispatchExpiry($pdo, $jobRecord, 'override.com', $overrideExpiry,
            ['name' => 'override.com', 'code' => 1000, 'exDate' => $later]);
        check(false, 'The worker must reject a different live expiry');
    } catch (ApiException $e) {
        check($e->errorCode === 'expiry_changed'
            && value("SELECT domain_expires_on FROM object_ownership WHERE object_name = 'override.com'") === $later,
            'The dispatch check refuses a second renewal when the live expiry changed');
    }
    DomainRenewals::confirmDispatchExpiry($pdo, $jobRecord, 'override.com', $overrideExpiry,
        ['name' => 'override.com', 'code' => 1000, 'exDate' => $overrideExpiry]);
    check(request($switchUrl, ['action' => 'auto-renew', 'auto_renew' => '0'])->getStatusCode() === 303,
        'Customers can turn automatic renewal off while a job awaits dispatch');
    try {
        DomainRenewals::requireAutomaticTarget($pdo, $owner, $registry, 'override.com', $overrideExpiry);
        check(false, 'The dispatch check honored the updated opt-out');
    } catch (ApiException $e) {
        check($e->errorCode === 'auto_renewal_changed', 'The dispatch check detects a changed preference before the registry write');
    }
    check(EppWorker::process($pending)['status'] === 'rejected'
        && value('SELECT held_balance FROM wallets WHERE reseller_id = ?', [$owner]) === '0.0000',
        'An opt-out before dispatch ends the attempt and releases the hold');
    fclose($closedEndpoint);

    echo "PASS: $checks renewal automation assertions\n";
} finally {
    $pdo = null;
    $adminDb->exec("DROP DATABASE `$db`");
    session_destroy();
    foreach (glob($sessionRoot . '/*') ?: [] as $file) {
        unlink($file);
    }
    rmdir($sessionRoot);
}
