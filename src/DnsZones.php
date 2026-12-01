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

use Namingo\Cardo\DNS\Service;
use PDO;
use Throwable;

final class DnsZones
{
    public const TYPES = ['A', 'AAAA', 'CNAME', 'MX', 'TXT', 'SRV', 'CAA'];
    private const PROVIDERS = ['AnycastDNS', 'Bind', 'Bunny', 'Cloudflare', 'ClouDNS', 'Desec', 'DNSimple',
        'DigitalOcean', 'GandiLiveDNS', 'Hetzner', 'PowerDNS', 'Scaleway', 'Vultr'];

    public static function enabled(): bool
    {
        return in_array(Config::get('DNS_PROVIDER'), self::PROVIDERS, true);
    }

    public static function nameservers(): array
    {
        return self::normalizeNameservers(preg_split('/[\s,]+/', Config::get('DNS_NAMESERVERS', ''), -1, PREG_SPLIT_NO_EMPTY));
    }

    private static function normalizeNameservers(array $values): array
    {
        $names = [];
        foreach ($values as $value) {
            if (!is_string($value) || $value === '') { return []; }
            $names[] = strtolower(rtrim($value, '.'));
        }
        $names = array_values(array_unique($names));
        sort($names, SORT_STRING);
        return $names;
    }

    public static function usesRegistrarDns(array $domain, array $info): bool
    {
        $names = self::nameservers();
        return self::enabled() && (bool) $domain['active'] && $domain['domain_state'] === 'active'
            && $names !== [] && is_array($info['ns'] ?? null) && self::normalizeNameservers($info['ns']) === $names;
    }

    public static function listing(PDO $pdo, string $owner, int $page): array
    {
        $rows = PanelData::rows($pdo, "SELECT z.domain_name, z.registry_id, z.updated_at
            FROM zones z JOIN object_ownership o ON o.registry_id = z.registry_id AND o.object_name = z.domain_name
                AND o.object_type = 'domain' AND o.reseller_id = z.client_id
            WHERE z.client_id = ? AND o.active = 1 AND o.domain_state = 'active'
            ORDER BY z.domain_name LIMIT 51 OFFSET " . (($page - 1) * 50), [$owner]);
        return self::page($rows, 'zones');
    }

    public static function findDomain(PDO $pdo, string $owner, mixed $name): array
    {
        $name = is_string($name) ? Ownership::name(trim($name), 'domain') : '';
        $rows = PanelData::rows($pdo, "SELECT registry_id, object_name FROM object_ownership
            WHERE reseller_id = ? AND object_type = 'domain' AND object_name = ? AND active = 1 AND domain_state = 'active'
            LIMIT 2", [$owner, $name]);
        if (count($rows) !== 1) {
            throw new ApiException(422, 'dns_domain_unavailable', 'Enter a domain in your account. If it exists in more than one registry, open its domain details.');
        }
        return $rows[0];
    }

    public static function detail(PDO $pdo, string $owner, string $registry, string $name, int $page): array
    {
        self::ownedDomain($pdo, $owner, $registry, $name);
        $zone = self::zone($pdo, $owner, $registry, $name);
        $rows = $zone === null ? [] : PanelData::rows($pdo, 'SELECT id, host, type, value, ttl, priority
            FROM records WHERE domain_id = ? ORDER BY host, type, id LIMIT 51 OFFSET ' . (($page - 1) * 50), [$zone['id']]);
        return ['zone' => $zone] + self::page($rows, 'records');
    }

    public static function change(PDO $pdo, string $owner, string $registry, string $name, array $input): void
    {
        if (!self::enabled()) { throw new ApiException(503, 'dns_unavailable', 'DNS hosting is not configured.'); }
        $lockName = 'dns:' . substr(hash('sha256', $name), 0, 56);
        $lock = $pdo->prepare('SELECT GET_LOCK(?, 2)');
        $lock->execute([$lockName]);
        if ((int) $lock->fetchColumn() !== 1) {
            throw new ApiException(409, 'dns_busy', 'Another DNS change is in progress. Try again shortly.');
        }
        try {
            $pdo->beginTransaction();
            self::ownedDomain($pdo, $owner, $registry, $name, true);
            $zone = self::zone($pdo, $owner, $registry, $name);
            $action = $input['action'] ?? null;
            $service = new Service($pdo);
            if ($action === 'create') {
                if ($zone === null) {
                    // Reject an existing local zone regardless of the account or registry that created it.
                    if (PanelData::rows($pdo, 'SELECT id FROM zones WHERE domain_name = ?', [$name]) !== []) {
                        throw new ApiException(409, 'dns_zone_unavailable', 'This zone needs review by the registrar before it can be managed.');
                    }
                    $config = self::config((string) Config::get('DNS_PROVIDER'), $name);
                    self::providerCall(fn () => $service->createDomain(['client_id' => $owner, 'config' => Util::json($config)]));
                    $persisted = array_intersect_key($config, array_flip(['provider', 'project_id', 'parent_domain', 'serverid', 'sharing_id']));
                    $stmt = $pdo->prepare('UPDATE zones SET registry_id = ?, config = ? WHERE domain_name = ? AND client_id = ?');
                    $stmt->execute([$registry, Util::json($persisted), $name, $owner]);
                    if ($stmt->rowCount() !== 1) { throw new \RuntimeException('DNS zone link could not be saved.'); }
                }
            } else {
                if ($zone === null) { throw new ApiException(404, 'dns_zone_not_found', 'Create the DNS zone first.'); }
                self::recordChange($pdo, $service, $zone, $input);
            }
            $pdo->commit();
        } finally {
            if ($pdo->inTransaction()) { $pdo->rollBack(); }
            $pdo->prepare('SELECT RELEASE_LOCK(?)')->execute([$lockName]);
        }
    }

    private static function ownedDomain(PDO $pdo, string $owner, string $registry, string $name, bool $lock = false): void
    {
        $rows = PanelData::rows($pdo, "SELECT registry_id FROM object_ownership
            WHERE registry_id = ? AND object_type = 'domain' AND object_name = ? AND reseller_id = ?
            AND active = 1 AND domain_state = 'active'" . ($lock ? ' FOR UPDATE' : ''), [$registry, $name, $owner]);
        if ($rows === []) { throw new ApiException(404, 'dns_domain_not_found', 'Domain was not found.'); }
    }

    private static function zone(PDO $pdo, string $owner, string $registry, string $name): ?array
    {
        return PanelData::rows($pdo, 'SELECT id, domain_name, config FROM zones
            WHERE client_id = ? AND registry_id = ? AND domain_name = ?', [$owner, $registry, $name])[0] ?? null;
    }

    private static function page(array $rows, string $key): array
    {
        $next = count($rows) > 50;
        if ($next) { array_pop($rows); }
        return [$key => $rows, 'next' => $next];
    }

    private static function config(string $provider, string $name, array $persisted = []): array
    {
        if (!in_array($provider, self::PROVIDERS, true)) { throw new ApiException(503, 'dns_unavailable', 'DNS provider is unavailable.'); }
        $value = static fn(string $key, ?string $default = null): ?string =>
            Config::get('DNS_' . strtoupper($provider) . '_' . $key, $default);
        $key = $value('API_KEY');
        $config = ['provider' => $provider, 'domain_name' => $name, 'apikey' => $key];
        if ($provider === 'ClouDNS') {
            $config['cloudns_auth_id'] = $value('AUTH_ID');
            $config['cloudns_auth_password'] = $value('AUTH_PASSWORD');
            if (!$config['cloudns_auth_id'] || !$config['cloudns_auth_password']) { $key = null; }
            else { $key = 'configured'; }
        }
        if (!$key) { throw new ApiException(503, 'dns_unavailable', 'DNS provider credentials are incomplete.'); }
        if ($provider === 'Cloudflare' && $value('EMAIL') && !str_contains($key, ':')) {
            $config['apikey'] = $value('EMAIL') . ':' . $key;
        }
        if ($provider === 'AnycastDNS') { $config['serverid'] = (int) $value('SERVER_ID', '0'); }
        if ($provider === 'GandiLiveDNS') {
            $config['sharing_id'] = $value('SHARING_ID', '');
            $config['auth_scheme'] = $value('AUTH_SCHEME', 'Bearer');
        }
        if ($provider === 'Scaleway') {
            $config['project_id'] = $persisted['project_id'] ?? $value('PROJECT_ID');
            $config['parent_domain'] = $value('PARENT_DOMAIN', '');
            if (!$config['project_id']) { throw new ApiException(503, 'dns_unavailable', 'DNS provider credentials are incomplete.'); }
        }
        if (in_array($provider, ['Bind', 'PowerDNS'], true)) {
            $hostKey = $provider === 'Bind' ? 'BIND_IP' : 'POWERDNS_IP';
            $config[$provider === 'Bind' ? 'bindip' : 'powerdnsip'] = $value($hostKey, '127.0.0.1');
            if ($provider === 'PowerDNS') { $config['pdns_master_ip'] = $value('MASTER_IP', $config['powerdnsip']); }
            for ($i = 2; $i <= 13; $i++) {
                $config['apikey_ns' . $i] = $value('API_KEY_NS' . $i);
                $config[str_replace('_', '', strtolower($hostKey)) . '_ns' . $i] = $value($hostKey . '_NS' . $i);
            }
        }
        foreach (self::nameservers() as $i => $server) { $config['ns' . ($i + 1)] = $server; }
        return array_replace($config, array_intersect_key($persisted, array_flip(['project_id', 'parent_domain', 'serverid', 'sharing_id'])));
    }

    private static function recordChange(PDO $pdo, Service $service, array $zone, array $input): void
    {
        $action = $input['action'] ?? null;
        if (!in_array($action, ['add', 'edit', 'delete'], true)) {
            throw new ApiException(422, 'invalid_dns_action', 'Choose a valid DNS action.');
        }
        $record = null;
        if ($action !== 'add') {
            $id = $input['record_id'] ?? null;
            if (!is_string($id) || preg_match('/^[1-9][0-9]{0,18}$/D', $id) !== 1) {
                throw new ApiException(422, 'invalid_dns_record', 'Choose a DNS record.');
            }
            $record = PanelData::rows($pdo, 'SELECT id, type, host, value FROM records WHERE id = ? AND domain_id = ?',
                [$id, $zone['id']])[0] ?? null;
            if ($record === null || !in_array($record['type'], self::TYPES, true)) {
                throw new ApiException(404, 'dns_record_not_found', 'Editable record was not found.');
            }
        }
        $persisted = json_decode($zone['config'], true, 16, JSON_THROW_ON_ERROR);
        $config = self::config($persisted['provider'], $zone['domain_name'], $persisted);
        if ($action === 'delete') {
            self::providerCall(fn () => $service->delRecord($config + ['record_id' => $record['id']]));
            return;
        }
        $data = $config + self::recordInput($input, $zone['domain_name'], $record);
        if ($record === null) {
            self::providerCall(fn () => $service->addRecord($data));
        } else {
            self::providerCall(fn () => $service->updateRecord($data + ['record_id' => $record['id'], 'old_value' => $record['value']]));
        }
    }

    private static function recordInput(array $input, string $zone, ?array $record): array
    {
        $host = strtolower($record['host'] ?? DomainParams::text($input, 'host'));
        $host = $host === '' ? '@' : $host;
        $type = $record['type'] ?? strtoupper(DomainParams::text($input, 'type'));
        if (!in_array($type, self::TYPES, true) || ($host === '@' && $type === 'CNAME')
            || ($host !== '@' && (strlen($host . '.' . $zone) > 253
                || preg_match('/^(?:\*|[a-z0-9_][a-z0-9_-]{0,62})(?:\.[a-z0-9_][a-z0-9_-]{0,62})*$/D', $host) !== 1))) {
            throw new ApiException(422, 'invalid_dns_record', 'Use a relative record name and a supported type. CNAME is unavailable at the zone apex.');
        }

        $value = DomainParams::text($input, 'value');
        $ttl = self::number($input['ttl'] ?? null, 1, 2147483647, 'TTL');
        $data = ['record_name' => $host, 'record_type' => $type, 'record_value' => $value, 'record_ttl' => $ttl,
            'record_priority' => 0];
        if ($value === '' || strlen($value) > 2048 || preg_match('/[\x00-\x1f\x7f]/', $value)) {
            throw new ApiException(422, 'invalid_dns_record', 'Enter a record value without control characters.');
        }
        if (in_array($type, ['A', 'AAAA'], true) && !filter_var($value, FILTER_VALIDATE_IP, $type === 'A' ? FILTER_FLAG_IPV4 : FILTER_FLAG_IPV6)) {
            throw new ApiException(422, 'invalid_dns_record', 'Enter a valid IP address for this record type.');
        }
        if (in_array($type, ['MX', 'SRV'], true)) {
            $data['record_priority'] = self::number($input['priority'] ?? null, 0, 65535, 'Priority');
        }
        if ($type === 'SRV') {
            $parts = preg_split('/ +/', $value, 3);
            $data['record_weight'] = self::number($parts[0] ?? null, 0, 65535, 'SRV weight');
            $data['record_port'] = self::number($parts[1] ?? null, 0, 65535, 'SRV port');
            $data['record_value'] = $parts[2] ?? '';
        }
        if ($type === 'CNAME' && $value !== '.') {
            $target = strtolower(str_ends_with($value, '.') ? substr($value, 0, -1) : $value);
            $label = '[a-z0-9_](?:[a-z0-9_-]{0,61}[a-z0-9_])?';
            if (strlen($target) > 253 || preg_match('/^' . $label . '(?:\.' . $label . ')*$/D', $target) !== 1) {
                throw new ApiException(422, 'invalid_dns_record', 'Enter a valid DNS name for the CNAME target.');
            }
            $data['record_value'] = $target . '.';
        }
        if (in_array($type, ['MX', 'SRV'], true) && $data['record_value'] !== '.') {
            $data['record_value'] = Ownership::name(rtrim($data['record_value'], '.'), 'domain') . '.';
        }
        if ($type === 'CAA') {
            $parts = preg_split('/ +/', $value, 3);
            $data['record_flags'] = self::number($parts[0] ?? null, 0, 255, 'CAA flags');
            $data['record_tag'] = $parts[1] ?? '';
            $data['record_value'] = trim($parts[2] ?? '', '"');
            if (!in_array($data['record_tag'], ['issue', 'issuewild', 'iodef'], true) || $data['record_value'] === '') {
                throw new ApiException(422, 'invalid_dns_record', 'Enter CAA as flags, tag and value.');
            }
        }
        return $data;
    }

    private static function number(mixed $value, int $min, int $max, string $label): int
    {
        $number = is_string($value) ? filter_var($value, FILTER_VALIDATE_INT, ['options' => ['min_range' => $min, 'max_range' => $max]]) : false;
        if ($number === false) { throw new ApiException(422, 'invalid_dns_record', "$label must be between $min and $max."); }
        return $number;
    }

    private static function providerCall(callable $operation): void
    {
        try {
            if ($operation() === false) { throw new \RuntimeException('Provider operation failed.'); }
        } catch (Throwable $e) {
            error_log('dns.provider_error type=' . get_class($e));
            throw new ApiException(502, 'dns_provider_failed', 'DNS change could not be confirmed. Ask the registrar to check the provider before retrying.');
        }
    }
}
