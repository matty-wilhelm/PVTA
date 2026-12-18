#!/usr/bin/env bash
# Copy the sites to DreamHost and set permissions.
#   ./deploy.sh              deploy both sites
#   ./deploy.sh lot26-stop   deploy one site
#
# Set these once (e.g. in ~/.bashrc) or edit the defaults below:
#   export DH_SSH=youruser@yourserver.dreamhost.com
#   export DH_WEBROOT=mattywilhelm.com     # relative to your home folder on the server
set -euo pipefail

DH_SSH="${DH_SSH:?Set DH_SSH, e.g. export DH_SSH=youruser@vps12345.dreamhostps.com}"
DH_WEBROOT="${DH_WEBROOT:-mattywilhelm.com}"   # relative = under your server home folder
SITES=("${@:-morrill-stop lot26-stop}")
cd "$(dirname "$0")"

for site in ${SITES[@]}; do
  [ -f "$site/api.php" ] || { echo "No such site: $site" >&2; exit 1; }
  echo "==> $site -> $DH_SSH:$DH_WEBROOT/$site/"
  # --delete removes files you deleted locally; the server's cache/ is left alone
  rsync -az --delete --exclude 'cache/' "$site/" "$DH_SSH:$DH_WEBROOT/$site/"
  ssh "$DH_SSH" "cd $DH_WEBROOT/$site && find . -type d -exec chmod 755 {} + && find . -type f -exec chmod 644 {} +"
done
echo "Done."
