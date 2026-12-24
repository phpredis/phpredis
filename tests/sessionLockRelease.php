<?php

require_once __DIR__ . '/SessionHelpers.php';

// Run real PHP session callbacks against a controlled RESP peer.
if ($argv[1] === 'client') {
    [$script, $mode, $address, $command, $scenario] = $argv;
    ini_set('session.save_handler', 'redis');
    ini_set('session.save_path', "tcp://$address?read_timeout=0.2&retry_interval=0");
    ini_set('session.use_cookies', '0');
    ini_set('session.cache_limiter', '');
    ini_set('session.gc_probability', '0');
    ini_set('session.use_strict_mode', '0');
    ini_set('redis.session.locking_enabled', '1');
    ini_set('redis.session.lock_release_cmd', $command);
    ini_set('redis.session.lock_expire', '0');
    ini_set('redis.session.lock_retries', '1');
    ini_set('redis.session.lock_wait_time', '1');
    ini_set('redis.session.lock_failure_readonly', '1');
    $warnings = [];
    set_error_handler(static function ($severity, $message) use (&$warnings) {
        $warnings[] = $message;
        return true;
    });
    $exception = null;
    $started = $closed = false;
    try {
        session_id('release-test');
        $started = session_start();
        $closed = in_array($scenario, ['deleted', 'not-owner', 'busy'], true)
            ? session_destroy() : session_abort();
    } catch (Throwable $error) {
        $exception = $error->getMessage();
    }
    echo json_encode(compact('started', 'closed', 'warnings', 'exception')), "\n";
    exit;
}

function readCommand($peer): ?array {
    $line = fgets($peer);
    if ($line === false && feof($peer)) return null;
    if (!is_string($line) || !preg_match('/^\*(\d+)\r\n$/', $line, $match))
        throw new RuntimeException('Invalid command header or timeout');
    $arguments = [];
    for ($i = 0; $i < (int)$match[1]; $i++) {
        $header = fgets($peer);
        if (!is_string($header) || !preg_match('/^\$(\d+)\r\n$/', $header, $size))
            throw new RuntimeException('Invalid argument header');
        $data = '';
        while (strlen($data) < (int)$size[1] + 2) {
            $chunk = fread($peer, (int)$size[1] + 2 - strlen($data));
            if ($chunk === false || $chunk === '')
                throw new RuntimeException('Incomplete argument');
            $data .= $chunk;
        }
        $arguments[] = substr($data, 0, -2);
    }
    return $arguments;
}

[$script, $command, $scenario] = $argv;
$listener = stream_socket_server('tcp://127.0.0.1:0', $errno, $errstr);
if ($listener === false) throw new RuntimeException($errstr);
$address = stream_socket_get_name($listener, false);
$cmd = SessionHelpers\PhpSpawner::cmd('sessionLockRelease.php') . 'client ' .
       escapeshellarg($address) . ' ' . escapeshellarg($command) . ' ' . escapeshellarg($scenario);
$process = proc_open($cmd, [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
if (!is_resource($process)) throw new RuntimeException('Cannot start session client');
fclose($pipes[0]);
$peer = null;
$commands = [];
$key = 'PHPREDIS_SESSION:release-test';
$lock = $key . '_LOCK';
$secret = null;
try {
    $peer = stream_socket_accept($listener, 10);
    if ($peer === false) throw new RuntimeException('Session connection timed out');
    stream_set_timeout($peer, 5);
    while (($args = readCommand($peer)) !== null) {
        $verb = $args[0];
        $commands[] = $verb;
        switch ($verb) {
            case 'SET':
                if ($args[1] !== $lock || $args[3] !== 'NX')
                    throw new RuntimeException('Invalid lock acquisition');
                $secret = $args[2];
                if ($scenario === 'set-error')
                    $reply = "-ERR lock unavailable\r\n";
                else
                    $reply = $scenario === 'busy' ? "$-1\r\n" : "+OK\r\n";
                break;
            case 'GET':
                if ($args !== ['GET', $key]) throw new RuntimeException('Invalid session read');
                $reply = "$-1\r\n";
                break;
            case 'DEL':
                if ($args !== ['DEL', $key]) throw new RuntimeException('Invalid session deletion');
                $reply = ":1\r\n";
                break;
            case 'DELEX':
            case 'DELIFEQ':
                $expected = $verb === 'DELEX' ? [$verb, $lock, 'IFEQ', $secret] : [$verb, $lock, $secret];
                if ($args !== $expected) throw new RuntimeException('Invalid conditional unlock');
                $replies = [
                    'deleted' => ":1\r\n", 'not-owner' => ":0\r\n", 'busy' => ":0\r\n",
                    'unknown' => "-ERR unknown command '$verb'\r\n",
                    'error' => "-ERR release denied\r\n", 'empty' => "\r\n",
                    'invalid' => ":2\r\n", 'overlong' => ":100\r\n",
                ];
                if ($scenario === 'disconnect') {
                    fclose($peer);
                    $peer = null;
                    break 2;
                }
                $reply = $replies[$scenario];
                break;
            case 'EVALSHA':
            case 'EVAL':
                if (count($args) !== 5 || array_slice($args, 2) !== ['1', $lock, $secret])
                    throw new RuntimeException('Invalid Lua unlock');
                $reply = $verb === 'EVALSHA' ? "-NOSCRIPT No matching script\r\n" : ":1\r\n";
                break;
            default:
                throw new RuntimeException("Unexpected command $verb");
        }
        fwrite($peer, $reply);
    }
    $output = stream_get_contents($pipes[1]);
    $stderr = stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    $exit = proc_close($process);
    $process = null;
    if ($exit !== 0 || $stderr !== '')
        throw new RuntimeException("Session client failed ($exit): $stderr $output");
    $result = json_decode($output, true);
    if (!is_array($result)) throw new RuntimeException("Invalid client result: $output");
    echo json_encode(['commands' => $commands, 'client' => $result]), "\n";
} finally {
    if (is_resource($peer)) fclose($peer);
    fclose($listener);
    if (is_resource($process)) {
        proc_terminate($process);
        foreach ($pipes as $pipe) {
            if (is_resource($pipe)) fclose($pipe);
        }
        proc_close($process);
    }
}
