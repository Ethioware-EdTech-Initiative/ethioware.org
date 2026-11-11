<?php
/** Public Clerk authentication primitives, independent of chatbot configuration/DB bootstrap.
 * Keys and origins are server-configured; signature verification uses ext-openssl.
 * This module never authorizes staff access. API/profile.php also resolves verified identity.
 */

require_once __DIR__ . '/http.php';
ew_config();

const EW_CLERK_JWKS_TTL         = 3600; // refresh cached signing keys hourly
const EW_CLERK_JWKS_MIN_REFRESH = 60;   // floor between forced kid-miss refetches
const EW_CLERK_LEEWAY           = 30;   // clock-skew slack, seconds
const EW_CLERK_HTTP_TIMEOUT     = 5;

/* -------------------------------------------------------------------------
 * Configuration
 *
 * Values come from chatbot/config.php (the gitignored, never-deployed secrets
 * file — see config.example.php). getenv() is accepted as a fallback so the
 * same code works if this ever moves to an env-var host.
 * ---------------------------------------------------------------------- */

function ew_clerk_setting(string $key): string {
    if (defined($key)) {
        $value = trim((string) constant($key));
        // Treat the untouched template placeholder as "not configured".
        if ($value !== '' && strpos($value, 'REPLACE_ME') === false) {
            return $value;
        }
    }
    $env = getenv($key);
    return is_string($env) ? trim($env) : '';
}

function ew_clerk_setting_list(string $key): array {
    $raw = ew_clerk_setting($key);
    if ($raw === '') return [];
    $items = preg_split('/[\s,;]+/', strtolower($raw), -1, PREG_SPLIT_NO_EMPTY);
    return $items ?: [];
}

/**
 * Clerk's Frontend API host, base64-encoded inside the publishable key
 * (`pk_test_<base64("host$")>`). It gives us the JWKS endpoint, the token
 * issuer and the clerk-js CDN origin from a single configured value.
 */
function ew_clerk_frontend_api(): ?string {
    $pk = ew_clerk_setting('PUBLIC_CLERK_PUBLISHABLE_KEY');
    if (!preg_match('/^pk_(test|live)_([A-Za-z0-9_\-+\/=]+)$/', $pk, $m)) return null;

    $decoded = base64_decode(strtr($m[2], '-_', '+/'), true);
    if (!is_string($decoded)) return null;

    $host = rtrim(trim($decoded), '$');
    return preg_match('/^[A-Za-z0-9.\-]+\.[A-Za-z]{2,}$/', $host) ? $host : null;
}

/** True once a publishable key that actually decodes is present. */
function ew_clerk_enabled(): bool {
    return ew_clerk_frontend_api() !== null;
}

/** Expected `iss` claim. Equals https://<frontend-api> unless overridden. */
function ew_clerk_issuer(): ?string {
    $override = ew_clerk_setting('PUBLIC_CLERK_JWT_ISSUER');
    if ($override !== '') return rtrim($override, '/');
    $api = ew_clerk_frontend_api();
    return $api === null ? null : 'https://' . $api;
}

/** clerk-js is served from the instance's own Frontend API — no third-party CDN. */
function ew_clerk_script_url(): ?string {
    $api = ew_clerk_frontend_api();
    return $api === null ? null : 'https://' . $api . '/npm/@clerk/clerk-js@6.40.1/dist/clerk.browser.js';
}

function ew_clerk_jwks_url(): ?string {
    $api = ew_clerk_frontend_api();
    return $api === null ? null : 'https://' . $api . '/.well-known/jwks.json';
}

/** Optional JWT template name, if the team adds an `email` claim that way. */
function ew_clerk_jwt_template(): string {
    return ew_clerk_setting('PUBLIC_CLERK_JWT_TEMPLATE');
}

/** Whether the current request arrived over HTTPS (direct or via a trusted proxy header). */
function ew_request_is_https(): bool {
    return (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
        || (($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https');
}

/** Scheme://host of the current request — the expected `azp` of a token. */
function ew_clerk_current_origin(): string {
    $host = $_SERVER['HTTP_HOST'] ?? '';
    return (ew_request_is_https() ? 'https://' : 'http://') . $host;
}

/* -------------------------------------------------------------------------
 * HTTP + JWKS cache
 * ---------------------------------------------------------------------- */

function ew_clerk_http_get(string $url, array $headers = []): ?array {
    if (!function_exists('curl_init')) {
        error_log('chatbot/clerk: ext-curl unavailable');
        return null;
    }
    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT        => EW_CLERK_HTTP_TIMEOUT,
        CURLOPT_CONNECTTIMEOUT => EW_CLERK_HTTP_TIMEOUT,
        CURLOPT_HTTPHEADER     => array_merge(['Accept: application/json'], $headers),
        CURLOPT_SSL_VERIFYPEER => true,
        CURLOPT_SSL_VERIFYHOST => 2,
    ]);
    $body   = curl_exec($ch);
    $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
    $err    = curl_error($ch);
    unset($ch);

    if ($body === false) {
        error_log('chatbot/clerk: request to ' . $url . ' failed: ' . $err);
        return null;
    }
    return ['status' => $status, 'body' => (string) $body];
}

function ew_clerk_jwks_cache_path(): string {
    // Keyed on the endpoint the keys come from, not on the issuer: overriding
    // CLERK_JWT_ISSUER changes which tokens we accept, not which key set the
    // instance publishes, so it must not orphan the cache.
    $url = (string) ew_clerk_jwks_url();
    return rtrim(sys_get_temp_dir(), '/') . '/ethioware-clerk-jwks-' . md5($url) . '.json';
}

/**
 * Clerk's signing keys, cached on disk for an hour.
 *
 * On a network failure we allow a stale cache for at most 24 hours: Clerk
 * rotates keys rarely, and a transient outage locking staff out of the
 * dashboard is the worse failure. A cache miss with no file returns [].
 */
function ew_clerk_jwks(bool $forceRefresh = false): array {
    $path  = ew_clerk_jwks_cache_path();
    $now   = time();
    $cache = null;

    if (is_file($path)) {
        $decoded = json_decode((string) @file_get_contents($path), true);
        if (is_array($decoded) && isset($decoded['keys']) && is_array($decoded['keys'])) {
            $cache = $decoded;
        }
    }

    $fetchedAt = (int) ($cache['fetched_at'] ?? 0);
    $isStale   = ($now - $fetchedAt) >= EW_CLERK_JWKS_TTL;
    // A forced refresh (unknown kid) is throttled so a bogus kid can't be used
    // to hammer Clerk's endpoint on every request.
    $mayForce  = $forceRefresh && ($now - $fetchedAt) >= EW_CLERK_JWKS_MIN_REFRESH;

    if ($cache !== null && !$isStale && !$mayForce) {
        return $cache['keys'];
    }

    $url = ew_clerk_jwks_url();
    if ($url === null) return ($now - $fetchedAt < 86400) ? ($cache['keys'] ?? []) : [];

    $res = ew_clerk_http_get($url);
    if ($res === null || $res['status'] !== 200) {
        if ($res !== null) {
            error_log('chatbot/clerk: JWKS fetch returned HTTP ' . $res['status']);
        }
        return ($now - $fetchedAt < 86400) ? ($cache['keys'] ?? []) : [];
    }

    $payload = json_decode($res['body'], true);
    if (!is_array($payload) || !isset($payload['keys']) || !is_array($payload['keys'])) {
        error_log('chatbot/clerk: JWKS response was not a key set');
        return ($now - $fetchedAt < 86400) ? ($cache['keys'] ?? []) : [];
    }

    $fresh = ['fetched_at' => $now, 'keys' => $payload['keys']];
    // Atomic replace so a concurrent reader never sees a half-written file.
    $tmp = $path . '.' . getmypid() . '.tmp';
    if (@file_put_contents($tmp, json_encode($fresh), LOCK_EX) !== false) {
        @chmod($tmp, 0600);
        if (!@rename($tmp, $path)) @unlink($tmp);
    }
    return $payload['keys'];
}

/* -------------------------------------------------------------------------
 * JWT verification (RS256, no library)
 * ---------------------------------------------------------------------- */

function ew_clerk_b64url_decode(string $s): string {
    $s   = strtr($s, '-_', '+/');
    $pad = strlen($s) % 4;
    if ($pad !== 0) $s .= str_repeat('=', 4 - $pad);
    $out = base64_decode($s, true);
    return $out === false ? '' : $out;
}

function ew_clerk_der_len(int $len): string {
    if ($len < 0x80) return chr($len);
    $bytes = '';
    while ($len > 0) {
        $bytes = chr($len & 0xFF) . $bytes;
        $len >>= 8;
    }
    return chr(0x80 | strlen($bytes)) . $bytes;
}

function ew_clerk_der_integer(string $bin): string {
    $bin = ltrim($bin, "\x00");
    if ($bin === '') $bin = "\x00";
    // DER INTEGERs are signed; a leading high bit would read as negative.
    if ((ord($bin[0]) & 0x80) !== 0) $bin = "\x00" . $bin;
    return "\x02" . ew_clerk_der_len(strlen($bin)) . $bin;
}

function ew_clerk_der_sequence(string $payload): string {
    return "\x30" . ew_clerk_der_len(strlen($payload)) . $payload;
}

/**
 * JWK (RSA n/e) → PEM SubjectPublicKeyInfo, so openssl_verify() can use it.
 * PHP has no API to build an RSA key from a raw modulus/exponent, so the DER
 * is assembled by hand.
 */
function ew_clerk_jwk_to_pem(array $jwk): ?string {
    if (($jwk['kty'] ?? '') !== 'RSA') return null;

    $n = ew_clerk_b64url_decode((string) ($jwk['n'] ?? ''));
    $e = ew_clerk_b64url_decode((string) ($jwk['e'] ?? ''));
    if ($n === '' || $e === '') return null;

    $rsaPublicKey = ew_clerk_der_sequence(
        ew_clerk_der_integer($n) . ew_clerk_der_integer($e)
    );
    // AlgorithmIdentifier: OID 1.2.840.113549.1.1.1 (rsaEncryption) + NULL
    $algorithm = ew_clerk_der_sequence(hex2bin('06092a864886f70d0101010500'));
    $bitString = "\x03" . ew_clerk_der_len(strlen($rsaPublicKey) + 1) . "\x00" . $rsaPublicKey;
    $spki      = ew_clerk_der_sequence($algorithm . $bitString);

    return "-----BEGIN PUBLIC KEY-----\n"
        . chunk_split(base64_encode($spki), 64, "\n")
        . "-----END PUBLIC KEY-----\n";
}

function ew_clerk_key_for_kid(string $kid, bool $forceRefresh = false): ?string {
    foreach (ew_clerk_jwks($forceRefresh) as $jwk) {
        if (is_array($jwk) && ($jwk['kid'] ?? null) === $kid) {
            return ew_clerk_jwk_to_pem($jwk);
        }
    }
    return null;
}

/**
 * Verifies a Clerk session token and returns its claims, or null on any
 * failure. $error receives a short reason suitable for the audit log — never
 * show it verbatim to the browser beyond the generic message login.php uses.
 */
function ew_clerk_verify_session_token(string $jwt, ?string &$error = null): ?array {
    $error = null;

    if (!function_exists('openssl_verify')) {
        $error = 'ext-openssl unavailable';
        return null;
    }
    $issuer = ew_clerk_issuer();
    if ($issuer === null) {
        $error = 'clerk not configured';
        return null;
    }

    $parts = explode('.', $jwt);
    if (count($parts) !== 3) {
        $error = 'malformed token';
        return null;
    }
    [$encodedHeader, $encodedPayload, $encodedSignature] = $parts;

    $header = json_decode(ew_clerk_b64url_decode($encodedHeader), true);
    if (!is_array($header)) {
        $error = 'malformed header';
        return null;
    }
    // Pin the algorithm: never let the token choose (alg=none / HS256 confusion).
    if (($header['alg'] ?? '') !== 'RS256') {
        $error = 'unexpected alg';
        return null;
    }
    $kid = (string) ($header['kid'] ?? '');
    if ($kid === '') {
        $error = 'missing kid';
        return null;
    }

    $pem = ew_clerk_key_for_kid($kid);
    if ($pem === null) {
        // Unknown kid usually means Clerk rotated keys — retry once, fresh.
        $pem = ew_clerk_key_for_kid($kid, true);
    }
    if ($pem === null) {
        $error = 'no signing key for kid';
        return null;
    }

    $signature = ew_clerk_b64url_decode($encodedSignature);
    $signed    = $encodedHeader . '.' . $encodedPayload;
    if (openssl_verify($signed, $signature, $pem, OPENSSL_ALGO_SHA256) !== 1) {
        $error = 'bad signature';
        return null;
    }

    $claims = json_decode(ew_clerk_b64url_decode($encodedPayload), true);
    if (!is_array($claims)) {
        $error = 'malformed claims';
        return null;
    }

    $now = time();
    if (rtrim((string) ($claims['iss'] ?? ''), '/') !== $issuer) {
        $error = 'issuer mismatch';
        return null;
    }
    if (!isset($claims['exp']) || (int) $claims['exp'] + EW_CLERK_LEEWAY < $now) {
        $error = 'token expired';
        return null;
    }
    if (isset($claims['nbf']) && (int) $claims['nbf'] - EW_CLERK_LEEWAY > $now) {
        $error = 'token not yet valid';
        return null;
    }
    if (empty($claims['sub'])) {
        $error = 'missing subject';
        return null;
    }

    // azp is the origin the token was minted for — reject tokens issued to a
    // different site on the same Clerk instance.
    $azp = (string) ($claims['azp'] ?? '');
    if ($azp === '') { $error = 'missing authorized party'; return null; }
    if ($azp !== '') {
        $allowed = ew_clerk_setting_list('PUBLIC_CLERK_AUTHORIZED_PARTIES');
        $allowed = array_map('strtolower', ew_origins());
        if (!in_array(strtolower(rtrim($azp, '/')), $allowed, true)) {
            $error = 'unauthorized party';
            return null;
        }
    }

    return $claims;
}

