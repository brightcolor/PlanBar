#!/usr/bin/env bash
# Deploy der Terminbuchung als Docker-Container auf den Hetzner-VPS.
#
# Läuft auf einem Rechner mit SSH-Schlüssel für den VPS und einem Checkout dieses Repos.
# Einstellungen: deploy/hetzner.sh (Vorlage: deploy/hetzner.example.sh).
#
#   deploy/hetzner-deploy.sh einrichten   Verzeichnis anlegen, .env-Vorlage mit Schlüssel hochladen, Proxy-Netz prüfen
#   deploy/hetzner-deploy.sh              Stand aus DEPLOY_REF (Standard origin/main) ausliefern
#   deploy/hetzner-deploy.sh zurueck      vorherigen Stand wiederherstellen
#   deploy/hetzner-deploy.sh neustart     Container neu erstellen, z. B. nach Änderungen an der .env
#   deploy/hetzner-deploy.sh admin-passwort  Admin-Passwort setzen (Hash in die .env, Neustart, Prüfung)
#   deploy/hetzner-deploy.sh status       Container, Revision und Health anzeigen
#
# Vor jedem Deploy wird die SQLite-Datenbank nach <VPS_ZIEL>/backups/ gesichert (14 Stück bleiben).
# Die .env (Einstellungen, Zugangsdaten) und das Daten-Volume werden vom Deploy nie angefasst.

set -euo pipefail

SKRIPT_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
REPO_DIR="$(cd "$SKRIPT_DIR/.." && pwd)"
EINSTELLUNGEN="$SKRIPT_DIR/hetzner.sh"

if [ ! -f "$EINSTELLUNGEN" ]; then
    echo "Fehlt: $EINSTELLUNGEN" >&2
    echo "Einmalig anlegen: cp deploy/hetzner.example.sh deploy/hetzner.sh und anpassen." >&2
    exit 1
fi
# shellcheck source=/dev/null
source "$EINSTELLUNGEN"
: "${VPS_SSH:?VPS_SSH fehlt in deploy/hetzner.sh}"
: "${VPS_ZIEL:?VPS_ZIEL fehlt in deploy/hetzner.sh}"
DEPLOY_REF="${DEPLOY_REF:-origin/main}"

entfernt() { ssh -o BatchMode=yes "$VPS_SSH" bash -s -- "$VPS_ZIEL" "$@"; }

# Gemeinsame Hilfen auf dem VPS ($1 = Zielverzeichnis)
REMOTE_KOPF='
set -euo pipefail
ZIEL="$1"; shift
compose() { docker compose -p terminbuchung --project-directory "$ZIEL" -f "$ZIEL/app/deploy/docker-compose.yml" "$@"; }
gesund_warten() {
    for _ in $(seq 1 60); do
        s=$(docker inspect -f "{{.State.Health.Status}}" terminbuchung 2>/dev/null || echo fehlt)
        [ "$s" = healthy ] && { echo "Container ist gesund."; return 0; }
        sleep 2
    done
    echo "Container wird nicht gesund (Status: $s). Log:" >&2
    docker logs --tail 40 terminbuchung >&2 || true
    return 1
}
'

befehl="${1:-deploy}"
case "$befehl" in
einrichten)
    entfernt <<REMOTE
$REMOTE_KOPF
mkdir -p "\$ZIEL/backups"
. "\$ZIEL/.env" 2>/dev/null || true
netz="\${PROXY_NETZ:-proxy}"
if docker network inspect "\$netz" >/dev/null 2>&1; then
    echo "Proxy-Netz \$netz vorhanden."
else
    echo "WARNUNG: Docker-Netz \$netz fehlt. Name des Netzes vom nginx Proxy Manager in \$ZIEL/.env als PROXY_NETZ=… eintragen." >&2
    docker network ls >&2
fi
if [ -e "\$ZIEL/.env" ]; then
    echo ".env ist bereits vorhanden, bleibt unverändert."
else
    echo "Noch keine .env – Vorlage wird angelegt."
fi
REMOTE
    if ! ssh -o BatchMode=yes "$VPS_SSH" test -e "$VPS_ZIEL/.env"; then
        # Vorlage hochladen und den Schlüssel gleich auf dem VPS erzeugen (verlässt den Server nicht)
        git -C "$REPO_DIR" show "$DEPLOY_REF:deploy/env.example" | ssh -o BatchMode=yes "$VPS_SSH" \
            "umask 077; cat > '$VPS_ZIEL/.env' && sed -i \"s|^TB_SCHLUESSEL=\$|TB_SCHLUESSEL=\$(openssl rand -base64 32)|\" '$VPS_ZIEL/.env'"
        echo
        echo "Jetzt auf dem VPS $VPS_ZIEL/.env ausfüllen (TB_BASIS_URL, SMTP, TB_EINBETTEN_ERLAUBT). TB_SCHLUESSEL ist schon gesetzt."
        echo "Im Container gibt es kein mail(): Mails gehen nur per SMTP raus."
    fi
    ;;

deploy)
    case "$DEPLOY_REF" in origin/*) git -C "$REPO_DIR" fetch -q origin ;; esac
    rev=$(git -C "$REPO_DIR" rev-parse --short "$DEPLOY_REF")
    echo "Ziel:  $VPS_SSH:$VPS_ZIEL"
    echo "Stand: $DEPLOY_REF ($rev) – $(git -C "$REPO_DIR" log -1 --format=%s "$DEPLOY_REF")"
    read -r -p "Jetzt ausliefern? [j/N] " ok
    case "$ok" in j|J|ja|Ja) ;; *) echo "Abgebrochen."; exit 1 ;; esac

    ssh -o BatchMode=yes "$VPS_SSH" test -e "$VPS_ZIEL/.env" \
        || { echo "Auf dem VPS fehlt $VPS_ZIEL/.env. Zuerst: deploy/hetzner-deploy.sh einrichten" >&2; exit 1; }

    echo "Code hochladen …"
    git -C "$REPO_DIR" archive --format=tar "$DEPLOY_REF" \
        | ssh -o BatchMode=yes "$VPS_SSH" "rm -rf '$VPS_ZIEL/app.neu' && mkdir -p '$VPS_ZIEL/app.neu' && tar -x -C '$VPS_ZIEL/app.neu' && echo '$rev' > '$VPS_ZIEL/app.neu/REVISION'"

    entfernt <<REMOTE
$REMOTE_KOPF
if docker ps -q -f name=^terminbuchung\$ | grep -q .; then
    datei="termine-\$(date +%Y%m%d-%H%M%S).sqlite"
    if docker exec -u www-data terminbuchung php bin/backup.php /tmp/backup.sqlite; then
        docker cp terminbuchung:/tmp/backup.sqlite "\$ZIEL/backups/\$datei" && docker exec terminbuchung rm -f /tmp/backup.sqlite
        chmod 600 "\$ZIEL/backups/\$datei"
        echo "Datenbank gesichert: backups/\$datei"
    fi
    ls -1t "\$ZIEL"/backups/termine-*.sqlite 2>/dev/null | tail -n +15 | xargs -r rm -f
fi
rm -rf "\$ZIEL/app.alt"
[ -d "\$ZIEL/app" ] && mv "\$ZIEL/app" "\$ZIEL/app.alt"
mv "\$ZIEL/app.neu" "\$ZIEL/app"
compose up -d --build
gesund_warten
docker image prune -f >/dev/null
echo "Ausgeliefert: \$(cat "\$ZIEL/app/REVISION")"
REMOTE
    ;;

zurueck)
    read -r -p "Vorherigen Stand wiederherstellen? Die Datenbank bleibt, wie sie ist. [j/N] " ok
    case "$ok" in j|J|ja|Ja) ;; *) echo "Abgebrochen."; exit 1 ;; esac
    entfernt <<REMOTE
$REMOTE_KOPF
[ -d "\$ZIEL/app.alt" ] || { echo "Kein vorheriger Stand vorhanden." >&2; exit 1; }
rm -rf "\$ZIEL/app.neu"
mv "\$ZIEL/app" "\$ZIEL/app.neu"
mv "\$ZIEL/app.alt" "\$ZIEL/app"
mv "\$ZIEL/app.neu" "\$ZIEL/app.alt"
compose up -d --build
gesund_warten
echo "Zurück auf: \$(cat "\$ZIEL/app/REVISION")"
REMOTE
    ;;

neustart)
    entfernt <<REMOTE
$REMOTE_KOPF
compose up -d --force-recreate
gesund_warten
REMOTE
    ;;

admin-passwort)
    # Passwort zweimal verdeckt abfragen; es geht nur über die SSH-Verbindung (stdin), nie über eine Befehlszeile.
    IFS= read -r -s -p "Neues Admin-Passwort: " pw1; echo
    IFS= read -r -s -p "Noch einmal: " pw2; echo
    [ "$pw1" = "$pw2" ] || { echo "Die beiden Eingaben stimmen nicht überein. Nichts geändert." >&2; exit 1; }
    [ "${#pw1}" -ge 10 ] || { echo "Bitte mindestens 10 Zeichen verwenden. Nichts geändert." >&2; exit 1; }
    hash=$(printf '%s' "$pw1" | ssh -o BatchMode=yes "$VPS_SSH" \
        "docker exec -i terminbuchung php -r 'echo password_hash(stream_get_contents(STDIN), PASSWORD_DEFAULT);'")
    case "$hash" in '$2y$'*) ;; *) echo "Hash konnte nicht erzeugt werden (läuft der Container?). Nichts geändert." >&2; exit 1 ;; esac
    # Hash per stdin übergeben, damit die $-Zeichen nirgends von einer Shell ersetzt werden
    printf '%s\n' "$hash" | ssh -o BatchMode=yes "$VPS_SSH" "cd '$VPS_ZIEL' && IFS= read -r h && [ \${#h} -eq 60 ] && \
        if grep -q '^TB_ADMIN_PASSWORT_HASH=' .env; then sed -i \"s|^TB_ADMIN_PASSWORT_HASH=.*|TB_ADMIN_PASSWORT_HASH='\$h'|\" .env; \
        else printf \"TB_ADMIN_PASSWORT_HASH='%s'\\n\" \"\$h\" >> .env; fi"
    echo "Hash in die .env geschrieben, Container wird neu gestartet …"
    entfernt <<REMOTE
$REMOTE_KOPF
compose up -d --force-recreate >/dev/null 2>&1
gesund_warten
REMOTE
    ergebnis=$(printf '%s' "$pw1" | ssh -o BatchMode=yes "$VPS_SSH" \
        "docker exec -i terminbuchung php -r 'echo password_verify(stream_get_contents(STDIN), (string) getenv(\"TB_ADMIN_PASSWORT_HASH\")) ? \"ok\" : \"falsch\";'")
    if [ "$ergebnis" = ok ]; then
        echo "Geprüft: Das neue Passwort passt. Anmeldung unter /admin/ mit Benutzer \"${ADMIN_BENUTZER:-admin}\"."
    else
        echo "FEHLER: Das Passwort passt nach dem Neustart nicht zum Hash im Container." >&2; exit 1
    fi
    ;;

status)
    entfernt <<REMOTE
$REMOTE_KOPF
echo "Revision: \$(cat "\$ZIEL/app/REVISION" 2>/dev/null || echo unbekannt)"
docker ps -a -f name=^terminbuchung\$ --format "{{.Names}}  {{.Status}}  {{.Image}}"
ls -1t "\$ZIEL"/backups/ 2>/dev/null | head -3 | sed "s/^/Backup: /"
REMOTE
    ;;

*)
    echo "Unbekannter Befehl: $befehl (einrichten | deploy | zurueck | neustart | admin-passwort | status)" >&2
    exit 1
    ;;
esac
