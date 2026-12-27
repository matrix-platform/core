<?php //>

namespace matrix\db;

use Exception;
use matrix\db\column\Counter;
use matrix\db\column\Id;
use matrix\db\column\Junction;
use matrix\db\column\Wrapper;
use matrix\utility\ValueObject;

class Table {

    use ValueObject;

    private static $idx = 0;

    private $columns = [];
    private $names = [];
    private $parent;
    private $relations = [];

    public function __construct($mapping, $traceable = true, $namespace = 'matrix\model') {
        $this->values = [
            'cacheable' => true,
            'mapping' => $mapping,
            'namespace' => $namespace,
            'traceable' => $traceable,
        ];

        $this->add('id', Id::class);
    }

    public function __get($name) {
        if (key_exists($name, $this->columns)) {
            return $this->columns[$name];
        }

        throw new Exception("Column `{$this->name()}`.`{$name}` not found.");
    }

    public function __isset($name) {
        return key_exists($name, $this->columns);
    }

    public function __set($name, $value) {
        throw new Exception('Unsupported operation.');
    }

    public function __unset($name) {
        throw new Exception('Unsupported operation.');
    }

    public function add($name, $typeName) {
        if (key_exists($name, $this->columns)) {
            throw new Exception("Column `{$this->name()}`.`{$name}` exists.");
        }

        if (class_exists($typeName)) {
            $column = new $typeName(['name' => $name, 'table' => $this]);

            $this->names[] = $name;
        } else {
            list($alias, $column) = preg_split('/\./', $typeName, 2);

            $relation = $this->getRelation($alias);

            if ($relation['type'] === 'composition') {
                if ($relation['junction']) {
                    $column = new Junction($name, $relation['foreign']->{$column});
                } else {
                    switch ($column) {
                    case 'count':
                        $column = new Counter();
                        break;
                    default:
                        throw new Exception("Unsupported \$typeName `{$typeName}`.");
                    }
                }

                $this->names[] = $name;
            } else {
                $column = $this->probe($relation['foreign'], $column);

                $this->relations[$alias]['names'][] = $column;

                $column = $relation['foreign']->{$column};

                array_splice($this->names, array_search($relation['column']->name(), $this->names), 0, $name);
            }

            $column = new Wrapper($name, $alias, $this, $column, $relation);

            $this->relations[$alias]['enable'] = true;
        }

        $this->columns[$name] = $column;

        return $column;
    }

    public function filter($conditions = null) {
        $collection = new Collection($this);

        return $conditions === null ? $collection : $collection->filter($conditions);
    }

    public function getColumns($names = null, $orders = null) {
        if ($names === false) {
            return $this->columns;
        }

        $columns = [];

        foreach (is_array($names) ? $names : $this->names as $alias => $name) {
            if (key_exists($name, $this->columns)) {
                $columns[is_string($alias) ? $alias : $name] = $this->columns[$name];
            } else if (str_contains($name, '.')) {
                if (!is_string($alias)) {
                    $alias = str_replace('.', '_', $name);
                }

                if (!key_exists($alias, $this->columns)) {
                    $this->add($alias, $name);
                }

                $columns[$alias] = $this->columns[$alias];
            }
        }

        if ($orders) {
            foreach ($orders as $name) {
                if ($name !== '?') {
                    if ($name[0] === '-') {
                        $name = substr($name, 1);
                    }

                    if (!key_exists($name, $columns) && key_exists($name, $this->columns)) {
                        $columns[$name] = $this->columns[$name];
                    }
                }
            }
        }

        return $columns;
    }

    public function getComposition($table) {
        foreach ($this->relations as $alias => ['foreign' => $foreign, 'type' => $type]) {
            if ($type === 'composition') {
                if ($this->matches($foreign, $table)) {
                    return $this->getRelation($alias);
                }
            }
        }

        return null;
    }

    public function getParentRelation($foreign = null) {
        if ($foreign) {
            foreach ($this->relations as $alias => $relation) {
                if (@$relation['parent']) {
                    if ($this->matches($relation['foreign'], $foreign)) {
                        return $this->getRelation($alias);
                    }
                }
            }

            return null;
        }

        if (is_string($this->parent)) {
            $this->parent = $this->getRelation($this->parent);
        }

        return $this->parent;
    }

    public function getRelation($alias) {
        if (!key_exists($alias, $this->relations)) {
            throw new Exception("Relation `{$alias}` of `{$this->name()}` not found.");
        }

        $relation = $this->relations[$alias];

        if (is_string($relation['foreign'])) {
            $foreign = table($relation['foreign']);

            if ($relation['type'] === 'composition') {
                if (!$relation['target']) {
                    $reverse = $foreign->getParentRelation($this);

                    if ($reverse) {
                        $relation['target'] = $reverse['column']->name();
                    }
                }

                if ($relation['junction']) {
                    foreach ($foreign->relations as $r) {
                        if (@$r['parent'] && $r['column']->name() !== $relation['target']) {
                            $relation['reference'] = $r['column'];
                            break;
                        }
                    }

                    if (!@$relation['reference']) {
                        foreach ($foreign->columns as $name => $column) {
                            if ($name !== $relation['target'] && $column->options()) {
                                $relation['reference'] = $column;
                                break;
                            }
                        }
                    }
                }
            }

            $relation['foreign'] = $foreign;
            $relation['target'] = $foreign->{$relation['target']};
            $relation['self-referencing'] = $this->matches($foreign, $this);

            $this->relations[$alias] = $relation;
        }

        return $relation;
    }

    public function getRelations() {
        array_map([$this, 'getRelation'], array_keys($this->relations));

        return $this->relations;
    }

    public function insert($data) {
        return $this->model()->insert($data);
    }

    public function model() {
        return db()->model($this);
    }

    public function parent() {
        $relation = $this->getParentRelation();

        return $relation ? $relation['foreign'] : null;
    }

    public function register($relation) {
        $alias = $relation['alias'];

        if (key_exists($alias, $this->relations)) {
            throw new Exception("Relation `{$alias}` of `{$this->name()}` exists.");
        }

        $this->relations[$alias] = $relation;

        if (@$relation['parent'] && $this->parent !== false) {
            $this->parent = $this->parent ? false : $alias;
        }
    }

    public function title(...$args) {
        if ($args) {
            $this->values['title'] = $args[0];

            return $this;
        }

        // 閉包要收到資料列，不能像其他屬性在取值時就執行
        return $this->values['title'] ?? null;
    }

    private function matches($foreign, $table) {
        // table($name, false) 會產生同名的新實例，不能只比對物件
        return $foreign === $table || (is_string($foreign) ? $foreign : $foreign->name()) === $table->name();
    }

    private function probe($foreign, $column) {
        if (key_exists($column, $foreign->columns)) {
            return $column;
        }

        $name = '_' . self::$idx++;

        $foreign->add($name, $column)->invisible(true);

        return $name;
    }

}
