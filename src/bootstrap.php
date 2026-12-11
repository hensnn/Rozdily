<?php
declare(strict_types=1);

define('ROOT', dirname(__DIR__));

// config.php je nepovinný (vzor config.example.php); bez něj platí výchozí hodnoty.
$GLOBALS['CFG'] = is_file(ROOT . '/config.php') ? (array)require ROOT . '/config.php' : [];

function cfg(string $key, $default = null)
{
    return $GLOBALS['CFG'][$key] ?? $default;
}

spl_autoload_register(function (string $class): void {
    $f = __DIR__ . '/' . $class . '.php';
    if (is_file($f)) {
        require $f;
    }
});

date_default_timezone_set((string)cfg('timezone', 'Europe/Prague'));

// Chyby jen do souboru mimo webroot, nikdy na výstup
$logFile = (string)cfg('log_file', ROOT . '/logs/error.log');
if (!is_dir(dirname($logFile))) {
    @mkdir(dirname($logFile), 0775, true);
}
ini_set('display_errors', '0');
ini_set('log_errors', '1');
ini_set('error_log', $logFile);
error_reporting(E_ALL);

header('X-Content-Type-Options: nosniff');

function now_ms(): int
{
    return (int)round(microtime(true) * 1000);
}
