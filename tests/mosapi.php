<?php

declare(strict_types=1);

use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Response;
use Namingo\ResellerApi\MosapiMonitor;

require dirname(__DIR__) . '/vendor/autoload.php';

function check(bool $valid, string $message): void
{
    if (!$valid) {
        throw new RuntimeException($message);
    }
}

$_ENV['PLATFORM_MODE'] = 'registrar';
$_ENV['MOSAPI_ENABLED'] = '1';
$_ENV['MOSAPI_IANA_ID'] = '123';
$_ENV['MOSAPI_USERNAME'] = 'fixture-user';
$_ENV['MOSAPI_PASSWORD'] = 'fixture-secret';
$_ENV['MOSAPI_SOURCE_IP'] = '';
$_ENV['MOSAPI_SHOW_DOMAINS'] = '0';
$_ENV['MOSAPI_CACHE_TTL'] = '290';
$_SESSION = [];

$login = new Response(200, ['Set-Cookie' => 'id=' . str_repeat('a', 40) . '; Path=/rr/123; Secure; HttpOnly']);
$state = new Response(200, [], '{"version":2,"status":"Up","testedServices":{"RDAP":{"status":"Up"}}}');
$metrica = new Response(200, [], '{"version":2,"ianaId":123,"uniqueAbuseDomains":1,"domainListData":[{"threatType":"phishing","count":1,"domains":["example.test"]}]}');
$mock = new MockHandler([$login, $state, $metrica, new Response(200),
    $login, new Response(404), $metrica, new Response(200),
    $login, $state, new Response(503, [], 'internal upstream detail'), new Response(200)]);
$history = [];
$stack = HandlerStack::create($mock);
$stack->push(Middleware::history($history));
$monitor = new MosapiMonitor(new Client(['handler' => $stack]));

check(MosapiMonitor::enabled(), 'Registrar mode and opt-in enable MoSAPI.');
$data = $monitor->data();
check($data['state']['status'] === 'Up' && $data['metrica']['uniqueAbuseDomains'] === 1, 'Both upstream reports are available.');
check(!isset($data['metrica']['domainListData'][0]['domains']), 'Domain names are omitted when the setting is off.');
check(array_map(static fn (array $call): string => $call['request']->getUri()->getPath(), $history) === [
    '/rr/123/login', '/rr/123/v2/monitoring/state', '/rr/123/v2/metrica/domainList/latest', '/rr/123/logout',
], 'Monitor uses the registrar v2 paths and closes the session.');
check(str_starts_with($history[0]['request']->getHeaderLine('Authorization'), 'Basic '), 'Login uses Basic authentication.');
foreach (array_slice($history, 1) as $call) {
    check(!$call['request']->hasHeader('Authorization') && str_starts_with($call['request']->getHeaderLine('Cookie'), 'id='), 'Reports and logout receive only the session cookie.');
}
check($monitor->data()['cached'] && count($history) === 4, 'A fresh session cache avoids upstream requests.');

$_ENV['MOSAPI_SHOW_DOMAINS'] = '1';
$data = $monitor->data();
check(count($history) === 8 && $data['state'] === null && $data['metrica']['domainListData'][0]['domains'] === ['example.test'],
    'Changing the domain setting refreshes the cache and a missing state does not hide METRICA.');
$data = $monitor->data(true);
check(count($history) === 12 && $data['state']['status'] === 'Up' && $data['metrica'] === null
    && str_contains($data['errors']['metrica'], '503') && !str_contains($data['errors']['metrica'], 'internal upstream detail'),
    'A forced refresh preserves available reports and gives a safe error for a failed report.');

$_ENV['PLATFORM_MODE'] = 'reseller';
check(!MosapiMonitor::enabled(), 'Reseller mode disables MoSAPI even with the switch on.');
$_ENV['PLATFORM_MODE'] = 'registrar';
$_ENV['MOSAPI_ENABLED'] = '0';
check(!MosapiMonitor::enabled(), 'The monitor is off when the switch is off.');

echo "MoSAPI monitoring assertions passed.\n";
