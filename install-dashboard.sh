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
apt-get install -y apache2 php php-cli libapache2-mod-php git curl python3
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

RELAY_CONFIG="/opt/camrelay/config.js"

# Read one line from the person at the terminal (works even when stdin is not the terminal).
if [[ -t 0 ]]; then
  TTY_IN=/dev/stdin
elif [[ -r /dev/tty ]]; then
  TTY_IN=/dev/tty
else
  TTY_IN=""
fi

valid_user() {  # 1-64 chars, no colon, no control characters, not the template value
  local u="$1"
  [[ -n "$u" && ${#u} -le 64 && "$u" != "change-me" && "$u" != *:* && "$u" != *[[:cntrl:]]* ]]
}
valid_pass() {  # 8-200 chars, no control characters, not the template value
  local p="$1"
  [[ ${#p} -ge 8 && ${#p} -le 200 && "$p" != "change-me" && "$p" != *[[:cntrl:]]* ]]
}

if [[ ! -f "$DASH_DIR/config.php" ]]; then
  echo
  echo "== Dashboard login =="
  echo "The dashboard is protected by a username and password (HTTP Basic Auth)."

  # DASH_USER / DASH_PASS in the environment skip the questions (for unattended installs).
  DASH_USER="${DASH_USER:-}"
  DASH_PASS="${DASH_PASS:-}"

  if [[ -z "$DASH_USER" || -z "$DASH_PASS" ]]; then
    if [[ -z "$TTY_IN" ]]; then
      echo "ERROR: no terminal to ask for the dashboard login."
      echo "       Run it from a terminal, or set DASH_USER and DASH_PASS in the environment."
      exit 1
    fi
    while true; do
      read -r -p "Dashboard username [admin]: " DASH_USER <"$TTY_IN" || exit 1
      DASH_USER="${DASH_USER:-admin}"
      valid_user "$DASH_USER" && break
      echo "  Not accepted: 1-64 characters, no colon, and not \"change-me\"."
    done
    while true; do
      read -r -s -p "Dashboard password (at least 8 characters): " DASH_PASS <"$TTY_IN" || exit 1
      echo
      if ! valid_pass "$DASH_PASS"; then
        echo "  Not accepted: 8-200 characters and not \"change-me\"."
        continue
      fi
      read -r -s -p "Repeat the password: " DASH_PASS2 <"$TTY_IN" || exit 1
      echo
      [[ "$DASH_PASS" == "$DASH_PASS2" ]] && break
      echo "  The two passwords differ, try again."
    done
    unset DASH_PASS2
  fi

  valid_user "$DASH_USER" || { echo "ERROR: DASH_USER is not acceptable (1-64 characters, no colon, not change-me)."; exit 1; }
  valid_pass "$DASH_PASS" || { echo "ERROR: DASH_PASS is not acceptable (8-200 characters, not change-me)."; exit 1; }

  # The relay's control key is read from the relay's own config: it must match exactly.
  CONTROL_KEY=""
  if [[ -r "$RELAY_CONFIG" ]]; then
    CONTROL_KEY="$(sed -n "s/^[[:space:]]*controlKey:[[:space:]]*'\([^']*\)'.*/\1/p" "$RELAY_CONFIG" | head -n1)"
  fi
  if [[ -z "$CONTROL_KEY" ]]; then
    echo
    echo "WARNING: no controlKey found in $RELAY_CONFIG (is the relay installed? run install-relay.sh first)."
    echo "         The recording ON/OFF buttons stay disabled until you set the relay control key"
    echo "         on the dashboard's SETTINGS page."
  fi

  echo "== Writing $DASH_DIR/config.php =="
  install -d "$DASH_DIR"
  export DASH_USER DASH_PASS CONTROL_KEY
  TEMPLATE="$REPO_DIR/php/cameras/example.config.php" OUT="$DASH_DIR/config.php" python3 - <<'PY'
import os, re, sys

def php_str(v):
    return "'" + v.replace("\\", "\\\\").replace("'", "\\'") + "'"

s = open(os.environ["TEMPLATE"], encoding="utf-8").read()

def sub1(pattern, repl):
    global s
    s, n = re.subn(pattern, lambda m: repl, s, count=1, flags=re.S)
    if n != 1:
        sys.exit("ERROR: example.config.php changed, could not find: " + pattern)

sub1(r"'auth_user' => 'change-me',", "'auth_user' => " + php_str(os.environ["DASH_USER"]) + ",")
sub1(r"'auth_pass' => 'change-me',", "'auth_pass' => " + php_str(os.environ["DASH_PASS"]) + ",")
sub1(r"'relay_control_key' => '',", "'relay_control_key' => " + php_str(os.environ["CONTROL_KEY"]) + ",")
# Cameras are added later in the browser (dashboard > SETTINGS > Cameras).
sub1(r"'cameras' => \[.*?\n    \],",
     "'cameras' => [],   // add cameras in the browser: SETTINGS > Cameras")

old_umask = os.umask(0o077)
with open(os.environ["OUT"], "w", encoding="utf-8") as f:
    f.write(s)
os.umask(old_umask)
PY
  chmod 600 "$DASH_DIR/config.php"

  # Check that PHP reads back exactly what was meant to be written.
  php -l "$DASH_DIR/config.php" >/dev/null
  if ! php -r '$c = include $argv[1];
      exit(($c["auth_user"] === getenv("DASH_USER") && $c["auth_pass"] === getenv("DASH_PASS")
            && $c["relay_control_key"] === getenv("CONTROL_KEY") && $c["cameras"] === []) ? 0 : 1);' \
      "$DASH_DIR/config.php"; then
    echo "ERROR: the generated config.php does not read back correctly; removing it."
    rm -f "$DASH_DIR/config.php"
    exit 1
  fi
  echo "Login: $DASH_USER (the password you typed; it is stored only in $DASH_DIR/config.php)"
  if [[ -n "$CONTROL_KEY" ]]; then
    echo "Relay control key: copied automatically from $RELAY_CONFIG"
  fi
  unset DASH_PASS CONTROL_KEY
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
echo "Add your cameras in the browser: log in, then SETTINGS > Cameras (id = the camera's CAMERA_ID)."
echo "Do not expose relay ports 8080/8081 to the internet."
