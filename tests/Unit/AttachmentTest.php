<?php

namespace Tests\Unit;

use matrix\web\Attachment;
use matrix\web\Response;
use PHPUnit\Framework\TestCase;

class AttachmentTest extends TestCase {

    const PNG = 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNkYPhfDwAChwGA60e6kgAAAABJRU5ErkJggg==';

    const SVG = '<svg xmlns="http://www.w3.org/2000/svg"><script>alert(1)</script></svg>';

    const HTML = "<!DOCTYPE html>\n<html><body><script>alert(1)</script></body></html>\n";

    private static function defineHomes() {
        define('FILES_HOME', APP_DATA . 'pub/');
        define('PRIV_FILES_HOME', APP_DATA . 'priv/');
    }

    private static function dataUri($content, $type = 'application/octet-stream') {
        return "data:{$type};base64," . base64_encode($content);
    }

    private static function temp() {
        $dir = rtrim(sys_get_temp_dir(), '/') . '/matrix-att-' . bin2hex(random_bytes(4));
        mkdir($dir, 0700);

        return $dir;
    }

    private static function viewHeaders($name, $mime, $content, $range = null) {
        $file = '20260101/' . bin2hex(random_bytes(4));

        if (!is_dir(FILES_HOME . '20260101')) {
            mkdir(FILES_HOME . '20260101', 0700, true);
        }

        file_put_contents(FILES_HOME . $file, $content);

        $controller = new class() {

            private $response;

            public function response() {
                return $this->response ?? ($this->response = new Response());
            }

        };

        $result = [
            'file' => $file,
            'data' => ['privilege' => 0, 'path' => $file, 'size' => strlen($content), 'mime_type' => $mime, 'name' => $name],
        ];

        $_SERVER['HTTP_RANGE'] = $range;

        ob_start();

        (function ($controller, $result) {
            require APP_HOME . 'view/native/file.php';
        })($controller, $result);

        $body = ob_get_clean();

        return [$controller->response(), $body];
    }

    /**
     * @runInSeparateProcess
     * @preserveGlobalState disabled
     */
    public function testNonStringContentIsRejected() {
        self::defineHomes();

        foreach ([null, 123, 1.5, true, ['tmp_name' => '/etc/passwd'], ['/etc/passwd'], new \stdClass()] as $content) {
            $this->assertNull(Attachment::from('x.txt', $content, null), var_export($content, true));
        }
    }

    /**
     * @runInSeparateProcess
     * @preserveGlobalState disabled
     */
    public function testDataUriIsStoredDecodedWithoutExtensionForText() {
        self::defineHomes();

        $attachment = Attachment::from('note.txt', self::dataUri("hello\n", 'text/plain'), 'desc');
        $info = $attachment->getInfo();

        $this->assertSame("hello\n", file_get_contents($info['file']));
        $this->assertStringStartsWith(FILES_HOME . date('Ymd') . '/', $info['file']);
        $this->assertSame('', pathinfo($info['file'], PATHINFO_EXTENSION));
        $this->assertSame('text/plain', $info['mime_type']);
        $this->assertSame('note.txt', $info['name']);
        $this->assertSame('desc', $info['description']);
        $this->assertSame(0644, fileperms($info['file']) & 0777);
        $this->assertSame(substr($info['file'], strlen(FILES_HOME)), $info['path']);
    }

    /**
     * @runInSeparateProcess
     * @preserveGlobalState disabled
     */
    public function testSafeTypesGetExtensionFromDetectedMime() {
        self::defineHomes();

        $png = Attachment::from('photo', 'data:image/png;base64,' . self::PNG, null)->getInfo();
        $pdf = Attachment::from('doc.html', self::dataUri("%PDF-1.4\n%\xe2\xe3\xcf\xd3\n1 0 obj\n<<>>\nendobj\ntrailer\n<<>>\n%%EOF\n"), null)->getInfo();
        $gif = Attachment::from('anim.txt', self::dataUri("GIF89a\x01\x00\x01\x00\x80\x00\x00\x00\x00\x00\xff\xff\xff!\xf9\x04\x01\x00\x00\x00\x00,\x00\x00\x00\x00\x01\x00\x01\x00\x00\x02\x02D\x01\x00;"), null)->getInfo();

        $this->assertStringEndsWith('.png', $png['file']);
        $this->assertSame('image/png', $png['mime_type']);
        $this->assertSame(1, $png['width']);
        $this->assertSame(1, $png['height']);
        $this->assertStringEndsWith('.pdf', $pdf['file']);
        $this->assertSame('application/pdf', $pdf['mime_type']);
        $this->assertStringEndsWith('.gif', $gif['file']);
        $this->assertFileExists($png['file']);
        $this->assertFileDoesNotExist(substr($png['file'], 0, -4));
    }

    /**
     * @runInSeparateProcess
     * @preserveGlobalState disabled
     */
    public function testHtmlNeverGetsAnExtensionEvenIfNamedSafely() {
        self::defineHomes();

        foreach (['page.html', 'page.png', 'page.pdf', 'page'] as $name) {
            $info = Attachment::from($name, self::dataUri(self::HTML), null)->getInfo();

            $this->assertSame('', pathinfo($info['file'], PATHINFO_EXTENSION), $name);
            $this->assertSame('text/html', $info['mime_type'], $name);
        }
    }

    /**
     * @runInSeparateProcess
     * @preserveGlobalState disabled
     */
    public function testSvgIsDecidedByNameAndNotDoubleExtended() {
        self::defineHomes();

        $svg = Attachment::from('logo.SVG', self::dataUri(self::SVG), null)->getInfo();
        $png = Attachment::from('fake.svg', 'data:image/png;base64,' . self::PNG, null)->getInfo();
        $unnamed = Attachment::from('logo', self::dataUri(self::SVG), null)->getInfo();

        $this->assertStringEndsWith('.svg', $svg['file']);
        $this->assertSame('image/svg+xml', $svg['mime_type']);
        $this->assertMatchesRegularExpression('/\/[^.\/]+\.svg$/', $png['file']);
        $this->assertSame('image/svg+xml', $png['mime_type']);
        $this->assertSame('', pathinfo($unnamed['file'], PATHINFO_EXTENSION));
        $this->assertSame((new \finfo(FILEINFO_MIME_TYPE))->buffer(self::SVG), $unnamed['mime_type']);
    }

    /**
     * @runInSeparateProcess
     * @preserveGlobalState disabled
     */
    public function testPrivilegedFilesGoToPrivateHome() {
        self::defineHomes();

        $info = Attachment::from('a.txt', self::dataUri('secret'), null, 1)->getInfo();

        $this->assertStringStartsWith(PRIV_FILES_HOME . 'p' . date('Ymd') . '/', $info['file']);
        $this->assertSame(1, $info['privilege']);
        $this->assertSame('p' . date('Ymd') . '/' . basename($info['file']), $info['path']);
    }

    /**
     * @runInSeparateProcess
     * @preserveGlobalState disabled
     */
    public function testCliOnlyAcceptsRegularLocalFiles() {
        self::defineHomes();

        $dir = self::temp();
        file_put_contents("{$dir}/import.txt", 'import');

        try {
            $this->assertNull(Attachment::from('x', "{$dir}/missing", null));
            $this->assertNull(Attachment::from('x', $dir, null));
            $this->assertNull(Attachment::from('x', "php://filter/resource={$dir}/import.txt", null));
            $this->assertNull(Attachment::from('x', '', null));
            $this->assertFileExists("{$dir}/import.txt");

            $info = Attachment::from('import.txt', "{$dir}/import.txt", null)->getInfo();

            $this->assertSame('cli', PHP_SAPI);
            $this->assertFileDoesNotExist("{$dir}/import.txt");
            $this->assertSame('import', file_get_contents($info['file']));
        } finally {
            exec('rm -rf ' . escapeshellarg($dir));
        }
    }

    public function testWebRequestCannotMoveServerLocalFiles() {
        $dir = self::temp();

        try {
            mkdir("{$dir}/web");
            mkdir("{$dir}/files");
            file_put_contents("{$dir}/secret.php", 'SECRET');
            file_put_contents("{$dir}/web/index.php", implode("\n", [
                '<?php',
                "define('FILES_HOME', getenv('ATT_FILES') . '/pub/');",
                "define('PRIV_FILES_HOME', getenv('ATT_FILES') . '/priv/');",
                "require getenv('ATT_BOOTSTRAP');",
                '$out = [];',
                'foreach ($_POST as $key => $value) {',
                "    \$attachment = matrix\\web\\Attachment::from('x', \$value, null);",
                "    \$out[\$key] = \$attachment ? \$attachment->getInfo()['file'] : null;",
                '}',
                'foreach ($_FILES as $key => $value) {',
                "    \$attachment = matrix\\web\\Attachment::from(\$value['name'], \$value['tmp_name'], null);",
                "    \$out[\$key] = \$attachment ? \$attachment->getInfo()['file'] : null;",
                '}',
                "echo json_encode(['sapi' => PHP_SAPI, 'out' => \$out]);",
            ]));

            $secret = "{$dir}/secret.php";
            $fields = [
                'absolute' => $secret,
                'relative' => '../secret.php',
                'traversal' => "{$dir}/web/../secret.php",
                'wrapper' => "file://{$secret}",
                'directory' => $dir,
                'tmp' => tempnam(sys_get_temp_dir(), 'php'),
                'data' => 'data:image/png;base64,' . self::PNG,
            ];

            $boundary = 'b' . bin2hex(random_bytes(8));
            $body = '';

            foreach ($fields as $name => $value) {
                $body .= "--{$boundary}\r\nContent-Disposition: form-data; name=\"{$name}\"\r\n\r\n{$value}\r\n";
            }

            $body .= "--{$boundary}\r\nContent-Disposition: form-data; name=\"array[]\"\r\n\r\n{$secret}\r\n";
            $body .= "--{$boundary}\r\nContent-Disposition: form-data; name=\"upload\"; filename=\"a.png\"\r\nContent-Type: image/png\r\n\r\n" . base64_decode(self::PNG) . "\r\n";
            $body .= "--{$boundary}\r\nContent-Disposition: form-data; name=\"page\"; filename=\"a.html\"\r\nContent-Type: text/html\r\n\r\n" . self::HTML . "\r\n";
            $body .= "--{$boundary}--\r\n";

            $env = [
                'PATH' => getenv('PATH'),
                'MATRIX_VENDOR' => getenv('MATRIX_VENDOR'),
                'ATT_FILES' => "{$dir}/files",
                'ATT_BOOTSTRAP' => APP_HOME . 'tests/bootstrap.php',
                'GATEWAY_INTERFACE' => 'CGI/1.1',
                'REDIRECT_STATUS' => '200',
                'REQUEST_METHOD' => 'POST',
                'SCRIPT_FILENAME' => "{$dir}/web/index.php",
                'CONTENT_TYPE' => "multipart/form-data; boundary={$boundary}",
                'CONTENT_LENGTH' => (string) strlen($body),
            ];

            $process = proc_open(['php-cgi', '-d', 'file_uploads=1'], [['pipe', 'r'], ['pipe', 'w'], ['pipe', 'w']], $pipes, "{$dir}/web", $env);
            fwrite($pipes[0], $body);
            fclose($pipes[0]);
            $output = stream_get_contents($pipes[1]);
            $error = stream_get_contents($pipes[2]);
            fclose($pipes[1]);
            fclose($pipes[2]);
            proc_close($process);

            $json = json_decode(substr($output, strpos($output, "\r\n\r\n") + 4), true);

            $this->assertIsArray($json, $output . $error);
            $this->assertSame('cgi-fcgi', $json['sapi']);

            $out = $json['out'];

            foreach (['absolute', 'relative', 'traversal', 'wrapper', 'directory', 'tmp', 'array'] as $name) {
                $this->assertArrayHasKey($name, $out);
                $this->assertNull($out[$name], $name);
            }

            $this->assertSame('SECRET', file_get_contents($secret));
            $this->assertFileExists($fields['tmp']);

            $this->assertStringEndsWith('.png', $out['data']);
            $this->assertStringEndsWith('.png', $out['upload']);
            $this->assertSame(base64_decode(self::PNG), file_get_contents($out['upload']));
            $this->assertSame('', pathinfo($out['page'], PATHINFO_EXTENSION));
            $this->assertSame(self::HTML, file_get_contents($out['page']));
            $this->assertCount(3, glob("{$dir}/files/pub/*/*"));
        } finally {
            @unlink($fields['tmp'] ?? '');
            exec('rm -rf ' . escapeshellarg($dir));
        }
    }

    /**
     * @runInSeparateProcess
     * @preserveGlobalState disabled
     */
    public function testFileViewHeaders() {
        self::defineHomes();

        $cases = [
            ['a.png', 'image/png', 'inline', true],
            ['a.webp', 'image/webp', 'inline', true],
            ['a.mp4', 'video/mp4', 'inline', true],
            ['a.mp3', 'audio/mpeg', 'inline', true],
            ['a.txt', 'text/plain', 'inline', true],
            ['a.pdf', 'application/pdf', 'inline', false],
            ['a.svg', 'image/svg+xml', 'attachment', true],
            ['a.html', 'text/html', 'attachment', true],
            ['a.xml', 'application/xml', 'attachment', true],
            ['a.js', 'application/javascript', 'attachment', true],
            ['a.zip', 'application/zip', 'attachment', true],
            ['a.pdf', 'application/pdfx', 'attachment', true],
            ['a.txt', 'text/plainx', 'attachment', true],
        ];

        foreach ($cases as list($name, $mime, $disposition, $sandbox)) {
            list($response) = self::viewHeaders($name, $mime, 'content');
            $headers = $response->headers();

            $this->assertSame($mime, $headers['Content-Type'], $mime);
            $this->assertSame('nosniff', $headers['X-Content-Type-Options'], $mime);
            $this->assertSame("{$disposition};filename=\"{$name}\"", $headers['Content-Disposition'], $mime);
            $this->assertSame($sandbox ? 'sandbox' : null, $headers['Content-Security-Policy'] ?? null, $mime);
            $this->assertSame(7, $headers['Content-Length']);
            $this->assertNotNull($response->file());
        }
    }

    /**
     * @runInSeparateProcess
     * @preserveGlobalState disabled
     */
    public function testFileViewRangeRequestKeepsSecurityHeaders() {
        self::defineHomes();

        list($response, $body) = self::viewHeaders('a.html', 'text/html', self::HTML, 'bytes=0-8');
        $headers = $response->headers();

        $this->assertSame(206, $response->status());
        $this->assertSame('<!DOCTYPE', $body);
        $this->assertSame('text/html', $headers['Content-Type']);
        $this->assertSame('nosniff', $headers['X-Content-Type-Options']);
        $this->assertSame('sandbox', $headers['Content-Security-Policy']);
        $this->assertSame('bytes 0-8/' . strlen(self::HTML), $headers['Content-Range']);
        $this->assertSame(9, $headers['Content-Length']);

        list($response) = self::viewHeaders('a.pdf', 'application/pdf', 'PDFDATA', 'bytes=2-');
        $headers = $response->headers();

        $this->assertSame('application/pdf', $headers['Content-Type']);
        $this->assertArrayNotHasKey('Content-Security-Policy', $headers);
        $this->assertSame('bytes 2-6/7', $headers['Content-Range']);
    }

    /**
     * @runInSeparateProcess
     * @preserveGlobalState disabled
     */
    public function testFileViewEscapesQuotesInFilename() {
        self::defineHomes();

        list($response) = self::viewHeaders('a"b\\c.zip', 'application/zip', 'x');

        $this->assertSame('attachment;filename="a\\"b\\\\c.zip"', $response->headers()['Content-Disposition']);
    }

    /**
     * @runInSeparateProcess
     * @preserveGlobalState disabled
     */
    public function testFileViewDetectsTypeOfDerivedFile() {
        self::defineHomes();

        mkdir(FILES_HOME . '20260101', 0700, true);
        file_put_contents(FILES_HOME . '20260101/orig.800.png', base64_decode(self::PNG));

        $controller = new class() {

            private $response;

            public function response() {
                return $this->response ?? ($this->response = new Response());
            }

        };

        $result = [
            'file' => '20260101/orig.800.png',
            'data' => ['privilege' => 0, 'path' => '20260101/orig', 'size' => 999, 'mime_type' => 'text/html', 'name' => 'orig.html'],
        ];

        $_SERVER['HTTP_RANGE'] = null;

        (function ($controller, $result) {
            require APP_HOME . 'view/native/file.php';
        })($controller, $result);

        $headers = $controller->response()->headers();

        $this->assertSame('image/png', $headers['Content-Type']);
        $this->assertSame(strlen(base64_decode(self::PNG)), $headers['Content-Length']);
        $this->assertSame('sandbox', $headers['Content-Security-Policy']);
    }

    /**
     * @runInSeparateProcess
     * @preserveGlobalState disabled
     */
    public function testFilesControllerLooksUpFullPathFirst() {
        self::defineHomes();

        mkdir(APP_DATA . 'files/20260101', 0700, true);
        mkdir(FILES_HOME . '20260101', 0700, true);
        file_put_contents(APP_DATA . 'files/20260101/doc.pdf', json_encode(['path' => '20260101/doc.pdf', 'privilege' => 0]));
        file_put_contents(FILES_HOME . '20260101/doc.pdf', '%PDF-1.4');

        $controller = require APP_HOME . 'controller/files.php';
        $controller->args(['20260101', 'doc.pdf']);

        $process = function () {
            return $this->process([]);
        };

        $result = $process->call($controller);

        $this->assertSame('file.php', $result['view']);
        $this->assertSame('20260101/doc.pdf', $result['file']);
        $this->assertSame('20260101/doc.pdf', $result['data']['path']);

        unlink(FILES_HOME . '20260101/doc.pdf');

        $this->assertSame(['view' => '404.php'], $process->call($controller));
    }

    /**
     * @dataProvider ranges
     * @runInSeparateProcess
     * @preserveGlobalState disabled
     */
    public function testRangeRequests($range, $status, $body, $contentRange) {
        self::defineHomes();

        list($response, $output) = self::viewHeaders('a.txt', 'text/plain', '0123456789', $range);

        $this->assertSame($status, $response->status());
        $this->assertSame($body, $output);
        $this->assertSame($contentRange, $response->headers()['Content-Range']);
        $this->assertSame(strlen($body), $response->headers()['Content-Length']);
    }

    public function ranges() {
        return [
            'first byte' => ['bytes=0-0', 206, '0', 'bytes 0-0/10'],
            'middle' => ['bytes=2-4', 206, '234', 'bytes 2-4/10'],
            'open end' => ['bytes=7-', 206, '789', 'bytes 7-9/10'],
            'end beyond size' => ['bytes=7-99', 206, '789', 'bytes 7-9/10'],
            'begin at size' => ['bytes=10-', 416, '', 'bytes */10'],
            'begin beyond size' => ['bytes=99-100', 416, '', 'bytes */10'],
            'reversed' => ['bytes=5-3', 416, '', 'bytes */10'],
            'huge' => ['bytes=99999999999999999999-', 416, '', 'bytes */10'],
        ];
    }

    /**
     * @runInSeparateProcess
     * @preserveGlobalState disabled
     */
    public function testRangeOfEmptyFileIsNotSatisfiable() {
        self::defineHomes();

        list($response, $output) = self::viewHeaders('a.txt', 'text/plain', '', 'bytes=0-');

        $this->assertSame([416, ''], [$response->status(), $output]);
    }

}
