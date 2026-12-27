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

final class EscrowExport
{
    /** A dedicated credential covers one registrar's entire installation. */
    public static function authorize(?string $authorization, bool $secureTransport): int
    {
        $digest = Config::get('ESCROW_API_TOKEN_SHA256', '') ?? '';
        $iana = filter_var(Config::get('ESCROW_API_IANA_ID'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        if (Config::get('PLATFORM_MODE') !== 'registrar' || !$secureTransport
            || !$iana || !preg_match('/^[a-f0-9]{64}$/D', $digest)) {
            throw new ApiException(404, 'not_found', 'Endpoint not found.');
        }
        if (!preg_match('/^Bearer ([a-f0-9]{64})$/D', $authorization ?? '', $match)
            || !hash_equals($digest, hash('sha256', $match[1]))) {
            throw new ApiException(401, 'unauthorized', 'A valid escrow bearer token is required.');
        }
        return $iana;
    }

    /**
     * Validate one consistent SELECT before sending any bytes. Large exports spill to temporary storage.
     *
     * @return resource
     */
    public static function snapshot(PDO $pdo, int $iana, string $requestId)
    {
        $stream = fopen('php://temp', 'w+b');
        if ($stream === false) {
            throw new ApiException(503, 'escrow_unavailable', 'Cannot prepare escrow export.');
        }
        $write = static function (string $bytes) use ($stream): void {
            if (fwrite($stream, $bytes) !== strlen($bytes)) {
                throw new ApiException(503, 'escrow_unavailable', 'Cannot prepare escrow export.');
            }
        };

        $id = Util::uuid();
        $generated = gmdate('Y-m-d\TH:i:s\Z');
        $rows = $pdo->query("SELECT LOWER(domain_name) AS domain,
            DATE_FORMAT(registrar_expires_at, '%Y-%m-%dT%H:%i:%sZ') AS `expiration-date`,
            registrant_name AS `rt-name`, registrant_street AS `rt-street`,
            registrant_city AS `rt-city`, COALESCE(registrant_state, '') AS `rt-state`,
            COALESCE(registrant_postal_code, '') AS `rt-zip`, UPPER(registrant_country) AS `rt-country`,
            registrant_phone AS `rt-phone`, registrant_email AS `rt-email`,
            COALESCE(registrant_organization, '') AS `rt-org`
            FROM one_escrow_domains ORDER BY LOWER(domain_name)");
        $count = 0;
        $previous = null;
        $write('{"data":[');
        while ($row = $rows->fetch(PDO::FETCH_ASSOC)) {
            foreach (['domain', 'expiration-date', 'rt-name', 'rt-street', 'rt-city', 'rt-country', 'rt-phone', 'rt-email'] as $key) {
                if (trim((string)$row[$key]) === '') {
                    throw new ApiException(409, 'escrow_incomplete', 'Required registration data is missing.');
                }
            }
            if ($previous === $row['domain']) {
                throw new ApiException(409, 'escrow_duplicate', 'Duplicate domain in escrow data.');
            }
            $previous = $row['domain'];
            $row['iana'] = $iana;
            // Use the registrant name as the billing contact fallback.
            $row['bc-name'] = $row['rt-name'];
            $write(($count === 0 ? '' : ',') . Util::json($row));
            ++$count;
        }
        $rows->closeCursor();
        $meta = ['version' => 1, 'snapshot_id' => $id, 'generated_at' => $generated, 'iana' => $iana, 'count' => $count];
        $write('],"meta":' . Util::json($meta) . ',"request_id":' . Util::json($requestId) . '}');
        if (!fflush($stream) || !rewind($stream)) {
            throw new ApiException(503, 'escrow_unavailable', 'Cannot prepare escrow export.');
        }
        return $stream;
    }
}
