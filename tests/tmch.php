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

use Namingo\ResellerApi\{ApiException, Tmch};

require_once dirname(__DIR__) . '/src/Core.php';
require_once dirname(__DIR__) . '/src/Tmch.php';

function check(bool $ok, string $message): void
{
    if (!$ok) {
        throw new RuntimeException($message);
    }
}

$before = gmdate('Y-m-d\TH:i:s\Z', time() - 60);
$after = gmdate('Y-m-d\TH:i:s\Z', time() + 3600);
$id = '370d0b7c9223372036854775807';
$xml = <<<XML
<tmNotice:notice xmlns:tmNotice="urn:ietf:params:xml:ns:tmNotice-1.0">
    <tmNotice:id>$id</tmNotice:id>
    <tmNotice:notBefore>$before</tmNotice:notBefore>
    <tmNotice:notAfter>$after</tmNotice:notAfter>
    <tmNotice:label>claimed</tmNotice:label>
    <tmNotice:claim>
        <tmNotice:markName>Example One</tmNotice:markName>
        <tmNotice:jurDesc>Example jurisdiction</tmNotice:jurDesc>
        <tmNotice:goodsAndServices>Example services</tmNotice:goodsAndServices>
    </tmNotice:claim>
</tmNotice:notice>
XML;
$epp = new class {
    public array $checks = [];

    public function domainCheck(array $params): array
    {
        return ['code' => 1000, 'domains' => array_map(
            static fn (string $name): array => ['name' => $name, 'avail' => $name === 'taken.example' ? '0' : '1'],
            $params['domains']
        )];
    }

    public function domainCheckClaims(array $params): array
    {
        $name = $params['domainname'];
        $this->checks[] = $name;
        return match ($name) {
            'claimed.example' => ['code' => 1000, 'domain' => $name, 'phase' => 'claims', 'status' => '1', 'claimKey' => '2026121300/A/2/3/example'],
            'plain.example' => ['code' => 1000, 'domain' => $name, 'phase' => 'claims', 'status' => '0'],
            default => ['code' => 2307],
        };
    }
};
$download = static function (string $key) use ($xml): string {
    check($key === '2026121300/A/2/3/example', 'CNIS receives the full registry lookup path.');
    return $xml;
};
$domains = ['plain.example' => true, 'taken.example' => true, 'unmarked.example' => false, 'failed.example' => true];
$result = Tmch::check($epp, ['domains' => array_keys($domains)], $domains, $download);
check($epp->checks === ['plain.example', 'failed.example'], 'Only available names in marked TLDs get a Claims check.');
check(!isset($result['domains'][0]['tmch_required']) && isset($result['domains'][3]['tmch_error']), 'A no-match is distinct from a failed Claims check.');
$result = Tmch::check($epp, ['domains' => ['claimed.example']], ['claimed.example' => true], $download);
$notice = $result['domains'][0]['tmch_notice'];
check($notice['noticeID'] === $id && $notice['notAfter'] === $after && str_contains($notice['claims'][0], 'Example services'), 'The CNIS notice provides the fields and trademark information.');
$accepted = gmdate('Y-m-d\TH:i:s\Z');
check(Tmch::acceptance($notice, $accepted) === ['noticeID' => $id, 'notAfter' => $after, 'acceptedDate' => $accepted], 'EPP notice parameters are taken from CNIS and the recorded acceptance.');
foreach ([gmdate('Y-m-d\TH:i:s\Z', time() - 120), 'invalid'] as $date) {
    try {
        Tmch::acceptance($notice, $date);
        throw new RuntimeException('Invalid acceptance was allowed.');
    } catch (ApiException $e) {
        check($e->errorCode === 'tmch_acceptance_invalid', 'Invalid dates must fail before the EPP write.');
    }
}
try {
    Tmch::notice($xml, 'another.example');
    throw new RuntimeException('The notice was accepted for the wrong domain.');
} catch (ApiException $e) {
    check($e->errorCode === 'tmch_unavailable', 'CNIS notice must match the domain label.');
}

$pdo = new class extends PDO {
    public function __construct() {}
};
$job = ['command' => 'domain.create'];
check(Tmch::createNotice($pdo, $epp, $job, ['domainname' => 'plain.example']) === [], 'An unmatched name keeps the normal create path.');
try {
    Tmch::createNotice($pdo, $epp, $job, ['domainname' => 'claimed.example']);
    throw new RuntimeException('A matched name was allowed without acceptance.');
} catch (ApiException $e) {
    check($e->errorCode === 'tmch_acceptance_required', 'A matched name blocks an ordinary create before dispatch.');
}

echo "TMCH checks passed.\n";
