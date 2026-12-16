<?php
// Family gift exchange (/wishlist). Stand-alone: no database, no app config.
// Data lives in one JSON file outside the web root, including the family and organizer
// password hashes (set on the page's first visit), so no password is kept in the code. Every write holds an exclusive
// file lock, so two people drawing at the same moment can never get the same name.
declare(strict_types=1);

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
header('X-Robots-Tag: noindex, nofollow');

const MAX_NAMES = 200;
const MAX_WISHES = 10;
// Change this value to clear every wish list once (names, PINs and picks stay). The first request after a deploy
// sees the new value, empties all wish lists, and the next save stores it so it happens only once.
const WISHES_RESET = '2026-12-15';
// Change PEOPLE_RESET to replace the whole family list once with PEOPLE_LIST. This also clears every pick, PIN and
// wish list, because they belong to the old list. Names added later on /wishlist-org/ are kept.
const PEOPLE_RESET = '2026-12-15-family';
const PEOPLE_LIST = [
    'Che',
    'Ethan',
    'Berns',
    'Rizza',
    'Iya',
    'Franco',
    'Rosemarie',
    'Emma',
    'Ann',
    'Anndy',
    'Ruann',
    'Maedy',
    'Jet',
    'Rosalie',
    'Rene',
    'Joemar',
    'Lab2',
    'Janjan',
    'MM',
    'KK / Kaori',
    'Kaina',
    'Tita May',
    'Tito Edmar',
    'Ivan',
    'Junjun',
];
// The organizer password for /wishlist-org/, fixed by the owner. Only its bcrypt hash is kept here, never the
// password itself. When set, it replaces any organizer password chosen at first setup.
// The family password for /wishlist/, fixed the same way (hash only). When set, it replaces the one chosen at setup.
const FAMILY_HASH = '$2y$10$fjbdngzi0ElGzJNNysbCiuTD5A8mhTj1HA.umYVHFYQ3z7JNRxQj2';
const ORGANIZER_HASH = '$2y$10$VBeJ3av4u9SYSB/tQ9IJZ.Clxoo42WV7jLkb.JqkaVFSf4y0jOSXm';

function data_file(): string
{
    if ($f = getenv('CAFRESCO_WISHLIST_FILE')) return $f;
    $root = dirname(__DIR__);                     // public_html
    $outside = dirname($root);                    // the folder above public_html (preferred, like the config)
    if (is_dir($outside) && is_writable($outside)) return $outside . '/cafresco-wishlist.json';
    $private = $root . '/.private';               // fallback, blocked from the web by .htaccess
    if (!is_dir($private)) @mkdir($private, 0750, true);
    return $private . '/wishlist.json';
}

function family_hash(array $data): string
{
    return FAMILY_HASH !== '' ? FAMILY_HASH : (string)($data['family_hash'] ?? '');
}

function fail(int $status, string $message): void
{
    http_response_code($status);
    echo json_encode(['error' => $message]);
    exit;
}

function blank(): array
{
    return ['family_hash' => null, 'organizer_hash' => null, 'people' => [], 'updated_at' => null];
}

/** Run $fn with the data under an exclusive lock. If $fn returns [data, result] the data is saved. */
function with_data(callable $fn, bool $write)
{
    $file = data_file();
    $fh = @fopen($file, 'c+');
    if (!$fh) fail(500, 'Cannot open the gift exchange file on the server.');
    flock($fh, $write ? LOCK_EX : LOCK_SH);
    $raw = stream_get_contents($fh);
    $data = $raw ? json_decode($raw, true) : null;
    if (!is_array($data)) $data = blank();
    $data += blank();
    if (($data['people_reset'] ?? '') !== PEOPLE_RESET) {
        $data['people'] = array_map(fn($n) => ['name' => $n, 'giftee' => null, 'pin_hash' => null, 'wishes' => []], PEOPLE_LIST);
        $data['people_reset'] = PEOPLE_RESET;
    }
    if (($data['wishes_reset'] ?? '') !== WISHES_RESET) {
        foreach ($data['people'] as $k => $p) $data['people'][$k]['wishes'] = [];
        $data['wishes_reset'] = WISHES_RESET;
    }
    try {
        $out = $fn($data);
        if ($write && is_array($out) && array_key_exists('save', $out)) {
            $out['save']['updated_at'] = date('c');
            $json = json_encode($out['save'], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE);
            ftruncate($fh, 0);
            rewind($fh);
            fwrite($fh, $json);
            fflush($fh);
            return $out['result'];
        }
        return $out;
    } finally {
        flock($fh, LOCK_UN);
        fclose($fh);
    }
}

function clean_name($s): string
{
    $s = trim(preg_replace('/\s+/u', ' ', (string)$s));
    return mb_substr($s, 0, 60);
}

function find_person(array $data, string $name): ?int
{
    foreach ($data['people'] as $i => $p) {
        if (mb_strtolower($p['name']) === mb_strtolower($name)) return $i;
    }
    return null;
}

function check_pin(array $person, string $pin): void
{
    if (empty($person['pin_hash']) || !password_verify($pin, $person['pin_hash'])) {
        usleep(400000);
        fail(403, 'That PIN is not right. Try again, or ask the organizer to reset it.');
    }
}

function public_list(array $data): array
{
    $people = array_map(fn($p) => [
        'name' => $p['name'],
        'drawn' => !empty($p['giftee']),
        'new_pin' => !empty($p['giftee']) && empty($p['pin_hash']),
    ], $data['people']);
    return [
        'people' => $people,
        'drawn' => count(array_filter($people, fn($p) => $p['drawn'])),
        'total' => count($people),
    ];
}

function giftee_view(array $data, array $me): array
{
    $gi = find_person($data, $me['giftee']);
    $g = $gi === null ? ['name' => $me['giftee'], 'wishes' => []] : $data['people'][$gi];
    return [
        'me' => $me['name'],
        'giftee' => $g['name'],
        'giftee_wishes' => $g['wishes'] ?? [],
        'my_wishes' => $me['wishes'] ?? [],
    ];
}

// ---------------------------------------------------------------------------

if ($_SERVER['REQUEST_METHOD'] !== 'POST') fail(405, 'Use POST.');
$in = json_decode(file_get_contents('php://input') ?: '', true);
if (!is_array($in)) fail(400, 'Bad request.');

$action = (string)($in['action'] ?? 'list');

// First visit (on /wishlist-org/): the organizer sets the family password and their own organizer password.
if ($action === 'status') {
    echo json_encode(['setup_needed' => with_data(fn($d) => family_hash($d), false) === '']);
    exit;
}
if ($action === 'setup') {
    $fpw = (string)($in['password'] ?? '');
    $opw = (string)($in['organizer_password'] ?? '');
    if (mb_strlen($fpw) < 6 || mb_strlen($opw) < 6) fail(400, 'Use at least 6 characters for each password.');
    if ($fpw === $opw || (ORGANIZER_HASH !== '' && password_verify($fpw, ORGANIZER_HASH))) {
        fail(400, 'The organizer password must be different from the family password.');
    }
    echo json_encode(with_data(function ($data) use ($fpw, $opw) {
        if (!empty($data['family_hash'])) fail(409, 'The gift exchange is already set up.');
        $data['family_hash'] = password_hash($fpw, PASSWORD_DEFAULT);
        $data['organizer_hash'] = password_hash($opw, PASSWORD_DEFAULT);
        return ['save' => $data, 'result' => ['ok' => true]];
    }, true));
    exit;
}

// Organizer (used only by /wishlist-org/): needs the organizer password, not the family one.
// There is deliberately no way to see who picked whom. One person at a time can be let to pick again.
if ($action === 'organizer') {
    $opw = (string)($in['organizer_password'] ?? '');
    $op = (string)($in['op'] ?? 'view');
    echo json_encode(with_data(function ($data) use ($opw, $op, $in) {
        if (family_hash($data) === '') fail(428, 'The gift exchange is not set up yet.');
        $hash = ORGANIZER_HASH !== '' ? ORGANIZER_HASH : (string)$data['organizer_hash'];
        if ($hash === '' || !password_verify($opw, $hash)) {
            usleep(600000);
            fail(403, 'Wrong organizer password.');
        }
        $save = false;
        if ($op === 'add') {
            foreach (preg_split('/[\n,]+/', (string)($in['names'] ?? '')) as $n) {
                $n = clean_name($n);
                if ($n === '' || find_person($data, $n) !== null) continue;
                if (count($data['people']) >= MAX_NAMES) break;
                $data['people'][] = ['name' => $n, 'giftee' => null, 'pin_hash' => null, 'wishes' => []];
                $save = true;
            }
        } elseif ($op === 'remove') {
            $i = find_person($data, clean_name($in['name'] ?? ''));
            if ($i === null) fail(404, 'Name not found.');
            $n = mb_strtolower($data['people'][$i]['name']);
            $isPicked = false;
            foreach ($data['people'] as $p) if (mb_strtolower((string)($p['giftee'] ?? '')) === $n) $isPicked = true;
            if (!empty($data['people'][$i]['giftee']) || $isPicked) {
                fail(409, 'This person is already part of a pick, so they can\'t be removed.');
            }
            array_splice($data['people'], $i, 1);
            $save = true;
        } elseif ($op === 'redo') {
            // Let one person pick again (e.g. they chose the wrong name by accident). Their old pick
            // goes back into the pool without anyone seeing who it was.
            $i = find_person($data, clean_name($in['name'] ?? ''));
            if ($i === null) fail(404, 'Name not found.');
            if (empty($data['people'][$i]['giftee'])) fail(409, 'This person has not picked yet.');
            $data['people'][$i]['giftee'] = null;
            $data['people'][$i]['pin_hash'] = null;
            unset($data['people'][$i]['drawn_at']);
            $save = true;
        } elseif ($op === 'reset_pin') {
            $i = find_person($data, clean_name($in['name'] ?? ''));
            if ($i === null) fail(404, 'Name not found.');
            $pin = preg_replace('/\D/', '', (string)($in['pin'] ?? ''));
            if (strlen($pin) !== 4) fail(400, 'New PIN must be 4 digits.');
            $data['people'][$i]['pin_hash'] = password_hash($pin, PASSWORD_DEFAULT);
            $save = true;
        } elseif ($op === 'clear_pin') {
            // The person keeps their pick and makes their own new PIN on their next visit.
            $i = find_person($data, clean_name($in['name'] ?? ''));
            if ($i === null) fail(404, 'Name not found.');
            $data['people'][$i]['pin_hash'] = null;
            $save = true;
        }
        $result = ['ok' => true, 'people' => array_map(fn($p) => [
            'name' => $p['name'],
            'drawn' => !empty($p['giftee']),
            'wishes' => count($p['wishes'] ?? []),
        ], $data['people'])];
        return $save ? ['save' => $data, 'result' => $result] : $result;
    }, $op !== 'view'));
    exit;
}

$familyHash = with_data(fn($d) => family_hash($d), false);
if (!$familyHash) fail(428, 'The gift exchange is not set up yet.');
if (!password_verify((string)($in['password'] ?? ''), $familyHash)) {
    usleep(600000);
    fail(401, 'Wrong password.');
}

$name = clean_name($in['me'] ?? '');
$pin = preg_replace('/\D/', '', (string)($in['pin'] ?? ''));

switch ($action) {
    case 'list':
        echo json_encode(with_data(fn($d) => public_list($d), false));
        break;

    case 'draw':
        if (strlen($pin) !== 4) fail(400, 'Please choose a 4-digit PIN.');
        $result = with_data(function ($data) use ($name, $pin) {
            $i = find_person($data, $name);
            if ($i === null) fail(404, 'That name is not on the list.');
            if (!empty($data['people'][$i]['giftee'])) {
                fail(409, $data['people'][$i]['name'] . ' has already picked. Use "See my pick again" with your PIN.');
            }
            $taken = [];
            foreach ($data['people'] as $p) if (!empty($p['giftee'])) $taken[mb_strtolower($p['giftee'])] = true;
            $notDrawn = array_values(array_filter($data['people'], fn($p) => empty($p['giftee'])));
            $me = mb_strtolower($name);
            $pool = array_values(array_filter($data['people'],
                fn($p) => !isset($taken[mb_strtolower($p['name'])]) && mb_strtolower($p['name']) !== $me));
            // With two people left to pick, if the other one hasn't been picked yet, they must be
            // picked now, or the last person would be left with only their own name.
            if (count($notDrawn) === 2) {
                foreach ($notDrawn as $other) {
                    $o = mb_strtolower($other['name']);
                    if ($o !== $me && !isset($taken[$o])) $pool = [$other];
                }
            }
            if (!$pool) fail(409, 'There is no name left to pick. Please tell the organizer.');
            $giftee = $pool[random_int(0, count($pool) - 1)]['name'];
            $data['people'][$i]['giftee'] = $giftee;
            $data['people'][$i]['pin_hash'] = password_hash($pin, PASSWORD_DEFAULT);
            $data['people'][$i]['drawn_at'] = date('c');
            return ['save' => $data, 'result' => giftee_view($data, $data['people'][$i])];
        }, true);
        echo json_encode($result);
        break;

    case 'mine':
        echo json_encode(with_data(function ($data) use ($name, $pin) {
            $i = find_person($data, $name);
            if ($i === null) fail(404, 'That name is not on the list.');
            $p = $data['people'][$i];
            if (empty($p['giftee'])) fail(409, 'You have not picked yet.');
            if (empty($p['pin_hash'])) {
                // The organizer cleared this PIN: the first PIN typed now becomes the new one.
                if (strlen($pin) !== 4) fail(400, 'Please choose a 4-digit PIN.');
                $data['people'][$i]['pin_hash'] = password_hash($pin, PASSWORD_DEFAULT);
                return ['save' => $data, 'result' => giftee_view($data, $data['people'][$i])];
            }
            check_pin($p, $pin);
            return giftee_view($data, $p);
        }, true));
        break;

    case 'wishes':
        $wishes = array_values(array_filter(array_map(
            fn($w) => mb_substr(trim((string)$w), 0, 200), (array)($in['wishes'] ?? []))));
        $wishes = array_slice($wishes, 0, MAX_WISHES);
        echo json_encode(with_data(function ($data) use ($name, $pin, $wishes) {
            $i = find_person($data, $name);
            if ($i === null) fail(404, 'That name is not on the list.');
            check_pin($data['people'][$i], $pin);
            $data['people'][$i]['wishes'] = $wishes;
            return ['save' => $data, 'result' => giftee_view($data, $data['people'][$i])];
        }, true));
        break;

    default:
        fail(400, 'Unknown action.');
}
