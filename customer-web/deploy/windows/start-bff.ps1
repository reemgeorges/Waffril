# Starts the BFF with the settings in bff.env (KEY=VALUE lines; # comments).
# Usage:  powershell -ExecutionPolicy Bypass -File C:\waffrli-web\start-bff.ps1
param([string]$Root = $PSScriptRoot)
$ErrorActionPreference = 'Stop'

$envFile = Join-Path $Root 'bff.env'
if (-not (Test-Path $envFile)) { throw "Missing $envFile (copy deploy\bff.env.example)" }
foreach ($line in Get-Content $envFile) {
  $trimmed = $line.Trim()
  if ($trimmed -eq '' -or $trimmed.StartsWith('#')) { continue }
  $idx = $trimmed.IndexOf('=')
  if ($idx -lt 1) { continue }
  [Environment]::SetEnvironmentVariable($trimmed.Substring(0, $idx), $trimmed.Substring($idx + 1), 'Process')
}
Set-Location $Root
node dist-bff\server.mjs
