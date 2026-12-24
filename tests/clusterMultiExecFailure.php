<?php

/* Two primaries covering slots 0-8191 ('bar') and 8192-16383 ('foo').
 * Node 1 always answers EXEC with a single 'stale' reply; node 0 either
 * refuses EXEC with -EXECABORT or stalls right after its '*1' header. */
function resp($value): string {
    if (is_int($value)) return ':' . $value . "\r\n";
    if (is_string($value)) return '$' . strlen($value) . "\r\n$value\r\n";
    return '*' . count($value) . "\r\n" . implode('', array_map('resp', $value));
}

/* Returns the command name, or null once the client disconnects. */
function readCommand($peer): ?string {
    $args = [];
    for ($count = (int)substr((string)fgets($peer), 1); $count > 0; $count--) {
        fgets($peer);
        $args[] = rtrim((string)fgets($peer), "\r\n");
    }
    return $args[0] ?? null;
}

$failure = $argv[1] === 'refused' ? "-EXECABORT Transaction discarded\r\n" : "*1\r\n";
$listeners = $nodes = $peers = $owners = $inMulti = [];
for ($i = 0; $i < 2; $i++) {
    $listener = stream_socket_server('tcp://127.0.0.1:0', $errno, $errstr);
    if ($listener === false) throw new RuntimeException($errstr);
    $listeners[$i] = $listener;
    [$host, $port] = explode(':', stream_socket_get_name($listener, false));
    $nodes[$i] = [$host, (int)$port];
}
echo $nodes[0][0], ':', $nodes[0][1], "\n";
flush();

while (true) {
    $read = array_merge([STDIN], $listeners, array_values($peers));
    $write = $except = null;
    if (!stream_select($read, $write, $except, 10))
        throw new RuntimeException('Fixture timed out');
    foreach ($read as $stream) {
        if ($stream === STDIN) exit;  // Closed by the test
        $node = array_search($stream, $listeners, true);
        if ($node !== false) {
            $peer = stream_socket_accept($stream, 1);
            if ($peer === false) throw new RuntimeException('Cannot accept connection');
            $id = (int)$peer;
            $peers[$id] = $peer;
            $owners[$id] = $node;
            $inMulti[$id] = false;
            continue;
        }
        $id = (int)$stream;
        $command = readCommand($stream);
        if ($command === null) {
            fclose($stream);
            unset($peers[$id], $owners[$id], $inMulti[$id]);
            continue;
        }
        if ($command === 'CLUSTER') {
            $reply = resp([[0, 8191, $nodes[0]], [8192, 16383, $nodes[1]]]);
        } elseif ($command === 'MULTI') {
            $inMulti[$id] = true;
            $reply = "+OK\r\n";
        } elseif ($command === 'EXEC') {
            $inMulti[$id] = false;
            $reply = $owners[$id] === 1 ? resp(['stale']) : $failure;
        } else {
            $reply = $inMulti[$id] ? "+QUEUED\r\n" : resp('fresh');
        }
        fwrite($stream, $reply);
    }
}
