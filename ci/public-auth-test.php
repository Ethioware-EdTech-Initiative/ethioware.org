<?php
// Pure cryptographic/claims tests: no Clerk account, secrets, or database needed.
require_once __DIR__ . '/../api/lib/profile.php';
putenv('PUBLIC_CLERK_PUBLISHABLE_KEY=pk_test_' . base64_encode('public-test.clerk.accounts.dev$'));
putenv('PUBLIC_ALLOWED_ORIGINS=https://ethioware.org');
$key=openssl_pkey_new(['private_key_bits'=>2048,'private_key_type'=>OPENSSL_KEYTYPE_RSA]);
$details=openssl_pkey_get_details($key);
function b64url(string $s): string { return rtrim(strtr(base64_encode($s),'+/','-_'),'='); }
$cache=ew_clerk_jwks_cache_path();
file_put_contents($cache,json_encode(['fetched_at'=>time(),'keys'=>[['kty'=>'RSA','kid'=>'test-key','n'=>b64url($details['rsa']['n']),'e'=>b64url($details['rsa']['e'])]]]));
function token(array $changes=[],string $algorithm='RS256'): string {
 global $key;
 $claims=array_merge(['sub'=>'user_test','sid'=>'sess_test','iss'=>'https://public-test.clerk.accounts.dev','exp'=>time()+120,'nbf'=>time()-10,'azp'=>'https://ethioware.org'],$changes);
 $header=['alg'=>$algorithm,'kid'=>'test-key'];
 $body=b64url(json_encode($header)) . '.' . b64url(json_encode($claims));openssl_sign($body,$signature,$key,OPENSSL_ALGO_SHA256);return $body . '.' . b64url($signature);
}
$count=0;
function verify_test(bool $condition, string $label): void { global $count; if (!$condition) {fwrite(STDERR,"FAIL: $label\n");exit(1);} $count++; }
verify_test(is_array(ew_clerk_verify_session_token(token(),$error)),'valid public token');
foreach ([['azp'=>''],['azp'=>'https://attacker.example'],['iss'=>'https://staff.clerk.accounts.dev'],['exp'=>time()-500],['nbf'=>time()+500],['sub'=>'']] as $changes) verify_test(ew_clerk_verify_session_token(token($changes),$error)===null,'invalid claims rejected');
verify_test(ew_clerk_verify_session_token(token([],'none'),$error)===null,'algorithm pinned');
$parts=explode('.',token());$parts[1]=b64url(json_encode(['sub'=>'attacker']));
verify_test(ew_clerk_verify_session_token(implode('.',$parts),$error)===null,'tampered signature rejected');
verify_test(ew_verified_email(['primary_email_address_id'=>'email_one','email_addresses'=>[['id'=>'email_one','email_address'=>'person@example.org','verification'=>['status'=>'unverified']]]])===null,'unverified primary email rejected');
verify_test(ew_verified_email(['primary_email_address_id'=>'email_one','email_addresses'=>[['id'=>'email_one','email_address'=>'Person@example.org','verification'=>['status'=>'verified']]]])==='person@example.org','verified primary email normalized');
verify_test(ew_verified_email(['primary_email_address_id'=>'email_one','email_addresses'=>[['id'=>'email_two','email_address'=>'other@example.org','verification'=>['status'=>'verified']]]])===null,'non-primary email cannot replace identity');
@unlink($cache);echo "$count public auth checks passed\n";
