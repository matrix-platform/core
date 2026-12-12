<?php //>

namespace matrix\web\api;

trait MemberAware {

    use AuthTokenAware;

    private $member;
    private $token;

    public function member() {
        if ($this->member === null) {
            $this->member = false;

            $token = $this->findAuthToken(2);
            $member = $token ? model('Member')->queryById($token['target_id']) : null;

            if ($member) {
                $member['token'] = $token['token'];

                $this->member = $member;
                $this->token = $token;
            }
        }

        return $this->member;
    }

    protected function invalidate() {
        if ($this->token && !$this->token['expire_time']) {
            $this->token['expire_time'] = date(cfg('system.timestamp'));

            $this->token = model('AuthToken')->update($this->token);
        }
    }

}
