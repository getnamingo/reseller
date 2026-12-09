<?php

/*
 * Adapted from Namingo Registrar's FOSSBilling Contact module.
 * Copyright (c) 2023-2026 Taras Kondratyuk
 * Copyright (c) 2025-2026 Namingo contributors
 * Copyright (c) 2026 Terbora Ltd.
 * SPDX-License-Identifier: Apache-2.0
 * Modified for ONE's registration feed, SMTP and request limits.
 */

declare(strict_types=1);

namespace Namingo\ResellerApi;

use Closure;
use PDO;
use RuntimeException;
use Throwable;

final class RegistrantContact
{
    public static function available(): bool
    {
        return Config::get('PLATFORM_MODE') === 'registrar' && PanelAccounts::emailAvailable();
    }

    public static function domain(mixed $input): string
    {
        if (!is_string($input) || strlen($input) > 1024 || preg_match('/[\x00-\x1f\x7f]/', $input)) {
            throw new ApiException(422, 'invalid_domain', 'Enter a valid domain name.');
        }
        $domain = Storefront::domain(trim($input));
        if (str_ends_with($domain, '.')) {
            $domain = substr($domain, 0, -1);
        }
        if (strlen($domain) > 253 || !str_contains($domain, '.') || !filter_var($domain, FILTER_VALIDATE_DOMAIN, FILTER_FLAG_HOSTNAME)
            || filter_var($domain, FILTER_VALIDATE_IP)) {
            throw new ApiException(422, 'invalid_domain', 'Enter a valid domain name.');
        }
        return $domain;
    }

    /** Resolve the exact current registration; never select an arbitrary duplicate or fallback email. */
    private static function recipient(PDO $pdo, string $domain): string
    {
        $rows = PanelData::rows($pdo, "SELECT g.enabled, t.escrow_required, o.job_id,
                f.registrar_expires_at, f.registrant_email, c.job_id AS contact_job_id
            FROM registries g STRAIGHT_JOIN object_ownership o
                ON o.registry_id = g.id AND o.object_type = 'domain' AND o.object_name = ?
            LEFT JOIN registry_tlds t ON t.registry_id = o.registry_id
                AND t.tld = SUBSTRING_INDEX(o.object_name, '.', -1)
            LEFT JOIN one_registration_feed f ON f.registry_id = o.registry_id
                AND f.domain_name = o.object_name AND f.reseller_id = o.reseller_id
            LEFT JOIN one_registration_snapshots s ON s.automation_id = f.automation_id
            LEFT JOIN object_ownership c ON c.registry_id = o.registry_id
                AND c.object_type = 'contact' AND c.object_name = s.contact_id
            WHERE o.active = 1 AND o.domain_state = 'active' LIMIT 2", [$domain]);
        $row = $rows[0] ?? [];
        $email = trim((string)($row['registrant_email'] ?? ''));
        if (count($rows) !== 1 || !(bool)$row['enabled'] || !(bool)$row['escrow_required']
            || $row['job_id'] !== null || $row['contact_job_id'] !== null || $row['registrar_expires_at'] === null
            || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
            throw new ApiException(404, 'contact_unavailable', 'Contact relay is unavailable for this domain. Check the domain name or try again later.');
        }
        return $email;
    }

    /** Use the registrar's own envelope/From address; the visitor supplies only a Reply-To and message. */
    public static function send(PDO $pdo, array $input, string $ip, ?Closure $send = null): string
    {
        if (!self::available()) {
            throw new ApiException(404, 'not_found', 'Page was not found.');
        }
        $domain = self::domain($input['domain'] ?? null);
        $name = self::text($input['name'] ?? null, 100, false);
        $message = self::text($input['message'] ?? null, 4000, true);
        $email = $input['email'] ?? null;
        if (!is_string($email) || strlen($email) > 254 || preg_match('/[\x00-\x1f\x7f]/', $email)
            || !filter_var(trim($email), FILTER_VALIDATE_EMAIL)) {
            throw new ApiException(422, 'invalid_contact_email', 'Enter a valid reply email address.');
        }
        $email = trim($email);

        PanelAccounts::limitRequest($pdo, 'registrant-contact-ip', $ip, 5);
        PanelAccounts::limitRequest($pdo, 'registrant-contact-sender', strtolower($email), 5);
        PanelAccounts::limitRequest($pdo, 'registrant-contact-domain', $domain, 5);
        PanelAccounts::limitRequest($pdo, 'registrant-contact-global', 'all', 100);

        $recipient = self::recipient($pdo, $domain);
        try {
            $mail = Smtp::create();
            $mail->Timeout = 10;
            $mail->setFrom(Config::required('PANEL_MAIL_FROM'), 'Namingo · ' . PanelLabels::messages()['panel']);
            $mail->addAddress($recipient);
            $mail->addReplyTo($email);
            $mail->Subject = 'Contact Domain Registrant: ' . $domain;
            $mail->Body = "A visitor used the public registrar contact form for {$domain}.\n"
                . "Sender (not verified): {$name} <{$email}>\n\n{$message}\n\n"
                . "The sender has not been given your contact details. Reply only if you wish to disclose your email address.";
            if (!($send === null ? $mail->send() : $send($mail))) {
                throw new RuntimeException('Email delivery failed.');
            }
        } catch (Throwable $e) {
            // SMTP diagnostics can contain the private recipient. Do not expose or log them.
            error_log('registrant_contact.delivery_failed type=' . get_class($e));
            throw new ApiException(503, 'contact_delivery_failed', 'The message could not be forwarded. Please try again later.');
        }
        return $domain;
    }

    private static function text(mixed $value, int $max, bool $multiline): string
    {
        $invalid = $multiline ? '/[\x00-\x08\x0b\x0c\x0e-\x1f\x7f]/' : '/[\x00-\x1f\x7f]/';
        if (!is_string($value) || strlen($value) > 4 * $max || !mb_check_encoding($value, 'UTF-8')
            || preg_match($invalid, $value) || trim($value) === '' || mb_strlen(trim($value), 'UTF-8') > $max) {
            throw new ApiException(422, 'invalid_contact_text', 'Enter a valid name and message (up to 100 and 4000 characters).');
        }
        return trim($value);
    }
}
