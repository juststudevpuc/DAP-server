#!/usr/bin/env bash

set +x
set -euo pipefail
umask 077
# DAP backup agent v3.9.2

# Execution state
CURRENT_STAGE="Initialization"
FAILURE_REASON="Unexpected execution failure"

WORK_DIR=""
CLEANUP_STATUS="NOT REQUIRED"

TELEGRAM_TARGET_VERIFIED=false

DELIVERY_STATUS="NOT ATTEMPTED"

SCRIPT_STARTED_AT="$(date +%s)"

# ==========================================
# DAP AUTOMATED DATABASE BACKUP AGENT
# Phase 3.3 - Environment Validation
# ==========================================

# Project paths
SCRIPT_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
PROJECT_DIR="$(cd "$SCRIPT_DIR/.." && pwd)"
ENV_FILE="$PROJECT_DIR/.env"

# Logging functions
# ==========================================
# Logging and execution tracking
# ==========================================

log_info() {
    printf '[INFO] %s\n' "$1"
}

log_success() {
    printf '[PASS] %s\n' "$1"
}

log_error() {
    FAILURE_REASON="$1"
    printf '[FAIL] %s\n' "$1" >&2
}

set_stage() {
    CURRENT_STAGE="$1"
    FAILURE_REASON="Unexpected execution failure"
}

# ==========================================
# Centralized temporary cleanup
# ==========================================

cleanup() {
    CLEANUP_STATUS="NOT REQUIRED"

    if [[ -n "${WORK_DIR:-}" && -d "$WORK_DIR" ]]; then

        if rm -rf -- "$WORK_DIR" &&
           [[ ! -e "$WORK_DIR" ]]; then

            CLEANUP_STATUS="COMPLETED"

            log_info "Temporary backup files cleaned up"

        else

            CLEANUP_STATUS="FAILED"

            printf '[WARN] Temporary file cleanup failed\n' >&2

            return 1

        fi
    fi

    return 0
}

# ==========================================
# Telegram failure notification
# ==========================================

send_failure_notification() {

    local exit_code="$1"
    local failure_time
    local failure_duration
    local failure_caption
    local alert_response

    if [[ "${BACKUP_FAILURE_ALERT_ENABLED:-true}" != "true" ]]; then
        log_info "Failure notifications disabled"
        return 0
    fi

    # Validate notification configuration
    if [[ ! "${TELEGRAM_BOT_TOKEN_BACKUP:-}" =~ ^[0-9]+:[a-zA-Z0-9_-]+$ ]] ||
       [[ ! "${TELEGRAM_CHAT_ID:-}" =~ ^-100[0-9]+$ ]]; then

        printf '[WARN] Failure notification credentials unavailable\n' >&2

        return 1

    fi

    if [[ "${TELEGRAM_TARGET_VERIFIED:-false}" != "true" ]]; then
        printf '[WARN] Telegram target not verified; alert skipped\n' >&2
        return 1
    fi

    if [[ -z "${CURL_BIN:-}" ]] ||
       ! command -v "$CURL_BIN" >/dev/null 2>&1 ||
       ! command -v jq >/dev/null 2>&1; then

        printf '[WARN] Failure notification tools unavailable\n' >&2

        return 1

    fi

    failure_time="$(date -u +'%Y-%m-%d %H:%M:%S UTC')"

    failure_duration="$(( $(date +%s) - SCRIPT_STARTED_AT ))"

    failure_caption="$(cat <<EOF
❌ DAP DATABASE BACKUP FAILED

🌐 Environment: ${BACKUP_ENV:-dev}

⚠️ FAILURE INFORMATION
Stage: $CURRENT_STAGE
Reason: $FAILURE_REASON
Exit Code: $exit_code
Execution Duration: $failure_duration seconds

🛡 SECURITY
Temporary Cleanup: $CLEANUP_STATUS
Delivery: $DELIVERY_STATUS

📅 $failure_time

Action Required:
Please review the backup execution logs.

Automated by DAP Backup Agent
EOF
)"

    log_info "Sending Telegram failure notification..."

    if ! alert_response="$(
        printf 'url = "https://api.telegram.org/bot%s/sendMessage"\n' \
            "$TELEGRAM_BOT_TOKEN_BACKUP" |

        MSYS2_ARG_CONV_EXCL="*" \
        "$CURL_BIN" \
            --disable \
            --config - \
            --silent \
            --show-error \
            --fail-with-body \
            --connect-timeout 10 \
            --max-time 30 \
            --data-urlencode "chat_id=$TELEGRAM_CHAT_ID" \
            --data-urlencode "text=$failure_caption" \
            2>/dev/null
    )"; then

        printf '[WARN] Telegram failure notification could not be sent\n' >&2

        return 1

    fi

    if ! jq -e --arg chat_id "$TELEGRAM_CHAT_ID" '.ok == true and (.result.chat.id | tostring) == $chat_id and (.result.message_id | type) == "number"' \
        <<< "$alert_response" >/dev/null 2>&1; then

        printf '[WARN] Telegram rejected the failure notification\n' >&2

        return 1

    fi

    log_success "Telegram failure notification delivered"

    return 0
}

# ==========================================
# Centralized exit handler
# ==========================================

handle_exit() {

    local original_exit_code="$?"

    # Prevent recursive exit handling
    trap - EXIT INT TERM

    # Disable automatic termination during finalization
    set +e

    if ! cleanup; then

        if (( original_exit_code == 0 )); then

            original_exit_code=1
            CURRENT_STAGE="Temporary Cleanup"
            FAILURE_REASON="Unable to remove temporary backup files"

        fi

    fi

    if (( original_exit_code != 0 )); then

        echo ""
        echo "========================================"
        echo " Backup Failure Summary"
        echo "========================================"

        echo "Environment : ${BACKUP_ENV:-dev}"
        echo "Stage       : $CURRENT_STAGE"
        echo "Reason      : $FAILURE_REASON"
        echo "Exit code   : $original_exit_code"
        echo "Cleanup     : $CLEANUP_STATUS"
        echo "Status      : FAILED"
        echo "Delivery    : $DELIVERY_STATUS"

        echo "========================================"

        if ! send_failure_notification "$original_exit_code"; then

            printf '[WARN] Review local execution or GitHub Actions logs\n' >&2

        fi

    else

        log_success "Backup agent execution completed ($DELIVERY_STATUS)"

    fi

    exit "$original_exit_code"
}

# Register centralized exit handler
trap handle_exit EXIT

trap 'FAILURE_REASON="Execution interrupted"; exit 130' INT

trap 'FAILURE_REASON="Execution terminated"; exit 143' TERM

# ==========================================
# Environment Variable Loader
# ==========================================

load_env_variable() {
    local key="$1"
    local value=""

    if [[ -z "${!key:-}" && -f "$ENV_FILE" ]]; then
        value="$(grep -m 1 "^${key}=" "$ENV_FILE" || true)"
        value="${value#*=}"
        value="${value%$'\r'}"

        if [[ "$value" == \"*\" || "$value" == \'*\' ]]; then
            value="${value:1:${#value}-2}"
        fi

        export "$key=$value"
    fi
}

# ==========================================
# Load Failure Handling Configuration
# ==========================================

set_stage "Environment Validation"

load_env_variable "BACKUP_FAILURE_ALERT_ENABLED"
load_env_variable "BACKUP_SIMULATE_FAILURE"
load_env_variable "BACKUP_ENV"
load_env_variable "BACKUP_EXPECTED_DB_HOST"

BACKUP_FAILURE_ALERT_ENABLED="${BACKUP_FAILURE_ALERT_ENABLED:-true}"
BACKUP_SIMULATE_FAILURE="${BACKUP_SIMULATE_FAILURE:-false}"
BACKUP_ENV="${BACKUP_ENV:-dev}"

# Validate boolean configuration
if [[ "$BACKUP_FAILURE_ALERT_ENABLED" != "true" &&
      "$BACKUP_FAILURE_ALERT_ENABLED" != "false" ]]; then
    log_error "Invalid failure notification configuration"
    exit 1
fi

if [[ "$BACKUP_SIMULATE_FAILURE" != "true" &&
      "$BACKUP_SIMULATE_FAILURE" != "false" ]]; then
    log_error "Invalid failure simulation configuration"
    exit 1
fi

# ==========================================
# Required Configuration
# ==========================================

REQUIRED_VARS=(
    "NEON_DATABASE_URL"
    "TELEGRAM_BOT_TOKEN_BACKUP"
    "TELEGRAM_CHAT_ID"
    "BACKUP_ENCRYPTION_KEY"
)


echo "========================================"
echo " DAP Backup Agent"
echo " Phase 3.3 - Environment Validation"
echo "========================================"

# Load and validate environment variables
for key in "${REQUIRED_VARS[@]}"; do
    load_env_variable "$key"

    if [[ -z "${!key:-}" ]]; then
        log_error "$key is missing"
        exit 1
    fi

    log_success "$key is configured"
done

# Select curl for Windows or Linux
case "$(uname -s)" in
    MINGW*|MSYS*|CYGWIN*)
        CURL_BIN="/c/Windows/System32/curl.exe"
        ;;
    *)
        CURL_BIN="curl"
        ;;
esac

# Validate required tools
REQUIRED_TOOLS=(
    "psql"
    "pg_dump"
    "pg_restore"
    "jq"
    "openssl"
    "sha256sum"
    "$CURL_BIN"
)

for tool in "${REQUIRED_TOOLS[@]}"; do
    if ! command -v "$tool" >/dev/null 2>&1; then
        log_error "Required tool not found: $tool"
        exit 1
    fi

    log_success "$tool is available"
done

echo "========================================"
log_success "Environment validation completed"
echo "========================================"


# ==========================================
# Phase 3.4 - Automated Database Backup
# ==========================================

echo ""
echo "========================================"
echo " Phase 3.9 - Early Telegram Preflight"
echo "========================================"

set_stage "Temporary Workspace"

# Backup configuration
BACKUP_ENV="${BACKUP_ENV:-dev}"
BACKUP_TIMESTAMP="$(date -u +'%Y-%m-%d_%H-%M-%S')"
if [[ ! "$BACKUP_ENV" =~ ^[a-zA-Z0-9_-]+$ ]]; then
    BACKUP_ENV="invalid"
    log_error "Invalid backup environment label"
    exit 1
fi

umask 077

# Create a temporary working directory
WORK_DIR="$(mktemp -d)"

BACKUP_NAME="dap_${BACKUP_ENV}_${BACKUP_TIMESTAMP}.dump"
BACKUP_FILE="$WORK_DIR/$BACKUP_NAME"

# Convert file path for native Windows tools
case "$(uname -s)" in
    MINGW*|MSYS*|CYGWIN*)
        PG_BACKUP_FILE="$(cygpath -m "$BACKUP_FILE")"
        ;;
    *)
        PG_BACKUP_FILE="$BACKUP_FILE"
        ;;
esac

# ==========================================
# Phase 3.8 / 3.9 - Early Telegram Preflight
# ==========================================

set_stage "Telegram Configuration"

# Load delivery configuration
load_env_variable "TELEGRAM_EXPECTED_BOT"
load_env_variable "TELEGRAM_EXPECTED_CHANNEL"
load_env_variable "BACKUP_UPLOAD_ENABLED"

TELEGRAM_EXPECTED_BOT="${TELEGRAM_EXPECTED_BOT:-dap_db_backup_bot}"

TELEGRAM_EXPECTED_CHANNEL="${TELEGRAM_EXPECTED_CHANNEL:-DAP DB Backups}"

BACKUP_UPLOAD_ENABLED="${BACKUP_UPLOAD_ENABLED:-false}"

# Validate Telegram configuration
if [[ ! "$TELEGRAM_CHAT_ID" =~ ^-100[0-9]+$ ]]; then
    log_error "Invalid Telegram channel ID format"
    exit 1
fi

if [[ ! "$TELEGRAM_BOT_TOKEN_BACKUP" =~ ^[0-9]+:[a-zA-Z0-9_-]+$ ]]; then
    log_error "Invalid Telegram bot token format"
    exit 1
fi

if [[ "$BACKUP_UPLOAD_ENABLED" != "true" &&
      "$BACKUP_UPLOAD_ENABLED" != "false" ]]; then
    log_error "Invalid BACKUP_UPLOAD_ENABLED value"
    exit 1
fi

log_success "Telegram configuration format verified"

# Telegram API helper
# Supply URL through stdin to avoid placing the bot
# token directly in curl's command-line arguments.

telegram_api() {
    local method="$1"
    shift

    printf 'url = "https://api.telegram.org/bot%s/%s"\n' \
        "$TELEGRAM_BOT_TOKEN_BACKUP" \
        "$method" |

    MSYS2_ARG_CONV_EXCL="*" \
    "$CURL_BIN" \
        --disable \
        --config - \
        --silent \
        --show-error \
        --fail-with-body \
        --connect-timeout 15 \
        --max-time 180 \
        "$@"
}

# ==========================================
# Verify Telegram bot identity
# ==========================================

set_stage "Telegram Authentication"

log_info "Authenticating Telegram bot..."

if ! BOT_RESPONSE="$(
    telegram_api "getMe" \
        2>"$WORK_DIR/telegram_getme.log"
)"; then

    log_error "Telegram bot authentication request failed"
    exit 1
fi

if ! jq -e '.ok == true and .result.is_bot == true' \
    <<< "$BOT_RESPONSE" >/dev/null; then

    log_error "Telegram bot authentication failed"
    exit 1
fi

BOT_ID="$(jq -r '.result.id' <<< "$BOT_RESPONSE")"

BOT_USERNAME="$(
    jq -r '.result.username' <<< "$BOT_RESPONSE"
)"

if [[ "${BOT_USERNAME,,}" != "${TELEGRAM_EXPECTED_BOT,,}" ]]; then
    log_error "Unexpected Telegram bot identity"
    exit 1
fi

log_success "Telegram bot authenticated"
log_info "Bot: @$BOT_USERNAME"

# ==========================================
# Verify target Telegram channel
# ==========================================

set_stage "Telegram Channel Verification"

log_info "Verifying Telegram backup channel..."

if ! CHAT_RESPONSE="$(
    telegram_api "getChat" \
        --data-urlencode "chat_id=$TELEGRAM_CHAT_ID" \
        2>"$WORK_DIR/telegram_getchat.log"
)"; then

    log_error "Unable to retrieve Telegram channel"
    exit 1
fi

if ! jq -e \
    --arg chat_id "$TELEGRAM_CHAT_ID" \
    --arg title "$TELEGRAM_EXPECTED_CHANNEL" \
    '
    .ok == true
    and (.result.id | tostring) == $chat_id
    and .result.type == "channel"
    and .result.title == $title
    and (.result.username // "") == ""
    and ((.result.active_usernames // []) | length) == 0
    ' <<< "$CHAT_RESPONSE" >/dev/null; then

    log_error "Unexpected channel identity or public username detected"
    exit 1
fi

CHAT_TITLE="$(
    jq -r '.result.title' <<< "$CHAT_RESPONSE"
)"

log_success "Telegram channel identity verified"
log_success "No public channel username detected"
log_info "Channel: $CHAT_TITLE"

# ==========================================
# Verify bot administrator permissions
# ==========================================

set_stage "Telegram Permission Verification"

log_info "Checking Telegram bot posting permissions..."

if ! MEMBER_RESPONSE="$(
    telegram_api "getChatMember" \
        --data-urlencode "chat_id=$TELEGRAM_CHAT_ID" \
        --data-urlencode "user_id=$BOT_ID" \
        2>"$WORK_DIR/telegram_member.log"
)"; then

    log_error "Unable to verify bot permissions"
    exit 1
fi

if ! jq -e '
    .ok == true
    and .result.status == "administrator"
    and .result.can_post_messages == true
    ' <<< "$MEMBER_RESPONSE" >/dev/null; then

    log_error "Telegram bot lacks required posting permissions"
    exit 1
fi

log_success "Telegram bot administrator permissions verified"
log_success "Telegram bot can post messages"

TELEGRAM_TARGET_VERIFIED=true
log_success "Telegram failure notification target verified"

# Simulate a failure before connecting to Neon or uploading any document.
if [[ "$BACKUP_SIMULATE_FAILURE" == "true" ]]; then
    set_stage "Simulated Failure Test"
    log_info "Controlled failure simulation enabled"
    log_error "Simulated backup failure for testing"
    exit 99
fi

echo " Phase 3.4 - Database Backup Generation"
set_stage "Database URL Validation"

# Validate connection URL
case "$NEON_DATABASE_URL" in
    postgresql://*|postgres://*)
        log_success "PostgreSQL connection URL format"
        ;;
    *)
        log_error "Invalid PostgreSQL connection URL"
        exit 1
        ;;
esac

# Extract hostname without displaying credentials
DB_AUTHORITY="${NEON_DATABASE_URL#*://}"
DB_AUTHORITY="${DB_AUTHORITY%%/*}"
DB_HOSTNAME="${DB_AUTHORITY##*@}"
DB_HOSTNAME="${DB_HOSTNAME%%:*}"

if [[ -z "$DB_HOSTNAME" || "$DB_HOSTNAME" == *-pooler* ]]; then
    log_error "Invalid or pooled database endpoint"
    exit 1
fi

if [[ "$DB_HOSTNAME" != *.neon.tech ]]; then
    log_error "Database endpoint is not a Neon hostname"
    exit 1
fi
if [[ -n "${BACKUP_EXPECTED_DB_HOST:-}" && "$DB_HOSTNAME" != "$BACKUP_EXPECTED_DB_HOST" ]]; then
    log_error "Database endpoint does not match configured expected host"
    exit 1
fi
log_success "Direct connection format detected"

# Test database connectivity
set_stage "Database Connection"

log_info "Testing Neon database connection..."

if ! DB_VERSION="$(
    MSYS2_ARG_CONV_EXCL="*" \
    PGCONNECT_TIMEOUT=15 \
    psql \
        --dbname="$NEON_DATABASE_URL" \
        -X \
        -w \
        -A \
        -t \
        -v ON_ERROR_STOP=1 \
        -c "SHOW server_version;" \
        2>"$WORK_DIR/psql.log"
)"; then
    # Report a fixed diagnostic so runner logs and Telegram alerts never include
    # raw PostgreSQL errors, which can contain connection details.
    connection_error="$(<"$WORK_DIR/psql.log")"
    case "${connection_error,,}" in
        *'password authentication failed'*|*'no password supplied'*)
            log_error "Neon authentication failed. Check the database role and password in NEON_DATABASE_URL."
            ;;
        *'invalid percent-encoded token'*|*'invalid connection option'*|*'invalid uri query parameter'*)
            log_error "The Neon connection URL has an invalid option or encoding. Copy a fresh direct URL from Neon."
            ;;
        *'ssl'*|*'tls'*|*'channel binding'*|*'certificate'*)
            log_error "Neon TLS or channel binding failed. Check the connection options in the direct Neon URL."
            ;;
        *'ip address is not allowed'*|*'not in the ip allowlist'*)
            log_error "Neon denied this runner's network address. Check the Neon project's network access rules."
            ;;
        *'could not translate host name'*|*'timeout expired'*|*'timed out'*|*'connection refused'*|*'network is unreachable'*)
            log_error "The runner could not reach Neon. Check the endpoint hostname and runner network access."
            ;;
        *'database "'*'" does not exist'*|*'role "'*'" does not exist'*)
            log_error "Neon rejected the database or role. Check that the direct URL uses the intended branch, database, and role."
            ;;
        *)
            log_error "Unable to connect to Neon database. PostgreSQL did not return a recognized connection error."
            ;;
    esac
    exit 1
fi

DB_VERSION="${DB_VERSION//$'\r'/}"

log_success "Neon database connection successful"
log_info "Database version: $DB_VERSION"

set_stage "Database Backup Generation"

log_info "Generating database backup..."
log_info "Backup environment label: $BACKUP_ENV"
log_info "Backup filename: $BACKUP_NAME"

BACKUP_START="$(date +%s)"

if ! MSYS2_ARG_CONV_EXCL="*" \
    PGCONNECT_TIMEOUT=15 \
    pg_dump \
        --dbname="$NEON_DATABASE_URL" \
        --format=custom \
        --compress=6 \
        --no-owner \
        --no-privileges \
        --no-password \
        --file="$PG_BACKUP_FILE" \
        2>"$WORK_DIR/pg_dump.log"; then

    log_error "Database backup generation failed"
    exit 1
fi

BACKUP_END="$(date +%s)"
BACKUP_DURATION="$((BACKUP_END - BACKUP_START))"

# Verify backup file
if [[ ! -s "$BACKUP_FILE" ]]; then
    log_error "Backup file is missing or empty"
    exit 1
fi

BACKUP_SIZE_BYTES="$(wc -c < "$BACKUP_FILE" | tr -d '[:space:]')"

BACKUP_SIZE_KIB="$(awk -v size="$BACKUP_SIZE_BYTES" \
    'BEGIN {printf "%.2f", size / 1024}')"

log_success "Database backup generated successfully"

# Backup summary
echo ""
echo "========================================"
echo " Backup Generation Summary"
echo "========================================"

echo "Environment : $BACKUP_ENV"
echo "PostgreSQL  : $DB_VERSION"
echo "Filename    : $BACKUP_NAME"
echo "Format      : PostgreSQL Custom"
echo "Compression : Level 6"
echo "Size        : $BACKUP_SIZE_BYTES bytes"
echo "Size (KiB)  : $BACKUP_SIZE_KIB KiB"
echo "Duration    : $BACKUP_DURATION seconds"
echo "Timezone    : UTC"
echo "Status      : SUCCESS"

echo "========================================"

log_success "Phase 3.4 completed"

# ==========================================
# Phase 3.5 - Backup Archive Validation
# ==========================================

echo ""
echo "========================================"
echo " Phase 3.5 - Backup Archive Validation"
echo "========================================"

set_stage "Archive Validation"

log_info "Validating PostgreSQL backup archive..."

# Read archive table of contents
if ! ARCHIVE_TOC="$(
    MSYS2_ARG_CONV_EXCL="*" \
    pg_restore --list "$PG_BACKUP_FILE" \
    2>"$WORK_DIR/pg_restore.log"
)"; then
    log_error "Backup archive validation failed"
    exit 1
fi

# Remove Windows carriage returns
ARCHIVE_TOC="${ARCHIVE_TOC//$'\r'/}"

# Validate archive format
if ! grep -Eq '^;[[:space:]]+Format:[[:space:]]+CUSTOM' <<< "$ARCHIVE_TOC"; then
    log_error "Unexpected backup archive format"
    exit 1
fi

log_success "PostgreSQL custom archive format verified"

# Extract archive metadata
TOC_ENTRIES="$(
    awk '/^;[[:space:]]+TOC Entries:/ {print $NF}' \
    <<< "$ARCHIVE_TOC"
)"

TABLE_COUNT="$(
    awk '/^[0-9]+;[[:space:]]+[0-9]+[[:space:]]+[0-9]+[[:space:]]+TABLE[[:space:]]/ &&
         !/TABLE DATA[[:space:]]/ {count++}
         END {print count+0}' \
    <<< "$ARCHIVE_TOC"
)"

TABLE_DATA_COUNT="$(
    awk '/^[0-9]+;[[:space:]]+[0-9]+[[:space:]]+[0-9]+[[:space:]]+TABLE DATA[[:space:]]/ {
         count++}
         END {print count+0}' \
    <<< "$ARCHIVE_TOC"
)"

# Validate expected database structure
if [[ ! "$TOC_ENTRIES" =~ ^[0-9]+$ ]] ||
   [[ "$TOC_ENTRIES" -eq 0 ]]; then
    log_error "Invalid or empty archive table of contents"
    exit 1
fi

if [[ "$TABLE_COUNT" -eq 0 ]]; then
    log_error "No table definitions found in archive"
    exit 1
fi

if [[ "$TABLE_DATA_COUNT" -eq 0 ]]; then
    log_error "No table data entries found in archive"
    exit 1
fi

log_success "Archive table definitions detected"
log_success "Archive table data entries detected"

# Archive validation status
ARCHIVE_STATUS="PASSED"

echo ""
echo "========================================"
echo " Archive Validation Summary"
echo "========================================"

echo "Filename           : $BACKUP_NAME"
echo "Archive format     : CUSTOM"
echo "TOC entries        : $TOC_ENTRIES"
echo "Table definitions  : $TABLE_COUNT"
echo "Table data entries : $TABLE_DATA_COUNT"
echo "Archive readable   : YES"
echo "Validation status  : $ARCHIVE_STATUS"

echo "========================================"

log_success "Phase 3.5 completed"

# ==========================================
# Phase 3.6 - Encryption and Integrity
# ==========================================

echo ""
echo "========================================"
echo " Phase 3.6 - Encryption and Integrity"
echo "========================================"

set_stage "Backup Encryption"

# Encryption configuration
ENCRYPTION_ALGORITHM="AES-256-CBC"
ENCRYPTION_ITERATIONS=600000

# Validate encryption key format
if [[ ! "$BACKUP_ENCRYPTION_KEY" =~ ^[a-fA-F0-9]{64}$ ]]; then
    log_error "Encryption key must contain 64 hexadecimal characters"
    exit 1
fi

log_success "Encryption key format verified"

# Encrypted backup paths
ENCRYPTED_NAME="${BACKUP_NAME}.enc"
ENCRYPTED_FILE="$WORK_DIR/$ENCRYPTED_NAME"

# Original backup checksum
log_info "Generating original backup checksum..."

ORIGINAL_SHA256="$(
    sha256sum "$BACKUP_FILE" | awk '{print $1}'
)"

if [[ ! "$ORIGINAL_SHA256" =~ ^[a-fA-F0-9]{64}$ ]]; then
    log_error "Unable to generate original backup checksum"
    exit 1
fi

log_success "Original backup checksum generated"

# Encrypt backup
log_info "Encrypting database backup..."

ENCRYPTION_START="$(date +%s)"

if ! openssl enc -aes-256-cbc \
    -salt \
    -pbkdf2 \
    -iter "$ENCRYPTION_ITERATIONS" \
    -md sha256 \
    -in "$BACKUP_FILE" \
    -out "$ENCRYPTED_FILE" \
    -pass env:BACKUP_ENCRYPTION_KEY \
    2>"$WORK_DIR/encryption.log"; then

    log_error "Backup encryption failed"
    exit 1
fi

ENCRYPTION_END="$(date +%s)"

ENCRYPTION_DURATION="$((ENCRYPTION_END - ENCRYPTION_START))"

# Verify encrypted file
if [[ ! -s "$ENCRYPTED_FILE" ]]; then
    log_error "Encrypted backup is missing or empty"
    exit 1
fi

log_success "Backup encryption completed"

# Verify decryption by hashing decrypted content
# No additional plaintext backup file is created
set_stage "Decryption Verification"

log_info "Testing encrypted backup recovery..."

if ! DECRYPTED_SHA256="$(
    openssl enc -d -aes-256-cbc \
        -pbkdf2 \
        -iter "$ENCRYPTION_ITERATIONS" \
        -md sha256 \
        -in "$ENCRYPTED_FILE" \
        -pass env:BACKUP_ENCRYPTION_KEY \
        2>"$WORK_DIR/decryption.log" |
    sha256sum |
    awk '{print $1}'
)"; then

    log_error "Encrypted backup decryption test failed"
    exit 1
fi

# Compare original and decrypted content
if [[ "$ORIGINAL_SHA256" != "$DECRYPTED_SHA256" ]]; then
    log_error "Decrypted backup checksum mismatch"
    exit 1
fi

log_success "Decryption test passed"
log_success "Original and decrypted SHA-256 checksums match"

# Generate final encrypted archive checksum
set_stage "Integrity Verification"

log_info "Generating encrypted backup checksum..."

ENCRYPTED_SHA256="$(
    sha256sum "$ENCRYPTED_FILE" | awk '{print $1}'
)"

if [[ ! "$ENCRYPTED_SHA256" =~ ^[a-fA-F0-9]{64}$ ]]; then
    log_error "Encrypted backup checksum generation failed"
    exit 1
fi

log_success "Encrypted backup SHA-256 generated"

# Encrypted archive size
ENCRYPTED_SIZE_BYTES="$(
    wc -c < "$ENCRYPTED_FILE" | tr -d '[:space:]'
)"

ENCRYPTED_SIZE_KIB="$(
    awk -v size="$ENCRYPTED_SIZE_BYTES" \
        'BEGIN {printf "%.2f", size / 1024}'
)"

set_stage "Plaintext Cleanup"

# Remove unencrypted backup after successful verification
rm -f -- "$BACKUP_FILE"

if [[ -e "$BACKUP_FILE" ]]; then
    log_error "Unable to remove unencrypted backup"
    exit 1
fi

log_success "Unencrypted backup removed"

# Security status
ENCRYPTION_STATUS="PASSED"
INTEGRITY_STATUS="PASSED"

# Encryption summary
echo ""
echo "========================================"
echo " Encryption and Integrity Summary"
echo "========================================"

echo "Original filename   : $BACKUP_NAME"
echo "Encrypted filename  : $ENCRYPTED_NAME"
echo "Encryption          : $ENCRYPTION_ALGORITHM"
echo "Key derivation      : PBKDF2"
echo "PBKDF2 iterations   : $ENCRYPTION_ITERATIONS"
echo "Original size       : $BACKUP_SIZE_BYTES bytes"
echo "Encrypted size      : $ENCRYPTED_SIZE_BYTES bytes"
echo "Encrypted size KiB  : $ENCRYPTED_SIZE_KIB KiB"
echo "Duration            : $ENCRYPTION_DURATION seconds"
echo "Decryption test     : PASSED"
echo "Checksum match      : YES"
echo "Original SHA-256    : $ORIGINAL_SHA256"
echo "Encrypted SHA-256   : $ENCRYPTED_SHA256"
echo "Plaintext removed   : YES"
echo "Encryption status   : $ENCRYPTION_STATUS"
echo "Integrity status    : $INTEGRITY_STATUS"

echo "========================================"

log_success "Phase 3.6 completed"

# ==========================================
# Phase 3.7 - Telegram File Size Guardrail
# ==========================================

echo ""
echo "========================================"
echo " Phase 3.7 - File Size Guardrail"
echo "========================================"

set_stage "File Size Validation"

# Conservative Telegram upload thresholds
TELEGRAM_MAX_BYTES=50000000
TELEGRAM_WARNING_BYTES=45000000
TELEGRAM_SAFE_BYTES=49000000

# Validate encrypted file existence
if [[ ! -f "$ENCRYPTED_FILE" || ! -s "$ENCRYPTED_FILE" ]]; then
    log_error "Encrypted backup is missing or empty"
    exit 1
fi

log_success "Encrypted backup file verified"

# Calculate actual encrypted file size
UPLOAD_SIZE_BYTES="$(
    wc -c < "$ENCRYPTED_FILE" | tr -d '[:space:]'
)"

# Validate file size value
if [[ ! "$UPLOAD_SIZE_BYTES" =~ ^[0-9]+$ ]] ||
   [[ "$UPLOAD_SIZE_BYTES" -eq 0 ]]; then

    log_error "Invalid encrypted backup file size"
    exit 1
fi

# Convert file size to decimal MB
UPLOAD_SIZE_MB="$(
    awk -v size="$UPLOAD_SIZE_BYTES" \
        'BEGIN {printf "%.3f", size / 1000000}'
)"

# Calculate Telegram limit utilization
UPLOAD_USAGE_PERCENT="$(
    awk \
        -v size="$UPLOAD_SIZE_BYTES" \
        -v limit="$TELEGRAM_MAX_BYTES" \
        'BEGIN {printf "%.2f", (size / limit) * 100}'
)"

# Calculate available upload capacity
UPLOAD_REMAINING_BYTES="$(
    echo "$((TELEGRAM_SAFE_BYTES - UPLOAD_SIZE_BYTES))"
)"

# Default size status
UPLOAD_SIZE_STATUS="NORMAL"

log_info "Checking encrypted backup size..."

# Block oversized backups
if (( UPLOAD_SIZE_BYTES >= TELEGRAM_SAFE_BYTES )); then

    UPLOAD_SIZE_STATUS="BLOCKED"

    log_error "Encrypted backup exceeds safe upload threshold"
    log_info "File size: $UPLOAD_SIZE_MB MB"
    log_info "Safe threshold: below 49 MB"

    exit 1

# Warn when approaching the limit
elif (( UPLOAD_SIZE_BYTES >= TELEGRAM_WARNING_BYTES )); then

    UPLOAD_SIZE_STATUS="WARNING"

    printf '[WARN] Backup is approaching Telegram upload limit\n'

else

    log_success "Backup size is within normal upload limits"

fi

# Mark file as eligible for delivery
UPLOAD_ELIGIBLE="YES"

# File size summary
echo ""
echo "========================================"
echo " File Size Validation Summary"
echo "========================================"

echo "Filename           : $ENCRYPTED_NAME"
echo "Actual size        : $UPLOAD_SIZE_BYTES bytes"
echo "Actual size MB     : $UPLOAD_SIZE_MB MB"
echo "Telegram limit     : 50 MB"
echo "Warning threshold  : 45 MB"
echo "Safety threshold   : 49 MB"
echo "Limit utilization  : $UPLOAD_USAGE_PERCENT%"
echo "Remaining capacity : $UPLOAD_REMAINING_BYTES bytes"
echo "Size status        : $UPLOAD_SIZE_STATUS"
echo "Upload eligible    : $UPLOAD_ELIGIBLE"

echo "========================================"

log_success "Phase 3.7 completed"

# ==========================================
# Phase 3.8 - Telegram Document Delivery
# ==========================================

echo ""
echo "========================================"
echo " Phase 3.8 - Telegram Document Delivery"
echo "========================================"

# ==========================================
set_stage "Pre-upload Verification"

# Verify encrypted upload file
# ==========================================

if [[ "$UPLOAD_ELIGIBLE" != "YES" ]]; then
    log_error "Backup is not eligible for upload"
    exit 1
fi

if [[ ! -s "$ENCRYPTED_FILE" ||
      "$ENCRYPTED_FILE" != *.dump.enc ]]; then

    log_error "Invalid encrypted backup file"
    exit 1
fi

# Recalculate checksum immediately before upload
CURRENT_SHA256="$(
    sha256sum "$ENCRYPTED_FILE" | awk '{print $1}'
)"

if [[ "$CURRENT_SHA256" != "$ENCRYPTED_SHA256" ]]; then
    log_error "Encrypted file checksum changed before upload"
    exit 1
fi

log_success "Pre-upload SHA-256 verification passed"

# ==========================================
# Prepare Telegram document path
# ==========================================

case "$(uname -s)" in
    MINGW*|MSYS*|CYGWIN*)
        TG_UPLOAD_FILE="$(cygpath -m "$ENCRYPTED_FILE")"
        ;;
    *)
        TG_UPLOAD_FILE="$ENCRYPTED_FILE"
        ;;
esac

# ==========================================
set_stage "Caption Generation"

# Generate backup metadata caption
# ==========================================

BACKUP_REPORT_TIME="$(date -u +'%Y-%m-%d %H:%M:%S UTC')"

TELEGRAM_CAPTION="$(cat <<EOF
✅ DAP DATABASE BACKUP

🌐 Environment: ${BACKUP_ENV^^}
🗄 Database: Neon PostgreSQL
🔢 Version: $DB_VERSION

📦 BACKUP INFORMATION
Format: PostgreSQL Custom
Tables: $TABLE_COUNT
Table Data Entries: $TABLE_DATA_COUNT
Archive Objects: $TOC_ENTRIES
File Size: $UPLOAD_SIZE_MB MB
Backup Duration: $BACKUP_DURATION seconds

🔐 SECURITY
Encryption: $ENCRYPTION_ALGORITHM
Key Derivation: PBKDF2
Iterations: $ENCRYPTION_ITERATIONS
Archive Validation: $ARCHIVE_STATUS
Decryption Test: PASSED

🛡 SHA-256
$ENCRYPTED_SHA256

📅 $BACKUP_REPORT_TIME

Automated by DAP Backup Agent
EOF
)"

generate_backup_summary() {
    local prompt payload

    prompt="Write one plain-text sentence under 140 characters about this backup. Use only these facts: archive contains $TABLE_COUNT tables, encrypted size is $UPLOAD_SIZE_MB MB, dump took $BACKUP_DURATION seconds. Do not claim it was delivered."

    payload="$(jq -n --arg prompt "$prompt" \
        '{contents: [{parts: [{text: $prompt}]}], generationConfig: {maxOutputTokens: 256}}')" ||
        return 1

    printf 'x-goog-api-key: %s\n' "$GEMINI_API_KEY" |
        MSYS2_ARG_CONV_EXCL='*' "$CURL_BIN" --disable --silent --fail \
            --connect-timeout 3 --max-time 8 \
            --header @- --header 'Content-Type: application/json' \
            --data-binary "$payload" \
            'https://generativelanguage.googleapis.com/v1beta/models/gemini-3.5-flash-lite:generateContent' |
        jq -er '
            .candidates[0]
            | select(.finishReason == "STOP")
            | [.content.parts[]? | select(.thought != true) | .text // empty]
            | join(" ")
            | gsub("[[:space:]]+"; " ")
            | sub("^ "; "")
            | sub(" $"; "")
            | select(length > 0 and length <= 140)
        '
}

if [[ "${BACKUP_AI_ENABLED:-false}" == "true" ]]; then
    if [[ -n "${GEMINI_API_KEY:-}" ]] &&
       GEMINI_SUMMARY="$(generate_backup_summary 2>/dev/null)"; then
        CAPTION_WITH_SUMMARY="$TELEGRAM_CAPTION"$'\n\n'"AI summary: $GEMINI_SUMMARY"

        if (( $(printf '%s' "$CAPTION_WITH_SUMMARY" | wc -c) <= 1024 )); then
            TELEGRAM_CAPTION="$CAPTION_WITH_SUMMARY"
            log_success "Gemini summary added to caption"
        else
            log_info "Gemini summary exceeds caption limit. Using standard caption."
        fi
    else
        log_info "Gemini summary unavailable. Using standard caption."
    fi
fi

# Conservative caption length check in bytes
CAPTION_BYTES="$(
    printf '%s' "$TELEGRAM_CAPTION" |
    wc -c |
    tr -d '[:space:]'
)"

if (( CAPTION_BYTES > 1024 )); then
    log_error "Telegram caption exceeds conservative length limit"
    exit 1
fi

log_success "Telegram backup caption generated"

# ==========================================
# Upload safety switch
# ==========================================

if [[ "$BACKUP_UPLOAD_ENABLED" != "true" ]]; then
    echo ""
    log_success "Telegram preflight validation completed"
    log_info "Upload disabled by safety configuration"
    log_info "No database backup was uploaded"
    DELIVERY_STATUS="DRY RUN"
    exit 0
fi

# ==========================================
# Upload encrypted backup
# ==========================================

set_stage "Telegram Document Upload"

log_info "Uploading encrypted backup to Telegram..."
log_info "Document: $ENCRYPTED_NAME"
log_info "Upload size: $UPLOAD_SIZE_MB MB"

DELIVERY_STATUS="UNCONFIRMED (check channel before retry)"
UPLOAD_START="$(date +%s)"

# Append HTTP status to response body
if ! UPLOAD_RESPONSE="$(
    telegram_api "sendDocument" \
        --form-string "chat_id=$TELEGRAM_CHAT_ID" \
        --form "document=@${TG_UPLOAD_FILE};filename=${ENCRYPTED_NAME};type=application/octet-stream" \
        --form-string "caption=$TELEGRAM_CAPTION" \
        --write-out $'\n%{http_code}' \
        2>"$WORK_DIR/telegram_upload.log"
)"; then

    log_error "Telegram document upload request failed"
    exit 1
fi

UPLOAD_END="$(date +%s)"
UPLOAD_DURATION="$((UPLOAD_END - UPLOAD_START))"

# Separate HTTP status and JSON response
HTTP_STATUS="${UPLOAD_RESPONSE##*$'\n'}"
HTTP_STATUS="${HTTP_STATUS//$'\r'/}"

TELEGRAM_JSON="${UPLOAD_RESPONSE%$'\n'*}"

set_stage "Delivery Verification"

# Validate HTTP response
if [[ "$HTTP_STATUS" != "200" ]]; then
    log_error "Unexpected Telegram HTTP status: $HTTP_STATUS"
    exit 1
fi

log_success "Telegram HTTP response: $HTTP_STATUS"

# Validate Telegram response and uploaded document
if ! jq -e \
    --arg chat_id "$TELEGRAM_CHAT_ID" \
    --arg filename "$ENCRYPTED_NAME" \
    --argjson size "$UPLOAD_SIZE_BYTES" \
    '
    .ok == true
    and (.result.chat.id | tostring) == $chat_id
    and (.result.message_id | type) == "number"
    and .result.message_id > 0
    and .result.document.file_name == $filename
    and .result.document.file_size == $size
    and (.result.document.file_id | type) == "string"
    ' <<< "$TELEGRAM_JSON" >/dev/null; then

    log_error "Telegram uploaded document verification failed"
    exit 1
fi

log_success "Telegram JSON response verified"

# Extract successful delivery metadata
TELEGRAM_MESSAGE_ID="$(
    jq -r '.result.message_id' <<< "$TELEGRAM_JSON"
)"

TELEGRAM_DOCUMENT_NAME="$(
    jq -r '.result.document.file_name' <<< "$TELEGRAM_JSON"
)"

TELEGRAM_DOCUMENT_SIZE="$(
    jq -r '.result.document.file_size' <<< "$TELEGRAM_JSON"
)"

TELEGRAM_FILE_ID="$(
    jq -r '.result.document.file_id' <<< "$TELEGRAM_JSON"
)"

log_success "Telegram document filename verified"
log_success "Telegram document size verified"
log_success "Encrypted backup delivered successfully"

DELIVERY_STATUS="SUCCESS"

# ==========================================
# Telegram delivery summary
# ==========================================

echo ""
echo "========================================"
echo " Telegram Delivery Summary"
echo "========================================"

echo "Bot username      : @$BOT_USERNAME"
echo "Channel           : $CHAT_TITLE"
echo "Document          : $TELEGRAM_DOCUMENT_NAME"
echo "Document size     : $TELEGRAM_DOCUMENT_SIZE bytes"
echo "HTTP status       : $HTTP_STATUS"
echo "API response      : OK"
echo "Message ID        : $TELEGRAM_MESSAGE_ID"
echo "Upload duration   : $UPLOAD_DURATION seconds"
echo "File size match   : YES"
echo "Filename match    : YES"
echo "Delivery status   : $DELIVERY_STATUS"

echo "========================================"

log_success "Phase 3.8 completed"
