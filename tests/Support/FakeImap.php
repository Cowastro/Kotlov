<?php

/*
 * In-memory stand-in for the imap extension, loaded only by tests. The stub functions live in the
 * synchronizer's namespace: PHP resolves its unqualified imap_* calls there before the global ones,
 * so the tests never reach a real server whether or not the extension is installed. Without the
 * extension the global constants and imap_open (for the function_exists() guard) are also defined.
 */

namespace Tests\Support {
    final class FakeImap
    {
        /** @var array<int, array{header: object, raw: string, body: string, attachments?: list<array{0: string, 1: string}>}> */
        public static array $messages = [];

        /** Connections opened through the stub, so tests can prove the fake was used. */
        public static int $opened = 0;

        public static function reset(): void
        {
            self::$messages = [];
            self::$opened = 0;
        }

        /** @param list<array{0: string, 1: string}> $attachments [file name, bytes]: a multipart letter with the text as part 1. */
        public static function add(int $uid, string $from, string $subject, string $body, \DateTimeInterface $at, ?string $inReplyTo = null, string $extraHeaders = '', array $attachments = []): void
        {
            [$mailbox, $host] = explode('@', $from);
            $messageId = 'fake-'.$uid.'@example.com';
            $header = (object) [
                'from' => [(object) ['mailbox' => $mailbox, 'host' => $host]],
                'to' => [(object) ['mailbox' => 'auto-test', 'host' => 'kotlov.by']],
                'subject' => $subject,
                'message_id' => '<'.$messageId.'>',
                'in_reply_to' => $inReplyTo ? '<'.$inReplyTo.'>' : null,
                'references' => $inReplyTo ? '<'.$inReplyTo.'>' : null,
                'date' => $at->format(DATE_RFC2822),
                'udate' => $at->getTimestamp(),
                'Size' => strlen($body),
            ];
            $raw = "From: {$from}\r\nTo: auto-test@kotlov.by\r\nSubject: {$subject}\r\nMessage-ID: <{$messageId}>\r\n"
                .($inReplyTo ? "In-Reply-To: <{$inReplyTo}>\r\n" : '').$extraHeaders."\r\n";
            self::$messages[$uid] = ['header' => $header, 'raw' => $raw, 'body' => $body, 'attachments' => $attachments];
        }
    }
}

namespace App\Services\CrmMail {
    use Tests\Support\FakeImap;

    function imap_open($path, $user, $password, $flags = 0, $retries = 0)
    {
        FakeImap::$opened++;

        return new \stdClass;
    }

    function imap_last_error()
    {
        return false;
    }

    function imap_close($imap, $flags = 0)
    {
        return true;
    }

    function imap_search($imap, $criteria, $flags = 0, $charset = '')
    {
        return array_keys(FakeImap::$messages);
    }

    function imap_msgno($imap, $uid)
    {
        return (int) $uid;
    }

    function imap_headerinfo($imap, $number)
    {
        return FakeImap::$messages[$number]['header'] ?? false;
    }

    function imap_fetchheader($imap, $number, $flags = 0)
    {
        return FakeImap::$messages[$number]['raw'] ?? '';
    }

    function imap_fetchstructure($imap, $number, $flags = 0)
    {
        $text = (object) ['type' => 0, 'encoding' => 0, 'subtype' => 'PLAIN',
            'parameters' => [(object) ['attribute' => 'charset', 'value' => 'utf-8']]];
        $files = FakeImap::$messages[$number]['attachments'] ?? [];
        if ($files === []) {
            return $text;
        }
        $parts = [$text];
        foreach ($files as [$name]) {
            $parts[] = (object) ['type' => 3, 'encoding' => 3, 'subtype' => 'VND.MS-EXCEL', 'disposition' => 'attachment',
                'dparameters' => [(object) ['attribute' => 'filename', 'value' => '=?UTF-8?B?'.base64_encode($name).'?=']]];
        }

        return (object) ['type' => 1, 'subtype' => 'MIXED', 'parts' => $parts];
    }

    function imap_body($imap, $number, $flags = 0)
    {
        return FakeImap::$messages[$number]['body'] ?? '';
    }

    function imap_fetchbody($imap, $number, $section, $flags = 0)
    {
        $file = FakeImap::$messages[$number]['attachments'][(int) $section - 2] ?? null;

        return $file ? chunk_split(base64_encode($file[1])) : (FakeImap::$messages[$number]['body'] ?? '');
    }
}

namespace {
    if (! extension_loaded('imap') && ! function_exists('imap_open')) {
        foreach (['OP_READONLY' => 2, 'SE_UID' => 1, 'FT_PEEK' => 2, 'FT_UID' => 1, 'ENC7BIT' => 0, 'ENC8BIT' => 1, 'ENCBINARY' => 2,
            'ENCBASE64' => 3, 'ENCQUOTEDPRINTABLE' => 4, 'ENCOTHER' => 5, 'TYPETEXT' => 0, 'TYPEMULTIPART' => 1] as $name => $value) {
            defined($name) || define($name, $value);
        }

        function imap_open($path, $user, $password, $flags = 0, $retries = 0)
        {
            throw new LogicException('The global imap stub only satisfies function_exists().');
        }
    }
}
