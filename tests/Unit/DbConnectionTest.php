<?php

namespace Tests\Unit;

use matrix\db\Cache;
use matrix\db\Connection;
use matrix\db\Model;
use matrix\db\mysql\Sequence as MysqlSequence;
use PHPUnit\Framework\TestCase;

class DbConnectionTest extends TestCase {

    public function testCachePutGetRemove() {
        $cache = new Cache();

        $cache->put(['id' => 1, 'v' => 'a']);
        $cache->put(['id' => 2, 'v' => 'b']);

        $this->assertSame('a', $cache->get(1)['v']);
        $this->assertNull($cache->get(3));

        $cache->remove(1);

        $this->assertNull($cache->get(1));
        $this->assertSame('b', $cache->get(2)['v']);

        $cache->remove();

        $this->assertNull($cache->get(2));
    }

    public function testDriverSelectsDialectWithoutConnecting() {
        $pg = new Connection('pgsql:host=/nonexistent;dbname=x_test', 'u', null);
        $my = new Connection('mysql:host=127.0.0.1;port=1;dbname=x_test', 'u', null);

        $this->assertInstanceOf(\matrix\db\pgsql\Dialect::class, $pg->dialect());
        $this->assertInstanceOf(\matrix\db\mysql\Dialect::class, $my->dialect());
        $this->assertTrue($pg->supportedBooleanValue());
        $this->assertFalse($my->supportedBooleanValue());
        $this->assertFalse((bool) $pg->cacheable());
        $this->assertSame(0, $pg->lastId());
    }

    public function testModelUsesTableSpecificClass() {
        $db = new Connection('pgsql:host=/nonexistent;dbname=x_test', 'u', null);

        $this->assertInstanceOf(\matrix\model\User::class, $db->model(table('User')));
        $this->assertSame(Model::class, get_class($db->model(table('Page'))));
        $this->assertSame($db->model(table('Page')), $db->model(table('Page')));
    }

    public function testMysqlSequenceStatements() {
        $db = new class {
            public $commands = [];

            public function prepare($command) {
                $this->commands[] = $command;

                return new class {
                    public function execute() {
                    }
                };
            }

            public function lastId() {
                return '12';
            }
        };

        $sequence = new MysqlSequence($db);

        $this->assertSame('12', $sequence->next('base_id'));

        $sequence->reset('base_id');

        $this->assertSame(['INSERT INTO base_id (id) VALUES (0)', 'TRUNCATE TABLE base_id'], $db->commands);
    }

}
