#!/usr/bin/env bash
# Installs the latest release of a Joomla series, installs this plugin and runs the integration test.
# Usage: tests/run.sh 5.4 | tests/run.sh 6
# WARNING: drops and recreates the database DB_NAME.
set -euo pipefail

series="${1:?Usage: tests/run.sh <5.4|6>}"
[[ "$series" =~ ^[0-9]+(\.[0-9]+)?$ ]] || { echo "Invalid series: $series" >&2; exit 2; }
export DB_HOST="${DB_HOST:-127.0.0.1}" DB_USER="${DB_USER:-root}" DB_PASS="${DB_PASS:-}" DB_NAME="${DB_NAME:-kraken_test}"

repo="$(cd "$(dirname "$0")/.." && pwd)"
work="$(mktemp -d)"
trap 'rm -rf "$work"' EXIT

pattern="${series//./\\.}"
[[ "$series" == *.* ]] || pattern="$pattern\\.[0-9]+"
version="$(git ls-remote --tags https://github.com/joomla/joomla-cms.git \
    | sed -nE "s#^.*refs/tags/($pattern\\.[0-9]{1,2})\$#\\1#p" | sort -V | tail -n 1)"
[[ -n "$version" ]] || { echo "No release found for $series" >&2; exit 1; }

curl -fsSL -o "$work/joomla.zip" \
    "https://github.com/joomla/joomla-cms/releases/download/$version/Joomla_$version-Stable-Full_Package.zip"
unzip -q "$work/joomla.zip" -d "$work/joomla"

php -r '
    mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
    $db = new mysqli(getenv("DB_HOST"), getenv("DB_USER"), getenv("DB_PASS"));
    $name = "`" . str_replace("`", "``", getenv("DB_NAME")) . "`";
    $db->query("DROP DATABASE IF EXISTS $name");
    $db->query("CREATE DATABASE $name");
'

php "$work/joomla/installation/joomla.php" install -n --site-name=Test --admin-user=Tester --admin-username=tester \
    --admin-password="$(php -r 'echo bin2hex(random_bytes(16));')" --admin-email=test@example.com \
    --db-host="$DB_HOST" --db-user="$DB_USER" --db-pass="$DB_PASS" --db-name="$DB_NAME" --db-prefix=t_ > "$work/install.log" \
    || { cat "$work/install.log"; exit 1; }

# Package the working tree, uncommitted changes included
(cd "$repo" && zip -qr "$work/plugin.zip" kraken.xml language services src)
php "$work/joomla/cli/joomla.php" extension:install --path="$work/plugin.zip"

JOOMLA_ROOT="$work/joomla" php "$repo/tests/integration.php"
