<?php declare(strict_types=1);

use Indexer\Database;
use Indexer\Protocol;

/**
 * What a search box's text stands for: /v1.0/search/{text}. The answer lists what it matched, for
 * an explorer to go to, each as a `type` and a `value` with what there is to tell about it:
 * - digits: a block height - {type: block, value, block_id, operations}, operations being how many
 *   changes of names the block carried out (0 too: any height is a block, or will be);
 * - 64 hex digits: a block's hash, a transaction and an owner's key all look like that, so it is
 *   looked up as each, and each one found is listed - {type: block, value, block_id, operations},
 *   {type: tx, value, domain_name}, {type: owner, value};
 * - a name: {type: name, value, exists}, and after it the registered names the text begins, in name
 *   order (`hans` finds `hans.kerrigan`, `hans-m.safe`, ...), up to API_SEARCH_MAX_NAMES in all;
 * - an address: {type: address, value, exists}, exists meaning a name pointed at it at some time.
 * Text that is none of these, or matches nothing, gets an empty list.
 *
 * The text is lowercased first: names, addresses, hashes and keys have only a lowercase spelling
 * here (see Protocol::isAddressValid() and Protocol::isValidEd25519Pubkey()).
 *
 * @var array $uri
 * @var int $reqCnt
 * @var Database $db
 */

if ($reqCnt !== 3 || strlen($text = strtolower($uri[2])) > 128) {
    throw new RuntimeException(API_ERROR_WRONG_INCOMING_PARAM_VALUE, INT_EXC_API_ERROR);
}

/** The first row of a query, or null; any failure the API's internal error. */
$first = static function (string $q, array $map) use ($db): ?array {
    if (($qr = $db->doPlainQuery($q, $map)) === false) {
        throw new RuntimeException(API_ERROR_INTERNAL, INT_EXC_DB);
    }

    return $qr->fetch_assoc();
};
/** How many changes a block carried out, the block found by $column (its height or its hash), and its height. */
$block = static fn(string $column, int|string $value): array => $first(
    'SELECT MIN(`domain_block_id`) AS `block_id`, COUNT(*) AS `operations` FROM `domains_history` WHERE `' . $column . '` = {:v:}',
    ['{:v:}' => $value]
);

$out = [];
if (ctype_digit($text)) {
    // int unsigned, as the column is: a longer number is no height.
    if (strlen(ltrim($text, '0')) <= 10 && (int)$text <= 0xFFFFFFFF) {
        $out[] = ['type' => 'block', 'value' => $text, 'block_id' => (int)$text,
            'operations' => $block('domain_block_id', (int)$text)['operations']];
    }
} elseif (preg_match('/^[0-9a-f]{64}$/D', $text) === 1) {
    $found = $block('domain_block_hash', $text);
    if ($found['operations'] !== 0) {
        $out[] = ['type' => 'block', 'value' => $text] + $found;
    }
    if (($tx = $first('SELECT `domain_name` FROM `domains_history` WHERE `domain_tx` = {:v:} LIMIT 1', ['{:v:}' => $text])) !== null) {
        $out[] = ['type' => 'tx', 'value' => $text, 'domain_name' => $tx['domain_name']];
    }
    if (Protocol::isValidEd25519Pubkey($text) &&
        $first('SELECT 1 FROM `domains_history` WHERE `owner_pubkey` = {:v:} LIMIT 1', ['{:v:}' => $text]) !== null) {
        $out[] = ['type' => 'owner', 'value' => $text];
    }
} elseif (Protocol::isAddressValid($text)) {
    $out[] = ['type' => 'address', 'value' => $text, 'exists' =>
        $first('SELECT 1 FROM `domains_history` WHERE `target_address` = {:v:} LIMIT 1', ['{:v:}' => $text]) !== null];
} else {
    if (Protocol::isDomainNameValid($text)) {
        $out[] = ['type' => 'name', 'value' => $text, 'exists' =>
            $first('SELECT 1 FROM `domains` WHERE `domain_name` = {:v:}', ['{:v:}' => $text]) !== null];
    }
    // The beginning of a name: a label, maybe with the dot and the beginning of a zone. None of its
    // characters means anything to LIKE, so it goes into the pattern as it is.
    if (preg_match('/^[a-z0-9-]+(?:\.[a-z]*)?$/D', $text) === 1) {
        $qr = $db->doPlainQuery(
            'SELECT `domain_name` FROM `domains` WHERE `domain_name` LIKE {:prefix:} AND `domain_name` <> {:v:}
              ORDER BY `domain_name` LIMIT ' . (API_SEARCH_MAX_NAMES - count($out)),
            ['{:prefix:}' => $text . '%', '{:v:}' => $text]
        );
        if ($qr === false) {
            throw new RuntimeException(API_ERROR_INTERNAL, INT_EXC_DB);
        }
        while ($r = $qr->fetch_assoc()) {
            $out[] = ['type' => 'name', 'value' => $r['domain_name'], 'exists' => true];
        }
    }
}

apiAnswer('response', $out);
