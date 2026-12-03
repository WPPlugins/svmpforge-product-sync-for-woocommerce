#!/usr/bin/env bash
# Sets up the WordPress test suite and WooCommerce for integration tests.
#
# Usage: bin/install-wp-tests.sh <db-name> <db-user> <db-pass> [db-host] [wp-version] [wc-version]
#
# Use a supported pair: WooCommerce 11.2+ needs WordPress 7.0, so WordPress 6.9 runs WooCommerce
# up to 11.1 (docs/compatibility/compatibility-matrix.md). CI tests 6.9 + 10.8.0 (the declared
# minimum) and the latest WordPress + the latest WooCommerce.
#
# Installs into $SVMP_TEST_ROOT (default /tmp/svmp-tests):
#   wordpress-develop/   WordPress test suite (git tag <wp-version>)
#   wordpress/           Built WordPress core (git tag <wp-version>), with WooCommerce and a
#                        symlink to this plugin in wp-content/plugins
set -euo pipefail

DB_NAME=${1:?db name}
DB_USER=${2:?db user}
DB_PASS=${3:?db pass}
DB_HOST=${4:-localhost}
WP_VERSION=${5:-6.9}
WC_VERSION=${6:-latest}
ROOT=${SVMP_TEST_ROOT:-/tmp/svmp-tests}

mkdir -p "$ROOT"

if [ ! -d "$ROOT/wordpress-develop/tests/phpunit" ]; then
	git clone --quiet --depth 1 --branch "$WP_VERSION" https://github.com/WordPress/wordpress-develop.git "$ROOT/wordpress-develop"
fi

if [ ! -f "$ROOT/wordpress/wp-settings.php" ]; then
	git clone --quiet --depth 1 --branch "$WP_VERSION" https://github.com/WordPress/WordPress.git "$ROOT/wordpress"
fi
PLUGINS="$ROOT/wordpress/wp-content/plugins"
ln -sfn "$(cd "$(dirname "$0")/.." && pwd)" "$PLUGINS/svmpforge-product-sync"

if [ ! -f "$PLUGINS/woocommerce/woocommerce.php" ]; then
	if [ "$WC_VERSION" = "latest" ]; then
		url="https://github.com/woocommerce/woocommerce/releases/latest/download/woocommerce.zip"
	else
		url="https://github.com/woocommerce/woocommerce/releases/download/${WC_VERSION}/woocommerce.zip"
	fi
	curl -fsSL -o "$ROOT/woocommerce.zip" "$url"
	unzip -q -o "$ROOT/woocommerce.zip" -d "$PLUGINS"
	rm "$ROOT/woocommerce.zip"
fi

config="$ROOT/wordpress-develop/wp-tests-config.php"
sed -e "s/youremptytestdbnamehere/${DB_NAME}/" \
	-e "s/yourusernamehere/${DB_USER}/" \
	-e "s/yourpasswordhere/${DB_PASS}/" \
	-e "s|localhost|${DB_HOST}|" \
	-e "s|dirname( __FILE__ ) . '/src/'|'${ROOT}/wordpress/'|" \
	"$ROOT/wordpress-develop/wp-tests-config-sample.php" > "$config"
# A fixed encryption key so Hub tests can pair.
# Loopback tests use hostnames that do not resolve; the SSRF guard itself is covered by unit tests.
echo "define( 'SVMP_ALLOW_PRIVATE_HOSTS', true );" >> "$config"
echo "define( 'SVMP_ENCRYPTION_KEY', 'c3ZtcC1pbnRlZ3JhdGlvbi10ZXN0LWtleS0wMTIzNDU2Nzg5' );" >> "$config"

echo "WordPress test suite: $ROOT/wordpress-develop"
echo "WordPress: $ROOT/wordpress"
echo "WooCommerce: $(grep -m1 'Version:' "$PLUGINS/woocommerce/woocommerce.php")"
