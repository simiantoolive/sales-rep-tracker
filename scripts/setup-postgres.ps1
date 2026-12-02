<#
  Creates a dedicated PostgreSQL role plus a development and a test database
  for this project, then writes the role's password into the local .env file.

  - Passwords are typed by you locally and are never printed or committed.
  - The script refuses to touch anything that already exists (it only CREATEs).

  Usage (from the project root):
      powershell -ExecutionPolicy Bypass -File .\scripts\setup-postgres.ps1
#>
$ErrorActionPreference = 'Stop'

$Psql      = 'C:\Program Files\PostgreSQL\16\bin\psql.exe'
$PgHost    = '127.0.0.1'
$PgPort    = '5433'
$SuperUser = 'postgres'
$AppRole   = 'sales_rep_tracker'
$DevDb     = 'sales_rep_tracker'
$TestDb    = 'sales_rep_tracker_test'
$EnvFile   = Join-Path (Split-Path $PSScriptRoot -Parent) '.env'

function Read-Secret([string]$prompt) {
    $s = Read-Host -Prompt $prompt -AsSecureString
    $b = [Runtime.InteropServices.Marshal]::SecureStringToBSTR($s)
    try { [Runtime.InteropServices.Marshal]::PtrToStringBSTR($b) }
    finally { [Runtime.InteropServices.Marshal]::ZeroFreeBSTR($b) }
}

function Invoke-Psql([string]$sql, [string]$db = 'postgres') {
    $out = $sql | & $Psql -h $PgHost -p $PgPort -U $SuperUser -d $db -w -X -q -t -A -v ON_ERROR_STOP=1 -f - 2>&1
    if ($LASTEXITCODE -ne 0) { throw "psql failed: $out" }
    return ($out | Out-String).Trim()
}

if (-not (Test-Path $EnvFile)) { throw ".env not found at $EnvFile" }

$env:PGPASSWORD = Read-Secret "Password for existing PostgreSQL superuser '$SuperUser' (port $PgPort)"
try {
    Write-Host "Connected as: $(Invoke-Psql 'select current_user || '' on '' || version();')"

    # --- Safety: never modify anything that already exists -----------------
    $existing = Invoke-Psql "select 'role:' || rolname from pg_roles where rolname = '$AppRole'
                             union all
                             select 'database:' || datname from pg_database where datname in ('$DevDb', '$TestDb');"
    if ($existing) {
        throw "Aborting - these already exist and will NOT be modified:`n$existing"
    }

    $appPass  = Read-Secret "Choose a NEW password for role '$AppRole'"
    $appPass2 = Read-Secret "Repeat the new password"
    if ($appPass -ne $appPass2) { throw 'Passwords do not match.' }
    if ($appPass.Length -lt 12) { throw 'Please use at least 12 characters.' }
    if ($appPass -match '[\s"#]') { throw 'Please avoid spaces, double quotes and # (they complicate .env quoting).' }
    $sqlPass = $appPass.Replace("'", "''")

    # Role: login only, no superuser / createdb / createrole.
    Invoke-Psql "CREATE ROLE $AppRole LOGIN NOSUPERUSER NOCREATEDB NOCREATEROLE NOREPLICATION PASSWORD '$sqlPass';" | Out-Null
    foreach ($db in @($DevDb, $TestDb)) {
        Invoke-Psql "CREATE DATABASE $db OWNER $AppRole ENCODING 'UTF8' TEMPLATE template0;" | Out-Null
        Invoke-Psql "REVOKE ALL ON DATABASE $db FROM PUBLIC; GRANT ALL ON DATABASE $db TO $AppRole;" | Out-Null
        Write-Host "Created database $db (owner $AppRole)"
    }
    Write-Host "Created role $AppRole"

    # Write the password into .env (local only, git-ignored).
    $lines = Get-Content $EnvFile
    $lines = $lines | ForEach-Object { if ($_ -match '^\s*DB_PASSWORD=') { "DB_PASSWORD=`"$appPass`"" } else { $_ } }
    Set-Content -Path $EnvFile -Value $lines -Encoding UTF8
    Write-Host "Updated DB_PASSWORD in .env"
    Write-Host "Done."
}
finally {
    Remove-Item Env:PGPASSWORD -ErrorAction SilentlyContinue
    $appPass = $null; $appPass2 = $null; $sqlPass = $null
}
