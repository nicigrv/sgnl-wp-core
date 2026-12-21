#!/usr/bin/env bash
# Prüft die Seiten über HTTP (PHP-Server) – nach tests/run.php.
set -uo pipefail
WP=${WP_DIR:-/tmp/wp}
DIR=$(cd "$(dirname "$0")" && pwd)
BASE=http://127.0.0.1:8080
FAIL=0
fail() { echo "  FAIL $*"; FAIL=1; }
ok() { echo "  ok   $*"; }

: > /tmp/wp-debug.log

echo "== Seiten"
while read -r u; do
  [ -z "$u" ] && continue
  code=$(curl -s -o /tmp/page.html -w '%{http_code}' "$BASE$u")
  if [ "$code" = "200" ]; then ok "$u → 200"; else fail "$u → $code"; fi
  if grep -qiE 'Fatal error|kritischer Fehler|critical error' /tmp/page.html; then fail "$u enthält eine Fehlermeldung"; fi
done < "$DIR/urls.txt"

echo "== Inhalte"
curl -s "$BASE/" > /tmp/front.html
if grep -q 'fill:var(--wp--preset--color--water)' /tmp/front.html; then ok "Welle hat die Farbe des ersten Abschnitts"; else fail "Welle nicht eingefärbt"; grep -o '<svg class="hero-wave"[^>]*>' /tmp/front.html; grep -o '<body[^>]*>' /tmp/front.html; fi
has() { curl -s "$BASE$1" > /tmp/check.html; grep -qE "$2" /tmp/check.html; }
has / 'sgnl-next__item' && ok "Startseite zeigt die nächsten Termine" || fail "Startseite ohne nächste Termine"
has /terminplan/ 'sgnl-events__filter' && ok "Terminplan mit Kategorie-Filter" || fail "Terminplan ohne Filter"
Y=$(sed -n 's#^/galerie/\([0-9]\{4\}\)/$#\1#p' "$DIR/urls.txt" | head -1)
has "/galerie/$Y/" 'sgnl-albums' && ok "/galerie/$Y/ zeigt die Alben" || fail "/galerie/$Y/ zeigt keine Alben"
has "/galerie/$Y/dlp/" 'wp-lightbox-container|data-wp-interactive' && ok "Album: Bilder vergrößerbar" || fail "Album: keine Lightbox"
read -r OLD NEW < "$DIR/redirect.txt"
out=$(curl -s -o /dev/null -w '%{http_code} %{redirect_url}' "$BASE$OLD")
case "$out" in 301*"$NEW") ok "Alte Galerie-Adresse leitet weiter ($out)";; *) fail "Weiterleitung $OLD: $out";; esac
for pair in "/ /datenbank/" "/index.html /datenbank/" "/trainer.html /datenbank/trainer/" "/admin/ post_type=sgnl_event"; do
  set -- $pair
  out=$(curl -s -o /dev/null -H 'Host: datenbank.example.org' -w '%{http_code} %{redirect_url}' "$BASE$1")
  case "$out" in 301*"$2") ok "datenbank.…$1 → $2";; *) fail "Alte Subdomain $1: $out";; esac
done
curl -s "$BASE/wp-json/sgnl/v1/live" > /tmp/live.json && python3 -c 'import json; d=json.load(open("/tmp/live.json")); assert "events" in d' && ok "Live-JSON gültig" || fail "Live-JSON ungültig"
ct=$(curl -s -o /tmp/terminplan.pdf -w '%{content_type}' "$BASE/?sgnl-terminplan=pdf")
[ "$ct" = "application/pdf" ] && ok "PDF wird ausgeliefert" || fail "PDF Content-Type: $ct"
qpdf --check /tmp/terminplan.pdf > /dev/null && ok "PDF (Website) ist gültig" || fail "PDF (Website) ungültig"
qpdf --check "$DIR/test.pdf" > /dev/null && ok "PDF (70 Termine, mehrseitig) ist gültig" || fail "PDF (mehrseitig) ungültig"

echo "== Kontaktdaten ändern"
KD=$(grep -m1 'kontaktdaten' "$DIR/urls.txt")
curl -s "$BASE$KD" > /tmp/kd.html
T=$(grep -o 'name="sgnl_kd\[t\]" value="[^"]*"' /tmp/kd.html | sed 's/.*value="//;s/"$//')
[ -n "$T" ] && ok "Formular auf $KD" || fail "Formular fehlt auf $KD"
kd_post() { curl -s -o "$1" -w '%{http_code} %{redirect_url}' --data-urlencode "sgnl_kd[t]=$T" "${@:2}" "$BASE$KD"; }
out=$(kd_post /tmp/kd-err.html --data-urlencode 'sgnl_kd[vorname]=Http')
case "$out" in 200*) grep -q 'sgnl-kd__alert' /tmp/kd-err.html && ok "Unvollständig → Fehlerhinweise" || fail "Unvollständig: kein Fehlerhinweis";; *) fail "Unvollständig → $out";; esac
sleep 4
out=$(kd_post /tmp/kd-post.html --data-urlencode 'sgnl_kd[vorname]=Http' --data-urlencode 'sgnl_kd[nachname]=Testmitglied' \
  --data-urlencode 'sgnl_kd[geburtsdatum]=2010-02-03' --data-urlencode 'sgnl_kd[wer]=selbst' --data-urlencode 'sgnl_kd[bereiche][]=telefon' \
  --data-urlencode 'sgnl_kd[mobil]=0170 7654321' --data-urlencode 'sgnl_kd[kontakt_email]=http@example.org' --data-urlencode 'sgnl_kd[datenschutz]=1' --data-urlencode 'sgnl_kd[website]=')
case "$out" in 303*"kontaktdaten=code&vorgang="*"#kontaktdaten") ok "Absenden → Weiterleitung zur Code-Eingabe";; *) fail "Absenden → $out"; grep -o 'sgnl-kd__alert.\{0,300\}' /tmp/kd-post.html;; esac
kd_count() { wp --path="$WP" post list --post_type=sgnl_kontakt --post_status=any --title='Testmitglied, Http' --format=count 2>/dev/null; }
[ "$(kd_count)" = "0" ] && ok "Ohne Code keine Meldung" || fail "Meldung schon vor dem Code gespeichert"
V=$(echo "$out" | sed 's/.*vorgang=//;s/#.*//')
has "$KD?kontaktdaten=code&vorgang=$V" 'one-time-code' && ok "Seite „Code eingeben“" || fail "Code-Seite fehlt"
kd_code() { curl -s -o /dev/null -w '%{http_code} %{redirect_url}' --data-urlencode "sgnl_kd_code[vorgang]=$V" --data-urlencode "sgnl_kd_code[code]=$1" "$BASE$KD?kontaktdaten=code&vorgang=$V"; }
out=$(kd_code 111111)
case "$out" in 200*) ok "Falscher Code → abgelehnt";; *) fail "Falscher Code → $out";; esac
out=$(kd_code 123456) # fester Test-Code, siehe tests/run.php
case "$out" in 303*"kontaktdaten=gesendet#kontaktdaten") ok "Richtiger Code → Danke-Seite";; *) fail "Richtiger Code → $out";; esac
has "$KD?kontaktdaten=gesendet" 'Vielen Dank' && ok "Danke-Seite" || fail "Danke-Seite fehlt"
n=$(kd_count)
[ "$n" = "1" ] && ok "Meldung im Dashboard gespeichert" || fail "Meldung nicht gespeichert ($n)"
qpdf --check "$DIR/kontaktdaten.pdf" > /dev/null && ok "PDF „Änderung der Mitgliedsdaten“ ist gültig" || fail "PDF Datenänderung ungültig"
code=$(curl -s -o /dev/null -w '%{http_code}' "$BASE/wp-admin/admin-post.php?action=sgnl_kd_pdf&id=1")
[ "$code" != "200" ] && ok "PDF ohne Anmeldung nicht abrufbar ($code)" || fail "PDF ohne Anmeldung abrufbar"

echo "== Vereinsdaten (webclub über die eigene Website)"
J=/tmp/wc-cookies.txt; rm -f $J
code=$(curl -s -c $J -b $J -o /tmp/wc.html -w '%{http_code}' "$BASE/vereinsdaten/oeffentlich-ergebnisse-ex.php")
if [ "$code" = "502" ]; then
  echo "  WARN webclub gerade nicht erreichbar – Prüfung übersprungen"
else
  [ "$code" = "200" ] && ok "Ergebnisse-Seite → 200" || fail "Ergebnisse-Seite → $code"
  grep -q 'Ergebnisse' /tmp/wc.html && ok "Inhalt der Ergebnisse-Seite" || fail "Ergebnisse-Seite ohne Inhalt"
  grep -qi 'webclub\.app' /tmp/wc.html && fail "webclub-Adresse in der Seite" || ok "keine webclub-Adresse in der Seite"
  ajax=$(curl -s -c $J -b $J -o /tmp/wc.json -w '%{http_code}' --data-urlencode 'func=oeff/verlist' --data-urlencode 'data={"start":0,"openid":"0","sitetyp":"-ex","listSORT":"0","listCOUNT":"10"}' "$BASE/vereinsdaten/ajax.php")
  [ "$ajax" = "200" ] && grep -q '"list"' /tmp/wc.json && ok "Datenabfrage (Liste der Veranstaltungen)" || { fail "Datenabfrage → $ajax"; head -c 300 /tmp/wc.json; echo; }
  deny=$(curl -s -o /dev/null -w '%{http_code}' --data-urlencode 'func=std/login' "$BASE/vereinsdaten/ajax.php")
  [ "$deny" = "403" ] && ok "Nicht öffentliche Funktionen gesperrt" || fail "std/login → $deny"
  js=$(curl -s -o /dev/null -w '%{http_code} %{content_type}' "$BASE/vereinsdaten/cdn/v1.79/js/jquery.min.js")
  case "$js" in 200*javascript*) ok "Skripte über die eigene Website ($js)";; *) fail "Skript: $js";; esac
  sw=$(curl -s -o /dev/null -w '%{http_code}' "$BASE/oeffentlich-schwimmer-ex.php")
  [ "$sw" = "200" ] && ok "Sprung zur Schwimmerseite" || fail "Schwimmerseite → $sw"
fi

echo "== Seiten-Cache"
curl -s -o /dev/null "$BASE/terminplan/"
curl -s -D /tmp/h2.txt -o /tmp/c2.html "$BASE/terminplan/"
grep -qi '^x-sgnl-cache: HIT-PHP' /tmp/h2.txt && ok "Zweiter Abruf kommt aus dem Cache" || { fail "Kein Cache-Treffer"; cat /tmp/h2.txt; }
grep -q 'SG Neptun Seiten-Cache' /tmp/c2.html && grep -q 'sgnl-events\|sgnl-table\|</html>' /tmp/c2.html && ok "Gecachte Seite ist vollständig" || fail "Gecachte Seite unvollständig"
curl -s -D /tmp/h3.txt -o /dev/null "$BASE/terminplan/?x=1"
grep -qi '^x-sgnl-cache' /tmp/h3.txt && fail "Adresse mit Parameter kam aus dem Cache" || ok "Adressen mit Parameter nie aus dem Cache"
curl -s -D /tmp/h4.txt -o /dev/null -H 'Cookie: wordpress_logged_in_test=1' "$BASE/terminplan/"
grep -qi '^x-sgnl-cache' /tmp/h4.txt && fail "Angemeldet kam aus dem Cache" || ok "Angemeldete nie aus dem Cache"
KDC=$(grep -m1 'kontaktdaten' "$DIR/urls.txt")
curl -s -o /dev/null "$BASE$KDC"; curl -s -D /tmp/h5.txt -o /dev/null "$BASE$KDC"
grep -qi '^x-sgnl-cache' /tmp/h5.txt && fail "Formular „Kontaktdaten ändern“ kam aus dem Cache" || ok "Formular „Kontaktdaten ändern“ nie aus dem Cache"
code=$(curl -s -o /dev/null -w '%{http_code}' "$BASE/gibt-es-nicht-xyz/")
curl -s -D /tmp/h6.txt -o /dev/null "$BASE/gibt-es-nicht-xyz/"
[ "$code" = "404" ] && ! grep -qi '^x-sgnl-cache' /tmp/h6.txt && ok "Fehlerseite (404) nie aus dem Cache" || fail "404: $code"

echo "== PHP-Fehlerprotokoll"
if grep -E 'PHP (Fatal|Parse|Warning|Notice)' /tmp/wp-debug.log; then fail "PHP-Fehler/Warnungen im Protokoll"; else ok "keine PHP-Fehler oder Warnungen"; fi

exit $FAIL
