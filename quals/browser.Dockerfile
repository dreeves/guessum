# Chromium for the quals that look at pages as a browser lays them out (see chromium.php),
# with fonts sized like Arial and its kin, plus socat to connect quals.php to it (see
# compose.yml). Debian rather than the PHP images' base because the older of those,
# Debian 11, can no longer install Chromium.
FROM debian:bookworm-slim
RUN apt-get update \
	&& DEBIAN_FRONTEND=noninteractive apt-get install -y --no-install-recommends chromium fonts-liberation socat \
	&& rm -rf /var/lib/apt/lists/*
