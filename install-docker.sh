#!/bin/sh
# Run on the Docker host. The existing FreshRSS container supplies PHP and its extensions.
set -eu
if [ "$#" -lt 1 ] || [ "$#" -gt 2 ]; then
    echo "Usage: sh install-docker.sh CONTAINER [https://your-freshrss-base-url]" >&2
    exit 2
fi
container=$1
case "$container" in ''|-*) echo 'Please supply the FreshRSS container name.' >&2; exit 2;; esac
project=$(CDPATH='' cd -- "$(dirname -- "$0")" && pwd)
container_tmp=$(docker exec "$container" mktemp -d /tmp/freshrss-mcp.XXXXXXXX)
case "$container_tmp" in /tmp/freshrss-mcp.*) ;; *) echo 'Unexpected container temporary path.' >&2; exit 1;; esac
cleanup() { docker exec "$container" rm -rf -- "$container_tmp"; }
trap cleanup EXIT
trap 'exit 1' HUP INT TERM
docker cp "$project/install.php" "$container:$container_tmp/install.php"
docker cp "$project/xExtension-FreshRSSMCP" "$container:$container_tmp/xExtension-FreshRSSMCP"
if [ "$#" -eq 2 ]; then
    docker exec "$container" php "$container_tmp/install.php" --freshrss=/var/www/FreshRSS "--url=$2"
else
    docker exec "$container" php "$container_tmp/install.php" --freshrss=/var/www/FreshRSS
fi
