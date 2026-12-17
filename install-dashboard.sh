#!/usr/bin/env bash
# Install the PHP dashboard on the same Raspberry Pi as the relay.
set -euo pipefail

REPO_URL="https://github.com/gyulamad/espcamsys2.git"
BRANCH="develop"
REPO_DIR="/opt/espcamsys2"
DASH_DIR="/var/www/html/camdash"

if [[ $EUID -ne 0 ]]; then
  echo "Run with: sudo bash install-dashboard.sh"
  exit 1
fi

echo "== Installing Apache and PHP =="
apt-get update
apt-get install -y apache2 php libapache2-mod-php git curl
a2enmod headers
systemctl enable --now apache2

echo "== Downloading dashboard files =="
TMP_DIR="$(mktemp -d)"
trap 'rm -rf "$TMP_DIR"' EXIT
git clone --depth 1 --branch "$BRANCH" "$REPO_URL" "$TMP_DIR/repo"

if [[ -d "$REPO_DIR/.git" ]]; then
  git -C "$REPO_DIR" fetch origin "$BRANCH"
  git -C "$REPO_DIR" checkout "$BRANCH"
  git -C "$REPO_DIR" reset --hard "origin/$BRANCH"
else
  rm -rf "$REPO_DIR"
  mkdir -p "$(dirname "$REPO_DIR")"
  cp -a "$TMP_DIR/repo" "$REPO_DIR"
fi

cd "$REPO_DIR"

if [[ ! -f "$DASH_DIR/config.php" ]]; then
  install -d "$DASH_DIR"
  cp php/cameras/example.config.php "$DASH_DIR/config.php"
  chmod 600 "$DASH_DIR/config.php"
  echo
  echo "A dashboard config template was created at:"
  echo "  $DASH_DIR/config.php"
  echo
  echo "Opening it now. Set auth_user, auth_pass, relay_control_key, and your camera list."
  echo "relay_control_key MUST exactly match controlKey in /opt/camrelay/config.js."
  echo "For this same Pi, keep relay_url as http://127.0.0.1:8080"
  "${EDITOR:-nano}" "$DASH_DIR/config.php"
else
  echo "Existing dashboard config found; leaving it unchanged."
fi

if [[ ! -f "$DASH_DIR/config.php" ]]; then
  echo "ERROR: dashboard config.php is missing."
  exit 1
fi

# Deploy the dashboard using the repository's own deployment script.
./deploy.sh

# Install the repository-provided Apache directory protections.
install -m 644 apache/camdash-protect.conf /etc/apache2/conf-available/camdash-protect.conf
install -m 644 apache/camdash-hardening.conf /etc/apache2/conf-available/camdash-hardening.conf
a2enconf camdash-protect camdash-hardening

apache2ctl configtest
systemctl reload apache2

PI_IP="$(hostname -I | awk '{print $1}')"
echo
echo "== Dashboard installation finished =="
echo "Open: http://${PI_IP}/camdash/"
echo "The dashboard uses Apache on port 80 and the relay at 127.0.0.1:8080."
echo "If you add or rename cameras, edit $DASH_DIR/config.php or use dashboard settings."
echo "Do not expose relay ports 8080/8081 to the internet."
