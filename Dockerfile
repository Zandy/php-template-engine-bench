# PHP 模板引擎基准——一键复现镜像
#
# 包含：PHP CLI + php-fpm + Apache（mod_proxy_fcgi）+ opcache + composer，
# 覆盖环境矩阵全部 6 环境（CLI/FPM × opcache 关/开-prot0/开-prot2）。
#
# 引擎说明：ZPTE 四形态（quote/native）为开发版特性，镜像通过
# PTB_ZPTE_PATH 挂载引擎源码（docker-compose.yml 的 ZPTE_PATH 卷），
# 不打入镜像——保持引擎与基准各自独立演进。
# PHP 版本：composer.lock 内 symfony 8.2 需 >=8.4.1，故默认 8.5
#（可用 --build-arg PHP_VERSION=8.6 等调整；结论对版本稳健）
ARG PHP_VERSION=8.5
FROM php:${PHP_VERSION}-fpm

# Apache（mod_proxy_fcgi 代理到 php-fpm）+ 常用工具
#（官方 PHP 镜像已内置并加载 Zend OPcache，无需 docker-php-ext-install）
RUN apt-get update && apt-get install -y --no-install-recommends \
        apache2 git unzip \
    && a2enmod proxy_fcgi \
    && rm -rf /var/lib/apt/lists/*

COPY --from=composer:2 /usr/bin/composer /usr/bin/composer

WORKDIR /app

# 先装依赖（利用层缓存）。竞对引擎（twig/smarty/illuminate）在 require-dev
# ——基准必须安装它们，故不用 --no-dev；zandy/php-template-engine 发布版
# 兜底，四形态引擎经 PTB_ZPTE_PATH 挂载覆盖
COPY composer.json composer.lock ./
RUN composer install --prefer-dist --no-interaction --no-progress

COPY . .

# 默认跑完整 6 环境矩阵；`docker compose run --rm bench 200 9 --env=cli-on-prot0` 可单跑
ENTRYPOINT ["php", "bin/bench-env.php"]
CMD ["200", "9"]
