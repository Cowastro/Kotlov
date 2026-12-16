$ErrorActionPreference='Stop'
$root=Split-Path -Parent (Split-Path -Parent $PSScriptRoot)
$source=Join-Path $root 'public/downloads/onec-agent/upgrade.ps1'
$tokens=$null;$errors=$null;$ast=[Management.Automation.Language.Parser]::ParseFile($source,[ref]$tokens,[ref]$errors)
if($errors.Count){throw ($errors|Out-String)}
foreach($fn in $ast.FindAll({param($n) $n -is [Management.Automation.Language.FunctionDefinitionAst]},$false)){Invoke-Expression $fn.Extent.Text}
$script:checks=0
function Check($yes,[string]$name){if(-not $yes){throw ('FAIL: '+$name)};$script:checks++}
$testRoot=Join-Path $root 'storage/upgrade-fixture';[void](New-Item -ItemType Directory -Force $testRoot)
$agentCode="# fixture agent`nparam([switch]`$Listen)`n`$AgentVersion = '21'`n"
$fixture=Join-Path $testRoot 'fixture-code.ps1';[IO.File]::WriteAllText($fixture,$agentCode)
$hash=Upgrade-Hash $fixture
# CLR 2/3 exposes Clear(), but not the public Dispose() method added in .NET 4.
Add-Type -TypeDefinition @"
public sealed class LegacyHashApi {
 private System.Security.Cryptography.SHA256 inner = System.Security.Cryptography.SHA256.Create();
 public bool Cleared;
 public bool FailCompute;
 public byte[] ComputeHash(byte[] bytes) { if(FailCompute) throw new System.InvalidOperationException("fixture hash failure"); return inner.ComputeHash(bytes); }
 public void Clear() { Cleared=true; inner.Clear(); }
}
"@
$script:legacyEngine=New-Object LegacyHashApi
function Upgrade-HashEngine { return $script:legacyEngine }
Check ($null -eq $script:legacyEngine.GetType().GetMethod('Dispose')) 'legacy API does not expose Dispose'
$legacyHash=Upgrade-Hash $fixture
Check ($legacyHash -eq $hash) 'legacy Clear API produces the same SHA256'
Check $script:legacyEngine.Cleared 'legacy API released on success'
$script:legacyEngine=New-Object LegacyHashApi;$script:legacyEngine.FailCompute=$true
try{[void](Upgrade-Hash $fixture);throw 'expected hash failure'}catch{Check ($_.Exception.Message -like '*fixture hash failure*') 'original hash failure preserved'}
Check $script:legacyEngine.Cleared 'legacy API released on hash failure'
function Upgrade-HashEngine { return [Security.Cryptography.SHA256]::Create() }
# Exercise real HTTP framing/config/cleanup; only the external curl process is replaced.
$transportCtx=@{root=$testRoot;key='fixture-key-not-a-secret';nonce=[Guid]::NewGuid().ToString()}
$script:exchangeReply=@{exit_code=0;lines=@(('draining|'+$transportCtx.nonce+'|0|180'),'','200')}
$script:exchangeCalls=0;$script:lastConfig=''
function Upgrade-Exchange($ctx,[string]$config) {
 $script:exchangeCalls++;$script:lastConfig=$config;$content=[IO.File]::ReadAllText($config)
 Check (-not $content.Contains('output =')) 'reply never depends on TEMP output file'
 Check $content.Contains('data = ""') 'empty POST has explicit body framing'
 Check $content.Contains('Authorization: Bearer fixture-key-not-a-secret') 'existing key stays in temporary config'
 Check ($content -notmatch 'verbose|trace') 'credentials never sent to diagnostic stdout'
 return $script:exchangeReply
}
$r=Upgrade-Http $transportCtx 'drain';Check ($r.sending -eq 0 -and $r.state -eq 'draining') 'stdout response parsed'
Check (-not (Test-Path -LiteralPath $script:lastConfig)) 'credential config removed on success'
$script:exchangeReply=@{exit_code=0;lines=@(('resumed|'+$transportCtx.nonce+'|0|180'),'200')}
$r=Upgrade-Http $transportCtx 'resume';Check ($r.state -eq 'resumed') 'resume response parsed'
foreach($case in @('foreign_nonce','wrong_state','http_error','missing_status','curl_error')) {
 switch($case) {
  'foreign_nonce' {$script:exchangeReply=@{exit_code=0;lines=@('draining|other|0|180','200')}}
  'wrong_state' {$script:exchangeReply=@{exit_code=0;lines=@(('resumed|'+$transportCtx.nonce+'|0|180'),'200')}}
  'http_error' {$script:exchangeReply=@{exit_code=0;lines=@('server failure details not to display','409')}}
  'missing_status' {$script:exchangeReply=@{exit_code=0;lines=@('incomplete')}}
  'curl_error' {$script:exchangeReply=@{exit_code=23;lines=@('incomplete','200')}}
 }
 $failed=$false;try{[void](Upgrade-Http $transportCtx 'drain')}catch{$failed=$true;Check (-not $_.Exception.Message.Contains('server failure details')) 'error body not disclosed'}
 Check $failed ('transport rejects '+$case)
 Check (-not (Test-Path -LiteralPath $script:lastConfig)) 'credential config removed after error'
}
# Verify actual connection-check retry without starting any process or touching 1C.
$script:checkCalls=0;$script:checkDelays=0;$script:checkSequence=@()
function Upgrade-CheckOnce($ctx,[string]$target,[string]$log) {
 $script:checkCalls++
 if($script:checkSequence.Count -gt 1){$v=$script:checkSequence[0];$script:checkSequence=$script:checkSequence[1..($script:checkSequence.Count-1)];return $v}
 return $script:checkSequence[0]
}
function Upgrade-CheckRetryDelay {$script:checkDelays++}
$busyCheck=@{exit_code=0;text='Сайт: ошибка 503; 1С: виды цен прочитаны'}
$goodCheck=@{exit_code=0;text='Сайт: ключ агента принят; 1С: виды цен прочитаны'}
$script:checkSequence=@($busyCheck,$goodCheck)
Upgrade-Check $transportCtx $fixture
Check ($script:checkCalls -eq 2 -and $script:checkDelays -eq 1) 'read-only check waits for previous long poll'
foreach($case in @('busy_forever','unauthorized','onec_error','process_error')) {
 $script:checkCalls=0;$script:checkDelays=0
 switch($case) {
  'busy_forever' {$script:checkSequence=@($busyCheck)}
  'unauthorized' {$script:checkSequence=@(@{exit_code=0;text='Сайт: ошибка 401; 1С: виды цен прочитаны'})}
  'onec_error' {$script:checkSequence=@(@{exit_code=0;text='Сайт: ошибка 503; 1С: ошибка 401'})}
  'process_error' {$script:checkSequence=@(@{exit_code=1;text='Сайт: ошибка 503'})}
 }
 $failed=$false;try{Upgrade-Check $transportCtx $fixture}catch{$failed=$true}
 Check $failed ('failed check rejected: '+$case)
 if($case -eq 'busy_forever'){Check ($script:checkCalls -eq 6 -and $script:checkDelays -eq 5) 'site503 retry is bounded'}else{Check ($script:checkCalls -eq 1 -and $script:checkDelays -eq 0) 'other failures never retried'}
}
function Reset-Fixture {
 $script:caseRoot=Join-Path $testRoot ([Guid]::NewGuid().ToString());[void](New-Item -ItemType Directory $script:caseRoot)
 [IO.File]::WriteAllText((Join-Path $script:caseRoot 'agent.ps1'),'OLD CODE')
 [IO.File]::WriteAllText((Join-Path $script:caseRoot 'agent.config'),'unchanged encrypted fixture config')
 $script:task=New-Object PSObject -Property @{Enabled=$true};$script:events=New-Object Collections.Generic.List[string]
 $script:failCheck=$false;$script:busy=$false;$script:failStatus=$false;$script:drained=$false;$script:failStop=$false
}
function Upgrade-Context{return @{root=$script:caseRoot;task=$script:task;enabled=$true;xml='<Task><Settings><Enabled>true</Enabled></Settings></Task>';nonce='fixture-nonce'}}
function Upgrade-Download($ctx,[string]$candidate){Copy-Item -LiteralPath $fixture -Destination $candidate}
function Upgrade-Http($ctx,[string]$action){$script:events.Add($action);if($action -eq 'drain'){$script:drained=$true};if($action -eq 'resume'){$script:drained=$false};if($action -eq 'status' -and $script:failStatus){throw 'expired drain'};return @{state='draining';sending=([int]($action -eq 'drain' -and $script:busy))}}
function Upgrade-Stop($ctx){Check $script:drained 'stop requires owned drain';$script:events.Add('stop');if($script:failStop){throw 'running task did not stop'}}
function Upgrade-Start($ctx){$script:events.Add('start')}
function Upgrade-Check($ctx,[string]$target){$script:events.Add('check');if($script:failCheck){throw 'connection failed'}}
function Upgrade-Mutex {$m=New-Object PSObject;$m|Add-Member ScriptMethod WaitOne {param($a,$b)return $true};$m|Add-Member ScriptMethod ReleaseMutex {};$m|Add-Member ScriptMethod Close {};return $m}
function Start-Sleep {}
Reset-Fixture
Invoke-VerifiedAgentUpgrade $hash '21' | Out-Null
Check ((Upgrade-Hash (Join-Path $script:caseRoot 'agent.ps1')) -eq $hash) 'pinned code installed'
Check ([IO.File]::ReadAllText((Join-Path $script:caseRoot 'agent.config')) -eq 'unchanged encrypted fixture config') 'settings untouched'
Check $script:task.Enabled 'existing enabled state restored'
Check (($script:events -join ',') -eq 'drain,stop,status,check,resume,start') 'drain before stop, checked code before restart'
$bk=Get-ChildItem -LiteralPath $script:caseRoot -Directory
Check ([IO.File]::ReadAllText((Join-Path $bk.FullName 'agent.ps1')) -eq 'OLD CODE') 'old code backed up'
Check ([IO.File]::ReadAllText((Join-Path $bk.FullName 'task.xml')).Contains('<Enabled>true</Enabled>')) 'original enabled task backed up'
Reset-Fixture
try{Invoke-VerifiedAgentUpgrade ('0'*64) '21';throw 'expected hash error'}catch{Check ($_.Exception.Message -like '*hash*') 'tampered hash rejected'}
Check ($script:events.Count -eq 0) 'tamper does not drain or stop existing task'
Check ([IO.File]::ReadAllText((Join-Path $script:caseRoot 'agent.ps1')) -eq 'OLD CODE') 'tamper leaves old code'
Reset-Fixture;$script:failCheck=$true
try{Invoke-VerifiedAgentUpgrade $hash '21';throw 'expected check failure'}catch{Check ($_.Exception.Message -like '*connection failed*') 'connection failure reported'}
Check ([IO.File]::ReadAllText((Join-Path $script:caseRoot 'agent.ps1')) -eq 'OLD CODE') 'failed check rolls back code'
Check (($script:events -join ',') -eq 'drain,stop,status,check,start,resume') 'old process restored after failure'
Reset-Fixture;$script:busy=$true;$script:failStatus=$true
try{Invoke-VerifiedAgentUpgrade $hash '21';throw 'expected busy failure'}catch{Check ($_.Exception.Message -like '*expired*') 'expired drain rejected'}
Check (-not $script:events.Contains('stop')) 'inflight task never stopped'
Check ([IO.File]::ReadAllText((Join-Path $script:caseRoot 'agent.ps1')) -eq 'OLD CODE') 'busy process code intact'
Check (-not $script:drained) 'failed operation releases owned drain'
Reset-Fixture
try{Invoke-VerifiedAgentUpgrade $hash '22';throw 'expected version failure'}catch{Check ($_.Exception.Message -like '*validation failed*') 'unexpected version rejected'}
Check ($script:events.Count -eq 0) 'version mismatch does not stop agent'
Write-Output ('PASS: '+$script:checks+' isolated upgrade checks; no COM, network or production 1C')
