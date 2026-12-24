# Gera o ZIP oficial a partir do que está gravado no git. Uso: powershell -File tools\gerar-zip.ps1 [-Destino pasta] [-Ref v1.2.0]
param([string]$Destino = (Join-Path $PSScriptRoot '..\..\instaladores'), [string]$Ref = 'HEAD')
$ErrorActionPreference = 'Stop'
$slug = 'ml-gallery-migrator-pro'
$raiz = (Resolve-Path (Join-Path $PSScriptRoot '..')).Path
$principal = (git -C $raiz show "${Ref}:$slug.php") -join "`n"
$versao = [regex]::Match($principal, '(?m)^ \* Version:\s+(\S+)').Groups[1].Value
if ($principal -notmatch "'MLGMP_VERSION', '$([regex]::Escape($versao))'") { throw 'Versão do cabeçalho diferente da constante.' }
if (-not (((git -C $raiz show "${Ref}:readme.txt") -join "`n") -match "(?m)^Stable tag: $([regex]::Escape($versao))$")) { throw 'Stable tag diferente.' }
New-Item -ItemType Directory -Force $Destino | Out-Null
$zip = Join-Path (Resolve-Path $Destino).Path "$slug-v$versao.zip"
git -C $raiz -c core.autocrlf=false archive --format=zip -9 --prefix=$slug/ -o $zip $Ref
if ($LASTEXITCODE) { throw 'Falha ao gerar o ZIP.' }
"$zip"
(Get-FileHash $zip -Algorithm SHA256).Hash.ToLower()
