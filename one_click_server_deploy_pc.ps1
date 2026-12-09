#Requires -Version 5.1
<#
.SYNOPSIS
  Windows PC 一键部署 server-php（对齐 ./one_click_server_deploy.sh，不修改旧脚本）。

.EXAMPLE
  .\one_click_server_deploy_pc.ps1
#>
[CmdletBinding()]
param()

$ErrorActionPreference = 'Stop'
$root = Split-Path -Parent $MyInvocation.MyCommand.Path
& (Join-Path $root 'scripts\deploy_server_php_pc.ps1')
if ($null -ne $LASTEXITCODE) { exit $LASTEXITCODE }
