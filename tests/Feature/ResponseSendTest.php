<?php

namespace Tests\Feature;

use PHPUnit\Framework\TestCase;

/**
 * header() 在 CLI 觀察不到，透過 php-cgi 取得實際送出的標頭與內容。
 */
class ResponseSendTest extends TestCase {

    private function cgi($code, array $env = []) {
        $script = APP_DATA . 'cgi-' . bin2hex(random_bytes(4)) . '.php';

        file_put_contents($script, '<?php define("APP_PATH", "/shop/"); require ' . var_export(APP_HOME . 'tests/bootstrap.php', true) . ';' . $code);

        $process = proc_open(['php-cgi', '-d', 'display_errors=1'], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, null, $env + [
            'REDIRECT_STATUS' => '1',
            'REQUEST_METHOD' => 'GET',
            'SCRIPT_FILENAME' => $script,
        ] + getenv());

        $output = stream_get_contents($pipes[1]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        proc_close($process);

        list($head, $body) = array_pad(explode("\r\n\r\n", $output, 2), 2, '');
        $headers = [];

        foreach (explode("\r\n", $head) as $line) {
            list($name, $value) = array_pad(explode(':', $line, 2), 2, '');
            $headers[strtolower($name)][] = trim($value);
        }

        return [$headers, $body];
    }

    private function send($setup) {
        return $this->cgi('$r = new matrix\web\Response();' . $setup . '$r->send();');
    }

    public function testStatusUsesConfiguredReasonPhrase() {
        [$headers] = $this->send('$r->content("")->status(404);');

        $this->assertSame(['404 Not Found'], $headers['status']);
    }

    public function testJsonIsSentWithContentTypeAndUnescapedUnicode() {
        [$headers, $body] = $this->send('$r->content("")->json(["name" => "中文"]);');

        $this->assertSame(['application/json; charset=UTF-8'], $headers['content-type']);
        $this->assertStringContainsString('"name": "中文"', $body);
    }

    public function testContentWinsOverJsonAndRedirect() {
        [$headers, $body] = $this->send('$r->content("printed")->json(["a" => 1])->redirect("/elsewhere");');

        $this->assertSame('printed', $body);
        $this->assertArrayNotHasKey('location', $headers);
    }

    public function testXmlContentType() {
        [$headers, $body] = $this->send('$r->content("<a/>")->xml(true);');

        $this->assertSame(['text/xml; charset=UTF-8'], $headers['content-type']);
        $this->assertSame('<a/>', $body);
    }

    public function testFileIsStreamedWithCustomHeaders() {
        $file = APP_DATA . 'download.bin';
        file_put_contents($file, "\x00\x01binary");

        [$headers, $body] = $this->send('$r->content("")->file(' . var_export($file, true) . ')->headers(["X-Probe" => "yes"]);');

        $this->assertSame(['yes'], $headers['x-probe']);
        $this->assertSame("\x00\x01binary", $body);
    }

    public function testRedirectSendsLocation() {
        [$headers, $body] = $this->send('$r->content("")->redirect("/shop/login");');

        $this->assertSame(['/shop/login'], $headers['location']);
        $this->assertSame(['302 Found'], $headers['status']);
        $this->assertSame('', $body);
    }

    public function testSessionCookieIsHttpOnlyAndScopedToAppPath() {
        [$headers] = $this->cgi(
            'ini_set("session.save_path", APP_DATA);'
            . '$c = new class() extends matrix\web\Controller { public function put() { $this->set("k", "v"); } };'
            . '$c->put();'
        );

        $cookie = strtolower($headers['set-cookie'][0]);

        $this->assertStringStartsWith('matrix=', $cookie);
        $this->assertStringContainsString('path=/shop/', $cookie);
        $this->assertStringContainsString('httponly', $cookie);
        $this->assertStringNotContainsString('secure', $cookie);
    }

    public function testSessionCookieIsSecureCrossSiteOverHttps() {
        [$headers] = $this->cgi(
            'define("HTTPS", true); ini_set("session.save_path", APP_DATA);'
            . '$c = new class() extends matrix\web\Controller { public function put() { $this->set("k", "v"); } };'
            . '$c->put();'
        );

        $cookie = strtolower($headers['set-cookie'][0]);

        $this->assertStringContainsString('; secure', $cookie);
        $this->assertStringContainsString('samesite=none', $cookie);
    }

    public function testRemoveDeletesOnlyTheNamedSessionKey() {
        [, $body] = $this->cgi(
            'ini_set("session.save_path", APP_DATA);'
            . '$c = new class() extends matrix\web\Controller { public function go() {'
            . '  $this->set("a", 1); $this->set("b", 2); $this->remove("a"); $this->remove("missing");'
            . '  echo json_encode([$this->get("a"), $this->get("b"), array_keys($_SESSION)]); } };'
            . '$c->go();'
        );

        $this->assertSame('[null,2,["b"]]', $body);
    }

    public function testNotFoundPageSends404() {
        [$headers] = $this->cgi(
            '$n = new matrix\web\NotFound("/nope", "GET"); $n->execute(); $n->response()->content("")->send();'
        );

        $this->assertStringStartsWith('404', $headers['status'][0]);
    }

    public function testConsoleCommandsCannotBeReachedOverHttp() {
        [, $body] = $this->cgi(
            '$c = (new matrix\cli\Controller())->name("/console/x")->path("/console/x")->method($_SERVER["REQUEST_METHOD"]);'
            . 'echo json_encode([PHP_SAPI, $c->method(), (bool) $c->available()]);',
            ['REQUEST_METHOD' => 'cli']
        );

        $this->assertSame('["cgi-fcgi","cli",false]', $body);
    }

}
