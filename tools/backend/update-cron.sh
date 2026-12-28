#!/bin/sh
set -eu

if [ "$#" -ne 0 ]; then echo 'Aufruf: update-cron.sh' >&2; exit 2; fi

project_root=$(CDPATH= cd -- "$(dirname -- "$0")/../.." && pwd)
backend="$project_root/code/backend"
cron_dir="$HOME/.local/share/tracking-platform/public-cron"
lock="$cron_dir/config/backend-update/runtime.lock.php"

if [ -L "$cron_dir" ] || [ ! -f "$cron_dir/config/runtime.php" ] || [ ! -f "$lock" ] || [ -L "$lock" ]; then
    echo "Die installierte Cron-Kopie oder ihr Wartungslock fehlt: $cron_dir" >&2
    exit 1
fi

stage=$(mktemp -d "$(dirname -- "$cron_dir")/.public-cron.XXXXXXXX")
trap 'rm -rf -- "$stage"' EXIT
trap 'exit 1' HUP INT TERM
php "$backend/tools/build/build-distribution.php" --confirm-working-tree --output "$stage/backend.zip"
unzip -q "$stage/backend.zip" -d "$stage/app"
php "$stage/app/cron.php" --help >/dev/null

exec 9<"$lock"
flock -x 9
# Keep local configuration and the same lock inode across the exchange.
cp -al --update=none -- "$cron_dir/config/." "$stage/app/config"
for data in storage logs firmware firmware-storage runtime uploads; do
    if [ -e "$cron_dir/$data" ] || [ -L "$cron_dir/$data" ]; then
        cp -al -- "$cron_dir/$data" "$stage/app/"
    fi
done
test "$stage/app/config/backend-update/runtime.lock.php" -ef "$lock"
chmod --reference="$cron_dir" "$stage/app"
mv --exchange --no-copy -T -- "$stage/app" "$cron_dir"

printf 'Cron-Kopie aktualisiert: %s\n' "$cron_dir"
