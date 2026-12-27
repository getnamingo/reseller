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

use Namingo\ResellerApi\{ApiException, EscrowExport, Ledger, Lifecycle, RddsExport, RegistrationFeed, Util};

$root = dirname(__DIR__);
require $root . '/vendor/autoload.php';
$dsn = getenv('TEST_MYSQL_DSN') ?: 'mysql:host=127.0.0.1;port=3306';
$user = getenv('TEST_MYSQL_USER') ?: 'root';
$password = getenv('TEST_MYSQL_PASSWORD') ?: '';
$options = [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC, PDO::ATTR_EMULATE_PREPARES => false];
$admin = new PDO($dsn, $user, $password, $options);
$db = 'one_registration_feed_' . bin2hex(random_bytes(6));
$admin->exec("CREATE DATABASE `$db` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
$pdo = new PDO($dsn . ';dbname=' . $db, $user, $password, $options);
$_ENV = array_replace($_ENV, [
    'PLATFORM_MODE' => getenv('TEST_PLATFORM_MODE') ?: 'registrar',
    'APP_MASTER_KEY' => 'base64:' . base64_encode(random_bytes(32)),
]);

function check(bool $condition, string $description): void
{
    if (!$condition) {
        throw new RuntimeException($description);
    }
    echo "OK $description\n";
}

function readRow(PDO $pdo, string $view, string $name): ?array
{
    $stmt = $pdo->prepare("SELECT * FROM {$view} WHERE domain_name = ?");
    $stmt->execute([$name]);
    return $stmt->fetch() ?: null;
}

try {
    $schema = file_get_contents($root . '/database/schema.sql');
    $pdo->exec($schema);
    $pdo->exec($schema);

    $owner = Util::uuid();
    $thin = Util::uuid();
    $thick = Util::uuid();
    $pdo->prepare("INSERT INTO resellers (id, username, password_hash, currency, display_name, email,
            address, billing_city, billing_postcode, country_code, registrant_state, phone)
        VALUES (?, 'owner', 'unused', 'EUR', 'Account Holder', 'owner@example.test',
            'Owner Street', 'Sofia', '1000', 'BG', 'Sofia', '+359.21234567')")->execute([$owner]);
    $pdo->prepare("INSERT INTO wallets (reseller_id, currency) VALUES (?, 'EUR')")->execute([$owner]);
    foreach ([$thin => 'VRSN', $thick => 'generic'] as $registry => $profile) {
        $pdo->prepare('INSERT INTO registries (id, name, profile, config_nonce, config_cipher)
            VALUES (?, ?, ?, ?, ?)')->execute([$registry, $profile, $profile, str_repeat('x', 24), 'fixture']);
        $pdo->prepare('INSERT INTO reseller_registries (registry_id, reseller_id) VALUES (?, ?)')
            ->execute([$registry, $owner]);
        foreach (['com', 'uk'] as $tld) {
            $pdo->prepare('INSERT INTO registry_tlds (registry_id, tld) VALUES (?, ?)')->execute([$registry, $tld]);
            $pdo->prepare('INSERT INTO reseller_tlds (registry_id, reseller_id, tld) VALUES (?, ?, ?)')
                ->execute([$registry, $owner, $tld]);
        }
        foreach (['domain.create', 'domain.renew', 'domain.transfer'] as $command) {
            $pdo->prepare("INSERT INTO registry_prices (registry_id, command, tld, period, amount, currency)
                VALUES (?, ?, 'com', 1, 0, 'EUR')")->execute([$registry, $command]);
        }
        $pdo->prepare("INSERT INTO registry_prices (registry_id, command, tld, period, amount, currency)
            VALUES (?, 'domain.restore', '', 0, 0, 'EUR')")->execute([$registry]);
    }
    RegistrationFeed::markScope($pdo);
    check((int)$pdo->query("SELECT COUNT(*) FROM registry_tlds WHERE escrow_required = TRUE")->fetchColumn() === 2,
        'ASCII gTLD scope is initialized automatically; ccTLD scope stays outside escrow');

    foreach (['thin.com' => $thin, 'thick.com' => $thick, 'gone.com' => $thick, 'external.com' => $thick,
        'foreign.com' => $thick, 'reserved.com' => $thick, 'cc.uk' => $thick, 'deleted.com' => $thin,
        'sparse.com' => $thick] as $domain => $registry) {
        $pdo->prepare('INSERT INTO object_ownership (registry_id, object_type, object_name, reseller_id, active, domain_state, job_id)
            VALUES (?, ?, ?, ?, 1, ?, ?)')->execute([$registry, 'domain', $domain, $owner,
                $domain === 'deleted.com' ? 'deleted' : 'active', $domain === 'reserved.com' ? Util::uuid() : null]);
    }
    $pdo->prepare("INSERT INTO object_ownership (registry_id, object_type, object_name, reseller_id, active)
        VALUES (?, 'contact', 'contact-1', ?, 1)")->execute([$thick, $owner]);

    $calls = [];
    $expires = '2030-07-08T17:15:00Z';
    $dns = 'ns1.example.test';
    $wrongSponsor = false;
    $contactName = 'Registry Contact';
    $connect = static function (array $registry, Closure $run) use (&$calls, &$expires, &$contactName, &$dns, &$wrongSponsor): void {
        $epp = new class($registry['profile'], $calls, $expires, $contactName, $dns, $wrongSponsor) {
            public function __construct(private string $profile, private array &$calls, private string &$expires,
                private string &$contactName, private string &$dns, private bool &$wrongSponsor) {}
            public function domainInfo(array $request): array
            {
                $name = $request['domainname'];
                $this->calls[] = $name;
                if ($name === 'gone.com') {
                    return ['code' => 2303];
                }
                return ['code' => 1000, 'name' => $name, 'clID' => $name === 'foreign.com'
                        || ($name === 'external.com' && $this->wrongSponsor) ? 'someone-else' : 'registrar',
                    'roid' => 'REG-DOMAIN', 'crDate' => '2021-07-08T17:15:00Z', 'exDate' => $this->expires,
                    'registrant' => $this->profile === 'VRSN' ? '' : 'CONTACT-1', 'status' => ['ok'],
                    'ns' => [$this->dns], 'dsData' => [['keyTag' => 62, 'alg' => 13, 'digestType' => 2, 'digest' => 'AABB']],
                    'authInfo' => 'do-not-publish'];
            }
            public function contactInfo(array $request): array
            {
                if ($this->profile === 'VRSN') {
                    throw new RuntimeException('A thin registry must never be queried for contacts.');
                }
                return ['code' => 1000, 'id' => $request['contact'], 'clID' => 'registrar', 'name' => $this->contactName,
                    'org' => 'Registry Company', 'street1' => 'Registry Street', 'city' => 'Sofia', 'state' => 'Sofia',
                    'postal' => '1000', 'country' => 'BG', 'voice' => '+359.21234568', 'email' => 'holder@example.test',
                    'authInfo' => 'never-publish'];
            }
        };
        $run($epp, 'registrar');
    };

    RegistrationFeed::sync($pdo, $connect);
    $holder = ['name' => 'End Holder', 'org' => 'Holder Ltd', 'street1' => 'Customer Street',
        'city' => 'Plovdiv', 'state' => 'Plovdiv', 'postal' => '4000', 'country' => 'bg',
        'voice' => '+359.32123456', 'email' => 'end@example.test'];
    check(readRow($pdo, 'one_escrow_domains', 'thin.com')['registrant_email'] === null,
        'Legacy thin registrations never silently inherit reseller details');
    $pdo->beginTransaction();
    RegistrationFeed::storeThinRegistrant($pdo, $thin, 'thin.com', $owner, $holder);
    RegistrationFeed::storeThinRegistrant($pdo, $thin, 'deleted.com', $owner, 'account');
    $pdo->commit();
    // Exercise the private export against the real registration feed, then restore the lifecycle fixtures.
    $token = bin2hex(random_bytes(32));
    $bearer = 'Bearer ' . $token;
    $_ENV['ESCROW_API_IANA_ID'] = '1234';
    $_ENV['ESCROW_API_TOKEN_SHA256'] = hash('sha256', $token);
    $reject = static function (Closure $call, string $code): void {
        try {
            $call();
        } catch (ApiException $e) {
            check($e->errorCode === $code, "Private export rejected with $code");
            return;
        }
        throw new RuntimeException("Expected $code");
    };
    $mode = $_ENV['PLATFORM_MODE'];
    $_ENV['PLATFORM_MODE'] = 'invalid';
    $reject(fn () => EscrowExport::authorize($bearer, true), 'not_found');
    $_ENV['PLATFORM_MODE'] = $mode;
    $reject(fn () => EscrowExport::authorize($bearer, false), 'not_found');
    $reject(fn () => EscrowExport::authorize(null, true), 'unauthorized');
    $reject(fn () => EscrowExport::authorize('Bearer ' . Util::token(), true), 'unauthorized');
    $reject(fn () => EscrowExport::authorize('Bearer ' . bin2hex(random_bytes(32)), true), 'unauthorized');
    $iana = EscrowExport::authorize($bearer, true);

    $rddsToken = bin2hex(random_bytes(32));
    $rddsBearer = 'Bearer ' . $rddsToken;
    $_ENV['RDDS_API_IANA_ID'] = '1234';
    $_ENV['RDDS_API_TOKEN_SHA256'] = hash('sha256', $rddsToken);
    foreach (['reseller', 'registrar'] as $platform) {
        $_ENV['PLATFORM_MODE'] = $platform;
        check(EscrowExport::authorize($bearer, true) === 1234 && RddsExport::authorize($rddsBearer, true) === 1234,
            "Both private feeds accept their dedicated credentials in {$platform} mode");
    }
    $_ENV['PLATFORM_MODE'] = $mode;
    $reject(fn () => RddsExport::authorize($rddsBearer, false), 'not_found');
    $reject(fn () => RddsExport::authorize(null, true), 'unauthorized');
    $reject(fn () => RddsExport::authorize($bearer, true), 'unauthorized');
    $reject(fn () => EscrowExport::authorize($rddsBearer, true), 'unauthorized');
    $rddsIana = RddsExport::authorize($rddsBearer, true);
    $_ENV['RDDS_API_TOKEN_SHA256'] = '';
    $reject(fn () => RddsExport::authorize($rddsBearer, true), 'not_found');
    $rdds = static function () use ($pdo, $rddsIana): array {
        $file = RddsExport::snapshot($pdo, $rddsIana, 'rdds-request');
        return json_decode(stream_get_contents($file), true, 32, JSON_THROW_ON_ERROR);
    };
    $_ENV['RDDS_API_RESELLER_NAMES'] = '{}';
    $reject($rdds, 'rdds_incomplete');
    $pdo->beginTransaction();
    $pdo->exec("UPDATE object_ownership SET active = 0 WHERE object_type = 'domain'
        AND object_name NOT IN ('thin.com', 'thick.com', 'deleted.com', 'cc.uk')");
    $pdo->exec("UPDATE resellers SET company = 'Approved Ltd', country_code = 'ca', registrant_state = 'Québec'");
    $pdo->exec("UPDATE one_registration_snapshots SET public_rdds = JSON_SET(public_rdds,
        '$.authInfo', 'private', '$.secureDNS.dsData[0].authInfo', 'private') WHERE domain_name = 'thick.com'");
    check($rdds()['data'][0]['reseller'] === null, 'Company names are private by default');
    $_ENV['RDDS_API_RESELLER_NAMES'] = Util::json([$owner => "Bad\r\nName"]);
    $reject($rdds, 'rdds_configuration');
    $_ENV['RDDS_API_RESELLER_NAMES'] = Util::json([$owner => 'Approved Ltd']);
    $public = $rdds();
    check($public['request_id'] === 'rdds-request' && $public['meta']['version'] === 1
        && $public['meta']['iana'] === 1234 && $public['meta']['count'] === 2
        && array_column($public['data'], 'domain') === ['thick.com', 'thin.com'],
        'RDDS exports active feed domains only, ordered by name');
    $entry = $public['data'][0];
    check($entry['reseller'] === 'Approved Ltd' && $entry['iana'] === 1234
        && $entry['registrarExpirationDate'] === '2030-07-08T17:15:00Z'
        && $entry['public_rdds']['nameservers'] === ['ns1.example.test']
        && $entry['public_rdds']['secureDNS']['dsData'][0]['digest'] === 'AABB'
        && !preg_match('/Account Holder|End Holder|Customer Street|Registry Contact|@|authInfo|reseller_id|registrant_|' . $owner . '/', Util::json($public)),
        'RDDS preserves DNS data and only exposes the approved company name');
    $thinEntry = $public['data'][1];
    check($entry['registrantCountry'] === 'BG' && $entry['registrantState'] === 'Sofia'
        && $thinEntry['registrantCountry'] === 'BG' && $thinEntry['registrantState'] === 'Plovdiv',
        'RDDS uses the registered holder for thick and thin domains');
    check(!array_diff(array_keys($thinEntry), ['domain', 'iana', 'registrarExpirationDate',
        'registrantCountry', 'registrantState', 'reseller', 'public_rdds']),
        'Country and state are the only registrant fields in the RDDS envelope');
    RegistrationFeed::storeThinRegistrant($pdo, $thin, 'thin.com', $owner, 'account');
    $account = $rdds()['data'][1];
    check($account['registrantCountry'] === 'CA' && $account['registrantState'] === 'Québec',
        'Explicit account holders supply their current country and province');
    $pdo->exec("UPDATE resellers SET country_code = '1X', registrant_state = CONCAT('Bad', CHAR(10), 'State')");
    $invalid = $rdds()['data'][1];
    check($invalid['registrantCountry'] === null && $invalid['registrantState'] === null,
        'Invalid country codes and multiline states stay private');
    $pdo->exec("UPDATE resellers SET country_code = 'CA', registrant_state = 'Québec'");
    RegistrationFeed::storeThinRegistrant($pdo, $thin, 'thin.com', $owner, ['state' => ''] + $holder);
    $noState = $rdds()['data'][1];
    check($noState['registrantCountry'] === 'BG' && $noState['registrantState'] === null,
        'A missing state does not inherit the reseller province');
    $pdo->exec("UPDATE one_registration_snapshots SET thin_registrant = NULL WHERE domain_name = 'thin.com'");
    $unknown = $rdds()['data'][1];
    check($unknown['registrantCountry'] === null && $unknown['registrantState'] === null,
        'An unconfirmed holder exposes neither cached nor account location');
    $pdo->exec("UPDATE resellers SET company = 'Changed Ltd'");
    check($rdds()['data'][0]['reseller'] === null, 'Billing edits cannot publish a different name');
    $pdo->exec("UPDATE resellers SET company = 'Approved Ltd', billing_type = 'individual'");
    check($rdds()['data'][0]['reseller'] === null, 'Individuals are never labeled as resellers');
    $pdo->exec("UPDATE resellers SET billing_type = 'company', role = 0");
    check($rdds()['data'][0]['reseller'] === null, 'Administrator names remain private');
    $pdo->prepare("INSERT INTO object_ownership (registry_id, object_type, object_name, reseller_id, active)
        VALUES (?, 'domain', 'thick.com', ?, 1)")->execute([$thin, $owner]);
    $pdo->prepare("INSERT INTO one_registration_snapshots (registry_id, domain_name, reseller_id, public_rdds)
        VALUES (?, 'thick.com', ?, ?)")->execute([$thin, $owner, Util::json($entry['public_rdds'])]);
    $reject($rdds, 'rdds_duplicate');
    $pdo->exec("UPDATE object_ownership SET active = 0 WHERE object_type = 'domain'");
    check($rdds()['meta']['count'] === 0, 'Empty RDDS snapshot is explicit');
    $pdo->rollBack();

    $_ENV['ESCROW_API_TOKEN_SHA256'] = '';
    $reject(fn () => EscrowExport::authorize($bearer, true), 'not_found');
    $export = static function () use ($pdo, $iana): array {
        $file = EscrowExport::snapshot($pdo, $iana, 'test-request');
        return json_decode(stream_get_contents($file), true, 32, JSON_THROW_ON_ERROR);
    };
    $reject($export, 'escrow_incomplete');
    $pdo->beginTransaction();
    $pdo->exec("UPDATE object_ownership SET active = 0 WHERE object_type = 'domain'
        AND object_name NOT IN ('thin.com', 'thick.com', 'deleted.com', 'cc.uk')");
    $reject(fn () => RegistrationFeed::storeThinRegistrant($pdo, $thin, 'thin.com', Util::uuid(), 'account'), 'thin_registrant_unavailable');
    $reject(fn () => RegistrationFeed::storeThinRegistrant($pdo, $thick, 'thick.com', $owner, $holder), 'thin_registrant_unavailable');
    $pdo->exec("UPDATE resellers SET phone = ''");
    $reject(fn () => RegistrationFeed::storeThinRegistrant($pdo, $thin, 'thin.com', $owner, 'account'), 'invalid_thin_registrant');
    $pdo->exec("UPDATE resellers SET phone = '+359.21234567'");
    $snapshot = $export();
    check($snapshot['meta']['count'] === 3 && $snapshot['meta']['iana'] === 1234
        && array_column($snapshot['data'], 'domain') === ['deleted.com', 'thick.com', 'thin.com'],
        'The export includes redemption records, excludes ccTLDs and orders domains');
    $row = $snapshot['data'][1];
    check($row['expiration-date'] === '2030-07-08T17:15:00Z' && $row['iana'] === 1234
        && $row['rt-name'] === 'Registry Contact' && $row['rt-org'] === 'Registry Company'
        && $row['rt-email'] === 'holder@example.test' && $row['bc-name'] === $row['rt-name']
        && $snapshot['data'][2]['rt-name'] === 'End Holder'
        && $snapshot['data'][2]['rt-org'] === 'Holder Ltd' && $snapshot['data'][2]['rt-country'] === 'BG'
        && $snapshot['data'][2]['rt-email'] === 'end@example.test' && $snapshot['data'][2]['bc-name'] === 'End Holder' && count($row) === 13,
        'Named RDE fields preserve registrant data and exclude private EPP attributes');
    RegistrationFeed::storeThinRegistrant($pdo, $thin, 'thin.com', $owner, ['email' => 'corrected@example.test'] + $holder);
    check($export()['data'][2]['rt-email'] === 'corrected@example.test', 'Backfill corrects an existing private snapshot');
    $pdo->prepare("INSERT INTO object_ownership (registry_id, object_type, object_name, reseller_id, active)
        VALUES (?, 'domain', 'thick.com', ?, 1)")->execute([$thin, $owner]);
    $pdo->prepare("INSERT INTO one_registration_snapshots (registry_id, domain_name, reseller_id, registrar_expires_at)
        VALUES (?, 'thick.com', ?, '2030-07-08 17:15:00')")->execute([$thin, $owner]);
    $reject($export, 'escrow_incomplete');
    RegistrationFeed::storeThinRegistrant($pdo, $thin, 'thick.com', $owner, 'account');
    $reject($export, 'escrow_duplicate');
    $pdo->exec("UPDATE object_ownership SET active = 0 WHERE object_type = 'domain'");
    $empty = $export();
    check($empty['data'] === [] && $empty['meta']['count'] === 0, 'An empty portfolio is explicit');
    $pdo->rollBack();

    $thinRow = readRow($pdo, 'one_escrow_domains', 'thin.com');
    check($thinRow['registrar_expires_at'] === '2030-07-08 17:15:00.000000'
        && $thinRow['registrant_email'] === 'end@example.test' && $thinRow['registrant_name'] === 'End Holder',
        'Thin registries get the full expiry from EPP and the holder from the private domain record');
    check(readRow($pdo, 'one_registration_feed', 'thick.com')['registrant_email'] === 'holder@example.test',
        'Thick registries use the reported registry contact');
    check(readRow($pdo, 'one_escrow_domains', 'foreign.com')['registrant_email'] === null
        && readRow($pdo, 'one_escrow_domains', 'gone.com')['registrar_expires_at'] === null
        && !in_array('reserved.com', $calls, true), 'Foreign, missing, and busy domains cannot publish a valid snapshot');
    check(readRow($pdo, 'one_escrow_domains', 'deleted.com')['registrant_email'] === 'owner@example.test'
        && readRow($pdo, 'one_rdds_domains', 'deleted.com') === null, 'Retained redemption data stays in escrow only');
    $published = readRow($pdo, 'one_rdds_domains', 'thick.com')['public_rdds'];
    check(str_contains($published, 'ns1.example.test'), 'Nameservers are published');
    check(!str_contains($published, 'holder@') && !str_contains($published, 'publish') && str_contains($published, 'dsData'),
        'Public snapshot includes DNSSEC while keeping contact details and authInfo private');

    $pdo->prepare("UPDATE resellers SET phone = '+359.21234569' WHERE id = ?")->execute([$owner]);
    check(readRow($pdo, 'one_escrow_domains', 'thin.com')['registrant_phone'] === $holder['voice']
        && readRow($pdo, 'one_escrow_domains', 'deleted.com')['registrant_phone'] === '+359.21234569',
        'Account edits affect only explicitly self-registered domains');

    $expires = '2031-07-08T17:15:00Z';
    $pdo->exec('UPDATE one_registration_snapshots SET next_sync_at = NULL');
    RegistrationFeed::sync($pdo, $connect);
    check(readRow($pdo, 'one_rdds_domains', 'thin.com')['domain_expires_on'] === '2031-07-08'
        && readRow($pdo, 'one_escrow_domains', 'thin.com')['registrar_expires_at'] === '2030-07-08 17:15:00.000000',
        'A later registry auto-renew leaves the established registrar term intact');

    check(readRow($pdo, 'one_escrow_domains', 'thin.com')['registrant_email'] === $holder['email'],
        'Registry refresh preserves the local registrant');

    $create = ['domainname' => 'customer.com', 'period' => 1, 'authInfoPw' => 'fixture-only'];
    $submit = static fn ($value) => Ledger::createJob($pdo, $owner, $thin, 'domain.create', 'customer-test', $create, thinRegistrant: $value);
    $reject(fn () => $submit(null), 'thin_registrant_required');
    $reject(fn () => $submit(['email' => 'wrong'] + $holder), 'invalid_thin_registrant');
    $job = $submit($holder);
    check($submit($holder)['existing'], 'Retries keep the original registrant');
    $reject(fn () => $submit('account'), 'idempotency_conflict');
    $stored = $pdo->prepare('SELECT * FROM epp_jobs WHERE id = ?');
    $stored->execute([$job['job_id']]);
    check(!str_contains(Util::json(\Namingo\ResellerApi\Ownership::params($stored->fetch())), 'end@example.test'),
        'Private holder fields never reach EPP');
    Ledger::completeJob($pdo, $job['job_id'], 'rejected', ['code' => 2302], 2302);
    check(readRow($pdo, 'one_registration_snapshots', 'customer.com') === null, 'Rejected registration removes the local record');

    $finish = static function (string $registry, string $command, array $params, array $result, string $status = 'succeeded') use ($pdo, $owner, $thin, $holder): void {
        $job = Ledger::createJob($pdo, $owner, $registry, $command, 'fixture-' . Util::uuid(), $params,
            thinRegistrant: $registry === $thin && ($command === 'domain.create' || ($params['op'] ?? '') === 'request') ? $holder : null);
        Ledger::completeJob($pdo, $job['job_id'], $status, $result, $result['code'] ?? null);
    };

    $finish($thin, 'domain.create', ['domainname' => 'new.com', 'period' => 1, 'authInfoPw' => 'fixture-only'],
        ['code' => 1000, 'name' => 'new.com', 'exDate' => '2032-01-01T09:45:00Z']);
    check(readRow($pdo, 'one_escrow_domains', 'new.com')['registrar_expires_at'] === '2032-01-01 09:45:00.000000'
        && readRow($pdo, 'one_escrow_domains', 'new.com')['registrant_name'] === $holder['name'],
        'Confirmed registration preserves the expiry returned by the create operation');
    $pending = Ledger::createJob($pdo, $owner, $thin, 'domain.create', 'fixture-' . Util::uuid(),
        ['domainname' => 'slow.com', 'period' => 1, 'authInfoPw' => 'fixture-only'], thinRegistrant: $holder);
    Ledger::completeJob($pdo, $pending['job_id'], 'pending', ['code' => 1001], 1001);
    check(readRow($pdo, 'one_escrow_domains', 'slow.com') === null, 'Pending creates stay out of the escrow inventory');
    $stmt = $pdo->prepare('SELECT * FROM epp_jobs WHERE id = ?');
    $stmt->execute([$pending['job_id']]);
    check(Lifecycle::settle($pdo, $stmt->fetch(), ['code' => 1000, 'name' => 'slow.com', 'clID' => 'registrar',
        'status' => ['ok'], 'exDate' => '2032-01-02T09:45:00Z'], 'registrar')
        && readRow($pdo, 'one_escrow_domains', 'slow.com')['registrar_expires_at'] === '2032-01-02 09:45:00.000000'
        && readRow($pdo, 'one_escrow_domains', 'slow.com')['registrant_email'] === $holder['email'],
        'A reconciled registration seeds the snapshot from the confirmed EPP expiry');
    $finish($thin, 'domain.transfer', ['domainname' => 'gaining.com', 'op' => 'request', 'years' => 1, 'authInfoPw' => 'fixture-only'],
        ['code' => 1000, 'name' => 'gaining.com', 'trStatus' => 'serverApproved', 'exDate' => '2032-03-01T15:30:00Z']);
    check(readRow($pdo, 'one_escrow_domains', 'gaining.com')['registrar_expires_at'] === '2032-03-01 15:30:00.000000'
        && readRow($pdo, 'one_escrow_domains', 'gaining.com')['registrant_email'] === $holder['email'],
        'A completed incoming transfer seeds its registrar expiry');
    $finish($thin, 'domain.transfer', ['domainname' => 'gaining.com', 'op' => 'approve'], ['code' => 1000]);
    check(readRow($pdo, 'one_registration_snapshots', 'gaining.com') === null,
        'An approved outgoing transfer removes its snapshot with ownership');

    $finish($thin, 'domain.renew', ['domainname' => 'thin.com', 'regperiod' => 1],
        ['code' => 1000, 'name' => 'thin.com', 'exDate' => '2032-07-08T17:15:00Z']);
    check(readRow($pdo, 'one_escrow_domains', 'thin.com')['registrar_expires_at'] === '2031-07-08 17:15:00.000000',
        'Confirmed renewal extends the existing registrar term by the requested years');

    $newContact = ['id' => 'CONTACT-1', 'type' => 'int', 'firstname' => 'Changed', 'lastname' => 'Holder',
        'companyname' => '', 'address1' => 'Registry Street', 'address2' => '', 'city' => 'Sofia',
        'state' => 'Sofia', 'postcode' => '1000', 'country' => 'BG', 'fullphonenumber' => '+359.21234568',
        'email' => 'holder@example.test'];
    $finish($thick, 'contact.update', $newContact, ['code' => 1000]);
    check(readRow($pdo, 'one_registration_feed', 'thick.com')['registrant_name'] === null,
        'Successful contact changes invalidate every linked private snapshot');
    $contactName = 'Changed Holder';
    $wrongSponsor = true;
    RegistrationFeed::sync($pdo, $connect);
    check(readRow($pdo, 'one_escrow_domains', 'thick.com')['registrant_name'] === 'Changed Holder',
        'The next registry read restores the updated contact');
    check(readRow($pdo, 'one_escrow_domains', 'external.com')['registrant_email'] === null,
        'A confirmed change of sponsor removes stale escrow contact data');

    $finish($thin, 'domain.delete', ['domainname' => 'thin.com'], ['code' => 1000]);
    check(readRow($pdo, 'one_rdds_domains', 'thin.com') === null
        && readRow($pdo, 'one_escrow_domains', 'thin.com') !== null, 'A soft deletion keeps the escrow inventory intact');
    $finish($thin, 'domain.restore', ['domainname' => 'thin.com'], ['code' => 1000]);
    check(readRow($pdo, 'one_rdds_domains', 'thin.com') !== null
        && readRow($pdo, 'one_escrow_domains', 'thin.com')['registrar_expires_at'] === '2031-07-08 17:15:00.000000',
        'Restoring ownership keeps the existing registrar term');
    $finish($thin, 'domain.delete', ['domainname' => 'thin.com'], ['code' => 1000]);
    $pdo->prepare("DELETE FROM object_ownership WHERE registry_id = ? AND object_type = 'domain' AND object_name = 'thin.com'")
        ->execute([$thin]);
    check(readRow($pdo, 'one_registration_snapshots', 'thin.com') === null, 'Final purge cascades to the private snapshot');

    // A failed registry sorts ahead of a healthy registry and exceeds the global batch limit.
    $failed = min($thin, $thick);
    $healthy = max($thin, $thick);
    $cachedName = $failed === $thin ? 'deleted.com' : 'thick.com';
    $cached = readRow($pdo, 'one_registration_snapshots', $cachedName);
    $pdo->exec('UPDATE one_registration_snapshots SET next_sync_at = UTC_TIMESTAMP(6) + INTERVAL 1 DAY');
    $pdo->prepare('UPDATE one_registration_snapshots SET next_sync_at = UTC_TIMESTAMP(6) - INTERVAL 1 HOUR WHERE domain_name = ?')
        ->execute([$cachedName]);
    $insert = $pdo->prepare("INSERT INTO object_ownership (registry_id, object_type, object_name, reseller_id, active)
        VALUES (?, 'domain', ?, ?, 1)");
    for ($i = 1; $i <= 51; $i++) {
        $insert->execute([$failed, sprintf('backoff-%02d.com', $i), $owner]);
    }
    $insert->execute([$healthy, 'healthy.com', $owner]);
    $attempts = [];
    $unavailable = static function (array $registry, Closure $run) use ($failed, $connect, &$attempts): void {
        $attempts[] = $registry['registry_id'];
        if ($registry['registry_id'] === $failed) {
            throw new RuntimeException('Registry login failed');
        }
        $connect($registry, $run);
    };
    RegistrationFeed::sync($pdo, $unavailable);
    check($attempts === [$failed] && (int)$pdo->query("SELECT COUNT(*) FROM one_registration_snapshots
        WHERE domain_name LIKE 'backoff-%' AND next_sync_at > UTC_TIMESTAMP(6)")->fetchColumn() === 51,
        'Registry login failure backs off every due domain, including those beyond the selected batch');
    $after = readRow($pdo, 'one_registration_snapshots', $cachedName);
    check($after['automation_id'] === $cached['automation_id'] && $after['public_rdds'] === $cached['public_rdds']
        && $after['registrar_expires_at'] === $cached['registrar_expires_at'] && $after['registrant_email'] === $cached['registrant_email'],
        'Backoff preserves the existing registration metadata and stable ID');
    RegistrationFeed::sync($pdo, $unavailable);
    check($attempts === [$failed, $healthy] && readRow($pdo, 'one_rdds_domains', 'healthy.com')['public_rdds'] !== null,
        'Healthy registries progress while the failed registry backs off');
    $pdo->prepare("UPDATE one_registration_snapshots SET next_sync_at = UTC_TIMESTAMP(6) - INTERVAL 1 SECOND
        WHERE registry_id = ? AND domain_name LIKE 'backoff-%'")->execute([$failed]);
    RegistrationFeed::sync($pdo, $connect);
    check(readRow($pdo, 'one_rdds_domains', 'backoff-01.com')['public_rdds'] !== null,
        'Backed-off domains sync once their retry is due and the registry recovers');
} finally {
    $admin->exec("DROP DATABASE `$db`");
}
