<?php
/**
 * המסדר - נתוני שימוש (דף מנהל).
 * הסיסמה ההתחלתית מגיעה עם האתר ב-api/data/admin.json.
 * סיסמה ששונתה מהדף נשמרת ב-api/data/admin-local.json, שלא נמצא בקובץ האתר,
 * ולכן העלאה של גרסה חדשה לא דורסת אותה. התיקייה חסומה לגישה מהדפדפן.
 */
session_start();
date_default_timezone_set('Asia/Jerusalem');
header('Cache-Control: no-store');
header('X-Robots-Tag: noindex');

$dataDir = __DIR__ . '/api/data';
$baseFile = $dataDir . '/admin.json';
$localFile = $dataDir . '/admin-local.json';
function readCfg($f) { return is_file($f) ? json_decode((string)file_get_contents($f), true) : null; }
$cfg = readCfg($localFile) ?: readCfg($baseFile);
$error = '';
$notice = '';
$showChange = false;

if (isset($_GET['logout'])) { session_destroy(); header('Location: admin.php'); exit; }

if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'change') {
  usleep(400000); // slow down guessing
  $showChange = true;
  $new = (string)($_POST['new'] ?? '');
  if (!$cfg || !password_verify((string)($_POST['current'] ?? ''), $cfg['hash'] ?? '')) {
    $error = 'הסיסמה הנוכחית שגויה';
  } elseif (mb_strlen($new) < 6) {
    $error = 'הסיסמה החדשה צריכה להיות באורך 6 תווים לפחות';
  } elseif ($new !== (string)($_POST['new2'] ?? '')) {
    $error = 'הסיסמה החדשה והאימות שלה לא זהים';
  } else {
    $json = json_encode(['hash' => password_hash($new, PASSWORD_DEFAULT), 'changed' => date('c')]);
    if (@file_put_contents($localFile, $json, LOCK_EX) === false) {
      $error = 'לא הצלחתי לשמור את הסיסמה החדשה (אין הרשאת כתיבה לתיקייה api/data)';
    } else {
      @chmod($localFile, 0600);
      $cfg = readCfg($localFile);
      $showChange = false;
      $notice = 'הסיסמה שונתה. מעכשיו נכנסים עם הסיסמה החדשה.';
      session_regenerate_id(true);
      $_SESSION['hamesader_admin'] = true;
    }
  }
} elseif ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['password'])) {
  usleep(400000);
  if ($cfg && password_verify($_POST['password'], $cfg['hash'] ?? '')) {
    session_regenerate_id(true);
    $_SESSION['hamesader_admin'] = true;
    header('Location: admin.php'); exit;
  }
  $error = 'סיסמה שגויה';
}
if (isset($_GET['change'])) $showChange = true;
$authed = !empty($_SESSION['hamesader_admin']);

function h($s) { return htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8'); }
function dmy($d) { return date('d/m/Y', strtotime($d)); }

/* ---------- read the statistics ---------- */
$todayStr = date('Y-m-d');
$from30 = date('Y-m-d', strtotime('-29 day'));
$days = [];
for ($k = 0; $k < 30; $k++) {
  $days[date('Y-m-d', strtotime("-$k day"))] = ['visit' => [], 'new' => 0, 'opens' => 0, 'icon' => 0, 'install' => [], 'register' => []];
}
$visitors = []; $installs = []; $registered = []; $opens = 0;
$firstSeen = []; $firstSrc = [];
$dataFrom = null;

if ($authed) {
  foreach (glob($dataDir . '/events-*.csv') ?: [] as $f) {
    $fh = fopen($f, 'r');
    if (!$fh) continue;
    while (($line = fgets($fh)) !== false) {
      $p = explode(',', trim($line));
      if (count($p) < 4) continue;
      [$date, $e, $m, $id] = $p;
      $src = $p[4] ?? '';
      if ($dataFrom === null || $date < $dataFrom) $dataFrom = $date;
      $inRange = isset($days[$date]);
      switch ($e) {
        case 'visit':
          $visitors[$id] = 1;
          if (!isset($firstSeen[$id]) || $date < $firstSeen[$id]) $firstSeen[$id] = $date;
          if ($src !== '') $firstSrc[$id] = $src;
          if ($inRange) $days[$date]['visit'][$id] = 1;
          break;
        case 'open':
          $opens++;
          if ($inRange) { $days[$date]['opens']++; if ($m !== 'web') $days[$date]['icon']++; }
          break;
        case 'install':
          $installs[$id] = 1;
          if ($inRange) $days[$date]['install'][$id] = 1;
          break;
        case 'register':
          $registered[$id] = 1;
          if ($inRange) $days[$date]['register'][$id] = 1;
          break;
      }
    }
    fclose($fh);
  }
}

/* new visitors per day and where they came from */
$sources = [];
foreach ($firstSeen as $id => $d) {
  if (isset($days[$d])) $days[$d]['new']++;
  $s = $firstSrc[$id] ?? 'unknown';
  if (!isset($sources[$s])) $sources[$s] = ['today' => 0, 'd30' => 0, 'all' => 0];
  $sources[$s]['all']++;
  if ($d >= $from30) $sources[$s]['d30']++;
  if ($d === $todayStr) $sources[$s]['today']++;
}
uasort($sources, fn($a, $b) => $b['all'] <=> $a['all'] ?: $b['d30'] <=> $a['d30']);
$totalNew = max(1, array_sum(array_column($sources, 'all')));
$maxSrc = max(1, ...array_column($sources ?: [['all' => 0]], 'all'));

function srcLabel($s) {
  $fixed = [
    'direct' => 'קישור ישיר (וואטסאפ, הודעה, מועדפים)',
    'el-habriut.co.il' => 'האתר el-habriut.co.il',
    'android' => 'אפליקציית האנדרואיד (קובץ APK)',
    'unknown' => 'לא ידוע (לפני שהתחלנו לבדוק מקור)',
  ];
  if (isset($fixed[$s])) return $fixed[$s];
  if (preg_match('/(^|\.)google\./', $s)) return 'חיפוש בגוגל (' . $s . ')';
  if (preg_match('/facebook\.com$|^fb\./', $s)) return 'פייסבוק';
  if (preg_match('/instagram\.com$/', $s)) return 'אינסטגרם';
  if (preg_match('/whatsapp\.com$|^wa\.me$/', $s)) return 'וואטסאפ';
  if (strpos($s, '.') !== false) return 'האתר ' . $s;
  return 'קישור מסומן (src=' . $s . ')';
}

$today = $days[$todayStr];
$maxVisit = max(1, ...array_values(array_map(fn($d) => count($d['visit']), $days)));
$updated = date('d/m/Y H:i');
?>
<!doctype html>
<html lang="he" dir="rtl">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="robots" content="noindex">
<title>המסדר - נתוני שימוש</title>
<link rel="icon" href="icons/icon-32.png">
<link href="https://fonts.googleapis.com/css2?family=Assistant:wght@400;600;700&family=Rubik:wght@600;700&display=swap" rel="stylesheet">
<style>
  :root { --bg:#FBF8F3; --surface:#fff; --ink:#1E1B2E; --muted:#6B6780; --line:#ECE6DC; --head:#F4EFE7; --brand:#3B2E8A; --bar:#3B2E8A; --hot:#D9822B; --ok:#268452; --ok-soft:#E5F3EA; --today:#EEF6F0; }
  * { box-sizing: border-box; }
  body { margin:0; background:var(--bg); color:var(--ink); font-family:Assistant, system-ui, sans-serif; font-size:15px; }
  .wrap { max-width: 920px; margin: 0 auto; padding: 18px 14px 40px; }
  h1 { font-family: Rubik, sans-serif; font-size: 24px; margin: 0; }
  h2 { font-family: Rubik, sans-serif; font-size: 17px; margin: 26px 0 10px; }
  header { display:flex; align-items:flex-start; gap:12px; margin-bottom: 14px; }
  header .sp { flex:1; }
  header .links { display:flex; gap:14px; font-size:14px; padding-top:6px; }
  a { color: var(--brand); font-weight:600; }
  .sub { color:var(--muted); font-size:13px; margin-top:2px; }
  .banner { background:var(--ok-soft); color:#1F5E3B; border:1px solid #CFE7D7; border-radius:12px; padding:10px 14px; font-size:14px; margin-bottom:14px; }
  .banner.info { background:#ECE9FB; color:var(--brand); border-color:#DAD4F5; }
  .tiles { display:grid; grid-template-columns: repeat(4, 1fr); gap:10px; }
  @media (max-width: 640px) { .tiles { grid-template-columns: repeat(2, 1fr); } }
  .tile { background:var(--surface); border:1px solid var(--line); border-radius:16px; padding:14px; text-align:center; }
  .tile b { display:block; font-family:Rubik, sans-serif; font-size:30px; color:var(--ink); font-variant-numeric: tabular-nums; line-height:1.15; }
  .tile strong { display:block; font-size:15px; margin-top:2px; }
  .tile span { display:block; color: var(--muted); font-size: 12.5px; margin-top:4px; line-height:1.4; }
  .box { background:var(--surface); border:1px solid var(--line); border-radius:16px; overflow:hidden; }
  .scroll { overflow-x:auto; }
  table { width:100%; border-collapse:collapse; font-variant-numeric: tabular-nums; }
  th, td { padding:10px 12px; text-align:center; border-bottom:1px solid var(--line); white-space:nowrap; }
  tr:last-child td { border-bottom:0; }
  th { background:var(--head); color:var(--muted); font-weight:600; font-size:13px; }
  td:first-child, th:first-child { text-align:start; }
  td.src { white-space:normal; }
  tr.today td { background:var(--today); }
  .hot { color: var(--hot); font-weight:700; }
  .barcell { display:flex; align-items:center; justify-content:flex-end; gap:8px; }
  .bar { display:inline-block; height:7px; min-width:3px; border-radius:99px; background:var(--bar); opacity:.85; }
  .zero { color:#B5B0C2; }
  .note { color:var(--muted); font-size:13.5px; line-height:1.7; margin-top:20px; }
  .note b { color:var(--ink); }
  .login { max-width:380px; margin: 10vh auto 0; text-align:center; background:var(--surface); border:1px solid var(--line); border-radius:22px; padding:22px; }
  .login input { width:100%; height:46px; border-radius:12px; border:1px solid var(--line); padding:0 14px; font-size:16px; font-family:inherit; margin-top:10px; }
  .btn { width:100%; height:46px; border:0; border-radius:12px; background:var(--brand); color:#fff; font-size:16px; font-weight:700; font-family:inherit; cursor:pointer; margin-top:12px; }
  .err { color:#C0392B; font-weight:600; margin:10px 0 0; }
  .ok { color:var(--ok); font-weight:600; margin:10px 0 0; }
  .alt { display:inline-block; margin-top:14px; font-size:14px; }
</style>
</head>
<body>
<div class="wrap">
<?php if (!$cfg): ?>
  <div class="login"><h1>הדף עוד לא מוגדר</h1><p class="sub">חסר הקובץ api/data/admin.json. צריך להעלות את קובץ האתר המלא.</p></div>
<?php elseif ($showChange): ?>
  <form class="login" method="post" action="admin.php">
    <input type="hidden" name="action" value="change">
    <img src="icons/icon-96.png" width="64" height="64" alt="" style="border-radius:18px">
    <h1>שינוי סיסמה</h1>
    <input type="password" name="current" placeholder="הסיסמה הנוכחית" required autocomplete="current-password" autofocus>
    <input type="password" name="new" placeholder="סיסמה חדשה (6 תווים לפחות)" required minlength="6" autocomplete="new-password">
    <input type="password" name="new2" placeholder="הסיסמה החדשה שוב" required minlength="6" autocomplete="new-password">
    <?php if ($error): ?><p class="err"><?= h($error) ?></p><?php endif; ?>
    <button class="btn">שמירת הסיסמה החדשה</button>
    <a class="alt" href="admin.php">חזרה</a>
  </form>
<?php elseif (!$authed): ?>
  <form class="login" method="post" action="admin.php">
    <img src="icons/icon-96.png" width="64" height="64" alt="" style="border-radius:18px">
    <h1>המסדר - נתוני שימוש</h1>
    <input type="password" name="password" placeholder="סיסמה" autofocus required autocomplete="current-password">
    <?php if ($error): ?><p class="err"><?= h($error) ?></p><?php endif; ?>
    <button class="btn">כניסה</button>
    <a class="alt" href="?change=1">שינוי סיסמה</a>
  </form>
<?php else: ?>
  <script>try { localStorage.setItem('hamesader.stats.admin', '1'); } catch (e) {}</script>
  <header>
    <div class="sp">
      <h1>המסדר - נתוני שימוש</h1>
      <div class="sub">נתונים מ-<?= h($dataFrom ? dmy($dataFrom) : dmy($todayStr)) ?> ועד היום · עודכן <?= h($updated) ?></div>
    </div>
    <div class="links"><a href="?change=1">שינוי סיסמה</a><a href="?logout=1">יציאה</a></div>
  </header>

  <?php if ($notice): ?><div class="banner info"><?= h($notice) ?></div><?php endif; ?>
  <div class="banner">✓ המכשיר הזה מזוהה כמכשיר מנהל: הכניסות שלך ממנו לאפליקציה לא נספרות.</div>

  <div class="tiles">
    <div class="tile"><b><?= count($visitors) ?></b><strong>מבקרים (מכשירים)</strong><span>מכשירים שונים שפתחו את האפליקציה</span></div>
    <div class="tile"><b><?= count($installs) ?></b><strong>התקנות</strong><span>התקינו, או פתחו מהאייקון במסך הבית</span></div>
    <div class="tile"><b><?= count($registered) ?></b><strong>נרשמו</strong><span>הזינו שם במסך הפתיחה</span></div>
    <div class="tile"><b><?= $opens ?></b><strong>פתיחות</strong><span>סך כל הכניסות לאפליקציה</span></div>
  </div>

  <h2>היום</h2>
  <div class="tiles">
    <div class="tile"><b><?= count($today['visit']) ?></b><strong>מבקרים היום</strong></div>
    <div class="tile"><b><?= $today['new'] ?></b><strong>מבקרים חדשים</strong></div>
    <div class="tile"><b><?= count($today['install']) ?></b><strong>התקנות חדשות</strong></div>
    <div class="tile"><b><?= $today['opens'] ?></b><strong>פתיחות</strong></div>
  </div>

  <h2>מאיפה הגיעו מבקרים חדשים</h2>
  <div class="box scroll">
    <table>
      <thead><tr><th>מקור</th><th>היום</th><th>30 יום</th><th>מההתחלה</th><th>אחוז</th></tr></thead>
      <tbody>
      <?php if (!$sources): ?>
        <tr><td colspan="5" class="zero">עוד אין נתונים</td></tr>
      <?php endif; ?>
      <?php foreach ($sources as $s => $c): ?>
        <tr>
          <td class="src"><?= h(srcLabel($s)) ?></td>
          <td><?= $c['today'] ?></td>
          <td><?= $c['d30'] ?></td>
          <td><div class="barcell"><span class="bar" style="width:<?= round($c['all'] / $maxSrc * 90) ?>px"></span><?= $c['all'] ?></div></td>
          <td><?= round($c['all'] / $totalNew * 100) ?>%</td>
        </tr>
      <?php endforeach; ?>
      </tbody>
    </table>
  </div>

  <h2>30 הימים האחרונים</h2>
  <div class="box scroll">
    <table>
      <thead><tr><th>תאריך</th><th>מבקרים</th><th>חדשים</th><th>פתיחות</th><th>מהאייקון</th><th>התקנות</th><th>נרשמו</th></tr></thead>
      <tbody>
      <?php foreach ($days as $d => $r):
        $v = count($r['visit']); $ins = count($r['install']); $reg = count($r['register']);
        $z = fn($n, $hot = false) => $n ? ($hot ? '<span class="hot">' . $n . '</span>' : $n) : '<span class="zero">0</span>'; ?>
        <tr class="<?= $d === $todayStr ? 'today' : '' ?>">
          <td><?= dmy($d) ?></td>
          <td><div class="barcell"><?php if ($v): ?><span class="bar" style="width:<?= max(3, round($v / $maxVisit * 60)) ?>px"></span><?php endif; ?><?= $z($v, $v >= 4) ?></div></td>
          <td><?= $z($r['new'], $r['new'] >= 4) ?></td>
          <td><?= $z($r['opens']) ?></td>
          <td><?= $z($r['icon']) ?></td>
          <td><?= $z($ins) ?></td>
          <td><?= $z($reg) ?></td>
        </tr>
      <?php endforeach; ?>
      </tbody>
    </table>
  </div>

  <p class="note">
    <b>איך קוראים:</b> כל מכשיר מקבל מזהה אקראי ואנונימי. לא נשמרים שמות, טלפונים, כתובות IP או תוכן שנשמר באפליקציה.
    <b>מבקרים</b> = מכשירים שונים שפתחו את המסדר (כל מכשיר נספר פעם אחת ביום). <b>חדשים</b> = מכשירים שנכנסו בפעם הראשונה באותו יום.
    <b>פתיחות</b> = כל פתיחה של האפליקציה, ו<b>מהאייקון</b> = פתיחות מהאפליקציה המותקנת (אייקון במסך הבית או אפליקציית האנדרואיד).
    <b>התקנות</b> = מכשירים שהתקינו את האפליקציה, מהאתר או מקובץ האנדרואיד. <b>נרשמו</b> = הזינו שם במסך הפתיחה.
    <b>מקור</b> נבדק רק בכניסה הראשונה של מכשיר: "קישור ישיר" הוא קישור שנפתח מוואטסאפ, הודעה או מועדפים (בלי אתר מפנה).
    כדי לדעת מאיפה הגיעו, אפשר להוסיף לקישור סימון, למשל el-habriut.co.il/hamesader/?src=newsletter, והוא יופיע בטבלה כ"קישור מסומן".
    המכשיר שממנו נכנסת לדף הזה מסומן כמכשיר מנהל, והכניסות שלך ממנו לא נספרות.
  </p>
<?php endif; ?>
</div>
</body>
</html>
