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

/*
 * A definitive EPP rejection must reach the job lifecycle with its result
 * code. This runs the real pinga/tembo client against a fake registry that
 * answers 2303/2301 and checks the status the reseller derives from it.
 * It needs no database or registry.
 */

use Namingo\ResellerApi\Lifecycle;
use Pinga\Tembo\Epp;
use Pinga\Tembo\Registries\GenericEpp;

require dirname(__DIR__) . '/vendor/autoload.php';
libxml_use_internal_errors(true);

$failures = 0;
function check(bool $ok, string $name): void
{
    global $failures;
    echo ($ok ? 'PASS' : 'FAIL') . "  {$name}\n";
    $failures += $ok ? 0 : 1;
}

function registry(int $code, string $msg): GenericEpp
{
    static $servers = []; // keep the registry end of each socket open
    $xml = '<?xml version="1.0" encoding="UTF-8"?><epp xmlns="urn:ietf:params:xml:ns:epp-1.0"><response>'
        . '<result code="' . $code . '"><msg>' . $msg . '</msg></result>'
        . '<trID><clTRID>c</clTRID><svTRID>s</svTRID></trID></response></epp>';
    [$client, $server] = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
    $servers[] = $server;
    fwrite($server, pack('N', strlen($xml) + 4) . $xml);
    $epp = new GenericEpp();
    foreach (['resource' => $client, 'isLoggedIn' => true] as $name => $value) {
        $property = new ReflectionProperty(Epp::class, $name);
        $property->setAccessible(true);
        $property->setValue($epp, $value);
    }

    return $epp;
}

$result = registry(2303, 'Object does not exist')->hostCreate(['hostname' => 'ns1.example.net', 'ipaddress' => '']);
check(($result['code'] ?? null) === 2303, 'Library result keeps registry code 2303');
check(Lifecycle::status('host.create', ['hostname' => 'ns1.example.net'], $result) === 'rejected', 'Registry 2303 on host.create is rejected, not unknown');

$result = registry(2303, 'Object does not exist')->domainUpdateNS(['domainname' => 'example.com', 'nss' => ['ns1.example.net']]);
check(Lifecycle::status('domain.update_ns', ['domainname' => 'example.com'], $result) === 'rejected', 'Registry 2303 on domain.update_ns is rejected, not unknown');

$result = registry(2301, 'Domain is not pending transfer')->domainTransfer(['domainname' => 'example.com', 'op' => 'query']);
check(($result['code'] ?? null) === 2301, 'Transfer query keeps registry code 2301');

// A failure that is not a registry answer stays uncertain for a write.
$result = ['error' => 'Connection closed'];
check(Lifecycle::status('host.create', ['hostname' => 'ns1.example.net'], $result) === 'unknown', 'Write without a registry answer stays unknown');

exit($failures === 0 ? 0 : 1);
