param(
    [Parameter(Mandatory=$true)][string]$PlanPath,
    [Parameter(Mandatory=$true)][string]$ReceiptPath,
    [string]$FixturePath,
    [switch]$SendOnce
)
$ErrorActionPreference = 'Stop'
if (Test-Path -LiteralPath $ReceiptPath) { throw 'Receipt already exists; no resend.' }
$planBytes = [IO.File]::ReadAllBytes((Resolve-Path -LiteralPath $PlanPath))
$planBase64 = [Convert]::ToBase64String($planBytes)
$fixtureJson = if ($FixturePath) { Get-Content -LiteralPath $FixturePath -Raw } else { 'null' }
$fixtureBase64 = [Convert]::ToBase64String([Text.Encoding]::UTF8.GetBytes($fixtureJson))
$mode = if ($SendOnce) { 'send-once' } else { 'dry-run' }
$helper = Get-Content -LiteralPath (Join-Path $PSScriptRoot 'OneTelegramSignal.php') -Raw
$suffix = @(
    "chdir('/var/www/h209767/data/www/new.kotlov.by');",
    "require 'vendor/autoload.php';",
    '$app = require "bootstrap/app.php";',
    '$app->make(\Illuminate\Contracts\Console\Kernel::class)->bootstrap();',
    ('$plan = json_decode(base64_decode("' + $planBase64 + '"), true, 512, JSON_THROW_ON_ERROR);'),
    ('$fixture = json_decode(base64_decode("' + $fixtureBase64 + '"), true, 512, JSON_THROW_ON_ERROR);'),
    ('$result = \Kotlov\Acceptance\OneTelegramSignal::run($plan, $app->make(\App\Services\TelegramApi::class), (string) config("services.telegram.mail_chat_id"), storage_path("app/private/dot-acceptance"), "' + $mode + '", fixture: $fixture);'),
    'echo json_encode($result, JSON_THROW_ON_ERROR);'
) -join "`n"
$payload = $helper + "`n" + $suffix
$output = $payload | ssh -i C:/Users/dzian/.ssh/kotlov_github_actions -o BatchMode=yes -o StrictHostKeyChecking=yes h209767@vh154.hoster.by /opt/alt/php83/usr/bin/php
if ($LASTEXITCODE -ne 0) { throw 'SSH acceptance failed; do not retry a send blindly.' }
$receipt = $output -join "`n" | ConvertFrom-Json
$json = $receipt | ConvertTo-Json -Depth 10
$stream = [IO.File]::Open($ReceiptPath, [IO.FileMode]::CreateNew)
try { $bytes = [Text.Encoding]::UTF8.GetBytes($json); $stream.Write($bytes, 0, $bytes.Length) } finally { $stream.Dispose() }
$receipt | Select-Object status,test_id,message_id,url
