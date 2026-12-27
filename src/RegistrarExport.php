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

abstract class RegistrarExport
{
    /** Rows must be ordered by lowercase domain for duplicate detection. */
    abstract protected static function rows(PDO $pdo, int $iana): \Generator;

    /** A dedicated credential covers one registrar's entire installation. */
    public static function authorize(?string $authorization, bool $secureTransport): int
    {
        $prefix = strtoupper(static::NAME) . '_API_';
        $digest = Config::get($prefix . 'TOKEN_SHA256', '') ?? '';
        $iana = filter_var(Config::get($prefix . 'IANA_ID'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        if (!$secureTransport || !in_array(Config::get('PLATFORM_MODE'), ['registrar', 'reseller'], true)
            || !$iana || !preg_match('/^[a-f0-9]{64}$/D', $digest)) {
            throw new ApiException(404, 'not_found', 'Endpoint not found.');
        }
        if (!preg_match('/^Bearer ([a-f0-9]{64})$/D', $authorization ?? '', $match)
            || !hash_equals($digest, hash('sha256', $match[1]))) {
            throw new ApiException(401, 'unauthorized', 'A valid ' . static::NAME . ' bearer token is required.');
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
            throw new ApiException(503, static::NAME . '_unavailable', 'Cannot prepare ' . static::NAME . ' export.');
        }
        $write = static function (string $bytes) use ($stream): void {
            if (fwrite($stream, $bytes) !== strlen($bytes)) {
                throw new ApiException(503, static::NAME . '_unavailable', 'Cannot prepare ' . static::NAME . ' export.');
            }
        };

        $id = Util::uuid();
        $generated = gmdate('Y-m-d\TH:i:s\Z');
        $count = 0;
        $previous = null;
        $write('{"data":[');
        foreach (static::rows($pdo, $iana) as $row) {
            if ($previous === $row['domain']) {
                throw new ApiException(409, static::NAME . '_duplicate', 'Duplicate domain in ' . static::NAME . ' data.');
            }
            $previous = $row['domain'];
            $write(($count === 0 ? '' : ',') . Util::json($row));
            ++$count;
        }
        $meta = ['version' => 1, 'snapshot_id' => $id, 'generated_at' => $generated, 'iana' => $iana, 'count' => $count];
        $write('],"meta":' . Util::json($meta) . ',"request_id":' . Util::json($requestId) . '}');
        if (!fflush($stream) || !rewind($stream)) {
            throw new ApiException(503, static::NAME . '_unavailable', 'Cannot prepare ' . static::NAME . ' export.');
        }
        return $stream;
    }
}
