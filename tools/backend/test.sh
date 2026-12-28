#!/bin/sh
set -eu
project_root=$(CDPATH= cd -- "$(dirname -- "$0")/../.." && pwd)
backend="$project_root/code/backend"
cd -- "$backend"
exec ./tools/setup/composer-dev test "$@"
