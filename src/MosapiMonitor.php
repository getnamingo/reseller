<?php

/*
 * Adapts the Namingo Registrar FOSSBilling Mosapimonitor service.
 * Copyright (c) 2023-2026 Taras Kondratyuk
 * Copyright (c) 2025-2026 Namingo contributors
 * Copyright (c) 2026 Terbora Ltd.
 * SPDX-License-Identifier: Apache-2.0
 */

declare(strict_types=1);

namespace Namingo\ResellerApi;

use GuzzleHttp\Client;
use GuzzleHttp\ClientInterface;
use GuzzleHttp\Cookie\CookieJar;
use GuzzleHttp\Exception\GuzzleException;
use JsonException;
use Psr\Http\Message\ResponseInterface;

final class MosapiMonitor
{
    public function __construct(private readonly ClientInterface $client = new Client())
    {
    }

    public static function enabled(): bool
    {
        return Config::get('PLATFORM_MODE') === 'registrar' && Config::get('MOSAPI_ENABLED') === '1';
    }

    public function data(bool $refresh = false): array
    {
        if (!self::enabled()) {
            throw new ApiException(404, 'not_found', 'Page was not found.');
        }
        $ianaId = trim(Config::get('MOSAPI_IANA_ID', ''));
        $username = trim(Config::get('MOSAPI_USERNAME', ''));
        $password = Config::get('MOSAPI_PASSWORD', '');
        $sourceIp = trim(Config::get('MOSAPI_SOURCE_IP', ''));
        if (!preg_match('/^[1-9][0-9]*$/D', $ianaId) || $username === '' || $password === ''
            || ($sourceIp !== '' && !filter_var($sourceIp, FILTER_VALIDATE_IP))) {
            throw new ApiException(503, 'mosapi_not_configured', 'Configure the MoSAPI IANA ID, credentials, and optional source IP in .env.');
        }

        $showDomains = Config::get('MOSAPI_SHOW_DOMAINS') === '1';
        $ttl = max(0, Config::int('MOSAPI_CACHE_TTL', 290));
        $key = hash('sha256', $ianaId . ':' . $username . ':' . $sourceIp . ':' . (int) $showDomains);
        $cache = $_SESSION['mosapi_monitor'] ?? null;
        if (!$refresh && ($cache['key'] ?? null) === $key && $cache['expires'] > time() && $ttl > 0) {
            return $cache['data'] + ['cached' => true];
        }

        $base = 'https://mosapi.icann.org/rr/' . $ianaId;
        $timeout = max(1, min(15, Config::int('MOSAPI_TIMEOUT', 10)));
        $cookies = new CookieJar();
        $options = [
            'cookies' => $cookies,
            'allow_redirects' => false,
            'http_errors' => false,
            'headers' => ['Accept' => 'application/json'],
            'timeout' => $timeout,
            'connect_timeout' => min(3, $timeout),
        ];
        if ($sourceIp !== '') {
            $options['curl'] = [CURLOPT_INTERFACE => $sourceIp];
        }
        $login = $this->request($base . '/login', $options + ['auth' => [$username, $password, 'basic']]);
        $status = $login->getStatusCode();
        if ($status !== 200 || $cookies->getCookieByName('id') === null) {
            $message = match ($status) {
                401 => 'ICANN rejected the MoSAPI credentials.',
                403 => 'ICANN denied MoSAPI access. Check the permitted source IP.',
                default => 'ICANN MoSAPI did not establish a session.',
            };
            throw new ApiException(502, 'mosapi_login_failed', $message);
        }

        $data = ['iana_id' => $ianaId, 'show_domains' => $showDomains, 'fetched_at' => time(), 'errors' => []];
        try {
            foreach (['state' => '/monitoring/state', 'metrica' => '/metrica/domainList/latest'] as $report => $path) {
                $data[$report] = null;
                try {
                    $data[$report] = $this->report($base . '/v2' . $path, $options);
                } catch (ApiException $e) {
                    $data['errors'][$report] = $e->getMessage();
                }
            }
        } finally {
            try {
                $this->request($base . '/logout', $options);
            } catch (ApiException) {
                // An expired or unreachable session does not invalidate a report already received.
            }
        }

        if (!$showDomains && isset($data['metrica']['domainListData']) && is_array($data['metrica']['domainListData'])) {
            foreach ($data['metrica']['domainListData'] as &$entry) {
                if (is_array($entry)) {
                    unset($entry['domains']);
                }
            }
            unset($entry);
        }
        if ($data['errors'] === [] && $ttl > 0) {
            $_SESSION['mosapi_monitor'] = ['key' => $key, 'expires' => $data['fetched_at'] + $ttl, 'data' => $data];
        }
        return $data;
    }

    private function request(string $url, array $options): ResponseInterface
    {
        try {
            return $this->client->request('GET', $url, $options);
        } catch (GuzzleException) {
            throw new ApiException(502, 'mosapi_unreachable', 'Could not reach ICANN MoSAPI.');
        }
    }

    private function report(string $url, array $options): ?array
    {
        $response = $this->request($url, $options);
        $status = $response->getStatusCode();
        if ($status === 404) {
            return null;
        }
        if ($status !== 200) {
            throw new ApiException(502, 'mosapi_report_failed', "ICANN MoSAPI returned HTTP $status for this report.");
        }
        try {
            $data = json_decode((string) $response->getBody(), true, 32, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            $data = null;
        }
        if (!is_array($data) || ($data['version'] ?? null) !== 2) {
            throw new ApiException(502, 'mosapi_invalid_report', 'ICANN MoSAPI did not return a valid v2 report.');
        }
        return $data;
    }
}
