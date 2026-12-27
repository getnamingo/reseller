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

/** Durable panel plans; all registry work and billing remain in the API ledger. */
final class Domains
{
    private const ACTIVE = ['prepared', 'queued', 'processing', 'pending', 'unknown'];

    public static function owned(PDO $pdo, array $actor, string $registry, string $name): array
    {
        $sql = "SELECT o.*, r.name AS registry, r.profile, u.username, u.auto_renew_domains FROM object_ownership o
            JOIN registries r ON r.id = o.registry_id JOIN resellers u ON u.id = o.reseller_id
            WHERE o.object_type = 'domain' AND o.registry_id = ? AND o.object_name = ?";
        $args = [$registry, Ownership::name($name, 'domain')];
        if ((int) $actor['role'] !== 0) { $sql .= ' AND o.reseller_id = ?'; $args[] = $actor['id']; }
        $row = PanelData::rows($pdo, $sql, $args)[0] ?? null;
        if ($row === null) { throw new ApiException(404, 'domain_not_found', 'Domain was not found.'); }
        return $row;
    }

    public static function withAccountLock(PDO $pdo, string $owner, callable $fn): mixed
    {
        $lock = 'panel-domains:' . $owner;
        $stmt = $pdo->prepare('SELECT GET_LOCK(?, 0)'); $stmt->execute([$lock]);
        if ((string) $stmt->fetchColumn() !== '1') { throw new ApiException(409, 'domain_busy', 'Domain operations are being refreshed. Retry shortly.'); }
        try { return $fn(); }
        finally { $pdo->prepare('SELECT RELEASE_LOCK(?)')->execute([$lock]); }
    }

    private static function decode(array $row): array
    {
        $row['data'] = json_decode(Crypto::decrypt($row['data_nonce'], $row['data_cipher'], 'panel-domain:' . $row['id']), true, 64, JSON_THROW_ON_ERROR);
        unset($row['data_nonce'], $row['data_cipher']);
        return $row;
    }

    private static function save(PDO $pdo, array $row): void
    {
        [$nonce, $cipher] = Crypto::encrypt(Util::json($row['data']), 'panel-domain:' . $row['id']);
        $pdo->prepare('UPDATE panel_domain_operations SET status = ?, data_nonce = ?, data_cipher = ?, updated_at = UTC_TIMESTAMP(6) WHERE id = ?')
            ->execute([$row['status'], $nonce, $cipher, $row['id']]);
    }

    private static function insertOperation(PDO $pdo, array $row): void
    {
        [$nonce, $cipher] = Crypto::encrypt(Util::json($row['data']), 'panel-domain:' . $row['id']);
        $pdo->prepare('INSERT INTO panel_domain_operations
            (id, batch_id, reseller_id, registry_id, domainname, request_hash, status, data_nonce, data_cipher)
            VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)')
            ->execute([$row['id'], $row['batch_id'], $row['reseller_id'], $row['registry_id'], $row['domainname'],
                $row['request_hash'], $row['status'], $nonce, $cipher]);
    }

    /** Keep holder data in the encrypted plan, separate from registry parameters. */
    private static function attachRegistrant(array &$step, string $profile, array $input): void
    {
        if ($profile !== 'VRSN' || Config::get('PLATFORM_MODE') !== 'registrar'
            || !in_array($step['command'], ['domain.create', 'domain.create_dnssec', 'domain.transfer'], true)
            || ($step['command'] === 'domain.transfer' && $step['params']['op'] !== 'request')) {
            return;
        }
        $holder = $input['thin_registrant'] ?? [];
        if (($input['account_registrant'] ?? '') === 'yes') {
            if (!is_array($holder) || array_filter($holder, static fn ($value) => $value !== '')) {
                throw new ApiException(422, 'invalid_thin_registrant', 'Choose the account holder or enter a separate registrant, not both.');
            }
            $holder = 'account';
        }
        RegistrationFeed::thinContact($holder);
        $step['thin_registrant'] = $holder;
    }

    public static function submit(PDO $pdo, array $actor, array $input, string $ip, ?array $domain = null): string
    {
        $key = $input['key'] ?? null;
        if (!is_string($key) || !Util::isUuid($key)) { throw new ApiException(422, 'invalid_key', 'Reload the form before submitting.'); }
        $owner = $domain['reseller_id'] ?? ((int) $actor['role'] === 0 ? ($input['reseller_id'] ?? $actor['id']) : $actor['id']);
        if (!is_string($owner) || !Util::isUuid($owner) || !PanelData::rows($pdo, 'SELECT id FROM resellers WHERE id = ?', [$owner])) { throw new ApiException(422, 'invalid_reseller', 'Choose a reseller.'); }
        if ((int) $actor['role'] !== 0 && $owner !== $actor['id']) { throw new ApiException(403, 'domain_not_owned', 'Domain is unavailable for this account.'); }
        $action = DomainParams::text($input, 'action');
        if ($domain === null && $action !== 'create' && $action !== 'transfer-request') { throw new ApiException(422, 'invalid_action', 'Open the domain before changing it.'); }
        if ($domain !== null && $action === 'create') { throw new ApiException(422, 'invalid_action', 'Use the create-domain form.'); }
        $hashInput = $input; unset($hashInput['csrf'], $hashInput['key']);
        $fingerprint = Util::json([$hashInput, $domain['registry_id'] ?? null, $domain['object_name'] ?? null, $owner]);
        $hash = isset($input['registry_fields']) ? bin2hex(Crypto::hmac($fingerprint)) : hash('sha256', $fingerprint);
        return self::withAccountLock($pdo, $owner, function () use ($pdo, $actor, $input, $ip, $domain, $owner, $key, $hash, $action) {
            $existing = PanelData::rows($pdo, 'SELECT * FROM panel_domain_operations WHERE batch_id = ?', [$key]);
            if ($existing !== []) {
                foreach ($existing as $row) {
                    if ($row['reseller_id'] !== $owner || !hash_equals($row['request_hash'], $hash)) { throw new ApiException(409, 'idempotency_conflict', 'This submission key already belongs to another request.'); }
                }
                foreach ($existing as $row) { self::advance($pdo, self::decode($row), $actor); }
                return $key;
            }
            if ($action === 'status') {
                DomainParams::authorizeStatusChange((int) $actor['role'], DomainParams::text($input, 'status'));
            }
            if ($action === 'renew' && $domain !== null) {
                self::renewalExpiry($domain, self::operations($pdo, $actor, null, $domain), $domain['profile'], DomainParams::years($input));
            }
            if (str_starts_with($action, 'transfer-') && $domain !== null) {
                Transfers::authorizeAction($pdo, $actor, $domain, $input, substr($action, 9));
            }
            $names = $domain === null && $action === 'transfer-request' ? array_keys(Transfers::entries($input)) : ($domain === null ? preg_split('/[\s,]+/', DomainParams::text($input, 'domains'), -1, PREG_SPLIT_NO_EMPTY) : [$domain['object_name']]);
            if (count($names) < 1 || count($names) > 50) { throw new ApiException(422, 'invalid_domains', 'Enter between 1 and 50 ASCII/punycode domain names.'); }
            $names = array_values(array_unique(array_map('strtolower', $names)));
            $routes = $domain === null ? PanelData::checkRoutes($pdo, $owner, $names)
                : [['name' => $domain['object_name'], 'registry_id' => $domain['registry_id']]];
            $registrarNameservers = $action === 'create' ? DomainParams::selectedRegistrarNameservers($input) : [];
            $premiums = [];
            $prepared = [];
            foreach ($routes as $route) {
                $row = ['id' => Util::uuid(), 'batch_id' => $key, 'reseller_id' => $owner, 'registry_id' => $route['registry_id'] ?? null,
                    'domainname' => $route['name'], 'request_hash' => $hash, 'status' => 'prepared', 'data' => ['action' => $action, 'steps' => [], 'message' => '']];
                // Invalid bulk entries stay visible as per-domain errors, and never reach the registry.
                if (strlen($row['domainname']) > 253) { $row['domainname'] = mb_strcut($row['domainname'], 0, 253, 'UTF-8'); }
                try {
                    if ($row['registry_id'] === null) { throw new ApiException(422, 'domain_unavailable', $route['reason']); }
                    $reg = PanelData::rows($pdo, 'SELECT profile FROM registries WHERE id = ?', [$row['registry_id']])[0];
                    $busy = PanelData::rows($pdo, "SELECT id FROM panel_domain_operations WHERE reseller_id = ? AND registry_id = ? AND domainname = ?
                        AND status IN ('checkout','prepared','queued','processing','pending','unknown') LIMIT 1", [$owner, $row['registry_id'], $row['domainname']]);
                    $steps = str_starts_with($action, 'transfer-')
                        ? Transfers::plan($reg['profile'], substr($action, 9), $row['domainname'], $input)
                        : DomainParams::plan($reg['profile'], $action, $row['domainname'], $input, $registrarNameservers);
                    if ($action === 'create' && !empty($input['tmch_check'])) {
                        if (count($names) !== 1) {
                            throw new ApiException(422, 'tmch_single_domain_required', 'Submit the claims acceptance for one domain at a time.');
                        }
                        $create = array_key_last($steps) - 1; // The final step refreshes domain info.
                        $steps[$create]['params'] += ['tmch_check' => DomainParams::text($input, 'tmch_check'),
                            'acceptedDate' => DomainParams::text($input, 'acceptedDate')];
                    }
                    if ($busy && !self::followup($pdo, $owner, $row['registry_id'], $row['domainname'], $steps[0])) {
                        throw new ApiException(409, 'domain_busy', 'An existing operation must finish or be reconciled before another request.');
                    }
                    Access::domains($pdo, $row['registry_id'], $owner, $action === 'create' ? 'domain.create' : 'domain.info', ['domainname' => $row['domainname']]);
                    foreach ($steps as &$step) {
                        self::attachRegistrant($step, $reg['profile'], $input);
                        $premium = Premium::prepare($pdo, $row['registry_id'], $owner, $step['command'], $step['params']);
                        if ($premium) { $premiums[$row['domainname']] = $premium; }
                    }
                    unset($step);
                    $row['data']['steps'] = $steps;
                } catch (ApiException $e) { $row['status'] = 'rejected'; $row['data']['message'] = $e->errorCode . ': ' . $e->getMessage(); }
                $prepared[] = $row;
            }
            Premium::confirm($premiums, $input);
            $pdo->beginTransaction();
            try {
                foreach ($prepared as $row) {
                    self::insertOperation($pdo, $row);
                }
                $pdo->commit();
            } catch (\Throwable $e) { if ($pdo->inTransaction()) { $pdo->rollBack(); } throw $e; }
            Audit::record($pdo, $actor['id'], 'panel.domain.submit', 'domain', $key, $ip, ['owner' => $owner, 'action' => $action, 'count' => count($prepared)]);
            foreach ($prepared as $row) { self::advance($pdo, $row, $actor); }
            return $key;
        });
    }

    public static function checkoutEnabled(array $actor): bool
    {
        return (int) $actor['role'] === 1 && Config::get('PLATFORM_MODE') === 'registrar';
    }

    public static function prepareOrder(
        PDO $pdo,
        array $actor,
        array $input,
        ?array $domain = null,
        ?string $expectedRegistry = null,
    ): string {
        $id = DomainParams::text($input, 'key');
        if (!Util::isUuid($id)) {
            throw new ApiException(422, 'invalid_key', 'Reload the form before submitting an order.');
        }
        $action = $input['action'] ?? 'create';
        if (!self::checkoutEnabled($actor) || !in_array($action, ['create', 'renew', 'transfer-request'], true)
            || ($action === 'renew') !== ($domain !== null)) {
            throw new ApiException(422, 'invalid_action', 'Choose an available domain purchase.');
        }
        $name = Ownership::name($domain['object_name'] ?? DomainParams::text($input, 'domains'), 'domain');
        $owner = $actor['id'];
        unset($input['csrf']);
        // Keep older registration fingerprints replayable and protect registry secrets in new forms.
        $hash = $action === 'create' && !isset($input['registry_fields'])
            ? hash('sha256', Util::canonicalJson($input))
            : bin2hex(Crypto::hmac(Util::canonicalJson([$input, $domain['registry_id'] ?? null, $name])));
        return self::withAccountLock($pdo, $owner, static function () use ($pdo, $actor, $input, $id, $name, $owner, $hash, $action, $domain, $expectedRegistry): string {
            $existing = PanelData::rows($pdo, 'SELECT reseller_id, request_hash, order_price FROM panel_domain_operations WHERE id = ?', [$id])[0] ?? null;
            if ($existing !== null) {
                if ($existing['reseller_id'] !== $owner || $existing['order_price'] === null || !hash_equals($existing['request_hash'], $hash)) {
                    throw new ApiException(409, 'idempotency_conflict', 'Reload the form to start a new order.');
                }
                return $id;
            }
            $registry = $domain['registry_id'] ?? null;
            if ($registry === null) {
                $route = PanelData::checkRoutes($pdo, $owner, [$name])[0];
                $registry = $route['registry_id'] ?? throw new ApiException(422, 'domain_unavailable', $route['reason']);
            }
            if ($expectedRegistry !== null && $expectedRegistry !== $registry) {
                throw new ApiException(409, 'domain_route_changed', 'This domain is no longer available through the storefront registry.');
            }
            $profile = self::orderProfile($pdo, $registry, $owner);
            $years = DomainParams::years($input);
            $registrarNameservers = $action === 'create' ? DomainParams::selectedRegistrarNameservers($input) : [];
            $steps = $action === 'transfer-request'
                ? Transfers::plan($profile, 'request', $name, $input, DomainParams::text($input, 'auth_code'))
                : DomainParams::plan($profile, $action, $name, $input, $registrarNameservers);
            if ($action !== 'transfer-request') {
                // Completed purchases schedule the info refresh as a separate operation.
                array_pop($steps);
            }
            $step = $steps[array_key_last($steps)];
            self::attachRegistrant($step, $profile, $input);
            $expiry = self::checkOrderTarget($pdo, $action, $owner, $registry, $profile, $step);
            $premium = Premium::prepare($pdo, $registry, $owner, $step['command'], $step['params']);
            $steps[array_key_last($steps)] = $step;
            [$price, $currency] = Ledger::price($pdo, $registry, $owner, $step['command'], $step['params'], $actor['currency']);
            if ($currency !== $actor['currency']) {
                throw new ApiException(409, 'currency_mismatch', 'The domain price currency must match your wallet.');
            }
            $purchaseBilling = $price === '0.0000' ? null : Invoices::purchaseBilling($pdo, $owner);
            self::throttle($pdo, $owner);

            $data = ['action' => $action, 'steps' => $steps, 'message' => '', 'years' => $years, 'purchase_billing' => $purchaseBilling];
            if ($premium) { $data['premium'] = $premium; }
            if ($action === 'create') {
                $check = Ledger::createJob($pdo, $owner, $registry, 'domain.check', 'order-check-' . $id, ['domains' => [$name], 'years' => $years]);
                $data['check'] = $check['job_id'];
            } elseif ($action === 'renew') {
                $data['expiry'] = $expiry;
            }
            [$nonce, $cipher] = Crypto::encrypt(Util::json($data), 'panel-domain:' . $id);
            $pdo->prepare("INSERT INTO panel_domain_operations
                (id, batch_id, reseller_id, registry_id, domainname, request_hash, status, data_nonce, data_cipher, order_price, order_currency)
                VALUES (?, ?, ?, ?, ?, ?, 'review', ?, ?, ?, ?)")
                ->execute([$id, $id, $owner, $registry, $name, $hash, $nonce, $cipher, $price, $currency]);
            return $id;
        });
    }

    private static function orderProfile(PDO $pdo, string $registry, string $owner): string
    {
        $row = PanelData::rows($pdo, 'SELECT r.profile FROM registries r JOIN reseller_registries a ON a.registry_id = r.id
            WHERE r.id = ? AND a.reseller_id = ? AND r.enabled = 1 AND a.enabled = 1', [$registry, $owner])[0] ?? null;
        return $row['profile'] ?? throw new ApiException(404, 'registry_not_found', 'This registry is unavailable for your account.');
    }

    private static function checkOrderTarget(PDO $pdo, string $action, string $owner, string $registry, string $profile, array $step): ?string
    {
        $params = $step['params'];
        $name = $params['domainname'];
        Access::domains($pdo, $registry, $owner, $step['command'], $params);
        Ownership::validateOperation($profile, $step['command'], $params);

        if (self::hasActiveOperation($pdo, $owner, $registry, $name)) {
            throw new ApiException(409, 'domain_busy', 'An existing checkout or operation for this domain must finish first.');
        }
        if ($action === 'create') {
            return null;
        }
        if ($action === 'transfer-request') {
            if (PanelData::rows($pdo, "SELECT 1 FROM object_ownership WHERE registry_id = ? AND object_type = 'domain' AND object_name = ?", [$registry, $name])) {
                throw new ApiException(409, 'transfer_unavailable', 'This domain is already managed or has a registry operation in progress.');
            }
            return null;
        }

        $actor = ['id' => $owner, 'role' => 1];
        $domain = self::owned($pdo, $actor, $registry, $name);
        if (!$domain['active'] || $domain['job_id'] !== null || $domain['domain_state'] === 'deleted') {
            throw new ApiException(409, 'renewal_unavailable', 'This domain cannot be renewed in its current state.');
        }
        $operations = self::operations($pdo, $actor, null, $domain);
        $expiry = self::renewalExpiry($domain, $operations, $profile, $params['regperiod']);
        foreach ($operations as $operation) {
            if ($operation['status'] === 'succeeded' && ($operation['data']['expiry'] ?? null) === $expiry) {
                throw new ApiException(409, 'expiry_unavailable', 'Sync the domain to retrieve its updated expiry date before renewing again.');
            }
        }
        return $expiry;
    }

    public static function hasActiveOperation(PDO $pdo, string $owner, string $registry, string $name): bool
    {
        return PanelData::rows($pdo, "SELECT id FROM panel_domain_operations WHERE reseller_id = ? AND registry_id = ? AND domainname = ?
            AND status IN ('checkout','prepared','queued','processing','pending','unknown') LIMIT 1", [$owner, $registry, $name]) !== [];
    }

    private static function renewalExpiry(array $domain, array $operations, string $profile, int $years): string
    {
        $expiry = self::expiry($domain, self::info($operations));
        $limit = self::renewalLimit($expiry, null, $profile);
        if ($limit === null) {
            throw new ApiException(422, 'expiry_unavailable', 'Sync the domain to retrieve its expiry date before renewing.');
        }
        if ($years > $limit) {
            throw new ApiException(422, 'renewal_limit', 'The selected term exceeds the available renewal period. Sync the domain and choose a shorter term.');
        }
        return $expiry;
    }

    public static function orderLabel(string $action): string
    {
        return match ($action) {
            'renew' => 'Domain renewal',
            'transfer-request' => 'Domain transfer',
            default => 'Domain registration',
        };
    }

    public static function orders(PDO $pdo, string $owner): array
    {
        $rows = PanelData::rows($pdo, 'SELECT id, domainname, order_price, order_currency, status, created_at, data_nonce, data_cipher
            FROM panel_domain_operations WHERE reseller_id = ? AND order_price IS NOT NULL
            ORDER BY created_at DESC, id DESC LIMIT 50', [$owner]);
        return array_map(static function (array $row): array {
            $order = self::decode($row);
            $order['label'] = self::orderLabel($order['data']['action']);
            unset($order['data']);
            return $order;
        }, $rows);
    }

    public static function order(PDO $pdo, string $owner, string $id, bool $lock = false): array
    {
        $row = PanelData::rows($pdo, 'SELECT o.* FROM panel_domain_operations o
            WHERE o.id = ? AND o.reseller_id = ? AND o.order_price IS NOT NULL' . ($lock ? ' FOR UPDATE' : ''), [$id, $owner])[0] ?? null;
        if ($row === null) {
            throw new ApiException(404, 'order_not_found', 'Domain order was not found.');
        }
        return self::decode($row);
    }

    public static function orderAvailability(PDO $pdo, array $order, ?array &$notice = null): string
    {
        if (strtotime($order['created_at'] . ' UTC') < time() - 1200) {
            return 'expired';
        }
        if ($order['data']['action'] !== 'create') {
            return 'available';
        }
        $check = Ledger::fetchJob($pdo, $order['data']['check'], $order['reseller_id']);
        if ($check['status'] === 'succeeded') {
            $domain = Tmch::domainResult($check, $order['domainname']);
            if (!in_array($domain['avail'] ?? null, [1, '1', true, 'true'], true)) {
                return 'unavailable';
            }
            if (!empty($domain['tmch_required']) || isset($domain['tmch_error'])) {
                $notice = $domain['tmch_notice'] ?? null;
                if ($notice === null || strtotime($notice['notAfter']) <= time()) {
                    return 'claims_unavailable';
                }
                $step = $order['data']['steps'][array_key_last($order['data']['steps'])];
                if ($step['command'] === 'domain.create_dnssec') {
                    return 'claims_dnssec';
                }
                if (!isset($step['params']['acceptedDate'])) {
                    return 'claims';
                }
            }
            return 'available';
        }
        return in_array($check['status'], ['queued', 'processing', 'pending'], true) ? 'checking' : 'unavailable';
    }

    public static function acceptClaims(PDO $pdo, string $owner, string $id, mixed $accepted): void
    {
        self::withAccountLock($pdo, $owner, static function () use ($pdo, $owner, $id, $accepted): void {
            $order = self::order($pdo, $owner, $id);
            $availability = self::orderAvailability($pdo, $order);
            $last = array_key_last($order['data']['steps']);
            if ($availability === 'available' && isset($order['data']['steps'][$last]['params']['acceptedDate'])) {
                return;
            }
            if ($order['status'] !== 'review' || $availability !== 'claims' || $accepted !== 'yes') {
                throw new ApiException(409, 'tmch_acceptance_required', 'Review and accept the trademark claims notice for your current order.');
            }
            $order['data']['steps'][$last]['params'] += ['tmch_check' => $order['data']['check'], 'acceptedDate' => gmdate('Y-m-d\TH:i:s\Z')];
            self::save($pdo, $order);
        });
    }

    public static function refreshQuote(PDO $pdo, array $order): void
    {
        if ($order['status'] !== 'review') { return; }
        $steps = $order['data']['steps'];
        $step = $steps[array_key_last($steps)];
        $current = Premium::prepare($pdo, $order['registry_id'], $order['reseller_id'], $step['command'], $step['params']);
        if ($current !== ($order['data']['premium'] ?? null)) {
            throw new ApiException(409, 'price_changed', 'The domain price changed. Request a new quote.');
        }
    }

    public static function requireReviewable(PDO $pdo, array $order): void
    {
        if ($order['status'] !== 'review' || self::orderAvailability($pdo, $order) !== 'available') {
            throw new ApiException(409, 'order_unavailable', 'The order is no longer payable. Check the order status or request a fresh quote.');
        }

        $owner = $order['reseller_id'];
        $registry = $order['registry_id'];
        $action = $order['data']['action'];
        $steps = $order['data']['steps'];
        $step = $steps[array_key_last($steps)];
        $profile = self::orderProfile($pdo, $registry, $owner);
        CommandCatalog::validateParams($step['command'], $step['params'], $profile);
        $expiry = self::checkOrderTarget($pdo, $action, $owner, $registry, $profile, $step);
        if ($action === 'renew' && $expiry !== $order['data']['expiry']) {
            throw new ApiException(409, 'expiry_changed', 'The domain expiry changed. Request a new renewal quote.');
        }
        [$price, $currency] = Ledger::price($pdo, $registry, $owner, $step['command'], $step['params'], $order['order_currency']);
        if ($price !== $order['order_price'] || $currency !== $order['order_currency']) {
            throw new ApiException(409, 'price_changed', 'The domain price changed. Request a new quote.');
        }
    }

    public static function payOrderFromWallet(PDO $pdo, string $owner, string $id): void
    {
        self::withAccountLock($pdo, $owner, static function () use ($pdo, $owner, $id): void {
            $order = self::order($pdo, $owner, $id);
            if (in_array($order['status'], self::ACTIVE, true) || $order['status'] === 'succeeded') {
                return;
            }
            self::refreshQuote($pdo, $order);
            self::requireReviewable($pdo, $order);
            $start = $pdo->prepare("UPDATE panel_domain_operations o JOIN wallets w ON w.reseller_id = o.reseller_id
                SET o.status = 'prepared' WHERE o.id = ? AND o.status = 'review' AND w.currency = o.order_currency
                    AND w.available_balance >= o.order_price");
            $start->execute([$id]);
            if ($start->rowCount() !== 1) {
                throw new ApiException(409, 'wallet_checkout_unavailable', 'Check your wallet balance and current order status before continuing.');
            }
        });
    }

    private static function followup(PDO $pdo, string $owner, string $registry, string $name, array $step): bool
    {
        $parent = PanelData::rows($pdo, "SELECT j.*, o.active AS owned_active FROM object_ownership o
            JOIN epp_jobs j ON j.id = o.job_id AND j.reseller_id = o.reseller_id AND j.registry_id = o.registry_id
            WHERE o.object_type = 'domain' AND o.reseller_id = ? AND o.registry_id = ? AND o.object_name = ?",
            [$owner, $registry, $name])[0] ?? null;
        return $parent !== null && Lifecycle::followup($parent, $step['command'], $step['params']);
    }

    /** At most one bounded chain per saved intent; Ledger recovers a lost job UUID by key. */
    private static function advance(PDO $pdo, array $row, array $actor): array
    {
        if (!in_array($row['status'], self::ACTIVE, true)) { return $row; }
        if (($row['data']['retry_at'] ?? 0) > time()) { return $row; }
        foreach ($row['data']['steps'] as $i => &$step) {
            if (in_array($step['status'], ['succeeded', 'skipped'], true)) { continue; }
            $row['status'] = 'prepared';
            try {
                if ($step['job_uuid'] === null && isset($step['check'])) {
                    // Recover our own committed create before treating its reservation as shared.
                    $saved = PanelData::rows($pdo, 'SELECT id FROM epp_jobs WHERE reseller_id = ? AND registry_id = ? AND command = ? AND idempotency_key = ?',
                        [$row['reseller_id'], $row['registry_id'], $step['command'], 'panel-domain-' . $row['id'] . '-' . $i])[0] ?? null;
                    if ($saved !== null) { $step['job_uuid'] = $saved['id']; }
                }
                if ($step['job_uuid'] === null) {
                    if (isset($step['check'])) {
                        $check = $row['data']['steps'][$step['check']]['result']['hosts'] ?? [];
                        $matched = array_values(array_filter($check, fn ($h) => is_array($h) && strtolower($h['name'] ?? '') === $step['params']['hostname']));
                        if (count($matched) !== 1 || !in_array($matched[0]['avail'] ?? null, [0, 1, '0', '1'], true)) {
                            throw new ApiException(422, 'invalid_host_check', 'The registry did not return a definite availability result for this host.');
                        }
                        if (!(bool) $matched[0]['avail']) { $step['status'] = 'skipped'; continue; }
                        // Other bulk members may have observed availability before the first create.
                        // Consult the shared ownership reservation instead of submitting another create.
                        $host = PanelData::rows($pdo, "SELECT active, job_id FROM object_ownership
                            WHERE registry_id = ? AND object_type = 'host' AND object_name = ?",
                            [$row['registry_id'], $step['params']['hostname']])[0] ?? null;
                        if ($host !== null && $host['job_id'] !== null) {
                            $step['message'] = 'Waiting for the shared nameserver operation to complete.';
                            break;
                        }
                        if ($host !== null && (bool) $host['active']) {
                            $step['status'] = 'skipped'; $step['message'] = 'Shared nameserver is available; reused.';
                            continue;
                        }
                    }
                    self::throttle($pdo, $actor['id']);
                    $quote = null;
                    if (($row['order_price'] ?? null) !== null) {
                        $quote = ['amount' => $i === array_key_last($row['data']['steps']) ? $row['order_price'] : '0.0000',
                            'currency' => $row['order_currency']];
                        if (array_key_exists('purchase_billing', $row['data'])) {
                            $quote['purchase_billing'] = $row['data']['purchase_billing'];
                        }
                    }
                    $job = Ledger::createJob($pdo, $row['reseller_id'], $row['registry_id'], $step['command'],
                        'panel-domain-' . $row['id'] . '-' . $i, $step['params'], $quote, thinRegistrant: $step['thin_registrant'] ?? null);
                    $step['job_uuid'] = $job['job_id'];
                    // Save immediately. A crash before this save still recovers the same ledger job by key.
                    self::save($pdo, $row);
                }
                $job = Ledger::fetchJob($pdo, $step['job_uuid'], $row['reseller_id']);
                if ($job['registry_uuid'] !== $row['registry_id'] || $job['command'] !== $step['command']) { throw new \RuntimeException('Domain job identity mismatch.'); }
                $step['status'] = $job['status']; $step['epp_code'] = $job['epp_code']; $step['result'] = $job['result'];
                $step['message'] = $job['result']['error'] ?? $job['result']['msg'] ?? $job['result']['message'] ?? '';
                $row['status'] = $job['status'];
                if ($job['status'] === 'pending' && $step['command'] === 'domain.delete') {
                    // An accepted delete must refresh CP status without settling or replaying the write.
                    if (!isset($row['data']['steps'][$i + 1])) {
                        $row['data']['steps'][] = ['command' => 'domain.info', 'params' => ['domainname' => $row['domainname']],
                            'job_uuid' => null, 'status' => 'prepared'];
                    }
                    continue;
                }
                if ($job['status'] !== 'succeeded') { break; }
                if (isset($step['dns'])) {
                    // Registration is settled. Never retry an EPP write because DNS failed.
                    try {
                        if ($step['dns']['provider'] !== Config::get('DNS_PROVIDER')
                            || $step['dns']['servers'] !== DomainParams::registrarNameservers()) {
                            throw new \RuntimeException('DNS settings changed during registration.');
                        }
                        DnsZones::change($pdo, $row['reseller_id'], $row['registry_id'], $row['domainname'], ['action' => 'create']);
                        $step['message'] = trim($step['message'] . ' DNS zone ready.');
                    } catch (\Throwable) {
                        $row['data']['dns_warning'] = 'Automatic DNS setup could not be confirmed. Check the zone before retrying creation.';
                    }
                }
            } catch (ApiException $e) {
                $step['message'] = $e->errorCode . ': ' . $e->getMessage();
                if ($step['job_uuid'] === null && $step['command'] === 'host.create' && isset($step['check']) && $e->errorCode === 'object_busy') {
                    // A competing API create can reserve the host after the check above.
                    // Revisit that reservation next tick without replacing the frozen step key.
                    $row['status'] = 'prepared';
                }
                elseif ($step['job_uuid'] !== null) { $row['status'] = $step['status']; $row['data']['retry_at'] = time() + 10; }
                elseif (in_array($e->httpStatus, [400, 402, 403, 404, 409, 422, 428], true)) { $step['status'] = $row['status'] = 'rejected'; }
                else { $row['data']['retry_at'] = time() + 10; $row['status'] = 'prepared'; }
                break;
            }
        }
        unset($step);
        $states = array_column($row['data']['steps'], 'status');
        if (in_array('pending', $states, true)) { $row['status'] = 'pending'; }
        if ($states !== [] && array_diff($states, ['succeeded', 'skipped']) === []) { $row['status'] = 'succeeded'; }
        // Delete status is authoritative; its best-effort info refresh cannot reverse success.
        if (($row['data']['action'] ?? '') === 'delete' && ($row['data']['steps'][0]['status'] ?? '') === 'succeeded') {
            $row['status'] = 'succeeded';
        }
        if (($row['order_price'] ?? null) !== null && $row['status'] === 'succeeded') {
            self::completeOrderWithRefresh($pdo, $row);
        } else {
            self::save($pdo, $row);
        }
        return $row;
    }

    private static function completeOrderWithRefresh(PDO $pdo, array $order): void
    {
        $id = Util::uuid();
        $name = $order['domainname'];
        $sync = [
            'id' => $id,
            'batch_id' => $id,
            'reseller_id' => $order['reseller_id'],
            'registry_id' => $order['registry_id'],
            'domainname' => $name,
            'request_hash' => hash('sha256', Util::json([['action' => 'sync'], $order['registry_id'], $name, $order['reseller_id']])),
            'status' => 'prepared',
            'data' => ['action' => 'sync', 'message' => '', 'steps' => [
                ['command' => 'domain.info', 'params' => ['domainname' => $name], 'job_uuid' => null, 'status' => 'prepared'],
            ]],
        ];
        $pdo->beginTransaction();
        try {
            // Commit the successful order and its durable follow-up together under the account lock.
            self::save($pdo, $order);
            self::insertOperation($pdo, $sync);
            $pdo->commit();
        } catch (\Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $e;
        }
    }

    private static function throttle(PDO $pdo, string $actor): void
    {
        $bucket = Crypto::hmac('panel-domains:' . $actor);
        $pdo->prepare('INSERT INTO auth_login_limits (ip_hash) VALUES (?) ON DUPLICATE KEY UPDATE
            attempts = IF(window_started < UTC_TIMESTAMP(6) - INTERVAL 1 MINUTE, 1, LEAST(attempts + 1, 1000000)),
            window_started = IF(window_started < UTC_TIMESTAMP(6) - INTERVAL 1 MINUTE, UTC_TIMESTAMP(6), window_started)')->execute([$bucket]);
        $attempts = $pdo->prepare('SELECT attempts FROM auth_login_limits WHERE ip_hash = ?'); $attempts->execute([$bucket]);
        if ((int) $attempts->fetchColumn() > Config::int('API_RATE_LIMIT_PER_MINUTE', 120)) { throw new ApiException(429, 'rate_limited', 'Submission limit reached; the saved operation will resume shortly.'); }
    }

    public static function refresh(PDO $pdo, array $actor, ?string $batch = null): array
    {
        $where = "status IN ('prepared','queued','processing','pending','unknown')"; $args = [];
        if ((int) $actor['role'] !== 0) { $where .= ' AND reseller_id = ?'; $args[] = $actor['id']; }
        if ($batch !== null) { $where .= ' AND batch_id = ?'; $args[] = $batch; }
        // Bound a page request; saved plans beyond this window remain resumable.
        $rows = PanelData::rows($pdo, 'SELECT * FROM panel_domain_operations WHERE ' . $where . ' ORDER BY updated_at, id LIMIT 50', $args);
        foreach ($rows as $row) {
            self::withAccountLock($pdo, $row['reseller_id'], function () use ($pdo, $row, $actor) {
                // Read again after acquiring the lock; another request may already have advanced it.
                $current = PanelData::rows($pdo, 'SELECT * FROM panel_domain_operations WHERE id = ?', [$row['id']])[0];
                self::advance($pdo, self::decode($current), $actor);
            });
        }
        return $rows;
    }

    /** Resume submitted plans independently of an open browser, from the API queue timer. */
    public static function tick(PDO $pdo): void
    {
        $rows = PanelData::rows($pdo, "SELECT * FROM panel_domain_operations
            WHERE status IN ('prepared','queued','processing','pending','unknown') ORDER BY updated_at, id LIMIT 50");
        foreach ($rows as $row) {
            try {
                self::withAccountLock($pdo, $row['reseller_id'], function () use ($pdo, $row) {
                    $current = PanelData::rows($pdo, 'SELECT * FROM panel_domain_operations WHERE id = ?', [$row['id']])[0];
                    self::advance($pdo, self::decode($current), ['id' => $row['reseller_id'], 'role' => 1]);
                });
            } catch (ApiException $e) {
                if ($e->errorCode !== 'domain_busy') { throw $e; }
            }
        }
    }

    public static function operations(PDO $pdo, array $actor, ?string $batch = null, ?array $domain = null): array
    {
        $where = '1 = 1'; $args = [];
        if ((int) $actor['role'] !== 0) { $where .= ' AND reseller_id = ?'; $args[] = $actor['id']; }
        if ($batch !== null) { $where .= ' AND batch_id = ?'; $args[] = $batch; }
        if ($domain !== null) { $where .= ' AND reseller_id = ? AND registry_id = ? AND domainname = ?'; array_push($args, $domain['reseller_id'], $domain['registry_id'], $domain['object_name']); }
        return array_map([self::class, 'decode'], PanelData::rows($pdo, 'SELECT * FROM panel_domain_operations WHERE ' . $where . ' ORDER BY created_at DESC, id DESC LIMIT 50', $args));
    }

    public static function needsInitialSync(array $operations): bool
    {
        if ($operations === []) { return true; }
        $completedOrder = false;
        foreach ($operations as $op) {
            if (in_array($op['status'], self::ACTIVE, true)
                || in_array('domain.info', array_column($op['data']['steps'], 'command'), true)) {
                return false;
            }
            $completedOrder = $completedOrder || (($op['order_price'] ?? null) !== null && $op['status'] === 'succeeded');
        }
        return $completedOrder;
    }

    public static function info(array $operations): array
    {
        foreach ($operations as $op) {
            foreach (array_reverse($op['data']['steps']) as $step) {
                if ($step['command'] === 'domain.info' && $step['status'] === 'succeeded') {
                    $info = $step['result'] ?? [];
                    if (isset($info['name']) && strtolower($info['name']) !== $op['domainname']) { continue; }
                    return $info;
                }
            }
        }
        return [];
    }

    public static function expiry(array $domain, array $info): ?string
    {
        if (($domain['expiry_checked_at'] ?? null) !== null) {
            return $domain['domain_expires_on'];
        }
        return is_string($info['exDate'] ?? null) ? $info['exDate'] : null;
    }

    /** Whole years that fit before the ten-year horizon; null means an unknown expiry. */
    public static function renewalLimit(mixed $expiry, ?\DateTimeImmutable $now = null, string $profile = 'generic'): ?int
    {
        if (!is_string($expiry) || preg_match('/^\d{4}-\d{2}-\d{2}(?:T\d{2}:\d{2}:\d{2}(?:\.\d+)?(?:Z|[+-]\d{2}:\d{2})?)?$/D', $expiry) !== 1) { return null; }
        try {
            $expires = new \DateTimeImmutable($expiry, new \DateTimeZone('UTC'));
            if (\DateTimeImmutable::getLastErrors() !== false) { return null; }
        } catch (\Exception) { return null; }
        $horizon = ($now ?? new \DateTimeImmutable('now', new \DateTimeZone('UTC')))->modify('+10 years');
        $limit = 0;
        for ($years = 1; $years <= ($profile === 'PT' ? 1 : 10); $years++) {
            if ($expires->modify('+' . $years . ' years') > $horizon) { break; }
            $limit = $years;
        }
        return $limit;
    }

    public static function listing(PDO $pdo, array $actor, int $page): array
    {
        $where = "o.object_type = 'domain'"; $args = [];
        if ((int) $actor['role'] !== 0) { $where .= ' AND o.reseller_id = ?'; $args[] = $actor['id']; }
        $offset = ($page - 1) * 50;
        $rows = PanelData::rows($pdo, "SELECT o.*, u.username, r.name AS registry FROM object_ownership o
            JOIN registries r ON r.id = o.registry_id JOIN resellers u ON u.id = o.reseller_id WHERE {$where}
            ORDER BY o.object_name, o.registry_id LIMIT 51 OFFSET {$offset}", $args);
        $next = count($rows) > 50; if ($next) { array_pop($rows); }
        // Read the same bounded history as domain details, in one query for this page.
        $snapshots = [];
        if ($rows !== []) {
            $tuples = implode(',', array_fill(0, count($rows), '(?,?,?)'));
            $owners = [];
            foreach ($rows as $row) { array_push($owners, $row['reseller_id'], $row['registry_id'], $row['object_name']); }
            $history = PanelData::rows($pdo, "SELECT * FROM (
                SELECT p.*, ROW_NUMBER() OVER (PARTITION BY reseller_id, registry_id, domainname ORDER BY created_at DESC, id DESC) AS position
                FROM panel_domain_operations p WHERE (reseller_id, registry_id, domainname) IN ({$tuples})
                ) recent WHERE position <= 50 ORDER BY created_at DESC, id DESC", $owners);
            foreach ($history as $operation) {
                $key = $operation['reseller_id'] . ':' . $operation['registry_id'] . ':' . $operation['domainname'];
                if (isset($snapshots[$key])) { continue; }
                $info = self::info([self::decode($operation)]);
                if ($info !== []) { $snapshots[$key] = $info; }
            }
        }
        foreach ($rows as &$row) {
            $info = $snapshots[$row['reseller_id'] . ':' . $row['registry_id'] . ':' . $row['object_name']] ?? [];
            $row['registered_at'] = is_string($info['crDate'] ?? null) ? $info['crDate'] : null;
            $row['expires_at'] = self::expiry($row, $info);
            $row['registry_statuses'] = array_values(array_filter(is_array($info['status'] ?? null) ? $info['status'] : [], 'is_string'));
        }
        unset($row);
        return ['rows' => $rows, 'next' => $next];
    }

    public static function publicOperations(array $operations): array
    {
        return array_map(fn ($row) => ['id' => $row['id'], 'name' => $row['domainname'], 'status' => $row['status'],
            'dns_warning' => $row['data']['dns_warning'] ?? null,
            'message' => $row['data']['message'], 'steps' => array_map(fn ($s) => [
                'command' => $s['command'], 'status' => $s['status'], 'job_uuid' => $s['job_uuid'],
                'message' => $s['message'] ?? '', 'epp_code' => $s['epp_code'] ?? null], $row['data']['steps'])], $operations);
    }
}
