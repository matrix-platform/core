<?php

$core = dirname(__DIR__) . '/';
$vendor = getenv('MATRIX_VENDOR') ?: (is_dir("{$core}vendor") ? "{$core}vendor" : null);

if (!$vendor || !is_file("{$vendor}/autoload.php")) {
    fwrite(STDERR, "MATRIX_VENDOR must point to a vendor folder with core's dependencies installed\n");
    exit(1);
}

$data = rtrim(sys_get_temp_dir(), '/') . '/matrix-test-' . getmypid() . '-' . bin2hex(random_bytes(4)) . '/';
mkdir($data, 0700, true);

register_shutdown_function(function () use ($data) {
    exec('rm -rf ' . escapeshellarg($data));
});

defined('APP_HOME') || define('APP_HOME', $core);
defined('APP_DATA') || define('APP_DATA', $data);
defined('APP_LOG') || define('APP_LOG', $data . 'log/');
defined('APP_ROOT') || define('APP_ROOT', '/');
defined('APP_PATH') || define('APP_PATH', '/');
defined('RESOURCE_FOLDERS') || define('RESOURCE_FOLDERS', ['core' => $core]);
defined('LANGUAGE') || define('LANGUAGE', 'tw');
defined('LANGUAGES') || define('LANGUAGES', ['tw']);
defined('MULTILINGUAL') || define('MULTILINGUAL', false);

if (getenv('TEST_DB_DSN')) {
    defined('DB_NAME') || define('DB_NAME', getenv('TEST_DB_DSN'));
    defined('DB_USER') || define('DB_USER', getenv('TEST_DB_USER') ?: get_current_user());
    defined('DB_PASSWORD') || define('DB_PASSWORD', getenv('TEST_DB_PASSWORD') ?: null);
}

require "{$vendor}/autoload.php";
require "{$core}include/functions.php";

spl_autoload_register(function ($name) {
    $file = find_resource('class/' . str_replace('\\', '/', $name) . '.php');

    if ($file !== false) {
        isolate_require($file);
    }
}, true, true);

spl_autoload_register(function ($name) {
    if (strncmp($name, 'Tests\\', 6) === 0) {
        $file = __DIR__ . '/' . str_replace('\\', '/', substr($name, 6)) . '.php';

        if (is_file($file)) {
            require $file;
        }
    }
});
