#!/usr/bin/env bash
# play with broo — 24x7 server setup (Ubuntu/Debian VPS par chalao, sudo rights chahiye)
# Pehle: play-with-broo-server.zip download karke extract karo is folder me:
#   ~/playwithbroo/  (andar PocketMine-MP.phar, plugins/, server.properties dikhne chahiye)
set -e
DIR="$HOME/playwithbroo"
cd "$DIR" || { echo "ERROR: $DIR nahi mila. Pehle zip ko $DIR me extract karo."; exit 1; }
[ -f PocketMine-MP.phar ] || { echo "ERROR: PocketMine-MP.phar nahi mila $DIR me"; exit 1; }

ARCH=$(uname -m)
if [ "$ARCH" = "aarch64" ] || [ "$ARCH" = "arm64" ]; then
  PHPBIN="PHP-8.2-Linux-aarch64-PM5.tar.gz"
else
  PHPBIN="PHP-8.2-Linux-x86_64-PM5.tar.gz"
fi
echo "PHP binary download ho raha hai: $PHPBIN"
curl -L -o php.tar.gz "https://github.com/pmmp/PHP-Binaries/releases/download/pm5-php-8.2-latest/$PHPBIN"
tar xzf php.tar.gz
rm -f php.tar.gz
PHP=$DIR/bin/php/bin/php
[ -x "$PHP" ] || PHP=$DIR/bin/php/php
echo "PHP ready: $PHP"

sudo ufw allow 19132/udp || true
sudo ufw allow 19133/udp || true

sudo tee /etc/systemd/system/playwithbroo.service > /dev/null <<EOF
[Unit]
Description=play with broo Lifesteal SMP
After=network.target

[Service]
Type=simple
User=$USER
WorkingDirectory=$DIR
ExecStart=$PHP PocketMine-MP.phar --no-wizard
Restart=always
RestartSec=5

[Install]
WantedBy=multi-user.target
EOF

sudo systemctl daemon-reload
sudo systemctl enable playwithbroo
sudo systemctl restart playwithbroo
sleep 3
sudo systemctl --no-pager status playwithbroo | head -12
echo ""
echo "24x7 SERVER LIVE ho gaya!"
echo "Naam: play with broo | Port: 19132 UDP | IP: is VPS ka public IP"
echo "Logs: journalctl -u playwithbroo -f"
