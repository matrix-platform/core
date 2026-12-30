<?php //>

return new class() extends matrix\web\backend\Controller {

    use matrix\web\backend\EditableLabel;

    protected function init() {
        $this->view(cfg('backend.label'));
    }

    protected function process($form) {
        if (!$this->isEditable(@$form['name'])) {
            return ['error' => 'error.label-not-editable'];
        }

        return ['success' => true];
    }

};
