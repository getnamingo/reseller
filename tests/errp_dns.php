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

use Namingo\ResellerApi\{ApiException, Crypto, ErrpDnsEpp, Ledger, Lifecycle, RegistrationFeed, Util};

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
$_ENV = array_replace($_ENV, ['PLATFORM_MODE' => 'registrar', 'RESELLER_REGISTRANT_SERVICES' => 'false', 'APP_MASTER_KEY' => 'base64:' . base64_encode(random_bytes(32))]);

function check(bool $condition, string $description): void
{
    if (!$condition) throw new RuntimeException($description);
    echo "OK $description\n";
}
function denied(callable $fn, string $code, string $description): void
{
    try { $fn(); } catch (ApiException $e) {
        check($e->errorCode === $code, $description . ' (' . $e->errorCode . ')');
        return;
    }
    throw new RuntimeException('Expected rejection: ' . $description);
}

try {
    $schema = file_get_contents($root . '/database/schema.sql');
    $pdo->exec($schema);
    $pdo->exec($schema);
    $owner = Util::uuid(); $registry = Util::uuid();
    $pdo->prepare("INSERT INTO resellers (id, username, password_hash, email, status, currency)
        VALUES (?, 'owner', 'fixture', 'owner@example.test', 'suspended', 'EUR')")->execute([$owner]);
    $pdo->prepare("INSERT INTO wallets (reseller_id, currency) VALUES (?, 'EUR')")->execute([$owner]);
    [$nonce, $cipher] = Crypto::encrypt(Util::json(['connection' => ['host' => '127.0.0.1', 'port' => 9, 'timeout' => 3],
        'login' => ['clID' => 'our-registrar', 'pw' => 'fixture']]), 'registry-config:' . $registry);
    $pdo->prepare("INSERT INTO registries (id, name, profile, config_nonce, config_cipher)
        VALUES (?, 'Fixture', 'generic', ?, ?)")->execute([$registry, $nonce, $cipher]);
    foreach (['com','uk'] as $tld) {
        $pdo->prepare("INSERT INTO registry_tlds (registry_id, tld) VALUES (?, ?)")->execute([$registry, $tld]);
    }
    RegistrationFeed::markScope($pdo);
    $seed = static function (string $name) use ($pdo, $owner, $registry): int {
        $pdo->prepare("INSERT INTO object_ownership (registry_id, object_type, object_name, reseller_id, active)
            VALUES (?, 'domain', ?, ?, 1)")->execute([$registry, $name, $owner]);
        $pdo->prepare("INSERT INTO one_registration_snapshots (registry_id, domain_name, reseller_id, creation_date, registrar_expires_at)
            VALUES (?, ?, ?, UTC_TIMESTAMP(6) - INTERVAL 1 YEAR, UTC_TIMESTAMP(6) - INTERVAL 1 DAY)")
            ->execute([$registry, $name, $owner]);
        return (int)$pdo->lastInsertId();
    };
    $id = $seed('owned.com');
    $cc = $seed('excluded.uk');
    $fake = new class {
        public array $ns = ['ns1.test', 'ns2.test'];
        public array $ds = [['keyTag' => 42, 'alg' => 8, 'digestType' => 2, 'digest' => 'AABB']];
        public array $writes = [];
        public string $sponsor = 'our-registrar';
        public function domainInfo(array $params): array {
            return ['code' => 1000, 'name' => $params['domainname'], 'clID' => $this->sponsor,
                'status' => ['ok'], 'ns' => $this->ns, 'dsData' => $this->ds, 'authInfo' => 'private'];
        }
        public function domainUpdateNS(array $params): array {
            $this->writes[] = $params['ns1'];
            $this->ns = [$params['ns1'], $params['ns2']];
            return ['code' => 1000];
        }
        public function domainUpdateDNSSEC(array $params): array {
            $this->writes[] = $params['command'];
            $this->ds = $params['command'] === 'rem' ? [] : [['keyTag' => $params['keyTag_1'], 'alg' => $params['alg_1'],
                'digestType' => $params['digestType_1'], 'digest' => $params['digest_1']]];
            return ['code' => 1000];
        }
    };
    $start = static function (array $created) use ($pdo): array {
        $pdo->prepare("UPDATE epp_jobs SET status = 'processing' WHERE id = ? AND status = 'queued'")->execute([$created['job_id']]);
        $stmt = $pdo->prepare('SELECT * FROM epp_jobs WHERE id = ?'); $stmt->execute([$created['job_id']]);
        $job = $stmt->fetch();
        $request = json_decode(Crypto::decrypt($job['request_nonce'], $job['request_cipher'], 'job-request:' . $job['id']), true);
        return [$job, $request];
    };
    $execute = static function (array $created) use ($pdo, $fake, $start): array {
        [$job, $request] = $start($created);
        $attempted = false;
        $result = ErrpDnsEpp::execute($pdo, $fake, 'our-registrar', $job, $request, $attempted);
        Ledger::completeJob($pdo, $job['id'], Lifecycle::status($job['command'], $request['params'], $result), $result, $result['code'] ?? null);
        return ErrpDnsEpp::result($pdo, $job['id']);
    };
    $name = ['domainname' => 'owned.com'];
    $queue = static fn (int $state, string $command, array $params = []) =>
        ErrpDnsEpp::queue($pdo, $id, $state, Util::uuid(), $command, $name + $params);
    denied(fn () => ErrpDnsEpp::queue($pdo, $cc, 0, Util::uuid(), 'domain.info', ['domainname' => 'excluded.uk']),
        'errp_domain_not_found', 'ccTLDs stay outside ERRP');
    $info = $execute($queue(0, 'domain.info'))['result'];
    check($info['ns'] === $fake->ns && !isset($info['authInfo']), 'Discovery returns DNS data without credentials');
    $_ENV['PLATFORM_MODE'] = 'reseller';
    denied(fn () => $queue(0, 'domain.info'), 'errp_disabled', 'Reseller mode requires opt-in');
    $_ENV['RESELLER_REGISTRANT_SERVICES'] = 'true';

    $state = ['one_owner' => $owner, 'state' => 'pending', 'original_registry_nameservers' => $info['ns'],
        'interruption_nameservers' => ['park1.test', 'park2.test'],
        'expires_at' => $pdo->query("SELECT DATE_FORMAT(registrar_expires_at, '%Y-%m-%d %H:%i:%s')
            FROM one_registration_snapshots WHERE automation_id = $id")->fetchColumn(),
        'dnssec' => ['state' => 'removing', 'original_ds_data' => $info['dsData']]];
    $pdo->prepare("INSERT INTO one_registrar_notifications (domain_id, domain, type, recipient, subject, body, metadata, sent_at)
        VALUES (?, 'owned.com', 'errp_dns', '', '', '', ?, UTC_TIMESTAMP())")->execute([$id, Util::json($state)]);
    $sid = (int)$pdo->lastInsertId();
    $park = ['ns1' => 'park1.test', 'ns2' => 'park2.test'];
    $ds = ['keyTag_1' => 42, 'alg_1' => 8, 'digestType_1' => 2, 'digest_1' => 'AABB'];
    denied(fn () => $queue(0, 'domain.update_ns', $park), 'errp_state_changed', 'Discovery cannot mutate DNS');
    denied(fn () => $queue($sid, 'domain.update_ns', $park + ['ns3' => 'other.test']), 'errp_state_changed', 'Only saved NS allowed');
    denied(fn () => $queue($sid, 'domain.update_dnssec', ['command' => 'rem', 'keyTag_1' => 7] + $ds),
        'errp_state_changed', 'Only saved DS allowed');
    denied(fn () => ErrpDnsEpp::protect($pdo, $registry, $owner, 'owned.com', 'domain.update_ns'),
        'errp_dns_active', 'Customer DNS changes cannot bypass interruption');
    ErrpDnsEpp::protect($pdo, $registry, $owner, 'owned.com', 'domain.renew');

    $pdo->exec("UPDATE registries SET profile = 'VRSN'");
    $fake->ns = ['changed.test', 'ns2.test'];
    [$job, $request] = $start($queue($sid, 'domain.update_dnssec', ['command' => 'rem'] + $ds));
    $attempted = false;
    denied(fn () => ErrpDnsEpp::execute($pdo, $fake, 'our-registrar', $job, $request, $attempted),
        'errp_dns_changed', 'External delegation changes stop DS removal');
    Ledger::completeJob($pdo, $job['id'], 'rejected', ['error' => 'errp_dns_changed'], null);
    $fake->ns = $info['ns'];
    $execute($queue($sid, 'domain.update_dnssec', ['command' => 'rem'] + $ds));
    $execute($queue($sid, 'domain.update_ns', $park));
    $execute($queue($sid, 'domain.update_ns', $park));
    check($fake->writes === ['rem', 'park1.test'], 'Remove DS first and skip duplicate NS writes on retry');
    [$job, $request] = $start($queue($sid, 'domain.update_ns', $park));
    $pdo->exec("UPDATE one_registration_snapshots SET registrar_expires_at = UTC_TIMESTAMP() + INTERVAL 1 YEAR WHERE automation_id = $id");
    $attempted = false;
    denied(fn () => ErrpDnsEpp::execute($pdo, $fake, 'our-registrar', $job, $request, $attempted),
        'errp_state_changed', 'Renewal cancels queued interruption');
    Ledger::completeJob($pdo, $job['id'], 'rejected', ['error' => 'errp_state_changed'], null);

    $state['state'] = 'interrupted';
    $state['dnssec']['state'] = 'restoring';
    $pdo->prepare('UPDATE one_registrar_notifications SET metadata = ? WHERE id = ?')->execute([Util::json($state), $sid]);
    $execute($queue($sid, 'domain.update_ns', ['ns1' => 'ns1.test', 'ns2' => 'ns2.test']));
    $execute($queue($sid, 'domain.update_dnssec', ['command' => 'add'] + $ds));
    check($fake->writes === ['rem', 'park1.test', 'ns1.test', 'add'] && $fake->ds === $info['dsData'],
        'Restore original delegation before adding DS');
} finally {
    $admin->exec("DROP DATABASE IF EXISTS " . $db);
}
