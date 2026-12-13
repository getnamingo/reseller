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

use PDO;
use Throwable;

/** A bounded, short-lived cache and queue for read-only storefront availability. */
final class PublicDomainChecks
{
    public static function submit(PDO $pdo, array $catalog, array $names, string $ip): void
    {
        PanelAccounts::limitRequest($pdo, 'storefront-search-ip', $ip, 25);
        PanelAccounts::limitRequest($pdo, 'storefront-search-global', 'all', 400);
        $stmt = $pdo->prepare("INSERT INTO public_domain_checks (registry_id, domainname, expires_at)
            VALUES (?, ?, UTC_TIMESTAMP(6) + INTERVAL 90 SECOND)
            ON DUPLICATE KEY UPDATE
                premium_json = IF(expires_at <= UTC_TIMESTAMP(6), NULL, premium_json),
                result = IF(expires_at <= UTC_TIMESTAMP(6), NULL, result),
                dispatched_until = IF(expires_at <= UTC_TIMESTAMP(6), NULL, dispatched_until),
                dispatch_id = IF(expires_at <= UTC_TIMESTAMP(6), NULL, dispatch_id),
                expires_at = IF(expires_at <= UTC_TIMESTAMP(6), VALUES(expires_at), expires_at)");
        foreach ($names as $name) {
            $listing = Storefront::listing($catalog, $name);
            if ($listing !== null && $listing['registration'] !== []) {
                $stmt->execute([$listing['registry_id'], $name]);
            }
        }
    }

    public static function applyPrice(PDO $pdo, array &$listing, string $name): void
    {
        if (empty($listing['has_premiums'])) { return; }
        $cached = PanelData::rows($pdo, 'SELECT result, premium_json FROM public_domain_checks
            WHERE registry_id = ? AND domainname = ? AND expires_at > UTC_TIMESTAMP(6)', [$listing['registry_id'], $name])[0] ?? [];
        if (($cached['result'] ?? null) === 'available' && !$cached['premium_json']) { return; }
        $price = json_decode($cached['premium_json'] ?? 'null', true);
        $listing['premium'] = $price !== null;
        foreach ($listing['registration'] as $years => &$term) {
            $term['display'] = $price && $years === 1 ? $price['amount'] . ' ' . $price['currency'] : 'Quote at checkout';
        }
        $listing['renewal'] = $price ? ['period' => 1, 'display' => $price['renewal'] . ' ' . $price['currency']] : null;
    }

    public static function status(PDO $pdo, array $listing, string $name): string
    {
        $row = PanelData::rows($pdo, 'SELECT result FROM public_domain_checks
            WHERE registry_id = ? AND domainname = ? AND expires_at > UTC_TIMESTAMP(6)', [$listing['registry_id'], $name])[0] ?? null;
        return $row === null ? 'unknown' : ($row['result'] ?? 'pending');
    }

    /** Called under Queue's dispatch lock, after normal jobs have been dispatched. */
    public static function dispatch(PDO $pdo, callable $send): int
    {
        $registry = $pdo->query("SELECT registry_id FROM public_domain_checks WHERE result IS NULL
            AND expires_at > UTC_TIMESTAMP(6) AND (dispatched_until IS NULL OR dispatched_until <= UTC_TIMESTAMP(6))
            ORDER BY expires_at LIMIT 1")->fetchColumn();
        if ($registry === false) {
            return 0;
        }
        $dispatch = Util::uuid();
        $limit = Storefront::SEARCH_LIMIT;
        $claim = $pdo->prepare("UPDATE public_domain_checks SET dispatch_id = ?, dispatched_until = UTC_TIMESTAMP(6) + INTERVAL 60 SECOND
            WHERE registry_id = ? AND result IS NULL AND expires_at > UTC_TIMESTAMP(6)
              AND (dispatched_until IS NULL OR dispatched_until <= UTC_TIMESTAMP(6)) ORDER BY expires_at LIMIT {$limit}");
        $claim->execute([$dispatch, $registry]);
        try {
            if ($claim->rowCount() > 0 && $send(['kind' => 'public-domain-check', 'registry_id' => $registry, 'dispatch_id' => $dispatch]) !== false) {
                return 1;
            }
        } catch (Throwable) {
            // Let the next dispatch tick try again.
        }
        self::release($pdo, $dispatch);
        return 0;
    }

    public static function inflight(PDO $pdo): bool
    {
        return (bool) $pdo->query('SELECT 1 FROM public_domain_checks
            WHERE dispatch_id IS NOT NULL AND dispatched_until > UTC_TIMESTAMP(6) LIMIT 1')->fetchColumn();
    }

    public static function run(PDO $pdo, string $registry, string $dispatch): array
    {
        $lock = $pdo->prepare('SELECT GET_LOCK(?, 0)');
        $lock->execute([Queue::lockName($registry)]);
        if ((string) $lock->fetchColumn() !== '1') {
            self::release($pdo, $dispatch);
            return ['ok' => true];
        }
        try {
            $results = self::queryRegistry($pdo, $registry, $dispatch);
            $stmt = $pdo->prepare("UPDATE public_domain_checks
                SET result = ?, premium_json = ?, expires_at = UTC_TIMESTAMP(6) + INTERVAL 60 SECOND, dispatch_id = NULL, dispatched_until = NULL
                WHERE dispatch_id = ? AND domainname = ?");
            foreach ($results as $name => $status) {
                $stmt->execute([$status['status'] ?? $status, isset($status['premium']) ? Util::json($status['premium']) : null, $dispatch, $name]);
            }
        } finally {
            $pdo->prepare('SELECT RELEASE_LOCK(?)')->execute([Queue::lockName($registry)]);
        }
        return ['ok' => true];
    }

    private static function queryRegistry(PDO $pdo, string $registry, string $dispatch): array
    {
        $rows = PanelData::rows($pdo, 'SELECT c.domainname, t.tld, t.has_premiums, t.fee_version, t.premium_markup, r.profile, r.config_nonce, r.config_cipher
            FROM public_domain_checks c JOIN registries r ON r.id = c.registry_id
            JOIN registry_tlds t ON t.registry_id = c.registry_id AND t.tld = SUBSTRING(c.domainname, LOCATE(\'.\', c.domainname) + 1)
            WHERE c.dispatch_id = ? AND c.registry_id = ? AND c.expires_at > UTC_TIMESTAMP(6) AND c.dispatched_until > UTC_TIMESTAMP(6)
              AND r.enabled = 1 AND r.signup_public = 1 AND t.enabled = 1 AND t.signup_public = 1', [$dispatch, $registry]);
        if ($rows === [] || Config::get('PLATFORM_MODE') !== 'registrar') {
            return [];
        }
        $names = array_column($rows, 'domainname');
        $results = array_fill_keys($names, 'unknown');
        $row = $rows[0];
        $socketTimeout = ini_get('default_socket_timeout');
        try {
            $config = json_decode(Crypto::decrypt($row['config_nonce'], $row['config_cipher'], 'registry-config:' . $registry), true, 32, JSON_THROW_ON_ERROR);
            $config = EppWorker::validateRegistryConfig($row['profile'], $config);
            $config['connection']['timeout'] = min(8, $config['connection']['timeout']);
            // The EPP client reads the TLS greeting before the worker sets the stream timeout.
            ini_set('default_socket_timeout', (string) $config['connection']['timeout']);
            $params = ['domains' => $names];
            CommandCatalog::validateParams('domain.check', $params, $row['profile']);
            $fees = [];
            foreach ($rows as $zone) {
                if (!$zone['has_premiums']) { continue; }
                if ($row['profile'] !== 'generic') { return $results; }
                $fees[$zone['domainname']] = $zone;
                Premium::login($config, $zone);
            }
            $result = Util::normalize(EppWorker::withConnection($row['profile'], $config,
                static fn ($epp) => $fees ? Premium::check($pdo, $epp, $fees, $registry, CommandCatalog::GLOBAL_PRICE_UUID,
                    strtoupper(Config::get('PANEL_REGISTRATION_CURRENCY', 'EUR')), $params) : $epp->domainCheck($params)));
            if (isset($result['error']) || (int) ($result['code'] ?? 0) !== 1000 || !is_array($result['domains'] ?? null)) {
                return $results;
            }
            foreach ($result['domains'] as $domain) {
                $name = is_string($domain['name'] ?? null) ? strtolower($domain['name']) : '';
                if (isset($results[$name])) {
                    $results[$name] = match ($domain['avail'] ?? null) {
                        true, 1, '1', 'true' => 'available',
                        false, 0, '0', 'false' => 'unavailable',
                        default => 'unknown',
                    };
                    if (isset($domain['premium'])) {
                        unset($domain['premium']['token']);
                        $results[$name] = ['status' => $results[$name], 'premium' => $domain['premium']];
                    }
                }
            }
        } catch (Throwable $e) {
            error_log('panel.public_domain_check_failed type=' . get_class($e));
        } finally {
            if ($socketTimeout !== false) {
                ini_set('default_socket_timeout', $socketTimeout);
            }
        }
        return $results;
    }

    private static function release(PDO $pdo, string $dispatch): void
    {
        $pdo->prepare('UPDATE public_domain_checks SET dispatch_id = NULL, dispatched_until = UTC_TIMESTAMP(6) + INTERVAL 3 SECOND
            WHERE dispatch_id = ?')->execute([$dispatch]);
    }
}
