<?php

namespace Tests\Unit;

use Google\Client;
use matrix\web\member\GoogleLogin;
use matrix\web\member\LineLogin;
use matrix\web\member\login\Google;
use matrix\web\member\login\Line;
use PHPUnit\Framework\TestCase;

trait OAuthFakeSession {

    public $session = [];

    protected function get($name) {
        return $this->session[$name] ?? null;
    }

    protected function set($name, $value) {
        $this->session[$name] = $value;
    }

    protected function remove($name) {
        unset($this->session[$name]);
    }

}

class OAuthLineCallback extends LineLogin {

    use OAuthFakeSession;

    public function run($form) {
        return $this->process($form);
    }

}

class OAuthGoogleCallback extends GoogleLogin {

    use OAuthFakeSession;

    public function run($form) {
        return $this->process($form);
    }

}

class OAuthLineUrl {

    use Line, OAuthFakeSession;

}

class OAuthGoogleUrl {

    use Google, OAuthFakeSession;

}

class OAuthStateTest extends TestCase {

    private $host;
    private $line;

    protected function setUp(): void {
        $this->host = $_SERVER['HTTP_HOST'] ?? null;
        $this->line = load_cfg('line');
        $_SERVER['HTTP_HOST'] = 'shop.example.com';

        set_cfg('line.token_url', 'data:,' . json_encode(['access_token' => 'tok']));
        set_cfg('line.profile_url', 'data:,{}');
    }

    protected function tearDown(): void {
        $_SERVER['HTTP_HOST'] = $this->host;

        foreach (['token_url', 'profile_url'] as $key) {
            set_cfg("line.{$key}", $this->line[$key]);
        }
    }

    private function line($state) {
        $line = new OAuthLineCallback();

        if ($state !== null) {
            $line->session['LINE_LOGIN_STATE'] = $state;
        }

        return $line;
    }

    public function testLineAuthUrlCarriesRandomStateStoredInSession() {
        $first = new OAuthLineUrl();
        $url = $first->getLineAuthUrl();
        parse_str(parse_url($url, PHP_URL_QUERY), $query);

        $this->assertStringStartsWith($this->line['auth_url'] . '?', $url);
        $this->assertMatchesRegularExpression('/^[0-9a-f]{32}$/', $query['state']);
        $this->assertSame($query['state'], $first->session['LINE_LOGIN_STATE']);
        $this->assertSame('http://shop.example.com/member/line-login', $query['redirect_uri']);

        $second = new OAuthLineUrl();
        $second->getLineAuthUrl();

        $this->assertNotSame($first->session['LINE_LOGIN_STATE'], $second->session['LINE_LOGIN_STATE']);
    }

    public function testLineRejectsBadState() {
        $state = str_repeat('a', 32);
        $cases = [
            'wrong' => [$state, ['state' => str_repeat('b', 32), 'code' => 'c']],
            'prefix' => [$state, ['state' => substr($state, 0, 31), 'code' => 'c']],
            'missing in form' => [$state, ['code' => 'c']],
            'empty in form' => [$state, ['state' => '', 'code' => 'c']],
            'array in form' => [$state, ['state' => [$state], 'code' => 'c']],
            'missing in session' => [null, ['state' => $state, 'code' => 'c']],
            'missing everywhere' => [null, ['code' => 'c']],
            'non-string in session' => [0, ['state' => '0', 'code' => 'c']],
        ];

        foreach ($cases as $label => list($stored, $form)) {
            $line = $this->line($stored);

            $this->assertSame(['error' => 'error.invalid-line-state'], $line->run($form), $label);
            $this->assertArrayNotHasKey('LINE_LOGIN_STATE', $line->session, $label);
        }
    }

    public function testLineStateCannotBeRetriedAfterFailure() {
        $line = $this->line('abc');

        $this->assertSame('error.invalid-line-state', $line->run(['state' => 'xyz', 'code' => 'c'])['error']);
        $this->assertSame('error.invalid-line-state', $line->run(['state' => 'abc', 'code' => 'c'])['error']);
    }

    public function testLineCorrectStatePassesGuardOnlyOnce() {
        $line = $this->line('abc');

        $this->assertSame(['error' => 'error.invalid-line-profile'], $line->run(['state' => 'abc', 'code' => 'c']));
        $this->assertArrayNotHasKey('LINE_LOGIN_STATE', $line->session);
        $this->assertSame(['error' => 'error.invalid-line-state'], $line->run(['state' => 'abc', 'code' => 'c']));
    }

    public function testLineCorrectStateWithoutAccessToken() {
        set_cfg('line.token_url', 'data:,{}');

        $this->assertSame(['error' => 'error.invalid-line-access-token'], $this->line('abc')->run(['state' => 'abc', 'code' => 'c']));
    }

    /**
     * @runInSeparateProcess
     * @preserveGlobalState disabled
     */
    public function testGoogleAuthUrlCarriesRandomStateStoredInSession() {
        require __DIR__ . '/fixtures/web/google-client.php';
        $_SERVER['HTTP_HOST'] = 'shop.example.com';

        $first = new OAuthGoogleUrl();
        parse_str(parse_url($first->getGoogleAuthUrl(), PHP_URL_QUERY), $query);

        $this->assertMatchesRegularExpression('/^[0-9a-f]{32}$/', $query['state']);
        $this->assertSame($query['state'], $first->session['GOOGLE_LOGIN_STATE']);
        $this->assertSame('http://shop.example.com/member/google-login', $query['redirect_uri']);

        $second = new OAuthGoogleUrl();
        $second->getGoogleAuthUrl();

        $this->assertNotSame($first->session['GOOGLE_LOGIN_STATE'], $second->session['GOOGLE_LOGIN_STATE']);
    }

    /**
     * @runInSeparateProcess
     * @preserveGlobalState disabled
     */
    public function testGoogleRejectsBadStateBeforeExchangingCode() {
        require __DIR__ . '/fixtures/web/google-client.php';
        $_SERVER['HTTP_HOST'] = 'shop.example.com';

        $cases = [
            'no state (login csrf)' => [null, ['code' => 'attacker-code']],
            'wrong' => ['abc', ['state' => 'abd', 'code' => 'attacker-code']],
            'array' => ['abc', ['state' => ['abc'], 'code' => 'attacker-code']],
            'missing in session' => [null, ['state' => 'abc', 'code' => 'attacker-code']],
        ];

        foreach ($cases as $label => list($stored, $form)) {
            $google = new OAuthGoogleCallback();

            if ($stored !== null) {
                $google->session['GOOGLE_LOGIN_STATE'] = $stored;
            }

            $this->assertSame(['error' => 'error.invalid-google-state'], $google->run($form), $label);
            $this->assertArrayNotHasKey('GOOGLE_LOGIN_STATE', $google->session, $label);
        }

        $this->assertSame([], Client::$calls);
    }

    /**
     * @runInSeparateProcess
     * @preserveGlobalState disabled
     */
    public function testGoogleCorrectStatePassesGuardOnlyOnce() {
        require __DIR__ . '/fixtures/web/google-client.php';
        $_SERVER['HTTP_HOST'] = 'shop.example.com';

        $google = (new OAuthGoogleCallback())->path('/member/google-login');
        $google->session['GOOGLE_LOGIN_STATE'] = 'abc';

        $this->assertSame(['error' => 'error.invalid-google-access-token'], $google->run(['state' => 'abc', 'code' => 'good-code']));
        $this->assertContains(['authenticate', 'good-code'], Client::$calls);
        $this->assertArrayNotHasKey('GOOGLE_LOGIN_STATE', $google->session);

        Client::$calls = [];

        $this->assertSame(['error' => 'error.invalid-google-state'], $google->run(['state' => 'abc', 'code' => 'good-code']));
        $this->assertSame([], Client::$calls);
    }

    public function testStateErrorsAreTranslated() {
        foreach (['error.invalid-line-state', 'error.invalid-google-state'] as $token) {
            $this->assertNotSame("{{$token}}", i18n($token), $token);
        }
    }

}
