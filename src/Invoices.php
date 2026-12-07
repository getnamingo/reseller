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

use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use DateTimeImmutable;
use DateTimeZone;
use Ibericode\Vat\Countries;
use Ibericode\Vat\Rates;
use PDO;

final class Invoices
{
    public static function period(?string $month = null): array
    {
        $now = new DateTimeImmutable('now', new DateTimeZone('UTC'));
        $month ??= $now->modify('first day of previous month')->format('Y-m');
        if (preg_match('/^[0-9]{4}-(?:0[1-9]|1[0-2])$/D', $month) !== 1 || $month < '2000-01' || $month >= $now->format('Y-m')) {
            throw new ApiException(422, 'invalid_invoice_month', 'Choose a completed calendar month as YYYY-MM.');
        }
        $start = new DateTimeImmutable($month . '-01', new DateTimeZone('UTC'));
        return [$start->format('Y-m-d'), $start->modify('+1 month')->format('Y-m-d')];
    }

    public static function issuer(): array
    {
        $issuer = [];
        foreach (['name','company_number','address','city','postcode','country','email','tax_currency'] as $field) {
            $value = trim(Config::required('INVOICE_SELLER_' . strtoupper($field)));
            if ($value === '' || preg_match('/[\x00-\x1F\x7F]/u', $value) || mb_strlen($value) > 1000) { throw new \RuntimeException('Invalid invoice issuer configuration.'); }
            $issuer[$field] = $value;
        }
        $issuer['vat_number'] = trim(Config::get('INVOICE_SELLER_VAT_NUMBER', ''));
        if (!filter_var($issuer['email'], FILTER_VALIDATE_EMAIL) || preg_match('/^[A-Z]{2}$/D', $issuer['country']) !== 1 || preg_match('/^[A-Z]{3}$/D', $issuer['tax_currency']) !== 1) {
            throw new \RuntimeException('Invalid invoice issuer email, country or tax currency.');
        }
        return $issuer;
    }

    public static function enabled(): bool
    {
        return Config::get('INVOICING_ENABLED', '0') === '1';
    }

    /** Billing details and tax policy are accepted before a purchase is funded. */
    public static function purchaseBilling(PDO $pdo, string $owner): ?array
    {
        if (!self::enabled()) {
            return null;
        }
        $buyer = PanelData::rows($pdo, 'SELECT * FROM resellers WHERE id = ?', [$owner])[0] ?? null;
        if ($buyer === null) {
            throw new ApiException(404, 'billing_account_missing', 'The billing account was not found.');
        }

        if ((int) $buyer['role'] !== 1) {
            return null;
        }
        $document = 'invoice';
        if ($buyer['billing_type'] === 'individual') {
            $country = $buyer['country_code'];
            if ($country === '') {
                throw new ApiException(422, 'billing_incomplete', 'Set your billing country before purchasing.');
            }
            $rules = json_decode(Config::get('INVOICE_B2C_TAX_RULES', '{}'), true, 16, JSON_THROW_ON_ERROR);
            if (!is_array($rules) || (array_key_exists($country, $rules) && !is_array($rules[$country]))) {
                throw new ApiException(422, 'billing_tax_invalid', 'The purchase tax rule needs administrator review.');
            }
            $rule = $rules[$country] ?? [];
            $document = $rule['document'] ?? 'invoice';
            $note = $rule['note'] ?? '';
            if (!in_array($document, ['invoice', 'receipt'], true) || !is_string($note) || mb_strlen($note) > 1000) {
                throw new ApiException(422, 'billing_tax_invalid', 'The purchase tax rule needs administrator review.');
            }
            $rate = array_key_exists('rate', $rule) ? $rule['rate'] : self::standardEuRate($country);
            if (!is_string($rate) || preg_match('/^(?:[0-9]|[1-9][0-9])(?:\.[0-9]{1,2})?$/D', $rate) !== 1) {
                throw new ApiException(422, 'billing_tax_invalid', 'The purchase tax rule needs administrator review.');
            }
            $rate = BigDecimal::of($rate)->toScale(2);
            $buyer['invoice_vat_rate'] = (string) $rate;
            $buyer['invoice_tax_mode'] = $rate->isZero() ? 'zero' : 'standard';
            $buyer['invoice_tax_note'] = trim($note);
        }

        $seller = self::issuer();
        self::validateTax($buyer, $seller);
        return [
            'seller' => $seller,
            'buyer' => BillingProfile::party($buyer) + array_intersect_key($buyer, array_flip([
                'currency', 'invoice_tax_mode', 'invoice_vat_rate', 'invoice_tax_note',
            ])),
            'document_type' => $document,
        ];
    }

    private static function standardEuRate(string $country): string
    {
        // Ibericode also lists special territories outside the EU VAT area for services.
        if (!(new Countries())->isCountryCodeInEU($country) || in_array($country, ['AX', 'GF', 'GP', 'MQ', 'RE', 'XI', 'YT'], true)) {
            throw new ApiException(422, 'billing_country_unconfigured', 'Individual purchases are unavailable for this billing country.');
        }

        // Use the private writable directory already provided to each process.
        $directory = session_status() === PHP_SESSION_ACTIVE ? session_save_path() : Config::get('RUNTIME_DIR', '/run/namingo-epp-api');
        if ($directory !== '' && is_dir($directory) && is_writable($directory)) {
            try {
                $rate = (new Rates($directory . '/eu-vat-rates.json'))->getRateForCountry($country);
                if ($rate > 0) {
                    return (string) $rate;
                }
            } catch (\Exception | \TypeError) {
                // A cold cache may be unavailable while the rate feed is down.
            }
        }
        throw new ApiException(503, 'billing_vat_rates_unavailable', 'VAT rates are temporarily unavailable. Try again later.');
    }

    public static function splitVat(string $gross, string $rate): array
    {
        $gross = BigDecimal::of($gross)->toScale(4);
        $net = $gross->multipliedBy(100)->dividedBy(BigDecimal::of($rate)->plus(100), 4, RoundingMode::HALF_UP);
        return ['net' => (string) $net, 'vat' => (string) $gross->minus($net)];
    }

    private static function validateTax(array $customer, array $issuer): void
    {
        BillingProfile::validate($customer);
        if (in_array($customer['invoice_tax_mode'], ['standard', 'reverse_charge'], true) && $issuer['vat_number'] === '') {
            throw new ApiException(422, 'issuer_vat_missing', 'The issuer VAT number is required for this VAT treatment.');
        }
    }

    public static function snapshot(array $customer, array $issuer, array $charges, string $start, string $end): array
    {
        self::validateTax($customer, $issuer);
        $rate = BigDecimal::of($customer['invoice_vat_rate']);
        $net = BigDecimal::of('0.0000'); $vat = BigDecimal::of('0.0000'); $gross = BigDecimal::of('0.0000'); $lines = [];
        foreach ($charges as $charge) {
            if ($charge['currency'] !== $customer['currency']) { throw new \RuntimeException('Invoice ledger currency mismatch.'); }
            $total = BigDecimal::of($charge['held_delta'])->negated()->toScale(4);
            if ($total->isNegative()) { throw new \RuntimeException('Invalid service charge.'); }
            ['net' => $base, 'vat' => $tax] = self::splitVat((string) $total, (string) $rate);
            $lines[] = ['ledger_id'=>$charge['id'], 'date'=>substr($charge['created_at'],0,10), 'description'=>$charge['description'],
                'quantity'=>1, 'unit_net'=>(string)$base, 'net'=>(string)$base, 'vat'=>(string)$tax, 'gross'=>(string)$total];
            $net = $net->plus($base); $vat = $vat->plus($tax); $gross = $gross->plus($total);
        }
        $taxCurrency = $issuer['tax_currency']; $fx = '1';
        if (!$vat->isZero() && $taxCurrency !== $customer['currency']) {
            $rates = json_decode(Config::get('INVOICE_TAX_FX_RATES', '{}'), true, 16, JSON_THROW_ON_ERROR);
            $fx = $rates[substr($start,0,7)][$customer['currency']] ?? null;
            if (!is_string($fx) || preg_match('/^[0-9]{1,8}(?:\.[0-9]{1,10})?$/D', $fx) !== 1 || !BigDecimal::of($fx)->isPositive()) {
                throw new ApiException(422, 'invoice_fx_missing', 'Configure the month-specific VAT conversion rate for this invoice currency.');
            }
        }
        return ['seller'=>$issuer, 'customer'=>BillingProfile::party($customer),
            'period_start'=>$start, 'period_end'=>(new DateTimeImmutable($end))->modify('-1 day')->format('Y-m-d'),
            'currency'=>$customer['currency'], 'tax_mode'=>$customer['invoice_tax_mode'], 'vat_rate'=>(string)$rate->toScale(2),
            'tax_note'=>($customer['invoice_tax_mode']==='reverse_charge' ? 'Reverse charge. ' : '') . $customer['invoice_tax_note'],
            'lines'=>$lines, 'net'=>(string)$net, 'vat'=>(string)$vat, 'total'=>(string)$gross,
            'tax_currency'=>$taxCurrency, 'tax_fx_rate'=>$fx, 'tax_currency_vat'=>(string)$vat->multipliedBy($fx)->toScale(4,RoundingMode::HALF_UP),
            'payment_note'=>'Paid from prepaid wallet. No additional payment is due.'];
    }

    /** Reserve the number and immutable encrypted snapshot atomically; PDF work is resumable. */
    public static function issue(PDO $pdo, string $owner, string $month, InvoiceStorage $storage): array
    {
        [$start,$end] = self::period($month);
        $lock = 'invoice:' . $owner . ':' . $month;
        $stmt=$pdo->prepare('SELECT GET_LOCK(?, 0)'); $stmt->execute([$lock]);
        if ((string)$stmt->fetchColumn() !== '1') { throw new ApiException(409,'invoice_busy','Invoice generation is already running.'); }
        try {
            $rows=PanelData::rows($pdo,'SELECT * FROM invoices WHERE reseller_id = ? AND monthly_period = ?',[$owner,$start]);
            if ($rows === []) {
                $pdo->beginTransaction();
                try {
                    $customer=PanelData::rows($pdo,'SELECT * FROM resellers WHERE id = ? FOR UPDATE',[$owner])[0] ?? null;
                    if ($customer===null || (int)$customer['role']!==1 || $customer['created_at'] >= $end) { throw new ApiException(422,'invoice_account_unavailable','Reseller did not exist during this invoice period.'); }
                    $charges = self::charges($pdo, "l.reseller_id = ? AND l.created_at >= ? AND l.created_at < ?
                        AND (j.billing_cycle IS NULL OR j.billing_cycle = 'monthly')", [$owner, $start, $end]);
                    $customer['billing_type'] = 'company';
                    $snapshot = self::snapshot($customer, self::issuer(), $charges, $start, $end);
                    $id = self::storeSnapshot($pdo, $owner, $snapshot, $start, $end);
                    Audit::record($pdo,null,'invoice.created','invoice',$id,null,['reseller_id'=>$owner,'month'=>$month]);
                    $pdo->commit();
                } catch (\Throwable $e) { if ($pdo->inTransaction()) { $pdo->rollBack(); } throw $e; }
                $rows=PanelData::rows($pdo,'SELECT * FROM invoices WHERE id = ?',[$id]);
            }
            return self::finalizePdf($pdo, $rows[0], $storage);
        } finally { $pdo->prepare('SELECT RELEASE_LOCK(?)')->execute([$lock]); }
    }

    public static function issuePurchase(PDO $pdo, string $jobId, InvoiceStorage $storage): array
    {
        $lock = 'purchase-invoice:' . $jobId;
        $stmt = $pdo->prepare('SELECT GET_LOCK(?, 0)');
        $stmt->execute([$lock]);
        if ((string) $stmt->fetchColumn() !== '1') {
            throw new ApiException(409, 'invoice_busy', 'Purchase document generation is already running.');
        }
        try {
            $invoice = PanelData::rows($pdo, 'SELECT * FROM invoices WHERE purchase_job_id = ?', [$jobId])[0] ?? null;
            if ($invoice === null) {
                $job = PanelData::rows($pdo, "SELECT reseller_id, purchase_billing_nonce, purchase_billing_cipher
                    FROM epp_jobs WHERE id = ? AND status = 'succeeded' AND billing_cycle = 'purchase'
                    AND purchase_billing_cipher IS NOT NULL", [$jobId])[0] ?? null;
                $charges = self::charges($pdo, 'l.job_id = ?', [$jobId]);
                if ($job === null || $charges === []) {
                    throw new ApiException(422, 'purchase_not_billable', 'The purchase has no settled charge or captured billing details.');
                }
                $billing = json_decode(Crypto::decrypt($job['purchase_billing_nonce'], $job['purchase_billing_cipher'],
                    'purchase-billing:' . $jobId), true, 32, JSON_THROW_ON_ERROR);
                $date = substr($charges[0]['created_at'], 0, 10);
                $end = (new DateTimeImmutable($date))->modify('+1 day')->format('Y-m-d');
                $snapshot = self::snapshot($billing['buyer'], $billing['seller'], $charges, $date, $end);
                $snapshot['purchase_job_id'] = $jobId;
                $snapshot['document_type'] = $billing['document_type'];
                $pdo->beginTransaction();
                try {
                    $id = self::storeSnapshot($pdo, $job['reseller_id'], $snapshot, $date, $end);
                    $pdo->commit();
                } catch (\Throwable $e) {
                    if ($pdo->inTransaction()) {
                        $pdo->rollBack();
                    }
                    throw $e;
                }
                Audit::record($pdo, null, 'invoice.created', 'invoice', $id, null, ['job_id' => $jobId]);
                $invoice = PanelData::rows($pdo, 'SELECT * FROM invoices WHERE id = ?', [$id])[0];
            }
            return self::finalizePdf($pdo, $invoice, $storage);
        } finally {
            $pdo->prepare('SELECT RELEASE_LOCK(?)')->execute([$lock]);
        }
    }

    private static function charges(PDO $pdo, string $where, array $params): array
    {
        $charges = PanelData::rows($pdo, "SELECT l.*, j.request_nonce, j.request_cipher, j.id AS epp_id, j.command, r.name AS registry_name
            FROM ledger_entries l LEFT JOIN epp_jobs j ON j.id = l.job_id LEFT JOIN registries r ON r.id = j.registry_id
            WHERE l.kind = 'charge' AND {$where} ORDER BY l.created_at, l.id", $params);
        foreach ($charges as &$charge) {
            if ($charge['epp_id'] !== null) {
                $request = Ownership::params(['id' => $charge['epp_id'], 'request_nonce' => $charge['request_nonce'],
                    'request_cipher' => $charge['request_cipher']]);
                $charge['description'] = $charge['registry_name'] . ' / ' . $charge['command']
                    . (isset($request['domainname']) ? ' / ' . $request['domainname'] : '');
            }
        }
        unset($charge);
        return $charges;
    }

    private static function storeSnapshot(PDO $pdo, string $owner, array $snapshot, string $start, string $end): string
    {
        $series = Config::get('INVOICE_NUMBER_PREFIX', 'INV') . '-' . gmdate('Y');
        if (preg_match('/^[A-Z0-9-]{1,32}$/D', $series) !== 1) {
            throw new \RuntimeException('Invalid invoice number prefix.');
        }
        $pdo->prepare('INSERT IGNORE INTO invoice_sequences (series) VALUES (?)')->execute([$series]);
        $seq = PanelData::rows($pdo, 'SELECT next_number FROM invoice_sequences WHERE series = ? FOR UPDATE', [$series])[0]['next_number'];
        $pdo->prepare('UPDATE invoice_sequences SET next_number = next_number + 1 WHERE series = ?')->execute([$series]);
        $id = Util::uuid();
        $snapshot['number'] = $series . '-' . str_pad($seq, 6, '0', STR_PAD_LEFT);
        $snapshot['issued_at'] = gmdate('Y-m-d');
        [$nonce, $cipher] = Crypto::encrypt(Util::json($snapshot), 'invoice-snapshot:' . $id);
        $pdo->prepare('INSERT INTO invoices
            (id, reseller_id, invoice_number, period_start, period_end, issued_at, currency, total, snapshot_nonce, snapshot_cipher,
                purchase_job_id, document_type, monthly_period) VALUES (?, ?, ?, ?, ?, UTC_TIMESTAMP(6), ?, ?, ?, ?, ?, ?, ?)')
            ->execute([$id, $owner, $snapshot['number'], $start, $end, $snapshot['currency'], $snapshot['total'], $nonce, $cipher,
                $snapshot['purchase_job_id'] ?? null, $snapshot['document_type'] ?? 'invoice', isset($snapshot['purchase_job_id']) ? null : $start]);
        return $id;
    }

    private static function finalizePdf(PDO $pdo, array $invoice, InvoiceStorage $storage): array
    {
        if ($invoice['status'] === 'prepared') {
            $pdf = InvoiceDocument::pdf(self::decode($invoice));
            $storage->write($invoice['id'], $pdf);
            $pdo->prepare("UPDATE invoices SET pdf_hash = ?, status = 'issued' WHERE id = ? AND status = 'prepared'")
                ->execute([hash('sha256', $pdf), $invoice['id']]);
            return PanelData::rows($pdo, 'SELECT * FROM invoices WHERE id = ?', [$invoice['id']])[0];
        }
        return $invoice;
    }

    public static function decode(array $invoice): array
    {
        return json_decode(Crypto::decrypt($invoice['snapshot_nonce'],$invoice['snapshot_cipher'],'invoice-snapshot:'.$invoice['id']),true,128,JSON_THROW_ON_ERROR);
    }
    public static function get(PDO $pdo, array $actor, string $id): array
    {
        $sql='SELECT i.*,u.username FROM invoices i JOIN resellers u ON u.id=i.reseller_id WHERE i.id = ?'; $args=[$id];
        if ((int)$actor['role']!==0) { $sql.=' AND i.reseller_id = ?'; $args[]=$actor['id']; }
        $row=PanelData::rows($pdo,$sql,$args)[0] ?? null;
        if ($row===null) { throw new ApiException(404,'invoice_not_found','Invoice was not found.'); }
        return $row;
    }
    public static function listing(PDO $pdo, array $actor, int $page): array
    {
        $where=(int)$actor['role']===0 ? '' : ' WHERE i.reseller_id = ?';
        $rows=PanelData::rows($pdo,'SELECT i.id,i.invoice_number,i.period_start,i.issued_at,i.currency,i.total,i.status,i.email_status,i.purchase_job_id,i.document_type,u.username
            FROM invoices i JOIN resellers u ON u.id=i.reseller_id'.$where.' ORDER BY i.issued_at DESC,i.invoice_number DESC LIMIT 51 OFFSET '.(($page-1)*50), $where==='' ? [] : [$actor['id']]);
        $next=count($rows)>50; if($next){array_pop($rows);} return ['rows'=>$rows,'next'=>$next];
    }
}
