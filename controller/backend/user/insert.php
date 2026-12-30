<?php //>

return new class('User') extends matrix\web\backend\InsertController {

    use matrix\web\backend\authority\PasswordRule;
    use matrix\web\backend\authority\SavePermission;

    protected function validate($form) {
        return $this->validatePassword(parent::validate($form), @$form['password']);
    }

    protected function subprocess($form, $result) {
        if (key_exists('permissions', $form)) {
            if ($this->save($result['data']['id'], $form['permissions']) === false) {
                return ['error' => 'error.insert-failed'];
            }
        }

        return $result;
    }

};
