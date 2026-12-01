#Requires -Version 7.0
<#
.SYNOPSIS
    Builds the plugin zip for wordpress.org: the plugin folder only, with the production build
    of the editor script, under a top folder named nibtrace-human-written. The script's TypeScript
    source is in the public repository that the readme links (decision W18), not in the zip.

.DESCRIPTION
    Refuses to build from uncommitted changes in the plugin folder (pass -AllowDirty to build
    anyway, never for a submission), checks that the class map is current and that the version
    in the plugin header matches the readme's stable tag, runs the production build, and writes
    dist/nibtrace-human-written-<version>.zip with forward-slash entry names.

.EXAMPLE
    pwsh bin/build-zip.ps1
#>
param(
    [switch] $AllowDirty
)

$ErrorActionPreference = 'Stop'
Set-StrictMode -Version Latest

$root   = Split-Path -Parent $PSScriptRoot
$plugin = Join-Path $root 'plugin/nibtrace-human-written'
$slug   = 'nibtrace-human-written'

Push-Location $root
try {
    $changes = git status --porcelain -- 'plugin/nibtrace-human-written'
    if ($LASTEXITCODE -ne 0) { throw 'git status failed.' }
    if ($changes -and -not $AllowDirty) {
        throw "The plugin folder has uncommitted changes; commit them first:`n$($changes -join "`n")"
    }

    php bin/generate-class-map.php --check
    if ($LASTEXITCODE -ne 0) { throw 'The class map is out of date: run composer run class-map.' }

    $header = Get-Content (Join-Path $plugin "$slug.php") -Raw
    $readme = Get-Content (Join-Path $plugin 'readme.txt') -Raw
    $version = [regex]::Match($header, '(?m)^\s*\*\s*Version:\s*(\S+)').Groups[1].Value
    $stable  = [regex]::Match($readme, '(?m)^Stable tag:\s*(\S+)').Groups[1].Value
    if (-not $version) { throw 'The plugin header has no Version.' }
    if ($version -ne $stable) { throw "The header's version $version differs from the readme's stable tag $stable." }
    if ($readme -notmatch "(?m)^= $([regex]::Escape($version)) =") { throw "The readme's changelog has no entry for $version." }

    npm run build
    if ($LASTEXITCODE -ne 0) { throw 'The production build failed.' }
    foreach ($built in 'build/editor.js', 'build/editor.asset.php', 'build/evidence.js', 'build/evidence.asset.php', 'build/badge-editor.js', 'build/badge-editor.asset.php') {
        if (-not (Test-Path (Join-Path $plugin $built))) { throw "The build did not write $built." }
    }

    # What ships: the bootstrap files, the PHP classes, the block definitions, the built scripts
    # and the static assets.
    $files = @(
        foreach ($name in "$slug.php", 'uninstall.php', 'readme.txt') { Get-Item (Join-Path $plugin $name) }
        foreach ($folder in 'includes', 'blocks', 'build', 'assets', 'languages') {
            $path = Join-Path $plugin $folder
            if (Test-Path $path) { Get-ChildItem $path -Recurse -File }
        }
    ) | Where-Object { $_.Name -notmatch '^\.|\.map$' }

    $dist = Join-Path $root 'dist'
    New-Item -ItemType Directory -Force $dist | Out-Null
    $zipPath = Join-Path $dist "$slug-$version.zip"
    if (Test-Path $zipPath) { Remove-Item $zipPath -Force }

    Add-Type -AssemblyName System.IO.Compression
    Add-Type -AssemblyName System.IO.Compression.FileSystem
    $zip = [System.IO.Compression.ZipFile]::Open($zipPath, [System.IO.Compression.ZipArchiveMode]::Create)
    try {
        foreach ($file in $files) {
            $relative = [System.IO.Path]::GetRelativePath($plugin, $file.FullName).Replace('\', '/')
            [System.IO.Compression.ZipFileExtensions]::CreateEntryFromFile(
                $zip, $file.FullName, "$slug/$relative", [System.IO.Compression.CompressionLevel]::Optimal
            ) | Out-Null
        }
    }
    finally {
        $zip.Dispose()
    }

    $size = [math]::Round((Get-Item $zipPath).Length / 1KB)
    Write-Host "Wrote $zipPath ($($files.Count) files, $size KB)."
}
finally {
    Pop-Location
}
