<?php

declare(strict_types=1);

use Namingo\ResellerApi\{ApiException, Crypto, Support, Util};
use PHPMailer\PHPMailer\PHPMailer;

require dirname(__DIR__) . '/vendor/autoload.php';
$dsn = getenv('TEST_MYSQL_DSN') ?: 'mysql:host=127.0.0.1;port=3306';
$user = getenv('TEST_MYSQL_USER') ?: 'root';
$password = getenv('TEST_MYSQL_PASSWORD') ?: '';
$options = [PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC, PDO::ATTR_EMULATE_PREPARES=>false];
$server = new PDO($dsn, $user, $password, $options);
$db = 'support_notices_' . bin2hex(random_bytes(6));
$server->exec("CREATE DATABASE `$db`");
$pdo = new PDO($dsn . ';dbname=' . $db, $user, $password, $options);
$_ENV['APP_MASTER_KEY'] = 'base64:' . base64_encode(random_bytes(32));
$_ENV['PANEL_ORIGIN'] = 'https://panel.example.test';
$_ENV['SMTP_HOST'] = 'localhost';
$_ENV['SMTP_SECURITY'] = 'none';
$_ENV['SMTP_USERNAME'] = '';
$_ENV['PANEL_MAIL_FROM'] = 'panel@example.test';

function check(bool $condition, string $description): void
{
    if (!$condition) { throw new RuntimeException($description); }
    echo "OK $description\n";
}
function denied(callable $fn, int $status, string $description): void
{
    try { $fn(); } catch (ApiException $e) {
        check($e->httpStatus === $status, $description);
        return;
    }
    throw new RuntimeException('Expected rejection: ' . $description);
}

try {
    $schema = file_get_contents(dirname(__DIR__) . '/database/schema.sql');
    $pdo->exec(substr($schema, 0, strpos($schema, '-- Existing tickets remain general/normal')));
    $ids = [];
    foreach (['buyer'=>[1,'active','buyer@example.test'], 'other'=>[1,'active','other@example.test'],
        'admin'=>[0,'active','staff@example.test'], 'admin2'=>[0,'active','staff2@example.test'],
        'inactive'=>[0,'suspended','inactive@example.test'], 'no-email'=>[1,'active','']] as $name => [$role,$status,$email]) {
        $ids[$name] = Util::uuid();
        $pdo->prepare("INSERT INTO resellers (id,username,password_hash,role,status,currency,email)
            VALUES (?,?,'fixture',?,?,'EUR',?)")->execute([$ids[$name],$name,$role,$status,$email]);
    }
    $legacyInsert = static function (string $owner, string $author) use ($pdo): string {
        $id = Util::uuid();
        [$nonce,$cipher] = Crypto::encrypt('Encrypted secret subject', 'support-ticket:' . $id);
        $pdo->prepare('INSERT INTO support_tickets (id,reseller_id,subject_nonce,subject_cipher) VALUES (?,?,?,?)')
            ->execute([$id,$owner,$nonce,$cipher]);
        $message = Util::uuid();
        [$nonce,$cipher] = Crypto::encrypt('Encrypted secret message', "support-message:$id:$message");
        $pdo->prepare('INSERT INTO support_messages (id,ticket_id,author_id,is_staff,body_nonce,body_cipher) VALUES (?,?,?,1,?,?)')
            ->execute([$message,$id,$author,$nonce,$cipher]);
        return $id;
    };
    $old = $legacyInsert($ids['buyer'],$ids['admin']);
    $pdo->exec($schema);
    $pdo->exec($schema);
    $row = static function (string $id) use ($pdo): array {
        $stmt=$pdo->prepare('SELECT * FROM support_tickets WHERE id=?'); $stmt->execute([$id]); return $stmt->fetch();
    };
    check($row($old)['priority']==='normal' && $row($old)['category']==='general' && !(bool)$row($old)['notify_staff']
        && !(bool)$row($old)['notify_owner'], 'Upgrade defaults historical tickets without queuing old emails');
    check((int)$pdo->query("SELECT COUNT(*) FROM schema_migrations WHERE version='021_support_ticket_metadata'")->fetchColumn()===1,
        'Metadata migration is idempotent');

    $buyer=['id'=>$ids['buyer'],'role'=>1]; $other=['id'=>$ids['other'],'role'=>1]; $admin=['id'=>$ids['admin'],'role'=>0];
    $input=['subject'=>'Encrypted subject','message'=>'Encrypted message'];
    $normal=Support::create($pdo,$buyer,$input);
    $urgent=Support::create($pdo,$buyer,$input+['priority'=>'urgent','category'=>'abuse']);
    $urs=$legacyInsert($ids['buyer'],$ids['admin']);
    $pdo->prepare("UPDATE support_tickets SET priority='high', category='urs' WHERE id=?")->execute([$urs]);
    check($row($normal)['priority']==='normal' && $row($normal)['category']==='general'
        && $row($urgent)['priority']==='urgent' && $row($urgent)['category']==='abuse', 'Creation persists default and explicit classifications');
    check((bool)$row($urs)['notify_owner'] && (bool)$row($urs)['notify_staff'], 'External legacy inserts automatically queue new-ticket email');
    $pdo->exec($schema);
    check((bool)$row($urgent)['notify_staff'] && (bool)$row($urs)['notify_owner'] && !(bool)$row($old)['notify_staff'],
        'Schema replay preserves pending and historical state');
    denied(fn()=>Support::create($pdo,$buyer,$input+['priority'=>'critical','category'=>'urs']),422,'Invalid priority rejected');
    denied(fn()=>Support::create($pdo,$buyer,$input+['priority'=>'normal','category'=>['urs']]),422,'Invalid category rejected');
    denied(fn()=>Support::change($pdo,$buyer,$urgent,['action'=>'classify','priority'=>'normal','category'=>'general']),403,'Customer cannot reclassify tickets');
    denied(fn()=>Support::change($pdo,$other,$urgent,['action'=>'reply','message'=>'forbidden']),404,'Other accounts still cannot access tickets');
    denied(fn()=>Support::change($pdo,$admin,$urgent,['action'=>'classify','priority'=>'high','category'=>'invalid']),422,'Staff classification is validated');
    Support::change($pdo,$admin,$normal,['action'=>'classify','priority'=>'high','category'=>'technical']);
    $detail=Support::detail($pdo,$buyer,$normal,1);
    check($detail['ticket']['priority']==='high' && $detail['ticket']['category']==='technical'
        && $detail['messages'][0]['body']==='Encrypted message', 'Staff can reclassify without changing the conversation');
    check(Support::listing($pdo,$admin,1)['tickets'][0]['id']===$urgent,'Staff queue prioritizes urgent open tickets');
    Support::change($pdo,$admin,$urgent,['action'=>'close']);
    check(Support::listing($pdo,$admin,1)['tickets'][0]['priority']==='high','Closed tickets do not block open priority tickets');
    Support::change($pdo,$admin,$urgent,['action'=>'reopen']);

    $messages=[];
    $send=static function (PHPMailer $mail) use (&$messages): bool { $messages[]=$mail; return true; };
    $_ENV['PANEL_MAIL_FROM']='';
    check(Support::notifyPending($pdo,$send)===0 && $messages===[] && (bool)$row($normal)['notify_owner'],'Missing mail settings leave new notices queued');
    $_ENV['PANEL_MAIL_FROM']='panel@example.test';
    check(Support::notifyPending($pdo,$send)===6 && count($messages)===6,'All three new tickets notify staff and owner; no historical email');
    $staff=0; $owner=0; $urgentNotice=false; $ursNotice=false;
    foreach ($messages as $mail) {
        check(!str_contains($mail->Body,'Encrypted') && !str_contains($mail->Subject,'Encrypted')
            && str_contains($mail->Body,'https://panel.example.test/'),'Notices contain panel links but never private ticket text');
        if ($mail->getBccAddresses() !== []) {
            ++$staff;
            $addresses=array_column($mail->getBccAddresses(),0); sort($addresses);
            check($addresses===['staff2@example.test','staff@example.test'] && $mail->getToAddresses()===[], 'Staff BCC excludes suspended accounts and hides recipient addresses');
            $urgentNotice=$urgentNotice || (str_contains($mail->Subject,'[Urgent]') && str_contains($mail->Body,'Abuse'));
            $ursNotice=$ursNotice || str_contains($mail->Body,'Category: URS');
            check(str_contains($mail->Body,'/admin/support/'),'Staff notice uses staff ticket URL');
        } else {
            ++$owner;
            check(array_column($mail->getToAddresses(),0)===['buyer@example.test'] && str_contains($mail->Body,'/support/')
                && !str_contains($mail->Body,'/admin/support/'),'Owner gets the private customer link, not a staff link');
        }
    }
    check($staff===3 && $owner===3 && $urgentNotice && $ursNotice,'Notifications include staff classification for triage');
    check(Support::notifyPending($pdo,$send)===0 && count($messages)===6,'Repeated run does not resend handled notifications');
    Support::change($pdo,$buyer,$normal,['action'=>'reply','message'=>'Follow up']);
    check(Support::notifyPending($pdo,$send)===0,'Replies do not queue duplicate new-ticket notices');

    $retry=Support::create($pdo,$buyer,$input);
    $partial=static fn(PHPMailer $mail): bool => $mail->getBccAddresses() !== [];
    check(Support::notifyPending($pdo,$partial)===1 && !(bool)$row($retry)['notify_staff'] && (bool)$row($retry)['notify_owner']
        && $row($retry)['notify_after']!==null,'Failed owner delivery remains queued without repeating successful staff mail');
    check(Support::notifyPending($pdo,$send)===0,'Failed group backs off');
    $pdo->prepare('UPDATE support_tickets SET notify_after=UTC_TIMESTAMP(6)-INTERVAL 1 SECOND WHERE id=?')->execute([$retry]);
    check(Support::notifyPending($pdo,$send)===1 && !(bool)$row($retry)['notify_owner'] && end($messages)->getBccAddresses()===[],
        'Retry delivers only the failed recipient group');
    $retryStaff=Support::create($pdo,$buyer,$input);
    check(Support::notifyPending($pdo,static fn(PHPMailer $mail): bool => $mail->getBccAddresses() === [])===1
        && (bool)$row($retryStaff)['notify_staff'] && !(bool)$row($retryStaff)['notify_owner'],
        'Staff failure preserves successful owner delivery');
    $next=Support::create($pdo,$buyer,$input+['priority'=>'urgent','category'=>'urs']);
    check(Support::notifyPending($pdo,$send)===2 && !(bool)$row($next)['notify_staff'] && (bool)$row($retryStaff)['notify_staff'],
        'Backed-off mail does not block newly created tickets');
    $pdo->prepare('UPDATE support_tickets SET notify_after=UTC_TIMESTAMP(6)-INTERVAL 1 SECOND WHERE id=?')->execute([$retryStaff]);
    check(Support::notifyPending($pdo,$send)===1 && !(bool)$row($retryStaff)['notify_staff'] && end($messages)->getBccAddresses()!==[],
        'Retry delivers only failed staff notification');
    $missing=Support::create($pdo,['id'=>$ids['no-email'],'role'=>1],$input);
    check(Support::notifyPending($pdo,$send)===1 && !(bool)$row($missing)['notify_owner'],'Missing owner email does not block staff notification');
} finally {
    $server->exec("DROP DATABASE `$db`");
}
