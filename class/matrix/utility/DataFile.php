<?php //>

namespace matrix\utility;

trait DataFile {

    private function getData($name, $token) {
        if (!$this->isDataToken($token)) {
            return false;
        }

        $folder = create_folder(APP_DATA . $name);

        if ($folder) {
            $file = "{$folder}/{$token}";

            if (file_exists($file)) {
                return json_decode(file_get_contents($file), true);
            }
        }

        return false;
    }

    private function isDataToken($token) {
        return is_string($token) && preg_match('/^[a-f0-9]{64}$/D', $token);
    }

    private function removeData($name, $token) {
        if (!$this->isDataToken($token)) {
            return false;
        }

        $folder = create_folder(APP_DATA . $name);

        return @unlink("{$folder}/{$token}");
    }

    private function saveData($name, $data) {
        $folder = create_folder(APP_DATA . $name);

        if ($folder) {
            $content = json_encode($data, JSON_UNESCAPED_UNICODE);

            while (true) {
                $token = bin2hex(random_bytes(32));
                $handle = @fopen("{$folder}/{$token}", 'x');

                if ($handle) {
                    fwrite($handle, $content);
                    fclose($handle);

                    return $token;
                }
            }
        }

        return false;
    }

}
