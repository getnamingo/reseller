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

use Namingo\ResellerApi\{ApiException, CommandCatalog, Premium};
use Pinga\Tembo\Registries\GenericEpp;

require dirname(__DIR__) . '/vendor/autoload.php';
$_ENV['APP_MASTER_KEY'] = 'base64:' . base64_encode(random_bytes(32));

function verify(bool $ok): void
{
    if (!$ok) { throw new RuntimeException('Premium assertion failed at line ' . debug_backtrace()[0]['line']); }
}

function refused(callable $run): void
{
    try { $run(); } catch (ApiException) { return; }
    throw new RuntimeException('Expected refusal at line ' . debug_backtrace()[0]['line']);
}

// Exercise the pinned Tembo parser without credentials or a registry connection.
$pdo = new class extends PDO { public function __construct() {} };
$client = new class extends GenericEpp {
    public string $class = 'premium';
    public string $amount = '100.00';
    public string $currency = 'USD';
    public function __construct() { $this->isLoggedIn = true; }

    public function domainCheck($params = [])
    {
        return ['code' => 1000, 'domains' => [['name' => $params['domains'][0], 'avail' => true]]];
    }

    public function writeRequest($xml)
    {
        $version = str_contains($xml, 'fee-1.0') ? '1.0' : '0.9';
        $ns = $version === '1.0' ? 'urn:ietf:params:xml:ns:epp:fee-1.0' : 'urn:ietf:params:xml:ns:fee-0.9';
        preg_match('/<fee:command(?: name="|>)([a-z]+)/', $xml, $match);
        $op = $match[1];
        $amount = $op === 'renew' ? '20.00' : $this->amount;
        $fee = "<fee>$amount</fee><fee>0.50</fee>";
        $currency = "<currency>$this->currency</currency>";
        $id = "<objID>test.example</objID><class>$this->class</class>";
        $data = $version === '1.0' ? "$currency<cd>$id<command name=\"$op\">$fee</command></cd>"
            : "<cd>$id$currency<command>$op</command>$fee</cd>";
        $avail = $op === 'create' ? 1 : 0;
        return simplexml_load_string('<epp><response><result code="1000"><msg>OK</msg></result><resData>
            <chkData xmlns="urn:ietf:params:xml:ns:domain-1.0"><cd><name avail="' . $avail . '">test.example</name></cd></chkData>
            </resData><extension><chkData xmlns="' . $ns . '">' . $data . '</chkData></extension></response></epp>');
    }
};

$name = 'test.example';
foreach (['1.0', '0.9'] as $version) {
    $settings = ['fee_version' => $version, 'premium_markup' => '20.00'];
    foreach (['create', 'renew', 'transfer', 'restore'] as $op) {
        $result = Premium::check($pdo, $client, [$name => $settings], 'registry', 'owner', 'USD',
            ['domains' => [$name], 'fee_operation' => $op]);
        $quote = $result['domains'][0]['premium'];
        $years = $op === 'restore' ? 0 : 1;
        $expected = $op === 'renew' ? '24.6000' : '120.6000';
        verify($quote['amount'] === $expected && ($op !== 'create' || $quote['renewal'] === '24.6000'));
        verify(Premium::accepted($quote['token'], 'registry', 'owner', $name, $op, $years, 'USD') === $expected);
        refused(fn () => Premium::accepted($quote['token'], 'registry', 'other', $name, $op, $years, 'USD'));
        $job = ['command' => 'domain.' . $op, 'price' => $expected, 'currency' => 'USD'];
        $params = ['domainname' => $name, 'period' => 1, 'regperiod' => 1, 'op' => 'request', 'years' => 1];
        refused(fn () => Premium::dispatch($client, $settings, $job, $params));
        $params['premium_quote'] = $quote['token'];
        $write = Premium::dispatch($client, $settings, $job, $params);
        verify($write['feeAmount'] === [$op === 'renew' ? '20.00' : '100.00', '0.50'] && !isset($write['premium_quote']));
        refused(fn () => Premium::dispatch($client, $settings, ['price' => '1.0000'] + $job, $params));
    }
}
$mixed = Premium::check($pdo, $client, [$name => $settings], 'registry', 'owner', 'USD', ['domains' => ['plain.test', $name]]);
verify(count($mixed['domains']) === 2 && !isset($mixed['domains'][0]['premium']) && isset($mixed['domains'][1]['premium']));
refused(fn () => Premium::confirm([$name => $quote], []));
Premium::confirm([$name => $quote], ['_approved' => [$name => $quote]]);
refused(fn () => Premium::confirm([$name => $quote], ['_approved' => [$name => ['amount' => '1.00']]]));
$client->class = 'standard';
verify(!isset(Premium::fee($client, $settings, $name, 'create', 1, 'USD')['amount']));
$client->class = '';
refused(fn () => Premium::fee($client, $settings, $name, 'create', 1, 'USD'));
$client->class = 'premium';
refused(fn () => Premium::fee($client, $settings, $name, 'create', 1, 'EUR'));
$client->amount = '';
refused(fn () => Premium::fee($client, $settings, $name, 'create', 1, 'USD'));
refused(fn () => CommandCatalog::validateParams('domain.create', ['domainname' => $name, 'period' => 1, 'feeAmount' => '1']));
echo "Premium tests passed.\n";
