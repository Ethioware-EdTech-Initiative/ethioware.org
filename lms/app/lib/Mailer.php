<?php
declare(strict_types=1);

namespace Lms;

/**
 * Sends one message. No Composer on the host, so this is a small SMTP client (implicit TLS on 465, STARTTLS otherwise,
 * certificate checked, AUTH LOGIN or PLAIN) plus the MIME builder.
 *
 * LMS_MAIL_TRANSPORT: "smtp" (default when LMS_SMTP_HOST is set), "mail" (PHP mail(), the host's sendmail),
 * or "log" (write .eml files to storage/mail, for local and staging).
 */
final class Mailer
{
    /** @var (callable(string,string,string):void)|null test seam: from, to, raw message */
    private static $transport = null;

    public static function useTransport(?callable $t): void
    {
        self::$transport = $t;
    }

    public static function mode(): string
    {
        if (self::$transport !== null) {
            return 'custom';
        }
        $m = strtolower(Config::string('LMS_MAIL_TRANSPORT'));
        if (in_array($m, ['smtp', 'mail', 'log'], true)) {
            return $m;
        }
        return Config::string('LMS_SMTP_HOST') !== '' ? 'smtp' : 'off';
    }

    public static function configured(): bool
    {
        return self::mode() !== 'off';
    }

    private static function address(string $a): string
    {
        $a = trim($a);
        if (preg_match('/[\r\n<>]/', $a) || filter_var($a, FILTER_VALIDATE_EMAIL) === false) {
            throw new \InvalidArgumentException('Bad email address.');
        }
        return $a;
    }

    private static function header(string $value): string
    {
        $value = trim((string) preg_replace('/[\r\n]+/', ' ', $value));
        return preg_match('/[^\x20-\x7E]/', $value) ? mb_encode_mimeheader($value, 'UTF-8', 'B', "\r\n") : $value;
    }

    private static function part(string $type, string $body, string $extraHeaders = ''): string
    {
        return "Content-Type: $type\r\nContent-Transfer-Encoding: base64\r\n$extraHeaders\r\n" . chunk_split(base64_encode($body), 76, "\r\n");
    }

    /** @param array<int,string> $parts */
    private static function multipart(string $subtype, array $parts): string
    {
        $b = 'lms_' . bin2hex(random_bytes(12));
        $out = "Content-Type: multipart/$subtype; boundary=\"$b\"\r\n\r\n";
        foreach ($parts as $p) {
            $out .= "--$b\r\n$p\r\n";
        }
        return $out . "--$b--\r\n";
    }

    /**
     * @param array{to:string,subject:string,text:string,html:string,ics?:?string,attachments?:array<int,array{filename:string,type:string,data:string}>} $m
     * @return string the complete message (headers and body, CRLF)
     */
    public static function build(array $m): string
    {
        $from = self::address(Config::string('LMS_MAIL_FROM', 'noreply@ethioware.org'));
        $to = self::address($m['to']);
        $alt = [self::part('text/plain; charset=UTF-8', $m['text']), self::part('text/html; charset=UTF-8', $m['html'])];
        if (!empty($m['ics'])) {
            $alt[] = self::part('text/calendar; method=PUBLISH; charset=UTF-8', (string) $m['ics']);
        }
        $body = self::multipart('alternative', $alt);
        $files = $m['attachments'] ?? [];
        if (!empty($m['ics'])) { // some clients only offer "add to calendar" for a real attachment
            $files[] = ['filename' => 'invite.ics', 'type' => 'application/ics', 'data' => (string) $m['ics']];
        }
        if ($files) {
            $parts = [$body];
            foreach ($files as $f) {
                $name = (string) preg_replace('/[^A-Za-z0-9._ -]/', '_', $f['filename']);
                $type = (string) preg_replace('#[^A-Za-z0-9/.+-]#', '', $f['type']);
                $parts[] = self::part("$type; name=\"$name\"", $f['data'], "Content-Disposition: attachment; filename=\"$name\"\r\n");
            }
            $body = self::multipart('mixed', $parts);
        }
        $domain = substr(strrchr($from, '@') ?: '@localhost', 1);
        $headers = [
            'Date: ' . gmdate('D, d M Y H:i:s') . ' +0000',
            'From: ' . self::header(Config::string('LMS_MAIL_FROM_NAME', 'Ethioware Learning')) . " <$from>",
            "To: <$to>",
            'Subject: ' . self::header($m['subject']),
            'Message-ID: <' . bin2hex(random_bytes(16)) . "@$domain>",
            'MIME-Version: 1.0',
            'Auto-Submitted: auto-generated',
        ];
        $reply = Config::string('LMS_MAIL_REPLY_TO');
        if ($reply !== '') {
            $headers[] = 'Reply-To: <' . self::address($reply) . '>';
        }
        return implode("\r\n", $headers) . "\r\n" . $body;
    }

    /** @param array<string,mixed> $m same shape as build() */
    public static function send(array $m): void
    {
        $raw = self::build($m);
        $from = self::address(Config::string('LMS_MAIL_FROM', 'noreply@ethioware.org'));
        $to = self::address((string) $m['to']);
        switch (self::mode()) {
            case 'custom':
                (self::$transport)($from, $to, $raw);
                return;
            case 'log':
                Storage::put('mail', gmdate('Ymd-His') . '-' . bin2hex(random_bytes(4)) . '.eml', $raw);
                return;
            case 'mail':
                [$head, $body] = explode("\r\nContent-Type: ", $raw, 2);
                $head = preg_replace('/^(To|Subject): .*(\r\n[ \t].*)*\r\n/m', '', $head . "\r\n");
                [$ctype, $rest] = explode("\r\n\r\n", $body, 2);
                if (!mail($to, self::header((string) $m['subject']), $rest, rtrim((string) $head) . "\r\nContent-Type: " . $ctype, '-f' . $from)) {
                    throw new \RuntimeException('The server mail() call was refused.');
                }
                return;
            case 'smtp':
                self::smtp($from, $to, $raw);
                return;
            default:
                throw new \RuntimeException('Email is not configured.');
        }
    }

    private static function smtp(string $from, string $to, string $raw): void
    {
        $host = Config::string('LMS_SMTP_HOST');
        $port = Config::int('LMS_SMTP_PORT', 587);
        $secure = strtolower(Config::string('LMS_SMTP_SECURE', $port === 465 ? 'ssl' : 'starttls'));
        if ($secure === 'none' && !Config::isLocal()) {
            throw new \RuntimeException('Unencrypted SMTP is only allowed when LMS_ENV is local.');
        }
        $ctx = stream_context_create(['ssl' => ['verify_peer' => true, 'verify_peer_name' => true, 'peer_name' => $host]]);
        $s = @stream_socket_client(($secure === 'ssl' ? 'ssl://' : 'tcp://') . "$host:$port", $errno, $errstr, 15, STREAM_CLIENT_CONNECT, $ctx);
        if ($s === false) {
            throw new \RuntimeException('Could not reach the mail server' . ($errstr !== '' ? ": $errstr" : '. Check the port, and that LMS_SMTP_HOST is the name on the mail server\'s certificate.'));
        }
        stream_set_timeout($s, 20);
        try {
            $read = static function () use ($s): array {
                $text = '';
                while (($line = fgets($s, 2048)) !== false) {
                    $text .= $line;
                    if (strlen($line) < 4 || $line[3] !== '-') {
                        break;
                    }
                }
                if ($text === '') {
                    throw new \RuntimeException('The mail server stopped answering.');
                }
                return [(int) substr($text, 0, 3), $text];
            };
            $cmd = static function (?string $line, array $ok, string $label) use ($s, $read): string {
                if ($line !== null) {
                    fwrite($s, $line . "\r\n");
                }
                [$code, $text] = $read();
                if (!in_array($code, $ok, true)) {
                    throw new \RuntimeException("Mail server refused $label: " . trim(substr($text, 0, 120)));
                }
                return $text;
            };
            $me = parse_url(Config::baseUrl(), PHP_URL_HOST) ?: 'localhost';
            $cmd(null, [220], 'the connection');
            $features = $cmd("EHLO $me", [250], 'EHLO');
            if ($secure === 'starttls') {
                $cmd('STARTTLS', [220], 'STARTTLS');
                if (!@stream_socket_enable_crypto($s, true, STREAM_CRYPTO_METHOD_TLS_CLIENT)) {
                    throw new \RuntimeException('TLS could not be started with the mail server. Check that LMS_SMTP_HOST is the name on its certificate.');
                }
                $features = $cmd("EHLO $me", [250], 'EHLO');
            }
            $user = Config::string('LMS_SMTP_USER');
            if ($user !== '') {
                $pass = (string) Config::get('LMS_SMTP_PASS', '');
                if (preg_match('/^250[ -]AUTH[ =].*\bPLAIN\b/mi', $features)) {
                    $cmd('AUTH PLAIN ' . base64_encode("\0$user\0$pass"), [235], 'the sign-in');
                } else {
                    $cmd('AUTH LOGIN', [334], 'AUTH LOGIN');
                    $cmd(base64_encode($user), [334], 'the user name');
                    $cmd(base64_encode($pass), [235], 'the sign-in');
                }
            }
            $cmd("MAIL FROM:<$from>", [250], 'the sender');
            $cmd("RCPT TO:<$to>", [250, 251], 'the recipient');
            $cmd('DATA', [354], 'DATA');
            $data = (string) preg_replace('/^\./m', '..', $raw); // dot-stuffing
            $cmd(rtrim($data, "\r\n") . "\r\n.", [250], 'the message');
            fwrite($s, "QUIT\r\n");
        } finally {
            fclose($s);
        }
    }
}
