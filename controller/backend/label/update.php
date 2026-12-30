<?php //>

use matrix\utility\Func;

return new class() extends matrix\web\backend\Controller {

    use matrix\web\backend\EditableLabel;

    protected function init() {
        $this->view(cfg('backend.label-updated'));
    }

    protected function process($form) {
        if (!$this->isEditable(@$form['name'])) {
            return ['error' => 'error.label-not-editable'];
        }

        $content = @$form['content'];

        if ($content !== null && !is_string($content)) {
            return ['error' => 'error.update-failed'];
        }

        list($name, $key) = preg_split('/\./', $form['name'], 2);

        $path = 'i18n/' . LANGUAGE . '/' . $name;
        $bundle = union_resource("{$path}.php");
        $file = get_data_file($path, false);

        if (!is_writable(create_folder(dirname($file)))) {
            return ['error' => 'error.update-failed'];
        }

        if (file_exists($file)) {
            $data = json_decode(file_get_contents($file), true);
            $info = pathinfo($file);

            rename($file, "{$info['dirname']}/.{$info['basename']}-" . microtime(true) . '-' . USER_ID);
        } else {
            $data = [];
        }

        if ($content !== null && $content !== @$bundle[$key]) {
            $content = trim(Func::purify_html($content));
        }

        if ($content === null || $content === '' || $content === @$bundle[$key]) {
            unset($data[$key]);
        } else {
            $data[$key] = $content;
        }

        file_put_contents($file, $data ? json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE) : '{}');

        return ['success' => true];
    }

};
