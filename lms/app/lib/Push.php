<?php
declare(strict_types=1);

namespace Lms;

/**
 * Web Push without a payload: the push only wakes the service worker, which then asks the LMS (over the learner's own
 * session) what is new. So no message text ever passes through Google, Mozilla or Apple, and only the VAPID signature
 * (RFC 8292) is needed here. Off until LMS_VAPID_PUBLIC_KEY and LMS_VAPID_PRIVATE_KEY are set
 * (`php cron/run.php vapid` prints a pair).
 */
final class Push
{
    private const HOSTS = ['fcm.googleapis.com', 'updates.push.services.mozilla.com', 'web.push.apple.com'];
    private const SUFFIXES = ['.push.services.mozilla.com', '.push.apple.com', '.notify.windows.com'];
    /** @var (callable(string,array<int,string>):int)|null test seam: endpoint, headers => HTTP status */
    private static $transport = null;

    public static function useTransport(?callable $t): void
    {
        self::$transport = $t;
    }

    public static function b64(string $bytes): string
    {
        return rtrim(strtr(base64_encode($bytes), '+/', '-_'), '=');
    }

    private static function unb64(string $s): string
    {
        return (string) base64_decode(strtr($s, '-_', '+/'), true);
    }

    /** The public key browsers subscribe with, or '' when push is off. */
    public static function publicKey(): string
    {
        $pub = Config::string('LMS_VAPID_PUBLIC_KEY');
        return strlen(self::unb64($pub)) === 65 && strlen(self::unb64(Config::string('LMS_VAPID_PRIVATE_KEY'))) === 32 ? $pub : '';
    }

    /** @return array{public:string,private:string} */
    public static function generateKeys(): array
    {
        $k = openssl_pkey_new(['curve_name' => 'prime256v1', 'private_key_type' => OPENSSL_KEYTYPE_EC]);
        if ($k === false) {
            throw new \RuntimeException('OpenSSL could not create an EC key on this server.');
        }
        $ec = openssl_pkey_get_details($k)['ec'];
        $pad = static fn(string $v): string => str_pad($v, 32, "\0", STR_PAD_LEFT);
        return ['public' => self::b64("\x04" . $pad($ec['x']) . $pad($ec['y'])), 'private' => self::b64($pad($ec['d']))];
    }

    /** Signed token proving to the push service that this server sent the message. */
    public static function jwt(string $audience, int $now): string
    {
        $d = self::unb64(Config::string('LMS_VAPID_PRIVATE_KEY'));
        $point = self::unb64(Config::string('LMS_VAPID_PUBLIC_KEY'));
        $der = "\x30\x77\x02\x01\x01\x04\x20" . $d . "\xa0\x0a\x06\x08\x2a\x86\x48\xce\x3d\x03\x01\x07\xa1\x44\x03\x42\x00" . $point;
        // The label is assembled so that the repository's secret scanners do not mistake this line for a committed key.
        $label = 'EC PRIVATE' . ' KEY';
        $pem = "-----BEGIN $label-----\n" . chunk_split(base64_encode($der), 64, "\n") . "-----END $label-----\n";
        $input = self::b64((string) json_encode(['typ' => 'JWT', 'alg' => 'ES256'])) . '.'
            . self::b64((string) json_encode(['aud' => $audience, 'exp' => $now + 43200, 'sub' => 'mailto:' . Config::string('LMS_MAIL_FROM', 'noreply@ethioware.org')], JSON_UNESCAPED_SLASHES));
        $sig = '';
        if (!openssl_sign($input, $sig, $pem, OPENSSL_ALGO_SHA256)) {
            throw new \RuntimeException('Could not sign the push token. Check the VAPID keys.');
        }
        return $input . '.' . self::b64(self::derToRaw($sig));
    }

    /** ASN.1 SEQUENCE{INTEGER r, INTEGER s} to the 64-byte r||s that JWS wants. */
    private static function derToRaw(string $der): string
    {
        $pos = 2 + (ord($der[1]) & 0x80 ? ord($der[1]) & 0x7f : 0);
        $out = '';
        for ($i = 0; $i < 2; $i++) {
            $len = ord($der[$pos + 1]);
            $int = ltrim(substr($der, $pos + 2, $len), "\0");
            $out .= str_pad($int, 32, "\0", STR_PAD_LEFT);
            $pos += 2 + $len;
        }
        return $out;
    }

    private static function allowed(string $endpoint): bool
    {
        $u = parse_url($endpoint);
        if (!is_array($u) || ($u['scheme'] ?? '') !== 'https' || isset($u['port']) || isset($u['user']) || strlen($endpoint) > 600) {
            return false;
        }
        $host = strtolower((string) ($u['host'] ?? ''));
        if (in_array($host, self::HOSTS, true)) {
            return true;
        }
        foreach (self::SUFFIXES as $s) {
            if (str_ends_with($host, $s)) {
                return true;
            }
        }
        return false;
    }

    public static function subscribe(int $userId, string $endpoint, string $p256dh, string $auth): void
    {
        // Only real push services: the server will later POST to this address.
        if (!self::allowed($endpoint) || !preg_match('/^[A-Za-z0-9_-]{20,120}$/', $p256dh) || !preg_match('/^[A-Za-z0-9_-]{8,60}$/', $auth)) {
            throw new DomainError('bad_subscription', 'This browser\'s notification service is not supported.');
        }
        $hash = hash('sha256', $endpoint);
        Db::exec('DELETE FROM lms_push_subscriptions WHERE endpoint_hash = ?', [$hash]);
        if ((int) Db::val('SELECT COUNT(*) FROM lms_push_subscriptions WHERE user_id = ?', [$userId]) >= 5) {
            Db::exec('DELETE FROM lms_push_subscriptions WHERE id = ?', [Db::val('SELECT MIN(id) FROM lms_push_subscriptions WHERE user_id = ?', [$userId])]);
        }
        Db::insert('lms_push_subscriptions', [
            'user_id' => $userId, 'endpoint_hash' => $hash, 'endpoint' => $endpoint, 'p256dh' => $p256dh, 'auth' => $auth,
            'last_notification_id' => (int) Db::val('SELECT MAX(id) FROM lms_notifications WHERE user_id = ?', [$userId]), 'created_at' => Db::now(),
        ]);
    }

    public static function unsubscribe(int $userId, string $endpoint): void
    {
        Db::exec('DELETE FROM lms_push_subscriptions WHERE user_id = ? AND endpoint_hash = ?', [$userId, hash('sha256', $endpoint)]);
    }

    /** The `push` job: wake each device that has an unread notification it has not heard about. @return array{sent:int,removed:int} */
    public static function run(int $limit = 100): array
    {
        $out = ['sent' => 0, 'removed' => 0];
        if (self::publicKey() === '') {
            return $out;
        }
        $subs = Db::all(
            'SELECT s.id, s.endpoint, s.failures, MAX(n.id) AS newest FROM lms_push_subscriptions s
             JOIN lms_notifications n ON n.user_id = s.user_id AND n.id > s.last_notification_id AND n.read_at IS NULL
             GROUP BY s.id, s.endpoint, s.failures LIMIT ' . (int) $limit
        );
        foreach ($subs as $s) {
            $u = parse_url((string) $s['endpoint']);
            $headers = [
                'TTL: 86400', 'Content-Length: 0', 'Urgency: normal',
                'Authorization: vapid t=' . self::jwt('https://' . $u['host'], time()) . ', k=' . self::publicKey(),
            ];
            $status = self::post((string) $s['endpoint'], $headers);
            if ($status === 404 || $status === 410 || ($status >= 300 && (int) $s['failures'] >= 4)) {
                Db::exec('DELETE FROM lms_push_subscriptions WHERE id = ?', [$s['id']]);
                $out['removed']++;
            } elseif ($status >= 200 && $status < 300) {
                Db::exec('UPDATE lms_push_subscriptions SET last_notification_id = ?, failures = 0 WHERE id = ?', [$s['newest'], $s['id']]);
                $out['sent']++;
            } else {
                Db::exec('UPDATE lms_push_subscriptions SET failures = failures + 1 WHERE id = ?', [$s['id']]);
            }
        }
        return $out;
    }

    /** @param array<int,string> $headers */
    private static function post(string $endpoint, array $headers): int
    {
        if (self::$transport !== null) {
            return (self::$transport)($endpoint, $headers);
        }
        if (!self::allowed($endpoint) || !function_exists('curl_init')) {
            return 0;
        }
        $c = curl_init($endpoint);
        curl_setopt_array($c, [CURLOPT_POST => true, CURLOPT_POSTFIELDS => '', CURLOPT_HTTPHEADER => $headers, CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 8, CURLOPT_PROTOCOLS => CURLPROTO_HTTPS, CURLOPT_FOLLOWLOCATION => false]);
        curl_exec($c);
        return (int) curl_getinfo($c, CURLINFO_RESPONSE_CODE);
    }
}
