<?php //>

namespace matrix\web\api\member;

use matrix\utility\Func;
use matrix\web\api\Controller;
use matrix\web\Security;

class Login extends Controller {

    use Security;

    protected $identity;

    public function __construct($identity = 'username') {
        $this->identity = $identity;
        $this->values = [];
    }

    protected function validate($form) {
        $errors = [];

        foreach ([$this->identity, 'password'] as $name) {
            if (@$form[$name] === null) {
                $errors[] = ['name' => $name, 'type' => 'required'];
            }
        }

        if (!$errors) {
            $type = table('Member')->{$this->identity}->validate($form[$this->identity]);

            if ($type !== true) {
                $errors[] = ['name' => $this->identity, 'type' => $type];
            }
        }

        return $errors;
    }

    protected function process($form) {
        if ($this->isLocked(table('MemberLog'), ['ip' => REMOTE_ADDR], 'ip')) {
            return ['error' => 'error.login-failed'];
        }

        $member = $this->queryMember($form);

        if (!$member) {
            $this->simulatePasswordCheck(@$form['password']);

            return ['view' => 'login-failed.php', 'error' => 'error.login-failed', 'member_id' => 0];
        }

        if ($this->isLocked(table('MemberLog'), ['member_id' => $member['id']], 'member')) {
            $this->simulatePasswordCheck(@$form['password']);

            return ['error' => 'error.login-failed'];
        }

        if (!Func::verify_password($member, $form['password'])) {
            return [
                'view' => 'login-failed.php',
                'error' => 'error.login-failed',
                'member_id' => $member['id'],
            ];
        }

        if ($member['disabled']) {
            return $this->memberDisabled($member);
        }

        $token = bin2hex(random_bytes(32));

        model('AuthToken')->insert([
            'token' => $token,
            'type' => 2,
            'target_id' => $member['id'],
            'user_agent' => @$_SERVER['HTTP_USER_AGENT'],
        ]);

        model('MemberLog')->insert(['member_id' => $member['id'], 'type' => 1]);

        return $this->subprocess($form, ['success' => true, 'id' => $member['id'], 'token' => $token]);
    }

    protected function memberDisabled($member) {
        return ['error' => 'error.member-disabled'];
    }

    protected function queryMember($form) {
        return model('Member')->find([$this->identity => $form[$this->identity]]);
    }

}
