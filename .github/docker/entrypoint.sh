#!/bin/bash

set -e

# FORCE_SYNC=true 时每次启动都用镜像内代码覆盖挂载卷，用于旧数据卷挡住新代码的场景；
# 默认 false，仅首次启动（卷为空或 firstrun 标记缺失）时同步，之后保留卷内文件。
FORCE_SYNC="${FORCE_SYNC:-false}"
case "$FORCE_SYNC" in
    true|TRUE|True|1|yes|YES|Yes|on|ON|On) FORCE_SYNC=true ;;
    *) FORCE_SYNC=false ;;
esac

if [ ! -f /app/www/public/index.php ] || [ ! -f /app/firstrun ] || [ "$FORCE_SYNC" = "true" ]; then
    echo "Copying new files (FORCE_SYNC=$FORCE_SYNC)"
    \cp -a /usr/src/www /app/

    if [ -d /app/www/runtime/cache ]; then
        rm -rf /app/www/runtime/*
    fi

    chown -R www:www /app/www

    touch /app/firstrun
fi

exec "$@"