#!/bin/sh
# Produktversion: code/app/android-release.json ("version" und "build_number").
set -eu
project_root=$(CDPATH= cd -- "$(dirname -- "$0")/../../.." && pwd -P)
exec python3 "$project_root/code/app/tools/build/android/build-android.py" "$@"
