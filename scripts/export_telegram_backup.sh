#!/usr/bin/env bash
set -euo pipefail
umask 077

stage='Configuration'
work_dir=''
container=''

telegram_api() {
    local method="$1"
    shift
    printf 'url = "https://api.telegram.org/bot%s/%s"\n' "$TELEGRAM_BOT_TOKEN_BACKUP" "$method" |
        curl --config - --silent --show-error --fail --connect-timeout 10 --max-time 120 "$@"
}

cleanup() {
    local status=$?
    trap - EXIT
    if [[ -n "$container" ]]; then
        docker rm -f -v "$container" >/dev/null 2>&1 || true
    fi
    if [[ -n "$work_dir" && -d "$work_dir" ]]; then
        rm -rf -- "$work_dir"
    fi
    if (( status != 0 )); then
        echo "Offline export failed at $stage."
        if [[ "${TELEGRAM_BOT_TOKEN_BACKUP:-}" =~ ^[0-9]+:[A-Za-z0-9_-]+$ && "${TELEGRAM_CHAT_ID:-}" =~ ^-100[0-9]+$ ]]; then
            telegram_api sendMessage --data-urlencode "chat_id=$TELEGRAM_CHAT_ID" \
                --data-urlencode "text=❌ Offline backup export failed at $stage. Check GitHub Actions. No Neon connection was used." >/dev/null 2>&1 || true
        fi
    fi
    exit "$status"
}
trap cleanup EXIT

[[ "${EXPORT_FORMAT:-}" == sql || "${EXPORT_FORMAT:-}" == csv ]]
[[ "${SOURCE_FILE_ID:-}" =~ ^[A-Za-z0-9_-]+$ ]]
[[ "${SOURCE_FILENAME:-}" =~ ^dap_[A-Za-z0-9_-]+\.dump\.enc$ ]]
[[ "${SOURCE_SHA256:-}" =~ ^[a-fA-F0-9]{64}$ ]]
[[ "${SOURCE_SIZE:-}" =~ ^[1-9][0-9]{0,7}$ && "$SOURCE_SIZE" -le 20000000 ]]
[[ "${TELEGRAM_BOT_TOKEN_BACKUP:-}" =~ ^[0-9]+:[A-Za-z0-9_-]+$ ]]
[[ "${TELEGRAM_CHAT_ID:-}" =~ ^-100[0-9]+$ ]]
[[ "${BACKUP_ENCRYPTION_KEY:-}" =~ ^[a-fA-F0-9]{64}$ ]]

work_dir="$(mktemp -d)"
encrypted="$work_dir/source.dump.enc"
archive="$work_dir/source.dump"
base_name="${SOURCE_FILENAME%.dump.enc}"

stage='Download existing backup'
echo 'Retrieving encrypted file from Telegram.'
file_response="$(telegram_api getFile --data-urlencode "file_id=$SOURCE_FILE_ID")"
file_path="$(jq -er '.result.file_path | select(type == "string")' <<< "$file_response")"
jq -e --argjson size "$SOURCE_SIZE" '.ok == true and (.result.file_size == null or .result.file_size == $size)' <<< "$file_response" >/dev/null
[[ "$file_path" =~ ^[A-Za-z0-9_-]+/[A-Za-z0-9_.-]+$ ]]
printf 'url = "https://api.telegram.org/file/bot%s/%s"\n' "$TELEGRAM_BOT_TOKEN_BACKUP" "$file_path" |
    curl --config - --silent --show-error --fail --connect-timeout 10 --max-time 120 \
        --max-filesize 20000000 --output "$encrypted"

stage='SHA-256 verification'
[[ "$(wc -c < "$encrypted" | tr -d '[:space:]')" == "$SOURCE_SIZE" ]]
actual_sha="$(sha256sum "$encrypted" | awk '{print $1}')"
[[ "$actual_sha" == "${SOURCE_SHA256,,}" ]]
echo 'Source archive SHA-256 PASSED.'

stage='Decrypt archive'
openssl enc -d -aes-256-cbc -pbkdf2 -iter 600000 -md sha256 \
    -in "$encrypted" -out "$archive" -pass env:BACKUP_ENCRYPTION_KEY 2>"$work_dir/openssl.log"

stage='Prepare isolated PostgreSQL tools'
docker pull postgres:18 >/dev/null
docker run --rm --network none -i --entrypoint pg_restore postgres:18 --list \
    < "$archive" > "$work_dir/archive-toc.txt" 2>"$work_dir/restore.log"

if [[ "$EXPORT_FORMAT" == sql ]]; then
    stage='Convert archive to SQL'
    docker run --rm --network none -i --entrypoint pg_restore postgres:18 --no-owner --no-privileges --file=- \
        < "$archive" > "$work_dir/export.sql" 2>"$work_dir/restore.log"
    [[ -s "$work_dir/export.sql" ]]
    converted="$work_dir/$base_name.sql.gz"
    gzip -c "$work_dir/export.sql" > "$converted"
else
    stage='Restore to temporary PostgreSQL'
    container="dap-offline-export-${GITHUB_RUN_ID:-$$}-${GITHUB_RUN_ATTEMPT:-1}"
    # No published ports, host mounts, network access, or Neon credentials.
    docker run -d --network none --name "$container" -e POSTGRES_HOST_AUTH_METHOD=trust postgres:18 >/dev/null
    ready=false
    for (( attempt=0; attempt<60; attempt++ )); do
        if docker exec "$container" pg_isready -h 127.0.0.1 -U postgres >/dev/null 2>&1; then
            ready=true
            break
        fi
        sleep 1
    done
    [[ "$ready" == true ]]
    docker exec "$container" createdb -U postgres dap_export 2>"$work_dir/restore.log"
    docker exec -i "$container" pg_restore -U postgres --dbname=dap_export --no-owner --no-privileges --exit-on-error \
        < "$archive" > /dev/null 2>"$work_dir/restore.log"

    stage='Export public tables to CSV'
    mkdir "$work_dir/csv"
    docker exec "$container" psql -X -qAt -U postgres -d dap_export -v ON_ERROR_STOP=1 -c \
        "SELECT coalesce(json_agg(json_build_object('table', tablename, 'query', format('COPY (SELECT * FROM %I.%I) TO STDOUT WITH (FORMAT CSV, HEADER TRUE)', schemaname, tablename)) ORDER BY tablename), '[]'::json) FROM pg_tables WHERE schemaname = 'public';" \
        > "$work_dir/tables.json" 2>"$work_dir/restore.log"
    jq -e 'type == "array" and length > 0' "$work_dir/tables.json" >/dev/null
    jq -c '.[]' "$work_dir/tables.json" > "$work_dir/tables.jsonl"
    index=0
    while IFS= read -r row; do
        table="$(jq -er '.table' <<< "$row")"
        query="$(jq -er '.query' <<< "$row")"
        index=$((index+1))
        safe_table="$(printf '%s' "$table" | LC_ALL=C tr -c 'A-Za-z0-9_-' '_')"
        csv_name="$(printf '%03d_%s.csv' "$index" "$safe_table")"
        docker exec "$container" psql -X -q -U postgres -d dap_export -v ON_ERROR_STOP=1 -c "$query" \
            > "$work_dir/csv/$csv_name" 2>"$work_dir/restore.log"
        jq -nc --arg table "$table" --arg filename "$csv_name" '{table:$table, filename:$filename}' >> "$work_dir/csv/manifest.jsonl"
    done < "$work_dir/tables.jsonl"
    jq -s '.' "$work_dir/csv/manifest.jsonl" > "$work_dir/csv/manifest.json"
    rm -- "$work_dir/csv/manifest.jsonl"
    converted="$work_dir/$base_name.csv.zip"
    (cd "$work_dir/csv" && zip -q "$converted" ./*.csv manifest.json)
    docker rm -f -v "$container" >/dev/null
    container=''
fi

stage='Encrypt export'
output="$converted.enc"
openssl enc -aes-256-cbc -salt -pbkdf2 -iter 600000 -md sha256 \
    -in "$converted" -out "$output" -pass env:BACKUP_ENCRYPTION_KEY 2>"$work_dir/openssl.log"
converted_sha="$(sha256sum "$converted" | awk '{print $1}')"
verified_sha="$(openssl enc -d -aes-256-cbc -pbkdf2 -iter 600000 -md sha256 -in "$output" -pass env:BACKUP_ENCRYPTION_KEY 2>"$work_dir/openssl.log" | sha256sum | awk '{print $1}')"
[[ "$converted_sha" == "$verified_sha" ]]
output_size="$(wc -c < "$output" | tr -d '[:space:]')"
stage='Telegram export size limit'
(( output_size > 0 && output_size < 49000000 ))
output_sha="$(sha256sum "$output" | awk '{print $1}')"

stage='Deliver encrypted export'
caption="✅ DAP OFFLINE ${EXPORT_FORMAT^^} EXPORT"$'\n'"Source: $SOURCE_FILENAME"$'\n'"Source SHA-256: $actual_sha"$'\n'"Export SHA-256: $output_sha"$'\n'"Encryption: AES-256-CBC / PBKDF2 (600000 iterations)"$'\n'"No Neon database connection used."
delivery="$(telegram_api sendDocument --form-string "chat_id=$TELEGRAM_CHAT_ID" --form "document=@$output" --form-string "caption=$caption")"
jq -e --arg chat "$TELEGRAM_CHAT_ID" --arg name "${output##*/}" --argjson size "$output_size" \
    '.ok == true and (.result.chat.id | tostring) == $chat and .result.document.file_name == $name and .result.document.file_size == $size' \
    <<< "$delivery" >/dev/null
echo 'Offline export delivered successfully.'
