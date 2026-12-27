<?php //>

return new class('Block') extends matrix\web\backend\InsertController {

    use matrix\web\backend\block\Save;

    protected function wrap() {
        $form = parent::wrap();

        $name = $form['module'] ?? null;
        $options = $this->table()->module->options() ?: [];

        // module 會組成檔案路徑，只載入選項內的值；其他值交給欄位驗證回報錯誤
        $this->module(is_string($name) && key_exists($name, $options) ? load_cfg("module/{$name}") : ['fields' => []]);

        return $this->wrapModule($form);
    }

};
