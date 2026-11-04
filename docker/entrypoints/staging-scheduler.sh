#!/bin/sh
set -eu

SCHEDULER_INTERVAL="${SCHEDULER_INTERVAL:-60}"

while true; do
  php artisan schedule:run --no-interaction
  sleep "${SCHEDULER_INTERVAL}"
done
