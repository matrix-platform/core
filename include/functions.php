<?php //>

use matrix\db\Connection;
use matrix\view\Native;
use matrix\view\Twig;
use Monolog\Handler\FirePHPHandler;
use Monolog\Handler\RotatingFileHandler;
use Monolog\Logger;
use Twig\Compiler;
use Twig\Environment;
use Twig\Error\SyntaxError;
use Twig\Extension\SandboxExtension;
use Twig\Loader\ArrayLoader;
use Twig\Node\ModuleNode;
use Twig\Node\Node;
use Twig\NodeVisitor\NodeVisitorInterface;
use Twig\Sandbox\SecurityNotAllowedTagError;
use Twig\Sandbox\SecurityPolicy;
use Twig\Sandbox\SecurityPolicyInterface;
use Twig\TwigFilter;

function aes_decrypt($data, $key) {
    if (!is_string($data) || strlen($data) < 28 || !is_string($key) || strlen($key) !== 32) {
        return false;
    }

    return openssl_decrypt(substr($data, 12, -16), 'aes-256-gcm', $key, OPENSSL_RAW_DATA, substr($data, 0, 12), substr($data, -16));
}

function aes_encrypt($payload, $key) {
    $iv = random_bytes(12);
    $data = openssl_encrypt((string) $payload, 'aes-256-gcm', $key, OPENSSL_RAW_DATA, $iv, $tag);

    return $iv . $data . $tag;
}

function aes_key() {
    static $key;

    if ($key === null) {
        $secret = cfg('system.default-key');

        if ($secret && $secret !== 'SECRET') {
            $key = hash('sha256', $secret, true);
        } else {
            $file = create_folder(APP_DATA) . 'aes-key';

            if (!is_file($file)) {
                $temp = tempnam(APP_DATA, 'aes');

                file_put_contents($temp, bin2hex(random_bytes(32)));
                @link($temp, $file);
                unlink($temp);
            }

            $key = @hex2bin(trim(@file_get_contents($file)));

            if (!$key || strlen($key) !== 32) {
                throw new RuntimeException("Invalid AES key file: {$file}");
            }
        }
    }

    return $key;
}

function base64_urldecode($data) {
    return base64_decode(str_replace(['-', '_'], ['+', '/'], $data));
}

function base64_urlencode($data) {
    return str_replace(['+', '/', '='], ['-', '_', ''], base64_encode($data));
}

function cfg($token) {
    list($name, $key) = preg_split('/\./', $token, 2);

    $bundle = load_cfg($name);

    return @$bundle[$key];
}

function create_folder($path) {
    if (!is_dir($path)) {
        create_folder(dirname($path));

        $mode = cfg('system.folder-mode') ?: '0777';

        // 其他行程可能剛好先建立了同一個資料夾
        if (@mkdir($path, 0700)) {
            chmod($path, is_string($mode) ? octdec($mode) : intval($mode));
        } else if (!is_dir($path)) {
            trigger_error("Unable to create folder: {$path}", E_USER_WARNING);
        }
    }

    return $path;
}

function db($prefix = 'DB') {
    static $instances = [];

    if (!key_exists($prefix, $instances)) {
        $name = constant("{$prefix}_NAME");
        $user = constant("{$prefix}_USER");
        $password = constant("{$prefix}_PASSWORD");

        if ($name && $user) {
            $instances[$prefix] = new Connection($name, $user, $password);
        } else {
            $instances[$prefix] = null;
        }
    }

    return $instances[$prefix];
}

function decrypt_data($text, $key = null, $iv = null) {
    if (!is_string($text)) {
        return false;
    }

    $text = base64_urldecode($text);
    $data = aes_decrypt($text, ($key === null || $key === '') ? aes_key() : hash('sha256', $key, true));

    if ($data === false && cfg('system.legacy-decrypt')) {
        if ($key === null) {
            $key = cfg('system.default-key');
        }

        if ($iv === null) {
            $iv = cfg('system.default-iv');
        }

        $data = @openssl_decrypt(substr($text, 0, -16), 'AES-256-GCM', $key, OPENSSL_RAW_DATA, $iv ?: $key, substr($text, -16));
    }

    return $data;
}

function encrypt_data($payload, $key = null, $iv = null, $safe = true) {
    return base64_urlencode(aes_encrypt($payload, ($key === null || $key === '') ? aes_key() : hash('sha256', $key, true)));
}

function find_resource($path) {
    foreach (RESOURCE_FOLDERS as $folder) {
        $file = $folder . $path;

        if (file_exists($file)) {
            return $file;
        }
    }

    return false;
}

function get_data_file($path, $verify = true) {
    $file = APP_DATA . $path;

    if (!$verify || is_file($file)) {
        return $file;
    }

    return false;
}

function get_image_url($image, $width = 0, $height = 0) {
    if ($image) {
        return get_url(APP_PATH . 'images/' . $width . '/' . $height . '/' . base64_urlencode($image));
    }

    return null;
}

function get_url($path) {
    if (defined('BASE_URL') && BASE_URL) {
        return BASE_URL . $path;
    } else {
        $protocol = defined('HTTPS') ? 'https' : 'http';

        return "{$protocol}://{$_SERVER['HTTP_HOST']}{$path}";
    }
}

function ip_matches($ip, $ranges) {
    $address = is_string($ip) ? @inet_pton($ip) : false;

    if ($address === false) {
        return false;
    }

    $length = strlen($address);

    foreach ((array) $ranges as $range) {
        $parts = explode('/', $range, 2);
        $subnet = @inet_pton($parts[0]);

        if ($subnet === false || strlen($subnet) !== $length) {
            continue;
        }

        if (isset($parts[1])) {
            if (!ctype_digit($parts[1]) || $parts[1] > $length * 8) {
                continue;
            }

            $bits = intval($parts[1]);
        } else {
            $bits = $length * 8;
        }

        $bytes = intdiv($bits, 8);

        if (substr($address, 0, $bytes) !== substr($subnet, 0, $bytes)) {
            continue;
        }

        $rest = $bits % 8;

        if ($rest) {
            $mask = (0xff << (8 - $rest)) & 0xff;

            if ((ord($address[$bytes]) & $mask) !== (ord($subnet[$bytes]) & $mask)) {
                continue;
            }
        }

        return true;
    }

    return false;
}

function i18n($token, $default = null) {
    list($name, $key) = explode('.', (string) $token, 2) + [1 => ''];

    $bundle = load_i18n($name);

    return $bundle[$key] ?? $default ?? "{{$token}}";
}

function is_external_navigation() {
    $site = $_SERVER['HTTP_SEC_FETCH_SITE'] ?? null;

    if (is_string($site) && $site !== '') {
        return !in_array(strtolower($site), ['same-origin', 'none'], true);
    }

    $referer = $_SERVER['HTTP_REFERER'] ?? null;

    if (!is_string($referer) || $referer === '') {
        return false;
    }

    $url = parse_url($referer);

    if (!isset($url['host'])) {
        return true;
    }

    $host = isset($url['port']) ? "{$url['host']}:{$url['port']}" : $url['host'];

    return strcasecmp($host, $_SERVER['HTTP_HOST'] ?? '') !== 0;
}

function isolate_require() {
    return require func_get_arg(0);
}

function load_bundle($name, $key = null, $value = null) {
    static $bundles = [];

    if (!key_exists($name, $bundles)) {
        $bundle = union_resource("{$name}.php");

        if ($bundle) {
            $data = load_data($name);

            if ($data) {
                $bundle = array_replace_recursive($bundle, $data);
            }
        }

        $bundles[$name] = $bundle;
    }

    if ($key !== null) {
        if ($value === null) {
            unset($bundles[$name][$key]);
        } else {
            $bundles[$name][$key] = $value;
        }
    }

    return $bundles[$name];
}

function load_cfg($name) {
    return load_bundle("cfg/{$name}");
}

function load_data($name) {
    $file = get_data_file($name);

    return $file === false ? [] : json_decode(file_get_contents($file), true);
}

function load_file_data($path) {
    // 不合法的 UTF-8 不能查詢資料庫
    if (is_string($path) && (preg_match('/(^|\/)\.\.(\/|$)|^\/|[\\\\\x00]/', $path) || !preg_match('//u', $path))) {
        return null;
    }

    $file = get_data_file("files/{$path}", false);

    if (is_file($file)) {
        return json_decode(file_get_contents($file), true);
    }

    if (is_string($path)) {
        $data = model('File')->find(['path' => $path]);
    } else {
        $data = model('File')->get($path);
    }

    if ($data) {
        create_folder(dirname($file));
        file_put_contents($file, json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE));
    }

    return $data;
}

function load_fn($name, $wrap = false) {
    $fn = load_resource("include/fn/{$name}.php");

    if ($wrap) {
        return function () use ($fn) {
            return $fn;
        };
    }

    return $fn;
}

function load_i18n($name, $language = LANGUAGE) {
    return load_bundle("i18n/{$language}/{$name}");
}

function load_options($name) {
    $options = [];

    foreach (load_i18n("options/{$name}") as $value => $title) {
        if (!is_null($title)) {
            $options[$value] = ['title' => $title];
        }
    }

    return $options;
}

function load_resource($path, $resolve = true, $cache = true) {
    static $resources = [];

    if ($resolve) {
        $file = find_resource($path);
    } else {
        $file = is_file($path) ? $path : false;
    }

    if ($file === false) {
        return null;
    }

    if ($cache) {
        if (!key_exists($file, $resources)) {
            $resources[$file] = isolate_require($file);
        }

        return $resources[$file];
    }

    return isolate_require($file);
}

function logging($name = 'message') {
    static $loggers = [];

    if (!key_exists($name, $loggers)) {
        $file = (PHP_SAPI === 'cli') ? "cli-{$name}" : $name;

        $handlers = [new RotatingFileHandler(create_folder(APP_LOG) . $file)];

        if (cfg('system.debug')) {
            $handlers[] = new FirePHPHandler();
        }

        $loggers[$name] = new Logger($name, $handlers);
    }

    return $loggers[$name];
}

function lookup($view) {
    switch (pathinfo($view, PATHINFO_EXTENSION)) {
    case 'twig':
        return new Twig($view);
    }

    return new Native($view);
}

function mask_sensitive($data) {
    if (!is_array($data)) {
        return $data;
    }

    $names = function ($value) {
        return preg_split('/[\s|]+/', strtolower(is_array($value) ? implode('|', $value) : $value), 0, PREG_SPLIT_NO_EMPTY);
    };

    $fields = $names(cfg('system.masked-fields') ?? '');
    $keywords = $names(cfg('system.masked-keywords') ?? '');

    foreach ($data as $key => $value) {
        $name = strtolower($key);

        if (is_string($key) && $value !== null && (in_array($name, $fields, true) || str_replace($keywords, '', $name) !== $name)) {
            $data[$key] = '***';
        } elseif (is_array($value)) {
            $data[$key] = mask_sensitive($value);
        }
    }

    return $data;
}

function model($name) {
    return table($name)->model();
}

function now() {
    static $now;

    if ($now === null) {
        $now = date(cfg('system.timestamp'));
    }

    return $now;
}

function render($template, $data, $autoescape = 'html') {
    // 舊版 Twig 的編譯快取不分跳脫方式，名稱必須帶上，否則會重用另一種方式的結果
    $name = '__render_' . hash('sha256', "{$autoescape}:{$template}");
    $twig = new Environment(new ArrayLoader([$name => $template]), ['autoescape' => $autoescape]);

    if ($autoescape === 'url') {
        // 標示為已編碼，樣板裡既有的 |url_encode 才不會被編碼兩次
        $twig->addFilter(new TwigFilter('url_encode', function ($value) {
            return is_array($value) ? http_build_query($value, '', '&', PHP_QUERY_RFC3986) : rawurlencode($value ?? '');
        }, ['is_safe' => ['url']]));
    }

    twig_sandbox($twig, true);

    return $twig->render($name, $data);
}

function routing($path, $method) {
    $args = [];
    $current = '';
    $tokens = preg_split('/\//', $path, 0, PREG_SPLIT_NO_EMPTY);

    $candidates = [['/', 'index', $tokens]];

    while ($tokens) {
        $found = false;
        $token = array_shift($tokens);
        $name = "{$current}/{$token}";

        if (find_resource("controller{$name}.php")) {
            $found = true;
            $candidates[] = [$name, '', array_merge($args, $tokens)];
        }

        if ($tokens && find_resource("controller{$name}/")) {
            $found = true;

            if (find_resource("controller{$name}/content.php")) {
                $candidates[] = ["{$name}/", 'content', array_merge($args, $tokens)];
            }
        }

        if ($found) {
            $current = $name;
        } else {
            $args[] = $token;
        }
    }

    while ($candidates) {
        list($name, $file, $args) = array_pop($candidates);

        $controller = load_resource("controller{$name}{$file}.php");

        if (is_object($controller)) {
            $controller->args($args)->method($method)->name($name)->path($path);

            if ($controller->available()) {
                return $controller->verify() ? $controller : null;
            }
        }
    }

    return null;
}

function safe_path($path, $fallback) {
    if (is_string($path) && preg_match('/^\/(?![\/\\\\])[^\x00-\x20\x7f\\\\]*$/D', $path)) {
        return $path;
    }

    return $fallback;
}

function set_cfg($token, $value = null) {
    list($name, $key) = preg_split('/\./', $token, 2);

    load_bundle("cfg/{$name}", $key, $value);
}

function set_i18n($token, $value = null, $language = LANGUAGE) {
    list($name, $key) = preg_split('/\./', $token, 2);

    load_bundle("i18n/{$language}/{$name}", $key, $value);
}

function table($name, $cache = true) {
    static $cloneables, $exportables;

    if ($cloneables === null) {
        $cloneables = preg_split('/\|/', cfg('backend.cloneable-table') ?? '', 0, PREG_SPLIT_NO_EMPTY);
    }

    if ($exportables === null) {
        $exportables = preg_split('/\|/', cfg('backend.exportable-table') ?? '', 0, PREG_SPLIT_NO_EMPTY);
    }

    $table = load_resource("table/{$name}.php", true, $cache);

    if ($table) {
        if (in_array($name, $cloneables)) {
            $table->cloneable(true);
        }

        if (in_array($name, $exportables)) {
            $table->exportable(true);
        }

        return $table->name($name);
    }

    throw new Exception("Table `{$name}` not found.");
}

function today() {
    static $today;

    if ($today === null) {
        $today = date(cfg('system.date'));
    }

    return $today;
}

function twig_sandbox($twig, $sandboxed) {
    $tags = ['apply', 'autoescape', 'for', 'if', 'set', 'verbatim', 'with'];

    $filters = [
        'abs', 'batch', 'capitalize', 'convert_encoding', 'date', 'date_modify', 'default', 'e', 'escape',
        'first', 'format', 'join', 'keys', 'last', 'length', 'lower', 'merge', 'nl2br',
        'number_format', 'raw', 'replace', 'reverse', 'round', 'slice', 'split', 'striptags', 'title', 'trim',
        'upper', 'url_encode',
        'alt', 'base64_urldecode', 'base64_urlencode', 'chinese', 'file', 'img', 'url', 'youtube',
    ];

    $functions = [
        'cycle', 'date', 'max', 'min', 'random', 'range',
        'build', 'i18n', 'label', 'string', 'style', 't', 'tm', 'version',
    ];

    $policy = new class(new SecurityPolicy($tags, $filters, [], [], $functions)) implements SecurityPolicyInterface {

        private $delegate;

        public function __construct($delegate) {
            $this->delegate = $delegate;
        }

        public function checkMethodAllowed($obj, $method): void {
            if (strtolower($method) !== '__tostring') {
                $this->delegate->checkMethodAllowed($obj, $method);
            }
        }

        public function checkPropertyAllowed($obj, $property): void {
            $this->delegate->checkPropertyAllowed($obj, $property);
        }

        public function checkSecurity($tags, $filters, $functions): void {
            $this->delegate->checkSecurity($tags, $filters, $functions);
        }

    };

    $twig->addExtension(new SandboxExtension($policy, $sandboxed));

    $twig->addNodeVisitor(new class() implements NodeVisitorInterface {

        public function enterNode(Node $node, Environment $env): Node {
            if ($node instanceof ModuleNode && count($node->getNode('traits'))) {
                if ($env->getExtension(SandboxExtension::class)->isSandboxed()) {
                    $error = new SecurityNotAllowedTagError('Tag "use" is not allowed.', 'use');

                    $error->setSourceContext($node->getSourceContext());
                    $error->setTemplateLine($node->getTemplateLine());

                    throw $error;
                }

                foreach ($node->getNode('traits') as $trait) {
                    $name = $trait->getNode('template')->getAttribute('value');

                    if (!is_string($name) || !preg_match('/^[\w\-.\/@]+$/D', $name)) {
                        throw new SyntaxError('Invalid template name in "use".', $trait->getTemplateLine(), $node->getSourceContext());
                    }
                }

                $this->guard($node, 'use');
            }

            if ($node instanceof ModuleNode && $node->hasNode('parent')) {
                if ($env->getExtension(SandboxExtension::class)->isSandboxed()) {
                    $error = new SecurityNotAllowedTagError('Tag "extends" is not allowed.', 'extends');

                    $error->setSourceContext($node->getSourceContext());
                    $error->setTemplateLine($node->getTemplateLine());

                    throw $error;
                }

                $this->guard($node, 'extends');
            }

            return $node;
        }

        public function leaveNode(Node $node, Environment $env): ?Node {
            return $node;
        }

        public function getPriority() {
            return 0;
        }

        // include() 的參數在開啟沙箱之前就已編譯，必須在執行時再檢查一次
        private function guard($node, $tag) {
            $start = $node->getNode('display_start');
            $class = get_class($start);

            $node->setNode('display_start', new $class([new class([], ['tag' => $tag]) extends Node {

                public function compile(Compiler $compiler): void {
                    $tag = $this->getAttribute('tag');

                    $compiler
                        ->write("if (\$this->env->getExtension('Twig\\\\Extension\\\\SandboxExtension')->isSandboxed()) {\n")
                        ->indent()
                        ->write("throw new \\Twig\\Sandbox\\SecurityNotAllowedTagError('Tag \"{$tag}\" is not allowed.', '{$tag}');\n")
                        ->outdent()
                        ->write("}\n");
                }

            }, $start]));
        }

    });
}

function union_resource($path) {
    $bundle = null;

    foreach (RESOURCE_FOLDERS as $folder) {
        $data = load_resource($folder . $path, false);

        if (is_array($data)) {
            $bundle = $bundle ? array_replace_recursive($data, $bundle) : $data;
        }
    }

    return $bundle;
}

function validate($value, $options) {
    if (is_array($options)) {
        $validation = @$options['validation'];
    } else {
        $validation = $options;
        $options = [];
    }

    if ($validation instanceof Closure) {
        return call_user_func($validation, $value, $options);
    }

    foreach (preg_split('/\|/', $validation ?? '', 0, PREG_SPLIT_NO_EMPTY) as $type) {
        $validator = load_resource("include/validator/{$type}.php");

        if (call_user_func($validator, $value, $options) === false) {
            return $type;
        }
    }

    return true;
}

function webp() {
    static $supported;

    if ($supported === null) {
        if (strpos($_SERVER['HTTP_ACCEPT'] ?? '', 'image/webp') === false && strpos($_SERVER['HTTP_USER_AGENT'] ?? '', ' Chrome/') === false) {
            $supported = false;
        } else {
            $supported = true;
        }
    }

    return $supported;
}
