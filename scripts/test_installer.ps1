# Runs only on the disposable GitHub Windows runner. Inno writes an actual
# per-user registration in a dedicated non-default folder, without opening OBS or the agent.
$ErrorActionPreference = 'Stop'
$root = Join-Path $env:RUNNER_TEMP 'StreamControl CI custom installation'
$installer = @(Get-ChildItem 'dist/installer' -Filter '*-win-x64-setup.exe')
if ($installer.Count -ne 1) { throw 'Expected exactly one installer.' }
$dirArg = '/DIR="' + $root + '"'
$setup = Start-Process -FilePath $installer[0].FullName -ArgumentList @('/SP-', '/VERYSILENT', '/SUPPRESSMSGBOXES', '/NORESTART', '/NOCLOSEAPPLICATIONS', $dirArg) -Wait -PassThru
if ($setup.ExitCode -ne 0) { throw "Custom installation returned $($setup.ExitCode)" }
if (!(Test-Path (Join-Path $root 'StreamControl.Agent.exe'))) { throw 'Installer did not use the requested directory.' }
dotnet run --project tests/Update.Tests/Update.Tests.csproj -c Release -- --installed-at "$root"
if ($LASTEXITCODE -ne 0) { exit $LASTEXITCODE }
