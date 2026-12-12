<?php //>

use matrix\utility\Func;

return new class() extends matrix\web\Controller {

    use matrix\web\Security;

    public function available() {
        return ($this->method() === 'POST' && $this->name() === $this->path());
    }

    protected function process($form) {
        if ($this->isLocked(table('UserLog'), ['ip' => REMOTE_ADDR], 'ip')) {
            return ['error' => 'error.login-failed'];
        }

        $user = model('User')->queryByUsername(@$form['username']);

        if (!$user) {
            $this->simulatePasswordCheck(@$form['password']);

            model('UserLog')->insert(['user_id' => 0, 'type' => 4]);

            return ['success' => true, 'view' => 'error.php', 'error' => 'error.login-failed'];
        }

        if ($this->isLocked(table('UserLog'), ['user_id' => $user['id']], 'user')) {
            $this->simulatePasswordCheck(@$form['password']);

            return ['error' => 'error.login-failed'];
        }

        if (table('UserLog')->filter(['user_id' => $user['id'], 'type' => 1, 'timestamp' => @$form['timestamp']])->count()) {
            return ['error' => 'error.login-failed'];
        }

        if (!Func::verify_password($user, @$form['password'])) {
            model('UserLog')->insert(['user_id' => $user['id'], 'type' => 4]);

            return ['success' => true, 'view' => 'error.php', 'error' => 'error.login-failed'];
        }

        $this->regenerate();
        $this->set('User', $user);

        model('UserLog')->insert(['user_id' => $user['id'], 'type' => 1, 'timestamp' => $form['timestamp']]);

        return ['success' => true];
    }

};
