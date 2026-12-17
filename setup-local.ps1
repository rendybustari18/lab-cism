$ErrorActionPreference = 'Stop'
$envPath = Join-Path $PSScriptRoot '.env'
function New-CismSecret {
    $bytes = [byte[]]::new(32)
    $rng = [System.Security.Cryptography.RandomNumberGenerator]::Create()
    try { $rng.GetBytes($bytes) } finally { $rng.Dispose() }
    [Convert]::ToBase64String($bytes)
}
try {
    $file = [IO.File]::Open($envPath, [IO.FileMode]::CreateNew, [IO.FileAccess]::Write)
} catch [IO.IOException] {
    if ([IO.File]::Exists($envPath)) { Write-Output '.env already exists.'; return }
    throw
}
$writer = [IO.StreamWriter]::new($file, [Text.UTF8Encoding]::new($false))
try {
    $writer.WriteLine('CISM_APP_KEY=base64:' + (New-CismSecret))
    foreach ($name in 'CISM_BOOTSTRAP_DB_PASSWORD', 'CISM_MIGRATION_DB_PASSWORD', 'CISM_RUNTIME_DB_PASSWORD', 'CISM_DEMO_PASSWORD') {
        $writer.WriteLine($name + '=' + (New-CismSecret))
    }
} finally {
    $writer.Dispose()
}
Write-Output 'Local configuration created. Keep .env out of the upload.'
