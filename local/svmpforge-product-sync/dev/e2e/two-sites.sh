#!/usr/bin/env bash
# End-to-end test on three real WordPress sites talking over HTTP: a Hub, store A and store B.
#
# Each site runs on PHP's built-in web server with its own database and plain permalinks
# (?rest_route=), so this covers REST root discovery, real HTTP headers, the asynchronous pairing
# confirmation through Action Scheduler, signed probes and heartbeats, key rotation, disconnect,
# re-adoption, and product sync A → Hub → B (create with category and image, update, shared stock in
# both directions).
#
# Usage: dev/e2e/two-sites.sh <wordpress-dir> <db-user> <db-pass> [db-host]
#   <wordpress-dir>  A WordPress core with WooCommerce in wp-content/plugins
#                    (for example $SVMP_TEST_ROOT/wordpress from bin/install-wp-tests.sh).
# Needs: wp (WP-CLI), mysql client, php, curl.
set -euo pipefail

WP_SRC=${1:?wordpress dir}
DB_USER=${2:?db user}
DB_PASS=${3?db pass}
DB_HOST=${4:-localhost}
ROOT=${SVMP_E2E_ROOT:-/tmp/svmp-e2e}
PLUGIN_DIR="$(cd "$(dirname "$0")/../.." && pwd)"
WP="wp --allow-root"
FAIL=0

pass() { echo "  ok   $*"; }
fail() { echo "  FAIL $*"; FAIL=1; }
port() { case "$1" in hub) echo 8081 ;; node) echo 8082 ;; *) echo 8083 ;; esac; }
export MYSQL_PWD="$DB_PASS"
DB_HOSTNAME=${DB_HOST%%:*}
DB_PORT=3306
[ "$DB_HOST" != "$DB_HOSTNAME" ] && DB_PORT=${DB_HOST##*:}
mysqlx() { mysql -h"$DB_HOSTNAME" -P"$DB_PORT" -u"$DB_USER" "$@"; }

PIDS=()
cleanup() { for pid in "${PIDS[@]:-}"; do [ -n "$pid" ] && kill "$pid" 2>/dev/null || true; done; }
trap cleanup EXIT

echo "Setting up sites in $ROOT"
rm -rf "$ROOT" && mkdir -p "$ROOT"
for s in hub node store_b; do
	p=$(port "$s")
	mysqlx -e "DROP DATABASE IF EXISTS svmp_e2e_$s; CREATE DATABASE svmp_e2e_$s;"
	cp -r "$WP_SRC" "$ROOT/$s"
	rm -rf "$ROOT/$s/wp-content/plugins/svmpforge-product-sync"
	ln -s "$PLUGIN_DIR" "$ROOT/$s/wp-content/plugins/svmpforge-product-sync"
	mkdir -p "$ROOT/$s/wp-content/mu-plugins"
	cp "$PLUGIN_DIR/dev/e2e/svmp-e2e.php" "$ROOT/$s/wp-content/mu-plugins/"
	$WP --path="$ROOT/$s" config create --dbname="svmp_e2e_$s" --dbuser="$DB_USER" --dbpass="$DB_PASS" --dbhost="$DB_HOST" --skip-check --extra-php >/dev/null <<PHP
define( 'WP_ENVIRONMENT_TYPE', 'local' );
define( 'SVMP_DEV_ALLOW_HTTP', true );
define( 'SVMP_ALLOW_PRIVATE_HOSTS', true );
define( 'SVMP_ENCRYPTION_KEY', '$(head -c 32 /dev/urandom | base64)' );
define( 'WP_DEBUG', true );
define( 'WP_DEBUG_LOG', '$ROOT/$s-debug.log' );
define( 'WP_DEBUG_DISPLAY', false );
PHP
	$WP --path="$ROOT/$s" core install --url="http://127.0.0.1:$p" --title="E2E $s" --admin_user=admin --admin_password=admin --admin_email="admin@${s//_/-}.example" --skip-email >/dev/null
	$WP --path="$ROOT/$s" plugin activate woocommerce >/dev/null 2>&1
	$WP --path="$ROOT/$s" plugin activate svmpforge-product-sync >/dev/null
	PHP_CLI_SERVER_WORKERS=4 php -S "127.0.0.1:$p" -t "$ROOT/$s" >"$ROOT/$s-server.log" 2>&1 &
	PIDS+=("$!")
done
for p in 8081 8082 8083; do for i in $(seq 1 20); do curl -fs "http://127.0.0.1:$p/?rest_route=/" >/dev/null && break; sleep 0.5; done; done

H="$WP --path=$ROOT/hub"
N="$WP --path=$ROOT/node"
B="$WP --path=$ROOT/store_b"
heartbeat() { $N eval 'echo Svmpforge\ProductSync\Plugin::instance()->node_heartbeat->send() ? "yes" : "no";'; }

echo "Pairing"
if [ "${SVMP_E2E_UI_PAIR:-0}" = "1" ]; then
	# The guided flow: everything happens in the admin console.
	# CLI-built sites never saw an admin visit, so disarm WooCommerce's one-time welcome redirect.
	$H transient delete _wc_activation_redirect >/dev/null 2>&1 || true
	$N transient delete _wc_activation_redirect >/dev/null 2>&1 || true
	mkdir -p "${SVMP_E2E_SHOTS:-$ROOT/shots}"
	node "$PLUGIN_DIR/dev/e2e/pairing-smoke.js" http://127.0.0.1:8081 http://127.0.0.1:8082 "${SVMP_E2E_SHOTS:-$ROOT/shots}" && pass "connection wizard in the browser (URL, approval, live steps)" || fail "connection wizard"
else
	$N svmp role node >/dev/null
	$H svmp role hub >/dev/null
	CODE=$($N svmp pair code --expected-hub=http://127.0.0.1:8081 | sed -n 1p)
	$H svmp sites add http://127.0.0.1:8082 --code="$CODE" >/dev/null && pass "hub accepted the code" || fail "hub could not pair"
	$N svmp worker --once >/dev/null
fi
SITE=$($H svmp sites list --format=json | php -r '$s=json_decode(stream_get_contents(STDIN),true); echo $s[0]["site_id"] ?? "";')
[ "$($H svmp sites list --format=json | php -r '$s=json_decode(stream_get_contents(STDIN),true); echo $s[0]["status"] ?? "";')" = active ] && pass "site $SITE is active" || fail "site not active after confirmation"
if [ "${SVMP_E2E_UI_PAIR:-0}" != "1" ]; then
	$H svmp sites add http://127.0.0.1:8082 --code="$CODE" >/dev/null 2>&1 && fail "used code accepted again" || pass "used code refused"
fi

echo "Signed traffic"
$H svmp sites test "$SITE" >/dev/null && pass "hub → store signed probe" || fail "probe failed"
[ "$(heartbeat)" = yes ] && pass "store → hub heartbeat" || fail "heartbeat failed"

echo "Key rotation"
$H svmp rotate-key "$SITE" >/dev/null && pass "hub rotated the key" || fail "rotation failed"
$N svmp rotate-key >/dev/null 2>&1 && fail "second rotation within 10 minutes accepted" || pass "second rotation refused (409)"
HUB_SECRET=$($H eval "echo hash('sha256', Svmpforge\ProductSync\Plugin::instance()->sites->currentKey('$SITE')->secret);")
NODE_SECRET=$($N eval 'echo hash("sha256", Svmpforge\ProductSync\Plugin::instance()->node_credentials->currentKey()->secret);')
[ "$HUB_SECRET" = "$NODE_SECRET" ] && pass "both sides hold the same new secret" || fail "secrets differ after rotation"
$H svmp sites test "$SITE" >/dev/null && [ "$(heartbeat)" = yes ] && pass "traffic works on the new key" || fail "traffic broken after rotation"

echo "Disconnect and re-adopt"
$H svmp sites disconnect "$SITE" --yes >/dev/null && pass "hub disconnected the store" || fail "disconnect failed"
[ "$(heartbeat)" = no ] && pass "revoked key refused at once" || fail "revoked key still accepted"
$N svmp disconnect --yes >/dev/null && pass "store forgot the hub" || fail "store disconnect failed"
CODE=$($N svmp pair code --allow-re-adopt | sed -n 1p)
$H svmp sites add http://127.0.0.1:8082 --code="$CODE" --re-adopt >/dev/null && $N svmp worker --once >/dev/null
[ "$($N svmp status --format=json | php -r '$r=json_decode(stream_get_contents(STDIN),true); foreach($r as $x){ if($x["key"]==="site_id"){ echo $x["value"]; } }')" = "$SITE" ] && pass "re-adopted with the same site ID" || fail "re-adopt changed the site ID"
[ "$(heartbeat)" = yes ] && pass "traffic works after re-adopt" || fail "no traffic after re-adopt"

echo "Product changes reach the Hub"
PID=$($N eval '$p = new WC_Product_Simple(); $p->set_props( array( "name" => "E2E shirt", "regular_price" => "40.00", "sku" => "E2E-1", "manage_stock" => true, "stock_quantity" => 10, "status" => "publish" ) ); echo $p->save();')
$N svmp worker --once >/dev/null
GPID=$($N eval "echo get_post_meta( $PID, '_svmp_gpid', true );")
[[ "$GPID" =~ ^gp_ ]] && pass "store received GPID $GPID" || fail "no GPID stored on the store"
state() { $H eval "\$s = Svmpforge\\ProductSync\\Plugin::instance()->states->get( '$GPID' ); echo \$s ? \$s['version'] . '|' . \$s['fields']['regular_price'] . '|' . ( \$s['needs_snapshot'] ? 'heal' : 'ok' ) : 'none';"; }
[ "$(state)" = "1|40.00|ok" ] && pass "hub holds canonical state v1" || fail "hub state after create: $(state)"
$N eval "\$p = wc_get_product( $PID ); \$p->set_regular_price( '49.00' ); \$p->save();"
$N svmp worker --once >/dev/null
[ "$(state)" = "2|49.00|ok" ] && pass "price change merged as v2 (delta only)" || fail "hub state after update: $(state)"
$N eval "wc_update_product_stock( $PID, 3, 'decrease' );"
$N svmp worker --once >/dev/null
SEQ=$($H eval "global \$wpdb; echo (int) \$wpdb->get_var( \"SELECT MAX(stock_seq) FROM {\$wpdb->prefix}svmp_events WHERE stock_target = '$GPID'\" );")
[ "$SEQ" = 1 ] && pass "stock delta received with stock_seq 1" || fail "stock delta not recorded (seq $SEQ)"
LEFT=$($N eval 'global $wpdb; echo (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->prefix}svmp_outbox WHERE status NOT IN (\"sent\")" );')
[ "$LEFT" = 0 ] && pass "store outbox drained" || fail "$LEFT outbox rows not sent"

echo "Store A → Hub → store B"
$B svmp role node >/dev/null
CODE=$($B svmp pair code | sed -n 1p)
$H svmp sites add http://127.0.0.1:8083 --code="$CODE" >/dev/null && $B svmp worker --once >/dev/null
SITE_B=$($B svmp status --format=json | php -r '$r=json_decode(stream_get_contents(STDIN),true); foreach($r as $x){ if($x["key"]==="site_id"){ echo $x["value"]; } }')
REL=$($H svmp relationships create --source="$SITE" --to="$SITE_B" | sed -n 1p)
$H svmp relationships set "$REL" --status=active >/dev/null && pass "relationship $SITE → $SITE_B active" || fail "could not create the relationship"

cp "$PLUGIN_DIR/dev/e2e/fixture.png" "$ROOT/fixture.png"
IMG=$($N media import "$ROOT/fixture.png" --porcelain)
APID=$($N eval "\$t = wp_insert_term( 'Bags', 'product_cat' ); \$p = new WC_Product_Simple(); \$p->set_props( array( 'name' => 'E2E tote', 'regular_price' => '25.00', 'sku' => 'E2E-TOTE', 'manage_stock' => true, 'stock_quantity' => 10, 'status' => 'publish', 'image_id' => $IMG, 'category_ids' => array( \$t['term_id'] ) ) ); echo \$p->save();")
$N svmp worker --once >/dev/null; $H svmp worker --once >/dev/null
TGPID=$($N eval "echo get_post_meta( $APID, '_svmp_gpid', true );")
BPID=$($B eval "global \$wpdb; echo (int) \$wpdb->get_var( \"SELECT local_id FROM {\$wpdb->prefix}svmp_local_map WHERE gid = '$TGPID'\" );")
bval() { $B eval "\$p = wc_get_product( $BPID ); echo $1;"; }
aval() { $N eval "\$p = wc_get_product( $APID ); echo $1;"; }
[ "${BPID:-0}" -gt 0 ] && [ "$(bval '$p->get_name()')" = "E2E tote" ] && pass "product created on store B" || fail "product not created on B (local id ${BPID:-none})"
[ "$(bval '$p->get_status()')" = draft ] && pass "copy created as draft" || fail "copy status $(bval '$p->get_status()')"
[ "$(bval '$p->get_stock_quantity()')" = 10 ] && pass "stock baseline 10 on B" || fail "B stock $(bval '$p->get_stock_quantity()')"
[ "$(bval 'implode( ",", wp_list_pluck( get_the_terms( $p->get_id(), "product_cat" ), "slug" ) )')" = bags ] && pass "category created and assigned on B" || fail "category missing on B"
[ "$(bval '$p->get_image_id() > 0 && get_post_meta( $p->get_image_id(), "_svmp_sha256", true ) === hash_file( "sha256", get_attached_file( $p->get_image_id() ) ) ? "ok" : "no"')" = ok ] && pass "image downloaded over HTTP and verified on B" || fail "image not applied on B"

$N eval "\$p = wc_get_product( $APID ); \$p->set_regular_price( '29.00' ); \$p->save();"
$N svmp worker --once >/dev/null; $H svmp worker --once >/dev/null
[ "$(bval '$p->get_regular_price()')" = "29.00" ] && pass "price update reached B" || fail "B price $(bval '$p->get_regular_price()')"

$N eval "wc_update_product_stock( $APID, 2, 'decrease' );"
$N svmp worker --once >/dev/null; $H svmp worker --once >/dev/null
[ "$(bval '$p->get_stock_quantity()')" = 8 ] && pass "sale on A: B stock 10 → 8" || fail "B stock after A sale: $(bval '$p->get_stock_quantity()')"

$B eval "wc_update_product_stock( $BPID, 1, 'decrease' );"
$B svmp worker --once >/dev/null; $H svmp worker --once >/dev/null
[ "$(aval '$p->get_stock_quantity()')" = 7 ] && pass "sale on B: A stock 8 → 7 (shared stock)" || fail "A stock after B sale: $(aval '$p->get_stock_quantity()')"
[ "$(bval '$p->get_stock_quantity()')" = 7 ] && pass "B keeps its own sale (7)" || fail "B stock after its sale: $(bval '$p->get_stock_quantity()')"

OPEN=$($H eval 'global $wpdb; echo (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->prefix}svmp_deliveries WHERE is_final = 0" );')
[ "$OPEN" = 0 ] && pass "all deliveries final" || fail "$OPEN deliveries not final"
LOOP=$($B eval 'global $wpdb; echo (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->prefix}svmp_outbox WHERE type LIKE \"product.%\"" );')
[ "$LOOP" = 0 ] && pass "B emitted no product events (no loops)" || fail "B emitted $LOOP product events"

echo "Per-store rules"
$H svmp rules set --site="$SITE_B" --definition='{"exclude":["short_description"],"fields":{"regular_price":{"price_rule":{"multiplier":"2","currency_guard":false}}}}' >/dev/null && pass "wp svmp rules set" || fail "rules set"
$B eval "\$p = wc_get_product( $BPID ); \$p->set_short_description( 'Store B words' ); \$p->save();" >/dev/null
$N eval "\$p = wc_get_product( $APID ); \$p->set_short_description( 'Source words' ); \$p->set_regular_price( '20.00' ); \$p->save();"
$N svmp worker --once >/dev/null; $H svmp worker --once >/dev/null
[ "$(bval '$p->get_regular_price()')" = "40.00" ] && pass "price rule x2 on B (20.00 → 40.00)" || fail "B price $(bval '$p->get_regular_price()')"
[ "$(bval '$p->get_short_description()')" = "Store B words" ] && pass "excluded field kept B's own text" || fail "B short description: $(bval '$p->get_short_description()')"
$H svmp rules set --site="$SITE_B" --definition='{}' >/dev/null

echo "Modes: local edits and two-way changes"
$H svmp relationships set "$REL" --mode=two_way --incoming-fields=regular_price --yes >/dev/null && pass "relationship switched to two-way (regular_price incoming)" || fail "relationships set --mode"
bmod() { $B eval "echo implode( ',', array_keys( (array) json_decode( (string) get_post_meta( $BPID, '_svmp_modified_fields', true ), true ) ) );"; }
aevents() { $N eval 'global $wpdb; echo (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->prefix}svmp_outbox WHERE type LIKE \"product.%\"" );'; }
# The next delivery carries the relationship's directives to B.
$N eval "\$p = wc_get_product( $APID ); \$p->set_name( 'E2E tote v2' ); \$p->save();"
$N svmp worker --once >/dev/null; $H svmp worker --once >/dev/null
$B eval "\$p = wc_get_product( $BPID ); \$p->set_name( 'Renamed on B' ); \$p->save();" >/dev/null
$B svmp worker --once >/dev/null
[ "$(bmod)" = name ] && pass "edit of a non-incoming field on B recorded as a local edit" || fail "B modified fields: $(bmod)"
[ "$($B eval 'global $wpdb; echo (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->prefix}svmp_outbox WHERE type LIKE \"product.%\"" );')" = 0 ] && pass "nothing sent for it" || fail "B sent a product event for a local edit"
$N eval "\$p = wc_get_product( $APID ); \$p->set_name( 'E2E tote v3' ); \$p->save();"
$N svmp worker --once >/dev/null; $H svmp worker --once >/dev/null
[ "$(bval '$p->get_name()')" = "E2E tote v3" ] && [ -z "$(bmod)" ] && pass "next source change overwrote it and cleared the edit" || fail "B name $(bval '$p->get_name()'), modified $(bmod)"

BEFORE_A=$(aevents)
HUBV=$($H eval "echo Svmpforge\\ProductSync\\Plugin::instance()->states->get( '$TGPID' )['version'];")
$B eval "\$p = wc_get_product( $BPID ); \$p->set_regular_price( '35.00' ); \$p->save();" >/dev/null
$B svmp worker --once >/dev/null; $H svmp worker --once >/dev/null
[ "$(aval '$p->get_regular_price()')" = "35.00" ] && pass "B's price change applied on the source A (proposal → resolve)" || fail "A price $(aval '$p->get_regular_price()')"
$N svmp worker --once >/dev/null; $H svmp worker --once >/dev/null
HUBV2=$($H eval "echo Svmpforge\\ProductSync\\Plugin::instance()->states->get( '$TGPID' )['version'];")
[ "$HUBV2" = $((HUBV + 1)) ] && [ "$(aevents)" = $((BEFORE_A + 1)) ] && pass "A emitted exactly one new version (v$HUBV2)" || fail "hub v$HUBV → v$HUBV2, A events $BEFORE_A → $(aevents)"
[ "$(bval '$p->get_regular_price()')" = "35.00" ] && pass "v$HUBV2 reached B as a no-op" || fail "B price $(bval '$p->get_regular_price()')"
$B svmp worker --once >/dev/null; $N svmp worker --once >/dev/null; $H svmp worker --once >/dev/null
[ "$(aevents)" = $((BEFORE_A + 1)) ] && [ "$($B eval 'global $wpdb; echo (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->prefix}svmp_outbox WHERE type LIKE \"product.%\"" );')" = 1 ] && pass "no further events (no loop)" || fail "events kept flowing"
$H svmp relationships set "$REL" --mode=one_way --yes >/dev/null

echo "Variable product A → B"
VPID=$($N eval '
$attr = new WC_Product_Attribute(); $attr->set_name( "Size" ); $attr->set_options( array( "S", "M" ) ); $attr->set_visible( true ); $attr->set_variation( true );
$p = new WC_Product_Variable(); $p->set_props( array( "name" => "E2E hoodie", "sku" => "E2E-HOOD", "status" => "publish" ) ); $p->set_attributes( array( $attr ) ); $id = $p->save();
foreach ( array( "S" => array( "30.00", 4 ), "M" => array( "32.00", 6 ) ) as $size => $v ) { $var = new WC_Product_Variation(); $var->set_parent_id( $id ); $var->set_attributes( array( "size" => $size ) ); $var->set_props( array( "regular_price" => $v[0], "manage_stock" => true, "stock_quantity" => $v[1], "sku" => "E2E-HOOD-" . $size ) ); $var->save(); }
echo $id;')
$N svmp worker --once >/dev/null; $H svmp worker --once >/dev/null; $H svmp worker --once >/dev/null
VG=$($N eval "echo get_post_meta( $VPID, '_svmp_gpid', true );")
VB=$($B eval "global \$wpdb; echo (int) \$wpdb->get_var( \"SELECT local_id FROM {\$wpdb->prefix}svmp_local_map WHERE gid = '$VG'\" );")
VSHAPE=$($B eval "\$p = wc_get_product( $VB ); \$out = array(); foreach ( \$p->get_children() as \$c ) { \$v = wc_get_product( \$c ); \$out[] = \$v->get_attribute( 'size' ) . ':' . \$v->get_regular_price() . ':' . \$v->get_stock_quantity(); } sort( \$out ); echo \$p->get_type() . '|' . implode( ',', \$out );")
[ "$VSHAPE" = "variable|M:32.00:6,S:30.00:4" ] && pass "variable product with 2 variations, prices and stock on B" || fail "variable on B: $VSHAPE"
$N eval "foreach ( wc_get_product( $VPID )->get_children() as \$c ) { \$v = wc_get_product( \$c ); if ( 'S' === \$v->get_attribute( 'size' ) ) { wc_update_product_stock( \$v, 1, 'decrease' ); } }"
$N svmp worker --once >/dev/null; $H svmp worker --once >/dev/null
VS=$($B eval "foreach ( wc_get_product( $VB )->get_children() as \$c ) { \$v = wc_get_product( \$c ); if ( 'S' === \$v->get_attribute( 'size' ) ) { echo \$v->get_stock_quantity(); } }")
[ "$VS" = 3 ] && pass "variation sale on A: B size S 4 → 3" || fail "B size S stock $VS"

echo "Store B down, then catches up"
kill "${PIDS[2]}" 2>/dev/null; wait "${PIDS[2]}" 2>/dev/null || true
$N eval "\$p = wc_get_product( $APID ); \$p->set_regular_price( '31.00' ); \$p->save();"
$N eval "wc_update_product_stock( $APID, 1, 'decrease' );"
$N eval "wc_update_product_stock( $APID, 1, 'decrease' );"
$N svmp worker --once >/dev/null; $H svmp worker --once >/dev/null
WAITING=$($H eval "global \$wpdb; echo (int) \$wpdb->get_var( \"SELECT COUNT(*) FROM {\$wpdb->prefix}svmp_deliveries WHERE site_id = '$SITE_B' AND status = 'retry_scheduled'\" );")
[ "${WAITING:-0}" -ge 1 ] && pass "changes for B wait while it is down ($WAITING)" || fail "nothing waiting for B"
PHP_CLI_SERVER_WORKERS=4 php -S "127.0.0.1:8083" -t "$ROOT/store_b" >>"$ROOT/store_b-server.log" 2>&1 &
PIDS[2]=$!
for i in $(seq 1 20); do curl -fs "http://127.0.0.1:8083/?rest_route=/" >/dev/null && break; sleep 0.5; done
# Time-warp the retry schedule instead of waiting for the back-off.
$H eval "global \$wpdb; \$wpdb->query( \"UPDATE {\$wpdb->prefix}svmp_deliveries SET next_attempt_at = UTC_TIMESTAMP() - INTERVAL 1 SECOND WHERE status = 'retry_scheduled'\" ); \$wpdb->query( \"UPDATE {\$wpdb->prefix}svmp_lanes SET backoff_until = NULL\" );" >/dev/null
$H svmp worker --once >/dev/null
[ "$(bval '$p->get_regular_price()')" = "31.00" ] && pass "B caught up with the price" || fail "B price $(bval '$p->get_regular_price()')"
[ "$(bval '$p->get_stock_quantity()')" = "$(aval '$p->get_stock_quantity()')" ] && pass "B stock matches A after catching up ($(aval '$p->get_stock_quantity()'), no duplicates)" || fail "B stock $(bval '$p->get_stock_quantity()') vs A $(aval '$p->get_stock_quantity()')"
OPEN=$($H eval "global \$wpdb; echo (int) \$wpdb->get_var( \"SELECT COUNT(*) FROM {\$wpdb->prefix}svmp_deliveries WHERE site_id = '$SITE_B' AND is_final = 0\" );")
[ "$OPEN" = 0 ] && pass "every delivery to B is final" || fail "$OPEN deliveries to B still open"

echo "Reconciliation"
# Stock on B changes behind the plugin's back (direct database write, no hooks, no event).
$B eval "update_post_meta( $BPID, '_stock', 3 ); wc_delete_product_transients( $BPID ); wp_cache_flush();" >/dev/null
[ "$(bval '$p->get_stock_quantity()')" = 3 ] && pass "B stock drifted to 3 silently" || fail "could not set up drift"
FIXED=$($H svmp reconcile --site="$SITE_B" --format=json | php -r '$r=json_decode(stream_get_contents(STDIN),true); echo $r[0]["stock_fixed"] ?? "?";')
[ "$FIXED" = 1 ] && pass "reconcile found the stock difference" || fail "reconcile stock_fixed=$FIXED"
$H svmp worker --once >/dev/null
[ "$(bval '$p->get_stock_quantity()')" = "$(aval '$p->get_stock_quantity()')" ] && pass "stock.set restored B to the source quantity ($(aval '$p->get_stock_quantity()'))" || fail "B stock $(bval '$p->get_stock_quantity()') vs A $(aval '$p->get_stock_quantity()')"
[ "$($H svmp reconcile --site="$SITE_B" --format=json | php -r '$r=json_decode(stream_get_contents(STDIN),true); echo $r[0]["stock_fixed"] + $r[0]["behind"];')" = 0 ] && pass "second reconcile finds nothing" || fail "reconcile not idempotent"

echo "Lanes: batches and parallel requests"
# Small batches so 12 creates need 3 requests; concurrency 2 sends two of them at once.
$H eval "Svmpforge\\ProductSync\\Plugin::instance()->lanes->setLimits( '$SITE_B', 5, 2, null );" >/dev/null
$N eval 'for ( $i = 1; $i <= 12; $i++ ) { $p = new WC_Product_Simple(); $p->set_props( array( "name" => "Bulk $i", "regular_price" => "5.00", "sku" => "E2E-BULK-$i", "status" => "publish" ) ); $p->save(); }' >/dev/null
$N svmp worker --once >/dev/null; $H svmp worker --once >/dev/null
MADE=$($B eval 'echo count( wc_get_products( array( "sku" => "E2E-BULK", "limit" => -1, "status" => "any", "return" => "ids" ) ) );')
[ "$MADE" = 12 ] && pass "12 products created on B in batches" || fail "$MADE of 12 bulk products on B"
SHAPE=$($H eval "global \$wpdb; echo implode( ',', \$wpdb->get_col( \$wpdb->prepare( \"SELECT item_count FROM {\$wpdb->prefix}svmp_attempts WHERE site_id = %s AND batch_ref <> '' AND item_count > 0 ORDER BY id DESC LIMIT 3\", '$SITE_B' ) ) );")
if [ "$SHAPE" = "2,5,5" ]; then
	pass "sent as batches of 5, 5 and 2"
else
	fail "batch sizes $SHAPE"
	$H eval "global \$wpdb; foreach ( \$wpdb->get_results( \$wpdb->prepare( \"SELECT id, batch_ref, item_count, delivery_id, outcome, error_code, http_status FROM {\$wpdb->prefix}svmp_attempts WHERE site_id = %s ORDER BY id DESC LIMIT 10\", '$SITE_B' ), ARRAY_A ) as \$r ) { echo '    ' . implode( ' ', \$r ) . PHP_EOL; }"
	$H eval "global \$wpdb; foreach ( \$wpdb->get_results( \$wpdb->prepare( \"SELECT type, gpid, status, attempts, created_at FROM {\$wpdb->prefix}svmp_deliveries WHERE site_id = %s ORDER BY id DESC LIMIT 16\", '$SITE_B' ), ARRAY_A ) as \$r ) { echo '    ' . implode( ' ', \$r ) . PHP_EOL; }"
fi
PAR=$($H eval "global \$wpdb; echo (int) \$wpdb->get_var( \$wpdb->prepare( \"SELECT MAX(c) FROM ( SELECT COUNT(*) c FROM {\$wpdb->prefix}svmp_attempts WHERE site_id = %s AND batch_ref <> '' AND item_count > 0 GROUP BY started_at ) t\", '$SITE_B' ) );")
[ "${PAR:-0}" -ge 2 ] && pass "two requests in flight at once" || fail "no parallel requests seen ($PAR)"

$H svmp lanes list --format=json | php -r '$l=json_decode(stream_get_contents(STDIN),true); exit( count($l) >= 2 ? 0 : 1 );' && pass "wp svmp lanes list" || fail "lanes list"
[ "$($H svmp queue list --status=needs_admin --format=count)" = 0 ] && pass "wp svmp queue list: nothing needs an admin" || fail "deliveries need an admin"

echo "Initial sync job"
# Products made while the relationship is paused never reach B; B already has one of them (same SKU)
# from before the plugin was installed (no sync identity).
$H svmp relationships set "$REL" --status=paused >/dev/null
$N eval 'foreach ( array( "E2E-JOB-1", "E2E-JOB-2", "E2E-JOB-LINK" ) as $sku ) { $p = new WC_Product_Simple(); $p->set_props( array( "name" => "Job " . $sku, "regular_price" => "12.00", "sku" => $sku, "status" => "publish" ) ); $p->save(); }' >/dev/null
$N svmp worker --once >/dev/null; $H svmp worker --once >/dev/null
$B eval 'Svmpforge\ProductSync\Core\ApplyContext::run( function () { $p = new WC_Product_Simple(); $p->set_props( array( "name" => "B own listing", "regular_price" => "99.00", "sku" => "E2E-JOB-LINK", "status" => "publish" ) ); $p->save(); } );' >/dev/null
LINKB=$($B eval 'echo wc_get_product_id_by_sku( "E2E-JOB-LINK" );')
$H svmp relationships set "$REL" --status=active --yes >/dev/null
DRY=$($H svmp jobs start initial_sync --source="$SITE" --to="$SITE_B" --dry-run 2>&1 | grep -o 'job_[0-9A-Z]\{26\}' | head -1)
for i in $(seq 1 4); do $H svmp worker --once >/dev/null; done
DRYOUT=$($H svmp jobs get "$DRY" 2>&1)
echo "$DRYOUT" | grep -q "would create 3, link 1" && pass "dry run: would create 3, link 1 (nothing written)" || fail "dry run: $(echo "$DRYOUT" | grep 'dry run')"
JOB=$($H svmp jobs run "$DRY" 2>&1 | grep -o 'job_[0-9A-Z]\{26\}' | head -1)
[[ "$JOB" =~ ^job_ ]] && pass "initial sync job $JOB queued from the dry run" || fail "jobs run"
for i in $(seq 1 10); do $H svmp worker --once >/dev/null; JS=$($H svmp jobs list --format=json | php -r '$j=json_decode(stream_get_contents(STDIN),true); echo $j[0]["state"] ?? "";'); [ "$JS" = completed ] && break; done
[ "$JS" = completed ] && pass "job completed" || { fail "job state $JS"; $H svmp jobs get "$JOB"; }
[ "$($B eval 'echo count( wc_get_products( array( "sku" => "E2E-JOB-", "limit" => -1, "status" => "any", "return" => "ids" ) ) );')" = 3 ] && pass "3 job products on B, none duplicated" || fail "B has $($B eval 'echo count( wc_get_products( array( "sku" => "E2E-JOB-", "limit" => -1, "status" => "any", "return" => "ids" ) ) );') job products"
[ "$($B eval "echo get_post_meta( $LINKB, '_svmp_role', true ) . '|' . wc_get_product( $LINKB )->get_name();")" = "copy|Job E2E-JOB-LINK" ] && pass "B's existing product linked by SKU and updated from A" || fail "linked product: $($B eval "echo get_post_meta( $LINKB, '_svmp_role', true ) . '|' . wc_get_product( $LINKB )->get_name();")"
[ -n "$($B eval 'echo wc_get_product_id_by_sku( "E2E-1" ) ?: "";')" ] && pass "product made before the relationship existed reached B" || fail "E2E-1 missing on B"
LINKED=$($H svmp jobs get "$JOB" --format=json | php -r '$j=json_decode(stream_get_contents(STDIN),true); echo $j["targets"][0]["checkpoint"]["link"]["linked"] ?? "?";')
[ "$LINKED" = 1 ] && pass "job counted 1 link" || fail "linked count $LINKED"
JOBOUT=$($H svmp jobs get "$JOB" 2>&1)
echo "$JOBOUT" | grep -q "verify: checked [1-9][0-9]*, behind 0, missing 0" && pass "verify phase compared B with the Hub: nothing behind or missing" || fail "verify: $(echo "$JOBOUT" | grep verify)"
PROGOUT=$($H svmp jobs progress "$JOB" 2>&1)
echo "$PROGOUT" | grep -q "completed/done  100.0 %" && pass "wp svmp jobs progress: 100 %" || fail "progress: $PROGOUT"

echo "Deletion policy (default mirror_trash)"
DA=$($N eval 'echo wc_get_products( array( "sku" => "E2E-BULK-1", "limit" => 1, "return" => "ids" ) )[0];')
DG=$($N eval "echo get_post_meta( $DA, '_svmp_gpid', true );")
DB=$($B eval "global \$wpdb; echo (int) \$wpdb->get_var( \"SELECT local_id FROM {\$wpdb->prefix}svmp_local_map WHERE gid = '$DG'\" );")
$B eval "wp_update_post( array( 'ID' => $DB, 'post_status' => 'publish' ) );" >/dev/null
$N eval "wp_trash_post( $DA );" >/dev/null
$N svmp worker --once >/dev/null; $H svmp worker --once >/dev/null
[ "$($B eval "echo get_post_status( $DB );")" = trash ] && pass "trash on A: copy on B trashed" || fail "B status after trash: $($B eval "echo get_post_status( $DB );")"
$N eval "wp_untrash_post( $DA );" >/dev/null
$N svmp worker --once >/dev/null; $H svmp worker --once >/dev/null
[ "$($B eval "echo get_post_status( $DB );")" = publish ] && pass "restore on A: copy on B back to its status" || fail "B status after restore: $($B eval "echo get_post_status( $DB );")"

if [ "${SVMP_E2E_UI_PAIR:-0}" = "1" ]; then
	echo "Sync products from the browser (the Hub's own catalogue, no worker)"
	HUBPROD=$($H wc product create --name="Hub own product" --sku=E2E-HUBSELF --regular_price=33.00 --status=publish --user=admin --porcelain 2>/dev/null)
	[ -n "$HUBPROD" ] && pass "product created on the hub itself" || fail "could not create a hub product"
	node "$PLUGIN_DIR/dev/e2e/sync-smoke.js" http://127.0.0.1:8081 "E2E store_b" "${SVMP_E2E_SHOTS:-$ROOT/shots}" && pass "sync form, confirmation and live progress in the browser" || fail "browser sync flow"
	ONB=$($B eval "echo (int) wc_get_product_id_by_sku('E2E-HUBSELF');")
	[ "${ONB:-0}" -gt 0 ] && pass "the hub's own product arrived on store B" || fail "hub product not on store B"
	[ "$($B eval "echo wc_get_product( wc_get_product_id_by_sku('E2E-HUBSELF') )->get_regular_price();")" = "33.00" ] && pass "with its price" || fail "price on B"
	[ "$($H eval 'echo Svmpforge\ProductSync\Plugin::instance()->roles->role()->value;')" = "hub_node" ] && pass "the hub joined its own network as a store" || fail "hub role after joining"
fi

echo "Hygiene"
SECRETS=$(mysqlx -N "svmp_e2e_hub" -e "SELECT CONCAT_WS(' ', action, context, before_value, after_value) FROM wp_svmp_audit_log" | grep -cE 'SVMP-[0-9A-Z]{4}-|v1:[A-Za-z0-9+/]{40}' || true)
[ "$SECRETS" = 0 ] && pass "no secrets in the hub audit log" || fail "secrets found in the audit log"

echo "Reset everything, then start over"
COUNT_A='echo count( wc_get_products( array( "limit" => -1, "return" => "ids" ) ) );'
PRODUCTS_A=$($N eval "$COUNT_A")
if [ "${SVMP_E2E_UI_PAIR:-0}" = "1" ]; then
	node "$PLUGIN_DIR/dev/e2e/reset-smoke.js" http://127.0.0.1:8081 "${SVMP_E2E_SHOTS:-$ROOT/shots}" && pass "reset from the hub's Settings in the browser" || fail "browser reset"
else
	$H svmp reset --yes >/dev/null && pass "wp svmp reset on the hub" || fail "hub reset"
fi
for s in hub node store_b; do
	[ "$($WP --path="$ROOT/$s" eval 'echo Svmpforge\ProductSync\Plugin::instance()->roles->role()->value;')" = unconfigured ] && pass "$s: Product Sync reset to not set up" || fail "$s is still set up after the reset"
done
LEFT=$(mysqlx -N svmp_e2e_store_b -e "SELECT (SELECT COUNT(*) FROM wp_svmp_inbox) + (SELECT COUNT(*) FROM wp_svmp_local_map) + (SELECT COUNT(*) FROM wp_svmp_node_log) + (SELECT COUNT(*) FROM wp_postmeta WHERE meta_key LIKE '\\_svmp\\_%')")
[ "$LEFT" = 0 ] && pass "store B: queues, logs and product sync IDs deleted" || fail "store B kept $LEFT sync rows"
[ "$($N eval "$COUNT_A")" = "$PRODUCTS_A" ] && pass "store A kept all its $PRODUCTS_A products" || fail "products changed on store A"
$N svmp role node >/dev/null
$H svmp role hub >/dev/null
CODE=$($N svmp pair code --expected-hub=http://127.0.0.1:8081 | sed -n 1p)
$H svmp sites add http://127.0.0.1:8082 --code="$CODE" >/dev/null && $N svmp worker --once >/dev/null
[ "$($H svmp sites list --format=json | php -r '$s=json_decode(stream_get_contents(STDIN),true); echo $s[0]["status"] ?? "";')" = active ] && pass "store A connects again after the reset" || fail "store A could not connect again"
# Ignored noise: WooCommerce core's early-textdomain notice, and update checks that cannot reach
# WordPress.org from the test sandbox (browser admin page views trigger both).
ERRORS=$(cat "$ROOT"/*-debug.log 2>/dev/null | grep -v "_load_textdomain_just_in_time" | grep -v "connection to WordPress.org" | grep -c "PHP " || true)
[ "$ERRORS" = 0 ] && pass "no PHP notices, warnings or errors" || { fail "PHP messages logged"; grep -h "PHP " "$ROOT"/*-debug.log | grep -v "_load_textdomain_just_in_time" | grep -v "connection to WordPress.org" | head -5; }

[ "$FAIL" = 0 ] && echo "All end-to-end checks passed." || { echo "End-to-end checks FAILED."; exit 1; }
