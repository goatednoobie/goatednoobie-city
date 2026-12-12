#!/bin/bash
# GoatedNoobie City - VPS setup (Ubuntu). Safe to run again.
# nginx + PHP-FPM (site + sign-in API), Node (live visitors), auto-deploy from GitHub every minute,
# HTTPS as soon as the domain points here. Progress is shown at http://SERVER-IP/setup-status.txt
set -u
export DEBIAN_FRONTEND=noninteractive
REPO=https://github.com/goatednoobie/goatednoobie-city.git
BASE=/var/www/gn; SITE=$BASE/site; DOMAIN=goatednoobie.live
ST=/var/www/status; mkdir -p $ST; STATUS=$ST/setup-status.txt; : > $STATUS
log(){ echo "[$(date -u +%H:%M:%S)] $*" | tee -a $STATUS; }

# show progress on port 80 right away, until nginx takes over
cat > /etc/systemd/system/gn-status.service <<EOF
[Unit]
Description=setup status page
[Service]
ExecStart=/usr/bin/python3 -m http.server 80 --directory $ST
EOF
systemctl daemon-reload; systemctl start gn-status
log "setup started"

apt-get update -y >/dev/null 2>&1 && log "apt update ok" || log "apt update FAILED"
for p in nginx php-fpm php-sqlite3 php-curl php-mbstring php-xml git nodejs certbot python3-certbot-nginx; do
  if apt-get install -y -q $p >/dev/null 2>&1; then log "installed $p"; else log "could not install $p"; fi
done

log "code"
mkdir -p $BASE
if [ ! -d $SITE/.git ]; then git clone -q --depth 50 $REPO $SITE && log "cloned repo" || log "clone FAILED"; else git -C $SITE fetch -q origin main && git -C $SITE reset -q --hard origin/main; log "repo updated"; fi
mkdir -p $BASE/gn-data && chown www-data:www-data $BASE/gn-data && chmod 750 $BASE/gn-data
[ -f $BASE/gn-config.php ] || cp $SITE/gn-config.sample.php $BASE/gn-config.php
chown root:www-data $BASE/gn-config.php && chmod 640 $BASE/gn-config.php

log "live server"
id gnlive >/dev/null 2>&1 || useradd --system --no-create-home --shell /usr/sbin/nologin gnlive
IP=$(hostname -I | awk '{print $1}')
cat > /etc/systemd/system/gn-live.service <<EOF
[Unit]
Description=GoatedNoobie City live visitors
After=network.target
StartLimitIntervalSec=0
[Service]
User=gnlive
WorkingDirectory=$SITE/server
Environment=PORT=8787
Environment=HOST=127.0.0.1
Environment=ORIGINS=https://$DOMAIN,https://www.$DOMAIN,http://$DOMAIN,http://www.$DOMAIN,http://$IP
ExecStart=/usr/bin/env node live.js
Restart=always
RestartSec=2
NoNewPrivileges=true
ProtectHome=true
PrivateTmp=true
[Install]
WantedBy=multi-user.target
EOF
systemctl daemon-reload; systemctl enable --now gn-live >/dev/null 2>&1; sleep 2
systemctl is-active --quiet gn-live && log "live server running" || log "live server NOT running: $(journalctl -u gn-live -n 3 --no-pager 2>&1 | tail -3)"

log "nginx"
FPM=$(systemctl list-unit-files 2>/dev/null | awk '/^php[0-9.]*-fpm\.service/{print $1; exit}')
[ -n "$FPM" ] && systemctl enable --now "$FPM" >/dev/null 2>&1
sleep 2; SOCK=$(ls /run/php/php*-fpm.sock 2>/dev/null | head -1); log "php socket: ${SOCK:-none}"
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
  server_tokens off;
  add_header X-Content-Type-Options nosniff always;
  add_header Referrer-Policy strict-origin-when-cross-origin always;
  add_header Content-Security-Policy "frame-ancestors 'self'; object-src 'none'; base-uri 'self'" always;
  add_header Strict-Transport-Security "max-age=31536000" always;
  add_header Permissions-Policy "camera=(), geolocation=(), payment=()" always;
  location ~ /\.(git|ht) { deny all; }
  location ~ ^/(server|deploy)/ { deny all; }
  location ~ ^/api/_ { deny all; }
  location = /gn-config.sample.php { deny all; }
  location = /setup-status.txt { root $ST; }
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
if nginx -t >/dev/null 2>&1; then systemctl stop gn-status; systemctl enable nginx >/dev/null 2>&1; systemctl restart nginx && log "nginx serving the site"; else log "nginx config error: $(nginx -t 2>&1 | tail -2)"; fi

log "auto-deploy + https helpers"
cat > /usr/local/bin/gn-deploy <<'EOF'
#!/bin/bash
cd /var/www/gn/site || exit 0
OLD=$(git rev-parse HEAD); git fetch -q origin main || exit 0; NEW=$(git rev-parse origin/main)
[ "$OLD" = "$NEW" ] && exit 0
git reset -q --hard origin/main
if git diff --name-only "$OLD" "$NEW" | grep -q '^server/'; then systemctl restart gn-live; fi
echo "$(date -u) deployed $NEW"
EOF
cat > /usr/local/bin/gn-cert <<'EOF'
#!/bin/bash
D=goatednoobie.live; IP=$(hostname -I | awk '{print $1}')
[ -d /etc/letsencrypt/live/$D ] && exit 0
getent ahostsv4 $D | grep -q "$IP" || exit 0
ARGS="-d $D"; getent ahostsv4 www.$D | grep -q "$IP" && ARGS="$ARGS -d www.$D"
certbot --nginx $ARGS --non-interactive --agree-tos --register-unsafely-without-email --redirect && systemctl reload nginx && echo "$(date -u) https on" >> /var/www/status/setup-status.txt
EOF
chmod 755 /usr/local/bin/gn-deploy /usr/local/bin/gn-cert
printf '%s\n' '* * * * * root /usr/local/bin/gn-deploy >> /var/log/gn-deploy.log 2>&1' '*/5 * * * * root /usr/local/bin/gn-cert >> /var/log/gn-cert.log 2>&1' > /etc/cron.d/gn
log "DONE"
