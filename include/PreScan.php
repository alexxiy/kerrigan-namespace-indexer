<?php declare(strict_types=1);

namespace Indexer;

use Denpa\Bitcoin\Client as RpcClient;
use Denpa\Bitcoin\Exceptions\BadRemoteCallException;
use Denpa\Bitcoin\Responses\BitcoindResponse;
use RuntimeException;

/**
 * Scans the blocks past the last checkpoint before the checkpoint that carries them comes, so the
 * sync has only the rest left to scan once it does.
 *
 * The registrar anchors a batch of commands at the block of its last command, once they are
 * confirmed, proven and anchored. With few commands, the next checkpoint can come weeks after the
 * last one, and the sync scans a range only once its checkpoint has come: it then had all of those
 * weeks to scan at once, while the names waited for it. The pre-scan reads them as the chain makes
 * them instead, in each sync run after the sync.
 *
 * It goes on from the last checkpoint (PARAM_LAST_PROCESSED_COIN_BLOCK) up to the first block that
 * carries a command, and stops before that block. Up to there nothing changes the state - not the
 * domain tables, not the SMT, not Protocol's domain state - so "no block up to here carries a
 * command" holds for the state as it is, and the sync judges the commands of that block against
 * exactly that state, as it would have. All it writes is its place (PARAM_PRESCAN_*). The sync then
 * starts the range of the next checkpoint after that place (cursor()), and a range is still
 * committed only at an anchored checkpoint whose root it reproduces.
 *
 * It goes up to the best ChainLock on the node's chain: Kerrigan Core never replaces that block, nor
 * any block before it. While ChainLocks do not keep up - switched off by spork, or the quorums not
 * signing - it goes up to COIN_MAX_REORG_DEPTH blocks below the node's tip instead, as far as no
 * ChainLock takes it further. So its place stays good. A node that replaced a block below it all
 * the same - a reorganisation deeper than that, without a ChainLock, or one its operator told it to
 * make (invalidateblock) - shows it in the block's hash: the place is dropped, and the pre-scan
 * starts again from the last checkpoint. `params` holds unsigned 32-bit integers, so only the
 * last 32 bits of the hash are kept: a block of the other branch with the same 32 bits would hide
 * such a reorganisation, and a command it moved below the place would be missed by the sync -
 * which the checkpoint's root check then finds. A place can be wrong in other ways too: reached by
 * a release that refused a command this one takes, or by a node whose wallet did not hold
 * INCOME_WALLET's viewing key yet. So a root check that fails on a range begun past the place drops
 * it, and the next run scans the range whole (see rescanFromCheckpoint()): only a root still wrong
 * then is a FATAL error. A new epoch, with rules of its own, drops the place at once.
 *
 * A run pre-scans for about PRESCAN_MAX_SEC at most - it stops after the first request to the node
 * whose blocks are scanned past that time - so one catching up on a long stretch hands the lock
 * back, and the next one takes a new checkpoint within minutes.
 */
final class PreScan
{
    // How many blocks apart a run saves its place as it goes: one that is killed goes on from the
    // last place saved. It is saved also when the run ends, or breaks off.
    private const int SAVE_BLOCKS = 1000;

    /**
     * The place the pre-scan has reached past the last checkpoint, while it holds: no block from
     * $lastProcessed + 1 up to it carries a command, for the state as of $lastProcessed.
     *
     * A place the node's chain no longer has is dropped, and logged: see the class comment.
     *
     * @param RpcClient $rpc
     * @param Database $db
     * @param int $lastProcessed PARAM_LAST_PROCESSED_COIN_BLOCK
     * @param int $nodeTip the node's newest block
     * @return array{0: int, 1: string}|null the block and its hash, as the node has it now; null
     *         when there is no place to use
     * @throws RuntimeException
     */
    public static function cursor(RpcClient $rpc, Database $db, int $lastProcessed, int $nodeTip): ?array
    {
        $place = getParams([PARAM_PRESCAN_BLOCK, PARAM_PRESCAN_HASH32, PARAM_PRESCAN_BASE], $db);
        // A place reached on top of another state, or one the sync has passed already, says nothing
        // of the blocks to scan now. Past the node's tip it is not read: the node has not got there.
        if (count($place) !== 3 || $place[PARAM_PRESCAN_BASE] !== $lastProcessed ||
            $place[PARAM_PRESCAN_BLOCK] <= $lastProcessed || $place[PARAM_PRESCAN_BLOCK] > $nodeTip) {
            return null;
        }
        $block = $place[PARAM_PRESCAN_BLOCK];

        /** @var BitcoindResponse $response */
        $response = $rpc->request('getblockhash', $block);
        $hash = $response->get();
        if (!is_string($hash) || preg_match('/^[0-9a-f]{64}$/D', $hash) !== 1) {
            throw new RuntimeException('Got wrong \'getblockhash\' response: ' . json_encode($hash));
        }
        if (self::hash32($hash) !== $place[PARAM_PRESCAN_HASH32]) {
            logEvent(
                'The node has another block ' . $block . ' than the one the pre-scan reached (' . $hash .
                ' now): the chain was reorganised below it. The pre-scan starts again from block ' .
                ($lastProcessed + 1) . '.',
                'Blockchain pre-scan',
                'indexer.error'
            );
            self::drop($db);
            return null;
        }

        return [$block, $hash];
    }

    /**
     * Drops the place the pre-scan has reached: the next one starts again from the last checkpoint.
     *
     * @param Database $db not in an XA transaction: the place has to stay dropped
     * @return bool whether there was a place
     * @throws RuntimeException
     */
    public static function drop(Database $db): bool
    {
        if ($db->doDelete(
            'params',
            ['param' => ['sign' => 'IN', 'value' => [PARAM_PRESCAN_BLOCK, PARAM_PRESCAN_HASH32, PARAM_PRESCAN_BASE]]]
        ) === false) {
            throw new RuntimeException('Failed to drop the place of the pre-scan', INT_EXC_DB);
        }

        return $db->affectedRows() > 0;
    }

    /**
     * Pre-scans on from the place reached, or from the last checkpoint, towards the best ChainLock
     * or COIN_MAX_REORG_DEPTH blocks below the node's tip, whichever is further: for about
     * PRESCAN_MAX_SEC at most (see the class comment), and up to the first block that carries a
     * command.
     *
     * @param RpcClient $rpc a node that follows the chain, whose wallet holds INCOME_WALLET's viewing key
     * @param Database $db
     * @param string $lockFilePath the sync lock this run holds
     * @return void
     * @throws RuntimeException
     */
    public static function run(RpcClient $rpc, Database $db, string $lockFilePath): void
    {
        $started = time();
        $lastProcessed = getParams([PARAM_LAST_PROCESSED_COIN_BLOCK], $db)[PARAM_LAST_PROCESSED_COIN_BLOCK] ?? null;
        if (!is_int($lastProcessed)) {
            throw new RuntimeException('The last processed block is absent in "params" table', INT_EXC_FATAL);
        }
        /** @var BitcoindResponse $response */
        $response = $rpc->request('getblockcount');
        if (!is_int($nodeTip = $response->get())) {
            throw new RuntimeException('Got wrong \'getblockcount\' response: ' . json_encode($nodeTip));
        }
        $target = max($nodeTip - COIN_MAX_REORG_DEPTH, self::chainLocked($rpc, $nodeTip) ?? 0);
        [$block, $hash] = self::cursor($rpc, $db, $lastProcessed, $nodeTip) ?? [$lastProcessed, null];
        if ($block >= $target) {
            return;
        }

        $progress = new SyncProgress($lockFilePath, $db, $block);
        // The last block scanned to the end, and its hash; the block of the place saved last
        $last = null;
        $saved = $block;
        try {
            $command = BlockScanner::scan(
                $rpc,
                $block + 1,
                $target,
                static function (int $scannedBlock, string $scannedHash) use (
                    &$last,
                    &$saved,
                    $db,
                    $lastProcessed,
                    $progress,
                    $target
                ): void {
                    $last = [$scannedBlock, $scannedHash];
                    if ($scannedBlock - $saved >= self::SAVE_BLOCKS) {
                        self::save($db, $lastProcessed, $last);
                        $saved = $scannedBlock;
                    }
                    $progress->prescanned($scannedBlock, $target);
                },
                $hash,
                true,
                $started + PRESCAN_MAX_SEC
            );
        } finally {
            // Also when the scan broke off: the blocks before the one that stopped it are scanned
            // (see BlockScanner::scan()), and the next run goes on after them.
            if ($last !== null && $last[0] > $saved) {
                self::save($db, $lastProcessed, $last);
            }
        }
        if ($command !== []) {
            logEvent(
                'Holding at block ' . ($last[0] ?? $block) . ': block ' . $command[0]['block_id'] .
                ' carries a command (' . $command[0]['op'] . ' ' . $command[0]['domain_name'] . ', tx ' .
                $command[0]['tx_id'] . '), which the sync carries out with its checkpoint',
                'Blockchain pre-scan',
                'indexer.debug'
            );
        }
    }

    /**
     * Saves the place the pre-scan has reached.
     *
     * @param Database $db
     * @param int $lastProcessed PARAM_LAST_PROCESSED_COIN_BLOCK: the state the place holds for
     * @param array{0: int, 1: string} $place the block and its hash
     * @return void
     * @throws RuntimeException
     */
    private static function save(Database $db, int $lastProcessed, array $place): void
    {
        setParams([
            PARAM_PRESCAN_BLOCK => $place[0],
            PARAM_PRESCAN_HASH32 => self::hash32($place[1]),
            PARAM_PRESCAN_BASE => $lastProcessed,
        ], $db);
    }

    /**
     * The block of the best ChainLock, while the node's chain holds it: no block up to it is ever
     * replaced.
     *
     * @param RpcClient $rpc
     * @param int $nodeTip the node's newest block
     * @return int|null null when there is none - ChainLocks switched off by spork, or none signed
     *         since the node started - or it locks a block the node's chain does not hold (yet)
     * @throws RuntimeException|BadRemoteCallException
     */
    private static function chainLocked(RpcClient $rpc, int $nodeTip): ?int
    {
        try {
            /** @var BitcoindResponse $response */
            $response = $rpc->request('getbestchainlock');
            // result(), not get(): the whole answer, whatever its size (see assertNodeIsGood())
            $lock = $response->result();
        } catch (BadRemoteCallException $e) {
            if ($e->getCode() === -32603 && $e->getMessage() === 'Unable to find any ChainLock') {
                return null;
            }
            throw $e;
        }
        if (!is_array($lock) || !is_int($lock['height'] ?? null) || !is_bool($lock['known_block'] ?? null) ||
            !is_string($lock['blockhash'] ?? null) || preg_match('/^[0-9a-f]{64}$/D', $lock['blockhash']) !== 1) {
            throw new RuntimeException('Got wrong \'getbestchainlock\' response: ' . json_encode($lock));
        }
        if (!$lock['known_block'] || $lock['height'] > $nodeTip) {
            return null;
        }
        /** @var BitcoindResponse $response */
        $response = $rpc->request('getblockhash', $lock['height']);

        return $response->get() === $lock['blockhash'] ? $lock['height'] : null;
    }

    /**
     * The last 32 bits of a block hash, as PARAM_PRESCAN_HASH32 keeps them: those differ from block
     * to block, while the first ones of a hash found by proof of work are zeros.
     *
     * @param string $hash 64 hex digits
     * @return int
     */
    private static function hash32(string $hash): int
    {
        return (int)hexdec(substr($hash, -8));
    }
}
