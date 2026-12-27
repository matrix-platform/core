<?php //>

return new Twig\TwigFunction('style', function ($values, $selector = null) {
    $styles = [];

    foreach ($values as $name => $value) {
        if (strlen($value)) {
            $name = strtolower(preg_replace('/([a-z\d])([A-Z])/', '$1-$2', $name));

            switch ($name) {
            case 'background-image':
                $styles[] = "{$name}:url({$value})";
                break;
            default:
                $styles[] = "{$name}:{$value}";
            }
        }
    }

    $expression = implode(';', $styles);

    if ($selector) {
        // <style> 內不解碼 HTML 實體，只能移除會結束規則或標籤的字元，並拆開註解的開頭
        $expression = str_replace('/*', '/ *', str_replace(['<', '{', '}'], '', $expression));

        return new Twig\Markup("{$selector} { {$expression} }", 'UTF-8');
    }

    return new Twig\Markup(htmlspecialchars($expression, ENT_QUOTES, 'UTF-8'), 'UTF-8');
});
