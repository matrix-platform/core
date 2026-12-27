<?php //>

return function ($value, $options) {
    if (!is_string($value)) {
        return false;
    }

    $pattern = @$options['pattern'] ?: cfg('system.timestamp');
    $datetime = DateTime::createFromFormat($pattern, $value);

    if ($datetime && $datetime->format($pattern) === $value) {
        return true;
    }

    return false;
};
