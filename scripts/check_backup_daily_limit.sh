#!/usr/bin/env bash
set -euo pipefail

# Use Cambodia/Thailand local dates, matching the scheduled backup timezone.
day_start_epoch="$(TZ=Asia/Bangkok date -d 'today 00:00:00' +%s)"
day_start="$(date -u -d "@$day_start_epoch" +'%Y-%m-%dT%H:%M:%SZ')"
lookback="$(date -u -d "@$((day_start_epoch - 86400))" +'%Y-%m-%dT%H:%M:%SZ')"

# GitHub Actions serializes this workflow. Its job history survives runner and
# Render restarts, so a completed backup is detected without querying Neon.
# Include yesterday's runs in case a backup completed after midnight.
run_ids="$(gh api --method GET --paginate \
    "repos/$GITHUB_REPOSITORY/actions/workflows/neon-telegram-backup.yml/runs" \
    -f "created=>=$lookback" -F per_page=100 \
    --jq '.workflow_runs[].id')"

# Include the current run to check previous attempts when a run is retried.
run_ids="$(printf '%s\n%s\n' "$run_ids" "$GITHUB_RUN_ID" | sort -u)"

while IFS= read -r run_id; do
    [[ -n "$run_id" ]] || continue

    jobs="$(gh api --method GET --paginate \
        "repos/$GITHUB_REPOSITORY/actions/runs/$run_id/jobs" \
        -f filter=all -F per_page=100)"

    delivered="$(jq -s -r --arg day_start "$day_start" '
        any(.[] | .jobs[] | .steps[]?;
            .name == "Create and deliver encrypted backup"
            and .conclusion == "success"
            and (.completed_at // "") >= $day_start)
    ' <<< "$jobs")"

    if [[ "$delivered" == 'true' ]]; then
        echo 'A backup was already delivered today. Skipping PostgreSQL tools and database access.'
        echo 'eligible=false' >> "$GITHUB_OUTPUT"
        exit 0
    fi
done <<< "$run_ids"

echo 'No successful backup delivery today. Backup may proceed.'
echo 'eligible=true' >> "$GITHUB_OUTPUT"
