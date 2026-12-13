<?php //>

return function ($who, $password) {
    if (!is_string($password)) {
        password_verify('', $who['password']);

        return false;
    }

    return password_verify($password, $who['password']);
};
