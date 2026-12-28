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

use Namingo\ResellerApi\{ApiException, Crypto, Db, EppWorker, Ledger, Lifecycle, RegistrationFeed, Util, ValidationEpp};

$root = dirname(__DIR__);
require $root . '/vendor/autoload.php';
$dsn = getenv('TEST_MYSQL_DSN') ?: 'mysql:host=127.0.0.1;port=3306';
$user = getenv('TEST_MYSQL_USER') ?: 'root';
$password = getenv('TEST_MYSQL_PASSWORD') ?: '';
$options = [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC, PDO::ATTR_EMULATE_PREPARES => false];
$admin = new PDO($dsn, $user, $password, $options);
$db = 'one_validation_' . bin2hex(random_bytes(6));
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
    $makeState = static function (string $name, bool $overdue = true) use ($pdo, $owner, $registry): int {
        $stmt = $pdo->prepare('SELECT automation_id FROM one_registration_snapshots WHERE domain_name = ?');
        $stmt->execute([$name]);
        $id = $stmt->fetchColumn();
        if ($id === false) {
            $pdo->prepare("INSERT INTO object_ownership (registry_id, object_type, object_name, reseller_id, active)
                VALUES (?, 'domain', ?, ?, 1)")->execute([$registry, $name, $owner]);
            $pdo->prepare("INSERT INTO one_registration_snapshots (registry_id, domain_name, reseller_id, creation_date, registrar_expires_at,
                registrant_name, registrant_email, registrant_country)
                VALUES (?, ?, ?, UTC_TIMESTAMP(6) - INTERVAL 16 DAY, UTC_TIMESTAMP(6) + INTERVAL 1 YEAR, 'Holder', 'holder@example.test', 'BG')")
                ->execute([$registry, $name, $owner]);
            $id = $pdo->lastInsertId();
        }
        $stmt = $pdo->prepare('SELECT * FROM one_registration_feed WHERE automation_id = ?');
        $stmt->execute([$id]);
        $hash = ValidationEpp::registrantHash($stmt->fetch());
        $pdo->prepare("INSERT INTO domain_validation (backend, domain_id, domain_name, verification_key, contact_data_hash,
            registrant_data_hash, trigger_type, triggered_at, deadline_at)
            VALUES ('ONE', ?, ?, ?, ?, ?, 'registration', UTC_TIMESTAMP(6) - INTERVAL 16 DAY,
                UTC_TIMESTAMP(6) + INTERVAL ? DAY)")
            ->execute([$id, $name, 'ONE:' . $id, $hash, $hash, $overdue ? -1 : 1]);
        return (int)$pdo->lastInsertId();
    };
    $state = $makeState('owned.com');
    $flag = static function (int $id, string $field) use ($pdo): int {
        return (int)$pdo->query("SELECT {$field} FROM domain_validation WHERE id = " . $id)->fetchColumn();
    };
    $fake = new class {
        public array $statuses = ['clientTransferProhibited'];
        public array $writes = [];
        public string $sponsor = 'our-registrar';
        public function domainInfo(array $params): array {
            return ['code'=>1000, 'name'=>$params['domainname'], 'clID'=>$this->sponsor,
                'status'=>$this->statuses, 'authInfo'=>'private'];
        }
        public function domainUpdateStatus(array $params): array {
            $this->writes[] = [$params['command'],$params['status']];
            $this->statuses = $params['command'] === 'add' ? [...$this->statuses,$params['status']]
                : array_values(array_diff($this->statuses,[$params['status']]));
            return ['code'=>1000];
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
        $result = ValidationEpp::execute($pdo, $fake, 'our-registrar', $job, $request, $attempted);
        Ledger::completeJob($pdo, $job['id'], Lifecycle::status($job['command'], $request['params'], $result), $result, $result['code'] ?? null);
        return ValidationEpp::result($pdo, $job['id']);
    };
    $req = Util::uuid();
    $first = ValidationEpp::queue($pdo, $state, $req, 'add', 'clientHold');
    check($first['status'] === 'queued' && ValidationEpp::queue($pdo, $state, $req, 'add', 'clientHold')['existing'],
        'Trusted status operation uses the durable existing queue and idempotency even for a suspended customer without grants');
    check(Ledger::fetchJob($pdo,$first['job_id'])['price'] === '0.0000', 'Validation operations are free');
    $result = $execute($first);
    check($result['result']['validation_changed'] && $flag($state,'client_hold_added') === 1
        && in_array('clientHold',$fake->statuses,true), 'Confirmed hold is owned before the domain reservation is released');
    $result = $execute(ValidationEpp::queue($pdo,$state,Util::uuid(),'add','clientTransferProhibited'));
    check(!$result['result']['validation_changed'] && $flag($state,'client_transfer_prohibited_added') === 0,
        'Pre-existing transfer lock is not claimed by validation');
    denied(fn () => ValidationEpp::queue($pdo,$state,Util::uuid(),'rem','clientTransferProhibited'),
        'validation_status_not_owned','Validation cannot remove a pre-existing lock');
    $pdo->prepare("UPDATE resellers SET status='active' WHERE id=?")->execute([$owner]);
    $pdo->prepare("INSERT INTO reseller_registries (reseller_id,registry_id) VALUES (?,?)")->execute([$owner,$registry]);
    $pdo->prepare("INSERT INTO reseller_tlds (reseller_id,registry_id,tld) VALUES (?,?,'com')")->execute([$owner,$registry]);
    denied(fn () => Ledger::createJob($pdo,$owner,$registry,'domain.update_status','validation-forged-' . Util::uuid(),
        ['domainname'=>'owned.com','command'=>'rem','status'=>'clientTransferProhibited']),
        'validation_status_protected','Ordinary customer/API requests cannot bypass an overdue validation lock with a forged key');
    $pdo->exec("UPDATE domain_validation SET status='verified', verified_at=UTC_TIMESTAMP(6) WHERE id=$state");
    denied(fn () => Ledger::createJob($pdo,$owner,$registry,'domain.update_status','ordinary-' . Util::uuid(),
        ['domainname'=>'owned.com','command'=>'rem','status'=>'clientHold']),
        'validation_status_protected','Owned hold remains protected until the restoration job settles');
    $execute(ValidationEpp::queue($pdo,$state,Util::uuid(),'rem','clientHold'));
    check($flag($state,'client_hold_added') === 0 && $fake->statuses === ['clientTransferProhibited'],
        'Restoration removes only validation-owned status');
    $ordinary = Ledger::createJob($pdo,$owner,$registry,'domain.update_status','ordinary-' . Util::uuid(),
        ['domainname'=>'owned.com','command'=>'rem','status'=>'clientTransferProhibited']);
    Ledger::completeJob($pdo,$ordinary['job_id'],'succeeded',['code'=>1000],1000);
    check($ordinary['status'] === 'queued', 'Verified customer retains control of a pre-existing transfer lock');
    $info = $execute(ValidationEpp::queue($pdo,$state,Util::uuid(),'info'));
    check($info['result']['status'] === ['clientTransferProhibited'] && !isset($info['result']['authInfo']),
        'Read operations expose live statuses without authInfo');
    denied(fn () => ValidationEpp::result($pdo,$ordinary['job_id']),'validation_job_not_found','Bridge cannot expose ordinary jobs');

    $fresh = $makeState('fresh.com',false);
    denied(fn () => ValidationEpp::queue($pdo,$fresh,Util::uuid(),'add','clientHold'),'validation_changed','A challenge before its deadline cannot suspend a domain');
    $stale = $makeState('changed.com');
    $queued = ValidationEpp::queue($pdo,$stale,Util::uuid(),'add','clientHold');
    $pdo->exec("UPDATE one_registration_snapshots SET registrant_email='new@example.test' WHERE domain_name='changed.com'");
    (new ReflectionProperty(Db::class, 'pdo'))->setValue(null,$pdo);
    $process = EppWorker::process($queued['job_id']);
    check($process['status'] === 'rejected' && $flag($stale,'client_hold_added') === 0,
        'Actual worker rechecks the exact registrant before any network connection');
    $cc = $makeState('excluded.uk');
    denied(fn () => ValidationEpp::queue($pdo,$cc,Util::uuid(),'info'),'validation_domain_not_found','ccTLDs are outside the validation bridge');
    $_ENV['PLATFORM_MODE'] = 'reseller';
    denied(fn () => ValidationEpp::queue($pdo,$state,Util::uuid(),'info'),'validation_unavailable','Bridge is inactive by default in reseller mode');
    $_ENV['RESELLER_REGISTRANT_SERVICES'] = 'true';
    $info = $execute(ValidationEpp::queue($pdo,$state,Util::uuid(),'info'));
    check($info['status'] === 'succeeded', 'Opted-in reseller mode can queue and retrieve a validation job');
    $_ENV['RESELLER_REGISTRANT_SERVICES'] = 'false';
    $_ENV['PLATFORM_MODE'] = 'registrar';
    $foreign = $makeState('foreign.com');
    $queued = ValidationEpp::queue($pdo,$foreign,Util::uuid(),'add','clientHold');
    $fake->sponsor = 'different-registrar';
    denied(fn () => $execute($queued),'validation_registry_unconfirmed','Registry sponsorship is checked before writing');
    Ledger::completeJob($pdo,$queued['job_id'],'rejected',['error'=>'validation_registry_unconfirmed'],null);
    $fake->sponsor = 'our-registrar';
    check($flag($foreign,'client_hold_added') === 0,'Unconfirmed sponsorship cannot claim a hold');
    // Completion must retain ownership if Registrar has opened a new challenge meanwhile.
    $superseded = $makeState('superseded.com');
    $fake->statuses = ['ok'];
    $queued = ValidationEpp::queue($pdo,$superseded,Util::uuid(),'add','clientHold');
    [$pending, $request] = $start($queued);
    $attempted = false;
    $confirmed = ValidationEpp::execute($pdo,$fake,'our-registrar',$pending,$request,$attempted);
    $pdo->exec("UPDATE domain_validation SET is_current = NULL WHERE id=$superseded");
    $replacement = $makeState('superseded.com',false);
    Ledger::completeJob($pdo,$pending['id'],'succeeded',$confirmed,1000);
    check($flag($replacement,'client_hold_added') === 1 && $flag($superseded,'client_hold_added') === 0,
        'Confirmed status ownership follows the replacement current validation state');
    $fake->statuses = ['ok'];
    $pdo->exec("UPDATE domain_validation SET status='verified', verified_at=UTC_TIMESTAMP(6) WHERE id=$replacement");
    $result = $execute(ValidationEpp::queue($pdo,$replacement,Util::uuid(),'rem','clientHold'));
    check(!$result['result']['validation_changed'] && $flag($replacement,'client_hold_added') === 0,
        'Restoration clears ownership when the validation-owned hold is already absent');
    $unknown = $makeState('unknown.com');
    $queued = ValidationEpp::queue($pdo,$unknown,Util::uuid(),'add','clientHold');
    [$job, $request] = $start($queued);
    $attempted = false;
    ValidationEpp::execute($pdo,$fake,'our-registrar',$job,$request,$attempted);
    // Simulate a lost EPP response after the registry applied the status.
    Ledger::completeJob($pdo,$queued['job_id'],'unknown',['error'=>'registry_command_failed'],null);
    check($attempted && in_array('clientHold',$fake->statuses,true) && $flag($unknown,'client_hold_added') === 0 && ValidationEpp::result($pdo,$queued['job_id'])['status'] === 'unknown',
        'Uncertain writes do not claim status ownership');
    denied(fn () => ValidationEpp::queue($pdo,$unknown,Util::uuid(),'add','clientHold'),'object_busy','Uncertain write is not replayed');
    Ledger::resolveUnknown($pdo,$queued['job_id'],'charge');
    $result = ValidationEpp::result($pdo,$queued['job_id']);
    check($result['status'] === 'succeeded' && $result['epp_code'] === 1000 && $result['result']['code'] === 1000
        && $result['result']['validation_changed'] === true && $flag($unknown,'client_hold_added') === 1,
        'Confirmed unknown suspension claims the hold and exposes the successful outcome');
    $pdo->exec("UPDATE domain_validation SET status='verified', verified_at=UTC_TIMESTAMP(6) WHERE id=$unknown");
    // A restoration can also lose its confirmation.
    $queued = ValidationEpp::queue($pdo,$unknown,Util::uuid(),'rem','clientHold');
    [$job, $request] = $start($queued);
    $attempted = false;
    ValidationEpp::execute($pdo,$fake,'our-registrar',$job,$request,$attempted);
    Ledger::completeJob($pdo,$queued['job_id'],'unknown',['error'=>'registry_command_failed'],null);
    Ledger::resolveUnknown($pdo,$queued['job_id'],'charge');
    $result = ValidationEpp::result($pdo,$queued['job_id']);
    check($result['result']['validation_changed'] === true && $flag($unknown,'client_hold_added') === 0
        && !in_array('clientHold',$fake->statuses,true), 'Confirmed unknown restoration clears ownership');
    $preexisting = $makeState('preexisting.com');
    $fake->statuses = ['clientHold'];
    $queued = ValidationEpp::queue($pdo,$preexisting,Util::uuid(),'add','clientHold');
    [$job, $request] = $start($queued);
    $attempted = false;
    ValidationEpp::execute($pdo,$fake,'our-registrar',$job,$request,$attempted);
    Ledger::completeJob($pdo,$queued['job_id'],'unknown',['error'=>'worker_interrupted'],null);
    Ledger::resolveUnknown($pdo,$queued['job_id'],'charge');
    $result = ValidationEpp::result($pdo,$queued['job_id']);
    check(!$attempted && $result['result']['validation_changed'] === false && $flag($preexisting,'client_hold_added') === 0,
        'Reconciliation of a no-op does not claim a pre-existing hold');
    $interrupted = $makeState('interrupted.com');
    $queued = ValidationEpp::queue($pdo,$interrupted,Util::uuid(),'add','clientHold');
    $start($queued);
    Ledger::completeJob($pdo,$queued['job_id'],'unknown',['error'=>'worker_interrupted'],null);
    Ledger::resolveUnknown($pdo,$queued['job_id'],'charge');
    check(ValidationEpp::result($pdo,$queued['job_id'])['result']['validation_changed'] === false
        && $flag($interrupted,'client_hold_added') === 0, 'Interrupted preflight does not claim an existing hold');
    $rejected = $makeState('rejected.com');
    $fake->statuses = ['ok'];
    $queued = ValidationEpp::queue($pdo,$rejected,Util::uuid(),'add','clientTransferProhibited');
    [$job, $request] = $start($queued);
    $attempted = false;
    ValidationEpp::execute($pdo,$fake,'our-registrar',$job,$request,$attempted);
    // The registry did not retain the requested lock.
    $fake->statuses = ['ok'];
    Ledger::completeJob($pdo,$queued['job_id'],'unknown',['error'=>'registry_command_failed'],null);
    Ledger::resolveUnknown($pdo,$queued['job_id'],'release');
    check(ValidationEpp::result($pdo,$queued['job_id'])['status'] === 'rejected'
        && $flag($rejected,'client_transfer_prohibited_added') === 0, 'Rejected unknown writes do not claim ownership');
    $execute(ValidationEpp::queue($pdo,$rejected,Util::uuid(),'add','clientTransferProhibited'));
    $pdo->exec("UPDATE domain_validation SET status='verified', verified_at=UTC_TIMESTAMP(6) WHERE id=$rejected");
    $queued = ValidationEpp::queue($pdo,$rejected,Util::uuid(),'rem','clientTransferProhibited');
    [$job, $request] = $start($queued);
    $attempted = false;
    ValidationEpp::execute($pdo,$fake,'our-registrar',$job,$request,$attempted);
    $fake->statuses = ['clientTransferProhibited'];
    Ledger::completeJob($pdo,$queued['job_id'],'unknown',['error'=>'registry_command_failed'],null);
    Ledger::resolveUnknown($pdo,$queued['job_id'],'release');
    check($flag($rejected,'client_transfer_prohibited_added') === 1, 'Rejected restoration retains validation ownership');
    $ordinaryUnknown = Ledger::createJob($pdo,$owner,$registry,'domain.update_status','ordinary-' . Util::uuid(),
        ['domainname'=>'owned.com','command'=>'rem','status'=>'clientTransferProhibited']);
    Ledger::completeJob($pdo,$ordinaryUnknown['job_id'],'unknown',['error'=>'registry_command_failed'],null);
    Ledger::resolveUnknown($pdo,$ordinaryUnknown['job_id'],'charge');
    $ordinaryResult = Ledger::fetchJob($pdo,$ordinaryUnknown['job_id']);
    check($ordinaryResult['status'] === 'succeeded' && $ordinaryResult['epp_code'] === null
        && $ordinaryResult['result']['manual_resolution'] === 'charge' && !isset($ordinaryResult['result']['validation_changed']),
        'Ordinary job reconciliation remains unchanged');

    // Use the same token format, verification key and hash contract as Registrar PR #69.
    $confirmed = $makeState('confirmed.com');
    $shared = $makeState('shared.com');
    $deferred = $makeState('deferred.com');
    $changed = $makeState('new-holder.com');
    $ambiguous = $makeState('ambiguous.com');
    $deleted = $makeState('deleted.com');
    $missingCreation = $makeState('missing-creation.com');
    $ccToken = $makeState('cc-token.uk');
    $states = [$confirmed, $shared, $deferred, $changed, $ambiguous, $deleted, $missingCreation, $ccToken];
    $hash = $pdo->query("SELECT registrant_data_hash FROM domain_validation WHERE id=$confirmed")->fetchColumn();
    $key = 'ONE:' . $owner . ':' . $hash;
    $token = $confirmed . '.' . hash_hmac('sha256', "ONE-validation:{$confirmed}:{$key}:{$hash}", random_bytes(32));
    $tokenHash = hash('sha256', $token);
    $issue = $pdo->prepare("UPDATE domain_validation SET verification_key=?, token_hash=?, token_issued_at=UTC_TIMESTAMP(6) WHERE id=?");
    foreach ($states as $id) {
        $issue->execute([$key, $tokenHash, $id]);
    }
    $pdo->exec("UPDATE domain_validation SET status='suspended', client_hold_added=1 WHERE id=$confirmed");
    $pdo->exec("UPDATE one_registration_snapshots SET registrar_expires_at=NULL WHERE domain_name='deferred.com'");
    $pdo->exec("UPDATE one_registration_snapshots SET creation_date=NULL WHERE domain_name='missing-creation.com'");
    $pdo->exec("UPDATE one_registration_snapshots SET registrant_email='new@example.test' WHERE domain_name='new-holder.com'");
    $pdo->exec("UPDATE object_ownership SET domain_state='deleted' WHERE object_name='deleted.com'");
    $other = Util::uuid();
    $pdo->prepare("INSERT INTO registries (id,name,profile,config_nonce,config_cipher) VALUES (?,'Other','generic',?,?)")
        ->execute([$other,$nonce,$cipher]);
    $pdo->prepare("INSERT INTO object_ownership (registry_id,object_type,object_name,reseller_id,active)
        VALUES (?,'domain','ambiguous.com',?,1)")->execute([$other,$owner]);
    $stateStatus = static function (int $id) use ($pdo): string {
        return $pdo->query('SELECT status FROM domain_validation WHERE id=' . $id)->fetchColumn();
    };
    $jobs = (int)$pdo->query('SELECT COUNT(*) FROM epp_jobs')->fetchColumn();
    check(!ValidationEpp::confirmToken($pdo, 'invalid') && !ValidationEpp::confirmToken($pdo, ['token'=>$token])
        && !ValidationEpp::confirmToken($pdo, $confirmed . '.' . str_repeat('0',64))
        && !ValidationEpp::confirmToken($pdo, $shared . '.' . explode('.', $token)[1]),
        'Malformed, forged and wrong-origin confirmation tokens are rejected');
    $_ENV['PLATFORM_MODE'] = 'reseller';
    check(!ValidationEpp::confirmToken($pdo, $token) && $stateStatus($confirmed) === 'suspended',
        'Public confirmation is inactive by default in reseller mode');
    $_ENV['RESELLER_REGISTRANT_SERVICES'] = 'true';
    denied(fn () => ValidationEpp::protect($pdo, $registry, $owner, 'confirmed.com', 'domain.update_status',
        ['command'=>'rem','status'=>'clientHold']), 'validation_status_protected', 'Reseller mode protects validation holds');
    $pdo->exec("UPDATE resellers SET status='suspended' WHERE id='$owner'");
    check(ValidationEpp::confirmToken($pdo, $token) && $stateStatus($confirmed) === 'verified'
        && $stateStatus($shared) === 'verified', 'One exact shared challenge verifies eligible domains even for a suspended account');
    $_ENV['RESELLER_REGISTRANT_SERVICES'] = 'false';
    $_ENV['PLATFORM_MODE'] = 'registrar';
    check($pdo->query("SELECT verification_method FROM domain_validation WHERE id=$confirmed")->fetchColumn() === 'email'
        && $flag($confirmed,'client_hold_added') === 1 && (int)$pdo->query('SELECT COUNT(*) FROM epp_jobs')->fetchColumn() === $jobs,
        'Confirmation records verification only; restoration remains the responsibility of scheduled automation');
    check($stateStatus($deferred) === 'pending' && $stateStatus($missingCreation) === 'pending'
        && $stateStatus($changed) === 'pending' && $stateStatus($ambiguous) === 'pending'
        && $stateStatus($deleted) === 'pending' && $stateStatus($ccToken) === 'pending',
        'Missing expiry or creation date, changed contact, ambiguous owner, deleted domain and an unenrolled ccTLD cannot be confirmed');
    check(!ValidationEpp::confirmToken($pdo,$token), 'Replay cannot verify an already verified or otherwise ineligible challenge');
    $pdo->exec("UPDATE one_registration_snapshots SET registrar_expires_at=UTC_TIMESTAMP(6)+INTERVAL 1 YEAR WHERE domain_name='deferred.com'");
    check(ValidationEpp::confirmToken($pdo,$token) && $stateStatus($deferred) === 'verified',
        'An unresolved eligible member may use the original shared link after feed recovery');
    check(!ValidationEpp::confirmToken($pdo,$token), 'Fully confirmed eligible members cannot be replayed');
    $fake->statuses = ['clientHold','clientTransferProhibited'];
    $execute(ValidationEpp::queue($pdo,$confirmed,Util::uuid(),'rem','clientHold'));
    check($flag($confirmed,'client_hold_added') === 0 && $fake->statuses === ['clientTransferProhibited'],
        'After confirmation the existing queue restores only validation-owned statuses');

    // If the original state is superseded, a still-current member can confirm its exact shared challenge.
    $origin = $makeState('origin.com');
    $member = $makeState('member.com');
    $token = $origin . '.' . hash_hmac('sha256', "ONE-validation:{$origin}:{$key}:{$hash}", random_bytes(32));
    $issue->execute([$key,hash('sha256',$token),$origin]);
    $issue->execute([$key,hash('sha256',$token),$member]);
    $pdo->exec("UPDATE domain_validation SET is_current=NULL, ended_at=UTC_TIMESTAMP(6) WHERE id=$origin");
    check(ValidationEpp::confirmToken($pdo,$token) && $stateStatus($member) === 'verified'
        && $stateStatus($origin) === 'pending', 'A superseded origin cannot itself verify, but a matching unresolved member can');

    $pdo->prepare("INSERT INTO registry_tlds (registry_id, tld, contact_verification_at)
        VALUES (?, 'co.uk', UTC_TIMESTAMP(6))")->execute([$registry]);
    $cc = $makeState('verify.co.uk', false);
    $pdo->exec("UPDATE one_registration_snapshots SET registrar_expires_at=NULL WHERE domain_name='verify.co.uk'");
    $token = $cc . '.' . hash_hmac('sha256', "ONE-validation:{$cc}:{$key}:{$hash}", random_bytes(32));
    $issue->execute([$key, hash('sha256', $token), $cc]);
    $domain = ['registry_id' => $registry, 'object_name' => 'verify.co.uk', 'reseller_id' => $owner];
    $status = ValidationEpp::status($pdo, $domain);
    check($status['status'] === 'pending' && $status['deadline_at'] !== null
        && array_keys($status) === ['status', 'deadline_at', 'verified_at', 'verification_method'],
        'Enrolled ccTLD shows private pending status without an expiry, contact details or token');
    check(ValidationEpp::status($pdo, array_replace($domain, ['reseller_id' => Util::uuid()])) === null
        && ValidationEpp::status($pdo, array_replace($domain, ['object_name' => 'cc-token.uk'])) === null,
        'No status is returned for another owner or an unenrolled suffix');
    denied(fn () => ValidationEpp::queue($pdo, $cc, Util::uuid(), 'add', 'clientHold'),
        'validation_domain_not_found', 'An enrolled ccTLD cannot queue a validation hold');
    check(ValidationEpp::confirmToken($pdo, $token)
        && ValidationEpp::status($pdo, $domain)['verification_method'] === 'email',
        'An enrolled ccTLD can confirm a shared-format email token without expiry data');
    $pdo->exec("UPDATE one_registration_snapshots SET registrant_email='changed@example.test' WHERE domain_name='verify.co.uk'");
    check(ValidationEpp::status($pdo, $domain)['status'] === 'not_started',
        'A changed contact does not display the previous contact’s verification');
} finally {
    $admin->exec("DROP DATABASE `$db`");
}
