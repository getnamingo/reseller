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

final class PanelLabels
{
    public static function messages(): array
    {
        $reseller = [
            'panel' => 'Reseller panel',
            'administration' => 'Registrar administration',
            'account' => 'Reseller account',
            'accounts' => 'Resellers',
            'account_role' => 'Reseller',
            'account_uuid' => 'Reseller UUID',
            'add_account' => 'Add reseller',
            'manage_account' => 'Manage reseller',
            'back_to_accounts' => 'Back to resellers',
            'prices' => 'Wholesale prices',
            'account_access' => 'Reseller access',
            'account_with_access' => 'Reseller with registry access',
            'choose_account' => 'Choose a reseller',
            'registry_access_required' => 'Grant registry access to a reseller before permitting a TLD.',
            'price_scope_help' => 'Choose a suggestion, or paste any reseller UUID. Suggestions show up to 500 accounts; use global for default prices.',
            'gaining_account' => 'Gaining reseller',
        ];

        return Config::get('PLATFORM_MODE') === 'registrar' ? [
            'panel' => 'Customer panel',
            'account' => 'My account',
            'accounts' => 'Customers',
            'account_role' => 'Customer',
            'account_uuid' => 'Customer UUID',
            'add_account' => 'Add customer',
            'manage_account' => 'Manage customer',
            'back_to_accounts' => 'Back to customers',
            'prices' => 'Domain prices',
            'account_access' => 'Customer access',
            'account_with_access' => 'Customer with registry access',
            'choose_account' => 'Choose a customer',
            'registry_access_required' => 'Grant registry access to a customer before permitting a TLD.',
            'price_scope_help' => 'Choose a suggestion, or paste any customer UUID. Suggestions show up to 500 accounts; use global for default prices.',
            'gaining_account' => 'Gaining customer',
        ] + $reseller : $reseller;
    }
}
