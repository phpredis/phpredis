<?php defined('PHPREDIS_TESTRUN') or die("Use TestRedis.php to run tests!\n");

require_once __DIR__ . "/RedisTest.php";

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

    public function testServerInfo() { $this->markTestSkipped(); }
    public function testServerInfoOldRedis() { $this->markTestSkipped(); }

    /* Tests we'll skip altogether in the context of RedisCluster.  The
     * RedisCluster class doesn't implement specialized (non-redis) commands
     * such as sortAsc, or sortDesc and other commands such as SELECT are
     * simply invalid in Redis Cluster */
    public function testPipelinePublish() { $this->markTestSkipped(); }
    public function testSortAsc()  { $this->markTestSkipped(); }
    public function testSortDesc() { $this->markTestSkipped(); }
    public function testWait()     { $this->markTestSkipped(); }
    public function testSelect()   { $this->markTestSkipped(); }
    public function testReconnectSelect() { $this->markTestSkipped(); }
    public function testFailedSocketDoesNotAutoReconnect() { $this->markTestSkipped(); }
    public function testVariantIntegerProtocol() { $this->markTestSkipped(); }
    public function testMultipleConnect() { $this->markTestSkipped(); }
    public function testDoublePipeNoOp() { $this->markTestSkipped(); }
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

    public function testMGetPipelinesSlotBatches() {
        $this->withMGetServer('pipeline', function($redis) {
            try {
                $values = $redis->mget(['{one}a', '{one}b', '{two}c', '{one}a']);
            } catch (RedisClusterException $e) {
                $this->assert('MGET must send all slot batches before reading responses: %s', $e->getMessage());
            }

            $this->assertEquals(["a\0\xFF\r\n", false, 'c', "a\0\xFF\r\n"], $values);
            $this->assertEquals('after-value', $redis->get('after'));
        });
    }

    public function testMGetDrainsRepliesBeforeRedirection() {
        foreach (['moved', 'ask'] as $scenario) {
            $this->withMGetServer($scenario, function($redis) {
                $this->assertEquals(["a\0\xFF\r\n", false, 'c', "a\0\xFF\r\n"],
                    $redis->mget(['{one}a', '{one}b', '{two}c', '{one}a']));
                $this->assertNull($redis->getLastError());
                $this->assertEquals('after-value', $redis->get('after'));
            });
        }
    }

    public function testMGetUsesMappedNodeConnections() {
        $this->withMGetServer('multiple', function($redis) {
            $this->assertEquals(["a\0\xFF\r\n", false, 'c', "a\0\xFF\r\n"],
                $redis->mget(['{one}a', '{one}b', '{two}c', '{one}a']));
            $this->assertEquals('after-value', $redis->get('after'));
        });
    }

    public function testMGetPreservesErrorsWhileDrainingReplies() {
        $this->withMGetServer('error', function($redis) {
            $this->assertFalse($redis->mget(['{one}a', '{one}b', '{two}c', '{one}a']));
            $this->assertEquals('ERR planned MGET failure', $redis->getLastError());
            $this->assertEquals('after-value', $redis->get('after'));
        });
    }

    public function testMGetPreservesErrorBeforeTruncatedReply() {
        $this->withMGetServer('error-truncated', function($redis) {
            $this->assertFalse($redis->mget(['{one}a', '{one}b', '{two}c', '{one}a']));
            $this->assertEquals('ERR planned MGET failure', $redis->getLastError());
            $this->assertEquals('after-value', $redis->get('after'));
        });
    }

    public function testMGetPreservesClusterDownWhileDrainingReplies() {
        $this->withMGetServer('clusterdown', function($redis) {
            $exception = NULL;
            try {
                $redis->mget(['{one}a', '{one}b', '{two}c', '{one}a']);
            } catch (RedisClusterException $e) {
                $exception = $e;
            }
            $this->assertTrue($exception instanceof RedisClusterException);
            $this->assertPatternMatch('/CLUSTERDOWN/', $exception->getMessage());
            $this->assertEquals('CLUSTERDOWN planned MGET failure', $redis->getLastError());
            $this->assertEquals('after-value', $redis->get('after'));
        });
    }

    public function testMGetPreservesClusterDownBeforeTruncatedReply() {
        $this->withMGetServer('clusterdown-truncated', function($redis) {
            $exception = NULL;
            try {
                $redis->mget(['{one}a', '{one}b', '{two}c', '{one}a']);
            } catch (RedisClusterException $e) {
                $exception = $e;
            }
            $this->assertTrue($exception instanceof RedisClusterException);
            $this->assertPatternMatch('/CLUSTERDOWN/', $exception->getMessage());
            $this->assertEquals('CLUSTERDOWN planned MGET failure', $redis->getLastError());
            $this->assertEquals('after-value', $redis->get('after'));
        });
    }

    public function testMGetReconnectsAfterTruncatedReply() {
        $this->withMGetServer('truncated', function($redis) {
            $exception = NULL;
            try {
                $redis->mget(['{one}a', '{one}b', '{two}c', '{one}a']);
            } catch (RedisException | RedisClusterException $e) {
                $exception = $e;
            }
            $this->assertTrue($exception instanceof RedisException || $exception instanceof RedisClusterException);
            $this->assertEquals('after-value', $redis->get('after'));
        });
    }

    public function testMGetClearsOtherPendingConnectionsAfterTruncatedReply() {
        $this->withMGetServer('multiple-truncated', function($redis) {
            $exception = NULL;
            try {
                $redis->mget(['{one}a', '{one}b', '{two}c', '{one}a']);
            } catch (RedisException | RedisClusterException $e) {
                $exception = $e;
            }
            $this->assertTrue($exception instanceof RedisException || $exception instanceof RedisClusterException);
            $this->assertEquals('after-value', $redis->get('after{two}'));
        });
    }

    private function withMGetServer(string $scenario, callable $test): void {
        if (!function_exists('proc_open')) {
            $this->markTestSkipped();
        }

        $process = proc_open([PHP_BINARY, '-n', '-d', 'memory_limit=512M', __DIR__ . '/RedisClusterMGetServer.php', $scenario], [
            0 => ['pipe', 'r'],
            1 => ['pipe', 'w'],
            2 => ['pipe', 'w'],
        ], $pipes);
        $this->assertTrue(is_resource($process));
        $redis = NULL;

        try {
            stream_set_timeout($pipes[1], 5);
            $address = trim(fgets($pipes[1]) ?: '');
            $this->assertPatternMatch('/^127\\.0\\.0\\.1:\\d+$/', $address);

            $class = $this->getRedisClusterClass();
            $redis = new $class(NULL, [$address], 2, 5);
            $redis->setOption(Redis::OPT_PREFIX, 'pipeline_');
            $test($redis);
        } finally {
            if ($redis !== NULL) {
                $redis->close();
            }
            foreach ($pipes as $pipe) {
                fclose($pipe);
            }
            if (proc_get_status($process)['running']) {
                proc_terminate($process, 9);
            }
            proc_close($process);
        }
    }

    public function testMGetAcrossSlots() {
        $this->redis->setOption(Redis::OPT_PREFIX, 'mget_slots_');
        $keys = ['{one}a', '{one}list', '{two}empty', '{two}missing', '{one}a'];
        $binary = "a\0\xFF\r\n";
        $this->redis->del(array_unique($keys));

        try {
            $this->assertTrue($this->redis->set('{one}a', $binary));
            $this->assertEquals(1, $this->redis->rpush('{one}list', 'value'));
            $this->assertTrue($this->redis->set('{two}empty', ''));
            $this->redis->clearLastError();

            $expected = [$binary, false, '', false, $binary];
            $this->assertEquals($expected, $this->redis->mget($keys));
            $this->assertNull($this->redis->getLastError());
            $this->assertKeyEquals($binary, '{one}a');

            $this->redis->multi()->mget($keys)->get('{one}a');
            $this->assertEquals([$expected, $binary], $this->redis->exec());
        } finally {
            $this->redis->del(array_unique($keys));
            $this->redis->setOption(Redis::OPT_PREFIX, '');
        }
    }

    public function testMGetSerializedAcrossSlots() {
        $keys = ['{mget-one}array', '{mget-two}false', '{mget-one}string'];
        $values = [['text' => str_repeat('payload', 100), 'number' => 42], false, 'value'];

        try {
            foreach ($this->getSerializers() as $serializer) {
                if ($serializer === Redis::SERIALIZER_NONE) {
                    continue;
                }
                $this->redis->setOption(Redis::OPT_SERIALIZER, $serializer);

                foreach ($this->getCompressors() as $compression) {
                    $this->redis->setOption(Redis::OPT_COMPRESSION, $compression);
                    foreach ($keys as $i => $key) {
                        $this->assertTrue($this->redis->set($key, $values[$i]));
                    }
                    $this->assertEquals($values, $this->redis->mget($keys));
                }
            }
        } finally {
            $this->redis->del($keys);
            $this->redis->setOption(Redis::OPT_SERIALIZER, Redis::SERIALIZER_NONE);
            $this->redis->setOption(Redis::OPT_COMPRESSION, Redis::COMPRESSION_NONE);
        }
    }

    public function testMGetPreservesNumericTypesAcrossSlots() {
        if (!defined('Redis::OPT_PACK_IGNORE_NUMBERS')) {
            $this->markTestSkipped();
        }

        $keys = ['{mget-numeric-one}int', '{mget-numeric-one}float', '{mget-numeric-two}int', '{mget-numeric-two}float'];
        $this->redis->setOption(Redis::OPT_PACK_IGNORE_NUMBERS, true);

        try {
            foreach ($this->getSerializers() as $serializer) {
                if ($serializer === Redis::SERIALIZER_NONE) {
                    continue;
                }
                $this->redis->setOption(Redis::OPT_SERIALIZER, $serializer);
                foreach ($this->getCompressors() as $compression) {
                    $this->redis->setOption(Redis::OPT_COMPRESSION, $compression);
                    foreach ($keys as $i => $key) {
                        $this->assertTrue($this->redis->set($key, $i % 2 ? 3.14 : 42));
                    }
                    $expected = $this->redis->mget(array_slice($keys, 0, 2));
                    if ($serializer === Redis::SERIALIZER_PHP) {
                        $this->assertEquals(['42', '3.14'], $expected);
                    }
                    $this->assertEquals(array_merge($expected, $expected), $this->redis->mget($keys));
                }
            }
        } finally {
            $this->redis->del($keys);
            $this->redis->setOption(Redis::OPT_PACK_IGNORE_NUMBERS, false);
            $this->redis->setOption(Redis::OPT_SERIALIZER, Redis::SERIALIZER_NONE);
            $this->redis->setOption(Redis::OPT_COMPRESSION, Redis::COMPRESSION_NONE);
        }
    }

    public function testMGetAllowsReentrantUnserialization() {
        $keys = ['{mget-reentrant-one}object', '{mget-reentrant-two}value', '{mget-reentrant-one}value'];
        $nested = '{mget-reentrant-one}nested';
        RedisClusterMGetUnserializer::$redis = $this->redis;
        $this->redis->setOption(Redis::OPT_SERIALIZER, Redis::SERIALIZER_PHP);

        try {
            $this->assertTrue($this->redis->set($nested, 'nested-value'));
            foreach ([new RedisClusterMGetUnserializer(), 'two', 'three'] as $i => $value) {
                $this->assertTrue($this->redis->set($keys[$i], $value));
            }
            $values = $this->redis->mget($keys);
            $this->assertIsObject($values[0], RedisClusterMGetUnserializer::class);
            $this->assertEquals('nested-value', $values[0]->value);
            $this->assertEquals(['two', 'three'], array_slice($values, 1));
        } finally {
            $this->redis->del(array_merge($keys, [$nested]));
            $this->redis->setOption(Redis::OPT_SERIALIZER, Redis::SERIALIZER_NONE);
            RedisClusterMGetUnserializer::$redis = NULL;
        }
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

class RedisClusterMGetUnserializer {
    public static $redis;
    public $value;

    public function __serialize(): array {
        return [];
    }

    public function __unserialize(array $data): void {
        $this->value = self::$redis->get('{mget-reentrant-one}nested');
    }
}
?>
