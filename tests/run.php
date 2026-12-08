<?php
/** Offline unit checks for the TOSLA module. No network, no WHMCS runtime required. Run: php tests/run.php */
define('WHMCS', true);
$GLOBALS['cc_encryption_hash'] = 'test-encryption-hash-0123456789abcdef';
$base = dirname(__DIR__) . '/modules/gateways/sevenbytetosla/lib/';
require $base . 'Support.php';
require $base . 'Tosla.php';
require $base . 'Payments.php';

$fail = 0;
function check($name, $cond) { global $fail; echo ($cond ? '  ok   ' : '  FAIL ') . $name . "\n"; if (!$cond) { $fail++; } }

check('money normalises', sevenbytetosla_money('9.9') === '9.90' && sevenbytetosla_money('10') === '10.00');
check('cents are integer minor units', sevenbytetosla_cents('15.22') === 1522 && sevenbytetosla_cents('100') === 10000);
check('currency maps to numeric ISO', sevenbytetosla_currency('TRY') === 949 && sevenbytetosla_currency('USD') === 840 && sevenbytetosla_currency('GBP') === 826);

$enc = sevenbytetosla_encrypt('api-pass-secret');
check('decrypt round-trip', sevenbytetosla_decrypt($enc) === 'api-pass-secret');
$raw = base64_decode($enc); $raw[strlen($raw) - 1] = chr(ord($raw[strlen($raw) - 1]) ^ 1);
$caught = false; try { sevenbytetosla_decrypt(base64_encode($raw)); } catch (Throwable $e) { $caught = true; }
check('AEAD tamper detection', $caught);

$api = new SevenbyteToslaApi('test', '1000000494', 'POS_ENT_Test_001', 'POS_ENT_Test_001!*!*');
check('hosted url format', $api->hostedUrl('ABC123') === 'https://prepentegrasyon.tosla.com/api/Payment/ThreeDSecure/ABC123');
$live = new SevenbyteToslaApi('live', 'x', 'y', 'z');
check('live base url', strpos($live->hostedUrl('T'), 'https://entegrasyon.tosla.com/') === 0);

// callback verification: Base64(SHA512(apiPass + HashParameters))
$pass = 'POS_ENT_Test_001!*!*';
$hp = '1000000494' . 'POS_ENT_Test_001' . 'W123ABCDEF' . '1' . '00' . 'Onaylandi' . '1';
$good = base64_encode(hash('sha512', $pass . $hp, true));
$post = array('OrderId'=>'W123ABCDEF','MdStatus'=>'1','BankResponseCode'=>'00','HashParameters'=>$hp,'Hash'=>$good);
check('valid callback accepted (HashParameters path)', $api->verifyCallback($post) === true);
$post['Hash'] = base64_encode(hash('sha512', $pass . 'tampered', true));
check('tampered callback rejected', $api->verifyCallback($post) === false);

// callback verification via individual fields (no HashParameters)
$fieldsStr = $pass . '1000000494' . 'POS_ENT_Test_001' . 'W9' . '1' . '00' . 'ok' . '1';
$good2 = base64_encode(hash('sha512', $fieldsStr, true));
$post2 = array('OrderId'=>'W9','MdStatus'=>'1','BankResponseCode'=>'00','ClientId'=>'1000000494','ApiUser'=>'POS_ENT_Test_001','BankResponseMessage'=>'ok','RequestStatus'=>'1','Hash'=>$good2);
check('valid callback accepted (fields path)', $api->verifyCallback($post2) === true);

$i = sevenbytetosla_installment_count('USD'); check('non-TRY is single payment', $i === 1);

echo $fail === 0 ? "\nALL PASS\n" : "\n$fail FAILED\n";
exit($fail === 0 ? 0 : 1);
