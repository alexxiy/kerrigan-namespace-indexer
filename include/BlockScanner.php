<?php declare(strict_types=1);

namespace Indexer;

use Denpa\Bitcoin\Client as RpcClient;
use Denpa\Bitcoin\Responses\BitcoindResponse;
use Generator;
use RuntimeException;
use Throwable;
use TypeError;

/**
 * Reads a range of blocks and finds the commands the protocol carries out in them: the sync of the
 * indexer, and whatever else has to judge the chain by exactly the same rules.
 *
 * The state each command meets is Protocol's: what Protocol::domainExists() reads, and the domain
 * state it keeps. Every command carried out moves that state on (Protocol::commitDomainState()), so
 * a range is scanned on top of the state as of the block before it, and leaves Protocol holding the
 * state as of its last block. Nothing is written anywhere: what becomes of the commands is the
 * caller's.
 *
 * The node is read in JSON-RPC batches - Kerrigan Core takes a JSON array of calls in one HTTP
 * request and answers each. One request reads up to BATCH_BLOCKS blocks together with the sizes
 * and the hashes of the blocks after them, and one more the shielded transactions of those blocks,
 * when they hold any. A range then costs a request or two for every BATCH_BLOCKS blocks instead of
 * two or more for every block, and over a node far away the time a scan takes is mostly the time
 * those requests travel. The blocks are still judged one at a time, in the order of the chain.
 *
 * blocks() is that reading alone, for a caller that judges the blocks by rules of its own: the
 * registrar, which takes in the payments to it.
 */
final class BlockScanner
{
    // The most blocks one request to the node reads (see the class comment). Their answers are held
    // in memory together until the batch is scanned.
    public const int BATCH_BLOCKS = 50;
    // About how many bytes of blocks one request reads, by the size the node gives of each
    // (getblock's `size`: the block as it is serialized). The answer is several times larger - every
    // transaction comes both decoded and in hex - and the node builds it, and it is read here, in
    // memory whole. So each request also asks for the size of the blocks after its own, up to twice
    // as many (getblock at verbosity 1: a block with only the txids of its transactions), and the
    // next one reads as many of those as fit. A block of no known size - the first of a scan, often
    // all a scan needs: the pre-scan that holds before a command reads only that block again - or
    // one larger on its own, is read alone.
    private const int BATCH_MAX_BLOCK_BYTES = 400_000;
    // The most calls one request carries. Kerrigan Core refuses a batch of more than 1000, and
    // answers one with one reply, built and then read here in memory whole: the shielded
    // transactions of a batch of busy blocks go in requests of this many.
    private const int MAX_BATCH_CALLS = 500;

    /**
     * @param RpcClient $rpc a node whose wallet holds INCOME_WALLET's viewing key
     * @param int $from the first block to scan
     * @param int $to the last block to scan
     * @param callable(int, string, bool): void|null $scanned called once each block is fully scanned,
     *        with the block, its hash, and whether the range has given no command up to it
     * @param string|null $after the hash of block $from - 1, when the caller has it: block $from has to
     *        be built on it
     * @param bool $untilCommand stop at the first command, before carrying it out: it is returned
     *        alone, Protocol's state is left as it was, and its block is not given to $scanned. The
     *        pre-scan (PreScan)
     * @param int|null $stopAt a time() to stop at: once the blocks of a request are scanned at or
     *        past it, the scan returns, and the rest of the range is left unscanned. The blocks of the
     *        first request are always scanned. Only for a caller that goes by what $scanned was given
     *        (the pre-scan): the answer does not tell how far the scan got
     * @return array the commands carried out, in the order the chain holds them: parseCommand()'s
     *         answer with `tx_id`, `block_id`, `block_hash` and `block_time`
     * @throws RuntimeException
     */
    public static function scan(
        RpcClient $rpc,
        int $from,
        int $to,
        ?callable $scanned = null,
        ?string $after = null,
        bool $untilCommand = false,
        ?int $stopAt = null
    ): array {
        $newData = [];
        foreach (self::blocks($rpc, $from, $to, $after, $stopAt) as $block => [$blockHash, $blockData, $views]) {
            foreach ($blockData['tx'] as $oneBlockTx) {
                // Kerrigan carries Sapling in special transactions (type 10,
                // TRANSACTION_SAPLING); getblock shows their payload as `saplingTx`.
                // Only one with shielded outputs can pay a command to INCOME_WALLET.
                if (!self::hasShieldedOutputs($oneBlockTx)) {
                    continue;
                }

                $view = $views[$oneBlockTx['txid']];
                if ($view['error'] !== null) {
                    // A Sapling transaction that pays this wallet nothing and spends none
                    // of its notes: every other user's payment. "No such transaction..."
                    // is NOT skipped: with -txindex (see assertNodeIsGood) a transaction
                    // of a block is always found, so that one is an error.
                    if ($view['error']['code'] === -5 &&
                        $view['error']['message'] === 'The transaction has no Sapling spends or outputs this wallet can read') {
                        continue;
                    }
                    throw new RuntimeException(
                        'z_viewtransaction ' . $oneBlockTx['txid'] . ': ' . $view['error']['message'] .
                        ' (' . $view['error']['code'] . ')'
                    );
                }
                $saplingTxInfo = $view['result'];

                if (!isset($saplingTxInfo['txid'])) {
                    throw new RuntimeException('Failed to get info of shielded TX: ' . $oneBlockTx['txid']);
                }
                // Strict check: Should never happen, just in case
                if ($saplingTxInfo['txid'] !== $oneBlockTx['txid']) {
                    throw new RuntimeException(
                        'Strange txid "' . $saplingTxInfo['txid'] . '" in shielded tx: ' . $oneBlockTx['txid']
                    );
                }

                // Strict check: Should never happen, just in case. z_viewtransaction
                // always lists `outputs`, empty when it could decrypt none of them.
                if (!isset($saplingTxInfo['outputs']) || !is_array($saplingTxInfo['outputs'])) {
                    throw new RuntimeException(
                        'TX "' . $oneBlockTx['txid'] . '" have no outputs list',
                        INT_EXC_FATAL
                    );
                }
                // Only this wallet's own spends were readable: nothing paid to it
                if ($saplingTxInfo['outputs'] === []) {
                    continue;
                }

                // there can't be more than one command in the same tx: the first output
                // carrying a well-formed one decides it, exactly as on the registrar
                // (see Protocol::commandOutput)
                if (($commandOutput = Protocol::commandOutput($saplingTxInfo['outputs'], $blockData['time'])) === null) {
                    continue;
                }
                $txValue = $commandOutput['amount'];

                // The full check, against the domain state this command meets. A refusal
                // here does not send us on to the next output - see commandOutput().
                if (($commandData = Protocol::parseCommand(
                    $commandOutput['memo'],
                    $txValue,
                    $blockData['time']
                )) === []) {
                    continue;
                }

                // ignore TX with wrong coin amount
                if (Protocol::paymentAmountValid($commandData, $txValue) === false) {
                    Protocol::clearDomainState();
                    continue;
                }

                $commandData['tx_id'] = $oneBlockTx['txid'];
                $commandData['block_id'] = $block;
                $commandData['block_hash'] = $blockHash;
                $commandData['block_time'] = $blockData['time'];

                if ($untilCommand) {
                    // Not carried out: the state stays as of the block before this one.
                    Protocol::clearDomainState();
                    return [$commandData];
                }

                Protocol::commitDomainState($commandData['domain_name']);
                $newData[] = $commandData;
            }

            if ($scanned !== null) {
                $scanned($block, $blockHash, $newData === []);
            }
        }

        return $newData;
    }

    /**
     * The blocks $from to $to as the node has them, read in batches (see the class comment) and given
     * one at a time, in the order of the chain: each one the chain holds, with its transactions, and
     * built on the one before it - block $from on $after, when that is given.
     *
     * The blocks of a request are given before the next request is made. One that is not as it
     * should be - refused, not on the chain, built on another block - stops the reading: what
     * stopped it is thrown once the blocks before it are given, and the caller reads the rest
     * again, from the chain as it is then.
     *
     * @param RpcClient $rpc a node whose wallet holds INCOME_WALLET's viewing key
     * @param int $from the first block to read
     * @param int $to the last block to read
     * @param string|null $after the hash of block $from - 1, when the caller has it
     * @param int|null $stopAt a time() to stop at: once the blocks of a request are given at or past
     *        it, no more are read. The blocks of the first request are always given
     * @return Generator<int, array{0: string, 1: array, 2: array<string, array{result: mixed, error: ?array}>}>
     *         block => [its hash, the block as getblock gives it at verbosity 2, txid => the node's
     *         answer to viewshieldtransaction for each transaction of the block with shielded
     *         outputs - and for those of the other blocks of its request]
     * @throws RuntimeException
     */
    public static function blocks(
        RpcClient $rpc,
        int $from,
        int $to,
        ?string $after = null,
        ?int $stopAt = null
    ): Generator {
        if ($from > $to) {
            return;
        }
        // The hash the next block has to be built on. The blocks are read in several requests, so a
        // reorganisation between two reads would otherwise give a range made of two branches.
        $prevHash = $after;
        // block => hash: the blocks to read next, 2 * BATCH_BLOCKS of them ahead (up to $to): those
        // of the next request, and as many after them as it asks the size of
        $hashes = self::blockHashes(
            self::batch($rpc, self::hashCalls($from, min($to, $from + 2 * self::BATCH_BLOCKS - 1))),
            $from
        );
        // block => size: of the blocks to read next whose size the node has given (see
        // BATCH_MAX_BLOCK_BYTES)
        $sizes = [];
        while ($hashes !== []) {
            // block => hash: the blocks this request reads (see BATCH_MAX_BLOCK_BYTES), and those after
            // them it asks the size of. It also reads the hashes after the ones read ahead already, so
            // that 2 * BATCH_BLOCKS are read ahead again.
            $batch = self::nextBatch($hashes, $sizes);
            $hashes = array_slice($hashes, count($batch), null, true);
            $sizes = array_diff_key($sizes, $batch);
            $toSize = array_diff_key(array_slice($hashes, 0, min(self::BATCH_BLOCKS, 2 * count($batch)), true), $sizes);
            $nextFirst = ($hashes === [] ? array_key_last($batch) : array_key_last($hashes)) + 1;
            $answers = self::batch($rpc, [
                ...array_map(static fn(string $hash): array => ['getblock', [$hash, 2]], array_values($batch)),
                ...array_map(static fn(string $hash): array => ['getblock', [$hash, 1]], array_values($toSize)),
                ...self::hashCalls($nextFirst, min($to, array_key_last($batch) + 2 * self::BATCH_BLOCKS)),
            ]);

            // The blocks of the batch as far as each is one the chain holds, built on the one before.
            // What stopped them is thrown once the blocks before it are given: the next run reads
            // the rest again, from the chain as it is then.
            $blocks = [];
            $broken = null;
            $i = 0;
            foreach ($batch as $block => $blockHash) {
                try {
                    $blocks[$block] = self::checkedBlock($answers[$i++], $block, $blockHash, $prevHash);
                } catch (RuntimeException $e) {
                    $broken = $e;
                    break;
                }
                $prevHash = $blockHash;
            }

            // txid => the node's answer to z_viewtransaction
            $views = self::shieldViews($rpc, $blocks);

            foreach ($blocks as $block => $blockData) {
                yield $block => [$batch[$block], $blockData, $views];
            }

            if ($broken !== null) {
                throw $broken;
            }
            $sizes += self::blockSizes(array_slice($answers, count($batch), count($toSize)), array_keys($toSize));
            $hashes += self::blockHashes(array_slice($answers, count($batch) + count($toSize)), $nextFirst);
            if ($stopAt !== null && time() >= $stopAt) {
                return;
            }
        }
    }

    /**
     * The `domains_history` row of a command scan() found carried out: the domain state it leaves,
     * and where it was carried out.
     *
     * @param array $command one of scan()'s answer
     * @return array{domain_name: string, domain_block_id: int, domain_block_hash: string, domain_ts: int,
     *     target_address: string, owner_pubkey: string, domain_tx: string, op: string, nonce: int, price: int}
     */
    public static function historyRow(array $command): array
    {
        return [
            'domain_name' => $command['domain_name'],
            'domain_block_id' => $command['block_id'],
            'domain_block_hash' => $command['block_hash'],
            'domain_ts' => $command['block_time'],
            'target_address' => $command['target_address'],
            'owner_pubkey' => $command['pubkey'],
            'domain_tx' => $command['tx_id'],
            'op' => $command['op'],
            'nonce' => $command['nonce'],
            'price' => $command['price'],
        ];
    }

    /**
     * The hashes the node has now for the blocks at $heights, which need not follow each other:
     * getblockhash for each, sent as batches (see batch()), so a few requests for all of them.
     *
     * @param list<int> $heights
     * @return array<int, string> height => hash, each a block hash as the node writes it
     * @throws RuntimeException
     */
    public static function hashesAt(RpcClient $rpc, array $heights): array
    {
        $answers = self::batch($rpc, array_map(static fn(int $height): array => ['getblockhash', [$height]], $heights));
        $hashes = [];
        foreach (array_values($heights) as $i => $height) {
            $hashes += self::blockHashes([$answers[$i]], $height);
        }

        return $hashes;
    }

    /**
     * The getblockhash calls for the blocks $first to $last (none when $first > $last).
     *
     * @return list<array{0: string, 1: array}>
     */
    private static function hashCalls(int $first, int $last): array
    {
        $calls = [];
        for ($block = $first; $block <= $last; $block++) {
            $calls[] = ['getblockhash', [$block]];
        }

        return $calls;
    }

    /**
     * The hashes in the answers to hashCalls(), each a block hash as the node writes it.
     *
     * @param list<array{result: mixed, error: ?array}> $answers
     * @param int $first the block the first answer is for
     * @return array<int, string> block => hash
     * @throws RuntimeException
     */
    private static function blockHashes(array $answers, int $first): array
    {
        $hashes = [];
        foreach ($answers as $i => $answer) {
            if ($answer['error'] !== null) {
                throw new RuntimeException(
                    'getblockhash ' . ($first + $i) . ': ' . $answer['error']['message'] . ' (' . $answer['error']['code'] . ')'
                );
            }
            $blockHash = $answer['result'];
            if (!is_string($blockHash) || preg_match('/^[0-9a-f]{64}$/D', $blockHash) !== 1) {
                throw new RuntimeException('Got wrong \'getblockhash\' response: ' . json_encode($blockHash));
            }
            $hashes[$first + $i] = $blockHash;
        }

        return $hashes;
    }

    /**
     * The blocks the next request reads: the first of $hashes, and as many after it as fit in
     * BATCH_MAX_BLOCK_BYTES by their size, up to BATCH_BLOCKS. A block of no known size is read
     * alone.
     *
     * @param array<int, string> $hashes block => hash: the blocks to read next, not none
     * @param array<int, int> $sizes block => size: of those whose size the node has given
     * @return array<int, string> block => hash
     */
    private static function nextBatch(array $hashes, array $sizes): array
    {
        $batch = [];
        $bytes = 0;
        foreach ($hashes as $block => $blockHash) {
            $size = $sizes[$block] ?? null;
            if ($batch !== [] &&
                ($size === null || $bytes + $size > self::BATCH_MAX_BLOCK_BYTES || count($batch) === self::BATCH_BLOCKS)) {
                break;
            }
            $batch[$block] = $blockHash;
            if ($size === null) {
                break;
            }
            $bytes += $size;
        }

        return $batch;
    }

    /**
     * The sizes in the answers to getblock at verbosity 1, as far as the node gave them. A size only
     * decides how many blocks a request reads, so a call refused, or answered without one, leaves
     * the size of its block unknown: that block is read alone, and the node's answer for it then
     * judged.
     *
     * @param list<array{result: mixed, error: ?array}> $answers
     * @param list<int> $blocks the block each answer is for
     * @return array<int, int> block => size
     */
    private static function blockSizes(array $answers, array $blocks): array
    {
        $sizes = [];
        foreach ($answers as $i => $answer) {
            $size = $answer['error'] === null && is_array($answer['result']) ? ($answer['result']['size'] ?? null) : null;
            if (is_int($size) && $size >= 0) {
                $sizes[$blocks[$i]] = $size;
            }
        }

        return $sizes;
    }

    /**
     * Block $block as the node answered getblock for it: a block the chain holds, with its
     * transactions, built on $prevHash when that is given.
     *
     * @param array{result: mixed, error: ?array} $answer
     * @return array the block
     * @throws RuntimeException
     */
    private static function checkedBlock(array $answer, int $block, string $blockHash, ?string $prevHash): array
    {
        if ($answer['error'] !== null) {
            throw new RuntimeException(
                'getblock ' . $blockHash . ' (block ' . $block . '): ' . $answer['error']['message'] .
                ' (' . $answer['error']['code'] . ')'
            );
        }
        $blockData = $answer['result'];

        if (!is_array($blockData) || ($blockData['hash'] ?? null) !== $blockHash) {
            throw new RuntimeException(
                'getblock ' . $blockHash . ' (block ' . $block . ') was answered with ' .
                (is_array($blockData) ? 'block ' . json_encode($blockData['hash'] ?? null) : json_encode($blockData))
            );
        }
        if (!isset($blockData['tx']) || !is_array($blockData['tx']) || $blockData['tx'] === []) {
            throw new RuntimeException(
                'TX list of the block "' . $block . '" can\'t absent or be empty'
            );
        }
        // Not an error to stop for: the next run reads the range again, from the chain as it
        // is then.
        if (!is_int($blockData['confirmations'] ?? null) || $blockData['confirmations'] < 1) {
            throw new RuntimeException(
                'Block ' . $block . ' (' . $blockHash . ') is not on the node\'s chain (confirmations: ' .
                json_encode($blockData['confirmations'] ?? null) . '): the chain was reorganised during the scan'
            );
        }
        if ($prevHash !== null && ($blockData['previousblockhash'] ?? null) !== $prevHash) {
            throw new RuntimeException(
                'Block ' . $block . ' (' . $blockHash . ') is built on ' . json_encode($blockData['previousblockhash'] ?? null) .
                ', not on ' . $prevHash . ' read as block ' . ($block - 1) . ': the chain was reorganised during the scan'
            );
        }
        foreach ($blockData['tx'] as $oneBlockTx) {
            if (!is_string($oneBlockTx['txid'] ?? null)) {
                throw new RuntimeException('A transaction of the block "' . $block . '" has no txid');
            }
        }

        return $blockData;
    }

    /**
     * Whether a transaction of a block, as getblock writes it, has shielded outputs: see scan().
     */
    private static function hasShieldedOutputs(array $tx): bool
    {
        return ($tx['saplingTx']['vOutputDescriptions'] ?? []) !== [];
    }

    /**
     * z_viewtransaction for every transaction of $blocks with shielded outputs, in one request.
     *
     * @param array<int, array> $blocks block => the block
     * @return array<string, array{result: mixed, error: ?array}> txid => the node's answer
     * @throws RuntimeException
     */
    private static function shieldViews(RpcClient $rpc, array $blocks): array
    {
        $txIds = [];
        foreach ($blocks as $blockData) {
            foreach ($blockData['tx'] as $oneBlockTx) {
                if (self::hasShieldedOutputs($oneBlockTx)) {
                    $txIds[] = $oneBlockTx['txid'];
                }
            }
        }

        return array_combine(
            $txIds,
            self::batch($rpc, array_map(static fn(string $txId): array => ['z_viewtransaction', [$txId]], $txIds))
        );
    }

    /**
     * Sends $calls to the node as JSON-RPC batches: one HTTP request for every MAX_BATCH_CALLS of
     * them.
     *
     * The answers are matched to the calls by id, as a server may answer a batch in any order. A
     * call the node refused comes back with its error, for the caller to judge; a batch that is not
     * answered as one, or not in full, is the node's fault.
     *
     * @param list<array{0: string, 1: array}> $calls the method and the params of each
     * @return list<array{result: mixed, error: ?array{code: int, message: string}}> the answer to
     *         each, in the order of $calls
     * @throws RuntimeException
     */
    private static function batch(RpcClient $rpc, array $calls): array
    {
        if ($calls === []) {
            return [];
        }
        if (count($calls) > self::MAX_BATCH_CALLS) {
            $out = [];
            foreach (array_chunk($calls, self::MAX_BATCH_CALLS) as $chunk) {
                array_push($out, ...self::batch($rpc, $chunk));
            }
            return $out;
        }
        $requests = [];
        foreach (array_values($calls) as $id => [$method, $params]) {
            $requests[] = ['method' => $method, 'params' => $params, 'id' => $id];
        }

        try {
            // The client's own connection: its base URI, credentials and timeout (RPC_CONFIG).
            /** @var BitcoindResponse $response */
            $response = $rpc->getClient()->post('/', ['json' => $requests]);
            // The client has decoded the answer already, as it came; a body that is no JSON array
            // or object leaves it none to give.
            try {
                $answers = $response->toContainer();
            } catch (TypeError) {
                $answers = null;
            }
        } catch (Throwable $e) {
            throw new RuntimeException(
                'A batch of ' . count($requests) . ' calls to the node (' . $requests[0]['method'] . ' first) failed: ' .
                $e->getMessage(),
                0,
                $e
            );
        }
        if (!is_array($answers) || !array_is_list($answers)) {
            // A node that refuses the whole batch answers with one error
            throw new RuntimeException(
                'The node answered a batch of ' . count($requests) . ' calls (' . $requests[0]['method'] . ' first) not as a batch' .
                (isset($answers['error']) ? ': ' . json_encode($answers['error']) : '')
            );
        }

        $byId = [];
        foreach ($answers as $answer) {
            if (is_array($answer) && is_int($answer['id'] ?? null) && array_key_exists('result', $answer)) {
                $byId[$answer['id']] = $answer;
            }
        }
        $out = [];
        foreach ($requests as $id => $request) {
            if (!isset($byId[$id])) {
                throw new RuntimeException(
                    'The node left ' . $request['method'] . ' ' . json_encode($request['params']) . ' of a batch of ' .
                    count($requests) . ' calls unanswered'
                );
            }
            $error = $byId[$id]['error'] ?? null;
            if ($error !== null && (!is_int($error['code'] ?? null) || !is_string($error['message'] ?? null))) {
                throw new RuntimeException(
                    'The node answered ' . $request['method'] . ' ' . json_encode($request['params']) . ' with a malformed error: ' .
                    json_encode($error)
                );
            }
            $out[] = ['result' => $byId[$id]['result'], 'error' => $error];
        }

        return $out;
    }
}
