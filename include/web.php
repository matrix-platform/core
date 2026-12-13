<?php //>

use Monolog\ErrorHandler;
use Whoops\Handler\JsonResponseHandler;
use Whoops\Handler\PrettyPageHandler;
use Whoops\Run;

if (strtolower($_SERVER['HTTP_X_REQUESTED_WITH'] ?? '') === 'xmlhttprequest') {
    define('AJAX', true);
}

$remote = $_SERVER['REMOTE_ADDR'];

if (defined('TRUSTED_PROXIES') && TRUSTED_PROXIES) {
    $proxied = ip_matches($remote, TRUSTED_PROXIES);

    if ($proxied && is_string(@$_SERVER['HTTP_X_FORWARDED_FOR'])) {
        foreach (array_reverse(explode(',', $_SERVER['HTTP_X_FORWARDED_FOR'])) as $ip) {
            $ip = trim($ip);

            if (filter_var($ip, FILTER_VALIDATE_IP) === false) {
                break;
            }

            $remote = $ip;

            if (!ip_matches($ip, TRUSTED_PROXIES)) {
                break;
            }
        }
    }
} else {
    $proxied = true;
}

if (strtolower($_SERVER['HTTPS'] ?? '') === 'on' || ($proxied && strtolower($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https')) {
    define('HTTPS', true);
}

if (cfg('system.debug')) {
    if (defined('AJAX')) {
        $handler = new JsonResponseHandler();
        $handler->addTraceToOutput(true);
    } else {
        $handler = new PrettyPageHandler();
    }

    (new Run())->prependHandler($handler)->register();
}

define('REMOTE_ADDR', $remote);

$path = $_SERVER['PATH_INFO'] ?? '/';
$method = $_SERVER['REQUEST_METHOD'];

ErrorHandler::register(logging('error'));
