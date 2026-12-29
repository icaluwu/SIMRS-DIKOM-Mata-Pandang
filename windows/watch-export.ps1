# watch-export.ps1 - Watcher folder export HEYEX (OCT) & Virtual PDF Printer (Zeiss HFA 3)
# Windows 11 / PowerShell 5.1+ (tanpa modul eksternal).
# Jalankan: powershell -ExecutionPolicy Bypass -File watch-export.ps1
# Wajib: set env mesin EYE_INGEST_URL (mis. https://simrs.local/api/eye-scans/ingest) dan EYE_INGEST_TOKEN.

param(
    [int]$IntervalSec = 5,
    [int]$MaxAttempts = 5,
    [string]$LogFile = "$PSScriptRoot\watch-export.log"
)

$ErrorActionPreference = 'Stop'
$Folders = @(
    @{ Path = 'C:\HEYEX-Export';       Device = 'heidelberg_oct' },
    @{ Path = 'C:\Zeiss-PDF-Export';   Device = 'zeiss_hfa' }
)
$ApiUrl = $env:EYE_INGEST_URL
$Token  = $env:EYE_INGEST_TOKEN
if (-not $ApiUrl -or -not $Token) { throw 'EYE_INGEST_URL / EYE_INGEST_TOKEN belum diset.' }

$attempts = @{}   # path -> jumlah percobaan gagal (in-memory)

function Write-Log([string]$Message) {
    "$(Get-Date -Format 'yyyy-MM-dd HH:mm:ss') $Message" | Add-Content -Path $LogFile -Encoding UTF8
}

function Get-MrnFromName([string]$Name) {
    # Nama file disarankan: <NoRM>_<jenis>_<tanggal>.pdf
    if ($Name -match '^(\d{4,12})[_\-\s]') { return $Matches[1] }
    return $null
}

function Send-Scan([System.IO.FileInfo]$File, [string]$Device) {
    $client = [System.Net.Http.HttpClient]::new()
    try {
        $client.DefaultRequestHeaders.Authorization = [System.Net.Http.Headers.AuthenticationHeaderValue]::new('Bearer', $Token)
        $content = [System.Net.Http.MultipartFormDataContent]::new()
        $stream = [System.IO.File]::OpenRead($File.FullName)
        try {
            $fileContent = [System.Net.Http.StreamContent]::new($stream)
            $fileContent.Headers.ContentType = [System.Net.Http.Headers.MediaTypeHeaderValue]::Parse(
                $(if ($File.Extension -match '\.pdf$') { 'application/pdf' } else { 'application/octet-stream' })
            )
            $content.Add($fileContent, 'file', $File.Name)
            $content.Add([System.Net.Http.StringContent]::new($Device), 'device')
            $mrn = Get-MrnFromName $File.Name
            if ($mrn) { $content.Add([System.Net.Http.StringContent]::new($mrn), 'patient_mrn') }

            $response = $client.PostAsync($ApiUrl, $content).GetAwaiter().GetResult()
            $body = $response.Content.ReadAsStringAsync().GetAwaiter().GetResult()
            return @{ Ok = $response.IsSuccessStatusCode; Code = [int]$response.StatusCode; Body = $body }
        } finally { $stream.Dispose() }
    } finally { $client.Dispose() }
}

Write-Log "Watcher mulai. Interval ${IntervalSec}s."
while ($true) {
    foreach ($folder in $Folders) {
        if (-not (Test-Path $folder.Path)) { continue }
        $cutoff = (Get-Date).AddSeconds(-$IntervalSec)

        Get-ChildItem -Path $folder.Path -File |
            Where-Object { $_.Extension -match '^\.(pdf|jpg|jpeg|png|txt)$' -and $_.Length -gt 0 -and $_.LastWriteTime -lt $cutoff } |
            ForEach-Object {
                $file = $_
                try {
                    $result = Send-Scan $file $folder.Device
                    if ($result.Ok) {
                        $doneDir = Join-Path $folder.Path '_processed'
                        New-Item -ItemType Directory -Force -Path $doneDir | Out-Null
                        Move-Item -Path $file.FullName -Destination (Join-Path $doneDir $file.Name) -Force
                        $attempts.Remove($file.FullName)
                        Write-Log "OK [$($result.Code)] $($file.Name) -> $($result.Body)"
                    } else {
                        $attempts[$file.FullName] = 1 + [int]$attempts[$file.FullName]
                        Write-Log "GAGAL [$($result.Code)] $($file.Name) attempt $($attempts[$file.FullName]): $($result.Body)"
                    }
                } catch {
                    $attempts[$file.FullName] = 1 + [int]$attempts[$file.FullName]
                    Write-Log "ERROR $($file.Name) attempt $($attempts[$file.FullName]): $($_.Exception.Message)"
                }

                if ([int]$attempts[$file.FullName] -ge $MaxAttempts) {
                    $failDir = Join-Path $folder.Path '_failed'
                    New-Item -ItemType Directory -Force -Path $failDir | Out-Null
                    Move-Item -Path $file.FullName -Destination (Join-Path $failDir $file.Name) -Force
                    $attempts.Remove($file.FullName)
                    Write-Log "DIPINDAH ke _failed: $($file.Name)"
                }
            }
    }
    Start-Sleep -Seconds $IntervalSec
}
