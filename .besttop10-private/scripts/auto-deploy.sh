#!/bin/bash
# Pulls new code from GitHub (main) and fixes file ownership, so you never run "git pull" by hand.
# Install once on the VPS as root:
#   crontab -e
#   */10 * * * * bash /home/besttop10things/htdocs/.besttop10-private/scripts/auto-deploy.sh >> /home/besttop10things/deploy.log 2>&1
# Safe to run often: it does nothing when there is no new code, and only fast-forwards (never overwrites your edits).
set -u
SITE_DIR="${SITE_DIR:-/home/besttop10things/htdocs}"
SITE_USER="${SITE_USER:-besttop10things}"
cd "$SITE_DIR" || exit 1
git config --global --add safe.directory "$SITE_DIR" 2>/dev/null
git fetch -q origin main || { echo "$(date '+%F %T') fetch failed"; exit 1; }
[ "$(git rev-parse HEAD)" = "$(git rev-parse origin/main)" ] && exit 0
if ! git merge -q --ff-only origin/main; then
  echo "$(date '+%F %T') could not update: local changes on the server block it (run: git status)"; exit 1
fi
chown -R "$SITE_USER:$SITE_USER" "$SITE_DIR"
# Clear the page cache so visitors get the new version (CloudPanel Varnish listens on 6081; ignored if not available).
curl -s -o /dev/null -X PURGE -H "Host: www.besttop10things.com" http://127.0.0.1:6081/ 2>/dev/null
command -v clpctl >/dev/null && clpctl varnish-cache:purge --purge=all --domainName=www.besttop10things.com >/dev/null 2>&1
echo "$(date '+%F %T') updated to $(git log -1 --format='%h %s')"
