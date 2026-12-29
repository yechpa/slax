#!/usr/bin/env bash
# Weekly care of the dev server, run as root: install the Ubuntu updates, reboot, then check
# that everything Slax (and, on a shared server, its neighbours) stands on came back, and send
# one Telegram message with the result ("[Dev] ..."). Installed by deploy/dev/BOOTSTRAP.md,
# step 16.
#
#   slax-dev-care                 updates, then the checks and the report (no reboot)
#   slax-dev-care --check         the checks only, nothing is installed (also sends the report)
#   slax-dev-care --reboot        updates, then a reboot (what slax-dev-care.timer does, once a
#                                 week at a quiet time); the report waits for the next boot
#   slax-dev-care --after-reboot  the checks and the report, with what --reboot installed (run
#                                 once at boot by slax-dev-care-after-reboot.service)
#
# The reboot happens every week, needed or not: it proves each week that the server comes
# back by itself (LAN guard, k3s, Caddy, NetBird, the other services), at a time nobody uses it.
# CARE_UNITS lists the systemd units that must be active; CARE_URLS adds "name=url" pairs that
# must answer 200 (TLS not verified: liveness only, e.g. a neighbour on an internal CA).
#
# The message carries package names, service names, counts and percentages: never a URL, a
# secret or user data. The bot token and chat id come from the environment (the timer's
# EnvironmentFile /etc/slax-dev-care.env, root only) and never reach a command line (lib.sh).
# A failing step does not stop the run: every check is made, the message says what failed.
# Exit status: 0 when every check passed, 1 otherwise (the unit shows "failed").
set -u -o pipefail

LIB="${SLAX_CARE_LIB:-/usr/local/lib/slax-dev-care/lib.sh}"
SLAX_ENV_LABEL=Dev
# shellcheck source-path=SCRIPTDIR source=../backup/lib.sh
. "$LIB" || { echo "slax-dev-care: cannot read $LIB" >&2; exit 2; }

: "${DEV_HOST:=dev.slax.yechpa.com}"
: "${KUBECTL:=k3s kubectl}"
: "${NAMESPACE:=slax}"
: "${DISK_ALERT_PERCENT:=80}"
: "${DISK_PATHS:=/ /mnt/ssd}"
: "${CARE_UNITS:=k3s netbird slax-lan-guard caddy}"
: "${CARE_URLS:=}"
: "${CARE_STATE:=/var/lib/slax-dev-care/after-reboot}"

MODE=full
case "${1:-}" in
    '') ;;
    --check) MODE=check ;;
    --reboot) MODE=reboot ;;
    --after-reboot) MODE='after-reboot' ;;
    *) echo "usage: slax-dev-care [--check|--reboot|--after-reboot]" >&2; exit 2 ;;
esac

lines=()
problems=0
ok() { lines+=("✅ $1"); }
info() { lines+=("ℹ️ $1"); }
bad() { lines+=("❌ $1"); problems=$((problems + 1)); }

# --- 1. Updates ----------------------------------------------------------------------------
# "Upgradable" is read before and the installed versions after: the report names what really
# changed. Configuration files you edited are kept (force-confold); no question is ever asked.
# --with-new-pkgs: a new kernel is a new package, which a plain "upgrade" keeps back for ever.
# Unlike "dist-upgrade", it never removes a package to get there.
upgrade() {
    local before after changed
    export DEBIAN_FRONTEND=noninteractive NEEDRESTART_MODE=a
    if ! apt-get update -qq >/dev/null 2>&1; then
        bad "apt update failed (network or mirror)"
        return
    fi
    before=$(dpkg-query -W -f '${Package} ${Version}\n' | sort)
    if ! apt-get -y -qq -o Dpkg::Options::=--force-confold -o Dpkg::Options::=--force-confdef \
        --with-new-pkgs upgrade >/dev/null 2>&1; then
        bad "apt upgrade failed: run it by hand to see why"
        return
    fi
    apt-get -y -qq autoremove >/dev/null 2>&1 || true
    after=$(dpkg-query -W -f '${Package} ${Version}\n' | sort)
    changed=$(comm -13 <(printf '%s\n' "$before") <(printf '%s\n' "$after") | cut -d' ' -f1 | sort -u)
    if [ -z "$changed" ]; then
        ok "system up to date, nothing to install"
    else
        local count names
        count=$(printf '%s\n' "$changed" | wc -l)
        names=$(printf '%s\n' "$changed" | head -n 12 | paste -sd' ')
        [ "$count" -le 12 ] || names="$names ... ($count in all)"
        ok "updates installed: $names"
    fi
}

case "$MODE" in
    full) upgrade ;;
    reboot)
        # The updates' lines wait for the next boot; the report is sent once everything is back.
        upgrade
        install -d -m 0700 "$(dirname "$CARE_STATE")"
        printf '%s\n' "${lines[@]}" > "$CARE_STATE"
        echo "slax-dev-care: updates done, rebooting"
        systemctl reboot
        exit 0 ;;
    after-reboot)
        if [ -r "$CARE_STATE" ]; then
            while IFS= read -r line; do
                [ -z "$line" ] || lines+=("$line")
                case "$line" in "❌"*) problems=$((problems + 1)) ;; esac
            done < "$CARE_STATE"
            rm -f "$CARE_STATE"
        fi
        ok "weekly reboot done ($(uptime -s))" ;;
esac

if [ -e /var/run/reboot-required ]; then
    info "reboot needed (kernel or core library updated): do it when you can, then check step 4.1"
else
    ok "no reboot needed"
fi

# --- 2. Services ---------------------------------------------------------------------------
for unit in $CARE_UNITS; do
    if systemctl is-active --quiet "$unit"; then ok "$unit running"; else bad "$unit is NOT running"; fi
done

# --- 3. The cluster and the app ------------------------------------------------------------
# shellcheck disable=SC2086 # KUBECTL is a command with its first argument ("k3s kubectl")
kube() { timeout 20 $KUBECTL "$@" 2>/dev/null; }

if nodes=$(kube get nodes --no-headers) && [ -n "$nodes" ]; then
    notready=$(printf '%s\n' "$nodes" | awk '$2 != "Ready"' | wc -l)
    if [ "$notready" -eq 0 ]; then ok "node Ready"; else bad "node not Ready"; fi
else
    bad "the cluster does not answer"
fi

if pods=$(kube -n "$NAMESPACE" get pods --no-headers) && [ -n "$pods" ]; then
    total=$(printf '%s\n' "$pods" | wc -l)
    unhealthy=$(printf '%s\n' "$pods" | awk '$3 != "Running" && $3 != "Completed"' | wc -l)
    if [ "$unhealthy" -eq 0 ]; then ok "slax pods: $total, all running"; else bad "slax pods: $unhealthy of $total not running"; fi
else
    bad "no slax pods found"
fi

# The app, as a person on NetBird reaches it. 200 only: a redirect or an error is a failure.
status=$(curl --silent --max-time 15 --output /dev/null --write-out '%{http_code}' "https://${DEV_HOST}/healthz" || true)
if [ "$status" = 200 ]; then ok "slax answers (200)"; else bad "slax answers ${status:-nothing} instead of 200"; fi

# --- 4. NetBird and the certificate --------------------------------------------------------
if netbird status 2>/dev/null | grep -q '^Management: Connected'; then ok "NetBird connected"; else bad "NetBird not connected"; fi

expiry=$(printf '' | timeout 10 openssl s_client -connect "${DEV_HOST}:443" -servername "$DEV_HOST" 2>/dev/null |
    openssl x509 -noout -enddate 2>/dev/null | cut -d= -f2)
if [ -n "$expiry" ]; then
    days=$(( ($(date -d "$expiry" +%s) - $(date +%s)) / 86400 ))
    if [ "$days" -ge 14 ]; then ok "certificate valid for $days more days"; else bad "certificate expires in $days days (Caddy should have renewed it: journalctl -u caddy)"; fi
else
    bad "certificate not readable"
fi

# --- 4b. Other services that must answer (shared server) ---------------------------------------
for pair in $CARE_URLS; do
    name=${pair%%=*}; url=${pair#*=}
    status=$(curl --silent --insecure --max-time 15 --output /dev/null --write-out '%{http_code}' "$url" || true)
    if [ "$status" = 200 ]; then ok "$name answers (200)"; else bad "$name answers ${status:-nothing} instead of 200"; fi
done

# --- 5. Disks ------------------------------------------------------------------------------
for path in $DISK_PATHS; do
    [ -e "$path" ] || continue
    used=$(df --output=pcent "$path" | tail -n 1 | tr -dc '0-9')
    if [ -z "$used" ]; then bad "disk $path unreadable"; continue; fi
    if [ "$used" -ge "$DISK_ALERT_PERCENT" ]; then bad "disk $path ${used}% used"; else info "disk $path ${used}% used"; fi
done

# --- Report --------------------------------------------------------------------------------
if [ "$problems" -eq 0 ]; then head="Server care done, everything works."; else head="Server care done, $problems problem(s)."; fi
report="$head"
for line in "${lines[@]}"; do report="${report}"$'\n'"${line}"; done
telegram_send "$report" || true
[ "$problems" -eq 0 ]
