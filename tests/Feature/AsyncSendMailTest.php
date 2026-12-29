<?php

namespace Tests\Feature;

use matrix\db\Model;
use Tests\Support\DatabaseTestCase;

/**
 * 寄信只連到 127.0.0.1 的假 SMTP 伺服器或不通的埠。
 */
class AsyncSendMailTest extends DatabaseTestCase {

    private $gmail;
    private $server;
    private $log;

    protected function setUp(): void {
        parent::setUp();

        Model::enableAdministration();

        $this->gmail = load_cfg('gmail');

        set_cfg('gmail.host', '127.0.0.1');
        set_cfg('gmail.port', 9);
        set_cfg('gmail.secure', '');
        set_cfg('gmail.from', 'Test Sender');
        set_cfg('gmail.sender', 'noreply@example.test');
    }

    protected function tearDown(): void {
        foreach (['host', 'port', 'secure', 'from', 'sender'] as $key) {
            set_cfg("gmail.{$key}", $this->gmail[$key] ?? null);
        }

        if ($this->server) {
            proc_terminate($this->server);
            proc_close($this->server);
            $this->server = null;
        }
    }

    private function startSmtp() {
        $script = APP_DATA . 'smtp.php';
        $this->log = APP_DATA . 'smtp-' . bin2hex(random_bytes(4));

        file_put_contents($script, <<<'PHP'
<?php
$server = stream_socket_server('tcp://127.0.0.1:0');
echo stream_socket_get_name($server, false), "\n";

while ($client = stream_socket_accept($server, 30)) {
    fwrite($client, "220 fake\r\n");
    $data = false;

    while (($line = fgets($client)) !== false) {
        file_put_contents($argv[1], $line, FILE_APPEND);

        if ($data) {
            if ($line === ".\r\n") {
                $data = false;
                fwrite($client, "250 ok\r\n");
            }
        } else if (strncmp($line, 'DATA', 4) === 0) {
            $data = true;
            fwrite($client, "354 go\r\n");
        } else if (strncmp($line, 'QUIT', 4) === 0) {
            fwrite($client, "221 bye\r\n");
            break;
        } else {
            fwrite($client, "250 ok\r\n");
        }
    }

    fclose($client);
}
PHP
        );

        $this->server = proc_open([PHP_BINARY, $script, $this->log], [1 => ['pipe', 'w']], $pipes);

        set_cfg('gmail.port', (int) substr(strrchr(trim(fgets($pipes[1])), ':'), 1));
    }

    private function queue($receiver, $status = 1) {
        return model('MailLog')->insert([
            'mailer' => 'gmail',
            'sender' => 'noreply@example.test',
            'receiver' => $receiver,
            'subject' => 'Queued subject',
            'content' => '<p>Queued body</p>',
            'status' => $status,
        ])['id'];
    }

    private function row($id) {
        $statement = self::pdo()->prepare('SELECT status, send_time FROM base_mail_log WHERE id = ?');
        $statement->execute([$id]);

        return $statement->fetch(\PDO::FETCH_ASSOC);
    }

    private function send() {
        $controller = require APP_HOME . 'controller/console/async-send-mail.php';

        return (function () {
            return $this->process([]);
        })->call($controller);
    }

    public function testQueuedMailIsDeliveredAndMarkedSent() {
        $this->startSmtp();
        $queued = $this->queue('reader@example.test');
        $done = $this->queue('old@example.test', 9);

        $this->assertSame(['success' => true], $this->send());

        $this->assertSame(0, (int) $this->row($queued)['status']);
        $this->assertNotNull($this->row($queued)['send_time']);
        $this->assertNull($this->row($done)['send_time']);

        $traffic = file_get_contents($this->log);

        $this->assertStringContainsString('RCPT TO:<reader@example.test>', $traffic);
        $this->assertStringContainsString('Subject: Queued subject', $traffic);
        $this->assertStringNotContainsString('old@example.test', $traffic);
    }

    public function testUndeliverableMailIsMarkedFailedAndNotRetried() {
        $queued = $this->queue('reader@example.test');

        $this->send();

        $this->assertSame(9, (int) $this->row($queued)['status']);
        $this->assertNull($this->row($queued)['send_time']);
        $this->assertSame(0, (int) model('MailLog')->count(['status' => 1]));
    }

}
