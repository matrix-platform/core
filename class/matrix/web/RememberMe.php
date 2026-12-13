<?php //>

namespace matrix\web;

trait RememberMe {

    protected function forget() {
        $token = $this->getToken();

        if ($token) {
            $this->removeToken();

            @unlink($this->getTokenFile($token));

            return true;
        }

        return false;
    }

    abstract protected function getTokenName();

    protected function recall() {
        $token = $this->getToken();

        if ($token) {
            $file = $this->getTokenFile($token);
            $who = json_decode(@file_get_contents($file), true);

            if (is_array($who) && isset($who['id'])) {
                unlink($file);

                $this->remember($who);

                return $who;
            } else {
                $this->removeToken();
            }
        }

        return null;
    }

    protected function remember($who) {
        $folder = create_folder(APP_DATA . $this->getTokenName());

        if ($folder) {
            $data = json_encode(['id' => @$who['id'], 'password' => @$who['password']]);

            while (true) {
                $token = bin2hex(random_bytes(32));
                $handle = @fopen($this->getTokenFile($token), 'x');

                if ($handle) {
                    fwrite($handle, $data);
                    fclose($handle);

                    $this->setToken($token);

                    break;
                }
            }
        }
    }

    private function getToken() {
        $token = @$_COOKIE[$this->getTokenName()];

        if ($token === null) {
            return null;
        }

        if (is_string($token) && preg_match('/^[a-f0-9]{64}$/D', $token)) {
            return $token;
        }

        $this->removeToken();

        return null;
    }

    private function getTokenFile($token) {
        return APP_DATA . $this->getTokenName() . '/' . $token;
    }

    private function removeToken() {
        $this->setToken('0', -time());
    }

    private function setToken($value, $expires = 86400 * 365) {
        $params = ['expires' => time() + $expires, 'httponly' => true, 'path' => APP_PATH];

        if (defined('HTTPS')) {
            $params['samesite'] = 'none';
            $params['secure'] = true;
        }

        setcookie($this->getTokenName(), $value, $params);
    }

}
