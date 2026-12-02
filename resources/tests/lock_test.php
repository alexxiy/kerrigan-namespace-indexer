<?php declare(strict_types=1);

// The sync lock (LockFileUtils) and its watchdog (watchdog.php), on files under a temporary
// directory. No database. The lock: taken by one process at a time, its file stamped when taken
// (an orphaned file left by a killed run is not taken for a stalled holder), its mtime moved by
// the holder's heartbeat (refreshLock()), and a file someone removed or replaced never recreated
// or unlinked by the run that held the old one. A stall reported once per stall, then again every
// $remindSec (shouldReportStall(), its marker beside the lock). The watchdog run by itself, as
// indexer.php includes it: in inspect mode (the systemd watchdog timer) it reports a lock whose
// holder has shown no progress for SYNC_LOCK_STALE_SEC and never takes or creates the lock; in
// guard mode (a sync run) it takes a free lock, and reports a stalled holder's the same way.

require __DIR__ . '/bootstrap.php';

use Indexer\LockFileUtils;

$tmp = sys_get_temp_dir() . '/lock-test-' . getmypid();
@mkdir($tmp);
$lock = $tmp . '/sync.lock';
$marker = $lock . '.reported';
$autoload = BASE . '/vendor/autoload.php';

// watchdog.php as indexer.php includes it, with the constants of config.php. It prints "past"
// when the include returns (the lock taken), or the code and message of what it threw.
$watchdog = $tmp . '/watchdog-run.php';
file_put_contents($watchdog, '<?php declare(strict_types=1);
require ' . var_export($autoload, true) . ';
const SYNC_LOCK_STALE_SEC = 600;
const SYNC_STALL_REMIND_SEC = 21600;
const INT_EXC_FATAL = -99;
$watchdogLockFile = $argv[1];
$watchdogInspectOnly = $argv[2] === "inspect";
try {
    include ' . var_export(BASE . '/watchdog.php', true) . ';
    echo "past";
} catch (RuntimeException $e) {
    echo $e->getCode() . " " . $e->getMessage();
}
');
$runWatchdog = static function (string $mode) use ($watchdog, $lock): string {
    exec('php ' . escapeshellarg($watchdog) . ' ' . escapeshellarg($lock) . ' ' . $mode . ' 2>&1', $out);

    return implode("\n", $out);
};
/** Whether another process could take the lock now (it lets it go again when it could). */
$otherTakes = static function () use ($autoload, $lock): bool {
    exec('php -r ' . escapeshellarg('require ' . var_export($autoload, true) . '; echo var_export(Indexer\LockFileUtils::setLock($argv[1]), true);') .
        ' ' . escapeshellarg($lock), $out);

    return $out === ['true'];
};
/** Another process holding the lock until stopProcess(), its file's mtime set to $age seconds ago. */
$holder = static function (int $age) use ($autoload, $lock): mixed {
    $proc = spawn(['php', '-r', 'require ' . var_export($autoload, true) . '; Indexer\LockFileUtils::setLock($argv[1]);
        touch($argv[1], time() - (int)$argv[2]); file_put_contents($argv[1] . ".up", ""); sleep(60);', $lock, (string)$age]);
    for ($i = 0; $i < 100 && !is_file($lock . '.up'); $i++) {
        usleep(50000);
    }
    unlink($lock . '.up');
    clearstatcache();

    return $proc;
};
$mtime = static function () use ($lock): ?int {
    clearstatcache(true, $lock);

    return is_file($lock) ? filemtime($lock) : null;
};

try {
    section('LockFileUtils: one holder at a time');
    check(LockFileUtils::setLock($lock) && is_file($lock) && LockFileUtils::isOwnLock($lock), 'taken: the file made');
    check(abs($mtime() - time()) <= 1, 'stamped now');
    check(LockFileUtils::setLock($lock), 'taken again by its holder');
    check(!$otherTakes(), 'another process cannot take it');
    touch($lock, time() - 500);
    check(LockFileUtils::refreshLock($lock) && abs($mtime() - time()) <= 1, 'refreshLock(): the mtime moved to now');
    check(LockFileUtils::releaseLock($lock) && !is_file($lock) && !LockFileUtils::isOwnLock($lock), 'released: the file removed');
    check(LockFileUtils::refreshLock($lock) === false && !is_file($lock), 'refreshLock() of a lock not held: nothing made');
    check($otherTakes(), 'free for another process');

    section('LockFileUtils: a file someone else removed or replaced');
    file_put_contents($lock, '');
    touch($lock, time() - 5000);
    check(LockFileUtils::setLock($lock) && abs($mtime() - time()) <= 1, 'an orphaned file taken, and stamped now');
    unlink($lock);
    check(LockFileUtils::refreshLock($lock) === false && !is_file($lock), 'removed by hand: refreshLock() does not recreate it');
    check(LockFileUtils::releaseLock($lock) && !is_file($lock) && !LockFileUtils::isOwnLock($lock), 'and the release lets it go');
    LockFileUtils::setLock($lock);
    unlink($lock);
    file_put_contents($lock, 'another');
    check(LockFileUtils::refreshLock($lock) === false, 'replaced: refreshLock() does not move the new file');
    check(LockFileUtils::releaseLock($lock) && file_get_contents($lock) === 'another' && !LockFileUtils::isOwnLock($lock),
        'and the release leaves it in place');
    unlink($lock);

    section('shouldReportStall(): once per stall, then every $remindSec');
    check(LockFileUtils::shouldReportStall($lock, 1000, 3600) && file_get_contents($marker) === '1000 ' . time(),
        'the first time: reported, the marker written');
    check(!LockFileUtils::shouldReportStall($lock, 1000, 3600), 'the same stall again: not');
    file_put_contents($marker, '1000 ' . (time() - 3600));
    check(LockFileUtils::shouldReportStall($lock, 1000, 3600), '$remindSec later: reported again');
    check(LockFileUtils::shouldReportStall($lock, 2000, 3600), 'another stall (another mtime): at once');
    file_put_contents($marker, 'not a marker');
    check(LockFileUtils::shouldReportStall($lock, 2000, 3600), 'a marker that cannot be read: reported');
    unlink($marker);

    section('the watchdog, inspect mode');
    check($runWatchdog('inspect') === '' && !is_file($lock) && !is_file($marker), 'no lock: nothing said, nothing made');
    $proc = $holder(0);
    check($runWatchdog('inspect') === '' && !is_file($marker), 'a holder making progress: nothing said');
    stopProcess($proc);
    $proc = $holder(700);
    $said = $runWatchdog('inspect');
    check(str_starts_with($said, "-99 The synchronization lock '" . $lock . "' has shown no progress for 70") &&
        str_ends_with($said, 's. Is the run that owns it stuck?'), 'no progress for 700 s: FATAL (' . $said . ')');
    check($runWatchdog('inspect') === '', 'the next check: held');
    check(!$otherTakes(), 'the holder still holds it: the watchdog took nothing');

    section('the watchdog, guard mode');
    check($runWatchdog('guard') === '', 'the same stall: held there too');
    unlink($marker);
    $said = $runWatchdog('guard');
    check(str_starts_with($said, "-99 Can't set the synchronization lock '" . $lock . "': the run holding it has shown no progress for 70") &&
        str_ends_with($said, 's. Is it stuck?'), 'a stall not reported yet: FATAL (' . $said . ')');
    stopProcess($proc);
    $proc = $holder(0);
    check($runWatchdog('guard') === '', 'a holder making progress: the run ends quietly');
    stopProcess($proc);
    touch($lock, time() - 5000);
    check($runWatchdog('guard') === 'past' && abs($mtime() - time()) <= 1, 'the holder gone: the lock taken, its file stamped now');
} finally {
    LockFileUtils::cleanLocks();
    foreach (glob($tmp . '/*') as $f) {
        unlink($f);
    }
    rmdir($tmp);
}

done();
