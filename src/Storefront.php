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

final class Storefront
{
    public const SEARCH_LIMIT = 5;
    public const CART_LIMIT = 5;
    private const CART_TTL = 86400;

    public static function enabled(PDO $pdo): bool
    {
        return Config::get('PLATFORM_MODE') === 'registrar' && (bool) $pdo->query(
            'SELECT 1 FROM registry_tlds t JOIN registries r ON r.id = t.registry_id
             WHERE r.enabled = 1 AND r.signup_public = 1 AND t.enabled = 1 AND t.signup_public = 1 LIMIT 1'
        )->fetchColumn();
    }

    public static function catalog(PDO $pdo): array
    {
        $prices = [];
        foreach (PanelData::rows($pdo, 'SELECT p.registry_id, p.tld, p.command, p.period, p.amount, p.currency
            FROM registry_prices p JOIN registries r ON r.id = p.registry_id
            WHERE r.enabled = 1 AND r.signup_public = 1 AND p.reseller_id = ?', [CommandCatalog::GLOBAL_PRICE_UUID]) as $price) {
            $amount = $price['amount'];
            $price['display'] = (str_ends_with($amount, '00') ? substr($amount, 0, -2) : rtrim($amount, '0'))
                . ' ' . $price['currency'];
            $prices[$price['registry_id']][$price['tld']][$price['command']][(int) $price['period']] = $price;
        }
        $catalog = [];
        $currency = strtoupper(Config::get('PANEL_REGISTRATION_CURRENCY', 'EUR'));
        $zones = PanelData::rows($pdo, 'SELECT t.tld, t.registry_id, t.has_premiums, r.profile FROM registry_tlds t JOIN registries r ON r.id = t.registry_id
            WHERE r.enabled = 1 AND r.signup_public = 1 AND t.enabled = 1 AND t.signup_public = 1 ORDER BY t.tld');
        $counts = array_count_values(array_column($zones, 'tld'));
        foreach ($zones as $zone) {
            $tld = $zone['tld'];
            if ($counts[$tld] !== 1) {
                continue; // Checkout cannot route a newly signed-up account through an ambiguous zone.
            }
            $terms = [];
            $registryPrices = $prices[$zone['registry_id']] ?? [];
            // Match the ledger: the longest priced suffix wins for each operation and term.
            $suffix = $tld;
            do {
                foreach ($registryPrices[$suffix] ?? [] as $command => $periods) {
                    $terms[$command] = ($terms[$command] ?? []) + $periods;
                }
                $dot = strpos($suffix, '.');
                $suffix = $dot === false ? '' : substr($suffix, $dot + 1);
            } while ($suffix !== '');
            $terms['domain.restore'] = ($terms['domain.restore'] ?? []) + ($registryPrices['']['domain.restore'] ?? []);
            foreach ($terms as $command => &$periods) {
                $periods = array_filter($periods, static function (array $price, int $period) use ($command, $zone, $currency): bool {
                    if ($price['currency'] !== $currency) {
                        return false;
                    }
                    $params = ['domainname' => 'example.' . $zone['tld'], 'period' => $period,
                        'regperiod' => $period, 'years' => $period, 'op' => 'request', 'authInfoPw' => 'unused'];
                    try {
                        Ownership::validateOperation($zone['profile'], $command, $params);
                        return true;
                    } catch (ApiException) {
                        return false;
                    }
                }, ARRAY_FILTER_USE_BOTH);
                ksort($periods, SORT_NUMERIC);
            }
            unset($periods);
            $catalog[$tld] = $zone + ['registration' => $terms['domain.create'] ?? [],
                'renewal' => array_values($terms['domain.renew'] ?? [])[0] ?? null,
                'transfer' => array_values($terms['domain.transfer'] ?? [])[0] ?? null,
                'restore' => $terms['domain.restore'][0] ?? null];
        }
        return $catalog;
    }

    public static function domain(mixed $input): string
    {
        $name = is_string($input) ? strtolower(trim($input)) : '';
        if ($name !== '' && !preg_match('/[^\x00-\x7F]/', $name)) {
            return $name;
        }
        if (function_exists('idn_to_ascii') && $name !== '') {
            $ascii = idn_to_ascii($name, IDNA_USE_STD3_RULES | IDNA_NONTRANSITIONAL_TO_ASCII, INTL_IDNA_VARIANT_UTS46);
            if ($ascii !== false) {
                return strtolower($ascii);
            }
        }
        throw new ApiException(422, 'invalid_domain', 'Enter a domain name or a search term using letters, numbers and hyphens.');
    }

    public static function candidates(array $catalog, string $name): array
    {
        $label = explode('.', $name, 2)[0];
        if (strlen($name) > 253 || !preg_match('/^[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?$/D', $label)) {
            throw new ApiException(422, 'invalid_domain', 'Enter a domain name or a search term using letters, numbers and hyphens.');
        }
        $names = str_contains($name, '.') ? [Ownership::name($name, 'domain')] : [];
        foreach ($catalog as $zone) {
            if (count($names) >= self::SEARCH_LIMIT) {
                break;
            }
            $suggestion = $label . '.' . $zone['tld'];
            if ($zone['registration'] !== [] && strlen($suggestion) <= 253 && !in_array($suggestion, $names, true)) {
                $names[] = $suggestion;
            }
        }
        return $names;
    }

    public static function listing(array $catalog, string $name): ?array
    {
        // Sell a single registrable label under the exact published extension, including multipart TLDs.
        return $catalog[explode('.', $name, 2)[1] ?? ''] ?? null;
    }

    public static function canCheckout(PDO $pdo, string $customer, string $name, array $listing): bool
    {
        $route = PanelData::checkRoutes($pdo, $customer, [$name])[0];
        return ($route['registry_id'] ?? null) === $listing['registry_id'];
    }

    public static function cookieName(): string
    {
        return (str_starts_with(Config::required('PANEL_ORIGIN'), 'https://') ? '__Host-' : '') . 'namingo_cart';
    }

    public static function readCart(mixed $cookie): array
    {
        if (!is_string($cookie) || strlen($cookie) > 3000) {
            return [];
        }
        [$payload, $signature] = array_pad(explode('.', $cookie, 2), 2, '');
        if (!hash_equals(bin2hex(Crypto::hmac('storefront-cart:' . $payload)), $signature)) {
            return [];
        }
        $data = json_decode((string) base64_decode(strtr($payload, '-_', '+/'), true), true);
        return ($data['expires'] ?? 0) > time() ? $data['items'] : [];
    }

    public static function cartCookie(array $items): string
    {
        $payload = rtrim(strtr(base64_encode(Util::json(['expires' => time() + self::CART_TTL, 'items' => $items])), '+/', '-_'), '=');
        $signature = bin2hex(Crypto::hmac('storefront-cart:' . $payload));
        // Separate from the strict sign-in cookie so a top-level email verification link preserves the cart.
        return self::cookieName() . '=' . $payload . '.' . $signature . '; Path=/; HttpOnly; SameSite=Lax; Max-Age='
            . ($items === [] ? 0 : self::CART_TTL) . (str_starts_with(self::cookieName(), '__Host-') ? '; Secure' : '');
    }
}
