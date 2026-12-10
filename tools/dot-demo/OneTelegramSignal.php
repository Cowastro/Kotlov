<?php

namespace Kotlov\Acceptance;

/** Manual acceptance only. Never registered as a route, command, queue or scheduler. */
final class OneTelegramSignal
{
    public const SOURCE_ID = 8923779519;

    public const TEST_URL = 'http://127.0.0.1:8796/admin/crm-mail-threads/1?dot_task=1';

    public static function text(array $plan, int $now): string
    {
        if (array_diff(array_keys($plan), ['test_id', 'chat_id', 'issued_at', 'expires_at', 'url'])
            || ! preg_match('/^[a-f0-9]{32}$/D', $plan['test_id'] ?? '')
            || ! is_int($plan['chat_id'] ?? null) || $plan['chat_id'] >= 0
            || ! is_int($plan['issued_at'] ?? null) || ! is_int($plan['expires_at'] ?? null)
            || $plan['issued_at'] > $now || $now > $plan['expires_at']
            || $plan['expires_at'] <= $plan['issued_at'] || $plan['expires_at'] - $plan['issued_at'] > 900
            || ($plan['url'] ?? null) !== self::TEST_URL) {
            throw new \RuntimeException('Invalid or expired isolated acceptance plan.');
        }

        return 'KOTLOV_DOT_TEST_V1 verify_saved_result DOT-1 TEST-'.$plan['test_id']."\n".self::TEST_URL;
    }

    public static function run(array $plan, object $api, string $configuredChat, string $receiptDirectory, string $mode = 'dry-run', ?int $now = null): array
    {
        $now ??= time();
        $text = self::text($plan, $now);
        if (! in_array($mode, ['dry-run', 'send-once'], true) || $configuredChat !== (string) $plan['chat_id']) {
            throw new \RuntimeException('Mode or existing group does not match the acceptance plan.');
        }
        $me = $api->getMe();
        if (($me['ok'] ?? false) !== true || ($me['result']['id'] ?? null) !== self::SOURCE_ID
            || strtolower($me['result']['username'] ?? '') !== 'kotlov_notbot') {
            throw new \RuntimeException('Existing sender identity was not verified.');
        }
        $receipt = ['test_id' => $plan['test_id'], 'source_bot_id' => self::SOURCE_ID, 'chat_id' => $plan['chat_id'],
            'text_sha256' => hash('sha256', $text), 'url' => self::TEST_URL, 'issued_at' => $plan['issued_at'], 'expires_at' => $plan['expires_at']];
        if ($mode === 'dry-run') {
            return $receipt + ['status' => 'dry_run_only', 'text' => $text];
        }
        if (! is_dir($receiptDirectory) && ! mkdir($receiptDirectory, 0700, true) && ! is_dir($receiptDirectory)) {
            throw new \RuntimeException('Private acceptance receipt directory unavailable.');
        }
        $file = @fopen($receiptDirectory.'/'.$plan['test_id'].'.json', 'x');
        if ($file === false) {
            throw new \RuntimeException('This test ID was already claimed; automatic resend is forbidden.');
        }
        chmod($receiptDirectory.'/'.$plan['test_id'].'.json', 0600);
        $write = static function (array $value) use ($file): void {
            rewind($file);
            ftruncate($file, 0);
            fwrite($file, json_encode($value, JSON_THROW_ON_ERROR));
            fflush($file);
        };
        $write($receipt + ['status' => 'sending', 'attempted_at' => $now]);
        try {
            $reply = $api->sendMessage($configuredChat, $text, ['parse_mode' => 'HTML', 'disable_web_page_preview' => true]);
            $message = $reply['result'] ?? [];
            $valid = ($reply['ok'] ?? false) === true && ($message['from']['id'] ?? null) === self::SOURCE_ID
                && ($message['from']['is_bot'] ?? false) === true && ($message['chat']['id'] ?? null) === $plan['chat_id']
                && is_int($message['message_id'] ?? null) && $message['message_id'] > 0 && ($message['text'] ?? null) === $text
                && is_int($message['date'] ?? null) && $message['date'] >= $plan['issued_at'] && $message['date'] <= $plan['expires_at'];
            $receipt += ['status' => $valid ? 'accepted_verified' : (isset($reply['error_code']) ? 'rejected' : 'delivery_unknown'),
                'message_id' => $valid ? $message['message_id'] : null, 'telegram_date' => $valid ? $message['date'] : null];
        } catch (\Throwable) {
            $receipt += ['status' => 'delivery_unknown', 'message_id' => null, 'telegram_date' => null];
        }
        $write($receipt);
        fclose($file);

        return $receipt;
    }
}
