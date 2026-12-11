<#
  Diagnostic des tests : lance chaque fichier de test l'un après l'autre (jamais deux en même temps),
  recommence un fichier qui a échoué à cause d'une coupure réseau, garde la sortie complète de chacun
  et écrit un résumé (resume.md) à envoyer.

  Utilisation, depuis le dossier du projet :
      powershell -ExecutionPolicy Bypass -File scripts\diagnostic-tests.ps1
      powershell -ExecutionPolicy Bypass -File scripts\diagnostic-tests.ps1 -Filtre Stock
      powershell -ExecutionPolicy Bypass -File scripts\diagnostic-tests.ps1 -Essais 3

  Les résultats vont dans storage\logs\diagnostic-<date-heure>\ (dossier ignoré par Git).
#>
param(
    [string]$Filtre = "",
    [int]$Essais = 2,
    [int]$Pause = 30
)

$ErrorActionPreference = "Continue"
[Console]::OutputEncoding = [System.Text.Encoding]::UTF8
$racine = Split-Path -Parent $PSScriptRoot
Set-Location $racine

$horodatage = Get-Date -Format "yyyyMMdd-HHmm"
$dossier = Join-Path $racine "storage\logs\diagnostic-$horodatage"
New-Item -ItemType Directory -Force -Path $dossier | Out-Null

$motifReseau = "could not translate host name|no connection to the server|Connection timed out|connection to server .* failed|" +
               "SQLSTATE\[08006\]|SQLSTATE\[08001\]|server closed the connection|SSL SYSCALL|statement timeout|canceling statement due to"

$fichiers = Get-ChildItem -Path (Join-Path $racine "tests") -Recurse -Filter "*Test.php" |
    Where-Object { $_.FullName -like "*$Filtre*" } | Sort-Object FullName
if ($fichiers.Count -eq 0) {
    Write-Host "Aucun fichier de test ne correspond a '$Filtre'." -ForegroundColor Yellow
    exit 1
}

Write-Host ""
Write-Host "Diagnostic des tests : $($fichiers.Count) fichier(s), un a la fois. Resultats : $dossier" -ForegroundColor Cyan
Write-Host ""

$resultats = @()
$debutTotal = Get-Date
foreach ($f in $fichiers) {
    $relatif = $f.FullName.Substring($racine.Length + 1)
    $nom = $f.BaseName
    $essai = 0
    do {
        $essai++
        Write-Host ("{0,-55} essai {1}..." -f $relatif, $essai) -NoNewline
        $debut = Get-Date
        $sortie = (& php artisan test $relatif 2>&1 | Out-String)
        $code = $LASTEXITCODE
        $duree = [int]((Get-Date) - $debut).TotalSeconds
        $sortie | Out-File -FilePath (Join-Path $dossier "$nom.txt") -Encoding utf8
        $reseau = ($code -ne 0) -and ($sortie -match $motifReseau)

        $passes = 0; $echecs = 0; $sautes = 0
        if ($sortie -match "(\d+) passed") { $passes = [int]$Matches[1] }
        if ($sortie -match "(\d+) failed") { $echecs = [int]$Matches[1] }
        if ($sortie -match "(\d+) skipped") { $sautes = [int]$Matches[1] }

        if ($code -eq 0) { $statut = "REUSSI" ; $couleur = "Green" }
        elseif ($reseau) { $statut = "RESEAU" ; $couleur = "Yellow" }
        else { $statut = "ECHEC" ; $couleur = "Red" }
        Write-Host (" {0} ({1} reussis, {2} echecs, {3} s)" -f $statut, $passes, $echecs, $duree) -ForegroundColor $couleur

        if ($statut -eq "RESEAU" -and $essai -le $Essais) {
            Write-Host "   coupure reseau : nouvel essai dans $Pause s" -ForegroundColor Yellow
            Start-Sleep -Seconds $Pause
        }
    } while ($statut -eq "RESEAU" -and $essai -le $Essais)

    $premiereErreur = ""
    if ($statut -ne "REUSSI") {
        $ligne = ($sortie -split "`r?`n" | Where-Object { $_ -match "FAILED|Exception|SQLSTATE|Failed asserting" } | Select-Object -First 1)
        if ($ligne) { $premiereErreur = $ligne.Trim() -replace "\|", "/" }
    }
    $resultats += [pscustomobject]@{
        Fichier = $relatif; Statut = $statut; Reussis = $passes; Echecs = $echecs; Sautes = $sautes; Essais = $essai; Secondes = $duree;
        Erreur = $premiereErreur
    }
}

$dureeTotale = [int]((Get-Date) - $debutTotal).TotalMinutes
$reussis = ($resultats | Where-Object Statut -eq "REUSSI").Count
$reseaux = ($resultats | Where-Object Statut -eq "RESEAU").Count
$echecs = ($resultats | Where-Object Statut -eq "ECHEC").Count

$md = @()
$md += "# Diagnostic des tests du $(Get-Date -Format 'dd/MM/yyyy HH:mm')"
$md += ""
$md += "- Fichiers : $($resultats.Count) — reussis : $reussis, echecs : $echecs, coupures reseau : $reseaux"
$md += "- Tests : $(($resultats | Measure-Object Reussis -Sum).Sum) reussis, $(($resultats | Measure-Object Echecs -Sum).Sum) en echec"
$md += "- Duree : $dureeTotale min"
$md += ""
$md += "| Fichier | Statut | Reussis | Echecs | Essais | Secondes | Premiere erreur |"
$md += "|---|---|---|---|---|---|---|"
foreach ($r in $resultats) {
    $md += "| $($r.Fichier) | $($r.Statut) | $($r.Reussis) | $($r.Echecs) | $($r.Essais) | $($r.Secondes) | $($r.Erreur) |"
}
$md += ""
$md += "Sortie complete de chaque fichier : un fichier .txt par test dans ce dossier."
$md | Out-File -FilePath (Join-Path $dossier "resume.md") -Encoding utf8

Write-Host ""
Write-Host "Termine en $dureeTotale min : $reussis reussi(s), $echecs echec(s), $reseaux coupure(s) reseau." -ForegroundColor Cyan
Write-Host "Resume a envoyer : $(Join-Path $dossier 'resume.md')" -ForegroundColor Cyan
if ($echecs -gt 0 -or $reseaux -gt 0) { exit 1 } else { exit 0 }
