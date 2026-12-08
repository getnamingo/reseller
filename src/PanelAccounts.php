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

use Closure;
use PDO;
use PDOException;
use RuntimeException;
use Throwable;

final class PanelAccounts
{
    public function __construct(private readonly PDO $pdo, private readonly ?Closure $send = null)
    {
    }

    public static function emailAvailable(): bool
    {
        return filter_var(Config::get('PANEL_MAIL_FROM', ''), FILTER_VALIDATE_EMAIL) !== false
            && Config::get('SMTP_HOST') !== null;
    }

    public function requestRegistration(array $input, string $ip): void
    {
        $this->limit('signup-ip', $ip);
        $email = self::email($input['email'] ?? null);
        $this->limit('signup-email', strtolower($email), 3);
        $this->issue('verify-email', $email);
    }

    public function requestReset(array $input, string $ip): void
    {
        $this->limit('reset-ip', $ip);
        $email = self::email($input['email'] ?? null);
        $this->limit('reset-email', strtolower($email), 3);
        $username = self::username($input['username'] ?? null);
        $stmt = $this->pdo->prepare("SELECT r.id, r.password_hash, s.recovery_email
            FROM resellers r JOIN panel_account_security s ON s.reseller_id = r.id
            WHERE r.username = ? AND s.recovery_email = ? AND r.status = 'active'");
        $stmt->execute([$username, $email]);
        if ($account = $stmt->fetch()) {
            try {
                $this->issue('reset-password', $account['recovery_email'], $account);
            } catch (Throwable) {
                // The response stays the same in case of an SMTP error or an unknown account.
                error_log('panel.password_reset_delivery_failed');
            }
        }
    }

    public function requestRecoveryEmail(string $id, array $input, string $ip): void
    {
        $this->limit('recovery-settings-ip', $ip);
        $email = self::email($input['email'] ?? null);
        $account = $this->account($id);
        $password = $input['current_password'] ?? null;
        if (!is_string($password) || strlen($password) > 1024 || !password_verify($password, $account['password_hash'])) {
            throw new ApiException(422, 'invalid_password', 'Enter your current password.');
        }
        $this->limit('recovery-settings-email', strtolower($email), 3);
        $this->issue('confirm-recovery-email', $email, $account);
    }

    public function recoveryEmail(string $id): ?string
    {
        return $this->account($id)['recovery_email'];
    }

    public function inspectLink(string $purpose, mixed $token): string
    {
        return $this->findLink($purpose, $token)['email'];
    }

    public function complete(string $purpose, mixed $token, array $input, string $ip, array $policyHashes): string
    {
        $this->limit('account-link-ip:' . $purpose, $ip);
        $this->pdo->beginTransaction();
        try {
            $link = $this->findLink($purpose, $token, true);
            if ($purpose === 'verify-email') {
                $id = $this->register($link['email'], $input, $policyHashes);
            } else {
                $id = $link['reseller_id'];
                $account = $this->account($id, true);
                if (!hash_equals($link['account_guard'], self::guard($account))) {
                    throw self::invalidLink();
                }
                if ($purpose === 'reset-password') {
                    if (!Auth::replacePassword($this->pdo, $id, self::password($input))) {
                        throw self::invalidLink();
                    }
                } else {
                    $this->pdo->prepare('INSERT INTO panel_account_security (reseller_id, recovery_email) VALUES (?, ?)
                        ON DUPLICATE KEY UPDATE recovery_email = VALUES(recovery_email)')->execute([$id, $link['email']]);
                }
            }
            $this->pdo->prepare('DELETE FROM panel_account_links WHERE token_hash = ?')->execute([$link['token_hash']]);
            $this->pdo->commit();
        } catch (Throwable $e) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $e;
        }
        Audit::record($this->pdo, $id, match ($purpose) {
            'verify-email' => 'panel.account_registered',
            'reset-password' => 'panel.password_reset',
            'confirm-recovery-email' => 'panel.recovery_email_verified',
        }, 'reseller', $id, $ip);
        return $id;
    }

    private function register(string $email, array $input, array $policyHashes): string
    {
        [$terms, $privacy] = $policyHashes;
        if (($input['accepted_terms'] ?? null) !== '1' || ($input['accepted_privacy'] ?? null) !== '1'
            || ($input['policy_revision'] ?? null) !== bin2hex($terms . $privacy)) {
            throw new ApiException(422, 'policy_acceptance_required', 'Review and accept the current terms and privacy policy.');
        }
        $username = self::username($input['username'] ?? null);
        $currency = strtoupper(Config::get('PANEL_REGISTRATION_CURRENCY', 'EUR'));
        if (preg_match('/^[A-Z]{3}$/D', $currency) !== 1) {
            throw new RuntimeException('PANEL_REGISTRATION_CURRENCY must be a three-letter code.');
        }
        try {
            $billingType = Config::get('PLATFORM_MODE') === 'registrar' ? 'individual' : 'company';
            $id = Auth::createAccount($this->pdo, $username, self::password($input), $currency, $email, $billingType);
        } catch (PDOException $e) {
            if ((int) ($e->errorInfo[1] ?? 0) === 1062) {
                throw new ApiException(409, 'username_taken', 'That username is unavailable. Choose another.');
            }
            throw $e;
        }
        $this->pdo->prepare('INSERT INTO panel_account_security
            (reseller_id, recovery_email, terms_sha256, privacy_sha256, accepted_at) VALUES (?, ?, ?, ?, UTC_TIMESTAMP(6))')
            ->execute([$id, $email, $terms, $privacy]);
        if (Config::get('PLATFORM_MODE') === 'registrar' || Config::bool('PANEL_RESELLER_AUTO_ASSIGN')) {
            $this->pdo->prepare('INSERT INTO reseller_registries (reseller_id, registry_id)
                SELECT ?, r.id FROM registries r WHERE r.enabled = 1 AND r.signup_public = 1
                AND EXISTS (SELECT 1 FROM registry_tlds t WHERE t.registry_id = r.id AND t.enabled = 1 AND t.signup_public = 1)')
                ->execute([$id]);
            $this->pdo->prepare('INSERT INTO reseller_tlds (reseller_id, registry_id, tld)
                SELECT a.reseller_id, t.registry_id, t.tld FROM reseller_registries a
                JOIN registry_tlds t ON t.registry_id = a.registry_id
                WHERE a.reseller_id = ? AND t.enabled = 1 AND t.signup_public = 1')
                ->execute([$id]);
        }
        return $id;
    }

    private function account(string $id, bool $lock = false): array
    {
        $stmt = $this->pdo->prepare("SELECT r.id, r.password_hash, s.recovery_email
            FROM resellers r LEFT JOIN panel_account_security s ON s.reseller_id = r.id
            WHERE r.id = ? AND r.status = 'active'" . ($lock ? ' FOR UPDATE' : ''));
        $stmt->execute([$id]);
        return $stmt->fetch() ?: throw self::invalidLink();
    }

    private static function guard(array $account): string
    {
        return hash('sha256', $account['password_hash'] . "\0" . $account['recovery_email'], true);
    }

    private function issue(string $purpose, string $email, ?array $account = null): void
    {
        [$subject, $instruction, $minutes] = match ($purpose) {
            'verify-email' => ['Verify your email', 'Set up your account using the link below.', 1440],
            'reset-password' => ['Reset your password', 'Choose a new password using the link below.', 30],
            'confirm-recovery-email' => ['Confirm your recovery email', 'Confirm this address for password recovery using the link below.', 30],
        };
        $token = Util::token();
        $hash = hash('sha256', $token, true);
        $link = rtrim(Config::required('PANEL_ORIGIN'), '/') . '/' . $purpose . '?token=' . $token;
        $mail = Smtp::create();
        $mail->Timeout = 10;
        $mail->setFrom(Config::required('PANEL_MAIL_FROM'), 'Namingo · ' . PanelLabels::messages()['panel']);
        $mail->addAddress($email);
        $mail->Subject = $subject;
        $mail->Body = $instruction . "\n\n" . $link . "\n\nThis link expires in "
            . ($minutes === 1440 ? '24 hours.' : '30 minutes.') . ' If you did not request it, you can ignore this email.';
        $this->pdo->prepare('INSERT INTO panel_account_links (token_hash, purpose, reseller_id, email, account_guard, expires_at)
            VALUES (?, ?, ?, ?, ?, TIMESTAMPADD(MINUTE, ?, UTC_TIMESTAMP(6)))')
            ->execute([$hash, $purpose, $account['id'] ?? null, $email, $account === null ? null : self::guard($account), $minutes]);
        try {
            if (!($this->send === null ? $mail->send() : ($this->send)($mail))) {
                throw new RuntimeException('Email delivery failed.');
            }
        } catch (Throwable $e) {
            $this->pdo->prepare('DELETE FROM panel_account_links WHERE token_hash = ?')->execute([$hash]);
            throw $e;
        }
    }

    private function findLink(string $purpose, mixed $token, bool $lock = false): array
    {
        if (!is_string($token) || preg_match('/^[A-Za-z0-9_-]{43}$/D', $token) !== 1) {
            throw self::invalidLink();
        }
        $stmt = $this->pdo->prepare('SELECT token_hash, reseller_id, email, account_guard FROM panel_account_links
            WHERE token_hash = ? AND purpose = ? AND expires_at > UTC_TIMESTAMP(6)' . ($lock ? ' FOR UPDATE' : ''));
        $stmt->execute([hash('sha256', $token, true), $purpose]);
        return $stmt->fetch() ?: throw self::invalidLink();
    }

    private static function invalidLink(): ApiException
    {
        return new ApiException(400, 'invalid_account_link', 'This link is invalid or has expired. Request a new one.');
    }

    private static function email(mixed $email): string
    {
        if (!is_string($email) || strlen($email) > 254 || filter_var(trim($email), FILTER_VALIDATE_EMAIL) === false) {
            throw new ApiException(422, 'invalid_email', 'Enter a valid email address.');
        }
        return trim($email);
    }

    private static function username(mixed $username): string
    {
        $username = is_string($username) ? trim($username) : '';
        if (preg_match('/^[A-Za-z0-9][A-Za-z0-9._-]{2,63}$/D', $username) !== 1) {
            throw new ApiException(422, 'invalid_username', 'Use a 3–64 character username with letters, numbers, dots, underscores or hyphens.');
        }
        return $username;
    }

    private static function password(array $input): string
    {
        return Auth::hashPassword($input['password'] ?? null, $input['password_confirm'] ?? null);
    }

    private function limit(string $scope, string $value, ?int $limit = null): void
    {
        self::limitRequest($this->pdo, $scope, $value, $limit ?? max(1, Config::int('PANEL_AUTH_LIMIT_PER_HOUR', 8)));
    }

    public static function limitRequest(PDO $pdo, string $scope, string $value, int $limit): void
    {
        $bucket = Crypto::hmac('panel-auth:' . $scope . ':' . $value);
        $pdo->prepare('INSERT INTO panel_auth_limits (bucket_hash) VALUES (?)
            ON DUPLICATE KEY UPDATE
                attempts = IF(window_started <= UTC_TIMESTAMP(6) - INTERVAL 1 HOUR, 1, LEAST(attempts + 1, 1000000)),
                window_started = IF(window_started <= UTC_TIMESTAMP(6) - INTERVAL 1 HOUR, UTC_TIMESTAMP(6), window_started)')
            ->execute([$bucket]);
        $stmt = $pdo->prepare('SELECT attempts FROM panel_auth_limits WHERE bucket_hash = ?');
        $stmt->execute([$bucket]);
        if ((int) $stmt->fetchColumn() > $limit) {
            throw new ApiException(429, 'rate_limited', 'Too many requests. Try again later.');
        }
    }
}
