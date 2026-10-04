<?php
// Reader list and editing. Included by api.php (after lib.php and $action are set).
// The collector reads the readers table only when it starts, so changes here apply after a restart.
// Nothing here talks to a reader: IP settings are not configurable through the reader protocol (spec 2.1).
declare(strict_types=1);

if (!in_array($action, ['readers_list', 'reader_save'], true)) {
    return;
}

try {
    $pdo = db_rw();

    if ($action === 'readers_list') {
        $rows = $pdo->query('SELECT id, name, ip, port, enabled FROM readers ORDER BY id')->fetchAll();
        // What the running collector is actually using (to flag "restart needed").
        [$status, $res] = collector('GET', '/readers', null, 3);
        $live = [];
        foreach ($status === 200 ? ($res['readers'] ?? []) : [] as $r) {
            $live[$r['id']] = ['host' => $r['host'], 'port' => $r['port'], 'online' => $r['online']];
        }
        foreach ($rows as &$r) {
            $r['enabled'] = (bool)$r['enabled'];
            $l = $live[$r['id']] ?? null;
            $r['running'] = $l !== null;                      // the collector has this reader loaded
            $r['online'] = $l['online'] ?? false;
            $r['restart_needed'] = $status === 200 && (
                ($l === null && $r['enabled']) ||             // enabled but not loaded
                ($l !== null && (!$r['enabled'] || $l['host'] !== $r['ip'] || (int)$l['port'] !== (int)$r['port'])));
        }
        unset($r);
        json_out(['ok' => true, 'readers' => $rows, 'collector_ok' => $status === 200]);
    }

    $in = post_json();   // reader_save
    $name = trim((string)($in['name'] ?? ''));
    if ($name === '' || mb_strlen($name) > 50) {
        json_out(['ok' => false, 'error' => 'name is required (max 50 characters)'], 400);
    }
    $ip = trim((string)($in['ip'] ?? ''));
    if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) === false) {
        json_out(['ok' => false, 'error' => 'ip must be an IPv4 address such as 192.168.1.3'], 400);
    }
    $port = int_field($in, 'port', 1, 65535);
    $enabled = ($in['enabled'] ?? true) === false ? 0 : 1;

    if (isset($in['id'])) {
        $id = int_field($in, 'id', 1, 1000);
        $st = $pdo->prepare('UPDATE readers SET name = ?, ip = ?, port = ?, enabled = ? WHERE id = ?');
        $st->execute([$name, $ip, $port, $enabled, $id]);
        if ($st->rowCount() === 0) {
            json_out(['ok' => false, 'error' => 'unknown reader'], 404);
        }
    } else {
        // New reader: the id is the next free number (the first three follow "last IP digit - 2").
        $id = 1 + (int)$pdo->query('SELECT COALESCE(MAX(id), 0) FROM readers')->fetchColumn();
        $pdo->prepare('INSERT INTO readers(id, name, ip, port, enabled) VALUES(?,?,?,?,?)')->execute([$id, $name, $ip, $port, $enabled]);
    }
    // Two readers must not share an address: the module accepts only one client per reader.
    $dup = $pdo->prepare('SELECT id, name FROM readers WHERE ip = ? AND port = ? AND id != ? AND enabled = 1');
    $dup->execute([$ip, $port, $id]);
    $warn = $enabled && ($d = $dup->fetch()) ? "Another enabled reader ({$d['name']}) has the same address." : null;
    json_out(['ok' => true, 'id' => $id, 'warning' => $warn]);
} catch (RuntimeException $e) {
    json_out(['ok' => false, 'error' => $e->getMessage()], 503);
} catch (Throwable $e) {
    json_out(['ok' => false, 'error' => 'database error: ' . $e->getMessage()], 500);
}
