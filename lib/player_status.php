<?php
// Finals registration status (Committed / Paid) per player, set on the admin page and shown on the standings.
// Defines functions only; requesting it directly is a 404.
if (realpath($_SERVER['SCRIPT_FILENAME'] ?? '') === __FILE__) { http_response_code(404); exit; }

/**
 * Where the status file and admin password hash live: outside the web root, so deploys never touch them
 * and nginx never serves them. Overridable with DFWPL_DATA_DIR for local testing.
 */
function status_data_dir(): string {
    return rtrim(getenv('DFWPL_DATA_DIR') ?: '/var/lib/dfwpl', '/');
}

/** player_id => ['committed' => bool, 'paid' => bool, 'updated' => unix time]. Empty if nothing saved yet. */
function load_player_statuses(): array {
    $file = status_data_dir() . '/player_status.json';
    $raw  = is_readable($file) ? file_get_contents($file) : false;
    $data = $raw ? json_decode($raw, true) : null;
    return is_array($data) ? $data : [];
}

/**
 * Merge $changes (player_id => ['committed' => bool, 'paid' => bool]) into the saved statuses, leaving
 * players not in $changes untouched. Locked and written via rename, so a reader never sees half a file.
 */
function update_player_statuses(array $changes): bool {
    $dir  = status_data_dir();
    $lock = @fopen("$dir/player_status.lock", 'c');
    if (!$lock || !flock($lock, LOCK_EX)) return false;

    try {
        $all = load_player_statuses();
        $now = time();
        foreach ($changes as $id => $s) {
            $new = ['committed' => !empty($s['committed']), 'paid' => !empty($s['paid'])];
            $old = $all[$id] ?? ['committed' => false, 'paid' => false];
            if ($old['committed'] === $new['committed'] && $old['paid'] === $new['paid']) continue;
            if (!$new['committed'] && !$new['paid']) {
                unset($all[$id]);
            } else {
                $all[$id] = $new + ['updated' => $now];
            }
        }

        $tmp = "$dir/player_status.json." . bin2hex(random_bytes(4)) . '.tmp';
        if (file_put_contents($tmp, json_encode($all, JSON_PRETTY_PRINT)) === false) return false;
        if (!rename($tmp, "$dir/player_status.json")) { @unlink($tmp); return false; }
        return true;
    } finally {
        flock($lock, LOCK_UN);
        fclose($lock);
    }
}

/** The pill shown on the standings for a saved status, or null for none. */
function status_label(?array $s): ?string {
    $c = !empty($s['committed']);
    $p = !empty($s['paid']);
    if ($c && $p) return 'Committed+Paid';
    if ($c) return 'Committed';
    if ($p) return 'Paid';
    return null;
}
