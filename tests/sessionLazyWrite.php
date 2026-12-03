<?php

[$script, $handler, $savePath, $id, $locking, $earlyRefresh, $changed, $expire] = $argv;
ini_set('session.save_handler', $handler);
ini_set('session.save_path', $savePath);
ini_set('session.use_strict_mode', '0');
ini_set('session.lazy_write', '1');
ini_set('session.gc_probability', '0');
ini_set('session.gc_maxlifetime', '1440');
ini_set('redis.session.locking_enabled', $locking);
ini_set('redis.session.lock_failure_readonly', '1');
ini_set('redis.session.lock_retries', '1');
ini_set('redis.session.lock_wait_time', '1');
ini_set('redis.session.lock_expire', '30');
ini_set('redis.session.early_refresh', $earlyRefresh);

$warnings = [];
set_error_handler(static function ($severity, $message) use (&$warnings) {
    $warnings[] = $message;
    return true;
}, E_WARNING);

session_id($id);
$started = session_start();
$readWarnings = $warnings;
$warnings = [];
if ($started) {
    /* Simulate expiration after the read without depending on timing. */
    if ($expire !== '') {
        [$host, $port, $auth, $key] = json_decode($expire, true);
        if ($handler === 'rediscluster') {
            parse_str($savePath, $options);
            $client = new RedisCluster(null, $options['seed'], 2, 2, false, $auth);
        } else {
            $client = new Redis();
            $client->connect($host, $port);
            if ($auth !== null)
                $client->auth($auth);
        }
        $client->del($key);
    }
    if ($changed)
        $_SESSION['redis_test'] = 'changed';
    $closed = session_write_close();
} else {
    $closed = false;
}

echo json_encode(compact('started', 'closed', 'readWarnings', 'warnings')), "\n";
