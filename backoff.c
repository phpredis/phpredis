#include "common.h"

#include "backoff.h"

static zend_ulong random_range(zend_ulong min, zend_ulong max) {
    if (min > (zend_ulong)ZEND_LONG_MAX) {
        min = (zend_ulong)ZEND_LONG_MAX;
    }
    if (max > (zend_ulong)ZEND_LONG_MAX) {
        max = (zend_ulong)ZEND_LONG_MAX;
    }
    if (max < min) {
        return php_mt_rand_range((zend_long)max, (zend_long)min);
    }

    return php_mt_rand_range((zend_long)min, (zend_long)max);
}

static zend_ulong backoff_exp_capped(const struct RedisBackoff *self, unsigned int retry_index) {
    const unsigned int pow = MIN(retry_index, 10U);
    if (self->base >= self->cap || self->base > (self->cap >> pow)) {
        return self->cap;
    }
    return self->base << pow;
}

static zend_ulong redis_default_backoff(struct RedisBackoff *self, unsigned int retry_index) {
    zend_ulong backoff = retry_index ? self->base : random_range(0, self->base);
    return MIN(self->cap, backoff);
}

static zend_ulong redis_constant_backoff(struct RedisBackoff *self, unsigned int retry_index) {
    zend_ulong backoff = self->base;
    return MIN(self->cap, backoff);
}

static zend_ulong redis_uniform_backoff(struct RedisBackoff *self, unsigned int retry_index) {
    zend_ulong backoff = random_range(0, self->base);
    return MIN(self->cap, backoff);
}

static zend_ulong redis_exponential_backoff(struct RedisBackoff *self, unsigned int retry_index) {
    return backoff_exp_capped(self, retry_index);
}

static zend_ulong redis_full_jitter_backoff(struct RedisBackoff *self, unsigned int retry_index) {
    zend_ulong cap = backoff_exp_capped(self, retry_index);
    return random_range(0, cap);
}

static zend_ulong redis_equal_jitter_backoff(struct RedisBackoff *self, unsigned int retry_index) {
    zend_ulong temp = backoff_exp_capped(self, retry_index);
    return temp / 2 + random_range(0, temp) / 2;
}

static zend_ulong redis_decorrelated_jitter_backoff(struct RedisBackoff *self, unsigned int retry_index) {
    zend_ulong upper = (self->previous_backoff > (zend_ulong)ZEND_LONG_MAX / 3)
        ? (zend_ulong)ZEND_LONG_MAX
        : self->previous_backoff * 3;
    self->previous_backoff = MIN(self->cap, random_range(self->base, upper));
    return self->previous_backoff;
}

typedef zend_ulong (*redis_backoff_algorithm)(struct RedisBackoff *self, unsigned int retry_index);

static const redis_backoff_algorithm redis_backoff_algorithms[REDIS_BACKOFF_ALGORITHMS] = {
    redis_default_backoff,
    redis_decorrelated_jitter_backoff,
    redis_full_jitter_backoff,
    redis_equal_jitter_backoff,
    redis_exponential_backoff,
    redis_uniform_backoff,
    redis_constant_backoff,
};

void redis_initialize_backoff(struct RedisBackoff *self, unsigned long retry_interval) {
    self->algorithm = 0; // default backoff
    self->base = retry_interval;
    self->cap = retry_interval;
    self->previous_backoff = 0;
}

void redis_backoff_reset(struct RedisBackoff *self) {
    self->previous_backoff = 0;
}

zend_ulong redis_backoff_compute(struct RedisBackoff *self, unsigned int retry_index) {
    return redis_backoff_algorithms[self->algorithm](self, retry_index);
}
