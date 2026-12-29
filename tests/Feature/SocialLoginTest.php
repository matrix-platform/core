<?php

namespace Tests\Feature;

use matrix\db\Model;
use matrix\web\member\GoogleLogin;
use matrix\web\member\LineLogin;
use Tests\Support\DatabaseTestCase;

/**
 * LINE 端點指向本機假伺服器；Google SDK 不在相依內，以同名的本機替身類別取代。
 */
class SocialLoginTest extends DatabaseTestCase {

    private $line;
    private $server;
    private $folder;

    protected function setUp(): void {
        parent::setUp();

        Model::enableAdministration();

        $_SERVER['HTTP_HOST'] = 'shop.example.test';
        $_COOKIE = [];
        $this->line = load_cfg('line');
    }

    protected function tearDown(): void {
        foreach (['token_url', 'profile_url', 'client_id', 'client_secret'] as $key) {
            set_cfg("line.{$key}", $this->line[$key] ?? null);
        }

        if ($this->server) {
            proc_terminate($this->server);
            proc_close($this->server);
            $this->server = null;
        }

        unset($_SERVER['HTTP_HOST']);
    }

    private function startLineServer(array $profile) {
        $this->folder = APP_DATA . 'line-' . bin2hex(random_bytes(4)) . '/';
        mkdir($this->folder, 0700, true);

        file_put_contents($this->folder . 'profile.json', json_encode($profile));
        file_put_contents($this->folder . 'router.php', <<<'PHP'
<?php
file_put_contents(__DIR__ . '/requests', json_encode([
    'path' => $_SERVER['REQUEST_URI'],
    'authorization' => $_SERVER['HTTP_AUTHORIZATION'] ?? null,
    'body' => file_get_contents('php://input'),
]) . "\n", FILE_APPEND);
echo $_SERVER['REQUEST_URI'] === '/token' ? '{"access_token":"fake-token"}' : file_get_contents(__DIR__ . '/profile.json');
PHP
        );

        $socket = stream_socket_server('tcp://127.0.0.1:0');
        $address = stream_socket_get_name($socket, false);
        fclose($socket);

        $this->server = proc_open([PHP_BINARY, '-S', $address, $this->folder . 'router.php'], [1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']], $pipes);

        for ($i = 0; $i < 100 && !($connection = @fsockopen('127.0.0.1', (int) substr(strrchr($address, ':'), 1))); $i++) {
            usleep(20000);
        }

        fclose($connection);

        set_cfg('line.token_url', "http://{$address}/token");
        set_cfg('line.profile_url', "http://{$address}/profile");
        set_cfg('line.client_id', 'channel-1');
        set_cfg('line.client_secret', 'secret-1');
    }

    private function lineCallback(array $session = []) {
        $controller = new SocialLoginLine();
        $controller->session = $session + ['LINE_LOGIN_STATE' => 'abc'];

        return $controller;
    }

    private function loginLogs() {
        return (int) self::pdo()->query('SELECT COUNT(*) FROM base_member_log WHERE type = 1')->fetchColumn();
    }

    public function testLineLoginCreatesPasswordlessMember() {
        $this->startLineServer(['userId' => 'U-100', 'displayName' => '虛構使用者']);
        $controller = $this->lineCallback(['RETURN_PATH' => '/member/orders']);

        $result = $controller->run(['state' => 'abc', 'code' => 'auth-code']);

        $this->assertSame(['success' => true, 'view' => '302.php', 'path' => '/member/orders'], $result);

        $member = model('Member')->find(['username' => 'U-100']);

        $this->assertSame('虛構使用者', $member['name']);
        $this->assertNull($member['password']);
        $this->assertSame($member['id'], $controller->session['Member']['id']);
        $this->assertSame([$member['id']], $controller->initialized);
        $this->assertSame(1, $this->loginLogs());

        $requests = array_map(function ($line) {
            return json_decode($line, true);
        }, file($this->folder . 'requests'));

        parse_str($requests[0]['body'], $body);

        $this->assertSame([
            'grant_type' => 'authorization_code',
            'code' => 'auth-code',
            'redirect_uri' => 'http://shop.example.test/member/line-login',
            'client_id' => 'channel-1',
            'client_secret' => 'secret-1',
        ], $body);
        $this->assertSame('Bearer fake-token', $requests[1]['authorization']);
    }

    public function testLineLoginReusesExistingMemberAndRejectsUnsafeReturnPath() {
        $existing = model('Member')->insert(['username' => 'U-100', 'name' => 'Original', 'disabled' => false]);
        $this->startLineServer(['userId' => 'U-100', 'displayName' => 'Changed']);
        $controller = $this->lineCallback(['RETURN_PATH' => '//evil.example.test']);

        $result = $controller->run(['state' => 'abc', 'code' => 'c']);

        $this->assertSame(APP_ROOT, $result['path']);
        $this->assertSame($existing['id'], $controller->session['Member']['id']);
        $this->assertSame('Original', $controller->session['Member']['name']);
        $this->assertSame([], $controller->initialized);
    }

    public function testSocialLoginCannotTakeOverPasswordAccount() {
        model('Member')->insert(['username' => 'U-100', 'password' => 'Secret123', 'disabled' => false]);
        $this->startLineServer(['userId' => 'U-100']);
        $controller = $this->lineCallback();

        $this->assertSame(['error' => 'error.member-disabled'], $controller->run(['state' => 'abc', 'code' => 'c']));
        $this->assertArrayNotHasKey('Member', $controller->session);
        $this->assertSame(0, $this->loginLogs());
    }

    public function testDisabledSocialMemberCannotLogIn() {
        model('Member')->insert(['username' => 'U-100', 'disabled' => true]);
        $this->startLineServer(['userId' => 'U-100']);
        $controller = $this->lineCallback();

        $this->assertSame(['error' => 'error.member-disabled'], $controller->run(['state' => 'abc', 'code' => 'c']));
        $this->assertArrayNotHasKey('Member', $controller->session);
    }

    public function testLineProfileWithoutUserIdCreatesNothing() {
        $this->startLineServer(['displayName' => 'nobody']);

        $this->assertSame(['error' => 'error.invalid-line-profile'], $this->lineCallback()->run(['state' => 'abc', 'code' => 'c']));
        $this->assertSame(0, (int) model('Member')->count());
    }

    /**
     * @runInSeparateProcess
     * @preserveGlobalState disabled
     */
    public function testGoogleLoginCreatesMemberFromProfile() {
        eval('namespace Google {
            class Client {
                public function setAuthConfig($file) {}
                public function setRedirectUri($uri) {}
                public function authenticate($code) { return $code === "good" ? ["access_token" => "t"] : []; }
            }
        }
        namespace Google\Service {
            class Oauth2 {
                public $userinfo;
                public function __construct($client) {
                    $this->userinfo = new class() {
                        public function get() { return (object) ["id" => "g-1", "name" => "Test User", "email" => "user@example.test"]; }
                    };
                }
            }
        }');

        $controller = new SocialLoginGoogle();
        $controller->path('/member/google-login');
        $controller->session = ['GOOGLE_LOGIN_STATE' => 'abc'];

        $result = $controller->run(['state' => 'abc', 'code' => 'good']);

        $this->assertTrue($result['success']);

        $member = model('Member')->find(['username' => 'g-1']);

        $this->assertSame('Test User', $member['name']);
        $this->assertSame('user@example.test', $member['mail']);
        $this->assertSame($member['id'], $controller->session['Member']['id']);
    }

}

trait SocialLoginSession {

    public $session = [];
    public $initialized = [];

    protected function get($name) {
        return $this->session[$name] ?? null;
    }

    protected function set($name, $value) {
        $this->session[$name] = $value;
    }

    protected function remove($name) {
        unset($this->session[$name]);
    }

    protected function regenerate() {
    }

    protected function initMember($member) {
        $this->initialized[] = $member['id'];
    }

    public function run($form) {
        return $this->process($form);
    }

}

class SocialLoginLine extends LineLogin {

    use SocialLoginSession;

}

class SocialLoginGoogle extends GoogleLogin {

    use SocialLoginSession;

}
