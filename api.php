<?php
// Čeker — prijem i deljenje PDF rezervacija između računara i telefona.
// PROMENI ključ ispod (bilo koja reč/broj koju ćeš ukucati jednom na računaru i telefonu).
// Ključevi: svako ima svoj. Da ukineš nekome pristup – obriši njegov red.
const KLJUCEVI = [
  'promeni-me-1234' => 'Borko',        // tvoj PDA, računar, LogikUCeker
  'promeni-me-vp'      => 'Veleprodaja',
  'promeni-me-pedja' => 'Pedja',  // kolega iz veleprodaje
];
const DANA_CUVANJA = 7;           // PDF-ovi stariji od ovoga se brišu sami
const MAX_MB = 10;

date_default_timezone_set('Europe/Belgrade');
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
$dir = __DIR__ . '/pdf';
if (!is_dir($dir)) { mkdir($dir, 0750, true); }
if (!file_exists("$dir/.htaccess")) { file_put_contents("$dir/.htaccess", "Require all denied\nDeny from all\n"); }
if (!file_exists("$dir/index.html")) { file_put_contents("$dir/index.html", ''); }
foreach (['stare', 'cekanje'] as $sd) { if (!is_dir("$dir/$sd")) mkdir("$dir/$sd", 0750, true); }

function odgovor($data, $code = 200) { http_response_code($code); echo json_encode($data, JSON_UNESCAPED_UNICODE); exit; }

$a = $_GET['a'] ?? '';
if ($a === 'ping') odgovor(['ok' => true]);

$key = $_SERVER['HTTP_X_KLJUC'] ?? ($_POST['k'] ?? '');
if (isset(KLJUCEVI['promeni-me-1234'])) odgovor(['err' => 'Ključ nije podešen u api.php'], 500);
$KO_KLJUC = null;
if (is_string($key)) foreach (KLJUCEVI as $k => $ime) if (hash_equals(mb_strtolower(trim((string)$k)), mb_strtolower(trim($key)))) { $KO_KLJUC = $ime; break; }   // velika/mala slova i razmaci nisu bitni
if ($KO_KLJUC === null) { usleep(400000); odgovor(['err' => 'Pogrešan ključ'], 403); }

// meta podaci: verzija, otisak sadržaja (sha1), ko je poslao i kada
$metaF = "$dir/meta.json";
function meta_read($f) { $m = @json_decode(@file_get_contents($f), true); return is_array($m) ? $m : []; }
function meta_write($f, $m) { $tmp = "$f.tmp"; file_put_contents($tmp, json_encode($m, JSON_UNESCAPED_UNICODE), LOCK_EX); rename($tmp, $f); }
$lock = fopen("$dir/.lock", 'c'); flock($lock, LOCK_EX);
$META = meta_read($metaF);

// čišćenje starih
$dirty = false;
foreach (glob("$dir/*.{pdf,xls}", GLOB_BRACE) as $f) {
  if (filemtime($f) < time() - DANA_CUVANJA * 86400) {
    $b = basename($f);
    $ext = strtolower(pathinfo($b, PATHINFO_EXTENSION));
    $stem = substr($b, 0, -(strlen($ext) + 1));
    @unlink($f);
    foreach (glob("$dir/stare/" . $stem . ".v*." . $ext) as $o) @unlink($o);
    @unlink("$dir/cekanje/$b");
    unset($META[$b]);
    $dirty = true;
  }
}
foreach (array_keys($META) as $k) { if (!is_file("$dir/$k")) { unset($META[$k]); $dirty = true; } }
if ($dirty) meta_write($metaF, $META);
const LOCK_SATI = 12;   // zaključavanje ističe samo od sebe posle ovoliko sati
function aktivan_lock($m) { $l = $m['lock'] ?? null; return ($l && ($l['t'] ?? 0) > time() - LOCK_SATI * 3600) ? $l : null; }
function arhiviraj($dir, $nm, $old) { @copy("$dir/$nm", "$dir/stare/" . substr($nm, 0, -4) . '.v' . (int)$old['v'] . '.pdf'); }
function istorija($old, $bilo) { $h = ($old && $bilo) ? ($old['hist'] ?? []) : []; if ($old && $bilo) $h[] = ['v' => $old['v'], 't' => $old['t'], 'ko' => $old['ko'] ?? '']; return $h; }
function kratko($s) { $s = trim(preg_replace('/[\x00-\x1F<>]+/u', '', (string)$s)); return mb_substr($s, 0, 40); }

function ime($n) {
  $n = basename((string)$n);
  $ext = preg_match('/\.xls$/i', $n) ? '.xls' : '.pdf';
  $n = preg_replace('/\.(pdf|xls)$/i', '', $n);
  $n = preg_replace('/[^A-Za-z0-9._-]+/', '_', $n);
  $n = trim($n, '._-');
  return $n === '' ? '' : substr($n, 0, 80) . $ext;
}

// Mapa regala (mapa-regala.html): rezervna kopija na serveru – GET čita, POST snima (čuva i 15 prethodnih)
if ($a === 'regali') {
  $f = "$dir/regali.json";
  if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $d = (string)($_POST['d'] ?? '');
    if (strlen($d) > 3000000) odgovor(['err' => 'Prevelika mapa'], 413);
    $j = json_decode($d, true);
    if (!is_array($j) || !isset($j['racks']) || !is_array($j['racks'])) odgovor(['err' => 'Neispravni podaci'], 400);
    @mkdir("$dir/stare", 0755, true);
    if (is_file($f)) { @copy($f, "$dir/stare/regali-" . date('Ymd-His', filemtime($f)) . '.json'); $st = glob("$dir/stare/regali-*.json"); sort($st); while (count($st) > 15) @unlink(array_shift($st)); }
    $tmp = "$f.tmp"; file_put_contents($tmp, json_encode(['t' => time(), 'ko' => $KO_KLJUC, 'd' => $j], JSON_UNESCAPED_UNICODE), LOCK_EX); rename($tmp, $f);
    odgovor(['ok' => true, 't' => time()]);
  }
  if (!is_file($f)) odgovor(['ok' => true, 'prazno' => true]);
  header('Content-Type: application/json; charset=utf-8'); readfile($f); exit;
}

// "Srce" LogikUCeker-a: posle svakog prolaza javi da je živ (Čeker na PDA prikazuje 🟢/🔴)
if ($a === 'srce') {
  if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $s = ['t' => time(), 'ko' => kratko($_POST['ko'] ?? ''), 'sledeci' => (int)($_POST['sledeci'] ?? 0),
          'poruka' => mb_substr(trim(preg_replace('/[\x00-\x1F<>]+/u', '', (string)($_POST['poruka'] ?? ''))), 0, 160)];
    file_put_contents("$dir/srce.json", json_encode($s, JSON_UNESCAPED_UNICODE), LOCK_EX);
    odgovor(['ok' => true]);
  }
  odgovor(['srce' => @json_decode(@file_get_contents("$dir/srce.json"), true)]);
}

// ▶ Pokreni Logik sada: Čeker upiše zadatak, LogikUCeker (pita na ~20 s) ga preuzme i javlja napredak.
// Sme samo ključ sa ovog spiska (ime iz KLJUCEVI). Zadatak je uvek isti — jedan prolaz; nikakve druge komande.
const ZADATAK_SME = ['Borko'];
if ($a === 'zadatak') {
  if (!in_array($KO_KLJUC, ZADATAK_SME, true)) odgovor(['err' => 'Nemaš pravo da pokrećeš Logik'], 403);
  $zf = "$dir/zadatak.json";
  $Z = meta_read($zf);
  $zad = $Z['zad'] ?? null;
  $cisto = fn($x) => mb_substr(trim(preg_replace('/[\x00-\x1F<>]+/u', '', (string)$x)), 0, 160);
  // zaglavljeno: računar se ugasio usred rada, ili niko nije preuzeo
  if ($zad && $zad['st'] === 'radi' && ($zad['tp'] ?? $zad['t']) < time() - 2400) { $zad['st'] = 'greska'; $zad['poruka'] = 'nema javljanja 40 min (računar ugašen ili Logik zaglavljen?)'; $zad['tk'] = time(); $Z['zad'] = $zad; meta_write($zf, $Z); }
  if ($zad && $zad['st'] === 'ceka' && $zad['t'] < time() - 4 * 3600) { $zad['st'] = 'greska'; $zad['poruka'] = 'niko nije preuzeo 4 h (LogikUCeker nije upaljen?)'; $zad['tk'] = time(); $Z['zad'] = $zad; meta_write($zf, $Z); }
  if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $op = $_POST['op'] ?? '';
    if ($op === 'pokreni') {
      if ($zad && in_array($zad['st'], ['ceka', 'radi'], true)) odgovor(['ok' => true, 'vec' => 1, 'z' => $Z, 'sad' => time()]);
      $Z['zad'] = ['id' => time(), 'ko' => kratko($_POST['ko'] ?? '') ?: $KO_KLJUC, 't' => time(), 'st' => 'ceka', 'poruka' => '',
        'tip' => (($_POST['tip'] ?? '') === 'moje') ? 'moje' : 'sve'];   // moje = samo MP + Jakov
    } elseif ($op === 'otkazi') {   // poništi i zaglavljen zadatak (npr. program ugašen posle preuzimanja)
      if ($zad && in_array($zad['st'], ['ceka', 'radi'], true)) { $zad['st'] = 'otkazano'; $zad['poruka'] = 'poništeno'; $zad['tk'] = time(); $Z['zad'] = $zad; }
    } elseif ($op === 'uzmi') {   // LogikUCeker se javlja i preuzima zadatak ako postoji
      $Z['pc'] = ['t' => time(), 'ko' => kratko($_POST['ko'] ?? ''), 'st' => $cisto($_POST['st'] ?? '')];
      $uzmi = 0;
      if ($zad && $zad['st'] === 'ceka') { $zad['st'] = 'radi'; $zad['tp'] = time(); $zad['poruka'] = 'preuzeto — čekam da računar miruje'; $Z['zad'] = $zad; $uzmi = (int)$zad['id']; }
      meta_write($zf, $Z);
      odgovor(['ok' => true, 'uzmi' => $uzmi, 'tip' => $uzmi ? ($zad['tip'] ?? 'sve') : '']);
    } elseif ($op === 'javi') {   // napredak: radi / gotovo / greska
      $st = $_POST['st'] ?? '';
      if ($zad && (int)$zad['id'] === (int)($_POST['id'] ?? 0) && in_array($st, ['radi', 'gotovo', 'greska'], true) && !($zad['st'] === 'otkazano' && $st === 'radi')) {
        $zad['st'] = $st; $zad['poruka'] = $cisto($_POST['poruka'] ?? ''); $zad['tp'] = time();
        if ($st !== 'radi') $zad['tk'] = time();
        $Z['zad'] = $zad;
      }
      $Z['pc'] = ['t' => time(), 'ko' => kratko($_POST['ko'] ?? ''), 'st' => $st];
    } else odgovor(['err' => 'Nepoznata op'], 400);
    meta_write($zf, $Z);
  }
  odgovor(['ok' => true, 'z' => $Z, 'sad' => time()]);
}

if ($a === 'list') {
  $out = [];
  foreach (glob("$dir/*.{pdf,xls}", GLOB_BRACE) as $f) {
    $n = basename($f); $m = $META[$n] ?? null;
    if (!$m) { $m = ['v' => 1, 'sha' => sha1_file($f), 't' => filemtime($f), 'ko' => '']; $META[$n] = $m; meta_write($metaF, $META); }
    $lk = aktivan_lock($m);
    $pd = $m['pending'] ?? null; if ($pd && !is_file("$dir/cekanje/$n")) $pd = null;
    $out[] = ['name' => $n, 'size' => filesize($f), 't' => $m['t'], 'v' => $m['v'], 'sha' => $m['sha'], 'ko' => $m['ko'] ?? '', 'lock' => $lk, 'pending' => $pd, 'hist' => $m['hist'] ?? [], 'stanje' => $m['stanje'] ?? null, 'logik' => $m['logik'] ?? null, 'lt' => $m['lt'] ?? null];
  }
  usort($out, fn($x, $y) => $y['t'] <=> $x['t']);
  odgovor(['files' => $out, 'srce' => @json_decode(@file_get_contents("$dir/srce.json"), true), 'zad' => @json_decode(@file_get_contents("$dir/zadatak.json"), true), 'vpst' => @json_decode(@file_get_contents("$dir/vpstatus.json"), true), 'sad' => time()]);
}

if ($a === 'get') {
  $n = ime($_GET['n'] ?? '');
  $p = "$dir/$n";
  $ext = strtolower(pathinfo($n, PATHINFO_EXTENSION));
  $stem = $ext !== '' ? substr($n, 0, -(strlen($ext) + 1)) : $n;
  if (!empty($_GET['cekanje'])) $p = "$dir/cekanje/$n";
  elseif (isset($_GET['v']) && $n !== '' && (int)$_GET['v'] < (int)($META[$n]['v'] ?? 0)) $p = "$dir/stare/" . $stem . '.v' . (int)$_GET['v'] . '.' . ($ext ?: 'pdf');
  if ($n === '' || !is_file($p)) odgovor(['err' => 'Nema fajla'], 404);
  header('Content-Type: ' . ($ext === 'xls' ? 'application/vnd.ms-excel; charset=utf-8' : 'application/pdf'));
  header('X-Sha: ' . sha1_file($p));
  header('Content-Length: ' . filesize($p));
  readfile($p); exit;
}

if ($a === 'upload' && $_SERVER['REQUEST_METHOD'] === 'POST') {
  $ok = []; $bad = []; $izm = []; $zak = []; $ko = kratko($_POST['ko'] ?? '');
  $F = $_FILES['f'] ?? null;
  if (!$F) odgovor(['err' => 'Nema fajlova'], 400);
  $n = is_array($F['name']) ? count($F['name']) : 1;
  for ($i = 0; $i < $n; $i++) {
    $name = is_array($F['name']) ? $F['name'][$i] : $F['name'];
    $tmp  = is_array($F['tmp_name']) ? $F['tmp_name'][$i] : $F['tmp_name'];
    $err  = is_array($F['error']) ? $F['error'][$i] : $F['error'];
    $size = is_array($F['size']) ? $F['size'][$i] : $F['size'];
    $nm = ime($name);
    if ($err !== UPLOAD_ERR_OK || $nm === '' || $size > MAX_MB * 1048576) { $bad[] = $name; continue; }

    // Čitamo prvih 64 bajta jer tvoj .xls počinje sa UTF-8 BOM + <html...
    $h = fopen($tmp, 'rb');
    $head = $h ? fread($h, 64) : '';
    if ($h) fclose($h);

    $isPdf = (strncmp($head, '%PDF-', 5) === 0);
    $cleanHead = ltrim($head, "\xEF\xBB\xBF\x00 \t\r\n");
    $isXls = (preg_match('/\.xls$/i', $name) && (
      stripos($cleanHead, '<html') === 0 ||
      stripos($cleanHead, '<!doctype') === 0 ||
      stripos($cleanHead, '<table') === 0 ||
      stripos($cleanHead, '<?xml') === 0 ||
      strncmp($head, "\xD0\xCF\x11\xE0", 4) === 0
    ));

    if (!$isPdf && !$isXls) { $bad[] = $name; continue; }

    $sha = sha1_file($tmp);
    $old = $META[$nm] ?? null; $bilo = is_file("$dir/$nm");
    $lk = $old ? aktivan_lock($old) : null;
    if ($lk && $bilo && $old['sha'] !== $sha && mb_strtolower($lk['ko']) !== mb_strtolower($ko)) {
      if (move_uploaded_file($tmp, "$dir/cekanje/$nm")) { @chmod("$dir/cekanje/$nm", 0640); $META[$nm]['pending'] = ['ko' => $ko, 't' => time(), 'sha' => $sha]; }
      $zak[] = ['n' => $nm, 'ko' => $lk['ko'], 't' => $lk['t']]; continue;
    }
    if ($old && $bilo && $old['sha'] === $sha) { $ok[] = $nm; continue; }   // isti sadržaj — ništa se ne menja
    if ($old && $bilo) arhiviraj($dir, $nm, $old);
    if (move_uploaded_file($tmp, "$dir/$nm")) {
      @chmod("$dir/$nm", 0640);
      $v = ($old && $bilo) ? ($old['v'] + 1) : 1;
      if ($old && $bilo) $izm[] = $nm;
      $META[$nm] = ['v' => $v, 'sha' => $sha, 't' => time(), 'ko' => $ko, 'hist' => istorija($old, $bilo)] + ($lk ? ['lock' => $lk] : []) + (($old && $bilo && isset($old['stanje'])) ? ['stanje' => $old['stanje']] : []);
      $ok[] = $nm;
    } else $bad[] = $name;
  }
  meta_write($metaF, $META);
  odgovor(['ok' => $ok, 'bad' => $bad, 'izmenjeno' => $izm, 'zakljucano' => $zak]);
}


if (($a === 'lock' || $a === 'unlock') && $_SERVER['REQUEST_METHOD'] === 'POST') {
  $nm = ime($_POST['n'] ?? ''); $ko = kratko($_POST['ko'] ?? '') ?: 'PDA';
  if ($nm === '' || !isset($META[$nm])) odgovor(['err' => 'Nema fajla'], 404);
  $lk = aktivan_lock($META[$nm]);
  if ($a === 'lock') {
    if ($lk && mb_strtolower($lk['ko']) !== mb_strtolower($ko)) odgovor(['ok' => false, 'lock' => $lk]);
    $META[$nm]['lock'] = ['ko' => $ko, 't' => time()];
  } else { unset($META[$nm]['lock']); }
  meta_write($metaF, $META);
  odgovor(['ok' => true, 'lock' => $META[$nm]['lock'] ?? null]);
}

if (($a === 'prihvati' || $a === 'odbij') && $_SERVER['REQUEST_METHOD'] === 'POST') {
  $nm = ime($_POST['n'] ?? '');
  if ($nm === '' || !isset($META[$nm]) || empty($META[$nm]['pending']) || !is_file("$dir/cekanje/$nm")) odgovor(['err' => 'Nema izmene na čekanju'], 404);
  $pd = $META[$nm]['pending'];
  if ($a === 'prihvati') {
    $old = $META[$nm];
    arhiviraj($dir, $nm, $old);
    rename("$dir/cekanje/$nm", "$dir/$nm");
    $META[$nm] = ['v' => $old['v'] + 1, 'sha' => sha1_file("$dir/$nm"), 't' => time(), 'ko' => $pd['ko'], 'hist' => istorija($old, true)] + (aktivan_lock($old) ? ['lock' => $old['lock']] : []) + (isset($old['stanje']) ? ['stanje' => $old['stanje']] : []);
  } else { @unlink("$dir/cekanje/$nm"); unset($META[$nm]['pending']); }
  meta_write($metaF, $META);
  odgovor(['ok' => true, 'v' => $META[$nm]['v'], 'sha' => $META[$nm]['sha']]);
}

if ($a === 'stanje' && $_SERVER['REQUEST_METHOD'] === 'POST') {
  $nm = ime($_POST['n'] ?? ''); if ($nm === '' || !isset($META[$nm])) odgovor(['err' => 'Nema fajla'], 404);
  $st = ['ko' => kratko($_POST['ko'] ?? '') ?: 'PDA', 't' => time(), 'n' => (int)($_POST['n_st'] ?? 0), 'g' => (int)($_POST['g'] ?? 0), 'c' => (int)($_POST['c'] ?? 0), 'kom' => (int)($_POST['kom'] ?? 0)];
  $bilo = $META[$nm]['stanje'] ?? [];
  $curV = (int)($META[$nm]['v'] ?? 1);
  if (!empty($_POST['spakovano']) && !empty($bilo['spakovano']) && (int)($bilo['spak_v'] ?? $curV) === $curV) {
    $st['spakovano'] = $bilo['spakovano']; $st['spak_v'] = $curV;
    $META[$nm]['stanje'] = $st; meta_write($metaF, $META);
    odgovor(['ok' => true, 'vec' => true]);
  }
  if (!empty($_POST['spakovano'])) {
    $st['spakovano'] = time(); $st['spak_v'] = $curV;
    $rez = kratko($_POST['rez'] ?? ''); $kup = kratko($_POST['kupac'] ?? '');
    $red = implode(';', [date('Y-m-d'), date('H:i'), $nm, $rez, $kup, $st['ko'], $st['n'], $st['kom'], 'v' . ($META[$nm]['v'] ?? 1)]) . "\n";
    $dn = preg_match('/^TEST-/i', $nm) ? 'dnevnik-test.csv' : (preg_match('/^VP-/i', $nm) ? 'dnevnik-vp.csv' : 'dnevnik.csv'); // probni i veleprodajni fajlovi ne kvare pravi dnevnik
    if (!is_file("$dir/$dn")) file_put_contents("$dir/$dn", "datum;vreme;fajl;rezervacija;kupac;ko;stavki;kom;verzija\n");
    file_put_contents("$dir/$dn", $red, FILE_APPEND | LOCK_EX);
  } elseif (!empty($bilo['spakovano']) && $st['c'] >= $st['n'] && $st['n'] > 0) { $st['spakovano'] = $bilo['spakovano']; if (isset($bilo['spak_v'])) $st['spak_v'] = $bilo['spak_v']; }
  $META[$nm]['stanje'] = $st; meta_write($metaF, $META);
  odgovor(['ok' => true]);
}

// Real. status VP rezervacija iz Logika (šalje LogikUCeker): Neverifikovan / Verifikovan
if ($a === 'status' && $_SERVER['REQUEST_METHOD'] === 'POST') {
  $st = json_decode((string)($_POST['s'] ?? '{}'), true);
  if (!is_array($st)) odgovor(['err' => 'Loš status'], 400);
  $pun = ($_POST['pun'] ?? '') === '1';
  $n = 0;
  foreach ($st as $f => $v) {
    $f = basename((string)$f);
    if (!isset($META[$f]) || !is_scalar($v)) continue;
    $META[$f]['logik'] = mb_substr(trim(preg_replace('/[\x00-\x1F<>]+/u', '', (string)$v)), 0, 40); $META[$f]['lt'] = time(); $n++;
  }
  // Ceo Neverifikovan spisak je pregledan: VP koje su bile Neverifikovan, a sad ih nema → verifikovane (spakovane)
  if ($pun) foreach ($META as $f => $m) {
    if (strncasecmp($f, 'VP-', 3) === 0) $META[$f]['lt'] = time();   // pun spisak = proveren status svih VP
    if (strncasecmp($f, 'VP-', 3) === 0 && !isset($st[$f]) && strcasecmp($m['logik'] ?? '', 'Neverifikovan') === 0) { $META[$f]['logik'] = 'Verifikovan'; $n++; }
  }
  meta_write($metaF, $META);
  @file_put_contents("$dir/vpstatus.json", json_encode(['t' => time(), 'n' => count($st), 'pun' => $pun ? 1 : 0]));   // kad je status iz Logika poslednji put proveren
  odgovor(['ok' => true, 'n' => $n]);
}

if ($a === 'dnevnik') {
  $df = ($_GET['vrsta'] ?? '') === 'vp' ? 'dnevnik-vp.csv' : 'dnevnik.csv';   // veleprodaja ima svoj dnevnik
  $rows = []; if (is_file("$dir/$df")) { $l = file("$dir/$df", FILE_IGNORE_NEW_LINES); array_shift($l); $rows = array_slice($l, -300); }
  odgovor(['rows' => $rows]);
}

if ($a === 'log' && $_SERVER['REQUEST_METHOD'] === 'POST') {
  $ev = json_decode((string)($_POST['ev'] ?? '[]'), true);
  if (!is_array($ev)) odgovor(['err' => 'Loš log'], 400);
  @mkdir("$dir/log", 0755, true);
  $byDay = [];
  foreach (array_slice($ev, 0, 2000) as $e) {
    if (!is_array($e)) continue;
    $t = (int)(($e['t'] ?? 0) / 1000); if ($t <= 0) $t = time();
    $clean = []; foreach ($e as $k => $v) { if (is_scalar($v)) $clean[preg_replace('/[^a-z0-9_]/i', '', (string)$k)] = mb_substr((string)$v, 0, 200); }
    $byDay[date('Y-m-d', $t)][] = json_encode($clean, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . "\n";
  }
  foreach ($byDay as $d => $rows) file_put_contents("$dir/log/$d.jsonl", implode('', $rows), FILE_APPEND | LOCK_EX);
  odgovor(['ok' => true, 'n' => count($ev)]);
}

// 📦 Za kurira: broj kutija po paketu (rezervacija ili kupac iz porudžbina), jedan fajl po danu
if ($a === 'paket' && $_SERVER['REQUEST_METHOD'] === 'POST') {
  $d = preg_replace('/[^0-9-]/', '', (string)($_POST['d'] ?? '')); if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $d)) $d = date('Y-m-d');
  $id = mb_substr(trim((string)($_POST['id'] ?? '')), 0, 160); if ($id === '') odgovor(['err' => 'Nema id'], 400);
  @mkdir("$dir/paketi", 0755, true);
  $fp = fopen("$dir/paketi/$d.json", 'c+'); if (!$fp) odgovor(['err' => 'Ne mogu da pišem'], 500);
  flock($fp, LOCK_EX); $j = json_decode(stream_get_contents($fp), true); if (!is_array($j)) $j = [];
  $old = $j[$id] ?? [];
  $j[$id] = ['id' => $id, 'rez' => mb_substr((string)($_POST['rez'] ?? ''), 0, 120), 'kup' => mb_substr((string)($_POST['kup'] ?? ''), 0, 120), 'vr' => (($_POST['vr'] ?? '') === 'por' ? 'por' : 'mp'),
    'kut' => max(1, min(99, (int)($_POST['kut'] ?? 1))), 'ko' => mb_substr((string)($_POST['ko'] ?? $KO_KLJUC), 0, 60), 't' => $old['t'] ?? time(), 'izm' => time()];
  ftruncate($fp, 0); rewind($fp); fwrite($fp, json_encode($j, JSON_UNESCAPED_UNICODE)); fflush($fp); flock($fp, LOCK_UN); fclose($fp);
  odgovor(['ok' => 1]);
}
// 🖼 Slike artikala sa gembird.rs: traži po šifri (pa po EAN-u), slika važi samo ako stranica pretrage sadrži tu šifru/EAN.
// Keš u pdf/slike.json; „nema slike” se pamti samo 24 h pa se pokuša ponovo. dbg kaže šta je server dobio (za proveru).
function gembird_get($url) {
  if (function_exists('curl_init')) {
    $c = curl_init($url);
    curl_setopt_array($c, [CURLOPT_RETURNTRANSFER => true, CURLOPT_FOLLOWLOCATION => true, CURLOPT_TIMEOUT => 8, CURLOPT_CONNECTTIMEOUT => 5,
      CURLOPT_USERAGENT => 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) Ceker', CURLOPT_ENCODING => '']);
    $h = curl_exec($c); $code = curl_getinfo($c, CURLINFO_HTTP_CODE); $err = curl_error($c); curl_close($c);
    return [$h === false ? '' : (string)$h, $h === false ? ('curl: ' . $err) : ('HTTP ' . $code)];
  }
  $ctx = stream_context_create(['http' => ['timeout' => 8, 'header' => "User-Agent: Mozilla/5.0 Ceker\r\n"]]);
  $h = @file_get_contents($url, false, $ctx);
  return [$h === false ? '' : $h, $h === false ? 'file_get_contents nije uspeo (allow_url_fopen?)' : 'OK'];
}
if ($a === 'slike' && $_SERVER['REQUEST_METHOD'] === 'POST') {
  $in = json_decode((string)($_POST['q'] ?? '[]'), true); if (!is_array($in)) $in = [];
  $kf = "$dir/slike3.json"; $kes = is_file($kf) ? (json_decode((string)file_get_contents($kf), true) ?: []) : [];
  $out = []; $novih = 0; $dbg = ''; $sad = time();
  foreach (array_slice($in, 0, 80) as $q) {
    $s = trim((string)($q['s'] ?? '')); $e = preg_replace('/\D/', '', (string)($q['e'] ?? ''));
    if (ctype_digit($s)) $s = '';   // čisto brojčana šifra je interna (Logik) – na gembird.rs nađe nešto drugo (npr. „8342“ → kabl)
    $k = $s !== '' ? $s : $e; if ($k === '') continue;
    if (isset($kes[$k]) && is_array($kes[$k]) && ($kes[$k]['u'] !== '' || $sad - (int)$kes[$k]['t'] < 86400)) { $out[$k] = $kes[$k]['u']; continue; }
    if (isset($kes[$k]) && is_string($kes[$k]) && $kes[$k] !== '') { $out[$k] = $kes[$k]; continue; }
    if ($novih >= 6) continue;
    $novih++; $url = '';
    foreach ([$e, $s] as $term) {   // prvo EAN (jedinstven), pa šifra
      if ($term === '') continue;
      [$h, $st] = gembird_get('https://www.gembird.rs/search/' . rawurlencode($term) . '/0/0/false');
      if ($dbg === '') $dbg = $term . ': ' . $st . ', ' . strlen($h) . ' B';
      if ($h === '' || stripos($h, $term) === false) continue;
      $cnt = [];
      if (preg_match('~Svi\s+artikli\s*:?\s*(?:<[^>]*>\s*)*(\d+)~iu', $h, $cnt) && (int)$cnt[1] === 0) continue;   // pretraga bez rezultata
      if ($term === $s && isset($cnt[1]) && (int)$cnt[1] > 3) continue;   // šifra pogodila previše artikala – nije sigurno koji
      // pojam se pojavi već u <head> (canonical link), zato se slika traži u celoj strani; na pretrazi su jedine slike proizvoda – rezultati
      if (preg_match('~/images/products/(?:big|small|medium|thumb)/(\d+)\.(webp|jpg|jpeg|png)~i', $h, $m)) { $url = 'https://www.gembird.rs/images/products/big/' . $m[1] . '.' . strtolower($m[2]); break; }
    }
    $kes[$k] = ['u' => $url, 't' => $sad]; $out[$k] = $url;
  }
  if ($novih) @file_put_contents($kf, json_encode($kes, JSON_UNESCAPED_UNICODE), LOCK_EX);
  odgovor(['slike' => $out, 'ostalo' => max(0, count($in) - count($out)), 'dbg' => $dbg]);
}
if ($a === 'paketi') {
  $d = preg_replace('/[^0-9-]/', '', (string)($_GET['d'] ?? date('Y-m-d')));
  $f = "$dir/paketi/$d.json"; $j = is_file($f) ? json_decode((string)file_get_contents($f), true) : [];
  odgovor(['paketi' => array_values(is_array($j) ? $j : [])]);
}
if ($a === 'logdan') {
  $d = preg_replace('/[^0-9-]/', '', (string)($_GET['d'] ?? date('Y-m-d')));
  $f = "$dir/log/$d.jsonl";
  header('Content-Type: text/plain; charset=utf-8');
  if (is_file($f)) readfile($f);
  exit;
}

if ($a === 'beleska' && $_SERVER['REQUEST_METHOD'] === 'POST') {
  $t = trim(str_replace(["\r", "\n"], ' ', (string)($_POST['t'] ?? '')));
  if ($t === '') odgovor(['err' => 'Prazna beleška'], 400);
  $t = mb_substr($t, 0, 1000);
  $red = date('Y-m-d H:i') . ' | ' . (kratko($_POST['ko'] ?? '') ?: 'PDA') . ' | ' . $t . "\n";
  file_put_contents("$dir/beleske.txt", $red, FILE_APPEND | LOCK_EX);
  odgovor(['ok' => true]);
}

if ($a === 'mapa') {
  $f = "$dir/magacin.json";
  if (!is_file($f)) odgovor(['err' => 'Nema mape (pdf/magacin.json)'], 404);
  header('Content-Type: application/json; charset=utf-8');
  readfile($f);
  exit;
}

if ($a === 'beleske') {
  $rows = is_file("$dir/beleske.txt") ? array_slice(file("$dir/beleske.txt", FILE_IGNORE_NEW_LINES), -300) : [];
  odgovor(['rows' => $rows]);
}

if ($a === 'del' && $_SERVER['REQUEST_METHOD'] === 'POST') {
  $nm = ime($_POST['n'] ?? '');
  if ($nm !== '' && isset($META[$nm]) && aktivan_lock($META[$nm])) odgovor(['err' => 'Zaključano — ' . $META[$nm]['lock']['ko'] . ' trenutno pakuje'], 409);
  if ($nm !== '' && is_file("$dir/$nm")) { @unlink("$dir/$nm"); @unlink("$dir/cekanje/$nm"); foreach (glob("$dir/stare/" . substr($nm, 0, -4) . ".v*.pdf") as $o) @unlink($o); unset($META[$nm]); meta_write($metaF, $META); }
  odgovor(['ok' => true]);
}

odgovor(['err' => 'Nepoznata akcija'], 400);
