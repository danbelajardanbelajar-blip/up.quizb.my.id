<?php
class DB { public static array $calls = []; public static function execute($sql, $args) { self::$calls[] = $args; } }
require __DIR__ . '/../includes/event_ip.php';
function check(bool $ok, string $what): void { if (!$ok) { fwrite(STDERR, "FAIL $what\n"); exit(1); } }

check(reportSkipAction(['user_id' => 1, 'user_role' => 'admin'], false) === 'set', 'admin');
check(reportSkipAction(['user_id' => 2, 'user_role' => 'user', 'impersonate_original_admin' => 1], true) === null, 'menyamar');
check(reportSkipAction(['user_id' => 3, 'user_role' => 'pengajar'], true) === 'clear', 'pengajar');
check(reportSkipAction([], false) === null, 'tamu');
$_SERVER['REMOTE_ADDR'] = '203.0.113.9';
$_SESSION = ['user_id' => 1, 'user_role' => 'admin'];
recordEventIp('question', 5);
$_SESSION = [];
recordEventIp('attempt', 6);
check(DB::$calls === [['question', 5, '203.0.113.9', 1], ['attempt', 6, '203.0.113.9', 0]], 'is_admin');
echo "report-skip OK\n";
