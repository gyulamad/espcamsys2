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
apt-get install -y ca-certificates curl git ffmpeg python3 python3-opencv python3-numpy openssl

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
  unset CAM_KEY CONTROL_KEY
  echo
  echo "Two random keys were generated and stored in $INSTALL_DIR/config.js (mode 600)."
  echo "They are NOT printed here, so they cannot leak into terminal scrollback or pasted logs."
  echo "Show them only when you need them:"
  echo "  sudo grep -E 'camKey|controlKey' $INSTALL_DIR/config.js"
  echo "  camKey     -> configure the same API_KEY on every ESP32-CAM"
  echo "  controlKey -> used by the dashboard (relay_control_key in its config.php)"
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
# The camrelay system user has no home directory, so npm cannot create ~/.npm
# (EACCES: mkdir '/home/camrelay'). Give npm a throw-away HOME and cache instead.
NPM_HOME="$(mktemp -d)"
chown camrelay:camrelay "$NPM_HOME"
trap 'rm -rf "$TMP_DIR" "$NPM_HOME"' EXIT
runuser -u camrelay -- env HOME="$NPM_HOME" npm_config_cache="$NPM_HOME/.npm" \
  npm_config_update_notifier=false \
  sh -c "cd '$INSTALL_DIR' && npm install --omit=dev --no-audit --no-fund"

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

echo "== Installing the person detector model =="
# The model is not in the repository. Keep an installed one; otherwise copy the file named by
# PERSON_MODEL, or export it. A failure here must not fail the relay installation.
MODEL="$INSTALL_DIR/models/person.onnx"

# Proves the system OpenCV (the one the relay uses) can load and run the model.
check_model() {
  python3 - "$1" <<'PY'
import sys, cv2, numpy as np
net = cv2.dnn.readNetFromONNX(sys.argv[1])
net.setInput(np.zeros((1, 3, 640, 640), np.float32))
net.forward()
PY
}

# Runs in a subshell so its cleanup trap and "set -e" stay local.
export_model() (
  set -e
  [[ "$(uname -m)" == "aarch64" || "$(uname -m)" == "x86_64" ]] || { echo "Model export needs a 64-bit system."; exit 1; }
  # /var/tmp, not /tmp: /tmp is held in RAM on Debian 13 and is too small for PyTorch.
  free_kb="$(df -Pk /var/tmp | awk 'NR==2 {print $4}')"
  (( free_kb >= 3000000 )) || { echo "Model export needs about 3 GB free in /var/tmp."; exit 1; }
  apt-get install -y python3-venv
  work="$(mktemp -d /var/tmp/yolo-export.XXXXXX)"
  trap 'rm -rf "$work"' EXIT
  chown camrelay:camrelay "$work"
  cd "$work"
  as_relay() { runuser -u camrelay -- env HOME="$work" TMPDIR="$work" PIP_NO_CACHE_DIR=1 "$@"; }
  as_relay python3 -m venv venv
  # CPU-only PyTorch: the default ARM package pulls in gigabytes of NVIDIA libraries.
  # PIP_CONFIG_FILE=/dev/null keeps piwheels out of this step.
  as_relay PIP_CONFIG_FILE=/dev/null venv/bin/pip install torch torchvision \
    --index-url https://download.pytorch.org/whl/cpu
  as_relay venv/bin/pip install ultralytics==8.4.254 onnx
  as_relay venv/bin/yolo export model=yolo11n.pt format=onnx imgsz=640 opset=12
  check_model yolo11n.onnx
  install -D -o camrelay -g camrelay -m 644 yolo11n.onnx "$MODEL"
)

install_model() {
  if [[ -f "$MODEL" ]]; then
    echo "Existing $MODEL found; keeping it."
    check_model "$MODEL"
  elif [[ -n "${PERSON_MODEL:-}" ]]; then
    check_model "$PERSON_MODEL" && install -D -o camrelay -g camrelay -m 644 "$PERSON_MODEL" "$MODEL"
  else
    export_model
  fi
}

# Not "if install_model": bash would ignore "set -e" inside the function.
set +e
install_model
MODEL_STATUS=$?
set -e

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

echo
if (( MODEL_STATUS == 0 )); then
  echo "Person detector ready. Switch it on in the dashboard: SETTINGS -> Person check."
else
  echo "WARNING: the relay is installed, but the PERSON DETECTOR is NOT ready (see above)."
  echo "Fix the problem and run this installer again, or supply a model file:"
  echo "  sudo PERSON_MODEL=/path/to/person.onnx bash install-relay.sh"
fi
