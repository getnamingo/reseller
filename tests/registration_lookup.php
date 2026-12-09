<?php

/*
 * Namingo Reseller
 * Copyright (c) 2026 Terbora Ltd.
 * SPDX-License-Identifier: PolyForm-Noncommercial-1.0.0
 */

declare(strict_types=1);

// Stub only transport calls; the actual validation, limits, parsing and DB run.
namespace Namingo\ResellerApi {
    function fsockopen($host, $port, &$errno, &$errstr, $timeout)
    {
        $GLOBALS['whois_connection'] = [$host, $port, $timeout];
        if ($GLOBALS['whois_body'] === null) {
            return false;
        }
        if (strlen($GLOBALS['whois_body']) > 65536) {
            // A file-backed fixture allows exercising the size cap without blocking a socket pair.
            $stream = tmpfile();
            fwrite($stream, str_repeat(' ', strlen("example.com\r\n")) . $GLOBALS['whois_body']);
            rewind($stream);
            return $stream;
        }
        [$stream, $peer] = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
        fwrite($peer, $GLOBALS['whois_body']);
        stream_socket_shutdown($peer, STREAM_SHUT_WR);
        $GLOBALS['whois_peer'] = $peer;
        return $stream;
    }

    function curl_init() { return new \stdClass(); }
    function curl_setopt_array($ch, $options): bool { $GLOBALS['rdap_options'] = $options; return true; }
    function curl_exec($ch): bool
    {
        if ($GLOBALS['rdap_body'] === null) {
            return false;
        }
        foreach (str_split($GLOBALS['rdap_body'], 8192) as $chunk) {
            if (($GLOBALS['rdap_options'][CURLOPT_WRITEFUNCTION])($ch, $chunk) !== strlen($chunk)) {
                return false;
            }
        }
        return true;
    }
    function curl_getinfo($ch, $option): int { return $GLOBALS['rdap_status']; }
}

namespace {
    use Namingo\ResellerApi\{ApiException, RegistrationLookup};

    require dirname(__DIR__) . '/vendor/autoload.php';
    // Permit this transport-stub test with PHP CLI installations lacking ext-curl.
    foreach (['CURLOPT_URL','CURLOPT_FOLLOWLOCATION','CURLOPT_CONNECTTIMEOUT','CURLOPT_TIMEOUT',
        'CURLOPT_PROTOCOLS_STR','CURLOPT_SSL_VERIFYPEER','CURLOPT_SSL_VERIFYHOST','CURLOPT_HTTPHEADER',
        'CURLOPT_WRITEFUNCTION','CURLINFO_HTTP_CODE'] as $i => $constant) {
        if (!defined($constant)) { define($constant, 1000 + $i); }
    }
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

    $dsn = getenv('TEST_MYSQL_DSN') ?: 'mysql:host=127.0.0.1;port=3306';
    $user = getenv('TEST_MYSQL_USER') ?: 'root';
    $password = getenv('TEST_MYSQL_PASSWORD') ?: '';
    $options = [PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC,PDO::ATTR_EMULATE_PREPARES=>false];
    $admin = new PDO($dsn,$user,$password,$options);
    $db = 'registration_lookup_' . bin2hex(random_bytes(6));
    $admin->exec("CREATE DATABASE `$db`");
    $pdo = new PDO($dsn . ';dbname=' . $db,$user,$password,$options);
    $_ENV['APP_MASTER_KEY'] = 'base64:' . base64_encode(random_bytes(32));
    $_ENV['PLATFORM_MODE'] = 'reseller';
    $_ENV['PANEL_WHOIS_HOST'] = 'whois.example.test';
    $_ENV['PANEL_RDAP_URL'] = 'https://rdap.example.test/rdap/domain/';
    try {
        $pdo->exec(file_get_contents(dirname(__DIR__) . '/database/schema.sql'));
        $lookup = fn ($type,$name,$ip='192.0.2.1') => RegistrationLookup::lookup($pdo,$type,$name,$ip);
        check(RegistrationLookup::protocols() === [], 'Both configured services are disabled in reseller mode');
        denied(fn () => $lookup('whois','example.com'),404,'Reseller mode cannot query upstream');
        $_ENV['PLATFORM_MODE'] = 'registrar';
        check(RegistrationLookup::protocols() === ['whois','rdap'], 'Registrar mode enables both configured services');
        $_ENV['PANEL_WHOIS_HOST'] = '';
        check(RegistrationLookup::protocols() === ['rdap'], 'RDAP-only operation is supported');
        denied(fn () => $lookup('whois','example.com'),422,'Disabled protocol cannot be queried directly');
        $_ENV['PANEL_RDAP_URL'] = '';
        check(RegistrationLookup::protocols() === [], 'No configuration disables the feature');
        $_ENV['PANEL_WHOIS_HOST'] = 'whois.example.test';
        $_ENV['PANEL_RDAP_URL'] = 'https://rdap.example.test/rdap/domain/';
        foreach (["example.com\r\nother.com",'https://example.com','a/b.com','localhost','127.0.0.1',str_repeat('a',64).'.com',[]] as $invalid) {
            denied(fn () => $lookup('whois',$invalid),422,'Invalid domain rejected before transport');
        }
        denied(fn () => $lookup('http','example.com'),422,'Arbitrary protocol rejected');
        check(!isset($GLOBALS['whois_connection']) && !isset($GLOBALS['rdap_options']), 'Invalid queries never reach transport');

        $GLOBALS['whois_body'] = "Domain Name: EXAMPLE.COM\r\nRegistrant: REDACTED FOR PRIVACY\r\n";
        $result = $lookup('whois',' Example.COM. ');
        check($result['domain'] === 'example.com' && $result['result'] === $GLOBALS['whois_body'], 'WHOIS displays upstream text without altering privacy data');
        check($GLOBALS['whois_connection'] === ['whois.example.test',43,5] && stream_get_contents($GLOBALS['whois_peer']) === "example.com\r\n",
            'WHOIS uses configured host and standard query syntax');
        fclose($GLOBALS['whois_peer']);
        $GLOBALS['whois_body'] = 'No match for EXAMPLE.COM';
        check($lookup('whois','example.com')['result'] === 'No match for EXAMPLE.COM','WHOIS preserves the upstream no-match response');
        fclose($GLOBALS['whois_peer']);
        $GLOBALS['whois_body'] = null;
        denied(fn () => $lookup('whois','example.com'),502,'WHOIS connection failure does not imply availability');
        $GLOBALS['whois_body'] = '';
        denied(fn () => $lookup('whois','example.com'),502,'Empty WHOIS response is an upstream failure');
        fclose($GLOBALS['whois_peer']);
        $GLOBALS['whois_body'] = str_repeat('a',1048577);
        denied(fn () => $lookup('whois','example.com'),502,'Oversized WHOIS response is rejected');

        $GLOBALS['rdap_body'] = json_encode(['objectClassName'=>'domain','ldhName'=>'xn--bcher-kva.example','status'=>['active'],
            'entities'=>[['roles'=>['registrant'],'handle'=>'REDACTED']]]);
        $GLOBALS['rdap_status'] = 200;
        $rdap = $lookup('rdap','bücher.example');
        check($rdap['domain'] === 'xn--bcher-kva.example' && json_decode($rdap['result'],true)['entities'][0]['handle'] === 'REDACTED',
            'IDN RDAP query preserves complete public JSON');
        $http = $GLOBALS['rdap_options'];
        check($http[CURLOPT_URL] === 'https://rdap.example.test/rdap/domain/xn--bcher-kva.example'
            && $http[CURLOPT_FOLLOWLOCATION] === false && $http[CURLOPT_PROTOCOLS_STR] === 'HTTPS'
            && $http[CURLOPT_SSL_VERIFYPEER] === true && $http[CURLOPT_SSL_VERIFYHOST] === 2 && $http[CURLOPT_TIMEOUT] === 10,
            'RDAP is bounded HTTPS to the configured endpoint without redirects');
        $GLOBALS['rdap_status'] = 404;
        denied(fn () => $lookup('rdap','example.com'),404,'RDAP not found is distinct from an outage');
        $GLOBALS['rdap_status'] = 429;
        denied(fn () => $lookup('rdap','example.com'),429,'Upstream throttling is reported');
        $GLOBALS['rdap_status'] = 302;
        denied(fn () => $lookup('rdap','example.com'),502,'RDAP redirects are not followed');
        $GLOBALS['rdap_status'] = 500;
        denied(fn () => $lookup('rdap','example.com'),502,'Upstream failure is reported');
        $GLOBALS['rdap_status'] = 200;
        $GLOBALS['rdap_body'] = '{"objectClassName":"domain","ldhName":"wrong.com"}';
        denied(fn () => $lookup('rdap','example.com'),502,'Unrelated RDAP data rejected');
        $GLOBALS['rdap_body'] = '<html>not JSON</html>';
        denied(fn () => $lookup('rdap','example.com'),502,'Invalid JSON rejected');
        $GLOBALS['rdap_body'] = str_repeat('x',1048577);
        denied(fn () => $lookup('rdap','example.com'),502,'Oversized RDAP data rejected');
        $GLOBALS['rdap_body'] = null;
        denied(fn () => $lookup('rdap','example.com'),502,'RDAP network error reported');
        $_ENV['PANEL_RDAP_URL'] = 'http://rdap.example.test/domain/';
        denied(fn () => $lookup('rdap','example.com'),503,'Insecure endpoint configuration rejected');
        $_ENV['PANEL_RDAP_URL'] = 'https://rdap.example.test/domain/';
        $GLOBALS['rdap_body'] = '{"objectClassName":"domain","ldhName":"example.com"}';

        // Use the real panel and Twig when Composer dependencies are installed.
        if (class_exists(\Slim\Views\Twig::class) && class_exists(\Nyholm\Psr7\ServerRequest::class)) {
            $_ENV['PANEL_ORIGIN'] = 'https://panel.example.test';
            $_SESSION = ['csrf'=>'fixture-csrf'];
            $panel = new \Namingo\ResellerApi\PanelController($pdo,
                \Slim\Views\Twig::create(dirname(__DIR__) . '/panel/views', ['autoescape'=>'html']),
                new \Namingo\ResellerApi\PanelApi(new \GuzzleHttp\Client()));
            $request = static function (string $path, ?array $form = null) use ($panel) {
                $req = new \Nyholm\Psr7\ServerRequest($form === null ? 'GET' : 'POST',
                    'https://panel.example.test' . $path, $form === null ? [] : ['Origin'=>'https://panel.example.test'],
                    '', '1.1', ['REMOTE_ADDR'=>'192.0.2.10']);
                return $panel->handle($req->withParsedBody($form), new \Nyholm\Psr7\Response());
            };
            $_ENV['PLATFORM_MODE'] = 'reseller';
            check($request('/whois')->getStatusCode() === 404, 'Public route is unavailable in reseller mode');
            $_ENV['PLATFORM_MODE'] = 'registrar';
            $page = $request('/whois');
            check($page->getStatusCode() === 200 && $page->getHeaderLine('Cache-Control') === 'no-store'
                && str_contains((string)$page->getBody(),'value="whois"') && str_contains((string)$page->getBody(),'value="rdap"'),
                'Public GET needs no login and renders both protocol buttons');
            check($request('/whois',['type'=>'whois','domain'=>'example.com'])->getStatusCode() === 403,
                'Panel lookup POST requires CSRF');
            $GLOBALS['whois_body'] = 'Domain Name: EXAMPLE.COM <script>alert(1)</script>';
            $page = $request('/whois',['type'=>'whois','domain'=>'example.com','csrf'=>$_SESSION['csrf']]);
            check($page->getStatusCode() === 200 && str_contains((string)$page->getBody(),'&lt;script&gt;')
                && !str_contains((string)$page->getBody(),'<script>alert(1)</script>'),'WHOIS form renders upstream content as escaped text');
            fclose($GLOBALS['whois_peer']);
            $page = $request('/whois',['type'=>'rdap','domain'=>'example.com','csrf'=>$_SESSION['csrf']]);
            check($page->getStatusCode() === 200 && str_contains((string)$page->getBody(),'id="rdap-json"'),
                'RDAP form renders JSON and formatted view');
            $_ENV['PANEL_WHOIS_HOST'] = '';
            $page = $request('/whois');
            check(!str_contains((string)$page->getBody(),'value="whois"') && str_contains((string)$page->getBody(),'value="rdap"'),
                'Only configured protocol button is rendered');
            $_ENV['PANEL_RDAP_URL'] = '';
            check($request('/whois')->getStatusCode() === 404, 'Missing both settings hides the public page');
            $_ENV['PANEL_WHOIS_HOST'] = 'whois.example.test';
            $_ENV['PANEL_RDAP_URL'] = 'https://rdap.example.test/domain/';
        } else {
            echo "SKIP full panel render (Composer dependencies unavailable)\n";
        }
        for ($i=0;$i<25;$i++) { $lookup('rdap','example.com','192.0.2.2'); }
        denied(fn () => $lookup('rdap','example.com','192.0.2.2'),429,'Per-IP rate limit is enforced');
        $pdo->exec("UPDATE panel_auth_limits SET attempts=400");
        denied(fn () => $lookup('rdap','example.com','192.0.2.3'),429,'Global limit applies across IPs');
    } finally {
        $admin->exec("DROP DATABASE `$db`");
    }
}
