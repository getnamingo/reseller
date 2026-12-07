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

declare(strict_types=1);

use Namingo\ResellerApi\{Config,Db,Invoices,InvoiceStorage,InvoiceMailer,PanelData,ApiException};

require dirname(__DIR__).'/vendor/autoload.php';
Config::load(dirname(__DIR__));
umask(0027);
try {
    if (PHP_SAPI!=='cli') { throw new RuntimeException('Run this command from CLI.'); }
    $options = getopt('', ['month:', 'purchases', 'no-email', 'help']);
    if (isset($options['help'])) {
        echo "Usage: php bin/invoicing.php [--month=YYYY-MM | --purchases] [--no-email]\n";
        echo "Generates documents for settled purchases or the previous completed reseller month. Safe to rerun.\n";
        exit(0);
    }
    $purchases = isset($options['purchases']);
    if ($purchases && isset($options['month'])) {
        throw new RuntimeException('Choose --purchases or --month.');
    }
    if (!Invoices::enabled()) {
        echo "Invoicing is disabled; complete issuer, VAT and SMTP setup before enabling it.\n";
        exit(0);
    }
    if (!$purchases && Config::get('PLATFORM_MODE') === 'registrar') {
        exit(0);
    }
    if (!$purchases) {
        [$start, $end] = Invoices::period($options['month'] ?? null);
        $month = substr($start, 0, 7);
    }
    $pdo = Db::pdo();
    $storage = new InvoiceStorage(true);
    $failed = 0;
    $cursor = '';
    do {
        $sources = $purchases
            ? PanelData::rows($pdo, "SELECT j.id FROM epp_jobs j
                LEFT JOIN invoices i ON i.purchase_job_id = j.id
                WHERE j.billing_cycle = 'purchase' AND j.status = 'succeeded' AND j.purchase_billing_cipher IS NOT NULL
                  AND (i.id IS NULL OR i.status = 'prepared') AND j.id > ? ORDER BY j.id LIMIT 100", [$cursor])
            : PanelData::rows($pdo, 'SELECT id FROM resellers WHERE role = 1 AND created_at < ? AND id > ? ORDER BY id LIMIT 100', [$end, $cursor]);
        foreach ($sources as $source) {
            $cursor = $source['id'];
            try {
                $invoice = $purchases ? Invoices::issuePurchase($pdo, $cursor, $storage) : Invoices::issue($pdo, $cursor, $month, $storage);
                if (!isset($options['no-email'])) {
                    InvoiceMailer::deliver($pdo, $invoice['id'], $storage);
                    $delivery = PanelData::rows($pdo, 'SELECT email_status FROM invoices WHERE id = ?', [$invoice['id']])[0]['email_status'];
                    if (in_array($delivery, ['sending', 'unknown'], true)) {
                        throw new RuntimeException('Email delivery needs review.');
                    }
                }
                echo $invoice['invoice_number'] . " ready\n";
            } catch (Throwable $e) {
                ++$failed;
                fwrite(STDERR, ($purchases ? 'Purchase ' : 'Invoice account ') . $cursor . ' failed: '
                    . ($e instanceof ApiException ? $e->errorCode : get_class($e)) . ". Review billing configuration and invoice status.\n");
            }
        }
    } while (count($sources) === 100);
    // Retry definitely unsent messages. Uncertain sends require operator review.
    if (!isset($options['no-email'])) {
        $scope = $purchases ? 'IS NOT NULL' : 'IS NULL';
        foreach (PanelData::rows($pdo, "SELECT id FROM invoices WHERE status = 'issued' AND email_status = 'pending'
            AND purchase_job_id {$scope} ORDER BY issued_at LIMIT 100") as $row) {
            try {
                InvoiceMailer::deliver($pdo, $row['id'], $storage);
            } catch (Throwable) {
                ++$failed;
                fwrite(STDERR, 'Invoice email ' . $row['id'] . " needs review.\n");
            }
        }
    }
    exit($failed===0 ? 0 : 1);
} catch (Throwable $e) {
    fwrite(STDERR,'Invoicing failed: '.($e instanceof ApiException ? $e->errorCode : get_class($e)).". Check configuration and private storage.\n"); exit(1);
}
