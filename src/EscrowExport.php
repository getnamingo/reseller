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

final class EscrowExport extends RegistrarExport
{
    public const NAME = 'escrow';

    protected static function rows(PDO $pdo, int $iana): \Generator
    {
        $rows = $pdo->query("SELECT LOWER(domain_name) AS domain,
            DATE_FORMAT(registrar_expires_at, '%Y-%m-%dT%H:%i:%sZ') AS `expiration-date`,
            registrant_name AS `rt-name`, registrant_street AS `rt-street`,
            registrant_city AS `rt-city`, COALESCE(registrant_state, '') AS `rt-state`,
            COALESCE(registrant_postal_code, '') AS `rt-zip`, UPPER(registrant_country) AS `rt-country`,
            registrant_phone AS `rt-phone`, registrant_email AS `rt-email`,
            COALESCE(registrant_organization, '') AS `rt-org`
            FROM one_escrow_domains ORDER BY LOWER(domain_name)");
        while ($row = $rows->fetch(PDO::FETCH_ASSOC)) {
            foreach (['domain', 'expiration-date', 'rt-name', 'rt-street', 'rt-city', 'rt-country', 'rt-phone', 'rt-email'] as $key) {
                if (trim((string)$row[$key]) === '') {
                    throw new ApiException(409, 'escrow_incomplete', 'Required registration data is missing.');
                }
            }
            $row['iana'] = $iana;
            // Use the registrant name as the billing contact fallback.
            $row['bc-name'] = $row['rt-name'];
            yield $row;
        }
        $rows->closeCursor();
    }
}
