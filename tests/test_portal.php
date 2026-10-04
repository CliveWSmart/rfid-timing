<?php
// Plain-PHP tests for the portal's pure logic. Run: php tests/test_portal.php
// No framework: each check() prints PASS/FAIL and the script exits non-zero if anything failed.
declare(strict_types=1);
require __DIR__ . '/../portal/participants_lib.php';

$failures = 0;
function check(string $label, $actual, $expected): void {
    global $failures;
    $ok = $actual === $expected;
    echo ($ok ? 'PASS ' : 'FAIL '), $label, "\n";
    if (!$ok) {
        $failures++;
        echo '   expected: ', json_encode($expected), "\n   actual:   ", json_encode($actual), "\n";
    }
}

// ---- CSV parsing
$r = parse_participants_csv("bib,name,gender,category\n1,Anna Smith,F,Senior\n2,\"Botha, Jan\",M,Vet 40\n");
check('comma CSV', $r, ['rows' => [
    ['bib' => 1, 'name' => 'Anna Smith', 'gender' => 'F', 'category' => 'Senior', 'tags' => []],
    ['bib' => 2, 'name' => 'Botha, Jan', 'gender' => 'M', 'category' => 'Vet 40', 'tags' => []]], 'errors' => []]);

$r = parse_participants_csv("Bib;Name;Gender;Age Category\r\n0012;Thandi Nkosi;female;U20\r\n13;Pieter;;\r\n");
check('semicolon, CRLF, header case, leading zeros, long gender, blank gender',
    array_column($r['rows'], 'bib') + [9 => $r['errors']], [12, 13, 9 => []]);
check('gender normalised', [$r['rows'][0]['gender'], $r['rows'][1]['gender']], ['F', '']);
check('age category alias', $r['rows'][0]['category'], 'U20');

$r = parse_participants_csv("\xEF\xBB\xBFbib,name\n5,Zoë Pretorius\n");
check('UTF-8 BOM and accents', $r['rows'][0]['name'], 'Zoë Pretorius');

$r = parse_participants_csv("bib,name\n1,A\n\n   \n2,B\n");
check('blank lines skipped', array_column($r['rows'], 'bib'), [1, 2]);

$r = parse_participants_csv("bib,name\n1,A\n2,B\n1,C\n");
check('duplicate bib rejected with row numbers', [$r['rows'], $r['errors']], [[], ['Row 4: bib 1 is already used on row 2.']]);

$r = parse_participants_csv("bib,name,gender\nabc,A,F\n2,,F\n3,C,Q\n0,D,M\n");
check('bad rows all reported, nothing imported', [count($r['rows']), count($r['errors'])], [0, 4]);
check('first error text', $r['errors'][0], 'Row 2: bib "abc" must be a whole number 1..999999.');

$r = parse_participants_csv("name,gender\nA,F\n");
check('missing bib column', count($r['errors']) === 1 && str_contains($r['errors'][0], '"bib"'), true);
$r = parse_participants_csv("bib,gender\n1,F\n");
check('missing name columns', count($r['errors']) === 1 && str_contains($r['errors'][0], 'first_name'), true);

// first_name + last_name columns, and Excel's "every row is one quoted cell" artifact
$r = parse_participants_csv("bib,first_name,last_name,gender,category\n3,Sipho,Dlamini,M,Master\n4,Lerato,,F,\n");
check('first_name + last_name joined', array_column($r['rows'], 'name'), ['Sipho Dlamini', 'Lerato']);
$r = parse_participants_csv("\xEF\xBB\xBF\"bib,first_name,last_name,gender,category\"\r\n\"1,Thabo,Mokoena,M,Senior\"\r\n\"2,Annelie,van der Merwe,F,Veteran\"\r\n");
check('whole-line-quoted rows', $r, ['rows' => [
    ['bib' => 1, 'name' => 'Thabo Mokoena', 'gender' => 'M', 'category' => 'Senior', 'tags' => []],
    ['bib' => 2, 'name' => 'Annelie van der Merwe', 'gender' => 'F', 'category' => 'Veteran', 'tags' => []]], 'errors' => []]);
$r = parse_participants_csv("\"bib;name\"\n\"5;Zoe Smith\"\n");
check('whole-line-quoted with semicolons', array_column($r['rows'], 'name'), ['Zoe Smith']);
$r = parse_participants_csv("name\nJust A Name\n");
check('a single-column file is still an error', count($r['errors']) > 0, true);
check('empty file', parse_participants_csv('')['errors'], ['The file is empty.']);
check('header only', parse_participants_csv("bib,name\n")['errors'], ['The file has a header but no participants.']);
check('invalid UTF-8', parse_participants_csv("bib,name\n1,Zo\xEB\n")['errors'], ['The file is not valid UTF-8 text.']);

// ---- permanent tags in the CSV
$r = parse_participants_csv("bib,name,tag\n1,Anna,e2 00 34 12 01 00 00 01\n2,Ben,\n3,Cara,E200341201000003|E200341201000004\n");
check('tag column: spaces and lower case allowed', $r['rows'][0]['tags'], ['E200341201000001']);
check('tag column: blank = no tag', $r['rows'][1]['tags'], []);
check('tag column: several tags separated by |', $r['rows'][2]['tags'], ['E200341201000003', 'E200341201000004']);
$r = parse_participants_csv("bib;name;permanent_tag\n1;Anna;E200341201000001\n");
check('semicolon file, header alias permanent_tag', $r['rows'][0]['tags'], ['E200341201000001']);
$r = parse_participants_csv("bib,name,EPC\n1,Anna,E200341201000001\n");
check('header alias EPC', $r['rows'][0]['tags'], ['E200341201000001']);
$r = parse_participants_csv("bib,name,tag\n1,Anna,ZZ12\n2,Ben,ABC\n");
check('bad tags are reported per row', [count($r['rows']), count($r['errors']), str_contains($r['errors'][0], 'Row 2'), str_contains($r['errors'][1], 'Row 3')], [0, 2, true, true]);
$r = parse_participants_csv("bib,name,tag\n1,Anna,E200341201000001\n2,Ben,E200341201000001\n");
check('the same tag on two rows is refused', $r['errors'], ['Row 3: tag E200341201000001 is already used on row 2.']);
$r = parse_participants_csv("bib,name\n1,Anna\n");
check('no tag column at all is fine', $r['rows'][0]['tags'], []);

// ---- single participant validation (used by the "add" form)
check('check_participant ok', check_participant(' 7 ', ' Sam ', 'M', 'Open')[0], ['bib' => 7, 'name' => 'Sam', 'gender' => 'M', 'category' => 'Open', 'tags' => []]);
check('check_participant errors', count(check_participant('7x', '', 'Q', str_repeat('x', 31))[1]), 4);

// ---- tag linking (needs the database layout, which the collector owns: build it with the real code)
require __DIR__ . '/../portal/lib.php';
require __DIR__ . '/../portal/tags_lib.php';

$dbFile = sys_get_temp_dir() . '/rfid_test_' . getmypid() . '.db';
@unlink($dbFile);
$repo = dirname(__DIR__);
shell_exec('cd ' . escapeshellarg($repo) . ' && python3 -c '
    . escapeshellarg('import sys, collector as C; db = C.Db(sys.argv[1]); db.seed_readers()') . ' ' . escapeshellarg($dbFile));
$pdo = new PDO('sqlite:' . $dbFile, null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
check('test database is the current schema version', (int)$pdo->query('PRAGMA user_version')->fetchColumn(), SCHEMA_VERSION);

$pdo->exec("INSERT INTO events(id, name) VALUES (1, 'Race A'), (2, 'Race B')");
$pdo->exec("INSERT INTO participants(event_id, bib, name) VALUES (1, 1, 'Anna'), (1, 2, 'Ben'), (2, 1, 'Anna')");
$EPC1 = 'E200341201000001'; $EPC2 = 'E200341201000002';
$TID1 = 'E20034120139F1000E8A88A4'; $TID_OTHER = 'E2003412FFFFFFFFFFFFFFFF';

function throws(callable $f): string { try { $f(); return ''; } catch (LinkException $e) { return $e->getMessage(); } }

check('link a new tag', link_tag($pdo, 1, 1, $EPC1, $TID1, false), ['already' => false, 'warnings' => []]);
check('linking the same tag to the same bib again is harmless', link_tag($pdo, 1, 1, $EPC1, $TID1, false)['already'], true);
check('tag map', event_tag_map($pdo, 1), [$EPC1 => ['bib' => 1, 'name' => 'Anna']]);
check('same tag cannot go to another bib in the event', str_contains(throws(fn() => link_tag($pdo, 1, 2, $EPC1, $TID1, false)), 'already linked to bib 1 (Anna)'), true);
check('unknown bib', str_contains(throws(fn() => link_tag($pdo, 1, 99, $EPC2, null, false)), 'no participant with bib 99'), true);
check('bib of another event is not valid here', str_contains(throws(fn() => link_tag($pdo, 2, 2, $EPC2, null, false)), 'no participant with bib 2'), true);
check('the same tag can be used in another event (reusable)', link_tag($pdo, 2, 1, $EPC1, $TID1, false)['already'], false);
check('...and is separate per event', array_keys(event_tag_map($pdo, 2)), [$EPC1]);

check('duplicate EPC on a different chip is refused', str_contains(throws(fn() => link_tag($pdo, 1, 2, $EPC1, $TID_OTHER, false)), 'same EPC'), true);
check('...even in another event', str_contains(throws(fn() => link_tag($pdo, 2, 1, $EPC1, $TID_OTHER, false)), 'same EPC'), true);
check('...and even for the bib it is already linked to', str_contains(throws(fn() => link_tag($pdo, 1, 1, $EPC1, $TID_OTHER, false)), 'same EPC'), true);

$w = link_tag($pdo, 1, 2, $EPC2, null, false)['warnings'];
check('missing TID is a warning, not an error', count($w) === 1 && str_contains($w[0], 'TID'), true);

unlink_tag($pdo, 1, $EPC2);
check('unlink', array_keys(event_tag_map($pdo, 1)), [$EPC1]);

// permanent tags: kept in the registry with their owner; reusing for someone else warns
$EPC3 = 'E200341201000003';
link_tag($pdo, 1, 2, $EPC3, 'E2003412AAAAAAAAAAAAAAAA', true);
check('registry keeps kind and owner', $pdo->query("SELECT kind, owner FROM tags WHERE epc = '$EPC3'")->fetch(), ['kind' => 'permanent', 'owner' => 'Ben']);
$pdo->exec("INSERT INTO participants(event_id, bib, name) VALUES (2, 7, 'Cara')");
$w = link_tag($pdo, 2, 7, $EPC3, 'E2003412AAAAAAAAAAAAAAAA', false)['warnings'];
check('using another person\'s permanent tag warns', count($w) === 1 && str_contains($w[0], 'permanent tag for Ben'), true);

// current event / running-event guard
check('current event with none running = latest', current_event_id($pdo), 2);
$pdo->exec("UPDATE events SET gun_ms = 1000 WHERE id = 1");
check('current event = the running one', current_event_id($pdo), 1);
$pdo->exec("INSERT INTO timing_points(id, event_id, name, kind, seq) VALUES (1, 1, 'Finish', 'finish', 1)");
$pdo->exec("INSERT INTO timing_point_readers(timing_point_id, reader_id) VALUES (1, 1), (1, 3)");
check('a reader timing a running event is flagged', reader_is_timing($pdo, 3), 'Race A');
check('a free reader is not', reader_is_timing($pdo, 2), null);
$pdo->exec("UPDATE events SET end_ms = 2000 WHERE id = 1");
check('after the event ends the reader is free', reader_is_timing($pdo, 3), null);

// ---- CSV import with permanent tags (uses the same database)
$pdo->exec("DELETE FROM event_tags; DELETE FROM tags; DELETE FROM participants;");
$pdo->exec("INSERT INTO events(id, name) VALUES (3, 'Race C') ON CONFLICT DO NOTHING");
$csv = "bib,name,tag\n1,Anna,E200341201000010\n2,Ben,\n3,Cara,E200341201000011|E200341201000012\n";
$res = import_participants($pdo, 3, parse_participants_csv($csv)['rows']);
check('import counts', $res, ['imported' => 3, 'tags_linked' => 3, 'tags_moved' => 0, 'dropped_links' => 0]);
check('permanent tags linked to the right bibs', array_map(fn($t) => $t['bib'], event_tag_map($pdo, 3)),
    ['E200341201000010' => 1, 'E200341201000011' => 3, 'E200341201000012' => 3]);
check('registry marks them permanent with the owner', $pdo->query("SELECT kind, owner FROM tags WHERE epc = 'E200341201000011'")->fetch(), ['kind' => 'permanent', 'owner' => 'Cara']);

$res = import_participants($pdo, 3, parse_participants_csv($csv)['rows']);
check('importing the same file again changes nothing', [$res['tags_linked'], $res['tags_moved'], count(event_tag_map($pdo, 3))], [0, 0, 3]);

link_tag($pdo, 3, 2, 'E200341201000099', 'E2003412AAAAAAAAAAAAAAAA', false);     // a hire tag from "Read tag"
$res = import_participants($pdo, 3, parse_participants_csv($csv)['rows']);
check('a hire tag linked with Read tag survives a re-import', isset(event_tag_map($pdo, 3)['E200341201000099']), true);

$csv2 = "bib,name,tag\n1,Anna,\n2,Ben,\n3,Cara,E200341201000011\n4,Dan,E200341201000010\n";
$res = import_participants($pdo, 3, parse_participants_csv($csv2)['rows']);
check('a permanent tag listed for another bib moves (CSV wins)', [$res['tags_moved'], event_tag_map($pdo, 3)['E200341201000010']['bib']], [1, 4]);

$csv3 = "bib,name,tag\n1,Anna,E200341201000099\n2,Ben,\n";
$msg = throws(fn() => import_participants($pdo, 3, parse_participants_csv($csv3)['rows']));
check('a CSV tag that is a hire tag on another bib is refused', str_contains($msg, 'already linked to bib 2 as an event tag'), true);
check('...and nothing changed (the old list is intact)', $pdo->query('SELECT COUNT(*) FROM participants WHERE event_id = 3')->fetchColumn(), 4);

$csv4 = "bib,name\n1,Anna\n2,Ben\n";    // bibs 3 and 4 disappear
$res = import_participants($pdo, 3, parse_participants_csv($csv4)['rows']);
check('links to bibs that left the list are dropped', [$res['dropped_links'], array_keys(event_tag_map($pdo, 3))], [3, ['E200341201000099']]);

unset($pdo);
foreach (['', '-wal', '-shm'] as $suffix) { @unlink($dbFile . $suffix); }

echo $failures ? "\n$failures FAILED\n" : "\nall passed\n";
exit($failures ? 1 : 0);
