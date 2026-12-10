<?php

// Run with php -n and the DLL extracted from the Windows release package.
if (!extension_loaded('redis')) {
    throw new RuntimeException('Redis did not load');
}

foreach (['Redis', 'RedisArray', 'RedisCluster', 'RedisSentinel'] as $class) {
    if (!class_exists($class, false)) {
        throw new RuntimeException("Missing class $class");
    }
}

$redis = new Redis();
$value = ['message' => 'Windows PIE package', 'values' => [1, true, null]];
if (!$redis->setOption(Redis::OPT_SERIALIZER, Redis::SERIALIZER_PHP) ||
    $redis->_unserialize($redis->_serialize($value)) !== $value) {
    throw new RuntimeException('PHP serializer round trip failed');
}

foreach (['redis', 'rediscluster'] as $handler) {
    if (ini_set('session.save_handler', $handler) === false ||
        ini_get('session.save_handler') !== $handler) {
        throw new RuntimeException("Session handler $handler is unavailable");
    }
}

// The first Windows package has no optional serializer/compression dependencies.
foreach (['SERIALIZER_IGBINARY', 'SERIALIZER_MSGPACK', 'SERIALIZER_PHPSER',
          'COMPRESSION_LZF', 'COMPRESSION_LZ4', 'COMPRESSION_ZSTD'] as $constant) {
    if (defined("Redis::$constant")) {
        throw new RuntimeException("Unexpected optional feature $constant");
    }
}

// Windows x64 has a 32-bit C long, but RESP integers and PHP ints are 64-bit.
$server = stream_socket_server('tcp://127.0.0.1:0', $errno, $errstr);
if ($server === false) {
    throw new RuntimeException("Unable to create reply fixture: $errstr");
}
$peer = null;
try {
    [$host, $port] = explode(':', stream_socket_get_name($server, false));
    $client = new Redis();
    $client->connect($host, (int)$port, 1, null, 0, 1);
    $peer = stream_socket_accept($server, 1);
    if ($peer === false) {
        throw new RuntimeException('Unable to accept reply fixture connection');
    }
    $reply = ":3000000000\r\n*2\r\n:9223372036854775807\r\n:-9223372036854775808\r\n";
    if (fwrite($peer, $reply) !== strlen($reply) ||
        $client->rawCommand('PING') !== 3000000000 ||
        $client->rawCommand('PING') !== [PHP_INT_MAX, PHP_INT_MIN]) {
        throw new RuntimeException('Signed 64-bit integer reply decoding failed');
    }
} finally {
    unset($client);
    if (is_resource($peer)) fclose($peer);
    fclose($server);
}

// The same holds for integer arguments: they must reach the server in full.
$server = stream_socket_server('tcp://127.0.0.1:0', $errno, $errstr);
if ($server === false) {
    throw new RuntimeException("Unable to create request fixture: $errstr");
}
$peer = null;
try {
    [$host, $port] = explode(':', stream_socket_get_name($server, false));
    $client = new Redis();
    $client->connect($host, (int)$port, 1, null, 0, 1);
    $peer = stream_socket_accept($server, 1);
    if ($peer === false) {
        throw new RuntimeException('Unable to accept request fixture connection');
    }
    stream_set_timeout($peer, 1);

    $calls = [
        'sort' => fn () => $client->sort('list', ['limit' => [0, 3000000000]]),
        'sort (string)' => fn () => $client->sort('list', ['limit' => ['0', '3000000000']]),
        'georadius' => fn () => $client->georadius('geo', 0, 0, 1, 'km', ['count' => 3000000000]),
    ];
    foreach ($calls as $name => $call) {
        if (fwrite($peer, "*0\r\n") !== 4) {
            throw new RuntimeException("Unable to queue the $name reply");
        }
        $call();
        $request = '';
        while (substr($request, -17) !== "\$10\r\n3000000000\r\n" &&
               ($chunk = fread($peer, 8192)) !== false && $chunk !== '') {
            $request .= $chunk;
        }
        if (substr($request, -17) !== "\$10\r\n3000000000\r\n") {
            throw new RuntimeException("64-bit integer argument of $name was not sent in full");
        }
    }

    $reply = "*1\r\n:3000000000\r\n";
    if (fwrite($peer, $reply) !== strlen($reply) ||
        $client->lpos('list', 'value', ['count' => 0]) !== [3000000000]) {
        throw new RuntimeException('64-bit LPOS position decoding failed');
    }
} finally {
    unset($client, $calls, $call);
    if (is_resource($peer)) fclose($peer);
    fclose($server);
}

echo 'Redis ', phpversion('redis'), " Windows package smoke test passed\n";
