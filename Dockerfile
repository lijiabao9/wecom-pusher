# ---------- 编译阶段：装扩展后丢掉整个层 ----------
FROM php:8.3-cli-alpine AS builder

# 固定 phpredis 版本，避免 pecl 默认拉取漂移
ARG REDIS_EXT_VERSION=6.3.0

RUN apk add --no-cache --virtual .build-deps $PHPIZE_DEPS \
    && pecl install "redis-${REDIS_EXT_VERSION}" \
    && docker-php-ext-enable redis \
    && find "$(php-config --extension-dir)" -name '*.so' -exec strip --strip-unneeded {} + \
    && apk del .build-deps \
    && rm -rf /tmp/pear /tmp/* /var/cache/apk/*

# ---------- 运行阶段：只拷贝 redis 扩展（curl 已内置） ----------
FROM php:8.3-cli-alpine

# Alpine 需 tzdata，TZ 才会作用于系统时间 / 访问日志
RUN apk add --no-cache tzdata

COPY --from=builder /usr/local/lib/php/extensions/ /usr/local/lib/php/extensions/
COPY --from=builder /usr/local/etc/php/conf.d/docker-php-ext-redis.ini /usr/local/etc/php/conf.d/

WORKDIR /app
COPY src/index.php ./index.php

EXPOSE 8080

CMD ["php", "-S", "0.0.0.0:8080", "index.php"]
