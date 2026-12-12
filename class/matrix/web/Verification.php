<?php //>

namespace matrix\web;

trait Verification {

    public function verify() {
        if ($this->method() === 'POST') {
            $token = @$_SERVER['HTTP_MATRIX_TOKEN'];
            $cookie = @$_COOKIE['matrix-token'];

            return is_string($token) && strlen($token) && is_string($cookie) && hash_equals($cookie, $token);
        }

        return true;
    }

}
