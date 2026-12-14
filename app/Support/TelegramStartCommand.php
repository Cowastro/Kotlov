<?php

namespace App\Support;

final class TelegramStartCommand
{
    public static function matches(string $text): bool
    {
        return preg_match('~^/start(?:@[A-Za-z0-9_]+)?(?:[ \t]+[A-Za-z0-9_-]{1,64})?$~D', trim($text)) === 1;
    }
}
