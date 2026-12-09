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
use Namingo\ResellerApi\{Admin, Auth, PanelApi, PanelController, PanelSession, ValidationEpp};
use Nyholm\Psr7\{Response, ServerRequest};
use PHPMailer\PHPMailer\PHPMailer;
use Slim\Views\Twig;
use Twig\Loader\{ArrayLoader, ChainLoader};

$root = dirname(__DIR__);
require $root . '/vendor/autoload.php';
$dsn = getenv('TEST_MYSQL_DSN') ?: 'mysql:host=127.0.0.1;port=3306';
$user = getenv('TEST_MYSQL_USER') ?: 'root';
$pass = getenv('TEST_MYSQL_PASSWORD') ?: '';
$options = [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC, PDO::ATTR_EMULATE_PREPARES => false];
$adminDb = new PDO($dsn, $user, $pass, $options);
$db = 'reseller_panel_accounts_' . bin2hex(random_bytes(6));
$adminDb->exec("CREATE DATABASE `$db`");
$pdo = new PDO($dsn . ';dbname=' . $db, $user, $pass, $options);
$_ENV['APP_MASTER_KEY'] = 'base64:' . base64_encode(random_bytes(32));
$_ENV['APP_ENV'] = 'local';
$_ENV['PANEL_ORIGIN'] = 'http://localhost';
$_ENV['SMTP_HOST'] = 'localhost';
$_ENV['SMTP_SECURITY'] = 'none';
$_ENV['PANEL_REGISTRATION_CURRENCY'] = 'USD';
$_ENV['PANEL_AUTH_LIMIT_PER_HOUR'] = '8';
$_ENV['PANEL_RESELLER_AUTO_ASSIGN'] = 'false';
$sessionRoot = sys_get_temp_dir() . '/' . $db;
$_ENV['PANEL_SESSION_DIR'] = $sessionRoot;
PanelSession::start($root);

$checks = 0;
$messages = [];
$view = Twig::create($root . '/panel/views');
$custom = new ArrayLoader([]);
$twig = $view->getEnvironment();
$twig->setLoader(new ChainLoader([$custom, $twig->getLoader()]));
$password = 'initial password for a new customer';
$newPassword = 'a different password for recovery';

function check(bool $condition, string $message): void
{
    global $checks;
    if (!$condition) {
        throw new RuntimeException($message);
    }
    ++$checks;
}

function controller(string $mode): PanelController
{
    global $pdo, $view, $messages;
    $_ENV['PLATFORM_MODE'] = $mode;
    return new PanelController($pdo, $view, new PanelApi(new Client()), static function (PHPMailer $email) use (&$messages): bool {
        $messages[] = $email;
        return true;
    });
}

function request(string $path, ?array $form = null, string $ip = '192.0.2.1', bool $csrf = true): Response
{
    global $panel;
    parse_str((string) parse_url($path, PHP_URL_QUERY), $query);
    if ($form !== null && $csrf) {
        $form['csrf'] = $_SESSION['csrf'];
    }
    $headers = $form === null ? [] : ['Origin' => 'http://localhost'];
    $request = (new ServerRequest($form === null ? 'GET' : 'POST', 'http://localhost' . $path, $headers, '', '1.1', ['REMOTE_ADDR' => $ip]))
        ->withQueryParams($query)->withParsedBody($form);
    return $panel->handle($request, new Response());
}

function body(Response $response): string
{
    return (string) $response->getBody();
}

function token(string $endpoint): string
{
    global $messages;
    $email = end($messages);
    check(preg_match('~http://localhost' . $endpoint . '\\?token=([A-Za-z0-9_-]{43})~', $email->Body, $match) === 1, 'Email uses the canonical panel origin and correct endpoint');
    return $match[1];
}

function field(Response $response, string $name): string
{
    preg_match('/name="' . $name . '" value="([^"]+)"/', body($response), $match);
    return $match[1] ?? '';
}

function value(string $sql, array $params = []): mixed
{
    global $pdo;
    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);
    return $stmt->fetchColumn();
}

function createSignup(string $username, string $ip): string
{
    global $password;
    check(request('/register', ['email' => $username . '@example.test'], $ip)->getStatusCode() === 303, 'Signup request sends verification link');
    $token = token('/verify-email');
    $form = request('/verify-email?token=' . $token, ip: $ip);
    check($form->getStatusCode() === 200, 'Verification page renders');
    $data = ['token' => $token, 'username' => $username, 'password' => $password, 'password_confirm' => $password,
        'accepted_terms' => '1', 'accepted_privacy' => '1', 'policy_revision' => field($form, 'policy_revision')];
    check(request('/verify-email', $data, $ip)->getHeaderLine('Location') === '/login', 'Verification completes registration');
    return value('SELECT id FROM resellers WHERE username = ?', [$username]);
}

try {
    $schema = file_get_contents($root . '/database/schema.sql');
    $pdo->exec($schema);
    $pdo->beginTransaction();
    $admin = Auth::createAccount($pdo, 'administrator', password_hash($password, PASSWORD_ARGON2ID), 'EUR', 'legacy@example.test');
    $pdo->prepare('UPDATE resellers SET role = 0 WHERE id = ?')->execute([$admin]);
    $pdo->commit();

    $config = '{"connection":{"host":"registry.invalid"},"login":{"clID":"test","pw":"secret"}}';
    $registries = [];
    foreach (['Public', 'Private', 'Disabled'] as $name) {
        $registry = Admin::perform($pdo, $admin, 'registry.save', ['profile' => 'generic', 'name' => $name, 'config_json' => $config], '192.0.2.2');
        $registries[$name] = $registry;
        Admin::perform($pdo, $admin, 'tld.save', ['registry_id' => $registry, 'tld' => 'com', 'enabled' => '1'], '192.0.2.2');
    }
    // The schema can run against an existing installation without changing its state.
    $pdo->exec('ALTER TABLE registries DROP COLUMN signup_public; ALTER TABLE registry_tlds DROP COLUMN signup_public');
    $pdo->exec($schema);
    check((int) value('SELECT SUM(signup_public) FROM registries') === 0 && (int) value('SELECT SUM(signup_public) FROM registry_tlds') === 0, 'Migration adds opt-in flags with a private default');

    $_ENV['PANEL_MAIL_FROM'] = '';
    $panel = controller('registrar');
    check(request('/register')->getStatusCode() === 404 && !str_contains(body(request('/login')), 'Forgot password?'), 'Account emails require a configured sender');
    check(str_contains(body(request('/terms')), 'Terms of service') && str_contains(body(request('/privacy')), 'Privacy policy'), 'Default policy pages work without SMTP');
    $_ENV['PANEL_MAIL_FROM'] = 'panel@example.test';
    $custom->setTemplate('terms.custom.twig', '<p>Operator terms version one</p>');
    $custom->setTemplate('privacy.custom.twig', '<p>Operator privacy policy</p>');
    $twig->setLoader(new ChainLoader($twig->getLoader()->getLoaders()));
    check(str_contains(body(request('/terms')), 'Operator terms version one') && str_contains(body(request('/privacy')), 'Operator privacy policy'), 'Custom policy templates override defaults');

    PanelSession::login(Auth::login($pdo, 'administrator', $password, '192.0.2.2'));
    foreach ($registries as $name => $registry) {
        $path = '/admin/registries/' . $registry;
        if ($name !== 'Private') {
            check(str_contains(body(request($path)), 'Allow public signup'), 'Registry editor shows signup flag');
            check(request($path, ['action' => 'registry.public', 'enabled' => '1'])->getStatusCode() === 303, 'Admin enables public registry');
        }
        check(request($path . '/tlds', ['action' => 'tld.public', 'tld' => 'com', 'enabled' => '1'])->getStatusCode() === 303, 'Admin enables public TLD');
    }
    $public = $registries['Public'];
    check(request('/admin/registries/' . $registries['Disabled'], ['action' => 'registry.status', 'enabled' => '0'])->getStatusCode() === 303, 'Admin disables an otherwise public registry');
    $path = '/admin/registries/' . $public . '/tlds';
    foreach (['net' => '0', 'org' => '1'] as $tld => $enabled) {
        check(request($path, ['action' => 'tld.save', 'tld' => $tld, 'enabled' => $enabled])->getStatusCode() === 303, 'Admin saves test TLD');
    }
    check(request($path, ['action' => 'tld.public', 'tld' => 'net', 'enabled' => '1'])->getStatusCode() === 303, 'Admin marks a disabled TLD public');
    check(request('/logout', [])->getStatusCode() === 303, 'Admin logs out');

    check(str_contains(body(request('/login')), 'Create a customer account'), 'Registrar shows customer signup');
    check(request('/register', ['email' => 'customer@example.test'], csrf: false)->getStatusCode() === 403 && $messages === [], 'Signup requires CSRF');
    check(request('/register', ['email' => 'customer@example.test'])->getStatusCode() === 303, 'Signup sends email');
    $registration = token('/verify-email');
    check((int) value('SELECT COUNT(*) FROM resellers') === 1, 'Mail request creates no account');
    check(value('SELECT token_hash FROM panel_account_links') === hash('sha256', $registration, true), 'Only a hash of the token is stored');
    check(request('/reset-password?token=' . $registration)->getStatusCode() === 400, 'Signup link cannot reset a password');
    $verify = request('/verify-email?token=' . $registration);
    check($verify->getStatusCode() === 200 && $verify->getHeaderLine('Referrer-Policy') === 'strict-origin'
        && $verify->getHeaderLine('Cache-Control') === 'no-store', 'Signup link page protects token from referrers and caches');
    check((int) value('SELECT COUNT(*) FROM resellers') === 1, 'GET does not consume the signup link');
    $form = ['token' => $registration, 'username' => 'customer', 'password' => $password, 'password_confirm' => $password,
        'accepted_terms' => '1', 'policy_revision' => field($verify, 'policy_revision'), 'role' => '0'];
    check(request('/verify-email', $form)->getStatusCode() === 422, 'Server requires both policy acceptances');
    $form['accepted_privacy'] = '1';
    $terms = '<p>Operator terms version two</p>';
    $custom->setTemplate('terms.custom.twig', $terms);
    $changed = request('/verify-email', $form);
    check($changed->getStatusCode() === 422, 'Signup requires renewed acceptance if policy text changed');
    $form['policy_revision'] = field($changed, 'policy_revision');
    check(request('/verify-email', array_replace($form, ['username' => 'administrator']))->getStatusCode() === 409, 'Existing username cannot be registered');
    check(request('/verify-email', $form)->getHeaderLine('Location') === '/login', 'Verified account is created');
    check(request('/verify-email', $form)->getStatusCode() === 400, 'Verification link can be used only once');

    $customer = value("SELECT id FROM resellers WHERE username = 'customer'");
    check((int) value('SELECT role FROM resellers WHERE id = ?', [$customer]) === 1, 'Signup always creates a role-1 account');
    check(value('SELECT billing_type FROM resellers WHERE id = ?', [$customer]) === 'individual', 'Registrar signups default to individual billing');
    check(value("SELECT CONCAT(currency, ':', available_balance) FROM wallets WHERE reseller_id = ?", [$customer]) === 'USD:0.0000', 'Signup creates an empty wallet in configured currency');
    check(value('SELECT terms_sha256 FROM panel_account_security WHERE reseller_id = ? AND accepted_at IS NOT NULL', [$customer]) === hash('sha256', $terms, true)
        && value('SELECT privacy_sha256 FROM panel_account_security WHERE reseller_id = ?', [$customer]) === hash('sha256', '<p>Operator privacy policy</p>', true), 'Acceptance records both policy hashes');
    check((int) value('SELECT COUNT(*) FROM reseller_registries WHERE reseller_id = ?', [$customer]) === 1
        && value('SELECT registry_id FROM reseller_registries WHERE reseller_id = ?', [$customer]) === $public
        && (int) value('SELECT COUNT(*) FROM reseller_tlds WHERE reseller_id = ?', [$customer]) === 1
        && value('SELECT tld FROM reseller_tlds WHERE reseller_id = ?', [$customer]) === 'com', 'Registrar grants only enabled public registry/TLD pairs');

    $panel = controller('reseller');
    check(str_contains(body(request('/login')), 'Create a reseller account'), 'Reseller shows reseller signup');
    $reseller = createSignup('reseller', '192.0.2.3');
    check(value('SELECT billing_type FROM resellers WHERE id = ?', [$reseller]) === 'company', 'Reseller signups retain company billing');
    check((int) value('SELECT COUNT(*) FROM reseller_registries WHERE reseller_id = ?', [$reseller]) === 0, 'Reseller signup defaults to manual grants');
    $_ENV['PANEL_RESELLER_AUTO_ASSIGN'] = 'true';
    $optedIn = createSignup('auto-reseller', '192.0.2.4');
    check(value('SELECT tld FROM reseller_tlds WHERE reseller_id = ?', [$optedIn]) === 'com', 'Reseller opt-in assigns public TLDs');

    Auth::login($pdo, 'customer', $password, '192.0.2.5');
    $before = count($messages);
    check(request('/forgot-password', ['username' => 'administrator', 'email' => 'legacy@example.test'])->getStatusCode() === 303
        && count($messages) === $before, 'Existing unverified contact email cannot reset an administrator password');
    $reset = ['username' => 'customer', 'email' => 'customer@example.test'];
    check(request('/forgot-password', $reset)->getStatusCode() === 303, 'Recovery accepts a verified address');
    $first = token('/reset-password');
    check(request('/forgot-password', $reset)->getStatusCode() === 303, 'Second reset request succeeds');
    $second = token('/reset-password');
    check(request('/reset-password?token=' . $first)->getStatusCode() === 200, 'Email preview does not consume reset token');
    $pdo->prepare('UPDATE resellers SET locked_until = UTC_TIMESTAMP(6) + INTERVAL 1 HOUR, failed_logins = 5 WHERE id = ?')->execute([$customer]);
    $resetData = ['token' => $first, 'password' => $newPassword, 'password_confirm' => $newPassword];
    check(request('/reset-password', $resetData)->getHeaderLine('Location') === '/login', 'Password resets via verified email');
    check((int) value('SELECT COUNT(*) FROM auth_tokens WHERE reseller_id = ? AND revoked_at IS NULL', [$customer]) === 0, 'Reset revokes existing sessions and API tokens');
    check(request('/reset-password', array_replace($resetData, ['token' => $second]))->getStatusCode() === 400, 'Reset invalidates other outstanding reset links');
    check(Auth::login($pdo, 'customer', $newPassword, '192.0.2.5')['reseller_uuid'] === $customer, 'New password signs in after lockout is cleared');

    PanelSession::login(Auth::login($pdo, 'administrator', $password, '192.0.2.2'));
    $enroll = ['email' => 'recovery@example.test', 'current_password' => $password];
    check(request('/account/recovery-email', array_replace($enroll, ['current_password' => 'wrong']))->getStatusCode() === 422, 'Recovery email enrollment requires current password');
    check(request('/account/recovery-email', $enroll)->getStatusCode() === 303, 'Existing account can enroll a recovery email');
    $confirmation = token('/confirm-recovery-email');
    check(request('/confirm-recovery-email', ['token' => $confirmation])->getStatusCode() === 303, 'New address becomes usable after verification');
    check(value('SELECT recovery_email FROM panel_account_security WHERE reseller_id = ?', [$admin]) === 'recovery@example.test'
        && (int) value('SELECT role FROM resellers WHERE id = ?', [$admin]) === 0, 'Enrollment preserves admin role');
    request('/logout', []);

    $_ENV['PANEL_AUTH_LIMIT_PER_HOUR'] = '2';
    foreach (['one', 'two', 'three'] as $i => $name) {
        $attempt = request('/register', ['email' => $name . '@example.test'], '192.0.2.6');
        check($attempt->getStatusCode() === ($i === 2 ? 429 : 303), 'IP limit applies across different email addresses');
    }
    for ($i = 1; $i <= 4; ++$i) {
        $attempt = request('/register', ['email' => 'mailbox@example.test'], '192.0.2.' . ($i + 10));
        check($attempt->getStatusCode() === ($i === 4 ? 429 : 303), 'Email limit applies across different IPs');
    }
    $expired = token('/verify-email');
    $pdo->prepare('UPDATE panel_account_links SET expires_at = UTC_TIMESTAMP(6) - INTERVAL 1 SECOND WHERE token_hash = ?')
        ->execute([hash('sha256', $expired, true)]);
    check(request('/verify-email?token=' . $expired)->getStatusCode() === 400, 'Expired links cannot be used');

    // The Registrar contact link belongs to the panel, not the account signup workflow.
    $pdo->prepare("UPDATE registry_tlds SET escrow_required=1 WHERE registry_id=? AND tld='com'")->execute([$public]);
    $pdo->prepare("INSERT INTO object_ownership (registry_id,object_type,object_name,reseller_id,active)
        VALUES (?,'domain','validation.com',?,1)")->execute([$public,$customer]);
    $pdo->prepare("INSERT INTO one_registration_snapshots (registry_id,domain_name,reseller_id,creation_date,registrar_expires_at,
        registrant_name,registrant_email,registrant_country)
        VALUES (?,'validation.com',?,UTC_TIMESTAMP(6),UTC_TIMESTAMP(6)+INTERVAL 1 YEAR,'Holder','holder@example.test','BG')")
        ->execute([$public,$customer]);
    $domainId = $pdo->lastInsertId();
    $feed = $pdo->query("SELECT * FROM one_registration_feed WHERE automation_id=" . (int)$domainId)->fetch();
    $hash = ValidationEpp::registrantHash($feed);
    $key = 'ONE:' . $customer . ':' . $hash;
    $pdo->prepare("INSERT INTO domain_validation (backend,domain_id,domain_name,verification_key,contact_data_hash,registrant_data_hash,
        trigger_type,triggered_at,deadline_at)
        VALUES ('ONE',?,'validation.com',?,?,?,'registration',UTC_TIMESTAMP(6),UTC_TIMESTAMP(6)+INTERVAL 15 DAY)")
        ->execute([$domainId,$key,$hash,$hash]);
    $stateId = $pdo->lastInsertId();
    $validationToken = $stateId . '.' . hash_hmac('sha256', "ONE-validation:{$stateId}:{$key}:{$hash}", random_bytes(32));
    $pdo->prepare('UPDATE domain_validation SET token_hash = ? WHERE id = ?')->execute([hash('sha256',$validationToken),$stateId]);
    PanelSession::clear();
    $panel = controller('reseller');
    check(request('/validation?token=' . $validationToken)->getStatusCode() === 404, 'Registration verification is unavailable in reseller mode');
    $panel = controller('registrar');
    $page = request('/validation?token=' . $validationToken);
    check($page->getStatusCode() === 200 && field($page,'token') === $validationToken && field($page,'csrf') === $_SESSION['csrf']
        && $page->getHeaderLine('Referrer-Policy') === 'strict-origin' && $page->getHeaderLine('Cache-Control') === 'no-store'
        && $page->getHeaderLine('X-Robots-Tag') === 'noindex, nofollow', 'Public GET renders a protected confirmation form without requiring login');
    check(value('SELECT status FROM domain_validation WHERE id=?',[$stateId]) === 'pending', 'Opening the contact link does not verify the holder');
    check(request('/validation',['token'=>$validationToken],csrf:false)->getStatusCode() === 403
        && value('SELECT status FROM domain_validation WHERE id=?',[$stateId]) === 'pending', 'Contact verification requires CSRF');
    $page = request('/validation',['token'=>$validationToken]);
    check($page->getStatusCode() === 200 && str_contains(body($page),'has been verified') && !str_contains(body($page),$validationToken)
        && value('SELECT status FROM domain_validation WHERE id=?',[$stateId]) === 'verified', 'POST verifies and does not echo the consumed token');
    check(request('/validation',['token'=>$validationToken])->getStatusCode() === 400, 'POST rejects replayed contact verification');

    echo "PASS: $checks panel account assertions\n";
} finally {
    $pdo = null;
    $adminDb->exec("DROP DATABASE `$db`");
    session_destroy();
    foreach (glob($sessionRoot . '/*') ?: [] as $file) {
        unlink($file);
    }
    rmdir($sessionRoot);
}
