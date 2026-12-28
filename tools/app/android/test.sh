#!/bin/sh
set -eu
project_root=$(CDPATH= cd -- "$(dirname -- "$0")/../../.." && pwd -P)
app_dir="$project_root/code/app"

(cd -- "$app_dir" && flutter analyze)
(cd -- "$app_dir" && flutter test "$@")

if [ -z "${JAVA_HOME:-}" ] && [ -x /opt/android-studio/jbr/bin/java ]; then
  export JAVA_HOME=/opt/android-studio/jbr
fi

(cd -- "$app_dir/android" && ./gradlew :app:testDebugUnitTest --console=plain)
python3 "$app_dir/tools/build/android/test_build_android.py" -v
