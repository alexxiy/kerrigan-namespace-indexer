<?php declare(strict_types=1);

// php -S router: a fake Kerrigan Core JSON-RPC that follows the chain and holds INCOME_WALLET
// (FAKENODE_WALLET), and serves its blocks: one call at a time, or a JSON array of calls in one
// request (a batch), as Kerrigan Core does. Its tip is made just now (getblockheader), the rest of
// the blocks at fixed times.
//
// Its chain is FAKENODE_TIP blocks long and carries no command. With FAKENODE_DIR, it is read from
// $FAKENODE_DIR/state.json on every request instead, and every call is logged to
// $FAKENODE_DIR/calls, one line each: "<method> <block height, or txid>" (`?` for a hash it does not
// have), the method of a getblock at verbosity 1 (the block's size and txids only) written
// "getblock/1". Every block is 1000 bytes. state.json:
//   tip (int); fork (int) and branch (string): from block `fork` on, the blocks of another branch,
//   named by `branch`; stale (bool): the tip was made long ago; chainlock (int): the block of the
//   best ChainLock (none without it), which getbestchainlock names by the node's hash of it, as a
//   block the node has - chainlock_hash (string) and chainlock_known (bool) say otherwise;
//   commands: block height => list of {txid, memo, amount}, each a shielded payment to the wallet,
//   which z_viewtransaction answers. Any other shielded transaction is not the wallet's (-5).
//   bad: "<method> <what the call log writes of its arg>" => {result} or {error: {code, message}},
//   the answer to that call instead.
// The hash of a block is that of "block <height>", with " <branch>" from `fork` on.
// Used by epoch_gate_test.php, prescan_test.php and node_lag_test.php.

$dir = getenv('FAKENODE_DIR') ?: null;
$state = $dir !== null ? json_decode((string)file_get_contents($dir . '/state.json'), true) : [];
$tip = (int)($state['tip'] ?? getenv('FAKENODE_TIP'));

$hashOf = static function (int $height) use ($state): string {
    $onBranch = isset($state['fork']) && $height >= $state['fork'];
    return hash('sha256', 'block ' . $height . ($onBranch ? ' ' . $state['branch'] : ''));
};
// hash => height, for the blocks a call names by hash
$heights = null;
$heightOf = static function (string $hash) use (&$heights, $tip, $hashOf): ?int {
    if ($heights === null) {
        $heights = [];
        for ($h = 0; $h <= $tip; $h++) {
            $heights[$hashOf($h)] = $h;
        }
    }
    return $heights[$hash] ?? null;
};
// The time of a block below the tip: fixed, a minute apart.
$timeOf = static fn(int $height): int => 1780000000 + 60 * $height;

$calls = [];
$answer = static function (array $req) use (&$calls, $state, $tip, $hashOf, $heightOf, $timeOf): array {
    $method = $req['method'] ?? '';
    $params = $req['params'] ?? [];
    $commands = $state['commands'] ?? [];
    $result = null;
    $error = null;
    $logged = '-';
    switch ($method) {
        case 'mnsync':
            $result = ['AssetID' => 999, 'AssetName' => 'MASTERNODE_SYNC_FINISHED', 'AssetStartTime' => time() - 3600,
                'Attempt' => 0, 'IsBlockchainSynced' => true, 'IsSynced' => true];
            break;
        case 'getindexinfo':
            $result = ['txindex' => ['synced' => true, 'best_block_height' => $tip]];
            break;
        case 'z_listaddresses':
            $result = [['address' => getenv('FAKENODE_WALLET'), 'spendable' => false]];
            break;
        case 'getbestchainlock':
            if (!isset($state['chainlock'])) {
                $error = ['code' => -32603, 'message' => 'Unable to find any ChainLock'];
                break;
            }
            $result = ['blockhash' => $state['chainlock_hash'] ?? $hashOf($state['chainlock']), 'height' => $state['chainlock'],
                'signature' => str_repeat('ab', 96), 'known_block' => $state['chainlock_known'] ?? true, 'hex' => 'x'];
            break;
        case 'getconnectioncount':
            $result = 8;
            break;
        case 'getblockcount':
            $result = $tip;
            break;
        case 'getbestblockhash':
            $result = $hashOf($tip);
            break;
        case 'getblockheader':
            $result = ['hash' => $hashOf($tip), 'height' => $tip, 'confirmations' => 1,
                'time' => empty($state['stale']) ? time() : time() - 100000];
            break;
        case 'getblockhash':
            $logged = (string)json_encode($params[0] ?? null);
            if (!is_int($params[0] ?? null) || $params[0] < 0 || $params[0] > $tip) {
                $error = ['code' => -8, 'message' => 'Block height out of range'];
            } else {
                $result = $hashOf($params[0]);
            }
            break;
        case 'getblock':
            if (($params[1] ?? 1) !== 2) {
                $method = 'getblock/1';
            }
            $height = $heightOf((string)($params[0] ?? ''));
            $logged = $height === null ? '?' : (string)$height;
            if ($height === null) {
                $error = ['code' => -5, 'message' => 'Block not found'];
                break;
            }
            $tx = [['txid' => hash('sha256', 'coinbase ' . $params[0])]];
            foreach ($commands[$height] ?? [] as $command) {
                $tx[] = ['txid' => $command['txid'], 'saplingTx' => ['vOutputDescriptions' => [['cmu' => 'x']]]];
            }
            if ($method === 'getblock/1') {
                $tx = array_column($tx, 'txid');
            }
            $result = ['hash' => $params[0], 'height' => $height, 'confirmations' => $tip - $height + 1, 'size' => 1000,
                    'time' => $timeOf($height), 'tx' => $tx, 'chainlock' => $height <= ($state['chainlock'] ?? -1)]
                + ($height > 0 ? ['previousblockhash' => $hashOf($height - 1)] : [])
                + ($height < $tip ? ['nextblockhash' => $hashOf($height + 1)] : []);
            break;
        case 'z_viewtransaction':
            $logged = (string)($params[0] ?? '');
            $error = ['code' => -5, 'message' => 'The transaction has no Sapling spends or outputs this wallet can read'];
            foreach ($commands as $list) {
                foreach ($list as $command) {
                    if ($command['txid'] === ($params[0] ?? null)) {
                        $result = ['txid' => $command['txid'], 'outputs' => [['output' => 0, 'address' => getenv('FAKENODE_WALLET'),
                            'memoStr' => $command['memo'], 'valueSat' => $command['amount']]]];
                        $error = null;
                        break 2;
                    }
                }
            }
            break;
        default:
            $error = ['code' => -32601, 'message' => 'Method not found'];
    }
    $bad = $state['bad'][$method . ' ' . $logged] ?? null;
    if ($bad !== null) {
        [$result, $error] = [$bad['result'] ?? null, $bad['error'] ?? null];
    }
    $calls[] = $method . ' ' . $logged;

    return ['result' => $error === null ? $result : null, 'error' => $error, 'id' => $req['id'] ?? null];
};

$req = json_decode((string)file_get_contents('php://input'), true);
$out = is_array($req) && array_is_list($req) && $req !== [] ? array_map($answer, $req) : $answer(is_array($req) ? $req : []);
if ($dir !== null) {
    file_put_contents($dir . '/calls', implode("\n", $calls) . "\n", FILE_APPEND);
}
header('Content-Type: application/json');
echo json_encode($out);
