<?php //>

return function ($value, $options) {
    if (!filter_var($value, FILTER_VALIDATE_URL)) {
        return false;
    }

    return !preg_match('/^(javascript|data|vbscript):/i', $value);
};
