<#
WGAD Flow: build the web app on this laptop, upload the release to the VPS and install it there.

First time (sets up the server, then installs):
    powershell -ExecutionPolicy Bypass -File deploy\upload.ps1 -Server root@<VPS-IP> -Setup -Domain srvXXXXXX.hstgr.cloud

Every update after that:
    powershell -ExecutionPolicy Bypass -File deploy\upload.ps1 -Server root@<VPS-IP>

Uses ssh, scp and tar, which come with Windows 10/11. Without an SSH key, ssh asks for the VPS root password
(once for the upload, once for the install). Only backend/ and deploy/ are sent: never .env, vendor, storage,
node_modules, the thesis documents or local test files.
#>
param(
    [Parameter(Mandatory = $true)][string]$Server,
    [switch]$Setup,
    [string]$Domain = '',
    [string]$Email = '',
    [switch]$SkipBuild
)

$ErrorActionPreference = 'Stop'
$root = Split-Path -Parent $PSScriptRoot
$archive = Join-Path $env:TEMP 'wgad-release.tar.gz'

if ($Setup -and -not $Domain) { throw 'With -Setup, also give -Domain (for example srv123456.hstgr.cloud).' }
foreach ($tool in 'ssh', 'scp', 'tar') {
    if (-not (Get-Command $tool -ErrorAction SilentlyContinue)) { throw "$tool is missing (Windows: Settings > System > Optional features > OpenSSH Client)." }
}

if (-not $SkipBuild) {
    Write-Host '==> Building the web app (frontend -> backend/public/spa)' -ForegroundColor Green
    Push-Location (Join-Path $root 'frontend')
    try {
        if (-not (Test-Path 'node_modules')) { npm ci; if ($LASTEXITCODE -ne 0) { throw 'npm ci failed' } }
        npm run build
        if ($LASTEXITCODE -ne 0) { throw 'npm run build failed' }
    } finally { Pop-Location }
}
if (-not (Test-Path (Join-Path $root 'backend\public\spa\index.html'))) { throw 'backend/public/spa/index.html is missing: build the web app first.' }

Write-Host '==> Packing the release' -ForegroundColor Green
if (Test-Path $archive) { Remove-Item $archive -Force }
$excludes = @(
    'backend/.env', 'backend/.env.*', 'backend/vendor', 'backend/node_modules', 'backend/storage',
    'backend/bootstrap/cache/*.php', 'backend/.phpunit.cache', 'backend/public/hot', 'backend/public/storage',
    'backend/.claude', 'backend/.ai', 'backend/.scribe', 'backend/*.bak*', 'backend/database/*.sqlite',
    '.git', 'desktop.ini', 'Thumbs.db'
) | ForEach-Object { "--exclude=$_" }
& tar -czf $archive -C $root @excludes backend deploy
if ($LASTEXITCODE -ne 0) { throw 'tar failed' }
Write-Host ("    {0:N1} MB" -f ((Get-Item $archive).Length / 1MB))

Write-Host "==> Uploading to $Server" -ForegroundColor Green
& scp $archive "${Server}:/tmp/wgad-release.tar.gz"
if ($LASTEXITCODE -ne 0) { throw 'Upload failed (check the address, the password or the SSH key).' }

$remote = 'set -e; rm -rf /tmp/wgad-release; mkdir -p /tmp/wgad-release; ' +
    'tar -xzf /tmp/wgad-release.tar.gz -C /tmp/wgad-release; ' +
    "find /tmp/wgad-release/deploy -type f -exec sed -i 's/\r$//' {} +; "
if ($Setup) { $remote += "bash /tmp/wgad-release/deploy/setup-server.sh '$Domain' '$Email'; " }
$remote += 'bash /tmp/wgad-release/deploy/deploy.sh /tmp/wgad-release; rm -rf /tmp/wgad-release /tmp/wgad-release.tar.gz'

Write-Host '==> Installing on the server' -ForegroundColor Green
& ssh -t $Server $remote
if ($LASTEXITCODE -ne 0) { throw 'The install on the server reported an error (see the output above).' }
Write-Host '==> Done' -ForegroundColor Green
