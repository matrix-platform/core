<?php //>

use matrix\utility\Func;

return new class() extends matrix\web\Controller {

    public function available() {
        if ($this->method() === 'GET') {
            $pattern = preg_quote($this->name(), '/');

            return preg_match("/^{$pattern}(\/\d+)?(\/\d+)?\/[\w-]+$/", $this->path());
        }

        return false;
    }

    protected function process($form) {
        $args = $this->args();

        $path = array_pop($args);
        $file = base64_urldecode($path);

        // 換行等控制字元不能放進轉址的標頭
        if (preg_match('/[[:cntrl:]]/', $file)) {
            return ['view' => '404.php'];
        }

        if (cfg('system.image-optimization')) {
            $width = $this->snap(intval(array_shift($args)));
            $height = $this->snap(intval(array_shift($args)));

            $file = Func::optimize_image($file, $width, $height);
        }

        return ['view' => '302.php', 'path' => APP_PATH . 'files/' . $file];
    }

    private function snap($size) {
        $sizes = cfg('system.image-sizes');

        if (is_string($sizes)) {
            $sizes = preg_split('/\|/', $sizes, 0, PREG_SPLIT_NO_EMPTY);
        }

        $sizes = array_map('intval', $sizes ?: []);

        if ($size <= 0 || !$sizes) {
            return max($size, 0);
        }

        sort($sizes);

        foreach ($sizes as $value) {
            if ($size <= $value) {
                return $value;
            }
        }

        return end($sizes);
    }

};
