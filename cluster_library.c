#include "php_redis.h"
#include "common.h"
#include "library.h"
#include "redis_commands.h"
#include "cluster_library.h"
#include "crc16.h"
#include <zend_exceptions.h>
#include <errno.h>

extern zend_class_entry *redis_cluster_exception_ce;
int le_cluster_slot_cache;

/* Debugging methods/
static void cluster_dump_nodes(redisCluster *c) {
    redisClusterNode *p;

    ZEND_HASH_FOREACH_PTR(c->nodes, p) {
        if (p == NULL) {
            continue;
        }

        const char *slave = (p->slave) ? "slave" : "master";
        php_printf("%d %s %d %d", p->sock->port, slave,p->sock->prefix_len,
            p->slot);

        php_printf("\n");
    } ZEND_HASH_FOREACH_END();
}

static void cluster_log(char *fmt, ...)
{
    va_list args;
    char buffer[1024];

    va_start(args, fmt);
    vsnprintf(buffer,sizeof(buffer),fmt,args);
    va_end(args);

    fprintf(stderr, "%s\n", buffer);
}

// Debug function to dump a clusterReply structure recursively
static void dump_reply(clusterReply *reply, int indent) {
    smart_string buf = {0};
    int i;

    switch(reply->type) {
        case TYPE_ERR:
            smart_string_appendl(&buf, "(error) ", sizeof("(error) ")-1);
            smart_string_appendl(&buf, reply->str, reply->len);
            break;
        case TYPE_LINE:
            smart_string_appendl(&buf, reply->str, reply->len);
            break;
        case TYPE_INT:
            smart_string_appendl(&buf, "(integer) ", sizeof("(integer) ")-1);
            smart_string_append_long(&buf, reply->integer);
            break;
        case TYPE_BULK:
            smart_string_appendl(&buf,"\"", 1);
            smart_string_appendl(&buf, reply->str, reply->len);
            smart_string_appendl(&buf, "\"", 1);
            break;
        case TYPE_MULTIBULK:
            if (reply->elements < 0) {
                smart_string_appendl(&buf, "(nil)", sizeof("(nil)")-1);
            } else {
                for (i = 0; i < reply->elements; i++) {
                    dump_reply(reply->element[i], indent+2);
                }
            }
            break;
        default:
            break;
    }

    if (buf.len > 0) {
        for (i = 0; i < indent; i++) {
            php_printf(" ");
        }

        smart_string_0(&buf);
        php_printf("%s", buf.c);
        php_printf("\n");

        efree(buf.c);
    }
}
*/

/* MULTI BULK processing callbacks */
static int mbulk_resp_loop(RedisSock *redis_sock, zval *z_result,
    long long count, RedisCmdCtx ctx);
static int mbulk_resp_loop_raw(RedisSock *redis_sock, zval *z_result,
    long long count, RedisCmdCtx ctx);
static int mbulk_resp_loop_zipstr(RedisSock *redis_sock, zval *z_result,
    long long count, RedisCmdCtx ctx);
static int mbulk_resp_loop_dbl(RedisSock *redis_sock, zval *z_result,
    long long count, RedisCmdCtx ctx);
static int mbulk_resp_loop_zipdbl(RedisSock *redis_sock, zval *z_result,
    long long count, RedisCmdCtx ctx);
static int mbulk_resp_loop_assoc(RedisSock *redis_sock, zval *z_result,
    long long count, RedisCmdCtx ctx);

/* Upper bound on redirects when no timeout budget (waitms == 0) is set. */
#define CLUSTER_MAX_REDIRECTS 16

static zend_always_inline void
cluster_discard_unexpected_reply(redisCluster *c)
{
    if ((c->reply_type == TYPE_BULK && c->reply_len >= 0) ||
        (c->reply_type == TYPE_MULTIBULK && c->reply_len > 0))
    {
        redis_sock_disconnect(c->cmd_sock, 1, 1);
    }
}

zend_bool cluster_expect_reply_type(redisCluster *c, REDIS_REPLY_TYPE type)
{
    if (c->reply_type == type) {
        return 1;
    }

    cluster_discard_unexpected_reply(c);
    return 0;
}

static int
cluster_parse_reply_len(redisCluster *c, REDIS_REPLY_TYPE reply_type, size_t line_len)
{
    char *endptr;

    if (reply_type == TYPE_LINE) {
        c->reply_len = line_len;
        return SUCCESS;
    }

    if (line_len == 0 ||
        (c->line_reply[0] != '-' &&
         (c->line_reply[0] < '0' || c->line_reply[0] > '9')))
    {
        goto failure;
    }

    errno = 0;
    const long long n = strtoll(c->line_reply, &endptr, 10);
    if (endptr == c->line_reply || endptr != c->line_reply + line_len || errno == ERANGE) {
        goto failure;
    }

    if ((reply_type == TYPE_BULK && (n < -1 || n > INT_MAX - 2)) ||
        (reply_type == TYPE_MULTIBULK && (n < -1 || n > INT_MAX)))
    {
        goto failure;
    }

    c->reply_len = n;
    return SUCCESS;

failure:
    zend_throw_exception_ex(redis_cluster_exception_ce, 0,
        "protocol error, invalid reply length");
    return FAILURE;
}




/* Recursively free our reply object.  If free_data is non-zero we'll also free
 * the payload data (strings) themselves.  If not, we just free the structs */
void cluster_free_reply(clusterReply *reply, int free_data) {
    long long i;

    switch(reply->type) {
        case TYPE_ERR:
        case TYPE_LINE:
        case TYPE_BULK:
            if (free_data && reply->str)
                efree(reply->str);
            break;
        case TYPE_MULTIBULK:
            if (reply->element) {
                if (reply->elements > 0) {
                    for (i = 0; i < reply->elements && reply->element[i]; i++) {
                        cluster_free_reply(reply->element[i], free_data);
                    }
                }
                efree(reply->element);
            }
            break;
        default:
            break;
    }
    efree(reply);
}

/* Read len elements into the multibulk reply r. The element array grows as
 * elements actually arrive, so a bogus count can't force a huge allocation,
 * and r->elements only counts elements read so far so cluster_free_reply can
 * always clean up a partial reply. */
static int
cluster_multibulk_resp_recursive(RedisSock *sock, clusterReply *r, long long len,
                                 int status_strings, int depth)
{
    long long capacity = 0;
    size_t sz;
    clusterReply *e;
    long long elen;
    char buf[1024];

    for (r->elements = 0; r->elements < len; ) {
        if (r->elements == capacity) {
            capacity = capacity ? MIN(len, capacity * 2) : MIN(len, REDIS_REPLY_PRESIZE_MAX);
            r->element = safe_erealloc(r->element, capacity, sizeof(*r->element), 0);
        }

        e = r->element[r->elements++] = ecalloc(1, sizeof(*e));

        // Bomb out, flag error condition on a communication failure
        if (redis_read_reply_type(sock, &e->type, &elen) < 0) {
            return FAILURE;
        }

        /* Set our reply len */
        e->len = elen;

        switch(e->type) {
            case TYPE_ERR:
            case TYPE_LINE:
                if (redis_sock_gets(sock,buf,sizeof(buf),&sz) < 0) {
                    return FAILURE;
                }
                e->len = (long long)sz;
                if (status_strings) e->str = estrndup(buf, e->len);
                break;
            case TYPE_INT:
                e->integer = elen;
                break;
            case TYPE_BULK:
                if (e->len >= 0) {
                    e->str = redis_sock_read_bulk_reply(sock,e->len);
                    if (!e->str) {
                        return FAILURE;
                    }
                }
                break;
            case TYPE_MULTIBULK:
                e->elements = e->len;
                if (e->elements > 0) {
                    if (depth >= REDIS_REPLY_MAX_DEPTH) {
                        redis_reply_depth_exceeded(sock);
                        return FAILURE;
                    }
                    if (cluster_multibulk_resp_recursive(sock, e, e->len,
                                                         status_strings, depth + 1) < 0)
                    {
                        return FAILURE;
                    }
                }
                break;
            default:
                redis_sock_disconnect(sock, 1, 1);
                return FAILURE;
        }
    }
    return SUCCESS;
}

/* Return the socket for a slot and slave index */
static RedisSock *cluster_slot_sock(const redisCluster *c, unsigned short slot,
                                    zend_ulong slaveidx)
{
    const redisClusterNode *node;

    if (!cluster_slot(c, slot)) {
        return NULL;
    }

    /* Return the master if we're not looking for a slave */
    if (slaveidx == 0) {
        return cluster_slot_master_sock(c, slot);
    }

    /* Abort if we can't find this slave */
    if (!cluster_slot_slaves(c, slot) ||
        (node = zend_hash_index_find_ptr(cluster_slot_slaves(c,slot), slaveidx)) == NULL
    ) {
        return NULL;
    }

    /* Success, return the slave */
    return node->sock;
}

/* Read the response from a cluster */
clusterReply *cluster_read_resp(const redisCluster *c, int status_strings) {
    return cluster_read_sock_resp(c->cmd_sock, c->reply_type,
                                  status_strings ? c->line_reply : NULL,
                                  c->reply_len);
}

/* Read any sort of response from the socket, having already issued the
 * command and consumed the reply type and meta info (length) */
clusterReply*
cluster_read_sock_resp(RedisSock *redis_sock, REDIS_REPLY_TYPE type,
                       const char *line_reply, long long len)
{
    clusterReply *r;

    r = ecalloc(1, sizeof(clusterReply));
    r->type = type;

    switch(r->type) {
        case TYPE_INT:
            r->integer = len;
            break;
        case TYPE_LINE:
            if (line_reply) {
                r->str = estrndup(line_reply, len);
                r->len = len;
            }
            REDIS_FALLTHROUGH;
        case TYPE_ERR:
            return r;
        case TYPE_BULK:
            if (len < -1) {
                redis_sock_disconnect(redis_sock, 1, 1);
                cluster_free_reply(r, 1);
                return NULL;
            }
            r->len = len;
            r->str = redis_sock_read_bulk_reply(redis_sock, len);
            if (r->len != -1 && !r->str) {
                cluster_free_reply(r, 1);
                return NULL;
            }
            break;
        case TYPE_MULTIBULK:
            if (len < -1) {
                redis_sock_disconnect(redis_sock, 1, 1);
                cluster_free_reply(r, 1);
                return NULL;
            }
            r->elements = len;
            if (r->elements > 0 &&
                cluster_multibulk_resp_recursive(redis_sock, r, len, line_reply != NULL, 1) < 0)
            {
                cluster_free_reply(r, 1);
                return NULL;
            }
            break;
        default:
            redis_sock_disconnect(redis_sock, 1, 1);
            cluster_free_reply(r, 1);
            return NULL;
    }

    // Success, return the reply
    return r;
}

/* Connect the socket if needed and make sure it's still alive.  Note that
 * redis_check_eof can reconnect transparently, which drops any per-connection
 * state we had sent (e.g. READONLY). */
static zend_always_inline zend_bool
cluster_sock_live(RedisSock *redis_sock)
{
    if (redis_sock == NULL)
        return 0;

    if (redis_sock_server_open(redis_sock) != 0 || redis_sock->stream == NULL)
        return 0;

    return redis_check_eof(redis_sock, 0, 1) == 0;
}

/* Require a complete write; leave retry decisions to the caller. */
static zend_always_inline zend_bool
cluster_write_payload(RedisSock *redis_sock, const char *buf, size_t len)
{
    const ssize_t nwritten = redis_sock_write_raw(redis_sock, buf, len);
    return nwritten >= 0 && nwritten == len;
}

static zend_always_inline zend_bool
cluster_send_payload(RedisSock *redis_sock, const char *buf, size_t len)
{
    return !redis_sock->reply_pending &&
           cluster_sock_live(redis_sock) &&
           cluster_write_payload(redis_sock, buf, len);
}

static zend_always_inline zend_bool
cluster_validate_reply_type(RedisSock *redis_sock, REDIS_REPLY_TYPE type)
{
    if (redis_check_eof(redis_sock, 1, 1) != 0)
        return 0;

    return redis_sock_getc(redis_sock) == type;
}

/*
 * Helpers to send various 'control type commands to a specific node, e.g.
 * MULTI, ASKING, READONLY, READWRITE, etc
 */

/* Send a command to the specific socket and validate reply type */
static int cluster_send_direct(RedisSock *redis_sock, const char *cmd, size_t cmd_len,
                               REDIS_REPLY_TYPE type)
{
    char buf[1024];
    size_t len;

    /* Connect to the socket if we aren't yet and send our command, validate the reply type, and consume the first line */
    if (!cluster_send_payload(redis_sock, cmd, cmd_len)) return -1;

    /* A mismatched or incomplete reply leaves unread bytes on the socket.
     * Leave exceptions to the caller, which may recover by trying another node. */
    if (!cluster_validate_reply_type(redis_sock, type) ||
        redis_sock_gets_silent(redis_sock, buf, sizeof(buf), &len) < 0)
    {
        redis_sock_disconnect(redis_sock, 1, 1);
        return -1;
    }

    /* Success! */
    return 0;
}

static int cluster_send_asking(RedisSock *redis_sock) {
    return cluster_send_direct(redis_sock, ZEND_STRL(RESP_ASKING_CMD), TYPE_LINE);
}

/* Send READONLY to a specific RedisSock unless it's already flagged as being
 * in READONLY mode.  If we can send the command, we flag the socket as being
 * in that mode. */
static int cluster_send_readonly(RedisSock *redis_sock) {
    /* We don't have to do anything if we're already in readonly mode */
    if (redis_sock->readonly) return 0;

    /* Return success if we can send it */
    const int ret = cluster_send_direct(redis_sock, ZEND_STRL(RESP_READONLY_CMD), TYPE_LINE);

    /* Flag this socket as READONLY if our command worked */
    redis_sock->readonly = !ret;

    /* Return the result of our send */
    return ret;
}

/* Send a command to a replica, issuing READONLY first if this connection
 * doesn't have it.  Liveness is checked once, before READONLY, because a
 * transparent reconnect after that point would drop it again. */
static zend_bool
cluster_send_replica_payload(RedisSock *redis_sock, const char *buf, size_t len)
{
    return cluster_sock_live(redis_sock) &&
           cluster_send_readonly(redis_sock) == 0 &&
           cluster_write_payload(redis_sock, buf, len);
}

/* Send MULTI to a specific RedisSock */
static int cluster_send_multi(redisCluster *c, short slot) {
    RedisSock *sock = cluster_slot_master_sock(c, slot);
    if (cluster_send_direct(sock, ZEND_STRL(RESP_MULTI_CMD), TYPE_LINE) == 0) {
        c->flags->txBytes += sizeof(RESP_MULTI_CMD) - 1;
        sock->mode = MULTI;
        return 0;
    }
    return -1;
}

/* Send EXEC to a given slot.  We can use the normal command processing mechanism
 * here because we know we'll only have sent MULTI to the master nodes.  We can't
 * failover inside a transaction, as we don't know if the transaction will only
 * be readonly commands, or contain write commands as well */
PHP_REDIS_API int cluster_send_exec(redisCluster *c, short slot) {
    /* Send exec */
    const int retval = cluster_send_slot(c, slot, ZEND_STRL(RESP_EXEC_CMD), TYPE_MULTIBULK);
    if (retval < 0) {
        return retval;
    }

    /* We'll either get a length corresponding to the number of commands sent to
     * this node, or -1 in the case of EXECABORT or WATCH failure. */
    c->multi_len[c->master[slot]->slot] = c->reply_len > 0 ? 1 : -1;

    /* Return our retval */
    return retval;
}

PHP_REDIS_API int cluster_send_discard(redisCluster *c, short slot) {
    if (slot < 0 || slot >= REDIS_CLUSTER_SLOTS || !c->master[slot]) {
        return -1;
    }

    if (cluster_send_direct(cluster_slot_master_sock(c, slot), ZEND_STRL(RESP_DISCARD_CMD), TYPE_LINE) == 0)
    {
        return 0;
    }
    return -1;
}

/* Group owned WATCH keys by hash slot. */

/* Free cluster distribution list inside a HashTable */
static void cluster_dist_free_ht(zval *p) {
    clusterDistList *dl = Z_PTR_P(p);
    size_t i;

    for (i = 0; i < dl->len; i++) {
        zend_string_release(dl->keys[i]);
    }

    efree(dl->keys);
    efree(dl);
}

/* Spin up a HashTable that will contain distribution lists */
HashTable *cluster_dist_create(void) {
    HashTable *ret;

    ALLOC_HASHTABLE(ret);
    zend_hash_init(ret, 0, NULL, cluster_dist_free_ht, 0);

    return ret;
}

/* Free distribution list */
void cluster_dist_free(HashTable *ht) {
    zend_hash_destroy(ht);
    efree(ht);
}

/* Create a clusterDistList object */
static clusterDistList *cluster_dl_create(void) {
    clusterDistList *dl;

    dl        = emalloc(sizeof(clusterDistList));
    dl->keys  = emalloc(CLUSTER_KEYDIST_ALLOC * sizeof(*dl->keys));
    dl->size  = CLUSTER_KEYDIST_ALLOC;
    dl->len   = 0;

    return dl;
}

/* Transfer ownership of a prefixed key to the list. */
static void cluster_dl_add_key(clusterDistList *dl, zend_string *key)
{
    // Reallocate if required
    if (dl->len == dl->size) {
        dl->keys = safe_erealloc(dl->keys, dl->size, 2 * sizeof(*dl->keys), 0);
        dl->size *= 2;
    }

    dl->keys[dl->len++] = key;
}

/* Borrow key, retaining an owned prefixed string on success. */
int cluster_dist_add_key(const redisCluster *c, HashTable *ht, zend_string *key)
{
    clusterDistList *dl;

    // Prefix our key and hash it
    key = redis_key_prefix_zstr(c->flags, key);
    const short slot = cluster_hash_key_zstr(key);

    // We can't do this if we don't fully understand the keyspace
    if (c->master[slot] == NULL) {
        zend_string_release(key);
        return FAILURE;
    }

    // Look for this slot
    if ((dl = zend_hash_index_find_ptr(ht, (zend_ulong)slot)) == NULL) {
        dl = cluster_dl_create();
        zend_hash_index_update_ptr(ht, (zend_ulong)slot, dl);
    }

    // Now actually add this key
    cluster_dl_add_key(dl, key);

    return SUCCESS;
}

/* Free allocated memory for a clusterMultiCmd */
void cluster_multi_free(clusterMultiCmd *mc) {
    redis_cmd_free(mc->cmd);
}

/* Add an argument to a clusterMultiCmd */
void cluster_multi_add(clusterMultiCmd *mc, const char *data, size_t data_len) {
    if (mc->cmd == NULL) {
        mc->cmd = redis_cmd_create(NULL, mc->kw, mc->kw_len);
    }

    mc->argc++;
    redis_cmd_cat_str(mc->cmd, data, data_len);
}

/* Finalize a clusterMultiCmd */
void cluster_multi_fini(clusterMultiCmd *mc) {
    if (mc->cmd == NULL) {
        mc->cmd = redis_cmd_create(NULL, mc->kw, mc->kw_len);
    }
}

/* Set our last error string encountered */
static void
cluster_set_err(redisCluster *c, const char *err, int err_len)
{
    // Free our last error
    if (c->err != NULL) {
        zend_string_release(c->err);
        c->err = NULL;
    }
    if (err != NULL && err_len > 0) {
        c->err = zend_string_init(err, err_len, 0);
        if (err_len >= sizeof("CLUSTERDOWN") - 1 &&
            !memcmp(err, "CLUSTERDOWN", sizeof("CLUSTERDOWN") - 1)
        ) {
            c->clusterdown = 1;
        }
    }
}

/* Destructor for slaves */
static void ht_free_slave(zval *data) {
    redisClusterNode *node = Z_PTR_P(data);

    if (node) {
        cluster_free_node(node);
    }
}

static int
cluster_fmt_node_key(char *buf, size_t buf_size, const char *host, unsigned int port)
{
    int len = snprintf(buf, buf_size, "%s:%u", host, port);
    if (len < 0 || (size_t)len >= buf_size) {
        return -1;
    }
    return len;
}

static zend_bool
cluster_parse_seed(const char *seed, size_t len, size_t *host_len, int *port)
{
    const char *sep, *port_str;
    char *endptr;
    long port_val;
    size_t hlen;

    if (len == 0 || memchr(seed, '\0', len) != NULL) {
        return 0;
    }

    sep = strrchr(seed, ':');
    if (sep == NULL || sep == seed) {
        return 0;
    }

    hlen = sep - seed;
    /* Reserve room for ":65535\0" inside 1024-byte node key buffers */
    if (hlen >= 1000) {
        return 0;
    }

    port_str = sep + 1;
    if (*port_str < '0' || *port_str > '9') {
        return 0;
    }

    errno = 0;
    port_val = strtol(port_str, &endptr, 10);
    if (errno != 0 || *endptr != '\0' || port_val <= 0 || port_val > 65535) {
        return 0;
    }

    if (host_len) *host_len = hlen;
    if (port) *port = port_val;
    return 1;
}

/* Get the hash slot for a given key */
unsigned short cluster_hash_key(const char *key, size_t len) {
    size_t s, e;

    // Find first occurrence of {, if any
    for (s = 0; s < len; s++) {
        if (key[s]=='{') break;
    }

    // There is no '{', hash everything
    if (s == len) return crc16(key, len) & REDIS_CLUSTER_MOD;

    // Found it, look for a tailing '}'
    for (e = s + 1; e < len; e++) {
        if (key[e] == '}') break;
    }

    // Hash the whole key if we don't find a tailing } or if {} is empty
    if (e == len || e == s+1) return crc16(key, len) & REDIS_CLUSTER_MOD;

    // Hash just the bit between { and }
    return crc16(key + s + 1, e - s - 1) & REDIS_CLUSTER_MOD;
}

unsigned short cluster_hash_key_zstr(const zend_string *key) {
    return cluster_hash_key(ZSTR_VAL(key), ZSTR_LEN(key));
}

/* Grab the current time in milliseconds */
long long mstime(void) {
    struct timeval tv;
    long long mst;

    gettimeofday(&tv, NULL);
    mst = ((long long)tv.tv_sec)*1000;
    mst += tv.tv_usec/1000;

    return mst;
}

/* Hash a key from a ZVAL */
unsigned short cluster_hash_key_zval(const zval *z_key) {
    const char *kptr;
    char buf[512];
    size_t klen;
    int len;

    while (Z_TYPE_P(z_key) == IS_REFERENCE) {
        z_key = Z_REFVAL_P(z_key);
    }

    // Switch based on ZVAL type
    switch(Z_TYPE_P(z_key)) {
        case IS_STRING:
            kptr = Z_STRVAL_P(z_key);
            klen = Z_STRLEN_P(z_key);
            break;
        case IS_LONG:
            len = snprintf(buf, sizeof(buf), ZEND_LONG_FMT, Z_LVAL_P(z_key));
            klen = (len < 0) ? 0 : ((size_t)len >= sizeof(buf) ? sizeof(buf) - 1 : (size_t)len);
            kptr = buf;
            break;
        case IS_DOUBLE:
            len = snprintf(buf, sizeof(buf), "%f", Z_DVAL_P(z_key));
            klen = (len < 0) ? 0 : ((size_t)len >= sizeof(buf) ? sizeof(buf) - 1 : (size_t)len);
            kptr = buf;
            break;
        case IS_ARRAY:
            kptr = "Array";
            klen = sizeof("Array")-1;
            break;
        case IS_OBJECT:
            kptr = "Object";
            klen = sizeof("Object")-1;
            break;
        default:
            kptr = "";
            klen = 0;
    }

    // Hash the string representation
    return cluster_hash_key(kptr, klen);
}

/* Fisher-Yates shuffle for integer array */
static void fyshuffle(int *array, size_t len) {
    int temp, n = len;
    size_t r;

    /* Randomize */
    while (n > 1) {
        r = ((int)((double)n-- * (rand() / (RAND_MAX+1.0))));
        temp = array[n];
        array[n] = array[r];
        array[r] = temp;
    };
}

/* Execute a CLUSTER SLOTS command against the seed socket, and return the
 * reply or NULL on failure. */
clusterReply* cluster_get_slots(RedisSock *redis_sock)
{
    clusterReply *r;
    REDIS_REPLY_TYPE type;
    long long len;

    // Send the command to the socket and consume reply type
    if (redis_sock_write(redis_sock, RESP_CLUSTER_SLOTS_CMD,
                        sizeof(RESP_CLUSTER_SLOTS_CMD)-1) < 0 ||
                        redis_read_reply_type(redis_sock, &type, &len) < 0)
    {
        redis_sock_disconnect(redis_sock, 1, 1);
        return NULL;
    }

    /* Unexpected reply types (e.g. -ERR or +OK) leave unread bytes on the wire */
    if (type != TYPE_MULTIBULK || len < 1) {
        redis_sock_disconnect(redis_sock, 1, 1);
        return NULL;
    }

    // Consume the rest of our response
    if ((r = cluster_read_sock_resp(redis_sock, type, NULL, len)) == NULL ||
       r->type != TYPE_MULTIBULK || r->elements < 1)
    {
        if (r) cluster_free_reply(r, 1);
        redis_sock_disconnect(redis_sock, 1, 1);
        return NULL;
    }

    // Return our reply
    return r;
}

/* Create a cluster node */
static redisClusterNode*
cluster_node_create(const redisCluster *c, const char *host, size_t host_len,
                    unsigned short port, unsigned short slot, short slave)
{
    redisClusterNode *node = emalloc(sizeof(redisClusterNode));

    // It lives in at least this slot, flag slave status
    node->slot   = slot;
    node->slave  = slave;
    node->slaves = NULL;

    /* Initialize our list of slot ranges */
    zend_llist_init(&node->slots, sizeof(redisSlotRange), NULL, 0);

    // Attach socket
    node->sock = redis_sock_create(REDIS_SOCK_CLUSTER, host, host_len, port,
                                   c->flags->timeout, c->flags->read_timeout,
                                   c->flags->persistent, NULL, 0);

    redis_sock_set_context(node->sock, c->flags->context);

    redis_sock_set_auth(node->sock, c->flags->user, c->flags->pass);

    return node;
}

/* Attach a slave to a master */
PHP_REDIS_API int
cluster_node_add_slave(redisClusterNode *master, redisClusterNode *slave)
{
    zend_ulong index;

    // Allocate our slaves hash table if we haven't yet
    if (!master->slaves) {
        ALLOC_HASHTABLE(master->slaves);
        zend_hash_init(master->slaves, 0, NULL, ht_free_slave, 0);
        index = 1;
    } else {
        index = master->slaves->nNextFreeElement;
    }

    return zend_hash_index_update_ptr(master->slaves, index, slave) != NULL;
}

/* Sanity check/validation for CLUSTER SLOTS command */
static zend_always_inline zend_bool
cluster_validate_slots_outer(const clusterReply *r)
{
    return r->type == TYPE_MULTIBULK && r->elements >= 3 &&
           r->element[0]->type == TYPE_INT && r->element[1]->type == TYPE_INT;
}

static zend_always_inline zend_bool
cluster_validate_slots_inner(const clusterReply *r)
{
    return r->type == TYPE_MULTIBULK && r->elements >= 2 &&
           r->element[0]->type == TYPE_BULK && r->element[0]->str != NULL &&
           r->element[0]->len > 0 && r->element[1]->type == TYPE_INT;
}

static zend_always_inline int
cluster_validate_slot_range(long long low, long long high) {
    return low >= 0 && low <= high && high < REDIS_CLUSTER_SLOTS;
}

static zend_always_inline int
cluster_validate_port(long long port) {
    return port >= 0 && port <= 65535;
}

static zend_always_inline int
cluster_validate_host(const char *host, size_t len) {
    return len > 0 && len < sizeof(((redisCluster *)0)->redir_host) &&
           memchr(host, '\0', len) == NULL;
}

/* Use the output of CLUSTER SLOTS to map our nodes */
static int cluster_map_slots(redisCluster *c, const clusterReply *r) {
    redisClusterNode *pnode, *master, *slave;
    redisSlotRange range;
    long long i, j, low, high, port;
    int klen;
    size_t hlen;
    const clusterReply *r2, *r3;
    const char *host;
    char key[1024];

    /* This frees every node, so drop slot pointers too.  Slots the new
     * reply doesn't cover must read as unmapped rather than dangle. */
    zend_hash_clean(c->nodes);
    memset(c->master, 0, sizeof(c->master));

    for (i = 0; i < r->elements; i++) {
        // Inner response
        r2 = r->element[i];

        // Validate outer and master slot structure
        if (!cluster_validate_slots_outer(r2) || !cluster_validate_slots_inner(r2->element[2])) {
            return -1;
        }

        // Master
        r3 = r2->element[2];

        // Grab our slot range, as well as master host/port
        low  = r2->element[0]->integer;
        high = r2->element[1]->integer;
        host = r3->element[0]->str;
        hlen = r3->element[0]->len;
        port = r3->element[1]->integer;

        /* Ensure slot range and port are sane and within bounds */
        if (!cluster_validate_slot_range(low, high) ||
            !cluster_validate_port(port) ||
            !cluster_validate_host(host, hlen)
        ) {
            return -1;
        }

        // If the node is new, create and add to nodes.  Otherwise use it.
        klen = cluster_fmt_node_key(key, sizeof(key), host, port);
        if (klen < 0) {
            return -1;
        }

        if ((pnode = zend_hash_str_find_ptr(c->nodes, key, klen)) == NULL) {
            master = cluster_node_create(c, host, hlen, port, low, 0);
            zend_hash_str_update_ptr(c->nodes, key, klen, master);

            // Attach slaves first time we encounter a given master in order to
            // avoid registering the slaves multiple times
            for (j = 3; j< r2->elements; j++) {
                r3 = r2->element[j];

                // Skip slaves whose host bulk is missing or empty
                if (!cluster_validate_slots_inner(r3)) {
                    continue;
                }

                if (!cluster_validate_port(r3->element[1]->integer) ||
                    !cluster_validate_host(r3->element[0]->str, r3->element[0]->len)
                ) {
                    continue;
                }

                // Attach this node to our slave
                slave = cluster_node_create(c, r3->element[0]->str,
                    r3->element[0]->len, r3->element[1]->integer, low, 1);
                cluster_node_add_slave(master, slave);
            }
        } else {
            master = pnode;
        }

        // Attach this node to each slot in the range
        for (j = low; j<= high; j++) {
            c->master[j] = master;
        }

        /* Append to our list of slot ranges */
        range = (redisSlotRange){.low = low, .high = high};
        zend_llist_add_element(&master->slots, &range);
    }

    // Success
    return 0;
}

/* Free a redisClusterNode structure */
PHP_REDIS_API void cluster_free_node(redisClusterNode *node) {
    if (node->slaves) {
        zend_hash_destroy(node->slaves);
        efree(node->slaves);
    }

    zend_llist_destroy(&node->slots);
    redis_free_socket(node->sock);

    efree(node);
}

/* Get or create a redisClusterNode that corresponds to the asking redirection */
static redisClusterNode *cluster_get_asking_node(redisCluster *c) {
    redisClusterNode *pNode;
    char key[1024];

    /* Hashed by host:port */
    const int key_len = cluster_fmt_node_key(key, sizeof(key), c->redir_host, c->redir_port);
    if (key_len < 0) {
        return NULL;
    }

    /* See if we've already attached to it */
    if ((pNode = zend_hash_str_find_ptr(c->nodes, key, key_len)) != NULL) {
        return pNode;
    }

    /* This host:port is unknown to us, so add it */
    pNode = cluster_node_create(c, c->redir_host, c->redir_host_len,
        c->redir_port, c->redir_slot, 0);
    zend_hash_str_update_ptr(c->nodes, key, key_len, pNode);

    /* Return the node */
    return pNode;
}

/* Get or create a node at the host:port we were asked to check, and return the
 * redis_sock for it. */
static RedisSock *cluster_get_asking_sock(redisCluster *c) {
    redisClusterNode *node = cluster_get_asking_node(c);
    return node ? node->sock : NULL;
}

/* Our context seeds will be a hash table with RedisSock* pointers */
static void ht_free_seed(zval *data) {
    RedisSock *redis_sock = Z_PTR_P(data);
    if (redis_sock) redis_free_socket(redis_sock);
}

/* Free redisClusterNode objects we've stored */
static void ht_free_node(zval *data) {
    redisClusterNode *node = Z_PTR_P(data);
    cluster_free_node(node);
}

/* zend_llist of slot ranges -> persistent array */
static redisSlotRange *slot_range_list_clone(zend_llist *src, size_t *count) {
    redisSlotRange *dst;
    const redisSlotRange *range;
    size_t i = 0;

    *count = zend_llist_count(src);
    dst = pemalloc(*count * sizeof(*dst), 1);

    range = zend_llist_get_first(src);
    while (range) {
        memcpy(&dst[i++], range, sizeof(*range));
        range = zend_llist_get_next(src);
     }

    return dst;
}

/* Construct a redisCluster object */
PHP_REDIS_API redisCluster *cluster_create(double timeout, double read_timeout,
                                           int failover, int persistent)
{
    redisCluster *c;

    /* Actual our actual cluster structure */
    c = ecalloc(1, sizeof(redisCluster));

    /* Initialize flags and settings */
    c->flags = ecalloc(1, sizeof(RedisSock));
    c->flags->type = REDIS_SOCK_CLUSTER;
    c->flags->timeout = timeout;
    c->flags->read_timeout = read_timeout;
    c->flags->persistent = persistent;
    c->subscribed_slot = -1;
    c->clusterdown = 0;
    c->failover = failover;
    c->err = NULL;

    /* Set up our waitms based on timeout */
    c->waitms = cluster_calc_waitms(timeout, read_timeout);

    /* Allocate our seeds hash table */
    ALLOC_HASHTABLE(c->seeds);
    zend_hash_init(c->seeds, 0, NULL, ht_free_seed, 0);

    /* Allocate our nodes HashTable */
    ALLOC_HASHTABLE(c->nodes);
    zend_hash_init(c->nodes, 0, NULL, ht_free_node, 0);

    return c;
}

PHP_REDIS_API void
cluster_free(redisCluster *c, int free_ctx)
{
    /* Disconnect from each node we're connected to */
    cluster_disconnect(c, 0);

    /* Free any allocated prefix */
    if (c->flags->prefix) zend_string_release(c->flags->prefix);

    redis_sock_free_auth(c->flags);
    redis_sock_free_context(c->flags);

    efree(c->flags);

    /* Call hash table destructors */
    zend_hash_destroy(c->seeds);
    zend_hash_destroy(c->nodes);

    /* Free hash tables themselves */
    efree(c->seeds);
    efree(c->nodes);

    /* Free any error we've got */
    if (c->err) zend_string_release(c->err);

    if (c->cache_key) {
        /* Invalidate persistent cache if the cluster has changed */
        if (c->redirections) {
            zend_hash_del(&EG(persistent_list), c->cache_key);
        }

        /* Release our hold on the cache key */
        zend_string_release(c->cache_key);
    }

    /* Free structure itself */
    if (free_ctx) efree(c);
}

/* Create a cluster slot cache structure */
PHP_REDIS_API
redisCachedCluster *cluster_cache_create(zend_string *hash, HashTable *nodes) {
    redisCachedCluster *cc;
    redisCachedMaster *cm;
    redisClusterNode *node;
    const redisClusterNode *slave;

    cc = pecalloc(1, sizeof(*cc), 1);
    cc->hash = zend_string_dup(hash, 1);

    /* Copy nodes */
    cc->master = pecalloc(zend_hash_num_elements(nodes), sizeof(*cc->master), 1);
    ZEND_HASH_FOREACH_PTR(nodes, node) {
        /* Skip slaves and ASK-only nodes without advertised slot ranges */
        if (node == NULL || node->slave || zend_llist_count(&node->slots) == 0) continue;

        cm = &cc->master[cc->count];

        /* Duplicate host/port and clone slot ranges */
        cm->host.addr = zend_string_dup(node->sock->host, 1);
        cm->host.port = node->sock->port;

        /* Copy over slot ranges */
        cm->slot = slot_range_list_clone(&node->slots, &cm->slots);

        /* Attach any slave nodes we have. */
        if (node->slaves) {
            /* Allocate memory for slaves */
            cm->slave = pecalloc(zend_hash_num_elements(node->slaves), sizeof(*cm->slave), 1);

            /* Copy host/port information for each slave */
            ZEND_HASH_FOREACH_PTR(node->slaves, slave) {
                cm->slave[cm->slaves].addr = zend_string_dup(slave->sock->host, 1);
                cm->slave[cm->slaves].port = slave->sock->port;
                cm->slaves++;
            } ZEND_HASH_FOREACH_END();
        }

        cc->count++;
    } ZEND_HASH_FOREACH_END();

    return cc;
}

static void cluster_free_cached_master(redisCachedMaster *cm) {
    size_t i;

    /* Free each slave entry */
    for (i = 0; i < cm->slaves; i++) {
        zend_string_release(cm->slave[i].addr);
    }

    /* Free other elements */
    zend_string_release(cm->host.addr);
    pefree(cm->slave, 1);
    pefree(cm->slot, 1);
}

static redisClusterNode*
cached_master_clone(const redisCluster *c, const redisCachedMaster *cm) {
    redisClusterNode *node;
    size_t i;

    node = cluster_node_create(c, ZSTR_VAL(cm->host.addr), ZSTR_LEN(cm->host.addr),
                               cm->host.port, cm->slots ? cm->slot[0].low : 0, 0);

    /* Now copy in our slot ranges */
    for (i = 0; i < cm->slots; i++) {
        zend_llist_add_element(&node->slots, &cm->slot[i]);
    }

    return node;
}

/* Destroy a persistent cached cluster */
PHP_REDIS_API void cluster_cache_free(redisCachedCluster *rcc) {
    size_t i;

    /* Free masters */
    for (i = 0; i < rcc->count; i++) {
        cluster_free_cached_master(&rcc->master[i]);
    }

    zend_string_release(rcc->hash);
    pefree(rcc->master, 1);
    pefree(rcc, 1);
}

/* Initialize cluster from cached slots */
PHP_REDIS_API
void cluster_init_cache(redisCluster *c, const redisCachedCluster *cc) {
    RedisSock *sock;
    redisClusterNode *mnode, *slave;
    const redisCachedMaster *cm;
    char key[1024];
    int keylen;
    size_t i, j, s;
    int *map;

    /* Randomize seeds */
    if (cc->count == 0) {
        return;
    }
    map = emalloc(sizeof(*map) * cc->count);
    for (i = 0; i < cc->count; i++) map[i] = i;
    fyshuffle(map, cc->count);

    /* Duplicate the hash key so we can invalidate when redirected */
    if (c->cache_key) {
        zend_string_release(c->cache_key);
    }
    c->cache_key = zend_string_copy(cc->hash);

    /* Iterate over masters */
    for (i = 0; i < cc->count; i++) {
        /* Grab the next master */
        cm = &cc->master[map[i]];

        /* Hash our host and port */
        keylen = cluster_fmt_node_key(key, sizeof(key), ZSTR_VAL(cm->host.addr), cm->host.port);
        if (keylen < 0) {
            continue;
        }

        /* Create socket */
        sock = redis_sock_create(REDIS_SOCK_CLUSTER, ZSTR_VAL(cm->host.addr),
                                 ZSTR_LEN(cm->host.addr), cm->host.port,
                                 c->flags->timeout, c->flags->read_timeout,
                                 c->flags->persistent, NULL, 0);

        /* Credentials and stream context */
        redis_sock_set_auth(sock, c->flags->user, c->flags->pass);
        redis_sock_set_context(sock, c->flags->context);

        /* Add to seed nodes */
        zend_hash_str_update_ptr(c->seeds, key, keylen, sock);

        /* Create master node */
        mnode = cached_master_clone(c, cm);

        /* Add our master */
        zend_hash_str_update_ptr(c->nodes, key, keylen, mnode);

        /* Attach any slaves */
        for (s = 0; s < cm->slaves; s++) {
            const zend_string *host = cm->slave[s].addr;
            slave = cluster_node_create(c, ZSTR_VAL(host), ZSTR_LEN(host), cm->slave[s].port, 0, 1);
            cluster_node_add_slave(mnode, slave);
        }

        /* Hook up direct slot access */
        for (j = 0; j < cm->slots; j++) {
            for (s = cm->slot[j].low; s <= cm->slot[j].high; s++) {
                c->master[s] = mnode;
            }
        }
    }

    efree(map);
}

/* Initialize seeds.  By the time we get here we've already validated our
 * seeds array and know we have a non-empty array of strings all in
 * host:port format. */
PHP_REDIS_API void
cluster_init_seeds(redisCluster *c, zend_string *const *seeds, uint32_t nseeds)
{
    RedisSock *sock;
    const char *seed;
    char key[1024];
    size_t host_len;
    int key_len, port, *map;
    uint32_t i;

    /* Get a randomized order to hit our seeds */
    map = ecalloc(nseeds, sizeof(*map));
    for (i = 0; i < nseeds; i++) map[i] = i;
    fyshuffle(map, nseeds);

    for (i = 0; i < nseeds; i++) {
        seed = ZSTR_VAL(seeds[map[i]]);

        if (!cluster_parse_seed(seed, ZSTR_LEN(seeds[map[i]]), &host_len, &port)) {
            continue;
        }

        // Allocate a structure for this seed
        sock = redis_sock_create(REDIS_SOCK_CLUSTER, seed, host_len,
                                 port, c->flags->timeout,
                                 c->flags->read_timeout,
                                 c->flags->persistent, NULL, 0);

        /* Credentials and context */
        redis_sock_set_auth(sock, c->flags->user, c->flags->pass);
        redis_sock_set_context(sock, c->flags->context);

        // Index this seed by host/port
        key_len = cluster_fmt_node_key(key, sizeof(key), ZSTR_VAL(sock->host),
            sock->port);
        if (key_len < 0) {
            redis_free_socket(sock);
            continue;
        }

        // Add to our seed HashTable
        zend_hash_str_update_ptr(c->seeds, key, key_len, sock);
    }

    efree(map);
}

/* Initial mapping of our cluster keyspace */
PHP_REDIS_API int cluster_map_keyspace(redisCluster *c) {
    RedisSock *seed;
    clusterReply *slots = NULL;
    int mapped = 0;

    // Iterate over seeds until we can get slots
    ZEND_HASH_FOREACH_PTR(c->seeds, seed) {
        // Attempt to connect to this seed node
        if (seed == NULL || redis_sock_server_open(seed) != SUCCESS) {
            continue;
        }

        // Parse out cluster nodes.  Flag mapped if we are valid
        slots = cluster_get_slots(seed);
        if (slots) {
            mapped = !cluster_map_slots(c, slots);
            // Bin anything mapped, if we failed somewhere
            if (!mapped) {
                zend_hash_clean(c->nodes);
                memset(c->master, 0, sizeof(c->master));
            }
            cluster_free_reply(slots, 1);
        }
        redis_sock_disconnect(seed, !mapped, 1);
        if (mapped) break;
    } ZEND_HASH_FOREACH_END();

    // Throw an exception if we couldn't map
    if (!mapped) {
        CLUSTER_THROW_EXCEPTION("Couldn't map cluster keyspace using any provided seed", 0);
        return FAILURE;
    }

    return SUCCESS;
}

/* Parse the MOVED OR ASK redirection payload when we get such a response
 * and apply this information to our cluster.  If we encounter a parse error
 * nothing in the cluster will be modified, and -1 is returned. */
static int cluster_set_redirection(redisCluster* c, char *msg, size_t msg_len, int moved)
{
    char *host, *port, *endptr;
    const size_t prefix_len = moved ? MOVED_LEN : ASK_LEN;
    size_t host_len;

    if (msg_len <= prefix_len || memchr(msg, '\0', msg_len) != NULL) {
        return -1;
    }

    /* Move past "MOVED " or "ASK " */
    msg += prefix_len;

    /* Make sure we can find host */
    if ((host = strchr(msg, ' ')) == NULL) return -1;
    *host++ = '\0';

    /* Find port, searching right to left in case of IPv6 */
    if ((port = strrchr(host, ':')) == NULL) return -1;
    *port++ = '\0';

    /* Host must be non-empty and fit in our buffer */
    host_len = (size_t)(port - host - 1);
    if (host_len == 0 || host_len >= sizeof(c->redir_host)) return -1;

    if (msg[0] < '0' || msg[0] > '9' || port[0] < '0' || port[0] > '9') {
        return -1;
    }

    errno = 0;
    const long slot_val = strtol(msg, &endptr, 10);
    if (endptr == msg || *endptr != '\0' || errno == ERANGE ||
        slot_val < 0 || slot_val >= REDIS_CLUSTER_SLOTS)
    {
        return -1;
    }

    errno = 0;
    const long port_val = strtol(port, &endptr, 10);
    if (endptr == port || *endptr != '\0' || errno == ERANGE ||
        port_val <= 0 || port_val > 65535)
    {
        return -1;
    }

    /* The Redis Cluster specification suggests clients do not update
     * their slot mapping for an ASK redirection, only for MOVED */
    if (moved) c->redirections++;

    // Success, apply it
    c->redir_type = moved ? REDIR_MOVED : REDIR_ASK;

    c->redir_host_len = (int)host_len;
    memcpy(c->redir_host, host, host_len);
    c->redir_host[host_len] = '\0';

    c->redir_slot = (unsigned short)slot_val;
    c->redir_port = (unsigned short)port_val;

    return 0;
}

static int cluster_is_reply_type(REDIS_REPLY_TYPE type) {
    return type == TYPE_LINE || type == TYPE_INT || type == TYPE_ERR ||
           type == TYPE_BULK || type == TYPE_MULTIBULK;
}

/* Once we write a command to a node in our cluster, this function will check
 * the reply type and extract information from those that will specify a length
 * bit.  If we encounter an error condition, we'll check for MOVED or ASK
 * redirection, parsing out slot host and port so the caller can take
 * appropriate action.
 *
 * In the case of a non MOVED/ASK error, we will set our cluster error
 * condition so GetLastError can be queried by the client.
 *
 * This function will return -1 on a critical error (e.g. parse/communication
 * error, 0 if no redirection was encountered, and 1 if the data was moved. */
static int cluster_check_response(redisCluster *c, REDIS_REPLY_TYPE *reply_type)
{
    size_t sz;

    // Clear out any prior error state and our last line response
    cluster_clear_error(c);
    cluster_clear_reply(c);

    /* Options are set on the cluster but replies are read by its nodes */
    c->cmd_sock->serializer = c->flags->serializer;
    c->cmd_sock->compression = c->flags->compression;
    c->cmd_sock->pack_ignore_numbers = c->flags->pack_ignore_numbers;
    c->cmd_sock->null_mbulk_as_null = c->flags->null_mbulk_as_null;

    if (-1 == redis_check_eof(c->cmd_sock, 1, 1) ||
       EOF == (*reply_type = redis_sock_getc(c->cmd_sock)) ||
       !cluster_is_reply_type(*reply_type))
    {
        goto failure;
    }

    // In the event of an ERROR, check if it's a MOVED/ASK error
    if (*reply_type == TYPE_ERR) {
        char inbuf[4096];
        size_t nbytes;
        int moved;

        // Attempt to read the error
        if (redis_sock_gets(c->cmd_sock, inbuf, sizeof(inbuf), &nbytes) < 0) {
            goto failure;
        }

        // Check for MOVED or ASK redirection
        if ((moved = cluster_is_moved(inbuf, nbytes)) || cluster_is_ask(inbuf, nbytes)) {
            /* Make sure we can parse the redirection host and port */
            return !cluster_set_redirection(c, inbuf, nbytes, moved) ? 1 : -1;
        }
        // Capture the error string Redis returned
        cluster_set_err(c, inbuf, nbytes);
        return 0;
    }

    // Fetch the first line of our response from Redis.
    if (redis_sock_gets(c->cmd_sock,c->line_reply,sizeof(c->line_reply),
                       &sz) < 0)
    {
        goto failure;
    }

    if (cluster_parse_reply_len(c, *reply_type, sz) == FAILURE) {
        goto failure;
    }

    // Clear out any previous error, and return that the data is here
    cluster_clear_error(c);
    return 0;

failure:
    /* The rest of this reply may still arrive, so the next command on this
     * socket would read it as its own reply. */
    redis_sock_disconnect(c->cmd_sock, 1, 1);
    return -1;
}

/* Disconnect from each node we're connected to */
PHP_REDIS_API void cluster_disconnect(redisCluster *c, int force) {
    const redisClusterNode *node, *slave;

    ZEND_HASH_FOREACH_PTR(c->nodes, node) {
        if (node == NULL) continue;

        /* Disconnect from the master */
        redis_sock_disconnect(node->sock, force, 1);

        /* We also want to disconnect any slave connections so they will be pooled
         * in the event we are using persistent connections and connection pooling. */
        if (node->slaves) {
            ZEND_HASH_FOREACH_PTR(node->slaves, slave) {
                redis_sock_disconnect(slave->sock, force, 1);
            } ZEND_HASH_FOREACH_END();
        }
    } ZEND_HASH_FOREACH_END();
}

/* Give every seed and node our read timeout, applying it at once to the ones
 * that are connected, as Redis::setOption() does for its stream.  c->waitms
 * keeps the value the constructor gave it. */
PHP_REDIS_API void cluster_set_read_timeout(redisCluster *c) {
    const redisClusterNode *node, *slave;
    RedisSock *seed;

    ZEND_HASH_FOREACH_PTR(c->seeds, seed) {
        redis_sock_set_read_timeout(seed, c->flags->read_timeout);
    } ZEND_HASH_FOREACH_END();

    ZEND_HASH_FOREACH_PTR(c->nodes, node) {
        if (node == NULL) continue;

        redis_sock_set_read_timeout(node->sock, c->flags->read_timeout);

        if (node->slaves) {
            ZEND_HASH_FOREACH_PTR(node->slaves, slave) {
                redis_sock_set_read_timeout(slave->sock, c->flags->read_timeout);
            } ZEND_HASH_FOREACH_END();
        }
    } ZEND_HASH_FOREACH_END();
}

PHP_REDIS_API int cluster_reconnect(redisCluster *c) {
    const redisClusterNode *node, *slave;
    RedisSock **socks;
    size_t count = 0, capacity = zend_hash_num_elements(c->nodes);
    int ret = SUCCESS;

    ZEND_HASH_FOREACH_PTR(c->nodes, node) {
        if (node && node->slaves)
            capacity += zend_hash_num_elements(node->slaves);
    } ZEND_HASH_FOREACH_END();
    socks = safe_emalloc(capacity, sizeof(*socks), 0);

    /* Skip ASK-only targets. They are reopened on demand by a later ASK. */
    ZEND_HASH_FOREACH_PTR(c->nodes, node) {
        if (node == NULL || !cluster_node_is_master(c, node)) continue;
        socks[count++] = node->sock;
        if (node->slaves) {
            ZEND_HASH_FOREACH_PTR(node->slaves, slave) {
                if (slave->sock->stream)
                    socks[count++] = slave->sock;
            } ZEND_HASH_FOREACH_END();
        }
    } ZEND_HASH_FOREACH_END();

    /* Close every old connection before opening any replacement. */
    cluster_disconnect(c, 1);
    cluster_clear_error(c);
    for (size_t i = 0; i < count; i++) {
        if (redis_sock_reconnect(socks[i]) != SUCCESS) {
            /* A dropped handshake throws RedisException. Report it as the
             * documented RedisClusterException, which chains the original
             * as its previous exception. */
            if (!EG(exception) ||
                !instanceof_function(EG(exception)->ce, redis_cluster_exception_ce))
            {
                CLUSTER_THROW_EXCEPTION(socks[i]->err ? ZSTR_VAL(socks[i]->err) :
                                        "Failed to reconnect", 0);
            }
            cluster_disconnect(c, 1);
            ret = FAILURE;
            break;
        }
    }
    efree(socks);
    return ret;
}

/* This method attempts to write our command at random to the master and any
 * attached slaves, until we either successufly do so, or fail. */
static int cluster_dist_write(redisCluster *c, const char *cmd, size_t sz,
                              int nomaster)
{
    int i, count = 1, stack_nodes[16], *nodes;
    RedisSock *redis_sock;

    /* Determine our overall node count */
    if (c->master[c->cmd_slot] == NULL) {
        return -1;
    }
    if (c->master[c->cmd_slot]->slaves) {
        count += zend_hash_num_elements(c->master[c->cmd_slot]->slaves);
    }

    /* A shard's replica count is tiny in practice, so serve the common case
     * from the stack and only fall back to the heap for huge fan-outs. */
    nodes = count <= (int)(sizeof(stack_nodes) / sizeof(stack_nodes[0]))
          ? stack_nodes : emalloc(sizeof(int) * count);

    /* Populate our array with the master and each of it's slaves, then
     * randomize them, so we will pick from the master or some slave.  */
    for (i = 0; i < count; i++) nodes[i] = i;
    fyshuffle(nodes, count);

    /* Iterate through our nodes until we find one we can write to or fail */
    for (i = 0; i < count; i++) {
        /* Skip if this is the master node and we don't want to query that */
        if (nomaster && nodes[i] == 0)
           continue;

        /* Get the slave for this index */
        redis_sock = cluster_slot_sock(c, c->cmd_slot, nodes[i]);
        if (!redis_sock) continue;

        if (nodes[i] == 0 ? cluster_send_payload(redis_sock, cmd, sz)
                          : cluster_send_replica_payload(redis_sock, cmd, sz))
        {
            c->cmd_sock = redis_sock;
            if (nodes != stack_nodes) efree(nodes);
            return 0;
        }
    }

    /* Clean up our shuffled array */
    if (nodes != stack_nodes) efree(nodes);

    /* Couldn't send to the master or any slave */
    return -1;
}

/* Attempt to write our command to the current c->cmd_sock socket.  For write
 * commands, we attempt to query the master for this slot, and in the event of
 * a failure, try to query every remaining node for a redirection.
 *
 * If we're issuing a readonly command, we use one of three strategies, depending
 * on our redisCluster->failover setting.
 *
 * REDIS_FAILOVER_NONE:
 *   The command is treated just like a write command, and will only be executed
 *   against the known master for this slot.
 * REDIS_FAILOVER_ERROR:
 *   If we're unable to communicate with this slot's master, we attempt the query
 *   against any slaves (at random) that this master has.
 * REDIS_FAILOVER_DISTRIBUTE:
 *   We pick at random from the master and any slaves it has.  This option will
 *   load balance between masters and slaves
 * REDIS_FAILOVER_DISTRIBUTE_SLAVES:
 *   We pick at random from slave nodes of a given master.  This option is
 *   used to load balance read queries against N slaves.
 *
 * Once we are able to find a node we can write to, we check for MOVED or
 * ASKING redirection, such that the keyspace can be updated.
*/
static int cluster_sock_write(redisCluster *c, const char *cmd, size_t sz,
                              int direct)
{
    const redisClusterNode *seed_node;

    /* First try the socket requested */
    RedisSock *const redis_sock = c->cmd_sock;

    /* Readonly failover must not override an ASK target, since ASKING was sent
     * directly to c->cmd_sock. */
    const int failover = c->redir_type != REDIR_ASK && c->readonly &&
        c->failover != REDIS_FAILOVER_NONE ? c->failover : REDIS_FAILOVER_NONE;

    /* If in ASK redirection, get/create the node for that host:port, otherwise
     * just use the command socket. */
    if (c->redir_type == REDIR_ASK) {
        if (cluster_send_asking(c->cmd_sock) < 0) {
            return -1;
        }
    }

    /* Attempt to send our command payload to the cluster.  If we're not set up
     * to failover, just try the master.  If we're configured to failover on
     * error, try the master and then fall back to any slaves.  When we're set
     * up to distribute the commands, try to write to any node on this slot
     * at random. */
    if (failover == REDIS_FAILOVER_NONE) {
        /* Success if we can send our payload to the master */
        if (cluster_send_payload(redis_sock, cmd, sz)) return 0;
    } else if (failover == REDIS_FAILOVER_ERROR) {
        /* Try the master, then fall back to any slaves we may have */
        if (cluster_send_payload(redis_sock, cmd, sz) ||
           !cluster_dist_write(c, cmd, sz, 1)) return 0;
    } else {
        /* Include or exclude master node depending on failover option and
         * attempt to make our write */
        const int nomaster = failover == REDIS_FAILOVER_DISTRIBUTE_SLAVES;
        if (!cluster_dist_write(c, cmd, sz, nomaster)) {
            /* We were able to write to a master or slave at random */
            return 0;
        }
    }

    /* Don't fall back if direct communication with this slot is required. */
    if (direct) return -1;

    /* Fall back by attempting the request against every known node */
    ZEND_HASH_FOREACH_PTR(c->nodes, seed_node) {
        /* Skip this node if it's the one that failed, or if it's a slave */
        if (seed_node == NULL || seed_node->sock == redis_sock || seed_node->slave) continue;

        /* Connect to this node if we haven't already and attempt to write our request to this node */
        if (cluster_send_payload(seed_node->sock, cmd, sz)) {
            c->cmd_slot = seed_node->slot;
            c->cmd_sock = seed_node->sock;
            return 0;
        }
    } ZEND_HASH_FOREACH_END();

    /* We were unable to write to any node in our cluster */
    return -1;
}

/* Helper to find if we've got a host:port mapped in our cluster nodes. */
static redisClusterNode *cluster_find_node(const redisCluster *c, const char *host,
                                           unsigned short port)
{
    char key[1024];
    const int key_len = cluster_fmt_node_key(key, sizeof(key), host, port);
    if (key_len < 0) {
        return NULL;
    }

    return zend_hash_str_find_ptr(c->nodes, key, key_len);
}

/* Provided a redisCluster object, the slot where we thought data was and
 * the slot where data was moved, update our node mapping */
static int cluster_update_slot(redisCluster *c) {
    redisClusterNode *node;
    char key[1024];
    int klen;

    /* Do we already have the new slot mapped */
    if (c->master[c->redir_slot]) {
        /* No need to do anything if it's the same node */
        if (cluster_redir_matches(c, cluster_slot_master_sock(c, c->redir_slot))) {
            return SUCCESS;
        }

        /* Check to see if we have this new node mapped */
        node = cluster_find_node(c, c->redir_host, c->redir_port);

        if (node) {
            /* Just point to this slot */
            c->master[c->redir_slot] = node;
        } else {
            /* If the redirected node is a replica of the previous slot owner, a failover has taken place.
            We must then remap the cluster's keyspace in order to update the cluster's topology. */
            const redisClusterNode *prev_master = cluster_slot(c, c->redir_slot);
            if (prev_master->slaves != NULL) {
                const redisClusterNode *slave;
                ZEND_HASH_FOREACH_PTR(prev_master->slaves, slave) {
                    if (slave == NULL) {
                        continue;
                    }
                    if (cluster_redir_matches(c, slave->sock)) {
                        // Detected a failover, the redirected node was a replica
                        // Remap the cluster's keyspace
                        if (cluster_map_keyspace(c) == FAILURE) {
                            CLUSTER_THROW_EXCEPTION("Failed to remap cluster keyspace after failover", 0);
                            return FAILURE;
                        }
                        return SUCCESS;
                    }
                } ZEND_HASH_FOREACH_END();
            }

            /* Create our node */
            klen = cluster_fmt_node_key(key, sizeof(key), c->redir_host, c->redir_port);
            if (klen < 0) {
                return FAILURE;
            }
            node = cluster_node_create(c, c->redir_host, c->redir_host_len,
                c->redir_port, c->redir_slot, 0);

            /* Our node is new, so keep track of it for cleanup */
            zend_hash_str_update_ptr(c->nodes, key, klen, node);

            /* Now point our slot at the node */
            c->master[c->redir_slot] = node;
        }
    } else {
        /* Check to see if the ip and port are mapped */
        node = cluster_find_node(c, c->redir_host, c->redir_port);
        if (!node) {
            klen = cluster_fmt_node_key(key, sizeof(key), c->redir_host, c->redir_port);
            if (klen < 0) {
                return FAILURE;
            }
            node = cluster_node_create(c, c->redir_host, c->redir_host_len,
                c->redir_port, c->redir_slot, 0);
            zend_hash_str_update_ptr(c->nodes, key, klen, node);
        }

        /* Map the slot to this node */
        c->master[c->redir_slot] = node;
    }

    /* Update slot inside of node, so it can be found for command sending */
    node->slot = c->redir_slot;

    /* Make sure we unflag this node as a slave, as Redis Cluster will only ever
     * direct us to master nodes. */
    node->slave = 0;
    return SUCCESS;
}

/* Abort any transaction in process, by sending DISCARD to any nodes that
 * have active transactions in progress.  If we can't send DISCARD, we need
 * to disconnect as it would leave us in an undefined state. */
PHP_REDIS_API int cluster_abort_exec(redisCluster *c) {
    const clusterFoldItem *fi = c->multi_head;

    /* Loop through our fold items */
    while (fi) {
        if (fi->slot < REDIS_CLUSTER_SLOTS && c->master[fi->slot] &&
            cluster_slot_master_sock(c, fi->slot)->mode == MULTI)
        {
            if (cluster_send_discard(c, fi->slot) < 0) {
                cluster_disconnect(c, 1);
                return -1;
            }
            cluster_slot_master_sock(c, fi->slot)->mode = ATOMIC;
            cluster_slot_master_sock(c, fi->slot)->watching = 0;
        }
        fi = fi->next;
    }

    /* Update our overall cluster state */
    c->flags->mode = ATOMIC;

    /* Success */
    return 0;
}

/* Iterate through our slots, looking for the host/port in question.  This
 * should perform well enough as in almost all situations, a few or a few
 * dozen servers will map all the slots */
PHP_REDIS_API short cluster_find_slot(const redisCluster *c, const char *host,
                               unsigned short port)
{
    int i;

    for (i = 0; i < REDIS_CLUSTER_SLOTS; i++) {
        if (c->master[i] && c->master[i]->sock &&
           c->master[i]->sock->port == port &&
           !strcasecmp(ZSTR_VAL(c->master[i]->sock->host), host))
        {
            return i;
        }
    }

    // We didn't find it
    return -1;
}

/* Send a command to a specific slot */
PHP_REDIS_API int
cluster_send_slot(redisCluster *c, short slot, const char *cmd, size_t cmd_len,
                  REDIS_REPLY_TYPE rtype)
{
    if (slot < 0 || slot >= REDIS_CLUSTER_SLOTS || !cluster_slot(c, slot)) {
        zend_throw_exception_ex(redis_cluster_exception_ce, 0,
            "The slot %d is not covered by any node in this cluster", slot);
        return -1;
    }

    /* Clear any stale redirection state before issuing a direct slot command */
    c->redir_type = REDIR_NONE;

    /* Point our cluster to this slot and it's socket */
    c->cmd_slot = slot;
    c->cmd_sock = cluster_slot_master_sock(c, slot);
    if (redis_sock_reject_pending(c->cmd_sock, redis_cluster_exception_ce)) {
        return -1;
    }

    /* Enable multi mode on this slot if we've been directed to but haven't
     * send it to this node yet */
    if (c->flags->mode == MULTI && c->cmd_sock->mode != MULTI) {
        if (cluster_send_multi(c, slot) == -1) {
            CLUSTER_THROW_EXCEPTION("Unable to enter MULTI mode on requested slot", 0);
            return -1;
        }
    }

    /* Try the slot */
    if (cluster_sock_write(c, cmd, cmd_len, 1) == -1) {
        return -1;
    }
    c->flags->txBytes += cmd_len;

    /* Check our response */
    if (cluster_check_response(c, &c->reply_type) != 0) {
        c->redir_type = REDIR_NONE;
        return -1;
    }

    if (rtype != TYPE_EOF && !cluster_expect_reply_type(c, rtype)) {
        return -1;
    }

    /* Success */
    return 0;
}

/* Send a command to given slot in our cluster.  If we get a MOVED or ASK error
 * we attempt to send the command to the node as directed. */
PHP_REDIS_API short cluster_send_command(redisCluster *c, short slot, const char *cmd,
                                         size_t cmd_len)
{
    int resp = -1, timedout = 0;
    unsigned int redirects = 0;

    if (slot < 0 || slot >= REDIS_CLUSTER_SLOTS || !cluster_slot(c, slot)) {
        zend_throw_exception_ex(redis_cluster_exception_ce, 0,
            "The slot %d is not covered by any node in this cluster", slot);
        return -1;
    }

    /* Reset any stale redirection state from a previous failed command */
    c->redir_type = REDIR_NONE;

    /* Set the slot we're operating against as well as it's socket.  These can
     * change during our request loop if we have a master failure and are
     * configured to fall back to slave nodes, or if we have to fall back to
     * a different slot due to no nodes serving this slot being reachable. */
    c->cmd_slot = slot;
    c->cmd_sock = cluster_slot_master_sock(c, slot);
    if (redis_sock_reject_pending(c->cmd_sock, redis_cluster_exception_ce)) {
        return -1;
    }

    /* Get the current time in milliseconds to handle any timeout */
    const long long msstart = c->waitms ? mstime() : 0;

    /* Our main cluster request/reply loop.  This loop runs until we're able to
     * get a valid reply from a node, hit our "request" timeout, or encounter a
     * CLUSTERDOWN state from Redis Cluster. */
    do {
        /* Send MULTI to the socket if we're in MULTI mode but haven't yet */
        if (c->flags->mode == MULTI && c->cmd_sock->mode != MULTI) {
            /* We have to fail if we can't send MULTI to the node */
            if (cluster_send_multi(c, slot) == -1) {
                c->redir_type = REDIR_NONE;
                CLUSTER_THROW_EXCEPTION("Unable to enter MULTI mode on requested slot", 0);
                return -1;
            }
        }

        /* Attempt to deliver our command to the node, and that failing, to any
         * node until we find one that is available. */
        if (cluster_sock_write(c, cmd, cmd_len, 0) == -1) {
            /* We have to abort, as no nodes are reachable */
            c->redir_type = REDIR_NONE;
            cluster_cache_clear(c);
            CLUSTER_THROW_EXCEPTION("Can't communicate with any node in the cluster", 0);
            return -1;
        }

        /* Clear ASK state once cluster_sock_write has consumed it */
        c->redir_type = REDIR_NONE;

        /* Check response and short-circuit on success or communication error */
        resp = cluster_check_response(c, &c->reply_type);
        if (resp <= 0) {
            break;
        }

        /* Handle MOVED or ASKING redirection */
        if (resp == 1) {
           /* Abort if we're in a transaction as it will be invalid */
           if (c->flags->mode == MULTI) {
               c->redir_type = REDIR_NONE;
               CLUSTER_THROW_EXCEPTION("Can't process MULTI sequence when cluster is resharding", 0);
               return -1;
           }

           if (c->redir_type == REDIR_MOVED) {
               /* For MOVED redirection we want to update our cached mapping */
               if (FAILURE == cluster_update_slot(c)) {
                   c->redir_type = REDIR_NONE;
                   return -1;
               }
               /* Restore target slot in case a fallback write changed cmd_slot */
               c->cmd_slot = slot;
               /* A failover remap can leave this slot unmapped */
               c->cmd_sock = cluster_slot(c, slot) ? cluster_slot_master_sock(c, slot) : NULL;
               /* Verify slot is valid after update */
               if (!c->cmd_sock) {
                   c->redir_type = REDIR_NONE;
                   CLUSTER_THROW_EXCEPTION("Socket for slot is NULL after MOVED redirection", 0);
                   return -1;
               }
           } else if (c->redir_type == REDIR_ASK) {
               /* For ASK redirection we want to redirect but not update slot mapping */
               c->cmd_slot = slot;
               c->cmd_sock = cluster_get_asking_sock(c);
               /* Verify socket from ASK redirection */
               if (!c->cmd_sock) {
                   c->redir_type = REDIR_NONE;
                   CLUSTER_THROW_EXCEPTION("Socket is NULL after ASK redirection", 0);
                   return -1;
               }
           }
        }

        /* See if we've timed out in the command loop */
        if (c->waitms) {
            timedout = mstime() - msstart >= c->waitms;
        } else if (++redirects >= CLUSTER_MAX_REDIRECTS) {
            timedout = 1;
        }
    } while (!c->clusterdown && !timedout);

    /* Always clear redirection state before returning */
    c->redir_type = REDIR_NONE;

    // If we've detected the cluster is down, throw an exception
    if (c->clusterdown) {
        cluster_cache_clear(c);
        CLUSTER_THROW_EXCEPTION("The Redis Cluster is down (CLUSTERDOWN)", 0);
        return -1;
    } else if (timedout || resp == -1) {
        // Make sure the socket is reconnected, it such that it is in a clean state
        redis_sock_disconnect(c->cmd_sock, 1, 1);
        cluster_cache_clear(c);

        if (timedout) {
            CLUSTER_THROW_EXCEPTION("Timed out attempting to find data in the correct node!", 0);
        } else {
            CLUSTER_THROW_EXCEPTION("Error processing response from Redis node!", 0);
        }

        return -1;
    }

    // Success, return the slot where data exists.
    return 0;
}

/* Run a response handler for the reply waiting on c->cmd_sock.  Unserializing
 * can run code that replaces the nodes of the cluster, so hold on to the socket
 * until the whole reply has been read. */
PHP_REDIS_API void
cluster_process_resp(INTERNAL_FUNCTION_PARAMETERS, redisCluster *c,
                     cluster_cb cb, RedisCmdCtx ctx)
{
    RedisSock *redis_sock = c->cmd_sock;

    redis_sock_addref(redis_sock);
    cb(INTERNAL_FUNCTION_PARAM_PASSTHRU, c, ctx);
    redis_sock_release(redis_sock);
}

/* RedisCluster response handlers.  These methods all have the same prototype
 * and set the proper return value for the calling cluster method.  These
 * methods will never be called in the case of a communication error when
 * we try to send the request to the Cluster *or* if a non MOVED or ASK
 * error is encountered, in which case our response processing macro will
 * short circuit and RETURN_FALSE, as the error will have already been
 * consumed. */

/* RAW bulk response handler */
PHP_REDIS_API void cluster_bulk_raw_resp(INTERNAL_FUNCTION_PARAMETERS,
                                  redisCluster *c, RedisCmdCtx ctx)
{
    char *resp;

    // Make sure we can read the response
    if (c->reply_type != TYPE_BULK ||
       (resp = redis_sock_read_bulk_reply(c->cmd_sock, c->reply_len)) == NULL)
    {
        if (c->reply_type != TYPE_BULK) {
            cluster_discard_unexpected_reply(c);
        }
        CLUSTER_RETURN_FALSE(c);
    }

    // Return our response raw
    CLUSTER_RETURN_STRING(c, resp, c->reply_len);
    efree(resp);
}

static int cluster_bulk_resp_to_zval(redisCluster *c, zval *zdst) {
    zend_string *resp;

    if (c->reply_type != TYPE_BULK || c->reply_len == -1 ||
        (resp = redis_sock_read_bulk_zstr(c->cmd_sock, c->reply_len)) == NULL)
    {
        if (c->reply_type != TYPE_BULK) {
            cluster_discard_unexpected_reply(c);
            c->reply_len = 0;
        }
        ZVAL_FALSE(zdst);
        return FAILURE;
    }

    redis_unpack_zstr(c->flags, resp, zdst);

    return SUCCESS;
}

/* BULK response handler */
PHP_REDIS_API void cluster_bulk_resp(INTERNAL_FUNCTION_PARAMETERS, redisCluster *c,
                                     RedisCmdCtx ctx)
{
    zval zret = {0};

    cluster_bulk_resp_to_zval(c, &zret);

    if (!cluster_in_exec(c)) {
        RETVAL_ZVAL(&zret, 0, 1);
    } else {
        add_next_index_zval(&c->multi_resp, &zret);
    }
}

PHP_REDIS_API void
cluster_bulk_withmeta_resp(INTERNAL_FUNCTION_PARAMETERS, redisCluster *c,
                           RedisCmdCtx ctx)
{
    zval zbulk, zmeta;

    cluster_bulk_resp_to_zval(c, &zbulk);

    redis_with_metadata(&zmeta, &zbulk, c->reply_len);

    if (!cluster_in_exec(c)) {
        RETVAL_ZVAL(&zmeta, 0, 1);
    } else {
        add_next_index_zval(&c->multi_resp, &zmeta);
    }
}

/* Bulk response where we expect a double */
PHP_REDIS_API void cluster_dbl_resp(INTERNAL_FUNCTION_PARAMETERS, redisCluster *c,
                                    RedisCmdCtx ctx)
{
    char *resp;

    // Make sure we can read the response
    if (c->reply_type != TYPE_BULK ||
       (resp = redis_sock_read_bulk_reply(c->cmd_sock, c->reply_len)) == NULL)
    {
        if (c->reply_type != TYPE_BULK) {
            cluster_discard_unexpected_reply(c);
        }
        CLUSTER_RETURN_FALSE(c);
    }

    // Convert to double, free response
    const double dbl = zend_strtod(resp, NULL);
    efree(resp);

    CLUSTER_RETURN_DOUBLE(c, dbl);
}

/* A boolean response.  If we get here, we've consumed the '+' reply
 * type and will now just verify we can read the OK */
PHP_REDIS_API void cluster_bool_resp(INTERNAL_FUNCTION_PARAMETERS, redisCluster *c,
                                     RedisCmdCtx ctx)
{
    // Check that we have +OK
    if (!cluster_reply_ok(c)) {
        CLUSTER_RETURN_FALSE(c);
    }

    CLUSTER_RETURN_BOOL(c, 1);
}

PHP_REDIS_API void
cluster_hrandfield_resp(INTERNAL_FUNCTION_PARAMETERS, redisCluster *c,
                        RedisCmdCtx ctx)
{
    switch (ctx.mode) {
        case REDIS_CTX_STRING:
            cluster_bulk_resp(INTERNAL_FUNCTION_PARAM_PASSTHRU, c, redis_empty_ctx);
            break;
        case REDIS_CTX_COUNT:
            cluster_mbulk_raw_resp(INTERNAL_FUNCTION_PARAM_PASSTHRU, c,
                                   redis_empty_ctx);
            break;
        case REDIS_CTX_WITHVALUES:
            cluster_mbulk_zipstr_resp(INTERNAL_FUNCTION_PARAM_PASSTHRU, c,
                                      redis_empty_ctx);
            break;
        default:
            ZEND_UNREACHABLE();
    }
}

PHP_REDIS_API void
cluster_pop_resp(INTERNAL_FUNCTION_PARAMETERS, redisCluster *c, RedisCmdCtx ctx)
{
    if (ctx.mode == REDIS_CTX_DEFAULT) {
        cluster_bulk_resp(INTERNAL_FUNCTION_PARAM_PASSTHRU, c, redis_empty_ctx);
    } else if (ctx.mode == REDIS_CTX_COUNT) {
        cluster_mbulk_resp(INTERNAL_FUNCTION_PARAM_PASSTHRU, c, redis_empty_ctx);
    } else {
        ZEND_UNREACHABLE();
    }
}

PHP_REDIS_API void
cluster_lpos_resp(INTERNAL_FUNCTION_PARAMETERS, redisCluster *c, RedisCmdCtx ctx)
{
    zval zret = {0};

    if (redis_read_lpos_response(&zret, c->cmd_sock, c->reply_type,
                                 c->reply_len, ctx) < 0)
    {
        ZVAL_FALSE(&zret);
    }

    if (!cluster_in_exec(c)) {
        RETVAL_ZVAL(&zret, 0, 1);
    } else {
        add_next_index_zval(&c->multi_resp, &zret);
    }
}

PHP_REDIS_API void
cluster_geosearch_resp(INTERNAL_FUNCTION_PARAMETERS, redisCluster *c,
                       RedisCmdCtx ctx) {
    zval zret = {0};

    if (c->reply_type != TYPE_MULTIBULK) {
        cluster_discard_unexpected_reply(c);
        ZVAL_FALSE(&zret);
    } else if (redis_read_geosearch_response(&zret, c->cmd_sock, c->reply_len,
                                             (uintptr_t)ctx.ptr) < 0)
    {
        ZVAL_FALSE(&zret);
    }

    if (!cluster_in_exec(c)) {
        RETVAL_ZVAL(&zret, 0, 1);
    } else {
        add_next_index_zval(&c->multi_resp, &zret);
    }
}

PHP_REDIS_API void
cluster_zdiff_resp(INTERNAL_FUNCTION_PARAMETERS, redisCluster *c,
                   RedisCmdCtx ctx)
{
    if (ctx.mode == REDIS_CTX_DEFAULT) {
        cluster_mbulk_raw_resp(INTERNAL_FUNCTION_PARAM_PASSTHRU, c,
                               redis_empty_ctx);
    } else if (ctx.mode == REDIS_CTX_WITHSCORES) {
        cluster_mbulk_zipdbl_resp(INTERNAL_FUNCTION_PARAM_PASSTHRU, c,
                                  redis_empty_ctx);
    } else {
        ZEND_UNREACHABLE();
    }
}

PHP_REDIS_API void
cluster_zadd_resp(INTERNAL_FUNCTION_PARAMETERS, redisCluster *c,
                  RedisCmdCtx ctx)
{
    ZEND_ASSERT(ctx.mode == REDIS_CTX_DEFAULT || ctx.mode == REDIS_CTX_INCR);

    if (ctx.mode == REDIS_CTX_DEFAULT) {
        cluster_long_resp(INTERNAL_FUNCTION_PARAM_PASSTHRU, c, redis_empty_ctx);
    } else {
        cluster_dbl_resp(INTERNAL_FUNCTION_PARAM_PASSTHRU, c, redis_empty_ctx);
    }
}

/* INCREX replies with [new, applied], as doubles when called with BYFLOAT */
PHP_REDIS_API void
cluster_increx_resp(INTERNAL_FUNCTION_PARAMETERS, redisCluster *c,
                    RedisCmdCtx ctx)
{
    ZEND_ASSERT(ctx.mode == REDIS_CTX_DEFAULT || ctx.mode == REDIS_CTX_INCR);

    if (ctx.mode == REDIS_CTX_DEFAULT) {
        cluster_variant_resp(INTERNAL_FUNCTION_PARAM_PASSTHRU, c, redis_empty_ctx);
    } else {
        cluster_mbulk_dbl_resp(INTERNAL_FUNCTION_PARAM_PASSTHRU, c, redis_empty_ctx);
    }
}


PHP_REDIS_API void
cluster_zrandmember_resp(INTERNAL_FUNCTION_PARAMETERS, redisCluster *c,
                         RedisCmdCtx ctx)
{
    switch (ctx.mode) {
        case REDIS_CTX_STRING:
            cluster_bulk_resp(INTERNAL_FUNCTION_PARAM_PASSTHRU, c,
                              redis_empty_ctx);
            break;
        case REDIS_CTX_COUNT:
            cluster_mbulk_raw_resp(INTERNAL_FUNCTION_PARAM_PASSTHRU, c,
                                   redis_empty_ctx);
            break;
        case REDIS_CTX_WITHSCORES:
            cluster_mbulk_zipdbl_resp(INTERNAL_FUNCTION_PARAM_PASSTHRU, c,
                                      redis_empty_ctx);
            break;
        default:
            ZEND_UNREACHABLE();
    }
}

PHP_REDIS_API void
cluster_randmember_resp(INTERNAL_FUNCTION_PARAMETERS, redisCluster *c,
                        RedisCmdCtx ctx)
{
    if (ctx.mode == REDIS_CTX_DEFAULT) {
        cluster_bulk_resp(INTERNAL_FUNCTION_PARAM_PASSTHRU, c, redis_empty_ctx);
    } else if (ctx.mode == REDIS_CTX_COUNT) {
        cluster_mbulk_resp(INTERNAL_FUNCTION_PARAM_PASSTHRU, c, redis_empty_ctx);
    } else {
        ZEND_UNREACHABLE();
    }
}

PHP_REDIS_API void
cluster_object_resp(INTERNAL_FUNCTION_PARAMETERS, redisCluster *c,
                    RedisCmdCtx ctx)
{
    ZEND_ASSERT(ctx.mode == REDIS_CTX_LONG || ctx.mode == REDIS_CTX_STRING);

    if (ctx.mode == REDIS_CTX_LONG) {
        cluster_long_resp(INTERNAL_FUNCTION_PARAM_PASSTHRU, c, redis_empty_ctx);
    } else {
        cluster_bulk_resp(INTERNAL_FUNCTION_PARAM_PASSTHRU, c, redis_empty_ctx);
    }
}

PHP_REDIS_API void
cluster_himport_resp(INTERNAL_FUNCTION_PARAMETERS, redisCluster *c,
                     RedisCmdCtx ctx)
{
    ZEND_ASSERT(ctx.mode == REDIS_CTX_DEFAULT || ctx.mode == REDIS_CTX_LONG);

    if (ctx.mode == REDIS_CTX_LONG) {
        cluster_long_resp(INTERNAL_FUNCTION_PARAM_PASSTHRU, c, redis_empty_ctx);
    } else {
        cluster_bool_resp(INTERNAL_FUNCTION_PARAM_PASSTHRU, c, redis_empty_ctx);
    }
}

PHP_REDIS_API void
cluster_set_resp(INTERNAL_FUNCTION_PARAMETERS, redisCluster *c, RedisCmdCtx ctx)
{
    if (ctx.mode == REDIS_CTX_DEFAULT) {
        cluster_bool_resp(INTERNAL_FUNCTION_PARAM_PASSTHRU, c, redis_empty_ctx);
    } else {
        cluster_bulk_resp(INTERNAL_FUNCTION_PARAM_PASSTHRU, c, redis_empty_ctx);
    }
}

/* 1 or 0 response, for things like SETNX */
PHP_REDIS_API void cluster_1_resp(INTERNAL_FUNCTION_PARAMETERS, redisCluster *c,
                                  RedisCmdCtx ctx)
{
    // Validate our reply type, and check for 1
    if (c->reply_type != TYPE_INT || c->reply_len != 1) {
        cluster_discard_unexpected_reply(c);
        CLUSTER_RETURN_FALSE(c);
    }

    CLUSTER_RETURN_BOOL(c, 1);
}

/* Generic integer response */
PHP_REDIS_API void
cluster_long_resp(INTERNAL_FUNCTION_PARAMETERS, redisCluster *c,
                  RedisCmdCtx ctx)
{
    if (c->reply_type != TYPE_INT) {
        cluster_discard_unexpected_reply(c);
        CLUSTER_RETURN_FALSE(c);
    }
#if SIZEOF_ZEND_LONG < 8
    /* Out of range values become decimal strings, as in standalone replies. */
    zval zv;
    redis_zval_long_long(&zv, c->reply_len);
    if (!cluster_in_exec(c)) {
        ZVAL_COPY_VALUE(return_value, &zv);
    } else {
        add_next_index_zval(&c->multi_resp, &zv);
    }
#else
    CLUSTER_RETURN_LONG(c, c->reply_len);
#endif
}

/* TYPE response handler */
PHP_REDIS_API void
cluster_type_resp(INTERNAL_FUNCTION_PARAMETERS, redisCluster *c,
                  RedisCmdCtx ctx)
{
    // Make sure we got the right kind of response
    if (c->reply_type != TYPE_LINE) {
        cluster_discard_unexpected_reply(c);
        CLUSTER_RETURN_FALSE(c);
    }

    // Switch on the exact type name
    if (c->reply_len == sizeof("string") - 1 &&
        memcmp(c->line_reply, ZEND_STRL("string")) == 0)
    {
        CLUSTER_RETURN_LONG(c, REDIS_STRING);
    } else if (c->reply_len == sizeof("set") - 1 &&
               memcmp(c->line_reply, ZEND_STRL("set")) == 0)
    {
        CLUSTER_RETURN_LONG(c, REDIS_SET);
    } else if (c->reply_len == sizeof("list") - 1 &&
               memcmp(c->line_reply, ZEND_STRL("list")) == 0)
    {
        CLUSTER_RETURN_LONG(c, REDIS_LIST);
    } else if (c->reply_len == sizeof("hash") - 1 &&
               memcmp(c->line_reply, ZEND_STRL("hash")) == 0)
    {
        CLUSTER_RETURN_LONG(c, REDIS_HASH);
    } else if (c->reply_len == sizeof("zset") - 1 &&
               memcmp(c->line_reply, ZEND_STRL("zset")) == 0)
    {
        CLUSTER_RETURN_LONG(c, REDIS_ZSET);
    } else if (c->reply_len == sizeof("stream") - 1 &&
               memcmp(c->line_reply, ZEND_STRL("stream")) == 0)
    {
        CLUSTER_RETURN_LONG(c, REDIS_STREAM);
    } else if (c->reply_len == sizeof("vectorset") - 1 &&
               memcmp(c->line_reply, ZEND_STRL("vectorset")) == 0)
    {
        CLUSTER_RETURN_LONG(c, REDIS_VECTORSET);
    } else {
        CLUSTER_RETURN_LONG(c, REDIS_NOT_FOUND);
    }
}

/* SUBSCRIBE/PSCUBSCRIBE handler */
PHP_REDIS_API void cluster_sub_resp(INTERNAL_FUNCTION_PARAMETERS, redisCluster *c,
                                    RedisCmdCtx ctx)
{
    subscribeContext *sctx = ctx.ptr;
    zval z_tab = {0};
    const zval *z_tmp, *object = getThis();
    RedisSock *sub_sock = c->cmd_sock;
    const unsigned short sub_slot = c->cmd_slot;
    int pull = 0;

    ZEND_ASSERT(object != NULL);

    if (sub_sock == NULL) {
        RETURN_FALSE;
    }

    /* Retain the subscribed socket in case a callback reconnects, remaps, or
     * re-runs __construct() on the RedisCluster object. */
    redis_sock_addref(sub_sock);

    // Consume each MULTI BULK response (one per channel/pattern)
    while (sctx->argc--) {
        c->cmd_slot = sub_slot;
        c->cmd_sock = sub_sock;
        if (!cluster_zval_mbulk_resp(INTERNAL_FUNCTION_PARAM_PASSTHRU, c,
            pull, mbulk_resp_loop_raw, &z_tab)
        ) {
            /* An error only leaves us unsubscribed if it's the first reply */
            if (pull) redis_sock_abandon_reply(sub_sock);
            redis_sock_release(sub_sock);
            RETURN_FALSE;
        }

        if ((z_tmp = zend_hash_index_find(Z_ARRVAL(z_tab), 0)) == NULL ||
            Z_TYPE_P(z_tmp) != IS_STRING ||
            strcasecmp(Z_STRVAL_P(z_tmp), sctx->kw) != 0
        ) {
            zval_ptr_dtor(&z_tab);
            redis_sock_abandon_reply(sub_sock);
            redis_sock_release(sub_sock);
            RETURN_FALSE;
        }

        zval_ptr_dtor(&z_tab);
        ZVAL_UNDEF(&z_tab);
        pull = 1;
    }

    // Set up our callback pointers
    zval z_ret, z_args[4];
    zend_fcall_info fci = sctx->cb.fci;
    zend_fcall_info_cache fci_cache = sctx->cb.fci_cache;
    fci.retval = &z_ret;
    fci.params = z_args;

    /* We're in a subscribe loop */
    c->subscribed_slot = sub_slot;

    /* Multibulk response, {[pattern], type, channel, payload} */
    while (1) {
        /* Arguments */
        const zval *z_type, *z_chan, *z_pat = NULL, *z_data;
        int tab_idx = 1, is_pmsg;
        zend_fcall_info_cache call_fcc;

        /* Stop if a callback closed or detached the subscribed connection */
        if (sub_sock->stream == NULL) {
            break;
        }

        /* Restore subscribed slot/socket in case the callback issued commands
         * against other shards. */
        c->cmd_slot = sub_slot;
        c->cmd_sock = sub_sock;

        // Get the next subscribe response
        if (!cluster_zval_mbulk_resp(INTERNAL_FUNCTION_PARAM_PASSTHRU, c, 1, mbulk_resp_loop, &z_tab) ||
            (z_type = zend_hash_index_find(Z_ARRVAL(z_tab), 0)) == NULL ||
            Z_TYPE_P(z_type) != IS_STRING
        ) {
            break;
        }

        // Make sure we have a message or pmessage
        if (zend_string_equals_literal(Z_STR_P(z_type), "message") ||
            zend_string_equals_literal(Z_STR_P(z_type), "pmessage"))
        {
            is_pmsg = *Z_STRVAL_P(z_type) == 'p';
        } else {
            zval_ptr_dtor(&z_tab);
            ZVAL_UNDEF(&z_tab);
            continue;
        }

        if (is_pmsg && (z_pat = zend_hash_index_find(Z_ARRVAL(z_tab), tab_idx++)) == NULL) {
            break;
        }

        // Extract channel and data
        if ((z_chan = zend_hash_index_find(Z_ARRVAL(z_tab), tab_idx++)) == NULL ||
           (z_data = zend_hash_index_find(Z_ARRVAL(z_tab), tab_idx++)) == NULL
        ) {
            break;
        }

        // Always pass our object through
        z_args[0] = *object;

        // Set up callbacks depending on type
        if (is_pmsg) {
            z_args[1] = *z_pat;
            z_args[2] = *z_chan;
            z_args[3] = *z_data;
        } else {
            z_args[1] = *z_chan;
            z_args[2] = *z_data;
        }

        // Set arg count
        fci.param_count = tab_idx;
        ZVAL_UNDEF(&z_ret);

        /* Resolving a trampoline fills in the cache, which can't be reused */
        call_fcc = fci_cache;

        // Execute our callback
        if (zend_call_function(&fci, &call_fcc) != SUCCESS || EG(exception)) {
            zval_ptr_dtor(&z_ret);
            break;
        }

        // If we have a return value, free it
        zval_ptr_dtor(&z_ret);

        zval_ptr_dtor(&z_tab);
        ZVAL_UNDEF(&z_tab);
    }

    // We're no longer subscribing, due to an error or exception
    c->subscribed_slot = -1;

    // Cleanup
    zval_ptr_dtor(&z_tab);
    /* We are still subscribed, and messages would be taken for replies */
    redis_sock_abandon_reply(sub_sock);
    redis_sock_release(sub_sock);

    // Failure
    RETURN_FALSE;
}

/* UNSUBSCRIBE/PUNSUBSCRIBE */
PHP_REDIS_API void
cluster_unsub_resp(INTERNAL_FUNCTION_PARAMETERS, redisCluster *c,
                   RedisCmdCtx ctx)
{
    const subscribeContext *sctx = ctx.ptr;
    zval z_tab = {0};
    const zval *z_chan, *z_flag;
    int pull = 0, argc = sctx->argc;

    array_init(return_value);

    // Consume each response
    while (argc--) {
        uint64_t remaining;

        // Fail if we didn't get an array or can't find index 1
        if (!cluster_zval_mbulk_resp(INTERNAL_FUNCTION_PARAM_PASSTHRU, c, pull,
                                     mbulk_resp_loop_raw, &z_tab) ||
            (z_chan = zend_hash_index_find(Z_ARRVAL(z_tab), 1)) == NULL ||
            Z_TYPE_P(z_chan) != IS_STRING
        ) {
            zval_ptr_dtor_nogc(&z_tab);
            zval_ptr_dtor_nogc(return_value);
            RETURN_FALSE;
        }

        /* Index 2 is the remaining subscription count, encoded as ":<uint>". */
        if ((z_flag = zend_hash_index_find(Z_ARRVAL(z_tab), 2)) == NULL ||
            Z_TYPE_P(z_flag) != IS_STRING ||
            Z_STRLEN_P(z_flag) < 2 ||
            Z_STRVAL_P(z_flag)[0] != ':' ||
            !redis_parse_ull(Z_STRVAL_P(z_flag) + 1, Z_STRLEN_P(z_flag) - 1, &remaining)
        ) {
            zval_ptr_dtor_nogc(&z_tab);
            zval_ptr_dtor_nogc(return_value);
            RETURN_FALSE;
        }

        // Add result (binary-safe channel name)
        add_assoc_bool_ex(return_value, Z_STRVAL_P(z_chan), Z_STRLEN_P(z_chan), remaining != 0);

        zval_ptr_dtor_nogc(&z_tab);
        pull = 1;
    }
}

/* Recursive MULTI BULK -> PHP style response handling */
static void cluster_mbulk_variant_resp(const clusterReply *r, int null_mbulk_as_null,
                                       zval *z_ret)
{
    zval z_sub_ele;
    long long i;

    switch(r->type) {
        case TYPE_INT:
            redis_zval_long_long(&z_sub_ele, r->integer);
            add_next_index_zval(z_ret, &z_sub_ele);
            break;
        case TYPE_LINE:
            if (r->str) {
                add_next_index_stringl(z_ret, r->str, r->len);
            } else {
                add_next_index_bool(z_ret, 1);
            }
            break;
        case TYPE_BULK:
            if (r->len > -1) {
                add_next_index_stringl(z_ret, r->str, r->len);
            } else {
                add_next_index_null(z_ret);
            }
            break;
        case TYPE_MULTIBULK:
            if (r->elements < 0 && null_mbulk_as_null) {
                add_next_index_null(z_ret);
            } else {
                array_init(&z_sub_ele);
                for (i = 0; i < r->elements; i++) {
                    cluster_mbulk_variant_resp(r->element[i], null_mbulk_as_null, &z_sub_ele);
                }
                add_next_index_zval(z_ret, &z_sub_ele);
            }
            break;
        default:
            add_next_index_bool(z_ret, 0);
            break;
    }
}

/* Variant response handling, for things like EVAL and various other responses
 * where we just map the replies from Redis type values to PHP ones directly. */
static void
cluster_variant_resp_generic(INTERNAL_FUNCTION_PARAMETERS, redisCluster *c,
                             int status_strings, RedisCmdCtx ctx)
{
    clusterReply *r;
    zval zv, *z_arr = &zv;
    long long i;

    // Make sure we can read it
    if ((r = cluster_read_resp(c, status_strings)) == NULL) {
        CLUSTER_RETURN_FALSE(c);
    }

    // Handle ATOMIC vs. MULTI mode in a separate switch
    if (!cluster_in_exec(c)) {
        switch(r->type) {
            case TYPE_INT:
                redis_zval_long_long(return_value, r->integer);
                break;
            case TYPE_ERR:
                RETVAL_FALSE;
                break;
            case TYPE_LINE:
                if (status_strings) {
                    RETVAL_STRINGL(r->str, r->len);
                } else {
                    RETVAL_TRUE;
                }
                break;
            case TYPE_BULK:
                if (r->len < 0) {
                    RETVAL_NULL();
                } else {
                    RETVAL_STRINGL(r->str, r->len);
                }
                break;
            case TYPE_MULTIBULK:
                if (r->elements < 0 && c->flags->null_mbulk_as_null) {
                    RETVAL_NULL();
                } else {
                    array_init(z_arr);
                    for (i = 0; i < r->elements; i++) {
                        cluster_mbulk_variant_resp(r->element[i], c->flags->null_mbulk_as_null, z_arr);
                    }
                    RETVAL_ZVAL(z_arr, 0, 0);
                }
                break;
            default:
                RETVAL_FALSE;
                break;
        }
    } else {
        switch(r->type) {
            case TYPE_INT:
                redis_zval_long_long(&zv, r->integer);
                add_next_index_zval(&c->multi_resp, &zv);
                break;
            case TYPE_ERR:
                add_next_index_bool(&c->multi_resp, 0);
                break;
            case TYPE_LINE:
                if (status_strings) {
                    add_next_index_stringl(&c->multi_resp, r->str, r->len);
                } else {
                    add_next_index_bool(&c->multi_resp, 1);
                }
                break;
            case TYPE_BULK:
                if (r->len < 0) {
                    add_next_index_null(&c->multi_resp);
                } else {
                    add_next_index_stringl(&c->multi_resp, r->str, r->len);
                }
                break;
            case TYPE_MULTIBULK:
                if (r->elements < 0 && c->flags->null_mbulk_as_null) {
                    add_next_index_null(&c->multi_resp);
                } else {
                    cluster_mbulk_variant_resp(r, c->flags->null_mbulk_as_null, &c->multi_resp);
                }
                break;
            default:
                add_next_index_bool(&c->multi_resp, 0);
                break;
        }
    }

    // Free our response structs, but not allocated data itself
    cluster_free_reply(r, 1);
}

PHP_REDIS_API void
cluster_zrange_resp(INTERNAL_FUNCTION_PARAMETERS, redisCluster *c,
                    RedisCmdCtx ctx)
{
    ZEND_ASSERT(ctx.mode == REDIS_CTX_DEFAULT || ctx.mode == REDIS_CTX_WITHSCORES);

    const cluster_cb cb = ctx.mode == REDIS_CTX_WITHSCORES ? cluster_mbulk_zipdbl_resp :
                                                          cluster_mbulk_resp;

    cb(INTERNAL_FUNCTION_PARAM_PASSTHRU, c, ctx);
}

PHP_REDIS_API void
cluster_variant_resp(INTERNAL_FUNCTION_PARAMETERS, redisCluster *c,
                     RedisCmdCtx ctx)
{
    cluster_variant_resp_generic(INTERNAL_FUNCTION_PARAM_PASSTHRU, c,
                                 ctx.mode == REDIS_CTX_VARIANT_STRINGS, ctx);
}

PHP_REDIS_API void cluster_variant_raw_resp(INTERNAL_FUNCTION_PARAMETERS, redisCluster *c,
                                            RedisCmdCtx ctx)
{
    cluster_variant_resp_generic(INTERNAL_FUNCTION_PARAM_PASSTHRU, c,
                                 c->flags->reply_literal, ctx);
}

PHP_REDIS_API void
cluster_variant_resp_strings(INTERNAL_FUNCTION_PARAMETERS, redisCluster *c,
                             RedisCmdCtx ctx)
{
    cluster_variant_resp_generic(INTERNAL_FUNCTION_PARAM_PASSTHRU, c, 1, ctx);
}

/* Generic MULTI BULK response processor */
static void
cluster_gen_mbulk_resp(INTERNAL_FUNCTION_PARAMETERS, redisCluster *c,
                       zend_bool init_array, mbulk_cb cb, RedisCmdCtx ctx)
{
    zval z_result = {0};

    /* Abort if the reply isn't MULTIBULK or has an invalid length */
    if (c->reply_type != TYPE_MULTIBULK || c->reply_len < -1) {
        cluster_discard_unexpected_reply(c);
        CLUSTER_RETURN_FALSE(c);
    }

    if (c->reply_len == -1 && c->flags->null_mbulk_as_null) {
        ZVAL_NULL(&z_result);
    } else if (c->reply_len <= 0) {
        array_init(&z_result);
    } else {
        if (init_array)
            array_init(&z_result);

        /* Call our specified callback */
        if (cb(c->cmd_sock, &z_result, c->reply_len, ctx) == FAILURE) {
            zval_ptr_dtor_nogc(&z_result);
            CLUSTER_RETURN_FALSE(c);
        }
    }

    // Success, make this array our return value
    if (!cluster_in_exec(c)) {
        RETVAL_ZVAL(&z_result, 0, 1);
    } else {
        add_next_index_zval(&c->multi_resp, &z_result);
    }
}

/* HSCAN, SSCAN, ZSCAN */
PHP_REDIS_API int
cluster_scan_resp(INTERNAL_FUNCTION_PARAMETERS, redisCluster *c,
                  REDIS_SCAN_TYPE type, uint64_t *cursor)
{
    cluster_cb cb;
    char *pit;

    // We always want to see a MULTIBULK response with two elements
    if (c->reply_type != TYPE_MULTIBULK || c->reply_len != 2)
    {
        cluster_discard_unexpected_reply(c);
        return FAILURE;
    }

    // Read the BULK size
    if (cluster_check_response(c, &c->reply_type) != 0 ||
        c->reply_type != TYPE_BULK || c->reply_len < 0)
    {
        redis_sock_disconnect(c->cmd_sock, 1, 1);
        return FAILURE;
    }

    // Read the iterator
    if ((pit = redis_sock_read_bulk_reply(c->cmd_sock, c->reply_len)) == NULL)
    {
        return FAILURE;
    }

    // Push the new iterator value to our caller
    if (!redis_parse_ull(pit, (size_t)c->reply_len, cursor)) {
        efree(pit);
        redis_sock_disconnect(c->cmd_sock, 1, 1);
        return FAILURE;
    }
    efree(pit);

    // We'll need another MULTIBULK response for the payload
    if (cluster_check_response(c, &c->reply_type) != 0 ||
        c->reply_type != TYPE_MULTIBULK)
    {
        redis_sock_disconnect(c->cmd_sock, 1, 1);
        return FAILURE;
    }

    // Use the proper response callback depending on scan type
    switch(type) {
        case TYPE_SCAN:
            cb = cluster_mbulk_raw_resp;
            break;
        case TYPE_SSCAN:
            cb = cluster_mbulk_resp;
            break;
        case TYPE_HSCAN:
            cb = cluster_mbulk_zipstr_resp;
            break;
        case TYPE_ZSCAN:
            cb = cluster_mbulk_zipdbl_resp;
            break;
        default:
            return FAILURE;
    }

    cluster_process_resp(INTERNAL_FUNCTION_PARAM_PASSTHRU, c, cb, redis_empty_ctx);

    return Z_TYPE_P(return_value) == IS_ARRAY ? SUCCESS : FAILURE;
}

/* INFO response */
PHP_REDIS_API void cluster_info_resp(INTERNAL_FUNCTION_PARAMETERS, redisCluster *c,
                                     RedisCmdCtx ctx)
{
    zval z_result;
    char *info;

    // Read our bulk response
    if (c->reply_type != TYPE_BULK ||
        (info = redis_sock_read_bulk_reply(c->cmd_sock, c->reply_len)) == NULL)
    {
        if (c->reply_type != TYPE_BULK) {
            cluster_discard_unexpected_reply(c);
        }
        CLUSTER_RETURN_FALSE(c);
    }

    /* Parse response, free memory */
    redis_parse_info_response(info, &z_result);
    efree(info);

    // Return our array
    if (!cluster_in_exec(c)) {
        RETVAL_ZVAL(&z_result, 0, 1);
    } else {
        add_next_index_zval(&c->multi_resp, &z_result);
    }
}

/* CLIENT LIST response */
PHP_REDIS_API void cluster_client_list_resp(INTERNAL_FUNCTION_PARAMETERS, redisCluster *c,
                                            RedisCmdCtx ctx)
{
    char *info;
    zval z_result;

    /* Read the bulk response */
    if (c->reply_type != TYPE_BULK ||
        (info = redis_sock_read_bulk_reply(c->cmd_sock, c->reply_len)) == NULL)
    {
        if (c->reply_type != TYPE_BULK) {
            cluster_discard_unexpected_reply(c);
        }
        CLUSTER_RETURN_FALSE(c);
    }

    /* Parse it and free the bulk string */
    redis_parse_client_list_response(info, &z_result);
    efree(info);

    if (!cluster_in_exec(c)) {
        RETVAL_ZVAL(&z_result, 0, 1);
    } else {
        add_next_index_zval(&c->multi_resp, &z_result);
    }
}

/* XRANGE */
PHP_REDIS_API void
cluster_xrange_resp(INTERNAL_FUNCTION_PARAMETERS, redisCluster *c,
                    RedisCmdCtx ctx)
{
    zval z_messages;

    if (c->reply_type != TYPE_MULTIBULK || c->reply_len < -1) {
        cluster_discard_unexpected_reply(c);
        CLUSTER_RETURN_FALSE(c);
    }

    array_init(&z_messages);

    if (c->reply_len > 0 &&
        redis_read_stream_messages(c->cmd_sock, c->reply_len, &z_messages) < 0)
    {
        zval_ptr_dtor_nogc(&z_messages);
        CLUSTER_RETURN_FALSE(c);
    }

    if (!cluster_in_exec(c)) {
        RETVAL_ZVAL(&z_messages, 0, 1);
    } else {
        add_next_index_zval(&c->multi_resp, &z_messages);
    }
}

/* XREAD */
PHP_REDIS_API void
cluster_xread_resp(INTERNAL_FUNCTION_PARAMETERS, redisCluster *c,
                   RedisCmdCtx ctx)
{
    zval z_streams = {0};

    if (c->reply_type != TYPE_MULTIBULK || c->reply_len < -1) {
        cluster_discard_unexpected_reply(c);
        CLUSTER_RETURN_FALSE(c);
    }

    if (c->reply_len == -1 && c->flags->null_mbulk_as_null) {
        ZVAL_NULL(&z_streams);
    } else {
        array_init(&z_streams);
        if (c->reply_len > 0 &&
            redis_read_stream_messages_multi(c->cmd_sock, c->reply_len, &z_streams) < 0)
        {
            zval_ptr_dtor_nogc(&z_streams);
            CLUSTER_RETURN_FALSE(c);
        }
    }

    if (!cluster_in_exec(c)) {
        RETVAL_ZVAL(&z_streams, 0, 1);
    } else {
        add_next_index_zval(&c->multi_resp, &z_streams);
    }
}

/* XCLAIM */
PHP_REDIS_API void
cluster_xclaim_resp(INTERNAL_FUNCTION_PARAMETERS, redisCluster *c,
                    RedisCmdCtx ctx)
{
    zval z_msg = {0};

    /* Only array replies have a validated element count.  An integer reply
     * must not be narrowed to redis_read_xclaim_reply's int count. */
    if (c->reply_type != TYPE_MULTIBULK) {
        cluster_discard_unexpected_reply(c);
        CLUSTER_RETURN_FALSE(c);
    }

    ZEND_ASSERT(ctx.mode == REDIS_CTX_DEFAULT || ctx.mode == REDIS_CTX_XAUTOCLAIM);

    if (redis_read_xclaim_reply(c->cmd_sock, c->reply_len,
                                ctx.mode == REDIS_CTX_XAUTOCLAIM, &z_msg) < 0)
    {
        CLUSTER_RETURN_FALSE(c);
    }

    if (!cluster_in_exec(c)) {
        RETVAL_ZVAL(&z_msg, 0, 1);
    } else {
        add_next_index_zval(&c->multi_resp, &z_msg);
    }

}

PHP_REDIS_API void
cluster_vemb_resp(INTERNAL_FUNCTION_PARAMETERS, redisCluster *c,
                  RedisCmdCtx ctx)
{
    zval z_ret = {0};

    ZVAL_FALSE(&z_ret);

    if (c->reply_type != TYPE_MULTIBULK || c->reply_len < 0) {
        cluster_discard_unexpected_reply(c);
        goto fail;
    }

    array_init(&z_ret);

    if (redis_read_vemb_response(c->cmd_sock, &z_ret, c->reply_len) != SUCCESS)
        goto fail;

    if (!cluster_in_exec(c)) {
        RETURN_ZVAL(&z_ret, 0, 1);
    } else {
        add_next_index_zval(&c->multi_resp, &z_ret);
    }

    return;

fail:
    zval_ptr_dtor_nogc(&z_ret);
    CLUSTER_RETURN_FALSE(c);
}

PHP_REDIS_API void
cluster_vinfo_resp(INTERNAL_FUNCTION_PARAMETERS, redisCluster *c,
                   RedisCmdCtx ctx)
{
    zval z_ret;

    if (c->reply_type != TYPE_MULTIBULK || c->reply_len < 2 || c->reply_len % 2 != 0) {
        cluster_discard_unexpected_reply(c);
        CLUSTER_RETURN_FALSE(c);
    }

    redis_array_init_reply(&z_ret, c->reply_len / 2);
    if (redis_read_vinfo_response(c->cmd_sock, &z_ret, c->reply_len) != SUCCESS) {
        zval_ptr_dtor_nogc(&z_ret);
        CLUSTER_RETURN_FALSE(c);
    }

    if (!cluster_in_exec(c)) {
        RETURN_ZVAL(&z_ret, 0, 1);
    }

    add_next_index_zval(&c->multi_resp, &z_ret);
}

PHP_REDIS_API void
cluster_vgetattr_resp(INTERNAL_FUNCTION_PARAMETERS, redisCluster *c,
                      RedisCmdCtx ctx)
{
    zval z_ret;
    char *str;

    if (c->reply_type != TYPE_BULK || c->reply_len < 0 ||
        (str = redis_sock_read_bulk_reply(c->cmd_sock, c->reply_len)) == NULL)
    {
        if (c->reply_type != TYPE_BULK) {
            cluster_discard_unexpected_reply(c);
        }
        CLUSTER_RETURN_FALSE(c);
    }

    if (c->reply_len == 0) {
        efree(str);
        CLUSTER_RETURN_FALSE(c);
    }

    if (ctx.mode != REDIS_CTX_DECODE_JSON ||
        redis_deserialize_vgetattr_reply(&z_ret, str, c->reply_len) != SUCCESS)
    {
        ZVAL_STRINGL(&z_ret, str, c->reply_len);
    }

    efree(str);

    if (!cluster_in_exec(c)) {
        RETURN_ZVAL(&z_ret, 0, 1);
    } else {
        add_next_index_zval(&c->multi_resp, &z_ret);
    }
}

PHP_REDIS_API void
cluster_vlinks_resp(INTERNAL_FUNCTION_PARAMETERS, redisCluster *c,
                    RedisCmdCtx ctx)
{
    zval z_ret;

    if (c->reply_type != TYPE_MULTIBULK || c->reply_len < 0) {
        cluster_discard_unexpected_reply(c);
        CLUSTER_RETURN_FALSE(c);
    }

    if (redis_read_vlinks_response(c->cmd_sock, &z_ret, c->reply_len, ctx)
                                   != SUCCESS)
    {
        zval_ptr_dtor_nogc(&z_ret);
        CLUSTER_RETURN_FALSE(c);
    }

    if (!cluster_in_exec(c)) {
        RETURN_ZVAL(&z_ret, 0, 1);
    } else {
        add_next_index_zval(&c->multi_resp, &z_ret);
    }
}

/* XINFO */
PHP_REDIS_API void
cluster_xinfo_resp(INTERNAL_FUNCTION_PARAMETERS, redisCluster *c,
                   RedisCmdCtx ctx)
{
    zval z_ret;

    if (ctx.mode == REDIS_CTX_VARIANT_STRINGS) {
        cluster_variant_resp_strings(INTERNAL_FUNCTION_PARAM_PASSTHRU, c, ctx);
        return;
    }

    if (c->reply_type != TYPE_MULTIBULK || c->reply_len < 0) {
        cluster_discard_unexpected_reply(c);
        CLUSTER_RETURN_FALSE(c);
    }

    array_init(&z_ret);
    if (redis_read_xinfo_response(c->cmd_sock, &z_ret, c->reply_len) != SUCCESS) {
        zval_ptr_dtor_nogc(&z_ret);
        CLUSTER_RETURN_FALSE(c);
    }

    if (!cluster_in_exec(c)) {
        RETURN_ZVAL(&z_ret, 0, 1);
    }
    add_next_index_zval(&c->multi_resp, &z_ret);
}

/* LMPOP, ZMPOP, BLMPOP, BZMPOP */
PHP_REDIS_API void
cluster_mpop_resp(INTERNAL_FUNCTION_PARAMETERS, redisCluster *c, RedisCmdCtx ctx)
{
    zval z_ret;

    if (c->reply_type != TYPE_MULTIBULK || c->reply_len < -1) {
        cluster_discard_unexpected_reply(c);
        CLUSTER_RETURN_FALSE(c);
    }

    if (redis_read_mpop_response(c->cmd_sock, &z_ret, c->reply_len, ctx) == FAILURE) {
        CLUSTER_RETURN_FALSE(c);
    }

    if (!cluster_in_exec(c)) {
        RETURN_ZVAL(&z_ret, 0, 0);
    }
    add_next_index_zval(&c->multi_resp, &z_ret);
}

static void
cluster_acl_custom_resp(INTERNAL_FUNCTION_PARAMETERS, redisCluster *c,
                        RedisCmdCtx ctx, int (*cb)(RedisSock*, zval*, long))
{
    zval z_ret;

    if (c->reply_type != TYPE_MULTIBULK || c->reply_len < 0) {
        cluster_discard_unexpected_reply(c);
        CLUSTER_RETURN_FALSE(c);
    }

    array_init(&z_ret);
    if (cb(c->cmd_sock, &z_ret, c->reply_len) != SUCCESS) {
        zval_ptr_dtor_nogc(&z_ret);
        CLUSTER_RETURN_FALSE(c);
    }

    if (!cluster_in_exec(c)) {
        RETURN_ZVAL(&z_ret, 0, 1);
    }
    add_next_index_zval(&c->multi_resp, &z_ret);
}

PHP_REDIS_API void
cluster_acl_getuser_resp(INTERNAL_FUNCTION_PARAMETERS, redisCluster *c,
                         RedisCmdCtx ctx)
{
    cluster_acl_custom_resp(INTERNAL_FUNCTION_PARAM_PASSTHRU, c, ctx,
                            redis_read_acl_getuser_reply);
}

PHP_REDIS_API void
cluster_acl_log_resp(INTERNAL_FUNCTION_PARAMETERS, redisCluster *c,
                     RedisCmdCtx ctx)
{
    cluster_acl_custom_resp(INTERNAL_FUNCTION_PARAM_PASSTHRU, c, ctx,
                            redis_read_acl_log_reply);
}

/* MULTI BULK response loop where we might pull the next one */
PHP_REDIS_API zval *cluster_zval_mbulk_resp(INTERNAL_FUNCTION_PARAMETERS,
                                     redisCluster *c, int pull, mbulk_cb cb,
                                     zval *z_ret)
{
    ZVAL_NULL(z_ret);

    // Pull our next response if directed
    if (pull) {
        if (cluster_check_response(c, &c->reply_type) < 0)
        {
            return NULL;
        }
    }

    // Validate reply type and length
    if (c->reply_type != TYPE_MULTIBULK || c->reply_len < 0) {
        cluster_discard_unexpected_reply(c);
        return NULL;
    }

    array_init(z_ret);

    // Call our callback
    if (cb(c->cmd_sock, z_ret, c->reply_len, redis_empty_ctx) == FAILURE) {
        zval_ptr_dtor_nogc(z_ret);
        /* Callers may also destroy the result when reading fails. */
        ZVAL_NULL(z_ret);
        return NULL;
    }

    return z_ret;
}

/* MULTI MULTI BULK reply (for EXEC) to the commands in fi, which the caller has
 * taken off the queue as unserializing can run code that empties it. */
PHP_REDIS_API void cluster_multi_mbulk_resp(INTERNAL_FUNCTION_PARAMETERS,
                                     redisCluster *c, const clusterFoldItem *fi)
{
    zval *multi_resp = &c->multi_resp;
    const uint8_t flags = c->flags->flags;
    RedisSock *redis_sock;
    zend_bool pending;

    array_init(multi_resp);
    while (fi) {
        if (fi->slot >= REDIS_CLUSTER_SLOTS || c->master[fi->slot] == NULL) {
            goto failure;
        }
        /* Make sure our transaction didn't fail here */
        if (c->multi_len[c->master[fi->slot]->slot] > -1) {
            /* Set the slot where we should look for responses.  We don't allow
             * failover inside a transaction, so it will be the master we have
             * mapped. */
            c->cmd_slot = fi->slot;
            c->cmd_sock = cluster_slot_master_sock(c, fi->slot);

            if (cluster_check_response(c, &c->reply_type) < 0) {
                goto failure;
            }

            c->flags->flags = fi->flags;
            redis_sock = c->cmd_sock;
            redis_sock_addref(redis_sock);
            pending = redis_sock_hold_reply(redis_sock, fi->next != NULL);
            cluster_process_resp(INTERNAL_FUNCTION_PARAM_PASSTHRU, c, fi->callback, fi->ctx);
            redis_sock_unhold_reply(redis_sock, pending);
            redis_sock_release(redis_sock);
            c->flags->flags = flags;

            /* The handler ran code that ended our transaction */
            if (cluster_is_atomic(c)) {
                goto failure;
            }
        } else {
            /* Just add false */
            add_next_index_bool(multi_resp, 0);
        }
        fi = fi->next;
    }

    // Set our return array
    zval_ptr_dtor_nogc(return_value);
    RETVAL_ZVAL(multi_resp, 0, 0);
    ZVAL_UNDEF(multi_resp);
    return;

failure:
    /* Other nodes may still have replies that we haven't read */
    cluster_disconnect(c, 1);
    zval_ptr_dtor_nogc(multi_resp);
    ZVAL_UNDEF(multi_resp);
    zval_ptr_dtor_nogc(return_value);
    RETURN_FALSE;
}

/* Generic handler for MGET */
PHP_REDIS_API void
cluster_mbulk_mget_resp(INTERNAL_FUNCTION_PARAMETERS, redisCluster *c,
                        RedisCmdCtx ctx)
{
    clusterMultiCtx *mctx = ctx.ptr;
    zval *z_multi = Z_REFVAL(mctx->z_multi);

    /* Protect against an invalid response type, -1 response length, and failure
     * to consume the responses. */
    const short fail = c->reply_type != TYPE_MULTIBULK || c->reply_len == -1 ||
        mbulk_resp_loop(c->cmd_sock, z_multi, c->reply_len, redis_empty_ctx) == FAILURE;

    // If we had a failure, pad results with FALSE to indicate failure.  Non
    // existent keys (e.g. for MGET will come back as NULL)
    if (fail) {
        cluster_discard_unexpected_reply(c);
        while (mctx->count--) {
            add_next_index_bool(z_multi, 0);
        }
    }

    // If this is the tail of our multi command, we can set our returns
    if (mctx->last) {
        if (!cluster_in_exec(c)) {
            RETVAL_ZVAL(z_multi, 1, 0);
        } else {
            Z_ADDREF_P(z_multi);
            add_next_index_zval(&c->multi_resp, z_multi);
        }

    }
}

/* Handler for MSETNX */
PHP_REDIS_API void
cluster_msetnx_resp(INTERNAL_FUNCTION_PARAMETERS, redisCluster *c,
                    RedisCmdCtx ctx)
{
    const clusterMultiCtx *mctx = ctx.ptr;
    zval *z_multi = Z_REFVAL(mctx->z_multi);
    int real_argc = mctx->count/2;

    // Protect against an invalid response type
    if (c->reply_type != TYPE_INT) {
        cluster_discard_unexpected_reply(c);
        php_error_docref(0, E_WARNING,
            "Invalid response type for MSETNX");
        while (real_argc--) {
            add_next_index_bool(z_multi, 0);
        }
    } else {
        // Response will be 1/0 per key, so the client can match them up
        while (real_argc--) {
            add_next_index_long(z_multi, c->reply_len);
        }
    }

    // Set return value if it's our last response
    if (mctx->last) {
        if (!cluster_in_exec(c)) {
            RETVAL_ZVAL(z_multi, 1, 0);
        } else {
            Z_ADDREF_P(z_multi);
            add_next_index_zval(&c->multi_resp, z_multi);
        }
    }
}

/* Handler for DEL */
PHP_REDIS_API void
cluster_del_resp(INTERNAL_FUNCTION_PARAMETERS, redisCluster *c, RedisCmdCtx ctx)
{
    const clusterMultiCtx *mctx = ctx.ptr;
    zval *z_multi = Z_REFVAL(mctx->z_multi);

    /* Skip invalid replies but still finalize if this is the last node, so
     * the caller always gets a value. The running total is never negative,
     * so the subtraction below cannot overflow. */
    if (c->reply_type != TYPE_INT) {
        cluster_discard_unexpected_reply(c);
        php_error_docref(0, E_WARNING,
            "Invalid reply type returned for DEL command");
    } else if (c->reply_len < 0 ||
               c->reply_len > ZEND_LONG_MAX - Z_LVAL_P(z_multi))
    {
        php_error_docref(0, E_WARNING,
            "Invalid integer reply returned for DEL command");
    } else {
        Z_LVAL_P(z_multi) += c->reply_len;
    }

    if (mctx->last) {
        if (!cluster_in_exec(c)) {
            ZVAL_LONG(return_value, Z_LVAL_P(z_multi));
        } else {
            add_next_index_long(&c->multi_resp, Z_LVAL_P(z_multi));
        }
    }
}

/* Handler for MSET */
PHP_REDIS_API void cluster_mset_resp(INTERNAL_FUNCTION_PARAMETERS, redisCluster *c,
                                     RedisCmdCtx ctx)
{
    const clusterMultiCtx *mctx = ctx.ptr;
    zval *z_multi = Z_REFVAL(mctx->z_multi);

    // Record invalid reply type without fatally terminating the process
    if (c->reply_type != TYPE_LINE) {
        cluster_discard_unexpected_reply(c);
        php_error_docref(0, E_WARNING,
            "Invalid reply type returned for MSET command");
        ZVAL_FALSE(z_multi);
    }

    // Set our return if it's the last call
    if (mctx->last) {
        if (!cluster_in_exec(c)) {
            ZVAL_BOOL(return_value, zend_is_true(z_multi));
        } else {
            add_next_index_bool(&c->multi_resp, zend_is_true(z_multi));
        }
    }
}

/* Raw MULTI BULK reply */
PHP_REDIS_API void
cluster_mbulk_raw_resp(INTERNAL_FUNCTION_PARAMETERS, redisCluster *c,
                       RedisCmdCtx ctx)
{
    cluster_gen_mbulk_resp(INTERNAL_FUNCTION_PARAM_PASSTHRU, c,
                           1, mbulk_resp_loop_raw, redis_empty_ctx);
}

/* Unserialize all the things */
PHP_REDIS_API void
cluster_mbulk_resp(INTERNAL_FUNCTION_PARAMETERS, redisCluster *c,
                   RedisCmdCtx ctx)
{
    cluster_gen_mbulk_resp(INTERNAL_FUNCTION_PARAM_PASSTHRU, c,
                           1, mbulk_resp_loop, redis_empty_ctx);
}

/* For handling responses where we get key, value, key, value that
 * we will turn into key => value, key => value. */
PHP_REDIS_API void
cluster_mbulk_zipstr_resp(INTERNAL_FUNCTION_PARAMETERS, redisCluster *c,
                          RedisCmdCtx ctx)
{
    cluster_gen_mbulk_resp(INTERNAL_FUNCTION_PARAM_PASSTHRU, c,
                           1, mbulk_resp_loop_zipstr, redis_empty_ctx);
}

/* Handling key,value to key=>value where the values are doubles */
PHP_REDIS_API void
cluster_mbulk_zipdbl_resp(INTERNAL_FUNCTION_PARAMETERS, redisCluster *c,
                          RedisCmdCtx ctx)
{
    cluster_gen_mbulk_resp(INTERNAL_FUNCTION_PARAM_PASSTHRU, c,
                           1, mbulk_resp_loop_zipdbl, redis_empty_ctx);
}

PHP_REDIS_API void
cluster_mbulk_dbl_resp(INTERNAL_FUNCTION_PARAMETERS, redisCluster *c,
                       RedisCmdCtx ctx)
{
    cluster_gen_mbulk_resp(INTERNAL_FUNCTION_PARAM_PASSTHRU, c,
                           1, mbulk_resp_loop_dbl, ctx);
}

/* Associate multi bulk response (for HMGET really) */
PHP_REDIS_API void
cluster_mbulk_assoc_resp(INTERNAL_FUNCTION_PARAMETERS, redisCluster *c,
                         RedisCmdCtx ctx)
{
    cluster_gen_mbulk_resp(INTERNAL_FUNCTION_PARAM_PASSTHRU, c,
                           0, mbulk_resp_loop_assoc, ctx);
}

/*
 * Various MULTI BULK reply callback functions
 */

static int mbulk_resp_loop_dbl(RedisSock *redis_sock, zval *z_result,
                               long long count, RedisCmdCtx ctx)
{
    char *line;
    int line_len;

    while (count--) {
        line = redis_sock_read(redis_sock, &line_len);
        if (line != NULL) {
            add_next_index_double(z_result, zend_strtod(line, NULL));
            efree(line);
        } else if (redis_sock_read_failed(redis_sock)) {
            return FAILURE;
        } else {
            add_next_index_bool(z_result, 0);
        }
    }

    return SUCCESS;
}

/* MULTI BULK response where we don't touch the values (e.g. KEYS) */
static int mbulk_resp_loop_raw(RedisSock *redis_sock, zval *z_result,
                               long long count, RedisCmdCtx ctx)
{
    char *line;
    int line_len;

    // Iterate over the number we have
    while (count--) {
        line = redis_sock_read(redis_sock, &line_len);
        if (line != NULL) {
            add_next_index_stringl(z_result, line, line_len);
            efree(line);
        } else if (redis_sock_read_failed(redis_sock)) {
            return FAILURE;
        } else {
            /* NULL elements (e.g. GEOHASH misses): keep draining the reply */
            add_next_index_bool(z_result, 0);
        }
    }

    // Success!
    return SUCCESS;
}

/* MULTI BULK response where we unserialize everything */
static int mbulk_resp_loop(RedisSock *redis_sock, zval *z_result,
                           long long count, RedisCmdCtx ctx)
{
    zend_string *line;
    int line_len;

    /* Iterate over the lines we have to process */
    while (count--) {
        /* Read our line */
        line = redis_sock_read_zstr(redis_sock, &line_len, NULL);

        if (line != NULL) {
            zval z_unpacked;
            const zend_bool pending = redis_sock_hold_reply(redis_sock, count > 0);
            redis_unpack_zstr(redis_sock, line, &z_unpacked);
            redis_sock_unhold_reply(redis_sock, pending);
            add_next_index_zval(z_result, &z_unpacked);
        } else if (redis_sock_read_failed(redis_sock)) {
            return FAILURE;
        } else {
            add_next_index_bool(z_result, 0);
        }
    }

    return SUCCESS;
}

/* MULTI BULK response where we turn key1,value1 into key1=>value1 */
static int mbulk_resp_loop_zipstr(RedisSock *redis_sock, zval *z_result,
                                  long long count, RedisCmdCtx ctx)
{
    char *line, *key = NULL;
    long long idx = 0;
    int line_len, key_len = 0;

    // Our count will need to be divisible by 2
    if (count % 2 != 0) {
        redis_sock_disconnect(redis_sock, 1, 1);
        return FAILURE;
    }

    // Iterate through our elements
    while (count--) {
        // Grab our line, bomb out on failure
        line = redis_sock_read(redis_sock, &line_len);
        if (!line) {
            if (key) efree(key);
            redis_sock_abandon_reply(redis_sock);
            return FAILURE;
        }

        if (idx++ % 2 == 0) {
            // Save our key and length
            key = line;
            key_len = line_len;
        } else {
            /* Attempt unpacking */
            zval z_unpacked;
            const zend_bool pending = redis_sock_hold_reply(redis_sock, count > 0);
            redis_unpack(redis_sock, line, line_len, &z_unpacked);
            redis_sock_unhold_reply(redis_sock, pending);
            ZEND_ASSERT(key != NULL);
            add_assoc_zval_ex(z_result, key, key_len, &z_unpacked);

            efree(line);
            efree(key);
            key = NULL;
        }
    }

    return SUCCESS;
}

/* MULTI BULK loop processor where we expect key,score key, score */
static int mbulk_resp_loop_zipdbl(RedisSock *redis_sock, zval *z_result,
                                  long long count, RedisCmdCtx ctx)
{
    char *line, *key = NULL;
    int line_len, key_len = 0;
    long long idx = 0;

    // Our context will need to be divisible by 2
    if (count % 2 != 0) {
        redis_sock_disconnect(redis_sock, 1, 1);
        return FAILURE;
    }

    // While we have elements
    while (count--) {
        line = redis_sock_read(redis_sock, &line_len);
        if (line != NULL) {
            if (idx++ % 2 == 0) {
                key = line;
                key_len = line_len;
            } else {
                if (key != NULL) {
                    zval zv, *z = &zv;
                    const zend_bool pending = redis_sock_hold_reply(redis_sock, count > 0);
                    redis_unpack(redis_sock, key, key_len, z);
                    zend_string *tmp;
                    const zend_string *zstr = zval_get_tmp_string(z, &tmp);
                    add_assoc_double_ex(z_result, ZSTR_VAL(zstr), ZSTR_LEN(zstr),
                                        zend_strtod(line, NULL));
                    zend_tmp_string_release(tmp);
                    zval_ptr_dtor_nogc(z);
                    redis_sock_unhold_reply(redis_sock, pending);

                    efree(key);
                    key = NULL;
                }
                efree(line);
            }
        } else if (redis_sock_read_failed(redis_sock)) {
            if (key) efree(key);
            return FAILURE;
        } else {
            if (idx++ % 2 != 0 && key != NULL) {
                efree(key);
                key = NULL;
            }
        }
    }

    if (key) {
        efree(key);
    }

    return SUCCESS;
}

/* MULTI BULK where we're passed the keys, and we attach vals */
static int mbulk_resp_loop_assoc(RedisSock *redis_sock, zval *z_result,
                                 long long count, RedisCmdCtx ctx)
{
    HashTable *htctx = ctx.ptr;
    zval *zfield, z_unpacked = {0};
    int line_len;
    char *line;

    if (count < 0 || (uint64_t)count != zend_hash_num_elements(htctx)) {
        redis_sock_disconnect(redis_sock, 1, 1);
        return FAILURE;
    }

    ZEND_HASH_FOREACH_VAL(htctx, zfield) {
        line = redis_sock_read(redis_sock, &line_len);
        count--;
        if (line != NULL) {
            const zend_bool pending = redis_sock_hold_reply(redis_sock, count > 0);
            redis_unpack(redis_sock, line, line_len, &z_unpacked);
            redis_sock_unhold_reply(redis_sock, pending);
            efree(line);
        } else if (redis_sock_read_failed(redis_sock)) {
            return FAILURE;
        } else {
            ZVAL_FALSE(&z_unpacked);
        }

        ZVAL_COPY_VALUE(zfield, &z_unpacked);
    } ZEND_HASH_FOREACH_END();

    GC_ADDREF(htctx);
    ZVAL_ARR(z_result, htctx);

    return SUCCESS;
}

/* Free an array of zend_string seeds */
void free_seed_array(zend_string **seeds, uint32_t nseeds) {
    int i;

    if (seeds == NULL)
        return;

    for (i = 0; i < nseeds; i++)
        zend_string_release(seeds[i]);

    efree(seeds);
}

static zend_string **get_valid_seeds(HashTable *input, uint32_t *nseeds) {
    HashTable *valid;
    uint32_t count, idx = 0;
    const zval *z_seed;
    zend_string *zkey, **seeds = NULL;

    /* Short circuit if we don't have any seeds */
    count = zend_hash_num_elements(input);
    if (count == 0)
        return NULL;

    ALLOC_HASHTABLE(valid);
    zend_hash_init(valid, count, NULL, NULL, 0);

    ZEND_HASH_FOREACH_VAL(input, z_seed) {
        ZVAL_DEREF(z_seed);

        if (Z_TYPE_P(z_seed) != IS_STRING) {
            php_error_docref(NULL, E_WARNING, "Skipping non-string entry in seeds array");
            continue;
        } else if (!cluster_parse_seed(Z_STRVAL_P(z_seed), Z_STRLEN_P(z_seed), NULL, NULL)) {
            php_error_docref(NULL, E_WARNING,
                "Seed '%s' not in host:port format, ignoring", Z_STRVAL_P(z_seed));
            continue;
        }

        /* Add as a key to avoid duplicates */
        zend_hash_str_add_empty_element(valid, Z_STRVAL_P(z_seed), Z_STRLEN_P(z_seed));
    } ZEND_HASH_FOREACH_END();

    /* We need at least one valid seed */
    count = zend_hash_num_elements(valid);
    if (count == 0)
        goto cleanup;

    /* Populate our return array */
    seeds = ecalloc(count, sizeof(*seeds));
    ZEND_HASH_FOREACH_STR_KEY(valid, zkey) {
        /* Should not actually be possible but satisfy static analyzer */
        if (zkey == NULL) {
            zend_error_noreturn(E_ERROR, "Invalid seed key in valid seeds hash");
        }
        seeds[idx++] = zend_string_copy(zkey);
    } ZEND_HASH_FOREACH_END();

    *nseeds = idx;

cleanup:
    zend_hash_destroy(valid);
    FREE_HASHTABLE(valid);

    return seeds;
}

/* Validate cluster construction arguments and return a sanitized and validated
 * array of seeds */
zend_string**
cluster_validate_args(double timeout, double read_timeout, HashTable *seeds,
                      uint32_t *nseeds, const char **errstr)
{
    zend_string **retval;

    if (!zend_finite(timeout) || timeout < 0 || timeout > INT_MAX) {
        if (errstr) *errstr = "Invalid timeout";
        return NULL;
    }

    if (!zend_finite(read_timeout) || read_timeout < -1 || read_timeout > INT_MAX) {
        if (errstr) *errstr = "Invalid read timeout";
        return NULL;
    }

    retval = get_valid_seeds(seeds, nseeds);
    if (retval == NULL && errstr)
        *errstr = "No valid seeds detected";

    return retval;
}

/* Helper function to compare to host:port seeds */
static int cluster_cmp_seeds(const void *a, const void *b) {
    const zend_string *za = *(zend_string *const *)a;
    const zend_string *zb = *(zend_string *const *)b;
    return strcmp(ZSTR_VAL(za), ZSTR_VAL(zb));
}

static void cluster_swap_seeds(void *a, void *b) {
    zend_string **za, **zb, *tmp;

    za = a;
    zb = b;

    tmp = *za;
    *za = *zb;
    *zb = tmp;
}

/* Turn an array of cluster seeds into a string we can cache.  If we get here we know
 * we have at least one entry and that every entry is a string in the form host:port */
#define SLOT_CACHE_PREFIX "phpredis_slots:"
zend_string *cluster_hash_seeds(zend_string **seeds, uint32_t count) {
    smart_str hash = {0};
    size_t i;

    /* Sort our seeds so any any array with identical seeds hashes to the same key
     * regardless of what order the user gives them to us in. */
    zend_sort(seeds, count, sizeof(*seeds), cluster_cmp_seeds, cluster_swap_seeds);

    /* Global phpredis hash prefix */
    smart_str_appendl(&hash, SLOT_CACHE_PREFIX, sizeof(SLOT_CACHE_PREFIX) - 1);

    /* Construct our actual hash */
    for (i = 0; i < count; i++) {
        smart_str_appendc(&hash, '[');
        smart_str_append_ex(&hash, seeds[i], 0);
        smart_str_appendc(&hash, ']');
    }

    /* Null terminate */
    smart_str_0(&hash);

    /* Return the internal zend_string */
    return hash.s;
}

PHP_REDIS_API redisCachedCluster *cluster_cache_load(zend_string *hash) {
    const zend_resource *le;

    /* Look for cached slot information */
    le = zend_hash_find_ptr(&EG(persistent_list), hash);

    if (le != NULL) {
        /* Sanity check on our list type */
        if (le->type == le_cluster_slot_cache) {
            /* Success, return the cached entry */
            return le->ptr;
        }
        php_error_docref(0, E_WARNING, "Invalid slot cache resource");
    }

    /* Not found */
    return NULL;
}

/* Cache a cluster's slot information in persistent_list if it's enabled */
PHP_REDIS_API void cluster_cache_store(zend_string *hash, HashTable *nodes) {
    redisCachedCluster *cc = cluster_cache_create(hash, nodes);

    zend_register_persistent_resource_ex(cc->hash, cc, le_cluster_slot_cache);
}

void cluster_cache_clear(const redisCluster *c)
{
    if (c->cache_key) {
        zend_hash_del(&EG(persistent_list), c->cache_key);
    }
}


/* vim: set tabstop=4 softtabstop=4 expandtab shiftwidth=4: */
