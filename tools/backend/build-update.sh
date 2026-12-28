#!/bin/sh
# QUELLE und ZIEL kommen aus dem Aufruf; Vollpakete beider Versionen müssen archiviert sein.
set -eu
if [ "$#" -ne 2 ]; then echo 'Aufruf: build-update.sh QUELLE ZIEL' >&2; exit 2; fi
project_root=$(CDPATH= cd -- "$(dirname -- "$0")/../.." && pwd)
backend="$project_root/code/backend"
exec python3 "$backend/tools/build/build-backend-release.py" range-build "$2" --from-version "$1"
