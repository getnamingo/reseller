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

final class RddsExport extends RegistrarExport
{
    public const NAME = 'rdds';

    /** A billing edit must never authorize publication of a new company name. */
    private static function approvedNames(): array
    {
        $names = json_decode(Config::get('RDDS_API_RESELLER_NAMES', '{}'), false, 4);
        if (!is_object($names)) {
            throw new ApiException(503, 'rdds_configuration', 'Invalid RDDS reseller name configuration.');
        }
        foreach ($names as $id => $name) {
            if (!Util::isUuid($id) || !is_string($name) || trim($name) === '' || mb_strlen($name) > 255
                || preg_match('/[\p{Cc}\p{Zl}\p{Zp}]/u', $name)) {
                throw new ApiException(503, 'rdds_configuration', 'Invalid RDDS reseller name configuration.');
            }
        }
        return array_change_key_case((array)$names);
    }

    private static function incomplete(): never
    {
        throw new ApiException(409, 'rdds_incomplete', 'Public registration data is missing or invalid.');
    }

    /** Keep future feed additions out of the public API until explicitly mapped. */
    private static function publicData(?string $json): array
    {
        $data = json_decode($json ?? '', true, 16);
        $public = [];
        foreach (['handle', 'creationDate', 'expirationDate', 'updatedDate', 'transferDate'] as $key) {
            if (isset($data[$key])) {
                if (!is_string($data[$key])) {
                    self::incomplete();
                }
                $public[$key] = $data[$key];
            }
        }
        foreach (['status', 'nameservers'] as $key) {
            $values = $data[$key] ?? null;
            if (!is_array($values) || !array_is_list($values) || !array_all($values, static fn ($value) => is_string($value))) {
                self::incomplete();
            }
            $public[$key] = $values;
        }
        if (isset($data['secureDNS'])) {
            $dns = $data['secureDNS'];
            if (!is_bool($dns['delegationSigned'] ?? null) || !is_array($dns['dsData'] ?? null)) {
                self::incomplete();
            }
            $records = [];
            foreach ($dns['dsData'] as $ds) {
                if (!is_int($ds['keyTag'] ?? null) || !is_int($ds['algorithm'] ?? null)
                    || !is_int($ds['digestType'] ?? null) || !is_string($ds['digest'] ?? null)) {
                    self::incomplete();
                }
                $records[] = array_intersect_key($ds, array_flip(['keyTag', 'algorithm', 'digestType', 'digest']));
            }
            $public['secureDNS'] = ['delegationSigned' => $dns['delegationSigned'], 'dsData' => $records];
        }
        return $public;
    }

    protected static function rows(PDO $pdo, int $iana): \Generator
    {
        $approved = self::approvedNames();
        // Match RegistrationFeed's scope and current owner, excluding redemption records.
        $rows = $pdo->query("SELECT LOWER(o.domain_name) AS domain, o.reseller_id, f.public_rdds,
            f.registrant_country, f.registrant_state,
            DATE_FORMAT(f.registrar_expires_at, '%Y-%m-%dT%H:%i:%sZ') AS registrar_expiration,
            CASE WHEN a.role = 1 AND a.billing_type = 'company' THEN a.company END AS company
            FROM one_validation_scope o
            LEFT JOIN one_registration_feed f ON f.registry_id = o.registry_id
                AND f.domain_name = o.domain_name AND f.reseller_id = o.reseller_id
            JOIN resellers a ON a.id = o.reseller_id
            WHERE o.active = 1 AND o.domain_state = 'active'
            ORDER BY LOWER(o.domain_name)");
        while ($row = $rows->fetch(PDO::FETCH_ASSOC)) {
            $name = $approved[$row['reseller_id']] ?? null;
            $country = strtoupper(trim($row['registrant_country'] ?? ''));
            $state = trim($row['registrant_state'] ?? '');
            yield [
                'domain' => $row['domain'],
                'iana' => $iana,
                'registrarExpirationDate' => $row['registrar_expiration'],
                'registrantCountry' => preg_match('/^[A-Z]{2}$/D', $country) ? $country : null,
                'registrantState' => $state !== '' && !preg_match('/[\p{Cc}\p{Zl}\p{Zp}]/u', $state) ? $state : null,
                'reseller' => $name === $row['company'] ? $name : null,
                'public_rdds' => self::publicData($row['public_rdds']),
            ];
        }
        $rows->closeCursor();
    }
}
