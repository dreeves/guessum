#!/bin/bash
# Run the quals (quals.php) under each PHP version below, each time in a fresh qual
# environment (compose.yml). Needs Docker. The production server's Apache runs PHP 8.0;
# 7.4 is what its Ubuntu (20.04) ships, and 8.5 is the latest.

cd "$(dirname "$0")" || exit 1
status=0
for v in 7.4 8.0 8.5; do
	echo "=== Quals under PHP $v"
	PHP_VERSION=$v docker compose up --detach --build --wait --quiet-pull \
		&& docker compose exec -T web php quals/quals.php \
		|| status=1
	docker compose down --volumes --timeout 1
done
exit $status
