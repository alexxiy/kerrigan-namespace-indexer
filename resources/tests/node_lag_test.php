<?php declare(strict_types=1);

// Whether the coin node follows the chain (nodeLag()), asked of a fake node (fake_node.php): no
// peers, still syncing, its newest block too old, and the answers no Kerrigan Core gives, which are
// FATAL. And what the sync does with the answer (watchNodeLag()), on the database of run.sh: logged
// on every run, the admin told once it has lasted INDEXER_NODE_ALERT_SEC, again every
// SYNC_STALL_REMIND_SEC, and once more when the node follows the chain again; held in params.
// Telegram is not configured, so being told shows only as PARAM_NODE_LAG_TOLD.

require __DIR__ . '/bootstrap.php';
require BASE . '/include/functions.php';

use Denpa\Bitcoin\Client as RpcClient;
use Indexer\Database;

const DEBUG = true;
const INDEXER_NODE_ALERT_SEC = 900;
const SYNC_STALL_REMIND_SEC = 21600;
const PARAM_NODE_LAG_SINCE = 'node_lag_since';
const PARAM_NODE_LAG_TOLD = 'node_lag_told';
const NOTIFY_TYPE = '';
const NOTIFY_TG_BOT_KEY = '';
const NOTIFY_TG_USER_ID = '';
const PORT = 18632;
const STALE_SEC = 1200;

$dir = WORKLOGS_PATH . '/fnode-lag';
@mkdir($dir);
$node = spawn(['php', '-S', '127.0.0.1:' . PORT, __DIR__ . '/fake_node.php'],
    ['FAKENODE_DIR' => $dir, 'FAKENODE_WALLET' => INCOME_WALLET]);
usleep(800000);
$rpc = new RpcClient(['scheme' => 'http', 'host' => '127.0.0.1', 'port' => PORT, 'user' => 'x', 'pass' => 'x', 'timeout' => 5]);
$nodeState = static fn(array $state) => file_put_contents($dir . '/state.json', json_encode($state + ['tip' => 1000]));
/** nodeLag() of the node in $state, or the code and message of what it threw. */
$lag = static function (array $state) use ($nodeState, $rpc): ?string {
    $nodeState($state);
    try {
        return nodeLag($rpc, STALE_SEC);
    } catch (RuntimeException $e) {
        return $e->getCode() . ' ' . $e->getMessage();
    }
};
$newest = 'its newest block, #1000, is from ';

$db = new Database();
$param = static fn(string $p): ?int => getParams([$p], $db)[$p] ?? null;
$logs = [WORKLOGS_PATH . '/' . PROJECT_NAME . '-indexer.error.log', WORKLOGS_PATH . '/' . PROJECT_NAME . '-indexer.debug.log'];
/** watchNodeLag($lag): what it wrote to the error log, then to the debug log. */
$watch = static function (?string $lag) use ($db, $logs): string {
    foreach ($logs as $f) {
        file_put_contents($f, '');
    }
    watchNodeLag($lag, $db);

    return implode('', array_map(static fn(string $f): string => (string)file_get_contents($f), $logs));
};

try {
    section('nodeLag()');
    check($lag([]) === null, 'a node that follows the chain: null');
    $said = $lag(['bad' => ['getconnectioncount -' => ['result' => 0]]]);
    check(str_starts_with((string)$said, 'The node has no peers: ' . $newest) && str_ends_with((string)$said, ' UTC, 0 min ago.'),
        'no peers (' . $said . ')');
    $said = $lag(['bad' => ['mnsync -' => ['result' => ['AssetID' => 1, 'AssetName' => 'MASTERNODE_SYNC_BLOCKCHAIN', 'IsSynced' => false]]]]);
    check(str_starts_with((string)$said, 'The node is still syncing (mnsync AssetID 1): ' . $newest) &&
        str_ends_with((string)$said, ', with 8 peer(s).'), 'still syncing (' . $said . ')');
    $said = $lag(['stale' => true]);
    check(str_starts_with((string)$said, 'The node is behind: ' . $newest) &&
        str_ends_with((string)$said, ' (more than 20 min), with 8 peer(s). Is the server\'s clock right?'), 'behind (' . $said . ')');
    check($lag(['bad' => ['getconnectioncount -' => ['result' => -1]]]) === '-99 Something is wrong with getconnectioncount: -1',
        'a negative peer count: FATAL');
    check($lag(['bad' => ['getblockheader -' => ['result' => ['hash' => 'x', 'height' => 1000, 'time' => time()]]]]) ===
        '-99 Something is wrong with getblockheader of the best block "' . hash('sha256', 'block 1000') . '"',
        'the header of another block: FATAL');

    section('watchNodeLag()');
    check($watch(null) === '' && $param(PARAM_NODE_LAG_SINCE) === null, 'following the chain, as before: nothing');
    $said = $watch('Lagging.');
    $since = $param(PARAM_NODE_LAG_SINCE);
    check(str_contains($said, 'Node: Lagging.') && abs($since - time()) <= 1 && $param(PARAM_NODE_LAG_TOLD) === null,
        'the first run that finds it: logged, since now, not told yet');
    check(str_contains($watch('Lagging.'), 'Node: Lagging.') && $param(PARAM_NODE_LAG_SINCE) === $since &&
        $param(PARAM_NODE_LAG_TOLD) === null, 'the next run: logged again, nothing else');
    setParams([PARAM_NODE_LAG_SINCE => $since - INDEXER_NODE_ALERT_SEC], $db);
    $watch('Lagging.');
    $told = $param(PARAM_NODE_LAG_TOLD);
    check($told !== null && abs($told - time()) <= 1, 'INDEXER_NODE_ALERT_SEC later: told');
    setParams([PARAM_NODE_LAG_TOLD => $told - 100], $db);
    $watch('Lagging.');
    check($param(PARAM_NODE_LAG_TOLD) === $told - 100, 'told 100 s ago: held');
    setParams([PARAM_NODE_LAG_TOLD => $told - SYNC_STALL_REMIND_SEC], $db);
    $watch('Lagging.');
    check(abs($param(PARAM_NODE_LAG_TOLD) - time()) <= 1, 'SYNC_STALL_REMIND_SEC later: told again');
    $said = $watch(null);
    check(str_contains($said, 'Node: The Kerrigan node follows the chain again, after 15 min.') &&
        $param(PARAM_NODE_LAG_SINCE) === null && $param(PARAM_NODE_LAG_TOLD) === null, 'following again: told, the params removed');
    $watch('Lagging.');
    $said = $watch(null);
    check(!str_contains($said, 'follows the chain again') && $param(PARAM_NODE_LAG_SINCE) === null,
        'a lag never told: removed without a word');
} finally {
    stopProcess($node);
}

done();
