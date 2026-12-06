#!/usr/bin/env bash
set -u

case "${1:-}" in
    purge) interval=86400; options=(--apply) ;;
    check) interval=3600; options=(--check --notify) ;;
    *) echo 'Usage: bash scripts/ddev-recycle-bin-job.sh {purge|check}' >&2; exit 2 ;;
esac

if [[ "$1" == check ]]; then
    sleep 120
fi

while true; do
    printf '%s recycle-bin %s\n' "$(date -u '+%Y-%m-%dT%H:%M:%SZ')" "$1"
    if APP_ENV=dev APP_DEBUG=1 php bin/console app:recycle-bin:purge "${options[@]}"; then
        :
    else
        result=$?
        printf 'recycle-bin %s failed (exit %s)\n' "$1" "$result" >&2
    fi
    sleep "$interval"
done
