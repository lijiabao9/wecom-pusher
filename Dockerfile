# 1. 指定基础镜像：使用 Alpine 版本的 PHP CLI
FROM php:8.3-cli-alpine

# 2. Alpine 下安装 redis 扩展
RUN apk add --no-cache $PHPIZE_DEPS \
    && pecl install redis \
    && docker-php-ext-enable redis \
    && apk del $PHPIZE_DEPS \
    && rm -rf /tmp/* /var/cache/apk/*

# 3. 设置容器内部的工作目录
WORKDIR /app

# 4. 拷贝 index.php
COPY src/index.php /app/index.php

# 5. 声明端口
EXPOSE 8080

# 6. 启动 PHP 内置服务器
CMD ["php", "-S", "0.0.0.0:8080", "index.php"]
