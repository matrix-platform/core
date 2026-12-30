<?php //>

namespace matrix\web\backend;

class InsertController extends Controller {

    use BlankForm, Validator, Wrapper;

    public function __construct($name, $deepClone = true) {
        $this->values = [
            'columns' => false,
            'deepClone' => $deepClone,
            'table' => table($name),
            'view' => 'backend/save-success.php',
        ];
    }

    public function entry() {
        return 'deny';
    }

    protected function wrap() {
        $form = $this->wrapModel(parent::wrap());

        // 編號決定管理者等級（USER_LEVEL），不能由用戶端指定
        unset($form[$this->table()->id()]);

        return $this->wrapParentId($form);
    }

    protected function process($form) {
        $table = $this->table();
        $model = $table->model();

        // 先讀出來源的子項目再寫入，否則複製到自己底下時會讀到新資料而無限複製
        $id = $this->deepClone() ? $this->getCloneId() : null;
        $origin = $id === null ? null : $model->get($id);
        $children = $origin ? $this->loadChildren($table, $origin) : [];

        $data = $model->insert($form);

        if (!$data) {
            return ['error' => 'error.insert-failed'];
        }

        $this->cloneChildren($children, $data['id']);

        return $this->subprocess($form, ['success' => true, 'data' => $data]);
    }

    private function loadChildren($table, $parent) {
        $children = [];

        foreach ($table->getRelations() as $relation) {
            if ($relation['type'] === 'composition' && $relation['foreign']->cloneable()) {
                $foreign = $relation['foreign'];
                $column = $relation['target'];

                $criterion = $column->equal($parent[$relation['column']->name()]);

                foreach ($foreign->model()->query([$criterion]) as $data) {
                    $children[] = [
                        'table' => $foreign,
                        'column' => $column->name(),
                        'data' => $data,
                        'children' => $this->loadChildren($foreign, $data),
                    ];
                }
            }
        }

        return $children;
    }

    private function cloneChildren($children, $newParentId) {
        foreach ($children as $child) {
            $data = $child['data'];
            $data[$child['column']] = $newParentId;

            unset($data['id']);

            $data = $child['table']->model()->insert($data);

            if ($data) {
                $this->cloneChildren($child['children'], $data['id']);
            }
        }
    }

}
