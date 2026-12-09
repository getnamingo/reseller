<?php

/*
 * Adapted from Namingo Registrar's FOSSBilling check.php.
 * Copyright (c) 2023-2026 Taras Kondratyuk
 * Copyright (c) 2025-2026 Namingo contributors
 * Copyright (c) 2026 Terbora Ltd.
 * SPDX-License-Identifier: Apache-2.0
 * Modified for ONE's public panel, configuration and request limits.
 */

declare(strict_types=1);

namespace Namingo\ResellerApi;

use PDO;

final class RegistrationLookup
{
    private const MAX_BYTES = 1048576;

    public static function protocols(): array
    {
        if (Config::get('PLATFORM_MODE') !== 'registrar') {
            return [];
        }
        return array_keys(array_filter([
            'whois' => Config::get('PANEL_WHOIS_HOST'),
            'rdap' => Config::get('PANEL_RDAP_URL'),
        ]));
    }

    public static function lookup(PDO $pdo, mixed $type, mixed $input, string $ip): array
    {
        $protocols = self::protocols();
        if ($protocols === []) {
            throw new ApiException(404, 'not_found', 'Page was not found.');
        }
        if (!is_string($type) || !in_array($type, $protocols, true)) {
            throw new ApiException(422, 'invalid_lookup_type', 'Choose a configured lookup protocol.');
        }
        if (!is_string($input) || strlen($input) > 1024 || preg_match('/[\x00-\x1f\x7f]/', $input)) {
            throw new ApiException(422, 'invalid_domain', 'Enter a valid domain name.');
        }
        $domain = Storefront::domain(trim($input));
        if (str_ends_with($domain, '.')) {
            $domain = substr($domain, 0, -1);
        }
        if (strlen($domain) > 253 || !str_contains($domain, '.') || !filter_var($domain, FILTER_VALIDATE_DOMAIN, FILTER_FLAG_HOSTNAME)
            || filter_var($domain, FILTER_VALIDATE_IP)) {
            throw new ApiException(422, 'invalid_domain', 'Enter a valid domain name.');
        }

        // Reuse the storefront's persistent per-IP and global request limits.
        PanelAccounts::limitRequest($pdo, 'registration-lookup-ip', $ip, 25);
        PanelAccounts::limitRequest($pdo, 'registration-lookup-global', 'all', 400);
        $result = $type === 'whois' ? self::whois($domain) : self::rdap($domain);
        return ['domain' => $domain, 'type' => $type, 'result' => $result];
    }

    private static function whois(string $domain): string
    {
        $host = Config::required('PANEL_WHOIS_HOST');
        if (!filter_var($host, FILTER_VALIDATE_IP) && !filter_var($host, FILTER_VALIDATE_DOMAIN, FILTER_FLAG_HOSTNAME)) {
            throw new ApiException(503, 'lookup_unavailable', 'WHOIS is temporarily unavailable.');
        }
        if (filter_var($host, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6)) {
            $host = '[' . $host . ']';
        }
        $socket = @fsockopen($host, 43, $errno, $errstr, 5);
        if (!$socket) {
            throw new ApiException(502, 'lookup_failed', 'Could not connect to the WHOIS server.');
        }
        try {
            stream_set_timeout($socket, 2);
            $deadline = microtime(true) + 10;
            $query = $domain . "\r\n";
            if (@fwrite($socket, $query) !== strlen($query)) {
                throw new ApiException(502, 'lookup_failed', 'WHOIS query failed.');
            }
            $output = '';
            while (!feof($socket) && microtime(true) < $deadline) {
                $chunk = @fread($socket, min(8192, self::MAX_BYTES + 1 - strlen($output)));
                if ($chunk === false || stream_get_meta_data($socket)['timed_out']) {
                    throw new ApiException(502, 'lookup_failed', 'WHOIS query timed out or failed.');
                }
                $output .= $chunk;
                if (strlen($output) > self::MAX_BYTES) {
                    throw new ApiException(502, 'lookup_failed', 'WHOIS response is too large.');
                }
            }
            if (!feof($socket) || microtime(true) >= $deadline || trim($output) === '') {
                throw new ApiException(502, 'lookup_failed', 'WHOIS returned an incomplete or empty response.');
            }
            return mb_scrub($output, 'UTF-8');
        } finally {
            fclose($socket);
        }
    }

    private static function rdap(string $domain): string
    {
        // Full domain lookup prefix, for example https://rdap.example.com/domain/.
        $base = Config::required('PANEL_RDAP_URL');
        $parts = parse_url($base);
        if (!filter_var($base, FILTER_VALIDATE_URL) || $parts === false || ($parts['scheme'] ?? '') !== 'https'
            || empty($parts['host']) || isset($parts['user']) || isset($parts['pass']) || isset($parts['query']) || isset($parts['fragment'])) {
            throw new ApiException(503, 'lookup_unavailable', 'RDAP is temporarily unavailable.');
        }
        $ch = curl_init();
        $output = '';
        $tooLarge = false;
        if (!curl_setopt_array($ch, [
            CURLOPT_URL => rtrim($base, '/') . '/' . rawurlencode($domain),
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_CONNECTTIMEOUT => 5,
            CURLOPT_TIMEOUT => 10,
            CURLOPT_PROTOCOLS_STR => 'HTTPS',
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
            CURLOPT_HTTPHEADER => ['Accept: application/rdap+json, application/json'],
            CURLOPT_WRITEFUNCTION => static function ($ch, string $data) use (&$output, &$tooLarge): int {
                if (strlen($output) + strlen($data) > self::MAX_BYTES) {
                    $tooLarge = true;
                    return 0;
                }
                $output .= $data;
                return strlen($data);
            },
        ])) {
            throw new ApiException(503, 'lookup_unavailable', 'RDAP is temporarily unavailable.');
        }
        $result = curl_exec($ch);
        $status = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        if ($result === false) {
            throw new ApiException(502, 'lookup_failed', $tooLarge ? 'RDAP response is too large.' : 'Could not fetch RDAP data.');
        }
        if ($status === 404) {
            throw new ApiException(404, 'domain_not_found', 'The RDAP server has no record for this domain.');
        }
        if ($status === 429) {
            throw new ApiException(429, 'rate_limited', 'The RDAP server is busy. Try again later.');
        }
        if ($status !== 200) {
            throw new ApiException(502, 'lookup_failed', 'Could not fetch RDAP data.');
        }
        $record = json_decode($output, false, 64);
        if (!is_object($record) || ($record->objectClassName ?? null) !== 'domain'
            || !is_string($record->ldhName ?? null) || strcasecmp($record->ldhName, $domain) !== 0) {
            throw new ApiException(502, 'lookup_failed', 'The RDAP server returned an invalid domain response.');
        }
        return $output;
    }
}
