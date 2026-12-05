#!/usr/bin/env bash
# 与 package_deb / CI 一致：带自动构建号的 iOS release（无签名）
set -euo pipefail
ROOT="$(cd "$(dirname "$0")/.." && pwd)"
exec "$ROOT/scripts/flutter_build_ios_unsigned.sh" "$ROOT" "$@"
