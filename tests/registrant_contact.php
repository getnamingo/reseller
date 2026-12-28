<?php

declare(strict_types=1);

use Namingo\ResellerApi\{ApiException, RegistrantContact, Util};
use PHPMailer\PHPMailer\PHPMailer;

require dirname(__DIR__) . '/vendor/autoload.php';
$dsn = getenv('TEST_MYSQL_DSN') ?: 'mysql:host=127.0.0.1;port=3306';
$user = getenv('TEST_MYSQL_USER') ?: 'root';
$password = getenv('TEST_MYSQL_PASSWORD') ?: '';
$options = [PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC,PDO::ATTR_EMULATE_PREPARES=>false];
$server = new PDO($dsn,$user,$password,$options);
$db = 'registrant_relay_' . bin2hex(random_bytes(6));
$server->exec("CREATE DATABASE `$db`");
$pdo = new PDO($dsn . ';dbname=' . $db,$user,$password,$options);
$_ENV = array_replace($_ENV, ['APP_MASTER_KEY'=>'base64:'.base64_encode(random_bytes(32)),
    'PLATFORM_MODE'=>'registrar','RESELLER_REGISTRANT_SERVICES'=>'false','SMTP_HOST'=>'localhost','SMTP_SECURITY'=>'none','SMTP_USERNAME'=>'',
    'PANEL_MAIL_FROM'=>'relay@example.test','PANEL_ORIGIN'=>'https://panel.example.test']);

function check(bool $result, string $description): void
{
    if (!$result) { throw new RuntimeException($description); }
    echo "OK $description\n";
}
function denied(callable $fn, int $status, string $description): ApiException
{
    try { $fn(); } catch (ApiException $e) {
        check($e->httpStatus === $status, $description);
        return $e;
    }
    throw new RuntimeException('Expected rejection: ' . $description);
}

try {
    $pdo->exec(file_get_contents(dirname(__DIR__) . '/database/schema.sql'));
    $owner=Util::uuid(); $other=Util::uuid(); $thick=Util::uuid(); $thin=Util::uuid(); $disabled=Util::uuid();
    $pdo->prepare("INSERT INTO resellers (id,username,password_hash,currency,email,status)
        VALUES (?,'customer','fixture','EUR','account@example.test','suspended'),(?,'other','fixture','EUR','other@example.test','active')")
        ->execute([$owner,$other]);
    $registry=$pdo->prepare('INSERT INTO registries (id,name,profile,config_nonce,config_cipher,enabled) VALUES (?,?,?,\'\',\'\',?)');
    $registry->execute([$thick,'Thick','generic',1]); $registry->execute([$thin,'Thin','VRSN',1]); $registry->execute([$disabled,'Disabled','generic',0]);
    $zone=$pdo->prepare('INSERT INTO registry_tlds (registry_id,tld,escrow_required) VALUES (?, ?, ?)');
    foreach ([$thick,$thin,$disabled] as $id) { $zone->execute([$id,'com',1]); $zone->execute([$id,'uk',0]); }
    $add=static function(string $name,string $registry,?string $email='holder@example.test',bool $feed=true,
        bool $active=true,string $state='active',?string $snapshotOwner=null,bool $hasExpiry=true,?string $job=null) use ($pdo,$owner): void {
        $pdo->prepare("INSERT INTO object_ownership (registry_id,object_type,object_name,reseller_id,active,domain_state,job_id)
            VALUES (?,'domain',?,?,?,?,?)")->execute([$registry,$name,$owner,(int)$active,$state,$job]);
        if ($feed) {
            $pdo->prepare("INSERT INTO one_registration_snapshots (registry_id,domain_name,reseller_id,registrar_expires_at,registrant_email)
                VALUES (?,?,?,IF(?,UTC_TIMESTAMP(6)-INTERVAL 1 DAY,NULL),?)")->execute([$registry,$name,$snapshotOwner??$owner,(int)$hasExpiry,$email]);
        }
    };
    $add('example.com',$thick);
    $add('thin.com',$thin,'stale@example.test');
    $add('xn--bcher-kva.com',$thick,'idn-holder@example.test');
    $add('duplicate.com',$thick); $add('duplicate.com',$disabled,null,false);
    $add('missing.com',$thick,null,false);
    $add('deleted.com',$thick,'holder@example.test',true,true,'deleted');
    $add('pending.com',$thick,'holder@example.test',true,false);
    $add('changed.com',$thick,'old-owner@example.test',true,true,'active',$other);
    $add('invalid-email.com',$thick,'not-an-email');
    $add('missing-email.com',$thick,null);
    $add('missing-expiry.com',$thin,'old@example.test',true,true,'active',null,false);
    $add('busy.com',$thick,'holder@example.test',true,true,'active',null,true,Util::uuid());
    $add('contact-busy.com',$thick);
    $pdo->prepare("UPDATE one_registration_snapshots SET contact_id='busy-contact' WHERE registry_id=? AND domain_name='contact-busy.com'")->execute([$thick]);
    $pdo->prepare("INSERT INTO object_ownership (registry_id,object_type,object_name,reseller_id,active,job_id)
        VALUES (?,'contact','busy-contact',?,1,?)")->execute([$thick,$owner,Util::uuid()]);
    $add('excluded.uk',$thick);
    $add('disabled.com',$disabled);
    $pdo->prepare("INSERT INTO object_ownership (registry_id,object_type,object_name,reseller_id,active)
        VALUES (?,'host','host.com',?,1)")->execute([$thick,$owner]);
    $messages=[];
    $mail=static function (PHPMailer $message) use (&$messages): bool { $messages[]=$message; return true; };
    $input=['domain'=>'example.com','name'=>'Visitor','email'=>'visitor@example.test','message'=>"Hello\n<em>Plain text</em>"];
    $send=static fn (array $overrides=[],string $ip='192.0.2.1') => RegistrantContact::send($pdo,array_replace($input,$overrides),$ip,$mail);

    $_ENV['PLATFORM_MODE']='reseller';
    check(!RegistrantContact::available(), 'Relay disabled by default in reseller mode');
    denied(fn()=>$send(),404,'Direct service cannot send when disabled');
    $_ENV['PLATFORM_MODE']='registrar';
    $_ENV['PANEL_MAIL_FROM']='';
    denied(fn()=>$send(),404,'Missing SMTP sender disables relay');
    $_ENV['PANEL_MAIL_FROM']='relay@example.test';
    check(RegistrantContact::available(), 'Existing SMTP and registrar mode enable relay');
    foreach (["example.com\r\nother.com",'https://example.com','127.0.0.1','localhost',str_repeat('a',64).'.com',[]] as $invalid) {
        denied(fn()=>$send(['domain'=>$invalid]),422,'Invalid domain rejected before SMTP');
    }
    denied(fn()=>$send(['name'=>"Visitor\nHeader: forged"]),422,'Sender name cannot inject headers');
    denied(fn()=>$send(['email'=>"visitor@example.test\r\nBcc: private@example.test"]),422,'Reply-To cannot inject headers');
    denied(fn()=>$send(['email'=>'visitor@example.test,other@example.test']),422,'Only one valid reply address accepted');
    denied(fn()=>$send(['message'=>str_repeat('x',4001)]),422,'Message size limited');
    denied(fn()=>$send(['message'=>[]]),422,'Malformed message rejected');
    check($messages===[],'Rejected requests send no mail');

    $_ENV['PLATFORM_MODE']='reseller';
    $_ENV['RESELLER_REGISTRANT_SERVICES']='true';
    check($send(['domain'=>' EXAMPLE.COM. ','recipient'=>'attacker@example.test'])==='example.com' && count($messages)===1,
        'Relay normalizes domain and ignores submitted recipient overrides');
    $_ENV['PLATFORM_MODE']='registrar';
    $_ENV['RESELLER_REGISTRANT_SERVICES']='false';
    $sent=$messages[0];
    check(array_column($sent->getToAddresses(),0)===['holder@example.test'], 'Thick registry selects actual synchronized registrant, not account email');
    check($sent->From==='relay@example.test' && $sent->Sender==='relay@example.test'
        && array_column(array_values($sent->getReplyToAddresses()),0)===['visitor@example.test'],
        'Mail uses configured registrar From/envelope and validated visitor Reply-To');
    check(str_contains($sent->Subject,'example.com') && str_contains($sent->Body,'Sender (not verified): Visitor <visitor@example.test>')
        && str_contains($sent->Body,'<em>Plain text</em>') && $sent->ContentType === 'text/plain' && !str_contains($sent->Body,'holder@example.test'),
        'Plain text body labels unverified visitor and never discloses recipient');
    $pdo->exec("UPDATE one_registration_snapshots SET thin_registrant='contact', registrant_email='end@example.test' WHERE domain_name='thin.com'");
    $send(['domain'=>'thin.com']);
    check(array_column(end($messages)->getToAddresses(),0)===['end@example.test'], 'Thin registration uses the end registrant, never the reseller account');
    $send(['domain'=>'bücher.com']);
    check(array_column(end($messages)->getToAddresses(),0)===['idn-holder@example.test'] && str_contains(end($messages)->Subject,'xn--bcher-kva.com'),
        'Internationalized names are routed to exact A-label registration');
    check(count($messages)===3, 'Expired but active registrations and suspended customers still receive relay');

    $failureMessage=null;
    foreach (['duplicate.com','missing.com','deleted.com','pending.com','changed.com','invalid-email.com','missing-email.com',
        'missing-expiry.com','busy.com','contact-busy.com','excluded.uk','disabled.com','host.com','unregistered.com'] as $i=>$domain) {
        $e=denied(fn()=>$send(['domain'=>$domain,'email'=>"visitor$i@example.test"],"192.0.2.".($i+10)),404,"Unavailable or ambiguous registration $domain cannot send");
        $failureMessage??=$e->getMessage();
        check($e->getMessage()===$failureMessage && !str_contains($e->getMessage(),'@example.test'),'Ineligible registrations share a non-disclosing response');
    }
    check(count($messages)===3, 'None of the ineligible registrations sends mail');
    $currentError=denied(fn()=>RegistrantContact::send($pdo,array_replace($input,['email'=>'other-sender@example.test']), '192.0.2.99',
        static function (): bool { throw new RuntimeException('SMTP private recipient holder@example.test rejected'); }),503,'SMTP failure is handled');
    check(!str_contains($currentError->getMessage(),'holder@example.test'),'SMTP diagnostics never disclose private address');

    // Independently exercise all existing persistent rate limit buckets.
    for ($i=0;$i<5;$i++) {
        $name="ip$i.com"; $add($name,$thick);
        $send(['domain'=>$name,'email'=>"ip$i@example.test"],'198.51.100.1');
    }
    $add('ip-limit.com',$thick);
    denied(fn()=>$send(['domain'=>'ip-limit.com','email'=>'ip-limit@example.test'],'198.51.100.1'),429,'Per-IP rate limit');
    $add('domain-limit.com',$thick);
    for ($i=0;$i<5;$i++) { $send(['domain'=>'domain-limit.com','email'=>"domain$i@example.test"],"198.51.100.".($i+10)); }
    denied(fn()=>$send(['domain'=>'domain-limit.com','email'=>'domain6@example.test'],'198.51.100.16'),429,'Per-domain rate limit across different senders and IPs');
    for ($i=0;$i<5;$i++) {
        $name="sender$i.com"; $add($name,$thick);
        $send(['domain'=>$name,'email'=>'same-sender@example.test'],"198.51.100.".($i+20));
    }
    $add('sender-limit.com',$thick);
    denied(fn()=>$send(['domain'=>'sender-limit.com','email'=>'same-sender@example.test'],'198.51.100.26'),429,'Per-sender rate limit across different domains and IPs');
    $pdo->exec('UPDATE panel_auth_limits SET attempts=100');
    $add('global-limit.com',$thick);
    denied(fn()=>$send(['domain'=>'global-limit.com','email'=>'global@example.test'],'203.0.113.1'),429,'Global cap across domains');
    check((int)$pdo->query('SELECT COUNT(*) FROM one_registrar_notifications')->fetchColumn()===0
        && (int)$pdo->query('SELECT COUNT(*) FROM support_tickets')->fetchColumn()===0,'Relay stores no message or private recipient record');

    // Full rendering checks when Composer's panel dependencies are installed.
    if (class_exists(\Slim\Views\Twig::class) && class_exists(\Nyholm\Psr7\ServerRequest::class)) {
        $_SESSION=['csrf'=>'fixture-csrf'];
        $panel=new \Namingo\ResellerApi\PanelController($pdo,
            \Slim\Views\Twig::create(dirname(__DIR__).'/panel/views',['autoescape'=>'html']),
            new \Namingo\ResellerApi\PanelApi(new \GuzzleHttp\Client()));
        $request=static function(?array $form=null,string $path='/contact?domain=example.com') use($panel) {
            $req=new \Nyholm\Psr7\ServerRequest($form===null?'GET':'POST','https://panel.example.test'.$path,
                $form===null?[]:['Origin'=>'https://panel.example.test'],'','1.1',['REMOTE_ADDR'=>'203.0.113.50']);
            parse_str((string)parse_url($path,PHP_URL_QUERY),$query);
            return $panel->handle($req->withQueryParams($query)->withParsedBody($form),new \Nyholm\Psr7\Response());
        };
        $page=$request();
        check($page->getStatusCode()===200 && $page->getHeaderLine('Cache-Control')==='no-store'
            && str_contains((string)$page->getBody(),'value="example.com"') && !str_contains((string)$page->getBody(),'holder@example.test'),
            'Public page prefills domain and never renders private email');
        $policy=$request(path:'/privacy');
        check($policy->getStatusCode()===200 && str_contains((string)$policy->getBody(),'Registrant contact relay')
            && str_contains((string)$policy->getBody(),'message are forwarded to the domain registrant'),
            'Privacy policy receives the enabled relay flag through the isolated include');
        check($request($input)->getStatusCode()===403,'Public POST requires CSRF');
        $pdo->exec('DELETE FROM panel_auth_limits');
        $page=$request(array_replace($input,['domain'=>'duplicate.com','csrf'=>$_SESSION['csrf']]));
        check($page->getStatusCode()===404 && str_contains((string)$page->getBody(),'&lt;em&gt;Plain text&lt;/em&gt;')
            && !str_contains((string)$page->getBody(),'holder@example.test'),'Unavailable registration returns a safe form and escaped visitor text');
        $_ENV['PLATFORM_MODE']='reseller';
        check($request()->getStatusCode()===404,'Public route unavailable by default in reseller mode');
        check(!str_contains((string)$request(path:'/privacy')->getBody(),'Registrant contact relay'),
            'Privacy disclosure is hidden when the relay is disabled');
        $_ENV['RESELLER_REGISTRANT_SERVICES']='true';
        check($request()->getStatusCode()===200 && $request(path:'/validation')->getStatusCode()===200
            && str_contains((string)$request(path:'/privacy')->getBody(),'Registrant contact relay'),
            'Opted-in reseller panel exposes both forms and the privacy disclosure');
        $_ENV['PLATFORM_MODE']='registrar';
        $_ENV['RESELLER_REGISTRANT_SERVICES']='false';
        $_ENV['PANEL_MAIL_FROM']='';
        check(!str_contains((string)$request(path:'/privacy')->getBody(),'Registrant contact relay'),
            'Privacy disclosure is hidden without the relay mail settings');
        $_ENV['PANEL_MAIL_FROM']='relay@example.test';
    } else {
        echo "SKIP full panel render (Composer dependencies unavailable)\n";
    }
} finally {
    $server->exec("DROP DATABASE `$db`");
}
