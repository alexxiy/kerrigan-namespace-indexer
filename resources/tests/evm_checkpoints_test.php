<?php declare(strict_types=1);

// Evm's checkpoint reads against a fake anchor endpoint (fake_anchor.php), on the database of run.sh
// (rpc_list): getCheckpointsFrom() in two JSON-RPC batch requests, rootAt then verifyRootValidity,
// up to the first index that is not on the chain - past the tip, a root a rollback disavowed, or a
// zero root anywhere but at idx 0 (isUnwrittenSlot()) - its answers matched by id; an endpoint
// that does not answer a batch as asked read one index at a time instead, with the same result,
// and the fallback logged; one that answers nothing failing as an RPC fault. getCheckpointAt()
// the same, one index. A tipIndex, a checkpoint's height or a block number out of the range it can
// have: an RPC fault (EvmRpcException, on which discovery rotates the endpoint), not a number.
// Every read at the block pinReadBlock() fixed.

require __DIR__ . '/bootstrap.php';
require BASE . '/include/functions.php';

use Indexer\Database;
use Indexer\Evm;
use Indexer\EvmRpcException;

const DEBUG = true;
const EVM_THROTTLING = 0;
const SMT_GENESIS_ROOT = '0000000000000000000000000000000000000000000000000000000000000000';
const PORT = 18631;

$dir = WORKLOGS_PATH . '/fanchor-checkpoints';
@mkdir($dir);
$anchor = spawn(['php', '-S', '127.0.0.1:' . PORT, __DIR__ . '/fake_anchor.php'], ['FANCHOR_DIR' => $dir,
    'FANCHOR_VENDOR' => BASE . '/vendor', 'FANCHOR_ABI' => BASE . '/resources/evm-anchor.abi']);
usleep(800000);

$db = new Database();
$db->doPlainQuery('DELETE FROM `rpc_list`');
$db->doPlainQuery("INSERT INTO `rpc_list` (`chain_id`, `rpc_url`, `issue_ts`) VALUES (56, 'http://127.0.0.1:" . PORT . "/', 1)");
$network = ['chain_id' => 56, 'contract_address' => '0x' . str_repeat('ab', 20), 'abi' => BASE . '/resources/evm-anchor.abi'];
$debugLog = WORKLOGS_PATH . '/' . PROJECT_NAME . '-indexer.debug.log';

/** The anchor's state (tip 3 unless given), its call log and the debug log emptied. */
$anchorState = static function (array $state) use ($dir, $debugLog): void {
    file_put_contents($dir . '/state.json', json_encode($state + ['tip' => 3, 'epoch' => 1]));
    file_put_contents($dir . '/calls', '');
    file_put_contents($debugLog, '');
};
$calls = static fn(): array => file($dir . '/calls', FILE_IGNORE_NEW_LINES);
$logged = static fn(): string => (string)file_get_contents($debugLog);
/** The checkpoints of the fake anchor's defaults: idx 0 genesis, then sha256 of "root<idx>" at block 1000 + 100 * idx. */
$expected = static fn(int ...$idx): array => array_map(static fn(int $i): array => [
    'root' => $i === 0 ? SMT_GENESIS_ROOT : hash('sha256', 'root' . $i), 'block_id' => 1000 + 100 * $i], $idx);
/** The single calls of a read one index at a time: rootAt of an index, then verifyRootValidity of its root, until one is not on the chain. */
$oneByOne = static fn(int $roots, int $valid): array => [
    ...array_merge(...array_fill(0, $valid, ['single rootAt latest', 'single verifyRootValidity latest'])),
    ...array_fill(0, $roots - $valid, 'single rootAt latest')];

try {
    $evm = new Evm($network, $db, 5.0);

    section('getCheckpointsFrom(): two batch requests');
    $anchorState([]);
    check($evm->getCheckpointsFrom(0, 10) === $expected(0, 1, 2, 3), 'idx 0 to the tip 3, genesis at idx 0');
    check($calls() === ['batch 10 rootAt latest', 'batch 4 verifyRootValidity latest'],
        'rootAt of all ten, verifyRootValidity of the four roots on the chain');
    $anchorState([]);
    check($evm->getCheckpointsFrom(2, 1) === $expected(2), 'one from idx 2');
    $anchorState([]);
    check($evm->getCheckpointsFrom(5, 0) === [] && $calls() === [], 'none asked for: no request');
    $anchorState(['batch' => 'reverse']);
    check($evm->getCheckpointsFrom(0, 10) === $expected(0, 1, 2, 3), 'a batch answered in the reverse order: matched by id');

    section('the first index that is not on the chain ends the list');
    $anchorState(['invalid' => [2]]);
    check($evm->getCheckpointsFrom(1, 10) === $expected(1), 'idx 2 disavowed by a rollback: idx 1 alone');
    $anchorState(['roots' => ['2' => SMT_GENESIS_ROOT]]);
    check($evm->getCheckpointsFrom(0, 10) === $expected(0, 1), 'a zero root at idx 2, which verifyRootValidity calls valid: not read as genesis');
    check($calls() === ['batch 10 rootAt latest', 'batch 2 verifyRootValidity latest'], 'and its validity not asked');
    $anchorState(['roots' => ['2' => SMT_GENESIS_ROOT]]);
    check($evm->getCheckpointAt(2) === null && $calls() === ['single rootAt latest'], 'getCheckpointAt(2) the same, with one call');
    $anchorState([]);
    check($evm->getCheckpointAt(0) === $expected(0)[0], 'getCheckpointAt(0): genesis');
    check($evm->getCheckpointAt(4) === null, 'getCheckpointAt() past the tip: null');

    section('a batch not answered as asked: read one index at a time');
    foreach ([
        'unsupported' => 'eth_call rootAt batch: the answer is not a batch',
        'error1' => 'eth_call rootAt batch: no result for entry 1',
        'drop1' => 'eth_call rootAt batch: no result for entry 1',
        'badhex1' => 'eth_call rootAt batch: no result for entry 1',
    ] as $mode => $why) {
        $anchorState(['batch' => $mode]);
        $got = $evm->getCheckpointsFrom(0, 10);
        $first = $calls()[0];
        check($got === $expected(0, 1, 2, 3) && array_slice($calls(), 1) === $oneByOne(5, 4),
            $mode . ': the same checkpoints, after the batch (' . $first . ') one index at a time');
        check(str_contains($logged(), 'Batch read of checkpoints from idx 0 failed (' . $why . '), reading them one at a time'),
            $mode . ': the fallback logged with why');
    }
    $anchorState(['batch' => 'error1', 'invalid' => [2]]);
    check($evm->getCheckpointsFrom(0, 10) === $expected(0, 1) && array_slice($calls(), 1) === $oneByOne(3, 3),
        'one at a time: up to the disavowed idx 2 too');

    section('an endpoint that answers nothing');
    $anchorState(['batch' => 'http500']);
    try {
        $evm->getCheckpointsFrom(0, 10);
        check(false, 'HTTP 500: an RPC fault');
    } catch (EvmRpcException $e) {
        check(str_starts_with($e->getMessage(), 'eth_call rootAt'), 'HTTP 500: an RPC fault (' . str_replace("\n", ' ', $e->getMessage()) . ')');
    }
    check($calls() === ['http500', 'http500'], 'the batch, then the first index alone, and nothing more');

    section('a uint out of the range it can have: an RPC fault, not a number');
    // A tipIndex past PHP_INT_MAX was cast to PHP_INT_MAX, and the + 1 of the count made it a float:
    // a TypeError, on which discovery does not rotate the endpoint. A height past
    // checkpoints.block_id (int unsigned) failed its insert, a database error on every run.
    $fault = static function (callable $read): string {
        try {
            return 'no error: ' . json_encode($read());
        } catch (Throwable $e) {
            return ($e instanceof EvmRpcException ? '' : get_class($e) . ': ') . $e->getMessage();
        }
    };
    $anchorState([]);
    check($evm->getCheckpointCount() === 4, 'tipIndex 3: four checkpoints');
    foreach (['18446744073709551615', (string)PHP_INT_MAX] as $tip) {
        $anchorState(['tip_index' => $tip]);
        check(($got = $fault(fn() => $evm->getCheckpointCount())) === 'eth_call tipIndex: ' . $tip . ' is out of range',
            'tipIndex ' . $tip . ': ' . $got);
    }
    $anchorState(['tip_index' => (string)(PHP_INT_MAX - 1)]);
    check($evm->getCheckpointCount() === PHP_INT_MAX, 'tipIndex PHP_INT_MAX - 1: a count of PHP_INT_MAX');
    $anchorState(['heights' => ['2' => '4294967295']]);
    check($evm->getCheckpointAt(2) === ['root' => hash('sha256', 'root2'), 'block_id' => 4294967295],
        'a height of 4294967295, the most checkpoints.block_id holds: taken');
    foreach (['4294967296', '18446744073709551616'] as $height) {
        $want = 'eth_call verifyRootValidity blockHeight: ' . $height . ' is out of range';
        $anchorState(['heights' => ['2' => $height]]);
        check(($got = $fault(fn() => $evm->getCheckpointAt(2))) === $want, 'getCheckpointAt(2), height ' . $height . ': ' . $got);
        $anchorState(['heights' => ['2' => $height]]);
        check(($got = $fault(fn() => $evm->getCheckpointsFrom(0, 10))) === $want &&
            array_slice($calls(), 2) === [...$oneByOne(2, 2), 'single rootAt latest', 'single verifyRootValidity latest'],
            'getCheckpointsFrom(0, 10), height ' . $height . ' at idx 2: the batch, then one at a time up to it: ' . $got);
    }
    $anchorState(['block_number' => '0x10000000000000000']);
    check(($got = $fault(fn() => $evm->getBlockCount())) === 'eth_blockNumber: 18446744073709551616 is out of range',
        'eth_blockNumber 2^64: ' . $got);
    $anchorState([]);
    check($evm->getBlockCount() === 128, 'eth_blockNumber 0x80: 128');

    section('at the pinned block');
    $anchorState([]);
    check($evm->pinReadBlock() === ['block' => 100, 'mode' => 'finalized'], 'pinned at the finalized block 100');
    check($evm->getCheckpointsFrom(0, 2) === $expected(0, 1) &&
        $calls() === ['single eth_getBlockByNumber -', 'batch 2 rootAt 0x64', 'batch 2 verifyRootValidity 0x64'],
        'both batches read at block 0x64');
    $anchorState(['batch' => 'unsupported']);
    $evm->getCheckpointsFrom(0, 1);
    check(array_slice($calls(), 1) === ['single rootAt 0x64', 'single verifyRootValidity 0x64'], 'one at a time too');
} finally {
    stopProcess($anchor);
    $db->doPlainQuery('DELETE FROM `rpc_list`');
}

done();
