$ErrorActionPreference = 'Stop'

function Assert-Rehearsal {
    param(
        [Parameter(Mandatory = $true)]
        [bool] $Condition,
        [Parameter(Mandatory = $true)]
        [string] $Message
    )

    if (-not $Condition) {
        throw $Message
    }
}

$sourcePath = (Resolve-Path (Join-Path $PSScriptRoot '..\ops\Invoke-IarfLocalizationMigration.ps1')).Path
$tokens = $null
$parseErrors = $null
$sourceAst = [System.Management.Automation.Language.Parser]::ParseFile($sourcePath, [ref] $tokens, [ref] $parseErrors)
Assert-Rehearsal ($parseErrors.Count -eq 0) 'The localization migration wrapper did not parse.'

$baselineFunction = $sourceAst.FindAll({
    param($node)
    $node -is [System.Management.Automation.Language.FunctionDefinitionAst] -and
    $node.Name -eq 'Assert-HistoricalLmsMigrationBaseline'
}, $true) | Select-Object -First 1
$quoteFunction = $sourceAst.FindAll({
    param($node)
    $node -is [System.Management.Automation.Language.FunctionDefinitionAst] -and
    $node.Name -eq 'Get-ShQuoted'
}, $true) | Select-Object -First 1
Assert-Rehearsal ($null -ne $baselineFunction -and $null -ne $quoteFunction) 'The source AST did not contain both required helper functions.'

Invoke-Expression $quoteFunction.Extent.Text
Invoke-Expression $baselineFunction.Extent.Text

$yesGuard = $sourceAst.FindAll({
    param($node)
    $node -is [System.Management.Automation.Language.IfStatementAst] -and
    $node.Extent.Text -match '^if\s*\(\s*-not\s+\$Yes\s*\)'
}, $true) | Select-Object -First 1
$baselineCall = $sourceAst.FindAll({
    param($node)
    $node -is [System.Management.Automation.Language.CommandAst] -and
    $node.GetCommandName() -eq 'Assert-HistoricalLmsMigrationBaseline'
}, $true) | Select-Object -First 1
$releaseGateCall = $sourceAst.FindAll({
    param($node)
    $node -is [System.Management.Automation.Language.CommandAst] -and
    $node.GetCommandName() -eq 'Assert-IarfProductionReleaseGate'
}, $true) | Where-Object { $_.Extent.StartOffset -gt $baselineCall.Extent.StartOffset } | Select-Object -First 1
$backupCall = $sourceAst.FindAll({
    param($node)
    $node -is [System.Management.Automation.Language.CommandAst] -and
    $node.GetCommandName() -eq 'Assert-VerifiedBackup'
}, $true) | Select-Object -First 1
$maintenanceCall = $sourceAst.FindAll({
    param($node)
    $node -is [System.Management.Automation.Language.CommandAst] -and
    $node.GetCommandName() -eq 'Ensure-MaintenanceModeActive'
}, $true) | Select-Object -First 1
$libraryApplyCall = $sourceAst.FindAll({
    param($node)
    $node -is [System.Management.Automation.Language.CommandAst] -and
    $node.GetCommandName() -eq 'Invoke-WordPressCommand' -and
    $node.Extent.Text -match 'free-library localization-migration apply --yes'
}, $true) | Select-Object -First 1

Assert-Rehearsal (
    $null -ne $yesGuard -and
    $null -ne $baselineCall -and
    $null -ne $releaseGateCall -and
    $null -ne $backupCall -and
    $null -ne $maintenanceCall -and
    $null -ne $libraryApplyCall
) 'The actual apply sequence was incomplete in the parsed source.'
Assert-Rehearsal ($yesGuard.Extent.StartOffset -lt $baselineCall.Extent.StartOffset) 'The historical baseline check must follow explicit -Yes confirmation.'
Assert-Rehearsal ($baselineCall.Extent.StartOffset -lt $releaseGateCall.Extent.StartOffset) 'The historical baseline check must precede production nonce consumption.'
Assert-Rehearsal ($baselineCall.Extent.StartOffset -lt $backupCall.Extent.StartOffset) 'The historical baseline check must precede backup verification.'
Assert-Rehearsal ($baselineCall.Extent.StartOffset -lt $maintenanceCall.Extent.StartOffset) 'The historical baseline check must precede maintenance mode.'
Assert-Rehearsal ($baselineCall.Extent.StartOffset -lt $libraryApplyCall.Extent.StartOffset) 'The historical baseline check must precede Library apply.'

$script:siteRoot = 'fixture site root'
$script:HostName = 'fixture.invalid'
$global:mockSshOutput = @()
$global:mockSshExitCode = 0
$global:mockSshWrites = 0
$global:mockSshCalls = [System.Collections.Generic.List[object]]::new()

Remove-Item Alias:ssh -ErrorAction SilentlyContinue
function global:ssh {
    param(
        [Parameter(Position = 0)]
        [string] $RemoteHost,
        [Parameter(Position = 1)]
        [string] $RemoteCommand
    )

    $global:mockSshCalls.Add([pscustomobject]@{
        Host = $RemoteHost
        Command = $RemoteCommand
    })
    if ($RemoteCommand -match '(?i)\b(apply|activate|deactivate|backup|option update|option delete)\b') {
        $global:mockSshWrites++
    }

    $global:LASTEXITCODE = $global:mockSshExitCode
    foreach ($line in $global:mockSshOutput) {
        Write-Output $line
    }
}

function Invoke-RehearsalCase {
    param(
        [Parameter(Mandatory = $true)]
        [string] $JsonOutput,
        [Parameter(Mandatory = $true)]
        [int] $ExitCode,
        [Parameter(Mandatory = $true)]
        [bool] $ShouldRefuse
    )

    $global:mockSshCalls.Clear()
    $global:mockSshWrites = 0
    $global:mockSshOutput = @($JsonOutput)
    $global:mockSshExitCode = $ExitCode
    $global:LASTEXITCODE = 0
    $threw = $false
    $failureMessage = ''
    try {
        Assert-HistoricalLmsMigrationBaseline
    } catch {
        $threw = $true
        $failureMessage = $_.ToString()
    }

    Assert-Rehearsal ($threw -eq $ShouldRefuse) ("The baseline helper returned the wrong allow/refuse result: expectedRefusal=$ShouldRefuse actualThrow=$threw sshCalls=$($global:mockSshCalls.Count) lastExit=$global:LASTEXITCODE input=$JsonOutput detail=$failureMessage")
    Assert-Rehearsal ($global:mockSshCalls.Count -eq 1) 'The helper did not make exactly one mocked SSH read.'
    Assert-Rehearsal ($global:mockSshCalls[0].Host -eq 'fixture.invalid') 'The helper used an unexpected host.'
    Assert-Rehearsal ($global:mockSshCalls[0].Command -match 'option get iarf_lms_db_version --format=json') 'The helper did not request the LMS version as JSON.'
    Assert-Rehearsal ($global:mockSshWrites -eq 0) 'A baseline check reached a mocked write command.'
}

$expectedQuote = "'a'\''b'"
Assert-Rehearsal ((Get-ShQuoted "a'b") -ceq $expectedQuote) 'The extracted shell-quoting helper changed its apostrophe encoding.'

$historicalJson = @(
    '"1.13.9"',
    '"1.10.0"'
)
foreach ($json in $historicalJson) {
    Invoke-RehearsalCase -JsonOutput $json -ExitCode 0 -ShouldRefuse $false
}

$refusalJson = @(
    '"1.14.0"',
    '"1.14.1"',
    '"1.15.0"',
    '"1.999.0"',
    'false',
    'null',
    '11400',
    '["1.13.9"]',
    '"1.14.0.0"',
    '"01.14.0"',
    '"1.' + ('9' * 30) + '.0"',
    'not-json'
)
foreach ($json in $refusalJson) {
    Invoke-RehearsalCase -JsonOutput $json -ExitCode 0 -ShouldRefuse $true
}

Invoke-RehearsalCase -JsonOutput '"1.13.9"' -ExitCode 23 -ShouldRefuse $true

Write-Output 'Localization migration current-baseline wrapper rehearsal passed.'
