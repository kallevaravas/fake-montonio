#!/bin/sh
# Starts the worker (later bank answers, expiries, refunds, and the webhooks that are due) beside the web server.
# It runs as the web server's user, so both can write the SQLite file in /data.
set -e

if [ "$(id -u)" = "0" ]; then
  runuser -u www-data -- php /app/bin/worker &
else
  php /app/bin/worker &
fi

exec "$@"
