<?php declare(strict_types=1);

// The schema (resources/schema.sql, loaded by run.sh) and what reads it: the tree key the database
// generates for each name against Protocol::treeKey(), the REG path check through `domains`
// (Protocol::pathTaken()), and BlockScanner skipping a REG whose path is taken while it carries out
// the commands around it, with a stub node; BlockScanner's reads in JSON-RPC batches - how many
// blocks each request reads, by the sizes the request before asked for, and the answers no batch
// could give - the answers that stop a scan before a block, and its stops for the pre-scan: at the
// first command, and at a time. And what a failed query leaves in the error log: no endpoint's key;
// with a log it cannot write, its false all the same. And Database's connection charset, and values
// that are not UTF-8, which its query builders keep byte for byte.
//
// Two names sharing a whole tree path are not known to exist, so the collision is forged: at the end
// `domain_key` is made a plain column and given another name's key. Run on a throwaway database
// only.

require __DIR__ . '/bootstrap.php';

use Denpa\Bitcoin\Client as RpcClient;
use Denpa\Bitcoin\Responses\BitcoindResponse;
use GuzzleHttp\Client as GuzzleClient;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Promise\Create;
use GuzzleHttp\Promise\PromiseInterface;
use GuzzleHttp\Psr7\Response;
use Indexer\BlockScanner;
use Indexer\Database;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;

mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
$m = mysqli_init();
// Integers as integers, as the indexer reads them.
$m->options(MYSQLI_OPT_INT_AND_FLOAT_NATIVE, true);
[$dbHost, $dbPort] = explode(':', DB_CONFIG['host']);
$m->real_connect($dbHost, DB_CONFIG['user'], DB_CONFIG['pass'], DB_CONFIG['db_name'], (int)$dbPort);
$q = static fn(string $sql): array => ($r = $m->query($sql)) instanceof mysqli_result ? $r->fetch_all(MYSQLI_ASSOC) : [];
TestProtocol::init(new Database());

/**
 * A node that answers from $chain: block height => ['time' => int, 'tx' => [txid => outputs]], and
 * 'prev' => the hash it is built on, when not the block before it's; 'size' => its size, as getblock
 * gives it (1000 bytes by default); 'notxid' => true: one of its transactions has no txid; 'answer'
 * => the fields its getblock answer (at verbosity 2) has instead. getblock at verbosity 1 answers
 * with the txids alone, and is written "getblock/1" in $asked and $errors. $hashes: block height =>
 * what getblockhash answers instead of the block's hash. $errors: "method arg" (the block height for
 * getblock, the txid for z_viewtransaction) => [code, message] it answers that call with. Answers
 * one call (request()) or a JSON-RPC batch, sent through getClient() as Kerrigan Core gets it, and
 * given back decoded as the indexer's client gives it (BitcoindResponse): $answerAs 'reverse'
 * answers a batch in the reverse order, 'drop' leaves its second call unanswered, 'object' answers
 * it with a single object, 'refuse' with a single error, 'text' with a body that is no JSON,
 * 'malformed' gives its first call an error without a code, and 'down' is a node that does not
 * answer.
 */
final class StubNode extends RpcClient
{
    public array $asked = [];
    // The HTTP requests that carried batches
    public int $batches = 0;
    // How many blocks (getblock at verbosity 2) each of those requests read, in order
    public array $getblocks = [];

    public function __construct(
        private readonly array $chain,
        private readonly array $hashes = [],
        private readonly array $errors = [],
        private readonly string $answerAs = 'ok'
    ) {
        $this->client = new GuzzleClient(['handler' => function (RequestInterface $request): PromiseInterface {
            $this->batches++;
            $calls = json_decode((string)$request->getBody(), true);
            $this->getblocks[] = count(array_filter(
                $calls,
                static fn(array $c): bool => $c['method'] === 'getblock' && ($c['params'][1] ?? 1) === 2
            ));
            if ($this->answerAs === 'down') {
                return Create::rejectionFor(new ConnectException('Connection refused', $request));
            }
            $answers = [];
            foreach ($calls as $call) {
                $answers[] = $this->answer($call['method'], $call['params']) + ['id' => $call['id']];
            }
            if ($this->answerAs === 'malformed') {
                $answers[0]['error'] = ['message' => 'no code'];
            }
            $body = match ($this->answerAs) {
                'reverse' => json_encode(array_reverse($answers)),
                'drop' => json_encode(array_values(array_filter($answers, static fn(array $a): bool => $a['id'] !== 1))),
                'object' => json_encode($answers[0]),
                'refuse' => json_encode(['result' => null, 'error' => ['code' => -32600, 'message' => 'Batch too large'], 'id' => null]),
                'text' => 'Bad request',
                default => json_encode($answers),
            };
            // What the client's own handler makes of the answer (Denpa\Bitcoin\Client::getHandler())
            return Create::promiseFor(new BitcoindResponse(new Response(200, [], $body)));
        }]);
    }

    public function request(string $method, ...$params): ResponseInterface
    {
        return new BitcoindResponse(new Response(200, [], json_encode($this->answer($method, $params) + ['id' => 0])));
    }

    private function answer(string $method, array $params): array
    {
        $name = $method === 'getblock' && ($params[1] ?? 1) !== 2 ? 'getblock/1' : $method;
        $this->asked[] = $name;
        $height = $method === 'getblock' ? $this->heightOf($params[0]) : null;
        $error = $this->errors[$name . ' ' . ($height ?? $params[0])] ?? null;
        if ($error !== null) {
            return ['result' => null, 'error' => ['code' => $error[0], 'message' => $error[1]]];
        }
        $result = match ($name) {
            'getblockhash' => array_key_exists($params[0], $this->hashes) ? $this->hashes[$params[0]] : hash('sha256', 'block ' . $params[0]),
            'getblock' => $this->block($params[0], false),
            'getblock/1' => $this->block($params[0], true),
            'z_viewtransaction' => ['txid' => $params[0], 'outputs' => $this->outputs($params[0])],
        };

        return ['result' => $result, 'error' => null];
    }

    private function heightOf(string $hash): ?int
    {
        foreach (array_keys($this->chain) as $height) {
            if (hash('sha256', 'block ' . $height) === $hash) {
                return $height;
            }
        }
        return null;
    }

    private function block(string $hash, bool $txids): array
    {
        foreach ($this->chain as $height => $block) {
            if (hash('sha256', 'block ' . $height) === $hash) {
                $tx = [['txid' => hash('sha256', 'coinbase ' . $height)]];
                foreach (array_keys($block['tx']) as $txid) {
                    $tx[] = ['txid' => $txid, 'saplingTx' => ['vOutputDescriptions' => [['cmu' => 'x']]]];
                }
                if (!empty($block['notxid'])) {
                    $tx[] = ['type' => 0];
                }
                $answer = ['hash' => $hash, 'confirmations' => 10, 'size' => $block['size'] ?? 1000, 'time' => $block['time'],
                    'tx' => $tx, 'previousblockhash' => $block['prev'] ?? hash('sha256', 'block ' . ($height - 1))];
                return $txids ? ['tx' => array_column($tx, 'txid')] + $answer : array_replace($answer, $block['answer'] ?? []);
            }
        }
        throw new RuntimeException('no such block');
    }

    private function outputs(string $txid): array
    {
        foreach ($this->chain as $block) {
            if (isset($block['tx'][$txid])) {
                return $block['tx'][$txid];
            }
        }
        throw new RuntimeException('no such tx');
    }
}

section('schema');
$col = $q("SELECT EXTRA, COLUMN_TYPE, IS_NULLABLE FROM information_schema.columns WHERE table_schema = DATABASE()
    AND table_name = 'domains' AND column_name = 'domain_key'")[0] ?? [];
check(($col['EXTRA'] ?? '') === 'STORED GENERATED' && ($col['COLUMN_TYPE'] ?? '') === 'binary(16)' &&
    ($col['IS_NULLABLE'] ?? '') === 'NO', 'domains.domain_key: binary(16), stored, generated');
$idx = static fn(string $table, string $name): array => $q("SELECT NON_UNIQUE, COLUMN_NAME FROM information_schema.statistics
    WHERE table_schema = DATABASE() AND table_name = '$table' AND index_name = '$name'");
check(($idx('domains', 'domain_key')[0]['NON_UNIQUE'] ?? null) === 0, 'domains: a unique key on domain_key');
check($idx('domains_history', 'domain_block_id') === [], 'domains_history: no key of its own on domain_block_id');
check(($idx('checkpoints', 'smt_root')[0]['COLUMN_NAME'] ?? '') === 'smt_root', 'checkpoints: a key on smt_root');
// What /v1.0/activity and /v1.0/search read by (1.5.0).
$col = $q("SELECT COLUMN_TYPE, IS_NULLABLE, COLUMN_DEFAULT, COLLATION_NAME FROM information_schema.columns
    WHERE table_schema = DATABASE() AND table_name = 'domains_history' AND column_name = 'domain_block_hash'")[0] ?? [];
check($col === ['COLUMN_TYPE' => 'char(64)', 'IS_NULLABLE' => 'NO', 'COLUMN_DEFAULT' => '', 'COLLATION_NAME' => 'ascii_bin'],
    'domains_history.domain_block_hash: char(64), ascii_bin, not null, \'\' by default');
$keyColumns = static fn(string $name): array => array_column($q("SELECT COLUMN_NAME FROM information_schema.statistics
    WHERE table_schema = DATABASE() AND table_name = 'domains_history' AND index_name = '$name' ORDER BY SEQ_IN_INDEX"), 'COLUMN_NAME');
check($keyColumns('block_nonce') === ['domain_block_id', 'nonce'] && $keyColumns('domain_block_hash') === ['domain_block_hash'] &&
    $keyColumns('domain_tx') === ['domain_tx'], 'domains_history: the keys block_nonce, domain_block_hash and domain_tx');

section('Database inserts: one row, many rows, their ON DUPLICATE KEY UPDATE');
$ins = new Database();
$market = static fn(): array => $q('SELECT domain_name, price, block_id, nonce FROM marketplace ORDER BY domain_name');
check($ins->doBulkInsert('marketplace', [
    ['domain_name' => "o'q.krgn", 'price' => 5, 'block_id' => 1, 'nonce' => 0],
    ['domain_name' => 'b\\s.krgn', 'price' => PHP_INT_MAX, 'block_id' => 2, 'nonce' => 1],
]) === true, 'two rows in one statement, a quote and a backslash in them');
check($ins->doBulkInsert('marketplace', [
    ['domain_name' => "o'q.krgn", 'price' => 6, 'block_id' => 3, 'nonce' => 9],
    ['domain_name' => 'c.krgn', 'price' => 7, 'block_id' => 4, 'nonce' => 2],
], false, ['price', 'block_id']) === true, 'two more, one of them there: updated');
check($ins->doBulkInsert('marketplace', [['domain_name' => 'c.krgn', 'price' => 1, 'block_id' => 1, 'nonce' => 1]], true) === true,
    'one there, IGNORE: left as it is');
check($ins->doInsert('marketplace', ['domain_name' => 'c.krgn', 'price' => 8, 'block_id' => 9, 'nonce' => 0], false, ['price'],
    '`nonce` = `marketplace`.`nonce` + 10') === true, 'one row there: updated by the list and the extra');
check($ins->doInsert('marketplace', ['domain_name' => 'c.krgn', 'price' => 1, 'block_id' => 1, 'nonce' => 1], false, [],
    '`block_id` = `sysdbins`.`block_id` + 100') === true, 'one row there: updated by the extra alone');
check($ins->doInsert('marketplace', ['domain_name' => 'd.krgn', 'price' => 0, 'block_id' => 0, 'nonce' => 0]) === true, 'one new row');
check($market() === [
    ['domain_name' => 'b\\s.krgn', 'price' => PHP_INT_MAX, 'block_id' => 2, 'nonce' => 1],
    ['domain_name' => 'c.krgn', 'price' => 8, 'block_id' => 101, 'nonce' => 12],
    ['domain_name' => 'd.krgn', 'price' => 0, 'block_id' => 0, 'nonce' => 0],
    ['domain_name' => "o'q.krgn", 'price' => 6, 'block_id' => 3, 'nonce' => 0],
], 'the rows are what those made of them');
// The history of a full sync goes in like this: 20000 rows built and sent in one statement.
$many = [];
for ($i = 0; $i < 20000; $i++) {
    $many[] = ['domain_name' => 'n' . $i . '.krgn', 'price' => $i, 'block_id' => $i, 'nonce' => $i];
}
$t = microtime(true);
check($ins->doBulkInsert('marketplace', $many) === true && $q('SELECT COUNT(*) AS n FROM marketplace')[0]['n'] === 20004,
    sprintf('20000 rows in one statement (%.2f s)', microtime(true) - $t));
$q('DELETE FROM marketplace');
$ins->free();

section('Database: utf8mb4 from mysqli_set_charset() alone, and values that are not UTF-8');
$raw = new Database();
$res = $raw->query('SELECT @@character_set_client AS client, @@character_set_connection AS connection, '
    . '@@character_set_results AS results, @@collation_connection AS collation');
$cs = $res instanceof mysqli_result ? $raw->fetchAssoc($res) : [];
check([$cs['client'] ?? '', $cs['connection'] ?? '', $cs['results'] ?? ''] === ['utf8mb4', 'utf8mb4', 'utf8mb4'] &&
    str_starts_with($cs['collation'] ?? '', 'utf8mb4_'), 'the connection is utf8mb4, with no SET NAMES of its own');
// Each byte that is not UTF-8 went through mb_substr() in doUpdate(), processWhere() and IN lists,
// which made it '?': a binary value no longer matched itself, and an update stored another one.
$a = "\xC3(a";    // a lead byte with no continuation byte after it
$b = "\xFF\xFEb"; // bytes UTF-8 never has
check($raw->query('CREATE TEMPORARY TABLE bytes_kept (id INT PRIMARY KEY, v VARBINARY(8) NOT NULL)') === true &&
    $raw->doBulkInsert('bytes_kept', [['id' => 1, 'v' => $a], ['id' => 2, 'v' => 'x']]) === true, 'two rows, one not UTF-8');
$ids = static fn(array $where): array => array_column(
    ($r = $raw->doSelect('bytes_kept', ['id'], $where, 'ORDER BY id')) instanceof mysqli_result ? $raw->fetchAssoc($r, true) : [],
    'id'
);
check($ids(['v' => $a]) === [1], 'found by its bytes (processWhere())');
check($ids(['v' => [$a, 'x']]) === [1, 2], 'found by its bytes in an IN list');
check($raw->doUpdate('bytes_kept', ['v' => $b], ['v' => $a, 'id' => 1]) === true && $raw->affectedRows() === 1,
    'updated where its bytes match (doUpdate())');
check($ids(['v' => $b]) === [1] && $ids(['v' => $a]) === [], 'the new bytes stored as they are');
$raw->free();

section('the key the database generates is Protocol::treeKey()');
$names = ['alice.krgn', 'bob.krgn', 'a.krgn', str_repeat('z', 59) . '.safe', 'x-y.private', '0.secure'];
for ($i = 0; $i < 200; $i++) {
    $names[] = 'n' . $i . '.krgn';
}
foreach ($names as $i => $n) {
    $m->query("INSERT INTO domains (domain_name, created_block_id, updated_block_id, created_ts, updated_ts, nonce)
        VALUES ('$n', 1, 1, 1, 1, $i + 1)");
}
$bad = 0;
foreach ($q('SELECT domain_name, HEX(domain_key) AS k FROM domains') as $r) {
    if (strtolower($r['k']) !== bin2hex(TestProtocol::treeKey($r['domain_name']))) {
        $bad++;
    }
}
check($bad === 0 && count($names) === $q('SELECT COUNT(*) AS c FROM domains')[0]['c'],
    count($names) . ' names, the same key on both sides');
check($q("SELECT HEX(domain_key) AS k FROM domains WHERE domain_name = 'alice.krgn'")[0]['k'] ===
    'FBF0A43DEEE9BF66E4BF5415259F5CF4', 'alice.krgn: kns-core\'s key_of()');
check(!TestProtocol::pathTaken('n7.krgn') && !TestProtocol::pathTaken('free.krgn'),
    'pathTaken(): a name is not in its own way, and a free path is free');

section('a REG whose path another name holds in `domains` (forged)');
$m->query('ALTER TABLE domains MODIFY domain_key binary(16) NOT NULL');
$victim = 'victim.krgn';
$m->query("UPDATE domains SET domain_key = UNHEX('" . bin2hex(TestProtocol::treeKey($victim)) . "') WHERE domain_name = 'n1.krgn'");
try {
    $m->query("INSERT INTO domains (domain_name, created_block_id, updated_block_id, created_ts, updated_ts, nonce, domain_key)
        VALUES ('second.krgn', 1, 1, 1, 1, 1, UNHEX('" . bin2hex(TestProtocol::treeKey($victim)) . "'))");
    check(false, 'the unique key refuses a second name on a path');
} catch (mysqli_sql_exception $e) {
    check($e->getCode() === 1062, 'the unique key refuses a second name on a path');
}
TestProtocol::seed([]);
check(TestProtocol::pathTaken($victim), 'pathTaken() finds n1.krgn on its path');
$A = signer('db test owner A');
$t = 1780000000;
$regOf = static fn(string $n, int $nonce): string => memo(['REG', $n, address(0), $A['pub'], $nonce], $A['sk']);
$price = static fn(string $n): int => TestProtocol::getDomainPrice($n, 'REG');
check(TestProtocol::parseCommand($regOf($victim, $t - 100), $price($victim), $t) === [], 'its REG is refused');
check(!TestProtocol::pathTaken('n1.krgn'), 'n1.krgn is not in its own way');

section('BlockScanner: the REG is skipped, the commands around it carried out');
TestProtocol::seed([]);
// ccc.krgn's path is held by a name this run has carried out already, not in the database yet.
TestProtocol::forgePath('ccc.krgn', 'ddd.krgn');
$pay = static fn(string $memo, int $amount): array => [
    ['output' => 0, 'address' => INCOME_WALLET, 'memoStr' => $memo, 'valueSat' => $amount],
];
$node = new StubNode([
    100 => ['time' => $t, 'tx' => [
        'aa01' => $pay($regOf('aaa.krgn', $t - 100), $price('aaa.krgn')),
        'aa02' => $pay($regOf($victim, $t - 99), $price($victim)),
        'aa03' => $pay($regOf('bbb.krgn', $t - 98), $price('bbb.krgn')),
    ]],
    101 => ['time' => $t + 60, 'tx' => [
        'aa04' => $pay($regOf('ccc.krgn', $t - 97), $price('ccc.krgn')),
        'aa05' => $pay($regOf('aaa.krgn', $t - 96), $price('aaa.krgn')),
        'aa06' => $pay($regOf('eee.krgn', $t - 95), $price('eee.krgn')),
    ]],
]);
$seen = [];
$commands = BlockScanner::scan($node, 100, 101, static function (int $b, string $h, bool $none) use (&$seen): void {
    $seen[] = $b;
});
check(array_column($commands, 'tx_id') === ['aa01', 'aa03', 'aa06'],
    'carried out: aaa, bbb, eee; skipped: the forged two and aaa\'s second REG');
check($seen === [100, 101], 'both blocks scanned to the end');
check(TestProtocol::pathHolders()[TestProtocol::treeKey('eee.krgn')] === 'eee.krgn', 'eee.krgn holds its path now');
$row = BlockScanner::historyRow($commands[0]);
check($row['domain_name'] === 'aaa.krgn' && $row['op'] === 'REG' && $row['domain_block_id'] === 100 &&
    $row['domain_block_hash'] === hash('sha256', 'block 100') && $row['domain_tx'] === 'aa01', 'the history row of the first, with its block\'s hash');
check(array_column($commands, 'block_hash') === [hash('sha256', 'block 100'), hash('sha256', 'block 100'), hash('sha256', 'block 101')],
    'each command with the hash of its block');

section('BlockScanner: the blocks read make one chain');
// $scan: the blocks scanned to the end, and the message scan() ended with ('' when it did not).
$scan = static function (StubNode $node, ?string $after = null): array {
    $seen = [];
    try {
        BlockScanner::scan($node, 200, 202, static function (int $b) use (&$seen): void {
            $seen[] = $b;
        }, $after);
        return [$seen, ''];
    } catch (RuntimeException $e) {
        return [$seen, $e->getMessage()];
    }
};
$empty = ['time' => $t, 'tx' => []];
$chain = [200 => $empty, 201 => $empty, 202 => $empty];
check($scan(new StubNode($chain)) === [[200, 201, 202], ''], 'three blocks, each built on the one before');
check($scan(new StubNode($chain), hash('sha256', 'block 199')) === [[200, 201, 202], ''],
    'the first built on the hash given for the block before the range');
[$seen, $error] = $scan(new StubNode($chain), hash('sha256', 'block 199 of another branch'));
check($seen === [] && str_contains($error, 'Block 200 (') && str_contains($error, 'reorganised during the scan'),
    'the first built on another hash than the one given: nothing scanned');
[$seen, $error] = $scan(new StubNode([201 => $empty + ['prev' => hash('sha256', 'block 200 of another branch')]] + $chain));
check($seen === [200] && str_contains($error, 'Block 201 (') && str_contains($error, 'not on ' . hash('sha256', 'block 200')),
    'a block of another branch in the middle: the scan stops before it');
foreach ([
    'a number' => 7,
    'an array' => ['x'],
    'null' => null,
    'upper case hex' => strtoupper(hash('sha256', 'block 201')),
    'hex and a newline' => hash('sha256', 'block 201') . "\n",
    '63 hex digits' => substr(hash('sha256', 'block 201'), 1),
] as $what => $answer) {
    [$seen, $error] = $scan(new StubNode($chain, [201 => $answer]));
    // The answers of a batch as they came: the hashes are all checked before a block is read.
    check($seen === [] && str_starts_with($error, 'Got wrong \'getblockhash\' response: ' . json_encode($answer)),
        'getblockhash answering ' . $what . ': refused, as an error to retry');
}
[$seen, $error] = $scan(new StubNode($chain, [], ['getblockhash 202' => [-8, 'Block height out of range']]));
check($seen === [] && $error === 'getblockhash 202: Block height out of range (-8)', 'getblockhash refused: the node\'s error');
[$seen, $error] = $scan(new StubNode($chain, [], ['getblock 201' => [-1, 'Block not available (pruned data)']]));
check($seen === [200] && $error === 'getblock ' . hash('sha256', 'block 201') . ' (block 201): Block not available (pruned data) (-1)',
    'getblock refused: the blocks before it scanned, then the node\'s error');
[$seen, $error] = $scan(new StubNode([201 => $empty + ['answer' => ['hash' => hash('sha256', 'block 999')]]] + $chain));
check($seen === [200] && $error === 'getblock ' . hash('sha256', 'block 201') . ' (block 201) was answered with block "' .
    hash('sha256', 'block 999') . '"', 'getblock answered with another block: the blocks before it scanned, then refused');
[$seen, $error] = $scan(new StubNode([201 => $empty + ['answer' => ['confirmations' => -1]]] + $chain));
check($seen === [200] && $error === 'Block 201 (' . hash('sha256', 'block 201') . ') is not on the node\'s chain (confirmations: -1): ' .
    'the chain was reorganised during the scan', 'a block no longer on the node\'s chain: the scan stops before it, as at a reorganisation');
[$seen, $error] = $scan(new StubNode([201 => $empty + ['answer' => ['confirmations' => null]]] + $chain));
check($seen === [200] && str_contains($error, '(confirmations: null)'), 'a block without confirmations: the same');
[$seen, $error] = $scan(new StubNode([201 => $empty + ['answer' => ['tx' => []]]] + $chain));
check($seen === [200] && $error === 'TX list of the block "201" can\'t absent or be empty', 'a block without transactions: refused');

section('BlockScanner: the node read in batches');
TestProtocol::seed([]);
// 120 blocks, read in eight requests: commands in two of them, and shielded payments that are not
// the wallet's.
$long = [];
for ($b = 1000; $b < 1120; $b++) {
    $long[$b] = ['time' => $t + $b, 'tx' => []];
}
$long[1010]['tx'] = ['bb01' => $pay($regOf('fff.krgn', $t - 50), $price('fff.krgn')), 'bb02' => []];
$long[1020]['tx'] = ['bb03' => []];
$long[1075]['tx'] = ['bb04' => $pay($regOf('ggg.krgn', $t - 40), $price('ggg.krgn'))];
$notOurs = ['z_viewtransaction bb02' => [-5, 'The transaction has no Sapling spends or outputs this wallet can read'],
    'z_viewtransaction bb03' => [-5, 'The transaction has no Sapling spends or outputs this wallet can read']];
$node = new StubNode($long, [], $notOurs);
$seen = [];
$commands = BlockScanner::scan($node, 1000, 1119, static function (int $b, string $h, bool $none) use (&$seen): void {
    $seen[$b] = [$h, $none];
});
check(array_column($commands, 'tx_id') === ['bb01', 'bb04'] && $commands[1]['block_id'] === 1075 &&
    $commands[1]['block_time'] === $t + 1075, 'the two commands, with their blocks; the payments not the wallet\'s skipped');
check(array_keys($seen) === range(1000, 1119) && $seen[1009] === [hash('sha256', 'block 1009'), true] && $seen[1010][1] === false,
    'every block scanned to the end, in order, with its hash');
// One request for the first hashes, one for each batch of blocks (and the next hashes), and one
// for the shielded transactions of each batch that holds any: blocks 1010, 1020 and 1075 come in
// three batches.
check($node->batches === 1 + 8 + 3, 'twelve requests to the node for 120 blocks');
// Small blocks: each request reads twice as many as the one before, up to BATCH_BLOCKS.
check(array_values(array_filter($node->getblocks)) === [1, 2, 4, 8, 16, 32, 50, 7],
    'the blocks each request read: one first, then twice as many each time, up to 50');
check(count(array_filter($node->asked, static fn(string $m): bool => $m === 'getblockhash')) === 120, 'each hash asked once');
check(count(array_filter($node->asked, static fn(string $m): bool => $m === 'getblock/1')) === 119,
    'the size of each block but the first asked once, by the request before the one that reads it');
// Blocks of 150 KB: as many as fit in BATCH_MAX_BLOCK_BYTES (400 KB) by their size.
$big = [];
for ($b = 3000; $b < 3012; $b++) {
    $big[$b] = ['time' => $t + $b, 'tx' => [], 'size' => 150_000];
}
$node = new StubNode($big);
$seen = [];
BlockScanner::scan($node, 3000, 3011, static function (int $b) use (&$seen): void {
    $seen[] = $b;
});
check(array_values(array_filter($node->getblocks)) === [1, 2, 2, 2, 2, 2, 1] && $seen === range(3000, 3011),
    'blocks of 150 KB: two a request, and every block scanned');
// Small blocks, then full ones all at once: the request before them asks their size, and each is
// larger than BATCH_MAX_BLOCK_BYTES on its own.
$growing = [];
for ($b = 4000; $b < 4017; $b++) {
    $growing[$b] = ['time' => $t + $b, 'tx' => []] + ($b >= 4007 ? ['size' => 1_000_000] : []);
}
$node = new StubNode($growing);
BlockScanner::scan($node, 4000, 4016);
check(array_values(array_filter($node->getblocks)) === [1, 2, 4, 1, 1, 1, 1, 1, 1, 1, 1, 1, 1],
    'small blocks, then blocks of 1 MB at once: each of those read alone');
// A size the node does not give: block 1005, whose size the second request asks (and the third
// again).
TestProtocol::seed([]);
$node = new StubNode($long, [], ['getblock/1 1005' => [-1, 'Block not available (pruned data)']] + $notOurs);
$seen = [];
$commands = BlockScanner::scan($node, 1000, 1119, static function (int $b) use (&$seen): void {
    $seen[] = $b;
});
check(array_column($commands, 'tx_id') === ['bb01', 'bb04'] && $seen === range(1000, 1119) &&
    array_values(array_filter($node->getblocks)) === [1, 2, 2, 1, 3, 6, 12, 24, 48, 21],
    'a size the node did not give: that block read alone, and every block scanned');
TestProtocol::seed([]);
check(array_column(BlockScanner::scan(new StubNode($long, [], $notOurs, 'reverse'), 1000, 1119), 'tx_id') === ['bb01', 'bb04'],
    'a batch answered in another order: matched by id');
foreach ([
    'drop' => 'The node left getblockhash [1001] of a batch of 100 calls unanswered',
    'object' => 'The node answered a batch of 100 calls (getblockhash first) not as a batch',
    'refuse' => 'The node answered a batch of 100 calls (getblockhash first) not as a batch: ' .
        '{"code":-32600,"message":"Batch too large"}',
    'text' => 'The node answered a batch of 100 calls (getblockhash first) not as a batch',
    'malformed' => 'The node answered getblockhash [1000] with a malformed error: {"message":"no code"}',
    'down' => 'A batch of 100 calls to the node (getblockhash first) failed: Connection refused',
] as $answerAs => $message) {
    try {
        BlockScanner::scan(new StubNode($long, [], $notOurs, $answerAs), 1000, 1119);
        check(false, 'a batch answered ' . $answerAs . ': refused');
    } catch (RuntimeException $e) {
        check($e->getMessage() === $message, 'a batch answered ' . $answerAs . ': refused');
    }
}
$seen = [];
try {
    TestProtocol::seed([]);
    BlockScanner::scan(new StubNode($long, [], ['z_viewtransaction bb03' => [-4, 'Wallet is locked']] + $notOurs), 1000, 1119,
        static function (int $b) use (&$seen): void {
            $seen[] = $b;
        });
    check(false, 'z_viewtransaction refused otherwise: the node\'s error');
} catch (RuntimeException $e) {
    check($e->getMessage() === 'z_viewtransaction bb03: Wallet is locked (-4)' && $seen === range(1000, 1019),
        'z_viewtransaction refused otherwise: the blocks before it scanned, then the node\'s error');
}
$node = new StubNode($long);
check(BlockScanner::scan($node, 1001, 1000) === [] && $node->asked === [], 'an empty range: nothing asked');
// A block of 501 shielded payments, none the wallet's: their views go in two requests.
$busy = [2000 => ['time' => $t, 'tx' => []]];
$busyErrors = [];
for ($i = 0; $i < 501; $i++) {
    $busy[2000]['tx']['cc' . $i] = [];
    $busyErrors['z_viewtransaction cc' . $i] = [-5, 'The transaction has no Sapling spends or outputs this wallet can read'];
}
$node = new StubNode($busy, [], $busyErrors);
check(BlockScanner::scan($node, 2000, 2000) === [] && $node->batches === 1 + 1 + 2 &&
    count(array_filter($node->asked, static fn(string $m): bool => $m === 'z_viewtransaction')) === 501,
    '501 shielded transactions in a block: viewed in two requests, each once');
$broken = $long;
$broken[1061]['prev'] = hash('sha256', 'block 1060 of another branch');
$seen = [];
try {
    TestProtocol::seed([]);
    BlockScanner::scan(new StubNode($broken), 1000, 1119, static function (int $b) use (&$seen): void {
        $seen[] = $b;
    });
    check(false, 'a block of another branch inside a later batch');
} catch (RuntimeException $e) {
    // Block 1061 is read with 1031 to 1062
    check(str_contains($e->getMessage(), 'Block 1061 (') && $seen === range(1000, 1060),
        'a block of another branch inside a later batch: the scan stops before it');
}
$noTxid = $long;
$noTxid[1005]['notxid'] = true;
$seen = [];
try {
    TestProtocol::seed([]);
    BlockScanner::scan(new StubNode($noTxid, [], $notOurs), 1000, 1119, static function (int $b) use (&$seen): void {
        $seen[] = $b;
    });
    check(false, 'a transaction without a txid: refused');
} catch (RuntimeException $e) {
    check($e->getMessage() === 'A transaction of the block "1005" has no txid' && $seen === range(1000, 1004),
        'a transaction without a txid: the blocks before it scanned, then refused');
}

section('BlockScanner: up to the first command (the pre-scan)');
TestProtocol::seed([]);
$seen = [];
$first = BlockScanner::scan(new StubNode($long, [], $notOurs), 1000, 1119, static function (int $b) use (&$seen): void {
    $seen[] = $b;
}, hash('sha256', 'block 999'), true);
check(array_column($first, 'tx_id') === ['bb01'] && $first[0]['block_id'] === 1010 && $seen === range(1000, 1009),
    'the first command alone; the blocks before its block scanned to the end, not its own');
check(!isset(TestProtocol::pathHolders()[TestProtocol::treeKey('fff.krgn')]), 'not carried out: fff.krgn holds no path');
check(array_column(BlockScanner::scan(new StubNode($long, [], $notOurs), 1010, 1119, null, hash('sha256', 'block 1009')), 'tx_id') ===
    ['bb01', 'bb04'], 'the state left as it was: a scan from its block carries it out, and the next');
check(BlockScanner::scan(new StubNode($long, [], $notOurs), 1076, 1119, null, null, true) === [], 'no command in the range: none');

section('BlockScanner: a time to stop at (the pre-scan)');
TestProtocol::seed([]);
$seen = [];
$node = new StubNode($long, [], $notOurs);
check(BlockScanner::scan($node, 1000, 1119, static function (int $b) use (&$seen): void {
    $seen[] = $b;
}, null, true, time()) === [] && $seen === [1000] && $node->batches === 2,
    'a time already come: the blocks of the first request (one), and nothing more asked');
$seen = [];
check(array_column(BlockScanner::scan(new StubNode($long, [], $notOurs), 1000, 1119, static function (int $b) use (&$seen): void {
    $seen[] = $b;
}, null, false, time() + 3600), 'tx_id') === ['bb01', 'bb04'] && $seen === range(1000, 1119), 'a time far off: the whole range');

section('a failed query: the error log keeps no endpoint key');
// A query on `rpc_list` names an EVM endpoint by its URL (Evm::setRpcUrl()), and Database logs a
// failed query whole, with the string arguments of the stack.
$log = WORKLOGS_PATH . '/error_db.log';
clearstatcache();
$size = is_file($log) ? filesize($log) : 0;
$key = 'S3cretKey0123';
check((new Database())->doUpdate(
    'rpc_list',
    ['no_such_column' => 1],
    ['rpc_url' => 'https://login:' . $key . '@bsc.example.org/v1/' . $key . '?apikey=' . $key, 'chain_id' => 56]
) === false, 'the query fails');
$written = (string)file_get_contents($log, false, null, $size);
check(str_contains($written, 'no_such_column') && str_contains($written, "'https://bsc.example.org'"),
    'logged: the error and the endpoint\'s host');
check(!str_contains($written, $key) && !str_contains($written, 'login'), 'not logged: the key and the login');
// Cut back: run.sh shows what is left in the log as what no test meant to write.
$fp = fopen($log, 'r+b');
ftruncate($fp, $size);
fclose($fp);

section('a failed query, with an error log that cannot be written');
// fopen() handed its false to fwrite() then: a TypeError in place of the false the caller checks,
// which also skipped connect()'s retry. A directory where the log goes: not writable, even by root.
clearstatcache();
$aside = is_file($log) ? $log . '.aside' : null;
if ($aside !== null) {
    rename($log, $aside);
}
mkdir($log);
$warnings = [];
set_error_handler(static function (int $no, string $msg) use (&$warnings): bool {
    $warnings[] = $msg;
    return true;
});
try {
    $answer = (new Database())->doUpdate('rpc_list', ['no_such_column' => 1], ['chain_id' => 56]);
} catch (Throwable $e) {
    $answer = $e::class . ': ' . $e->getMessage();
}
restore_error_handler();
rmdir($log);
if ($aside !== null) {
    rename($aside, $log);
}
check($answer === false, 'the query gives false, as with a log');
// PHP 8.6 leaves the path out of the message: "file_put_contents(): Failed to open stream: ...".
check(count($warnings) === 1 && str_starts_with($warnings[0], 'file_put_contents('), 'the log not written: one warning');

done();
