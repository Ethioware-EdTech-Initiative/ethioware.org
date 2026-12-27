<?php
declare(strict_types=1);

use Lms\Clerk;
use Lms\Config;
use Lms\Tests\T;

T::suite('Clerk token verification');

// A throwaway RSA key pair for the test; nothing here is a real key.
$key = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
$details = openssl_pkey_get_details($key);
$b64 = static fn(string $s) => rtrim(strtr(base64_encode($s), '+/', '-_'), '=');
$jwk = ['kty' => 'RSA', 'kid' => 'ins_test', 'use' => 'sig', 'alg' => 'RS256', 'n' => $b64($details['rsa']['n']), 'e' => $b64($details['rsa']['e'])];
$issuer = 'https://clerk.example.test';
$parties = ['https://lms.ethioware.org'];
$now = 1_800_000_000;

$mint = static function (array $claims, array $header = [], ?string $signWith = null) use ($key, $b64): string {
    $header += ['alg' => 'RS256', 'typ' => 'JWT', 'kid' => 'ins_test'];
    $h = $b64(json_encode($header));
    $p = $b64(json_encode($claims));
    openssl_sign("$h.$p", $sig, $key, OPENSSL_ALGO_SHA256);
    return "$h.$p." . $b64($sig);
};
$good = ['iss' => $issuer, 'sub' => 'user_abc123', 'azp' => 'https://lms.ethioware.org', 'exp' => $now + 60, 'nbf' => $now - 5];

$claims = Clerk::verify($mint($good), [$jwk], $issuer, $parties, $now, $err);
T::eq('user_abc123', $claims['sub'] ?? null, 'a valid token is accepted and its subject returned');

$check = static function (string $label, string $jwt, string $expectedError) use ($jwk, $issuer, $parties, $now): void {
    $r = Clerk::verify($jwt, [$jwk], $issuer, $parties, $now, $err);
    T::ok($r === null && $err === $expectedError, "$label ($err)");
};
$check('expired token rejected', $mint(['exp' => $now - 100] + $good), 'token expired');
$check('expired just outside the 30 s leeway is rejected', $mint(['exp' => $now - 31] + $good), 'token expired');
T::ok(Clerk::verify($mint(['exp' => $now - 10] + $good), [$jwk], $issuer, $parties, $now) !== null, 'expired inside the 30 s leeway is still accepted (clock skew)');
$check('wrong issuer rejected', $mint(['iss' => 'https://evil.example'] + $good), 'issuer mismatch');
$check('token for another site (azp) rejected', $mint(['azp' => 'https://ethioware.org'] + $good), 'unauthorized party');
$check('missing azp rejected', $mint(array_diff_key($good, ['azp' => 1])), 'missing authorized party');
$check('missing subject rejected', $mint(['sub' => ''] + $good), 'missing subject');
$check('not-yet-valid token rejected', $mint(['nbf' => $now + 600] + $good), 'token not yet valid');
$check('alg=none rejected', $mint($good, ['alg' => 'none']), 'unexpected alg');
$check('HS256 confusion rejected', $mint($good, ['alg' => 'HS256']), 'unexpected alg');
$check('unknown kid rejected', $mint($good, ['kid' => 'other']), 'no signing key for kid');
$check('garbage rejected', 'a.b', 'malformed token');

$other = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
$h = $b64(json_encode(['alg' => 'RS256', 'kid' => 'ins_test']));
$p = $b64(json_encode($good));
openssl_sign("$h.$p", $sig, $other, OPENSSL_ALGO_SHA256);
$check('token signed by a different key rejected', "$h.$p." . $b64($sig), 'bad signature');
$tampered = $mint($good);
[$th, , $ts] = explode('.', $tampered);
$check('tampered payload rejected', "$th." . $b64(json_encode(['sub' => 'user_admin'] + $good)) . ".$ts", 'bad signature');

// publishable key decoding and instance config
$pk = 'pk_test_' . rtrim(base64_encode('clerk.example.test$'), '=');
T::eq('clerk.example.test', Clerk::frontendApi($pk), 'frontend API host decoded from the publishable key');
T::eq(null, Clerk::frontendApi('pk_test_!!!'), 'invalid key yields null');
T::eq(null, Clerk::frontendApi(''), 'empty key yields null');
Config::set('LMS_CLERK_PUBLISHABLE_KEY', $pk);
Config::set('LMS_BASE_URL', 'https://lms.ethioware.org/');
$inst = Clerk::instance('learner');
T::eq('https://clerk.example.test', $inst['issuer'] ?? null, 'issuer derived from the key');
T::eq(['https://lms.ethioware.org'], $inst['parties'] ?? null, 'authorised party defaults to the LMS base URL');
T::eq(null, Clerk::instance('staff'), 'staff instance is unconfigured until its own key is set');
T::eq(null, Clerk::verifiedEmail('not-a-user', 'sk_test_x'), 'email lookup refuses malformed subjects without calling out');
