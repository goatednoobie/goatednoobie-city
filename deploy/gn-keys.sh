#!/bin/bash
# Save sign-in keys (Kick / Google / Facebook) into the server config, without opening an editor.
# Run on the VPS as root:   bash /var/www/gn/site/deploy/gn-keys.sh
# The secret is hidden while you paste it and is only written to /var/www/gn/gn-config.php.
set -u
CFG=/var/www/gn/gn-config.php
[ "$(id -u)" = 0 ] || { echo "Please run this as root."; exit 1; }
[ -f "$CFG" ] || cp /var/www/gn/site/gn-config.sample.php "$CFG"

echo "Which sign-in do you want to set up?"
echo "  1) Kick   2) Google   3) Facebook"
read -r -p "Number: " n
case "$n" in 1) P=kick ;; 2) P=google ;; 3) P=facebook ;; *) echo "Cancelled."; exit 1 ;; esac

DEF=""; [ "$P" = kick ] && DEF="01M9BVB63YCJS0X1386PZ68RQ2"
if [ -n "$DEF" ]; then read -r -p "Client ID [$DEF]: " ID; ID=${ID:-$DEF}; else read -r -p "Client ID: " ID; fi
read -r -s -p "Client secret (stays hidden while you paste, then press Enter): " SEC; echo
[ -n "$ID" ] && [ -n "$SEC" ] || { echo "Client ID and secret are both needed. Nothing changed."; exit 1; }

GN_P="$P" GN_ID="$ID" GN_SEC="$SEC" php -r '
  $f = "/var/www/gn/gn-config.php"; $c = include $f; if (!is_array($c)) $c = [];
  $c["base_url"] = $c["base_url"] ?? "https://goatednoobie.live";
  $c[getenv("GN_P")] = ["client_id" => trim(getenv("GN_ID")), "client_secret" => trim(getenv("GN_SEC"))];
  $tmp = $f . ".tmp"; file_put_contents($tmp, "<?php\nreturn " . var_export($c, true) . ";\n"); rename($tmp, $f);'
unset SEC
chown root:www-data "$CFG" && chmod 640 "$CFG"

if curl -fsS https://goatednoobie.live/api/me.php | grep -q "\"$P\""; then
  echo "Done: \"Join with $P\" is now active on goatednoobie.live."
else
  echo "Saved, but the site does not list $P yet. Check the ID and secret and run this again."
fi
