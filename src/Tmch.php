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

namespace Namingo\ResellerApi;

use DateTimeImmutable;
use PDO;
use SimpleXMLElement;
use Throwable;

final class Tmch
{
    private const NS = 'urn:ietf:params:xml:ns:tmNotice-1.0';
    private const UNAVAILABLE = 'The trademark claims service did not return a usable notice. Try another check.';

    public static function check(object $epp, array $params, array $scope, ?callable $download = null): mixed
    {
        return self::claims($epp, Util::normalize($epp->domainCheck($params)), $scope, $download);
    }

    public static function claims(object $epp, mixed $result, array $scope, ?callable $download = null): mixed
    {
        if (!is_array($result) || (int) ($result['code'] ?? 0) !== 1000 || !is_array($result['domains'] ?? null)) {
            return $result;
        }
        foreach ($result['domains'] as &$entry) {
            $domain = strtolower((string) ($entry['name'] ?? ''));
            if (empty($scope[$domain]) || !in_array($entry['avail'] ?? null, [true, 1, '1', 'true'], true)) {
                continue;
            }
            try {
                $key = self::claimKey($epp, $domain);
                if ($key !== null) {
                    // One notice per registration attempt, even when the availability check is batched.
                    $entry['tmch_required'] = true;
                    if (count($scope) === 1) {
                        $entry['tmch_notice'] = self::notice(($download ?? self::download(...))($key), $domain) + ['key' => $key];
                    }
                }
            } catch (Throwable) {
                $entry['tmch_error'] = self::UNAVAILABLE;
            }
        }
        unset($entry);
        return $result;
    }

    private static function claimKey(object $epp, string $domain): ?string
    {
        $reply = $epp->domainCheckClaims(['domainname' => $domain]);
        $exists = (string) ($reply['status'] ?? '');
        $key = (string) ($reply['claimKey'] ?? '');
        if ((int) ($reply['code'] ?? 0) !== 1000 || (string) ($reply['phase'] ?? '') !== 'claims'
            || strtolower((string) ($reply['domain'] ?? '')) !== $domain
            || !in_array($exists, ['0', '1', 'false', 'true'], true)) {
            throw new ApiException(503, 'tmch_unavailable', self::UNAVAILABLE);
        }
        if (in_array($exists, ['0', 'false'], true) && $key === '') {
            return null;
        }
        if (!in_array($exists, ['1', 'true'], true)
            || !preg_match('#^[A-Za-z0-9_-]+(?:/[A-Za-z0-9_-]+){0,4}$#D', $key) || strlen($key) > 160) {
            throw new ApiException(503, 'tmch_unavailable', self::UNAVAILABLE);
        }
        return $key;
    }

    private static function download(string $key): string
    {
        $user = Config::get('TMCH_USERNAME', '');
        $password = Config::get('TMCH_PASSWORD', '');
        if ($user === '' || $password === '') {
            throw new ApiException(503, 'tmch_unavailable', self::UNAVAILABLE);
        }
        $host = Config::get('TMCH_TEST') === '1' ? 'test.tmcnis.org' : 'tmcnis.org';
        // A registry-supplied lookup key is a relative path with several segments.
        $curl = curl_init('https://' . $host . '/cnis/' . $key . '.xml');
        $body = '';
        curl_setopt_array($curl, [
            CURLOPT_HTTPAUTH => CURLAUTH_BASIC,
            CURLOPT_USERPWD => $user . ':' . $password,
            CURLOPT_CONNECTTIMEOUT => 3,
            CURLOPT_TIMEOUT => 8,
            CURLOPT_SSLVERSION => CURL_SSLVERSION_TLSv1_2,
            CURLOPT_WRITEFUNCTION => static function ($curl, string $chunk) use (&$body): int {
                if (strlen($body) + strlen($chunk) > 131072) {
                    return 0;
                }
                $body .= $chunk;
                return strlen($chunk);
            },
        ]);
        if (curl_exec($curl) !== true || curl_getinfo($curl, CURLINFO_RESPONSE_CODE) !== 200) {
            throw new ApiException(503, 'tmch_unavailable', self::UNAVAILABLE);
        }
        return $body;
    }

    public static function notice(string $xml, string $domain): array
    {
        if (stripos($xml, '<!DOCTYPE') !== false) {
            throw new ApiException(503, 'tmch_unavailable', self::UNAVAILABLE);
        }
        $notice = simplexml_load_string($xml, SimpleXMLElement::class, LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING);
        if ($notice === false || $notice->getName() !== 'notice') {
            throw new ApiException(503, 'tmch_unavailable', self::UNAVAILABLE);
        }
        $fields = $notice->children(self::NS);
        $id = (string) $fields->id;
        $start = (string) $fields->notBefore;
        $end = (string) $fields->notAfter;
        $now = time();
        if (strtolower((string) $fields->label) !== explode('.', $domain, 2)[0]
            || !preg_match('/^[a-f0-9]{8}[0-9]{19}$/iD', $id)
            || ($before = self::timestamp($start)) === null || $before > $now
            || ($after = self::timestamp($end)) === null || $after <= $now
            || count($fields->claim) === 0) {
            throw new ApiException(503, 'tmch_unavailable', self::UNAVAILABLE);
        }
        $claims = [];
        foreach ($fields->claim as $claim) {
            $claim->registerXPathNamespace('tm', self::NS);
            $lines = [];
            foreach ($claim->xpath('.//tm:*[not(*)]') as $field) {
                $value = trim((string) $field);
                if ($value !== '') {
                    $lines[] = ucfirst((string) preg_replace('/(?<=[a-z])(?=[A-Z])/', ' ', $field->getName())) . ': ' . $value;
                }
            }
            $claims[] = implode("\n", $lines);
        }
        return ['noticeID' => $id, 'notBefore' => $start, 'notAfter' => $end, 'claims' => $claims];
    }

    public static function domainResult(array $check, string $domain): array
    {
        if ($check['status'] === 'succeeded' && $check['command'] === 'domain.check') {
            foreach ($check['result']['domains'] ?? [] as $entry) {
                if (strtolower((string) ($entry['name'] ?? '')) === $domain) {
                    return $entry;
                }
            }
        }
        return [];
    }

    public static function acceptance(array $notice, mixed $acceptedDate): array
    {
        $accepted = self::timestamp($acceptedDate);
        $now = time();
        if (self::timestamp($notice['notAfter']) <= $now || $accepted === null || $accepted > $now
            || $accepted < max(self::timestamp($notice['notBefore']), $now - 172800)) {
            throw new ApiException(422, 'tmch_acceptance_invalid', 'Check the notice again and record its actual UTC acceptance time.');
        }
        return ['noticeID' => $notice['noticeID'], 'notAfter' => $notice['notAfter'], 'acceptedDate' => $acceptedDate];
    }

    private static function timestamp(mixed $date): ?int
    {
        if (!is_string($date) || !preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}(?:\.\d{1,6})?Z$/D', $date)) {
            return null;
        }
        $format = str_contains($date, '.') ? '!Y-m-d\TH:i:s.u\Z' : '!Y-m-d\TH:i:s\Z';
        $parsed = DateTimeImmutable::createFromFormat($format, $date, new \DateTimeZone('UTC'));
        return $parsed !== false && DateTimeImmutable::getLastErrors() === false ? $parsed->getTimestamp() : null;
    }

    public static function createNotice(PDO $pdo, object $epp, array $job, array $params): array
    {
        $domain = Ownership::name($params['domainname'], 'domain');
        $availability = Util::normalize($epp->domainCheck(['domains' => [$domain]]));
        $entry = self::domainResult(['status' => (int) ($availability['code'] ?? 0) === 1000 ? 'succeeded' : 'rejected',
            'command' => 'domain.check', 'result' => $availability], $domain);
        if (!in_array($entry['avail'] ?? null, [true, 1, '1', 'true'], true)) {
            throw new ApiException(409, 'tmch_availability_changed', 'Check the domain’s availability again before registering.');
        }
        $key = self::claimKey($epp, $domain);
        if ($key === null) {
            return [];
        }
        if ($job['command'] === 'domain.create_dnssec') {
            throw new ApiException(422, 'tmch_dnssec_unsupported', 'Register with the claims notice first, then add DS records.');
        }
        if (!empty($params['extensions'])) {
            throw new ApiException(422, 'tmch_extensions_unsupported', 'The claims create command does not support additional EPP extensions.');
        }
        $checkId = $params['tmch_check'] ?? null;
        $check = is_string($checkId) && Util::isUuid($checkId) ? Ledger::fetchJob($pdo, $checkId, $job['reseller_id']) : null;
        $notice = $check !== null && $check['registry_uuid'] === $job['registry_id']
            ? (self::domainResult($check, $domain)['tmch_notice'] ?? null) : null;
        if ($notice === null || !hash_equals($notice['key'], $key)) {
            throw new ApiException(422, 'tmch_acceptance_required', 'Run a single-domain check, read the claims notice and confirm acceptance before registering.');
        }
        return self::acceptance($notice, $params['acceptedDate'] ?? null);
    }
}
