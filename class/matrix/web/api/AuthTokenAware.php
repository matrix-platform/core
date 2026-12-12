<?php //>

namespace matrix\web\api;

trait AuthTokenAware {

    use BearerAware;

    private function findAuthToken($type) {
        $value = $this->bearer();

        if (!is_string($value) || !strlen($value)) {
            return null;
        }

        $model = model('AuthToken');
        $token = $model->find(['token' => $value, 'type' => $type]);

        if (!$token || $token['expire_time']) {
            return null;
        }

        $now = time();
        $idle = cfg('security.token-idle-seconds');
        $lifetime = cfg('security.token-lifetime-seconds');
        $used = strtotime($token['modify_time'] ?: $token['create_time']);
        $created = strtotime($token['create_time']);

        if (($idle > 0 && $used + $idle < $now) || ($lifetime > 0 && $created + $lifetime < $now)) {
            $token['expire_time'] = date(cfg('system.timestamp'));

            $model->update($token);

            return null;
        }

        return $model->update($token);
    }

}
