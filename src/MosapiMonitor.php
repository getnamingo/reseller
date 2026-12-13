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
use PDO;
use Psr\Http\Message\ResponseInterface;

final class MosapiMonitor
{
    private const LOGIN_INTERVAL = 300;

    public function __construct(private readonly PDO $pdo, private readonly ClientInterface $client = new Client())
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
        if (!preg_match('/^[1-9][0-9]{0,31}$/D', $ianaId) || $username === '' || $password === ''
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
        $options = [
            'allow_redirects' => false,
            'http_errors' => false,
            'headers' => ['Accept' => 'application/json'],
            'timeout' => $timeout,
            'connect_timeout' => min(3, $timeout),
        ];
        if ($sourceIp !== '') {
            $options['curl'] = [CURLOPT_INTERFACE => $sourceIp];
        }
        $auth = [$username, $password, 'basic'];
        $fingerprint = Crypto::hmac(Util::json([$username, $password, $sourceIp]));
        [$options['cookies'], $generation] = $this->session($ianaId, $base, $options, $auth, $fingerprint);

        $data = ['iana_id' => $ianaId, 'show_domains' => $showDomains, 'fetched_at' => time(), 'errors' => []];
        foreach (['state' => '/monitoring/state', 'metrica' => '/metrica/domainList/latest'] as $report => $path) {
            $data[$report] = null;
            try {
                try {
                    $data[$report] = $this->report($base . '/v2' . $path, $options);
                } catch (ApiException $e) {
                    if ($e->errorCode !== 'mosapi_session_expired') {
                        throw $e;
                    }
                    [$options['cookies'], $generation] = $this->session($ianaId, $base, $options, $auth, $fingerprint, $generation);
                    $data[$report] = $this->report($base . '/v2' . $path, $options);
                }
            } catch (ApiException $e) {
                $data['errors'][$report] = $e->getMessage();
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

    private function session(string $ianaId, string $base, array $options, #[\SensitiveParameter] array $auth,
        string $fingerprint, ?string $rejected = null): array
    {
        $lockName = 'mosapi:' . $ianaId;
        $lock = $this->pdo->prepare('SELECT GET_LOCK(?, 15)');
        $lock->execute([$lockName]);
        if ((int) $lock->fetchColumn() !== 1) {
            throw new ApiException(503, 'mosapi_session_busy', 'Another request is opening the ICANN MoSAPI session. Try again shortly.');
        }

        try {
            $query = $this->pdo->prepare('SELECT * FROM mosapi_sessions WHERE iana_id = ?');
            $query->execute([$ianaId]);
            $session = $query->fetch(PDO::FETCH_ASSOC) ?: [];
            $now = (int) $this->pdo->query('SELECT UNIX_TIMESTAMP()')->fetchColumn();
            $nonce = $session['cookie_nonce'] ?? null;
            $aad = 'mosapi-session:' . $ianaId;
            if ($nonce !== null && $nonce !== $rejected && $session['expires_at'] > $now
                && hash_equals($session['config_hash'], $fingerprint)) {
                $cookies = json_decode(Crypto::decrypt($nonce, $session['cookie_cipher'], $aad), true, 32, JSON_THROW_ON_ERROR);
                return [new CookieJar(false, $cookies), $nonce];
            }
            if ($nonce !== null && $nonce === $rejected) {
                $this->pdo->prepare('UPDATE mosapi_sessions SET cookie_nonce = NULL, cookie_cipher = NULL, expires_at = 0 WHERE iana_id = ?')
                    ->execute([$ianaId]);
            }
            $nextLogin = (int) ($session['next_login_at'] ?? 0);
            if ($nextLogin > $now) {
                throw self::loginLimited($nextLogin);
            }

            // Reserve the login window durably before sending the request, which may time out after ICANN receives it.
            $nextLogin = $now + self::LOGIN_INTERVAL + 1; // The database clock is rounded to whole seconds.
            $this->pdo->prepare('REPLACE INTO mosapi_sessions (iana_id, config_hash, next_login_at) VALUES (?, ?, ?)')
                ->execute([$ianaId, $fingerprint, $nextLogin]);
            $cookies = new CookieJar();
            $options['cookies'] = $cookies;
            $login = $this->request($base . '/login', $options + ['auth' => $auth]);
            $status = $login->getStatusCode();
            if ($status === 429) {
                $retry = $login->getHeaderLine('Retry-After');
                $now = (int) $this->pdo->query('SELECT UNIX_TIMESTAMP()')->fetchColumn();
                $nextLogin = max($now + self::LOGIN_INTERVAL + 1, ctype_digit($retry) ? $now + (int) $retry : (int) strtotime($retry));
                $this->pdo->prepare('UPDATE mosapi_sessions SET next_login_at = ? WHERE iana_id = ?')->execute([$nextLogin, $ianaId]);
                throw self::loginLimited($nextLogin);
            }
            $cookie = $cookies->getCookieByName('id');
            if ($status !== 200 || $cookie === null) {
                $message = match ($status) {
                    401 => 'ICANN rejected the MoSAPI credentials.',
                    403 => 'ICANN denied MoSAPI access. Check the permitted source IP.',
                    default => 'ICANN MoSAPI did not establish a session.',
                };
                throw new ApiException(502, 'mosapi_login_failed', $message);
            }
            [$nonce, $cipher] = Crypto::encrypt(Util::json($cookies->toArray()), $aad);
            $this->pdo->prepare('UPDATE mosapi_sessions SET cookie_nonce = ?, cookie_cipher = ?, expires_at = ? WHERE iana_id = ?')
                ->execute([$nonce, $cipher, $cookie->getExpires() ?? ($now + 900), $ianaId]);
            return [$cookies, $nonce];
        } finally {
            $this->pdo->prepare('SELECT RELEASE_LOCK(?)')->execute([$lockName]);
        }
    }

    private static function loginLimited(int $retryAt): ApiException
    {
        return new ApiException(503, 'mosapi_login_limited', 'The ICANN MoSAPI login window opens at '
            . gmdate('Y-m-d H:i:s', $retryAt) . ' UTC.');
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
        if ($status === 401) {
            throw new ApiException(502, 'mosapi_session_expired', 'ICANN MoSAPI rejected the session.');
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
