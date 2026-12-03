<?php

/* A CLUSTER SLOTS seed and two replicas. The first replica contacted fails
 * READONLY, regardless of the client's randomized node order. */
function resp($value): string {
    if (is_int($value)) return ':' . $value . "\r\n";
    if (is_string($value)) return '$' . strlen($value) . "\r\n$value\r\n";
    return '*' . count($value) . "\r\n" . implode('', array_map('resp', $value));
}

function expectCommand($stream, array $expected): void {
    stream_set_timeout($stream, 5);
    $line = fgets($stream);
    if ($line !== '*' . count($expected) . "\r\n") {
        throw new RuntimeException('Unexpected command header: ' . var_export($line, true));
    }
    foreach ($expected as $argument) {
        if (fgets($stream) !== '$' . strlen($argument) . "\r\n") {
            throw new RuntimeException('Unexpected command argument length');
        }
        $data = '';
        while (strlen($data) < strlen($argument) + 2) {
            $chunk = fread($stream, strlen($argument) + 2 - strlen($data));
            if ($chunk === false || $chunk === '') {
                throw new RuntimeException('Incomplete command argument');
            }
            $data .= $chunk;
        }
        if ($data !== $argument . "\r\n") {
            throw new RuntimeException('Unexpected command argument');
        }
    }
}

$failure = $argv[1];
$allFail = $argv[2] === 'all';
$listeners = $nodes = $held = [];
for ($i = 0; $i < 3; $i++) {
    $listener = stream_socket_server('tcp://127.0.0.1:0', $errno, $errstr);
    if ($listener === false) throw new RuntimeException($errstr);
    $listeners[] = $listener;
    [$host, $port] = explode(':', stream_socket_get_name($listener, false));
    $nodes[] = [$host, (int)$port, str_repeat((string)$i, 40)];
}
echo $nodes[0][0], ':', $nodes[0][1], "\n";
flush();

$seed = stream_socket_accept($listeners[0], 5);
if ($seed === false) throw new RuntimeException('Seed connection timed out');
expectCommand($seed, ['CLUSTER', 'SLOTS']);
/* Refuse primary connections before publishing the topology to the client. */
fclose($listeners[0]);
unset($listeners[0]);
fwrite($seed, resp([[0, 16383, $nodes[0], $nodes[1], $nodes[2]]]));
fclose($seed);

$gets = 0;
for ($attempt = 0; $attempt < 2; $attempt++) {
    $read = array_values($listeners);
    $write = $except = null;
    if (stream_select($read, $write, $except, 5) !== 1) {
        throw new RuntimeException('Replica connection timed out');
    }
    $peer = stream_socket_accept(reset($read), 5);
    if ($peer === false) throw new RuntimeException('Cannot accept replica connection');
    expectCommand($peer, ['READONLY']);
    if ($attempt === 0 || $allFail) {
        fwrite($peer, $failure === 'malformed' ? "+OK\n" : '+');
        if ($failure === 'eof') {
            fclose($peer);
        } else {
            /* Keep the stream open for a partial-line timeout or malformed CRLF. */
            $held[] = $peer;
        }
    } else {
        fwrite($peer, "+OK\r\n");
        expectCommand($peer, ['GET', 'readonly-failover']);
        fwrite($peer, resp('replica-value'));
        $gets++;
        fclose($peer);
    }
}
foreach ($held as $peer) fclose($peer);
foreach ($listeners as $listener) fclose($listener);
echo json_encode(['readonly' => 2, 'get' => $gets]), "\n";
