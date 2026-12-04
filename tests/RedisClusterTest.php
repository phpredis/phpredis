<?php defined('PHPREDIS_TESTRUN') or die("Use TestRedis.php to run tests!\n");

require_once __DIR__ . "/RedisTest.php";

class RedisClusterPipelineReentrantValue {
    public static $redis;
    public static $key;

    public function __wakeup() {
        self::$redis->set(self::$key, 'side-effect');
    }
}

class RedisClusterPipelineSetOptionValue {
    public static $redis;

    public function __wakeup() {
        self::$redis->setOption(
            Redis::OPT_SERIALIZER,
            Redis::SERIALIZER_NONE
        );
    }
}

class RedisClusterPipelineReentrantControlValue {
    public static $redis;
    public static $method;

    public function __wakeup() {
        self::$redis->{self::$method}();
    }
}

/**
 * Most RedisCluster tests should work the same as the standard Redis object
 * so we only override specific functions where the prototype is different or
 * where we're validating specific cluster mechanisms
 */
class Redis_Cluster_Test extends Redis_Test {
    private $redis_types = [
        Redis::REDIS_STRING,
        Redis::REDIS_SET,
        Redis::REDIS_LIST,
        Redis::REDIS_ZSET,
        Redis::REDIS_HASH
    ];

    private $failover_types = [
        RedisCluster::FAILOVER_NONE,
        RedisCluster::FAILOVER_ERROR,
        RedisCluster::FAILOVER_DISTRIBUTE
    ];

    protected static array $seeds = [];

    private static array  $seed_messages = [];
    private static string $seed_source = '';

    protected function havePipeline() {
        return true;
    }

    private function startMalformedReplyServer($scenario, $slot = null) {
        if (!function_exists('proc_open')) {
            $this->markTestSkipped('proc_open is required');
        }

        $process = proc_open(
            [PHP_BINARY, '-n', __DIR__ . '/RedisClusterMalformedReplyServer.php',
                $scenario, (string)$slot],
            [
                0 => ['pipe', 'r'],
                1 => ['pipe', 'w'],
                2 => ['pipe', 'w'],
            ],
            $pipes
        );

        if (!is_resource($process)) {
            $this->markTestSkipped('Unable to start malformed reply server');
        }

        fclose($pipes[0]);
        unset($pipes[0]);
        stream_set_timeout($pipes[1], 5);
        $port = (int)trim((string)fgets($pipes[1]));

        if ($port <= 0) {
            $this->stopMalformedReplyServer($process, $pipes);
            throw new RuntimeException('Malformed reply server did not start');
        }

        return [$process, $pipes, $port];
    }

    private function stopMalformedReplyServer($process, $pipes) {
        $status = proc_get_status($process);
        if ($status['running']) {
            proc_terminate($process);
        }
        foreach ($pipes as $pipe) {
            if (is_resource($pipe)) fclose($pipe);
        }
        proc_close($process);
    }

    private function assertMalformedPipelineReplyAborts(
        $scenario,
        $message = 'Error reading pipeline response'
    ) {
        $class = $this->getRedisClusterClass();
        [$process, $pipes, $port] = $this->startMalformedReplyServer($scenario);
        $redis = $exception = null;

        try {
            $redis = new $class(
                null, ["127.0.0.1:$port"], 1, 1, true
            );

            $pipe = $redis->pipeline();
            if ($scenario !== 'pipeline') {
                $pipe->multi()
                    ->lmpop(['{malformed}list'], 'LEFT')
                    ->get('{malformed}queued')
                    ->exec();
            } else {
                $pipe->lmpop(['{malformed}list'], 'LEFT')
                    ->get('{malformed}queued');
            }

            try {
                @$pipe->exec();
            } catch (RedisClusterException $e) {
                $exception = $e;
            }

            $this->assertTrue($exception instanceof RedisClusterException);
            $this->assertStringContains($message, $exception->getMessage());
            $this->assertEquals(Redis::ATOMIC, $redis->getMode());
            /* Check abort cleanup before a new pipeline can refresh the map. */
            $this->assertEquals('actual', $redis->get('{malformed}after'));
        } finally {
            if ($redis) @$redis->close();
            $this->stopMalformedReplyServer($process, $pipes);
        }
    }

    private function keysOnDistinctMasters($prefix, $count = 2) {
        if (count($this->redis->_masters()) < $count)
            $this->markTestSkipped("Requires $count cluster masters");

        $keys = [];

        for ($i = 0; $i < 256 && count($keys) < $count; $i++) {
            $key = "{{$prefix}-{$i}}key";
            $master = $this->redis->cluster($key, 'MYID');
            if (is_string($master)) {
                $keys[$master] = $key;
            }
        }

        if (count($keys) < $count) {
            throw new RuntimeException("Unable to locate $count cluster masters");
        }

        return array_values($keys);
    }

    private function assertPipelineRedirectAbortsAcrossNodes(
        $type,
        $nested = false
    ) {
        [$key, $control] = $this->keysOnDistinctMasters(
            'pipe-' . strtolower($type) . ($nested ? '-multi' : '')
        );
        $slot = $this->redis->cluster($key, 'KEYSLOT', $key);
        $master = $this->redis->_masters()[0];
        $endpoint = sprintf('%s:%d', $master[0], $master[1]);
        $script = sprintf(
            "return redis.error_reply('%s %d %s')",
            $type,
            $slot,
            $endpoint
        );
        $exception = NULL;

        $this->redis->set($key, 'still-readable');
        $this->redis->del($control);
        $pipe = $this->redis->pipeline();

        if ($nested) {
            $pipe->multi()
                ->eval($script, [$key], 1)
                ->strlen($key)
                ->exec();
        } else {
            $pipe->eval($script, [$key], 1)->strlen($key);
        }
        $pipe->set($control, 'queued-on-other-node')->strlen($control);

        try {
            $pipe->exec();
        } catch (RedisClusterException $e) {
            $exception = $e;
        }

        $this->assertTrue($exception instanceof RedisClusterException);
        $this->assertStringContains('redirected', $exception->getMessage());
        $this->assertEquals(Redis::ATOMIC, $this->redis->getMode());

        /* Both sockets had unread replies when the redirect was observed. */
        $this->assertEquals('still-readable', $this->redis->get($key));
        $this->assertEquals(
            'queued-on-other-node',
            $this->redis->get($control)
        );
        $this->assertEquals(
            ['still-readable', 'queued-on-other-node'],
            $this->redis->pipeline()->get($key)->get($control)->exec()
        );
    }

    public function testServerInfo() { $this->markTestSkipped(); }
    public function testServerInfoOldRedis() { $this->markTestSkipped(); }

    /* Tests we'll skip altogether in the context of RedisCluster.  The
     * RedisCluster class doesn't implement specialized (non-redis) commands
     * such as sortAsc, or sortDesc and other commands such as SELECT are
     * simply invalid in Redis Cluster */
    public function testSortAsc()  { $this->markTestSkipped(); }
    public function testSortDesc() { $this->markTestSkipped(); }
    public function testWait()     { $this->markTestSkipped(); }
    public function testSelect()   { $this->markTestSkipped(); }
    public function testReconnectSelect() { $this->markTestSkipped(); }
    public function testFailedSocketDoesNotAutoReconnect() { $this->markTestSkipped(); }
    public function testVariantIntegerProtocol() { $this->markTestSkipped(); }
    public function testMultipleConnect() { $this->markTestSkipped(); }
    public function testSwapDB() { $this->markTestSkipped(); }
    public function testConnectException() { $this->markTestSkipped(); }
    public function testLastErrorAfterFailedConnect() { $this->markTestSkipped(); }
    public function testTlsConnect() { $this->markTestSkipped(); }
    public function testTlsReconnect() { $this->markTestSkipped(); }
    public function testTlsPconnect() { $this->markTestSkipped(); }
    public function testReset() { $this->markTestSkipped(); }
    public function testInvalidAuthArgs() { $this->markTestSkipped(); }
    public function testScanErrors() { $this->markTestSkipped(); }
    public function testConnectDatabaseSelect() { $this->markTestSkipped(); }
    public function testPersistentReadTimeoutWithoutPool() { $this->markTestSkipped(); }
    /* BLESS SCAN cursors are per node, so RedisCluster needs a key or node */
    protected function blessScan(?string $directive, ?array $options = null, $node = 'bless') {
        return $this->redis->bless('SCAN', null, $directive, $options, $node);
    }

    protected function blessScanAll(string $directive, ?array $options = null): array {
        $keys = [];
        foreach ($this->redis->_masters() as $master) {
            $scan = $this->blessScan($directive, $options, $master);
            $keys = array_merge($keys, iterator_to_array($scan, false));
        }

        return $keys;
    }

    public function testBlessScanRequiresNode() {
        $this->assertFalse(@$this->redis->bless('SCAN', null, 'NO-EVICT'));
        $this->assertFalse(@$this->redis->bless('GET', 'key', null, null, 'key'));
    }

    public function testReconnectPooledConnection() {
        if (!ini_get('redis.pconnect.pooling_enabled'))
            $this->markTestSkipped('Requires connection pooling');

        $client = $this->newInstance();
        $other = $this->newInstance();
        $masters = $client->_masters();
        $ids = [];
        foreach ($masters as $node) {
            $ids[] = [$client->rawCommand($node, 'CLIENT', 'ID'),
                      $other->rawCommand($node, 'CLIENT', 'ID')];
        }
        unset($other);
        $this->assertTrue($client->reconnect());
        foreach ($masters as $i => $node)
            $this->assertFalse(in_array($client->rawCommand($node, 'CLIENT', 'ID'), $ids[$i]));
        $client->close();
    }

    /* A pooled node connection must use the read timeout of the object taking
     * it, not the one of its last user. */
    public function testPooledReadTimeout() {
        if (!ini_get('redis.pconnect.pooling_enabled'))
            $this->markTestSkipped('Requires connection pooling');

        $key = uniqid('pooled-read-timeout:', true);
        $class = $this->getRedisClusterClass();

        /* Freeing the object hands every node connection back to the pool */
        $first = new $class(NULL, self::$seeds, 5, 60, true, $this->getAuth());
        foreach ($first->_masters() as $master)
            $this->assertTrue($first->ping($master));
        unset($first);

        $second = new $class(NULL, self::$seeds, 5, 1, true, $this->getAuth());
        try {
            $this->assertReadTimesOut($second, $key);
        } finally {
            $second->close();
        }
    }

    /* OPT_READ_TIMEOUT must reach node connections that are already open */
    public function testReadTimeoutOpenConnections() {
        $key = uniqid('read-timeout:', true);
        $class = $this->getRedisClusterClass();
        $client = new $class(NULL, self::$seeds, 5, 60, false, $this->getAuth());
        try {
            foreach ($client->_masters() as $master)
                $this->assertTrue($client->ping($master));

            $this->assertTrue($client->setOption(Redis::OPT_READ_TIMEOUT, 1));
            $this->assertEquals(1.0, $client->getOption(Redis::OPT_READ_TIMEOUT));
            $this->assertReadTimesOut($client, $key);

            /* Zero means default_socket_timeout, as it does for a new connection */
            $this->assertTrue($client->setOption(Redis::OPT_READ_TIMEOUT, 0));
            foreach ($client->_masters() as $master)
                $this->assertTrue($client->ping($master));
        } finally {
            $client->close();
        }
    }

    public function testReconnect() {
        $class = $this->getRedisClusterClass();
        $masters = $this->redis->_masters();
        foreach ([false, true] as $persistent) {
            $client = new $class(NULL, self::$seeds, 2, 2, $persistent, $this->getAuth());
            try {
                foreach ([false, true] as $close) {
                    $ids = [];
                    foreach ($masters as $node)
                        $ids[] = $client->rawCommand($node, 'CLIENT', 'ID');
                    if ($close) {
                        $client->close();
                        // Leave some masters disconnected and one connected.
                        $client->rawCommand($masters[0], 'CLIENT', 'ID');
                    }
                    $this->assertTrue($client->reconnect());
                    foreach ($masters as $i => $node) {
                        // Inspect first so a lazy connection cannot satisfy the test.
                        $connected = array_column($this->redis->client($node, 'list'), 'id');
                        $id = $client->rawCommand($node, 'CLIENT', 'ID');
                        $this->assertTrue(in_array($id, $connected));
                        $this->assertNotEquals($ids[$i], $id);
                    }
                    $this->assertEquals($masters, $client->_masters());
                }
                $client->close();
                $this->assertTrue($client->reconnect());
                foreach ($masters as $node) {
                    $connected = array_column($this->redis->client($node, 'list'), 'id');
                    $this->assertTrue(in_array($client->rawCommand($node, 'CLIENT', 'ID'), $connected));
                }
            } finally {
                $client->close();
            }
        }
    }

    public function testReconnectNotConnected() {
        $class = new ReflectionClass($this->getRedisClusterClass());
        $client = $class->newInstanceWithoutConstructor();
        $this->assertThrowsMatch($client, function ($client) {
            $client->reconnect();
        }, '/^Not connected$/');
    }

    public function testReconnectFailure() {
        if (!$this->minVersionCheck('6.0') || $this->is_keydb)
            $this->markTestSkipped('Requires Redis ACLs');

        $class = $this->getRedisClusterClass();
        $masters = $this->redis->_masters();
        $user = uniqid('reconnect-cluster-user-');
        $client = null;
        try {
            foreach ($masters as $node)
                $this->assertTrue($this->redis->rawCommand($node, 'ACL', 'SETUSER', $user,
                                                         'on', '>before', '~*', '+@all'));
            $client = new $class(NULL, self::$seeds, 2, 2, false, [$user, 'before']);
            foreach ($masters as $node)
                $this->assertIsInt($client->rawCommand($node, 'CLIENT', 'ID'));
            $this->assertTrue($this->redis->rawCommand(end($masters), 'ACL', 'SETUSER',
                                                     $user, 'resetpass', '>after'));
            $this->assertThrowsMatch($client, function ($client) {
                $client->reconnect();
            });
            foreach ($masters as $node) {
                $users = array_column($this->redis->client($node, 'list'), 'user');
                $this->assertFalse(in_array($user, $users));
            }

            $this->assertTrue($this->redis->rawCommand(end($masters), 'ACL', 'SETUSER',
                                                     $user, 'resetpass', '>before'));
            $this->assertTrue($client->reconnect());
            foreach ($masters as $node)
                $this->assertIsInt($client->rawCommand($node, 'CLIENT', 'ID'));
        } finally {
            if ($client) $client->close();
            foreach ($masters as $node)
                $this->redis->rawCommand($node, 'ACL', 'DELUSER', $user);
        }
    }

    /* These 'directed node' commands work differently in RedisCluster */
    public function testConfig() { $this->markTestSkipped(); }
    public function testFlushDB() { $this->markTestSkipped(); }

    /* Session locking is currently not supported in RedisCluster.
       The biggest issue is the distributed nature of Redis Cluster. */
    public function testSession_lockKeyCorrect() { $this->markTestSkipped(); }
    public function testSession_lockingDisabledByDefault() { $this->markTestSkipped(); }
    public function testSession_lockReleasedOnClose() { $this->markTestSkipped(); }
    public function testSession_lock_ttlMaxExecutionTime() { $this->markTestSkipped(); }
    public function testSession_lock_ttlLockExpire() { $this->markTestSkipped(); }
    public function testSession_lockHoldCheckBeforeWrite_otherProcessHasLock() { $this->markTestSkipped(); }
    public function testSession_lockHoldCheckBeforeWrite_nobodyHasLock() { $this->markTestSkipped(); }
    public function testSession_correctLockRetryCount() { $this->markTestSkipped(); }
    public function testSession_defaultLockRetryCount() { $this->markTestSkipped(); }
    public function testSession_noUnlockOfOtherProcess() { $this->markTestSkipped(); }
    public function testSession_lockWaitTime() { $this->markTestSkipped(); }

    /* Regression test for GH #2810 */
    public function testConstructNullSeeds() {
        $class = $this->getRedisClusterClass();
        /* new RedisCluster(null, null) must not throw TypeError.
         * $seeds is declared ?array so null is a valid argument. */
        $thrown = false;
        try {
            new $class(null, null);
        } catch (\Throwable $e) {
            $thrown = true;
            $this->assertFalse($e instanceof \TypeError);
        }
        $this->assertTrue($thrown);

        /* Passing an empty array must also not throw TypeError (control). */
        $thrown = false;
        try {
            new $class(null, []);
        } catch (\Throwable $e) {
            $thrown = true;
            $this->assertFalse($e instanceof \TypeError);
        }
        $this->assertTrue($thrown);

        /* Both (null) and (null, null) mean "no name, no seeds" and must
         * produce the same exception type. */
        $ex1 = $ex2 = null;
        try { new $class(null); }
        catch (\Throwable $e) { $ex1 = get_class($e); }
        try { new $class(null, null); }
        catch (\Throwable $e) { $ex2 = get_class($e); }
        $this->assertTrue($ex1 !== null);
        $this->assertEquals($ex1, $ex2);
    }

    private function loadSeedsFromHostPort($host, $port) {
        $class = $this->getRedisClusterClass();
        try {
            $rc = new $class(NULL, ["$host:$port"], 1, 1, true, $this->getAuth());
            self::$seed_source = "Host: $host, Port: $port";
            return array_map(function($master) {
                return sprintf('%s:%s', $master[0], $master[1]);
            }, $rc->_masters());
        } catch (Exception $ex) {
            /* fallthrough */
        }

        self::$seed_messages[] = "--host=$host, --port=$port";

        return false;
    }

    private function loadSeedsFromEnv() {
        $seeds = getenv('REDIS_CLUSTER_NODES');
        if ( ! $seeds) {
            self::$seed_messages[] = "environment variable REDIS_CLUSTER_NODES ($seeds)";
            return false;
        }

        self::$seed_source = 'Environment variable REDIS_CLUSTER_NODES';
        return array_filter(explode(' ', $seeds));
    }

    private function loadSeedsFromNodeMap() {
        $nodemap_file = dirname($_SERVER['PHP_SELF']) . '/nodes/nodemap';
        if ( ! file_exists($nodemap_file)) {
            self::$seed_messages[] = "nodemap file '$nodemap_file'";
            return false;
        }

        self::$seed_source = "Nodemap file '$nodemap_file'";
        return array_filter(explode("\n", file_get_contents($nodemap_file)));
    }

    private function loadSeeds($host, $port) {
        if (($seeds = $this->loadSeedsFromNodeMap()))
            return $seeds;
        if (($seeds = $this->loadSeedsFromEnv()))
            return $seeds;
        if (($seeds = $this->loadSeedsFromHostPort($host, $port)))
            return $seeds;

        TestSuite::errorMessage("Error:  Unable to load seeds for RedisCluster tests");
        foreach (self::$seed_messages as $msg) {
            TestSuite::errorMessage("   Tried: %s", $msg);
        }

        exit(1);
    }

    /* Load our seeds on construction */
    public function __construct($host, $port, $auth, $tls_port = 6378) {
        parent::__construct($host, $port, $auth, $tls_port);

        self::$seeds = $this->loadSeeds($host, $port);
    }

    protected function queryServerInfo($redis) {
        return $redis->info(uniqid());
    }

    private function findCliExe() {
        foreach (['redis-cli', 'valkey-cli'] as $candidate) {
            $path = trim(shell_exec("command -v $candidate 2>/dev/null") ?? '');
            if (is_executable($path)) {
                return $path;
            }
        }

        return NULL;
    }

    private function getServerReply($host, $port, $cmd) {
        $cli = $this->findCliExe();
        if ( ! $cli) {
            return '(no redis-cli or valkey-cli found)';
        }

        $args = [$cli, '-h', $host, '-p', $port];

        $this->getAuthParts($user, $pass);

        if ($user) $args = array_merge($args, ['--user', $user]);
        if ($pass) $args = array_merge($args, ['-a', $pass]);

        $resp = shell_exec(implode(' ', $args) . ' ' . $cmd . ' 2>/dev/null');

        return is_string($resp) ? trim($resp) : $resp;
    }

    /* Try to get a new RedisCluster instance. The strange logic is an attempt
       to solve a problem where this sometimes fails but only ever on GitHub
       runners. If we're not on a runner we just get a new instance. Otherwise
       we allow for two tries to get the instance. */
    private function getNewInstance() {
        $class = $this->getRedisClusterClass();
        if (getenv('GITHUB_ACTIONS') === 'true') {
            try {
                return new $class(NULL, self::$seeds, 30, 30, true,
                                  $this->getAuth());
            } catch (Exception $ex) {
                TestSuite::errorMessage("Failed to connect: %s", $ex->getMessage());
            }
        }

        return new $class(NULL, self::$seeds, 30, 30, true, $this->getAuth());
    }

    /* Override newInstance as we want a RedisCluster object */
    protected function newInstance() {
        try {
            return $this->getNewInstance();
        } catch (Exception $ex) {
            TestSuite::errorMessage("");
            TestSuite::errorMessage("Fatal error: %s", $ex->getMessage());
            TestSuite::errorMessage("Seeds: %s", implode(' ', self::$seeds));
            TestSuite::errorMessage("Seed source: %s", self::$seed_source);
            TestSuite::errorMessage("");

            TestSuite::errorMessage("Backtrace:");
            foreach (debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS) as $i => $frame) {
                $file = isset($frame['file']) ? basename($frame['file']) : '[internal]';
                $line = $frame['line'] ?? '?';
                $func = $frame['function'] ?? 'unknown';
                TestSuite::errorMessage("  %s:%d [%s]", $file, $line, $func);
            }

            TestSuite::errorMessage("\nServer responses:");

            /* See if we can shed some light on whether Redis is available */
            foreach (self::$seeds as $seed) {
                list($host, $port) = explode(':', $seed);

                $st = microtime(true);
                $reply = $this->getServerReply($host, $port, 'PING');
                $endTime = microtime(true);

                TestSuite::errorMessage("  [%s:%d] PING -> %s (%.4f)", $host,
                                        $port, var_export($reply, true),
                                        $endTime - $st);
            }

            exit(1);
        }
    }

    /* Overrides for RedisTest where the function signature is different.  This
     * is only true for a few commands, which by definition have to be directed
     * at a specific node */

    public function testPing() {
        for ($i = 0; $i < 20; $i++) {
            $this->assertTrue($this->redis->ping("key:$i"));
            $this->assertEquals('BEEP', $this->redis->ping("key:$i", 'BEEP'));
        }

        /* Make sure both variations work in MULTI mode */
        $this->redis->multi();
        $this->redis->ping('{ping-test}');
        $this->redis->ping('{ping-test}', 'BEEP');
        $this->assertEquals([true, 'BEEP'], $this->redis->exec());
    }

    /* Keep the historical immediate-command path independent of pipeline
     * support.  In particular, distributed commands must still fold replies
     * in argument order and leave each participating socket reusable. */
    public function testNonPipelineAtomicUpgradeRegression() {
        $keys = [
            '{non-pipeline-a}atomic-one',
            '{non-pipeline-b}atomic-two',
        ];

        $this->assertEquals(Redis::ATOMIC, $this->redis->getMode());
        $this->redis->del($keys);

        $this->assertTrue($this->redis->mset([
            $keys[0] => 'one',
            $keys[1] => 'two',
        ]));
        $this->assertEquals(['two', 'one'], $this->redis->mget([
            $keys[1], $keys[0]
        ]));
        $this->assertEquals([0, 0], $this->redis->msetnx([
            $keys[0] => 'changed-one',
            $keys[1] => 'changed-two',
        ]));
        $this->assertEquals(2, $this->redis->del($keys));

        /* A Redis error is a normal false return and must not dirty the socket. */
        $this->assertTrue($this->redis->set($keys[0], 'not-a-list'));
        $this->assertFalse($this->redis->lpush($keys[0], 'value'));
        $this->assertTrue($this->redis->set($keys[0], 'after-error'));
        $this->assertEquals('after-error', $this->redis->get($keys[0]));
        $this->assertEquals(Redis::ATOMIC, $this->redis->getMode());
    }

    /* Default RedisCluster::multi() remains the historical distributed
     * transaction implementation.  These commands intentionally span nodes
     * and exercise the shared distributed-command response context. */
    public function testNonPipelineMultiUpgradeRegression() {
        $keys = [
            '{non-pipeline-a}multi-one',
            '{non-pipeline-b}multi-two',
        ];

        $this->redis->del($keys);
        $tx = $this->redis->multi();

        $this->assertEquals(Redis::MULTI, $this->redis->getMode());
        $this->assertTrue($tx === $this->redis);

        $tx->mset([$keys[0] => 'one', $keys[1] => 'two'])
            ->mget([$keys[1], $keys[0]])
            ->msetnx([$keys[0] => 'changed-one', $keys[1] => 'changed-two'])
            ->del($keys)
            ->set($keys[0], 'after')
            ->get($keys[0]);

        $this->assertEquals([
            true,
            ['two', 'one'],
            [0, 0],
            2,
            true,
            'after',
        ], $tx->exec());
        $this->assertEquals(Redis::ATOMIC, $this->redis->getMode());
        $this->assertEquals('after', $this->redis->get($keys[0]));
        $this->assertFalse($this->redis->get($keys[1]));
    }

    public function testNonPipelineMultiErrorAndDiscardUpgradeRegression() {
        $wrongType = '{non-pipeline-a}multi-wrong-type';
        $control = '{non-pipeline-b}multi-control';

        $this->redis->del([$wrongType, $control]);
        $this->assertTrue($this->redis->set($wrongType, 'not-a-list'));

        $ret = $this->redis->multi()
            ->lpush($wrongType, 'value')
            ->set($control, 'committed')
            ->get($control)
            ->exec();

        $this->assertEquals([false, true, 'committed'], $ret);
        $this->assertEquals('committed', $this->redis->get($control));

        $this->redis->multi()
            ->set($wrongType, 'discarded')
            ->set($control, 'discarded');

        $this->assertTrue($this->redis->discard());
        $this->assertEquals(Redis::ATOMIC, $this->redis->getMode());
        $this->assertEquals('not-a-list', $this->redis->get($wrongType));
        $this->assertEquals('committed', $this->redis->get($control));

        /* DISCARD must consume/reset transaction state on every node. */
        $this->assertTrue($this->redis->set($control, 'after-discard'));
        $this->assertEquals('after-discard', $this->redis->get($control));
    }

    public function testNonPipelineDistributedMultiDiscardAndDestruction() {
        [$a, $b] = $this->keysOnDistinctMasters('legacy-dist-cleanup');
        $new = "$a:new";
        $this->redis->mset([$a => 'A', $b => 'B']);
        $this->redis->del($new);

        foreach (['discard', 'destroy'] as $cleanup) {
            $redis = $this->newInstance();
            $redis->multi()->mget([$a, $b])->mset([$a => 'changed', $b => 'changed'])
                ->msetnx([$new => 'queued', "$b:new" => 'queued'])->del([$a, $b]);
            if ($cleanup === 'discard') {
                $this->assertTrue($redis->discard());
                $this->assertEquals(['A', 'B'], $redis->mget([$a, $b]));
                $redis->close();
            }
            unset($redis);
            $this->assertEquals(['A', 'B'], $this->redis->mget([$a, $b]));
            $this->assertFalse($this->redis->get($new));
            $this->assertFalse($this->redis->get("$b:new"));
        }
        $this->redis->del([$a, $b]);
    }

    public function testNonPipelineDistributedMgetLastChunkWatchAbort() {
        [$a, $b] = $this->keysOnDistinctMasters('legacy-dist-watch');
        $other = $this->newInstance();
        try {
            $this->redis->mset([$a => 'A', $b => 'B']);
            $this->redis->watch($b);
            $other->set($b, 'changed');
            $this->assertEquals([false, 'A'],
                $this->redis->multi()->mget([$a, $b])->get($a)->exec());
            $this->assertEquals(Redis::ATOMIC, $this->redis->getMode());
            $this->assertEquals(['A', 'changed'], $this->redis->mget([$a, $b]));
        } finally {
            $other->close();
            $this->redis->unwatch();
            $this->redis->del([$a, $b]);
        }
    }

    public function testPipelineAfterFailedSocketReconnect() {
        $class = $this->getRedisClusterClass();
        foreach ([false, true] as $persistent) {
            foreach (['pipeline', 'multi'] as $entry) {
                [$process, $pipes, $port] = $this->startMalformedReplyServer('failed-reconnect');
                $redis = null;

                try {
                    $redis = new $class(null, ["127.0.0.1:$port"], 1, 1,
                        $persistent, ['pipeline-user', 'secret']);
                    $key = '{failed-reconnect}key';
                    $this->assertTrue($redis->ping($key));
                    /* Observe the fixture's close before attempting reconnect. */
                    $this->assertEquals("disconnected\n", fgets($pipes[1]));

                    $exception = null;
                    try {
                        $redis->ping($key);
                    } catch (RedisClusterException $e) {
                        $exception = $e;
                    }
                    $this->assertTrue($exception instanceof RedisClusterException);

                    /* A failed socket must stay closed until the client recovers. */
                    $pipe = $entry === 'pipeline' ? $redis->pipeline() : $redis->multi(Redis::PIPELINE);
                    $pipe->set($key, 'discarded');
                    $this->assertThrowsMatch(null, function () use ($pipe) {
                        $pipe->exec();
                    }, '/^Unable to send pipeline to node$/');
                    $this->assertEquals(Redis::ATOMIC, $redis->getMode());

                    $this->assertTrue($redis->reconnect());
                    $pipe = $entry === 'pipeline' ? $redis->pipeline() : $redis->multi(Redis::PIPELINE);
                    $pipe->set($key, 'actual')->get($key);
                    $this->assertEquals([true, 'actual'], $pipe->exec());
                    $this->assertEquals(Redis::ATOMIC, $redis->getMode());
                    $this->assertEquals('actual', $redis->get($key));
                } finally {
                    if ($redis) @$redis->close();
                    $this->stopMalformedReplyServer($process, $pipes);
                }
            }
        }
    }

    public function testPipelineSameSlot() {
        $key1 = '{pipe}one';
        $key2 = '{pipe}two';

        $this->redis->del([$key1, $key2]);

        $ret = $this->redis->pipeline()
            ->set($key1, '1')
            ->set($key2, '2')
            ->mget([$key1, $key2])
            ->exec();

        $this->assertEquals([true, true, ['1', '2']], $ret);
    }

    public function testPipelineMultiExec() {
        $first = '{pipe-inherited-a}key';
        $second = '{pipe-inherited-b}key';

        $this->redis->del([$first, $second]);
        $this->assertEquals(
            [[]],
            $this->redis->pipeline()->multi()->exec()->exec()
        );

        $ret = $this->redis->pipeline()
            ->get($first)
            ->multi()->set($first, 42)->incr($first)->exec()
            ->get($first)
            ->multi()->set($second, 'value')->get($second)->exec()
            ->get($second)
            ->exec();

        $this->assertEquals(
            [false, [true, 43], '43', [true, 'value'], 'value'],
            $ret
        );
    }

    public function testPipelineDifferentSlots() {
        $key1 = '{pipeA}key1';
        $key2 = '{pipeB}key2';

        $this->redis->del([$key1, $key2]);

        $ret = $this->redis->pipeline()
            ->set($key1, '1')
            ->set($key2, '2')
            ->get($key2)
            ->get($key1)
            ->exec();

        $this->assertEquals([true, true, '2', '1'], $ret);
        $this->assertEquals(Redis::ATOMIC, $this->redis->getMode());
    }

    public function testPipelineInterleavedNodeResponseOrder() {
        $pipe = $this->redis->pipeline();
        $expected = [];

        for ($i = 0; $i < 12; $i++) {
            $tag = $i % 2 === 0 ? 'pipeA' : 'pipeB';
            $key = "{{$tag}}order-{$i}";
            $value = "value-{$i}";

            $pipe->set($key, $value)->get($key);
            $expected[] = true;
            $expected[] = $value;
        }

        $this->assertEquals($expected, $pipe->exec());
    }

    public function testPipelineTransferredBytes() {
        $values = [
            '{pipe-bytes-a}key' => 'one',
            '{pipe-bytes-b}key' => 'two',
        ];

        $this->redis->mset($values);
        $this->redis->clearTransferredBytes();

        $pipe = $this->redis->pipeline();
        foreach ($values as $key => $_) {
            $pipe->get($key);
        }

        /* Queueing is entirely client-side. */
        $this->assertEquals([0, 0], $this->redis->getTransferredBytes());
        $this->assertEquals(array_values($values), $pipe->exec());

        $expectedTx = $expectedRx = 0;
        foreach ($values as $key => $value) {
            $expectedTx += strlen(
                "*2\r\n$3\r\nGET\r\n$" . strlen($key) . "\r\n$key\r\n"
            );
            $expectedRx += strlen(
                '$' . strlen($value) . "\r\n$value\r\n"
            );
        }

        [$tx, $rx] = $this->redis->getTransferredBytes();
        $this->assertEquals($expectedTx, $tx);
        $this->assertEquals($expectedRx, $rx);
    }

    public function testPipelineStructuredAndKeylessReplies() {
        [$hash, $zset, $stream] = $this->keysOnDistinctMasters('pipe-replies', 3);

        $this->redis->del([$hash, $zset, $stream]);

        $ret = $this->redis->pipeline()
            ->hset($hash, 'field', 'value')
            ->hgetall($hash)
            ->zadd($zset, 1.5, 'member')
            ->zrange($zset, 0, -1, true)
            ->xadd($stream, '1-0', ['field' => 'value'])
            ->xrange($stream, '-', '+')
            ->eval('return {1, "ok"}')
            ->command('COUNT')
            ->exec();

        $this->assertEquals(1, $ret[0]);
        $this->assertEquals(['field' => 'value'], $ret[1]);
        $this->assertEquals(1, $ret[2]);
        $this->assertEquals(['member' => 1.5], $ret[3]);
        $this->assertEquals('1-0', $ret[4]);
        $this->assertEquals(['1-0' => ['field' => 'value']], $ret[5]);
        $this->assertEquals([1, 'ok'], $ret[6]);
        $this->assertIsInt($ret[7]);

        /* Every variable-length reply must be fully consumed. */
        foreach ([$hash, $zset, $stream] as $key) {
            $this->assertTrue($this->redis->set($key, 'after'));
            $this->assertEquals('after', $this->redis->get($key));
        }
    }

    public function testPipelineBlockingCommandWithReadyData() {
        $list = '{pipe-blocking-a}list';
        $control = '{pipe-blocking-b}control';

        $this->redis->del([$list, $control]);
        $this->assertEquals(1, $this->redis->rpush($list, 'ready'));

        $ret = $this->redis->pipeline()
            ->blpop([$list], .5)
            ->set($control, 'ok')
            ->get($control)
            ->exec();

        $this->assertEquals([[$list, 'ready'], true, 'ok'], $ret);
        $this->assertEquals('ok', $this->redis->get($control));
    }

    public function testRejectedPipelineCommandFamiliesLeaveQueueClean() {
        $key = '{pipe-rejected}key';
        $commands = [
            'raw' => function () use ($key) {
                return $this->redis->cluster($key, 'KEYSLOT', $key);
            },
            'script' => function () use ($key) {
                return $this->redis->script($key, 'EXISTS', str_repeat('0', 40));
            },
            'scan' => function () use ($key) {
                $iterator = NULL;
                return $this->redis->scan($iterator, $key);
            },
            'key-scan' => function () use ($key) {
                $iterator = NULL;
                return $this->redis->hscan($key, $iterator);
            },
        ];

        foreach ($commands as $name => $command) {
            $exception = NULL;
            $result = NULL;
            $pipe = $this->redis->pipeline();

            try {
                $result = @$command();
            } catch (RedisClusterException $e) {
                $exception = $e;
            }

            $this->assertTrue(
                $result === false || $exception instanceof RedisClusterException
            );
            $this->assertEquals(Redis::PIPELINE, $this->redis->getMode());
            $this->assertEquals(
                [true, $name],
                $pipe->set($key, $name)->get($key)->exec()
            );
            $this->assertEquals(Redis::ATOMIC, $this->redis->getMode());
        }
    }

    public function testPipelineCrossSlotMgetPreservesResultOrder() {
        $keys = [
            '{pipeA}mget-first',
            '{pipeB}mget-middle',
            '{pipeA}mget-last',
        ];

        $this->redis->mset([
            $keys[0] => 'first',
            $keys[1] => 'middle',
            $keys[2] => 'last',
        ]);

        $ret = $this->redis->pipeline()
            ->mget($keys)
            ->get($keys[1])
            ->exec();

        $this->assertEquals([['first', 'middle', 'last'], 'middle'], $ret);
    }

    public function testPipelineEmptyExec() {
        $ret = $this->redis->pipeline()->exec();
        $this->assertEquals([], $ret);
    }

    public function testPipelineDiscard() {
        $key = '{pipe}discard';
        $this->redis->del($key);

        $this->redis->pipeline()->set($key, 'value');
        $this->assertTrue($this->redis->discard());
        $this->assertFalse($this->redis->get($key));
    }

    public function testPipelineDiscardDistributedContexts() {
        $keys = ['{pipeA}discard-one', '{pipeB}discard-two'];

        $this->redis->del($keys);
        $this->redis->pipeline()
            ->mget($keys)
            ->mset([$keys[0] => 'one', $keys[1] => 'two']);

        $this->assertTrue($this->redis->discard());
        $this->assertEquals([false, false], $this->redis->mget($keys));
    }

    public function testPipelineDiscardInsideMultiDiscardsOuterPipeline() {
        $outer = '{pipeA}discard-outer';
        $transaction = '{pipeB}discard-transaction';

        $this->redis->del([$outer, $transaction]);

        $pipe = $this->redis->pipeline()->set($outer, 'outer')->multi();
        $pipe->set($transaction, 'transaction');

        $this->assertTrue($pipe->discard());
        $this->assertEquals(Redis::ATOMIC, $this->redis->getMode());
        $this->assertEquals(
            [false, false],
            $this->redis->mget([$outer, $transaction])
        );
    }

    public function testPipelineObjectDestructionWithDistributedContexts() {
        $redis = $this->getNewInstance();
        $redis->pipeline()
            ->mget(['{pipeA}destruct-one', '{pipeB}destruct-two'])
            ->mset([
                '{pipeA}destruct-one' => 'one',
                '{pipeB}destruct-two' => 'two',
            ]);

        unset($redis);
        gc_collect_cycles();

        /* Destruction must not affect a different live cluster context. */
        $this->assertTrue($this->redis->set('{pipe}destruct-control', 'ok'));
    }

    public function testPipelineObjectDestructionWithOpenMultiState() {
        $key = '{pipe-multi-destruct}key';
        $this->redis->del($key);

        $deferred = $this->getNewInstance();
        $deferred->pipeline()->multi()->eval('return 1');
        unset($deferred);

        $bound = $this->getNewInstance();
        $bound->pipeline()->multi()->set($key, 'must-not-run');
        unset($bound);
        gc_collect_cycles();

        $this->assertFalse($this->redis->get($key));
        $this->assertTrue($this->redis->set($key, 'clean'));
        $this->assertEquals('clean', $this->redis->get($key));
    }

    public function testInvalidPipelineCommandsPreserveQueuedState() {
        $key = '{pipe-invalid-command}key';
        $invalid = [
            ['mget', [[]]],
            ['mset', [[]]],
            ['msetnx', [[]]],
            ['del', [[]]],
            ['unlink', [[]]],
        ];

        $this->redis->del($key);
        $pipe = $this->redis->pipeline()->set($key, 'outer');
        foreach ($invalid as [$method, $args]) {
            $this->assertFalse(@$pipe->$method(...$args));
            $this->assertEquals(Redis::PIPELINE, $pipe->getMode());
        }
        $this->assertEquals([true, 'outer'], $pipe->get($key)->exec());

        $pipe = $this->redis->pipeline()->multi();
        $this->assertFalse(@$pipe->mget([]));
        $pipe->set($key, 'transaction')->get($key)->exec();
        $this->assertEquals([[true, 'transaction']], $pipe->exec());
    }

    public function testPipelineSameSlotMultiKeyOps() {
        $key1 = '{pipeM}one';
        $key2 = '{pipeM}two';

        $this->redis->del([$key1, $key2]);

        $ret = $this->redis->pipeline()
            ->mset([$key1 => '1', $key2 => '2'])
            ->msetnx([$key1 => '3', $key2 => '4'])
            ->del([$key1, $key2])
            ->exec();

        $this->assertEquals([true, [0, 0], 2], $ret);
    }

    public function testPipelineMissingKey() {
        $key = '{pipe}missing';
        $this->redis->del($key);

        $ret = $this->redis->pipeline()
            ->get($key)
            ->exec();

        $this->assertTrue(is_array($ret) && array_key_exists(0, $ret));
        $this->assertFalse($ret[0]);
    }

    public function testPipelineWithPrefix() {
        $key = '{pipe}prefix';
        $prefixA = 'pipeline-a:';
        $prefixB = 'pipeline-b:';

        try {
            $this->redis->setOption(Redis::OPT_PREFIX, '');
            $this->redis->del([$prefixA . $key, $prefixB . $key]);

            $this->redis->setOption(Redis::OPT_PREFIX, $prefixA);
            $pipe = $this->redis->pipeline()->set($key, 'a');

            /* Prefixing is command construction state, so changing it while
             * queueing affects only commands constructed afterward. */
            $this->redis->setOption(Redis::OPT_PREFIX, $prefixB);
            $ret = $pipe->set($key, 'b')->get($key)->exec();
            $this->assertEquals([true, true, 'b'], $ret);

            $this->redis->setOption(Redis::OPT_PREFIX, '');
            $this->assertEquals(
                ['a', 'b'],
                $this->redis->mget([$prefixA . $key, $prefixB . $key])
            );
        } finally {
            $this->redis->setOption(Redis::OPT_PREFIX, '');
            $this->redis->del([$prefixA . $key, $prefixB . $key]);
        }
    }

    public function testPipelineUsesSerializerSelectedAtExec() {
        $key = '{pipe}serializer-options';
        $value = ['answer' => 42];
        $serializer = $this->redis->getOption(Redis::OPT_SERIALIZER);

        try {
            $this->redis->setOption(Redis::OPT_SERIALIZER, Redis::SERIALIZER_PHP);
            $this->redis->set($key, $value);

            $pipe = $this->redis->pipeline()->get($key);
            $this->redis->setOption(Redis::OPT_SERIALIZER, Redis::SERIALIZER_NONE);
            $pipe->get($key);

            /* Match Redis: Pipeline replies use the serializer active at exec. */
            $serialized = serialize($value);
            $this->assertEquals([$serialized, $serialized], $pipe->exec());
        } finally {
            $this->redis->setOption(Redis::OPT_SERIALIZER, $serializer);
            $this->redis->del($key);
        }
    }

    public function testPipelineUsesCompressionSelectedAtExec() {
        $compressors = array_values(array_filter(
            $this->getCompressors(),
            function ($compressor) {
                return $compressor !== Redis::COMPRESSION_NONE;
            }
        ));

        if (!$compressors) {
            $this->markTestSkipped();
        }

        $key = '{pipe}compression-options';
        $value = str_repeat('pipeline-compression-', 32);
        $serializer = $this->redis->getOption(Redis::OPT_SERIALIZER);
        $compression = $this->redis->getOption(Redis::OPT_COMPRESSION);

        try {
            $this->redis->setOption(Redis::OPT_SERIALIZER, Redis::SERIALIZER_NONE);
            $this->redis->setOption(Redis::OPT_COMPRESSION, $compressors[0]);
            $encoded = $this->redis->_compress($value);
            $this->assertTrue($this->redis->set($key, $value));

            $pipe = $this->redis->pipeline()->get($key);
            $this->redis->setOption(
                Redis::OPT_COMPRESSION,
                Redis::COMPRESSION_NONE
            );

            /* Like standalone Redis, pipeline replies use the option state at
             * exec time, not the state when the read was queued. */
            $this->assertEquals([$encoded], $pipe->exec());
        } finally {
            $this->redis->setOption(Redis::OPT_COMPRESSION, $compression);
            $this->redis->setOption(Redis::OPT_SERIALIZER, $serializer);
            $this->redis->del($key);
        }
    }

    public function testPipelineUsesPackingOptionsSelectedWhenQueued() {
        $keys = [
            '{pipe-packing-options}serialized',
            '{pipe-packing-options}number',
        ];
        $serializer = $this->redis->getOption(Redis::OPT_SERIALIZER);
        $compression = $this->redis->getOption(Redis::OPT_COMPRESSION);
        $ignoreNumbers = $this->redis->getOption(
            Redis::OPT_PACK_IGNORE_NUMBERS
        );
        $compressors = $this->getCompressors();

        try {
            $this->redis->setOption(
                Redis::OPT_SERIALIZER, Redis::SERIALIZER_PHP
            );
            $this->redis->setOption(
                Redis::OPT_COMPRESSION, end($compressors)
            );
            $this->redis->setOption(Redis::OPT_PACK_IGNORE_NUMBERS, false);

            $packed = $this->redis->_pack(['answer' => 42]);
            $pipe = $this->redis->pipeline()->set($keys[0], ['answer' => 42]);

            /* Packing options are applied while each command is built. */
            $this->redis->setOption(Redis::OPT_PACK_IGNORE_NUMBERS, true);
            $pipe->set($keys[1], 42);
            $this->redis->setOption(Redis::OPT_PACK_IGNORE_NUMBERS, false);

            $this->assertEquals([true, true], $pipe->exec());
            $this->redis->setOption(Redis::OPT_PACK_IGNORE_NUMBERS, true);
            $this->assertEquals(
                [['answer' => 42], 42],
                [
                    $this->redis->get($keys[0]),
                    $this->redis->get($keys[1]),
                ]
            );
            /* Decoding alone cannot distinguish '42' from a serialized integer. */
            $this->redis->setOption(Redis::OPT_SERIALIZER, Redis::SERIALIZER_NONE);
            $this->redis->setOption(Redis::OPT_COMPRESSION, Redis::COMPRESSION_NONE);
            $this->assertEquals($packed, $this->redis->get($keys[0]));
            $this->assertEquals('42', $this->redis->get($keys[1]));
        } finally {
            $this->redis->setOption(
                Redis::OPT_PACK_IGNORE_NUMBERS, $ignoreNumbers
            );
            $this->redis->setOption(Redis::OPT_COMPRESSION, $compression);
            $this->redis->setOption(Redis::OPT_SERIALIZER, $serializer);
            $this->redis->del($keys);
        }
    }

    public function testPipelineUsesReplyOptionsSelectedAtExec() {
        $key = '{pipe-reply-options}key';
        $blockingKey = '{pipe-reply-options}empty-list';
        $replyLiteral = $this->redis->getOption(Redis::OPT_REPLY_LITERAL);
        $nullMbulk = $this->redis->getOption(Redis::OPT_NULL_MULTIBULK_AS_NULL);

        try {
            $this->redis->setOption(Redis::OPT_REPLY_LITERAL, false);
            $pipe = $this->redis->pipeline()->eval(
                "return redis.call('set', KEYS[1], 'value')", [$key], 1
            );
            $this->redis->setOption(Redis::OPT_REPLY_LITERAL, true);
            $this->assertEquals(['OK'], $pipe->exec());

            $this->redis->del($blockingKey);
            foreach ([false => [], true => NULL] as $option => $expected) {
                $this->redis->setOption(
                    Redis::OPT_NULL_MULTIBULK_AS_NULL, !$option
                );
                $pipe = $this->redis->pipeline()->blpop([$blockingKey], .01);
                $this->redis->setOption(Redis::OPT_NULL_MULTIBULK_AS_NULL, $option);
                $this->assertEquals([$expected], $pipe->exec());
            }
        } finally {
            $this->redis->setOption(Redis::OPT_REPLY_LITERAL, $replyLiteral);
            $this->redis->setOption(
                Redis::OPT_NULL_MULTIBULK_AS_NULL, $nullMbulk
            );
            $this->redis->del([$key, $blockingKey]);
        }
    }

    public function testPipelineTransportOptionsDoNotDiscardQueuedState() {
        $key = '{pipe-transport-options}key';
        $options = [
            Redis::OPT_READ_TIMEOUT => .5,
            Redis::OPT_MAX_RETRIES => 2,
            Redis::OPT_BACKOFF_ALGORITHM => Redis::BACKOFF_ALGORITHM_CONSTANT,
            Redis::OPT_BACKOFF_BASE => 1,
            Redis::OPT_BACKOFF_CAP => 2,
        ];
        $original = [];

        try {
            $pipe = $this->redis->pipeline()->set($key, 'queued');
            foreach ($options as $option => $value) {
                $original[$option] = $this->redis->getOption($option);
                $this->assertTrue($this->redis->setOption($option, $value));
                $this->assertEquals($value, $this->redis->getOption($option));
                $this->assertEquals(Redis::PIPELINE, $this->redis->getMode());
            }

            $this->assertEquals([true, 'queued'], $pipe->get($key)->exec());
            $this->assertEquals(Redis::ATOMIC, $this->redis->getMode());
        } finally {
            foreach ($original as $option => $value) {
                $this->redis->setOption($option, $value);
            }
            if ($this->redis->getMode() === Redis::PIPELINE) {
                $this->redis->discard();
            }
            $this->redis->del($key);
        }
    }

    public function testPipelineControlOptionsDoNotDiscardQueuedState() {
        $key = '{pipe-control-options}key';
        $scan = $this->redis->getOption(Redis::OPT_SCAN);
        $keepalive = $this->redis->getOption(Redis::OPT_TCP_KEEPALIVE);

        try {
            $pipe = $this->redis->pipeline()->set($key, 'queued');

            $this->assertTrue($this->redis->setOption(
                Redis::OPT_SCAN, Redis::SCAN_RETRY
            ));
            $this->assertEquals(
                Redis::SCAN_RETRY,
                $this->redis->getOption(Redis::OPT_SCAN)
            );
            $this->assertTrue($this->redis->setOption(
                Redis::OPT_TCP_KEEPALIVE, !$keepalive
            ));
            $this->assertFalse(@$this->redis->setOption(-1, true));
            $this->assertEquals(Redis::PIPELINE, $this->redis->getMode());

            $this->assertEquals([true, 'queued'], $pipe->get($key)->exec());
            $this->assertEquals(Redis::ATOMIC, $this->redis->getMode());
        } finally {
            $this->redis->setOption(
                Redis::OPT_SCAN, Redis::SCAN_NORETRY
            );
            $this->redis->setOption(
                Redis::OPT_SCAN, Redis::SCAN_NOPREFIX
            );
            if ($scan & Redis::SCAN_RETRY) {
                $this->redis->setOption(
                    Redis::OPT_SCAN, Redis::SCAN_RETRY
                );
            }
            if ($scan & Redis::SCAN_PREFIX) {
                $this->redis->setOption(
                    Redis::OPT_SCAN, Redis::SCAN_PREFIX
                );
            }
            $this->redis->setOption(Redis::OPT_TCP_KEEPALIVE, $keepalive);
            if ($this->redis->getMode() === Redis::PIPELINE) {
                $this->redis->discard();
            }
            $this->redis->del($key);
        }
    }

    public function testPipelineUsesMastersForEveryFailoverMode() {
        $keys = $this->keysOnDistinctMasters('pipe-failover');
        $failover = $this->redis->getOption(RedisCluster::OPT_SLAVE_FAILOVER);
        $modes = [
            RedisCluster::FAILOVER_NONE,
            RedisCluster::FAILOVER_ERROR,
            RedisCluster::FAILOVER_DISTRIBUTE,
            RedisCluster::FAILOVER_DISTRIBUTE_SLAVES,
        ];
        $masterGetCalls = function () {
            $calls = 0;
            foreach ($this->redis->_masters() as $master) {
                $stats = $this->redis->info($master, 'COMMANDSTATS');
                $entry = $stats['cmdstat_get'] ?? '';
                if (preg_match('/calls=(\d+)/', $entry, $matches)) {
                    $calls += (int)$matches[1];
                }
            }
            return $calls;
        };

        try {
            foreach ($modes as $mode) {
                $this->assertTrue($this->redis->setOption(
                    RedisCluster::OPT_SLAVE_FAILOVER, $mode
                ));
                $this->assertEquals(
                    $mode,
                    $this->redis->getOption(RedisCluster::OPT_SLAVE_FAILOVER)
                );

                $value = "mode-$mode";
                $before = $masterGetCalls();
                $result = $this->redis->pipeline()
                    ->set($keys[0], $value)
                    ->get($keys[0])
                    ->set($keys[1], $value)
                    ->get($keys[1])
                    ->exec();
                $this->assertEquals([true, $value, true, $value], $result);
                /* Count reads on masters instead of relying on replica lag. */
                $this->assertEquals($before + 2, $masterGetCalls());
            }
        } finally {
            $this->redis->setOption(
                RedisCluster::OPT_SLAVE_FAILOVER, $failover
            );
            $this->redis->del($keys);
        }
    }

    public function testPipelineViaMulti() {
        $key1 = '{pipeA}multi1';
        $key2 = '{pipeB}multi2';

        $this->redis->del([$key1, $key2]);

        $m = $this->redis->multi(Redis::PIPELINE);
        $m->set($key1, 'a');
        $m->set($key2, 'b');
        $m->get($key1);
        $ret = $m->exec();

        $this->assertEquals([true, true, 'a'], $ret);
    }

    public function testPipelineActivationMethodsAreEquivalent() {
        $key1 = '{pipeA}equivalent-one';
        $key2 = '{pipeB}equivalent-two';

        $run = function ($pipe) use ($key1, $key2) {
            return $pipe
                ->set($key1, 1)
                ->incr($key1)
                ->set($key2, 'two')
                ->mget([$key1, $key2])
                ->exec();
        };

        $this->redis->del([$key1, $key2]);
        $pipeline = $run($this->redis->pipeline());

        $this->redis->del([$key1, $key2]);
        $multiPipeline = $run($this->redis->multi(Redis::PIPELINE));

        $this->assertEquals([true, 2, true, ['2', 'two']], $pipeline);
        $this->assertEquals($pipeline, $multiPipeline);
    }

    public function testDoublePipeNoOp() {
        $key = '{pipe}activation-aliases';
        $this->redis->del($key);

        $pipe = $this->redis->pipeline()->set($key, 'one');
        $pipe->multi(Redis::PIPELINE)->get($key);
        $pipe->pipeline()->set($key, 'two')->get($key);

        $this->assertEquals([true, 'one', true, 'two'], $pipe->exec());
    }

    public function testPipelineMultiSameSlot() {
        $key1 = '{pipe-tx}one';
        $key2 = '{pipe-tx}two';

        $this->redis->del([$key1, $key2]);

        $this->redis->clearTransferredBytes();
        $pipe = $this->redis->pipeline();
        $inner = $pipe->multi()
            ->set($key1, 'one')
            ->set($key2, 'two')
            ->mget([$key1, $key2])
            ->exec();

        $this->assertTrue($inner === $pipe);
        if (PHP_VERSION_ID >= 80000) {
            $type = (string)(new ReflectionMethod(RedisCluster::class, 'exec'))->getReturnType();
            $this->assertStringContains(RedisCluster::class, $type);
        }
        $this->assertEquals([0, 0], $this->redis->getTransferredBytes());
        $ret = $pipe->exec();
        $this->assertEquals([[true, true, ['one', 'two']]], $ret);
    }

    public function testPipelineRejectsDuplicateMultiWithoutCorruptingBlock() {
        $key = '{pipe-duplicate-multi}key';

        $this->redis->del($key);
        $pipe = $this->redis->pipeline()->multi()->set($key, 'value');

        /* Preserve RedisCluster's duplicate-MULTI rejection, unlike standalone. */
        $this->assertFalse(@$pipe->multi());
        $this->assertEquals(Redis::PIPELINE, $pipe->getMode());

        $pipe->get($key)->exec();
        $this->assertEquals([[true, 'value']], $pipe->exec());
        $this->assertEquals('value', $this->redis->get($key));
        $this->assertEquals(Redis::ATOMIC, $this->redis->getMode());
    }

    public function testPipelineMultiWithOuterCommands() {
        $outer = '{pipe-outer}key';
        $txkey = '{pipe-tx}key';

        $this->redis->del([$outer, $txkey]);

        $ret = $this->redis->pipeline()
            ->set($outer, 'outer')
            ->multi()
                ->set($txkey, 'transaction')
                ->get($txkey)
                ->exec()
            ->get($outer)
            ->exec();

        $this->assertEquals(
            [true, [true, 'transaction'], 'outer'],
            $ret
        );
    }

    public function testPipelineMultiReplyFramingOnSameSocket() {
        $key = '{pipe-frame}key';
        $this->redis->del($key);

        $ret = $this->redis->pipeline()
            ->set($key, 0)
            ->get($key)
            ->multi()
                ->incr($key)
                ->get($key)
                ->exec()
            ->get($key)
            ->multi()
                ->incr($key)
                ->get($key)
                ->exec()
            ->get($key)
            ->exec();

        $this->assertEquals(
            [true, '0', [1, '1'], '1', [2, '2'], '2'],
            $ret
        );
    }

    public function testPipelineMultipleMultiBlocksAcrossSlots() {
        $key1 = '{pipeA}first-tx';
        $key2 = '{pipeB}second-tx';

        $this->redis->del([$key1, $key2]);

        $pipe = $this->redis->pipeline();
        $pipe->multi()->set($key1, 'one')->get($key1)->exec();
        $pipe->multi()->set($key2, 'two')->get($key2)->exec();

        $this->assertEquals(
            [[true, 'one'], [true, 'two']],
            $pipe->exec()
        );
    }

    public function testPipelineMultiKeylessCommandRouting() {
        $first = '{pipe-keyless-a}key';
        $second = '{pipe-keyless-b}key';
        $script = 'return 99';
        $sha = sha1($script);

        foreach ($this->redis->_masters() as $master) {
            $this->assertEquals(
                $sha,
                $this->redis->script($master, 'load', $script)
            );
        }

        $this->redis->del([$first, $second]);
        $pipe = $this->redis->pipeline();

        /* Leading keyless commands defer the block's socket selection until
         * the first key-derived command is seen. */
        $pipe->multi()
            ->eval('return 1')
            ->evalsha($sha)
            ->command('COUNT')
            ->set($first, 'one')
            ->get($first)
            ->exec();

        /* Once a keyed command binds the block, keyless commands inherit its
         * socket instead of selecting a new random slot. */
        $pipe->multi()
            ->set($second, 'two')
            ->eval('return 2')
            ->command('COUNT')
            ->get($second)
            ->exec();

        /* A wholly keyless block selects one socket for all its commands. */
        $pipe->multi()
            ->eval('return 3')
            ->evalsha($sha)
            ->command('COUNT')
            ->exec();

        $ret = $pipe->exec();

        $this->assertEquals(3, count($ret));
        $this->assertEquals([1, 99], array_slice($ret[0], 0, 2));
        $this->assertIsInt($ret[0][2]);
        $this->assertEquals([true, 'one'], array_slice($ret[0], 3));
        $this->assertEquals(true, $ret[1][0]);
        $this->assertEquals(2, $ret[1][1]);
        $this->assertIsInt($ret[1][2]);
        $this->assertEquals('two', $ret[1][3]);
        $this->assertEquals([3, 99], array_slice($ret[2], 0, 2));
        $this->assertIsInt($ret[2][2]);
        $this->assertEquals(Redis::ATOMIC, $this->redis->getMode());
        $this->assertEquals(['one', 'two'], $this->redis->mget([$first, $second]));
    }

    public function testPipelineDeferredKeylessBlockCleanup() {
        $key = '{pipe-keyless-cleanup}key';

        $pipe = $this->redis->pipeline()->multi()->eval('return 1');
        $this->assertTrue($pipe->discard());
        $this->assertEquals(Redis::ATOMIC, $pipe->getMode());
        $this->assertFalse(@$pipe->exec());

        $pipe->pipeline()->multi()->eval('return 2');
        $this->assertTrue($pipe->close());
        $this->assertEquals(Redis::ATOMIC, $pipe->getMode());
        $this->assertFalse(@$pipe->exec());
        $this->assertTrue($pipe->set($key, 'clean'));
        $this->assertEquals('clean', $pipe->get($key));
    }

    public function testPipelineMultiEmpty() {
        $ret = $this->redis->pipeline()->multi()->exec()->exec();
        $this->assertEquals([[]], $ret);
    }

    public function testPipelineEmptyMultiPreservesOuterResponseOrder() {
        [$first, $second] = $this->keysOnDistinctMasters(
            'pipe-empty-multi-order'
        );

        $this->redis->del([$first, $second]);
        $ret = $this->redis->pipeline()
            ->set($first, 'first')
            ->multi()->exec()
            ->get($first)
            ->multi()->exec()
            ->set($second, 'second')
            ->get($second)
            ->exec();

        $this->assertEquals(
            [true, [], 'first', [], true, 'second'],
            $ret
        );
    }

    public function testPipelineMultiDifferentSlotsThrows() {
        $key1 = '{pipeA}tx-one';
        $key2 = '{pipeB}tx-two';
        $outer = '{pipeC}tx-outer';
        $threw = false;

        $this->redis->del([$key1, $key2, $outer]);

        try {
            $this->redis->pipeline()
                ->set($outer, 'outer')
                ->multi()
                    ->eval('return 1')
                    ->set($key1, 'one')
                    ->set($key2, 'two');
        } catch (RedisClusterException $ex) {
            $threw = true;
            $this->assertStringContains('same hash slot', $ex->getMessage());
        }

        $this->assertTrue($threw);
        $this->assertEquals(Redis::ATOMIC, $this->redis->getMode());
        $this->assertEquals(
            [false, false, false],
            $this->redis->mget([$key1, $key2, $outer])
        );
    }

    public function testPipelineMultiRejectsCrossSlotDistributedCommands() {
        /* A/B/A makes the helper prepare another key before B is rejected. */
        $keys = ['{pipeA}tx-dist-one', '{pipeB}tx-dist-two', '{pipeA}tx-dist-three'];
        $values = array_fill_keys($keys, ['value' => str_repeat('v', 512)]);
        $commands = [
            ['mget', [$keys]],
            ['mset', [$values]],
            ['msetnx', [$values]],
            ['del', [$keys]],
            ['unlink', [$keys]],
        ];

        $prefix = $this->redis->getOption(Redis::OPT_PREFIX);
        $serializer = $this->redis->getOption(Redis::OPT_SERIALIZER);
        try {
            $this->redis->setOption(Redis::OPT_PREFIX, str_repeat('p', 2048));
            $this->redis->setOption(Redis::OPT_SERIALIZER, Redis::SERIALIZER_PHP);
            $this->redis->del($keys);

            foreach ($commands as [$method, $args]) {
                for ($i = 0; $i <= 50; $i++) {
                    $this->assertThrowsMatch($args, function ($args) use ($method) {
                        $pipe = $this->redis->pipeline()->multi();
                        $pipe->$method(...$args);
                    }, '/same hash slot/');
                    $this->assertEquals(Redis::ATOMIC, $this->redis->getMode());

                    /* Warm up exception handling before measuring repeated aborts. */
                    if ($i === 0) $before = memory_get_usage();
                }
                if (getenv('USE_ZEND_ALLOC') !== '0') {
                    $this->assertLTE(8192, memory_get_usage() - $before);
                }
                $this->assertEquals([false, false, false], $this->redis->mget($keys));
            }
        } finally {
            if ($this->redis->getMode() !== Redis::ATOMIC) $this->redis->discard();
            $this->redis->del($keys);
            $this->redis->setOption(Redis::OPT_PREFIX, $prefix);
            $this->redis->setOption(Redis::OPT_SERIALIZER, $serializer);
        }
    }

    public function testPipelineViaMultiEmpty() {
        $ret = $this->redis->multi(Redis::PIPELINE)->exec();
        $this->assertEquals([], $ret);
    }

    public function testPipelineMgetDifferentSlots() {
        $keys = ['{pipeA}one', '{pipeB}two'];

        $this->redis->mset([$keys[0] => 'one', $keys[1] => 'two']);
        $ret = $this->redis->pipeline()->mget($keys)->exec();

        $this->assertEquals([['one', 'two']], $ret);
    }

    public function testPipelineDirectedCommandThrows() {
        $key = '{pipe-directed-reject}key';
        $threw = false;
        $pipe = $this->redis->pipeline()->set($key, 'queued');

        try {
            $pipe->ping('{pipe}directed');
        } catch (RedisClusterException $ex) {
            $threw = true;
        } catch (Exception $ex) {
            $this->assert("Unexpected exception: {$ex}");
            return;
        }

        $this->assertTrue($threw);
        $this->assertEquals(Redis::PIPELINE, $pipe->getMode());
        $this->assertEquals([true, 'queued'], $pipe->get($key)->exec());
    }

    public function testPipelineCrossSlotMset() {
        $values = ['{pipeA}one' => '1', '{pipeB}two' => '2'];

        $this->redis->del(array_keys($values));
        $ret = $this->redis->pipeline()->mset($values)->exec();

        $this->assertEquals([true], $ret);
        $this->assertEquals(['1', '2'], $this->redis->mget(array_keys($values)));
    }

    public function testPipelineCrossSlotMsetnx() {
        $keys = ['{pipeA}nx-one', '{pipeB}nx-two'];
        $values = [$keys[0] => '1', $keys[1] => '2'];

        $this->redis->del(array_keys($values));
        $ret = $this->redis->pipeline()->msetnx($values)->exec();

        $this->assertEquals([[1, 1]], $ret);
        $this->assertEquals(['1', '2'], $this->redis->mget(array_keys($values)));

        /* Cross-slot MSETNX is intentionally per-node and non-atomic. */
        $this->redis->set($keys[0], 'existing');
        $this->redis->del($keys[1]);
        $ret = $this->redis->pipeline()
            ->msetnx([$keys[0] => 'ignored', $keys[1] => 'inserted'])
            ->exec();

        $this->assertEquals([[0, 1]], $ret);
        $this->assertEquals(
            ['existing', 'inserted'],
            $this->redis->mget($keys)
        );
    }

    public function testPipelineCrossSlotDelUnlink() {
        $keys = ['{pipeA}del-one', '{pipeB}del-two'];

        $this->redis->mset([$keys[0] => '1', $keys[1] => '2']);
        $ret = $this->redis->pipeline()->del($keys)->exec();
        $this->assertEquals([2], $ret);

        $this->redis->mset([$keys[0] => '1', $keys[1] => '2']);
        $ret = $this->redis->pipeline()->unlink($keys)->exec();
        $this->assertEquals([2], $ret);
    }

    public function testPipelineKeysThrows() {
        $key = '{pipe-keys-reject}key';
        $threw = false;
        $pipe = $this->redis->pipeline()->set($key, 'queued');

        try {
            $pipe->keys('*');
        } catch (RedisClusterException $ex) {
            $threw = true;
        } catch (Exception $ex) {
            $this->assert("Unexpected exception: {$ex}");
            return;
        }

        $this->assertTrue($threw);
        $this->assertEquals(Redis::PIPELINE, $pipe->getMode());
        $this->assertEquals([true, 'queued'], $pipe->get($key)->exec());
    }

    public function testPipelineWatchUnwatchThrows() {
        $commands = [
            'watch' => function () {
                return $this->redis->watch('{pipe}watch');
            },
            'unwatch' => function () {
                return $this->redis->unwatch();
            },
        ];

        foreach ($commands as $name => $command) {
            $key = "{pipe-$name-reject}key";
            $exception = NULL;
            $pipe = $this->redis->pipeline()->set($key, $name);

            try {
                $command();
            } catch (RedisClusterException $ex) {
                $exception = $ex;
            }

            $this->assertTrue($exception instanceof RedisClusterException);
            $this->assertEquals(Redis::PIPELINE, $pipe->getMode());
            $this->assertEquals([true, $name], $pipe->get($key)->exec());
        }
    }

    public function testPipelineSubscribeCommandsThrow() {
        $cb = function () {};
        $commands = [
            'subscribe' => function () use ($cb) {
                return $this->redis->subscribe(['chan'], $cb);
            },
            'psubscribe' => function () use ($cb) {
                return $this->redis->psubscribe(['chan*'], $cb);
            },
            'unsubscribe' => function () {
                return $this->redis->unsubscribe(['chan']);
            },
            'punsubscribe' => function () {
                return $this->redis->punsubscribe('chan*');
            },
        ];

        foreach ($commands as $name => $command) {
            $key = "{pipe-$name-reject}key";
            $exception = NULL;
            $pipe = $this->redis->pipeline()->set($key, $name);

            try {
                $command();
            } catch (RedisClusterException $ex) {
                $exception = $ex;
            }

            $this->assertTrue($exception instanceof RedisClusterException);
            $this->assertEquals(Redis::PIPELINE, $pipe->getMode());
            $this->assertEquals([true, $name], $pipe->get($key)->exec());
        }
    }

    public function testPipelineModeTransitions() {
        $this->assertEquals(Redis::ATOMIC, $this->redis->getMode());

        $this->redis->pipeline();
        $this->assertEquals(Redis::PIPELINE, $this->redis->getMode());
        $this->redis->exec();
        $this->assertEquals(Redis::ATOMIC, $this->redis->getMode());

        $warning = NULL;
        set_error_handler(function ($errno, $message) use (&$warning) {
            if ($errno === E_WARNING) $warning = $message;
            return true;
        });
        try {
            $this->redis->multi(Redis::PIPELINE);
        } finally {
            restore_error_handler();
        }
        $this->assertNull($warning);
        $this->assertEquals(Redis::PIPELINE, $this->redis->getMode());
        $this->assertTrue($this->redis->discard());
        $this->assertEquals(Redis::ATOMIC, $this->redis->getMode());

        $this->redis->pipeline()->multi();
        $this->assertEquals(Redis::PIPELINE, $this->redis->getMode());
        $this->redis->exec()->exec();
        $this->assertEquals(Redis::ATOMIC, $this->redis->getMode());

        /* Preserve RedisCluster's historical behavior for unsupported modes:
         * it warns but still enters regular MULTI mode. */
        $warning = NULL;
        set_error_handler(function ($errno, $message) use (&$warning) {
            if ($errno === E_WARNING) $warning = $message;
            return true;
        });
        try {
            $multi = $this->redis->multi(12345);
        } finally {
            restore_error_handler();
        }
        $this->assertTrue($multi === $this->redis);
        $this->assertStringContains('Unknown mode', $warning);
        $this->assertEquals(Redis::MULTI, $this->redis->getMode());
        $this->assertTrue($this->redis->discard());
        $this->assertEquals(Redis::ATOMIC, $this->redis->getMode());
    }

    public function testPipelineActivationPreservesActiveMulti() {
        $key = '{pipe-active-multi}key';

        foreach ([false, true] as $nested) {
            foreach (['pipeline', 'multi'] as $entry) {
                $this->redis->del($key);
                $tx = $nested ? $this->redis->pipeline()->multi() : $this->redis->multi();
                $tx->set($key, 'queued');

                $warning = null;
                set_error_handler(function ($severity, $message) use (&$warning) {
                    $warning = $message;
                    return true;
                }, E_WARNING);
                try {
                    $result = $entry === 'pipeline'
                        ? $tx->pipeline() : $tx->multi(Redis::PIPELINE);
                } finally {
                    restore_error_handler();
                }

                $this->assertFalse($result);
                $this->assertStringContains("Can't activate pipeline in MULTI mode", $warning);
                $this->assertEquals($nested ? Redis::PIPELINE : Redis::MULTI, $tx->getMode());

                $tx->get($key);
                if ($nested) $this->assertTrue($tx->exec() === $tx);
                $this->assertEquals($nested ? [[true, 'queued']] : [true, 'queued'], $tx->exec());
                $this->assertEquals(Redis::ATOMIC, $tx->getMode());
                $this->assertEquals('queued', $tx->get($key));
            }
        }
        $this->redis->del($key);
    }

    public function testMultiModeTransitions() {
        $this->assertEquals(Redis::ATOMIC, $this->redis->getMode());

        $this->redis->multi();
        $this->assertEquals(Redis::MULTI, $this->redis->getMode());
        $this->assertTrue($this->redis->discard());
        $this->assertEquals(Redis::ATOMIC, $this->redis->getMode());
    }

    public function testPipelineCommandErrorLeavesSocketClean() {
        $key = '{pipe-error}key';
        $this->redis->set($key, 'not-a-list');

        $ret = $this->redis->pipeline()
            ->lpush($key, 'value')
            ->set($key, 'ok')
            ->get($key)
            ->exec();

        $this->assertEquals([false, true, 'ok'], $ret);

        /* A following command must not consume a stale pipeline response. */
        $this->assertEquals('ok', $this->redis->get($key));

        $ret = $this->redis->pipeline()
            ->set('{pipe}reset', 'ok')
            ->get('{pipe}reset')
            ->exec();
        $this->assertEquals([true, 'ok'], $ret);
    }

    public function testPipelineStructuredCommandErrorsReturnFalse() {
        $wrongType = '{pipe-structured-error}wrong-type';
        $control = '{pipe-structured-error}control';

        $this->redis->mset([
            $wrongType => 'not-a-stream',
            $control => 'still-readable',
        ]);

        $ret = $this->redis->pipeline()
            ->xrange($wrongType, '-', '+')
            ->xread([$wrongType => '0-0'])
            ->xinfo('STREAM', $wrongType)
            ->get($control)
            ->exec();

        $this->assertEquals(
            [false, false, false, 'still-readable'],
            $ret
        );
        $this->assertEquals('still-readable', $this->redis->get($control));

        $pipe = $this->redis->pipeline();
        $pipe->multi()
            ->xrange($wrongType, '-', '+')
            ->xread([$wrongType => '0-0'])
            ->xinfo('STREAM', $wrongType)
            ->get($control)
            ->exec();

        $this->assertEquals(
            [[false, false, false, 'still-readable']],
            $pipe->exec()
        );
        $this->assertEquals('still-readable', $this->redis->get($control));
    }

    public function testNonPipelineMultiStructuredErrorsPreserveLegacyResults() {
        $wrongType = '{legacy-structured-error}wrong-type';
        $this->redis->set($wrongType, 'still-readable');

        /* Pin legacy MULTI's empty arrays for these errors, not pipeline semantics. */
        $this->assertEquals(
            [[], [], [], 'still-readable'],
            $this->redis->multi()
                ->xrange($wrongType, '-', '+')
                ->xread([$wrongType => '0-0'])
                ->xinfo('STREAM', $wrongType)
                ->get($wrongType)
                ->exec()
        );
        $this->assertEquals('still-readable', $this->redis->get($wrongType));
    }

    public function testPipelineConditionalSetFalseDoesNotAbort() {
        $existing = '{pipe-valid-false}existing';
        $missing = '{pipe-valid-false}missing';
        $control = '{pipe-valid-false}control';

        $this->redis->del($missing);
        $this->redis->mset([
            $existing => 'old',
            $control => 'ok',
        ]);

        $ret = $this->redis->pipeline()
            ->set($existing, 'new', ['nx'])
            ->set($missing, 'new', ['xx'])
            ->get($control)
            ->exec();

        $this->assertEquals([false, false, 'ok'], $ret);

        $pipe = $this->redis->pipeline();
        $pipe->multi()
            ->set($existing, 'new', ['nx'])
            ->set($missing, 'new', ['xx'])
            ->get($control)
            ->exec();

        $this->assertEquals([[false, false, 'ok']], $pipe->exec());
    }

    public function testPipelineVectorNullRepliesDoNotAbort() {
        if (!$this->minVersionCheck('8.0')) {
            $this->markTestSkipped();
        }

        $missing = '{pipe-vector-null}missing';
        $control = '{pipe-vector-null}control';

        $this->redis->del($missing);
        $this->redis->set($control, 'ok');

        $ret = $this->redis->pipeline()
            ->vinfo($missing)
            ->vlinks($missing, 'element')
            ->vemb($missing, 'element')
            ->vemb($missing, 'element', true)
            ->get($control)
            ->exec();

        $this->assertEquals([false, false, false, false, 'ok'], $ret);
    }

    public function testPipelineReplyFamiliesMatchAtomicAndLegacyModes() {
        if (!$this->minVersionCheck('6.2')) $this->markTestSkipped();
        $keys = [];
        foreach (['string', 'other', 'missing', 'hash', 'list', 'zset', 'set',
                  'geo', 'stream', 'target', 'hll', 'control'] as $name)
        {
            $keys[$name] = "{pipe-reply-matrix}$name";
        }
        $k = $keys;
        $expiry = time() + 3600;
        $prepare = function () use ($k) {
            $this->redis->del(array_values($k));
            $this->redis->mset([$k['string'] => '12', $k['other'] => '123', $k['control'] => 'control']);
            $this->redis->hset($k['hash'], 'field', '1');
            $this->redis->rpush($k['list'], 'a', 'a', 'b');
            $this->redis->zadd($k['zset'], 1, 'a');
            $this->redis->sadd($k['set'], 'a');
            $this->redis->geoadd($k['geo'], 13.361389, 38.115556, 'Palermo');
            $this->redis->xadd($k['stream'], '1000-0', ['field' => 'one']);
            $this->redis->xadd($k['stream'], '2000-0', ['field' => 'two']);
            $this->redis->xgroup('CREATE', $k['stream'], 'group', '0');
            $this->redis->xreadgroup('group', 'original', [$k['stream'] => '>'], 1);
        };
        $prepare();
        $dump = $this->redis->dump($k['string']);
        /* Deterministic data keeps random-member, stream ID and expiry replies comparable. */
        $cases = [
            ['get', [$k['control']], '6.2'],
            ['xpending', [$k['stream'], 'group'], '6.2'],
            ['xclaim', [$k['stream'], 'group', 'claim', 0, ['1000-0'], []], '6.2'],
            ['xautoclaim', [$k['stream'], 'group', 'auto', 0, '0-0', 1], '6.2'],
            ['xreadgroup', ['group', 'next', [$k['stream'] => '>'], 1], '6.2'],
            ['xreadgroup', ['group', 'next', [$k['stream'] => '>'], 1], '6.2'],
            ['xgroup', ['CREATECONSUMER', $k['stream'], 'group', 'empty'], '6.2'],
            ['xack', [$k['stream'], 'group', ['1000-0']], '6.2'],
            ['xlen', [$k['stream']], '6.2'],
            ['xtrim', [$k['stream'], 1, false], '6.2'],
            ['xread', [[$k['missing'] => '$'], 1, 1], '6.2'],
            ['geopos', [$k['geo'], 'Palermo', 'missing'], '6.2'],
            ['geopos', [$k['missing'], 'missing'], '6.2'],
            ['geodist', [$k['geo'], 'Palermo', 'Palermo'], '6.2'],
            ['geodist', [$k['missing'], 'a', 'b'], '6.2'],
            ['geohash', [$k['geo'], 'Palermo'], '6.2'],
            ['georadius', [$k['geo'], 13.361389, 38.115556, 1, 'km', ['withcoord', 'withdist']], '6.2'],
            ['georadius_ro', [$k['geo'], 13.361389, 38.115556, 1, 'km'], '6.2'],
            ['georadiusbymember', [$k['geo'], 'Palermo', 1, 'km'], '6.2'],
            ['georadiusbymember_ro', [$k['geo'], 'Palermo', 1, 'km'], '6.2'],
            ['geosearch', [$k['geo'], 'Palermo', 1, 'km', ['withcoord', 'withdist', 'withhash']], '6.2'],
            ['geosearchstore', [$k['target'], $k['geo'], 'Palermo', 1, 'km'], '6.2'],
            ['lpos', [$k['list'], 'a', ['count' => 2, 'rank' => -1]], '6.2'],
            ['lpos', [$k['list'], 'missing'], '6.2'],
            ['lpop', [$k['missing'], 2], '6.2'],
            ['lmpop', [[$k['list']], 'LEFT', 2], '7.0'],
            ['lmpop', [[$k['missing']], 'LEFT'], '7.0'],
            ['zmscore', [$k['zset'], 'a', 'missing'], '6.2'],
            ['zscore', [$k['missing'], 'missing'], '6.2'],
            ['zadd', [$k['zset'], ['NX', 'INCR'], 1, 'a'], '6.2'],
            ['zrandmember', [$k['zset'], ['count' => 1, 'withscores' => true]], '6.2'],
            ['zrandmember', [$k['missing'], ['count' => 2]], '6.2'],
            ['zpopmin', [$k['zset'], 1], '6.2'],
            ['zadd', [$k['zset'], 1, 'a'], '6.2'],
            ['zpopmax', [$k['zset'], 1], '6.2'],
            ['zadd', [$k['zset'], 1, 'a'], '7.0'],
            ['zmpop', [[$k['zset']], 'MIN'], '7.0'],
            ['zmpop', [[$k['missing']], 'MIN'], '7.0'],
            ['smismember', [$k['set'], 'a', 'missing'], '6.2'],
            ['srandmember', [$k['set'], -2], '6.2'],
            ['hrandfield', [$k['hash'], ['count' => 1, 'withvalues' => true]], '6.2'],
            ['hrandfield', [$k['missing']], '6.2'],
            ['hrandfield', [$k['missing'], ['count' => 2]], '6.2'],
            ['hincrbyfloat', [$k['hash'], 'field', .5], '6.2'],
            ['incrbyfloat', [$k['string'], .5], '6.2'],
            ['sort', [$k['list'], ['alpha' => true, 'store' => $k['target']]], '6.2'],
            ['sort_ro', [$k['list'], ['alpha' => true]], '7.0'],
            ['dump', [$k['string']], '6.2'],
            ['dump', [$k['missing']], '6.2'],
            ['copy', [$k['string'], $k['target'], ['replace' => true]], '6.2'],
            ['restore', [$k['target'], 0, $dump, ['REPLACE']], '6.2'],
            ['getex', [$k['missing']], '6.2'],
            ['getex', [$k['string'], ['EXAT' => $expiry]], '6.2'],
            ['expiretime', [$k['string']], '7.0'],
            ['persist', [$k['string']], '6.2'],
            ['getdel', [$k['string']], '6.2'],
            ['set', [$k['other'], 'ignored', ['nx', 'get']], '7.0'],
            ['lcs', [$k['target'], $k['other'], ['idx', 'withmatchlen']], '7.0'],
            ['pfadd', [$k['hll'], ['a', 'b']], '6.2'],
            ['pfcount', [[$k['hll']]], '6.2'],
            ['del', [$k['target']], '6.2'],
            ['pfmerge', [$k['target'], [$k['hll']]], '6.2'],
            ['bitcount', [$k['other']], '6.2'],
            ['bitpos', [$k['other'], 1], '6.2'],
            ['getbit', [$k['other'], 0], '6.2'],
            ['setbit', [$k['other'], 0, 1], '6.2'],
            ['bitop', ['AND', $k['target'], $k['other']], '6.2'],
            ['httl', [$k['hash'], ['field', 'missing']], '7.4'],
            ['hpttl', [$k['hash'], ['field', 'missing']], '7.4'],
            ['hexpiretime', [$k['hash'], ['field', 'missing']], '7.4'],
            ['hpexpiretime', [$k['hash'], ['field', 'missing']], '7.4'],
            ['hexpire', [$k['hash'], 3600, ['field']], '7.4'],
            ['hpexpire', [$k['hash'], 3600000, ['field']], '7.4'],
            ['hexpireat', [$k['hash'], $expiry, ['field']], '7.4'],
            ['hpexpireat', [$k['hash'], $expiry * 1000, ['field']], '7.4'],
            ['hpersist', [$k['hash'], ['field']], '7.4'],
            ['evalsha', [str_repeat('0', 40), [$k['control']], 1], '6.2'],
            ['eval', ["return {1, {2, false}, redis.status_reply('OK')}", [$k['control']], 1], '6.2'],
            ['command', ['INFO', 'get'], '6.2'],
            ['get', [$k['control']], '6.2'],
        ];
        $cases = array_values(array_filter($cases, function ($case) {
            return $this->minVersionCheck($case[2]) && $this->haveCommand($case[0]);
        }));
        $nullOption = $this->redis->getOption(Redis::OPT_NULL_MULTIBULK_AS_NULL);
        try {
            foreach ([false, true] as $null) {
                $this->redis->setOption(Redis::OPT_NULL_MULTIBULK_AS_NULL, $null);
                $prepare();
                $expected = [];
                foreach ($cases as [$method, $args]) {
                    $expected[] = $this->redis->$method(...$args);
                    if ($method !== 'evalsha') $this->assertNull($this->redis->getLastError());
                }
                foreach (['pipeline', 'nested', 'multi'] as $mode) {
                    $prepare();
                    $pipe = $mode === 'multi' ? $this->redis->multi() : $this->redis->pipeline();
                    if ($mode === 'nested') $pipe->multi();
                    foreach ($cases as [$method, $args]) $pipe->$method(...$args);
                    if ($mode === 'nested') $pipe->exec();
                    $actual = $pipe->exec();
                    if ($mode === 'nested') $actual = $actual[0];
                    $this->assertEquals(count($expected), count($actual));
                    foreach ($cases as $i => [$method]) {
                        $this->assertEquals($expected[$i], $actual[$i], "$method/$mode/null=$null");
                    }
                }
            }
        } finally {
            $this->redis->setOption(Redis::OPT_NULL_MULTIBULK_AS_NULL, $nullOption);
            $this->redis->del(array_values($k));
        }
    }

    public function testPipelineNullableIntegerRepliesDoNotAbort() {
        $zset = '{pipe-null-integer}zset';
        $missing = '{pipe-null-integer}missing';
        $control = '{pipe-null-integer}control';

        $this->redis->del([$zset, $missing, $control]);
        $this->redis->zadd($zset, 1, 'present');
        $haveObject = $this->haveCommand('OBJECT');

        foreach ([false, true] as $nested) {
            $pipe = $this->redis->pipeline();
            if ($nested) $pipe->multi();
            $pipe->set($control, 'ok')
                ->zrank($zset, 'missing')
                ->zrevrank($zset, 'missing')
                ->zrank($missing, 'missing');
            $expected = [true, false, false, false];
            if ($haveObject) {
                $pipe->object('refcount', $missing)->object('idletime', $missing);
                $expected = array_merge($expected, [false, false]);
            }
            $pipe->zrank($zset, 'present')->get($control);
            if ($nested) $pipe->exec();

            $expected = array_merge($expected, [0, 'ok']);
            $this->assertEquals($nested ? [$expected] : $expected, $pipe->exec());
            $this->assertEquals('ok', $this->redis->get($control));
        }
    }

    public function testPipelineBlockingNullRepliesMatchAtomicAndLegacyModes() {
        $missing = '{pipe-block-null}missing';
        $control = '{pipe-block-null}control';
        $this->redis->del($missing);
        $this->redis->set($control, 'ok');
        $commands = [
            ['blpop', [[$missing], .01]],
            ['brpop', [[$missing], .01]],
            ['bzpopmin', [[$missing], .01]],
            ['bzpopmax', [[$missing], .01]],
        ];
        if ($this->minVersionCheck('7.0')) {
            $commands[] = ['blmpop', [.01, [$missing], 'LEFT']];
            $commands[] = ['bzmpop', [.01, [$missing], 'MIN']];
        }
        $option = $this->redis->getOption(Redis::OPT_NULL_MULTIBULK_AS_NULL);
        try {
            foreach ([false, true] as $null) {
                $this->redis->setOption(Redis::OPT_NULL_MULTIBULK_AS_NULL, $null);
                $expected = ['ok'];
                foreach ($commands as [$method, $args]) $expected[] = $this->redis->$method(...$args);
                $expected[] = 'ok';
                foreach (['pipeline', 'nested', 'multi'] as $mode) {
                    $pipe = $mode === 'multi' ? $this->redis->multi() : $this->redis->pipeline();
                    if ($mode === 'nested') $pipe->multi();
                    $pipe->get($control);
                    foreach ($commands as [$method, $args]) $pipe->$method(...$args);
                    $pipe->get($control);
                    if ($mode === 'nested') $pipe->exec();
                    $actual = $pipe->exec();
                    $this->assertEquals($expected, $mode === 'nested' ? $actual[0] : $actual, "$mode/null=$null");
                }
            }
        } finally {
            $this->redis->setOption(Redis::OPT_NULL_MULTIBULK_AS_NULL, $option);
            $this->redis->del($control);
        }
    }

    public function testPipelineClientCrossSlotRejectionPreservesQueueAndBlockSlot() {
        [$a, $b] = $this->keysOnDistinctMasters('pipe-client-crossslot');
        $commands = [
            ['rename', [$a, $b]],
            ['smove', [$a, $b, 'member']],
            ['sinterstore', [[$a, $b]]],
            ['zunionstore', [$a, [$a, $b]]],
        ];
        foreach ($commands as [$method, $args]) {
            foreach ([false, true] as $nested) {
                $pipe = $this->redis->pipeline();
                if ($nested) $pipe->multi();
                $this->assertFalse(@$pipe->$method(...$args));
                /* A rejected first command must not bind the MULTI block to A. */
                $pipe->set($b, 'accepted')->get($b);
                if ($nested) $pipe->exec();
                $this->assertEquals($nested ? [[true, 'accepted']] : [true, 'accepted'], $pipe->exec());
                $this->assertEquals(Redis::ATOMIC, $this->redis->getMode());
            }
        }
        $this->redis->del([$a, $b]);
    }

    public function testPipelineRemainingDirectedCommandsPreserveQueuedState() {
        $key = '{pipe-directed-matrix}key';
        $control = '{pipe-directed-matrix}control';
        $this->redis->set($control, 'unchanged');
        $commands = [
            ['save', [$key]], ['bgsave', [$key]], ['bgrewriteaof', [$key]],
            ['lastsave', [$key]], ['flushdb', [$key]], ['flushall', [$key]],
            ['dbsize', [$key]], ['info', [$key]], ['client', [$key, 'LIST']],
            ['config', [$key, 'GET', 'maxmemory']], ['pubsub', [$key, 'CHANNELS']],
            ['slowlog', [$key, 'LEN']], ['role', [$key]], ['time', [$key]],
            ['randomkey', [$key]], ['echo', [$key, 'echo']],
            ['rawCommand', [$key, 'GET', $key]], ['acl', [$key, 'WHOAMI']],
            ['cluster', [$key, 'KEYSLOT', $key]],
            ['script', [$key, 'EXISTS', str_repeat('0', 40)]],
        ];
        foreach ($commands as [$method, $args]) {
            foreach ([false, true] as $nested) {
                $this->redis->clearTransferredBytes();
                $pipe = $this->redis->pipeline();
                if ($nested) $pipe->multi();
                $pipe->set($key, $method);
                $exception = null;
                $result = null;
                $warning = null;
                set_error_handler(function ($errno, $message) use (&$warning) {
                    $warning = $message;
                    return true;
                }, E_WARNING);
                try {
                    $result = $pipe->$method(...$args);
                } catch (RedisClusterException $e) {
                    $exception = $e;
                } finally {
                    restore_error_handler();
                }
                $this->assertTrue($result === false || $exception instanceof RedisClusterException);
                if ($warning !== null) $this->assertStringContains('PIPELINE mode', $warning);
                $this->assertEquals([0, 0], $this->redis->getTransferredBytes());
                $pipe->get($key)->get($control);
                if ($nested) $pipe->exec();
                $expected = [true, $method, 'unchanged'];
                $this->assertEquals($nested ? [$expected] : $expected, $pipe->exec());
            }
        }
        $this->redis->del([$key, $control]);
    }

    public function testPipelineLargeCrossNodeResponseOrder() {
        $keys = $this->keysOnDistinctMasters('pipe-large', 2);
        $payload = str_repeat('x', 1024);
        $this->redis->clearTransferredBytes();
        $pipe = $this->redis->pipeline();
        $expected = [];
        for ($i = 0; $i < 12000; $i++) {
            $value = "$i:$payload";
            $pipe->set($keys[$i % 2], $value)->get($keys[$i % 2]);
            $expected[] = true;
            $expected[] = $value;
        }
        $this->assertEquals([0, 0], $this->redis->getTransferredBytes());
        $actual = $pipe->exec();
        $this->assertEquals(count($expected), count($actual));
        foreach ($expected as $i => $value) $this->assertEquals($value, $actual[$i], "reply $i");
        [$tx, $rx] = $this->redis->getTransferredBytes();
        $this->assertGT(10 * 1024 * 1024, $tx);
        $this->assertGT(10 * 1024 * 1024, $rx);
        $this->redis->del($keys);
    }

    public function testPipelineBlockingMoveTimeoutDoesNotAbort() {
        $source = '{pipe-null-move}source';
        $target = '{pipe-null-move}target';
        $control = '{pipe-null-move}control';
        $this->redis->del([$source, $target]);

        foreach ([false, true] as $nested) {
            $pipe = $this->redis->pipeline();
            if ($nested) $pipe->multi();
            $pipe->set($control, 'ok')->brpoplpush($source, $target, 1);
            if ($this->minVersionCheck('6.2')) {
                $pipe->blmove($source, $target, 'LEFT', 'RIGHT', 0.01);
            }
            $pipe->get($control);
            if ($nested) $pipe->exec();

            $expected = $this->minVersionCheck('6.2')
                ? [true, false, false, 'ok'] : [true, false, 'ok'];
            $this->assertEquals($nested ? [$expected] : $expected, $pipe->exec());
            $this->assertEquals('ok', $this->redis->get($control));
        }
    }

    public function testPipelineMgetChunkErrorFailsLogicalCommand() {
        $class = $this->getRedisClusterClass();
        if (!$this->minVersionCheck('6.0')) $this->markTestSkipped();

        $user = 'phpredis-pipeline-mget-' . uniqid();
        $pass = uniqid('secret-', true);
        $restricted = null;
        $masters = $this->redis->_masters();
        $allowed = '{pipe-mget-allowed}';
        $denied = '{pipe-mget-denied}';
        $this->redis->mset([
            "$allowed:a" => 'A',
            "$allowed:b" => 'B',
            "$denied:a" => 'denied',
        ]);
        $this->redis->del("$allowed:missing");

        try {
            foreach ($masters as $master) {
                $this->assertTrue($this->redis->acl(
                    $master, 'SETUSER', $user, 'on', ">$pass",
                    "~$allowed*", '+@all'
                ));
            }
            $restricted = new $class(
                null, self::$seeds, 1, 2, false, [$user, $pass]
            );

            foreach ([
                ["$denied:a", "$allowed:a"],
                ["$allowed:a", "$denied:a"],
                ["$allowed:a", "$denied:a", "$allowed:b", "$denied:a", "$allowed:a"],
            ] as $keys) {
                $this->assertFalse($restricted->mget($keys));
                $this->assertStringContains('NOPERM', $restricted->getLastError());
                $this->assertEquals(
                    [false, true, ['A', false], 'ok'],
                    $restricted->pipeline()
                        ->mget($keys)
                        ->set("$allowed:control", 'ok')
                        ->mget(["$allowed:a", "$allowed:missing"])
                        ->get("$allowed:control")
                        ->exec()
                );
                $this->assertEquals('ok', $restricted->get("$allowed:control"));
            }
        } finally {
            if ($restricted) $restricted->close();
            foreach ($masters as $master) {
                $this->redis->acl($master, 'DELUSER', $user);
            }
            $this->redis->del([
                "$allowed:a", "$allowed:b", "$denied:a", "$allowed:control",
            ]);
        }
    }

    public function testPipelineMalformedReplyDisconnectsPersistentSocket() {
        $this->assertMalformedPipelineReplyAborts('pipeline');
    }

    public function testPipelineEofDisconnectsPersistentSocket() {
        $class = $this->getRedisClusterClass();
        $pooling = ini_get('redis.pconnect.pooling_enabled');
        ini_set('redis.pconnect.pooling_enabled', 1);

        try {
            foreach (['eof-header', 'eof-body'] as $scenario) {
                [$process, $pipes, $port] = $this->startMalformedReplyServer($scenario);
                $redis = null;
                try {
                    $redis = new $class(null, ["127.0.0.1:$port"], 1, 1, true);
                    $exception = null;
                    try {
                        $redis->pipeline()->get('first')->get('second')->get('third')->exec();
                    } catch (RedisException | RedisClusterException $e) {
                        $exception = $e;
                    }
                    $this->assertTrue($exception instanceof Exception);
                    $this->assertStringContains($scenario === 'eof-body'
                        ? 'socket error on read socket' : 'Error reading pipeline response',
                        $exception->getMessage());
                    $this->assertEquals(Redis::ATOMIC, $redis->getMode());
                    $this->assertEquals(['actual'], $redis->pipeline()->get('after')->exec());
                } finally {
                    if ($redis) $redis->close();
                    $this->stopMalformedReplyServer($process, $pipes);
                }
            }
        } finally {
            ini_set('redis.pconnect.pooling_enabled', $pooling);
        }
    }

    public function testPipelinePartialSendDoesNotReplayOrReuseSocket() {
        $class = $this->getRedisClusterClass();
        $keys = [];
        for ($i = 0; count($keys) < 2; $i++) {
            $key = "{partial-send-$i}key";
            $slot = $this->redis->cluster($key, 'KEYSLOT', $key);
            $keys[$slot < 8192 ? 0 : 1] = $key;
        }
        $pooling = ini_get('redis.pconnect.pooling_enabled');
        ini_set('redis.pconnect.pooling_enabled', 1);

        try {
            foreach ([false, true] as $persistent) {
                [$process, $pipes, $port] = $this->startMalformedReplyServer('send-failure');
                $redis = null;
                try {
                    $redis = new $class(null, ["127.0.0.1:$port"], 1, 1, $persistent);
                    $exception = null;
                    try {
                        $redis->pipeline()->set($keys[0], 'sent')->get($keys[1])->exec();
                    } catch (RedisClusterException $e) {
                        $exception = $e;
                    }
                    $this->assertTrue($exception instanceof RedisClusterException);
                    $this->assertStringContains('Unable to send pipeline to node', $exception->getMessage());
                    $this->assertEquals(Redis::ATOMIC, $redis->getMode());
                    /* The first write executed once; the failed batch was not replayed. */
                    $this->assertEquals(['1', '1'], $redis->pipeline()->get($keys[0])->get($keys[1])->exec());
                } finally {
                    if ($redis) $redis->close();
                    $this->stopMalformedReplyServer($process, $pipes);
                }
            }
        } finally {
            ini_set('redis.pconnect.pooling_enabled', $pooling);
        }
    }

    public function testPipelineFailureInvalidatesLoadedCacheAndRefreshesOnce() {
        $class = $this->getRedisClusterClass();
        [$process, $pipes, $port] = $this->startMalformedReplyServer('cache-refresh');
        $cacheSlots = ini_get('redis.clusters.cache_slots');
        ini_set('redis.clusters.cache_slots', 1);
        $populator = $cached = $fresh = null;
        $key = '{cache-refresh}control';

        try {
            $seeds = ["127.0.0.1:$port"];
            $populator = new $class(null, $seeds, 1, 1, false);
            $this->assertEquals('1', $populator->get($key));
            $populator->close();
            $cached = new $class(null, $seeds, 1, 1, false);
            $this->assertEquals('1', $cached->get($key));
            $exception = null;
            try {
                $cached->pipeline()->eval('return 1', [$key], 1)->exec();
            } catch (RedisClusterException $e) {
                $exception = $e;
            }
            $this->assertTrue($exception instanceof RedisClusterException);

            $fresh = new $class(null, $seeds, 1, 1, false);
            $this->assertEquals('2', $fresh->get($key));
            $fresh->close();
            /* Atomic commands must not consume the pending pipeline refresh. */
            $this->assertEquals('2', $cached->get($key));
            $this->assertEquals(['3'], $cached->multi(Redis::PIPELINE)->get($key)->exec());
            $this->assertEquals(['3'], $cached->pipeline()->get($key)->exec());
            $this->assertEquals([false, '3'], $cached->pipeline()->incr($key)->get($key)->exec());
            $this->assertEquals(['3'], $cached->pipeline()->get($key)->exec());

            foreach (['TRYAGAIN', 'ASK'] as $error) {
                $exception = null;
                try {
                    $result = $cached->pipeline()
                        ->eval("return redis.error_reply('$error fixture')", [$key], 1)
                        ->get($key)->exec();
                } catch (RedisClusterException $e) {
                    $exception = $e;
                }
                if ($error === 'ASK') {
                    $this->assertTrue($exception instanceof RedisClusterException);
                } else {
                    $this->assertEquals([false, '3'], $result);
                }
                $this->assertEquals(['3'], $cached->pipeline()->get($key)->exec());
            }
        } finally {
            foreach ([$populator, $cached, $fresh] as $redis) {
                if ($redis) $redis->close();
            }
            $this->stopMalformedReplyServer($process, $pipes);
            ini_set('redis.clusters.cache_slots', $cacheSlots);
        }
    }

    public function testPipelineReadTimeoutDoesNotReuseLateReplies() {
        $class = $this->getRedisClusterClass();
        [$key, $control] = $this->keysOnDistinctMasters('pipe-read-timeout');
        $empty = "$key:empty";
        $this->redis->del($empty);
        $this->redis->set($control, 'other-node');
        $pooling = ini_get('redis.pconnect.pooling_enabled');
        $pattern = ini_get('redis.pconnect.pool_pattern');
        ini_set('redis.pconnect.pooling_enabled', 1);
        /* Keep short-timeout streams separate from the suite's existing pool. */
        ini_set('redis.pconnect.pool_pattern', $pattern . 'uu');

        try {
            foreach ([false, true] as $persistent) {
                $redis = new $class(null, self::$seeds, 1, .2, $persistent, $this->getAuth());
                $fresh = null;
                try {
                    $exception = null;
                    try {
                        $redis->pipeline()->set($key, 'before-block')
                            ->blpop([$empty], 1)->get($control)->exec();
                    } catch (RedisClusterException $e) {
                        $exception = $e;
                    }
                    $this->assertTrue($exception instanceof RedisClusterException);
                    $this->assertStringContains('Error reading pipeline response', $exception->getMessage());
                    $this->assertEquals(Redis::ATOMIC, $redis->getMode());
                    $this->assertEquals('before-block', $redis->get($key));
                    $this->assertEquals('other-node', $redis->get($control));
                    $fresh = new $class(null, self::$seeds, 1, 1, $persistent, $this->getAuth());
                    $this->assertEquals(['before-block', 'other-node'],
                        $fresh->pipeline()->get($key)->get($control)->exec());
                    $fresh->close();
                    usleep(1100000);
                    $this->assertEquals(['before-block', 'other-node'],
                        $redis->pipeline()->get($key)->get($control)->exec());
                    $this->assertEquals('before-block', $fresh->get($key));
                    $this->assertEquals('other-node', $fresh->get($control));
                } finally {
                    $redis->close();
                    if ($fresh) $fresh->close();
                }
            }
        } finally {
            ini_set('redis.pconnect.pool_pattern', $pattern);
            ini_set('redis.pconnect.pooling_enabled', $pooling);
            $this->redis->del([$key, $control, $empty]);
        }
    }

    public function testPipelineReconnectsKilledIdleParticipants() {
        $class = $this->getRedisClusterClass();
        $keys = $this->keysOnDistinctMasters('pipe-idle-reconnect', 3);
        $masters = $this->redis->_masters();
        $pooling = ini_get('redis.pconnect.pooling_enabled');
        ini_set('redis.pconnect.pooling_enabled', 1);

        try {
            foreach ([false, true] as $persistent) {
                $redis = new $class(null, self::$seeds, 1, 1, $persistent, $this->getAuth());
                try {
                    $ids = [];
                    foreach ($masters as $master) {
                        $ids[] = $redis->rawCommand($master, 'CLIENT', 'ID');
                    }
                    $pipe = $redis->pipeline();
                    foreach ($keys as $key) $pipe->set($key, 'reconnected')->get($key);
                    foreach ($masters as $i => $master) {
                        $node = $this->connectToNode($master);
                        try {
                            /* Kill only this client's sockets, not other test clients. */
                            $this->assertEquals(1, $node->rawCommand('CLIENT', 'KILL', 'ID', $ids[$i]));
                        } finally {
                            $node->close();
                        }
                    }
                    $this->assertEquals([true, 'reconnected', true, 'reconnected', true, 'reconnected'], $pipe->exec());
                    $this->assertEquals(Redis::ATOMIC, $redis->getMode());
                } finally {
                    $redis->close();
                }
            }
        } finally {
            ini_set('redis.pconnect.pooling_enabled', $pooling);
            $this->redis->del($keys);
        }
    }

    public function testPipelineFailedTopologyRefreshCanRecover() {
        $class = $this->getRedisClusterClass();
        if (!$this->minVersionCheck('7.0')) $this->markTestSkipped();

        $cacheSlots = ini_get('redis.clusters.cache_slots');
        /* Exercise refresh failures using the configured seed list. */
        ini_set('redis.clusters.cache_slots', 0);
        $user = 'phpredis-pipeline-refresh-' . uniqid();
        $pass = uniqid('secret-', true);
        $masters = $this->redis->_masters();
        $restricted = null;
        $key = '{pipe-refresh}control';
        $this->redis->set($key, 'still-readable');

        try {
            foreach ($masters as $master) {
                $this->assertTrue($this->redis->acl(
                    $master, 'SETUSER', $user, 'on', ">$pass", '~*', '+@all'
                ));
            }
            $restricted = new $class(
                null, self::$seeds, 1, 2, true, [$user, $pass]
            );
            $exception = null;
            try {
                $restricted->pipeline()
                    ->eval("return redis.error_reply('CLUSTERDOWN simulated failure')", [$key], 1)
                    ->exec();
            } catch (RedisClusterException $e) {
                $exception = $e;
            }
            $this->assertTrue($exception instanceof RedisClusterException);
            $this->assertStringContains('CLUSTERDOWN', $exception->getMessage());

            foreach ($masters as $master) {
                $this->assertTrue($this->redis->acl(
                    $master, 'SETUSER', $user, '-cluster'
                ));
            }
            foreach ([1, 2] as $attempt) {
                $exception = null;
                try {
                    $restricted->pipeline();
                } catch (RedisClusterException $e) {
                    $exception = $e;
                }
                $this->assertTrue($exception instanceof RedisClusterException);
                $this->assertStringContains('map cluster keyspace', $exception->getMessage());
                $this->assertEquals(Redis::ATOMIC, $restricted->getMode());
            }

            foreach ($masters as $master) {
                $this->assertTrue($this->redis->acl(
                    $master, 'SETUSER', $user, '+cluster'
                ));
            }
            $this->assertEquals(
                ['still-readable'], $restricted->pipeline()->get($key)->exec()
            );
        } finally {
            if ($restricted) $restricted->close();
            ini_set('redis.clusters.cache_slots', $cacheSlots);
            foreach ($masters as $master) {
                $this->redis->acl($master, 'DELUSER', $user);
            }
            $this->redis->del($key);
        }
    }

    public function testPipelineRefreshRejectsUncoveredSlot() {
        $class = $this->getRedisClusterClass();
        [$process, $pipes, $port] = $this->startMalformedReplyServer('partial-slots');
        $redis = null;

        try {
            $redis = new $class(null, ["127.0.0.1:$port"], 1, 1, false);
            $key = '{malformed}hole';
            $exception = null;
            try {
                $redis->pipeline()->eval('return 1', [$key], 1)->exec();
            } catch (RedisClusterException $e) {
                $exception = $e;
            }
            $this->assertTrue($exception instanceof RedisClusterException);
            $this->assertStringContains('CLUSTERDOWN', $exception->getMessage());

            $exception = null;
            try {
                $redis->pipeline()->get($key);
            } catch (RedisClusterException $e) {
                $exception = $e;
            }
            $this->assertTrue($exception instanceof RedisClusterException);
            $this->assertStringContains('Pipeline slot is not covered', $exception->getMessage());
            $this->assertEquals(Redis::ATOMIC, $redis->getMode());
        } finally {
            if ($redis) $redis->close();
            $this->stopMalformedReplyServer($process, $pipes);
        }
    }

    public function testNonPipelineMovedRemapRejectsUncoveredSlot() {
        $class = $this->getRedisClusterClass();
        $key = '{failover-partial-slots}hole';
        $slot = $this->redis->cluster($key, 'KEYSLOT', $key);
        $this->assertGT(0, $slot);
        $cacheSlots = ini_get('redis.clusters.cache_slots');
        ini_set('redis.clusters.cache_slots', 0);

        try {
            foreach ([false, true] as $persistent) {
                [$process, $pipes, $port] = $this->startMalformedReplyServer(
                    'failover-partial-slots', $slot
                );
                $redis = null;

                try {
                    $redis = new $class(null, ["127.0.0.1:$port"], 1, 1, $persistent);
                    $exception = null;
                    try {
                        $redis->get($key);
                    } catch (RedisClusterException $e) {
                        $exception = $e;
                    }
                    $this->assertTrue($exception instanceof RedisClusterException);
                    $this->assertStringContains(
                        'Socket for slot is NULL after MOVED redirection',
                        $exception->getMessage()
                    );
                    $this->assertEquals(Redis::ATOMIC, $redis->getMode());

                    /* An empty key hashes to slot zero, which remains covered. */
                    $this->assertEquals('actual', $redis->get(''));
                } finally {
                    if ($redis) $redis->close();
                    $this->stopMalformedReplyServer($process, $pipes);
                }
            }
        } finally {
            ini_set('redis.clusters.cache_slots', $cacheSlots);
        }
    }

    public function testPipelineRefreshAuthenticatesCacheLoadedSeeds() {
        $class = $this->getRedisClusterClass();
        $cacheSlots = ini_get('redis.clusters.cache_slots');
        ini_set('redis.clusters.cache_slots', 1);

        try {
            foreach ([false, true] as $persistent) {
                [$process, $pipes, $port] = $this->startMalformedReplyServer('cache-auth');
                $populator = $cached = null;

                try {
                    $seeds = ["127.0.0.1:$port"];
                    $auth = ['pipeline-user', 'secret'];
                    $populator = new $class(null, $seeds, 1, 1, false, $auth);
                    $cached = new $class(null, $seeds, 1, 1, $persistent, $auth);
                    $key = '{cache-auth}key';
                    $this->assertEquals(['actual'], $cached->pipeline()->get($key)->exec());

                    $exception = null;
                    try {
                        $cached->pipeline()->eval('return 1', [$key], 1)->exec();
                    } catch (RedisClusterException $e) {
                        $exception = $e;
                    }
                    $this->assertTrue($exception instanceof RedisClusterException);
                    $this->assertStringContains('CLUSTERDOWN', $exception->getMessage());

                    for ($attempt = 0; $attempt < 3; $attempt++) {
                        $this->assertEquals(['actual'], $cached->pipeline()->get($key)->exec());
                    }
                } finally {
                    if ($cached) $cached->close();
                    if ($populator) $populator->close();
                    $this->stopMalformedReplyServer($process, $pipes);
                }
            }
        } finally {
            ini_set('redis.clusters.cache_slots', $cacheSlots);
        }
    }

    public function testPipelineRefreshDoesNotLeakNonParticipantConnections() {
        $class = $this->getRedisClusterClass();
        [$key] = $this->keysOnDistinctMasters('pipe-remap-connections', 3);
        $masters = $this->redis->_masters();
        $pooling = ini_get('redis.pconnect.pooling_enabled');
        ini_set('redis.pconnect.pooling_enabled', 1);

        try {
            foreach ([false, true] as $persistent) {
                $redis = new $class(null, self::$seeds, 1, 1, $persistent, $this->getAuth());
                $name = 'phpredis-pipeline-remap-' . uniqid();

                try {
                    for ($attempt = 0; $attempt < 3; $attempt++) {
                        foreach ($masters as $master) {
                            $this->assertTrue($redis->client($master, 'SETNAME', $name));
                        }
                        $connections = 0;
                        foreach ($masters as $master) {
                            foreach ($this->redis->client($master, 'LIST') as $client) {
                                if (($client['name'] ?? '') === $name) $connections++;
                            }
                        }
                        $this->assertEquals(count($masters), $connections);

                        $exception = null;
                        try {
                            $redis->pipeline()
                                ->eval("return redis.error_reply('CLUSTERDOWN simulated failure')", [$key], 1)
                                ->exec();
                        } catch (RedisClusterException $e) {
                            $exception = $e;
                        }
                        $this->assertTrue($exception instanceof RedisClusterException);
                        $redis->pipeline()->get($key)->exec();
                    }
                } finally {
                    foreach ($masters as $master) $redis->client($master, 'SETNAME', '');
                    $redis->close();
                }
            }
        } finally {
            ini_set('redis.pconnect.pooling_enabled', $pooling);
        }
    }

    public function testPipelinedMultiMalformedReplyDisconnectsPersistentSocket() {
        $this->assertMalformedPipelineReplyAborts('multi');
    }

    public function testPipelinedMultiFramingErrorDisconnectsPersistentSocket() {
        $this->assertMalformedPipelineReplyAborts(
            'multi-framing',
            'Error executing pipelined MULTI block'
        );
    }

    public function testPipelineClusterDownUsesClusterFailureSemantics() {
        [$key, $control] = $this->keysOnDistinctMasters('pipe-clusterdown');
        $script = "return redis.error_reply('CLUSTERDOWN simulated failure')";
        $exception = NULL;

        $this->redis->set($key, 'still-readable');
        $this->redis->del($control);

        try {
            $this->redis->pipeline()
                ->eval($script, [$key], 1)
                ->strlen($key)
                ->set($control, 'queued-on-other-node')
                ->strlen($control)
                ->exec();
        } catch (RedisClusterException $e) {
            $exception = $e;
        }

        $this->assertTrue($exception instanceof RedisClusterException);
        $this->assertStringContains(
            'The Redis Cluster is down (CLUSTERDOWN)',
            $exception->getMessage()
        );
        $this->assertEquals(Redis::ATOMIC, $this->redis->getMode());
        $this->assertEquals('still-readable', $this->redis->get($key));
        $this->assertEquals(
            'queued-on-other-node',
            $this->redis->get($control)
        );
        $this->assertEquals(
            ['still-readable', 'queued-on-other-node'],
            $this->redis->pipeline()->get($key)->get($control)->exec()
        );
    }

    public function testPipelinedMultiClusterDownUsesClusterFailureSemantics() {
        [$key, $control] = $this->keysOnDistinctMasters(
            'pipe-multi-clusterdown'
        );
        $script = "return redis.error_reply('CLUSTERDOWN simulated failure')";
        $exception = NULL;

        $this->redis->set($key, 'still-readable');
        $this->redis->del($control);
        $pipe = $this->redis->pipeline();
        $pipe->multi()
            ->eval($script, [$key], 1)
            ->strlen($key)
            ->exec();
        $pipe->set($control, 'queued-on-other-node')->strlen($control);

        try {
            $pipe->exec();
        } catch (RedisClusterException $e) {
            $exception = $e;
        }

        $this->assertTrue($exception instanceof RedisClusterException);
        $this->assertStringContains(
            'The Redis Cluster is down (CLUSTERDOWN)',
            $exception->getMessage()
        );
        $this->assertEquals(Redis::ATOMIC, $this->redis->getMode());
        $this->assertEquals('still-readable', $this->redis->get($key));
        $this->assertEquals(
            'queued-on-other-node',
            $this->redis->get($control)
        );
    }

    public function testPipelineMovedAbortsAndLeavesConnectionClean() {
        $this->assertPipelineRedirectAbortsAcrossNodes('MOVED');
    }

    private function emptySlotKey($prefix) {
        if (count($this->redis->_masters()) < 2)
            $this->markTestSkipped('Requires two cluster masters for slot migration');

        for ($i = 0; $i < 256; $i++) {
            $key = "{{$prefix}-$i}key";
            $slot = $this->redis->cluster($key, 'KEYSLOT', $key);
            if ($this->redis->cluster($key, 'COUNTKEYSINSLOT', $slot) === 0) {
                return [$key, $slot];
            }
        }
        throw new RuntimeException('Unable to find an empty slot for migration');
    }

    private function setSlotOwner(int $slot, array $nodes, int $target, string $ownerId) {
        // Give the destination a newer config epoch so stale gossip cannot undo the move.
        $this->assertTrue($nodes[$target]->rawCommand('CLUSTER', 'BUMPEPOCH') !== false);
        $command = ['CLUSTER', 'SETSLOT', $slot, 'NODE', $ownerId];
        $this->assertTrue($nodes[$target]->rawCommand(...$command) !== false);
        foreach ($nodes as $index => $node) {
            if ($index !== $target) {
                $this->assertTrue($node->rawCommand(...$command) !== false);
            }
        }
        $this->waitForSlotOwner($slot, $ownerId);
    }

    private function waitForSlotOwner($slot, $owner) {
        $nodes = [];

        try {
            foreach (self::$seeds as $seed) {
                $separator = strrpos($seed, ':');
                $nodes[$seed] = $this->connectToNode([
                    substr($seed, 0, $separator), (int)substr($seed, $separator + 1)
                ]);
            }

            $deadline = microtime(true) + 30;
            do {
                $pending = [];
                foreach ($nodes as $seed => $node) {
                    $actual = null;
                    foreach ($node->rawCommand('CLUSTER', 'SLOTS') as $range) {
                        if ($slot >= $range[0] && $slot <= $range[1]) {
                            $actual = $range[2][2];
                            break;
                        }
                    }
                    if ($actual !== $owner) $pending[$seed] = $actual;
                }
                if (!$pending) return;
                usleep(50000);
            } while (microtime(true) < $deadline);

            throw new RuntimeException(
                "Slot $slot did not converge to owner $owner: " . json_encode($pending)
            );
        } finally {
            foreach ($nodes as $node) $node->close();
        }
    }

    private function clusterSlotsCalls() {
        $calls = 0;
        /* A topology refresh can query a replica seed as well as a master. */
        foreach (self::$seeds as $seed) {
            $separator = strrpos($seed, ':');
            $node = $this->connectToNode([
                substr($seed, 0, $separator), (int)substr($seed, $separator + 1)
            ]);
            try {
                $stats = $node->info('COMMANDSTATS');
            } finally {
                $node->close();
            }
            /* Older servers group CLUSTER subcommands; these checks run between slot changes. */
            $stat = $stats['cmdstat_cluster|slots'] ?? $stats['cmdstat_cluster'] ?? '';
            if (preg_match('/calls=(\d+)/', $stat, $match)) {
                $calls += (int)$match[1];
            }
        }
        return $calls;
    }

    public function testPipelineRealMovedRefreshesRouting() {
        $class = $this->getRedisClusterClass();
        $cacheSlots = ini_get('redis.clusters.cache_slots');
        $nodes = [];
        foreach ($this->redis->_masters() as $master) $nodes[] = $this->connectToNode($master);
        $ids = array_map(function ($node) { return $node->rawCommand('CLUSTER', 'MYID'); }, $nodes);

        try {
            foreach (['plain', 'nested', 'atomic-between', 'cached'] as $variant) {
                ini_set('redis.clusters.cache_slots', $variant === 'cached' ? 1 : 0);
                [$key, $slot] = $this->emptySlotKey('pipe-real-moved-' . $variant);
                $owner = array_search($this->redis->cluster($key, 'MYID'), $ids, true);
                $target = ($owner + 1) % count($nodes);
                $populator = $fresh = null;
                if ($variant === 'cached') {
                    $populator = new $class(null, self::$seeds, 1, 1, false, $this->getAuth());
                }
                $redis = new $class(null, self::$seeds, 1, 1, false, $this->getAuth());

                try {
                    $pipe = $redis->pipeline();
                    if ($variant === 'nested') $pipe->multi();
                    $pipe->get($key);
                    if ($variant === 'nested') $pipe->exec();
                    /* No keys need MIGRATE: the slot is empty before ownership changes. */
                    $this->setSlotOwner($slot, $nodes, $target, $ids[$target]);
                    $this->assertTrue($nodes[$target]->set($key, 'new-owner'));
                    $before = $this->clusterSlotsCalls();
                    $exception = null;
                    try {
                        $pipe->exec();
                    } catch (RedisClusterException $e) {
                        $exception = $e;
                    }
                    $this->assertTrue($exception instanceof RedisClusterException);
                    $this->assertStringContains('redirected', $exception->getMessage());
                    $this->assertEquals($before, $this->clusterSlotsCalls());

                    if ($variant === 'atomic-between') {
                        $this->assertEquals('new-owner', $redis->get($key));
                    } else if ($variant === 'cached') {
                        $fresh = new $class(null, self::$seeds, 1, 1, false, $this->getAuth());
                        $this->assertEquals($before + 1, $this->clusterSlotsCalls());
                        $this->assertEquals('new-owner', $fresh->get($key));
                    }
                    $beforeRefresh = $this->clusterSlotsCalls();
                    $this->assertEquals(['new-owner'], $redis->pipeline()->get($key)->exec());
                    $this->assertEquals($beforeRefresh + 1, $this->clusterSlotsCalls());
                    $this->assertEquals(['new-owner'], $redis->pipeline()->get($key)->exec());
                    $this->assertEquals($beforeRefresh + 1, $this->clusterSlotsCalls());
                } finally {
                    $nodes[$target]->del($key);
                    $this->setSlotOwner($slot, $nodes, $owner, $ids[$owner]);
                    foreach ([$redis, $populator, $fresh] as $client) {
                        if ($client) $client->close();
                    }
                }
            }
        } finally {
            foreach ($nodes as $node) $node->close();
            ini_set('redis.clusters.cache_slots', $cacheSlots);
        }
    }

    public function testPipelineRealAskDoesNotRefreshRouting() {
        $class = $this->getRedisClusterClass();
        [$key, $slot] = $this->emptySlotKey('pipe-real-ask');
        $nodes = [];
        foreach ($this->redis->_masters() as $master) $nodes[] = $this->connectToNode($master);
        $ids = array_map(function ($node) { return $node->rawCommand('CLUSTER', 'MYID'); }, $nodes);
        $owner = array_search($this->redis->cluster($key, 'MYID'), $ids, true);
        $target = ($owner + 1) % count($nodes);
        $redis = new $class(null, self::$seeds, 1, 1, false, $this->getAuth());

        try {
            $this->assertTrue($nodes[$target]->rawCommand('CLUSTER', 'SETSLOT', $slot, 'IMPORTING', $ids[$owner]) !== false);
            $this->assertTrue($nodes[$owner]->rawCommand('CLUSTER', 'SETSLOT', $slot, 'MIGRATING', $ids[$target]) !== false);
            $nodes[$target]->rawCommand('ASKING');
            $this->assertTrue($nodes[$target]->set($key, 'importing-node'));
            $before = $this->clusterSlotsCalls();

            for ($attempt = 0; $attempt < 2; $attempt++) {
                $exception = null;
                try {
                    $redis->pipeline()->get($key)->get($key)->exec();
                } catch (RedisClusterException $e) {
                    $exception = $e;
                }
                $this->assertTrue($exception instanceof RedisClusterException);
                $this->assertStringContains('redirected', $exception->getMessage());
                $this->assertEquals(Redis::ATOMIC, $redis->getMode());
                $this->assertEquals($before, $this->clusterSlotsCalls());
                $this->assertEquals('importing-node', $redis->get($key));
            }
            $this->setSlotOwner($slot, $nodes, $target, $ids[$target]);
            $exception = null;
            try {
                $redis->pipeline()->get($key)->exec();
            } catch (RedisClusterException $e) {
                $exception = $e;
            }
            $this->assertTrue($exception instanceof RedisClusterException);
            $this->assertEquals(['importing-node'], $redis->pipeline()->get($key)->exec());
        } finally {
            try {
                $nodes[$target]->rawCommand('ASKING');
                $nodes[$target]->del($key);
                foreach ($nodes as $node) {
                    $this->assertTrue($node->rawCommand('CLUSTER', 'SETSLOT', $slot, 'STABLE') !== false);
                }
                $this->setSlotOwner($slot, $nodes, $owner, $ids[$owner]);
            } finally {
                foreach ($nodes as $node) $node->close();
                $redis->close();
            }
        }
    }

    public function testPipelineAskAbortsAndLeavesConnectionClean() {
        $this->assertPipelineRedirectAbortsAcrossNodes('ASK');
    }

    public function testPipelinedMultiRedirectsAbortAcrossNodes() {
        $this->assertPipelineRedirectAbortsAcrossNodes('MOVED', true);
        $this->assertPipelineRedirectAbortsAcrossNodes('ASK', true);
    }

    public function testPipelineTryAgainReturnsFalseAndContinues() {
        [$key, $control] = $this->keysOnDistinctMasters('pipe-tryagain');
        $script = "return redis.error_reply('TRYAGAIN simulated failure')";

        $this->redis->del([$key, $control]);
        $ret = $this->redis->pipeline()
            ->eval($script, [$key], 1)
            ->set($control, 'still-executed')
            ->get($control)
            ->eval($script, [$key], 1)
            ->exec();

        $this->assertEquals(
            [false, true, 'still-executed', false],
            $ret
        );
        /* Like legacy MULTI, getLastError describes the final reply only. */
        $this->assertStringContains('TRYAGAIN', $this->redis->getLastError());
        $this->assertEquals(Redis::ATOMIC, $this->redis->getMode());
        $this->assertEquals('still-executed', $this->redis->get($control));
    }

    public function testPipelineDistributedCommandErrorsPreserveResults() {
        $class = $this->getRedisClusterClass();
        if ( ! $this->minVersionCheck('6.0')) {
            $this->markTestSkipped();
        }

        $user = 'phpredis-pipeline-' . uniqid();
        $pass = uniqid('secret-', true);
        $restricted = NULL;
        $masters = $this->redis->_masters();
        $keys = [
            '{pipeA}acl-mset',
            '{pipeB}acl-mset',
            '{pipeA}acl-msetnx',
            '{pipeB}acl-msetnx',
            '{pipeA}acl-del',
            '{pipeB}acl-del',
            '{pipeA}acl-unlink',
            '{pipeB}acl-unlink',
            '{pipeA}acl-control',
        ];

        try {
            foreach ($masters as $master) {
                $this->assertTrue($this->redis->acl(
                    $master, 'SETUSER', $user, 'on', ">$pass", '~*',
                    '+@all', '-mset', '-msetnx', '-del', '-unlink'
                ));
            }

            $this->redis->del($keys);
            $this->redis->mset([
                $keys[4] => 'del-one',
                $keys[5] => 'del-two',
                $keys[6] => 'unlink-one',
                $keys[7] => 'unlink-two',
            ]);

            $restricted = new $class(
                NULL, self::$seeds, 1, 1, false, [$user, $pass]
            );

            $ret = $restricted->pipeline()
                ->mset([$keys[0] => 'one', $keys[1] => 'two'])
                ->msetnx([$keys[2] => 'one', $keys[3] => 'two'])
                ->del([$keys[4], $keys[5]])
                ->unlink([$keys[6], $keys[7]])
                ->set($keys[8], 'ok')
                ->get($keys[8])
                ->exec();

            $this->assertEquals(
                [false, [false, false], false, false, true, 'ok'],
                $ret
            );
            $this->assertEquals(
                ['del-one', 'del-two', 'unlink-one', 'unlink-two'],
                $this->redis->mget(array_slice($keys, 4, 4))
            );

            /* A command rejected while being queued in MULTI makes Redis
             * return EXECABORT.  The outer pipeline must fail without leaving
             * unread replies on the restricted connection. */
            $pipe = $restricted->pipeline();
            $pipe->multi()
                ->mset([$keys[0] => 'must-not-run'])
                ->get($keys[8])
                ->exec();

            $exception = NULL;
            try {
                $pipe->exec();
            } catch (RedisClusterException $e) {
                $exception = $e;
            }

            $this->assertTrue($exception instanceof RedisClusterException);
            $this->assertEquals(Redis::ATOMIC, $restricted->getMode());
            $this->assertFalse($this->redis->get($keys[0]));
            $this->assertEquals('ok', $restricted->get($keys[8]));

            /* Match standalone pipeline semantics when MULTI itself is
             * rejected: following buffered commands can run outside a
             * transaction.  The client must still abort and recover cleanly. */
            foreach ($masters as $master) {
                $this->assertTrue($this->redis->acl(
                    $master, 'SETUSER', $user, '-multi'
                ));
            }

            $pipe = $restricted->pipeline();
            $pipe->multi()->set($keys[0], 'ran-outside-multi')->exec();

            $exception = NULL;
            try {
                $pipe->exec();
            } catch (RedisClusterException $e) {
                $exception = $e;
            }

            $this->assertTrue($exception instanceof RedisClusterException);
            $this->assertEquals(Redis::ATOMIC, $restricted->getMode());
            $this->assertEquals(
                'ran-outside-multi', $this->redis->get($keys[0])
            );
            $this->assertEquals(
                'ran-outside-multi', $restricted->get($keys[0])
            );
        } finally {
            if ($restricted) {
                $restricted->close();
            }
            foreach ($masters as $master) {
                @$this->redis->acl($master, 'DELUSER', $user);
            }
            $this->redis->del($keys);
        }
    }

    public function testPipelineDistributedPartialKeyPermissionFailures() {
        $class = $this->getRedisClusterClass();
        if (!$this->minVersionCheck('6.0')) $this->markTestSkipped();
        [$allowed, $denied] = $this->keysOnDistinctMasters('pipe-partial-permission');
        $user = 'phpredis-partial-' . uniqid();
        $pass = uniqid('secret-', true);
        $masters = $this->redis->_masters();
        $restricted = null;
        $keys = ["$allowed:set", "$denied:set", "$allowed:nx", "$denied:nx",
                 "$allowed:del", "$denied:del", "$allowed:unlink", "$denied:unlink"];

        try {
            foreach ($masters as $master) {
                $this->assertTrue($this->redis->acl($master, 'SETUSER', $user,
                    'on', ">$pass", "~$allowed*", '+@all'));
            }
            $restricted = new $class(null, self::$seeds, 1, 1, false, [$user, $pass]);
            $this->redis->del($keys);
            /* Legacy immediate MSETNX stops on a denied fragment, but is not globally atomic. */
            $this->assertFalse($restricted->msetnx([$keys[2] => 'one', $keys[3] => 'two']));
            $this->assertEquals(['one', false], $this->redis->mget([$keys[2], $keys[3]]));
            $this->redis->del([$keys[2], $keys[3]]);
            $this->redis->mset([$keys[4] => 'allowed', $keys[5] => 'denied',
                                $keys[6] => 'allowed', $keys[7] => 'denied']);
            $this->assertEquals([false, [1, false], false, false, 'one'],
                $restricted->pipeline()
                    ->mset([$keys[0] => 'one', $keys[1] => 'two'])
                    ->msetnx([$keys[2] => 'one', $keys[3] => 'two'])
                    ->del([$keys[4], $keys[5]])->unlink([$keys[6], $keys[7]])
                    ->get($keys[0])->exec());
            $this->assertEquals(['one', false, 'one', false, false, 'denied', false, 'denied'],
                $this->redis->mget($keys));
            $this->assertEquals(['one'], $restricted->pipeline()->get($keys[0])->exec());
        } finally {
            if ($restricted) $restricted->close();
            foreach ($masters as $master) $this->redis->acl($master, 'DELUSER', $user);
            $this->redis->del($keys);
        }
    }

    public function testPipelineLastErrorMatchesLegacyMulti() {
        $key = '{pipe-last-error}key';
        $this->redis->set($key, 'not-an-integer');
        foreach ([false, true] as $errorLast) {
            $expectedError = null;
            foreach (['multi', 'pipeline'] as $mode) {
                $pipe = $this->redis->$mode();
                if ($errorLast) $pipe->get($key)->incr($key);
                else $pipe->incr($key)->get($key);
                $this->assertEquals($errorLast ? ['not-an-integer', false] : [false, 'not-an-integer'], $pipe->exec());
                if ($mode === 'multi') $expectedError = $this->redis->getLastError();
                else $this->assertEquals($expectedError, $this->redis->getLastError());
            }
        }
        $this->redis->del($key);
    }

    public function testPipelineNonTopologyFailuresDoNotRefreshRouting() {
        $key = '{pipe-no-refresh}key';
        $object = '{pipe-no-refresh}object';
        $this->redis->set($key, 'still-readable');
        $before = $this->clusterSlotsCalls();
        $this->assertEquals(['still-readable'], $this->redis->pipeline()->get($key)->exec());
        $this->assertEquals([false, 'still-readable'], $this->redis->pipeline()->hget($key, 'field')->get($key)->exec());
        $pipe = $this->redis->pipeline()->get($key);
        $this->assertFalse(@$pipe->script($key, 'EXISTS', str_repeat('0', 40)));
        $this->assertEquals(['still-readable'], $pipe->exec());

        $serializer = $this->redis->getOption(Redis::OPT_SERIALIZER);
        try {
            $this->redis->setOption(Redis::OPT_SERIALIZER, Redis::SERIALIZER_PHP);
            $this->redis->set($object, new RedisClusterPipelineReentrantControlValue());
            RedisClusterPipelineReentrantControlValue::$redis = $this->redis;
            RedisClusterPipelineReentrantControlValue::$method = 'exec';
            $exception = null;
            try {
                $this->redis->pipeline()->get($object)->get($key)->exec();
            } catch (RedisClusterException $e) {
                $exception = $e;
            }
            $this->assertTrue($exception instanceof RedisClusterException);
        } finally {
            RedisClusterPipelineReentrantControlValue::$redis = null;
            RedisClusterPipelineReentrantControlValue::$method = null;
            $this->redis->setOption(Redis::OPT_SERIALIZER, $serializer);
            $this->redis->del($object);
        }
        $this->assertEquals(['still-readable'], $this->redis->pipeline()->get($key)->exec());
        $this->assertEquals($before, $this->clusterSlotsCalls());
        $this->redis->del($key);
    }

    public function testPipelineRejectsReentrantCommandsWhileReading() {
        $class = $this->getRedisClusterClass();
        [$valueKey, $sideEffectKey] = $this->keysOnDistinctMasters('pipe-reentrant');
        $redis = new $class(
            NULL, self::$seeds, 1, .25, false, $this->getAuth()
        );
        $exception = NULL;

        $redis->setOption(Redis::OPT_SERIALIZER, Redis::SERIALIZER_PHP);
        $redis->set($valueKey, new RedisClusterPipelineReentrantValue());
        $redis->del($sideEffectKey);

        RedisClusterPipelineReentrantValue::$redis = $redis;
        RedisClusterPipelineReentrantValue::$key = $sideEffectKey;

        try {
            $redis->pipeline()->get($valueKey)->get($valueKey)->exec();
        } catch (RedisClusterException $e) {
            $exception = $e;
        } finally {
            RedisClusterPipelineReentrantValue::$redis = NULL;
            RedisClusterPipelineReentrantValue::$key = NULL;
        }

        $this->assertTrue($exception instanceof RedisClusterException);
        $this->assertStringContains(
            'RedisCluster is already executing a pipeline',
            $exception->getMessage()
        );
        $this->assertEquals(Redis::ATOMIC, $redis->getMode());
        $this->assertFalse($redis->get($sideEffectKey));
        $this->assertTrue($redis->set($sideEffectKey, 'after'));
        $this->assertEquals('after', $redis->get($sideEffectKey));
        $redis->close();
    }

    public function testPipelineRejectsSetOptionWhileReading() {
        $class = $this->getRedisClusterClass();
        $key = '{pipe-reentrant-option}value';
        $redis = new $class(
            NULL, self::$seeds, 1, .25, false, $this->getAuth()
        );
        $exception = NULL;

        $redis->setOption(Redis::OPT_SERIALIZER, Redis::SERIALIZER_PHP);
        $redis->set($key, new RedisClusterPipelineSetOptionValue());
        RedisClusterPipelineSetOptionValue::$redis = $redis;

        try {
            $redis->pipeline()->get($key)->get($key)->exec();
        } catch (RedisClusterException $e) {
            $exception = $e;
        } finally {
            RedisClusterPipelineSetOptionValue::$redis = NULL;
        }

        $this->assertTrue($exception instanceof RedisClusterException);
        $this->assertStringContains(
            'RedisCluster is already executing a pipeline',
            $exception->getMessage()
        );
        $this->assertEquals(
            Redis::SERIALIZER_PHP,
            $redis->getOption(Redis::OPT_SERIALIZER)
        );
        $this->assertEquals(Redis::ATOMIC, $redis->getMode());
        $redis->close();
    }

    public function testPipelineRejectsReentrantControlMethodsWhileReading() {
        [$key, $control] = $this->keysOnDistinctMasters('pipe-reentrant-control');

        foreach (['exec', 'discard', 'multi', 'pipeline', 'close', 'reconnect'] as $method) {
            foreach ([false, true] as $nested) {
                $redis = $this->newInstance();
                try {
                    $redis->setOption(Redis::OPT_SERIALIZER, Redis::SERIALIZER_PHP);
                    $redis->set($key, new RedisClusterPipelineReentrantControlValue());
                    $redis->set($control, 'clean');
                    RedisClusterPipelineReentrantControlValue::$redis = $redis;
                    RedisClusterPipelineReentrantControlValue::$method = $method;
                    $pipe = $redis->pipeline();
                    if ($nested) $pipe->multi();
                    $pipe->get($key)->get($key);
                    if ($nested) $pipe->exec();
                    $pipe->get($control);
                    $exception = null;
                    try {
                        $pipe->exec();
                    } catch (RedisClusterException $e) {
                        $exception = $e;
                    }
                    $this->assertTrue($exception instanceof RedisClusterException);
                    $this->assertStringContains('already executing a pipeline', $exception->getMessage());
                    $this->assertEquals(Redis::ATOMIC, $redis->getMode());
                    $this->assertEquals(['clean'], $redis->pipeline()->get($control)->exec());
                } finally {
                    RedisClusterPipelineReentrantControlValue::$redis = null;
                    RedisClusterPipelineReentrantControlValue::$method = null;
                    $redis->del([$key, $control]);
                    $redis->close();
                }
            }
        }
    }

    public function testPipelineRejectsReconstructionWithoutChangingState() {
        $key = '{pipe-reconstruct}key';
        $exception = NULL;
        $pipe = $this->redis->pipeline()->set($key, 'queued');

        try {
            $this->redis->__construct(
                NULL, self::$seeds, 1, 1, false, $this->getAuth()
            );
        } catch (RedisClusterException $e) {
            $exception = $e;
        }

        $this->assertTrue($exception instanceof RedisClusterException);
        $this->assertStringContains('pipeline is active', $exception->getMessage());
        $this->assertEquals(Redis::PIPELINE, $this->redis->getMode());
        $this->assertEquals([true, 'queued'], $pipe->get($key)->exec());
        $this->assertEquals(Redis::ATOMIC, $this->redis->getMode());
    }

    public function testPipelineRejectsWaitCommandsWithoutChangingState() {
        $commands = [
            ['wait', ['{pipe}wait', 0, 0]],
            ['waitaof', ['{pipe}waitaof', 0, 0, 0]],
        ];

        foreach ($commands as [$method, $args]) {
            $key = "{pipe-$method-reject}key";
            $exception = NULL;
            $pipe = $this->redis->pipeline()->set($key, $method);

            try {
                $this->redis->$method(...$args);
            } catch (RedisClusterException $e) {
                $exception = $e;
            }

            $this->assertTrue($exception instanceof RedisClusterException);
            $this->assertEquals(Redis::PIPELINE, $this->redis->getMode());
            $this->assertEquals([true, $method], $pipe->get($key)->exec());
            $this->assertEquals(Redis::ATOMIC, $this->redis->getMode());
        }
    }

    public function testPipelineMultiCommandErrorLeavesSocketClean() {
        $wrongType = '{pipe-tx-error}wrong-type';
        $valueKey = '{pipe-tx-error}value';
        $this->redis->set($wrongType, 'not-a-list');

        $pipe = $this->redis->pipeline();
        $pipe->multi()
            ->lpush($wrongType, 'value')
            ->set($valueKey, 'ok')
            ->get($valueKey)
            ->exec();

        $this->assertEquals([[false, true, 'ok']], $pipe->exec());
        $this->assertEquals('ok', $this->redis->get($valueKey));
    }

    public function testPipelineActivationRejectedWhileWatchIsActive() {
        $key = '{pipe-watch-reject}key';
        $other = $this->getNewInstance();
        $activations = [
            function () { return $this->redis->pipeline(); },
            function () { return $this->redis->multi(Redis::PIPELINE); },
        ];

        foreach ($activations as $i => $activate) {
            $this->redis->set($key, "before-$i");
            $this->assertTrue($this->redis->watch($key));

            $exception = NULL;
            try {
                $activate();
            } catch (RedisClusterException $e) {
                $exception = $e;
            }

            $this->assertTrue($exception instanceof RedisClusterException);
            $this->assertStringContains('WATCH is active', $exception->getMessage());
            $this->assertEquals(Redis::ATOMIC, $this->redis->getMode());

            /* Rejection must not consume WATCH or dirty the connection. */
            $other->set($key, "changed-$i");
            $this->assertEquals(
                [false],
                $this->redis->multi()->set($key, "must-not-run-$i")->exec()
            );
            $this->assertEquals("changed-$i", $this->redis->get($key));
            $this->assertEquals(Redis::ATOMIC, $this->redis->getMode());
        }

        $other->close();
    }

    public function testPipelineStartsAfterUnwatch() {
        $key = '{pipe-watch-unwatch}key';
        $exception = NULL;

        $this->redis->set($key, 'before');
        $this->assertTrue($this->redis->watch($key));

        try {
            $this->redis->pipeline();
        } catch (RedisClusterException $e) {
            $exception = $e;
        }

        $this->assertTrue($exception instanceof RedisClusterException);
        $this->assertEquals(Redis::ATOMIC, $this->redis->getMode());
        $this->assertTrue($this->redis->unwatch());
        $this->assertEquals(
            [true, 'after'],
            $this->redis->pipeline()->set($key, 'after')->get($key)->exec()
        );
    }

    public function testPipelineRejectedWithWatchesOnMultipleNodes() {
        $keys = $this->keysOnDistinctMasters('pipe-watch-node');
        $this->assertTrue($this->redis->watch($keys[0], $keys[1]));

        $exception = NULL;
        try {
            $this->redis->multi(Redis::PIPELINE);
        } catch (RedisClusterException $e) {
            $exception = $e;
        }

        $this->assertTrue($exception instanceof RedisClusterException);
        $this->assertStringContains('WATCH is active', $exception->getMessage());
        $this->assertEquals(Redis::ATOMIC, $this->redis->getMode());
        $this->assertTrue($this->redis->unwatch());
        $this->assertTrue($this->redis->set($keys[0], 'clean'));
        $this->assertEquals('clean', $this->redis->get($keys[0]));
    }

    public function testCloseDiscardsQueuedPipeline() {
        $keys = [
            '{pipe-close-a}key',
            '{pipe-close-b}key',
        ];

        $this->redis->del($keys);
        $pipe = $this->redis->pipeline()
            ->mset([$keys[0] => 'one', $keys[1] => 'two']);

        $this->assertTrue($pipe->close());
        $this->assertEquals(Redis::ATOMIC, $pipe->getMode());
        $this->assertFalse(@$pipe->exec());
        $this->assertEquals([false, false], $pipe->mget($keys));
    }

    public function testCloseDiscardsOpenPipelinedMulti() {
        $key = '{pipe-close-open-multi}key';

        $this->redis->del($key);
        $pipe = $this->redis->pipeline()->multi()->set($key, 'must-not-run');

        $this->assertTrue($pipe->close());
        $this->assertEquals(Redis::ATOMIC, $pipe->getMode());
        $this->assertFalse(@$pipe->exec());
        $this->assertFalse($pipe->get($key));
    }

    /* Cluster has no SELECT, and WATCH remains outside pipeline mode. */
    public function testReconnectDiscardsQueue() {
        $client = $this->redis;
        $key = '{reconnect-queue}key';
        $client->setOption(Redis::OPT_PREFIX, 'reconnect:');
        $client->setOption(Redis::OPT_SERIALIZER, Redis::SERIALIZER_PHP);
        try {
            foreach ([Redis::MULTI, Redis::PIPELINE, Redis::MULTI | Redis::PIPELINE] as $mode) {
                $client->set($key, ['before']);
                if ($mode === Redis::MULTI) $client->watch($key);
                $client->multi($mode & Redis::PIPELINE ? Redis::PIPELINE : Redis::MULTI);
                if ($mode === (Redis::MULTI | Redis::PIPELINE)) $client->multi();
                $client->set($key, ['queued']);

                $this->assertTrue($client->reconnect());
                $this->assertEquals(Redis::ATOMIC, $client->getMode());
                $this->assertEquals('reconnect:', $client->getOption(Redis::OPT_PREFIX));
                $this->assertEquals(Redis::SERIALIZER_PHP, $client->getOption(Redis::OPT_SERIALIZER));
                $this->assertEquals(['before'], $client->get($key));
                $this->assertTrue($client->set($key, ['after']));
                $this->assertEquals([['after']], $client->multi()->get($key)->exec());
            }
        } finally {
            $client->del($key);
            $client->setOption(Redis::OPT_PREFIX, '');
            $client->setOption(Redis::OPT_SERIALIZER, Redis::SERIALIZER_NONE);
        }
    }

    public function testReconnectDiscardsQueuedPipeline() {
        $key = '{pipe-reconnect}key';

        foreach (['pipeline', 'multi'] as $entry) {
            foreach (['plain', 'keyless-multi', 'keyed-multi', 'closed-multi'] as $block) {
                $this->redis->del($key);
                $pipe = $entry === 'pipeline'
                    ? $this->redis->pipeline() : $this->redis->multi(Redis::PIPELINE);
                if ($block === 'plain') {
                    $pipe->mset([$key => 'must-not-run'])->mget([$key]);
                } else {
                    $pipe->multi()->eval('return 1');
                    if ($block !== 'keyless-multi') $pipe->set($key, 'must-not-run');
                    if ($block === 'closed-multi') $pipe->exec();
                }

                $this->assertTrue($pipe->reconnect());
                $this->assertEquals(Redis::ATOMIC, $pipe->getMode());
                $this->assertFalse(@$pipe->exec());
                $this->assertFalse($pipe->get($key));
                $this->assertEquals([true, 'after-reconnect'],
                    $pipe->pipeline()->set($key, 'after-reconnect')->get($key)->exec());
            }
        }
        $this->redis->del($key);
    }

    public function testExecOutsideMultiPipeline() {
        $this->assertFalse(@$this->redis->exec());
    }

    public function testExecAfterPipelineMultiSlotErrorIsFalse() {
        $threw = false;

        try {
            $this->redis->pipeline()->multi()
                ->set('{pipeA}key1', '1')
                ->set('{pipeB}key2', '2');
        } catch (RedisClusterException $ex) {
            $threw = true;
        }

        $this->assertTrue($threw);
        $this->assertFalse(@$this->redis->exec());
    }

    public function testDirectedCommandsRejectUncoveredSlot() {
        if ($this->is_dragonfly)
            $this->markTestSkipped('Dragonfly does not support CLUSTER DELSLOTS');

        $class = $this->getRedisClusterClass();
        for ($i = 0; $i < 256; $i++) {
            $key = "{uncovered-directed-$i}key";
            $slot = $this->redis->cluster($key, 'KEYSLOT', $key);
            if ($this->redis->cluster($key, 'COUNTKEYSINSLOT', $slot) === 0) break;
        }
        if ($i === 256) throw new RuntimeException('Unable to find an empty slot');

        foreach ($this->redis->rawCommand($key, 'CLUSTER', 'SLOTS') as $range) {
            if ($slot >= $range[0] && $slot <= $range[1]) {
                $master = [$range[2][0], $range[2][1]];
                break;
            }
        }
        $node = $this->connectToNode($master);
        $cache = ini_get('redis.clusters.cache_slots');
        $client = null;
        $removed = false;

        try {
            ini_set('redis.clusters.cache_slots', 0);
            if ($node->rawCommand('CLUSTER', 'DELSLOTS', $slot) === false) {
                throw new RuntimeException('Unable to unassign the test slot');
            }
            $removed = true;
            /* Map from the owner so the object's slot table contains the hole. */
            $client = new $class(null, ["{$master[0]}:{$master[1]}"],
                1, 1, false, $this->getAuth());

            /* GET already has this guard; directed commands must reject the slot too. */
            $commands = [
                ['get', [$key]],
                ['ping', [$key]],
                ['echo', [$key, 'message']],
                ['info', [$key]],
                ['client', [$key, 'GETNAME']],
            ];

            foreach ([Redis::ATOMIC, Redis::MULTI] as $mode) {
                if ($mode === Redis::MULTI) $client->multi();
                foreach ($commands as [$method, $args]) {
                    $thrown = false;
                    try {
                        $client->$method(...$args);
                    } catch (RedisClusterException $e) {
                        $thrown = true;
                    }
                    $this->assertTrue($thrown);
                    $this->assertEquals($mode, $client->getMode());
                }
                /* Explicit-node routing and transaction state remain usable. */
                if ($mode === Redis::MULTI) {
                    $client->ping($master);
                    $this->assertEquals([true], $client->exec());
                } else {
                    $this->assertTrue($client->ping($master));
                }
            }
        } finally {
            if ($client) $client->close();
            if ($removed) $this->assertTrue($node->rawCommand('CLUSTER', 'ADDSLOTS', $slot) !== false);
            $node->close();
            ini_set('redis.clusters.cache_slots', $cache);
        }
    }

    public function testRandomKey() {
        $key = 'randomkey-test';
        $this->redis->set($key, 'value');

        /* Exercise every master, including an empty node, if any. */
        foreach ($this->redis->_masters() as $master) {
            $k = $this->redis->randomKey($master);
            if ($k === false) {
                $this->assertEquals(0, $this->redis->dbsize($master));
            } else {
                $this->assertKeyExists($k);
            }
        }

        /* Also exercise directing the command by key. */
        $this->assertKeyExists($this->redis->randomKey($key));
        $this->redis->del($key);
    }

    public function testEcho() {
        $this->assertEquals('hello', $this->redis->echo('echo1', 'hello'));
        $this->assertEquals('world', $this->redis->echo('echo2', 'world'));
        $this->assertEquals(' 0123 ', $this->redis->echo('echo3', " 0123 "));
    }

    public function testSortPrefix() {
        $this->redis->setOption(Redis::OPT_PREFIX, 'some-prefix:');
        $this->redis->del('some-item');
        $this->redis->sadd('some-item', 1);
        $this->redis->sadd('some-item', 2);
        $this->redis->sadd('some-item', 3);

        $this->assertEquals(['1', '2', '3'], $this->redis->sort('some-item'));

        // Kill our set/prefix
        $this->redis->del('some-item');
        $this->redis->setOption(Redis::OPT_PREFIX, '');
    }

    public function testDBSize() {
        for ($i = 0; $i < 10; $i++) {
            $key = "key:$i";
            $this->assertTrue($this->redis->flushdb($key));
            $this->redis->set($key, "val:$i");
            $this->assertEquals(1, $this->redis->dbsize($key));
        }
    }

    /* Regression test for GH #2890 */
    public function testDirectedFlushUsesMaster() {
        $masters = $this->redis->_masters();
        $this->assertArrayKey($masters, 0, 'is_array');
        $master = $masters[0];

        $this->assertTrue(
            $this->redis->setOption(
                RedisCluster::OPT_SLAVE_FAILOVER,
                RedisCluster::FAILOVER_DISTRIBUTE_SLAVES
            )
        );

        /* Should succeed being sent to the primary */
        $this->assertTrue($this->redis->flushdb($master));
        $this->assertTrue($this->redis->flushall($master));

        $this->assertTrue(
            $this->redis->setOption(
                RedisCluster::OPT_SLAVE_FAILOVER,
                RedisCluster::FAILOVER_NONE
            )
        );
    }

    /* Regression test for setting TCP_KEEPALIVE on the hostless cluster flags socket */
    public function testSetTcpKeepaliveOption() {
        $this->assertTrue(
            $this->redis->setOption(Redis::OPT_TCP_KEEPALIVE, true)
        );
    }

    /* The replicas serving $key, as [host, port] pairs */
    private function replicasForKey(string $key): array {
        $masters = $this->redis->_masters();
        $this->assertArrayKey($masters, 0, 'is_array');
        $master = $masters[0];
        $slot = $this->redis->rawCommand($master, 'cluster', 'keyslot', $key);

        $slots = $this->redis->rawCommand($master, 'cluster', 'slots');
        $this->assertIsInt($slot);
        $this->assertIsArray($slots);

        foreach ($slots as $entry) {
            $this->assertArrayKey($entry, 0, 'is_int');
            $this->assertArrayKey($entry, 1, 'is_int');

            if ($slot < $entry[0] || $slot > $entry[1])
                continue;

            /* [start, end, master, replica, ...], each node [host, port, ...] */
            return array_map(function ($node) {
                $this->assertArrayKey($node, 0, 'is_string');
                $this->assertArrayKey($node, 1, 'is_int');
                return [$node[0], $node[1]];
            }, array_slice($entry, 3));
        }

        return [];
    }

    /* Directed RedisCluster commands can only address a node that owns slots,
     * so talk to a replica over a plain Redis connection instead. */
    private function connectToNode(array $node) {
        $class = $this->getRedisClass();
        $redis = new $class(['host' => $node[0], 'port' => $node[1]]);

        if ($this->getAuth())
            $this->assertTrue($redis->auth($this->getAuth()));

        return $redis;
    }

    /* The number of MOVED replies the passed nodes have sent */
    private function movedCount(array $nodes): int {
        $count = 0;

        foreach ($nodes as $node) {
            $info = $node->info('errorstats');

            if (preg_match('/count=(\d+)/', $info['errorstat_MOVED'] ?? '', $match))
                $count += (int)$match[1];
        }

        return $count;
    }

    /* A replica that hangs up on us is reconnected transparently, but the
     * READONLY we sent doesn't survive the new connection, so we have to send
     * it again or the replica answers MOVED to every read we send it. */
    public function testReplicaReadonlyResentAfterReconnect() {
        $class = $this->getRedisClusterClass();
        if ( ! $this->minVersionCheck('6.2.0'))
            $this->markTestSkipped('INFO ERRORSTATS requires Redis >= 6.2.0');

        $key = 'readonly-reconnect';

        if ( ! ($replicas = $this->replicasForKey($key)))
            $this->markTestSkipped("No replicas serving '$key'");

        $nodes = array_map([$this, 'connectToNode'], $replicas);

        /* Without READONLY every read bounces on MOVED until the redirection
         * loop gives up after timeout + read_timeout, so keep those short or a
         * regression takes the default 60 seconds per read to surface. */
        $client = new $class(NULL, self::$seeds, 1, 1, false, $this->getAuth());
        $client->setOption(RedisCluster::OPT_SLAVE_FAILOVER,
                           RedisCluster::FAILOVER_DISTRIBUTE_SLAVES);

        $this->assertTrue($client->set($key, 'bar'));

        /* Replication is asynchronous, so make sure every replica has the
         * value before we start reading from them */
        $this->assertEquals(count($nodes),
                            $client->rawCommand($key, 'wait', count($nodes), 1000));

        /* Reads are distributed at random, so make enough of them that we're
         * almost certainly connected to every replica */
        $reads = 10 * count($nodes);

        for ($i = 0; $i < $reads; $i++)
            $this->assertEquals('bar', $client->get($key));

        $moved = $this->movedCount($nodes);

        /* CLIENT KILL skips the connection it's issued on, which is ours */
        foreach ($nodes as $node)
            $this->assertGT(0, $node->rawCommand('client', 'kill', 'type', 'normal'));

        /* Give the close time to reach us, so we detect it before we send
         * rather than while waiting for a reply */
        usleep(100000);

        for ($i = 0; $i < $reads; $i++)
            $this->assertEquals('bar', $client->get($key));

        /* Reconnecting cost us nothing if we sent READONLY again */
        $this->assertEquals($moved, $this->movedCount($nodes));

        $client->del($key);
    }

    public function testReconnectReplicas() {
        $key = uniqid('explicit-reconnect-replica:', true);
        if (!($replicas = $this->replicasForKey($key)))
            $this->markTestSkipped('Requires replicas');

        $nodes = array_map([$this, 'connectToNode'], $replicas);
        $class = $this->getRedisClusterClass();
        $client = new $class(NULL, self::$seeds, 1, 1, false, $this->getAuth());
        $client->setOption(RedisCluster::OPT_SLAVE_FAILOVER,
                           RedisCluster::FAILOVER_DISTRIBUTE_SLAVES);
        try {
            $this->assertTrue($client->set($key, 'value'));
            $this->assertEquals(count($nodes), $client->rawCommand($key, 'WAIT', count($nodes), 1000));
            $baseline = [];
            foreach ($nodes as $i => $node)
                $baseline[$i] = array_column($node->client('list'), 'id');
            for ($i = 0; $i < 10 * count($nodes); $i++)
                $this->assertEquals('value', $client->get($key));
            $connected = [];
            foreach ($nodes as $i => $node)
                $connected[$i] = array_column($node->client('list'), 'id');

            $this->assertTrue($client->reconnect());
            foreach ($nodes as $i => $node) {
                $now = array_column($node->client('list'), 'id');
                $old = array_diff($connected[$i], $baseline[$i]);
                $this->assertEquals([], array_values(array_intersect($old, $now)));
                $this->assertEquals(count($old), count(array_diff($now, $connected[$i])));
            }
            $moved = $this->movedCount($nodes);
            for ($i = 0; $i < 10 * count($nodes); $i++)
                $this->assertEquals('value', $client->get($key));
            $this->assertEquals($moved, $this->movedCount($nodes));
        } finally {
            $client->del($key);
            $client->close();
            foreach ($nodes as $node) $node->close();
        }
    }

    /* Regression test for directed commands in MULTI mode */
    public function testDirectedCommandsInMulti() {
        if ($this->is_dragonfly)
            $this->markTestSkipped('Dragonfly does not allow FLUSHDB/FLUSHALL in MULTI');

        $key = __METHOD__;

        $result = $this->redis
            ->multi()
            ->flushdb($key)
            ->dbsize($key)
            ->flushall($key)
            ->exec();

        $this->assertIsArray($result, 3);
        $this->assertArrayKeyEquals($result, 0, true);
        $this->assertArrayKey($result, 1, 'is_int');
        $this->assertArrayKeyEquals($result, 2, true);
    }

    public function testInfo() {
        $fields = [
            "redis_version", "arch_bits", "uptime_in_seconds", "uptime_in_days",
            "connected_clients", "connected_slaves", "used_memory",
            "total_connections_received", "total_commands_processed",
            "role"
        ];

        for ($i = 0; $i < 3; $i++) {
            $info = $this->redis->info($i);
            foreach ($fields as $field) {
                $this->assertArrayKey($info, $field);
            }
        }
    }

    public function testClient() {
        $key = 'key-' . rand(1, 100);

        $this->assertTrue($this->redis->client($key, 'setname', 'cluster_tests'));

        $clients = $this->redis->client($key, 'list');
        $this->assertIsArray($clients);

        /* Find us in the list */
        $addr = NULL;
        foreach ($clients as $client) {
            $this->assertArrayKey($client, 'name');
            $this->assertArrayKey($client, 'addr', 'is_string');

            if ($client['name'] == 'cluster_tests') {
                $addr = $client['addr'];
                break;
            }
        }

        /* We should be in there */
        $this->assertIsString($addr);

        // shortcut: resume self-kill coverage when Dragonfly replies before closing the connection.
        if ($this->is_dragonfly)
            return;

        /* Kill our own client! */
        $this->assertTrue($this->redis->client($key, 'kill', $addr));

        /* Do not return a connection awaiting the server's close to the pool. */
        $this->redis->close();
    }

    public function testTime() {
        $time = $this->redis->time(uniqid());
        $this->assertIsArray($time, 2);
        foreach ([0, 1] as $key) {
            $this->assertArrayKey($time, $key, function ($value) {
                return (is_string($value) || ($this->is_dragonfly && is_int($value))) &&
                       preg_match('/^[0-9]+$/D', $value);
            });
        }
    }

    public function testExpireAt() {
        $this->redis->del('key');
        $this->redis->set('key', 'value');

        $now = $this->redis->time('key');
        $this->assertArrayKey($now, 0, 'is_numeric');
        $this->assertTrue($this->redis->expireAt('key', $now[0] + 10));
        $this->assertLTE(10, $this->redis->ttl('key'));

        $this->redis->del('key');
    }

    public function testScan() {
        $key_count = 0;
        $scan_count = 0;

        /* Have scan retry for us */
        $this->redis->setOption(Redis::OPT_SCAN, Redis::SCAN_RETRY);

        /* Iterate over our masters, scanning each one */
        foreach ($this->redis->_masters() as $master) {
            /* Grab the number of keys we have */
            $key_count += $this->redis->dbsize($master);

            /* Scan the keys here */
            $it = NULL;
            while ($keys = $this->redis->scan($it, $master)) {
                $scan_count += count($keys);
            }
        }

        /* Our total key count should match */
        $this->assertEquals($scan_count, $key_count);
    }

    public function testScanPrefix() {
        $prefixes = ['prefix-a:', 'prefix-b:'];
        $id = uniqid();

        $arr_keys = [];
        foreach ($prefixes as $prefix) {
            $this->redis->setOption(Redis::OPT_PREFIX, $prefix);
            $this->redis->set($id, "LOLWUT");
            $arr_keys[$prefix] = $id;
        }

        $this->redis->setOption(Redis::OPT_SCAN, Redis::SCAN_RETRY);
        $this->redis->setOption(Redis::OPT_SCAN, Redis::SCAN_PREFIX);

        foreach ($prefixes as $prefix) {
            $prefix_keys = [];
            $this->redis->setOption(Redis::OPT_PREFIX, $prefix);

            foreach ($this->redis->_masters() as $master) {
                $it = NULL;
                while ($keys = $this->redis->scan($it, $master, "*$id*")) {
                    foreach ($keys as $key) {
                        $prefix_keys[$prefix] = $key;
                    }
                }
            }

            $this->assertIsArray($prefix_keys, 1);
            $this->assertArrayKey($prefix_keys, $prefix);
        }

        $this->redis->setOption(Redis::OPT_SCAN, Redis::SCAN_NOPREFIX);

        $scan_keys = [];

        foreach ($this->redis->_masters() as $master) {
            $it = NULL;
            while ($keys = $this->redis->scan($it, $master, "*$id*")) {
                foreach ($keys as $key) {
                    $scan_keys[] = $key;
                }
            }
        }

        /* We should now have both prefixes' keys */
        foreach ($arr_keys as $prefix => $id) {
            $this->assertInArray("{$prefix}{$id}", $scan_keys);
        }
    }

    public function testScanPrefixEmptyPattern() {
        $prefix = uniqid('scan-prefix:');
        $this->redis->setOption(Redis::OPT_PREFIX, $prefix);
        $this->redis->setOption(Redis::OPT_SCAN, Redis::SCAN_PREFIX);
        $this->redis->setOption(Redis::OPT_SCAN, Redis::SCAN_RETRY);

        $this->redis->hSet('hash', $prefix, 'value');
        $this->redis->sAdd('set', $prefix);
        $this->redis->zAdd('zset', 1, $prefix);
        $this->redis->set('', 'value');

        foreach (['hscan' => ['hash', [$prefix => 'value']],
                  'sscan' => ['set', [$prefix]],
                  'zscan' => ['zset', [$prefix => 1.0]],
                  'scan' => ['', [$prefix]]] as $method => [$key, $expected]) {
            foreach ([[], [null], ['']] as $pattern) {
                $it = null;
                $actual = $method === 'scan'
                    ? $this->redis->scan($it, $key, ...$pattern)
                    : $this->redis->$method($key, $it, ...$pattern);
                $this->assertEquals($expected, $actual);
            }
        }

        foreach (['hash', 'set', 'zset', ''] as $key) {
            $this->redis->del($key);
        }
    }

    // Run some simple tests against the PUBSUB command.  This is problematic, as we
    // can't be sure what's going on in the instance, but we can do some things.
    public function testPubSub() {
        // PUBSUB CHANNELS ...
        $result = $this->redis->pubsub("somekey", "channels", "*");
        $this->assertIsArray($result);
        $result = $this->redis->pubsub("somekey", "channels");
        $this->assertIsArray($result);

        // PUBSUB NUMSUB

        $c1 = '{pubsub}-' . rand(1, 100);
        $c2 = '{pubsub}-' . rand(1, 100);

        $result = $this->redis->pubsub("{pubsub}", "numsub", $c1, $c2);

        $this->assertEquals([$c1, 0, $c2, 0], $result);

        // PUBSUB NUMPAT
        $result = $this->redis->pubsub("somekey", "numpat");
        $this->assertIsInt($result);

        // Invalid call
        $this->assertFalse($this->redis->pubsub("somekey", "notacommand"));
    }

    /* Unlike Redis proper, MsetNX won't always totally fail if all keys can't
     * be set, but rather will only fail per-node when that is the case */
    public function testMSetNX() {
        /* All of these keys should get set */
        $this->redis->del('x', 'y', 'z');
        $ret = $this->redis->msetnx(['x'=>'a', 'y'=>'b', 'z'=>'c']);
        $this->assertIsArray($ret);
        $this->assertEquals(array_sum($ret),count($ret));

        /* Delete one key */
        $this->redis->del('x');
        $ret = $this->redis->msetnx(['x'=>'a', 'y'=>'b', 'z'=>'c']);
        $this->assertIsArray($ret);
        $this->assertEquals(1, array_sum($ret));

        $this->assertFalse($this->redis->msetnx([])); // set ø → FALSE
    }

    public function testMultiKeyConversion() {
        foreach (['', 'key-conversion:'] as $prefix) {
            foreach (['del', 'unlink', 'mget'] as $method) {
                foreach ($method === 'mget' ? [false] : [false, true] as $variadic) {
                    foreach ([false, true] as $multi) {
                        // MULTI requires keys on each node to share a slot.
                        $this->redis->setOption(Redis::OPT_PREFIX, ($multi ? '{key-conversion}:' : '') . $prefix);
                        $object = new class {
                            public $tag = '{key-conversion}:object';
                            public function __toString(): string { return $this->tag; }
                        };
                        $number = 123;
                        $array = explode(',', 'a,b');
                        $keys = ['{key-conversion}:first', $object, &$number, $array];
                        $strings = ['{key-conversion}:first', $object->tag, '123', 'Array'];
                        foreach ($strings as $key)
                            $this->assertTrue($this->redis->set($key, 'value'));

                        if ($multi) $this->redis->multi();
                        // Nested arrays retain PHP's usual array-to-string warning.
                        $result = $variadic ? @$this->redis->$method(...$keys)
                                            : @$this->redis->$method($keys);
                        if ($multi) {
                            $this->assertEquals($this->redis, $result);
                            $result = $this->redis->exec()[0];
                        }
                        $this->assertEquals($method === 'mget' ? array_fill(0, 4, 'value') : 4, $result);
                        $this->assertEquals('{key-conversion}:object', $object->tag);
                        $this->assertEquals($object, $keys[1]);
                        $this->assertEquals(123, $number);
                        $this->assertEquals(123, $keys[2]);
                        $this->assertEquals(['a', 'b'], $keys[3]);
                        $this->assertEquals(['a', 'b'], $array);
                        $this->redis->del($strings);
                    }
                }
            }
        }
    }

    public function testMultiKeyConversionFailure() {
        foreach (['del', 'unlink', 'mget'] as $method) {
            foreach ($method === 'mget' ? [false] : [false, true] as $variadic) {
                foreach ([0, 1, 2] as $position) {
                    foreach ([null, 'exec', 'discard'] as $finish) {
                        foreach ([[new stdClass, Error::class], [new class {
                            public $tag;
                            public function __toString(): string {
                                throw new Exception('key conversion failed');
                            }
                        }, Exception::class], [['x'], ErrorException::class]] as [$value, $exception]) {
                            $keys = ['{a}:conversion-1', '{b}:conversion-2', '{a}:conversion-3'];
                            $keys[$position] = $value;
                            $error = null;
                            if ($finish !== null) $this->redis->multi();
                            try {
                                $variadic ? $this->redis->$method(...$keys) : $this->redis->$method($keys);
                            } catch (Throwable $ex) {
                                $error = $ex;
                            }
                            $this->assertEquals($exception, $error === null ? null : get_class($error));
                            $this->assertEquals($value, $keys[$position]);
                            if (is_object($value)) {
                                $value->tag = 'still alive';
                                $this->assertEquals('still alive', $value->tag);
                            }
                            if ($finish !== null)
                                $this->assertEquals($finish === 'exec' ? [] : true, $this->redis->$finish());
                        }
                    }
                }
            }
        }
    }

    public function testDistributedMultiFailure() {
        if ( ! $this->minVersionCheck('6.0'))
            $this->markTestSkipped();

        $allowed = '{' . __METHOD__ . ':0}';
        $node = $this->redis->rawCommand($allowed, 'CLUSTER', 'MYID');
        for ($i = 1; $i < 1000; $i++) {
            $denied = '{' . __METHOD__ . ":$i}";
            if ($this->redis->rawCommand($denied, 'CLUSTER', 'MYID') !== $node)
                break;
        }
        if ($i == 1000)
            $this->markTestSkipped('Requires two cluster masters');

        $user = uniqid('phpredis-multi-');
        $prefix = $user . ':';
        $class = $this->getRedisClusterClass();
        try {
            foreach ($this->redis->_masters() as $master) {
                $this->assertTrue($this->redis->acl($master, 'SETUSER', $user,
                    'on', '>' . $user, '+@all', '~' . $prefix . $allowed . '*'));
            }

            foreach (['del', 'unlink', 'mget', 'mset', 'msetnx'] as $method) {
                $args = in_array($method, ['mset', 'msetnx'])
                    ? [$allowed => 'value', $denied => 'value', $allowed . ':tail' => 'value']
                    : [$allowed, $denied, $allowed . ':tail'];

                foreach (['exec', 'discard', null] as $finish) {
                    $redis = new $class(NULL, self::$seeds, 2, 2, false, [$user, $user]);
                    $redis->setOption(Redis::OPT_PREFIX, $prefix);
                    $redis->setOption(Redis::OPT_SERIALIZER, Redis::SERIALIZER_PHP);
                    $redis->multi();
                    // The first node queues a batch before the second node rejects its key.
                    $this->assertFalse($redis->$method($args));
                    $this->assertStringContains('NOPERM', $redis->getLastError());
                    if ($finish !== null)
                        $this->assertEquals($finish === 'exec' ? [] : true, $redis->$finish());
                    unset($redis);
                }
            }
        } finally {
            unset($redis);
            foreach ($this->redis->_masters() as $master) {
                $this->redis->acl($master, 'DELUSER', $user);
            }
            $this->redis->del($prefix . $allowed, $prefix . $denied, $prefix . $allowed . ':tail');
        }
    }

    public function testWatchMultipleSlotsOnSameNode() {
        $key = uniqid('watch-slots:', true);
        $slot = $this->redis->cluster($key, 'KEYSLOT', $key);
        $node = $this->redis->cluster($key, 'MYID');
        for ($i = 0; $i < 1000; $i++) {
            $other_key = "$key:$i";
            if ($this->redis->cluster($other_key, 'KEYSLOT', $other_key) !== $slot &&
                $this->redis->cluster($other_key, 'MYID') === $node)
                break;
        }
        $this->assertLT(1000, $i);

        $client = $this->newInstance();
        $client->setOption(Redis::OPT_READ_TIMEOUT, 1);
        try {
            $this->assertTrue($client->watch($other_key));
            // PING routes by slot without adding a second keyed command to Redis's transaction.
            $client->multi()->ping($key)->get($other_key);
            $this->redis->set($other_key, 'changed');
            $this->assertEquals([false, false], $client->exec());
            $this->assertEquals(['changed'], $client->multi()->get($other_key)->exec());
        } finally {
            $client->close();
            $this->redis->del($key, $other_key);
        }
    }

    public function testDistributedMultiResults() {
        foreach ([['{a}:1', '{a}:2'], ['{a}:1', '{b}:2', '{a}:3']] as $keys) {
            $values = array_fill_keys($keys, 'value');
            $calls = [
                ['mset', $values, true],
                ['mget', $keys, array_values($values)],
                ['msetnx', $values, array_fill(0, count($keys), 0)],
                ['del', $keys, count($keys)],
                ['msetnx', $values, array_fill(0, count($keys), 1)],
                ['unlink', $keys, count($keys)],
            ];

            foreach ([false, true] as $multi) {
                $this->redis->del($keys);
                if ($multi) $this->redis->multi();
                foreach ($calls as [$method, $args, $expected]) {
                    $result = $this->redis->$method($args);
                    $this->assertEquals($multi ? $this->redis : $expected, $result);
                }
                if ($multi)
                    $this->assertEquals(array_column($calls, 2), $this->redis->exec());
            }

            $this->redis->multi();
            foreach ($calls as [$method, $args]) {
                $this->redis->$method($args);
            }
            $this->assertTrue($this->redis->discard());
            $this->assertEquals(array_fill(0, count($keys), false), $this->redis->mget($keys));

            $this->redis->watch(...$keys);
            $this->redis->multi();
            foreach ($calls as [$method, $args]) {
                $this->redis->$method($args);
            }
            $other = $this->newInstance();
            $other->mset($values);
            $result = $this->redis->exec();
            $this->assertIsArray($result);
            $this->assertEquals(array_fill(0, count($result), false), $result);
            $this->redis->del($keys);
        }
    }

    /* Slowlog needs to take a key or [ip, port], to direct it to a node */
    public function testSlowlog() {
        $key = uniqid() . '-' . rand(1, 1000);

        $this->assertIsArray($this->redis->slowlog($key, 'get'));
        $this->assertIsArray($this->redis->slowlog($key, 'get', 10));
        $this->assertIsInt($this->redis->slowlog($key, 'len'));
        $this->assertTrue($this->redis->slowlog($key, 'reset'));
        $this->assertFalse(@$this->redis->slowlog($key, 'notvalid'));
    }

    /* INFO COMMANDSTATS requires a key or ip:port for node direction */
    public function testInfoCommandStats() {
        $info = $this->redis->info(uniqid(), "COMMANDSTATS");

        $this->assertIsArray($info);
        foreach ($info as $k => $value) {
            if ($this->is_dragonfly && strpos($k, 'unknown_') === 0)
                continue;

            $this->assertStringContains('cmdstat_', $k);
        }
    }

    /* RedisCluster will always respond with an array, even if transactions
     * failed, because the commands could be coming from multiple nodes */
    public function testFailedTransactions() {
        $this->redis->set('x', 42);

        // failed transaction
        $this->redis->watch('x');

        $r = $this->newInstance(); // new instance, modifying `x'.
        $r->incr('x');

        // This transaction should fail because the other client changed 'x'
        $ret = $this->redis->multi()->get('x')->exec();
        $this->assertEquals([false], $ret);
        // watch and unwatch
        $this->redis->watch('x');
        $r->incr('x'); // other instance
        $this->redis->unwatch(); // cancel transaction watch

        // This should succeed as the watch has been cancelled
        $ret = $this->redis->multi()->get('x')->exec();
        $this->assertEquals(['44'], $ret);
    }

    /* UNWATCH cannot be issued after entering MULTI mode */
    public function testUnwatchInMulti() {
        $key = __METHOD__;

        $this->redis->multi()->set($key, 'value');
        $this->assertFalse(@$this->redis->unwatch());
        $this->assertEquals([true], $this->redis->exec());
    }

    public function testDiscard() {
        $this->redis->multi();
        $this->redis->set('pipecount', 'over9000');
        $this->redis->get('pipecount');

        $this->assertTrue($this->redis->discard());
    }

    /* RedisCluster::script() is a 'raw' command, which requires a key such that
     * we can direct it to a given node */
    public function testScript() {
        $key = uniqid() . '-' . rand(1, 1000);

        // Flush any scripts we have
        $this->assertTrue($this->redis->script($key, 'flush'));

        // Silly scripts to test against
        $s1_src = 'return 1';
        $s1_sha = sha1($s1_src);
        $s2_src = 'return 2';
        $s2_sha = sha1($s2_src);
        $s3_src = 'return 3';
        $s3_sha = sha1($s3_src);

        // None should exist
        $result = $this->redis->script($key, 'exists', $s1_sha, $s2_sha, $s3_sha);
        $this->assertIsArray($result, 3);
        $this->assertTrue(is_array($result) && count(array_filter($result)) == 0);

        // Load them up
        $this->assertEquals($s1_sha, $this->redis->script($key, 'load', $s1_src));
        $this->assertEquals($s2_sha, $this->redis->script($key, 'load', $s2_src));
        $this->assertEquals($s3_sha, $this->redis->script($key, 'load', $s3_src));

        // They should all exist
        $result = $this->redis->script($key, 'exists', $s1_sha, $s2_sha, $s3_sha);
        $this->assertTrue(is_array($result) && count(array_filter($result)) == 3);
    }

    /* RedisCluster::EVALSHA needs a 'key' to let us know which node we want to
     * direct the command at */
    public function testEvalSHA() {
        $key = uniqid() . '-' . rand(1, 1000);

        // Flush any loaded scripts
        $this->redis->script($key, 'flush');

        // Non existent script (but proper sha1), and a random (not) sha1 string
        $this->assertFalse($this->redis->evalsha(sha1(uniqid()),[$key], 1));
        $this->assertFalse($this->redis->evalsha('some-random-data', [$key], 1));

        // Load a script
        $cb  = uniqid(); // To ensure the script is new
        $scr = "local cb='$cb' return 1";
        $sha = sha1($scr);

        // Run it when it doesn't exist, run it with eval, and then run it with sha1
        $this->assertFalse($this->redis->evalsha($scr,[$key], 1));
        $this->assertEquals(1, $this->redis->eval($scr,[$key], 1));
        $this->assertEquals(1, $this->redis->evalsha($sha,[$key], 1));
    }

    public function testEvalBulkResponse() {
        $key1 = uniqid() . '-' . rand(1, 1000) . '{hash}';
        $key2 = uniqid() . '-' . rand(1, 1000) . '{hash}';

        $this->redis->script($key1, 'flush');
        $this->redis->script($key2, 'flush');

        $scr = "return {KEYS[1],KEYS[2]}";

        $result = $this->redis->eval($scr,[$key1, $key2], 2);

        $this->assertEquals([$key1, $key2], $result);
    }

    public function testEvalBulkResponseMulti() {
        $key1 = uniqid() . '-' . rand(1, 1000) . '{hash}';
        $key2 = uniqid() . '-' . rand(1, 1000) . '{hash}';

        $this->redis->script($key1, 'flush');
        $this->redis->script($key2, 'flush');

        $scr = "return {KEYS[1],KEYS[2]}";

        $this->redis->multi();
        $this->redis->eval($scr, [$key1, $key2], 2);

        $result = $this->redis->exec();

        $this->assertEquals([[$key1, $key2]], $result);
    }

    public function testEvalBulkEmptyResponse() {
        $key1 = uniqid() . '-' . rand(1, 1000) . '{hash}';
        $key2 = uniqid() . '-' . rand(1, 1000) . '{hash}';

        $this->redis->script($key1, 'flush');
        $this->redis->script($key2, 'flush');

        $scr = "for _,key in ipairs(KEYS) do redis.call('SET', key, 'value') end";

        $result = $this->redis->eval($scr, [$key1, $key2], 2);

        $this->assertNull($result);
    }

    public function testEvalBulkEmptyResponseMulti() {
        $key1 = uniqid() . '-' . rand(1, 1000) . '{hash}';
        $key2 = uniqid() . '-' . rand(1, 1000) . '{hash}';

        $this->redis->script($key1, 'flush');
        $this->redis->script($key2, 'flush');

        $scr = "for _,key in ipairs(KEYS) do redis.call('SET', key, 'value') end";

        $this->redis->multi();
        $this->redis->eval($scr, [$key1, $key2], 2);
        $result = $this->redis->exec();

        $this->assertNull($result[0]);
    }

    private function requireFunctions() {
        if ($this->is_dragonfly)
            $this->markTestSkipped('Dragonfly does not support Redis function libraries');

        if ( ! $this->minVersionCheck('7.0') || ! $this->haveCommand('FUNCTION'))
            $this->markTestSkipped();
    }

    /* RedisCluster has no FUNCTION method, so load the library on every master
     * through rawCommand() */
    private function loadFunctionLibrary(string $name, string $body) {
        foreach ($this->redis->_masters() as $master) {
            $this->assertEquals($name, $this->redis->rawCommand($master, 'FUNCTION', 'LOAD',
                                                               'REPLACE', "#!lua name=$name\n$body"));
        }
    }

    private function deleteFunctionLibrary(string $name) {
        foreach ($this->redis->_masters() as $master)
            $this->redis->rawCommand($master, 'FUNCTION', 'DELETE', $name);
    }

    /* FCALL and FCALL_RO are routed by their first key, or to any node when
     * they have none */
    public function testFunction() {
        $this->requireFunctions();

        $keys = [];
        for ($i = 0; $i < 10; $i++)
            $keys[] = uniqid("fcall:$i:", true);

        try {
            $this->loadFunctionLibrary('phpredis_test_fcall',
                "redis.register_function('phpredis_test_fcall_get', " .
                "function(keys) return redis.call('GET', keys[1]) end)\n" .
                "redis.register_function{function_name='phpredis_test_fcall_get_ro', flags={'no-writes'}, " .
                "callback=function(keys) return redis.call('GET', keys[1]) end}\n" .
                "redis.register_function{function_name='phpredis_test_fcall_echo', flags={'no-writes'}, " .
                "callback=function(keys, args) return args[1] end}");

            foreach ($keys as $key) {
                $this->assertTrue($this->redis->set($key, "value:$key"));
                $this->assertEquals("value:$key", $this->redis->fcall('phpredis_test_fcall_get', [$key]));
                $this->assertEquals("value:$key", $this->redis->fcall_ro('phpredis_test_fcall_get_ro', [$key]));
            }

            $this->assertEquals('foo', $this->redis->fcall('phpredis_test_fcall_echo', [], ['foo']));
            $this->assertEquals('foo', $this->redis->fcall_ro('phpredis_test_fcall_echo', [], ['foo']));
            $this->assertFalse(@$this->redis->fcall('phpredis_test_fcall_get', ['{a}:key', '{b}:key']));
        } finally {
            $this->redis->del($keys);
            $this->deleteFunctionLibrary('phpredis_test_fcall');
        }
    }

    /* FCALL_RO may be served by a replica, FCALL never is */
    public function testFunctionReadonlyRouting() {
        $this->requireFunctions();

        $key = '{fcall-ro-routing}:key';
        if ( ! ($replicas = $this->replicasForKey($key)))
            $this->markTestSkipped('Requires replicas');

        $nodes = array_map([$this, 'connectToNode'], $replicas);
        $calls = function (string $command) use ($nodes) {
            $count = 0;
            foreach ($nodes as $node) {
                $stats = $node->info('commandstats');
                if (preg_match('/calls=(\d+)/', $stats["cmdstat_$command"] ?? '', $match))
                    $count += (int)$match[1];
            }
            return $count;
        };

        $previous = $this->redis->getOption(RedisCluster::OPT_SLAVE_FAILOVER);
        try {
            $this->loadFunctionLibrary('phpredis_test_fcall_ro',
                "redis.register_function{function_name='phpredis_test_fcall_peek', flags={'no-writes'}, " .
                "callback=function(keys) return redis.call('GET', keys[1]) end}");

            /* The library and the value reach the replicas asynchronously */
            $this->assertTrue($this->redis->set($key, 'value'));
            $this->assertEquals(count($replicas),
                $this->redis->rawCommand($key, 'WAIT', count($replicas), 1000));

            $this->redis->setOption(RedisCluster::OPT_SLAVE_FAILOVER,
                                    RedisCluster::FAILOVER_DISTRIBUTE_SLAVES);
            $before = [$calls('fcall_ro'), $calls('fcall')];
            $this->assertEquals('value', $this->redis->fcall_ro('phpredis_test_fcall_peek', [$key]));
            $this->assertEquals('value', $this->redis->fcall('phpredis_test_fcall_peek', [$key]));
            $this->assertEquals([$before[0] + 1, $before[1]], [$calls('fcall_ro'), $calls('fcall')]);
        } finally {
            $this->redis->setOption(RedisCluster::OPT_SLAVE_FAILOVER, $previous);
            $this->redis->del($key);
            $this->deleteFunctionLibrary('phpredis_test_fcall_ro');
            foreach ($nodes as $node) $node->close();
        }
    }

    /* Cluster specific introspection stuff */
    public function testIntrospection() {
        $primaries = $this->redis->_masters();
        $this->assertIsArray($primaries);

        foreach ($primaries as [$host, $port]) {
            $this->assertIsString($host);
            $this->assertIsInt($port);
        }
    }

    protected function keyTypeToString($key_type) {
        switch ($key_type) {
            case Redis::REDIS_STRING:
                return "string";
            case Redis::REDIS_SET:
                return "set";
            case Redis::REDIS_LIST:
                return "list";
            case Redis::REDIS_ZSET:
                return "zset";
            case Redis::REDIS_HASH:
                return "hash";
            case Redis::REDIS_STREAM:
                return "stream";
            case Redis::REDIS_VECTORSET:
                return "vectorset";
            default:
                return "unknown($key_type)";
        }

    }

    protected function genKeyName($key_index, $key_type) {
        return sprintf('%s-%s', $this->keyTypeToString($key_type), $key_index);
    }

    protected function setKeyVals($key_index, $key_type, &$arr_ref) {
        $key = $this->genKeyName($key_index, $key_type);

        $this->redis->del($key);

        switch ($key_type) {
            case Redis::REDIS_STRING:
                $value = "$key-value";
                $this->redis->set($key, $value);
                break;
            case Redis::REDIS_SET:
                $value = [
                    "$key-mem1", "$key-mem2", "$key-mem3",
                    "$key-mem4", "$key-mem5", "$key-mem6"
                ];
                $args = $value;
                array_unshift($args, $key);
                call_user_func_array([$this->redis, 'sadd'], $args);
                break;
            case Redis::REDIS_HASH:
                $value = [
                    "$key-mem1" => "$key-val1",
                    "$key-mem2" => "$key-val2",
                    "$key-mem3" => "$key-val3"
                ];
                $this->redis->hmset($key, $value);
                break;
            case Redis::REDIS_LIST:
                $value = [
                    "$key-ele1", "$key-ele2", "$key-ele3",
                    "$key-ele4", "$key-ele5", "$key-ele6"
                ];
                $args = $value;
                array_unshift($args, $key);
                call_user_func_array([$this->redis, 'rpush'], $args);
                break;
            case Redis::REDIS_ZSET:
                $score = 1;
                $value = [
                    "$key-mem1" => 1, "$key-mem2" => 2,
                    "$key-mem3" => 3, "$key-mem4" => 4
                ];
                foreach ($value as $mem => $score) {
                    $this->redis->zadd($key, $score, $mem);
                }
                break;
        }

        /* Update our reference array so we can verify values */
        $arr_ref[$key] = $value;

        return $key;
    }

    /* Verify that our ZSET values are identical */
    protected function checkZSetEquality($a, $b) {
        $this->assertIsArray($b);

        $this->assertEqualsCanonicalizing(array_map('floatval', $a), $b, true);
    }

    protected function checkKeyValue($key, $key_type, $value) {
        switch ($key_type) {
            case Redis::REDIS_STRING:
                $this->assertEquals($value, $this->redis->get($key));
                break;
            case Redis::REDIS_SET:
                $this->assertEqualsCanonicalizing($value, $this->redis->sMembers($key));
                break;
            case Redis::REDIS_LIST:
                $this->assertEquals($value, $this->redis->lrange($key, 0, -1));
                break;
            case Redis::REDIS_HASH:
                $this->assertEqualsCanonicalizing($value, $this->redis->hgetall($key), true);
                break;
            case Redis::REDIS_ZSET:
                $this->checkZSetEquality($value, $this->redis->zrange($key, 0, -1, true));
                break;
            default:
                throw new Exception("Unknown type " . $key_type);
        }
    }

    public function testAskTargetsDoNotBecomeMasters() {
        if ($this->getRedisClusterClass() !== RedisCluster::class)
            $this->markTestSkipped('Exercises PhpRedis ASK node bookkeeping');
        if (!function_exists('proc_open'))
            $this->markTestSkipped('Requires proc_open for the simulated cluster');

        foreach ([false, true] as $known) {
            foreach ([false, true] as $persistent) {
                foreach ([false, true] as $promote) {
                    $cmd = SessionHelpers\PhpSpawner::cmd('clusterAskRedirect.php') .
                           ($known ? 'known' : 'unknown');
                    $process = proc_open($cmd,
                        [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
                    $this->assertTrue(is_resource($process));
                    stream_set_timeout($pipes[1], 15);
                    $client = null;
                    try {
                        $nodes = json_decode(fgets($pipes[1]), true);
                        $this->assertIsArray($nodes, 2);
                        $client = new RedisCluster(null, [implode(':', $nodes[0])], 1, 1, $persistent);
                        $masters = $known ? $nodes : [$nodes[0]];
                        $this->assertEquals($masters, $client->_masters());
                        for ($i = 0; $i < 2; $i++)
                            $this->assertEquals('target-value', $client->get('{foo}:ask'));

                        $keys = $client->keys('*');
                        $after_ask = $client->_masters();
                        $this->assertEqualsCanonicalizing($known ? ['primary-key', 'target-key'] : ['primary-key'], $keys);
                        $this->assertEquals($masters, $after_ask);
                        foreach ($after_ask as $node)
                            $this->assertIsArray($client->info($node));

                        if ($promote) {
                            // A MOVED redirect promotes the same cached target to a real master.
                            $this->assertEquals('target-value', $client->get('{foo}:moved'));
                            $this->assertEquals($nodes, $client->_masters());
                            $this->assertEqualsCanonicalizing(['primary-key', 'target-key'], $client->keys('*'));
                            foreach ($client->_masters() as $node)
                                $this->assertIsArray($client->info($node));
                            $this->assertEquals('target-value', $client->get('{foo}:ask'));
                        }
                        unset($client);
                        fwrite($pipes[0], "stop\n");
                        $stats = json_decode(fgets($pipes[1]), true);
                        $this->assertEquals(2, $stats['asking']);
                        $this->assertEquals(1, $stats['connections'][1]);
                        $rounds = $promote ? 2 : 1;
                        $this->assertEquals([$rounds, $known ? $rounds : (int)$promote], $stats['keys']);
                    } finally {
                        unset($client);
                        fclose($pipes[0]);
                        proc_terminate($process);
                        fclose($pipes[1]);
                        $stderr = stream_get_contents($pipes[2]);
                        fclose($pipes[2]);
                        proc_close($process);
                        $this->assertEquals('', $stderr);
                    }
                }
            }
        }
    }

    public function testReconnectSkipsAskTargets() {
        if ($this->getRedisClusterClass() !== RedisCluster::class)
            $this->markTestSkipped('Exercises PhpRedis ASK node bookkeeping');
        if (!function_exists('proc_open'))
            $this->markTestSkipped('Requires proc_open for the simulated cluster');

        $cmd = SessionHelpers\PhpSpawner::cmd('clusterAskRedirect.php') . 'unknown';
        $process = proc_open($cmd, [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        $this->assertTrue(is_resource($process));
        stream_set_timeout($pipes[1], 15);
        $client = null;
        try {
            $nodes = json_decode(fgets($pipes[1]), true);
            $this->assertIsArray($nodes, 2);
            $client = new RedisCluster(null, [implode(':', $nodes[0])], 1, 1);
            $this->assertEquals('target-value', $client->get('{foo}:ask'));

            /* An unreachable ASK-only target must not fail the reconnect. */
            fwrite($pipes[0], "drop-target\n");
            $this->assertEquals("dropped\n", fgets($pipes[1]));
            $this->assertTrue($client->reconnect());
            $this->assertEquals([$nodes[0]], $client->_masters());
            $this->assertIsArray($client->info($nodes[0]));

            unset($client);
            fwrite($pipes[0], "stop\n");
            $this->assertIsArray(json_decode(fgets($pipes[1]), true));
        } finally {
            unset($client);
            fclose($pipes[0]);
            proc_terminate($process);
            fclose($pipes[1]);
            $stderr = stream_get_contents($pipes[2]);
            fclose($pipes[2]);
            proc_close($process);
            $this->assertEquals('', $stderr);
        }
    }

    public function testReconnectHandshakeFailureClass() {
        if ($this->getRedisClusterClass() !== RedisCluster::class)
            $this->markTestSkipped('Exercises PhpRedis reconnect exception wrapping');
        if (!function_exists('proc_open'))
            $this->markTestSkipped('Requires proc_open for the simulated cluster');

        $cmd = SessionHelpers\PhpSpawner::cmd('clusterAskRedirect.php') . 'unknown';
        $process = proc_open($cmd, [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        $this->assertTrue(is_resource($process));
        stream_set_timeout($pipes[1], 15);
        $client = null;
        try {
            $nodes = json_decode(fgets($pipes[1]), true);
            $this->assertIsArray($nodes, 2);
            $client = new RedisCluster(null, [implode(':', $nodes[0])], 1, 1, false, 'secret');
            $this->assertIsArray($client->info($nodes[0]));

            fwrite($pipes[0], "drop-auth\n");
            $this->assertEquals("dropping\n", fgets($pipes[1]));
            try {
                $client->reconnect();
                $this->assert('reconnect() succeeded after a failed handshake');
            } catch (RedisClusterException $ex) {
                /* The handshake's RedisException is kept as the previous one. */
                $this->assertTrue($ex->getPrevious() instanceof RedisException);
            }

            unset($client);
            fwrite($pipes[0], "stop\n");
            $this->assertIsArray(json_decode(fgets($pipes[1]), true));
        } finally {
            unset($client);
            fclose($pipes[0]);
            proc_terminate($process);
            fclose($pipes[1]);
            $stderr = stream_get_contents($pipes[2]);
            fclose($pipes[2]);
            proc_close($process);
            $this->assertEquals('', $stderr);
        }
    }

    public function testReadonlyFailureDoesNotLeakException() {
        if ($this->getRedisClusterClass() !== RedisCluster::class)
            $this->markTestSkipped('Exercises PhpRedis control-reply failure handling');
        if (!function_exists('proc_open'))
            $this->markTestSkipped('Requires proc_open for the simulated cluster');

        $strategies = [RedisCluster::FAILOVER_ERROR, RedisCluster::FAILOVER_DISTRIBUTE,
                       RedisCluster::FAILOVER_DISTRIBUTE_SLAVES];
        foreach ($strategies as $strategy) {
            foreach (['eof', 'timeout', 'malformed'] as $failure) {
                foreach ([false, true] as $allFail) {
                    $cmd = SessionHelpers\PhpSpawner::cmd('clusterReadonlyFailover.php') .
                           escapeshellarg($failure) . ' ' . ($allFail ? 'all' : 'first');
                    $process = proc_open($cmd,
                        [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
                    $this->assertTrue(is_resource($process));
                    fclose($pipes[0]);
                    stream_set_timeout($pipes[1], 10);
                    $client = null;
                    try {
                        $seed = fgets($pipes[1]);
                        $this->assertTrue(is_string($seed));
                        $client = new RedisCluster(null, [trim($seed)], 1, .1);
                        $client->setOption(RedisCluster::OPT_SLAVE_FAILOVER, $strategy);
                        if ($allFail) {
                            $exception = null;
                            try {
                                $client->get('readonly-failover');
                            } catch (RedisClusterException $exception) {
                                $this->assertNull($exception->getPrevious());
                            }
                            $this->assertTrue($exception instanceof RedisClusterException);
                        } else {
                            $this->assertEquals('replica-value', $client->get('readonly-failover'));
                        }
                        $output = stream_get_contents($pipes[1]);
                        $this->assertEquals(['readonly' => 2, 'get' => $allFail ? 0 : 1],
                            json_decode($output, true),
                            "strategy=$strategy, failure=$failure, allFail=" . (int)$allFail . "; $output");
                    } finally {
                        unset($client);
                        proc_terminate($process);
                        fclose($pipes[1]);
                        $stderr = stream_get_contents($pipes[2]);
                        fclose($pipes[2]);
                        proc_close($process);
                        $this->assertEquals('', $stderr);
                    }
                }
            }
        }
    }

    /* Test automatic load distributor */
    public function testFailOver() {
        $value_ref = [];
        $type_ref  = [];

        /* Keep several keys of every type spread across the cluster. */
        for ($i = 0; $i < 20; $i++) {
            foreach ($this->redis_types as $type) {
                $key = $this->setKeyVals($i, $type, $value_ref);
                $type_ref[$key] = $type;
            }
        }

        /* Replica reads must see the fixtures before testing distribution. */
        $masters = $this->redis->_masters();
        foreach ($this->redis->rawCommand($masters[0], 'CLUSTER', 'SLOTS') as $slots) {
            $replicas = count($slots) - 3;
            $master = [$slots[2][0], $slots[2][1]];
            $this->assertEquals($replicas, $this->redis->rawCommand($master, 'WAIT', $replicas, 1000));
        }

        /* Iterate over failover options */
        foreach ($this->failover_types as $failover_type) {
            $this->redis->setOption(RedisCluster::OPT_SLAVE_FAILOVER, $failover_type);

            foreach ($value_ref as $key => $value) {
                $this->checkKeyValue($key, $type_ref[$key], $value);
            }
        }
    }

    /* Test a 'raw' command */
    public function testRawCommand() {
        $this->redis->rawCommand('mykey', 'set', 'mykey', 'my-value');
        $this->assertEquals('my-value', $this->redis->get('mykey'));

        $this->redis->del('mylist');
        $this->redis->rpush('mylist', 'A', 'B', 'C', 'D');
        $this->assertEquals(['A', 'B', 'C', 'D'], $this->redis->lrange('mylist', 0, -1));
    }

    public function testRawCommandRouting() {
        $key = '{raw-command-routing}:key';
        if (!($replicas = $this->replicasForKey($key)))
            $this->markTestSkipped('Requires replicas');

        $nodes = array_map([$this, 'connectToNode'], $replicas);
        $primaryId = $this->redis->rawCommand($key, 'CLUSTER', 'MYID');
        $primary = null;
        foreach ($this->redis->_masters() as $master) {
            if ($this->redis->rawCommand($master, 'CLUSTER', 'MYID') === $primaryId) {
                $primary = $master;
                break;
            }
        }
        $this->assertIsArray($primary);
        $getCount = function () use ($nodes) {
            $count = 0;
            foreach ($nodes as $node) {
                $stats = $node->info('commandstats');
                if (preg_match('/calls=(\d+)/', $stats['cmdstat_get'] ?? '', $match))
                    $count += (int)$match[1];
            }
            return $count;
        };

        $previous = $this->redis->getOption(RedisCluster::OPT_SLAVE_FAILOVER);
        try {
            foreach ([RedisCluster::FAILOVER_NONE, RedisCluster::FAILOVER_ERROR,
                      RedisCluster::FAILOVER_DISTRIBUTE,
                      RedisCluster::FAILOVER_DISTRIBUTE_SLAVES] as $mode) {
                $this->redis->setOption(RedisCluster::OPT_SLAVE_FAILOVER, $mode);
                foreach ([$key, $primary] as $target) {
                    foreach ([false, true] as $precedingRead) {
                        $this->assertTrue($this->redis->set($key, 'value'));
                        $this->assertEquals(count($replicas),
                            $this->redis->rawCommand($key, 'WAIT', count($replicas), 1000));
                        if ($precedingRead) $this->redis->get($key);

                        $before = $getCount();
                        $this->assertEquals('value', $this->redis->rawCommand($target, 'gEt', $key));
                        $reads = $getCount() - $before;
                        if ($mode === RedisCluster::FAILOVER_DISTRIBUTE_SLAVES) {
                            $this->assertEquals(1, $reads);
                        } elseif ($mode === RedisCluster::FAILOVER_DISTRIBUTE) {
                            $this->assertTrue($reads === 0 || $reads === 1);
                        } else {
                            $this->assertEquals(0, $reads);
                        }

                        /* A raw read must not make a subsequent raw write readonly. */
                        $this->assertTrue($this->redis->rawCommand($target, 'SET', $key, 'updated'));
                        $this->redis->get($key);
                        $this->assertTrue($this->redis->rawCommand($target, 'SET', $key, 'value'));
                        if ($this->minVersionCheck('6.2.0')) {
                            $this->redis->get($key);
                            $this->assertEquals('value', $this->redis->rawCommand($target, 'GETDEL', $key));
                        }

                        /* ROLE is deliberately outside the readonly allowlist. */
                        $this->redis->get($key);
                        $role = $this->redis->rawCommand($target, 'ROLE');
                        $this->assertEquals('master', $role[0]);

                        /* Named node-directed commands must not inherit it either. */
                        $this->redis->get($key);
                        $this->assertEquals('master', $this->redis->role($target)[0]);
                        $this->redis->get($key);
                        $this->assertEquals($primaryId, $this->redis->cluster($target, 'MYID'));
                    }
                }
            }

            /* MULTI must use the primary even for a recognized readonly command. */
            $this->redis->set($key, 'transaction');
            $this->redis->get($key);
            $before = $getCount();
            $this->redis->multi();
            $this->redis->rawCommand($key, 'GET', $key);
            $this->redis->rawCommand($key, 'SET', $key, 'after');
            $this->assertEquals(['transaction', true], $this->redis->exec());
            $this->assertEquals($before, $getCount());
        } finally {
            if ($this->redis->getMode() === Redis::MULTI) $this->redis->discard();
            $this->redis->setOption(RedisCluster::OPT_SLAVE_FAILOVER, $previous);
            $this->redis->del($key);
            foreach ($nodes as $node) $node->close();
        }
    }

    protected function rawCommandArray($key, $args) {
        array_unshift($args, $key);
        return call_user_func_array([$this->redis, 'rawCommand'], $args);
    }

    /* Test that rawCommand and EVAL can be configured to return simple string values */
    public function testReplyLiteral() {
        $this->redis->setOption(Redis::OPT_REPLY_LITERAL, false);
        $this->assertTrue($this->redis->rawCommand('foo', 'set', 'foo', 'bar'));
        $this->assertTrue($this->redis->eval("return redis.call('set', KEYS[1], 'bar')", ['foo'], 1));

        $rv = $this->redis->eval("return {redis.call('set', KEYS[1], 'bar'), redis.call('ping')}", ['foo'], 1);
        $this->assertEquals([true, true], $rv);

        $this->redis->setOption(Redis::OPT_REPLY_LITERAL, true);
        $this->assertEquals('OK', $this->redis->rawCommand('foo', 'set', 'foo', 'bar'));
        $this->assertEquals('OK', $this->redis->eval("return redis.call('set', KEYS[1], 'bar')", ['foo'], 1));

        $rv = $this->redis->eval("return {redis.call('set', KEYS[1], 'bar'), redis.call('ping')}", ['foo'], 1);
        $this->assertEquals(['OK', 'PONG'], $rv);

        // Reset
        $this->redis->setOption(Redis::OPT_REPLY_LITERAL, false);
    }

    /* Redis and RedisCluster use the same handler for the ACL command but verify we can direct
       the command to a specific node. */
    public function testAcl() {
        if ( ! $this->minVersionCheck("6.0"))
            $this->markTestSkipped();

        $this->assertInArray('default', $this->redis->acl('foo', 'USERS'));
    }

    public function testSession()
    {
        @ini_set('session.save_handler', 'rediscluster');
        @ini_set('session.save_path', $this->sessionSavePath() . '&failover=error');

        if ( ! @session_start())
            $this->markTestSkipped();

        session_write_close();

        $this->assertKeyExists($this->sessionPrefix() . session_id());
    }


    /* Test that we are able to use the slot cache without issues */
    public function testSlotCache() {
        ini_set('redis.clusters.cache_slots', 1);

        $pong = 0;
        for ($i = 0; $i < 10; $i++) {
            $new_client = $this->newInstance();
            $pong += $new_client->ping("key:$i");
        }

        $this->assertEquals($pong, $i);

        ini_set('redis.clusters.cache_slots', 0);
    }

    /* Regression test for connection pool liveness checks */
    public function testConnectionPool() {
        $prev_value = ini_get('redis.pconnect.pooling_enabled');
        ini_set('redis.pconnect.pooling_enabled', 1);

        $pong = 0;
        for ($i = 0; $i < 10; $i++) {
            $new_client = $this->newInstance();
            $pong += $new_client->ping("key:$i");
        }

        $this->assertEquals($pong, $i);
        ini_set('redis.pconnect.pooling_enabled', $prev_value);
    }

    protected function sessionPrefix(): string {
        return 'PHPREDIS_CLUSTER_SESSION:';
    }

    protected function sessionSaveHandler(): string {
        return 'rediscluster';
    }

    /**
     * @inheritdoc
     */
    protected function sessionSavePath(): string {
        return implode('&', array_map(function ($host) {
            return 'seed[]=' . $host;
        }, self::$seeds)) . '&' . $this->getAuthFragment();
    }

    /* Test correct handling of null multibulk replies */
    public function testNullArray() {
        $key = "key:arr";
        $this->redis->del($key);

        foreach ([false => [], true => NULL] as $opt => $test) {
            $this->redis->setOption(Redis::OPT_NULL_MULTIBULK_AS_NULL, $opt);

            $r = $this->redis->rawCommand($key, "BLPOP", $key, .05);
            $this->assertEquals($test, $r);

            $this->redis->multi();
            $this->redis->rawCommand($key, "BLPOP", $key, .05);
            $r = $this->redis->exec();
            $this->assertEquals([$test], $r);
        }

        $this->redis->setOption(Redis::OPT_NULL_MULTIBULK_AS_NULL, false);
    }

    public function testWaitInvalidNode() {
        $this->assertFalse(@$this->redis->wait([], 0, 0));
        $this->assertFalse(@$this->redis->waitaof([], 0, 0, 0));
    }

    public function testWaitMulti() {
        $key = uniqid();
        $waitaof = $this->minVersionCheck('7.2.0') && $this->haveCommand('WAITAOF');

        $this->redis->multi();
        $this->assertEquals($this->redis, $this->redis->set($key, 'value'));
        $this->assertEquals($this->redis, $this->redis->wait($key, 0, 0));
        $expected = 2;
        if ($waitaof) {
            $this->assertEquals($this->redis, $this->redis->waitaof($key, 0, 0, 0));
            $expected++;
        }

        $res = $this->redis->exec();
        $this->assertIsArray($res, $expected);
        $this->assertTrue($res[0]);
        $this->assertIsInt($res[1]);
        if ($expected > 2) {
            $this->assertIsArray($res[2], 2);
        }

        $this->redis->del($key);
    }

    protected function execWaitAOF() {
        return $this->redis->waitaof(uniqid(), 0, 0, 0);
    }
}
?>
