#!/usr/bin/env bash
# Zkouška vydání: nainstaluje sestavené ZIPy do čistého WordPressu v Dockeru a projde web.
# Selže při fatální chybě, nečekaném HTTP kódu, neúplné stránce nebo hlášce PHP z našeho kódu.
#
#   tools/smoke-test.sh elvisek-core.zip elvisek.zip
#
# PHP_VERSION (výchozí 8.5) = verze PHP na produkci. SMOKE_KEEP=1 nechá kontejnery běžet.
# Nemá nic společného s dev/ a neotevírá žádné porty: vlastní síť a kontejnery, po konci se smažou.
set -euo pipefail

PLUGIN_ZIP="${1:?chybí ZIP pluginu}"
THEME_ZIP="${2:?chybí ZIP šablony}"
PHP_VERSION="${PHP_VERSION:-8.5}"
PLUGIN="$(basename "$PLUGIN_ZIP" .zip)"
THEME="$(basename "$THEME_ZIP" .zip)"
ID="${SMOKE_ID:-elvisek-smoke-$$}"
ADMIN_PASS="smoke-$RANDOM$RANDOM$RANDOM"
OUT="$(mktemp)"

cleanup() {
	rm -f "$OUT"
	[ "${SMOKE_KEEP:-}" = 1 ] && { echo "Kontejnery $ID-* běží dál."; return; }
	docker rm -fv "$ID-wp" "$ID-db" >/dev/null 2>&1 || true
	docker volume rm "$ID-www" >/dev/null 2>&1 || true
	docker network rm "$ID" >/dev/null 2>&1 || true
}
trap cleanup EXIT

DB_ENV=(-e WORDPRESS_DB_HOST="$ID-db" -e WORDPRESS_DB_USER=wp -e WORDPRESS_DB_PASSWORD=wp -e WORDPRESS_DB_NAME=wp)
wp() { docker run --rm -i --user 33:33 -e WP_CLI_CACHE_DIR=/tmp/wp-cli --network "$ID" "${DB_ENV[@]}" -v "$ID-www:/var/www/html" "wordpress:cli-php$PHP_VERSION" wp "$@"; }
in_wp() { docker exec -i -u www-data "$ID-wp" "$@"; }

echo "▶ Čistý WordPress, PHP $PHP_VERSION"
docker network create "$ID" >/dev/null
docker volume create "$ID-www" >/dev/null
docker run -d --name "$ID-db" --network "$ID" -e MARIADB_DATABASE=wp -e MARIADB_USER=wp -e MARIADB_PASSWORD=wp \
	-e MARIADB_RANDOM_ROOT_PASSWORD=1 mariadb:10.11 >/dev/null
docker run -d --name "$ID-wp" --network "$ID" "${DB_ENV[@]}" -v "$ID-www:/var/www/html" -e WORDPRESS_DEBUG=1 \
	-e WORDPRESS_CONFIG_EXTRA="define('WP_DEBUG_LOG', true); define('WP_DEBUG_DISPLAY', false); define('DISABLE_WP_CRON', true);" \
	"wordpress:php$PHP_VERSION-apache" >/dev/null
ready=0
for _ in $(seq 60); do
	if docker exec "$ID-db" healthcheck.sh --connect --innodb_initialized >/dev/null 2>&1 \
		&& in_wp test -f wp-config.php; then ready=1; break; fi
	sleep 2
done
[ "$ready" = 1 ] || { echo "✗ WordPress nebo databáze nenaběhly"; exit 1; }

wp core install --url=http://localhost --title=Smoke --admin_user=smoke --admin_password="$ADMIN_PASS" \
	--admin_email=smoke@example.com --skip-email >/dev/null
# Obraz bývá pozadu, produkce se aktualizuje sama: zkoušet na nejnovější verzi.
wp core update >/dev/null
wp core update-db >/dev/null
echo "  WordPress $(wp core version)"

echo "▶ Instalace $PLUGIN a $THEME ze ZIPu"
docker cp "$PLUGIN_ZIP" "$ID-wp:/var/www/html/$PLUGIN.zip" >/dev/null
docker cp "$THEME_ZIP" "$ID-wp:/var/www/html/$THEME.zip" >/dev/null
docker exec "$ID-wp" chmod 644 "$PLUGIN.zip" "$THEME.zip"
wp plugin install "/var/www/html/$PLUGIN.zip" --activate >/dev/null
wp theme install "/var/www/html/$THEME.zip" --activate >/dev/null
docker exec "$ID-wp" rm -f "$PLUGIN.zip" "$THEME.zip"
wp option update permalink_structure '/%postname%/' >/dev/null
wp rewrite flush --hard >/dev/null 2>&1

POST=$(printf '<!-- wp:heading --><h2>Nadpis</h2><!-- /wp:heading --><!-- wp:code --><pre class="wp-block-code"><code>echo 1</code></pre><!-- /wp:code -->' \
	| wp post create - --post_title='Zkušební článek' --post_name=zkusebni-clanek --post_status=publish --porcelain)
wp post create --post_title='S heslem' --post_name=s-heslem --post_content='tajny-text' --post_password=x --post_status=publish >/dev/null

failed=0
fail() { echo "  ✗ $*"; failed=1; }

# check <popis> <čekaný kód> <html|any> <adresa> – stáhne stránku zevnitř kontejneru do $OUT
check() {
	local code
	code=$(in_wp curl -sS -m 60 -b /tmp/smoke-cookies -o /tmp/smoke-out -w '%{http_code}' "http://localhost$4") || code=000
	in_wp cat /tmp/smoke-out >"$OUT" 2>/dev/null || : >"$OUT"
	if [ "$code" != "$2" ]; then fail "$1 ($4): HTTP $code místo $2"
	elif [ ! -s "$OUT" ]; then fail "$1 ($4): prázdná odpověď"
	elif [ "$3" = html ] && ! grep -qi '</html>' "$OUT"; then fail "$1 ($4): stránka není celá"
	elif grep -qE 'wp-die-message|Fatal error' "$OUT"; then fail "$1 ($4): chybová stránka"
	else echo "  ✓ $1"; fi
}

echo "▶ Web"
in_wp touch /tmp/smoke-cookies
check 'Úvodní stránka' 200 html /
check 'Článek' 200 html /zkusebni-clanek/
check 'Článek s heslem' 200 html /s-heslem/
if grep -q tajny-text "$OUT"; then fail 'Článek s heslem ukazuje obsah'; fi
check 'Stránka' 200 html /sample-page/
check 'Rubrika' 200 html /category/uncategorized/
check 'Hledání' 200 html '/?s=nadpis'
check 'Chyba 404' 404 html /neexistuje/
check 'RSS' 200 any /feed/
check 'REST API' 200 any "/wp-json/wp/v2/posts/$POST"
check 'Přihlašovací stránka' 200 html /wp-login.php

echo "▶ Administrace"
in_wp curl -sS -m 60 -c /tmp/smoke-cookies -b 'wordpress_test_cookie=WP%20Cookie%20check' -o /dev/null \
	--data-urlencode log=smoke --data-urlencode "pwd=$ADMIN_PASS" -d testcookie=1 http://localhost/wp-login.php || true
if in_wp grep -q wordpress_logged_in /tmp/smoke-cookies; then echo '  ✓ Přihlášení'; else fail 'Přihlášení se nepovedlo'; fi
check 'Nástěnka' 200 html /wp-admin/
check 'Pluginy' 200 html /wp-admin/plugins.php
check 'Šablony' 200 html /wp-admin/themes.php
check 'Aktualizace' 200 html /wp-admin/update-core.php
check 'Nastavení pluginu' 200 html '/wp-admin/options-general.php?page=ekc-nastaveni'
check 'Údržba webu' 200 html '/wp-admin/tools.php?page=ekc-udrzba'
check 'Editor článku' 200 html "/wp-admin/post.php?post=$POST&action=edit"
check 'Profil' 200 html /wp-admin/profile.php

echo "▶ Hlášky PHP"
in_wp sh -c 'cat wp-content/debug.log 2>/dev/null || true' >"$OUT"
if grep -E "PHP (Fatal|Parse) error|PHP .*wp-content/(plugins/$PLUGIN|themes/$THEME)/" "$OUT"; then fail 'chyby v debug.log'
else echo '  ✓ žádné z našeho kódu'; fi

if [ "$failed" = 0 ]; then echo '✅ Zkouška prošla'; else echo '❌ Zkouška neprošla'; fi
exit "$failed"
