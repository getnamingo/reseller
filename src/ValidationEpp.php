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

/** The Registrar validation engine owns policy state; ONE owns registry execution. */
final class ValidationEpp
{
    private const FLAGS = [
        'clientHold' => 'client_hold_added',
        'clientTransferProhibited' => 'client_transfer_prohibited_added',
    ];

    private static function target(PDO $pdo, int $stateId): array
    {
        if (Config::get('PLATFORM_MODE') !== 'registrar') {
            throw new ApiException(403, 'validation_unavailable', 'Registration validation is available in registrar mode only.');
        }
        $row = PanelData::rows($pdo, "SELECT v.*, f.registry_id, f.reseller_id, g.profile, f.registrar_expires_at,
                f.registrant_name, f.registrant_organization, f.registrant_street, f.registrant_city, f.registrant_state,
                f.registrant_postal_code, f.registrant_country, f.registrant_phone, f.registrant_email,
                v.deadline_at <= UTC_TIMESTAMP(6) AS overdue
            FROM domain_validation v
            JOIN one_registration_feed f ON f.automation_id = v.domain_id AND f.domain_name = v.domain_name
            JOIN object_ownership o ON o.registry_id = f.registry_id AND o.object_name = f.domain_name
                AND o.reseller_id = f.reseller_id AND o.object_type = 'domain'
            JOIN registry_tlds t ON t.registry_id = o.registry_id AND t.tld = SUBSTRING_INDEX(o.object_name, '.', -1)
                AND t.escrow_required = TRUE
            JOIN registries g ON g.id = f.registry_id AND g.enabled = 1
            WHERE v.id = ? AND v.backend = 'ONE' AND v.is_current = 1
                AND o.active = 1 AND o.domain_state = 'active'
                AND f.registrar_expires_at IS NOT NULL" . ($pdo->inTransaction() ? ' FOR UPDATE' : ''), [$stateId])[0] ?? null;
        if ($row === null) {
            throw new ApiException(404, 'validation_domain_not_found', 'No current in-scope registration for this validation state.');
        }
        return $row;
    }

    /** Exact hash used by Registrar validationRegistrantData/validationHash. */
    public static function registrantHash(array $row): string
    {
        $data = [];
        foreach (['name', 'organization', 'street', 'city', 'state', 'postal_code', 'country', 'phone', 'email'] as $field) {
            $data[$field] = $row['registrant_' . $field] ?? '';
        }
        ksort($data, SORT_STRING);
        return hash('sha256', json_encode($data, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
    }

    /** Safe status for an already-authorized domain. The feed and email token stay private. */
    public static function status(PDO $pdo, array $domain): ?array
    {
        if (Config::get('PLATFORM_MODE') !== 'registrar') {
            return null;
        }
        $row = PanelData::rows($pdo, "SELECT f.*, vs.enforce_validation, vs.job_id,
                v.status, v.deadline_at, v.verified_at, v.verification_method,
                v.verification_key, v.registrant_data_hash,
                v.deadline_at <= UTC_TIMESTAMP(6) AS overdue,
                EXISTS (SELECT 1 FROM registries other
                    STRAIGHT_JOIN object_ownership other_domain ON other_domain.registry_id = other.id
                        AND other_domain.object_type = 'domain' AND other_domain.object_name = vs.domain_name
                    WHERE other.id <> vs.registry_id AND other_domain.active = 1
                        AND other_domain.domain_state = 'active') AS ambiguous
            FROM one_validation_scope vs
            JOIN registries g ON g.id = vs.registry_id AND g.enabled = 1
            LEFT JOIN one_registration_feed f ON f.registry_id = vs.registry_id
                AND f.domain_name = vs.domain_name AND f.reseller_id = vs.reseller_id
            LEFT JOIN domain_validation v ON v.backend = 'ONE' AND v.domain_id = f.automation_id
                AND v.domain_name = f.domain_name AND v.is_current = 1
            WHERE vs.registry_id = ? AND vs.domain_name = ? AND vs.reseller_id = ?
                AND vs.active = 1 AND vs.domain_state = 'active'", [
            $domain['registry_id'], $domain['object_name'], $domain['reseller_id'],
        ])[0] ?? null;
        if ($row === null) {
            return null;
        }
        $hash = self::registrantHash($row);
        $current = hash_equals((string)$row['registrant_data_hash'], $hash)
            && hash_equals((string)$row['verification_key'], 'ONE:' . $domain['reseller_id'] . ':' . $hash);
        $status = 'awaiting_data';
        if (!$row['ambiguous'] && $row['job_id'] === null && $row['creation_date'] !== null
            && (!(bool)$row['enforce_validation'] || $row['registrar_expires_at'] !== null)
            && filter_var($row['registrant_email'], FILTER_VALIDATE_EMAIL)) {
            $status = $current && $row['status'] !== 'inactive'
                ? ((bool)$row['overdue'] && $row['status'] === 'pending' ? 'overdue' : $row['status'])
                : 'not_started';
        }
        return [
            'status' => $status,
            'deadline_at' => in_array($status, ['pending', 'overdue', 'suspended'], true) ? $row['deadline_at'] : null,
            'verified_at' => $status === 'verified' ? $row['verified_at'] : null,
            'verification_method' => $status === 'verified' ? $row['verification_method'] : null,
        ];
    }

    public static function validToken(mixed $token): bool
    {
        return is_string($token) && preg_match('/^[1-9][0-9]{0,18}\.[0-9a-f]{64}$/D', $token) === 1;
    }

    /** Confirm only an outstanding Registrar challenge for the exact current holder. */
    public static function confirmToken(PDO $pdo, #[\SensitiveParameter] mixed $token): bool
    {
        if (Config::get('PLATFORM_MODE') !== 'registrar' || !self::validToken($token)) {
            return false;
        }
        // Serialize with Registrar's existing validation scheduler.
        if ((int)$pdo->query("SELECT GET_LOCK('namingo-domain-validation', 3)")->fetchColumn() !== 1) {
            throw new ApiException(503, 'validation_busy', 'Verification is temporarily busy. Please try again shortly.');
        }
        try {
            $pdo->beginTransaction();
            $tokenHash = hash('sha256', $token);
            // The original challenge can cover several domains under one account.
            // Its state may have been replaced while another member still has this token.
            $origin = PanelData::rows($pdo, "SELECT verification_key, registrant_data_hash FROM domain_validation
                WHERE id = ? AND backend = 'ONE' AND token_hash = ? FOR UPDATE",
                [explode('.', $token, 2)[0], $tokenHash])[0] ?? null;
            if ($origin === null) {
                $pdo->rollBack();
                return false;
            }
            $rows = PanelData::rows($pdo, "SELECT v.id AS state_id, f.*
                FROM domain_validation v
                JOIN one_registration_feed f ON f.automation_id = v.domain_id AND f.domain_name = v.domain_name
                JOIN one_validation_scope vs ON vs.registry_id = f.registry_id AND vs.domain_name = f.domain_name
                    AND vs.reseller_id = f.reseller_id
                JOIN registries g ON g.id = f.registry_id AND g.enabled = 1
                WHERE v.backend = 'ONE' AND v.is_current = 1 AND v.status IN ('pending', 'suspended')
                    AND v.verified_at IS NULL AND v.token_hash = ? AND v.verification_key = ? AND v.registrant_data_hash = ?
                    AND vs.active = 1 AND vs.domain_state = 'active' AND vs.job_id IS NULL
                    AND (vs.enforce_validation = 0 OR f.registrar_expires_at IS NOT NULL)
                    AND f.creation_date IS NOT NULL
                    AND NOT EXISTS (SELECT 1 FROM registries other
                        STRAIGHT_JOIN object_ownership other_domain
                            ON other_domain.registry_id = other.id AND other_domain.object_type = 'domain'
                            AND other_domain.object_name = f.domain_name
                        WHERE other.id <> f.registry_id AND other_domain.active = 1
                            AND other_domain.domain_state = 'active')
                FOR UPDATE", [$tokenHash, $origin['verification_key'], $origin['registrant_data_hash']]);
            $verified = false;
            $update = $pdo->prepare("UPDATE domain_validation
                SET status = 'verified', verified_at = UTC_TIMESTAMP(6), verification_method = 'email', last_error = NULL
                WHERE id = ? AND is_current = 1 AND status IN ('pending', 'suspended') AND verified_at IS NULL AND token_hash = ?");
            foreach ($rows as $row) {
                $hash = self::registrantHash($row);
                if (!filter_var($row['registrant_email'], FILTER_VALIDATE_EMAIL)
                    || !hash_equals($origin['registrant_data_hash'], $hash)
                    || !hash_equals($origin['verification_key'], 'ONE:' . $row['reseller_id'] . ':' . $hash)) {
                    continue;
                }
                $update->execute([$row['state_id'], $tokenHash]);
                $verified = $update->rowCount() === 1 || $verified;
            }
            $pdo->commit();
            return $verified;
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $e;
        } finally {
            $pdo->query("SELECT RELEASE_LOCK('namingo-domain-validation')");
        }
    }

    public static function queue(PDO $pdo, int $stateId, string $requestId, string $action, ?string $status = null): array
    {
        if (!Util::isUuid($requestId) || !in_array($action, ['info', 'add', 'rem'], true)
            || ($action === 'info' ? $status !== null : !isset(self::FLAGS[$status ?? '']))) {
            throw new ApiException(422, 'invalid_validation_operation', 'Choose info, add or rem for a supported validation status and a request UUID.');
        }
        $row = self::target($pdo, $stateId);
        $params = ['domainname' => $row['domain_name']];
        $command = 'domain.info';
        if ($action !== 'info') {
            $command = 'domain.update_status';
            $params += ['command' => $action, 'status' => $status];
        }
        $created = Ledger::createJob($pdo, $row['reseller_id'], $row['registry_id'], $command,
            'validation-' . $stateId . '-' . $requestId, $params, validationId: $stateId);
        if (!$created['existing']) {
            Audit::record($pdo, $row['reseller_id'], 'validation.epp_queued', 'job', $created['job_id'], null,
                ['state_id' => $stateId, 'action' => $action, 'status' => $status]);
        }
        return $created;
    }

    /** Recheck the trusted request at admission and immediately before the registry operation. */
    public static function authorize(PDO $pdo, int $stateId, string $registry, string $owner, string $command, array $params): string
    {
        $row = self::target($pdo, $stateId);
        if ($row['registry_id'] !== $registry || $row['reseller_id'] !== $owner || $row['domain_name'] !== ($params['domainname'] ?? null)) {
            throw new ApiException(409, 'validation_changed', 'Registration ownership changed.');
        }
        if ($command === 'domain.info' && count($params) === 1) {
            return $row['profile'];
        }
        $field = is_string($params['status'] ?? null) ? (self::FLAGS[$params['status']] ?? null) : null;
        $action = $params['command'] ?? null;
        if ($command !== 'domain.update_status' || count($params) !== 3 || $field === null || !in_array($action, ['add', 'rem'], true)) {
            throw new ApiException(403, 'invalid_validation_operation', 'Only the two validation statuses may be changed.');
        }
        if ($action === 'add' && (!(bool)$row['overdue'] || !in_array($row['status'], ['pending', 'suspended'], true)
            || $row['verified_at'] !== null || !filter_var($row['registrant_email'], FILTER_VALIDATE_EMAIL)
            || !hash_equals($row['registrant_data_hash'], self::registrantHash($row)))) {
            throw new ApiException(409, 'validation_changed', 'The overdue validation challenge no longer matches the registrant.');
        }
        if ($action === 'rem' && !(bool)$row[$field]) {
            throw new ApiException(409, 'validation_status_not_owned', 'Validation did not add this status.');
        }
        return $row['profile'];
    }

    /** Ordinary customer/admin status changes cannot remove a validation-owned hold or lock. */
    public static function protect(PDO $pdo, string $registry, string $owner, string $name, string $command, array $params): void
    {
        $field = is_string($params['status'] ?? null) ? (self::FLAGS[$params['status']] ?? null) : null;
        if (Config::get('PLATFORM_MODE') !== 'registrar' || $command !== 'domain.update_status'
            || ($params['command'] ?? null) !== 'rem' || $field === null) {
            return;
        }
        $rows = PanelData::rows($pdo, "SELECT v.id FROM domain_validation v
            JOIN one_registration_snapshots f ON f.automation_id = v.domain_id
            JOIN registry_tlds t ON t.registry_id = f.registry_id AND t.tld = SUBSTRING_INDEX(f.domain_name, '.', -1)
                AND t.escrow_required = TRUE
            WHERE f.registry_id = ? AND f.reseller_id = ? AND f.domain_name = ?
                AND v.backend = 'ONE' AND v.is_current = 1
                AND (v.{$field} = 1 OR (v.status IN ('pending', 'suspended')
                    AND v.deadline_at <= UTC_TIMESTAMP(6) AND v.verified_at IS NULL))"
            . ($pdo->inTransaction() ? ' FOR UPDATE' : ''), [$registry, $owner, $name]);
        if ($rows !== []) {
            throw new ApiException(409, 'validation_status_protected', 'Complete registration data validation before removing this status.');
        }
    }

    /** Run under the existing worker's registry lock and encrypted registry connection. */
    public static function execute(PDO $pdo, object $epp, string $clientId, array $job, array $request, bool &$attempted): array
    {
        $params = $request['params'];
        $info = Util::normalize($epp->domainInfo(['domainname' => $params['domainname']]));
        if (!is_array($info) || (int)($info['code'] ?? 0) !== 1000 || isset($info['error'])
            || strcasecmp((string)($info['name'] ?? ''), $params['domainname']) !== 0
            || strcasecmp((string)($info['clID'] ?? ''), $clientId) !== 0
            || !is_array($info['status'] ?? null) || $info['status'] === []
            || count(array_filter($info['status'], 'is_string')) !== count($info['status'])) {
            throw new ApiException(409, 'validation_registry_unconfirmed', 'Registry did not confirm sponsorship and statuses.');
        }
        self::authorize($pdo, (int)$request['validation_id'], $job['registry_id'], $job['reseller_id'], $job['command'], $params);
        $statuses = array_values($info['status']);
        if ($job['command'] === 'domain.info') {
            return ['code' => 1000, 'status' => $statuses, 'name' => $params['domainname']];
        }
        $present = in_array($params['status'], $statuses, true);
        if ($present === ($params['command'] === 'add')) {
            return ['code' => 1000, 'validation_changed' => false, 'status' => $statuses];
        }
        // Record that preflight requires a change before sending an uncertain write.
        $intent = $pdo->prepare("UPDATE epp_jobs SET validation_write_intent = 1 WHERE id = ? AND status = 'processing'");
        $intent->execute([$job['id']]);
        if ($intent->rowCount() !== 1) {
            throw new ApiException(409, 'validation_job_changed', 'Validation job is no longer processing.');
        }
        $attempted = true;
        $result = Util::normalize($epp->domainUpdateStatus($params));
        if (!is_array($result)) {
            return ['error' => 'invalid_registry_response'];
        }
        $result['validation_changed'] = (int)($result['code'] ?? 0) === 1000 && !isset($result['error']);
        return $result;
    }

    /** An operator-confirmed write is owned only if preflight established that a change was needed. */
    public static function reconciledResult(array $job, string $status): array
    {
        if ($job['command'] !== 'domain.update_status' || $status !== 'succeeded'
            || !str_starts_with($job['idempotency_key'], 'validation-')) {
            return [];
        }
        $request = json_decode(Crypto::decrypt($job['request_nonce'], $job['request_cipher'], 'job-request:' . $job['id']), true, 32, JSON_THROW_ON_ERROR);
        if (!isset($request['validation_id'])) {
            return [];
        }
        return ['code' => 1000, 'validation_changed' => (bool)$job['validation_write_intent']];
    }

    /** Persist ownership of confirmed status changes before releasing the domain reservation. */
    public static function complete(PDO $pdo, array $job, string $status, array $result): void
    {
        if ($job['command'] !== 'domain.update_status' || $status !== 'succeeded' || (int)($result['code'] ?? 0) !== 1000
            || !array_key_exists('validation_changed', $result) || !str_starts_with($job['idempotency_key'], 'validation-')) {
            return;
        }
        $request = json_decode(Crypto::decrypt($job['request_nonce'], $job['request_cipher'], 'job-request:' . $job['id']), true, 32, JSON_THROW_ON_ERROR);
        if (!isset($request['validation_id'])) {
            return;
        }
        $params = $request['params'];
        $field = self::FLAGS[$params['status']];
        if ($params['command'] === 'add' && !$result['validation_changed']) {
            return; // A pre-existing status is not ours to remove later.
        }
        $pdo->prepare("UPDATE domain_validation v JOIN domain_validation original ON original.id = ?
            AND original.domain_id = v.domain_id AND original.backend = v.backend
            SET v.{$field} = ? WHERE v.backend = 'ONE' AND v.is_current = 1")
            ->execute([$request['validation_id'], (int)($params['command'] === 'add')]);
    }

    public static function result(PDO $pdo, string $jobId): array
    {
        if (Config::get('PLATFORM_MODE') !== 'registrar' || !Util::isUuid($jobId)) {
            throw new ApiException(404, 'validation_job_not_found', 'Validation job not found.');
        }
        $job = PanelData::rows($pdo, 'SELECT * FROM epp_jobs WHERE id = ?', [$jobId])[0] ?? null;
        if ($job === null || !str_starts_with($job['idempotency_key'], 'validation-')) {
            throw new ApiException(404, 'validation_job_not_found', 'Validation job not found.');
        }
        $request = json_decode(Crypto::decrypt($job['request_nonce'], $job['request_cipher'], 'job-request:' . $jobId), true, 32, JSON_THROW_ON_ERROR);
        if (!isset($request['validation_id'])) {
            throw new ApiException(404, 'validation_job_not_found', 'Validation job not found.');
        }
        $result = Ledger::fetchJob($pdo, $jobId);
        return ['job_uuid' => $jobId, 'status' => $result['status'], 'epp_code' => $result['epp_code'],
            'result' => array_intersect_key($result['result'] ?? [], array_flip(['status', 'validation_changed', 'code', 'error']))];
    }
}
