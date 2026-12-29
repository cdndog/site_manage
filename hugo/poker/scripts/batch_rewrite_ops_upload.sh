#!/usr/bin/env bash
set -euo pipefail

# 所有入参均通过命令行选项传入，不读取环境变量，避免环境变量污染程序
API_BASE="https://wptg.wptdata.com/v2"
API_BASE_OVERRIDE=""
API_TOKEN=""
API_TIMEOUT="120"

CONFIG_FILE="crawler_publish_config.txt"
UPLOADED_FILE="rewrite_uploaded.list"
FAILED_FILE="rewrite_failed.list"

TOPIC_FILE=""
PROCESS_MODE="today"
MAX_SITES_PER_TOPIC="3"

PROCESS_FILE_TMP=""

cleanup() {
    if [[ -n "$PROCESS_FILE_TMP" ]]; then rm -f "$PROCESS_FILE_TMP"; fi
}
trap cleanup EXIT

usage() {
    cat >&2 <<EOF
Usage: $0 -f <topic_file> [options]

  -f <file>   Topic list file, one topic per line: <id>|<url>|<json>  (required)
  -t <mode>   all: upload every topic in the file
              today (default): only topics whose json update_date is today (UTC)

  -c <file>   Site config file, default: crawler_publish_config.txt
              Accepted layouts:
                git_name|sitedir|lang|geo|domain|pubdir[|api_base]
                mp_id|git_name|site_dir|lang|geo|site_domain|pubdir[|series]
              Optional api_base overrides the default API base for that site
              (ignored when -b is given).
              If the topic json has a non-empty "pubdir", it takes precedence;
              otherwise the pubdir from the config file is used.
  -b <url>    API base URL, default: https://wpk.cpanice.com/v2
  -k <token>  API token, sent as X-CSRF-Token (default: empty)
  -m <secs>   curl max time, default: 120
  -u <file>   Uploaded record file, default: rewrite_uploaded.list
  -x <file>   Failed record file, default: rewrite_failed.list
  -n <num>    Max sites per topic, default: 3
  -h          Show this help

Topics are uploaded to api/rewrite_ops.php with post_status=rewrite.
Each topic is uploaded to at most <num> sites (default 3). Sites are chosen
by fewest published articles first (counted from the uploaded file), so
article counts stay balanced across sites. Uploaded records are keyed by
<topic_id>|<domain>|<lang>|<geo>|<git_name>|<pubdir>.
EOF
}

while getopts ":f:t:c:b:k:m:u:x:n:h" opt; do
    case "$opt" in
        f)
            TOPIC_FILE="$OPTARG"
            ;;
        t)
            PROCESS_MODE="$OPTARG"
            ;;
        c)
            CONFIG_FILE="$OPTARG"
            ;;
        b)
            API_BASE="$OPTARG"
            API_BASE_OVERRIDE="$OPTARG"
            ;;
        k)
            API_TOKEN="$OPTARG"
            ;;
        m)
            API_TIMEOUT="$OPTARG"
            ;;
        u)
            UPLOADED_FILE="$OPTARG"
            ;;
        x)
            FAILED_FILE="$OPTARG"
            ;;
        n)
            MAX_SITES_PER_TOPIC="$OPTARG"
            ;;
        h)
            usage
            exit 0
            ;;
        \?)
            echo "ERROR: Unknown option: -$OPTARG" >&2
            usage
            exit 2
            ;;
        :)
            echo "ERROR: Option -$OPTARG requires an argument" >&2
            usage
            exit 2
            ;;
    esac
done

if [[ "$PROCESS_MODE" != "all" && "$PROCESS_MODE" != "today" ]]; then
    echo "ERROR: Invalid value for -t: $PROCESS_MODE (allowed: all, today)" >&2
    usage
    exit 2
fi

if [[ -z "$TOPIC_FILE" ]]; then
    echo "ERROR: -f <topic_file> is required" >&2
    usage
    exit 2
fi

if [[ ! -f "$TOPIC_FILE" ]]; then
    echo "ERROR: Topic file not found: $TOPIC_FILE" >&2
    exit 2
fi

if [[ ! -r "$TOPIC_FILE" ]]; then
    echo "ERROR: Topic file is not readable: $TOPIC_FILE" >&2
    exit 2
fi

if [[ ! "$API_TIMEOUT" =~ ^[0-9]+$ || "$API_TIMEOUT" -le 0 ]]; then
    echo "ERROR: Invalid value for -m: $API_TIMEOUT (must be a positive integer)" >&2
    exit 2
fi

if [[ ! "$MAX_SITES_PER_TOPIC" =~ ^[0-9]+$ || "$MAX_SITES_PER_TOPIC" -le 0 ]]; then
    echo "ERROR: Invalid value for -n: $MAX_SITES_PER_TOPIC (must be a positive integer)" >&2
    exit 2
fi

if [[ ! -f "$CONFIG_FILE" ]]; then
    echo "ERROR: Config file not found: $CONFIG_FILE" >&2
    exit 2
fi

# 当天日期（UTC，与 topic_json 中 update_date 的 Z 时间保持一致）
TODAY=$(date -u +%Y-%m-%d)

touch "$UPLOADED_FILE" "$FAILED_FILE"

echo "Mode: $PROCESS_MODE (today=${TODAY})"

# 默认模式：先用一次 jq 调用把「当天更新」的合法数据预过滤到临时文件，
# 避免在主循环里对整份文件逐行 fork jq 做日期判断
if [[ "$PROCESS_MODE" == "all" ]]; then
    PROCESS_FILE="$TOPIC_FILE"
else
    PROCESS_FILE_TMP="$(mktemp)"
    PROCESS_FILE="$PROCESS_FILE_TMP"

    jq -R -r --arg today "$TODAY" '
        select(. != "" and (startswith("#") | not))
        | (split("|") | .[2:] | join("|")) as $json
        | (try ($json | fromjson) catch null) as $obj
        | select($obj != null)
        | select(($obj.update_date // "")[0:10] == $today)
        | .
    ' "$TOPIC_FILE" > "$PROCESS_FILE" || true

    echo "Pre-filtered (${TODAY}): $(wc -l < "$PROCESS_FILE" | tr -d ' ') / $(wc -l < "$TOPIC_FILE" | tr -d ' ') lines"
fi

# 站点配置：默认从 crawler_publish_config.txt 读取（可用 -c 覆盖）
# 先把配置读入数组，避免外层配置循环反复读取/解析 topic 文件
CONFIG_DOMAINS=()
CONFIG_LANGS=()
CONFIG_GEOS=()
CONFIG_GITS=()
CONFIG_PUBDIRS=()
CONFIG_API_BASES=()

while IFS= read -r config_line || [[ -n "$config_line" ]]; do
    config_line="${config_line%$'\r'}"
    [[ -z "$config_line" || "$config_line" == \#* ]] && continue

    # 支持两种列顺序，便于与 batch_crawler_weixin_article_upload.sh 共用配置：
    #   1) git_name|(unused)|lang|geo|domain|pubdir[|mp_id[|series]]
    #   2) mp_id|git_name|site_dir|lang|geo|site_domain|pubdir[|series]
    # 旧配置末尾补一列 mp_id 后，两种脚本都可以直接使用。
    IFS='|' read -r f1 f2 f3 f4 f5 f6 f7 f8 _rest <<< "$config_line"

    if [[ "$f1" == MP_* ]]; then
        git_name="$f2"
        lang="$f4"
        geo="$f5"
        domain="$f6"
        pubdir="$f7"
        api_base="$f8"
    else
        git_name="$f1"
        lang="$f3"
        geo="$f4"
        domain="$f5"
        pubdir="$f6"
        api_base="$f7"
    fi
    pubdir="${pubdir:-article}"
    api_base="${API_BASE_OVERRIDE:-${api_base:-$API_BASE}}"

    if [[ -z "$git_name" ]]; then
        echo "WARN: skip config line without git_name: $config_line" >&2
        continue
    fi

    CONFIG_DOMAINS+=("$domain")
    CONFIG_LANGS+=("$lang")
    CONFIG_GEOS+=("$geo")
    CONFIG_GITS+=("$git_name")
    CONFIG_PUBDIRS+=("$pubdir")
    CONFIG_API_BASES+=("$api_base")
done < "$CONFIG_FILE"

if [[ ${#CONFIG_GITS[@]} -eq 0 ]]; then
    echo "ERROR: no valid site config in: $CONFIG_FILE" >&2
    exit 2
fi

is_uploaded() {
    grep -Fqx -- "$1" "$UPLOADED_FILE" >/dev/null 2>&1
}

mark_uploaded() {
    printf '%s\n' "$1" >> "$UPLOADED_FILE"
}

mark_failed() {
    if ! grep -Fqx -- "$1" "$FAILED_FILE" >/dev/null 2>&1; then
        printf '%s\n' "$1" >> "$FAILED_FILE"
    fi
}

upload_topic() {
    local domain="$1" lang="$2" geo="$3" git_name="$4" pubdir="$5"
    local keyword="$6" ctx_id="$7" topic_json="$8" api_base="$9"

    local payload response curl_status
    payload="$(jq -cn \
        --arg ctx_id "$ctx_id" \
        --arg keyword "$keyword" \
        --arg git_name "$git_name" \
        --arg domain "$domain" \
        --arg lang "$lang" \
        --arg geo "$geo" \
        --arg pubdir "$pubdir" \
        --argjson article "$topic_json" \
        '{
            post_keyword: $keyword,
            post_gitname: $git_name,
            post_domain: $domain,
            post_lang: $lang,
            post_geo: $geo,
            post_pubdir: $pubdir,
            post_status: "rewrite",
            json: $article
        } + (if $ctx_id != "" then {post_uuid: $ctx_id} else {} end)')"

    # 不使用 --fail-with-body：旧版 curl（< 7.76）不支持该选项，
    # 成功与否统一以响应 JSON 的 ok 字段为准。
    set +e
    response="$(curl -sS --max-time "$API_TIMEOUT" \
        -X POST "$api_base/api/rewrite_ops.php" \
        -H 'Content-Type: application/json' \
        -H "X-CSRF-Token: $API_TOKEN" \
        --data-binary "$payload")"
    curl_status=$?
    set -e

    printf '%s\n' "$response"

    # 秒数超时（curl 28）但服务端已返回成功结果时也按成功处理
    if { [[ $curl_status -eq 0 ]] || [[ $curl_status -eq 28 ]]; } \
        && [[ -n "$response" ]] \
        && jq -e '.ok == true' >/dev/null 2>&1 <<<"$response"; then
        return 0
    fi

    echo "curl exit status: $curl_status" >&2
    return 1
}

UPLOAD_COUNT=0
FAIL_COUNT=0

# 站点标识（不含 pubdir，pubdir 可能随 topic 变化）：domain|lang|geo|git_name
site_key() {
    printf '%s|%s|%s|%s' "${CONFIG_DOMAINS[$1]}" "${CONFIG_LANGS[$1]}" "${CONFIG_GEOS[$1]}" "${CONFIG_GITS[$1]}"
}

# 各站点已发布文章数（从 uploaded 记录统计，按 topic_id 去重）
SITE_COUNTS=()
for ((site_index = 0; site_index < ${#CONFIG_GITS[@]}; site_index++)); do
    sk="$(site_key "$site_index")"
    SITE_COUNTS[$site_index]=$(awk -F'|' -v k="$sk" \
        'NF >= 5 && ($2"|"$3"|"$4"|"$5) == k && !seen[$1]++ { n++ } END { print n + 0 }' "$UPLOADED_FILE")
    echo "Site[$site_index]: domain=${CONFIG_DOMAINS[$site_index]:-'-'} git_name=${CONFIG_GITS[$site_index]} lang=${CONFIG_LANGS[$site_index]:-'-'} geo=${CONFIG_GEOS[$site_index]:-'-'} pubdir(config)=${CONFIG_PUBDIRS[$site_index]} api_base=${CONFIG_API_BASES[$site_index]} published=${SITE_COUNTS[$site_index]}"
done
echo "Max sites per topic: $MAX_SITES_PER_TOPIC"

# 该 topic 是否已发布到某站点（忽略 pubdir）
topic_on_site() {
    awk -F'|' -v t="$1" -v k="$2" \
        'NF >= 5 && $1 == t && ($2"|"$3"|"$4"|"$5) == k { found = 1; exit } END { exit !found }' "$UPLOADED_FILE"
}

# 候选站点：未发布过该 topic 的站点，按已发布数升序（相同按配置顺序）
candidate_sites() {
    local tid="$1" i
    for ((i = 0; i < ${#CONFIG_GITS[@]}; i++)); do
        if ! topic_on_site "$tid" "$(site_key "$i")"; then
            printf '%d %d\n' "${SITE_COUNTS[$i]}" "$i"
        fi
    done | sort -n -k1,1 -k2,2 | awk '{ print $2 }'
}

new_ctx_id() {
    local ts
    ts=$(date +%s)
    printf '%s%08x%05x%d%08d' "$ts" "$ts" $((RANDOM % 100000)) $((RANDOM % 10)) $(((RANDOM * 32768 + RANDOM) % 100000000))
}

while IFS= read -r line || [[ -n "$line" ]]; do
    line="${line%$'\r'}"
    [[ -z "$line" || "$line" == \#* ]] && continue

    if [[ "$line" != *"|"* ]]; then
        echo "SKIP malformed line (expected id|url|json): ${line:0:80}" >&2
        continue
    fi

    topic_id=$(echo "$line" | cut -d'|' -f1)
    topic_url=$(echo "$line" | cut -d'|' -f2)
    topic_json=$(echo "$line" | cut -d'|' -f3-)

    if ! printf '%s' "$topic_json" | jq -e . >/dev/null 2>&1; then
        echo "SKIP invalid JSON: $topic_id" >&2
        continue
    fi

    keyword="$(printf '%s' "$topic_json" | jq -r '.title.text[0] // .keyword // empty')"
    orig_ctx_id="$(printf '%s' "$topic_json" | jq -r '.post_uuid // .ctx_id // empty')"
    json_pubdir="$(printf '%s' "$topic_json" | jq -r '.pubdir | if type == "string" then . else empty end')"

    if [[ -n "$orig_ctx_id" && ! "$orig_ctx_id" =~ ^[A-Za-z0-9_-]{1,64}$ ]]; then
        echo "WARN: ignoring invalid ctx_id '$orig_ctx_id' for $topic_id" >&2
        orig_ctx_id=""
    fi

    # 同一篇文章最多发布到 MAX_SITES_PER_TOPIC 个站点
    done_sites=0
    for ((i = 0; i < ${#CONFIG_GITS[@]}; i++)); do
        if topic_on_site "$topic_id" "$(site_key "$i")"; then done_sites=$((done_sites + 1)); fi
    done
    need=$((MAX_SITES_PER_TOPIC - done_sites))
    if [[ $need -le 0 ]]; then
        echo "SKIP $topic_id: already on $done_sites site(s) (max $MAX_SITES_PER_TOPIC)"
        continue
    fi

    if [[ -z "$keyword" ]]; then
        echo "ERROR: cannot extract keyword from title.text[0] / keyword for $topic_id" >&2
        mark_failed "${topic_id}|no_keyword"
        FAIL_COUNT=$((FAIL_COUNT + 1))
        continue
    fi

    # 首次上传用原 ctx_id，后续站点生成新的 ctx_id
    use_orig_ctx=$([[ $done_sites -eq 0 ]] && echo 1 || echo 0)

    # 优先发布量最少的站点；失败则顺延到下一个候选站点
    for site_index in $(candidate_sites "$topic_id"); do
        [[ $need -le 0 ]] && break
        git_name="${CONFIG_GITS[$site_index]}"
        lang="${CONFIG_LANGS[$site_index]}"
        geo="${CONFIG_GEOS[$site_index]}"
        domain="${CONFIG_DOMAINS[$site_index]}"
        api_base="${CONFIG_API_BASES[$site_index]}"
        pubdir="${json_pubdir:-${CONFIG_PUBDIRS[$site_index]}}"
        upload_key="${topic_id}|${domain}|${lang}|${geo}|${git_name}|${pubdir}"

        if [[ $use_orig_ctx -eq 1 ]]; then ctx_id="$orig_ctx_id"; else ctx_id="$(new_ctx_id)"; fi

        echo "Uploading $topic_id ($topic_url) keyword=$keyword site=$git_name published=${SITE_COUNTS[$site_index]} pubdir=$pubdir"
        if upload_topic "$domain" "$lang" "$geo" "$git_name" "$pubdir" "$keyword" "$ctx_id" "$topic_json" "$api_base"; then
            mark_uploaded "$upload_key"
            SITE_COUNTS[$site_index]=$((SITE_COUNTS[$site_index] + 1))
            UPLOAD_COUNT=$((UPLOAD_COUNT + 1))
            need=$((need - 1))
            use_orig_ctx=0
            echo "Uploaded $upload_key"
        else
            mark_failed "$upload_key"
            FAIL_COUNT=$((FAIL_COUNT + 1))
            echo "FAILED $upload_key (trying next site)" >&2
        fi
    done
done < "$PROCESS_FILE"

echo "Site published counts:"
for ((site_index = 0; site_index < ${#CONFIG_GITS[@]}; site_index++)); do
    echo "  ${CONFIG_GITS[$site_index]} (${CONFIG_DOMAINS[$site_index]}): ${SITE_COUNTS[$site_index]}"
done

echo "Done: uploaded=$UPLOAD_COUNT failed=$FAIL_COUNT (uploaded_file=$UPLOADED_FILE failed_file=$FAILED_FILE)"

if [[ $FAIL_COUNT -gt 0 ]]; then
    exit 1
fi
