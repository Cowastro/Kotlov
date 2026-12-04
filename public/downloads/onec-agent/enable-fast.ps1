# Upgrade the existing KOTLOV scheduled agent without entering or changing credentials.
param([string]$AgentRoot)
$ErrorActionPreference = 'Stop'
$service = New-Object -ComObject Schedule.Service
$service.Connect()
$folder = $service.GetFolder('\')
$task = $folder.GetTask('KOTLOV 1C agent')
if (-not $AgentRoot) {
    $currentAction = $task.Definition.Actions.Item(1)
    if ($currentAction.Arguments -match '"([^\"]+\\agent\.ps1)"') {
        $AgentRoot = Split-Path -Parent $matches[1]
    } else {
        $AgentRoot = Split-Path -Parent ($currentAction.Path.Trim('"'))
    }
}
$script = Join-Path $AgentRoot 'agent.ps1'
$config = Join-Path $AgentRoot 'agent.config'
$curl = Join-Path $AgentRoot 'curl\bin\curl.exe'
if (-not (Test-Path $script) -or -not (Test-Path $config) -or -not (Test-Path $curl)) {
    throw 'Agent folder not found. Run again with -AgentRoot C:\path\to\agent'
}
if ($task.Definition.Actions.Item(1).Arguments -match '-Listen' -and [IO.File]::ReadAllText($script).Contains("`$AgentVersion = '20'")) {
    Write-Host 'Fast agent version 20 is already enabled.'
    exit 0
}
$candidate = Join-Path $AgentRoot 'agent.fast.pending.ps1'
& $curl --fail --silent --show-error --location --max-time 60 --output $candidate 'https://kotlov.by/downloads/onec-agent/agent.ps1'
if ($LASTEXITCODE -ne 0) { throw 'Agent download failed; existing task was not changed' }
$text = [IO.File]::ReadAllText($candidate)
$parseErrors = $null
[void][System.Management.Automation.PSParser]::Tokenize($text, [ref]$parseErrors)
if ($parseErrors.Count -gt 0 -or -not $text.Contains("`$AgentVersion = '20'") -or -not $text.Contains('[switch]$Listen')) {
    throw 'Downloaded agent failed validation; existing task was not changed'
}
$backup = Join-Path $AgentRoot ('backup-fast-' + (Get-Date -Format 'yyyyMMdd-HHmmss'))
[void](New-Item -ItemType Directory -Path $backup)
[IO.File]::WriteAllText((Join-Path $backup 'task.xml'), $task.Xml, [Text.Encoding]::Unicode)
Copy-Item -LiteralPath $script -Destination (Join-Path $backup 'agent.ps1')
$wasEnabled = $task.Enabled
$replaced = $false
$task.Enabled = $false
try {
    # Let any current 1C write finish before replacing the process.
    $deadline = (Get-Date).AddSeconds(120)
    while ($folder.GetTask('KOTLOV 1C agent').State -eq 4) {
        if ((Get-Date) -gt $deadline) { throw 'Agent is busy; wait for its current task and run this command again' }
        Start-Sleep -Seconds 1
    }
    Copy-Item -LiteralPath $candidate -Destination $script -Force
    $replaced = $true
    $definition = $task.Definition
    $definition.Actions.Clear()
    $action = $definition.Actions.Create(0)
    $action.Path = Join-Path $env:windir 'System32\WindowsPowerShell\v1.0\powershell.exe'
    $action.Arguments = '-NoProfile -NonInteractive -ExecutionPolicy Bypass -File "' + $script + '" -Listen'
    $action.WorkingDirectory = $AgentRoot
    $definition.Triggers.Clear()
    $trigger = $definition.Triggers.Create(1)
    $trigger.StartBoundary = (Get-Date).AddMinutes(1).ToString('yyyy-MM-ddTHH:mm:ss')
    $trigger.Repetition.Interval = 'PT1M'
    $trigger.Enabled = $true
    $boot = $definition.Triggers.Create(8)
    $boot.Delay = 'PT30S'
    $definition.Settings.Enabled = $true
    $definition.Settings.ExecutionTimeLimit = 'PT0S'
    $definition.Settings.MultipleInstances = 2
    $definition.Settings.RestartInterval = 'PT1M'
    $definition.Settings.RestartCount = 3
    $updated = $folder.RegisterTaskDefinition('KOTLOV 1C agent', $definition, 6, 'SYSTEM', $null, 5)
    [void]$updated.Run($null)
    Write-Host ('Fast agent enabled. Waiting for queue notifications. Backup: ' + $backup)
} catch {
    if ($replaced) {
        Copy-Item -LiteralPath (Join-Path $backup 'agent.ps1') -Destination $script -Force
        [void]$folder.RegisterTask('KOTLOV 1C agent', [IO.File]::ReadAllText((Join-Path $backup 'task.xml')), 6, 'SYSTEM', $null, 5)
    }
    $folder.GetTask('KOTLOV 1C agent').Enabled = $wasEnabled
    throw
}
