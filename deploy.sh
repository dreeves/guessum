#!/bin/bash
# Deploy the committed code (HEAD, not the working tree) to the production server:
# show what would change there, ask, rsync it, then check the live site. Never touches
# the server's config.php (which holds its secrets), and never sends quals/ there.

set -euo pipefail
cd "$(dirname "$0")"

dest='root@134.122.112.26:/var/www/guessum.yootles.com'  # ssh destination and the directory Apache serves
url='https://guessum.yootl.es'                           # the $base_url in the server's config.php

git diff --quiet HEAD || { echo "Commit first: tracked files have uncommitted changes" >&2; exit 1; }
echo "Deploying $(git log -1 --format='%h %s') to $dest"

tmp=$(mktemp -d)
trap 'rm -rf "$tmp"' EXIT
git archive HEAD | tar -x -C "$tmp"

# rsync HEAD's files to the server, deleting files there that HEAD doesn't have
# (besides the excluded ones). Compares by checksum since git archive's mtimes are moot.
transfer() {
	rsync --recursive --links --checksum --delete --itemize-changes \
		--exclude=/config.php --exclude=/quals/ "$@" "$tmp/" "$dest/"
}

transfer --dry-run
read -r -p "Make the changes above on the server? [y/N] " answer
[ "$answer" = y ] || { echo "Not deployed" >&2; exit 1; }
transfer

# Smoke check: the home page loads and login.php sends people to Google, with
# oauth2callback.php on $url as where Google should send them back
status=$(curl -sS -o /dev/null -w '%{http_code}' "$url/")
[ "$status" = 200 ] || { echo "Deployed, but $url/ gave HTTP $status" >&2; exit 1; }
location=$(curl -sS -o /dev/null -w '%{redirect_url}' "$url/login.php")
callback=$(php -r 'echo urlencode($argv[1]);' "$url/oauth2callback.php")
case "$location" in
	"https://accounts.google.com/o/oauth2/v2/auth?client_id="?*"&redirect_uri=$callback&"*)
		echo "Deployed, and the live site sends people to Google to log in" ;;
	*)
		echo "Deployed, but $url/login.php redirects to: $location" >&2
		echo "...instead of to Google with a client_id and redirect_uri=$callback" >&2
		exit 1 ;;
esac
