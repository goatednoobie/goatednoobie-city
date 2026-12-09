#!/bin/bash
# GoatedNoobie City - one-time VPS setup (Ubuntu). Safe to run again.
# Installs: nginx + PHP-FPM (site + sign-in API), Node (live visitors server),
# auto-deploy from GitHub every minute, and HTTPS as soon as the domain points here.
set -u
export DEBIAN_FRONTEND=noninteractive
REPO=https://github.com/goatednoobie/goatednoobie-city.git
BASE=/var/www/gn
SITE=$BASE/site
DOMAIN=goatednoobie.live
log(){ echo "[gn-setup $(date -u +%H:%M:%S)] $*"; }

log "packages"
apt-get update -y
apt-get install -y nginx php-fpm php-sqlite3 php-curl php-mbstring php-xml git nodejs npm certbot python3-certbot-nginx ufw curl

log "firewall"
ufw allow OpenSSH >/dev/null; ufw allow 'Nginx Full' >/dev/null; ufw --force enable

log "code"
mkdir -p $BASE
if [ ! -d $SITE/.git ]; then git clone --depth 50 $REPO $SITE; else git -C $SITE fetch -q origin main && git -C $SITE reset -q --hard origin/main; fi
mkdir -p $BASE/gn-data && chown www-data:www-data $BASE/gn-data && chmod 750 $BASE/gn-data
if [ ! -f $BASE/gn-config.php ]; then cp $SITE/gn-config.sample.php $BASE/gn-config.php; fi
chown root:www-data $BASE/gn-config.php && chmod 640 $BASE/gn-config.php

log "live server"
id gnlive >/dev/null 2>&1 || useradd --system --no-create-home --shell /usr/sbin/nologin gnlive
(cd $SITE/server && npm install --omit=dev --no-audit --no-fund)
IP=$(hostname -I | awk '{print $1}')
cat > /etc/systemd/system/gn-live.service <<EOF
[Unit]
Description=GoatedNoobie City live visitors
After=network.target
[Service]
User=gnlive
WorkingDirectory=$SITE/server
Environment=PORT=8787
Environment=HOST=127.0.0.1
Environment=ORIGINS=https://$DOMAIN,https://www.$DOMAIN,http://$DOMAIN,http://www.$DOMAIN,http://$IP
ExecStart=/usr/bin/node live.js
Restart=always
RestartSec=2
NoNewPrivileges=true
ProtectSystem=strict
ProtectHome=true
PrivateTmp=true
[Install]
WantedBy=multi-user.target
EOF
systemctl daemon-reload && systemctl enable --now gn-live

log "nginx"
SOCK=$(ls /run/php/php*-fpm.sock 2>/dev/null | head -1)
[ -z "$SOCK" ] && { systemctl start "$(systemctl list-unit-files | awk '/php.*-fpm.service/{print $1; exit}')"; sleep 2; SOCK=$(ls /run/php/php*-fpm.sock | head -1); }
cat > /etc/nginx/sites-available/gn <<EOF
server {
  listen 80 default_server;
  listen [::]:80 default_server;
  server_name $DOMAIN www.$DOMAIN _;
  root $SITE;
  index index.html;
  server_tokens off;
  client_max_body_size 2m;
  gzip on; gzip_types text/css application/javascript application/json image/svg+xml;
  location ~ /\.(git|ht) { deny all; }
  location ~ ^/(server|deploy)/ { deny all; }
  location ~ ^/api/_ { deny all; }
  location = /gn-config.sample.php { deny all; }
  location ~ \.php\$ { include snippets/fastcgi-php.conf; fastcgi_pass unix:$SOCK; }
  location /live {
    proxy_pass http://127.0.0.1:8787;
    proxy_http_version 1.1;
    proxy_set_header Upgrade \$http_upgrade;
    proxy_set_header Connection "upgrade";
    proxy_set_header Origin \$http_origin;
    proxy_set_header X-Forwarded-For \$remote_addr;
    proxy_read_timeout 3600s;
  }
  location / { try_files \$uri \$uri/ =404; }
}
EOF
ln -sf /etc/nginx/sites-available/gn /etc/nginx/sites-enabled/gn
rm -f /etc/nginx/sites-enabled/default
nginx -t && systemctl enable --now nginx && systemctl reload nginx

log "auto-deploy"
cat > /usr/local/bin/gn-deploy <<'EOF'
#!/bin/bash
# pull the latest version from GitHub; restart the live server only when its code changed
cd /var/www/gn/site || exit 0
OLD=$(git rev-parse HEAD); git fetch -q origin main || exit 0; NEW=$(git rev-parse origin/main)
[ "$OLD" = "$NEW" ] && exit 0
git reset -q --hard origin/main
if git diff --name-only "$OLD" "$NEW" | grep -q '^server/'; then (cd server && npm install --omit=dev --no-audit --no-fund -q) && systemctl restart gn-live; fi
echo "$(date -u) deployed $NEW"
EOF
chmod 755 /usr/local/bin/gn-deploy

log "https helper"
cat > /usr/local/bin/gn-cert <<'EOF'
#!/bin/bash
# get the HTTPS certificate once the domain points at this server
D=goatednoobie.live; IP=$(hostname -I | awk '{print $1}')
[ -d /etc/letsencrypt/live/$D ] && exit 0
getent ahostsv4 $D | grep -q "$IP" || exit 0
ARGS="-d $D"; getent ahostsv4 www.$D | grep -q "$IP" && ARGS="$ARGS -d www.$D"
certbot --nginx $ARGS --non-interactive --agree-tos --register-unsafely-without-email --redirect && systemctl reload nginx
EOF
chmod 755 /usr/local/bin/gn-cert
cat > /etc/cron.d/gn <<'EOF'
* * * * * root /usr/local/bin/gn-deploy >> /var/log/gn-deploy.log 2>&1
*/5 * * * * root /usr/local/bin/gn-cert >> /var/log/gn-cert.log 2>&1
EOF

log "done: http://$IP/"
