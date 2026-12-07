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

use lbuchs\WebAuthn\WebAuthn;
use lbuchs\WebAuthn\WebAuthnException;
use PDO;
use PDOException;

final class PanelPasskeys
{
    private const TIMEOUT = 120;

    public function __construct(private readonly PDO $pdo, private readonly PanelSecurity $security)
    {
    }

    private static function origin(): ?array
    {
        $url = parse_url(Config::get('PANEL_ORIGIN', ''));
        $host = strtolower($url['host'] ?? '');
        $scheme = $url['scheme'] ?? '';
        if ($host === '' || (filter_var(trim($host, '[]'), FILTER_VALIDATE_IP) !== false)
            || !($scheme === 'https' || ($scheme === 'http' && $host === 'localhost' && !Config::production()))) {
            return null;
        }
        $port = $url['port'] ?? ($scheme === 'https' ? 443 : 80);
        $origin = $scheme . '://' . $host . (in_array([$scheme, $port], [['https', 443], ['http', 80]], true) ? '' : ':' . $port);
        return [$origin, $host];
    }

    public static function available(): bool
    {
        return self::origin() !== null;
    }

    public function options(string $flow, ?array $user, string $ip): object
    {
        Auth::limitLogin($this->pdo, 'passkey-options:' . $ip);
        $owner = $user['id'] ?? null;
        $webauthn = self::webauthn();
        $ids = $owner === null ? [] : array_column(PanelData::rows($this->pdo, 'SELECT credential_id
            FROM panel_passkeys WHERE reseller_id = ?', [$owner]), 'credential_id');
        if ($flow === 'enroll') {
            PanelSecurity::requireRecentProof();
            $options = $webauthn->getCreateArgs($owner, $user['username'], $user['username'], self::TIMEOUT, true, true, null, $ids);
            unset($options->publicKey->extensions);
        } else {
            if ($flow === 'confirm' && $ids === []) {
                throw new ApiException(422, 'passkey_unavailable', 'Add a passkey before using it to confirm your identity.');
            }
            $options = $webauthn->getGetArgs($ids, self::TIMEOUT, requireUserVerification: true);
        }
        $_SESSION['passkey_challenge'] = [
            'value' => $webauthn->getChallenge()->getBinaryString(),
            'flow' => $flow,
            'owner' => $owner,
            'token' => $user['token_id'] ?? null,
            'expires' => time() + self::TIMEOUT,
        ];
        return $options;
    }

    public function verify(string $flow, ?array $user, array $input, string $ip): void
    {
        $challenge = $_SESSION['passkey_challenge'] ?? null;
        unset($_SESSION['passkey_challenge']);
        Auth::limitLogin($this->pdo, 'passkey-verify:' . $ip);
        if (($challenge['flow'] ?? null) !== $flow || $challenge['expires'] < time()
            || $challenge['owner'] !== ($user['id'] ?? null) || $challenge['token'] !== ($user['token_id'] ?? null)) {
            throw new ApiException(422, 'passkey_challenge_expired', 'Start the passkey prompt again.');
        }
        $webauthn = self::webauthn();
        $client = self::clientData($input['clientDataJSON'] ?? null);
        $credentialId = self::decode($input['rawId'] ?? null, 1023);
        if ($flow === 'enroll') {
            $this->enroll($webauthn, $user, $input, $client, $credentialId, $challenge['value'], $ip);
            return;
        }
        $this->assertion($webauthn, $user, $input, $client, $credentialId, $challenge['value'], $ip);
    }

    private function enroll(WebAuthn $webauthn, array $user, array $input, string $client, string $credentialId, string $challenge, string $ip): void
    {
        PanelSecurity::requireRecentProof();
        $label = is_string($input['label'] ?? null) ? trim($input['label']) : '';
        if ($label === '' || mb_strlen($label) > 80 || preg_match('/[\x00-\x1F\x7F]/', $label)) {
            throw new ApiException(422, 'invalid_passkey_name', 'Enter a name for this passkey of up to 80 characters.');
        }
        $attestation = self::decode($input['attestationObject'] ?? null, 65536);
        try {
            $credential = $webauthn->processCreate($client, $attestation, $challenge, true, true, false);
        } catch (WebAuthnException | \TypeError | \ValueError) {
            throw self::invalid();
        }
        if (!hash_equals($credential->credentialId, $credentialId) || ($credential->isBackedUp && !$credential->isBackupEligible)) {
            throw self::invalid();
        }
        $this->security->change($user, $ip, 'panel.passkey_added', function (string $owner) use ($credential, $label, $credentialId): void {
            if (count(PanelData::rows($this->pdo, 'SELECT id FROM panel_passkeys WHERE reseller_id = ? LIMIT 10', [$owner])) >= 10) {
                throw new ApiException(409, 'passkey_limit', 'Remove an existing passkey before adding another.');
            }
            try {
                $this->pdo->prepare('INSERT INTO panel_passkeys
                    (id, reseller_id, credential_hash, credential_id, public_key, sign_count, backup_eligible, label) VALUES (?, ?, ?, ?, ?, ?, ?, ?)')
                    ->execute([Util::uuid(), $owner, hash('sha256', $credentialId, true), $credentialId,
                        $credential->credentialPublicKey, $credential->signatureCounter ?? 0, (int) $credential->isBackupEligible, $label]);
            } catch (PDOException $e) {
                if ((int) ($e->errorInfo[1] ?? 0) === 1062) {
                    throw new ApiException(409, 'passkey_duplicate', 'This passkey is already registered.');
                }
                throw $e;
            }
        });
    }

    private function assertion(WebAuthn $webauthn, ?array $user, array $input, string $client, string $credentialId, string $challenge, string $ip): void
    {
        $hash = hash('sha256', $credentialId, true);
        $match = PanelData::rows($this->pdo, 'SELECT reseller_id FROM panel_passkeys WHERE credential_hash = ?', [$hash])[0] ?? null;
        $handle = isset($input['userHandle']) ? self::decode($input['userHandle'], 64) : null;
        $owner = $match['reseller_id'] ?? null;
        if ($owner === null || ($user !== null && $user['id'] !== $owner)
            || ($user === null && $handle === null) || ($handle !== null && !hash_equals($owner, $handle))) {
            throw self::invalid();
        }
        $authData = self::decode($input['authenticatorData'] ?? null, 16384);
        $signature = self::decode($input['signature'] ?? null, 1024);

        $login = $this->security->transaction(function () use ($webauthn, $user, $owner, $hash, $credentialId, $client, $authData, $signature, $challenge, $ip): ?array {
            $this->security->lockAccount($owner, $user['token_id'] ?? null);
            $credential = PanelData::rows($this->pdo, 'SELECT * FROM panel_passkeys WHERE reseller_id = ? AND credential_hash = ? FOR UPDATE',
                [$owner, $hash])[0] ?? null;
            if ($credential === null || !hash_equals($credential['credential_id'], $credentialId) || strlen($authData) < 37) {
                throw self::invalid();
            }
            $flags = ord($authData[32]);
            $backupEligible = (bool) $credential['backup_eligible'];
            if ((bool) ($flags & 8) !== $backupEligible || (($flags & 16) && !$backupEligible)) {
                throw self::invalid();
            }
            try {
                $webauthn->processGet($client, $authData, $signature, $credential['public_key'], $challenge,
                    $backupEligible ? null : (int) $credential['sign_count'], true);
            } catch (WebAuthnException | \TypeError | \ValueError) {
                throw self::invalid();
            }
            $this->pdo->prepare('UPDATE panel_passkeys SET sign_count = GREATEST(sign_count, ?), last_used_at = UTC_TIMESTAMP(6) WHERE id = ?')
                ->execute([$webauthn->getSignatureCounter() ?? 0, $credential['id']]);
            if ($user !== null) {
                Audit::record($this->pdo, $owner, 'panel.identity_confirmed', 'reseller', $owner, $ip);
                return null;
            }
            return Auth::issueToken($this->pdo, $owner, $ip, 'auth.passkey_login_succeeded');
        });
        if ($login === null) {
            $_SESSION['identity_confirmed_at'] = time();
        } else {
            PanelSession::login($login);
        }
    }

    private static function webauthn(): WebAuthn
    {
        [, $host] = self::origin() ?? throw new ApiException(422, 'passkey_unavailable', 'Passkeys require an HTTPS panel hostname.');
        return new WebAuthn('Namingo', $host, ['none'], true);
    }

    private static function clientData(mixed $value): string
    {
        $client = self::decode($value, 4096);
        $data = json_decode($client, true);
        [$origin] = self::origin();
        // Bind to the complete configured origin, including the port.
        if (($data['origin'] ?? null) !== $origin || ($data['crossOrigin'] ?? false) !== false || isset($data['topOrigin'])) {
            throw self::invalid();
        }
        return $client;
    }

    private static function decode(mixed $value, int $maxBytes): string
    {
        if (!is_string($value) || strlen($value) > (int) ceil($maxBytes * 4 / 3) || preg_match('/^[A-Za-z0-9_-]+$/D', $value) !== 1) {
            throw self::invalid();
        }
        $bytes = base64_decode(strtr($value, '-_', '+/'), true);
        if ($bytes === false || $bytes === '' || strlen($bytes) > $maxBytes) {
            throw self::invalid();
        }
        return $bytes;
    }

    private static function invalid(): ApiException
    {
        return new ApiException(401, 'invalid_passkey', 'The passkey could not be verified. Try another passkey or start again.');
    }
}
