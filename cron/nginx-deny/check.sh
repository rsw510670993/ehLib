#!/bin/bash
# ehLib 静态暴露自检（无需 root，可在任何能访问站点的机器上跑）
# 用法：bash cron/nginx-deny/check.sh
# 退出码：0=全部符合预期；1=有路径不该可读却可读（或该可读却读不到）
# 设计原则：每条断言都给期望码，不靠眼睛看。403/404 都算"挡住的"。

BASE="${EHLIB_BASE:-http://192.168.1.4/ehLib}"
FAIL=0
PASS=0

probe() {
    local path="$1" want="$2" desc="$3"
    local code
    code=$(curl -s -o /dev/null -w '%{http_code}' --max-time 8 "$BASE/$path")
    if [ "$code" = "$want" ]; then
        printf '  OK   %-52s %s  %s\n' "$path" "$code" "$desc"
        PASS=$((PASS + 1))
    else
        printf '  FAIL %-52s %s (期望 %s)  %s\n' "$path" "$code" "$want" "$desc"
        FAIL=$((FAIL + 1))
    fi
}

# 被挡住才算通过：403 是 deny 生效，404 是路径不存在（也算没漏）
blocked() {
    local path="$1" desc="$2"
    local code
    code=$(curl -s -o /dev/null -w '%{http_code}' --max-time 8 "$BASE/$path")
    if [ "$code" = "403" ] || [ "$code" = "404" ]; then
        printf '  OK   %-52s %s  %s\n' "$path" "$code" "$desc"
        PASS=$((PASS + 1))
    else
        printf '  FAIL %-52s %s (期望 403/404)  %s\n' "$path" "$code" "$desc"
        FAIL=$((FAIL + 1))
    fi
}

echo "ehLib 静态暴露自检   $BASE"
echo "时间                 $(date '+%F %T %Z')"
echo "---- 不该被 Web 服务的 ----"
blocked "data/ehlib.db"                      "完整业务库（105MB）"
blocked "config.yaml"                       "exhentai/nhentai cookie 明文"
blocked ".git/config"                       "仓库 remote"
blocked ".git/HEAD"                         "仓库指针"
blocked ".dsh-meow/memory.db"               "跨会话记忆库"
blocked "docs/audit-20261123.md"            "上一轮审计报告"
blocked "cron/update_artists.sh"            "调度脚本"
blocked "venv/pyvenv.cfg"                   "虚拟环境"
blocked "tests/test_compress_thumbs.py"     "测试代码"
blocked "ehlib/main.py"                     "Python 源码"
blocked "README.md"                         "运维文档"
blocked "web/demo-cards/index.html"         "设计演示站"
blocked "web/ehlib_images/exhentai/1077283_1f9ca2f243/001.avif" "作品正文图"
blocked "web/_nav_new_body.php"             "废弃片段"

echo "---- 必须仍可用的（回归对照）----"
probe "web/"                       200 "站点入口"
probe "web/api.php?action=get_stats" 200 "API 读接口"
probe "web/assets/css/next.css"    200 "静态资源"

echo
if [ "$FAIL" -eq 0 ]; then
    echo "结果：全部通过（$PASS 项）"
    exit 0
fi
echo "结果：失败 $FAIL 项 / 通过 $PASS 项"
echo "若 deny 相关项失败，多半是 Web Station 又重写了站点文件——执行 sudo bash cron/nginx-deny/install.sh 重插。"
exit 1
