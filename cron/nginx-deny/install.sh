#!/bin/bash
# ehLib 静态暴露防护 —— 把 deny.conf 挂进 Web Station 站点文件（需要 root）
#
# 用法：sudo bash cron/nginx-deny/install.sh
#
# 做的事：
#   1. 把 deny.conf 拷到 /usr/local/etc/nginx/ehlib-conf/（这个位置不会被 Web Station 重写）
#   2. 在站点 w3conf 的 server 块里插入一行 include（若已存在则跳过）
#   3. nginx -t 通过后 reload
#
# 为什么每次 Web Station 一改设置就可能要重跑：站点文件是生成物，重写时连 UUID 都换。
# 这里的锚点靠文件内容找（php[345] 那行），不写死 UUID，所以 UUID 变了也能用。

set -uo pipefail

DENY_SRC="$(cd "$(dirname "$0")" && pwd)/deny.conf"
DENY_DIR=/usr/local/etc/nginx/ehlib-conf
DENY_DST=$DENY_DIR/deny.conf
SITE_DIR=/usr/local/etc/nginx/sites-available
ANCHOR='php\[345\]'

if [ "$(id -u)" -ne 0 ]; then
    echo "需要 root：sudo bash $0" >&2
    exit 1
fi
if [ ! -f "$DENY_SRC" ]; then
    echo "找不到 $DENY_SRC" >&2
    exit 1
fi

mkdir -p "$DENY_DIR"
install -m 644 "$DENY_SRC" "$DENY_DST"
echo "[1/3] 已写入 $DENY_DST"

# 找出真正在用的、且 root 指向 /var/services/web 的站点文件
TARGETS=$(grep -l 'var/services/web' "$SITE_DIR"/*.w3conf 2>/dev/null)
if [ -z "$TARGETS" ]; then
    TARGETS=$(grep -l 'var/services/web' "$SITE_DIR"/*.conf 2>/dev/null)
fi
if [ -z "$TARGETS" ]; then
    echo "没找到站点文件（sites-available 里没有 root /var/services/web 的配置）" >&2
    exit 1
fi

CHANGED=0
for f in $TARGETS; do
    if grep -q 'ehlib-conf/deny.conf' "$f"; then
        echo "[2/3] $f 已有 include，跳过"
        continue
    fi
    line=$(grep -n "$ANCHOR" "$f" | head -1 | cut -d: -f1)
    if [ -z "$line" ]; then
        echo "[2/3] $f 里没找到锚点（$ANCHOR），跳过 —— 请手工确认" >&2
        continue
    fi
    cp -a "$f" "$f.bak-$(date +%Y%m%d-%H%M%S)"
    awk -v n="$line" 'NR==n{print "\tinclude /usr/local/etc/nginx/ehlib-conf/deny.conf;"} {print}' "$f" > "$f.new" \
        && cat "$f.new" > "$f" && rm -f "$f.new"
    echo "[2/3] $f 已插入 include（第 $line 行前）"
    CHANGED=1
done

NGINX=/usr/sbin/nginx
[ -x "$NGINX" ] || NGINX=$(command -v nginx || echo /usr/bin/nginx)

if "$NGINX" -t 2>&1 | tail -3; then
    :
else
    echo "配置测试失败，未 reload。请检查上面的报错。" >&2
    exit 1
fi

if [ "$CHANGED" -eq 1 ]; then
    "$NGINX" -s reload && echo "[3/3] nginx 已 reload"
else
    echo "[3/3] 配置无变化，仍 reload 一次以确保生效"
    "$NGINX" -s reload || true
fi

echo
echo "下一步：bash cron/nginx-deny/check.sh 逐条验收"
