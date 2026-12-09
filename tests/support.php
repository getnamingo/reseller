<?php

declare(strict_types=1);

use GuzzleHttp\Client;
use Namingo\ResellerApi\{Auth, PanelApi, PanelController, PanelSession, Util};
use Nyholm\Psr7\{Response, ServerRequest};
use Slim\Views\Twig;

$root = dirname(__DIR__);
require $root . '/vendor/autoload.php';
$dsn = getenv('TEST_MYSQL_DSN') ?: 'mysql:host=127.0.0.1;port=3306';
$user = getenv('TEST_MYSQL_USER') ?: 'root';
$password = getenv('TEST_MYSQL_PASSWORD') ?: '';
$options = [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
    PDO::ATTR_EMULATE_PREPARES => false, PDO::ATTR_STRINGIFY_FETCHES => true];
$server = new PDO($dsn, $user, $password, $options);
$db = 'reseller_support_' . bin2hex(random_bytes(6));
$server->exec("CREATE DATABASE `$db`");
$pdo = new PDO($dsn . ';dbname=' . $db, $user, $password, $options);
$_ENV['APP_MASTER_KEY'] = 'base64:' . base64_encode(random_bytes(32));
$_ENV['APP_ENV'] = 'local';
$_ENV['PANEL_ORIGIN'] = 'http://localhost';
PanelSession::start(sys_get_temp_dir() . '/' . $db);

$checks = 0;
function check(bool $condition, string $message): void
{
    global $checks;
    if (!$condition) { throw new RuntimeException($message); }
    $checks++;
}

try {
    $schema = file_get_contents($root . '/database/schema.sql');
    $pdo->exec(substr($schema, 0, strpos($schema, 'CREATE TABLE IF NOT EXISTS support_tickets')));
    $pdo->exec($schema); // Existing databases receive these tables through the upgrade's schema replay.
    $pdo->exec($schema);
    check((int) $pdo->query("SELECT COUNT(*) FROM schema_migrations WHERE version = '010_support_tickets'")->fetchColumn() === 1, 'Support upgrade repeats safely');

    $fixturePassword = 'Testing-support!234567';
    $hash = password_hash($fixturePassword, PASSWORD_ARGON2ID);
    $ids = [];
    foreach (['buyer' => [1, 'active'], 'other' => [1, 'active'], 'first-admin' => [0, 'active'],
        'second-admin' => [0, 'active'], 'inactive-admin' => [0, 'suspended']] as $name => [$role, $status]) {
        $ids[$name] = Util::uuid();
        $pdo->prepare("INSERT INTO resellers (id, username, password_hash, role, status, currency) VALUES (?, ?, ?, ?, ?, 'EUR')")
            ->execute([$ids[$name], $name, $hash, $role, $status]);
        $pdo->prepare("INSERT INTO wallets (reseller_id, currency) VALUES (?, 'EUR')")->execute([$ids[$name]]);
    }
    $panel = new PanelController($pdo, Twig::create($root . '/panel/views', ['autoescape' => 'html']), new PanelApi(new Client()));
    $login = static fn(string $name) => PanelSession::login(Auth::login($pdo, $name, $fixturePassword, '127.0.0.1'));
    $request = static function (string $path, ?array $input = null, bool $csrf = true) use ($panel): Response {
        $request = new ServerRequest($input === null ? 'GET' : 'POST', 'http://localhost' . $path,
            ['Origin' => 'http://localhost'], '', '1.1', ['REMOTE_ADDR' => '127.0.0.1']);
        if ($input !== null && $csrf) { $input['csrf'] = $_SESSION['csrf']; }
        return $panel->handle($request->withParsedBody($input), new Response());
    };
    check($request('/support')->getHeaderLine('Location') === '/login', 'Support requires sign-in');
    $login('buyer');
    $form = (string) $request('/support')->getBody();
    check(str_contains($form, 'New ticket') && str_contains($form, 'name="priority"') && str_contains($form, 'name="category"')
        && str_contains($form, 'value="urs"') && str_contains($form, 'value="abuse"'), 'Reseller sees ticket creation and classification');
    $new = ['action' => 'create', 'subject' => 'Private <script>ticket</script>', 'message' => "Private text\n<img src=x onerror=alert(1)>", 'priority' => 'urgent', 'category' => 'abuse'];
    check($request('/support', $new, false)->getStatusCode() === 403, 'Writes require CSRF');
    check($request('/support', array_replace($new, ['message' => ['invalid']]))->getStatusCode() === 422, 'Reject malformed text');
    $created = $request('/support', $new);
    check($created->getStatusCode() === 303, 'Reseller opens a ticket');
    $path = $created->getHeaderLine('Location');
    $detail = $request($path);
    check(str_contains($detail->getHeaderLine('Cache-Control'), 'no-store'), 'Ticket response is private');
    $html = (string) $detail->getBody();
    check(str_contains($html, '&lt;script&gt;ticket') && str_contains($html, '&lt;img src=x'), 'Subject and body are escaped');
    check(str_contains($html, 'Urgent') && str_contains($html, 'Category: Abuse'), 'Ticket displays classification');
    check(!str_contains((string) $pdo->query('SELECT body_cipher FROM support_messages')->fetchColumn(), 'Private text'), 'Message content is encrypted');
    check($request($path, ['action' => 'assign', 'assignee' => $ids['first-admin']])->getStatusCode() === 403, 'Resellers cannot assign tickets');

    check($request($path, ['action'=>'classify', 'priority'=>'normal', 'category'=>'general'])->getStatusCode() === 403, 'Customer cannot reclassify');

    $login('other');
    check(!str_contains((string) $request('/support')->getBody(), 'Private') && $request($path)->getStatusCode() === 404, 'Another reseller cannot see the ticket');
    check($request($path, ['action' => 'reply', 'message' => 'Forbidden'])->getStatusCode() === 404, 'Another reseller cannot reply');
    check($request('/admin/support')->getStatusCode() === 403, 'Staff queue requires administrator role');
    $login('first-admin');
    $staffPath = '/admin' . $path;
    check(str_contains((string) $request('/admin/support')->getBody(), 'Private'), 'Staff queue shows customer tickets');
    check($request($staffPath, ['action'=>'classify','priority'=>'high','category'=>'urs'])->getStatusCode() === 303
        && str_contains((string)$request($staffPath)->getBody(),'Category: URS'), 'Staff can reclassify ticket');
    foreach (['buyer', 'inactive-admin'] as $name) {
        check($request($staffPath, ['action' => 'assign', 'assignee' => $ids[$name]])->getStatusCode() === 422, 'Assignment requires an active administrator');
    }
    check($request($staffPath, ['action' => 'assign', 'assignee' => $ids['second-admin']])->getStatusCode() === 303, 'Staff can transfer tickets');
    $login('second-admin');
    check(str_contains((string) $request($staffPath)->getBody(), 'Assigned to second-admin'), 'Assigned admin sees the handoff');
    check($request($staffPath, ['action' => 'reply', 'message' => 'Staff response'])->getStatusCode() === 303, 'Assigned admin can respond');
    check($request($staffPath, ['action' => 'close'])->getStatusCode() === 303, 'Admin can close a ticket');
    $login('buyer');
    $html = (string) $request($path)->getBody();
    check(str_contains($html, 'Staff response') && str_contains($html, 'Reopen ticket') && !str_contains($html, 'second-admin'), 'Reseller sees staff reply and can reopen');
    check($request($path, ['action' => 'reply', 'message' => 'Closed'])->getStatusCode() === 409, 'Closed tickets reject replies');
    check($request($path, ['action' => 'reopen'])->getStatusCode() === 303
        && $request($path, ['action' => 'reply', 'message' => 'Follow-up'])->getStatusCode() === 303, 'Reseller can resume the conversation');
    echo "PASS: $checks support workflow assertions\n";
} finally {
    $server->exec("DROP DATABASE `$db`");
}
