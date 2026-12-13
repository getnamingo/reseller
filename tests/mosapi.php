<?php

declare(strict_types=1);

use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Response;
use Namingo\ResellerApi\{ApiException, MosapiMonitor};

require dirname(__DIR__) . '/vendor/autoload.php';

function check(bool $valid, string $message): void
{
    if (!$valid) {
        throw new RuntimeException($message);
    }
}

function limited(MosapiMonitor $monitor): void
{
    try {
        $monitor->data(true);
    } catch (ApiException $e) {
        check($e->errorCode === 'mosapi_login_limited', 'Expected the registrar login window to be enforced.');
        return;
    }
    throw new RuntimeException('Expected a login cooldown.');
}

$_ENV['APP_MASTER_KEY'] = 'base64:' . base64_encode(random_bytes(32));
$_ENV['PLATFORM_MODE'] = 'registrar';
$_ENV['MOSAPI_ENABLED'] = '1';
$_ENV['MOSAPI_IANA_ID'] = '123';
$_ENV['MOSAPI_USERNAME'] = 'fixture-user';
$_ENV['MOSAPI_PASSWORD'] = 'fixture-secret';
$_ENV['MOSAPI_SOURCE_IP'] = '';
$_ENV['MOSAPI_SHOW_DOMAINS'] = '0';
$_ENV['MOSAPI_CACHE_TTL'] = '290';
$_SESSION = [];

// Exercise the session table without an external database. SQLite stubs the MariaDB lock and clock functions.
$pdo = new Pdo\Sqlite('sqlite::memory:');
$clock = time();
$pdo->createFunction('UNIX_TIMESTAMP', static function () use (&$clock): int { return $clock; }, 0);
$pdo->createFunction('GET_LOCK', static fn (string $key, int $timeout): int => 1, 2);
$pdo->createFunction('RELEASE_LOCK', static fn (string $key): int => 1, 1);
$pdo->exec('CREATE TABLE mosapi_sessions (iana_id TEXT PRIMARY KEY, config_hash BLOB NOT NULL, cookie_nonce BLOB,
    cookie_cipher BLOB, expires_at INTEGER NOT NULL DEFAULT 0, next_login_at INTEGER NOT NULL)');

$expiry = gmdate('D, d M Y H:i:s', $clock + 900) . ' GMT';
$token = str_repeat('a', 40);
$login = new Response(200, ['Set-Cookie' => 'id=' . $token . '; Expires=' . $expiry . '; Path=/rr/123; Secure; HttpOnly']);
$state = new Response(200, [], '{"version":2,"status":"Up","testedServices":{"RDAP":{"status":"Up"}}}');
$metrica = new Response(200, [], '{"version":2,"ianaId":123,"uniqueAbuseDomains":1,"domainListData":[{"threatType":"phishing","count":1,"domains":["example.test"]}]}');
$mock = new MockHandler([
    $login, $state, $metrica,
    new Response(404), $metrica,
    $state, new Response(503, [], 'internal upstream detail'),
    new Response(401), new Response(401),
    $login, $state, $metrica,
    new Response(429, ['Retry-After' => '600']),
]);
$history = [];
$stack = HandlerStack::create($mock);
$stack->push(Middleware::history($history));
$client = new Client(['handler' => $stack]);
$monitor = new MosapiMonitor($pdo, $client);

check(MosapiMonitor::enabled(), 'Registrar mode and opt-in enable MoSAPI.');
$data = $monitor->data();
check($data['state']['status'] === 'Up' && $data['metrica']['uniqueAbuseDomains'] === 1, 'Both upstream reports are available.');
check(!isset($data['metrica']['domainListData'][0]['domains']), 'Domain names are omitted when the setting is off.');
check($pdo->query('SELECT expires_at FROM mosapi_sessions')->fetchColumn() === $clock + 900
    && !str_contains($pdo->query('SELECT cookie_cipher FROM mosapi_sessions')->fetchColumn(), $token),
    'The database retains the encrypted upstream cookie and its actual expiry.');
check($monitor->data()['cached'] && count($history) === 3, 'A fresh report cache avoids upstream requests.');

$_SESSION = []; // Another administrator has no cached reports or upstream cookie in their panel session.
$_ENV['MOSAPI_SHOW_DOMAINS'] = '1';
$otherAdmin = new MosapiMonitor($pdo, $client);
$data = $otherAdmin->data();
check(count($history) === 5 && $data['state'] === null && $data['metrica']['domainListData'][0]['domains'] === ['example.test'],
    'A separate administrator reuses the upstream session and a missing state does not hide METRICA.');
$data = $otherAdmin->data(true);
check(count($history) === 7 && $data['state']['status'] === 'Up' && $data['metrica'] === null
    && str_contains($data['errors']['metrica'], '503') && !str_contains($data['errors']['metrica'], 'internal upstream detail'),
    'A refresh reuses the upstream session and preserves available reports if the other request fails.');
check(str_starts_with($history[0]['request']->getHeaderLine('Authorization'), 'Basic '), 'Login uses Basic authentication.');
foreach (array_slice($history, 1) as $call) {
    $request = $call['request'];
    check(str_starts_with($request->getUri()->getPath(), '/rr/123/v2/') && !$request->hasHeader('Authorization')
        && $request->getHeaderLine('Cookie') === 'id=' . $token, 'Report requests reuse the session cookie.');
}
$data = $otherAdmin->data(true);
check(count($history) === 9 && count($data['errors']) === 2, 'A rejected session cannot trigger a login during the cooldown.');
limited($otherAdmin);
check(count($history) === 9, 'The rejected cookie is discarded and the next refresh makes no request during the cooldown.');
$clock += 301;
check($otherAdmin->data(true)['state']['status'] === 'Up' && count($history) === 12
    && $history[9]['request']->getUri()->getPath() === '/rr/123/login', 'The next eligible refresh renews a rejected session.');
$_ENV['MOSAPI_IANA_ID'] = '456';
limited($otherAdmin);
limited($otherAdmin);
check(count($history) === 13 && $pdo->query("SELECT next_login_at FROM mosapi_sessions WHERE iana_id = '456'")->fetchColumn() === $clock + 600,
    'A 429 extends the shared login cooldown to at least the Retry-After interval.');

$_ENV['PLATFORM_MODE'] = 'reseller';
check(!MosapiMonitor::enabled(), 'Reseller mode disables MoSAPI even with the switch on.');
$_ENV['PLATFORM_MODE'] = 'registrar';
$_ENV['MOSAPI_ENABLED'] = '0';
check(!MosapiMonitor::enabled(), 'The monitor is off when the switch is off.');

echo "MoSAPI monitoring assertions passed.\n";
