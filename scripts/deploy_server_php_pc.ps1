#Requires -Version 5.1
<#
.SYNOPSIS
  Windows PC 部署 server-php/（与 scripts/deploy_server_php.sh 功能对齐）。

.DESCRIPTION
  - 读取 dev/machine.env 的 SERVER_*（不改、不调用旧的 .sh）
  - rsync 同步；保留远端 config.php、data/、public/downloads/
  - 远端建目录、www 权限、php -l、WebSocket 安装/启动
  - HTTPS 健康检查
  优先本机 rsync；若无则用 WSL 里的 rsync（仅作工具，不修改 WSL/旧脚本）。

.NOTES
  用法：.\one_click_server_deploy_pc.ps1
#>
[CmdletBinding()]
param()

Set-StrictMode -Version Latest
$ErrorActionPreference = 'Stop'

function Get-RepoRoot {
  return (Resolve-Path (Join-Path $PSScriptRoot '..')).Path
}

function Import-MachineEnv {
  param([string]$Root)
  $envFile = Join-Path $Root 'dev\machine.env'
  if (-not (Test-Path -LiteralPath $envFile)) {
    throw "缺少 $envFile 。请从 dev/machine.env.example 复制并填写 SERVER_*。"
  }
  Get-Content -LiteralPath $envFile -Encoding UTF8 | ForEach-Object {
    $line = $_.Trim()
    if ($line -eq '' -or $line.StartsWith('#')) { return }
    $eq = $line.IndexOf('=')
    if ($eq -lt 1) { return }
    $key = $line.Substring(0, $eq).Trim()
    $val = $line.Substring($eq + 1).Trim()
    if (($val.StartsWith('"') -and $val.EndsWith('"')) -or ($val.StartsWith("'") -and $val.EndsWith("'"))) {
      $val = $val.Substring(1, $val.Length - 2)
    }
    if ($key -match '^[A-Za-z_][A-Za-z0-9_]*$') {
      Set-Item -Path "Env:$key" -Value $val
    }
  }
}

function ConvertTo-BashSingleQuoted {
  param([string]$s)
  return "'" + ($s -replace "'", "'\''") + "'"
}

function Restrict-PrivateKeyAcl {
  param([string]$Path)
  icacls $Path /inheritance:r | Out-Null
  icacls $Path /grant:r "$($env:USERNAME):(R)" | Out-Null
}

function Resolve-SshKeyForWindows {
  param([string]$KeyPath, [string]$Root)
  if ([string]::IsNullOrWhiteSpace($KeyPath)) {
    $fallback = Join-Path $Root 'dev\server_ssh_key'
    if (Test-Path -LiteralPath $fallback) { return (Resolve-Path $fallback).Path }
    return $null
  }
  if (Test-Path -LiteralPath $KeyPath) {
    return (Resolve-Path -LiteralPath $KeyPath).Path
  }
  # WSL/Linux 路径：拷到本机临时文件供 Windows OpenSSH 使用
  if ($KeyPath -match '^(/home/|/root/|/mnt/)') {
    $wslCmd = Get-Command wsl -ErrorAction SilentlyContinue
    if (-not $wslCmd) {
      throw "SERVER_SSH_KEY=$KeyPath 是 Linux 路径，但本机没有 wsl，也找不到该文件。"
    }
    $tmp = Join-Path $env:TEMP ("truck_ledger_ssh_key_{0}" -f [guid]::NewGuid().ToString('N'))
    $quoted = ConvertTo-BashSingleQuoted $KeyPath
    $b64 = (& wsl -e bash -lc "base64 -w0 -- $quoted").Trim()
    if ([string]::IsNullOrWhiteSpace($b64)) {
      throw "无法从 WSL 读取密钥：$KeyPath"
    }
    [IO.File]::WriteAllBytes($tmp, [Convert]::FromBase64String($b64))
    Restrict-PrivateKeyAcl -Path $tmp
    return $tmp
  }
  throw "找不到 SERVER_SSH_KEY：$KeyPath"
}

function Find-NativeRsync {
  $cmd = Get-Command rsync -ErrorAction SilentlyContinue
  if ($cmd) { return $cmd.Source }
  $candidates = @(
    (Join-Path $env:ProgramFiles 'Git\usr\bin\rsync.exe')
    (Join-Path ${env:ProgramFiles(x86)} 'Git\usr\bin\rsync.exe')
    (Join-Path $env:LOCALAPPDATA 'Programs\Git\usr\bin\rsync.exe')
  )
  foreach ($p in $candidates) {
    if ($p -and (Test-Path -LiteralPath $p)) { return $p }
  }
  return $null
}

function ConvertTo-WslPath {
  param([string]$WinPath)
  $wslPath = & wsl -e wslpath -a $WinPath 2>$null | Select-Object -First 1
  if ([string]::IsNullOrWhiteSpace($wslPath)) {
    $full = (Resolve-Path -LiteralPath $WinPath).Path
    if ($full -match '^([A-Za-z]):\\(.*)$') {
      $drive = $Matches[1].ToLowerInvariant()
      $rest = ($Matches[2] -replace '\\', '/')
      return "/mnt/$drive/$rest"
    }
    throw "无法把路径转成 WSL 路径：$WinPath"
  }
  return $wslPath.Trim()
}

function Invoke-RemoteBash {
  param(
    [string]$SshExe,
    [string[]]$SshArgs,
    [string]$RemoteScript
  )
  $tmpSh = Join-Path $env:TEMP ("truck_remote_{0}.sh" -f [guid]::NewGuid().ToString('N'))
  $utf8NoBom = New-Object System.Text.UTF8Encoding $false
  $text = ($RemoteScript -replace "`r`n", "`n" -replace "`r", "`n").TrimStart([char]0xFEFF)
  [IO.File]::WriteAllBytes($tmpSh, $utf8NoBom.GetBytes($text))
  try {
    # 用 cmd type 按原始字节喂 stdin，避免 PowerShell 管道再加 BOM
    $psi = New-Object System.Diagnostics.ProcessStartInfo
    $psi.FileName = $SshExe
    $psi.Arguments = (($SshArgs + @('bash', '-s')) | ForEach-Object {
      if ($_ -match '[\s"]') { '"' + ($_ -replace '"', '\"') + '"' } else { $_ }
    }) -join ' '
    $psi.UseShellExecute = $false
    $psi.RedirectStandardInput = $true
    $psi.RedirectStandardOutput = $true
    $psi.RedirectStandardError = $true
    $psi.CreateNoWindow = $true
    $p = [Diagnostics.Process]::Start($psi)
    $inBytes = [IO.File]::ReadAllBytes($tmpSh)
    $p.StandardInput.BaseStream.Write($inBytes, 0, $inBytes.Length)
    $p.StandardInput.Close()
    $stdout = $p.StandardOutput.ReadToEnd()
    $stderr = $p.StandardError.ReadToEnd()
    $p.WaitForExit()
    if ($stdout) { Write-Host $stdout.TrimEnd() }
    if ($stderr) { Write-Host $stderr.TrimEnd() }
    if ($p.ExitCode -ne 0) {
      throw "远端命令失败（exit $($p.ExitCode)）"
    }
  } finally {
    Remove-Item -LiteralPath $tmpSh -Force -ErrorAction SilentlyContinue
  }
}

# --- main ---
$Root = Get-RepoRoot
Import-MachineEnv -Root $Root

$ServerHost = $env:SERVER_HOST
$ServerUser = if ($env:SERVER_USER) { $env:SERVER_USER } else { 'root' }
$ServerPort = if ($env:SERVER_PORT) { $env:SERVER_PORT } else { '22' }
$ServerPath = if ($env:SERVER_PATH) { $env:SERVER_PATH } else { '/www/wwwroot/truck.liner0211.online' }
$ServerKey = $env:SERVER_SSH_KEY
$HealthUrl = if ($env:SERVER_HEALTH_URL) {
  $env:SERVER_HEALTH_URL
} else {
  "https://${ServerHost}/api/health?deep=1"
}

if ([string]::IsNullOrWhiteSpace($ServerHost)) {
  throw '请在 dev/machine.env 设置 SERVER_HOST（服务器 IP 或域名）'
}

$Src = Join-Path $Root 'server-php'
if (-not (Test-Path -LiteralPath $Src)) {
  throw "找不到 $Src"
}
$Dest = "${ServerUser}@${ServerHost}:${ServerPath}/"

$keyWin = Resolve-SshKeyForWindows -KeyPath $ServerKey -Root $Root
$sshCmdObj = Get-Command ssh -ErrorAction SilentlyContinue
if (-not $sshCmdObj) {
  throw '找不到 ssh。请安装 Windows OpenSSH 客户端或 Git for Windows。'
}
$sshExe = $sshCmdObj.Source

$sshOpts = @('-p', $ServerPort, '-o', 'StrictHostKeyChecking=accept-new', '-o', 'BatchMode=yes')
if ($keyWin) {
  $sshOpts += @('-i', $keyWin)
}

Write-Host "==> 同步 server-php → $Dest"
Write-Host '    （跳过远端 config.php、data/、public/downloads/）'

$excludes = @(
  'config.php', 'data/', 'public/downloads/', '.git/', '*.zip',
  '.user.ini', '.well-known/', 'public/.well-known/',
  'ws/node_modules/', 'data/ws.pid', 'data/ws.log'
)

$nativeRsync = Find-NativeRsync
if ($nativeRsync) {
  Write-Host "    rsync: $nativeRsync（本机）"
  $rsyncArgs = @('-avz', '--delete')
  foreach ($ex in $excludes) {
    $rsyncArgs += @('--exclude', $ex)
  }
  $sshCmdLine = 'ssh ' + ($sshOpts -join ' ')
  $rsyncArgs += @('-e', $sshCmdLine, ($Src.TrimEnd('\') + '/'), $Dest)
  & $nativeRsync @rsyncArgs
  if ($LASTEXITCODE -ne 0) { throw "rsync 失败（exit $LASTEXITCODE）" }
} else {
  $wslCmd = Get-Command wsl -ErrorAction SilentlyContinue
  if (-not $wslCmd) {
    throw @"
本机没有 rsync，也没有 WSL。
请任选其一：
  1) 安装带 rsync 的环境（cwRsync 等）
  2) 启用 WSL 并安装 rsync（本脚本会调用 wsl 里的 rsync，不改旧 .sh）
  3) 在 WSL 里继续用 ./one_click_server_deploy.sh
"@
  }
  Write-Host '    rsync: WSL（本机无 rsync，回退调用 wsl rsync；不修改旧脚本）'
  $srcWsl = ConvertTo-WslPath -WinPath $Src
  if (-not $srcWsl.EndsWith('/')) { $srcWsl += '/' }

  $keyWslArg = ''
  if ($ServerKey -match '^(/home/|/root/)') {
    $probe = & wsl -e bash -lc "test -r $(ConvertTo-BashSingleQuoted $ServerKey) && echo OK"
    if ("$probe" -match 'OK') {
      $keyWslArg = '-i ' + (ConvertTo-BashSingleQuoted $ServerKey)
    }
  }
  if (-not $keyWslArg -and $keyWin) {
    $keyWsl = ConvertTo-WslPath -WinPath $keyWin
    $keyWslArg = '-i ' + (ConvertTo-BashSingleQuoted $keyWsl)
  }

  $excludeArgs = ($excludes | ForEach-Object { '--exclude ' + (ConvertTo-BashSingleQuoted $_) }) -join ' '
  $remoteShell = "ssh -p $ServerPort -o StrictHostKeyChecking=accept-new -o BatchMode=yes $keyWslArg"
  $bash = @"
set -euo pipefail
rsync -avz --delete $excludeArgs -e $(ConvertTo-BashSingleQuoted $remoteShell) $(ConvertTo-BashSingleQuoted $srcWsl) $(ConvertTo-BashSingleQuoted $Dest)
"@
  $b64 = [Convert]::ToBase64String([Text.Encoding]::UTF8.GetBytes(($bash -replace "`r`n", "`n")))
  & wsl -e bash -lc "echo $b64 | base64 -d > /tmp/truck_pc_rsync.sh && bash /tmp/truck_pc_rsync.sh"
  if ($LASTEXITCODE -ne 0) { throw "WSL rsync 失败（exit $LASTEXITCODE）" }
}

Write-Host '==> 远端权限与自检'
# 注意：sed 的 $ 在 PS 双引号 here-string 里要写成 `$
$remote = @"
set -e
cd '$ServerPath'
mkdir -p data/attachments public/downloads
if ls ws/*.sh >/dev/null 2>&1; then
  sed -i 's/\r`$//' ws/*.sh 2>/dev/null || true
  # 去掉 UTF-8 BOM（Windows 侧编辑常见）
  sed -i '1s/^\xEF\xBB\xBF//' ws/*.sh 2>/dev/null || true
fi
if id www >/dev/null 2>&1; then
  chown -R www:www data public/downloads 2>/dev/null || true
  chmod -R 755 data public/downloads 2>/dev/null || true
fi
if [[ ! -f config.php ]]; then
  echo '警告：远端尚无 config.php，请从 config.example.php 复制并填写密钥'
fi
if command -v php >/dev/null 2>&1; then
  php -l public/index.php >/dev/null && echo 'PHP 语法 OK'
  php -l lib/LedgerGuard.php >/dev/null 2>&1 && echo 'LedgerGuard OK' || true
fi
if [[ -f ws/setup_baota_ws.sh ]]; then
  chmod +x ws/setup_baota_ws.sh ws/start_ws.sh ws/export_env.sh 2>/dev/null || true
  bash ws/setup_baota_ws.sh || echo 'WARN: WebSocket 自动配置失败（消息仍可用，仅无实时推送）'
elif [[ -f ws/start_ws.sh ]]; then
  chmod +x ws/start_ws.sh
  bash ws/start_ws.sh || echo 'WARN: WebSocket 启动失败'
else
  echo 'WARN: 缺少 ws/setup_baota_ws.sh'
fi
"@
Invoke-RemoteBash -SshExe $sshExe -SshArgs ($sshOpts + @("${ServerUser}@${ServerHost}")) -RemoteScript $remote

Write-Host '==> 健康检查'
if ($ServerHost -match '^[0-9.]+$' -and [string]::IsNullOrWhiteSpace($env:SERVER_HEALTH_URL)) {
  Write-Host '跳过 HTTPS 健康检查（SERVER_HOST 为 IP，请设 SERVER_HEALTH_URL）'
} else {
  try {
    $resp = Invoke-WebRequest -Uri $HealthUrl -UseBasicParsing -TimeoutSec 20
    $body = [string]$resp.Content
    if ($body.Length -gt 500) { $body = $body.Substring(0, 500) }
    Write-Host $body
  } catch {
    Write-Host "健康检查请求失败（请确认域名/SSL）：$($_.Exception.Message)"
  }
}

Write-Host "完成。管理后台：https://$ServerHost/admin"
Write-Host '（旧入口 ./one_click_server_deploy.sh 未改动，可继续在 WSL/Linux 使用）'
