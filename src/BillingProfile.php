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

final class BillingProfile
{
    public const COLUMNS = [
        'company_number' => "VARCHAR(64) NOT NULL DEFAULT ''",
        'vat_number' => "VARCHAR(32) NOT NULL DEFAULT ''",
        'billing_email' => "VARCHAR(254) NOT NULL DEFAULT ''",
        'billing_city' => "VARCHAR(128) NOT NULL DEFAULT ''",
        'billing_postcode' => "VARCHAR(32) NOT NULL DEFAULT ''",
        'invoice_tax_mode' => "VARCHAR(24) NOT NULL DEFAULT 'unconfigured'",
        'invoice_vat_rate' => "DECIMAL(5,2) NOT NULL DEFAULT 0.00",
        'invoice_tax_note' => "VARCHAR(1000) NOT NULL DEFAULT ''",
    ];
    public const LIMITS = ['company_number'=>64, 'vat_number'=>32, 'billing_email'=>254, 'billing_city'=>128,
        'billing_postcode'=>32, 'invoice_tax_mode'=>24, 'invoice_vat_rate'=>6, 'invoice_tax_note'=>1000,
        'billing_type'=>10, 'registrant_state'=>128];
    public const CUSTOMER_FIELDS = ['company','company_number','vat_number','billing_email','address','billing_city','billing_postcode','country_code'];

    private const INDIVIDUAL_FIELDS = ['display_name', 'billing_email', 'address', 'billing_city', 'billing_postcode', 'country_code'];

    private static function validateDetails(array $profile, bool $individual): void
    {
        $required = $individual
            ? ['display_name', 'address', 'billing_city', 'country_code', 'billing_email']
            : ['company', 'company_number', 'address', 'billing_city', 'billing_postcode', 'country_code', 'billing_email'];
        foreach ($required as $field) {
            if (!is_string($profile[$field] ?? null) || trim($profile[$field]) === '') {
                throw new ApiException(422, 'billing_incomplete', 'Complete your billing details in the account settings.');
            }
        }
        if (!filter_var($profile['billing_email'], FILTER_VALIDATE_EMAIL) || preg_match('/^[A-Z]{2}$/D', $profile['country_code']) !== 1) {
            throw new ApiException(422, 'billing_incomplete', 'Enter a billing email and two-letter country code.');
        }
    }

    public static function validate(array $profile): void
    {
        $individual = ($profile['billing_type'] ?? 'company') === 'individual';
        self::validateDetails($profile, $individual);
        if (preg_match('/^(?:[0-9]|[1-9][0-9])(?:\.[0-9]{1,2})?$/D', (string)($profile['invoice_vat_rate'] ?? '')) !== 1) {
            throw new ApiException(422, 'billing_tax_invalid', 'Configure a valid VAT percentage.');
        }
        $mode = $profile['invoice_tax_mode'] ?? 'unconfigured';
        $modes = $individual ? ['standard', 'zero'] : ['standard', 'reverse_charge', 'exempt'];
        if (!in_array($mode, $modes, true)) {
            throw new ApiException(422, 'billing_tax_unconfigured', 'An administrator must configure the invoice VAT treatment.');
        }
        if ($mode === 'standard' && (float)$profile['invoice_vat_rate'] === 0.0 && trim((string)($profile['invoice_tax_note'] ?? '')) === '') {
            throw new ApiException(422, 'billing_tax_invalid', 'A zero VAT rate requires a tax basis note.');
        }
        if ($mode === 'reverse_charge' && empty($profile['vat_number'])) {
            throw new ApiException(422, 'billing_vat_required', 'Reverse charge requires the customer VAT number.');
        }
        if ($mode !== 'standard' && (trim((string) ($profile['invoice_tax_note'] ?? '')) === '' || (float) ($profile['invoice_vat_rate'] ?? 0) !== 0.0)) {
            throw new ApiException(422, 'billing_tax_invalid', 'This VAT treatment requires a tax basis note and a zero rate.');
        }
    }

    public static function party(array $profile): array
    {
        if (($profile['billing_type'] ?? 'company') === 'individual') {
            return ['billing_type' => 'individual'] + array_intersect_key($profile, array_flip(self::INDIVIDUAL_FIELDS));
        }
        return array_intersect_key($profile, array_flip(self::CUSTOMER_FIELDS));
    }

    public static function saveCustomer(PDO $pdo, string $owner, array $input, bool $allowIndividuals = false): void
    {
        $type = $allowIndividuals ? ($input['billing_type'] ?? 'company') : 'company';
        if (!in_array($type, ['company', 'individual'], true)) {
            throw new ApiException(422, 'invalid_billing', 'Choose individual or company billing.');
        }
        $individual = $type === 'individual';
        $changes = ['billing_type' => $type];
        foreach ($individual ? self::INDIVIDUAL_FIELDS : self::CUSTOMER_FIELDS as $field) {
            $value = $input[$field] ?? ($individual && $field === 'billing_postcode' ? '' : null);
            if (!is_string($value)) {
                throw new ApiException(422, 'invalid_billing', 'Complete the billing form.');
            }
            $changes[$field] = trim($value);
        }
        $changes['country_code'] = strtoupper($changes['country_code']);
        if ($allowIndividuals) {
            foreach (['phone', 'registrant_state'] as $field) {
                if (array_key_exists($field, $input)) {
                    if (!is_string($input[$field])) {
                        throw new ApiException(422, 'invalid_billing', 'Enter the account contact details as text.');
                    }
                    $changes[$field] = trim($input[$field]);
                }
            }
            if (!empty($changes['phone'])
                && preg_match('/^\+(?:[0-9]{1,3}\.[0-9]+|[1-9][0-9]{1,14})$/D', $changes['phone']) !== 1) {
                throw new ApiException(422, 'invalid_billing', 'Enter a phone number with its international calling code.');
            }
        }
        self::validateDetails($changes, $individual);
        Admin::updateAccount($pdo, $owner, $changes);
    }
}
