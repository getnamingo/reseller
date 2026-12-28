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

use Namingo\ResellerApi\{DomainRenewals, RegistrationFeed, Util};
use PHPMailer\PHPMailer\PHPMailer;

$root = dirname(__DIR__);
require $root . '/vendor/autoload.php';
$dsn = getenv('TEST_MYSQL_DSN') ?: 'mysql:host=127.0.0.1;port=3306';
$user = getenv('TEST_MYSQL_USER') ?: 'root';
$password = getenv('TEST_MYSQL_PASSWORD') ?: '';
$options = [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC, PDO::ATTR_EMULATE_PREPARES => false];
$admin = new PDO($dsn, $user, $password, $options);
$db = 'one_errp_' . bin2hex(random_bytes(6));
$admin->exec("CREATE DATABASE `$db` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
$pdo = new PDO($dsn . ';dbname=' . $db, $user, $password, $options);
$_ENV = array_replace($_ENV, [
    'PLATFORM_MODE' => 'registrar', 'PANEL_ORIGIN' => 'https://registrar.example.test',
    'APP_MASTER_KEY' => 'base64:' . base64_encode(random_bytes(32)),
    'PANEL_MAIL_FROM' => 'notices@example.test', 'SMTP_HOST' => 'localhost', 'SMTP_SECURITY' => 'none',
]);

function check(bool $condition, string $description): void
{
    if (!$condition) {
        throw new RuntimeException($description);
    }
    echo "OK $description\n";
}

try {
    $pdo->exec(file_get_contents($root . '/database/schema.sql'));
    $thin = Util::uuid();
    $thick = Util::uuid();
    foreach ([$thin => 'VRSN', $thick => 'generic'] as $registry => $profile) {
        $pdo->prepare('INSERT INTO registries (id, name, profile, config_nonce, config_cipher) VALUES (?, ?, ?, ?, ?)')
            ->execute([$registry, $profile, $profile, str_repeat('x', 24), 'fixture']);
        foreach (['com', 'uk'] as $tld) {
            $pdo->prepare('INSERT INTO registry_tlds (registry_id, tld) VALUES (?, ?)')->execute([$registry, $tld]);
        }
    }
    $owner = Util::uuid();
    $suspended = Util::uuid();
    foreach ([$owner => 'active', $suspended => 'suspended'] as $account => $status) {
        $pdo->prepare("INSERT INTO resellers (id, username, password_hash, email, currency, status, renewal_reminders)
            VALUES (?, ?, 'fixture', ?, 'EUR', ?, 0)")->execute([$account, $status, $status . '@example.test', $status]);
    }
    RegistrationFeed::markScope($pdo);
    $add = static function (string $name, string $registry, string $account, int $days, ?string $term,
        ?string $contact = 'holder@example.test', string $state = 'active', bool $busy = false) use ($pdo): void {
        $pdo->prepare("INSERT INTO object_ownership (registry_id, object_type, object_name, reseller_id,
            active, domain_state, job_id, domain_expires_on, expiry_checked_at, expiry_refresh_at)
            VALUES (?, 'domain', ?, ?, 1, ?, ?, DATE_ADD(UTC_DATE(), INTERVAL ? DAY),
                UTC_TIMESTAMP(6), UTC_TIMESTAMP(6) + INTERVAL 7 DAY)")
            ->execute([$registry, $name, $account, $state, $busy ? Util::uuid() : null, $days]);
        if ($term !== null) {
            $pdo->prepare("INSERT INTO one_registration_snapshots
                (registry_id, domain_name, reseller_id, registrar_expires_at, registrant_email)
                VALUES (?, ?, ?, ?, ?)")->execute([$registry, $name, $account, $term, $contact]);
        }
    };
    // The registry expiry is already a year ahead, but the customer's term is not.
    $month = gmdate('Y-m-d H:i:s', time() + 30 * 86400);
    $week = gmdate('Y-m-d H:i:s', time() + 7 * 86400);
    $expired = gmdate('Y-m-d H:i:s', time() - 120);
    $add('monthly.com', $thin, $owner, 395, $month);
    $add('weekly.com', $thick, $owner, 372, $week, 'holder@example.test', 'active', true);
    $add('expired.com', $thick, $owner, 365, $expired);
    $add('redemption.com', $thick, $owner, 365, $expired, 'holder@example.test', 'deleted');
    $add('suspended.com', $thin, $suspended, 372, $week);
    $add('missing.com', $thick, $owner, 7, null);
    $add('no-contact.com', $thick, $owner, 7, $week, null);
    $add('renewed.com', $thin, $owner, 7, gmdate('Y-m-d H:i:s', time() + 370 * 86400));
    $add('late.com', $thin, $owner, 372, gmdate('Y-m-d H:i:s', time() + 12 * 86400));
    $add('too-old.com', $thin, $owner, 360, gmdate('Y-m-d H:i:s', time() - 5 * 86400 - 60));
    $add('deleted-early.com', $thin, $owner, 372, $week, null, 'deleted');
    $add('fallback.uk', $thick, $owner, 7, null);
    $add('retry.com', $thin, $owner, 372, $week);

    $pdo->prepare("UPDATE one_registration_snapshots SET thin_registrant = 'contact' WHERE registry_id = ?")->execute([$thin]);

    $mail = $logs = [];
    $fail = true;
    $job = new DomainRenewals($pdo, static function (PHPMailer $message) use (&$mail, &$fail): bool {
        $domain = substr($message->Subject, strrpos($message->Subject, ' · ') + 4);
        if ($domain === 'retry.com' && $fail) {
            $fail = false;
            return false;
        }
        $mail[$domain][] = [$message->getToAddresses()[0][0], $message->Body];
        return true;
    }, static function (array $log) use (&$logs): void { $logs[] = $log; });

    $job->run();
    check($mail['monthly.com'][0][0] === 'holder@example.test' && str_contains($mail['monthly.com'][0][1], $month),
        'Thin-registry month notice uses the paid registrar term and the end registrant');
    check($mail['weekly.com'][0][0] === 'holder@example.test' && str_contains($mail['weekly.com'][0][1], $week),
        'Thick-registry week notice uses the holder and is not blocked by a running job');
    check(isset($mail['suspended.com'], $mail['redemption.com'], $mail['expired.com']),
        'Expired and suspended registrations are still notified, including retained deletion');
    check(str_contains($mail['expired.com'][0][1], $expired) && str_contains($mail['expired.com'][0][1], 'Renew domain')
        && str_contains($mail['expired.com'][0][1], 'restore') && str_contains($mail['expired.com'][0][1], '#renew'),
        'Expiry notice contains the registrar expiration and actionable renewal instructions');
    check(isset($mail['fallback.uk']) && $mail['fallback.uk'][0][0] === 'active@example.test',
        'ccTLD customers retain the registry-date and account-email fallback');
    check(!isset($mail['missing.com'], $mail['no-contact.com'], $mail['renewed.com'], $mail['too-old.com'], $mail['deleted-early.com']),
        'No guessed term or contact, no false expiry, no notice beyond the post-expiry window or before a deleted registration expires');
    check(isset($mail['late.com']) && (int)$pdo->query("SELECT COUNT(*) FROM one_registrar_notifications
        WHERE domain = 'late.com' AND JSON_EXTRACT(metadata, '$.within_window') = FALSE")->fetchColumn() === 1,
        'Late catch-up notice is archived and flagged, rather than reported as timely');
    check((int)$pdo->query("SELECT COUNT(*) FROM one_registrar_notifications WHERE domain IN ('expired.com','redemption.com')
        AND type = 'errp_expired' AND recipient = 'holder@example.test'")->fetchColumn() === 2,
        'Successful gTLD notices retain the actual recipient, type and content in the audit archive');
    check(!isset($mail['retry.com']) && $pdo->query("SELECT week_notice_at FROM domain_renewal_cycles WHERE domainname = 'retry.com'")->fetchColumn() === null,
        'Failed delivery is not marked sent');
    $pdo->exec("UPDATE domain_renewal_cycles SET notice_retry_at = UTC_TIMESTAMP(6) WHERE domainname = 'retry.com'");
    $job->run();
    $job->run();
    check(count($mail['retry.com']) === 1 && count($mail['weekly.com']) === 1 && count($mail['expired.com']) === 1,
        'SMTP retries succeed once and existing notices are not duplicated');

    // A renewal or contact change may complete after selecting the batch.
    $add('first.com', $thick, $owner, 365, $expired);
    $add('changed.com', $thick, $owner, 372, $week);
    $add('paid.com', $thick, $owner, 372, $week);
    $race = new DomainRenewals($pdo, static function (PHPMailer $message) use ($pdo, &$mail): bool {
        $domain = substr($message->Subject, strrpos($message->Subject, ' · ') + 4);
        $mail[$domain][] = [$message->getToAddresses()[0][0], $message->Body];
        if ($domain === 'first.com') {
            $pdo->exec("UPDATE one_registration_snapshots SET registrar_expires_at = UTC_TIMESTAMP(6) + INTERVAL 1 YEAR
                WHERE domain_name = 'paid.com'");
            $pdo->exec("UPDATE one_registration_snapshots SET registrant_email = 'changed@example.test'
                WHERE domain_name = 'changed.com'");
        }
        return true;
    }, static function (array $log): void {});
    $race->run();
    check(!isset($mail['paid.com']) && $mail['changed.com'][0][0] === 'changed@example.test',
        'The paid term and registrant are checked again immediately before sending');

    $_ENV['PLATFORM_MODE'] = 'reseller';
    $add('monthly-resale.com', $thin, $owner, 395, $month);
    $pdo->exec("UPDATE one_registration_snapshots SET thin_registrant = 'contact' WHERE domain_name = 'monthly-resale.com'");
    $add('weekly-resale.com', $thick, $owner, 372, $week);
    $add('expired-resale.com', $thick, $suspended, 365, $expired, 'holder@example.test', 'deleted');
    $add('muted.uk', $thick, $owner, 7, null);
    $job->run();
    check($mail['monthly-resale.com'][0][0] === 'holder@example.test' && str_contains($mail['monthly-resale.com'][0][1], $month)
        && $mail['weekly-resale.com'][0][0] === 'holder@example.test' && !str_contains($mail['weekly-resale.com'][0][1], $_ENV['PANEL_ORIGIN']),
        'Reseller opt-out cannot suppress gTLD registrant notices or send holders to the reseller panel');
    check($mail['expired-resale.com'][0][0] === 'holder@example.test' && str_contains($mail['expired-resale.com'][0][1], 'restore')
        && (int)$pdo->query("SELECT COUNT(*) FROM one_registrar_notifications WHERE domain = 'expired-resale.com'
            AND type = 'errp_expired' AND recipient = 'holder@example.test'")->fetchColumn() === 1,
        'Reseller mode archives the post-expiry notice and gives the registrant recovery instructions');
    check(!isset($mail['muted.uk']), 'Reseller opt-out still suppresses ccTLD account reminders');
    $pdo->prepare('UPDATE resellers SET renewal_reminders = 1 WHERE id = ?')->execute([$owner]);
    $job->run();
    check($mail['muted.uk'][0][0] === 'active@example.test' && count($mail['weekly-resale.com']) === 1
        && !isset($mail['missing.com']) && !isset($mail['no-contact.com']) && !isset($mail['renewed.com']),
        'Account reminders resume only outside gTLD scope, without duplicates or fallback for missing registrant data');
} finally {
    $admin->exec("DROP DATABASE `$db`");
}
