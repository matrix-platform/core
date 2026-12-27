<?php //>

namespace matrix\web;

use matrix\core\Handler;

trait RequestHandler {

    use Handler, Responsible, Verification;

    protected function cleanup() {
        Attachment::cleanup();
    }

    protected function wrap() {
        switch ($this->method()) {
        case 'GET':
            $form = $this->wrapGet();
            break;

        case 'POST':
            if (preg_match('/application\/json/i', $_SERVER['CONTENT_TYPE'] ?? '')) {
                $form = array_replace($this->wrapGet(), $this->wrapJson());
            } else {
                $form = array_replace($this->wrapGet(), $this->wrapPost());
            }
            break;

        default:
            return [];
        }

        return $this->decrypt($form);
    }

    protected function wrapAttachment($form, $name, $privilege = null) {
        $file = @$form[$name];

        if (is_string($file)) {
            if (load_file_data($file)) {
                return $file;
            }
        } else {
            if (@$file['name'] && @$file['data']) {
                return Attachment::from($file['name'], $file['data'], null, $privilege);
            }
        }

        return null;
    }

    protected function wrapFile($form, $name, $privilege = null) {
        $filename = @$form["{$name}#filename"];
        $content = @$form[$name];
        $description = @$form["{$name}#description"];

        if (is_array($content)) {
            foreach ($content as $idx => $data) {
                if (is_string($data) && substr($data, 0, 5) === 'blob:') {
                    $data = $form[str_replace('.', '_', $data)][0]['path'];
                }

                $file = Attachment::from(@$filename[$idx], $data, @$description[$idx], $privilege);

                if ($file) {
                    $form[$name][$idx] = $file;
                }
            }
        } else {
            if (is_string($content) && substr($content, 0, 5) === 'blob:') {
                $content = $form[str_replace('.', '_', $content)][0]['path'];
            }

            $file = Attachment::from($filename, $content, $description, $privilege);

            if ($file) {
                $form[$name] = $file;
            }
        }

        return $form;
    }

    protected function wrapGet() {
        return $_GET;
    }

    protected function wrapJson() {
        $form = $this->jsonDecode(file_get_contents('php://input'));

        return is_array($form) ? $form : [];
    }

    protected function wrapPost() {
        $form = $_POST;

        if (key_exists('JSON', $_POST)) {
            $form = is_string($_POST['JSON']) ? $this->jsonDecode($_POST['JSON']) : null;

            if (!is_array($form)) {
                $this->badRequest();
            }
        }

        foreach ($_FILES as $name => $value) {
            $files = [];

            if ($value['error'] === UPLOAD_ERR_OK) {
                $files[] = [
                    'name' => $value['name'],
                    'path' => $value['tmp_name'],
                ];
            } else if (is_array($value['error'])) {
                foreach ($value['error'] as $index => $error) {
                    if ($error === UPLOAD_ERR_OK) {
                        $files[] = [
                            'name' => $value['name'][$index],
                            'path' => $value['tmp_name'][$index],
                        ];
                    }
                }
            }

            $form[$name] = $files;
        }

        return $form;
    }

    private function decrypt($form) {
        if (key_exists('DATA', $form)) {
            if (key_exists('KEY', $form)) {
                $aes = null;

                if (is_string($form['KEY']) && @openssl_private_decrypt(base64_urldecode($form['KEY']), $decrypted, file_get_contents(APP_DATA . 'rsa-private-key'), OPENSSL_PKCS1_OAEP_PADDING)) {
                    $info = json_decode($decrypted, true);
                    $key = is_string(@$info['key']) ? base64_decode($info['key'], true) : false;

                    if ($key !== false && strlen($key) === 32) {
                        $aes = ['key' => $key];
                    }
                }

                if (!$aes) {
                    $this->badRequest();
                }

                $this->set("MATRIX_AES", $aes);

                unset($form['KEY']);
            } else {
                $aes = $this->get("MATRIX_AES");
            }

            $data = (is_string($form['DATA']) && is_string(@$aes['key'])) ? aes_decrypt(base64_urldecode($form['DATA']), $aes['key']) : false;

            if ($data === false) {
                $this->badRequest();
            }

            $decrypted = $this->jsonDecode($data);

            if (is_array($decrypted)) {
                $form = array_replace($form, $decrypted);

                unset($form['DATA']);
            }
        }

        return $form;
    }

    private function jsonDecode($text) {
        $text = preg_replace('/[[:cntrl:]]/', '', $text);

        $json = json_decode($text, true);

        if ($json === null && json_last_error() !== JSON_ERROR_NONE) {
            $this->badRequest();
        }

        return $json;
    }

    private function badRequest() {
        header("HTTP/1.1 400 Bad Request");
        exit;
    }

}
