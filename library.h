#ifndef REDIS_LIBRARY_H
#define REDIS_LIBRARY_H

#include "php_redis.h"
#include "redis_cmd.h"

#define REDIS_THROW_EXCEPTION(msg, code) \
    zend_throw_exception(redis_exception_ce, (msg), code)

#define CLUSTER_THROW_EXCEPTION(msg, code) \
    zend_throw_exception(redis_cluster_exception_ce, (msg), code)

typedef enum {
    REDIS_GEOSEARCH_WITHCOORD = 1 << 0,
    REDIS_GEOSEARCH_WITHDIST  = 1 << 1,
    REDIS_GEOSEARCH_WITHHASH  = 1 << 2,
} RedisGeoSearchOptions;

#if PHP_VERSION_ID < 80000
    /* use RedisException when ValueError not available */
    #define REDIS_VALUE_EXCEPTION(m) REDIS_THROW_EXCEPTION(m, 0)
#else
    #define REDIS_VALUE_EXCEPTION(m) zend_value_error(m)
#endif


fold_item* redis_add_reply_callback(RedisSock *redis_sock);
void redis_free_fold_items(fold_item *items, size_t count);
void redis_free_reply_callbacks(RedisSock *redis_sock);

/* Preserve RESP integers that do not fit in a 32-bit PHP integer. */
static zend_always_inline void redis_zval_long_long(zval *zv, long long value) {
#if SIZEOF_ZEND_LONG < 8
    if (value < ZEND_LONG_MIN || value > ZEND_LONG_MAX) {
        ZVAL_STR(zv, strpprintf(0, "%lld", value));
        return;
    }
#endif
    ZVAL_LONG(zv, value);
}

PHP_REDIS_API int redis_extract_auth_info(zval *ztest, zend_string **user, zend_string **pass);
PHP_REDIS_API void redis_with_metadata(zval *zdst, zval *zsrc, zend_long length);

PHP_REDIS_API zend_string *redis_pool_spprintf(const RedisSock *redis_sock, const char *fmt, ...);

PHP_REDIS_API zend_bool redis_parse_ull(const char *str, size_t len, uint64_t *val);
PHP_REDIS_API int redis_sock_parse_len(RedisSock *redis_sock, const char *str, const char *end, long long max, long long *len);
PHP_REDIS_API int redis_read_mbulk_header(RedisSock *redis_sock, int *nelem);
PHP_REDIS_API char *redis_sock_read(RedisSock *redis_sock, int *buf_len);
PHP_REDIS_API int redis_sock_gets(RedisSock *redis_sock, char *buf, int buf_size, size_t* line_len);
PHP_REDIS_API int redis_sock_gets_silent(RedisSock *redis_sock, char *buf, int buf_size, size_t *line_size);
PHP_REDIS_API int redis_1_response(INTERNAL_FUNCTION_PARAMETERS, RedisSock *redis_sock, zval *z_tab, RedisCmdCtx ctx);
PHP_REDIS_API int redis_long_response(INTERNAL_FUNCTION_PARAMETERS, RedisSock *redis_sock, zval* z_tab, RedisCmdCtx ctx);
typedef void (*SuccessCallback)(RedisSock *redis_sock);
PHP_REDIS_API int redis_boolean_response_impl(INTERNAL_FUNCTION_PARAMETERS, RedisSock *redis_sock, zval *z_tab, RedisCmdCtx ctx, SuccessCallback success_callback);
PHP_REDIS_API int redis_boolean_response(INTERNAL_FUNCTION_PARAMETERS, RedisSock *redis_sock, zval *z_tab, RedisCmdCtx ctx);
PHP_REDIS_API int redis_bulk_double_response(INTERNAL_FUNCTION_PARAMETERS, RedisSock *redis_sock, zval *z_tab, RedisCmdCtx ctx);
PHP_REDIS_API int redis_string_response(INTERNAL_FUNCTION_PARAMETERS, RedisSock *redis_sock, zval *z_tab, RedisCmdCtx ctx);
PHP_REDIS_API int redis_bulk_withmeta_response(INTERNAL_FUNCTION_PARAMETERS, RedisSock *redis_sock, zval *z_tab, RedisCmdCtx ctx);
PHP_REDIS_API int redis_ping_response(INTERNAL_FUNCTION_PARAMETERS, RedisSock *redis_sock, zval *z_tab, RedisCmdCtx ctx);
PHP_REDIS_API int redis_info_response(INTERNAL_FUNCTION_PARAMETERS, RedisSock *redis_sock, zval *z_tab, RedisCmdCtx ctx);
PHP_REDIS_API int redis_config_response(INTERNAL_FUNCTION_PARAMETERS, RedisSock *redis_sock, zval *z_tab, RedisCmdCtx ctx);
PHP_REDIS_API int redis_zrange_response(INTERNAL_FUNCTION_PARAMETERS, RedisSock *redis_sock, zval *z_tab, RedisCmdCtx ctx);
PHP_REDIS_API void redis_parse_info_response(char *response, zval *z_ret);
PHP_REDIS_API void redis_parse_client_list_response(char *response, zval *z_ret);
PHP_REDIS_API int redis_type_response(INTERNAL_FUNCTION_PARAMETERS, RedisSock *redis_sock, zval *z_tab, RedisCmdCtx ctx);
PHP_REDIS_API RedisSock* redis_sock_create(RedisSockType type, const char *host,
    int host_len, int port, double timeout, double read_timeout, int persistent,
    const char *persistent_id, long retry_interval);
PHP_REDIS_API int redis_sock_configure(RedisSock *redis_sock, HashTable *opts);
PHP_REDIS_API int redis_sock_connect(RedisSock *redis_sock);
PHP_REDIS_API int redis_sock_reconnect(RedisSock *redis_sock);
PHP_REDIS_API int redis_sock_server_open(RedisSock *redis_sock);
PHP_REDIS_API int redis_sock_auth(RedisSock *redis_sock);
PHP_REDIS_API zend_string *redis_sock_auth_cmd(const RedisSock *redis_sock);
PHP_REDIS_API void redis_sock_set_auth(RedisSock *redis_sock, zend_string *user, zend_string *pass);
PHP_REDIS_API void redis_sock_set_auth_zval(RedisSock *redis_sock, zval *zv);
PHP_REDIS_API void redis_sock_free_auth(RedisSock *redis_sock);
PHP_REDIS_API int redis_sock_disconnect(RedisSock *redis_sock, int force, int is_reset_mode);
PHP_REDIS_API void redis_sock_set_read_timeout(RedisSock *redis_sock, double read_timeout);
PHP_REDIS_API zval *redis_sock_read_multibulk_reply_zval(RedisSock *redis_sock, zval *z_tab);
PHP_REDIS_API char *redis_sock_read_bulk_reply(RedisSock *redis_sock, int bytes);
PHP_REDIS_API zend_string *redis_sock_read_bulk_zstr(RedisSock *redis_sock, int bytes);
PHP_REDIS_API zend_string *redis_sock_read_zstr(RedisSock *redis_sock, int *buf_len, REDIS_REPLY_TYPE *reply_type);
PHP_REDIS_API int redis_sock_read_multibulk_reply(INTERNAL_FUNCTION_PARAMETERS, RedisSock *redis_sock, zval *_z_tab, RedisCmdCtx ctx);
PHP_REDIS_API int redis_mbulk_reply_loop(RedisSock *redis_sock, zval *z_tab, int count, int unserialize);


PHP_REDIS_API int redis_mbulk_reply_raw(INTERNAL_FUNCTION_PARAMETERS, RedisSock *redis_sock, zval *z_tab, RedisCmdCtx ctx);
PHP_REDIS_API int redis_mbulk_reply_zipped_raw(INTERNAL_FUNCTION_PARAMETERS, RedisSock *redis_sock, zval *z_tab, RedisCmdCtx ctx);
PHP_REDIS_API int redis_mbulk_reply_zipped_vals(INTERNAL_FUNCTION_PARAMETERS, RedisSock *redis_sock, zval *z_tab, RedisCmdCtx ctx);
PHP_REDIS_API int redis_mbulk_reply_zipped_keys_int(INTERNAL_FUNCTION_PARAMETERS, RedisSock *redis_sock, zval *z_tab, RedisCmdCtx ctx);
PHP_REDIS_API int redis_mbulk_reply_zipped_keys_dbl(INTERNAL_FUNCTION_PARAMETERS, RedisSock *redis_sock, zval *z_tab, RedisCmdCtx ctx);
PHP_REDIS_API int redis_mbulk_reply_assoc(INTERNAL_FUNCTION_PARAMETERS, RedisSock *redis_sock, zval *z_tab, RedisCmdCtx ctx);
PHP_REDIS_API int redis_increx_response(INTERNAL_FUNCTION_PARAMETERS, RedisSock *redis_sock, zval *z_tab, RedisCmdCtx ctx);
PHP_REDIS_API int redis_mbulk_reply_double(INTERNAL_FUNCTION_PARAMETERS, RedisSock *redis_sock, zval *z_tab, RedisCmdCtx ctx);

void redisSetScanCursor(zval *zv, uint64_t cursor);
uint64_t redisGetScanCursor(zval *zv, zend_bool *was_zero);

PHP_REDIS_API int redis_sock_read_scan_reply(INTERNAL_FUNCTION_PARAMETERS, RedisSock *redis_sock, REDIS_SCAN_TYPE type, uint64_t *cursor);

PHP_REDIS_API int redis_xrange_reply(INTERNAL_FUNCTION_PARAMETERS,
    RedisSock *redis_sock, zval *z_tab, RedisCmdCtx ctx);
PHP_REDIS_API int redis_xread_reply(INTERNAL_FUNCTION_PARAMETERS,
    RedisSock *redis_sock, zval *z_tab, RedisCmdCtx ctx);

PHP_REDIS_API int redis_xclaim_reply(INTERNAL_FUNCTION_PARAMETERS,
    RedisSock *redis_sock, zval *z_tab, RedisCmdCtx ctx);
PHP_REDIS_API int redis_read_xclaim_reply(
    RedisSock *redis_sock, int count, int is_xautoclaim, zval *rv);

PHP_REDIS_API int redis_xinfo_reply(INTERNAL_FUNCTION_PARAMETERS,
    RedisSock *redis_sock, zval *z_tab, RedisCmdCtx ctx);

PHP_REDIS_API int redis_vinfo_reply(INTERNAL_FUNCTION_PARAMETERS,
    RedisSock *redis_sock, zval *z_tab, RedisCmdCtx ctx);
PHP_REDIS_API int redis_read_vinfo_response(RedisSock *redis_sock,
    zval *z_ret, long long count);

PHP_REDIS_API int redis_vemb_reply(INTERNAL_FUNCTION_PARAMETERS,
    RedisSock *redis_sock, zval *z_tab, RedisCmdCtx ctx);
PHP_REDIS_API int redis_read_vemb_response(RedisSock *redis_sock, zval *z_ret,
    long long count);

PHP_REDIS_API int redis_read_vlinks_response(RedisSock *redis_sock, zval *z_ret,
    long long elements, RedisCmdCtx ctx);
PHP_REDIS_API int redis_vlinks_reply(INTERNAL_FUNCTION_PARAMETERS,
    RedisSock *redis_sock, zval *z_tab, RedisCmdCtx ctx);

PHP_REDIS_API int
redis_deserialize_vgetattr_reply(zval *z_ret, const char *reply, size_t len);

PHP_REDIS_API int
redis_vgetattr_reply(INTERNAL_FUNCTION_PARAMETERS, RedisSock *redis_sock,
                     zval *z_tab, RedisCmdCtx ctx);

PHP_REDIS_API int redis_pubsub_response(INTERNAL_FUNCTION_PARAMETERS,
    RedisSock *redis_sock, zval *z_tab, RedisCmdCtx ctx);
PHP_REDIS_API int redis_subscribe_response(INTERNAL_FUNCTION_PARAMETERS,
    RedisSock *redis_sock, zval *z_tab, RedisCmdCtx ctx);
PHP_REDIS_API int redis_unsubscribe_response(INTERNAL_FUNCTION_PARAMETERS,
    RedisSock *redis_sock, zval *z_tab, RedisCmdCtx ctx);

PHP_REDIS_API int redis_sock_write(RedisSock *redis_sock, const char *cmd, size_t sz);
void redis_sleep_usec(zend_ulong usec);
PHP_REDIS_API int redis_check_eof(RedisSock *redis_sock, zend_bool no_retry, zend_bool no_throw);
PHP_REDIS_API RedisSock *redis_sock_get_instance(zval *id, int no_throw);
PHP_REDIS_API RedisSock *redis_sock_get(zval *id, int nothrow);
PHP_REDIS_API void redis_free_socket(RedisSock *redis_sock);

static zend_always_inline void redis_sock_addref(RedisSock *redis_sock) {
    redis_sock->refcount++;
}

static zend_always_inline void redis_sock_release(RedisSock *redis_sock) {
    if (redis_sock) {
        redis_free_socket(redis_sock);
    }
}
PHP_REDIS_API void redis_sock_set_err(RedisSock *redis_sock, const char *msg, int msg_len);
PHP_REDIS_API void redis_sock_clear_err(RedisSock *redis_sock);

static zend_always_inline int
redis_sock_write_cmd(RedisSock *redis_sock, RedisCmd *cmd) {
    return redis_sock_write(redis_sock, redis_cmd_str(cmd), redis_cmd_len(cmd));
}

void redis_sock_set_context(RedisSock *redis_sock, HashTable *ht);
void redis_sock_free_context(RedisSock *redis_sock);
int redis_sock_set_context_zval(RedisSock *redis_sock, const zval *zv);

PHP_REDIS_API int redis_sock_set_backoff(RedisSock *redis_sock, const zval *options);

PHP_REDIS_API int
redis_serialize(const RedisSock *redis_sock, zval *z, char **val, size_t *val_len);
/* No prefix: leave the borrowed key unchanged and return 0.
 * Any prefix (including empty): replace it with an owned buffer and return 1. */
PHP_REDIS_API int
redis_key_prefix(const RedisSock *redis_sock, char **key, size_t *key_len);
/* Return an owned reference; a NULL prefix retains key without concatenating. */
PHP_REDIS_API zend_string *
redis_key_prefix_zstr(const RedisSock *redis_sock, zend_string *key);

/* Return 1 on success and 0 on failure. Return -1 on a failure where the input
 * must not be handed back as a raw string, leaving z_ret undefined. */
PHP_REDIS_API int
redis_unserialize(const RedisSock *redis_sock, const char *val, size_t val_len, zval *z_ret);

PHP_REDIS_API int
redis_compress(const RedisSock *redis_sock, char **dst, size_t *dstlen, char *buf, size_t len);
PHP_REDIS_API int
redis_uncompress(const RedisSock *redis_sock, char **dst, size_t *dstlen, const char *src, size_t len);

PHP_REDIS_API int redis_pack(const RedisSock *redis_sock, zval *z, char **val, size_t *val_len);
PHP_REDIS_API int redis_unpack(const RedisSock *redis_sock, const char *val, size_t val_len, zval *z_ret);

PHP_REDIS_API int
redis_read_stream_messages(RedisSock *redis_sock, int count, zval *z_ret);
PHP_REDIS_API int
redis_read_stream_messages_multi(RedisSock *redis_sock, int count, zval *z_ret);
PHP_REDIS_API int
redis_read_xinfo_response(RedisSock *redis_sock, zval *z_ret, int elements);

PHP_REDIS_API int
redis_mpop_response(INTERNAL_FUNCTION_PARAMETERS, RedisSock *redis_sock,
                    zval *z_tab, RedisCmdCtx ctx);

PHP_REDIS_API int
redis_read_mpop_response(RedisSock *redis_sock, zval *zdst, int elements, RedisCmdCtx ctx);

/* Specialized ACL reply handlers */
PHP_REDIS_API int redis_acl_response(INTERNAL_FUNCTION_PARAMETERS, RedisSock *redis_sock, zval *z_tab, RedisCmdCtx ctx);
PHP_REDIS_API int redis_himport_response(INTERNAL_FUNCTION_PARAMETERS, RedisSock *redis_sock, zval *z_tab, RedisCmdCtx ctx);
PHP_REDIS_API int redis_read_acl_getuser_reply(RedisSock *redis_sock, zval *zret, long len);
PHP_REDIS_API int redis_acl_getuser_reply(INTERNAL_FUNCTION_PARAMETERS, RedisSock *redis_sock, zval *z_tab, RedisCmdCtx ctx);
PHP_REDIS_API int redis_read_acl_log_reply(RedisSock *redis_sock, zval *zret, long count);
PHP_REDIS_API int redis_acl_log_reply(INTERNAL_FUNCTION_PARAMETERS, RedisSock *redis_sock, zval *z_tab, RedisCmdCtx ctx);

/*
* Variant Read methods, mostly to implement eval
*/

PHP_REDIS_API int redis_read_reply_type(RedisSock *redis_sock, REDIS_REPLY_TYPE *reply_type, long long *reply_info);
PHP_REDIS_API int redis_read_variant_bulk(RedisSock *redis_sock, long size, zval *z_ret);
PHP_REDIS_API int redis_read_multibulk_recursive(RedisSock *redis_sock, long long elements, int status_strings, zval *z_ret);
PHP_REDIS_API void redis_reply_depth_exceeded(RedisSock *redis_sock);
PHP_REDIS_API int redis_read_variant_reply(INTERNAL_FUNCTION_PARAMETERS, RedisSock *redis_sock, zval *z_tab, RedisCmdCtx ctx);
PHP_REDIS_API int redis_read_raw_variant_reply(INTERNAL_FUNCTION_PARAMETERS, RedisSock *redis_sock, zval *z_tab, RedisCmdCtx ctx);
PHP_REDIS_API int redis_read_variant_reply_strings(INTERNAL_FUNCTION_PARAMETERS, RedisSock *redis_sock, zval *z_tab, RedisCmdCtx ctx);
PHP_REDIS_API int redis_client_list_reply(INTERNAL_FUNCTION_PARAMETERS, RedisSock *redis_sock, zval *z_tab, RedisCmdCtx ctx);
int redis_client_trackinginfo_reply(INTERNAL_FUNCTION_PARAMETERS, RedisSock *redis_sock,
    zval *z_tab, RedisCmdCtx ctx);
int redis_client_info_reply(INTERNAL_FUNCTION_PARAMETERS, RedisSock *redis_sock,
    zval *z_tab, RedisCmdCtx ctx);
PHP_REDIS_API int redis_zadd_response(INTERNAL_FUNCTION_PARAMETERS, RedisSock *redis_sock, zval *z_tab, RedisCmdCtx ctx);
PHP_REDIS_API int redis_zrandmember_response(INTERNAL_FUNCTION_PARAMETERS, RedisSock *redis_sock, zval *z_tab, RedisCmdCtx ctx);
PHP_REDIS_API int redis_zdiff_response(INTERNAL_FUNCTION_PARAMETERS, RedisSock *redis_sock, zval *z_tab, RedisCmdCtx ctx);
PHP_REDIS_API int redis_set_response(INTERNAL_FUNCTION_PARAMETERS, RedisSock *redis_sock, zval *z_tab, RedisCmdCtx ctx);
PHP_REDIS_API int redis_read_geosearch_response(zval *zdst, RedisSock *redis_sock,
    long long elements, uintptr_t options);
PHP_REDIS_API int redis_geosearch_response(INTERNAL_FUNCTION_PARAMETERS, RedisSock *redis_sock, zval *z_tab, RedisCmdCtx ctx);
PHP_REDIS_API int redis_hrandfield_response(INTERNAL_FUNCTION_PARAMETERS, RedisSock *redis_sock, zval *z_tab, RedisCmdCtx ctx);
PHP_REDIS_API int redis_pop_response(INTERNAL_FUNCTION_PARAMETERS, RedisSock *redis_sock, zval *z_tab, RedisCmdCtx ctx);

PHP_REDIS_API int redis_randmember_response(INTERNAL_FUNCTION_PARAMETERS,
    RedisSock *redis_sock, zval *z_tab, RedisCmdCtx ctx);
PHP_REDIS_API int redis_lpos_response(INTERNAL_FUNCTION_PARAMETERS, RedisSock *redis_sock, zval *z_tab, RedisCmdCtx ctx);
PHP_REDIS_API int redis_object_response(INTERNAL_FUNCTION_PARAMETERS, RedisSock *redis_sock, zval *z_tab, RedisCmdCtx ctx);
PHP_REDIS_API int redis_read_lpos_response(zval *zdst, RedisSock *redis_sock, char reply_type, long long elements, RedisCmdCtx ctx);

PHP_REDIS_API int redis_client_response(INTERNAL_FUNCTION_PARAMETERS, RedisSock *redis_sock, zval *z_tab, RedisCmdCtx ctx);
PHP_REDIS_API int redis_function_response(INTERNAL_FUNCTION_PARAMETERS, RedisSock *redis_sock, zval *z_tab, RedisCmdCtx ctx);
int redis_function_reply(INTERNAL_FUNCTION_PARAMETERS, RedisSock *redis_sock, zval *z_tab,
    RedisCmdCtx ctx);
PHP_REDIS_API int redis_command_response(INTERNAL_FUNCTION_PARAMETERS, RedisSock *redis_sock,
    zval *z_tab, RedisCmdCtx ctx);
int redis_command_info_reply(INTERNAL_FUNCTION_PARAMETERS, RedisSock *redis_sock,
    zval *z_tab, RedisCmdCtx ctx);
PHP_REDIS_API int redis_select_response(INTERNAL_FUNCTION_PARAMETERS, RedisSock *redis_sock, zval *z_tab, RedisCmdCtx ctx);

PHP_REDIS_API int redis_hello_server_response(INTERNAL_FUNCTION_PARAMETERS, RedisSock *redis_sock, zval *z_tab, RedisCmdCtx ctx);
PHP_REDIS_API int redis_hello_version_response(INTERNAL_FUNCTION_PARAMETERS, RedisSock *redis_sock, zval *z_tab, RedisCmdCtx ctx);

/* Helper methods to get configuration values from a HashTable. */

#define REDIS_HASH_STR_FIND_STATIC(ht, sstr) \
    zend_hash_str_find(ht, sstr, sizeof(sstr) - 1)
#define REDIS_HASH_STR_FIND_TYPE_STATIC(ht, sstr, type) \
    redis_hash_str_find_type(ht, sstr, sizeof(sstr) - 1, type)

#define REDIS_CONF_DOUBLE_STATIC(ht, sstr, dval) \
    redis_conf_double(ht, sstr, sizeof(sstr) - 1, dval)
#define REDIS_CONF_BOOL_STATIC(ht, sstr, rval) \
    redis_conf_bool(ht, sstr, sizeof(sstr) - 1, rval)
#define REDIS_CONF_ZEND_BOOL_STATIC(ht, sstr, bval) \
    redis_conf_zend_bool(ht, sstr, sizeof(sstr) - 1, bval)
#define REDIS_CONF_LONG_STATIC(ht, sstr, lval) \
    redis_conf_long(ht, sstr, sizeof(sstr) - 1, lval)
#define REDIS_CONF_INT_STATIC(ht, sstr, ival) \
    redis_conf_int(ht, sstr, sizeof(sstr) - 1, ival)
#define REDIS_CONF_STRING_STATIC(ht, sstr, sval) \
    redis_conf_string(ht, sstr, sizeof(sstr) - 1, sval)
#define REDIS_CONF_ZVAL_STATIC(ht, sstr, zret, copy, dtor) \
    redis_conf_zval(ht, sstr, sizeof(sstr) - 1, zret, copy, dtor)
#define REDIS_CONF_AUTH_STATIC(ht, sstr, user, pass) \
    redis_conf_auth(ht, sstr, sizeof(sstr) - 1, user, pass)

zval *redis_hash_str_find_type(const HashTable *ht, const char *key, int keylen, int type);
void redis_conf_double(const HashTable *ht, const char *key, int keylen, double *dval);
void redis_conf_bool(const HashTable *ht, const char *key, int keylen, int *bval);
void redis_conf_zend_bool(const HashTable *ht, const char *key, int keylen, zend_bool *bval);
void redis_conf_long(const HashTable *ht, const char *key, int keylen, zend_long *lval);
void redis_conf_int(const HashTable *ht, const char *key, int keylen, int *ival);
void redis_conf_string(const HashTable *ht, const char *key, size_t keylen, zend_string **sval);
void redis_conf_zval(HashTable *ht, const char *key, size_t keylen, zval *zret, int copy, int dtor);
void redis_conf_auth(const HashTable *ht, const char *key, size_t keylen, zend_string **user, zend_string **pass);

/* Pending exceptions still require draining the reply for 6.x compatibility;
 * only a failed connection prevents reading the remaining elements. */
static inline zend_bool redis_sock_read_failed(const RedisSock *redis_sock) {
    return redis_sock->stream == NULL ||
           redis_sock->status == REDIS_SOCK_STATUS_FAILED;
}

/* Unserializing an element can run code that sends a command on the same
 * connection, which would then read the elements after it as its own reply.
 * Wrap it in these calls, where more is whether any of the reply is left. */
static inline zend_bool redis_sock_hold_reply(RedisSock *redis_sock, zend_bool more) {
    const zend_bool pending = redis_sock->reply_pending;

    redis_sock->reply_pending = pending || more;

    return pending;
}

static inline void redis_sock_unhold_reply(RedisSock *redis_sock, zend_bool pending) {
    redis_sock->reply_pending = pending;
}

PHP_REDIS_API zend_bool redis_sock_reject_pending(const RedisSock *redis_sock,
                                                  zend_class_entry *ce);

/* Call this on giving up part way through a reply.  What is left of it would
 * otherwise be read as the reply to the next command. */
static inline void redis_sock_abandon_reply(RedisSock *redis_sock) {
    if (!redis_sock_read_failed(redis_sock)) {
        redis_sock_disconnect(redis_sock, 1, 1);
    }
}

/* Replies nest by recursing, so a bogus reply could overflow the C stack. Real
 * replies are nowhere near this deep. This matches Relay and hiredis. */
#define REDIS_REPLY_MAX_DEPTH 1024

/* Server supplied element counts are only a sizing hint. Cap the preallocation
 * so a bogus count can't trigger a huge (fatal) allocation before any elements
 * have actually arrived. The array still grows as needed. */
#define REDIS_REPLY_PRESIZE_MAX 1024

static inline void redis_array_init_reply(zval *z, long long count) {
    array_init_size(z, count > 0 ? MIN(count, REDIS_REPLY_PRESIZE_MAX) : 0);
}

/* Like redis_unpack, but consumes an owned zend_string. When there is nothing
 * to unpack, redis_unpack would just copy the bytes, so move the string. */
static inline void redis_unpack_zstr(const RedisSock *redis_sock, zend_string *zstr, zval *zdst) {
    if (redis_sock->serializer == REDIS_SERIALIZER_NONE &&
        redis_sock->compression == REDIS_COMPRESSION_NONE)
    {
        ZVAL_STR(zdst, zstr);
        return;
    }

    redis_unpack(redis_sock, ZSTR_VAL(zstr), ZSTR_LEN(zstr), zdst);
    zend_string_release(zstr);
}

static inline char *redis_sock_get_line(RedisSock *redis_sock, char *buf, size_t buf_size, size_t *nread) {
    char *const res = php_stream_get_line(redis_sock->stream, buf, buf_size, nread);
    if (res != NULL)
        redis_sock->rxBytes += *nread;

    return res;
}

static inline int redis_sock_getc(RedisSock *redis_sock) {
    const int res = php_stream_getc(redis_sock->stream);
    if (res != EOF)
        redis_sock->rxBytes++;

    return res;
}

static inline ssize_t redis_sock_read_raw(RedisSock *redis_sock, char *buf, size_t buf_size) {
    const ssize_t nread = php_stream_read(redis_sock->stream, buf, buf_size);
    if (nread > 0)
        redis_sock->rxBytes += nread;

    return nread;
}

static inline ssize_t redis_sock_write_raw(RedisSock *redis_sock, const char *buf, size_t buf_size) {
    const ssize_t nwritten = php_stream_write(redis_sock->stream, buf, buf_size);
    if (nwritten > 0)
        redis_sock->txBytes += nwritten;

    return nwritten;
}

static inline char *redis_sock_gets_raw(RedisSock *redis_sock, char *buf, size_t buf_size) {
    size_t nread;

    return redis_sock_get_line(redis_sock, buf, buf_size, &nread);
}

#endif
