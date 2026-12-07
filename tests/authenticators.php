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
use Namingo\ResellerApi\{ApiException, Auth, Crypto, PanelApi, PanelController, PanelSecurity, PanelSession, Util};
use Nyholm\Psr7\{Response, ServerRequest};
use RobThree\Auth\Providers\Qr\BaconQrCodeProvider;
use RobThree\Auth\TwoFactorAuth;
use Slim\Views\Twig;

$root = dirname(__DIR__);
require $root . '/vendor/autoload.php';
$dsn = getenv('TEST_MYSQL_DSN') ?: 'mysql:host=127.0.0.1;port=3306';
$dbUser = getenv('TEST_MYSQL_USER') ?: 'root';
$dbPassword = getenv('TEST_MYSQL_PASSWORD') ?: '';
$options = [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC, PDO::ATTR_EMULATE_PREPARES => false];
$adminDb = new PDO($dsn, $dbUser, $dbPassword, $options);
$db = 'reseller_mfa_' . bin2hex(random_bytes(6));
$adminDb->exec("CREATE DATABASE `$db`");
$pdo = new PDO($dsn . ';dbname=' . $db, $dbUser, $dbPassword, $options);
$sessionRoot = sys_get_temp_dir() . '/' . $db;
$_ENV = array_replace($_ENV, [
    'APP_ENV' => 'local', 'PANEL_ORIGIN' => 'http://localhost:8100', 'PANEL_SESSION_DIR' => $sessionRoot,
    'APP_MASTER_KEY' => 'base64:' . base64_encode(random_bytes(32)), 'API_LOGIN_LIMIT_PER_MINUTE' => '100',
]);
PanelSession::start($root);
$panel = new PanelController($pdo, Twig::create($root . '/panel/views'), new PanelApi(new Client()));
$checks = 0;

function check(bool $ok, string $message): void
{
    global $checks;
    if (!$ok) {
        throw new RuntimeException($message);
    }
    ++$checks;
}

function denied(string $code, callable $call): void
{
    try {
        $call();
    } catch (ApiException $e) {
        check($code === $e->errorCode, 'Expected ' . $code . ', got ' . $e->errorCode);
        return;
    }
    throw new RuntimeException('Expected rejection ' . $code);
}

function request(string $path, ?array $input = null, bool $csrf = true): Response
{
    global $panel;
    if ($input !== null && $csrf) {
        $input['csrf'] = $_SESSION['csrf'];
    }
    return $panel->handle(
        (new ServerRequest($input === null ? 'GET' : 'POST', 'http://localhost:8100' . $path, serverParams: ['REMOTE_ADDR' => '192.0.2.3']))
            ->withParsedBody($input),
        new Response(),
    );
}

function webauthnValue(string $bytes): string
{
    return rtrim(strtr(base64_encode($bytes), '+/', '-_'), '=');
}

function authenticatorBytes(int $flags, int $counter): string
{
    return hash('sha256', 'localhost', true) . chr($flags) . pack('N', $counter);
}

function clientData(string $type, string $challenge, string $origin = 'http://localhost:8100'): string
{
    return Util::json(['type' => $type, 'challenge' => $challenge, 'origin' => $origin, 'crossOrigin' => false]);
}

function passkeyAssertion(OpenSSLAsymmetricKey $key, string $id, string $owner, string $challenge, int $counter): array
{
    $client = clientData('webauthn.get', $challenge);
    $data = authenticatorBytes(0x05, $counter); // User present and verified.
    openssl_sign($data . hash('sha256', $client, true), $signature, $key, OPENSSL_ALGO_SHA256);
    return [
        'rawId' => webauthnValue($id), 'userHandle' => webauthnValue($owner), 'clientDataJSON' => webauthnValue($client),
        'authenticatorData' => webauthnValue($data), 'signature' => webauthnValue($signature),
    ];
}

try {
    $schema = file_get_contents($root . '/database/schema.sql');
    $pdo->exec($schema);
    $pdo->exec($schema);
    $password = 'An authenticator test password';
    $pdo->beginTransaction();
    $owner = Auth::createAccount($pdo, 'test-customer', password_hash($password, PASSWORD_ARGON2ID), 'EUR');
    $admin = Auth::createAccount($pdo, 'test-admin', password_hash($password, PASSWORD_ARGON2ID), 'EUR');
    $pdo->prepare('UPDATE resellers SET role = 0 WHERE id = ?')->execute([$admin]);
    $pdo->commit();

    check(request('/account/security')->getHeaderLine('Location') === '/login', 'Account security requires an authenticated session');
    check(request('/login/passkey/options', [], false)->getStatusCode() === 403, 'Passkey options require CSRF');
    $options = json_decode((string) request('/login/passkey/options', [])->getBody(), true);
    check($options['publicKey']['rpId'] === 'localhost' && $options['publicKey']['userVerification'] === 'required',
        'Passkey login binds the configured RP and requires user verification');
    check(request('/login/passkey/verify', [])->getStatusCode() === 401
        && request('/login/passkey/verify', [])->getStatusCode() === 422, 'A failed passkey verification consumes its challenge');

    $apiLogin = Auth::login($pdo, 'test-customer', $password, '192.0.2.5');
    check(request('/login', ['username' => 'test-customer', 'password' => $password])->getStatusCode() === 303, 'Existing password accounts still sign in');
    $_SESSION['identity_confirmed_at'] = time() - 600;
    check(request('/account/security', ['action' => 'totp-start'])->getStatusCode() === 403, 'An old session cannot start enrollment');
    check(request('/account/security', ['action' => 'confirm', 'password' => $password])->getStatusCode() === 303, 'Current credentials confirm identity');
    check(request('/account/security', ['action' => 'totp-start'])->getStatusCode() === 303, 'Authenticated TOTP setup starts');
    $contents = (string) request('/account/security')->getBody();
    check(str_contains($contents, 'data:image/svg+xml;base64,') && str_contains($contents, 'Manual setup key'), 'TOTP QR and manual key render locally');
    $secret = $_SESSION['totp_setup']['secret'];
    $totp = new TwoFactorAuth(new BaconQrCodeProvider(format: 'svg'));
    check(request('/account/security', ['action' => 'totp-enable', 'totp' => 'not a code'])->getStatusCode() === 422
        && !PanelSecurity::hasTotp($pdo, $owner), 'Invalid enrollment code never enables TOTP');
    $now = time();
    $enrollmentCode = $totp->getCode($secret, $now);
    $nextCode = $totp->getCode($secret, $now + 30);
    check(request('/account/security', ['action' => 'totp-enable', 'totp' => $enrollmentCode])->getStatusCode() === 303, 'A valid TOTP code enables the factor');
    check(!isset($_SESSION['totp_setup']) && PanelSecurity::hasTotp($pdo, $owner), 'Enrollment secret leaves the session');
    denied('unauthorized', fn () => Auth::authenticate($pdo, 'Bearer ' . $apiLogin['access_token']));
    $stored = $pdo->query('SELECT secret_nonce, secret_cipher FROM panel_totp')->fetch();
    check($stored['secret_cipher'] !== $secret && Crypto::decrypt($stored['secret_nonce'], $stored['secret_cipher'], 'panel-totp:' . $owner) === $secret,
        'TOTP secret is encrypted and bound to the account');

    check(request('/logout', [])->getStatusCode() === 303, 'Sign out after enabling TOTP');
    denied('totp_required', fn () => Auth::login($pdo, 'test-customer', $password, '192.0.2.6'));
    denied('invalid_totp', fn () => Auth::login($pdo, 'test-customer', $password, '192.0.2.6', $enrollmentCode));
    check(request('/login', ['username' => 'test-customer', 'password' => $password, 'totp' => $nextCode])->getStatusCode() === 303,
        'Password and fresh TOTP code sign in');
    denied('invalid_totp', fn () => Auth::login($pdo, 'test-customer', $password, '192.0.2.6', $nextCode));
    $enroll = json_decode((string) request('/account/security/passkey/options', [])->getBody(), true)['publicKey'];
    check($enroll['authenticatorSelection']['residentKey'] === 'required' && $enroll['authenticatorSelection']['userVerification'] === 'required',
        'Enrollment options require a discoverable credential with user verification');

    $beforeEnrollment = $_SESSION['api_token'];
    $key = openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_EC, 'curve_name' => 'prime256v1']);
    $ec = openssl_pkey_get_details($key)['ec'];
    $credentialId = random_bytes(32);
    // A FIDO ES256 public key in COSE format and an attestation with no identifying certificate.
    $cose = "\xa5\x01\x02\x03\x26\x20\x01\x21\x58\x20" . str_pad($ec['x'], 32, "\x00", STR_PAD_LEFT)
        . "\x22\x58\x20" . str_pad($ec['y'], 32, "\x00", STR_PAD_LEFT);
    $authData = authenticatorBytes(0x45, 0) . str_repeat("\x00", 16) . pack('n', strlen($credentialId)) . $credentialId . $cose;
    $attestation = "\xa3\x63fmt\x64none\x67attStmt\xa0\x68authData\x58" . chr(strlen($authData)) . $authData;
    $registration = ['rawId' => webauthnValue($credentialId), 'attestationObject' => webauthnValue($attestation), 'label' => 'Test passkey'];
    $registration['clientDataJSON'] = webauthnValue(clientData('webauthn.create', $enroll['challenge'], 'http://localhost:8200'));
    check(request('/account/security/passkey/verify', $registration)->getStatusCode() === 401
        && !PanelSecurity::hasPasskeys($pdo, $owner), 'Enrollment rejects a different origin port');
    $enroll = json_decode((string) request('/account/security/passkey/options', [])->getBody(), true)['publicKey'];
    $registration['clientDataJSON'] = webauthnValue(clientData('webauthn.create', $enroll['challenge']));
    check(request('/account/security/passkey/verify', $registration)->getStatusCode() === 200
        && PanelSecurity::hasPasskeys($pdo, $owner), 'Verified WebAuthn attestation registers the passkey');
    $passkeyId = $pdo->query('SELECT id FROM panel_passkeys')->fetchColumn();
    denied('unauthorized', fn () => Auth::authenticate($pdo, 'Bearer ' . $beforeEnrollment));
    denied('passkey_required', fn () => Auth::login($pdo, 'test-customer', $password, '192.0.2.6', $totp->getCode($secret, time() + 30)));
    check(request('/logout', [])->getStatusCode() === 303, 'Sign out after enrolling a passkey');

    $assertionOptions = json_decode((string) request('/login/passkey/options', [])->getBody(), true)['publicKey'];
    $assertion = passkeyAssertion($key, $credentialId, $admin, $assertionOptions['challenge'], 1);
    check(request('/login/passkey/verify', $assertion)->getStatusCode() === 401 && !isset($_SESSION['api_token']),
        'Passkey login requires the handle of the credential owner');
    $assertionOptions = json_decode((string) request('/login/passkey/options', [])->getBody(), true)['publicKey'];
    $assertion = passkeyAssertion($key, $credentialId, $owner, $assertionOptions['challenge'], 1);
    check(request('/login/passkey/verify', $assertion)->getStatusCode() === 200
        && Auth::authenticate($pdo, 'Bearer ' . $_SESSION['api_token'])['id'] === $owner, 'A valid signed assertion signs in the credential owner');
    $_SESSION['identity_confirmed_at'] = time() - 600;
    check(request('/account/security', ['action' => 'api-token'])->getStatusCode() === 403, 'Token creation requires current identity confirmation');
    $confirm = json_decode((string) request('/account/security/confirm/options', [])->getBody(), true)['publicKey'];
    $assertion = passkeyAssertion($key, $credentialId, $owner, $confirm['challenge'], 2);
    check(request('/account/security/confirm/verify', $assertion)->getStatusCode() === 200, 'A passkey confirms the current panel session');
    check(request('/account/security', ['action' => 'api-token'])->getStatusCode() === 200, 'A verified session can mint an API bearer token');
    check(request('/logout', [])->getStatusCode() === 303, 'Sign out before checking admin scope');
    check(request('/login', ['username' => 'test-admin', 'password' => $password])->getStatusCode() === 303
        && request('/account/security')->getStatusCode() === 200, 'Administrators can manage their own authenticators');
    check(request('/account/security', ['action' => 'passkey-remove', 'passkey_id' => $passkeyId])->getStatusCode() === 404
        && PanelSecurity::hasPasskeys($pdo, $owner), 'Another account cannot remove a passkey');

    $newPassword = 'An updated authenticator test password';
    $pdo->beginTransaction();
    Auth::replacePassword($pdo, $owner, password_hash($newPassword, PASSWORD_ARGON2ID));
    $pdo->commit();
    denied('passkey_required', fn () => Auth::login($pdo, 'test-customer', $newPassword, '192.0.2.6'));
    $security = new PanelSecurity($pdo);
    $recoveryPassword = 'An operator recovered test password';
    $security->recoverAccount($owner, password_hash($recoveryPassword, PASSWORD_ARGON2ID));
    check(!PanelSecurity::hasPasskeys($pdo, $owner) && !PanelSecurity::hasTotp($pdo, $owner)
        && Auth::login($pdo, 'test-customer', $recoveryPassword, '192.0.2.8')['reseller_uuid'] === $owner,
        'Operator recovery resets authenticators and requires the new password');
    echo "PASS: $checks authenticator assertions\n";
} finally {
    $pdo = null;
    $adminDb->exec("DROP DATABASE `$db`");
    session_destroy();
    foreach (glob($sessionRoot . '/*') ?: [] as $file) {
        unlink($file);
    }
    rmdir($sessionRoot);
}
