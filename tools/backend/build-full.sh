#!/bin/sh
# Version in code/backend/source/backend-release.json im Feld "version" setzen.
set -eu
if [ "$#" -ne 0 ]; then echo 'Aufruf: build-full.sh' >&2; exit 2; fi
project_root=$(CDPATH= cd -- "$(dirname -- "$0")/../.." && pwd)
backend="$project_root/code/backend"
exec python3 "$backend/tools/build/build-backend-release.py" full-build
