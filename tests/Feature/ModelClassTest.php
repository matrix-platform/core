<?php

namespace Tests\Feature;

use matrix\core\AppException;
use Tests\Support\DatabaseTestCase;

class ModelClassTest extends DatabaseTestCase {

    private function fresh($class, $name) {
        $class = "matrix\\model\\{$class}";

        return new $class(db(), table($name));
    }

    private function token($type, $target) {
        return model('AuthToken')->insert(['token' => "tk-{$type}-{$target}", 'type' => $type, 'target_id' => $target]);
    }

    private function expired($token) {
        return model('AuthToken')->get($token['id'])['expire_time'] !== null;
    }

    public function testMemberPasswordIsHashedOnInsertAndOnChangeOnly() {
        $model = $this->fresh('Member', 'Member');
        $row = $model->insert(['username' => 'm', 'password' => 'Secret123']);
        $hash = $model->get($row['id'])['password'];

        $this->assertTrue(password_verify('Secret123', $hash));

        $model->update(['id' => $row['id'], 'name' => 'n']);
        $this->assertSame($hash, $model->get($row['id'])['password']);

        $model->update(array_merge($model->get($row['id']), ['name' => 'again']));
        $this->assertSame($hash, $model->get($row['id'])['password']);

        $model->update(['id' => $row['id'], 'password' => 'Changed123']);
        $this->assertTrue(password_verify('Changed123', $model->get($row['id'])['password']));
    }

    /**
     * @dataProvider members
     */
    public function testPasswordChangeRevokesOnlyOwnTokens($name, $type, $otherType) {
        $model = $this->fresh($name, $name);
        $row = $model->insert(['username' => 'm', 'password' => 'Secret123']);

        $own = $this->token($type, $row['id']);
        $otherKind = $this->token($otherType, $row['id']);
        $otherTarget = $this->token($type, $row['id'] + 1);

        $model->update(['id' => $row['id'], 'name' => 'no password change']);
        $this->assertFalse($this->expired($own));

        $model->update(['id' => $row['id'], 'password' => 'Changed123']);

        $this->assertTrue($this->expired($own));
        $this->assertFalse($this->expired($otherKind));
        $this->assertFalse($this->expired($otherTarget));
    }

    public function members() {
        return [
            'member' => ['Member', 2, 3],
            'vendor' => ['Vendor', 3, 2],
        ];
    }

    public function testMemberQueriesSkipDisabledAndSeparateOauthAccounts() {
        $model = $this->fresh('Member', 'Member');
        $local = $model->insert(['username' => 'local', 'password' => 'Secret123']);
        $oauth = $model->insert(['username' => 'oauth']);
        $off = $model->insert(['username' => 'off', 'password' => 'Secret123', 'disabled' => true]);

        $this->assertSame($local['id'], $model->queryByUsername('local')['id']);
        $this->assertNull($model->queryByUsername('local', true));
        $this->assertSame($oauth['id'], $model->queryByUsername('oauth', true)['id']);
        $this->assertNull($model->queryByUsername('oauth'));
        $this->assertNull($model->queryByUsername('off'));
        $this->assertNull($model->queryById($off['id']));
        $this->assertSame($local['id'], $model->queryById($local['id'])['id']);
    }

    public function testVendorUsesOwnTable() {
        $this->fresh('Vendor', 'Vendor')->insert(['username' => 'v']);

        $this->assertSame(1, (int) self::pdo()->query('SELECT COUNT(*) FROM base_vendor')->fetchColumn());
        $this->assertSame(0, (int) self::pdo()->query('SELECT COUNT(*) FROM base_member')->fetchColumn());
    }

    public function testUserQueriesHonourDateRangeAndDisabled() {
        $model = $this->fresh('User', 'User');

        foreach ([
            'ok' => ['2000-01-01', null, false],
            'ok_until' => ['2000-01-01', '2999-01-01', false],
            'expired' => ['2000-01-01', '2001-01-01', false],
            'not_yet' => ['2999-01-01', null, false],
            'no_begin' => [null, null, false],
            'off' => ['2000-01-01', null, true],
        ] as $username => [$begin, $expire, $disabled]) {
            $model->insert(['username' => $username, 'begin_date' => $begin, 'expire_date' => $expire, 'disabled' => $disabled]);
        }

        foreach (['ok' => true, 'ok_until' => true, 'expired' => false, 'not_yet' => false, 'no_begin' => false, 'off' => false] as $username => $valid) {
            $found = $model->queryByUsername($username);

            $this->assertSame($valid, $found !== null, $username);

            if ($found) {
                $this->assertSame($username, $model->queryById($found['id'])['username']);
            }
        }
    }

    public function testReservedUserIdsCannotBeInsertedOrDeleted() {
        $model = $this->fresh('User', 'User');

        foreach ([function () use ($model) { $model->insert(['id' => 2, 'username' => 'x']); }, function () use ($model) { $model->delete(1); }, function () use ($model) { $model->delete(2); }] as $operation) {
            try {
                $operation();
                $this->fail('AppException expected');
            } catch (AppException $e) {
                $this->assertSame('error.permission-denied', $e->getError());
            }
        }

        $this->assertSame(2, (int) $model->count());
    }

    /**
     * @runInSeparateProcess
     * @preserveGlobalState disabled
     */
    public function testAdminCannotEditRootButCanEditSelf() {
        define('USER_ID', 2);

        $model = $this->fresh('User', 'User');

        $this->assertSame('admin2', $model->update(['id' => 2, 'username' => 'admin2'])['username']);

        try {
            $model->update(['id' => 1, 'username' => 'hacked']);
            $this->fail('AppException expected');
        } catch (AppException $e) {
            $this->assertSame('root@matrix', $model->get(1)['username']);
        }
    }

    /**
     * @runInSeparateProcess
     * @preserveGlobalState disabled
     */
    public function testUserPasswordIsHashedAndChangeRevokesTokens() {
        define('USER_ID', 1);

        $model = $this->fresh('User', 'User');
        $row = $model->insert(['username' => 'u', 'password' => 'Secret123']);
        $token = $this->token(1, $row['id']);

        $this->assertTrue(password_verify('Secret123', $model->get($row['id'])['password']));

        $model->update(['id' => $row['id'], 'password' => 'Changed123']);

        $this->assertTrue(password_verify('Changed123', $model->get($row['id'])['password']));
        $this->assertTrue($this->expired($token));
    }

    public function testMailLogStampsSendTimeForNormalStatusOnly() {
        $model = $this->fresh('MailLog', 'MailLog');
        $data = ['mailer' => 'm', 'sender' => 's@example.test', 'receiver' => 'r@example.test', 'subject' => 's', 'content' => 'c'];

        $sent = $model->get($model->insert($data)['id']);
        $queued = $model->get($model->insert($data + ['status' => 1])['id']);

        $this->assertNotNull($sent['send_time']);
        $this->assertSame($sent['create_time'], $sent['send_time']);
        $this->assertNull($queued['send_time']);
    }

    public function testFileUpdateDropsCachedJsonFiles() {
        $model = $this->fresh('File', 'File');
        $row = $model->insert(['type' => 2, 'name' => 'a', 'path' => 'case/a']);

        create_folder(APP_DATA . 'files/case');
        $files = [APP_DATA . "files/{$row['id']}", APP_DATA . 'files/case/a'];

        foreach ($files as $file) {
            file_put_contents($file, '{}');
        }

        $model->update(['id' => $row['id'], 'name' => 'b']);

        foreach ($files as $file) {
            $this->assertFileDoesNotExist($file);
        }
    }

}
