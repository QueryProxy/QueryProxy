#!/bin/sh
# Docker HEALTHCHECK: ask the app for /up under a name it answers to.
#
# The app takes only APP_URL's host and the TRUSTED_HOSTS names (TrustHosts)
# and answers 400 to any other, "localhost" included. So the request is sent to
# this container's own port with one of those names as the Host header.
cd "$(dirname "$0")/.." || exit 1

# Read from the configuration the running app uses (the cache the entrypoint
# writes, so a value set in .env counts too), else from the environment.
host="$(php -r '
    require "vendor/autoload.php";
    $config = is_file("bootstrap/cache/config.php") ? require "bootstrap/cache/config.php" : [];
    $url = $config["app"]["url"] ?? getenv("APP_URL");
    $trusted = $config["queryproxy"]["trusted_hosts"] ?? explode(",", (string) getenv("TRUSTED_HOSTS"));
    // The names the app drops (see bootstrap/app.php) are passed over here too.
    $names = array_filter(array_map("trim", (array) $trusted), fn ($name) => preg_match("/^[A-Za-z0-9._-]+$/", $name) === 1);
    echo parse_url((string) $url, PHP_URL_HOST) ?: reset($names);
' 2>/dev/null)"

exec curl -fsS -o /dev/null -H "Host: ${host:-localhost}" http://127.0.0.1:7432/up
