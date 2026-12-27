<?php
declare(strict_types=1);

namespace Lms;

/** One-request messages kept in a short-lived signed cookie (no PHP session files on shared hosting). */
final class Flash
{
    /** @var array<int,array{type:string,text:string}> */
    private static array $pending = [];
    /** @var array<int,array{type:string,text:string}> */
    private static array $incoming = [];
    private static bool $shown = false;

    public static function load(Request $r): void
    {
        self::$pending = [];
        self::$incoming = [];
        self::$shown = false;
        $raw = $r->cookie('lms_flash');
        if ($raw !== '' && str_contains($raw, '.')) {
            [$payload, $sig] = explode('.', $raw, 2);
            if (hash_equals(hash_hmac('sha256', $payload, Auth::secret()), $sig)) {
                $d = json_decode(base64_decode($payload, true) ?: '', true);
                if (is_array($d)) {
                    self::$incoming = $d;
                }
            }
        }
    }

    public static function add(string $type, string $text): void
    {
        self::$pending[] = ['type' => $type, 'text' => $text];
    }

    /** @return array<int,array{type:string,text:string}> */
    public static function take(): array
    {
        self::$shown = true;
        return self::$incoming;
    }

    /** Set-Cookie line carrying messages for the NEXT request (or clearing the cookie). */
    public static function cookieLine(): string
    {
        $secure = Config::isLocal() ? '' : ' Secure;';
        // messages that arrived but were never rendered (a redirect chain) are carried forward, not lost
        $messages = array_merge(self::$shown ? [] : self::$incoming, self::$pending);
        if (!$messages) {
            return 'lms_flash=; Path=/; Max-Age=0; HttpOnly;' . $secure . ' SameSite=Lax';
        }
        $payload = base64_encode((string) json_encode($messages));
        return 'lms_flash=' . $payload . '.' . hash_hmac('sha256', $payload, Auth::secret()) . '; Path=/; Max-Age=60; HttpOnly;' . $secure . ' SameSite=Lax';
    }
}
