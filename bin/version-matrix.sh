#!/bin/sh
# 多版本性能矩阵：跨 PHP 版本容器跑 headline 基准（ZPTE dev 引擎 + Twig）
#
# 用法：bin/version-matrix.sh "[版本列表，空格分隔]" [bench根] [engine根] [docker context]
#   例：bin/version-matrix.sh "8.4 8.5 8.6"
#
# 依赖：kiri/docker 有对应版本 CLI 镜像（daocloud 镜像前缀可过 env
# DOCKER_IMAGE_PREFIX 覆盖，默认 docker.m.daocloud.io/library/）。
# 每版本跑：bin/bench.php 200 9 --engine=ZPTE / Twig（PTB_ZPTE_PATH 指向
# dev 引擎——并发/形态批次提交后的引擎，与主矩阵口径一致）。
# 输出：跨版本 × 引擎的渲染中位对比表（CPU 列含于 markdown 末列）。

VERSIONS=${1:-"8.4 8.5 8.6"}
BENCH_ROOT=${2:-"$(cd "$(dirname "$0")/.." && pwd)"}
ENGINE_ROOT=${3:-"$(cd "$BENCH_ROOT/.." && pwd)/php-template-engine"}
DOCKER_CTX=${4:-kiri}
IMAGE_PREFIX=${DOCKER_IMAGE_PREFIX:-docker.m.daocloud.io/library/}

BENCH_ROOT=$(cd "$BENCH_ROOT" && pwd)
ENGINE_ROOT=$(cd "$ENGINE_ROOT" && pwd)

for V in $VERSIONS; do
    IMAGE="${IMAGE_PREFIX}php:${V}-cli"
    echo "═══ PHP $V ═══"
    for E in ZPTE Twig; do
        DEVARG='-'
        [ "$E" = "ZPTE" ] && DEVARG="$ENGINE_ROOT/Template.php"
        docker --context "$DOCKER_CTX" run --rm \
            -v "$BENCH_ROOT":/app:ro \
            -v "$ENGINE_ROOT":/engine:ro \
            -e PTB_ZPTE_PATH=/engine/Template.php \
            --entrypoint sh "$IMAGE" -c "
                php -d opcache.enable=1 -d opcache.enable_cli=1 -d opcache.file_update_protection=0 \
                /app/bin/bench.php 200 9 --engine=$E --format=markdown 2>/dev/null \
                    | grep -E '^\| (text-page|data-table|deep-nest) ' | head -3
            " || echo "PHP $V / $E 运行失败"
    done
done
