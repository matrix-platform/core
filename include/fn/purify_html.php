<?php //>

/**
 * 移除 HTML 裡會執行程式的內容。沒有 HTML 標籤的文字原樣傳回，& 與 Twig 語法不會被改寫。
 */
return function ($html) {
    static $purifier;

    if (!preg_match('/<[a-z\/!?]/i', $html)) {
        return $html;
    }

    if ($purifier === null) {
        $config = HTMLPurifier_Config::createDefault();
        $config->set('Attr.AllowedFrameTargets', ['_blank']);
        $config->set('Cache.DefinitionImpl', null);
        $config->set('CSS.AllowTricky', true);

        $purifier = new HTMLPurifier($config);
    }

    // Twig 語法先換成代號，避免其中的 > 被跳脫；含 < 或雙引號的不換，以免藏匿標籤或屬性
    $prefix = 'twig' . bin2hex(random_bytes(8));
    $tokens = [];

    $html = preg_replace_callback('/\{\{[^<"{}]*\}\}|\{%[^<"{}%]*%\}/', function ($matches) use ($prefix, &$tokens) {
        $token = $prefix . 'n' . count($tokens) . 'e';
        $tokens[$token] = $matches[0];

        return $token;
    }, $html);

    return strtr($purifier->purify($html), $tokens);
};
