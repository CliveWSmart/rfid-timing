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
    ['bib' => 1, 'name' => 'Anna Smith', 'gender' => 'F', 'category' => 'Senior'],
    ['bib' => 2, 'name' => 'Botha, Jan', 'gender' => 'M', 'category' => 'Vet 40']], 'errors' => []]);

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
    ['bib' => 1, 'name' => 'Thabo Mokoena', 'gender' => 'M', 'category' => 'Senior'],
    ['bib' => 2, 'name' => 'Annelie van der Merwe', 'gender' => 'F', 'category' => 'Veteran']], 'errors' => []]);
$r = parse_participants_csv("\"bib;name\"\n\"5;Zoe Smith\"\n");
check('whole-line-quoted with semicolons', array_column($r['rows'], 'name'), ['Zoe Smith']);
$r = parse_participants_csv("name\nJust A Name\n");
check('a single-column file is still an error', count($r['errors']) > 0, true);
check('empty file', parse_participants_csv('')['errors'], ['The file is empty.']);
check('header only', parse_participants_csv("bib,name\n")['errors'], ['The file has a header but no participants.']);
check('invalid UTF-8', parse_participants_csv("bib,name\n1,Zo\xEB\n")['errors'], ['The file is not valid UTF-8 text.']);

// ---- single participant validation (used by the "add" form)
check('check_participant ok', check_participant(' 7 ', ' Sam ', 'M', 'Open')[0], ['bib' => 7, 'name' => 'Sam', 'gender' => 'M', 'category' => 'Open']);
check('check_participant errors', count(check_participant('7x', '', 'Q', str_repeat('x', 31))[1]), 4);

// ---- EPC -> bib
check('ASCII bib', bib_for_epc('3030303032000000'), 2);
check('ASCII bib lower case hex', bib_for_epc('3030303132000000'), 12);
check('not numeric text', bib_for_epc('4142430000000000'), null);
check('TID-like random EPC', bib_for_epc('E200341201000000'), null);
check('not hex', bib_for_epc('ZZ'), null);
check('override wins', bib_for_epc('E200341201000000', ['E200341201000000' => 77]), 77);
check('override beats convention', bib_for_epc('3030303032000000', ['3030303032000000' => 500]), 500);
check('all zero text is not a bib', bib_for_epc('3030303030000000'), null);

echo $failures ? "\n$failures FAILED\n" : "\nall passed\n";
exit($failures ? 1 : 0);
