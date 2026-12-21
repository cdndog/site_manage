#!/usr/bin/env bash
#
# Generate crawler_publish_config.txt from the wpk site API.
#
# Merge behavior:
#   - If the output file already exists, it is kept unchanged (including
#     comments and commented-out entries such as "#domain|...").
#   - Only domains that are not present yet are appended.
#   - Running the script again is idempotent: nothing is duplicated.
#
# Output layout (matches batch_rewrite_ops_upload.sh / publish_all_post_via_alllist.sh):
#   git_name|sitedir|lang|geo|domain|pubdir|api_base
#
# Example:
#   ./generate_crawler_publish_config.sh
#   THEME_TYPE=okx SITEDIR_PREFIX=/root/hugo PUBDIR=news API_BASE=https://wpk.cpanice.com/v2 ./generate_crawler_publish_config.sh
#   ./generate_crawler_publish_config.sh -u "https://example/api.php" -o /tmp/config.txt

set -euo pipefail

SCRIPT_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"

URL="${URL:-https://wptg.wptdata.com/v2/api/sitequery.php?t=betman}"
OUTPUT="${OUTPUT:-$SCRIPT_DIR/crawler_publish_config.txt}"
THEME_TYPE="${THEME_TYPE:-game}"
SITEDIR_PREFIX="${SITEDIR_PREFIX:-/Users/apache/hugo}"
GEO="${GEO:-}"
PUBDIR="${PUBDIR:-news}"
API_BASE="${API_BASE:-https://wptg.wptdata.com/v2}"

usage() {
    cat <<'USAGE'
usage: generate_crawler_publish_config.sh [-u URL] [-o FILE] [-t THEME_TYPE]
                                          [-d SITEDIR_PREFIX] [-g GEO] [-p PUBDIR]
                                          [-b API_BASE]

  -u URL            site query JSON URL
  -o FILE           output config file (default: crawler_publish_config.txt)
  -t THEME_TYPE     filter by theme_type (default: okx)
  -d SITEDIR_PREFIX local sitedir prefix (default: /Users/apache/hugo)
                    use /root/hugo to mirror the API sitedir
  -g GEO            geo column (default: empty)
  -p PUBDIR         pubdir column (default: news)
  -b API_BASE       api_base column (default: https://wpk.cpanice.com/v2)
  -h                show this help

Environment variables URL / OUTPUT / THEME_TYPE / SITEDIR_PREFIX / GEO /
PUBDIR / API_BASE are also honored; command line options take precedence.
USAGE
}

while getopts ":u:o:t:d:g:p:b:h" opt; do
    case "$opt" in
        u) URL="$OPTARG" ;;
        o) OUTPUT="$OPTARG" ;;
        t) THEME_TYPE="$OPTARG" ;;
        d) SITEDIR_PREFIX="$OPTARG" ;;
        g) GEO="$OPTARG" ;;
        p) PUBDIR="$OPTARG" ;;
        b) API_BASE="$OPTARG" ;;
        h) usage; exit 0 ;;
        \?) echo "ERROR: unknown option: -$OPTARG" >&2; usage >&2; exit 2 ;;
        :) echo "ERROR: option -$OPTARG requires an argument" >&2; usage >&2; exit 2 ;;
    esac
done

command -v curl >/dev/null 2>&1 || { echo "ERROR: curl is required" >&2; exit 2; }
command -v jq   >/dev/null 2>&1 || { echo "ERROR: jq is required" >&2; exit 2; }

tmp_json="$(mktemp "${TMPDIR:-/tmp}/sitequery.XXXXXX.json")"
tmp_rows="$(mktemp "${TMPDIR:-/tmp}/publish_rows.XXXXXX")"
tmp_keys="$(mktemp "${TMPDIR:-/tmp}/publish_keys.XXXXXX")"
tmp_append="$(mktemp "${TMPDIR:-/tmp}/publish_append.XXXXXX")"
tmp_count="$(mktemp "${TMPDIR:-/tmp}/publish_count.XXXXXX")"
tmp_out="$(mktemp "${TMPDIR:-/tmp}/publish_config.XXXXXX")"
cleanup() { rm -f "$tmp_json" "$tmp_rows" "$tmp_keys" "$tmp_append" "$tmp_count" "$tmp_out"; }
trap cleanup EXIT

echo "fetching: $URL" >&2
curl -fsSL --max-time 60 "$URL" -o "$tmp_json"

if ! jq -e 'type == "array"' "$tmp_json" >/dev/null 2>&1; then
    echo "ERROR: response is not a JSON array" >&2
    exit 1
fi

# Strip a trailing slash so we never emit "prefix//domain".
SITEDIR_PREFIX="${SITEDIR_PREFIX%/}"

count="$(jq --arg tt "$THEME_TYPE" '[.[] | select(.theme_type == $tt)] | length' "$tmp_json")"
if [[ "$count" -eq 0 ]]; then
    echo "ERROR: no entries with theme_type == '$THEME_TYPE'" >&2
    exit 1
fi

# Build candidate rows from the API.
jq -r \
    --arg tt "$THEME_TYPE" \
    --arg prefix "$SITEDIR_PREFIX" \
    --arg geo "$GEO" \
    --arg pubdir "$PUBDIR" \
    --arg api_base "$API_BASE" \
    '.[]
     | select(.theme_type == $tt)
     | [
         (.git_name // .domain),
         ($prefix + "/" + (.domain // .git_name)),
         (.languages // "zh"),
         $geo,
         (.domain // .git_name),
         $pubdir,
         $api_base
       ]
     | join("|")' "$tmp_json" > "$tmp_rows"

# Collect domains already present in the output. A leading "#" is ignored so
# disabled entries (for example "#usokxa.com|...") also count as existing and
# stay untouched instead of being re-added.
if [[ -f "$OUTPUT" ]]; then
    awk -F'|' '
        /^[[:space:]]*$/ { next }
        {
            key = $1
            sub(/^[[:space:]]*#+[[:space:]]*/, "", key)
            gsub(/^[[:space:]]+|[[:space:]]+$/, "", key)
            if (key != "") print tolower(key)
        }
    ' "$OUTPUT" > "$tmp_keys"
else
    : > "$tmp_keys"
fi

# Append only rows whose domain key is not already present.
if [[ -s "$tmp_keys" ]]; then
    awk -F'|' '
        FNR == NR { seen[$0] = 1; next }
        {
            key = $1
            gsub(/^[[:space:]]+|[[:space:]]+$/, "", key)
            key = tolower(key)
            if (key == "" || (key in seen)) next
            seen[key] = 1
            print
            added++
        }
        END { print added + 0 > "/dev/stderr" }
    ' "$tmp_keys" "$tmp_rows" > "$tmp_append" 2> "$tmp_count"
else
    cat "$tmp_rows" > "$tmp_append"
    wc -l < "$tmp_rows" | tr -d ' ' > "$tmp_count"
fi

added="$(cat "$tmp_count")"

existed=0
[[ -s "$OUTPUT" ]] && existed=1

# Nothing new: leave the existing file completely untouched (content and mtime).
if (( existed && added == 0 )); then
    echo "unchanged: $OUTPUT (matched=$count, all entries already present)" >&2
    exit 0
fi

{
    if (( existed )); then
        # Keep the existing file byte-for-byte, only guarantee a final newline
        # before appending so a missing trailing newline cannot merge two rows.
        cat "$OUTPUT"
        if [[ -n "$(tail -c 1 "$OUTPUT")" ]]; then
            printf '\n'
        fi
    else
        printf '# generated from %s\n' "$URL"
        printf '# filter: theme_type=%s, entries=%s, generated=%s\n' \
            "$THEME_TYPE" "$count" "$(date '+%Y-%m-%d %H:%M:%S')"
        printf '# layout: git_name|sitedir|lang|geo|domain|pubdir|api_base\n'
    fi
    cat "$tmp_append"
} > "$tmp_out"

mv -f "$tmp_out" "$OUTPUT"

skipped=$((count - added))
if (( existed )); then
    echo "wrote: $OUTPUT (matched=$count added=$added kept=$skipped)" >&2
else
    echo "wrote: $OUTPUT (matched=$count added=$added)" >&2
fi
