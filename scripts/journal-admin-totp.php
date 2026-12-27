<?php
// Run on your own computer or the hosting shell: php scripts/journal-admin-totp.php admin@example.org
// Prints a new authenticator secret and setup link. Put the secret in api/config.php as
// JOURNAL_ADMIN_TOTP_SECRET (private, never commit) and scan the link's QR in an authenticator app.
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
$email = $argv[1] ?? '';
if (!filter_var($email, FILTER_VALIDATE_EMAIL)) { fwrite(STDERR, "Usage: php scripts/journal-admin-totp.php admin@example.org\n"); exit(2); }
$alphabet = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ234567'; $bytes = random_bytes(20); $bits = ''; $secret = '';
foreach (str_split($bytes) as $b) $bits .= str_pad(decbin(ord($b)), 8, '0', STR_PAD_LEFT);
foreach (str_split($bits, 5) as $chunk) $secret .= $alphabet[bindec($chunk)];
$uri = 'otpauth://totp/' . rawurlencode('Ethioware Journal:' . strtolower($email)) . '?secret=' . $secret . '&issuer=' . rawurlencode('Ethioware Journal') . '&algorithm=SHA1&digits=6&period=30';
echo "Secret (32 characters; enter manually in the authenticator app):\n$secret\n\nSetup link (paste into a QR generator you trust offline, or enter the secret by hand):\n$uri\n\nconfig.php line:\ndefine('JOURNAL_ADMIN_TOTP_SECRET', '$secret');\n";
