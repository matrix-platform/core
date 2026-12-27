<?php //>

$digits = ['零', '一', '二', '三', '四', '五', '六', '七', '八', '九'];
$units = ['', '十', '百', '千'];
$groups = ['', '萬', '億', '兆', '京'];

return function ($input) use ($digits, $units, $groups) {
    $value = intval($input);

    if (!$value) {
        return $digits[0];
    }

    $codes = str_split(ltrim((string) $value, '-'));
    $text = '';
    $zero = false;
    $filled = false;

    foreach ($codes as $index => $code) {
        $position = count($codes) - $index - 1;

        if ($code === '0') {
            $zero = true;
        } else {
            $text .= ($zero ? $digits[0] : '') . $digits[$code] . $units[$position % 4];
            $zero = false;
            $filled = true;
        }

        if ($position % 4 === 0) {
            $text .= $filled ? $groups[intdiv($position, 4)] : '';
            $filled = false;
        }
    }

    return ($value < 0) ? "負{$text}" : $text;
};
