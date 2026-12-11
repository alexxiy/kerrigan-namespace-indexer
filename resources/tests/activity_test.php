<?php declare(strict_types=1);

// /v1.0/activity and /v1.0/search, what an explorer reads: a copy of the indexer served with
// php -S, on the database of run.sh, read as the API's own user that may only read (DB_CONFIG_API).
// Neither reads the tree, so no rr-proxy is needed.
//
// activity: every change newest first - by block, nonce and name, so a page can end anywhere, two
// names changed in one block at the same nonce included - with the owner and the address of each
// name's change before it; a page at a time (count, from_block_id with from_nonce and from_name);
// only some operations (op); the changes of a name, of an owner (the ones that took a name from it
// too), of an address (the ones that pointed a name away from it too), of a block by its height or
// its hash, of a transaction; a row whose block hash is not filled in yet; every refusal, nothing of
// it logged as an error. /v1.0/history's rows with their block's hash too. search: a height, a block
// hash, a transaction, an owner key (a 64-hex text that is a transaction and a key at once listed as
// both), a name, the names a text begins, an address, and text that is none of them.

require __DIR__ . '/bootstrap.php';

use BitWasp\Bech32;

const API_PORT = 18633;

$tmp = getenv('TEST_TMP');
$logs = $tmp . '/activity-logs';
$idx = indexerCopy($tmp . '/activity', 'unix://' . $tmp . '/activity-no-rr.sock', $logs, 2);
file_put_contents($idx . '/config/test.inc.php', 'const DB_CONFIG_API = ' .
    var_export(['user' => 'tro', 'pass' => 'tro'] + DB_CONFIG, true) . ";\n", FILE_APPEND);
$api = spawn(['php', '-S', '127.0.0.1:' . API_PORT, $idx . '/api.php'], [], $logs . '/php-s.out');
usleep(800000);

mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
$db = mysqli_init();
$db->options(MYSQLI_OPT_INT_AND_FLOAT_NATIVE, true);
[$dbHost, $dbPort] = explode(':', DB_CONFIG['host']);
$db->real_connect($dbHost, DB_CONFIG['user'], DB_CONFIG['pass'], DB_CONFIG['db_name'], (int)$dbPort);

/** One API call, decoded. A string body is sent as it is. */
$call = static function (string $path, array|string|null $body = null): ?array {
    $raw = file_get_contents('http://127.0.0.1:' . API_PORT . $path, false, stream_context_create(['http' => [
        'method' => $body === null ? 'GET' : 'POST',
        'header' => 'Content-Type: application/json',
        'content' => $body === null ? '' : (is_string($body) ? $body : json_encode($body)),
        'ignore_errors' => true,
    ]]));

    return json_decode((string)$raw, true);
};
/** The rows of an activity answer as [block, nonce, name]; null for an error. */
$rows = static function (string $path, array|string|null $body = null) use ($call): ?array {
    $r = $call($path, $body);
    return isset($r['response']) ? array_map(static fn(array $row): array =>
        [$row['domain_block_id'], $row['nonce'], $row['domain_name']], $r['response']) : null;
};
$wrong = 'One or several params provided have wrong value';
$refused = static fn(?array $r): bool => ($r['error']['error_message'] ?? '') === $wrong;

// Mainnet Sapling addresses (the network of an indexerCopy()): 43 bytes, bech32m, as
// Protocol::isAddressValid() takes them. address() has only two. BitWasp's encode() writes the
// bech32 checksum only, so the bech32m one is made here from its polyMod() and hrpExpand(), as
// Protocol::decodeBech32m() checks it.
$addr = static function (int $i): string {
    $data = Bech32\convertBits(
        array_values(unpack('C*', substr(hash('sha256', 'activity ' . $i, true) . hash('sha256', 'address ' . $i, true), 0, 43))), 43, 8, 5, true);
    $values = array_merge(Bech32\hrpExpand('ks', 2), $data);
    $polyMod = Bech32\polyMod(array_merge($values, [0, 0, 0, 0, 0, 0]), count($values) + 6) ^ 0x2bc830a3;
    $address = 'ks1';
    foreach ($data as $d) {
        $address .= Bech32\CHARSET[$d];
    }
    for ($k = 0; $k < 6; $k++) {
        $address .= Bech32\CHARSET[($polyMod >> 5 * (5 - $k)) & 31];
    }

    return $address;
};
[$A0, $A1, $A2, $unusedAddr] = [$addr(0), $addr(1), $addr(2), $addr(3)];
[$K1, $K2, $K3, $unusedKey] = [signer('activity 1')['pub'], signer('activity 2')['pub'], signer('activity 3')['pub'], signer('activity 4')['pub']];
$blockHash = static fn(int $block): string => hash('sha256', 'block ' . $block);
$tx = static fn(string $name, int $nonce): string => hash('sha256', 'tx ' . $name . ' ' . $nonce);

// [block, nonce, name, op, owner, address, price]. alpha.krgn changes hands twice: K1 to K2 (CHG),
// K2 to K3 (BUY), and its address from A0 to A1 (UPD), then to A2 with the BUY, which sets the
// buyer's address as well. block 400 holds two names at nonce 5.
$history = [
    [100, 1, 'alpha.krgn', 'REG', $K1, $A0, 0],
    [200, 2, 'alpha.krgn', 'UPD', $K1, $A1, 0],
    [200, 7, 'beta.krgn', 'REG', $K1, $A0, 0],
    [250, 8, 'beta.krgn', 'LST', $K1, $A0, 900],
    [260, 9, 'beta.krgn', 'ULT', $K1, $A0, 0],
    [300, 2, 'gamma.safe', 'REG', $K2, $A2, 0],
    [300, 3, 'alpha.krgn', 'CHG', $K2, $A1, 0],
    [300, 4, 'alpha.krgn', 'LST', $K2, $A1, 500],
    [400, 5, 'alpha.krgn', 'BUY', $K3, $A2, 0],
    [400, 5, 'delta.krgn', 'REG', $K3, $A2, 0],
];
foreach ($history as [$block, $nonce, $name, $op, $owner, $address, $price]) {
    // beta's ULT: a row whose hash the sync has not filled in yet. gamma's REG: a transaction id
    // that is also K1's key, as a 64-hex search text can be both.
    $db->query("INSERT INTO domains_history (domain_name, domain_block_id, domain_block_hash, domain_ts, target_address,
        owner_pubkey, domain_tx, op, nonce, price) VALUES ('$name', $block, '" . ($op === 'ULT' ? '' : $blockHash($block)) . "',
        " . (1700000000 + $block) . ", '$address', '$owner', '" . ($name === 'gamma.safe' ? $K1 : $tx($name, $nonce)) . "', '$op', $nonce, $price)");
}
foreach (['alpha.krgn' => [100, 400, 5], 'beta.krgn' => [200, 260, 9], 'gamma.safe' => [300, 300, 2], 'delta.krgn' => [400, 400, 5]] as $name => [$c, $u, $n]) {
    $db->query("INSERT INTO domains (domain_name, created_block_id, updated_block_id, created_ts, updated_ts, nonce)
        VALUES ('$name', $c, $u, 1, 1, $n)");
}
$all = [[400, 5, 'delta.krgn'], [400, 5, 'alpha.krgn'], [300, 4, 'alpha.krgn'], [300, 3, 'alpha.krgn'], [300, 2, 'gamma.safe'],
    [260, 9, 'beta.krgn'], [250, 8, 'beta.krgn'], [200, 7, 'beta.krgn'], [200, 2, 'alpha.krgn'], [100, 1, 'alpha.krgn']];

try {
    section('the test addresses');
    check(Indexer\Protocol::isAddressValid($A0) && Indexer\Protocol::isAddressValid($unusedAddr) && $A0 !== $A1,
        'valid addresses of the network, each another');

    section('/v1.0/activity: every change, newest first');
    check($rows('/v1.0/activity') === $all, 'by block, nonce and name, newest first; two names in block 400 at nonce 5 by name');
    $r = $call('/v1.0/activity');
    $chg = $r['response'][3] ?? [];
    check($chg === ['domain_name' => 'alpha.krgn', 'domain_block_id' => 300, 'domain_block_hash' => $blockHash(300),
        'domain_ts' => 1700000300, 'domain_tx' => $tx('alpha.krgn', 3), 'op' => 'CHG', 'owner_pubkey' => $K2,
        'target_address' => $A1, 'price' => 0, 'nonce' => 3, 'prev_owner_pubkey' => $K1, 'prev_target_address' => $A1,
        'prev_price' => 0],
        'a row: the state the change left, its block\'s hash, and the owner and address before it');
    $reg = $r['response'][9] ?? [];
    check(array_key_exists('prev_owner_pubkey', $reg) && $reg['prev_owner_pubkey'] === null &&
        array_key_exists('prev_target_address', $reg) && $reg['prev_target_address'] === null &&
        array_key_exists('prev_price', $reg) && $reg['prev_price'] === null, 'a REG: nothing before it');
    check(($r['response'][8]['prev_target_address'] ?? '') === $A0 && ($r['response'][8]['target_address'] ?? '') === $A1,
        'an UPD: from A0 to A1');
    check(($r['response'][1]['op'] ?? '') === 'BUY' && $r['response'][1]['price'] === 0 && $r['response'][1]['prev_price'] === 500 &&
        $r['response'][1]['prev_owner_pubkey'] === $K2, 'a BUY: its price 0, the price paid that of the LST before it');
    check(($r['response'][1]['prev_target_address'] ?? '') === $A1 && ($r['response'][1]['target_address'] ?? '') === $A2,
        'a BUY: the buyer\'s address too, from A1 to A2');
    check(array_key_exists('domain_block_hash', $r['response'][5] ?? []) && $r['response'][5]['domain_block_hash'] === null,
        'a row whose block hash is not filled in yet: null');

    section('/v1.0/activity a page at a time');
    check($rows('/v1.0/activity', ['count' => 3]) === array_slice($all, 0, 3), 'count 3: the newest three');
    check($rows('/v1.0/activity', ['count' => 3, 'from_block_id' => 300, 'from_nonce' => 4, 'from_name' => 'alpha.krgn']) ===
        array_slice($all, 3, 3), 'after (300, 4, alpha.krgn): the next three, into block 260');
    check($rows('/v1.0/activity', ['from_block_id' => 400, 'from_nonce' => 5, 'from_name' => 'delta.krgn']) === array_slice($all, 1),
        'after delta.krgn in block 400: alpha.krgn, at the same block and nonce, comes next');
    check($rows('/v1.0/activity', ['from_block_id' => 300]) === array_slice($all, 5), 'from_block_id alone: from the block below it');
    check($rows('/v1.0/activity', ['from_block_id' => 100, 'from_nonce' => 1, 'from_name' => 'alpha.krgn']) === [],
        'after the first change: none');
    check($rows('/v1.0/activity', ['count' => 1000]) === $all, 'a count past API_MAX_COUNT: cut to it');

    section('/v1.0/activity: only some operations');
    check($rows('/v1.0/activity', ['op' => ['REG']]) ===
        [[400, 5, 'delta.krgn'], [300, 2, 'gamma.safe'], [200, 7, 'beta.krgn'], [100, 1, 'alpha.krgn']], 'REG');
    check($rows('/v1.0/activity', ['op' => ['LST', 'ULT', 'LST']]) ===
        [[300, 4, 'alpha.krgn'], [260, 9, 'beta.krgn'], [250, 8, 'beta.krgn']], 'LST and ULT');
    check($rows('/v1.0/activity', ['op' => ['REG'], 'count' => 1, 'from_block_id' => 400, 'from_nonce' => 5, 'from_name' => 'delta.krgn']) ===
        [[300, 2, 'gamma.safe']], 'with a cursor');

    section('/v1.0/activity/name');
    $alpha = [[400, 5, 'alpha.krgn'], [300, 4, 'alpha.krgn'], [300, 3, 'alpha.krgn'], [200, 2, 'alpha.krgn'], [100, 1, 'alpha.krgn']];
    check($rows('/v1.0/activity/name/alpha.krgn') === $alpha, 'every change of alpha.krgn');
    check($rows('/v1.0/activity/name/ALPHA.krgn') === $alpha, 'the name lowercased');
    check($rows('/v1.0/activity/name/omega.krgn') === [], 'a name with no change: none');

    section('/v1.0/activity/owner: the changes that left a name with a key, and those that took one from it');
    check($rows('/v1.0/activity/owner/' . $K1) === [[300, 3, 'alpha.krgn'], [260, 9, 'beta.krgn'], [250, 8, 'beta.krgn'],
        [200, 7, 'beta.krgn'], [200, 2, 'alpha.krgn'], [100, 1, 'alpha.krgn']], 'K1: its changes, and the CHG that took alpha.krgn to K2');
    check($rows('/v1.0/activity/owner/' . $K2) === [[400, 5, 'alpha.krgn'], [300, 4, 'alpha.krgn'], [300, 3, 'alpha.krgn'], [300, 2, 'gamma.safe']],
        'K2: its changes, from the CHG that gave it alpha.krgn, and the BUY that took it to K3');
    check($rows('/v1.0/activity/owner/' . $K3) === [[400, 5, 'delta.krgn'], [400, 5, 'alpha.krgn']], 'K3');
    check($rows('/v1.0/activity/owner/' . $unusedKey) === [], 'a key that never held a name: none');
    check($rows('/v1.0/activity/owner/' . $K1, ['op' => ['CHG']]) === [[300, 3, 'alpha.krgn']], 'with op');
    check($rows('/v1.0/activity/owner/' . $K1, ['count' => 2, 'from_block_id' => 260, 'from_nonce' => 9, 'from_name' => 'beta.krgn']) ===
        [[250, 8, 'beta.krgn'], [200, 7, 'beta.krgn']], 'a page at a time');

    section('/v1.0/activity/address: the changes that pointed a name at it, and those that pointed one away');
    check($rows('/v1.0/activity/address/' . $A0) === [[260, 9, 'beta.krgn'], [250, 8, 'beta.krgn'], [200, 7, 'beta.krgn'],
        [200, 2, 'alpha.krgn'], [100, 1, 'alpha.krgn']], 'A0: and the UPD that pointed alpha.krgn away to A1');
    check($rows('/v1.0/activity/address/' . $A1) === [[400, 5, 'alpha.krgn'], [300, 4, 'alpha.krgn'], [300, 3, 'alpha.krgn'], [200, 2, 'alpha.krgn']],
        'A1: from the UPD that pointed alpha.krgn at it to the BUY that pointed it away to A2');
    check($rows('/v1.0/activity/address/' . $A2) === [[400, 5, 'delta.krgn'], [400, 5, 'alpha.krgn'], [300, 2, 'gamma.safe']],
        'A2: and the BUY that pointed alpha.krgn at it');
    check($rows('/v1.0/activity/address/' . $A1, ['count' => 2, 'from_block_id' => 400, 'from_nonce' => 5, 'from_name' => 'alpha.krgn']) ===
        [[300, 4, 'alpha.krgn'], [300, 3, 'alpha.krgn']], 'a page at a time, after the BUY');
    check($rows('/v1.0/activity/address/' . $A1, ['op' => ['BUY', 'UPD']]) === [[400, 5, 'alpha.krgn'], [200, 2, 'alpha.krgn']],
        'with op: the UPD that pointed alpha.krgn here, and the BUY that pointed it away');
    check($rows('/v1.0/activity/address/' . $unusedAddr) === [], 'an address no name ever pointed at: none');

    section('/v1.0/history: the block hash too');
    $h = $call('/v1.0/history/beta.krgn', ['order' => 'asc'])['response'] ?? [];
    $got = array_map(static fn(array $row): ?string => array_key_exists('domain_block_hash', $row) ? $row['domain_block_hash'] : 'none', $h);
    check($got === [$blockHash(200), $blockHash(250), null], 'each row with its block\'s hash; null for one not filled in yet: ' .
        json_encode($got));

    section('/v1.0/activity/block and /v1.0/activity/tx');
    $b300 = [[300, 4, 'alpha.krgn'], [300, 3, 'alpha.krgn'], [300, 2, 'gamma.safe']];
    check($rows('/v1.0/activity/block/300') === $b300, 'block 300 by its height');
    check($rows('/v1.0/activity/block/000300') === $b300, 'leading zeros');
    check($rows('/v1.0/activity/block/' . $blockHash(300)) === $b300, 'by its hash');
    check($rows('/v1.0/activity/block/' . $blockHash(260)) === [], 'a hash not filled in yet: not found by it');
    check($rows('/v1.0/activity/block/999') === [] && $rows('/v1.0/activity/block/4294967295') === [], 'a block with no change: none');
    check($rows('/v1.0/activity/tx/' . $tx('alpha.krgn', 3)) === [[300, 3, 'alpha.krgn']], 'the change of a transaction');
    check($rows('/v1.0/activity/tx/' . $tx('nothing', 1)) === [], 'a transaction with none: none');

    section('/v1.0/activity: refused');
    $errorLog = $logs . '/' . PROJECT_NAME . '-indexer-api.error.log';
    @unlink($errorLog);
    foreach (['/v1.0/activity/name', '/v1.0/activity/name/alpha.krgn/x', '/v1.0/activity/what/alpha.krgn',
                 '/v1.0/activity/name/alpha', '/v1.0/activity/owner/' . strtoupper($K1), '/v1.0/activity/owner/' . str_repeat('0', 63) . 'z',
                 '/v1.0/activity/address/' . strtoupper($A0), '/v1.0/activity/address/ks1x', '/v1.0/activity/block/4294967296',
                 '/v1.0/activity/block/-1', '/v1.0/activity/block/' . strtoupper($blockHash(300)), '/v1.0/activity/block/12ab',
                 '/v1.0/activity/tx/' . substr($blockHash(1), 1), '/v1.0/activity/tx/' . strtoupper($tx('alpha.krgn', 3))] as $path) {
        check($refused($call($path)), $path . ': refused');
    }
    foreach ([['op' => 'REG'], ['op' => []], ['op' => ['XXX']], ['op' => [1]], ['op' => [['REG']]], ['op' => ['a' => 'REG']],
                 ['from_nonce' => 4, 'from_name' => 'alpha.krgn'], ['from_block_id' => 300, 'from_nonce' => 4],
                 ['from_block_id' => 300, 'from_name' => 'alpha.krgn'], ['from_block_id' => 300, 'from_nonce' => '4', 'from_name' => 'alpha.krgn'],
                 ['from_block_id' => 300, 'from_nonce' => -1, 'from_name' => 'alpha.krgn'],
                 ['from_block_id' => 300, 'from_nonce' => 4, 'from_name' => 'alpha'], ['from_block_id' => 300, 'from_nonce' => 4, 'from_name' => 7],
                 ['from_block_id' => -5], ['from_block_id' => 'x'], ['count' => -1], ['count' => 'many']] as $body) {
        check($refused($call('/v1.0/activity', $body)), json_encode($body) . ': refused');
    }
    foreach (['5', 'null', '"x"', 'true'] as $body) {
        check($refused($call('/v1.0/activity', $body)), 'a body of ' . $body . ', not a JSON object: refused');
    }
    check(!is_file($errorLog), 'and nothing logged as an error of the API\'s: ' . substr((string)@file_get_contents($errorLog), 0, 300));

    section('/v1.0/search');
    $search = static fn(string $text): ?array => $call('/v1.0/search/' . $text)['response'] ?? null;
    check($search('300') === [['type' => 'block', 'value' => '300', 'block_id' => 300, 'operations' => 3]], 'a height: its block');
    check($search('999') === [['type' => 'block', 'value' => '999', 'block_id' => 999, 'operations' => 0]],
        'a height with no change: its block all the same');
    check($search('99999999999') === [], 'a number too large for a height: nothing');
    check($search($blockHash(300)) === [['type' => 'block', 'value' => $blockHash(300), 'block_id' => 300, 'operations' => 3]],
        'a block hash');
    check($search(strtoupper($blockHash(300))) === $search($blockHash(300)), 'in capitals: the same');
    check($search($tx('alpha.krgn', 3)) === [['type' => 'tx', 'value' => $tx('alpha.krgn', 3), 'domain_name' => 'alpha.krgn']],
        'a transaction');
    check($search($K2) === [['type' => 'owner', 'value' => $K2]], 'an owner\'s key');
    check($search($K1) === [['type' => 'tx', 'value' => $K1, 'domain_name' => 'gamma.safe'], ['type' => 'owner', 'value' => $K1]],
        'a text that is a transaction and a key at once: both');
    check($search($unusedKey) === [] && $search($blockHash(260)) === [], 'a 64-hex text that matches nothing: nothing');
    check($search('alpha.krgn') === [['type' => 'name', 'value' => 'alpha.krgn', 'exists' => true]], 'a registered name');
    check($search('Omega.krgn') === [['type' => 'name', 'value' => 'omega.krgn', 'exists' => false]], 'a name not registered');
    check($search('a') === [['type' => 'name', 'value' => 'alpha.krgn', 'exists' => true]], 'the names a text begins');
    check($search('alpha.') === $search('a') && $search('gamma.sa') === [['type' => 'name', 'value' => 'gamma.safe', 'exists' => true]],
        'a label and the beginning of a zone');
    check($search($A2) === [['type' => 'address', 'value' => $A2, 'exists' => true]], 'an address names pointed at');
    check($search($unusedAddr) === [['type' => 'address', 'value' => $unusedAddr, 'exists' => false]], 'an address none did');
    check($search('x_y') === [] && $search('%25') === [] && $search('zzz') === [], 'text that is none of them, or matches nothing');
    check($refused($call('/v1.0/search')) && $refused($call('/v1.0/search/a/b')) && $refused($call('/v1.0/search/' . str_repeat('a', 129))),
        'no text, two parts, or text longer than 128: refused');
} finally {
    stopProcess($api);
}

done();
