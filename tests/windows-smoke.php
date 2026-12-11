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
    $reply = ":3000000000\r\n*2\r\n:9223372036854775807\r\n:-9223372036854775808\r\n" .
             ":3000000000\r\n:-3000000000\r\n:3000000000\r\n:-3000000000\r\n";
    if (fwrite($peer, $reply) !== strlen($reply) ||
        $client->rawCommand('PING') !== 3000000000 ||
        $client->rawCommand('PING') !== [PHP_INT_MAX, PHP_INT_MIN] ||
        $client->incrBy('key', 0) !== 3000000000 ||
        $client->decrBy('key', 0) !== -3000000000 ||
        $client->pipeline()->incrBy('key', 0)->decrBy('key', 0)->exec() !== [3000000000, -3000000000]) {
        throw new RuntimeException('Signed 64-bit integer reply decoding failed');
    }
} finally {
    unset($client);
    if (is_resource($peer)) fclose($peer);
    fclose($server);
}

echo 'Redis ', phpversion('redis'), " Windows package smoke test passed\n";
