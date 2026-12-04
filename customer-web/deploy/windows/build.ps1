# Builds the website and the BFF into C:\waffrli-web (or -Target).
# Run from the customer-web folder:  powershell -ExecutionPolicy Bypass -File deploy\windows\build.ps1
param([string]$Target = 'C:\waffrli-web')
$ErrorActionPreference = 'Stop'

npm ci
npm run build
npm run build:bff

New-Item -ItemType Directory -Force -Path $Target | Out-Null
foreach ($dir in 'dist', 'dist-bff') {
  $dest = Join-Path $Target $dir
  if (Test-Path $dest) { Remove-Item -Recurse -Force $dest }
  Copy-Item -Recurse $dir $dest
}
# Source maps are for debugging only; do not publish them.
Get-ChildItem -Path (Join-Path $Target 'dist') -Filter *.map -Recurse | Remove-Item -Force

# Runtime dependencies of the BFF bundle (external packages).
Copy-Item package.json, package-lock.json, deploy\windows\start-bff.ps1 $Target -Force
Push-Location $Target
npm ci --omit=dev --ignore-scripts
Pop-Location

if (-not (Test-Path (Join-Path $Target 'bff.env'))) {
  Copy-Item deploy\bff.env.example (Join-Path $Target 'bff.env')
  Write-Host "Created $Target\bff.env from the example: edit it before starting the BFF."
}
Write-Host "Built into $Target"
