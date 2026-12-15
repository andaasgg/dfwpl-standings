<?php
// Admin page: mark qualified players as Committed / Paid for finals. Those statuses show as pills on the
// standings page. Password-protected; the password hash lives in the data dir (see lib/player_status.php),
// never in the repo.
require __DIR__ . '/../lib/rankings.php';
require __DIR__ . '/../lib/player_status.php';

const SESSION_MAX_AGE  = 12 * 3600; // sign in again after 12 hours
const LOGIN_MAX_FAILS  = 5;         // failed passwords allowed per IP…
const LOGIN_FAIL_WINDOW = 900;      // …within 15 minutes

header('Cache-Control: no-store');
header('X-Robots-Tag: noindex, nofollow');
header('X-Frame-Options: DENY');
header('Referrer-Policy: same-origin');

$https = !empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off';
session_name('dfwpl_admin');
session_set_cookie_params([
    'lifetime' => 0,
    'path'     => '/admin/',
    'secure'   => $https,
    'httponly' => true,
    'samesite' => 'Strict',
]);
session_start();
$_SESSION['csrf'] ??= bin2hex(random_bytes(32));

$hash_file  = status_data_dir() . '/admin_password_hash';
$pass_hash  = is_readable($hash_file) ? trim((string) file_get_contents($hash_file)) : '';
$configured = $pass_hash !== '';

$logged_in = !empty($_SESSION['admin_at']) && time() - $_SESSION['admin_at'] < SESSION_MAX_AGE;
if (!$logged_in && !empty($_SESSION['admin_at'])) unset($_SESSION['admin_at']); // expired

// ── Login throttling: failed attempts per IP, kept beside the status file ──────────────────────
function recent_login_failures(string $ip): array {
    $file = status_data_dir() . '/login_attempts.json';
    $all  = is_readable($file) ? (json_decode((string) file_get_contents($file), true) ?: []) : [];
    return array_values(array_filter($all[$ip] ?? [], fn($t) => $t > time() - LOGIN_FAIL_WINDOW));
}

function record_login_failure(string $ip, bool $clear = false): void {
    $file = status_data_dir() . '/login_attempts.json';
    $all  = is_readable($file) ? (json_decode((string) file_get_contents($file), true) ?: []) : [];
    $cut  = time() - LOGIN_FAIL_WINDOW;
    foreach ($all as $k => $times) {
        $all[$k] = array_values(array_filter($times, fn($t) => $t > $cut));
        if (!$all[$k]) unset($all[$k]);
    }
    if ($clear) unset($all[$ip]); else $all[$ip][] = time();
    @file_put_contents($file, json_encode($all), LOCK_EX);
}

function redirect_self(): never {
    header('Location: ./', true, 303);
    exit;
}

// ── Form handling (POST, then redirect back so a refresh never resubmits) ─────────────────────
$login_error = null;
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!hash_equals($_SESSION['csrf'], (string) ($_POST['csrf'] ?? ''))) {
        http_response_code(400);
        exit('Your session expired. Go back, reload the page and try again.');
    }
    $action = $_POST['action'] ?? '';
    $ip     = $_SERVER['REMOTE_ADDR'] ?? 'unknown';

    if ($action === 'login' && $configured) {
        if (count(recent_login_failures($ip)) >= LOGIN_MAX_FAILS) {
            $login_error = 'Too many wrong passwords. Try again in 15 minutes.';
        } elseif (password_verify((string) ($_POST['password'] ?? ''), $pass_hash)) {
            record_login_failure($ip, clear: true);
            session_regenerate_id(true);
            $_SESSION['admin_at'] = time();
            redirect_self();
        } else {
            record_login_failure($ip);
            $login_error = 'Wrong password.';
        }
    } elseif ($action === 'logout') {
        $_SESSION = [];
        session_destroy();
        redirect_self();
    } elseif ($action === 'save' && $logged_in) {
        $changes = [];
        foreach ((array) ($_POST['ids'] ?? []) as $id) {
            if (!is_string($id) || !ctype_digit($id)) continue;
            $changes[$id] = [
                'committed' => isset($_POST['committed'][$id]),
                'paid'      => isset($_POST['paid'][$id]),
            ];
        }
        $_SESSION['flash'] = update_player_statuses($changes)
            ? ['ok', 'Saved. The standings page shows the changes now.']
            : ['err', "Couldn't save: the server's data folder isn't writable."];
        redirect_self();
    }
}

$flash = $_SESSION['flash'] ?? null;
unset($_SESSION['flash']);

// ── Data for the signed-in view ──────────────────────────────────────────────────────────────
$qualified = [];
$error     = null;
$statuses  = [];
if ($logged_in) {
    $r = load_rankings();
    $error = $r['error'];
    $qualified = array_values(array_filter($r['data']['view_results'] ?? [], 'is_qualified'));
    $statuses  = load_player_statuses();
}
$cut_max   = 32;
$n_commit  = $n_paid = $n_both = 0;
foreach ($qualified as $p) {
    $s = $statuses[(string) ($p['player_id'] ?? '')] ?? [];
    if (!empty($s['committed'])) $n_commit++;
    if (!empty($s['paid']))      $n_paid++;
    if (!empty($s['committed']) && !empty($s['paid'])) $n_both++;
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<meta name="robots" content="noindex, nofollow">
<title>Finals Registration Admin</title>
<link href="https://fonts.googleapis.com/css2?family=Bebas+Neue&family=DM+Mono:wght@400;500&family=DM+Sans:wght@400;500;600&display=swap" rel="stylesheet">
<style>
  *, *::before, *::after { box-sizing: border-box; margin: 0; padding: 0; }

  :root {
    --bg: #ffffff;
    --surface2: #f4f4f7;
    --border: #dcdce6;
    --gold: #a07000;
    --accent: #d93a10;
    --green: #2a7a52;
    --blue: #1f5fa8;
    --text: #111118;
    --muted: #6b6b80;
  }

  body {
    background: var(--bg);
    font-family: 'DM Sans', sans-serif;
    color: var(--text);
    min-height: 100vh;
  }

  .wrap { max-width: 680px; margin: 0 auto; }

  .header {
    border: 1px solid var(--border);
    border-bottom: none;
    padding: 24px 28px 20px;
    position: relative;
    display: flex;
    justify-content: space-between;
    align-items: flex-start;
    gap: 12px;
  }
  .header::before {
    content: '';
    position: absolute;
    top: 0; left: 0; right: 0;
    height: 3px;
    background: linear-gradient(90deg, var(--accent), var(--gold), var(--accent));
  }
  .eyebrow {
    font-family: 'DM Mono', monospace;
    font-size: 10px;
    letter-spacing: 0.2em;
    text-transform: uppercase;
    color: var(--accent);
    margin-bottom: 6px;
  }
  .title {
    font-family: 'Bebas Neue', sans-serif;
    font-size: 36px;
    letter-spacing: 0.04em;
    line-height: 1;
  }
  .subtitle { font-size: 13px; color: var(--muted); margin-top: 6px; }

  .btn {
    font-family: 'DM Mono', monospace;
    font-size: 11px;
    padding: 8px 14px;
    border-radius: 6px;
    border: 1px solid var(--border);
    background: var(--surface2);
    color: var(--muted);
    cursor: pointer;
    white-space: nowrap;
  }
  .btn:hover { border-color: var(--accent); color: var(--accent); }
  .btn.primary {
    background: var(--green);
    border-color: var(--green);
    color: #fff;
    font-size: 12px;
    padding: 10px 22px;
  }
  .btn.primary:hover { background: #22663f; color: #fff; }

  .panel {
    border: 1px solid var(--border);
    padding: 28px;
  }

  .login label {
    display: block;
    font-size: 13px;
    font-weight: 600;
    margin-bottom: 8px;
  }
  .login input[type=password] {
    width: 100%;
    max-width: 320px;
    display: block;
    font: inherit;
    font-size: 15px;
    padding: 9px 12px;
    border: 1px solid var(--border);
    border-radius: 6px;
    background: var(--surface2);
    margin-bottom: 14px;
    outline: none;
  }
  .login input[type=password]:focus { border-color: var(--accent); }

  .msg {
    font-size: 13px;
    padding: 10px 16px;
    border: 1px solid var(--border);
    border-bottom: none;
  }
  .msg.ok  { background: rgba(42, 122, 82, 0.08); color: var(--green); }
  .msg.err { background: #fff8f6; color: var(--accent); }
  .panel .msg { border: none; padding: 0; margin-bottom: 14px; background: none; }

  .summary {
    display: flex;
    border: 1px solid var(--border);
    border-bottom: none;
    background: var(--surface2);
  }
  .stat { flex: 1; padding: 10px 8px; text-align: center; border-right: 1px solid var(--border); }
  .stat:last-child { border-right: none; }
  .stat-val { font-family: 'Bebas Neue', sans-serif; font-size: 20px; line-height: 1; }
  .stat-val.blue  { color: var(--blue); }
  .stat-val.gold  { color: var(--gold); }
  .stat-val.green { color: var(--green); }
  .stat-label {
    font-size: 10px;
    color: var(--muted);
    text-transform: uppercase;
    letter-spacing: 0.1em;
    margin-top: 2px;
  }

  .grid {
    display: grid;
    grid-template-columns: 40px 1fr 84px 64px;
    align-items: center;
    padding: 0 16px;
  }
  .table { border: 1px solid var(--border); }
  .thead {
    background: var(--surface2);
    border-bottom: 1px solid var(--border);
    padding-top: 8px;
    padding-bottom: 8px;
  }
  .th {
    font-family: 'DM Mono', monospace;
    font-size: 10px;
    letter-spacing: 0.12em;
    text-transform: uppercase;
    color: var(--muted);
  }
  .th.c { text-align: center; }

  .row { min-height: 52px; border-bottom: 1px solid var(--border); }
  .row:last-child { border-bottom: none; }
  .row.done { background: rgba(42, 122, 82, 0.06); }

  .rank { font-family: 'Bebas Neue', sans-serif; font-size: 20px; color: var(--muted); }
  .player { min-width: 0; padding: 8px 8px 8px 0; }
  .player-name { font-size: 14px; font-weight: 600; overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }
  .player-meta { font-size: 11px; color: var(--muted); margin-top: 1px; white-space: nowrap; overflow: hidden; text-overflow: ellipsis; }

  .check {
    display: flex;
    justify-content: center;
    align-items: center;
    align-self: stretch;
    cursor: pointer;
  }
  .check input { width: 20px; height: 20px; cursor: pointer; }
  .check.committed input { accent-color: var(--blue); }
  .check.paid input { accent-color: var(--gold); }

  .cut-line {
    padding: 6px 16px;
    background: #fff8f6;
    border-top: 2px dashed var(--accent);
    border-bottom: 2px dashed var(--accent);
    font-family: 'DM Mono', monospace;
    font-size: 10px;
    letter-spacing: 0.15em;
    text-transform: uppercase;
    color: var(--accent);
  }

  .savebar {
    position: sticky;
    bottom: 0;
    display: flex;
    justify-content: space-between;
    align-items: center;
    gap: 12px;
    padding: 12px 16px;
    background: rgba(255, 255, 255, 0.95);
    border: 1px solid var(--border);
    border-top: none;
  }
  .savebar .hint { font-size: 12px; color: var(--muted); }
  .savebar .hint.dirty { color: var(--accent); }

  .footer {
    border: 1px solid var(--border);
    border-top: none;
    background: var(--surface2);
    padding: 10px 16px;
    display: flex;
    justify-content: space-between;
    font-family: 'DM Mono', monospace;
    font-size: 11px;
  }
  .footer a { color: var(--muted); text-decoration: none; }
  .footer a:hover { color: var(--accent); }

  .empty { padding: 32px 24px; text-align: center; color: var(--muted); font-size: 13px; }

  @media (max-width: 520px) {
    .header { padding: 20px 16px 16px; }
    .panel  { padding: 20px 16px; }
    .grid   { grid-template-columns: 30px 1fr 76px 48px; padding: 0 12px; }
  }
</style>
</head>
<body>
<div class="wrap">
  <div class="header">
    <div>
      <div class="eyebrow">DFW Pinball League &middot; Admin</div>
      <div class="title">Finals Registration</div>
      <div class="subtitle">Mark qualified players as committed and paid</div>
    </div>
    <?php if ($logged_in): ?>
      <form method="post">
        <input type="hidden" name="csrf" value="<?= esc($_SESSION['csrf']) ?>">
        <button class="btn" name="action" value="logout">Log out</button>
      </form>
    <?php endif; ?>
  </div>

  <?php if (!$configured): ?>
    <div class="panel">
      <p class="msg err">The admin password hasn't been set up on this server yet.</p>
    </div>

  <?php elseif (!$logged_in): ?>
    <form class="panel login" method="post">
      <?php if ($login_error): ?><p class="msg err"><?= esc($login_error) ?></p><?php endif; ?>
      <input type="hidden" name="csrf" value="<?= esc($_SESSION['csrf']) ?>">
      <input type="hidden" name="action" value="login">
      <label for="password">Admin password</label>
      <input type="password" id="password" name="password" autocomplete="current-password" required autofocus>
      <button class="btn primary">Log in</button>
    </form>

  <?php else: ?>
    <?php if ($flash): ?><div class="msg <?= esc($flash[0]) ?>"><?= esc($flash[1]) ?></div><?php endif; ?>

    <div class="summary">
      <div class="stat"><div class="stat-val"><?= count($qualified) ?></div><div class="stat-label">Qualified</div></div>
      <div class="stat"><div class="stat-val blue"><?= $n_commit ?></div><div class="stat-label">Committed</div></div>
      <div class="stat"><div class="stat-val gold"><?= $n_paid ?></div><div class="stat-label">Paid</div></div>
      <div class="stat"><div class="stat-val green"><?= $n_both ?></div><div class="stat-label">Both</div></div>
    </div>

    <form method="post" id="status-form">
      <input type="hidden" name="csrf" value="<?= esc($_SESSION['csrf']) ?>">
      <input type="hidden" name="action" value="save">
      <div class="table">
        <div class="grid thead">
          <div class="th">#</div>
          <div class="th">Qualified Player</div>
          <div class="th c">Committed</div>
          <div class="th c">Paid</div>
        </div>
        <?php if ($error): ?>
          <div class="empty">&#9888; <?= esc($error) ?></div>
        <?php elseif (!$qualified): ?>
          <div class="empty">No players have qualified yet.</div>
        <?php endif; ?>
        <?php foreach ($qualified as $i => $p):
          $id   = (string) ($p['player_id'] ?? '');
          if (!ctype_digit($id)) continue;
          $s    = $statuses[$id] ?? [];
          $c    = !empty($s['committed']);
          $paid = !empty($s['paid']);
          $loc  = implode(', ', array_filter([$p['city'] ?? '', $p['stateprov'] ?? '']));
        ?>
          <?php if ($i === $cut_max): ?>
            <div class="cut-line">Cut line &mdash; top <?= $cut_max ?> above</div>
          <?php endif; ?>
          <div class="grid row<?= $c && $paid ? ' done' : '' ?>">
            <input type="hidden" name="ids[]" value="<?= esc($id) ?>">
            <div class="rank"><?= (int) ($p['position'] ?? $i + 1) ?></div>
            <div class="player">
              <div class="player-name"><?= esc($p['name'] ?? 'Unknown') ?></div>
              <div class="player-meta"><?= esc((string) ($p['event_count'] ?? '')) ?> events<?= $loc ? ' &middot; ' . esc($loc) : '' ?></div>
            </div>
            <label class="check committed" title="Committed">
              <input type="checkbox" name="committed[<?= esc($id) ?>]" <?= $c ? 'checked' : '' ?> aria-label="<?= esc(($p['name'] ?? '') . ' committed') ?>">
            </label>
            <label class="check paid" title="Paid">
              <input type="checkbox" name="paid[<?= esc($id) ?>]" <?= $paid ? 'checked' : '' ?> aria-label="<?= esc(($p['name'] ?? '') . ' paid') ?>">
            </label>
          </div>
        <?php endforeach; ?>
      </div>
      <?php if ($qualified): ?>
        <div class="savebar">
          <span class="hint" id="save-hint">No unsaved changes</span>
          <button class="btn primary">Save</button>
        </div>
      <?php endif; ?>
    </form>
  <?php endif; ?>

  <div class="footer">
    <a href="../">&larr; Standings</a>
    <?php if ($logged_in): ?><span style="color:var(--muted)">Signed in</span><?php endif; ?>
  </div>
</div>

<?php if ($logged_in && $qualified): ?>
<script>
// Flag unsaved checkbox changes, and warn before leaving with them.
const form = document.getElementById('status-form');
const hint = document.getElementById('save-hint');
let dirty = false, submitting = false;
form.addEventListener('change', e => {
  const row = e.target.closest('.row');
  const boxes = row.querySelectorAll('input[type=checkbox]');
  row.classList.toggle('done', boxes[0].checked && boxes[1].checked);
  dirty = true;
  hint.textContent = 'Unsaved changes';
  hint.classList.add('dirty');
});
form.addEventListener('submit', () => { submitting = true; });
window.addEventListener('beforeunload', e => { if (dirty && !submitting) e.preventDefault(); });
</script>
<?php endif; ?>
</body>
</html>
