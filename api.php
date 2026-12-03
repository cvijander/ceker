<?php
// Čeker — prijem i deljenje PDF rezervacija između računara i telefona.
// PROMENI ključ ispod (bilo koja reč/broj koju ćeš ukucati jednom na računaru i telefonu).
const KLJUC = 'ceker-7164';
const DANA_CUVANJA = 7;           // PDF-ovi stariji od ovoga se brišu sami
const MAX_MB = 10;

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
$dir = __DIR__ . '/pdf';
if (!is_dir($dir)) { mkdir($dir, 0750, true); }
if (!file_exists("$dir/.htaccess")) { file_put_contents("$dir/.htaccess", "Require all denied\nDeny from all\n"); }
if (!file_exists("$dir/index.html")) { file_put_contents("$dir/index.html", ''); }

function odgovor($data, $code = 200) { http_response_code($code); echo json_encode($data, JSON_UNESCAPED_UNICODE); exit; }

$a = $_GET['a'] ?? '';
if ($a === 'ping') odgovor(['ok' => true]);

$key = $_SERVER['HTTP_X_KLJUC'] ?? ($_POST['k'] ?? '');
if (KLJUC === 'promeni-me-1234') odgovor(['err' => 'Ključ nije podešen u api.php'], 500);
if (!is_string($key) || !hash_equals(KLJUC, $key)) { usleep(400000); odgovor(['err' => 'Pogrešan ključ'], 403); }

// meta podaci: verzija, otisak sadržaja (sha1), ko je poslao i kada
$metaF = "$dir/meta.json";
function meta_read($f) { $m = @json_decode(@file_get_contents($f), true); return is_array($m) ? $m : []; }
function meta_write($f, $m) { $tmp = "$f.tmp"; file_put_contents($tmp, json_encode($m, JSON_UNESCAPED_UNICODE), LOCK_EX); rename($tmp, $f); }
$lock = fopen("$dir/.lock", 'c'); flock($lock, LOCK_EX);
$META = meta_read($metaF);

// čišćenje starih
$dirty = false;
foreach (glob("$dir/*.pdf") as $f) { if (filemtime($f) < time() - DANA_CUVANJA * 86400) { @unlink($f); unset($META[basename($f)]); $dirty = true; } }
foreach (array_keys($META) as $k) { if (!is_file("$dir/$k")) { unset($META[$k]); $dirty = true; } }
if ($dirty) meta_write($metaF, $META);
function kratko($s) { $s = trim(preg_replace('/[\x00-\x1F<>]+/u', '', (string)$s)); return mb_substr($s, 0, 40); }

function ime($n) {
  $n = basename((string)$n);
  $n = preg_replace('/\.pdf$/i', '', $n);
  $n = preg_replace('/[^A-Za-z0-9._-]+/', '_', $n);
  $n = trim($n, '._-');
  return $n === '' ? '' : substr($n, 0, 80) . '.pdf';
}

if ($a === 'list') {
  $out = [];
  foreach (glob("$dir/*.pdf") as $f) {
    $n = basename($f); $m = $META[$n] ?? null;
    if (!$m) { $m = ['v' => 1, 'sha' => sha1_file($f), 't' => filemtime($f), 'ko' => '']; $META[$n] = $m; meta_write($metaF, $META); }
    $out[] = ['name' => $n, 'size' => filesize($f), 't' => $m['t'], 'v' => $m['v'], 'sha' => $m['sha'], 'ko' => $m['ko'] ?? ''];
  }
  usort($out, fn($x, $y) => $y['t'] <=> $x['t']);
  odgovor(['files' => $out]);
}

if ($a === 'get') {
  $n = ime($_GET['n'] ?? '');
  $p = "$dir/$n";
  if ($n === '' || !is_file($p)) odgovor(['err' => 'Nema fajla'], 404);
  header('Content-Type: application/pdf');
  header('X-Sha: ' . sha1_file($p));
  header('Content-Length: ' . filesize($p));
  readfile($p); exit;
}

if ($a === 'upload' && $_SERVER['REQUEST_METHOD'] === 'POST') {
  $ok = []; $bad = []; $izm = []; $ko = kratko($_POST['ko'] ?? '');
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
    $h = fopen($tmp, 'rb'); $magic = fread($h, 5); fclose($h);
    if ($magic !== '%PDF-') { $bad[] = $name; continue; }
    $sha = sha1_file($tmp);
    $old = $META[$nm] ?? null; $bilo = is_file("$dir/$nm");
    if ($old && $bilo && $old['sha'] === $sha) { $ok[] = $nm; continue; }   // isti sadržaj — ništa se ne menja
    if (move_uploaded_file($tmp, "$dir/$nm")) {
      @chmod("$dir/$nm", 0640);
      $v = ($old && $bilo) ? ($old['v'] + 1) : 1;
      if ($old && $bilo) $izm[] = $nm;
      $META[$nm] = ['v' => $v, 'sha' => $sha, 't' => time(), 'ko' => $ko];
      $ok[] = $nm;
    } else $bad[] = $name;
  }
  meta_write($metaF, $META);
  odgovor(['ok' => $ok, 'bad' => $bad, 'izmenjeno' => $izm]);
}

if ($a === 'del' && $_SERVER['REQUEST_METHOD'] === 'POST') {
  $nm = ime($_POST['n'] ?? '');
  if ($nm !== '' && is_file("$dir/$nm")) { @unlink("$dir/$nm"); unset($META[$nm]); meta_write($metaF, $META); }
  odgovor(['ok' => true]);
}

odgovor(['err' => 'Nepoznata akcija'], 400);
