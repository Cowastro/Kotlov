# Updates only the existing scheduled agent. Settings, credentials, task definition and completed receipts stay intact.
param([string]$ExpectedSha256 = '43cba527960683f34005a9a51b123e98128b2bd68170980684db51dce3a0300a', [string]$ExpectedVersion = '24')
$ErrorActionPreference = 'Stop'

function Upgrade-HashEngine { return [Security.Cryptography.SHA256]::Create() }
function Upgrade-Hash([string]$path) {
    $hash = Upgrade-HashEngine
    try { $bytes=[IO.File]::ReadAllBytes($path); $digest=$hash.ComputeHash($bytes); $hex=[BitConverter]::ToString($digest); $hex=$hex.Replace('-',''); return $hex.ToLowerInvariant() }
    finally { $hash.Clear() }
}
function Upgrade-Context {
    $service = New-Object -ComObject Schedule.Service; $service.Connect()
    $folder = $service.GetFolder('\'); $task = $folder.GetTask('KOTLOV 1C agent'); $a = $task.Definition.Actions.Item(1)
    if ($task.Definition.Actions.Count -ne 1) { throw 'Unexpected scheduled task actions; nothing changed.' }
    if ($a.Arguments -match '(?i)-File\s+"([^\"]+\\agent\.ps1)"') { $root = Split-Path -Parent $matches[1] }
    elseif ([IO.Path]::GetFileName($a.Path.Trim('"')) -eq 'run.cmd') { $root = Split-Path -Parent $a.Path.Trim('"') }
    else { throw 'Cannot identify the existing agent folder; nothing changed.' }
    $root = [IO.Path]::GetFullPath($root)
    foreach ($rel in @('agent.ps1','agent.config','curl\bin\curl.exe')) { if (-not (Test-Path -LiteralPath (Join-Path $root $rel) -PathType Leaf)) { throw 'Incomplete existing agent folder; nothing changed.' } }
    $cfg = @{}; foreach ($line in [IO.File]::ReadAllLines((Join-Path $root 'agent.config'),[Text.Encoding]::UTF8)) { $pos=$line.IndexOf('='); if($pos -gt 0){$cfg[$line.Substring(0,$pos).Trim()]=$line.Substring($pos+1).Trim()} }
    if ($cfg['site'] -ne 'https://kotlov.by') { throw 'Unexpected site; nothing changed.' }
    $key = [Text.Encoding]::UTF8.GetString([Security.Cryptography.ProtectedData]::Unprotect([Convert]::FromBase64String($cfg['site_key']),$null,[Security.Cryptography.DataProtectionScope]::LocalMachine))
    if($key -notmatch '^k1c_[A-Za-z0-9]{48}$'){throw 'Invalid existing agent key; nothing changed.'}
    if(-not $task.Enabled -and $task.State -eq 4){throw 'Disabled task has a manual process; nothing changed.'}
    return @{ root=$root; folder=$folder; task=$task; key=$key; enabled=$task.Enabled; xml=$task.Xml; nonce=[Guid]::NewGuid().ToString() }
}
function Upgrade-Exchange($ctx,[string]$config) {
    $reply=@(& (Join-Path $ctx.root 'curl\bin\curl.exe') -K $config)
    return @{exit_code=$LASTEXITCODE;lines=$reply}
}
function Upgrade-Http($ctx,[string]$action) {
    $temp=[IO.Path]::GetTempFileName()
    try {
        $url='https://kotlov.by/1c/agent/upgrade?action='+$action+'&nonce='+$ctx.nonce
        # Reply is ASCII protocol on stdout, not a file in a possibly non-ANSI Windows TEMP path.
        $lines=@('silent','show-error','max-time = 30','request = "POST"','data = ""',('url = "'+$url+'"'),('header = "Authorization: Bearer '+$ctx.key+'"'),'write-out = "\n%{http_code}"')
        [IO.File]::WriteAllLines($temp,$lines,(New-Object Text.UTF8Encoding($false)))
        $result=Upgrade-Exchange $ctx $temp
        if($result.exit_code -ne 0){throw ('Upgrade transport failed (curl '+$result.exit_code+'); nothing will be replaced.')}
        $raw=(@($result.lines) -join "`n");$cut=$raw.LastIndexOf("`n")
        if($cut -lt 0){throw 'Missing upgrade HTTP status; nothing will be replaced.'}
        $code=$raw.Substring($cut+1);$code=$code.Trim()
        if($code -ne '200'){throw ('Upgrade drain unavailable (HTTP '+$code+'); nothing will be replaced.')}
        $raw=$raw.Substring(0,$cut);$raw=$raw.Trim();$parts=$raw.Split('|')
        $expectedState='draining';if($action -eq 'resume'){$expectedState='resumed'}
        if($parts.Length -ne 4 -or $parts[0] -ne $expectedState -or $parts[1] -ne $ctx.nonce -or $parts[2] -notmatch '^\d+$' -or $parts[3] -ne '180'){throw 'Invalid drain response; stop without replacing the agent.'}
        return @{state=$parts[0];sending=[int]$parts[2]}
    } finally {Remove-Item -LiteralPath $temp -Force -ErrorAction SilentlyContinue}
}
function Upgrade-Download($ctx,[string]$candidate) {
    & (Join-Path $ctx.root 'curl\bin\curl.exe') --fail --silent --show-error --location --max-time 60 --output $candidate 'https://kotlov.by/downloads/onec-agent/agent.ps1'
    if($LASTEXITCODE -ne 0){throw 'Download failed; existing agent was not changed.'}
}
function Upgrade-Stop($ctx) {
    $current=$ctx.folder.GetTask('KOTLOV 1C agent')
    if($current.State -eq 4){$ctx.task.Stop(0)}
    $deadline=(Get-Date).AddSeconds(20)
    $current=$ctx.folder.GetTask('KOTLOV 1C agent')
    while($current.State -eq 4){if((Get-Date) -gt $deadline){throw 'Existing process did not stop; nothing replaced.'};Start-Sleep -Milliseconds 250;$current=$ctx.folder.GetTask('KOTLOV 1C agent')}
}
function Upgrade-Mutex { return (New-Object Threading.Mutex($false,'Global\KOTLOV1CAgent')) }
function Upgrade-Start($ctx) {if($ctx.enabled){$current=$ctx.folder.GetTask('KOTLOV 1C agent');[void]$current.Run($null)}}
function Upgrade-Replace([string]$candidate,[string]$target,[string]$backup) {[IO.File]::Replace($candidate,$target,$backup)}
function Upgrade-CheckOnce($ctx,[string]$target,[string]$log) {
    & (Join-Path $PSHOME 'powershell.exe') -NoProfile -NonInteractive -ExecutionPolicy Bypass -File $target -Check > $log 2>&1
    return @{exit_code=$LASTEXITCODE;text=[IO.File]::ReadAllText($log)}
}
function Upgrade-CheckRetryDelay { Start-Sleep -Seconds 5 }
function Upgrade-Check($ctx,[string]$target) {
    # The killed listener's server-side long poll can retain its admission slot for up to 20 seconds.
    # Only repeat the read-only check on that explicit site503; never repeat a write/claim task.
    for($attempt=0;$attempt -lt 6;$attempt++) {
        $log=Join-Path $ctx.root ('upgrade-check-'+$ctx.nonce+'-'+$attempt+'.log')
        $result=Upgrade-CheckOnce $ctx $target $log;$text=[string]$result.text
        if($result.exit_code -eq 0 -and $text -notmatch 'ошибка|error' -and $text -match 'ключ агента принят' -and $text -match 'виды цен прочитаны'){return}
        if($result.exit_code -eq 0 -and $text -match 'Сайт: ошибка 503' -and $text -notmatch '1С: ошибка' -and $attempt -lt 5){
            Write-Host 'Waiting for previous listener request to finish; retrying read-only connection check.'
            Upgrade-CheckRetryDelay
            continue
        }
        throw 'New agent connections were not confirmed; restoring previous code.'
    }
}
function Invoke-VerifiedAgentUpgrade([string]$sha,[string]$version) {
    if($sha -notmatch '^[a-fA-F0-9]{64}$' -or $version -notmatch '^\d+$'){throw 'A pinned code hash/version is required; nothing changed.'}
    $ctx=Upgrade-Context; $target=Join-Path $ctx.root 'agent.ps1';$candidate=Join-Path $ctx.root ('agent.upgrade-'+$ctx.nonce+'.pending.ps1');$backup=Join-Path $ctx.root ('backup-upgrade-'+$ctx.nonce)
    $configHash=Upgrade-Hash (Join-Path $ctx.root 'agent.config');$owned=$false;$stopped=$false;$replaced=$false;$starting=$false;$mutex=$null;$ownsMutex=$false
    try {
        Upgrade-Download $ctx $candidate
        if((Upgrade-Hash $candidate) -ne $sha.ToLowerInvariant()){throw 'Downloaded code hash does not match; nothing changed.'}
        $text=[IO.File]::ReadAllText($candidate);$errors=$null
        [void][Management.Automation.PSParser]::Tokenize($text,[ref]$errors)
        if($errors.Count -gt 0 -or -not $text.Contains(("`$AgentVersion = '"+$version+"'")) -or -not $text.Contains('[switch]$Listen')){throw 'Code/version validation failed; nothing changed.'}
        $s=Upgrade-Http $ctx 'drain';$owned=$true;$deadline=(Get-Date).AddSeconds(120)
        while($s.sending -ne 0){if((Get-Date) -gt $deadline){throw 'Agent is still completing a task; no process was stopped.'};Start-Sleep -Seconds 2;$s=Upgrade-Http $ctx 'status'}
        $ctx.task.Enabled=$false
        Upgrade-Stop $ctx;$stopped=$true
        $mutex=Upgrade-Mutex
        try{$ownsMutex=$mutex.WaitOne(10000,$false)}catch [Threading.AbandonedMutexException]{$ownsMutex=$true}
        if(-not $ownsMutex){throw 'Another agent process is active; nothing replaced.'}
        $s=Upgrade-Http $ctx 'status';if($s.sending -ne 0){throw 'A task is still active; nothing replaced.'}
        [void](New-Item -ItemType Directory -Path $backup)
        [IO.File]::WriteAllText((Join-Path $backup 'task.xml'),$ctx.xml,[Text.Encoding]::Unicode)
        Upgrade-Replace $candidate $target (Join-Path $backup 'agent.ps1');$replaced=$true
        if((Upgrade-Hash $target) -ne $sha.ToLowerInvariant()){throw 'Installed hash mismatch.'}
        Upgrade-Check $ctx $target
        if((Upgrade-Hash (Join-Path $ctx.root 'agent.config')) -ne $configHash){throw 'Configuration changed during upgrade.'}
        [void](Upgrade-Http $ctx 'resume');$owned=$false
        $ctx.task.Enabled=$ctx.enabled
        $mutex.ReleaseMutex();$ownsMutex=$false
        $starting=$true;Upgrade-Start $ctx
        Write-Output ('Agent '+$version+' installed; existing task/settings preserved. Backup: '+$backup)
    } catch {
        if($replaced -and -not $starting){Copy-Item -LiteralPath (Join-Path $backup 'agent.ps1') -Destination $target -Force}
        if($ownsMutex){$mutex.ReleaseMutex();$ownsMutex=$false}
        $ctx.task.Enabled=$ctx.enabled
        if($stopped -and -not $starting){Upgrade-Start $ctx}
        throw
    } finally {
        if($ownsMutex){$mutex.ReleaseMutex()};if($mutex){$mutex.Close()}
        if($owned){try{[void](Upgrade-Http $ctx 'resume')}catch{Write-Warning 'Drain release not confirmed; it expires automatically after 180 seconds.'}}
        if(Test-Path -LiteralPath $candidate){Remove-Item -LiteralPath $candidate -Force}
    }
}
Add-Type -AssemblyName System.Security
Invoke-VerifiedAgentUpgrade $ExpectedSha256 $ExpectedVersion
