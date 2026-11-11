#!/bin/bash
set -euo pipefail

OUTPUT="/etc/nginx/subscribe/cloud_geo.conf"
OUTPUT_TMP="${OUTPUT}.tmp"
LOG_FILE="/var/log/subscribe/update_cloud_geo.log"
TEMP_DIR=$(mktemp -d)
SKIP_NGINX_RELOAD="${SKIP_NGINX_RELOAD:-0}"

log() { echo "[$(date '+%Y-%m-%d %H:%M:%S')] $*" | tee -a "$LOG_FILE"; }
cleanup() { rm -rf "$TEMP_DIR" "$OUTPUT_TMP" 2>/dev/null || true; }
trap cleanup EXIT

declare -A SOURCES=(
    ["阿里云"]="https://metowolf.github.io/iplist/data/isp/aliyun.txt"
    ["腾讯云"]="https://metowolf.github.io/iplist/data/isp/tencent.txt"
    ["字节跳动"]="https://metowolf.github.io/iplist/data/isp/bytedance.txt"
    ["华为云"]="https://metowolf.github.io/iplist/data/isp/huawei.txt"
    ["Google Cloud"]="https://metowolf.github.io/iplist/data/isp/googlecloud.txt"
)
declare -A ASN_SOURCES=(
    ["UCloud"]="AS135377"
    ["Azure"]="AS8075"
    ["DigitalOcean"]="AS14061"
    ["Vultr"]="AS20473"
)
AWS_URL="https://ip-ranges.amazonaws.com/ip-ranges.json"

log "开始并行拉取云厂商IP段..."

# ── 并行下载所有数据源 ──────────────────────────────────────────────────────
# 将每个 curl 放入后台，记录 PID，最后统一 wait，避免串行超时叠加
# 最坏情况：原来 5×15s + 4×20s + 20s = 175s，现在降至 max(15s, 20s) = 20s

declare -A PIDS=()

for NAME in "阿里云" "腾讯云" "字节跳动" "华为云" "Google Cloud"; do
    URL="${SOURCES[$NAME]}"
    SAFE_NAME="$(echo "$NAME" | tr ' ' '_')"
    TMPFILE="$TEMP_DIR/${SAFE_NAME}.txt"
    curl -sfL --max-time 15 "$URL" -o "$TMPFILE" &
    PIDS["isp_${SAFE_NAME}"]=$!
done

for NAME in "UCloud" "Azure" "DigitalOcean" "Vultr"; do
    ASN="${ASN_SOURCES[$NAME]}"
    TMPFILE="$TEMP_DIR/${NAME}.json"
    curl -sfL --max-time 20 \
        "https://stat.ripe.net/data/announced-prefixes/data.json?resource=${ASN}" \
        -o "$TMPFILE" &
    PIDS["asn_${NAME}"]=$!
done

AWS_TMP="$TEMP_DIR/aws.json"
curl -sfL --max-time 20 "$AWS_URL" -o "$AWS_TMP" &
PIDS["aws"]=$!
CF_V4_TMP="$TEMP_DIR/cf_v4.txt"
CF_V6_TMP="$TEMP_DIR/cf_v6.txt"
curl -sfL --max-time 15 "https://www.cloudflare.com/ips-v4" -o "$CF_V4_TMP" &
PIDS["cf_v4"]=$!
curl -sfL --max-time 15 "https://www.cloudflare.com/ips-v6" -o "$CF_V6_TMP" &
PIDS["cf_v6"]=$!

# 等待所有后台任务完成（各自超时独立计时）
declare -A RESULTS=()
for KEY in "${!PIDS[@]}"; do
    if wait "${PIDS[$KEY]}" 2>/dev/null; then
        RESULTS[$KEY]="ok"
    else
        RESULTS[$KEY]="fail"
    fi
done

# ── 拼装输出文件 ────────────────────────────────────────────────────────────

cat > "$OUTPUT_TMP" <<EOF
# 由 update_cloud_geo.sh 自动生成 | $(date '+%Y-%m-%d %H:%M:%S')

limit_req_zone \$binary_remote_addr zone=subscribe_limit:10m rate=20r/m;

geo \$is_cloud_ip {
    default 0;
EOF

TOTAL=0

for NAME in "阿里云" "腾讯云" "字节跳动" "华为云" "Google Cloud"; do
    SAFE_NAME="$(echo "$NAME" | tr ' ' '_')"
    TMPFILE="$TEMP_DIR/${SAFE_NAME}.txt"
    KEY="isp_${SAFE_NAME}"
    if [[ "${RESULTS[$KEY]:-fail}" == "ok" ]] && [[ -s "$TMPFILE" ]]; then
        COUNT=$(grep -cE '^[0-9a-fA-F:.]+/[0-9]+$' "$TMPFILE" || true)
        TOTAL=$((TOTAL + COUNT))
        echo "    # === $NAME ===" >> "$OUTPUT_TMP"
        grep -E '^[0-9a-fA-F:.]+/[0-9]+$' "$TMPFILE" | while read -r cidr; do
            echo "    $cidr 1;" >> "$OUTPUT_TMP"
        done || true
        echo "" >> "$OUTPUT_TMP"
        log "  $NAME: ${COUNT} 条"
    else
        log "  [警告] $NAME 拉取失败"
    fi
done

for NAME in "UCloud" "Azure" "DigitalOcean" "Vultr"; do
    TMPFILE="$TEMP_DIR/${NAME}.json"
    KEY="asn_${NAME}"
    if [[ "${RESULTS[$KEY]:-fail}" == "ok" ]] && [[ -s "$TMPFILE" ]]; then
        COUNT=$(grep -oE '"prefix":"[0-9a-fA-F:.]+/[0-9]+"' "$TMPFILE" | sed 's/"prefix":"//;s/"//' | wc -l || echo 0)
        TOTAL=$((TOTAL + COUNT))
        echo "    # === $NAME ===" >> "$OUTPUT_TMP"
        grep -oE '"prefix":"[0-9a-fA-F:.]+/[0-9]+"' "$TMPFILE" | sed 's/"prefix":"//;s/"//' | while read -r cidr; do
            echo "    $cidr 1;" >> "$OUTPUT_TMP"
        done || true
        echo "" >> "$OUTPUT_TMP"
        log "  $NAME: ${COUNT} 条"
    else
        log "  [警告] $NAME 拉取失败"
    fi
done

if [[ "${RESULTS[aws]:-fail}" == "ok" ]] && [[ -s "$AWS_TMP" ]]; then
    echo "    # === AWS ===" >> "$OUTPUT_TMP"
    grep -oE '"(ip|ipv6)_prefix":[[:space:]]*"[^"]*"' "$AWS_TMP" | sed -E 's/"(ip|ipv6)_prefix":[[:space:]]*"//;s/"//' | sort -u | while read -r cidr; do
        echo "    $cidr 1;" >> "$OUTPUT_TMP"
    done || true
    log "  AWS: $(grep -oE '"(ip|ipv6)_prefix"' "$AWS_TMP" | wc -l || echo 0) 条"
    echo "" >> "$OUTPUT_TMP"
else
    log "  [警告] AWS 拉取失败"
fi

cat >> "$OUTPUT_TMP" <<'EOF'
}

map $http_user_agent $bad_subscribe_ua {
    default                    0;
    ""                         1;
    "clash"                    1;
    "~^curl/"                  1;
    "~^python"                 1;
    "~^wget"                   1;
    "~^Go-http-client"         1;
    "~^Java/"                  1;
    "~^libcurl"                1;
    "~^axios"                  1;
    "~^node-fetch"             1;
    "~^okhttp/3\.(12|13|14)\." 1;
}
EOF

# ── Cloudflare WARP/边缘 IP 识别 + 独立限流 ──────────────────────────────────
# CF-Connecting-IP 落在 Cloudflare 自身网段 → 客户端使用了 WARP/CF 代理，
# 真实 IP 已被替换。不封禁，但施加独立限流并标记。
CF_RANGES_FILE="/etc/nginx/subscribe/cf_ranges.txt"
CF_TOTAL=0
CF_ALL=""

for CF_KEY in "cf_v4" "cf_v6"; do
    if [[ "${RESULTS[$CF_KEY]:-fail}" == "ok" ]] && [[ -s "$TEMP_DIR/${CF_KEY}.txt" ]]; then
        while IFS= read -r cidr || [[ -n "$cidr" ]]; do
            cidr="${cidr%$'\r'}"
            [[ -z "$cidr" ]] && continue
            [[ "$cidr" =~ ^[0-9a-fA-F:.]+(/[0-9]+)?$ ]] || continue
            CF_ALL+="${cidr}"$'\n'
            CF_TOTAL=$((CF_TOTAL + 1))
        done < "$TEMP_DIR/${CF_KEY}.txt"
        log "  Cloudflare ${CF_KEY}: $(grep -c . "$TEMP_DIR/${CF_KEY}.txt" || echo 0) 条"
    else
        log "  [警告] Cloudflare ${CF_KEY} 拉取失败"
    fi
done

# 保存纯 CIDR 列表供 admin 面板读取
printf '%s' "$CF_ALL" > "$CF_RANGES_FILE"
chmod 666 "$CF_RANGES_FILE"

{
    echo ""
    echo "# ── Cloudflare WARP/边缘 IP 识别（不封禁，独立限流）──"
    echo "geo \$is_cf_ip {"
    echo "    default 0;"
    while IFS= read -r cidr; do
        [[ -z "$cidr" ]] && continue
        echo "    ${cidr} 1;"
    done <<< "$CF_ALL"
    echo "}"
    echo ""
    echo "# CF IP 独立限流：空 key = 非CF IP 不计入此 zone"
    echo "map \$is_cf_ip \$cf_limit_key {"
    echo "    default \"\";"
    echo "    1 \$binary_remote_addr;"
    echo "}"
    echo "limit_req_zone \$cf_limit_key zone=cf_warp_limit:10m rate=10r/m;"
} >> "$OUTPUT_TMP"

log "  Cloudflare 共 $CF_TOTAL 条CIDR"

log "共 $TOTAL 条CIDR（不含AWS）"

# 原子替换：写完整再覆盖，避免容器被杀时生成损坏的配置文件
mv "$OUTPUT_TMP" "$OUTPUT"

if [[ "$SKIP_NGINX_RELOAD" != "1" ]]; then
    nginx -t 2>/dev/null && nginx -s reload && log "✅ Nginx 重载成功" || log "❌ 配置测试失败"
fi
log "完成。"
