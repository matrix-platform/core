<?php //>

namespace matrix\web\backend;

use ReflectionMethod;

trait BlankForm {

    public function available() {
        if ($this->method() === 'POST') {
            $relation = $this->getParentRelation();

            if ($relation) {
                $info = pathinfo($this->name());
                $action = $info['basename'];

                if ($relation['self-referencing']) {
                    $pattern = preg_quote($info['dirname'], '/');
                    $table = $this->table();
                    $relation = $table->getComposition($table);

                    return preg_match("/^{$pattern}(\/[\d]+\/{$relation['alias']})?\/{$action}(\/[\d]+)?$/", $this->path());
                } else {
                    $info = pathinfo($info['dirname']);
                    $pattern = preg_quote($info['dirname'], '/');

                    return preg_match("/^{$pattern}\/[\d]+\/{$info['basename']}\/{$action}(\/[\d]+)?$/", $this->path());
                }
            } else {
                $pattern = preg_quote($this->name(), '/');

                return preg_match("/^{$pattern}(\/[\d]+)?$/", $this->path());
            }
        }

        return false;
    }

    public function isRequired($column, $exists = true) {
        if ($column->required() && $column->default() === null) {
            if ($column->relation()) {
                return true;
            }

            $method = new ReflectionMethod($column, 'generate');

            if (basename($method->getFileName()) === 'Column.php') {
                return true;
            }
        }

        return false;
    }

    protected function getParentRelation() {
        return $this->table()->getParentRelation();
    }

    private function wrapParentId($form) {
        $relation = $this->getParentRelation();

        if ($relation) {
            $args = $this->args();

            // 自我參照的根層複製路徑是 {action}/{來源}，唯一的編號不是父層
            if ($relation['self-referencing'] && count($args) === 1 && $this->getCloneId() !== null) {
                $args = [];
            }

            $form[$relation['column']->name()] = $args ? $args[0] : null;
        }

        return $form;
    }

    private function getCloneId() {
        $args = $this->args();
        $relation = $this->getParentRelation();

        if (!$relation) {
            return $args[0] ?? null;
        }

        if ($relation['self-referencing']) {
            $action = preg_quote(basename($this->name()), '/');

            return preg_match("/\/{$action}\/(\d+)$/D", $this->path(), $matches) ? $matches[1] : null;
        }

        return $args[1] ?? null;
    }

}
