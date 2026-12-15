param(
    [string]$Template = "",
    [string]$Target = "",
    [switch]$EnsureAppUrl
)

$ErrorActionPreference = "Stop"

$root = Split-Path -Parent $PSScriptRoot
if ([string]::IsNullOrWhiteSpace($Template)) {
    $Template = Join-Path $root ".env.prod.example"
}
if ([string]::IsNullOrWhiteSpace($Target)) {
    $Target = Join-Path $root ".env.prod"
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

function Get-LanIPv4 {
    $fallback = @()
    try {
        $routes = Get-NetRoute -AddressFamily IPv4 -DestinationPrefix "0.0.0.0/0" -ErrorAction Stop |
            Where-Object { $_.NextHop -and $_.NextHop -ne "0.0.0.0" } |
            Sort-Object RouteMetric, InterfaceMetric
        foreach ($route in $routes) {
            try {
                $addresses = Get-NetIPAddress -AddressFamily IPv4 -InterfaceIndex $route.ifIndex -ErrorAction Stop |
                    Where-Object {
                        $_.IPAddress -notlike "127.*" -and
                        $_.IPAddress -notlike "169.254.*" -and
                        $_.IPAddress -ne "0.0.0.0"
                    }
                foreach ($addr in $addresses) {
                    if ($addr.IPAddress -match "^(10\.|192\.168\.|172\.(1[6-9]|2\d|3[01])\.)") {
                        return $addr.IPAddress
                    }
                    $fallback += $addr.IPAddress
                }
            } catch {
                # Try the next default route interface.
            }
        }
    } catch {
        # Fall back to any active non-loopback IPv4 address below.
    }

    if ($fallback.Count -gt 0) {
        return $fallback[0]
    }

    try {
        $addr = Get-NetIPAddress -AddressFamily IPv4 -ErrorAction Stop |
            Where-Object {
                $_.IPAddress -notlike "127.*" -and
                $_.IPAddress -notlike "169.254.*" -and
                $_.IPAddress -ne "0.0.0.0"
            } |
            Sort-Object InterfaceMetric |
            Select-Object -First 1
        if ($addr) {
            return $addr.IPAddress
        }
    } catch {
        # No usable network interface detected.
    }

    return $null
}

function Get-DesiredAppUrl {
    $lanIp = Get-LanIPv4
    if (-not [string]::IsNullOrWhiteSpace($lanIp)) {
        return "http://$lanIp"
    }
    return "http://localhost"
}

function Test-AutoAppUrl([string]$Url) {
    if ([string]::IsNullOrWhiteSpace($Url)) {
        return $true
    }
    $value = $Url.Trim().TrimEnd("/")
    if ($value -notmatch "^http://") {
        # Keep explicit HTTPS/domain URLs untouched.
        return $false
    }
    $hostPart = ($value -replace "^http://", "") -replace ":\d+$", ""
    if ($hostPart -eq "localhost" -or $hostPart -eq "0.0.0.0" -or $hostPart -like "127.*") {
        return $true
    }
    if ($hostPart -match "^10\." -or $hostPart -match "^192\.168\." -or $hostPart -match "^172\.(1[6-9]|2\d|3[01])\.") {
        return $true
    }
    return $false
}

$utf8NoBom = New-Object System.Text.UTF8Encoding($false)

if (Test-Path -LiteralPath $Target) {
    if (-not $EnsureAppUrl) {
        exit 0
    }

    $lines = Get-Content -LiteralPath $Target -Encoding UTF8
    $result = New-Object System.Collections.Generic.List[string]
    $foundAppUrl = $false
    $currentAppUrl = ""
    $changed = $false
    $desiredAppUrl = Get-DesiredAppUrl

    foreach ($line in $lines) {
        if ($line -cmatch "^\s*APP_URL=(.*)$") {
            $foundAppUrl = $true
            $currentAppUrl = $Matches[1].Trim()
            if (Test-AutoAppUrl $currentAppUrl) {
                if ($currentAppUrl -ne $desiredAppUrl) {
                    $result.Add("APP_URL=$desiredAppUrl")
                    $currentAppUrl = $desiredAppUrl
                    $changed = $true
                } else {
                    $result.Add($line)
                }
            } else {
                $result.Add($line)
            }
        } else {
            $result.Add($line)
        }
    }

    if (-not $foundAppUrl) {
        $result.Add("APP_URL=$desiredAppUrl")
        $currentAppUrl = $desiredAppUrl
        $changed = $true
    }

    if ($changed) {
        $temp = $Target + ".tmp"
        [System.IO.File]::WriteAllLines($temp, $result, $utf8NoBom)
        Move-Item -LiteralPath $temp -Destination $Target -Force
        Write-Output "[ENV] APP_URL updated to $currentAppUrl (auto-detected for QR codes)."
    } else {
        Write-Output "[ENV] APP_URL for QR codes: $currentAppUrl"
    }
    exit 0
}

if (-not (Test-Path -LiteralPath $Template)) {
    Write-Error "Template not found: $Template"
    exit 1
}

$appUrl = Get-DesiredAppUrl

# Keep these in sync with README.md ("Тестовые аккаунты").
$generated = @{
    "APP_SECRET"              = New-RandomHex 32
    "APP_ENCRYPTION_KEY"      = New-EncryptionKey
    "APP_URL"                 = $appUrl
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
$foundAppUrl = $false
foreach ($line in $lines) {
    $replaced = $false
    if ($line -cmatch '^\s*([A-Za-z_][A-Za-z0-9_]*)=(.*)$') {
        $key = $Matches[1]
        if ($key -eq "APP_URL") {
            $foundAppUrl = $true
        }
        if ($generated.ContainsKey($key)) {
            $result.Add("$key=$($generated[$key])")
            $replaced = $true
        }
    }
    if (-not $replaced) {
        $result.Add($line)
    }
}
if (-not $foundAppUrl) {
    $result.Add("APP_URL=$appUrl")
}

$temp = $Target + ".tmp"
[System.IO.File]::WriteAllLines($temp, $result, $utf8NoBom)
Move-Item -LiteralPath $temp -Destination $Target -Force

Write-Output "[ENV] Generated $Target from template with random secrets."
Write-Output "[ENV] APP_URL for QR codes: $appUrl"
Write-Output "[ENV] App admin: $($generated['ADMIN_PHONE']) / $($generated['ADMIN_PASSWORD'])"
