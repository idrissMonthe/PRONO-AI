#Requires -Version 5.1
<#
.SYNOPSIS
    Libere l'espace disque occupe par Docker Desktop (backend WSL2) et verifie
    que la stack PronoIA redemarre correctement.

.DESCRIPTION
    Etapes :
      1. Etat des lieux : espace libre sur C:, taille du VHDX, docker system df.
      2. Prune du cache de build uniquement. Les images en usage et surtout les
         VOLUMES ne sont jamais touches (la base MySQL est conservee).
      3. fstrim dans la VM Docker : les blocs liberes sont marques comme vides,
         sans quoi le compactage ne recupere presque rien.
      4. Arret de Docker Desktop et de WSL, puis compactage du VHDX avec
         diskpart (montage en lecture seule). C'est cette etape qui rend
         reellement l'espace a Windows.
      5. Redemarrage de Docker Desktop et docker compose up -d.
      6. Verification : conteneurs running/healthy, dashboard HTTP 200.

    Le compactage exige les droits administrateur : le script se relance
    lui-meme en eleve (invite UAC). Docker est indisponible pendant l'etape 4.

.PARAMETER ProjectPath
    Racine du projet (le dossier qui contient docker-compose.yml).
    Par defaut : le dossier parent du dossier scripts/.

.PARAMETER TimeoutSeconds
    Attente maximale, par conteneur, pour revenir a l'etat running/healthy.

.PARAMETER SkipCompact
    Fait seulement prune + fstrim : ni arret de Docker, ni compactage du VHDX.
    Ne demande pas les droits administrateur.

.PARAMETER NoPause
    Ne pas attendre une touche a la fin (utile en tache planifiee).

.EXAMPLE
    .\scripts\clean-docker-space.ps1

.EXAMPLE
    .\scripts\clean-docker-space.ps1 -SkipCompact
#>
[CmdletBinding()]
param(
    [string]$ProjectPath = '',
    [int]$TimeoutSeconds = 240,
    [string]$HttpCheckUrl = 'http://127.0.0.1:8000/',
    [string[]]$ExpectedContainers = @('pronoia-db', 'pronoia-ai', 'pronoia-laravel', 'pronoia-scheduler'),
    [switch]$SkipCompact,
    [switch]$NoPause
)

$ErrorActionPreference = 'Continue'

function Write-Step { param([string]$Text) Write-Host ''; Write-Host "==> $Text" -ForegroundColor Cyan }
function Write-Ok { param([string]$Text) Write-Host "    [OK] $Text" -ForegroundColor Green }
function Write-Warn { param([string]$Text) Write-Host "    [!] $Text" -ForegroundColor Yellow }
function Write-Err { param([string]$Text) Write-Host "    [X] $Text" -ForegroundColor Red }
function Write-Info { param([string]$Text) Write-Host "    $Text" -ForegroundColor DarkGray }

# --- Chemins ---------------------------------------------------------------
# $PSScriptRoot n'est pas encore fiable pendant la liaison des parametres :
# on resout la racine du projet ici.
if ([string]::IsNullOrWhiteSpace($ProjectPath)) {
    $ProjectPath = Split-Path -Parent $PSScriptRoot
}
if ([string]::IsNullOrWhiteSpace($ProjectPath)) {
    $ProjectPath = (Get-Location).Path
}

if (-not (Test-Path -LiteralPath $ProjectPath)) {
    Write-Err "Dossier projet introuvable : $ProjectPath"
    exit 1
}
$ProjectPath = (Resolve-Path -LiteralPath $ProjectPath).Path
$ComposeFile = Join-Path $ProjectPath 'docker-compose.yml'

$script:VhdxPath = Join-Path $env:LOCALAPPDATA 'Docker\wsl\disk\docker_data.vhdx'
if (-not (Test-Path -LiteralPath $script:VhdxPath)) {
    # Ancienne arborescence de Docker Desktop (< 4.30)
    $legacy = Join-Path $env:LOCALAPPDATA 'Docker\wsl\data\ext4.vhdx'
    if (Test-Path -LiteralPath $legacy) {
        $script:VhdxPath = $legacy
    } else {
        Write-Err "Disque virtuel Docker introuvable (ni docker_data.vhdx, ni data\ext4.vhdx)."
        Write-Info "Docker Desktop est-il installe avec le backend WSL2 ?"
        exit 1
    }
}

# --- Auto-elevation (diskpart exige l'administrateur) ----------------------
$isAdmin = ([Security.Principal.WindowsPrincipal][Security.Principal.WindowsIdentity]::GetCurrent()).IsInRole(
    [Security.Principal.WindowsBuiltInRole]::Administrator)

if (-not $SkipCompact -and -not $isAdmin) {
    Write-Step 'Elevation des privileges (invite UAC)'
    Write-Info 'Le compactage du disque virtuel exige les droits administrateur.'
    $argList = @(
        '-NoProfile',
        '-ExecutionPolicy', 'Bypass',
        '-File', ('"{0}"' -f $PSCommandPath),
        '-ProjectPath', ('"{0}"' -f $ProjectPath),
        '-TimeoutSeconds', $TimeoutSeconds
    )
    if ($NoPause) { $argList += '-NoPause' }
    try {
        Start-Process -FilePath 'powershell.exe' -Verb RunAs -ArgumentList ($argList -join ' ') | Out-Null
    } catch {
        Write-Err "Elevation refusee. Relancez le script en tant qu'administrateur."
        if (-not $NoPause) { Read-Host 'Appuyez sur Entree pour fermer' | Out-Null }
        exit 1
    }
    exit 0
}

# --- Helpers Docker -------------------------------------------------------
function Get-FreeGB {
    $drive = $env:SystemDrive.TrimEnd(':')
    return [math]::Round((Get-PSDrive -Name $drive).Free / 1GB, 2)
}

function Get-VhdxSizeGB {
    return [math]::Round((Get-Item -LiteralPath $script:VhdxPath).Length / 1GB, 2)
}

function Test-DockerEngine {
    & docker info *> $null
    return ($LASTEXITCODE -eq 0)
}

function Wait-DockerEngine {
    param([int]$TimeoutSec = 240)
    $deadline = (Get-Date).AddSeconds($TimeoutSec)
    while ((Get-Date) -lt $deadline) {
        if (Test-DockerEngine) { return $true }
        Start-Sleep -Seconds 3
    }
    return (Test-DockerEngine)
}

function Start-DockerDesktop {
    if (Test-DockerEngine) { return $true }
    Write-Info 'Demarrage de Docker Desktop...'
    & docker desktop start *> $null
    if ($LASTEXITCODE -ne 0) {
        $exe = Join-Path $env:ProgramFiles 'Docker\Docker\Docker Desktop.exe'
        if (Test-Path -LiteralPath $exe) { Start-Process -FilePath $exe | Out-Null }
    }
    return (Wait-DockerEngine -TimeoutSec 240)
}

function Test-VhdxUnlocked {
    # Seule preuve fiable que plus rien (WSL/Docker) ne tient le fichier.
    try {
        $fs = [System.IO.File]::Open($script:VhdxPath, 'Open', 'Read', 'None')
        $fs.Close()
        $fs.Dispose()
        return $true
    } catch {
        return $false
    }
}

function Stop-DockerDesktop {
    Write-Info 'Arret de Docker Desktop et de WSL...'
    & docker desktop stop *> $null
    if ($LASTEXITCODE -ne 0) {
        Get-Process -Name 'Docker Desktop' -ErrorAction SilentlyContinue |
            Stop-Process -Force -ErrorAction SilentlyContinue
    }
    & wsl --shutdown *> $null

    $deadline = (Get-Date).AddSeconds(120)
    while ((Get-Date) -lt $deadline) {
        if (Test-VhdxUnlocked) { return $true }
        Start-Sleep -Seconds 2
    }
    return (Test-VhdxUnlocked)
}

function Invoke-Fstrim {
    # Le filesystem Docker n'est pas visible depuis un conteneur classique :
    # on entre dans le namespace de PID 1 de la VM pour le trimmer.
    $out = & docker run --rm --privileged --pid=host alpine:3 sh -c 'nsenter -t 1 -m -- fstrim -av' 2>&1
    $code = $LASTEXITCODE
    & docker rmi alpine:3 *> $null   # l'image de service ne doit pas rester
    # On ne garde que les lignes utiles (le pull affiche des dizaines de lignes).
    $clean = @($out | Where-Object { "$_" -match '(?i)trimmed|error|erreur|failed|denied|not found' })
    return @{ ExitCode = $code; Output = ($clean -join "`n") }
}

function Invoke-DiskpartCompact {
    $lines = @(
        ('select vdisk file="{0}"' -f $script:VhdxPath),
        'attach vdisk readonly',
        'compact vdisk',
        'detach vdisk',
        'exit'
    )
    $content = ($lines -join "`r`n") + "`r`n"
    $scriptFile = Join-Path $env:TEMP ('compact-docker-vhdx-{0}.txt' -f (Get-Date -Format 'HHmmss'))
    Set-Content -LiteralPath $scriptFile -Value $content -Encoding ASCII

    $out = & diskpart /s $scriptFile 2>&1
    $code = $LASTEXITCODE
    Remove-Item -LiteralPath $scriptFile -Force -ErrorAction SilentlyContinue

    $text = ($out -join "`n")
    # La progression affiche des centaines de lignes : on ne garde que le utile.
    $summary = $out | Where-Object { $_ -notmatch '(?i)(pour cent|percent)' -and $_.Trim() -ne '' }
    $hasError = $text -match '(?i)\berreur\b|\berror\b|\bfailed\b'

    return @{
        ExitCode  = $code
        HasError  = $hasError
        Summary   = @($summary)
    }
}

function Wait-ContainerReady {
    param([string]$Name, [int]$TimeoutSec = 240)
    $deadline = (Get-Date).AddSeconds($TimeoutSec)
    $lastState = 'absent'
    while ((Get-Date) -lt $deadline) {
        $state = & docker inspect -f '{{.State.Status}}' $Name 2>$null
        if ($state) { $lastState = "$state".Trim() }

        if ($lastState -eq 'running') {
            $health = & docker inspect -f '{{if .State.Health}}{{.State.Health.Status}}{{else}}none{{end}}' $Name 2>$null
            if ($health) { $health = "$health".Trim() } else { $health = 'none' }
            if ($health -eq 'healthy' -or $health -eq 'none') { return 'running' }
            $lastState = "running ($health)"
        }
        Start-Sleep -Seconds 3
    }
    return $lastState
}

function Wait-Http200 {
    param([string]$Url, [int]$TimeoutSec = 90)
    $deadline = (Get-Date).AddSeconds($TimeoutSec)
    while ((Get-Date) -lt $deadline) {
        try {
            $response = Invoke-WebRequest -Uri $Url -UseBasicParsing -TimeoutSec 5
            if ($response.StatusCode -eq 200) { return $true }
        } catch {
            # service pas encore pret
        }
        Start-Sleep -Seconds 3
    }
    return $false
}

# --- Execution ------------------------------------------------------------
$failures = New-Object System.Collections.Generic.List[string]
$freeBefore = Get-FreeGB
$vhdxBefore = Get-VhdxSizeGB
$pruneTotal = 'inconnu'

Write-Host ''
Write-Host '=======================================================' -ForegroundColor White
Write-Host '   PRONOIA - Nettoyage disque Docker (WSL2)' -ForegroundColor White
Write-Host '=======================================================' -ForegroundColor White

# 1 -----------------------------------------------------------------------
Write-Step '1/6  Etat des lieux'
Write-Info ("Espace libre C:   {0} Go" -f $freeBefore)
Write-Info ("VHDX Docker       {0} Go  ({1})" -f $vhdxBefore, $script:VhdxPath)
if (Test-DockerEngine) {
    & docker system df 2>&1 | ForEach-Object { Write-Info "$_" }
} else {
    Write-Warn 'Moteur Docker arrete : les tailles internes seront relevees apres demarrage.'
}

# 2 -----------------------------------------------------------------------
Write-Step '2/6  Prune du cache de build (images en usage et volumes conserves)'
if (-not (Start-DockerDesktop)) {
    Write-Err 'Docker Desktop ne repond pas : impossible de continuer.'
    $failures.Add('Moteur Docker indisponible')
}

if ($failures.Count -eq 0) {
    $pruneOut = & docker builder prune -a -f 2>&1
    if ($LASTEXITCODE -ne 0) {
        Write-Err 'docker builder prune a echoue.'
        Write-Info (($pruneOut | Select-Object -Last 5) -join "`n")
        $failures.Add('Prune du cache de build')
    } else {
        $totalLine = $pruneOut | Where-Object { $_ -match '(?i)^\s*Total\s*:' } | Select-Object -Last 1
        if ($totalLine) { $pruneTotal = ("$totalLine" -replace '(?i)^\s*Total\s*:\s*', '').Trim() }
        Write-Ok ("Cache libere : {0}" -f $pruneTotal)
    }
}

# 3 -----------------------------------------------------------------------
if ($failures.Count -eq 0) {
    Write-Step '3/6  fstrim dans la VM Docker (blocs liberes marques comme vides)'
    $trim = Invoke-Fstrim
    if ($trim.ExitCode -ne 0) {
        Write-Warn 'fstrim a echoue : le compactage risque de recuperer peu de place.'
        Write-Info (($trim.Output -split "`n" | Select-Object -Last 5) -join "`n")
    } else {
        $trim.Output -split "`n" | Where-Object { $_.Trim() -ne '' } | ForEach-Object { Write-Info $_ }
        Write-Ok 'fstrim termine.'
    }
}

# 4 -----------------------------------------------------------------------
$compactSkipped = $true
if ($failures.Count -eq 0) {
    Write-Step '4/6  Compactage du disque virtuel (Docker sera indisponible)'
    if ($SkipCompact) {
        Write-Info '-SkipCompact : etape ignoree, le VHDX ne sera pas reduit.'
    } else {
        $compactSkipped = $false
        if (-not (Stop-DockerDesktop)) {
            Write-Err 'Le VHDX reste verrouille : compactage annule (relancez le script plus tard).'
            $failures.Add('Arret de Docker Desktop')
        } else {
            Write-Info 'Compactage en cours (plusieurs minutes possibles)...'
            $dp = Invoke-DiskpartCompact
            $dp.Summary | ForEach-Object { Write-Info "$_" }
            if ($dp.ExitCode -ne 0 -or $dp.HasError) {
                Write-Err 'diskpart a signale une erreur : le VHDX n''a pas ete compacte.'
                $failures.Add('Compactage du VHDX')
            } else {
                Write-Ok ("VHDX compacte : {0} Go -> {1} Go" -f $vhdxBefore, (Get-VhdxSizeGB))
            }
        }
    }
}

# 5 -----------------------------------------------------------------------
Write-Step '5/6  Redemarrage de Docker et de la stack'
if (Start-DockerDesktop) {
    Write-Ok 'Moteur Docker operationnel.'
} else {
    Write-Err 'Docker Desktop ne redemarre pas.'
    $failures.Add('Redemarrage de Docker Desktop')
}

if (Test-DockerEngine) {
    if (Test-Path -LiteralPath $ComposeFile) {
        Push-Location -LiteralPath $ProjectPath
        $composeOut = & docker compose up -d 2>&1
        $composeCode = $LASTEXITCODE
        Pop-Location
        if ($composeCode -ne 0) {
            Write-Err 'docker compose up -d a echoue.'
            Write-Info (($composeOut | Select-Object -Last 10) -join "`n")
            $failures.Add('docker compose up -d')
        } else {
            Write-Ok 'docker compose up -d termine.'
        }
    } else {
        Write-Err "docker-compose.yml introuvable dans $ProjectPath"
        $failures.Add('docker-compose.yml introuvable')
    }
}

# 6 -----------------------------------------------------------------------
Write-Step '6/6  Verification des conteneurs et du dashboard'
foreach ($name in $ExpectedContainers) {
    $state = Wait-ContainerReady -Name $name -TimeoutSec $TimeoutSeconds
    if ($state -eq 'running') {
        Write-Ok "$name : running"
    } else {
        Write-Err "$name : etat '$state' (attendu : running)"
        $failures.Add("Conteneur $name")
    }
}

if (Wait-Http200 -Url $HttpCheckUrl -TimeoutSec 90) {
    Write-Ok "Dashboard $HttpCheckUrl : HTTP 200"
} else {
    Write-Err "Dashboard $HttpCheckUrl : pas de reponse 200"
    $failures.Add('Dashboard HTTP')
}

# --- Bilan ----------------------------------------------------------------
$freeAfter = Get-FreeGB
$vhdxAfter = Get-VhdxSizeGB
$gain = [math]::Round($freeAfter - $freeBefore, 2)

Write-Host ''
Write-Host '----------------------- BILAN -------------------------' -ForegroundColor White
Write-Info ("Espace libre C:   {0} Go  ->  {1} Go   ({2:+0.00;-0.00} Go)" -f $freeBefore, $freeAfter, $gain)
Write-Info ('VHDX Docker       {0} Go  ->  {1} Go' -f $vhdxBefore, $vhdxAfter)
Write-Info ("Cache de build    {0}" -f $pruneTotal)
if ($compactSkipped) {
    Write-Info 'Compactage        ignore (VHDX non reduit)'
} else {
    Write-Info 'Compactage        effectue'
}
Write-Host ''

if ($failures.Count -gt 0) {
    Write-Host 'ECHEC : ' -NoNewline -ForegroundColor Red
    Write-Host ($failures -join ', ') -ForegroundColor Red
    Write-Info 'Verifiez les conteneurs avec : docker compose ps'
    $exitCode = 1
} else {
    Write-Host 'SUCCES : espace libere et stack PronoIA operationnelle.' -ForegroundColor Green
    $exitCode = 0
}

if (-not $NoPause) {
    Write-Host ''
    Read-Host 'Appuyez sur Entree pour fermer' | Out-Null
}

exit $exitCode
