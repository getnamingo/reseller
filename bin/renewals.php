#!/usr/bin/env php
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


use Namingo\ResellerApi\{Config, Db, DomainRenewals, RegistrationFeed};

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

require dirname(__DIR__) . '/vendor/autoload.php';
Config::load(dirname(__DIR__));

try {
    $pdo = Db::pdo();
    (new DomainRenewals($pdo))->run();
    RegistrationFeed::sync($pdo);
} catch (Throwable $e) {
    fwrite(STDERR, gmdate('c') . ' Domain renewal run failed (' . get_class($e) . ").\n");
    exit(1);
}
