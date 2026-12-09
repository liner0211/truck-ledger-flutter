# CI 自动部署与版本推送

Secrets 全表见 [`MIGRATION.md`](MIGRATION.md)。日常发版见 [`BUILD_AND_DEPLOY.md`](../BUILD_AND_DEPLOY.md)。

## Flutter / 依赖约束（勿随意升级）

- Workflows 钉死 **Flutter `3.44.0`**（与本仓库 Android Gradle **8.14** / AGP **8.11.1**、本机调试 SDK 对齐）。`channel: stable` 若跟漂到 3.50+，会要求 Gradle 9+，勿只升 Flutter。
- 主 App：`image` 限制为 `>=4.8.0 <4.11.0`（4.11+ 需要 `archive` 的 `decodeLazy`，与当前 `archive 4.0.9` 不兼容）。
- 管理端：保留 `excel`（`archive` 3.x）；`image` 限制为 `>=4.3.0 <4.5.0`。**不要**再加 `dependency_overrides: archive: 4.0.9`（会同时弄坏 excel 与新版 image）。
- 共用包 `shared/truck_ledger_editor`：声明 `image: '>=4.3.0 <4.11.0'`（覆盖两端收窄区间），勿依赖宿主隐式传递。
- iOS 无签名：仍用 `scripts/flutter_build_ios_release.sh`（`--no-codesign`）；`ios/Flutter/Release.xcconfig`（及 admin 同名文件）关闭 Release 签名校验，**不影响 Debug `flutter run`**。
- 营销版本 / 构建号：只改 `pubspec.yaml` 的 `version:`；构建号仍由 `scripts/flutter_build_version_env.sh`（`GITHUB_RUN_NUMBER`）注入。

## 流程

1. **push `main` 且改 `server-php/`** → `Deploy Server PHP`：rsync（保留 `config.php` / `data/` / `public/downloads/`）
2. **push `main` 且改 App** → `Release Packages`：编 APK/IPA + 可选 DEB → Release → `public/downloads/` → `/api/ci/publish-release`（**`ios_download_url` 指向 IPA**）
3. **push `main` 且改 `admin_app/**`** → `Release Admin Packages` → `downloads/truckledger-admin-latest.*`

控制面 `latest_version` 写成 **`营销版本+构建号`**（如 `1.2.0+45`）。`FORCE_UPDATE_ON_RELEASE=1` 时可强更。

同步内容：

- `public/downloads/truckledger-latest.{apk,ipa,deb}`
- `/api/ci/publish-release` → `latest_version` / `apk_download_url` / `ios_download_url`（IPA）

管理端：Release `admin-v*`，并挂到主 App Latest `v*`。

客户端通过控制面检查更新并下载，无需本机装包脚本。

## 远端 config.php 必填

```php
'ci_publish_token' => '长随机串',
```

须与 GitHub Secret `CI_PUBLISH_TOKEN` 一致（见 [MIGRATION.md](MIGRATION.md) §2；签名见 [`android/SIGNING.md`](../android/SIGNING.md)）。

## 本机运维入口

```bash
./one_click_ship.sh             # 发版总控（push → 等 CI）
./one_click_server_deploy.sh    # 部署 PHP
```
