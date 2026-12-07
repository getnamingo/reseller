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
use RuntimeException;
use Throwable;

final class DomainRenewals
{
    private const BATCH = 100;
    public const EXPIRY_REFRESH_SQL = "(j.command = 'domain.info' AND j.idempotency_key LIKE 'expiry-refresh-%')";
    private const CYCLE_KEY = 'reseller_id = ? AND registry_id = ? AND domainname = ? AND expires_on = ?';
    private const NO_PANEL_OPERATION = "NOT EXISTS (SELECT 1 FROM panel_domain_operations p WHERE p.reseller_id = o.reseller_id
        AND p.registry_id = o.registry_id AND p.domainname = o.object_name
        AND p.status IN ('checkout','prepared','queued','processing','pending','unknown'))";

    public function __construct(private readonly PDO $pdo, private readonly ?Closure $send = null, private readonly ?Closure $logger = null)
    {
    }

    private static function preferenceSql(): string
    {
        return Config::get('PLATFORM_MODE') === 'registrar'
            ? 'COALESCE(o.auto_renew_override, r.auto_renew_domains)' : 'r.auto_renew_domains';
    }

    public static function accountCanDisableReminders(array $user): bool
    {
        return (int) $user['role'] === 1 && Config::get('PLATFORM_MODE', 'reseller') === 'reseller';
    }

    private static function remindersSql(): string
    {
        return Config::get('PLATFORM_MODE', 'reseller') === 'reseller' ? 'r.renewal_reminders = 1' : '1 = 1';
    }

    public static function setReminderPreference(PDO $pdo, array $user, mixed $value, string $ip): void
    {
        if (!self::accountCanDisableReminders($user)) {
            throw new ApiException(403, 'renewal_reminders_unavailable', 'Only reseller accounts can change this reminder setting.');
        }
        if (!in_array($value, ['0', '1'], true)) {
            throw new ApiException(422, 'invalid_renewal_reminders', 'Choose whether to receive renewal and expiration reminders.');
        }
        $pdo->prepare('UPDATE resellers SET renewal_reminders = ? WHERE id = ? AND role = 1')->execute([$value, $user['id']]);
        Audit::record($pdo, $user['id'], 'domain.renewal_reminders', 'reseller', $user['id'], $ip, ['enabled' => $value === '1']);
    }

    public static function setAccountPreference(PDO $pdo, array $user, mixed $value, string $ip): void
    {
        if ((int) $user['role'] !== 1 || !in_array($value, ['0', '1'], true)) {
            throw new ApiException(422, 'invalid_auto_renewal', 'Choose whether to renew domains automatically.');
        }
        Domains::withAccountLock($pdo, $user['id'], static function () use ($pdo, $user, $value, $ip): void {
            $pdo->prepare('UPDATE resellers SET auto_renew_domains = ? WHERE id = ? AND role = 1')->execute([$value, $user['id']]);
            Audit::record($pdo, $user['id'], 'domain.auto_renewal_default', 'reseller', $user['id'], $ip, ['enabled' => $value === '1']);
        });
    }

    public static function setDomainPreference(PDO $pdo, array $user, array $domain, mixed $value, string $ip): void
    {
        if (!Domains::checkoutEnabled($user) || $domain['reseller_id'] !== $user['id']) {
            throw new ApiException(403, 'auto_renewal_unavailable', 'Per-domain auto-renewal is available to registrar customers.');
        }
        if (!in_array($value, ['default', '0', '1'], true)) {
            throw new ApiException(422, 'invalid_auto_renewal', 'Choose the automatic renewal setting for this domain.');
        }
        Domains::withAccountLock($pdo, $user['id'], static function () use ($pdo, $user, $domain, $value, $ip): void {
            $pdo->prepare("UPDATE object_ownership SET auto_renew_override = ?
                WHERE registry_id = ? AND object_name = ? AND object_type = 'domain' AND reseller_id = ?")
                ->execute([$value === 'default' ? null : $value, $domain['registry_id'], $domain['object_name'], $user['id']]);
            Audit::record($pdo, $user['id'], 'domain.auto_renewal_override', 'domain', $domain['object_name'], $ip,
                ['registry_id' => $domain['registry_id'], 'setting' => $value]);
        });
    }

    public static function resultExpiry(string $name, array $result): ?string
    {
        if (isset($result['name']) && (!is_string($result['name']) || strtolower($result['name']) !== $name)) {
            return null;
        }
        $date = $result['exDate'] ?? null;
        if (!is_string($date) || preg_match('/^(\d{4})-(\d{2})-(\d{2})(?:T\d{2}:\d{2}:\d{2}(?:\.\d+)?(?:Z|[+-]\d{2}:\d{2})?)?$/D', $date, $parts) !== 1
            || !checkdate((int) $parts[2], (int) $parts[3], (int) $parts[1])) {
            return null;
        }
        return substr($date, 0, 10);
    }

    public static function observeExpiry(PDO $pdo, array $job, array $result): void
    {
        if (!in_array($job['command'], ['domain.info', 'domain.create', 'domain.create_dnssec', 'domain.renew', 'domain.transfer', 'domain.restore', 'domain.restore_report'], true)) {
            return;
        }
        $params = Ownership::params($job);
        if ($job['command'] === 'domain.transfer' && $params['op'] !== 'request') {
            return;
        }
        $domain = Ownership::name($params['domainname'], 'domain');
        $info = $result['observation'] ?? $result;
        $expiry = is_array($info) ? self::resultExpiry($domain, $info) : null;
        if ($job['command'] === 'domain.info' && $expiry === null) {
            return;
        }
        if ($job['command'] === 'domain.renew' && $expiry !== null) {
            $previous = PanelData::rows($pdo, "SELECT domain_expires_on FROM object_ownership WHERE job_id = ? AND object_type = 'domain'", [$job['id']])[0]['domain_expires_on'] ?? null;
            if ($previous !== null && $expiry <= $previous) {
                $expiry = null;
            }
        }
        self::recordExpiry($pdo, $job['id'], $expiry);
    }

    public static function recordExpiry(PDO $pdo, string $job, ?string $expiry): void
    {
        $pdo->prepare("UPDATE object_ownership SET domain_expires_on = ?, expiry_checked_at = UTC_TIMESTAMP(6),
            expiry_refresh_at = CASE WHEN ? IS NULL THEN NULL
                WHEN ? < UTC_DATE() - INTERVAL 5 DAY THEN UTC_TIMESTAMP(6) + INTERVAL 7 DAY
                WHEN ? <= UTC_DATE() + INTERVAL 30 DAY THEN UTC_TIMESTAMP(6) + INTERVAL 12 HOUR
                ELSE LEAST(UTC_TIMESTAMP(6) + INTERVAL 7 DAY, DATE_SUB(?, INTERVAL 30 DAY)) END
            WHERE job_id = ? AND object_type = 'domain'")
            ->execute([$expiry, $expiry, $expiry, $expiry, $expiry, $job]);
    }

    public static function requireAutomaticTarget(PDO $pdo, string $owner, string $registry, string $name, string $expiry): void
    {
        $enabled = self::preferenceSql();
        $row = PanelData::rows($pdo, "SELECT o.object_name FROM object_ownership o JOIN resellers r ON r.id = o.reseller_id
            WHERE o.reseller_id = ? AND o.registry_id = ? AND o.object_name = ? AND o.object_type = 'domain'
            AND r.role = 1 AND r.status = 'active' AND o.active = 1 AND o.domain_state = 'active' AND {$enabled} = 1
            AND o.domain_expires_on = ? AND o.domain_expires_on BETWEEN UTC_DATE() AND UTC_DATE() + INTERVAL 7 DAY"
            . ($pdo->inTransaction() ? ' FOR UPDATE' : ''), [$owner, $registry, $name, $expiry]);
        if ($row === []) {
            throw new ApiException(409, 'auto_renewal_changed', 'The domain expiry or automatic renewal setting changed.');
        }
    }

    public static function confirmDispatchExpiry(PDO $pdo, array $job, string $name, string $expected, mixed $info): void
    {
        $expiry = is_array($info) && (int) ($info['code'] ?? 0) === 1000 ? self::resultExpiry($name, $info) : null;
        if ($expiry === null) {
            throw new ApiException(409, 'expiry_unavailable', 'The registry did not confirm the expiry before automatic renewal.');
        }
        self::recordExpiry($pdo, $job['id'], $expiry);
        if ($expiry !== $expected) {
            throw new ApiException(409, 'expiry_changed', 'The registry expiry changed before automatic renewal.');
        }
        self::requireAutomaticTarget($pdo, $job['reseller_id'], $job['registry_id'], $name, $expected);
    }

    /** Link the once-per-expiry attempt in the same transaction as the EPP job and wallet hold. */
    public static function linkJob(PDO $pdo, string $owner, string $registry, string $name, string $expiry, string $job): void
    {
        $stmt = $pdo->prepare('UPDATE domain_renewal_cycles SET job_id = ?, failure_code = NULL, retry_at = NULL WHERE '
            . self::CYCLE_KEY . ' AND job_id IS NULL');
        $stmt->execute([$job, $owner, $registry, $name, $expiry]);
        if ($stmt->rowCount() !== 1) {
            throw new ApiException(409, 'auto_renewal_changed', 'This expiry already has an automatic renewal attempt.');
        }
    }

    public function run(): void
    {
        if ((string) $this->pdo->query("SELECT GET_LOCK('namingo-domain-renewals', 0)")->fetchColumn() !== '1') {
            return;
        }
        try {
            $this->refreshExpiry();
            $this->renewDue();
            $this->reportResults();
            if (PanelAccounts::emailAvailable()) {
                $this->sendNotices();
            }
        } finally {
            $this->pdo->query("SELECT RELEASE_LOCK('namingo-domain-renewals')");
        }
    }

    private function refreshExpiry(): void
    {
        $enabled = self::preferenceSql();
        $mail = PanelAccounts::emailAvailable() ? " OR (r.email <> '' AND " . self::remindersSql() . ')' : '';
        $domains = PanelData::rows($this->pdo, "SELECT o.reseller_id, o.registry_id, o.object_name AS domainname
            FROM object_ownership o JOIN resellers r ON r.id = o.reseller_id JOIN registries g ON g.id = o.registry_id
            JOIN reseller_registries rr ON rr.registry_id = o.registry_id AND rr.reseller_id = o.reseller_id
            WHERE o.object_type = 'domain' AND o.active = 1 AND o.domain_state = 'active' AND o.job_id IS NULL
            AND r.role = 1 AND r.status = 'active' AND g.enabled = 1 AND rr.enabled = 1 AND ({$enabled} = 1{$mail})
            AND (o.expiry_refresh_at IS NULL OR o.expiry_refresh_at <= UTC_TIMESTAMP(6))
            AND " . self::NO_PANEL_OPERATION . "
            ORDER BY o.expiry_refresh_at, o.registry_id, o.object_name LIMIT " . self::BATCH);
        foreach ($domains as $domain) {
            $owner = $domain['reseller_id'];
            $registry = $domain['registry_id'];
            $name = $domain['domainname'];
            try {
                Domains::withAccountLock($this->pdo, $owner, function () use ($owner, $registry, $name): void {
                    if (Domains::hasActiveOperation($this->pdo, $owner, $registry, $name)) {
                        return;
                    }
                    $delay = $this->pdo->prepare("UPDATE object_ownership SET expiry_refresh_at = UTC_TIMESTAMP(6) + INTERVAL 1 DAY
                        WHERE object_type = 'domain' AND registry_id = ? AND object_name = ? AND reseller_id = ? AND job_id IS NULL
                        AND (expiry_refresh_at IS NULL OR expiry_refresh_at <= UTC_TIMESTAMP(6))");
                    $delay->execute([$registry, $name, $owner]);
                    if ($delay->rowCount() === 1) {
                        Ledger::createJob($this->pdo, $owner, $registry, 'domain.info',
                            'expiry-refresh-' . Util::uuid(), ['domainname' => $name]);
                    }
                });
            } catch (ApiException $e) {
                $this->log('expiry_refresh_deferred', $domain, ['reason' => $e->errorCode]);
            }
        }
    }

    private static function joinCycle(): string
    {
        return 'c.reseller_id = o.reseller_id AND c.registry_id = o.registry_id AND c.domainname = o.object_name AND c.expires_on = o.domain_expires_on';
    }

    private function renewDue(): void
    {
        $enabled = self::preferenceSql();
        $join = self::joinCycle();
        $domains = PanelData::rows($this->pdo, "SELECT o.reseller_id, o.registry_id, o.object_name AS domainname,
                o.domain_expires_on AS expires_on, r.currency
            FROM object_ownership o JOIN resellers r ON r.id = o.reseller_id LEFT JOIN domain_renewal_cycles c ON {$join}
            WHERE o.object_type = 'domain' AND o.active = 1 AND o.domain_state = 'active' AND o.job_id IS NULL
            AND r.role = 1 AND r.status = 'active' AND {$enabled} = 1
            AND o.domain_expires_on BETWEEN UTC_DATE() AND UTC_DATE() + INTERVAL 7 DAY
            AND o.expiry_checked_at >= UTC_TIMESTAMP(6) - INTERVAL 1 DAY
            AND c.job_id IS NULL AND (c.retry_at IS NULL OR c.retry_at <= UTC_TIMESTAMP(6))
            AND " . self::NO_PANEL_OPERATION . "
            ORDER BY o.domain_expires_on, o.registry_id, o.object_name LIMIT " . self::BATCH);
        foreach ($domains as $domain) {
            $this->ensureCycle($domain);
            [$owner, $registry, $name, $expiry] = self::cycleKey($domain);
            try {
                Domains::withAccountLock($this->pdo, $owner, function () use ($owner, $registry, $name, $expiry, $domain): void {
                    if (Domains::hasActiveOperation($this->pdo, $owner, $registry, $name)) {
                        return;
                    }
                    $params = ['domainname' => $name, 'regperiod' => 1];
                    [$price, $currency] = Ledger::price($this->pdo, $registry, $owner, 'domain.renew', $params, $domain['currency']);
                    $job = Ledger::createJob($this->pdo, $owner, $registry, 'domain.renew',
                        'auto-renew-' . hash('sha256', Util::json(self::cycleKey($domain))), $params,
                        ['amount' => $price, 'currency' => $currency, 'renewal_expiry' => $expiry]);
                    if (!$job['existing']) {
                        $this->log('automatic_renewal_queued', $domain, ['job_id' => $job['job_id']]);
                    }
                });
            } catch (ApiException $e) {
                if (in_array($e->errorCode, ['domain_busy', 'object_busy', 'auto_renewal_changed'], true)) {
                    continue;
                }
                $this->pdo->prepare('UPDATE domain_renewal_cycles SET failure_code = ?, retry_at = UTC_TIMESTAMP(6) + INTERVAL 1 DAY WHERE '
                    . self::CYCLE_KEY . ' AND job_id IS NULL')->execute([$e->errorCode, ...self::cycleKey($domain)]);
                $this->log('automatic_renewal_deferred', $domain, ['reason' => $e->errorCode]);
            }
        }
    }

    private function sendNotices(): void
    {
        $join = self::joinCycle();
        $reminders = self::remindersSql();
        $domains = PanelData::rows($this->pdo, "SELECT o.reseller_id, o.registry_id, o.object_name AS domainname,
                o.domain_expires_on AS expires_on, r.email, DATEDIFF(o.domain_expires_on, UTC_DATE()) AS days_left
            FROM object_ownership o JOIN resellers r ON r.id = o.reseller_id LEFT JOIN domain_renewal_cycles c ON {$join}
            WHERE o.object_type = 'domain' AND o.active = 1 AND o.domain_state = 'active' AND o.job_id IS NULL
            AND r.role = 1 AND r.status = 'active' AND r.email <> '' AND {$reminders}
            AND o.expiry_checked_at >= UTC_TIMESTAMP(6) - INTERVAL 1 DAY
            AND o.domain_expires_on BETWEEN UTC_DATE() - INTERVAL 5 DAY AND UTC_DATE() + INTERVAL 30 DAY
            AND (c.notice_retry_at IS NULL OR c.notice_retry_at <= UTC_TIMESTAMP(6))
            AND ((DATEDIFF(o.domain_expires_on, UTC_DATE()) BETWEEN 8 AND 30 AND c.month_notice_at IS NULL)
                OR (DATEDIFF(o.domain_expires_on, UTC_DATE()) BETWEEN 0 AND 7 AND c.week_notice_at IS NULL)
                OR (DATEDIFF(o.domain_expires_on, UTC_DATE()) BETWEEN -5 AND -1 AND c.expired_notice_at IS NULL))
            ORDER BY o.domain_expires_on, o.registry_id, o.object_name LIMIT " . self::BATCH);
        foreach ($domains as $domain) {
            $this->ensureCycle($domain);
            $days = (int) $domain['days_left'];
            if ($days < 0) {
                $this->notice($domain, 'expired_notice_at', 'Domain expired', "Your domain expired on {$domain['expires_on']} (UTC). Sign in to check the available renewal or restore options.");
            } else {
                $this->notice($domain, $days <= 7 ? 'week_notice_at' : 'month_notice_at', 'Domain renewal reminder',
                    "Your domain expires on {$domain['expires_on']} (UTC). Sign in to review renewal options and your automatic renewal settings.");
            }
        }

        $enabled = self::preferenceSql();
        $problems = PanelData::rows($this->pdo, "SELECT c.*, r.email FROM domain_renewal_cycles c JOIN resellers r ON r.id = c.reseller_id
            JOIN object_ownership o ON " . self::joinCycle() . "
            WHERE c.job_id IS NULL AND c.failure_code IS NOT NULL AND c.problem_notice_at IS NULL
            AND (c.notice_retry_at IS NULL OR c.notice_retry_at <= UTC_TIMESTAMP(6))
            AND o.object_type = 'domain' AND o.active = 1 AND o.domain_state = 'active' AND r.status = 'active' AND {$enabled} = 1
            AND c.expires_on >= UTC_DATE() AND r.email <> ''
            ORDER BY c.expires_on, c.registry_id, c.domainname LIMIT " . self::BATCH);
        foreach ($problems as $domain) {
            $message = $domain['failure_code'] === 'insufficient_funds'
                ? 'Your wallet has insufficient funds. Add credit before expiry or renew the domain from the panel.'
                : 'Namingo could not queue this renewal. Review the domain in the panel before it expires.';
            $this->notice($domain, 'problem_notice_at', 'Automatic renewal postponed', $message);
        }
    }

    private function reportResults(): void
    {
        $rows = PanelData::rows($this->pdo, "SELECT c.*, r.email, r.status AS account_status, j.status, j.epp_code, j.price, j.currency
            FROM domain_renewal_cycles c JOIN epp_jobs j ON j.id = c.job_id JOIN resellers r ON r.id = c.reseller_id
            WHERE j.status IN ('succeeded','rejected','unknown') AND (c.reported_status IS NULL OR c.reported_status <> j.status)
            AND (c.notice_retry_at IS NULL OR c.notice_retry_at <= UTC_TIMESTAMP(6))
            ORDER BY COALESCE(j.finished_at, j.started_at, j.created_at), c.job_id LIMIT " . self::BATCH);
        foreach ($rows as $domain) {
            $status = $domain['status'];
            $this->log('automatic_renewal_' . $status, $domain, ['job_id' => $domain['job_id'], 'epp_code' => $domain['epp_code']]);
            [$subject, $message] = match ($status) {
                'succeeded' => ['Domain renewed', "Your domain was renewed for one year. The wallet charge was {$domain['price']} {$domain['currency']}."],
                'rejected' => ['Automatic renewal failed', 'This automatic renewal did not complete. Any reserved funds were released. Sign in to review the registry job and latest expiry.'],
                'unknown' => ['Automatic renewal needs review', 'The registry outcome is uncertain. The wallet hold remains in place while the job is reviewed.'],
            };
            if ($domain['account_status'] === 'active' && PanelAccounts::emailAvailable() && $domain['email'] !== ''
                && !$this->deliver($domain, $subject, $message, '/jobs/' . $domain['job_id'])) {
                continue;
            }
            $this->pdo->prepare('UPDATE domain_renewal_cycles SET reported_status = ?, notice_retry_at = NULL WHERE ' . self::CYCLE_KEY)
                ->execute([$status, ...self::cycleKey($domain)]);
        }
    }

    private function notice(array $domain, string $column, string $subject, string $message): void
    {
        $reminders = $column === 'problem_notice_at' ? '1 = 1' : self::remindersSql();
        $current = PanelData::rows($this->pdo, "SELECT r.email FROM object_ownership o JOIN resellers r ON r.id = o.reseller_id
            WHERE o.reseller_id = ? AND o.registry_id = ? AND o.object_name = ? AND o.domain_expires_on = ?
            AND o.object_type = 'domain' AND o.active = 1 AND o.domain_state = 'active' AND o.job_id IS NULL AND r.status = 'active'
            AND {$reminders}", self::cycleKey($domain))[0] ?? null;
        if ($current === null || $current['email'] === '') {
            return;
        }
        $domain['email'] = $current['email'];
        $url = '/domains/' . $domain['registry_id'] . '/' . $domain['domainname'] . '#renew';
        if ($this->deliver($domain, $subject, $message, $url)) {
            $this->pdo->prepare("UPDATE domain_renewal_cycles SET {$column} = UTC_TIMESTAMP(6), notice_retry_at = NULL WHERE " . self::CYCLE_KEY)
                ->execute(self::cycleKey($domain));
        }
    }

    private function deliver(array $domain, string $subject, string $message, string $path): bool
    {
        try {
            $mail = Smtp::create();
            $mail->Timeout = 10;
            $mail->setFrom(Config::required('PANEL_MAIL_FROM'), 'Namingo');
            $mail->addAddress($domain['email']);
            $mail->Subject = $subject . ' · ' . $domain['domainname'];
            $mail->Body = $message . "\n\n" . rtrim(Config::required('PANEL_ORIGIN'), '/') . $path . "\n";
            if (!($this->send === null ? $mail->send() : ($this->send)($mail))) {
                throw new RuntimeException('Email delivery failed.');
            }
            return true;
        } catch (Throwable) {
            $this->pdo->prepare('UPDATE domain_renewal_cycles SET notice_retry_at = UTC_TIMESTAMP(6) + INTERVAL 4 HOUR WHERE ' . self::CYCLE_KEY)
                ->execute(self::cycleKey($domain));
            $this->log('renewal_email_failed', $domain, ['subject' => $subject]);
            return false;
        }
    }

    private function ensureCycle(array $domain): void
    {
        $this->pdo->prepare('INSERT INTO domain_renewal_cycles (reseller_id, registry_id, domainname, expires_on)
            VALUES (?, ?, ?, ?) ON DUPLICATE KEY UPDATE expires_on = VALUES(expires_on)')->execute(self::cycleKey($domain));
    }

    private static function cycleKey(array $domain): array
    {
        return [$domain['reseller_id'], $domain['registry_id'], $domain['domainname'], $domain['expires_on']];
    }

    private function log(string $event, array $domain, array $details): void
    {
        $data = ['event' => $event, 'account' => $domain['reseller_id'], 'registry' => $domain['registry_id'], 'domain' => $domain['domainname']];
        if ($this->logger !== null) {
            ($this->logger)($data + $details);
        } else {
            fwrite(STDERR, gmdate('c') . ' ' . Util::json($data + $details) . "\n");
        }
    }
}
