<?php //>

namespace matrix\web\backend;

class DeleteController extends Controller {

    private $removed = [];

    public function __construct($name) {
        $this->values = [
            'confirmation' => cfg('backend.delete-confirmation'),
            'table' => table($name),
            'view' => 'backend/delete-success.php',
        ];
    }

    public function entry() {
        return 'deny';
    }

    public function available() {
        if ($this->method() === 'POST') {
            $pattern = preg_quote($this->name(), '/');

            return preg_match("/^{$pattern}(\/[\/\w-]+)?$/", $this->path());
        }

        return false;
    }

    protected function process($form) {
        $args = $this->args();

        if (!$args) {
            $args = @$form['args'];

            if (!$args || !is_array($args)) {
                return ['error' => 'error.data-not-found'];
            }
        }

        if (!@$form['confirm']) {
            return ['args' => $args, 'view' => $this->confirmation()];
        }

        $args = array_unique(array_filter($args, 'is_scalar'));
        $list = [];
        $name = $this->table()->name();

        foreach ($args as $id) {
            if (isset($this->removed[$name][$id])) {
                // 已隨上層資料一起刪除
                continue;
            }

            $data = $this->delete($this->table(), $id);

            if ($data === null) {
                return ['error' => count($args) > 1 ? 'error.delete-outdated' : 'error.data-not-found'];
            }

            if ($data === false) {
                return ['error' => 'error.delete-failed'];
            }

            $list[] = $data;
        }

        if (!$list) {
            return ['error' => 'error.data-not-found'];
        }

        return $this->subprocess($form, ['success' => true, 'list' => $list]);
    }

    protected function delete($table, $data) {
        $data = $table->model()->delete($data);

        if ($data) {
            $this->removed[$table->name()][$data['id']] = true;

            foreach ($table->getRelations() as $relation) {
                if ($relation['type'] === 'composition') {
                    $criterion = $relation['target']->equal($data[$relation['column']->name()]);
                    $foreign = $relation['foreign'];

                    foreach ($foreign->model()->query([$criterion]) as $child) {
                        $child = $this->delete($foreign, $child);

                        if ($child === false) {
                            return false;
                        }
                    }
                }
            }
        }

        return $data;
    }

}
