<?php
// Exit codes: 0 success, 1 session failure, 2 invalid setup.
error_reporting(E_ERROR | E_WARNING | E_NOTICE);

$opt = getopt('', [
    'handler:', 'save-path:', 'id:', 'sleep:', 'max-execution-time:' ,
    'locking-enabled:', 'lock-wait-time:', 'lock-retries:', 'lock-expires:',
    'data:', 'lifetime:', 'compression:', 'strict-mode:', 'early-refresh:'
]);

$handler = $opt['handler'] ?? NULL;
$save_path = $opt['save-path'] ?? NULL;
$id = isset($opt['id']) ? rawurldecode($opt['id']) : NULL;
$sleep = $opt['sleep'] ?? 0;
$max_execution_time = $opt['max-execution-time'] ?? 0;
$lock_retries = $opt['lock-retries'] ?? 0;
$lock_expire = $opt['lock-expires'] ?? 0;
$data = $opt['data'] ?? NULL;
$lifetime = $opt['lifetime'] ?? 0;
$locking_enabled = $opt['locking-enabled'] ?? NULL;
$lock_wait_time = $opt['lock-wait-time'] ?? 0;
$compression = $opt['compression'] ?? NULL;
$strict_mode = !!($opt['strict-mode'] ?? false);
$early_refresh = !!($opt['early-refresh'] ?? false);

if ( ! $handler) {
    fprintf(STDERR, "--handler is required\n");
    exit(2);
} else if ( ! $save_path) {
    fprintf(STDERR, "--save-path is required\n");
    exit(2);
}

if (ini_set('session.save_handler', $handler) === false)
    exit(2);
ini_set('session.save_path', $save_path);
ini_set('max_execution_time', $max_execution_time);
ini_set("{$handler}.session.lock_retries", $lock_retries);
ini_set("{$handler}.session.lock_expire", $lock_expire);
ini_set('session.gc_maxlifetime', $lifetime);
ini_set("{$handler}.session.locking_enabled", $locking_enabled);
ini_set("{$handler}.session.lock_wait_time", $lock_wait_time);
ini_set('redis.session.compression', $compression);
ini_set('session.use_strict_mode', $strict_mode);
ini_set('redis.session.early_refresh', $early_refresh);

session_id($id);

// session_write_close() reports write failures through warnings, not its return value.
set_error_handler(static function ($severity, $message, $file, $line) {
    throw new ErrorException($message, 0, $severity, $file, $line);
}, E_WARNING);

try {
    if (!session_start())
        exit(1);

    usleep((int)round($sleep * 1000000));

    if ($data) {
        $_SESSION['redis_test'] = $data;
    }

    exit(session_write_close() ? 0 : 1);
} catch (Exception $ex) {
    fprintf(STDERR, "%s\n", $ex->getMessage());
    exit(1);
}
