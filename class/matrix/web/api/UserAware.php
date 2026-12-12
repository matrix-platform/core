<?php //>

namespace matrix\web\api;

trait UserAware {

    use AuthTokenAware;

    private $user;

    public function user() {
        if ($this->user === null) {
            $this->user = false;

            $token = $this->findAuthToken(1);
            $user = $token ? model('User')->queryById($token['target_id']) : null;

            if ($user) {
                $this->user = $user;
            }
        }

        return $this->user;
    }

}
