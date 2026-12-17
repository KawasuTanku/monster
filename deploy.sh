#!/usr/bin/env bash
#
# deploy.sh — pull the latest Monster app into the Caddy doc root.
#
# Server layout: Caddy serves DEST/web and hands PHP to Monster's own PHP-FPM
# pool, which runs as php_monster (APP_USER). Run this script as root
# (sudo ./deploy.sh).
#
# What it does:
#   1. takes a pre-deploy snapshot of the data with bin/backup.php (live data/
#      itself is never copied, moved or deleted by this script)
#   2. syncs the code to origin/BRANCH:
#        - no DEST dir yet          -> git clone
#        - DEST/.git already there  -> fetch + force-checkout
#        - DEST exists but no .git  -> git init + remote + force-checkout
#      then removes files deleted upstream from web/, src/ and bin/
#   3. builds the autoloader with composer (no plugins, no scripts)
#   4. sets ownership: code is root-owned and read-only to the app user, so a
#      bug in the app cannot rewrite the app; only data/ is writable by it
#   5. reloads PHP-FPM so OPcache picks up the new code
#
# data/ and vendor/ are gitignored, so git never touches them: `checkout -f`
# leaves ignored files alone and `git clean` without -x skips them.
#
# Env overrides (handy for testing):
#   MONSTER_DEST     default /opt/caddy/monster.warpstrand.com
#   MONSTER_REMOTE   default https://github.com/KawasuTanku/monster.git
#   MONSTER_BRANCH   default main
#   APP_USER         the PHP-FPM pool user. Default: whoever owns the live
#                    data/db.sqlite now (so a plain deploy keeps it), else
#                    www-data on a fresh install. Pass it to move data/ to
#                    another user, e.g. APP_USER=php_monster for its own pool.
#   PHP_FPM_SERVICE  default: auto-detect php*-fpm.service
#   COMPOSER         default: COMPOSER env, then /opt/caddy/bin/composer.phar,
#                    then /opt/caddy/composer.phar, then `composer` on PATH,
#                    else a verified download to /opt/caddy/bin/composer.phar
#

set -euo pipefail

REMOTE="${MONSTER_REMOTE:-https://github.com/KawasuTanku/monster.git}"
DEST="${MONSTER_DEST:-/opt/caddy/monster.warpstrand.com}"
BRANCH="${MONSTER_BRANCH:-main}"
# Whoever owns the database now: the snapshot runs as them (the new APP_USER
# can't read a 0600 file it doesn't own yet), and by default the data stays
# theirs, so a plain deploy never hands it back to another pool's user.
CURRENT_OWNER=""
if [[ -f "$DEST/data/db.sqlite" ]]; then
    CURRENT_OWNER="$(stat -c %U "$DEST/data/db.sqlite")"
fi
APP_USER="${APP_USER:-${CURRENT_OWNER:-www-data}}"

die() { echo "ERROR: $*" >&2; exit 1; }
trap 'echo "ERROR: deploy failed at line $LINENO; nothing after that step ran." >&2' ERR

[[ "$(id -u)" -eq 0 ]] || die "run as root (sudo $0)"
id "$APP_USER" >/dev/null 2>&1 || die "app user '$APP_USER' does not exist"
[[ "$APP_USER" != root ]] || die "the app must not run as root (data/db.sqlite is owned by root? pass APP_USER=...)"
[[ "$DEST" == /* && "$DEST" != "/" ]] || die "MONSTER_DEST must be an absolute path other than /"

# Only one deploy at a time.
exec 9>/run/monster-deploy.lock
flock -n 9 || die "another deploy is already running"

# Run git as root against DEST even if an earlier deploy left it owned by the app user.
git_dest() { git -c safe.directory="$DEST" -C "$DEST" "$@"; }

echo "==> Deploying monster ($BRANCH) to $DEST as $APP_USER"
if [[ -n "$CURRENT_OWNER" && "$CURRENT_OWNER" != "$APP_USER" ]]; then
    echo "==> data/ moves from $CURRENT_OWNER to $APP_USER: point the site at $APP_USER's PHP-FPM pool right after this"
fi

# ---- 1. Pre-deploy snapshot ---------------------------------------------------
FRESH=1
if [[ -f "$DEST/data/db.sqlite" ]]; then
    FRESH=0
    if [[ -f "$DEST/vendor/autoload.php" && -f "$DEST/bin/backup.php" ]]; then
        echo "==> Taking pre-deploy snapshot"
        sudo -u "$CURRENT_OWNER" php "$DEST/bin/backup.php" pre-deploy \
            || die "pre-deploy snapshot failed; not deploying (fix it, or back up data/ by hand first)"
    else
        echo "  (warn: no bin/backup.php or vendor/ yet; skipping pre-deploy snapshot)"
    fi
fi

# ---- 2. Sync code ---------------------------------------------------------------
if [[ -d "$DEST/.git" ]]; then
    echo "==> Existing repo found; force-syncing tracked files to origin/$BRANCH"
    git_dest remote set-url origin "$REMOTE" 2>/dev/null || git_dest remote add origin "$REMOTE"
    git_dest fetch -q origin "$BRANCH"
    git_dest checkout -q -f -B "$BRANCH" "origin/$BRANCH"
elif [[ -d "$DEST" ]]; then
    echo "==> Path exists without a repo; initialising git and checking out $BRANCH"
    git_dest init -q
    git_dest remote add origin "$REMOTE"
    git_dest fetch -q origin "$BRANCH"
    git_dest checkout -q -f -B "$BRANCH" "origin/$BRANCH"
else
    echo "==> Fresh deploy; cloning repo"
    git clone -q --branch "$BRANCH" "$REMOTE" "$DEST"
fi

# Remove files that were deleted upstream, but only in the code directories:
# a stale PHP file under web/ would otherwise stay reachable. Ignored paths
# (data/, vendor/) are never touched because -x is not used.
echo "==> Removing files deleted upstream (web/ src/ bin/)"
git_dest clean -q -fd -- web src bin

# ---- 3. Composer autoloader ---------------------------------------------------
if [[ -n "${COMPOSER:-}" ]]; then
    COMPOSER_BIN="$COMPOSER"
elif [[ -x /opt/caddy/bin/composer.phar ]]; then
    COMPOSER_BIN="/opt/caddy/bin/composer.phar"
elif [[ -x /opt/caddy/composer.phar ]]; then
    COMPOSER_BIN="/opt/caddy/composer.phar"
elif command -v composer >/dev/null 2>&1; then
    COMPOSER_BIN="$(command -v composer)"
else
    echo "==> Composer not found; downloading and verifying installer"
    TMPD="$(mktemp -d)"
    curl -fsSL https://composer.github.io/installer.sig -o "$TMPD/installer.sig"
    curl -fsSL https://getcomposer.org/installer -o "$TMPD/composer-setup.php"
    EXPECTED="$(tr -d '[:space:]' < "$TMPD/installer.sig")"
    ACTUAL="$(sha384sum "$TMPD/composer-setup.php" | cut -d' ' -f1)"
    if [[ -z "$EXPECTED" || "$EXPECTED" != "$ACTUAL" ]]; then
        rm -rf "$TMPD"
        die "composer installer checksum mismatch; not running it"
    fi
    mkdir -p /opt/caddy/bin
    php "$TMPD/composer-setup.php" --quiet --install-dir=/opt/caddy/bin --filename=composer.phar
    rm -rf "$TMPD"
    COMPOSER_BIN="/opt/caddy/bin/composer.phar"
fi

echo "==> Building autoloader"
# Runs as root because vendor/ is root-owned code. --no-plugins/--no-scripts so
# nothing from composer.json is executed as root.
(cd "$DEST" && COMPOSER_ALLOW_SUPERUSER=1 "$COMPOSER_BIN" install \
    --no-dev --no-interaction --no-plugins --no-scripts --optimize-autoloader --quiet)

# ---- 4. Ownership and permissions --------------------------------------------
echo "==> Setting ownership (code: root, read-only; data/: $APP_USER)"
find "$DEST" -path "$DEST/data" -prune -o -exec chown root:root {} +
find "$DEST" -path "$DEST/data" -prune -o -exec chmod u=rwX,go=rX {} +

mkdir -p "$DEST/data"
chown -R "$APP_USER:$APP_USER" "$DEST/data"
chmod 750 "$DEST/data"
# The live database (and its -wal/-shm side files) holds password hashes and
# the API token: readable by the app user only.
find "$DEST/data" -maxdepth 1 -type f -name 'db.sqlite*' -exec chmod 600 {} +
# Backups hold the business data: readable by the app user only. Also tightens
# any snapshots written before backups were made 0600.
if [[ -d "$DEST/data/backups" ]]; then
    chmod 750 "$DEST/data/backups"
    find "$DEST/data/backups" -type f -name '*.json' -exec chmod 600 {} +
fi

# ---- 5. Reload PHP-FPM --------------------------------------------------------
# OPcache lives in the PHP-FPM workers; a graceful reload makes them pick up the
# new code without dropping in-flight requests. Caddy itself needs no restart.
if command -v systemctl >/dev/null 2>&1; then
    FPM="${PHP_FPM_SERVICE:-$(systemctl list-units --type=service --state=running --no-legend 'php*-fpm.service' | awk '{print $1}' | head -1)}"
    if [[ -n "$FPM" ]]; then
        echo "==> Reloading $FPM"
        systemctl reload "$FPM" || echo "  (warn: reload of $FPM failed; reload it manually)"
    else
        echo "  (warn: no running php*-fpm service found; reload PHP-FPM manually)"
    fi
fi

trap - ERR
if [[ "$FRESH" -eq 1 ]]; then
    cat <<EOF
==> Done (fresh install). The site has no accounts yet and whoever opens /setup
    first becomes admin. Create the admin now instead:
      sudo -u $APP_USER php $DEST/bin/create-admin.php <username>
EOF
else
    echo "==> Done."
fi
