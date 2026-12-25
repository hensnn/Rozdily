#!/usr/bin/env bash
# =====================================================================
#  Bystrozrak (Rozdíly) – instalace a aktualizace na serveru s Caddy
#  Instaluje se vedle ostatních webů: vlastní složka a vlastní port,
#  ostatní weby nechá být. Stejný příkaz slouží i k aktualizaci –
#  data, účty, klíč i Caddyfile zůstanou.
#  Spuštění (jako root):
#    bash <(curl -fsSL https://raw.githubusercontent.com/hensnn/Rozdily/main/deploy/install.sh)
#  Jiný port nebo složka:
#    ROZDILY_PORT=8090 ROZDILY_DIR=/var/www/rozdily bash <(curl -fsSL …)
# =====================================================================
set -euo pipefail

WEB="${ROZDILY_DIR:-/var/www/rozdily}"
PORT="${ROZDILY_PORT:-88}"
REPO=https://github.com/hensnn/Rozdily.git
MARK="# --- Rozdily ---"
CF=/etc/caddy/Caddyfile

if [ "$(id -u)" -ne 0 ]; then echo "❌ Spusť mě jako root."; exit 1; fi
if ! command -v caddy >/dev/null 2>&1; then
  echo "❌ Caddy tu není. Nejdřív nainstaluj Caddy, pak spusť tenhle skript znovu."; exit 1
fi

echo "🔎 1/5 Instaluji PHP a rozšíření (gd, sqlite, curl)…"
apt-get update -qq
DEBIAN_FRONTEND=noninteractive apt-get install -y -qq php-fpm php-cli php-gd php-sqlite3 php-curl php-mbstring git curl iproute2 >/dev/null
FPM=$(systemctl list-unit-files 'php*-fpm.service' --no-legend | awk '{print $1}' | sort -V | tail -1)
systemctl reload "$FPM" 2>/dev/null || systemctl restart "$FPM"
sleep 1
SOCK=$(ls /run/php/php*-fpm.sock 2>/dev/null | grep -E 'php[0-9.]+-fpm\.sock$' | sort -V | tail -1 || true)
[ -n "$SOCK" ] || SOCK=/run/php/php-fpm.sock
echo "   PHP běží na $SOCK"

echo "🔎 2/5 Stahuji aplikaci do $WEB…"
if [ -d "$WEB/.git" ]; then
  git -C "$WEB" pull --ff-only
else
  git clone --depth 1 "$REPO" "$WEB"
fi

echo "🔎 3/5 Připravuji úložiště dat…"
# Při aktualizaci zůstane vlastníkem dat ten, komu už patří: na serveru může aplikace běžet
# pod vlastním uživatelem (vlastní PHP pool), a přepsání na www-data by jí vzalo zápis.
OWNER=""
[ -d "$WEB/data" ] && OWNER=$(stat -c %U:%G "$WEB/data")
case "$OWNER" in ""|root:*|UNKNOWN:*|*:UNKNOWN) OWNER=www-data:www-data ;; esac
mkdir -p "$WEB/data" "$WEB/logs"
chown -R "$OWNER" "$WEB/data" "$WEB/logs"
echo "   Data patří uživateli $OWNER."
chmod 750 "$WEB/data" "$WEB/logs"

echo "🔎 4/5 Nastavuji Caddy…"
touch "$CF"
port_busy() { ss -ltnH "( sport = :$1 )" 2>/dev/null | grep -q .; }
BACKUP=""
if grep -qF "$MARK" "$CF"; then
  PORT=$(sed -n "/$MARK/,/{/s/^:\([0-9]\+\) {.*/\1/p" "$CF" | head -1)
  echo "   Caddyfile už aplikaci obsahuje (port $PORT) – nechávám ho být."
else
  if port_busy "$PORT"; then echo "❌ Port $PORT už používá jiná služba. Zvol jiný: ROZDILY_PORT=…"; exit 1; fi
  BACKUP="$CF.zaloha-$(date +%Y%m%d-%H%M%S)"
  cp "$CF" "$BACKUP"
  cat >> "$CF" <<EOF

$MARK
# Bystrozrak – vlastní web na portu $PORT (HTTPS a doménu řeší reverzní proxy)
:$PORT {
	root * $WEB/public
	encode zstd gzip

	@hidden path /.*
	respond @hidden 404

	# PHP jen pro *.php; tvorba obrazu čeká na Gemini, proto delší limit
	@php path *.php
	php_fastcgi @php unix/$SOCK {
		read_timeout 150s
	}
	file_server

	# Po aktualizaci si prohlížeč hned vezme nový JavaScript a styly
	@fresh path / /assets/* /manifest.webmanifest
	header @fresh Cache-Control "no-cache"

	header {
		X-Content-Type-Options nosniff
		X-Frame-Options DENY
		Referrer-Policy same-origin
		-Server
	}
}
EOF
  if ! caddy validate --config "$CF" --adapter caddyfile >/dev/null 2>&1; then
    echo "❌ Caddyfile po úpravě neprošel kontrolou. Vracím zálohu."
    cp "$BACKUP" "$CF"
    exit 1
  fi
  echo "   Přidán blok :$PORT (původní Caddyfile zazálohován jako $BACKUP)."
  id caddy >/dev/null 2>&1 && usermod -aG www-data caddy
  systemctl reload caddy || systemctl restart caddy
  sleep 2
  if ! systemctl is-active --quiet caddy; then
    echo "❌ Caddy se s novým nastavením nespustil. Vracím původní Caddyfile."
    cp "$BACKUP" "$CF"; systemctl restart caddy || true
    exit 1
  fi
fi

echo "🔎 5/5 Kontrola…"
if curl -fsS "http://127.0.0.1:$PORT/api.php?a=boot" | grep -q '"setup"'; then
  echo "   API odpovídá."
else
  echo "❌ API neodpovídá. Pošli výpis: journalctl -u caddy -n 30 --no-pager ; tail -n 30 $WEB/logs/error.log"
  exit 1
fi
if curl -fsS -o /dev/null "http://127.0.0.1:$PORT/"; then
  echo "   Úvodní stránka odpovídá."
else
  echo "❌ Úvodní stránka neodpovídá."; exit 1
fi

IP=$(hostname -I | awk '{print $1}')
echo
echo "✅ Bystrozrak běží na http://$IP:$PORT/"
echo "   1) Otevři ho a HNED si založ účet správce."
echo "      (Dokud správce není, může ho založit kdokoli, kdo stránku otevře první.)"
echo "   2) Ve Správě → Gemini vlož API klíč a stiskni Otestovat klíč."
echo "   3) Pro přístup zvenku nasměruj na http://$IP:$PORT svou reverzní proxy (HTTPS, doména)."
echo "   Data: $WEB/data (databáze rozdily.sqlite, obrazy, šifrovaný klíč) – zálohuj celou složku."
