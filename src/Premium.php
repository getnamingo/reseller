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

use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use PDO;
use Throwable;

final class Premium
{
    public static function settings(PDO $pdo, string $registry, string $name): ?array
    {
        $row = PanelData::rows($pdo, "SELECT has_premiums, fee_version, premium_markup FROM registry_tlds
            WHERE registry_id = ? AND RIGHT(?, CHAR_LENGTH(tld) + 1) = CONCAT('.', tld)
            ORDER BY CHAR_LENGTH(tld) DESC LIMIT 1", [$registry, $name])[0] ?? null;
        return !empty($row['has_premiums']) ? $row : null;
    }

    public static function login(array &$config, array $settings): void
    {
        $uri = $settings['fee_version'] === '1.0' ? 'urn:ietf:params:xml:ns:epp:fee-1.0' : 'urn:ietf:params:xml:ns:fee-0.9';
        $config['loginExtensions'] ??= ['urn:ietf:params:xml:ns:secDNS-1.1', 'urn:ietf:params:xml:ns:rgp-1.0'];
        if (!in_array($uri, $config['loginExtensions'], true)) { $config['loginExtensions'][] = $uri; }
    }

    private static function unavailable(): never
    {
        throw new ApiException(409, 'fee_unavailable', 'Cannot confirm the registry fee. Request a new quote.');
    }

    // Only the selling price and its account-bound proof leave the server.
    private static function token(string $amount, array $context): string
    {
        return $amount . ':' . bin2hex(Crypto::hmac(Util::json(['premium', $amount, $context])));
    }

    public static function accepted(mixed $token, string $registry, string $owner, string $name, string $op, int $years, string $currency): string
    {
        $amount = is_string($token) ? explode(':', $token, 2)[0] : '';
        if (!$amount || !hash_equals(self::token($amount, [$registry, $owner, $name, $op, $years, $currency]), $token)) {
            throw new ApiException(409, 'price_changed', 'Check the current domain price and confirm it again.');
        }
        return Util::money($amount);
    }

    public static function fee(object $epp, array $settings, string $name, string $op, int $years, string $currency): array
    {
        $result = $epp->domainCheckFee(['domainname' => $name, 'command' => $op, 'years' => max(1, $years),
            'feeVersion' => $settings['fee_version'], 'currency' => $currency]);
        $entry = $result['domains'][0] ?? [];
        if ((int) ($result['code'] ?? 0) !== 1000 || isset($result['error']) || strtolower($entry['name'] ?? '') !== $name) {
            self::unavailable();
        }
        if ($op === 'create' && !is_bool($entry['avail'] ?? null)) { self::unavailable(); }
        if ($op === 'create' && !$entry['avail']) {
            return ['entry' => $entry, 'unavailable' => true];
        }
        $class = strtolower(trim($result['feeClass'] ?? ''));
        $fees = $result['feeAmounts'] ?? [];
        if (($result['currency'] ?? null) !== $currency || !$fees || $class === '') { self::unavailable(); }
        $cost = BigDecimal::zero();
        foreach ($fees as $fee) {
            if (!is_string($fee) || !preg_match('/^[0-9]+(?:[.][0-9]+)?$/D', $fee)) { self::unavailable(); }
            $cost = $cost->plus($fee);
        }
        if (in_array($class, ['standard', 'normal', 'regular', 'default'], true)) { return ['entry' => $entry]; }
        $amount = $cost->multipliedBy(BigDecimal::of($settings['premium_markup'])->plus(100))
            ->dividedBy(100, 2, RoundingMode::HALF_UP);
        return ['entry' => $entry, 'amount' => Util::money((string) $amount), 'feeAmount' => $fees];
    }

    private static function quote(PDO $pdo, object $epp, array $settings, string $registry, string $owner,
        string $name, string $op, int $years, string $currency): array
    {
        $fee = self::fee($epp, $settings, $name, $op, $years, $currency);
        $entry = $fee['entry'];
        if (!isset($fee['amount'])) { return $entry; }
        $entry['premium'] = ['amount' => $fee['amount'], 'currency' => $currency, 'operation' => $op, 'years' => $years,
            'token' => self::token($fee['amount'], [$registry, $owner, $name, $op, $years, $currency])];
        if ($op === 'create') {
            $renew = self::fee($epp, $settings, $name, 'renew', 1, $currency);
            [$annual, $unit] = isset($renew['amount']) ? [$renew['amount'], $currency]
                : Ledger::price($pdo, $registry, $owner, 'domain.renew', ['domainname' => $name, 'regperiod' => 1], $currency);
            if ($unit !== $currency) { self::unavailable(); }
            $entry['premium']['renewal'] = $annual;
        }
        return $entry;
    }

    public static function check(PDO $pdo, object $epp, array $settings, string $registry, string $owner, string $currency, array $params): array
    {
        $op = $params['fee_operation'] ?? 'create';
        $years = $op === 'restore' ? 0 : DomainParams::years($params);
        if (!in_array($op, ['create','renew','transfer','restore'], true)) {
            throw new ApiException(422, 'invalid_fee_query', 'Choose a supported operation and term.');
        }
        $normal = $entries = [];
        foreach ($params['domains'] as $domain) {
            $name = strtolower($domain);
            if (!isset($settings[$name])) { $normal[] = $name; continue; }
            try {
                $entries[] = self::quote($pdo, $epp, $settings[$name], $registry, $owner, $name, $op, $years, $currency);
            } catch (ApiException $e) {
                if (count($params['domains']) === 1) { throw $e; }
                $entries[] = ['name' => $name, 'avail' => null, 'reason' => $e->getMessage(), 'fee_error' => $e->errorCode];
            }
        }
        $result = $normal ? $epp->domainCheck(['domains' => $normal]) : ['code' => 1000, 'domains' => []];
        if ((int) ($result['code'] ?? 0) === 1000) { $result['domains'] = array_merge($result['domains'], $entries); }
        return $result;
    }

    public static function confirm(array $prices, array $input): void
    {
        if ($prices !== ($input['_approved'] ?? [])) {
            throw new ApiException(409, 'confirm_premium', 'Review premium pricing.', $prices);
        }
    }

    // Interactive quotes run before any wallet reservation or EPP write.
    public static function prepare(PDO $pdo, string $registry, string $owner, string $command, array &$params): ?array
    {
        if ($command === 'domain.create_dnssec') { $command = 'domain.create'; }
        if (!CommandCatalog::requiresPrice($command) || ($command === 'domain.transfer' && $params['op'] !== 'request')) { return null; }
        $op = substr($command, 7);
        [$name, $years] = CommandCatalog::priceKey($command, $params);
        $settings = self::settings($pdo, $registry, $name);
        if (!$settings) { return null; }
        Access::domains($pdo, $registry, $owner, $command, $params);
        $row = PanelData::rows($pdo, 'SELECT r.profile, r.config_nonce, r.config_cipher, w.currency FROM registries r
            JOIN reseller_registries a ON a.registry_id = r.id JOIN wallets w ON w.reseller_id = a.reseller_id
            WHERE r.id = ? AND a.reseller_id = ? AND r.enabled = 1 AND a.enabled = 1', [$registry, $owner])[0] ?? null;
        if (!$row || $row['profile'] !== 'generic') { self::unavailable(); }
        $lock = Queue::lockName($registry);
        if (!(int) PanelData::rows($pdo, 'SELECT GET_LOCK(?, 2) AS acquired', [$lock])[0]['acquired']) { self::unavailable(); }
        try {
            $config = EppWorker::validateRegistryConfig($row['profile'], json_decode(Crypto::decrypt(
                $row['config_nonce'], $row['config_cipher'], 'registry-config:' . $registry), true, 32, JSON_THROW_ON_ERROR));
            self::login($config, $settings);
            $config['connection']['timeout'] = min(8, $config['connection']['timeout']);
            $entry = EppWorker::withConnection($row['profile'], $config, static fn ($epp) =>
                self::quote($pdo, $epp, $settings, $registry, $owner, $name, $op, $years, $row['currency']));
        } catch (Throwable) {
            self::unavailable();
        } finally {
            $pdo->prepare('SELECT RELEASE_LOCK(?)')->execute([$lock]);
        }
        if ($op === 'create' && empty($entry['avail'])) {
            throw new ApiException(409, 'domain_unavailable', 'The domain is unavailable for registration.');
        }
        if (isset($entry['premium'])) { $params['premium_quote'] = $entry['premium']['token']; }
        return $entry['premium'] ?? null;
    }

    public static function dispatch(object $epp, array $settings, array $job, array $params): array
    {
        [$name, $years] = CommandCatalog::priceKey($job['command'], $params);
        $op = $job['command'] === 'domain.create_dnssec' ? 'create' : substr($job['command'], 7);
        $fee = self::fee($epp, $settings, $name, $op, $years, $job['currency']);
        if (!empty($fee['unavailable'])) { self::unavailable(); }
        if (isset($fee['amount']) !== isset($params['premium_quote']) || (isset($fee['amount']) && $fee['amount'] !== $job['price'])) {
            throw new ApiException(409, 'price_changed', 'Check the current domain price and confirm it again.');
        }
        unset($params['premium_quote']);
        if (isset($fee['amount'])) {
            $params['feeAmount'] = $fee['feeAmount'];
            $params['currency'] = $job['currency'];
            $params['feeVersion'] = $settings['fee_version'];
        }
        return $params;
    }
}
