<?php

namespace Tests\Feature;

use matrix\db\Model;
use matrix\web\api\MemberAware;
use matrix\web\api\MemberController;
use matrix\web\api\UserAware;
use matrix\web\api\UserController;
use matrix\web\api\VendorAware;
use matrix\web\api\VendorController;
use Tests\Support\DatabaseTestCase;

class AuthTokenTest extends DatabaseTestCase {

    private $saved = [];
    private $alice;
    private $bob;
    private $user;
    private $vendor;

    protected function setUp(): void {
        parent::setUp();

        Model::enableAdministration();

        unset($_SERVER['HTTP_AUTHORIZATION']);

        $this->alice = model('Member')->insert(['username' => 'alice', 'password' => 'Alice123', 'disabled' => false]);
        $this->bob = model('Member')->insert(['username' => 'bob', 'password' => 'Bob12345', 'disabled' => false]);
        $this->user = model('User')->insert(['id' => 5000, 'username' => 'admin2', 'password' => 'Admin123', 'begin_date' => '2020-01-01', 'disabled' => false]);
        $this->vendor = model('Vendor')->insert(['username' => 'shop', 'password' => 'Shop1234', 'disabled' => false]);
    }

    protected function tearDown(): void {
        foreach ($this->saved as $token => $value) {
            set_cfg($token, $value);
        }

        $this->saved = [];

        unset($_SERVER['HTTP_AUTHORIZATION']);
    }

    private function config($token, $value) {
        if (!array_key_exists($token, $this->saved)) {
            $this->saved[$token] = cfg($token);
        }

        set_cfg($token, $value);
    }

    private function token($type, $targetId) {
        $token = bin2hex(random_bytes(32));
        $data = model('AuthToken')->insert(['token' => $token, 'type' => $type, 'target_id' => $targetId, 'user_agent' => 'phpunit']);

        return [$token, $data['id']];
    }

    private function age($id, $idleSeconds, $createdSeconds) {
        self::pdo()->prepare('UPDATE base_auth_token SET modify_time = ?, create_time = ? WHERE id = ?')->execute([
            date('Y-m-d H:i:s', time() - $idleSeconds),
            date('Y-m-d H:i:s', time() - $createdSeconds),
            $id,
        ]);
    }

    private function row($id) {
        $statement = self::pdo()->prepare('SELECT * FROM base_auth_token WHERE id = ?');
        $statement->execute([$id]);

        return $statement->fetch(\PDO::FETCH_ASSOC);
    }

    private function expired($id) {
        return $this->row($id)['expire_time'] !== null;
    }

    private function as($class, $token) {
        if ($token === null) {
            unset($_SERVER['HTTP_AUTHORIZATION']);
        } else {
            $_SERVER['HTTP_AUTHORIZATION'] = $token;
        }

        return new $class();
    }

    private function member($token) {
        return $this->as(AuthTokenMemberProbe::class, "Bearer {$token}")->member();
    }

    private function user($token) {
        return $this->as(AuthTokenUserProbe::class, "Bearer {$token}")->user();
    }

    private function vendor($token) {
        return $this->as(AuthTokenVendorProbe::class, "Bearer {$token}")->vendor();
    }

    private function days($days) {
        return $days * 86400;
    }

    public function testDefaults() {
        $this->assertSame(2592000, cfg('security.token-idle-seconds'));
        $this->assertSame(7776000, cfg('security.token-lifetime-seconds'));
    }

    public function testFreshTokenWorks() {
        [$token] = $this->token(2, $this->alice['id']);

        $member = $this->member($token);

        $this->assertSame($this->alice['id'], $member['id']);
        $this->assertSame($token, $member['token']);
    }

    public function testTokenWithoutBearerPrefixIsAccepted() {
        [$token] = $this->token(2, $this->alice['id']);

        $this->assertSame($this->alice['id'], $this->as(AuthTokenMemberProbe::class, $token)->member()['id']);
    }

    public function testUsageRefreshesModifyTime() {
        [$token, $id] = $this->token(2, $this->alice['id']);

        $this->age($id, $this->days(29), $this->days(89));

        $before = $this->row($id)['modify_time'];

        $this->assertSame($this->alice['id'], $this->member($token)['id']);

        $after = $this->row($id)['modify_time'];

        $this->assertGreaterThan($before, $after);
        $this->assertGreaterThan(time() - 120, strtotime($after));
        $this->assertFalse($this->expired($id));
    }

    public function testIdleTokenExpires() {
        [$token, $id] = $this->token(2, $this->alice['id']);

        $this->age($id, $this->days(31), $this->days(40));

        $this->assertFalse($this->member($token));
        $this->assertTrue($this->expired($id));

        $this->age($id, 0, 0);

        $this->assertFalse($this->member($token));
    }

    public function testIdleBoundary() {
        [$token, $id] = $this->token(2, $this->alice['id']);

        $this->age($id, 2592000 - 60, 2592000 - 60);
        $this->assertNotFalse($this->member($token));

        $this->age($id, 2592000 + 60, 2592000 + 60);
        $this->assertFalse($this->member($token));
    }

    public function testLifetimeExpiresActiveToken() {
        [$token, $id] = $this->token(2, $this->alice['id']);

        $this->age($id, 0, $this->days(91));

        $this->assertFalse($this->member($token));
        $this->assertTrue($this->expired($id));
    }

    public function testLifetimeBoundary() {
        [$token, $id] = $this->token(2, $this->alice['id']);

        $this->age($id, 0, 7776000 - 60);
        $this->assertNotFalse($this->member($token));

        $this->age($id, 0, 7776000 + 60);
        $this->assertFalse($this->member($token));
    }

    public function testZeroDisablesIdleExpiry() {
        $this->config('security.token-idle-seconds', 0);

        [$token, $id] = $this->token(2, $this->alice['id']);

        $this->age($id, $this->days(80), $this->days(80));

        $this->assertNotFalse($this->member($token));

        $this->age($id, $this->days(80), $this->days(100));

        $this->assertFalse($this->member($token));
    }

    public function testZeroDisablesLifetimeExpiry() {
        $this->config('security.token-lifetime-seconds', 0);

        [$token, $id] = $this->token(2, $this->alice['id']);

        $this->age($id, $this->days(1), $this->days(1000));

        $this->assertNotFalse($this->member($token));

        $this->age($id, $this->days(31), $this->days(1000));

        $this->assertFalse($this->member($token));
    }

    public function testBothZeroNeverExpires() {
        $this->config('security.token-idle-seconds', 0);
        $this->config('security.token-lifetime-seconds', 0);

        [$token, $id] = $this->token(2, $this->alice['id']);

        $this->age($id, $this->days(5000), $this->days(5000));

        $this->assertNotFalse($this->member($token));
        $this->assertFalse($this->expired($id));
    }

    public function testCustomIdleSeconds() {
        $this->config('security.token-idle-seconds', 3600);

        [$token, $id] = $this->token(2, $this->alice['id']);

        $this->age($id, 3700, 3700);

        $this->assertFalse($this->member($token));
    }

    public function testExpiredTokenStaysExpired() {
        [$token, $id] = $this->token(2, $this->alice['id']);

        self::pdo()->prepare('UPDATE base_auth_token SET expire_time = ? WHERE id = ?')->execute([date('Y-m-d H:i:s', time() + 3600), $id]);

        $this->assertFalse($this->member($token));
    }

    public function testUserTokenExpiryAndRefresh() {
        [$token, $id] = $this->token(1, $this->user['id']);

        $this->age($id, $this->days(10), $this->days(10));

        $before = $this->row($id)['modify_time'];

        $this->assertSame($this->user['id'], $this->user($token)['id']);
        $this->assertGreaterThan($before, $this->row($id)['modify_time']);

        $this->age($id, $this->days(31), $this->days(31));

        $this->assertFalse($this->user($token));
        $this->assertTrue($this->expired($id));
    }

    public function testVendorTokenExpiryAndRefresh() {
        [$token, $id] = $this->token(3, $this->vendor['id']);

        $this->age($id, $this->days(10), $this->days(10));

        $before = $this->row($id)['modify_time'];

        $this->assertSame($this->vendor['id'], $this->vendor($token)['id']);
        $this->assertGreaterThan($before, $this->row($id)['modify_time']);

        $this->age($id, 0, $this->days(91));

        $this->assertFalse($this->vendor($token));
        $this->assertTrue($this->expired($id));
    }

    public function testTokenTypesAreNotInterchangeable() {
        [$memberToken] = $this->token(2, $this->user['id']);
        [$userToken] = $this->token(1, $this->vendor['id']);
        [$vendorToken] = $this->token(3, $this->alice['id']);

        $this->assertFalse($this->user($memberToken));
        $this->assertFalse($this->vendor($memberToken));
        $this->assertFalse($this->member($userToken));
        $this->assertFalse($this->vendor($userToken));
        $this->assertFalse($this->member($vendorToken));
        $this->assertFalse($this->user($vendorToken));
    }

    /**
     * @dataProvider missingTokens
     */
    public function testMissingOrEmptyTokenIsRejected($header) {
        $this->token(2, $this->alice['id']);

        $this->assertFalse($this->as(AuthTokenMemberProbe::class, $header)->member());
        $this->assertFalse($this->as(AuthTokenUserProbe::class, $header)->user());
        $this->assertFalse($this->as(AuthTokenVendorProbe::class, $header)->vendor());
    }

    public function missingTokens() {
        return [
            'no header' => [null],
            'empty' => [''],
            'bearer only' => ['Bearer '],
            'unknown' => ['Bearer ' . str_repeat('a', 64)],
        ];
    }

    public function testDisabledMemberTokenIsRejected() {
        [$token] = $this->token(2, $this->alice['id']);

        self::pdo()->exec("UPDATE base_member SET disabled = true WHERE id = {$this->alice['id']}");

        $this->assertFalse($this->member($token));
    }

    public function testLogoutInvalidatesToken() {
        [$token, $id] = $this->token(2, $this->bob['id']);

        $probe = $this->as(AuthTokenMemberProbe::class, "Bearer {$token}");

        $this->assertNotFalse($probe->member());

        $probe->logout();

        $this->assertTrue($this->expired($id));
        $this->assertFalse($this->member($token));
    }

    public function testMemberPasswordChangeRevokesOnlyItsTokens() {
        $a1 = $this->token(2, $this->alice['id']);
        $a2 = $this->token(2, $this->alice['id']);
        $b1 = $this->token(2, $this->bob['id']);
        $sameIdOtherType = $this->token(1, $this->alice['id']);

        model('Member')->update(['id' => $this->alice['id'], 'password' => 'Alice456']);

        $this->assertTrue($this->expired($a1[1]));
        $this->assertTrue($this->expired($a2[1]));
        $this->assertFalse($this->expired($b1[1]));
        $this->assertFalse($this->expired($sameIdOtherType[1]));
        $this->assertFalse($this->member($a1[0]));
        $this->assertSame($this->bob['id'], $this->member($b1[0])['id']);
        $this->assertTrue(password_verify('Alice456', model('Member')->get($this->alice['id'])['password']));
    }

    public function testRevocationKeepsEarlierExpireTime() {
        [, $id] = $this->token(2, $this->alice['id']);

        self::pdo()->prepare('UPDATE base_auth_token SET expire_time = ? WHERE id = ?')->execute(['2020-01-01 00:00:00', $id]);

        model('Member')->update(['id' => $this->alice['id'], 'password' => 'Alice456']);

        $this->assertSame('2020-01-01 00:00:00', $this->row($id)['expire_time']);
    }

    public function testNonPasswordUpdatesKeepTokens() {
        [$token, $id] = $this->token(2, $this->alice['id']);

        model('Member')->update(['id' => $this->alice['id'], 'name' => 'Alice']);

        $this->assertFalse($this->expired($id));

        model('Member')->update(model('Member')->get($this->alice['id']));

        $this->assertFalse($this->expired($id));
        $this->assertSame($this->alice['id'], $this->member($token)['id']);
    }

    public function testUserPasswordChangeRevokesUserTokens() {
        $user = $this->token(1, $this->user['id']);
        $member = $this->token(2, $this->user['id']);

        model('User')->update(['id' => $this->user['id'], 'password' => 'Admin456']);

        $this->assertTrue($this->expired($user[1]));
        $this->assertFalse($this->expired($member[1]));
        $this->assertFalse($this->user($user[0]));
    }

    public function testVendorPasswordChangeRevokesVendorTokens() {
        $vendor = $this->token(3, $this->vendor['id']);
        $member = $this->token(2, $this->vendor['id']);

        model('Vendor')->update(['id' => $this->vendor['id'], 'password' => 'Shop5678']);

        $this->assertTrue($this->expired($vendor[1]));
        $this->assertFalse($this->expired($member[1]));
        $this->assertFalse($this->vendor($vendor[0]));
    }

    public function testRevocationInsideTransactionIsRolledBackWithIt() {
        [, $id] = $this->token(2, $this->alice['id']);

        db()->begin();

        try {
            model('Member')->update(['id' => $this->alice['id'], 'password' => 'Alice456']);
        } finally {
            db()->rollback();
        }

        $this->assertFalse($this->expired($id));
        $this->assertTrue(password_verify('Alice123', $this->passwordOf('base_member', $this->alice['id'])));
    }

    private function passwordOf($table, $id) {
        return self::pdo()->query("SELECT password FROM {$table} WHERE id = {$id}")->fetchColumn();
    }

    public function testApiLoginIssuesRandomHexToken() {
        $login = new \matrix\web\api\member\Login();
        $first = (function () {
            return $this->process(['username' => 'bob', 'password' => 'Bob12345']);
        })->call($login);
        $second = (function () {
            return $this->process(['username' => 'bob', 'password' => 'Bob12345']);
        })->call(new \matrix\web\api\member\Login());

        $this->assertMatchesRegularExpression('/^[0-9a-f]{64}$/', $first['token']);
        $this->assertNotSame($first['token'], $second['token']);
        $this->assertSame($this->bob['id'], $this->member($first['token'])['id']);
    }

    /**
     * @dataProvider controllers
     */
    public function testControllersRespond401WithoutValidToken($class, $header) {
        $_SERVER['HTTP_AUTHORIZATION'] = $header;

        $controller = new $class();

        ob_start();

        try {
            $controller->execute();
        } finally {
            $output = ob_get_clean();
        }

        $this->assertSame('', $output);
        $this->assertSame(401, $controller->response()->status());
    }

    public function controllers() {
        return [
            'member none' => [MemberController::class, ''],
            'user none' => [UserController::class, ''],
            'vendor none' => [VendorController::class, ''],
            'member bogus' => [MemberController::class, 'Bearer nope'],
            'user bogus' => [UserController::class, 'Bearer nope'],
            'vendor bogus' => [VendorController::class, 'Bearer nope'],
        ];
    }

    public function testControllerRespond401ForExpiredToken() {
        [$token, $id] = $this->token(2, $this->alice['id']);

        $this->age($id, $this->days(31), $this->days(31));

        $_SERVER['HTTP_AUTHORIZATION'] = "Bearer {$token}";

        $controller = new MemberController();
        $authenticated = (function () {
            return $this->authenticate();
        })->call($controller);

        $this->assertFalse($authenticated);
        $this->assertSame(401, $controller->response()->status());
        $this->assertFalse(defined('MEMBER_ID'));
    }

    /**
     * @runInSeparateProcess
     * @preserveGlobalState disabled
     */
    public function testControllersAuthenticateWithValidTokens() {
        [$memberToken] = $this->token(2, $this->alice['id']);
        [$userToken] = $this->token(1, $this->user['id']);
        [$vendorToken] = $this->token(3, $this->vendor['id']);

        $authenticate = function ($class, $token) {
            $_SERVER['HTTP_AUTHORIZATION'] = "Bearer {$token}";

            $controller = new $class();
            $result = (function () {
                return $this->authenticate();
            })->call($controller);

            $this->assertTrue($result);
        };

        $authenticate(MemberController::class, $memberToken);
        $authenticate(UserController::class, $userToken);
        $authenticate(VendorController::class, $vendorToken);

        $this->assertSame($this->alice['id'], MEMBER_ID);
        $this->assertSame($memberToken, MEMBER_TOKEN);
        $this->assertSame($this->user['id'], USER_ID);
        $this->assertSame(3, USER_LEVEL);
        $this->assertSame($this->vendor['id'], VENDOR_ID);
    }

    /**
     * @runInSeparateProcess
     * @preserveGlobalState disabled
     */
    public function testPasswordChangeWorksWithoutAuthTokenTable() {
        $pdo = self::pdo();

        $pdo->exec('ALTER TABLE base_auth_token RENAME TO base_auth_token_hidden');

        try {
            db()->begin();

            $result = model('Member')->update(['id' => $this->alice['id'], 'password' => 'Alice456']);

            db()->commit();
        } finally {
            $pdo->exec('ALTER TABLE IF EXISTS base_auth_token_hidden RENAME TO base_auth_token');
        }

        $this->assertNotFalse($result);
        $this->assertTrue(password_verify('Alice456', $this->passwordOf('base_member', $this->alice['id'])));
    }

}

class AuthTokenMemberProbe {

    use MemberAware;

    public function logout() {
        $this->invalidate();
    }

}

class AuthTokenUserProbe {

    use UserAware;

}

class AuthTokenVendorProbe {

    use VendorAware;

}
