<?php //>

return function ($value, $options) {
    return is_string($value) && checkdnsrr($value, 'ANY');
};
