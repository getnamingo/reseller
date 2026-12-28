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

/** Local Registrar automation only. Each change must match its durable ERRP snapshot. */
final class ErrpDnsEpp
{
    private static function target(PDO $pdo, int $domainId, int $stateId): array
    {
        if (!Config::registrantServicesEnabled()) {
            throw new ApiException(403, 'errp_disabled', 'Registrant services are disabled.');
        }
        $row = PanelData::rows($pdo, "SELECT f.registry_id, f.reseller_id, f.domain_name, g.profile,
                DATE_FORMAT(f.registrar_expires_at, '%Y-%m-%d %H:%i:%s') AS expires_at,
                f.registrar_expires_at <= UTC_TIMESTAMP(6) AS expired, n.metadata, v.job_id
            FROM one_registration_snapshots f
            JOIN one_validation_scope v ON v.registry_id = f.registry_id AND v.domain_name = f.domain_name
                AND v.reseller_id = f.reseller_id
            JOIN registries g ON g.id = f.registry_id AND g.enabled = 1
            LEFT JOIN one_registrar_notifications n ON n.id = ? AND n.type = 'errp_dns'
                AND n.domain_id = f.automation_id AND n.domain = f.domain_name
            WHERE f.automation_id = ? AND f.registrar_expires_at IS NOT NULL
                AND v.enforce_validation = 1 AND v.active = 1 AND v.domain_state = 'active'"
            . ($pdo->inTransaction() ? ' FOR UPDATE' : ''), [$stateId, $domainId])[0] ?? null;
        if (!$row) {
            throw new ApiException(404, 'errp_domain_not_found', 'No active gTLD registration for ERRP.');
        }
        return $row;
    }

    public static function queue(PDO $pdo, int $domainId, int $stateId, string $uuid, string $command, array $params): array
    {
        if (!Util::isUuid($uuid)) {
            throw new ApiException(422, 'invalid_uuid', 'Invalid ERRP request UUID.');
        }
        $row = self::target($pdo, $domainId, $stateId);
        return Ledger::createJob($pdo, $row['reseller_id'], $row['registry_id'], $command, 'errp-' . $uuid, $params,
            errpDns: ['domain_id' => $domainId, 'state_id' => $stateId]);
    }

    public static function authorize(PDO $pdo, array $ref, string $registry, string $owner, string $command, array $params): array
    {
        $row = self::target($pdo, $ref['domain_id'], $ref['state_id']);
        $invalid = new ApiException(409, 'errp_state_changed', 'Operation does not match the current ERRP state.');
        if ($registry !== $row['registry_id'] || $owner !== $row['reseller_id']
            || ($pdo->inTransaction() && $row['job_id'] !== null)) {
            throw $invalid;
        }
        $expected = ['domainname' => $row['domain_name']];
        if ($ref['state_id'] === 0) {
            if (!$row['expired'] || $command !== 'domain.info' || $params !== $expected) { throw $invalid; }
            return $row;
        }

        $state = json_decode($row['metadata'] ?? '{}', true, 32, JSON_THROW_ON_ERROR);
        $expired = (bool)$row['expired'];
        $original = $state['expires_at'] ?? '';
        if (($state['one_owner'] ?? null) !== $owner || !in_array($state['state'] ?? '', ['pending', 'interrupted'], true)
            || !$original || ($expired ? $row['expires_at'] !== $original : $row['expires_at'] <= $original)
            || empty($state['original_registry_nameservers']) || count($state['interruption_nameservers'] ?? []) < 2
            || !empty($state['dnssec']['original_key_data'])) {
            throw $invalid;
        }
        $row['state'] = $state;
        if ($command === 'domain.update_ns') {
            $servers = $expired ? $state['interruption_nameservers'] : $state['original_registry_nameservers'];
            foreach ($servers as $i => $server) { $expected['ns' . ($i + 1)] = $server; }
        } elseif ($command === 'domain.update_dnssec') {
            if (($state['dnssec']['state'] ?? '') !== ($expired ? 'removing' : 'restoring')) { throw $invalid; }
            foreach ($state['dnssec']['original_ds_data'] as $ds) {
                $allowed = $expected + ['command' => $expired ? 'rem' : 'add', 'keyTag_1' => $ds['keyTag'],
                    'alg_1' => $ds['alg'], 'digestType_1' => $ds['digestType'], 'digest_1' => $ds['digest']];
                if (Util::canonicalJson($params) === Util::canonicalJson($allowed)) {
                    return $row + ['record' => $ds];
                }
            }
            throw $invalid;
        } elseif ($command !== 'domain.info') {
            throw $invalid;
        }
        if (Util::canonicalJson($params) !== Util::canonicalJson($expected)) { throw $invalid; }
        return $row;
    }

    /** Keep customer DNS writes from bypassing interruption or overwriting the restoration path. */
    public static function protect(PDO $pdo, string $registry, string $owner, string $name, string $command): void
    {
        if (!in_array($command, ['domain.update_ns', 'domain.update_dnssec'], true) || !Config::registrantServicesEnabled()) {
            return;
        }
        if (PanelData::rows($pdo, "SELECT 1 FROM one_registration_snapshots f
            JOIN one_registrar_notifications n ON n.domain_id = f.automation_id AND n.domain = f.domain_name
            WHERE f.registry_id = ? AND f.reseller_id = ? AND f.domain_name = ? AND n.type = 'errp_dns'
                AND JSON_UNQUOTE(JSON_EXTRACT(n.metadata, '$.one_owner')) = f.reseller_id
                AND JSON_UNQUOTE(JSON_EXTRACT(n.metadata, '$.state')) IN ('pending', 'interrupted') LIMIT 1",
            [$registry, $owner, $name])) {
            throw new ApiException(409, 'errp_dns_active', 'DNS changes are locked during expiry interruption and restoration.');
        }
    }

    private static function info(object $epp, string $name, string $clientId): array
    {
        $info = Util::normalize($epp->domainInfo(['domainname' => $name]));
        $invalid = new ApiException(409, 'errp_registry_unconfirmed', 'Cannot confirm registry sponsorship or DNS data.');
        if ((int)($info['code'] ?? 0) !== 1000 || isset($info['error']) || strcasecmp($info['name'] ?? '', $name) !== 0
            || strcasecmp($info['clID'] ?? '', $clientId) !== 0 || empty($info['status']) || !is_array($info['status'])
            || count(array_filter($info['status'], 'is_string')) !== count($info['status'])
            || !is_array($info['ns'] ?? null) || count($info['ns']) > 9 || !is_array($info['keyData'] ?? [])) {
            throw $invalid;
        }
        $ns = [];
        foreach ($info['ns'] as $server) {
            $host = is_array($server) ? ($server['hostName'] ?? '') : $server;
            if (!is_string($host) || !filter_var($host, FILTER_VALIDATE_DOMAIN, FILTER_FLAG_HOSTNAME)) { throw $invalid; }
            $ns[] = strtolower(rtrim($host, '.'));
        }
        $records = $info['dsData'] ?? [];
        if (!is_array($records)) { throw $invalid; }
        foreach ($records as $i => $ds) {
            if (!is_int($ds['keyTag'] ?? null) || !is_int($ds['alg'] ?? null) || !is_int($ds['digestType'] ?? null)
                || !is_string($ds['digest'] ?? null)) { throw $invalid; }
            $records[$i]['digest'] = strtoupper(preg_replace('/\s+/', '', $ds['digest']));
        }
        return ['code' => 1000, 'status' => $info['status'], 'ns' => $ns, 'dsData' => $records, 'keyData' => $info['keyData'] ?? []];
    }

    public static function execute(PDO $pdo, object $epp, string $clientId, array $job, array $request, bool &$attempted): array
    {
        $params = $request['params'];
        $info = self::info($epp, $params['domainname'], $clientId);
        $row = self::authorize($pdo, $request['errp_dns'], $job['registry_id'], $job['reseller_id'], $job['command'], $params);
        if ($job['command'] === 'domain.info') { return $info; }

        $state = $row['state'];
        $original = $state['original_registry_nameservers'];
        $parking = $state['interruption_nameservers'];
        $live = $info['ns'];
        sort($original);
        sort($parking);
        sort($live);
        $changed = new ApiException(409, 'errp_dns_changed', 'Registry DNS changed outside the ERRP snapshot.');
        if ($info['keyData'] || array_intersect(['pendingDelete', 'redemptionPeriod'], $info['status'])
            || ($live !== $original && $live !== $parking)) { throw $changed; }
        $savedDs = array_map([Util::class, 'canonicalJson'], $state['dnssec']['original_ds_data']);
        $liveDs = array_map([Util::class, 'canonicalJson'], $info['dsData']);
        if (array_diff($liveDs, $savedDs)) { throw $changed; }

        if ($job['command'] === 'domain.update_ns') {
            if ($live === ($row['expired'] ? $parking : $original)) { return ['code' => 1000]; }
            if ($info['dsData']) { throw $changed; }
            $attempted = true;
            return Util::normalize($epp->domainUpdateNS($params));
        }
        if ($live !== $original) { throw $changed; }
        $present = in_array(Util::canonicalJson($row['record']), $liveDs, true);
        if ($present === ($params['command'] === 'add')) { return ['code' => 1000]; }
        $attempted = true;
        return Util::normalize($epp->domainUpdateDNSSEC($params));
    }

    public static function result(PDO $pdo, string $jobId): array
    {
        $job = PanelData::rows($pdo, 'SELECT * FROM epp_jobs WHERE id = ?', [$jobId])[0] ?? null;
        $missing = new ApiException(404, 'errp_job_not_found', 'ERRP job not found.');
        if (!Config::registrantServicesEnabled() || !$job || !str_starts_with($job['idempotency_key'], 'errp-')) {
            throw $missing;
        }
        $request = json_decode(Crypto::decrypt($job['request_nonce'], $job['request_cipher'], 'job-request:' . $jobId),
            true, 32, JSON_THROW_ON_ERROR);
        if (!isset($request['errp_dns'])) { throw $missing; }
        $result = Ledger::fetchJob($pdo, $jobId);
        return ['job_uuid' => $jobId, 'status' => $result['status'], 'epp_code' => $result['epp_code'],
            'result' => array_intersect_key($result['result'] ?? [], array_flip(['code', 'status', 'ns', 'dsData', 'keyData']))];
    }
}
