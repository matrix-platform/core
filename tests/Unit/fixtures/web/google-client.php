<?php

namespace Google {

    class Client {

        public static $calls = [];
        public static $auth = [];

        private $redirect;
        private $state;

        public function addScope($scope) {
            self::$calls[] = ['addScope', $scope];
        }

        public function setAuthConfig($file) {
            self::$calls[] = ['setAuthConfig', $file];
        }

        public function setRedirectUri($uri) {
            $this->redirect = $uri;
        }

        public function setState($state) {
            $this->state = $state;
        }

        public function createAuthUrl() {
            return 'https://accounts.google.com/o/oauth2/v2/auth?' . http_build_query(['redirect_uri' => $this->redirect, 'state' => $this->state]);
        }

        public function authenticate($code) {
            self::$calls[] = ['authenticate', $code];

            return self::$auth;
        }

    }

}

namespace Google\Service {

    class Oauth2 {

        const USERINFO_EMAIL = 'email';
        const USERINFO_PROFILE = 'profile';

    }

}
