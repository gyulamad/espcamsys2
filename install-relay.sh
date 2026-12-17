#!/usr/bin/env bash
# Install the ESP-CAM Node.js relay on Raspberry Pi OS / Debian.
set -euo pipefail

REPO_URL="https://github.com/gyulamad/espcamsys2.git"
BRANCH="develop"
INSTALL_DIR="/opt/camrelay"
SERVICE="/etc/systemd/system/camrelay.service"

if [[ $EUID -ne 0 ]]; then
  echo "Run with: sudo bash install-relay.sh"
  exit 1
fi

echo "== Installing relay prerequisites =="
apt-get update
apt-get install -y ca-certificates curl git ffmpeg python3

if ! command -v node >/dev/null 2>&1; then
  echo "Installing Node.js LTS..."
  curl -fsSL https://deb.nodesource.com/setup_lts.x | bash -
  apt-get install -y nodejs
fi

echo "== Downloading repository =="
TMP_DIR="$(mktemp -d)"
trap 'rm -rf "$TMP_DIR"' EXIT
git clone --depth 1 --branch "$BRANCH" "$REPO_URL" "$TMP_DIR/repo"

if [[ ! -f "$INSTALL_DIR/config.js" ]]; then
  install -d "$INSTALL_DIR"
  cp -a "$TMP_DIR/repo/nodejs/camera-relay/." "$INSTALL_DIR/"
  cp "$INSTALL_DIR/example.config.js" "$INSTALL_DIR/config.js"

  CAM_KEY="$(openssl rand -hex 24)"
  CONTROL_KEY="$(openssl rand -hex 24)"
  export CAM_KEY CONTROL_KEY
  python3 - "$INSTALL_DIR/config.js" <<'PY'
import os, pathlib, sys
p = pathlib.Path(sys.argv[1])
s = p.read_text()
s = s.replace("camKey: 'change-me'", "camKey: '" + os.environ["CAM_KEY"] + "'")
s = s.replace("controlKey: ''", "controlKey: '" + os.environ["CONTROL_KEY"] + "'")
p.write_text(s)
PY
  chmod 600 "$INSTALL_DIR/config.js"
  echo
  echo "IMPORTANT: Camera API key (configure the same API_KEY on every ESP32-CAM):"
  echo "$CAM_KEY"
  echo
  echo "Dashboard control key (the dashboard installer can read it from $INSTALL_DIR/config.js):"
  echo "$CONTROL_KEY"
else
  echo "Existing $INSTALL_DIR/config.js found; keeping it and its keys."
  cp -a "$TMP_DIR/repo/nodejs/camera-relay/." "$INSTALL_DIR/"
fi

if ! id camrelay >/dev/null 2>&1; then
  useradd --system --no-create-home --shell /usr/sbin/nologin camrelay
fi

# Apache error-log viewing on Raspberry Pi OS is granted through the adm group.
if getent group adm >/dev/null; then
  usermod -aG adm camrelay
fi

chown -R camrelay:camrelay "$INSTALL_DIR"
chmod 600 "$INSTALL_DIR/config.js"

echo "== Installing Node dependencies =="
runuser -u camrelay -- sh -c "cd '$INSTALL_DIR' && npm install --omit=dev"

cat > "$SERVICE" <<'UNIT'
[Unit]
Description=ESP32-CAM camera relay
After=network.target

[Service]
Type=simple
WorkingDirectory=/opt/camrelay
ExecStart=/usr/bin/node server.js
Restart=on-failure
RestartSec=3
User=camrelay
Group=camrelay

[Install]
WantedBy=multi-user.target
UNIT

systemctl daemon-reload
systemctl enable --now camrelay

echo
echo "== Relay installation finished =="
systemctl --no-pager --full status camrelay || true
echo
echo "Relay HTTP: http://127.0.0.1:8080"
echo "Relay TCP push port: 8081; UDP discovery: 8082"
echo "Check status with:"
echo "  curl -H 'X-Control-Key: YOUR_CONTROL_KEY' http://127.0.0.1:8080/status"
echo "Logs: sudo journalctl -u camrelay -f"
echo
echo "Do NOT forward ports 8080/8081 to the internet."
