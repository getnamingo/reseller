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
            'administration' => 'Administration',
            'jobs' => 'Jobs',
            'job_history' => 'Job history',
            'admin_jobs' => 'Manage jobs',
            'latest_jobs' => 'Latest API jobs',
            'job_details' => 'Job details',
            'admin_job_details' => 'Investigate job',
            'job_uuid' => 'Job UUID',
            'all_jobs' => 'All jobs',
            'no_jobs' => 'No jobs match these filters.',
            'job_response' => 'Response details',
            'check_response' => 'Registry response details',
            'contact_names' => 'Contacts',
            'contact_name' => 'Contact ID',
            'current_contact' => 'Current contact ID',
            'new_contact' => 'New contact ID',
            'registry_contacts' => 'Registries / contact IDs',
            'registration_contacts_hint' => 'Use contact IDs belonging to this account in the target registry.',
            'registry_contact_name' => 'Registry contact ID',
            'domain_advanced_settings' => 'Additional registry parameters',
            'contact_advanced_settings' => 'Registry-specific fields',
            'wallet' => 'Wallet',
            'wallet_title' => 'Wallet and ledger',
            'wallet_payment' => 'Wallet payment',
            'wallet_add_funds' => 'Add funds to wallet',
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
            'jobs' => 'Activity',
            'job_history' => 'Activity',
            'admin_jobs' => 'Activity',
            'latest_jobs' => 'Recent activity',
            'job_details' => 'Operation details',
            'admin_job_details' => 'Operation details',
            'job_uuid' => 'Operation UUID',
            'all_jobs' => 'All activity',
            'no_jobs' => 'No activity matches these filters.',
            'job_response' => 'Operation results',
            'check_response' => 'Operation results',
            'contact_names' => 'Contact names',
            'contact_name' => 'Contact name',
            'current_contact' => 'Current contact name',
            'new_contact' => 'New contact name',
            'registry_contacts' => 'Registries / contact names',
            'registration_contacts_hint' => 'Use the contact names shown under Contacts for the target registry.',
            'registry_contact_name' => 'Contact name',
            'domain_advanced_settings' => 'Advanced settings',
            'contact_advanced_settings' => 'Advanced settings',
            'wallet' => 'Balance and payments',
            'wallet_title' => 'Balance and payments',
            'wallet_payment' => 'Payment details',
            'wallet_add_funds' => 'Add funds',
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
