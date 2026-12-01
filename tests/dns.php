<?php

declare(strict_types=1);

use GuzzleHttp\Client;
use Namingo\ResellerApi\{Auth, Crypto, PanelApi, PanelController, PanelSession, Util};
use Nyholm\Psr7\{Response, ServerRequest};
use Slim\Views\Twig;

// Optional provider fixture: php -S 127.0.0.1:7650 tests/dns.php
if (PHP_SAPI === 'cli-server') {
    header('Content-Type: application/json');
    $path = $_SERVER['REQUEST_URI'];
    $method = $_SERVER['REQUEST_METHOD'];
    $body = json_decode(file_get_contents('php://input'), true);
    $ok = match ("$method $path") {
     'POST /login' => $body === ['username'=>'fixture','password'=>'secret'],
     'POST /zones' => ($body['name'] ?? $body['zone'] ?? $body['zoneName'] ?? null) === 'dns.example',
     'POST /zones/dns.example/records' => match ($body['type'] ?? null) {
         'A' => ($body['rdata'] ?? null) === '192.0.2.1',
         'CNAME' => ($body['rdata'] ?? null) === 'selector1._domainkey.mail.example.net.',
         default => false,
     },
     'PUT /zones/dns.example/records/update' => $body['current_rdata'] === '192.0.2.1' && $body['new_rdata'] === '192.0.2.2',
     'DELETE /zones/dns.example/records/delete' => $body['rdata'] === '192.0.2.2',
     default => false,
    };
    if (!$ok) { http_response_code(422); }
    echo $path === '/login' ? json_encode(['token' => str_repeat('a', 64)]) : '{}';
    return;
}

$root = dirname(__DIR__);
require $root . '/vendor/autoload.php';

$dsn = getenv('TEST_MYSQL_DSN') ?: 'mysql:host=127.0.0.1;port=3306';
$user = getenv('TEST_MYSQL_USER') ?: 'root';
$password = getenv('TEST_MYSQL_PASSWORD') ?: '';
$options = [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
    PDO::ATTR_EMULATE_PREPARES => false, PDO::ATTR_STRINGIFY_FETCHES => true];
$server = new PDO($dsn, $user, $password, $options);
$db = 'reseller_dns_' . bin2hex(random_bytes(6));
$server->exec("CREATE DATABASE `$db`");
$pdo = new PDO($dsn . ';dbname=' . $db, $user, $password, $options);
$_ENV['APP_MASTER_KEY'] = 'base64:' . base64_encode(random_bytes(32));
$_ENV['APP_ENV'] = 'local';
$_ENV['PANEL_ORIGIN'] = 'http://localhost';
PanelSession::start(sys_get_temp_dir() . '/' . $db);

function check(bool $condition, string $message): void
{
    if (!$condition) { throw new RuntimeException($message); }
}

try {
    $schema = file_get_contents($root . '/database/schema.sql');
    $pdo->exec(substr($schema, 0, strpos($schema, '-- Cardo DNS storage.')));
    $pdo->exec($schema);
    $pdo->exec($schema);
    check((int) $pdo->query("SELECT COUNT(*) FROM schema_migrations WHERE version = '011_dns_hosting'")->fetchColumn() === 1, 'Repeatable DNS migration');

    $fixturePassword = 'Testing-DNS!23456789';
    $hash = password_hash($fixturePassword, PASSWORD_ARGON2ID);
    $owners = [];
    foreach (['buyer', 'other'] as $name) {
        $owners[$name] = Util::uuid();
        $pdo->prepare("INSERT INTO resellers (id, username, password_hash, currency) VALUES (?, ?, ?, 'EUR')")
            ->execute([$owners[$name], $name, $hash]);
        $pdo->prepare("INSERT INTO wallets (reseller_id, currency) VALUES (?, 'EUR')")->execute([$owners[$name]]);
    }
    $registry = Util::uuid();
    $pdo->prepare("INSERT INTO registries (id, name, profile, config_nonce, config_cipher) VALUES (?, 'Example', 'generic', 'unused', 'unused')")
        ->execute([$registry]);
    foreach (['buyer' => 'dns.example', 'other' => 'other.example'] as $owner => $name) {
        $pdo->prepare("INSERT INTO object_ownership (registry_id, object_type, object_name, reseller_id, active) VALUES (?, 'domain', ?, ?, 1)")
            ->execute([$registry, $name, $owners[$owner]]);
    }
    $operation = Util::uuid();
    [$nonce, $cipher] = Crypto::encrypt(Util::json(['action' => 'sync', 'steps' => [
        ['command' => 'domain.info', 'status' => 'succeeded', 'job_uuid' => null,
            'result' => ['name' => 'dns.example', 'ns' => ['NS2.EXAMPLE.NET.', 'ns1.example.net']]],
    ], 'message' => '']), 'panel-domain:' . $operation);
    $pdo->prepare("INSERT INTO panel_domain_operations (id, batch_id, reseller_id, registry_id, domainname, request_hash, status, data_nonce, data_cipher)
        VALUES (?, ?, ?, ?, 'dns.example', 'unused', 'succeeded', ?, ?)")->execute([$operation, $operation, $owners['buyer'], $registry, $nonce, $cipher]);

    $panel = new PanelController($pdo, Twig::create($root . '/panel/views', ['autoescape' => 'html']), new PanelApi(new Client()));
    $login = static fn(string $name) => PanelSession::login(Auth::login($pdo, $name, $fixturePassword, '127.0.0.1'));
    $request = static function (string $path, ?array $input = null, bool $csrf = true) use ($panel): Response {
        $request = new ServerRequest($input === null ? 'GET' : 'POST', 'http://localhost' . $path,
            ['Origin' => 'http://localhost'], '', '1.1', ['REMOTE_ADDR' => '127.0.0.1']);
        if ($input !== null && $csrf) { $input['csrf'] = $_SESSION['csrf']; }
        return $panel->handle($request->withParsedBody($input), new Response());
    };
    check($request('/dns')->getHeaderLine('Location') === '/login', 'DNS requires authentication');
    $login('buyer');
    check(str_contains((string) $request('/dns')->getBody(), 'DNS hosting is not configured'), 'DNS is disabled by default');

    $_ENV['DNS_PROVIDER'] = 'Bind';
    $_ENV['DNS_BIND_API_KEY'] = 'fixture:secret';
    $_ENV['DNS_NAMESERVERS'] = 'ns1.example.net,ns2.example.net';
    $path = '/dns/' . $registry . '/dns.example';
    $domainPath = '/domains/' . $registry . '/dns.example';
    check(str_contains((string) $request($domainPath)->getBody(), 'href="' . $path . '">DNS</a>'), 'Matching synced nameservers expose the DNS tab');
    $_ENV['DNS_NAMESERVERS'] = 'somewhere.example.net';
    check(!str_contains((string) $request($domainPath)->getBody(), 'href="' . $path . '">DNS</a>'), 'Different nameservers hide the DNS tab');
    check($request($path, ['action' => 'create'], false)->getStatusCode() === 403, 'DNS writes require CSRF');
    check($request('/dns', ['action' => 'create', 'domain' => 'other.example'])->getStatusCode() === 422, 'Cannot provision a domain belonging to another reseller');

    $dkim = ['action' => 'add', 'host' => 'selector1._domainkey', 'type' => 'CNAME',
        'value' => 'selector1._DOMAINKEY.mail.example.net', 'ttl' => '3600'];
    if (getenv('TEST_CARDO_BIND') === '1') {
        check($request($path, ['action' => 'create'])->getStatusCode() === 303, 'Cardo provisions the reseller zone');
        check($request($path, ['action' => 'create'])->getStatusCode() === 303, 'Zone creation is retry-safe locally');
        $add = ['action' => 'add', 'host' => 'www', 'type' => 'A', 'value' => '192.0.2.1', 'ttl' => '3600'];
        check($request($path, $add)->getStatusCode() === 303, 'Cardo publishes the record');
        $id = $pdo->query('SELECT id FROM records')->fetchColumn();
        check($request($path, ['action' => 'edit', 'record_id' => $id, 'value' => '192.0.2.2', 'ttl' => '600'])->getStatusCode() === 303,
            'Cardo updates the record');
        check($pdo->query('SELECT value FROM records')->fetchColumn() === '192.0.2.2', 'Record cache updates after provider success');
        check($request($path, ['action' => 'delete', 'record_id' => $id])->getStatusCode() === 303, 'Cardo deletes the record');
        check($pdo->query('SELECT COUNT(*) FROM records')->fetchColumn() === '0', 'Removed record is gone from the zone');
        check($request($path, $dkim)->getStatusCode() === 303, 'Cardo publishes the underscored CNAME target');
        check($pdo->query('SELECT value FROM records')->fetchColumn() === 'selector1._domainkey.mail.example.net.',
            'Underscored CNAME target is stored as an absolute DNS name');
        $pdo->exec('DELETE FROM zones');
    }

    // Seed a Cardo-managed zone and verify that the panel authorizes both the domain and the record.
    $zone = $pdo->prepare("INSERT INTO zones (client_id, registry_id, domain_name, config) VALUES (?, ?, ?, '{\"provider\":\"Bind\"}')");
    $zone->execute([$owners['buyer'], $registry, 'dns.example']);
    $mine = $pdo->lastInsertId();
    $zone->execute([$owners['other'], $registry, 'other.example']);
    $foreign = $pdo->lastInsertId();
    $stmt = $pdo->prepare("INSERT INTO records (domain_id, type, host, value, ttl, priority) VALUES (?, 'TXT', '@', ?, 3600, 0)");
    $stmt->execute([$mine, '<img onerror=alert(1)>']);
    $stmt->execute([$foreign, 'other private value']);
    $foreignRecord = $pdo->lastInsertId();
    $detail = $request($path);
    check(str_contains($detail->getHeaderLine('Cache-Control'), 'no-store'), 'DNS detail is private');
    check(str_contains((string) $detail->getBody(), '&lt;img onerror=') && !str_contains((string) $detail->getBody(), 'other private'), 'Record content escapes and stays scoped');
    check($request($path, ['action' => 'delete', 'record_id' => $foreignRecord])->getStatusCode() === 404, 'Record IDs are scoped to zone');
    check($request($path, ['action' => 'add', 'host' => 'outside.example.', 'type' => 'A', 'value' => '192.0.2.1', 'ttl' => '3600'])->getStatusCode() === 422, 'Absolute record names cannot target another zone');
    check($request($path, ['action' => 'add', 'host' => '@', 'type' => 'NS', 'value' => 'ns.example.net', 'ttl' => '3600'])->getStatusCode() === 422, 'Provider delegation records cannot be replaced');
    foreach (['selector1.._domainkey.example.net', 'selector1._domainkey.example.net..', '-bad._domainkey.example.net',
        str_repeat('a', 64) . '._domainkey.example.net', str_repeat(str_repeat('a', 63) . '.', 3) . str_repeat('a', 62)] as $target) {
        check($request($path, ['value' => $target] + $dkim)->getStatusCode() === 422, 'Malformed or too-long CNAME targets are rejected');
    }
    $login('other');
    check($request($path)->getStatusCode() === 404, 'Another reseller cannot read this zone');

    $pdo->prepare("UPDATE object_ownership SET reseller_id = ? WHERE registry_id = ? AND object_name = 'dns.example'")
        ->execute([$owners['other'], $registry]);
    check($request($path, ['action' => 'create'])->getStatusCode() === 409, 'An existing customer zone cannot be adopted automatically after a transfer');
    $login('buyer');
    check($request($path)->getStatusCode() === 404, 'Prior owner loses DNS access after transfer');
    echo "PASS: DNS ownership, validation, migration, and rendering\n";
} finally {
    $server->exec("DROP DATABASE `$db`");
}
