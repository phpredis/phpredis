<?php

// A primary and an ASK target that may later acquire the redirected slot.
function resp($value): string {
    if (is_int($value)) return ':' . $value . "\r\n";
    if (is_string($value)) return '$' . strlen($value) . "\r\n$value\r\n";
    return '*' . count($value) . "\r\n" . implode('', array_map('resp', $value));
}

function readCommand($peer): ?array {
    $line = fgets($peer);
    if ($line === false && feof($peer)) return null;
    if (!is_string($line) || !preg_match('/^\*(\d+)\r\n$/', $line, $count))
        throw new RuntimeException('Invalid command header or timeout');
    $args = [];
    for ($i = 0; $i < (int)$count[1]; $i++) {
        $line = fgets($peer);
        if (!is_string($line) || !preg_match('/^\$(\d+)\r\n$/', $line, $size))
            throw new RuntimeException('Invalid argument header');
        $data = '';
        while (strlen($data) < (int)$size[1] + 2) {
            $chunk = fread($peer, (int)$size[1] + 2 - strlen($data));
            if ($chunk === false || $chunk === '')
                throw new RuntimeException('Incomplete command');
            $data .= $chunk;
        }
        $args[] = substr($data, 0, -2);
    }
    return $args;
}

$known = $argv[1] === 'known';
$listeners = $nodes = $peers = $owners = $asking = $queued = [];
$stats = ['connections' => [0, 0], 'asking' => 0, 'keys' => [0, 0]];
$moved = $drop_auth = false;
for ($i = 0; $i < 2; $i++) {
    $listener = stream_socket_server('tcp://127.0.0.1:0', $errno, $errstr);
    if ($listener === false) throw new RuntimeException($errstr);
    $listeners[$i] = $listener;
    [$host, $port] = explode(':', stream_socket_get_name($listener, false));
    $nodes[$i] = [$host, (int)$port];
}
echo json_encode($nodes), "\n";
flush();

while (true) {
    $read = array_merge([STDIN], $listeners, array_values($peers));
    $write = $except = null;
    if (!stream_select($read, $write, $except, 10))
        throw new RuntimeException('Fixture timed out');
    foreach ($read as $stream) {
        if ($stream === STDIN) {
            $line = fgets(STDIN);
            if ($line === false) break 2;  // The test gave up early
            $line = trim($line);
            if ($line === 'drop-target') {
                // The ASK target goes away for good.
                foreach (array_keys($owners, 1, true) as $id) {
                    fclose($peers[$id]);
                    unset($peers[$id], $owners[$id], $asking[$id]);
                }
                fclose($listeners[1]);
                unset($listeners[1]);
                echo "dropped\n";
                flush();
                continue 2;
            }
            if ($line === 'drop-auth') {
                // Hang up on every later AUTH, as if the node failed mid-handshake.
                $drop_auth = true;
                echo "dropping\n";
                flush();
                continue 2;
            }
            if ($line !== 'stop') throw new RuntimeException('Expected stop');
            break 2;
        }
        $node = array_search($stream, $listeners, true);
        if ($node !== false) {
            $peer = stream_socket_accept($stream, 1);
            if ($peer === false) throw new RuntimeException('Cannot accept connection');
            stream_set_timeout($peer, 5);
            $id = (int)$peer;
            $peers[$id] = $peer;
            $owners[$id] = $node;
            $asking[$id] = false;
            $stats['connections'][$node]++;
            continue;
        }
        $id = (int)$stream;
        $node = $owners[$id];
        $args = readCommand($stream);
        if ($args === null) {
            fclose($stream);
            unset($peers[$id], $owners[$id], $asking[$id]);
            continue;
        }
        if ($args === ['CLUSTER', 'SLOTS']) {
            $slots = $known ? [[0, 16382, $nodes[0]], [16383, 16383, $nodes[1]]]
                            : [[0, 16383, $nodes[0]]];
            $reply = resp($slots);
        } elseif ($args[0] === 'AUTH') {
            if ($drop_auth) {
                fclose($stream);
                unset($peers[$id], $owners[$id], $asking[$id]);
                continue;
            }
            $reply = "+OK\r\n";
        } elseif ($args[0] === 'ECHO') {
            $reply = resp($args[1]);
        } elseif ($args === ['ASKING']) {
            if ($node !== 1) throw new RuntimeException('ASKING sent to primary');
            $asking[$id] = true;
            $stats['asking']++;
            $reply = "+OK\r\n";
        } elseif ($args === ['MULTI']) {
            $queued[$id] = 0;
            $reply = "+OK\r\n";
        } elseif ($args === ['EXEC']) {
            if ($node === 1) {
                // Fail after the primary has run its part of the transaction.
                fclose($stream);
                unset($peers[$id], $owners[$id], $asking[$id], $queued[$id]);
                continue;
            }
            $reply = resp(array_fill(0, $queued[$id], 'exec-value'));
            unset($queued[$id]);
        } elseif (isset($queued[$id])) {
            $queued[$id]++;
            $reply = "+QUEUED\r\n";
        } elseif ($args[0] === 'GET') {
            if ($node === 0) {
                // The hash tag "foo" belongs to slot 12182.
                $moved = $args[1] === '{foo}:moved';
                $reply = ($moved ? '-MOVED' : '-ASK') . " 12182 {$nodes[1][0]}:{$nodes[1][1]}\r\n";
            } else {
                if (!$moved && !$asking[$id]) throw new RuntimeException('Missing ASKING');
                $asking[$id] = false;
                $reply = resp('target-value');
            }
        } elseif ($args === ['KEYS', '*']) {
            $stats['keys'][$node]++;
            $reply = resp([$node === 0 ? 'primary-key' : 'target-key']);
        } elseif ($args[0] === 'INFO') {
            $reply = resp("# Server\r\nredis_version:7.0.0\r\n");
        } else {
            throw new RuntimeException('Unexpected command: ' . json_encode($args));
        }
        fwrite($stream, $reply);
    }
}

foreach ($peers as $peer) fclose($peer);
foreach ($listeners as $listener) fclose($listener);
echo json_encode($stats), "\n";
