<?php //>

return new Twig\TwigFilter('youtube', function ($url) {
    $tokens = parse_url($url);

    parse_str($tokens['query'] ?? '', $query);

    $id = @$query['v'] ?: preg_replace('/^\/(?:(?:embed|shorts|live|v)\/)?/', '', $tokens['path'] ?? '');

    return "https://www.youtube.com/embed/{$id}";
});
