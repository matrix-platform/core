<?php //>

namespace matrix\web\backend\authority;

trait PasswordRule {

    private function validatePassword($errors, $password) {
        $pattern = cfg('backend.password-pattern');

        if ($pattern && is_string($password) && !preg_match($pattern, $password)) {
            $errors[] = ['name' => 'password', 'message' => i18n('error.invalid-password')];
        }

        return $errors;
    }

}
