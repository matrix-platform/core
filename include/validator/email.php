<?php //>

return function ($value, $options) {
    // 引號內的逗號、分號、空白是合法格式，但寄信時會拆成多個收件者
    if (filter_var($value, FILTER_VALIDATE_EMAIL) && !preg_match('/["\s,;]/', $value)) {
        return true;
    }

    return false;
};
