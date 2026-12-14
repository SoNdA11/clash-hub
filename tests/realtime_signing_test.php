<?php
declare(strict_types=1);

/** Verifies our Pusher signing against the examples in Pusher's documentation.
 *  php tests/realtime_signing_test.php */

define('BASE_PATH', dirname(__DIR__));
require BASE_PATH . '/src/Core/Env.php';
require BASE_PATH . '/src/Services/Realtime.php';

use App\Services\Realtime;

$key = '278d425bdf160c739803';
$secret = '7ad3773142a6692b25b8';
$ok = true;

// Channel authorization example (private channel)
$auth = Realtime::channelAuth('1234.1234', 'private-foobar', null, $key, $secret);
$expected = '278d425bdf160c739803:58df8b0c36d6982b82c3ecf6b4662e34fe8c25bba48f5369f135bf843651c3a4';
echo ($auth === $expected ? '✓' : '✗') . " private channel auth signature\n";
$ok = $ok && $auth === $expected;

// HTTP API request signing example
$body = '{"name":"foo","channels":["project-3"],"data":"{\"some\":\"data\"}"}';
$query = Realtime::signedQuery('POST', '/apps/3/events', $body, 1353088179, $key, $secret);
parse_str($query, $q);
$checks = [
    'body_md5' => 'ec365a775a4cd0599faeb73354201b6f',
    'auth_signature' => 'da454824c97ba181a32ccc17a72625ba02771f50b50e1e7430e47a1f3f457e6c',
];
foreach ($checks as $k => $v) {
    $match = ($q[$k] ?? '') === $v;
    echo ($match ? '✓' : '✗') . " HTTP API $k" . ($match ? '' : " (got {$q[$k]})") . "\n";
    $ok = $ok && $match;
}
exit($ok ? 0 : 1);
