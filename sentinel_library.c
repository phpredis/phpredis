#include "sentinel_library.h"

static zend_object_handlers redis_sentinel_object_handlers;

static void
free_redis_sentinel_object(zend_object *object)
{
    redis_sentinel_object *obj = PHPREDIS_GET_OBJECT(redis_sentinel_object, object);

    if (obj->sock) {
        redis_sock_disconnect(obj->sock, 0, 1);
        redis_free_socket(obj->sock);
    }
    zend_object_std_dtor(&obj->std);
}

void
redis_sentinel_init_object_handlers(void)
{
    memcpy(&redis_sentinel_object_handlers, zend_get_std_object_handlers(),
           sizeof(redis_sentinel_object_handlers));
    redis_sentinel_object_handlers.offset = offsetof(redis_sentinel_object, std);
    redis_sentinel_object_handlers.free_obj = free_redis_sentinel_object;
    redis_sentinel_object_handlers.clone_obj = NULL;
}

zend_object *
create_sentinel_object(zend_class_entry *ce)
{
    redis_sentinel_object *obj = ecalloc(1, sizeof(*obj) + zend_object_properties_size(ce));

    zend_object_std_init(&obj->std, ce);
    object_properties_init(&obj->std, ce);

    obj->std.handlers = &redis_sentinel_object_handlers;

    return &obj->std;
}

PHP_REDIS_API int
sentinel_mbulk_reply_zipped_assoc(INTERNAL_FUNCTION_PARAMETERS, RedisSock *redis_sock,
                                  zval *z_tab, RedisCmdCtx ctx)
{
    int i, nelem;
    zval z_ret;

    /* Throws exception on failure */
    if (redis_read_mbulk_header(redis_sock, &nelem) < 0) {
        RETVAL_FALSE;
        return FAILURE;
    }

    if (nelem < 1) {
        ZVAL_EMPTY_ARRAY(&z_ret);
    } else {
        redis_array_init_reply(&z_ret, nelem);
        for (i = 0; i < nelem; ++i) {
            zval z_ele;

            ZVAL_UNDEF(&z_ele);
            if (redis_mbulk_reply_zipped_raw(execute_data, &z_ele, redis_sock,
                                             NULL, ctx) != SUCCESS ||
                redis_sock_read_failed(redis_sock))
            {
                zval_ptr_dtor_nogc(&z_ele);
                zval_ptr_dtor_nogc(&z_ret);
                RETVAL_FALSE;
                return FAILURE;
            }
            add_next_index_zval(&z_ret, &z_ele);
        }
    }

    RETVAL_ZVAL(&z_ret, 0, 1);
    return SUCCESS;
}
