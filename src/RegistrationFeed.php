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

use Closure;
use DateTimeImmutable;
use DateTimeZone;
use PDO;
use Throwable;

final class RegistrationFeed
{
    private const BATCH = 50;

    private const CONTACT_FIELDS = [
        'registrant_name', 'registrant_organization', 'registrant_street', 'registrant_city',
        'registrant_state', 'registrant_postal_code', 'registrant_country', 'registrant_phone', 'registrant_email',
    ];

    private const SCOPE = "JOIN one_validation_scope vs ON vs.registry_id = o.registry_id
        AND vs.domain_name = o.object_name AND vs.reseller_id = o.reseller_id";

    public static function markScope(PDO $pdo, ?string $registry = null): void
    {
        if (Config::get('PLATFORM_MODE') !== 'registrar') {
            return;
        }
        $idn = preg_split('/\s*,\s*/', strtolower(trim(Config::get('REGISTRATION_ESCROW_IDN_TLDS', '') ?? '')));
        $idn = array_values(array_filter($idn, static fn ($tld) => preg_match('/^xn--[a-z0-9-]+$/D', $tld)));
        $explicit = $idn === [] ? '' : ' OR tld IN (' . implode(',', array_fill(0, count($idn), '?')) . ')';
        $scope = $registry === null ? '' : ' AND registry_id = ?';
        $pdo->prepare("UPDATE registry_tlds SET escrow_required = TRUE WHERE escrow_required = FALSE
            AND ((tld REGEXP '^[a-z]{3,63}$' AND tld NOT IN ('arpa','example','localhost','local','test','invalid','onion','internal'))
            {$explicit}){$scope}")->execute($registry === null ? $idn : [...$idn, $registry]);
    }

    /** Private registrar data, never a Tembo parameter or a registry contact handle. */
    public static function thinContact(mixed $input): array
    {
        if ($input === 'account') {
            return array_fill_keys(self::CONTACT_FIELDS, null);
        }
        $limits = ['name' => 255, 'org' => 255, 'street1' => 255, 'street2' => 255, 'street3' => 255,
            'city' => 128, 'state' => 128, 'postal' => 32, 'country' => 2, 'voice' => 32, 'email' => 254];
        if (!is_array($input) || !$input) {
            throw new ApiException(422, 'thin_registrant_required', 'Provide the end registrant or explicitly confirm the account holder.');
        }
        foreach ($input as $key => $value) {
            if (!isset($limits[$key]) || !is_string($value) || mb_strlen($value) > $limits[$key]
                || preg_match('/[\p{Cc}\p{Zl}\p{Zp}]/u', $value)) {
                throw new ApiException(422, 'invalid_thin_registrant', 'Invalid end registrant field.');
            }
            $input[$key] = trim($value);
        }
        $contact = self::contact($input);
        if (!$contact || empty($input['street1'])) {
            throw new ApiException(422, 'invalid_thin_registrant', 'Provide a name, street, city, country, phone and email for the end registrant.');
        }
        return $contact;
    }

    /** The caller holds the ownership reservation or locks an existing domain for correction. */
    public static function storeThinRegistrant(PDO $pdo, string $registry, string $name, string $owner, mixed $input, ?string $job = null): void
    {
        if (!$pdo->inTransaction() || Config::get('PLATFORM_MODE') !== 'registrar') {
            throw new ApiException(409, 'thin_registrant_unavailable', 'A registrar transaction is required.');
        }
        $contact = self::thinContact($input);
        $lock = $pdo->prepare("SELECT 1 FROM object_ownership o JOIN registries g ON g.id = o.registry_id
            LEFT JOIN one_registration_snapshots f ON f.registry_id = o.registry_id AND f.domain_name = o.object_name
            WHERE (f.reseller_id IS NULL OR f.reseller_id = o.reseller_id)
              AND g.profile = 'VRSN' AND o.registry_id = ? AND o.object_type = 'domain' AND o.object_name = ?
              AND o.reseller_id = ? AND o.active = ? AND o.job_id <=> ? FOR UPDATE");
        $lock->execute([$registry, $name, $owner, (int)($job === null), $job]);
        if (!$lock->fetchColumn()) {
            throw new ApiException(409, 'thin_registrant_unavailable', 'No matching thin registration is available.');
        }

        if ($input === 'account') {
            $account = $pdo->prepare("SELECT COALESCE(NULLIF(TRIM(display_name), ''), company) AS name,
                address AS street1, billing_city AS city, country_code AS country, phone AS voice, email
                FROM resellers WHERE id = ?");
            $account->execute([$owner]);
            if (!self::contact($account->fetch(PDO::FETCH_ASSOC) ?: [])) {
                throw new ApiException(422, 'invalid_thin_registrant', 'Complete the account holder profile before using it as registrant.');
            }
        }

        $fields = ['thin_registrant' => $input === 'account' ? 'account' : 'contact'] + $contact;
        $set = implode(', ', array_map(static fn ($key) => "{$key} = ?", array_keys($fields)));
        $update = implode(', ', array_map(static fn ($key) => "{$key} = VALUES({$key})", array_keys($fields)));
        $pdo->prepare("INSERT INTO one_registration_snapshots SET registry_id = ?, domain_name = ?, reseller_id = ?, {$set}
            ON DUPLICATE KEY UPDATE contact_id = NULL, {$update}")->execute([$registry, $name, $owner, ...array_values($fields)]);
    }

    public static function observe(PDO $pdo, array $job, string $status, array $result): void
    {
        if (Config::get('PLATFORM_MODE') !== 'registrar' || $status === 'rejected') {
            return;
        }
        $command = $job['command'];
        if (in_array($command, ['contact.update', 'contact.delete'], true)) {
            $params = Ownership::params($job);
            $contact = Ownership::name($params['id'] ?? $params['contact'], 'contact');
            $clear = implode(', ', array_map(static fn ($field) => "{$field} = NULL", self::CONTACT_FIELDS));
            $pdo->prepare("UPDATE one_registration_snapshots SET {$clear}, next_sync_at = NULL
                WHERE registry_id = ? AND reseller_id = ? AND contact_id = ?")
                ->execute([$job['registry_id'], $job['reseller_id'], $contact]);
            return;
        }
        if (!in_array($command, ['domain.create', 'domain.create_dnssec', 'domain.transfer', 'domain.renew',
            'domain.delete', 'domain.restore', 'domain.restore_report', 'domain.update_contact',
            'domain.update_ns', 'domain.update_status', 'domain.update_dnssec'], true)) {
            return;
        }

        $params = Ownership::params($job);
        if ($command === 'domain.transfer' && !in_array($params['op'], ['request', 'approve'], true)) {
            return;
        }

        $name = Ownership::name($params['domainname'], 'domain');
        $args = [$job['registry_id'], $name, $job['reseller_id']];
        // Ownership::finish removes transfers out and purges before reaching here.
        self::seed($pdo, $args, false);

        $fields = ['next_sync_at = NULL', 'public_rdds = NULL'];
        $values = [];
        if ($command === 'domain.update_contact' && ($params['contacttype'] ?? '') === 'registrant') {
            $fields[] = 'contact_id = NULL';
            foreach (self::CONTACT_FIELDS as $field) {
                $fields[] = "{$field} = NULL";
            }
        }

        $info = $result['observation'] ?? $result;
        $confirmed = $status === 'succeeded' && (int)($result['code'] ?? 0) === 1000
            && is_array($info) && (!isset($info['name']) || is_string($info['name']) && strtolower($info['name']) === $name);
        if ($confirmed && in_array($command, ['domain.create', 'domain.create_dnssec', 'domain.transfer'], true)) {
            $expiry = self::timestamp($info['exDate'] ?? null);
            if ($expiry !== null) {
                $fields[] = 'registrar_expires_at = ?';
                $values[] = $expiry->format('Y-m-d H:i:s.u');
            }
        } elseif ($confirmed && $command === 'domain.renew') {
            // Extend the customer term, even if the registry already auto-renewed.
            $fields[] = 'registrar_expires_at = COALESCE(TIMESTAMPADD(YEAR, ?, registrar_expires_at), ?)';
            $values[] = (int)$params['regperiod'];
            $values[] = self::timestamp($info['exDate'] ?? null)?->format('Y-m-d H:i:s.u');
        }

        $pdo->prepare('UPDATE one_registration_snapshots SET ' . implode(', ', $fields)
            . ' WHERE registry_id = ? AND domain_name = ? AND reseller_id = ?')
            ->execute([...$values, ...$args]);
    }

    private static function seed(PDO $pdo, array $args, bool $idle): void
    {
        $scope = self::SCOPE;
        $idleCondition = $idle ? 'AND o.job_id IS NULL' : '';
        $pdo->prepare("INSERT INTO one_registration_snapshots (registry_id, domain_name, reseller_id)
            SELECT o.registry_id, o.object_name, o.reseller_id
            FROM object_ownership o {$scope}
            WHERE o.registry_id = ? AND o.object_name = ? AND o.reseller_id = ?
                AND o.object_type = 'domain' AND o.active = 1 {$idleCondition}
            ON DUPLICATE KEY UPDATE domain_name = VALUES(domain_name)")->execute($args);
    }

    /** Run with the hourly domain worker. A busy registry is revisited the next hour. */
    public static function sync(PDO $pdo, ?Closure $connect = null): void
    {
        if (Config::get('PLATFORM_MODE') !== 'registrar') {
            return;
        }
        self::markScope($pdo);
        $connect ??= static function (array $registry, Closure $operation): mixed {
            $config = json_decode(
                Crypto::decrypt($registry['config_nonce'], $registry['config_cipher'], 'registry-config:' . $registry['registry_id']),
                true, 32, JSON_THROW_ON_ERROR,
            );
            $config = EppWorker::validateRegistryConfig($registry['profile'], $config);
            return EppWorker::withConnection(
                $registry['profile'], $config, static fn (object $epp) => $operation($epp, $config['login']['clID']),
            );
        };

        $scope = self::SCOPE;
        $domains = $pdo->query("SELECT o.registry_id, o.object_name, o.reseller_id
            FROM object_ownership o {$scope}
            JOIN registries g ON g.id = o.registry_id AND g.enabled = 1
            LEFT JOIN one_registration_snapshots f ON f.registry_id = o.registry_id
                AND f.domain_name = o.object_name AND f.reseller_id = o.reseller_id
            WHERE o.object_type = 'domain' AND o.active = 1 AND o.job_id IS NULL
                AND (f.next_sync_at IS NULL OR f.next_sync_at <= UTC_TIMESTAMP(6))
            ORDER BY f.next_sync_at, o.registry_id, o.object_name LIMIT " . self::BATCH)->fetchAll(PDO::FETCH_ASSOC);

        $groups = [];
        foreach ($domains as $domain) {
            $groups[$domain['registry_id']][] = $domain;
        }
        foreach ($groups as $registryId => $batch) {
            $lock = Queue::lockName($registryId);
            $acquire = $pdo->prepare('SELECT GET_LOCK(?, 0)');
            $acquire->execute([$lock]);
            if ((string)$acquire->fetchColumn() !== '1') {
                continue;
            }
            try {
                $stmt = $pdo->prepare('SELECT id AS registry_id, profile, config_nonce, config_cipher
                    FROM registries WHERE id = ? AND enabled = 1');
                $stmt->execute([$registryId]);
                $registry = $stmt->fetch(PDO::FETCH_ASSOC);
                if ($registry === false) {
                    continue;
                }
                $thin = $registry['profile'] === 'VRSN';
                $connect($registry, static function (object $epp, string $clientId) use ($pdo, $batch, $thin): void {
                    foreach ($batch as $domain) {
                        try {
                            self::syncDomain($pdo, $epp, $clientId, $domain, $thin);
                        } catch (Throwable $e) {
                            error_log('ONE registration sync failed for ' . $domain['object_name'] . ' (' . get_class($e) . ').');
                        }
                    }
                });
            } catch (Throwable $e) {
                // Back off all due domains at this registry, including unseeded ones
                // beyond the batch limit, without changing their last known data.
                $pdo->prepare("INSERT INTO one_registration_snapshots (registry_id, domain_name, reseller_id, next_sync_at)
                    SELECT o.registry_id, o.object_name, o.reseller_id, UTC_TIMESTAMP(6) + INTERVAL 1 HOUR
                    FROM object_ownership o {$scope}
                    LEFT JOIN one_registration_snapshots f ON f.registry_id = o.registry_id
                        AND f.domain_name = o.object_name AND f.reseller_id = o.reseller_id
                    WHERE o.registry_id = ? AND o.object_type = 'domain' AND o.active = 1 AND o.job_id IS NULL
                        AND (f.next_sync_at IS NULL OR f.next_sync_at <= UTC_TIMESTAMP(6))
                    ON DUPLICATE KEY UPDATE next_sync_at = VALUES(next_sync_at)")->execute([$registryId]);
                // Avoid copying contact data or EPP authentication details into logs.
                error_log('ONE registration sync failed for registry ' . $registryId . ' (' . get_class($e) . ').');
            } finally {
                $pdo->prepare('SELECT RELEASE_LOCK(?)')->execute([$lock]);
            }
        }
    }

    private static function syncDomain(PDO $pdo, object $epp, string $clientId, array $domain, bool $thin): void
    {
        $name = $domain['object_name'];
        $args = [$domain['registry_id'], $name, $domain['reseller_id']];
        self::seed($pdo, $args, true);
        $scope = self::SCOPE;
        $target = " FROM object_ownership o {$scope}
            JOIN one_registration_snapshots f ON f.registry_id = o.registry_id
                AND f.domain_name = o.object_name AND f.reseller_id = o.reseller_id
            WHERE o.registry_id = ? AND o.object_name = ? AND o.reseller_id = ?
                AND o.object_type = 'domain' AND o.active = 1 AND o.job_id IS NULL
                AND (f.next_sync_at IS NULL OR f.next_sync_at <= UTC_TIMESTAMP(6))";
        $stmt = $pdo->prepare('SELECT f.automation_id' . $target);
        $stmt->execute($args);
        $id = $stmt->fetchColumn();
        if ($id === false) {
            return;
        }
        $pdo->prepare('UPDATE one_registration_snapshots SET next_sync_at = UTC_TIMESTAMP(6) + INTERVAL 1 HOUR
            WHERE automation_id = ?')->execute([$id]);

        $info = Util::normalize($epp->domainInfo(['domainname' => $name]));
        if (!is_array($info)) {
            return;
        }
        if ((int)($info['code'] ?? 0) === 2303
            || (int)($info['code'] ?? 0) === 1000 && !empty($info['clID']) && strcasecmp($info['clID'], $clientId) !== 0) {
            $clear = implode(', ', array_map(static fn ($field) => "{$field} = NULL", self::CONTACT_FIELDS));
            $pdo->prepare("UPDATE one_registration_snapshots SET {$clear}, thin_registrant = NULL, registrar_expires_at = NULL, public_rdds = NULL
                WHERE automation_id = ?")->execute([$id]);
            return;
        }
        if ((int)($info['code'] ?? 0) !== 1000 || strcasecmp((string)($info['name'] ?? ''), $name) !== 0
            || strcasecmp((string)($info['clID'] ?? ''), $clientId) !== 0) {
            return;
        }

        $expiry = self::timestamp($info['exDate'] ?? null);
        $created = self::timestamp($info['crDate'] ?? null);
        $contactId = self::text($info['registrant'] ?? null, 253);
        $contact = [];
        if (!$thin && $contactId !== null) {
            try {
                $details = Util::normalize($epp->contactInfo(['contact' => $contactId]));
                if (is_array($details) && (int)($details['code'] ?? 0) === 1000
                    && strcasecmp((string)($details['id'] ?? ''), $contactId) === 0
                    && strcasecmp((string)($details['clID'] ?? ''), $clientId) === 0) {
                    $contact = self::contact($details);
                }
            } catch (Throwable) {
                // Keep the domain refresh independent of contact availability.
            }
        }

        $values = [
            'creation_date' => $created?->format('Y-m-d H:i:s.u'),
            'contact_id' => $thin || $contactId === null ? null : strtolower($contactId),
            'public_rdds' => Util::json(self::publicData($info, $created, $expiry)),
            'next_sync_at' => gmdate('Y-m-d H:i:s', time() + ($thin || $contact !== [] ? 86400 : 3600)),
        ];
        // Thin registries cannot supply or refresh the private holder record.
        if (!$thin) {
            $values += ['thin_registrant' => null] + $contact + array_fill_keys(self::CONTACT_FIELDS, null);
        }
        $sets = implode(', ', array_map(static fn ($key) => "f.{$key} = ?", array_keys($values)));

        // Guard against an ownership change or a newly reserved operation during a network read.
        $pdo->prepare("UPDATE object_ownership o {$scope}
            JOIN one_registration_snapshots f ON f.registry_id = o.registry_id
                AND f.domain_name = o.object_name AND f.reseller_id = o.reseller_id
            SET {$sets}, f.registrar_expires_at = COALESCE(f.registrar_expires_at, ?),
                o.domain_expires_on = IF(vs.enforce_validation, COALESCE(?, o.domain_expires_on), o.domain_expires_on),
                o.expiry_checked_at = IF(vs.enforce_validation AND ? IS NOT NULL, UTC_TIMESTAMP(6), o.expiry_checked_at)
            WHERE f.automation_id = ? AND o.object_type = 'domain' AND o.active = 1 AND o.job_id IS NULL")
            ->execute([...array_values($values), $expiry?->format('Y-m-d H:i:s.u'),
                $expiry?->format('Y-m-d'), $expiry?->format('Y-m-d'), $id]);
    }

    private static function contact(array $details): array
    {
        $streets = array_filter(array_map(static fn ($key) => self::text($details[$key] ?? null, 255), ['street1', 'street2', 'street3']));
        $email = filter_var($details['email'] ?? '', FILTER_VALIDATE_EMAIL) ?: null;
        $phone = self::text($details['voice'] ?? null, 32);
        $country = self::text($details['country'] ?? null, 2);
        if ($email === null || $phone === null || $country === null
            || preg_match('/^[a-z]{2}$/iD', $country) !== 1
            || preg_match('/^\+(?:[0-9]{1,3}\.[0-9]+|[1-9][0-9]{1,14})$/D', $phone) !== 1) {
            return [];
        }
        $name = self::text($details['name'] ?? null, 255);
        $city = self::text($details['city'] ?? null, 128);
        if ($name === null || $city === null || $streets === []) {
            return [];
        }

        return array_combine(self::CONTACT_FIELDS, [
            $name, self::text($details['org'] ?? null, 255), implode(', ', $streets), $city,
            self::text($details['state'] ?? null, 128), self::text($details['postal'] ?? null, 32),
            strtoupper($country), $phone, $email,
        ]);
    }

    private static function publicData(array $info, ?DateTimeImmutable $created, ?DateTimeImmutable $expiry): array
    {
        $nameservers = [];
        foreach ((array)($info['ns'] ?? []) as $server) {
            $value = is_array($server) ? ($server['hostName'] ?? '') : $server;
            if (is_string($value) && strlen($value) <= 253 && preg_match('/^(?:[a-z0-9-]+\.)+[a-z0-9-]+$/iD', $value)) {
                $nameservers[] = strtolower($value);
            }
        }
        $records = [];
        foreach ((array)($info['dsData'] ?? []) as $ds) {
            if (is_array($ds) && is_int($ds['keyTag'] ?? null) && is_int($ds['alg'] ?? null)
                && is_int($ds['digestType'] ?? null) && is_string($ds['digest'] ?? null)
                && preg_match('/^[0-9a-f]+$/iD', $ds['digest'])) {
                $records[] = ['keyTag' => $ds['keyTag'], 'algorithm' => $ds['alg'],
                    'digestType' => $ds['digestType'], 'digest' => $ds['digest']];
            }
        }
        $data = [
            'handle' => self::text($info['roid'] ?? null, 255),
            'creationDate' => $created?->format('Y-m-d\TH:i:s\Z'),
            'expirationDate' => $expiry?->format('Y-m-d\TH:i:s\Z'),
            'updatedDate' => self::timestamp($info['upDate'] ?? null)?->format('Y-m-d\TH:i:s\Z'),
            'transferDate' => self::timestamp($info['trDate'] ?? null)?->format('Y-m-d\TH:i:s\Z'),
            'status' => array_values(array_filter((array)($info['status'] ?? []), 'is_string')),
            'nameservers' => array_values(array_unique($nameservers)),
        ];
        // An absent secDNS extension is different from an observed DS set.
        if ($records !== []) {
            $data['secureDNS'] = ['delegationSigned' => true, 'dsData' => $records];
        }
        return array_filter($data, static fn ($value) => $value !== null);
    }

    private static function timestamp(mixed $value): ?DateTimeImmutable
    {
        if (!is_string($value) || !preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}(?:\.\d{1,6})?(?:Z|[+-]\d{2}:\d{2})$/D', $value)) {
            return null;
        }
        try {
            $date = new DateTimeImmutable($value);
            return DateTimeImmutable::getLastErrors() === false ? $date->setTimezone(new DateTimeZone('UTC')) : null;
        } catch (\Exception) {
            return null;
        }
    }

    private static function text(mixed $value, int $limit): ?string
    {
        if (!is_string($value)) {
            return null;
        }
        $value = trim($value);
        return $value !== '' && mb_strlen($value) <= $limit ? $value : null;
    }
}
