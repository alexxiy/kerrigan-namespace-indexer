<?php declare(strict_types=1);

// The pre-scan (PreScan) of `indexer.php sync`: a copy of the indexer with a test config, on the
// database of run.sh, against a fake coin node (fake_node.php), a fake anchor endpoint
// (fake_anchor.php) and a fake rr-proxy (fake_rrproxy.php) whose root the test moves on with the
// checkpoints it anchors. The node's chain carries two REGs, in blocks 1150 and 1190; the anchor's
// checkpoints are at block 1100 (idx 1, before both) and at block 1200 (idx 2, after both), and
// later ones at the blocks of the commands the test adds.
//
// The pre-scan reads on from the last checkpoint and holds before the first command, reading only
// that block again while it holds; a checkpoint that comes then is synced from the place it reached,
// not from the checkpoint before (the node's call log shows which blocks each run reads), and one
// at or before the place leaves nothing to scan; it goes up to the best ChainLock the node's chain
// holds, or COIN_MAX_REORG_DEPTH behind the node's tip when that is further, and takes no ChainLock
// the node does not have; a wrong answer of the node leaves the place as it was, a place past the
// node's tip is not used, and a place the node no longer has is dropped, and told; a run that
// breaks off keeps the blocks it scanned; PRESCAN_MAX_SEC ends a run's pre-scan, the blocks of one
// request always scanned. A root check that fails on a range begun past the place rolls the range
// back and drops the place, and the next run scans the range whole: only then is it a FATAL error.
// A new epoch drops the place. The progress lines of a range begun past the place count from
// there. Two checkpoints synced in one run, the place between them: the first leaves nothing to
// scan, the second is scanned from the place on. A node that does not follow the chain gets no
// pre-scan. PreScan::run() itself refuses a database without its last processed block. The
// anchored root /v1.0/info caches dropped by a run that stores checkpoints, and only by one. The
// history rows the sync writes carry their block's hash, and those of a node set up before 1.5.0
// get it filled in by the next run, COIN_MAX_REORG_DEPTH below the node's tip (fillBlockHashes()),
// all of a run's blocks or none of them.

require __DIR__ . '/bootstrap.php';

const EXPECTED = 2;
const PORT_ANCHOR = 18621;
const PORT_NODE = 18625;

$tmp = getenv('TEST_TMP');
$logs = $tmp . '/prescan-logs';
$sock = $tmp . '/prescan-rr.sock';
$nodeDir = $tmp . '/prescan-node';
$anchorDir = $tmp . '/prescan-anchor';
$rootFile = $tmp . '/prescan-rr.root';
@mkdir($nodeDir);
@mkdir($anchorDir);
$idx = indexerCopy($tmp . '/prescan', 'unix://' . $sock, $logs, EXPECTED, PORT_NODE);
$config = $idx . '/config/test.inc.php';

// The REGs, signed as the front signs them, and paid as their price asks.
$A = signer('prescan test owner A');
$reg = static fn(string $name, string $txid): array => ['txid' => $txid,
    'memo' => memo(['REG', $name, address(0), $A['pub'], 1780000000], $A['sk']),
    'amount' => TestProtocol::getDomainPrice($name, 'REG')];
$txAaa = hash('sha256', 'tx aaa');
$txBbb = hash('sha256', 'tx bbb');
$node = ['tip' => 1500, 'commands' => [1150 => [$reg('aaa.krgn', $txAaa)], 1190 => [$reg('bbb.krgn', $txBbb)]]];
$setNode = static function (array $change) use (&$node, $nodeDir): void {
    $node = $change + $node;
    file_put_contents($nodeDir . '/state.json', json_encode($node));
};
$setNode([]);
// The anchor's tip, with any other change to its state, and the root the fake rr-proxy gives: that
// of the checkpoint the sync reaches, unless another is given.
$anchorState = ['tip' => 0, 'epoch' => EXPECTED];
$anchor = static function (int $tip, array $change = [], ?string $root = null) use (&$anchorState, $anchorDir, $rootFile): void {
    $anchorState = ['tip' => $tip] + $change + $anchorState;
    file_put_contents($anchorDir . '/state.json', json_encode($anchorState));
    file_put_contents($rootFile, $root ?? ($tip === 0 ? str_repeat('0', 64) : hash('sha256', 'root' . $tip)));
};
$anchor(0);

$procs = [spawn(['php', __DIR__ . '/fake_rrproxy.php', $sock, $tmp . '/prescan-rr.ops', str_repeat('0', 64), $rootFile])];
$procs[] = spawn(['php', '-S', '127.0.0.1:' . PORT_NODE, __DIR__ . '/fake_node.php'],
    ['FAKENODE_DIR' => $nodeDir, 'FAKENODE_WALLET' => INCOME_WALLET]);
$procs[] = spawn(['php', '-S', '127.0.0.1:' . PORT_ANCHOR, __DIR__ . '/fake_anchor.php'], ['FANCHOR_DIR' => $anchorDir,
    'FANCHOR_VENDOR' => $idx . '/vendor', 'FANCHOR_ABI' => $idx . '/resources/evm-anchor.abi']);
usleep(800000);

mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
$db = mysqli_init();
$db->options(MYSQLI_OPT_INT_AND_FLOAT_NATIVE, true);
[$dbHost, $dbPort] = explode(':', DB_CONFIG['host']);
$db->real_connect($dbHost, DB_CONFIG['user'], DB_CONFIG['pass'], DB_CONFIG['db_name'], (int)$dbPort);
exec('php ' . escapeshellarg($idx . '/indexer.php') . ' clean confirm 2>&1', $out, $rc);
$db->query('DELETE FROM rpc_list');
$db->query("INSERT INTO rpc_list (chain_id, rpc_url, issue_ts) VALUES (56, 'http://127.0.0.1:" . PORT_ANCHOR . "/', 1)");

// The blocks the last run read (getblock), in the order it read them.
$read = [];
/** One sync run: what it wrote to the error log, then to the debug log. */
$run = static function () use ($idx, $logs, $nodeDir, &$read): string {
    $files = [$logs . '/KNS-indexer.error.log', $logs . '/KNS-indexer.debug.log'];
    clearstatcache();
    $from = array_map(static fn(string $f): int => is_file($f) ? filesize($f) : 0, $files);
    @unlink($nodeDir . '/calls');
    exec('timeout 120 php ' . escapeshellarg($idx . '/indexer.php') . ' sync 2>&1');
    clearstatcache();
    $out = '';
    foreach ($files as $i => $f) {
        $out .= is_file($f) ? (string)file_get_contents($f, false, null, $from[$i]) : '';
    }
    $read = [];
    foreach (is_file($nodeDir . '/calls') ? file($nodeDir . '/calls', FILE_IGNORE_NEW_LINES) : [] as $line) {
        if (str_starts_with($line, 'getblock ')) {
            $read[] = (int)substr($line, 9);
        }
    }

    return $out;
};
$param = static fn(string $p): ?int => $db->query("SELECT value FROM params WHERE param = '$p'")->fetch_row()[0] ?? null;
$place = static fn(): array => [$param('prescan_block'), $param('prescan_base'), $param('prescan_hash32')];
$hash32 = static fn(string $block): int => (int)hexdec(substr(hash('sha256', 'block ' . $block), -8));
$noError = static fn(string $log): bool => !str_contains($log, 'Error') && !str_contains($log, 'Exception');
$domains = static fn(): array => array_column($db->query('SELECT domain_name FROM domains ORDER BY domain_name')->fetch_all(), 0);

try {
    section('from the last checkpoint up to the first command');
    $log = $run();
    check($noError($log), 'the run ends without an error');
    check($place() === [1149, 1, $hash32('1149')] && $param('last_processed_coin_block') === 1,
        'the place: block 1149 (and its hash), reached from block 1; the last processed block not moved');
    check(str_contains($log, 'Holding at block 1149: block 1150 carries a command (REG aaa.krgn, tx ' . $txAaa . ')'),
        'held before block 1150, its command named');
    check($read !== [] && min($read) === 2 && count(array_unique($read)) === count($read) &&
        array_diff(range(2, 1150), $read) === [], 'each block from 2 read once');
    check($db->query('SELECT COUNT(*) FROM domains')->fetch_row()[0] === 0, 'nothing carried out');

    section('a run with nothing new: the place holds');
    // The anchored root /v1.0/info caches (see ANCHORED_ROOT_CACHE_FILE).
    $rootCache = $idx . '/resources/api_anchored_root_cache.txt';
    file_put_contents($rootCache, str_repeat('0', 64));
    $log = $run();
    check($noError($log) && $place() === [1149, 1, $hash32('1149')], 'the same place');
    check($read === [1150], 'only the block with the command read again');
    check(file_exists($rootCache), 'no checkpoint stored: the root /v1.0/info cached kept');

    section('the place at the end of the pre-scan: nothing read');
    $setNode(['tip' => 1249]);
    $log = $run();
    check($noError($log) && $read === [] && $place() === [1149, 1, $hash32('1149')], 'no block read, the same place');
    $setNode(['tip' => 1500]);

    section('a wrong answer of the node: the place as it was');
    foreach ([
        ['getblockhash 1149', ['result' => 7], 'Got wrong \'getblockhash\' response: 7'],
        ['getblockcount -', ['result' => 'x'], 'Got wrong \'getblockcount\' response: "x"'],
        ['getbestchainlock -', ['result' => 'x'], 'Got wrong \'getbestchainlock\' response: "x"'],
        // Any error but "Unable to find any ChainLock" is the node's fault
        ['getbestchainlock -', ['error' => ['code' => -32603, 'message' => 'Quorum not found']], 'Quorum not found'],
    ] as [$call, $answer, $message]) {
        $setNode(['bad' => [$call => $answer]]);
        $log = $run();
        check(str_contains($log, $message) && $read === [] && $place() === [1149, 1, $hash32('1149')],
            explode(' ', $call)[0] . ' answered ' . json_encode($answer) . ': refused, nothing read, the same place');
    }
    $setNode(['bad' => []]);

    section('a place past the node\'s tip: not used');
    $setNode(['tip' => 1120]);
    $log = $run();
    check($noError($log) && $read === range(2, 1020) && $place() === [1020, 1, $hash32('1020')],
        'pre-scanned again from block 2, up to COIN_MAX_REORG_DEPTH below the tip the node has');
    $setNode(['tip' => 1500]);
    $log = $run();
    check($noError($log) && min($read) === 1021 && $place() === [1149, 1, $hash32('1149')],
        'then on from there, up to the command once the node has it again');

    section('a checkpoint before the place: nothing to scan');
    // The anchored root /v1.0/info cached before checkpoint 1 came: a root it would set the state the
    // sync moves to against, for up to ANCHOR_CACHE_TTL_SEC.
    file_put_contents($rootCache, str_repeat('0', 64));
    $anchor(1);
    $log = $run();
    check($noError($log), 'the run ends without an error');
    check(!file_exists($rootCache), 'checkpoint 1 stored: the anchored root /v1.0/info cached dropped');
    check($param('last_processed_coin_block') === 1100 && $place() === [1149, 1100, $hash32('1149')],
        'checkpoint 1100 synced; the place holds on top of it');
    check(str_contains($log, 'No block to scan up to the checkpoint at block 1100: the pre-scan found no command in blocks 2 to 1149') &&
        str_contains($log, 'New SMT root validated: ' . hash('sha256', 'root1')), 'nothing scanned, the root as anchored');
    check($read === [1150], 'no block up to the place read again');

    section('a checkpoint past the place: the rest of its range scanned; a ChainLock below the depth');
    $setNode(['chainlock' => 1300]);
    $anchor(2);
    $log = $run();
    check($noError($log), 'the run ends without an error');
    check(str_contains($log, 'Scanning from block 1150: the pre-scan found no command in blocks 1101 to 1149') &&
        str_contains($log, 'New SMT root validated: ' . hash('sha256', 'root2')), 'scanned from block 1150');
    check($db->query('SELECT domain_name, created_block_id FROM domains ORDER BY domain_name')->fetch_all() ===
        [['aaa.krgn', 1150], ['bbb.krgn', 1190]] && $param('last_processed_coin_block') === 1200,
        'both REGs carried out; checkpoint 1200 synced');
    check($place() === [1400, 1200, $hash32('1400')],
        'then pre-scanned from 1200 to 1400, COIN_MAX_REORG_DEPTH below the tip: further than the ChainLock at 1300');
    check(min($read) === 1150 && max($read) === 1400, 'blocks 1150 to 1400 read, none past the pre-scan\'s end');

    section('the block hashes of the history rows (fillBlockHashes())');
    $hashes = static fn(): array => $db->query('SELECT domain_name, domain_block_id, domain_block_hash FROM domains_history
        ORDER BY domain_block_id')->fetch_all();
    check($hashes() === [['aaa.krgn', 1150, hash('sha256', 'block 1150')], ['bbb.krgn', 1190, hash('sha256', 'block 1190')]],
        'the sync writes each row with the hash of its block');
    // The rows of a node set up before 1.5.0: no hash. And one fewer than COIN_MAX_REORG_DEPTH blocks
    // below the node's tip, whose block may yet be reorganised away (the ChainLock at 1300 does not
    // matter here: only the depth does).
    $db->query("UPDATE domains_history SET domain_block_hash = ''");
    $db->query("INSERT INTO domains_history (domain_name, domain_block_id, domain_ts, target_address, owner_pubkey, domain_tx, op,
        nonce, price) VALUES ('young.krgn', 1450, 1, '" . address(0) . "', '" . $A['pub'] . "', '" . hash('sha256', 'tx young') . "',
        'REG', 1, 0)");
    $setNode(['bad' => ['getblockhash 1190' => ['result' => 7]]]);
    $log = $run();
    check(str_contains($log, 'Got wrong \'getblockhash\' response: 7') && $hashes() === [['aaa.krgn', 1150, ''], ['bbb.krgn', 1190, ''],
        ['young.krgn', 1450, '']], 'a wrong hash of the node for one block: refused, and none filled in');
    $setNode(['bad' => []]);
    $log = $run();
    check($noError($log) && str_contains($log, 'The block hash of 2 block(s) filled in'), 'filled in by the next run, and told');
    check($hashes() === [['aaa.krgn', 1150, hash('sha256', 'block 1150')], ['bbb.krgn', 1190, hash('sha256', 'block 1190')],
        ['young.krgn', 1450, '']], 'blocks 1150 and 1190; not block 1450, less than COIN_MAX_REORG_DEPTH below the tip');
    $log = $run();
    check($noError($log) && !str_contains($log, 'block(s) filled in'), 'the run after it: nothing to fill in yet');
    $db->query("DELETE FROM domains_history WHERE domain_name = 'young.krgn'");
    check($place() === [1400, 1200, $hash32('1400')] && $param('last_processed_coin_block') === 1200, 'the sync as it was');

    section('the node reorganised below the place (above the ChainLock)');
    $setNode(['fork' => 1350, 'branch' => 'b']);
    $log = $run();
    check(str_contains($log, 'The node has another block 1400 than the one the pre-scan reached (' . hash('sha256', 'block 1400 b') .
        ' now): the chain was reorganised below it. The pre-scan starts again from block 1201.'), 'told');
    check($place() === [1400, 1200, $hash32('1400 b')] && min($read) === 1201, 'pre-scanned again from 1201, on the new branch');

    section('a ChainLock past the depth: the pre-scan goes up to it');
    $setNode(['chainlock' => 1490]);
    $log = $run();
    check($noError($log), 'the run ends without an error');
    check($place() === [1490, 1200, $hash32('1490 b')], 'pre-scanned up to the ChainLock at 1490, 10 blocks below the tip');
    check(min($read) === 1401 && max($read) === 1490, 'blocks 1401 to 1490 read');

    section('a ChainLock the node\'s chain does not hold: the depth instead');
    $setNode(['tip' => 1600, 'chainlock' => 1700]);
    $log = $run();
    check($noError($log) && $place() === [1500, 1200, $hash32('1500 b')], 'past the tip: up to 1500');
    $setNode(['tip' => 1700, 'chainlock' => 1690, 'chainlock_known' => false]);
    $log = $run();
    check($noError($log) && $place() === [1600, 1200, $hash32('1600 b')], 'a block the node does not have: up to 1600');
    $setNode(['tip' => 1800, 'chainlock' => 1790, 'chainlock_known' => true, 'chainlock_hash' => hash('sha256', 'another block 1790')]);
    $log = $run();
    check($noError($log) && $place() === [1700, 1200, $hash32('1700 b')], 'another block than the node\'s: up to 1700');
    check(max($read) === 1700, 'no block past the depth read');
    $setNode(['chainlock' => null, 'chainlock_known' => null, 'chainlock_hash' => null]);

    section('a run that breaks off: the blocks before it kept');
    $setNode(['tip' => 1900, 'bad' => ['getblock 1750' => ['error' => ['code' => -1, 'message' => 'Block not available (pruned data)']]]]);
    $log = $run();
    check(str_contains($log, 'getblock ' . hash('sha256', 'block 1750 b') . ' (block 1750): Block not available (pruned data) (-1)') &&
        $place() === [1749, 1200, $hash32('1749 b')], 'the node\'s error told; the place at block 1749, the last scanned');
    $setNode(['bad' => []]);
    $log = $run();
    check($noError($log) && min($read) === 1750 && $place() === [1800, 1200, $hash32('1800 b')], 'the next run goes on from block 1750');

    section('PRESCAN_MAX_SEC = 0: one request a run');
    file_put_contents($config, "const PRESCAN_MAX_SEC = 0;\n", FILE_APPEND);
    $setNode(['tip' => 4700]);
    $places = [];
    $reads = [];
    for ($i = 0; $i < 3; $i++) {
        $log = $run();
        $places[] = $param('prescan_block');
        $reads[] = $read;
    }
    check($noError($log) && $places === [1801, 1802, 1803] && $reads === [[1801], [1802], [1803]],
        'a block a run: the first request of a scan reads one');
    file_put_contents($config, str_replace("const PRESCAN_MAX_SEC = 0;\n", '', (string)file_get_contents($config)));
    $log = $run();
    check($noError($log) && $read === range(1804, 4600) && $place() === [4600, 1200, $hash32('4600 b')],
        'without it, the rest up to block 4600 in one run');

    section('a root check that fails on a range begun past the place');
    // ccc.krgn lies below the place - as if the pre-scan had refused it, or not seen it - and
    // ddd.krgn past it, at the block of the checkpoint. The fake rr-proxy keeps root2 for now.
    $setNode(['commands' => $node['commands'] + [4450 => [$reg('ccc.krgn', hash('sha256', 'tx ccc'))],
        4650 => [$reg('ddd.krgn', hash('sha256', 'tx ddd'))]]]);
    $root3 = hash('sha256', 'root3');
    $mismatch = 'SMT root verification failed. Expected: ' . $root3 . ', got: ' . hash('sha256', 'root2');
    $anchor(3, ['heights' => [3 => 4650]], hash('sha256', 'root2'));
    $log = $run();
    check(str_contains($log, $mismatch . '. The range was scanned from block 4601, not from its checkpoint at block 1200: ' .
        'the next run scans it whole') && !str_contains($log, 'FATAL') && $read === range(4601, 4650),
        'an error, not a FATAL one: the range was scanned from block 4601');
    check(str_contains($log, 'domain_name: ddd.krgn') && $domains() === ['aaa.krgn', 'bbb.krgn'],
        'ddd.krgn was carried out, and rolled back with the range');
    check($place() === [null, null, null] && $param('last_processed_coin_block') === 1200,
        'the place dropped; the last processed block at the checkpoint');
    $log = $run();
    check(min($read) === 1201 && max($read) === 4650 && str_contains($log, 'FATAL Error') && str_contains($log, $mismatch) &&
        !str_contains($log, 'not from its checkpoint'), 'the next run scans the range whole: then the error is FATAL');
    check($domains() === ['aaa.krgn', 'bbb.krgn'] && $param('last_processed_coin_block') === 1200 && $place() === [null, null, null],
        'nothing carried out, the last processed block as it was');
    file_put_contents($rootFile, $root3);
    $log = $run();
    check($noError($log) && str_contains($log, 'New SMT root validated: ' . $root3) &&
        $domains() === ['aaa.krgn', 'bbb.krgn', 'ccc.krgn', 'ddd.krgn'] && $param('last_processed_coin_block') === 4650,
        'once the root is right, the range synced with both REGs');

    section('a new epoch: the place dropped');
    $setNode(['tip' => 4850]);
    $log = $run();
    check($noError($log) && $place() === [4750, 4650, $hash32('4750 b')], 'pre-scanned to block 4750');
    file_put_contents($config, str_replace("'expected_epoch' => " . EXPECTED, "'expected_epoch' => " . (EXPECTED + 1),
        (string)file_get_contents($config)));
    $anchor(3, ['epoch' => EXPECTED + 1]);
    $log = $run();
    check($noError($log) && $param('state_epoch') === EXPECTED + 1 && $read === range(4651, 4750) &&
        $place() === [4750, 4650, $hash32('4750 b')], 'the blocks past the checkpoint pre-scanned again, by the new epoch');

    section('the progress lines of a range begun past the place');
    file_put_contents($config, "const SYNC_PROGRESS_SAVE_SEC = 0;\nconst SYNC_PROGRESS_LOG_SEC = 0;\n", FILE_APPEND);
    $setNode(['tip' => 4950, 'commands' => $node['commands'] + [4800 => [$reg('eee.krgn', hash('sha256', 'tx eee'))],
        4810 => [$reg('fff.krgn', hash('sha256', 'tx fff'))]]]);
    $log = $run();
    check($noError($log) && $place() === [4799, 4650, $hash32('4799 b')] &&
        str_contains($log, 'Pre-scanned through block 4751 of 4850 ('), 'pre-scanned to block 4799, the lines logged');
    $anchor(4, ['heights' => [3 => 4650, 4 => 4810]]);
    $log = $run();
    check($noError($log) && str_contains($log, 'Scanning from block 4800: the pre-scan found no command in blocks 4651 to 4799') &&
        $domains() === ['aaa.krgn', 'bbb.krgn', 'ccc.krgn', 'ddd.krgn', 'eee.krgn', 'fff.krgn'], 'synced from block 4800');
    check(preg_match('~Scanned through block 4800 of 4810 \(([0-9.]+) blocks/s\)~', $log, $m) === 1 && (float)$m[1] <= 1.0,
        'the first line counts block 4800 alone, not the blocks the pre-scan read');

    section('two checkpoints synced in one run, the place between them');
    $setNode(['tip' => 5100, 'commands' => $node['commands'] + [4900 => [$reg('ggg.krgn', hash('sha256', 'tx ggg'))]]]);
    $log = $run();
    check($noError($log) && $place() === [4899, 4810, $hash32('4899 b')], 'pre-scanned to block 4899, before ggg.krgn');
    // Checkpoint 5 at block 4860, before the place, and checkpoint 6 at block 4900, past it. The fake
    // rr-proxy gives the root of each in turn: as for checkpoint 1100 above, the range of the first
    // carries no command here.
    $anchor(6, ['heights' => [3 => 4650, 4 => 4810, 5 => 4860, 6 => 4900]],
        hash('sha256', 'root5') . "\n" . hash('sha256', 'root6'));
    $log = $run();
    check($noError($log) &&
        str_contains($log, 'No block to scan up to the checkpoint at block 4860: the pre-scan found no command in blocks 4811 to 4899') &&
        str_contains($log, 'Scanning from block 4900: the pre-scan found no command in blocks 4861 to 4899'),
        'checkpoint 4860: nothing to scan; then checkpoint 4900 scanned from block 4900, the place held on top of 4860');
    check(str_contains($log, 'New SMT root validated: ' . hash('sha256', 'root5')) &&
        str_contains($log, 'New SMT root validated: ' . hash('sha256', 'root6')) && $param('last_processed_coin_block') === 4900 &&
        $domains() === ['aaa.krgn', 'bbb.krgn', 'ccc.krgn', 'ddd.krgn', 'eee.krgn', 'fff.krgn', 'ggg.krgn'],
        'both checkpoints synced, ggg.krgn carried out');
    check($read === range(4900, 5000) && $place() === [5000, 4900, $hash32('5000 b')],
        'block 4900 read once, by the sync; then pre-scanned on to block 5000');

    section('a node that does not follow the chain: no pre-scan');
    $before = $place();
    $setNode(['tip' => 5200, 'stale' => true]);
    $log = $run();
    check($read === [] && $before[0] === 5000 && $place() === $before, 'no block read, the place as it was');
    $setNode(['stale' => false]);

    section('PreScan::run() without the last processed block: refused');
    $db->query("DELETE FROM params WHERE param = 'last_processed_coin_block'");
    file_put_contents($tmp . '/prescan-run.php', '<?php declare(strict_types=1);' . "\n" .
        'require $argv[1] . \'/vendor/autoload.php\'; require $argv[1] . \'/config.php\'; require $argv[1] . \'/include/functions.php\';' . "\n" .
        'try { Indexer\\PreScan::run(new Denpa\\Bitcoin\\Client(RPC_CONFIG), new Indexer\\Database(), $argv[1] . \'/resources/sync.lock\'); echo "no error"; }' . "\n" .
        'catch (RuntimeException $e) { echo $e->getCode(), \' \', $e->getMessage(); }' . "\n");
    $out = [];
    exec('php ' . escapeshellarg($tmp . '/prescan-run.php') . ' ' . escapeshellarg($idx) . ' 2>&1', $out);
    check(implode("\n", $out) === INT_EXC_FATAL . ' The last processed block is absent in "params" table',
        'a FATAL error');
    $db->query("INSERT INTO params (param, value) VALUES ('last_processed_coin_block', 4900)");
} finally {
    foreach ($procs as $p) {
        stopProcess($p);
    }
}

done();
