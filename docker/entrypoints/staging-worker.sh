#!/bin/sh
set -eu

QUEUE_NAME="${1:-default}"
QUEUE_SLEEP="${QUEUE_SLEEP:-3}"
QUEUE_TRIES="${QUEUE_TRIES:-3}"
QUEUE_MAX_TIME="${QUEUE_MAX_TIME:-3600}"

exec php artisan queue:work \
  --queue="${QUEUE_NAME}" \
  --sleep="${QUEUE_SLEEP}" \
  --tries="${QUEUE_TRIES}" \
  --max-time="${QUEUE_MAX_TIME}" \
  --no-interaction
