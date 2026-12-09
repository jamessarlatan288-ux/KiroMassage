# ============================================================
#  Kiro Massage & Therapy — build a clean, deploy-ready copy
# ------------------------------------------------------------
#  Creates  _deploy\kiro-massage\  containing ONLY the files that
#  are safe to upload to InfinityFree. Private receipts, ID photos,
#  the database dump, Git history and dev files are left out.
#
#  Run from the project root:
#      powershell -ExecutionPolicy Bypass -File tools\build_deploy.ps1
# ============================================================

$ErrorActionPreference = 'Stop'

$root = Split-Path -Parent $PSScriptRoot          # project root
$dest = Join-Path $root '_deploy\kiro-massage'

Write-Host "Building clean deployment copy..." -ForegroundColor Cyan
Write-Host "  from: $root"
Write-Host "  to  : $dest"

if (Test-Path (Join-Path $root '_deploy')) { Remove-Item (Join-Path $root '_deploy') -Recurse -Force }
New-Item -ItemType Directory -Path $dest -Force | Out-Null

# --- Directories to leave out entirely ---
$excludeDirs = @('.git', '.screenshots', '.trae', '.vscode', '_deploy', 'sql', 'tools', 'docs', 'node_modules', 'uploads\payments')

# --- Individual files to leave out (names/wildcards, matched anywhere) ---
$excludeFiles = @(
  'db.local.php',
  'README.md',
  '.gitignore',
  'id_photo.jpeg',
  'id_photo_teal_scrubs.jpeg',
  'id_photo_teale_scrubs.jpeg'
)

$rcArgs = @(
  $root, $dest, '/E',
  '/XD') + ($excludeDirs | ForEach-Object { Join-Path $root $_ }) + @(
  '/XF') + $excludeFiles + @(
  '/NFL','/NDL','/NJH','/NJS','/NC','/NS','/NP'
)

& robocopy @rcArgs | Out-Null
$code = $LASTEXITCODE
if ($code -ge 8) { throw "robocopy failed with exit code $code" }

# --- Re-create the private receipt folder (empty) + keep it protected ---
$payDir = Join-Path $dest 'uploads\payments'
New-Item -ItemType Directory -Path $payDir -Force | Out-Null
Set-Content -Path (Join-Path $payDir '.gitkeep') -Value '# Keep this (empty) folder. Receipts are written here at runtime.' -Encoding ASCII

# --- Nothing private slipped through? ---
$leaks = Get-ChildItem -Path $dest -Recurse -File |
    Where-Object { $_.Name -match '^id_photo' -or $_.Extension -eq '.sql' }
if ($leaks) {
    Write-Host "WARNING: private files found in the build:" -ForegroundColor Red
    $leaks | ForEach-Object { Write-Host ("   " + $_.FullName) -ForegroundColor Red }
    throw "Build aborted: private files detected."
}

$count = (Get-ChildItem -Path $dest -Recurse -File).Count
Write-Host "Done. $count files written to $dest" -ForegroundColor Green
Write-Host "Upload the CONTENTS of that folder to InfinityFree's htdocs." -ForegroundColor Green
