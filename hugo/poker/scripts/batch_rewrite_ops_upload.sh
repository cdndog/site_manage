#!/usr/bin/env bash
set -euo pipefail

# 所有入参均通过命令行选项传入，不读取环境变量，避免环境变量污染程序
API_BASE="https://wpk.cpanice.com/v2"
API_BASE_OVERRIDE=""
API_TOKEN=""
API_TIMEOUT="120"

CONFIG_FILE="crawler_publish_config.txt"
UPLOADED_FILE="rewrite_uploaded.list"
FAILED_FILE="rewrite_failed.list"

TOPIC_FILE=""
PROCESS_MODE="today"
MAX_SITES_PER_TOPIC="3"
# 同一域名同一天最多发布的文章数
MAX_ARTICLES_PER_SITE_PER_DAY="3"

PROCESS_FILE_TMP=""
STATE_PAIRS_TMP=""
SITE_COUNTS_TMP=""
ARTICLE_COUNTS_TMP=""
DAILY_SITE_COUNTS_TMP=""
UPLOADED_KEYS_TMP=""
LOCK_DIR=""

cleanup() {
    if [[ -n "$PROCESS_FILE_TMP" ]]; then rm -f "$PROCESS_FILE_TMP"; fi
    if [[ -n "$STATE_PAIRS_TMP" ]]; then rm -f "$STATE_PAIRS_TMP"; fi
    if [[ -n "$SITE_COUNTS_TMP" ]]; then rm -f "$SITE_COUNTS_TMP"; fi
    if [[ -n "$ARTICLE_COUNTS_TMP" ]]; then rm -f "$ARTICLE_COUNTS_TMP"; fi
    if [[ -n "$DAILY_SITE_COUNTS_TMP" ]]; then rm -f "$DAILY_SITE_COUNTS_TMP"; fi
    if [[ -n "$UPLOADED_KEYS_TMP" ]]; then rm -f "$UPLOADED_KEYS_TMP"; fi
    if [[ -n "$LOCK_DIR" ]]; then rm -rf "$LOCK_DIR"; fi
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
Uploaded records are keyed by
<ctx_id>|<domain>|<lang>|<geo>|<git_name>|<pubdir>|<date>, so the same article
(ctx_id) is uploaded once per distinct site config.
The last column records the upload date (UTC, YYYY-MM-DD).
Local records keep the article's original ctx_id, while each upload sends a
freshly generated post_uuid so the backend database does not deduplicate
different site uploads into one row.
Each article is uploaded to at most 3 different sites. Each site publishes at
most 3 articles per day. Sites already holding the fewest published articles
are selected first (counts come from the uploaded record file), keeping
publication counts balanced across sites.
Remove a line from the uploaded file to retry it.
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

# 防止定时任务重叠/并发运行：多个进程同时读取旧的 uploaded 记录，会各自
# 认为文章还未达到 3 个站点上限，从而把同一 ctx_id 上传到远超 3 个站点。
LOCK_FILE="${UPLOADED_FILE}.lock"
if command -v flock >/dev/null 2>&1; then
    exec 9>"$LOCK_FILE"
    if ! flock -n 9; then
        echo "SKIP another upload process is already running (lock: $LOCK_FILE)" >&2
        exit 0
    fi
else
    LOCK_DIR="${LOCK_FILE}.d"
    if ! mkdir "$LOCK_DIR" 2>/dev/null; then
        old_pid="$(cat "$LOCK_DIR/pid" 2>/dev/null || true)"
        if [[ -n "$old_pid" ]] && ! kill -0 "$old_pid" 2>/dev/null; then
            rm -rf "$LOCK_DIR"
        fi
        if ! mkdir "$LOCK_DIR" 2>/dev/null; then
            echo "SKIP another upload process is already running (lock: $LOCK_DIR)" >&2
            exit 0
        fi
    fi
    printf '%s\n' "$$" > "$LOCK_DIR/pid" 2>/dev/null || true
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
CONFIG_SITE_KEYS=()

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
    CONFIG_SITE_KEYS+=("${git_name:-$domain}")
done < "$CONFIG_FILE"

SITE_COUNT_TOTAL=${#CONFIG_GITS[@]}
if [[ "$SITE_COUNT_TOTAL" -eq 0 ]]; then
    echo "ERROR: no valid site config in: $CONFIG_FILE" >&2
    exit 2
fi

# 已发布数据统计（直接从本地 uploaded 文件计算）：
#   1) 第一列 ctx_id 出现的行数 = 该文章已发布次数（达到上限 3 后不再发布）
#   2) 第五列域名出现的行数 = 该域名/站点已发布文章数量（用于选择最少的域名）
# 兼容旧记录第五列为空时回退到第二列 domain。
STATE_PAIRS_TMP="$(mktemp)"
SITE_COUNTS_TMP="$(mktemp)"
ARTICLE_COUNTS_TMP="$(mktemp)"
DAILY_SITE_COUNTS_TMP="$(mktemp)"
UPLOADED_KEYS_TMP="$(mktemp)"

refresh_uploaded_stats() {
    : > "$STATE_PAIRS_TMP"
    : > "$SITE_COUNTS_TMP"
    : > "$ARTICLE_COUNTS_TMP"
    : > "$DAILY_SITE_COUNTS_TMP"
    : > "$UPLOADED_KEYS_TMP"

    awk -F'|' \
        -v pairs_file="$STATE_PAIRS_TMP" \
        -v site_file="$SITE_COUNTS_TMP" \
        -v article_file="$ARTICLE_COUNTS_TMP" \
        -v daily_file="$DAILY_SITE_COUNTS_TMP" \
        -v keys_file="$UPLOADED_KEYS_TMP" \
        -v today="$TODAY" '
        /^[[:space:]]*$/ || /^[[:space:]]*#/ { next }
        {
            article = $1
            gsub(/^[[:space:]]+|[[:space:]]+$/, "", article)

            site = $5
            gsub(/^[[:space:]]+|[[:space:]]+$/, "", site)
            if (site == "") {
                site = $2
                gsub(/^[[:space:]]+|[[:space:]]+$/, "", site)
            }

            if (article == "" || site == "") next

            # 按行计数（重复上传同一站点也会计入已发布次数）
            article_count[article]++
            site_count[site]++

            # 去重 key 不包含最后一列日期，兼容旧版没有日期的记录
            print article "|" $2 "|" $3 "|" $4 "|" $5 "|" $6 > keys_file

            pair = article "|" site
            if (!(pair in seen_pair)) {
                seen_pair[pair] = 1
                print pair > pairs_file
            }

            # 同一域名 + 同一日期，按不同 ctx_id 统计已发布文章数
            date = $7
            gsub(/^[[:space:]]+|[[:space:]]+$/, "", date)
            if (date != "" && substr(date, 1, 10) == today) {
                daily_key = site "\t" article
                if (!(daily_key in seen_daily)) {
                    seen_daily[daily_key] = 1
                    daily_count[site]++
                }
            }
        }
        END {
            for (a in article_count) print a "\t" article_count[a] > article_file
            for (s in site_count) print s "\t" site_count[s] > site_file
            for (s in daily_count) print s "\t" today "\t" daily_count[s] > daily_file
        }
    ' "$UPLOADED_FILE"
}

lookup_count() {
    local file="$1" key="$2" count
    count="$(awk -F'\t' -v k="$key" '
        $1 == k { print $2; found = 1; exit }
        END { if (!found) print 0 }
    ' "$file")"
    printf '%s' "${count:-0}"
}

article_site_count() {
    lookup_count "$ARTICLE_COUNTS_TMP" "$1"
}

lookup_daily_count() {
    local key="$1" count
    count="$(awk -F'\t' -v k="$key" -v d="$TODAY" '
        $1 == k && $2 == d { print $3; found = 1; exit }
        END { if (!found) print 0 }
    ' "$DAILY_SITE_COUNTS_TMP")"
    printf '%s' "${count:-0}"
}

SITE_COUNT=()
DAILY_SITE_COUNT=()
reload_site_counts() {
    local i
    for ((i = 0; i < SITE_COUNT_TOTAL; i++)); do
        SITE_COUNT[$i]="$(lookup_count "$SITE_COUNTS_TMP" "${CONFIG_SITE_KEYS[$i]}")"
        DAILY_SITE_COUNT[$i]="$(lookup_daily_count "${CONFIG_SITE_KEYS[$i]}")"
    done
}

article_on_site() {
    local article="$1" site_key="$2"
    grep -Fqx -- "${article}|${site_key}" "$STATE_PAIRS_TMP" >/dev/null 2>&1
}

refresh_uploaded_stats
reload_site_counts

is_uploaded() {
    grep -Fqx -- "$1" "$UPLOADED_KEYS_TMP" >/dev/null 2>&1
}

mark_uploaded() {
    printf '%s|%s\n' "$1" "$TODAY" >> "$UPLOADED_FILE"
}

mark_failed() {
    if ! grep -Fqx -- "$1" "$FAILED_FILE" >/dev/null 2>&1; then
        printf '%s\n' "$1" >> "$FAILED_FILE"
    fi
}

# 每次上传都生成新的 post_uuid，避免后端数据库按同一 ctx_id 只插入一条记录。
# 本地 uploaded/失败记录仍使用文章原始 ctx_id，用于统计与去重。
generate_upload_ctx_id() {
    local ts ms nanos rand_digit rand_tail
    ts=$(date +%s)
    nanos=$(date +%N 2>/dev/null || true)
    if [[ "$nanos" =~ ^[0-9]+$ ]]; then
        ms=$((10#$nanos / 1000))
    else
        ms=$(( (RANDOM * 32768 + RANDOM) % 1000000 ))
    fi
    rand_digit=$((RANDOM % 10))
    rand_tail=$(( (RANDOM * 32768 + RANDOM) % 100000000 ))
    printf '%s%08x%05x%d%08d' "$ts" "$ts" "$ms" "$rand_digit" "$rand_tail"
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
LIMIT_SKIP_COUNT=0

for ((site_index = 0; site_index < SITE_COUNT_TOTAL; site_index++)); do
    echo "Site[$site_index]: domain=${CONFIG_DOMAINS[$site_index]:-'-'} git_name=${CONFIG_GITS[$site_index]} lang=${CONFIG_LANGS[$site_index]:-'-'} geo=${CONFIG_GEOS[$site_index]:-'-'} pubdir(config)=${CONFIG_PUBDIRS[$site_index]} api_base=${CONFIG_API_BASES[$site_index]} published_count=${SITE_COUNT[$site_index]} daily_published_count=${DAILY_SITE_COUNT[$site_index]}"
done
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

    # 本地记录/统计/去重统一使用文章原始 ctx_id（缺失时退回 topic_id）；
    # 实际上传的 post_uuid 会在每次上传前重新生成
    article_id="${orig_ctx_id:-$topic_id}"
    if [[ -z "$article_id" ]]; then
        echo "SKIP missing article id: $topic_id" >&2
        continue
    fi

    # 从本地数据文件重新统计：第一列 ctx_id 发布次数、第五列域名发布数量
    refresh_uploaded_stats
    reload_site_counts
    published_sites="$(article_site_count "$article_id")"
    if (( published_sites >= MAX_SITES_PER_TOPIC )); then
        echo "SKIP article limit reached ($published_sites/$MAX_SITES_PER_TOPIC sites): $article_id"
        LIMIT_SKIP_COUNT=$((LIMIT_SKIP_COUNT + 1))
        continue
    fi

    remaining_slots=$((MAX_SITES_PER_TOPIC - published_sites))
    echo "Article $article_id: published_sites=$published_sites remaining_slots=$remaining_slots"

    # 最多尝试 remaining_slots 个站点；每次选择当前已发布文章数量最少的可用域名
    # （数量相同时按配置文件顺序；每次发布成功后重新统计并更新各域计数）
    attempted_sites=" "
    for ((attempt = 0; attempt < remaining_slots; attempt++)); do
        # 每次上传前重新读取 uploaded 记录，防止外部并发写入后突破上限
        refresh_uploaded_stats
        reload_site_counts
        current_site_total="$(article_site_count "$article_id")"
        if (( current_site_total >= MAX_SITES_PER_TOPIC )); then
            echo "STOP article limit reached during processing ($current_site_total/$MAX_SITES_PER_TOPIC sites): $article_id"
            break
        fi

        best_index=""
        best_count=0

        for ((site_index = 0; site_index < SITE_COUNT_TOTAL; site_index++)); do
            case "$attempted_sites" in
                *" $site_index "*) continue ;;
            esac

            git_name="${CONFIG_GITS[$site_index]}"
            site_key="${CONFIG_SITE_KEYS[$site_index]}"
            if article_on_site "$article_id" "$site_key"; then
                continue
            fi

            domain="${CONFIG_DOMAINS[$site_index]}"
            lang="${CONFIG_LANGS[$site_index]}"
            geo="${CONFIG_GEOS[$site_index]}"
            pubdir="${json_pubdir:-${CONFIG_PUBDIRS[$site_index]}}"
            upload_key="${article_id}|${domain}|${lang}|${geo}|${git_name}|${pubdir}"
            if is_uploaded "$upload_key"; then
                continue
            fi

            # 同一域名同一天最多发布 3 篇文章
            if (( ${DAILY_SITE_COUNT[$site_index]} >= MAX_ARTICLES_PER_SITE_PER_DAY )); then
                continue
            fi

            count="${SITE_COUNT[$site_index]}"
            if [[ -z "$best_index" ]] || (( count < best_count )); then
                best_index="$site_index"
                best_count="$count"
            fi
        done

        if [[ -z "$best_index" ]]; then
            echo "No available site left for article $article_id" >&2
            break
        fi

        site_index="$best_index"
        attempted_sites="${attempted_sites}${site_index} "
        git_name="${CONFIG_GITS[$site_index]}"
        site_key="${CONFIG_SITE_KEYS[$site_index]}"
        lang="${CONFIG_LANGS[$site_index]}"
        geo="${CONFIG_GEOS[$site_index]}"
        domain="${CONFIG_DOMAINS[$site_index]}"
        pubdir="${json_pubdir:-${CONFIG_PUBDIRS[$site_index]}}"
        api_base="${CONFIG_API_BASES[$site_index]}"

        # 去重 key 覆盖所有会写入服务端的站点字段：
        # 完全相同的配置项只上传一次，不同 lang/geo/domain 的配置项互不影响
        upload_key="${article_id}|${domain}|${lang}|${geo}|${git_name}|${pubdir}"

        upload_ctx_id="$(generate_upload_ctx_id)"
        echo "Uploading $article_id ($topic_url) keyword=$keyword site=$git_name pubdir=$pubdir post_uuid=$upload_ctx_id published_count=$best_count"
        if upload_topic "$domain" "$lang" "$geo" "$git_name" "$pubdir" "$keyword" "$upload_ctx_id" "$topic_json" "$api_base"; then
            mark_uploaded "$upload_key"
            # 每次发布写回本地数据文件后，立即重新统计各域已发布文章数量
            refresh_uploaded_stats
            reload_site_counts
            UPLOAD_COUNT=$((UPLOAD_COUNT + 1))
            echo "Uploaded $upload_key (site published_count=$best_count -> ${SITE_COUNT[$site_index]}, daily_published_count=${DAILY_SITE_COUNT[$site_index]})"
        else
            mark_failed "$upload_key"
            FAIL_COUNT=$((FAIL_COUNT + 1))
            echo "FAILED $upload_key (trying next site)" >&2
        fi
    done
done < "$PROCESS_FILE"

refresh_uploaded_stats
reload_site_counts

echo "Site published counts:"
for ((site_index = 0; site_index < SITE_COUNT_TOTAL; site_index++)); do
    echo "  ${CONFIG_GITS[$site_index]} (${CONFIG_DOMAINS[$site_index]}): ${SITE_COUNT[$site_index]} (today ${TODAY}: ${DAILY_SITE_COUNT[$site_index]})"
done

echo "Done: uploaded=$UPLOAD_COUNT failed=$FAIL_COUNT limit_skipped=$LIMIT_SKIP_COUNT (uploaded_file=$UPLOADED_FILE failed_file=$FAILED_FILE)"

if [[ $FAIL_COUNT -gt 0 ]]; then
    exit 1
fi
