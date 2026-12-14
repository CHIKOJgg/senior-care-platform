param(
    [string]$Template = "",
    [string]$Target = ""
)

$ErrorActionPreference = "Stop"

$root = Split-Path -Parent $PSScriptRoot
if ([string]::IsNullOrWhiteSpace($Template)) {
    $Template = Join-Path $root ".env.prod.example"
}
if ([string]::IsNullOrWhiteSpace($Target)) {
    $Target = Join-Path $root ".env.prod"
}

if (Test-Path -LiteralPath $Target) {
    exit 0
}
if (-not (Test-Path -LiteralPath $Template)) {
    Write-Error "Template not found: $Template"
    exit 1
}

function New-RandomBytes([int]$Count) {
    $bytes = New-Object byte[] $Count
    $rng = [System.Security.Cryptography.RandomNumberGenerator]::Create()
    try {
        $rng.GetBytes($bytes)
    } finally {
        $rng.Dispose()
    }
    return ,$bytes
}

function New-RandomHex([int]$ByteCount) {
    $bytes = New-RandomBytes $ByteCount
    return -join ($bytes | ForEach-Object { $_.ToString("x2") })
}

function New-EncryptionKey() {
    $bytes = New-RandomBytes 32
    return "base64:" + [Convert]::ToBase64String($bytes)
}

# Keep these in sync with README.md ("Тестовые аккаунты").
$generated = @{
    "APP_SECRET"              = New-RandomHex 32
    "APP_ENCRYPTION_KEY"      = New-EncryptionKey
    "APP_URL"                 = "http://localhost"
    "ADMIN_PHONE"             = "+375290000000"
    "ADMIN_PASSWORD"          = "Pw_b2b5664a2b0557c0ff8bf553!"
    "MYSQL_PASSWORD"          = New-RandomHex 24
    "MYSQL_ROOT_PASSWORD"     = New-RandomHex 24
    "MYSQL_EXPORTER_PASSWORD" = New-RandomHex 24
    "METRICS_TOKEN"           = New-RandomHex 32
    "GRAFANA_ADMIN_PASSWORD"  = New-RandomHex 16
}

$lines = Get-Content -LiteralPath $Template -Encoding UTF8
$result = New-Object System.Collections.Generic.List[string]
foreach ($line in $lines) {
    $replaced = $false
    if ($line -cmatch '^\s*([A-Za-z_][A-Za-z0-9_]*)=(.*)$') {
        $key = $Matches[1]
        if ($generated.ContainsKey($key)) {
            $result.Add("$key=$($generated[$key])")
            $replaced = $true
        }
    }
    if (-not $replaced) {
        $result.Add($line)
    }
}

$utf8NoBom = New-Object System.Text.UTF8Encoding($false)
$temp = $Target + ".tmp"
[System.IO.File]::WriteAllLines($temp, $result, $utf8NoBom)
Move-Item -LiteralPath $temp -Destination $Target -Force

Write-Output "[ENV] Generated $Target from template with random secrets."
Write-Output "[ENV] App admin: $($generated['ADMIN_PHONE']) / $($generated['ADMIN_PASSWORD'])"
