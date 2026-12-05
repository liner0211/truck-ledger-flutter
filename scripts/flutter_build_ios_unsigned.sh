#!/usr/bin/env bash
# Flutter 3.50+：`flutter build ios --no-codesign` 仍会因缺少 DEVELOPMENT_TEAM 失败。
# 做法：先 --config-only，再用 xcodebuild 显式关闭签名，产出 Runner.app。
set -euo pipefail

ROOT="$(cd "$(dirname "$0")/.." && pwd)"
APP_DIR="${1:-$ROOT}"
shift || true

cd "$APP_DIR"

if ! command -v flutter >/dev/null 2>&1; then
  echo "ERROR: flutter 不在 PATH" >&2
  exit 1
fi
if ! command -v xcodebuild >/dev/null 2>&1; then
  echo "ERROR: xcodebuild 不可用（需 macOS runner）" >&2
  exit 1
fi

# shellcheck disable=SC1091
source "$ROOT/scripts/flutter_build_version_env.sh"

BUILD_NAME_ARGS=()
if [[ "${SKIP_AUTO_BUILD_NUMBER:-0}" != "1" ]]; then
  BUILD_NAME_ARGS+=(--build-name="$APP_BUILD_NAME" --build-number="$APP_BUILD_NUMBER")
fi

echo "[ios-unsigned] config-only ${APP_DIR}"
flutter build ios --config-only --release --no-codesign \
  "${BUILD_NAME_ARGS[@]}" \
  "$@"

if [[ ! -d ios/Pods ]]; then
  echo "[ios-unsigned] pod install"
  (cd ios && pod install)
fi

DERIVED="${APP_DIR}/build/ios-xcode"
rm -rf "$DERIVED"
LOG="${TMPDIR:-/tmp}/truckledger_xcodebuild_$$.log"

echo "[ios-unsigned] xcodebuild (CODE_SIGNING_ALLOWED=NO)"
set +e
xcodebuild \
  -workspace ios/Runner.xcworkspace \
  -scheme Runner \
  -configuration Release \
  -sdk iphoneos \
  -destination 'generic/platform=iOS' \
  -derivedDataPath "$DERIVED" \
  CODE_SIGNING_ALLOWED=NO \
  CODE_SIGNING_REQUIRED=NO \
  CODE_SIGN_IDENTITY="" \
  CODE_SIGN_STYLE=Manual \
  DEVELOPMENT_TEAM="" \
  PROVISIONING_PROFILE_SPECIFIER="" \
  build 2>&1 | tee "$LOG"
XC_STATUS=${PIPESTATUS[0]}
set -e

if [[ "$XC_STATUS" -ne 0 ]] || ! grep -q "BUILD SUCCEEDED" "$LOG"; then
  echo "=== xcodebuild errors ===" >&2
  grep -E "error:|The following build commands failed" "$LOG" | head -40 >&2 || true
  echo "=== last 40 lines ===" >&2
  tail -40 "$LOG" >&2 || true
  exit 1
fi

APP="$(find "$DERIVED" -name 'Runner.app' -path '*/Release-iphoneos/*' | head -1 || true)"
if [[ -z "$APP" || ! -d "$APP" ]]; then
  echo "ERROR: 未找到 Release-iphoneos/Runner.app" >&2
  exit 1
fi

mkdir -p build/ios/iphoneos
rm -rf build/ios/iphoneos/Runner.app
cp -a "$APP" build/ios/iphoneos/Runner.app
echo "[ios-unsigned] OK -> build/ios/iphoneos/Runner.app"
