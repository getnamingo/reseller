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
use RobThree\Auth\Providers\Qr\BaconQrCodeProvider;
use RobThree\Auth\TwoFactorAuth;
use Throwable;

final class PanelSecurity
{
    private const PROOF_TTL = 300;
    private const API_CREDENTIAL_DAYS = [30, 90, 365];

    public function __construct(private readonly PDO $pdo)
    {
    }

    public static function hasPasskeys(PDO $pdo, string $owner): bool
    {
        return PanelData::rows($pdo, 'SELECT id FROM panel_passkeys WHERE reseller_id = ? LIMIT 1', [$owner]) !== [];
    }

    public static function hasTotp(PDO $pdo, string $owner): bool
    {
        return PanelData::rows($pdo, 'SELECT reseller_id FROM panel_totp WHERE reseller_id = ?', [$owner]) !== [];
    }

    /** Call under the account lock shared by password login and factor changes. */
    public static function verifyPasswordFactor(PDO $pdo, string $owner, #[\SensitiveParameter] mixed $code): bool
    {
        $row = PanelData::rows($pdo, 'SELECT secret_nonce, secret_cipher, last_step FROM panel_totp WHERE reseller_id = ?', [$owner])[0] ?? null;
        if ($row === null) {
            return true;
        }
        if ($code === null || $code === '') {
            throw new ApiException(401, 'totp_required', 'Enter the code from your authenticator app along with your password.');
        }
        $secret = Crypto::decrypt($row['secret_nonce'], $row['secret_cipher'], 'panel-totp:' . $owner);
        $step = self::totpStep($secret, $code);
        if ($step <= (int) $row['last_step']) {
            return false;
        }
        $pdo->prepare('UPDATE panel_totp SET last_step = ? WHERE reseller_id = ?')->execute([$step, $owner]);
        return true;
    }

    private static function totp(): TwoFactorAuth
    {
        // Render the QR code locally. The shared secret never goes to a QR service.
        return new TwoFactorAuth(new BaconQrCodeProvider(format: 'svg'), 'Namingo');
    }

    private static function totpStep(#[\SensitiveParameter] string $secret, #[\SensitiveParameter] mixed $code): int
    {
        return is_string($code) && preg_match('/^[0-9]{6}$/D', $code) === 1
            && self::totp()->verifyCode($secret, $code, timeslice: $step) ? $step : 0;
    }

    public static function recentlyConfirmed(): bool
    {
        return ($_SESSION['identity_confirmed_at'] ?? 0) >= time() - self::PROOF_TTL;
    }

    public static function requireRecentProof(): void
    {
        if (!self::recentlyConfirmed()) {
            throw new ApiException(403, 'reauth_required', 'Confirm your identity before changing security settings or creating an API token.');
        }
    }

    public function settings(array $user): array
    {
        $owner = $user['id'];
        $data = [
            'totp_enabled' => self::hasTotp($this->pdo, $owner),
            'passkeys' => PanelData::rows($this->pdo, 'SELECT id, label, created_at, last_used_at FROM panel_passkeys
                WHERE reseller_id = ? ORDER BY created_at, id', [$owner]),
            'api_credentials' => PanelData::rows($this->pdo, 'SELECT id, api_label, api_scope, expires_at, last_used_at FROM auth_tokens
                WHERE reseller_id = ? AND api_scope IS NOT NULL AND revoked_at IS NULL AND expires_at > UTC_TIMESTAMP(6)
                ORDER BY created_at DESC, id DESC', [$owner]),
            'api_credential_days' => self::API_CREDENTIAL_DAYS,
            'recent' => self::recentlyConfirmed(),
        ];
        if ($data['recent']) {
            $data['api_credential_key'] = $_SESSION['api_credential_key'] ??= Util::token();
        }
        $secret = $data['recent'] && !$data['totp_enabled'] ? self::pendingTotp($owner) : null;
        if ($secret !== null) {
            $data['totp_secret'] = $secret;
            $data['totp_qr'] = self::totp()->getQRCodeImageAsDataUri($user['username'], $secret);
        }
        return $data;
    }

    public function startTotp(string $owner): void
    {
        self::requireRecentProof();
        if (self::hasTotp($this->pdo, $owner)) {
            throw new ApiException(409, 'totp_enabled', 'An authenticator app is already enabled.');
        }
        $_SESSION['totp_setup'] = ['owner' => $owner, 'secret' => self::totp()->createSecret(), 'expires' => time() + self::PROOF_TTL];
    }

    private static function pendingTotp(string $owner): ?string
    {
        $pending = $_SESSION['totp_setup'] ?? null;
        return ($pending['owner'] ?? null) === $owner && $pending['expires'] >= time() ? $pending['secret'] : null;
    }

    public function enableTotp(array $user, #[\SensitiveParameter] mixed $code, string $ip): void
    {
        Auth::limitLogin($this->pdo, 'totp-setup:' . $user['id']);
        $secret = self::pendingTotp($user['id']);
        if ($secret === null) {
            throw new ApiException(422, 'totp_setup_expired', 'Start authenticator setup again.');
        }
        $step = self::totpStep($secret, $code);
        if ($step === 0) {
            throw new ApiException(422, 'invalid_totp', 'Enter the current code from your authenticator app.');
        }
        $this->change($user, $ip, 'panel.totp_enabled', function (string $owner) use ($secret, $step): void {
            if (self::hasTotp($this->pdo, $owner)) {
                throw new ApiException(409, 'totp_enabled', 'An authenticator app is already enabled.');
            }
            [$nonce, $cipher] = Crypto::encrypt($secret, 'panel-totp:' . $owner);
            $this->pdo->prepare('INSERT INTO panel_totp (reseller_id, secret_nonce, secret_cipher, last_step) VALUES (?, ?, ?, ?)')
                ->execute([$owner, $nonce, $cipher, $step]);
        });
    }

    public function disableTotp(array $user, string $ip): void
    {
        $this->change($user, $ip, 'panel.totp_disabled', function (string $owner): void {
            $this->pdo->prepare('DELETE FROM panel_totp WHERE reseller_id = ?')->execute([$owner]);
        });
    }

    public function removePasskey(array $user, mixed $id, string $ip): void
    {
        if (!is_string($id) || !Util::isUuid($id)) {
            throw new ApiException(422, 'invalid_passkey', 'Choose a passkey to remove.');
        }
        $this->change($user, $ip, 'panel.passkey_removed', function (string $owner) use ($id): void {
            $stmt = $this->pdo->prepare('DELETE FROM panel_passkeys WHERE reseller_id = ? AND id = ?');
            $stmt->execute([$owner, $id]);
            if ($stmt->rowCount() !== 1) {
                throw new ApiException(404, 'passkey_not_found', 'Passkey was not found.');
            }
        });
    }

    public function createApiCredential(array $user, array $input, string $ip): array
    {
        self::requireRecentProof();
        $key = $input['credential_key'] ?? null;
        if (!is_string($key) || !hash_equals($_SESSION['api_credential_key'] ?? '', $key) || $key === '') {
            throw new ApiException(409, 'api_credential_form_expired', 'Reload Account security before creating a credential.');
        }
        $label = is_string($input['label'] ?? null) ? trim($input['label']) : '';
        $scope = $input['scope'] ?? null;
        $days = filter_var($input['days'] ?? null, FILTER_VALIDATE_INT);
        if ($label === '' || mb_strlen($label) > 80 || preg_match('/[\x00-\x1F\x7F]/', $label)
            || !in_array($scope, ['read', 'full'], true) || !in_array($days, self::API_CREDENTIAL_DAYS, true)) {
            throw new ApiException(422, 'invalid_api_credential', 'Enter a credential name and choose its access and expiry.');
        }

        $token = $this->transaction(function () use ($user, $ip, $label, $scope, $days): array {
            $this->lockAccount($user['id'], $user['token_id']);
            return Auth::issueToken($this->pdo, $user['id'], $ip, 'panel.api_credential_created',
                ['label' => $label, 'scope' => $scope, 'ttl' => $days * 86400]);
        });
        unset($_SESSION['api_credential_key']);
        return $token;
    }

    public function revokeApiCredential(array $user, mixed $id, string $ip): void
    {
        self::requireRecentProof();
        if (!is_string($id) || !Util::isUuid($id)) {
            throw new ApiException(422, 'invalid_api_credential', 'Choose an API credential to revoke.');
        }
        $this->transaction(function () use ($user, $id, $ip): void {
            $owner = $user['id'];
            $this->lockAccount($owner, $user['token_id']);
            if (PanelData::rows($this->pdo, 'SELECT id FROM auth_tokens WHERE id = ? AND reseller_id = ? AND api_scope IS NOT NULL', [$id, $owner]) === []) {
                throw new ApiException(404, 'api_credential_not_found', 'API credential was not found.');
            }
            $update = $this->pdo->prepare('UPDATE auth_tokens SET revoked_at = UTC_TIMESTAMP(6) WHERE id = ? AND revoked_at IS NULL');
            $update->execute([$id]);
            if ($update->rowCount() === 1) {
                Audit::record($this->pdo, $owner, 'panel.api_credential_revoked', 'token', $id, $ip);
            }
        });
    }

    public function change(array $user, string $ip, string $event, callable $action): void
    {
        self::requireRecentProof();
        $login = $this->transaction(function () use ($user, $ip, $event, $action): array {
            $owner = $user['id'];
            $this->lockAccount($owner, $user['token_id']);
            $action($owner);
            $this->pdo->prepare('UPDATE auth_tokens SET revoked_at = UTC_TIMESTAMP(6) WHERE reseller_id = ? AND api_scope IS NULL AND revoked_at IS NULL')
                ->execute([$owner]);
            Audit::record($this->pdo, $owner, $event, 'reseller', $owner, $ip);
            return Auth::issueToken($this->pdo, $owner, $ip, 'panel.session_rotated');
        });
        PanelSession::login($login);
    }

    public function lockAccount(string $owner, ?string $tokenId = null): void
    {
        $account = PanelData::rows($this->pdo, "SELECT id FROM resellers WHERE id = ? AND status = 'active' FOR UPDATE", [$owner]);
        if ($account === [] || ($tokenId !== null && PanelData::rows($this->pdo, 'SELECT id FROM auth_tokens WHERE id = ?
            AND reseller_id = ? AND api_scope IS NULL AND revoked_at IS NULL AND expires_at > UTC_TIMESTAMP(6) FOR UPDATE', [$tokenId, $owner]) === [])) {
            throw new ApiException(401, 'invalid_credentials', 'Sign in again to continue.');
        }
    }

    public function recoverAccount(string $owner, #[\SensitiveParameter] string $passwordHash): void
    {
        $this->transaction(function () use ($owner, $passwordHash): void {
            if (!Auth::replacePassword($this->pdo, $owner, $passwordHash)) {
                throw new \RuntimeException('Account not found.');
            }
            $this->pdo->prepare('DELETE FROM panel_totp WHERE reseller_id = ?')->execute([$owner]);
            $this->pdo->prepare('DELETE FROM panel_passkeys WHERE reseller_id = ?')->execute([$owner]);
            Audit::record($this->pdo, $owner, 'admin.authenticators_reset', 'reseller', $owner);
        });
    }

    public function transaction(callable $action): mixed
    {
        $this->pdo->beginTransaction();
        try {
            $result = $action();
            $this->pdo->commit();
            return $result;
        } catch (Throwable $e) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $e;
        }
    }
}
