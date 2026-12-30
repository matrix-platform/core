<?php //>

use matrix\utility\Func;

return new Twig\TwigFunction('label', function ($token, $default = null, $data = null) {
    $text = i18n($token, $default);

    if ($data) {
        // 標籤可由後台修改，而 Twig 語法可以在執行時才產生 HTML，存檔時無法清除
        $text = Func::purify_html(render($text, $data));
    }

    return new Twig\Markup("<span data-edit=\"{$token}\">{$text}</span>", 'UTF-8');
});
