<?php
declare(strict_types=1);

namespace Lms;

/**
 * Clerk session-token verification (RS256, no library), adapted from api/lib/clerk.php and parameterised so it works
 * for both Clerk instances (learners and the restricted staff instance) and can be unit-tested with a generated key.
 * A CI check compares the rules below with api/lib/clerk.php so the two cannot drift apart silently.
 */
final class Clerk
{
    private const LEEWAY = 30;

    /** @return array{pk:string,secret:string,host:string,issuer:string,jwks_url:string,script_url:string,ui_url:string,parties:string[]}|null */
    public static function instance(string $kind): ?array
    {
        $prefix = $kind === 'staff' ? 'LMS_STAFF_CLERK_' : 'LMS_CLERK_';
        $pk = Config::string($prefix . 'PUBLISHABLE_KEY');
        $host = self::frontendApi($pk);
        if ($host === null) {
            return null;
        }
        $parties = preg_split('/[\s,;]+/', Config::string($prefix . 'AUTHORIZED_PARTIES', Config::baseUrl()), -1, PREG_SPLIT_NO_EMPTY) ?: [];
        return [
            'pk' => $pk,
            'secret' => Config::string($prefix . 'SECRET_KEY'),
            'host' => $host,
            'issuer' => 'https://' . $host,
            'jwks_url' => 'https://' . $host . '/.well-known/jwks.json',
            'script_url' => 'https://' . $host . '/npm/@clerk/clerk-js@6.50.1/dist/clerk.browser.js',
            // clerk-js 6 draws nothing on its own: the form comes from this second bundle (as in assets/js/public-auth.js).
            'ui_url' => 'https://' . $host . '/npm/@clerk/ui@1.47.2/dist/ui.browser.js',
            'parties' => array_map(static fn($p) => strtolower(rtrim($p, '/')), $parties),
        ];
    }

    /** The Frontend API host is base64-encoded inside the publishable key: pk_test_<base64("host$")>. */
    public static function frontendApi(string $publishableKey): ?string
    {
        if (!preg_match('/^pk_(test|live)_([A-Za-z0-9_\-+\/=]+)$/', $publishableKey, $m)) {
            return null;
        }
        $decoded = base64_decode(strtr($m[2], '-_', '+/'), true);
        if (!is_string($decoded)) {
            return null;
        }
        $host = rtrim(trim($decoded), '$');
        return preg_match('/^[A-Za-z0-9.\-]+\.[A-Za-z]{2,}$/', $host) ? $host : null;
    }

    public static function b64urlDecode(string $s): string
    {
        $s = strtr($s, '-_', '+/');
        $pad = strlen($s) % 4;
        if ($pad !== 0) {
            $s .= str_repeat('=', 4 - $pad);
        }
        $out = base64_decode($s, true);
        return $out === false ? '' : $out;
    }

    private static function derLen(int $len): string
    {
        if ($len < 0x80) {
            return chr($len);
        }
        $bytes = '';
        while ($len > 0) {
            $bytes = chr($len & 0xFF) . $bytes;
            $len >>= 8;
        }
        return chr(0x80 | strlen($bytes)) . $bytes;
    }

    private static function derInteger(string $bin): string
    {
        $bin = ltrim($bin, "\x00");
        if ($bin === '') {
            $bin = "\x00";
        }
        if ((ord($bin[0]) & 0x80) !== 0) {
            $bin = "\x00" . $bin; // DER integers are signed
        }
        return "\x02" . self::derLen(strlen($bin)) . $bin;
    }

    private static function derSequence(string $payload): string
    {
        return "\x30" . self::derLen(strlen($payload)) . $payload;
    }

    /** JWK (RSA n/e) to a PEM public key for openssl_verify(). */
    public static function jwkToPem(array $jwk): ?string
    {
        if (($jwk['kty'] ?? '') !== 'RSA') {
            return null;
        }
        $n = self::b64urlDecode((string) ($jwk['n'] ?? ''));
        $e = self::b64urlDecode((string) ($jwk['e'] ?? ''));
        if ($n === '' || $e === '') {
            return null;
        }
        $rsaPublicKey = self::derSequence(self::derInteger($n) . self::derInteger($e));
        $algorithm = self::derSequence((string) hex2bin('06092a864886f70d0101010500'));
        $bitString = "\x03" . self::derLen(strlen($rsaPublicKey) + 1) . "\x00" . $rsaPublicKey;
        $spki = self::derSequence($algorithm . $bitString);
        return "-----BEGIN PUBLIC KEY-----\n" . chunk_split(base64_encode($spki), 64, "\n") . "-----END PUBLIC KEY-----\n";
    }

    /**
     * Verifies a session token and returns its claims, or null with $error set to a short reason for the audit log.
     * @param array<int,array<string,mixed>> $jwks the instance's published keys
     * @param string[] $allowedParties lower-case origins allowed in `azp`
     */
    public static function verify(string $jwt, array $jwks, string $issuer, array $allowedParties, ?int $now = null, ?string &$error = null): ?array
    {
        $error = null;
        $now ??= time();
        if (!function_exists('openssl_verify')) {
            $error = 'ext-openssl unavailable';
            return null;
        }
        $parts = explode('.', $jwt);
        if (count($parts) !== 3) {
            $error = 'malformed token';
            return null;
        }
        [$h, $p, $sig] = $parts;
        $header = json_decode(self::b64urlDecode($h), true);
        if (!is_array($header)) {
            $error = 'malformed header';
            return null;
        }
        if (($header['alg'] ?? '') !== 'RS256') { // pin the algorithm: never let the token choose
            $error = 'unexpected alg';
            return null;
        }
        $kid = (string) ($header['kid'] ?? '');
        if ($kid === '') {
            $error = 'missing kid';
            return null;
        }
        $pem = null;
        foreach ($jwks as $jwk) {
            if (is_array($jwk) && ($jwk['kid'] ?? null) === $kid) {
                $pem = self::jwkToPem($jwk);
                break;
            }
        }
        if ($pem === null) {
            $error = 'no signing key for kid';
            return null;
        }
        if (openssl_verify($h . '.' . $p, self::b64urlDecode($sig), $pem, OPENSSL_ALGO_SHA256) !== 1) {
            $error = 'bad signature';
            return null;
        }
        $claims = json_decode(self::b64urlDecode($p), true);
        if (!is_array($claims)) {
            $error = 'malformed claims';
            return null;
        }
        if (rtrim((string) ($claims['iss'] ?? ''), '/') !== rtrim($issuer, '/')) {
            $error = 'issuer mismatch';
            return null;
        }
        if (!isset($claims['exp']) || (int) $claims['exp'] + self::LEEWAY < $now) {
            $error = 'token expired';
            return null;
        }
        if (isset($claims['nbf']) && (int) $claims['nbf'] - self::LEEWAY > $now) {
            $error = 'token not yet valid';
            return null;
        }
        if (empty($claims['sub'])) {
            $error = 'missing subject';
            return null;
        }
        $azp = strtolower(rtrim((string) ($claims['azp'] ?? ''), '/'));
        if ($azp === '') {
            $error = 'missing authorized party';
            return null;
        }
        if (!in_array($azp, $allowedParties, true)) { // a token minted for another site on the same instance
            $error = 'unauthorized party';
            return null;
        }
        return $claims;
    }

    /** Signing keys, cached on disk for an hour; a stale cache is used for up to 24 h if Clerk is unreachable. @return array<int,array<string,mixed>> */
    public static function jwks(string $url, bool $force = false): array
    {
        $path = rtrim(sys_get_temp_dir(), '/') . '/lms-clerk-jwks-' . md5($url) . '.json';
        $now = time();
        $cache = null;
        if (is_file($path)) {
            $d = json_decode((string) @file_get_contents($path), true);
            if (is_array($d) && isset($d['keys']) && is_array($d['keys'])) {
                $cache = $d;
            }
        }
        $fetchedAt = (int) ($cache['fetched_at'] ?? 0);
        if ($cache !== null && ($now - $fetchedAt) < 3600 && !($force && ($now - $fetchedAt) >= 60)) {
            return $cache['keys'];
        }
        $body = self::http($url);
        $payload = $body === null ? null : json_decode($body, true);
        if (!is_array($payload) || !isset($payload['keys']) || !is_array($payload['keys'])) {
            return ($now - $fetchedAt < 86400) ? ($cache['keys'] ?? []) : [];
        }
        $tmp = $path . '.' . getmypid() . '.tmp';
        if (@file_put_contents($tmp, json_encode(['fetched_at' => $now, 'keys' => $payload['keys']]), LOCK_EX) !== false) {
            @chmod($tmp, 0600);
            if (!@rename($tmp, $path)) {
                @unlink($tmp);
            }
        }
        return $payload['keys'];
    }

    /**
     * The learner's verified primary email from Clerk's Backend API. Tokens carry no email by default, and the
     * email is what links a person to the seat they paid for, so it must be verified, not self-declared.
     */
    public static function verifiedEmail(string $subject, string $secretKey): ?string
    {
        if ($secretKey === '' || !preg_match('/^user_[A-Za-z0-9]+$/', $subject)) {
            return null;
        }
        $body = self::http('https://api.clerk.com/v1/users/' . rawurlencode($subject), ['Authorization: Bearer ' . $secretKey]);
        $user = $body === null ? null : json_decode($body, true);
        if (!is_array($user)) {
            return null;
        }
        $primary = $user['primary_email_address_id'] ?? null;
        foreach ($user['email_addresses'] ?? [] as $addr) {
            if (($addr['id'] ?? null) === $primary && ($addr['verification']['status'] ?? '') === 'verified') {
                return strtolower(trim((string) $addr['email_address']));
            }
        }
        return null;
    }

    /** @param string[] $headers */
    private static function http(string $url, array $headers = []): ?string
    {
        if (!function_exists('curl_init')) {
            return null;
        }
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 5, CURLOPT_CONNECTTIMEOUT => 5,
            CURLOPT_HTTPHEADER => array_merge(['Accept: application/json'], $headers),
            CURLOPT_SSL_VERIFYPEER => true, CURLOPT_SSL_VERIFYHOST => 2,
        ]);
        $body = curl_exec($ch);
        $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        unset($ch);
        return ($body !== false && $status === 200) ? (string) $body : null;
    }
}
