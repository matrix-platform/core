<?php

namespace Tests\Feature;

use matrix\db\Model;
use Tests\Support\DatabaseTestCase;

class ManipulationLogSecretTest extends DatabaseTestCase {

    public function testInsertLogDoesNotContainPasswordHash() {
        Model::enableAdministration();

        $member = model('Member')->insert(['username' => 'log-probe', 'password' => 'Probe1234', 'disabled' => false]);

        $statement = self::pdo()->prepare("SELECT current FROM base_manipulation_log WHERE data_type = 'Member' AND data_id = ?");
        $statement->execute([$member['id']]);
        $current = json_decode($statement->fetchColumn(), true);

        $this->assertSame('log-probe', $current['username']);
        $this->assertArrayNotHasKey('password', $current);
    }

    public function testOneTimePasswordIsNotLogged() {
        model('OneTimePassword')->insert(['type' => 1, 'target' => '0911111111', 'password' => '123456']);

        $current = self::pdo()->query("SELECT current FROM base_manipulation_log WHERE data_type = 'OneTimePassword'")->fetchColumn();

        $this->assertStringContainsString('0911111111', $current);
        $this->assertStringNotContainsString('123456', $current);
    }

    public function testUpdateAndDeleteLogsDoNotContainPasswordHash() {
        Model::enableAdministration();

        $member = model('Member')->insert(['username' => 'log-probe', 'password' => 'Probe1234', 'disabled' => false]);
        $member['username'] = 'renamed';
        model('Member')->update($member);
        model('Member')->delete($member['id']);

        $statement = self::pdo()->prepare("SELECT previous FROM base_manipulation_log WHERE data_type = 'Member' AND data_id = ? AND previous IS NOT NULL ORDER BY id");
        $statement->execute([$member['id']]);
        $rows = array_map(function ($text) { return json_decode($text, true); }, $statement->fetchAll(\PDO::FETCH_COLUMN));

        $this->assertSame(['log-probe', 'renamed'], array_column($rows, 'username'));
        $this->assertSame([], array_column($rows, 'password'));
    }

}
