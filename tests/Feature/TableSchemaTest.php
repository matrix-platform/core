<?php

namespace Tests\Feature;

use matrix\db\Model;
use Tests\Support\DatabaseTestCase;

class TableSchemaTest extends DatabaseTestCase {

    /**
     * @dataProvider tables
     */
    public function testEveryColumnExistsInSchemaAndRowRoundTrips($name) {
        $table = table($name);
        $data = [];

        foreach ($table->getColumns(false) as $column => $definition) {
            if ($column === 'id' || $definition->isWrapper()) {
                continue;
            }

            if ($name === 'Block' && $column === 'module') {
                $data[$column] = 'v-module';
                continue;
            }

            switch ($definition->formStyle()) {
            case 'integer':
            case 'double':
                $data[$column] = 3;
                break;
            case 'radio':
                $data[$column] = true;
                break;
            case 'date':
                $data[$column] = '2024-03-01';
                break;
            case 'timestamp':
                $data[$column] = '2024-03-01 10:20:30';
                break;
            default:
                $data[$column] = $definition->options() ? 3 : "v-{$column}";
            }
        }

        $model = (new Model(db(), $table))->enableFilter(false);
        $row = $model->insert($data);
        $stored = $model->get($row['id']);

        $this->assertSame(array_keys($table->getColumns(false)), array_keys($stored));

        foreach ($data as $column => $value) {
            $definition = $table->{$column};

            if (!$definition->readonly() || in_array($definition->formStyle(), ['text', 'textarea', 'html'])) {
                if ($column !== 'ip' && !preg_match('/_time$|^ranking$|^owner_id$/', $column)) {
                    $this->assertEquals($value, $stored[$column], "{$name}.{$column}");
                }
            }
        }

        $this->assertSame(1, (int) $model->count(['id' => $row['id']]));
    }

    public function tables() {
        $names = [];

        foreach (glob(__DIR__ . '/../../table/*.php') as $file) {
            $name = basename($file, '.php');
            $names[$name] = [$name];
        }

        return $names;
    }

}
