<?php //>

return function ($value, $options) {
    $pattern = @$options['pattern'];

    if ($pattern && !is_array($value) && preg_match($pattern, $value)) {
        return true;
    }

    return false;
};
