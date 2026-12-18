[CmdletBinding()]
param(
    [Parameter(Position = 0)]
    [ValidateSet('start', 'demo', 'check', 'defense')]
    [string] $Action = 'start',
    [ValidateRange(1024, 65535)]
    [int] $Port = 8000,
    [string] $Week = '',
    [switch] $NoBrowser
)

$ErrorActionPreference = 'Stop'
$root = Split-Path -Parent $PSScriptRoot
$runtime = Join-Path $root '.runtime'
$phpDir = Join-Path $runtime 'php-8.4.28'
$php = Join-Path $phpDir 'php.exe'
$kanboard = Join-Path $runtime 'kanboard-1.2.58'

function Get-VerifiedArchive([string] $FileName, [string] $Url, [string] $Sha256, [string] $Destination) {
    $archive = Join-Path $runtime $FileName
    if (!(Test-Path -LiteralPath $archive) -or (Get-FileHash -LiteralPath $archive).Hash -ne $Sha256) {
        Write-Host "Downloading $FileName"
        curl.exe --fail --location --silent --show-error --retry 2 --output $archive $Url
        if ($LASTEXITCODE -ne 0) { throw "Download failed: $Url" }
    }
    if ((Get-FileHash -LiteralPath $archive).Hash -ne $Sha256) {
        throw "SHA256 verification failed: $FileName"
    }
    Expand-Archive -LiteralPath $archive -DestinationPath $Destination -Force
}

New-Item -ItemType Directory -Force -Path $runtime | Out-Null
if (!(Test-Path -LiteralPath $php)) {
    Get-VerifiedArchive 'php-8.4.28.zip' `
        'https://windows.php.net/downloads/releases/archives/php-8.4.28-nts-Win32-vs17-x64.zip' `
        'c1f9280588b7b6ad7b518969022f0b0175f106fab9d0639ad0e4ce7cd47ac1ed' $phpDir
}
if (!(Test-Path -LiteralPath (Join-Path $kanboard 'vendor\autoload.php'))) {
    Get-VerifiedArchive 'kanboard-v1.2.58.zip' `
        'https://codeload.github.com/kanboard/kanboard/zip/refs/tags/v1.2.58' `
        '67ee2e7c365b0493a48d0c5d1fb00b20277be3bffe7c878f2462af742561669e' $runtime
}

$extensionDir = Join-Path $phpDir 'ext'
$phpOptions = @('-n', '-d', "extension_dir=$extensionDir", '-d', 'extension=pdo_sqlite', `
    '-d', 'extension=mbstring', '-d', 'extension=gd', '-d', 'extension=openssl', '-d', 'extension=curl')
$version = & $php @phpOptions -v
if ($LASTEXITCODE -ne 0) { throw 'PHP startup failed. Install the Microsoft Visual C++ Redistributable (x64).' }
Write-Host $version[0]

$env:STUDY_KANBOARD_ROOT = $kanboard
$env:PLUGINS_DIR = Join-Path $root 'plugins'
$env:DB_DRIVER = 'sqlite'
$env:DB_RUN_MIGRATIONS = 'true'
$env:DATA_DIR = Join-Path $runtime 'data'
if ($Action -eq 'defense') {
    $env:DATA_DIR = Join-Path $runtime ('demo-' + [guid]::NewGuid().ToString('N'))
    $Week = '2026-12-14'
    $env:STUDY_DEFENSE = '1'
    $busy = [Net.NetworkInformation.IPGlobalProperties]::GetIPGlobalProperties().GetActiveTcpListeners().Port
    while ($busy -contains $Port) { $Port++ }
    if ($Port -gt 65535) { throw 'No available port' }
}
$env:DB_FILENAME = Join-Path $env:DATA_DIR 'db.sqlite'

if ($Action -eq 'check') {
    $sources = Get-ChildItem -LiteralPath @($env:PLUGINS_DIR, $PSScriptRoot, (Join-Path $root 'tests')) -Recurse -Filter '*.php'
    foreach ($file in $sources) {
        & $php -n -l $file.FullName
        if ($LASTEXITCODE -ne 0) { throw "PHP syntax check failed: $($file.Name)" }
    }
    & $php @phpOptions (Join-Path $root 'tests\planner.php')
    if ($LASTEXITCODE -ne 0) { throw 'Planner tests failed.' }
    & $php @phpOptions (Join-Path $root 'tests\kanboard.php')
    if ($LASTEXITCODE -ne 0) { throw 'Kanboard integration tests failed.' }
    return
}

New-Item -ItemType Directory -Force -Path $env:DATA_DIR | Out-Null
$local = Join-Path $PSScriptRoot 'local.php'
if (!(Test-Path -LiteralPath $env:DB_FILENAME)) {
    & $php @phpOptions $local 'init'
    if ($LASTEXITCODE -ne 0) { throw 'Kanboard initialization failed.' }
}

if ($Action -eq 'defense') {
    & $php @phpOptions $local 'demo' $Port $Week
    if ($LASTEXITCODE -ne 0) { throw 'Demo data setup failed.' }
    $url = "http://127.0.0.1:$Port/?controller=StudyPlannerController&action=show&plugin=StudyPlanner&project_id=2&week=$Week"
    Write-Host "Login: admin    Password: admin    Keep this window open."
    Write-Host "Demo folder: $env:DATA_DIR"
    if (!$NoBrowser) {
        $opener = Start-Job -ArgumentList $url -ScriptBlock {
            param($address)
            for ($attempt = 0; $attempt -lt 30; $attempt++) {
                try {
                    $null = Invoke-WebRequest -UseBasicParsing -Uri $address -TimeoutSec 3 -ErrorAction Stop
                    Start-Process $address
                    return
                } catch { Start-Sleep -Milliseconds 400 }
            }
        }
    }
}

if ($Action -eq 'demo') {
    & $php @phpOptions $local 'demo' $Port $Week
    if ($LASTEXITCODE -ne 0) { throw 'Demo data setup failed.' }
    return
}

Write-Host "Kanboard: http://127.0.0.1:$Port/ (Ctrl+C to stop)"
& $php @phpOptions -S "127.0.0.1:$Port" -t $kanboard (Join-Path $PSScriptRoot 'router.php')
if ($LASTEXITCODE -ne 0) { throw 'Kanboard server stopped with an error.' }
