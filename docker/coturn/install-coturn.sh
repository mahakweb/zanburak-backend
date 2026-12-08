#!/usr/bin/env bash
set -euo pipefail

# One-shot Coturn installer for Ubuntu/Debian VPS
SECRET="${1:-$(openssl rand -hex 32)}"
REALM="${2:-turn.zanburak.ir}"

apt-get update -y
apt-get install -y coturn

cat >/etc/turnserver.conf <<EOF
listening-port=3478
tls-listening-port=5349
fingerprint
lt-cred-mech
use-auth-secret
static-auth-secret=${SECRET}
realm=${REALM}
min-port=50000
max-port=50100
no-multicast-peers
no-loopback-peers
no-cli
stale-nonce=600
EOF

sed -i 's/#TURNSERVER_ENABLED=1/TURNSERVER_ENABLED=1/' /etc/default/coturn || true
systemctl enable coturn
systemctl restart coturn

if command -v ufw >/dev/null 2>&1; then
  ufw allow 3478/tcp || true
  ufw allow 3478/udp || true
  ufw allow 5349/tcp || true
  ufw allow 50000:50100/udp || true
fi

echo "Coturn is running!"
echo "Add to backend .env:"
echo "CALL_TURN_URLS=turn:$(curl -s https://api.ipify.org):3478"
echo "CALL_TURN_SECRET=${SECRET}"
