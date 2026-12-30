<?php

namespace Tests\Feature;

use matrix\utility\Func;
use PDO;
use Tests\Support\DatabaseTestCase;

class FnMailSmsStream {

    public static $requests = [];
    public static $response = '';

    public $context;

    private $sent = false;

    public function stream_open($path, $mode, $options, &$opened) {
        self::$requests[] = ['url' => $path, 'http' => stream_context_get_options($this->context)['http'] ?? []];

        return true;
    }

    public function stream_read($count) {
        if ($this->sent) {
            return '';
        }

        $this->sent = true;

        return self::$response;
    }

    public function stream_eof() {
        return $this->sent;
    }

    public function stream_stat() {
        return [];
    }

}

class FnMailSmsTest extends DatabaseTestCase {

    private $smtp;

    protected function setUp(): void {
        parent::setUp();

        FnMailSmsStream::$requests = [];
        FnMailSmsStream::$response = '';
        stream_wrapper_register('fakefn', FnMailSmsStream::class);
        set_i18n('template/sms-warning.to', null);
    }

    protected function tearDown(): void {
        if (in_array('fakefn', stream_get_wrappers())) {
            stream_wrapper_unregister('fakefn');
        }

        if ($this->smtp) {
            proc_terminate($this->smtp);
            proc_close($this->smtp);
            $this->smtp = null;
        }
    }

    private function rows($table) {
        return self::pdo()->query("SELECT * FROM {$table} ORDER BY id")->fetchAll(PDO::FETCH_ASSOC);
    }

    private static function mail($overrides = []) {
        return array_replace(load_cfg('gmail'), [
            'mailer' => 'gmail',
            'from' => '測試商店',
            'sender' => 'shop@example.test',
            'host' => '127.0.0.1',
            'port' => 9,
            'secure' => null,
            'to' => 'buyer@example.test',
            'subject' => '訂單 {{ no }}',
            'content' => '<p>{{ no }} 已成立</p>',
            'no' => 'A001',
        ], $overrides);
    }

    private function sms($method, $response, $overrides = []) {
        FnMailSmsStream::$response = $response;

        return Func::send_sms(array_replace(load_cfg('sms'), [
            'method' => $method,
            'key' => 'k',
            'url' => 'fakefn://sms/?d={{ mobile }}',
            'mobile' => '0912345678',
            'text' => '內容',
        ], $overrides));
    }

    private function smtpPort() {
        $script = APP_DATA . 'smtp.php';

        file_put_contents($script, '<?php
$server = stream_socket_server("tcp://127.0.0.1:0");
echo stream_socket_get_name($server, false), "\n";
$client = stream_socket_accept($server, 20);
fwrite($client, "220 fake\r\n");
$data = false;
while (($line = fgets($client)) !== false) {
    if ($data) {
        if ($line === ".\r\n") { $data = false; fwrite($client, "250 OK\r\n"); }
        continue;
    }
    $verb = strtoupper(substr($line, 0, 4));
    if ($verb === "DATA") { $data = true; fwrite($client, "354 go\r\n"); }
    elseif ($verb === "QUIT") { fwrite($client, "221 bye\r\n"); break; }
    else { fwrite($client, "250 OK\r\n"); }
}
');

        $this->smtp = proc_open([PHP_BINARY, $script], [1 => ['pipe', 'w']], $pipes);

        return (int) substr(strrchr(trim(fgets($pipes[1])), ':'), 1);
    }

    public function testAsyncMailIsOnlyLoggedAsPending() {
        $this->assertTrue(Func::send_mail(self::mail(['async' => true])));

        $log = $this->rows('base_mail_log');

        $this->assertCount(1, $log);
        $this->assertSame('gmail', $log[0]['mailer']);
        $this->assertSame('shop@example.test', $log[0]['sender']);
        $this->assertSame('buyer@example.test', $log[0]['receiver']);
        $this->assertSame('訂單 A001', $log[0]['subject']);
        $this->assertSame('<p>A001 已成立</p>', $log[0]['content']);
        $this->assertSame(1, (int) $log[0]['status']);
    }

    public function testSandboxRedirectsReceiverAndKeepsOriginalInSubject() {
        Func::send_mail(self::mail(['async' => true, 'sandbox' => 'qa@example.test']));

        $log = $this->rows('base_mail_log')[0];

        $this->assertSame('qa@example.test', $log['receiver']);
        $this->assertSame('訂單 A001 (buyer@example.test)', $log['subject']);
    }

    public function testDeliveredMailIsLoggedAsSent() {
        $this->assertTrue(Func::send_mail(self::mail(['port' => $this->smtpPort()])));

        $this->assertSame(0, (int) $this->rows('base_mail_log')[0]['status']);
    }

    public function testFailedDeliveryIsLoggedAsError() {
        $this->assertFalse(Func::send_mail(self::mail()));

        $this->assertSame(9, (int) $this->rows('base_mail_log')[0]['status']);
        $this->assertNotEmpty(glob(APP_LOG . 'cli-error-*'));
    }

    public function testQueuedMailPostsEncryptedLogToQueueService() {
        FnMailSmsStream::$response = '{"success":true}';

        $result = Func::send_mail(self::mail(['queue' => 'fakefn://queue/add', 'username' => 'svc', 'password' => 'queue-secret']));

        $this->assertTrue($result);
        $this->assertCount(1, FnMailSmsStream::$requests);

        $request = FnMailSmsStream::$requests[0];
        $body = json_decode($request['http']['content'], true);
        $sent = json_decode(Func::decrypt($body['data'], 'queue-secret'), true);
        $log = $this->rows('base_mail_log')[0];

        $this->assertSame('POST', $request['http']['method']);
        $this->assertSame('svc', $body['mailer']);
        $this->assertEquals($log['id'], $sent['id']);
        $this->assertSame('訂單 A001', $sent['subject']);
        $this->assertSame('測試商店', $log['sender']);
        $this->assertSame('fakefn://queue/add', $log['mailer']);
    }

    public function queueFailures() {
        return [['{"success":false}'], ['not json'], ['']];
    }

    /**
     * @dataProvider queueFailures
     */
    public function testQueueRejectionReturnsFalse($response) {
        FnMailSmsStream::$response = $response;

        $this->assertFalse(Func::send_mail(self::mail(['queue' => 'fakefn://queue/add', 'username' => 'svc', 'password' => 's'])));
    }

    public function testUnreachableQueueReturnsFalse() {
        $this->assertFalse(Func::send_mail(self::mail(['queue' => 'http://127.0.0.1:9/', 'username' => 'svc', 'password' => 's'])));
        $this->assertCount(1, $this->rows('base_mail_log'));
    }

    public function testMailSubjectKeepsSpecialCharacters() {
        Func::send_mail(self::mail(['async' => true, 'no' => 'A&B "1"']));

        $this->assertSame('訂單 A&B "1"', $this->rows('base_mail_log')[0]['subject']);
    }

    public function testPrefixReplacesLeadingZeroButLogKeepsLocalNumber() {
        $this->assertTrue($this->sms('mitake', 'statuscode=1', ['prefix' => '886']));

        $this->assertSame('fakefn://sms/?d=886912345678', FnMailSmsStream::$requests[0]['url']);
        $this->assertSame('0912345678', $this->rows('base_sms_log')[0]['receiver']);
    }

    public function successResponses() {
        return [
            ['as1010', '1'],
            ['every8d', '99.0,1,1,0,abc'],
            ['mitake', "[1]\nstatuscode=4\n"],
            ['sms1111', '{"STATUS":"1_OK"}'],
            ['smsget', '{"stats":true,"error_msg":"0|1|500"}'],
        ];
    }

    /**
     * @dataProvider successResponses
     */
    public function testProviderSuccessIsLogged($method, $response) {
        $this->assertTrue($this->sms($method, $response));

        $log = $this->rows('base_sms_log');

        $this->assertCount(1, $log);
        $this->assertSame('內容', $log[0]['content']);
    }

    public function failureResponses() {
        return [
            ['as1010', '0'],
            ['every8d', '0,error'],
            ['every8d', ''],
            ['mitake', 'statuscode=5'],
            ['mitake', 'garbage'],
            ['smsget', '{"stats":false,"error_msg":"bad"}'],
            ['smsget', 'garbage'],
            ['sms1111', 'garbage'],
        ];
    }

    /**
     * @dataProvider failureResponses
     */
    public function testProviderFailureIsNotLogged($method, $response) {
        $this->assertFalse($this->sms($method, $response));
        $this->assertCount(0, $this->rows('base_sms_log'));
    }

    public function testSms1111ReturnsProviderErrorMessage() {
        $this->assertSame('餘額_不足', $this->sms('sms1111', '{"STATUS":"2_餘額_不足"}'));
    }

    public function testTestKeyNeverContactsProvider() {
        foreach (['as1010', 'mitake', 'sms1111', 'smsget'] as $method) {
            $this->assertTrue($this->sms($method, '', ['key' => '00000']), $method);
        }

        $this->assertSame([], FnMailSmsStream::$requests);
        $this->assertCount(4, $this->rows('base_sms_log'));
    }

    public function testAs1010LowBalanceSendsWarningMail() {
        set_i18n('template/sms-warning.to', 'ops@example.test');
        set_i18n('template/sms-warning.sender', 'noreply@example.test');

        try {
            $this->assertFalse($this->sms('as1010', '4'));
        } finally {
            set_i18n('template/sms-warning.to', null);
            set_i18n('template/sms-warning.sender', null);
        }

        $mail = $this->rows('base_mail_log');

        $this->assertCount(1, $mail);
        $this->assertSame('ops@example.test', $mail[0]['receiver']);
        $this->assertSame('當前點數 0 低於安全值 30，請儘速充值。', $mail[0]['content']);
    }

    public function testExplicitUrlEncodeFilterIsNotAppliedTwice() {
        $this->sms('mitake', 'statuscode=1', ['screct' => 'p&w%', 'url' => 'fakefn://sms/?password={{ screct|url_encode }}&d={{ mobile }}']);

        parse_str(parse_url(FnMailSmsStream::$requests[0]['url'], PHP_URL_QUERY), $query);

        $this->assertSame('p&w%', $query['password']);
    }

    public function testMailContentIsStillHtmlEscapedWhenItMatchesSubject() {
        Func::send_mail(self::mail(['async' => true, 'no' => '<b>', 'subject' => '{{ no }}', 'content' => '{{ no }}']));

        $row = $this->rows('base_mail_log')[0];

        $this->assertSame('<b>', $row['subject']);
        $this->assertSame('&lt;b&gt;', $row['content']);
    }

    public function testGatewayCredentialsSurviveUrlBuilding() {
        $this->sms('mitake', 'statuscode=1', ['screct' => 'p&w', 'url' => 'fakefn://sms/?password={{ screct }}&d={{ mobile }}']);

        parse_str(parse_url(FnMailSmsStream::$requests[0]['url'], PHP_URL_QUERY), $query);

        $this->assertSame('p&w', $query['password']);
    }

    public function testCountSmsByIpWithinWindow() {
        $insert = self::pdo()->prepare("INSERT INTO base_sms_log (id, receiver, content, response, ip, create_time, status) VALUES (nextval('base_id'), ?, 'x', 'ok', ?, ?, 0)");

        foreach ([['0911111111', '10.0.0.1', 0], ['0922222222', '10.0.0.1', 30], ['0911111111', '10.0.0.1', 3600], ['0911111111', '10.0.0.2', 0]] as list($mobile, $ip, $age)) {
            $insert->execute([$mobile, $ip, date('Y-m-d H:i:s', time() - $age)]);
        }

        $this->assertSame(2, (int) Func::count_sms('10.0.0.1', 600));
        $this->assertSame(3, (int) Func::count_sms('10.0.0.1', 7200));
        $this->assertSame(0, (int) Func::count_sms('10.0.0.9', 600));
        $this->assertSame(2, (int) Func::count_sms(['receiver' => '0911111111'], 600));
    }

    public function testTemplatesCannotReadMailerSettings() {
        $template = '{{ host }}|{{ port }}|{{ username }}|{{ password }}|{{ sandbox }}|{{ from }}|{{ sender }}|{{ no }}';

        Func::send_mail(self::mail(['async' => true, 'username' => 'svc', 'password' => 'smtp-secret', 'subject' => $template, 'content' => $template]));

        $log = $this->rows('base_mail_log')[0];

        $this->assertSame('|||||測試商店|shop@example.test|A001', $log['subject']);
        $this->assertSame('|||||測試商店|shop@example.test|A001', $log['content']);
    }

    public function testQueuedTemplatesCannotReadTheEncryptionKey() {
        FnMailSmsStream::$response = '{"success":true}';

        Func::send_mail(self::mail(['queue' => 'fakefn://queue/add', 'username' => 'svc', 'password' => 'queue-secret', 'subject' => 'x{{ password }}', 'content' => 'x{{ password }}{{ queue }}']));

        $log = $this->rows('base_mail_log')[0];

        $this->assertSame(['x', 'x'], [$log['subject'], $log['content']]);
        $this->assertNotNull(Func::decrypt(json_decode(FnMailSmsStream::$requests[0]['http']['content'], true)['data'], 'queue-secret'));
    }

}
