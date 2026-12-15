#!/usr/bin/env bash
# One-time setup of a fresh Ubuntu 24.04 server, run as root: bash docker/prod/server-setup.sh
# Installs Docker, a firewall (only SSH, HTTP and HTTPS), automatic security updates, fail2ban and a small swap file.
# It does NOT touch SSH settings: log in with an SSH key from the start, then turn password login off yourself.
set -euo pipefail

apt-get update
DEBIAN_FRONTEND=noninteractive apt-get install -y ca-certificates curl git ufw fail2ban unattended-upgrades

curl -fsSL https://get.docker.com | sh

# Firewall. Docker publishes only ports 80 and 443 (see compose.prod.yaml); the database and Redis stay private.
ufw default deny incoming
ufw default allow outgoing
ufw allow OpenSSH
ufw allow 80/tcp
ufw allow 443/tcp
ufw allow 443/udp
ufw --force enable

systemctl enable --now fail2ban
dpkg-reconfigure -f noninteractive unattended-upgrades

if ! swapon --show | grep -q /swapfile; then
  fallocate -l 2G /swapfile
  chmod 600 /swapfile
  mkswap /swapfile
  swapon /swapfile
  echo '/swapfile none swap sw 0 0' >> /etc/fstab
fi

echo "Done. Next: clone the repo, create .env.production, run docker/prod/deploy.sh"
