<?php
// Participant CSV parsing. Pure functions (no database, no output)
// so they can be tested from the command line: php tests/test_portal.php
declare(strict_types=1);

const CSV_MAX_BYTES = 2000000;
const CSV_MAX_ROWS = 20000;

// Header names accepted for each column, compared in lower case with spaces/punctuation removed.
const CSV_COLUMNS = [
    'bib' => ['bib', 'bibnumber', 'bibno'],
    'name' => ['name', 'fullname'],
    'first' => ['firstname', 'givenname', 'first'],
    'last' => ['lastname', 'surname', 'familyname', 'last'],
    'gender' => ['gender', 'sex'],
    'category' => ['category', 'agecategory', 'agegroup', 'cat'],
    // Permanent tags the participant owns: the tag's EPC in hex. Several tags: separate with | (or ; or ,).
    'tag' => ['tag', 'tags', 'epc', 'tagepc', 'permanenttag', 'permanenttags', 'permanentepc', 'rfid', 'rfidtag', 'chip'],
];

// One cell of the tag column -> list of EPCs (upper-case hex, no spaces). Returns [epcs, errors].
function parse_tag_cell(string $cell): array {
    $epcs = [];
    $errors = [];
    foreach (preg_split('/[|;,\r\n]+/', $cell) as $part) {
        $epc = strtoupper(preg_replace('/[\s:-]+/', '', $part));   // allow "E2 00 34 12" and "E2:00:34:12"
        if ($epc === '') {
            continue;
        }
        if (!preg_match('/^[0-9A-F]{2,62}$/', $epc) || strlen($epc) % 2) {
            $errors[] = "tag \"" . trim($part) . "\" must be an EPC in hexadecimal (an even number of digits, up to 62)";
        } elseif (!in_array($epc, $epcs, true)) {
            $epcs[] = $epc;
        }
    }
    return [$epcs, $errors];
}

// Validate one participant's fields. Returns [row, errors]; row is null when there are errors.
// (Tags are handled separately by parse_tag_cell.)
function check_participant(string $bibText, string $name, string $gender, string $category): array {
    $bibText = trim($bibText);
    $name = trim($name);
    $category = trim($category);
    $errors = [];
    if (!preg_match('/^\d{1,6}$/', $bibText) || (int)$bibText < 1) {
        $errors[] = "bib \"$bibText\" must be a whole number 1..999999";
    }
    if ($name === '' || mb_strlen($name) > 100) {
        $errors[] = 'name is required (max 100 characters)';
    }
    $g = ['' => '', 'm' => 'M', 'male' => 'M', 'f' => 'F', 'female' => 'F', 'x' => 'X'][strtolower(trim($gender))] ?? null;
    if ($g === null) {
        $errors[] = "gender \"$gender\" must be M, F or X (or blank)";
    }
    if (mb_strlen($category) > 30) {
        $errors[] = 'category is too long (max 30 characters)';
    }
    if ($errors) {
        return [null, $errors];
    }
    return [['bib' => (int)$bibText, 'name' => $name, 'gender' => $g, 'category' => $category, 'tags' => []], []];
}

// Excel sometimes saves every row as ONE quoted cell: "1,Thabo,Mokoena,M,Senior". A record with a
// single field that itself contains the delimiter is split again so such files import too.
function split_record(array $rec, string $delim): array {
    if (count($rec) === 1 && is_string($rec[0]) && str_contains($rec[0], $delim)) {
        return str_getcsv($rec[0], $delim, '"', '');
    }
    return $rec;
}

// Parse a participant CSV (UTF-8 text). The name can be one "name" column, or "first_name" and
// "last_name" columns (joined with a space). Returns ['rows' => [...], 'errors' => [...]].
// Either everything is valid, or `errors` says which rows to fix and nothing should be imported.
// Row numbers match what Excel shows (row 1 is the header).
function parse_participants_csv(string $csv): array {
    $errors = [];
    if (strlen($csv) > CSV_MAX_BYTES) {
        return ['rows' => [], 'errors' => ['The file is too large (max 2 MB).']];
    }
    if (!mb_check_encoding($csv, 'UTF-8')) {
        return ['rows' => [], 'errors' => ['The file is not valid UTF-8 text.']];
    }
    $csv = preg_replace('/^\xEF\xBB\xBF/', '', $csv);          // Excel's UTF-8 byte order mark

    // South African Excel often saves with ";" as the separator. Pick whichever the header row uses more.
    $firstLine = strtok($csv, "\r\n") ?: '';
    $delim = substr_count($firstLine, ';') > substr_count($firstLine, ',') ? ';' : ',';

    $fh = fopen('php://memory', 'r+');
    fwrite($fh, $csv);
    rewind($fh);
    $header = fgetcsv($fh, 0, $delim, '"', '');
    if ($header === false || $header === [null]) {
        return ['rows' => [], 'errors' => ['The file is empty.']];
    }
    $header = split_record($header, $delim);
    $col = [];
    foreach ($header as $i => $h) {
        $key = preg_replace('/[^a-z0-9]/', '', strtolower((string)$h));
        foreach (CSV_COLUMNS as $field => $aliases) {
            if (in_array($key, $aliases, true) && !isset($col[$field])) {
                $col[$field] = $i;
            }
        }
    }
    $found = implode(', ', array_map('strval', $header));
    if (!isset($col['bib'])) {
        $errors[] = "Row 1: the header row needs a \"bib\" column (found: $found).";
    }
    if (!isset($col['name']) && !isset($col['first']) && !isset($col['last'])) {
        $errors[] = "Row 1: the header row needs a \"name\" column, or \"first_name\" and \"last_name\" (found: $found).";
    }
    if ($errors) {
        return ['rows' => [], 'errors' => $errors];
    }

    $rows = [];
    $seen = [];          // bib => row number
    $tagSeen = [];       // epc => row number
    $rowNo = 1;
    while (($rec = fgetcsv($fh, 0, $delim, '"', '')) !== false) {
        $rowNo++;
        if ($rec === [null] || trim(implode('', array_map('strval', $rec))) === '') {
            continue;    // blank line
        }
        if (count($rows) >= CSV_MAX_ROWS) {
            $errors[] = 'Too many rows (max ' . CSV_MAX_ROWS . ').';
            break;
        }
        $rec = split_record($rec, $delim);
        $get = fn(string $f): string => isset($col[$f]) ? trim((string)($rec[$col[$f]] ?? '')) : '';
        $name = isset($col['name']) ? $get('name') : trim($get('first') . ' ' . $get('last'));
        [$row, $rowErrors] = check_participant($get('bib'), $name, $get('gender'), $get('category'));
        [$tags, $tagErrors] = parse_tag_cell($get('tag'));
        $rowErrors = array_merge($rowErrors, $tagErrors);
        if ($row !== null && !$tagErrors) {
            $row['tags'] = $tags;
            foreach ($tags as $epc) {
                if (isset($tagSeen[$epc])) {
                    $rowErrors[] = "tag $epc is already used on row {$tagSeen[$epc]}";
                    $row = null;
                    break;
                }
            }
        } else {
            $row = null;
        }
        if ($row !== null) {
            if (isset($seen[$row['bib']])) {
                $rowErrors[] = "bib {$row['bib']} is already used on row {$seen[$row['bib']]}";
            } else {
                $seen[$row['bib']] = $rowNo;
                foreach ($row['tags'] as $epc) {
                    $tagSeen[$epc] = $rowNo;
                }
                $rows[] = $row;
            }
        }
        foreach ($rowErrors as $e) {
            $errors[] = "Row $rowNo: $e.";
        }
    }
    fclose($fh);
    if (!$errors && !$rows) {
        $errors[] = 'The file has a header but no participants.';
    }
    return ['rows' => $errors ? [] : $rows, 'errors' => $errors];
}
