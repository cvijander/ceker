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

// ── 📧 WNB porudžbine sa sajta (Thunderbird folder WNB → LogikUCeker → ovde) ─────────────────────────
// Original mejla se čuva ZAUVEK i NIKAD se ne prepisuje: ista porudžbina drugi put = samo potvrda (isti otisak).
// Ako stigne drugačija verzija istog broja, čuva se pored prve (WNB309646.<vreme>.eml) – ništa se ne gubi.
// Otisak = SHA-256 mejla bez Thunderbird-ovih X-Mozilla-* zaglavlja (ona se menjaju kad pročitaš poruku).
function wnb_dir() {
  $d = __DIR__ . '/wnb';
  if (!is_dir($d)) mkdir($d, 0750, true);
  if (!file_exists("$d/.htaccess")) file_put_contents("$d/.htaccess", "Require all denied\nDeny from all\n");
  if (!file_exists("$d/index.html")) file_put_contents("$d/index.html", '');
  return $d;
}
function wnb_kanon($raw) {
  $raw = preg_replace('/^From [^\r\n]*\r?\n/', '', (string)$raw, 1);          // mbox razdvojnik
  if (preg_match('/\r?\n\r?\n/', $raw, $m, PREG_OFFSET_CAPTURE)) { $p = $m[0][1]; $h = substr($raw, 0, $p); $b = substr($raw, $p); }
  else { $h = $raw; $b = ''; }
  $eol = strpos($h, "\r\n") !== false ? "\r\n" : "\n";
  $out = []; $skip = false;
  foreach (preg_split('/\r?\n/', $h) as $ln) {
    if ($ln !== '' && ($ln[0] === ' ' || $ln[0] === "\t")) { if (!$skip) $out[] = $ln; continue; }
    $skip = (stripos($ln, 'X-Mozilla-') === 0);
    if (!$skip) $out[] = $ln;
  }
  $b = preg_replace('/^>From /m', 'From ', $b);                                // Thunderbird-ov ">From " nazad u original
  return rtrim(implode($eol, $out) . $b, "\r\n") . $eol;                       // razmak između poruka u mbox-u nije deo mejla
}
function wnb_zaglavlja($raw) {
  $p = preg_match('/\r?\n\r?\n/', $raw, $m, PREG_OFFSET_CAPTURE) ? $m[0][1] : strlen($raw);
  $h = preg_replace('/\r?\n[ \t]+/', ' ', substr($raw, 0, $p));
  $z = [];
  foreach (preg_split('/\r?\n/', $h) as $ln) if (preg_match('/^([A-Za-z0-9-]+):\s*(.*)$/', $ln, $mm)) { $k = strtolower($mm[1]); if (!isset($z[$k])) $z[$k] = $mm[2]; }
  return [$z, substr($raw, $p)];
}
function wnb_telo_html($raw) {
  [$z, $b] = wnb_zaglavlja($raw);
  $ct = strtolower($z['content-type'] ?? 'text/plain');
  if (strpos($ct, 'multipart/') === 0 && preg_match('/boundary="?([^";]+)"?/i', $z['content-type'], $bm)) {
    foreach (explode('--' . $bm[1], $b) as $deo) {
      $deo = ltrim($deo, "\r\n");
      if ($deo === '' || $deo[0] === '-') continue;
      [$zz] = wnb_zaglavlja($deo);
      if (stripos($zz['content-type'] ?? '', 'text/html') !== false) return wnb_telo_html($deo);
    }
    return '';
  }
  $b = ltrim($b, "\r\n");
  $enc = strtolower(trim($z['content-transfer-encoding'] ?? ''));
  if ($enc === 'quoted-printable') $b = quoted_printable_decode($b);
  elseif ($enc === 'base64') $b = base64_decode($b);
  if (preg_match('/charset="?([A-Za-z0-9_-]+)/i', $ct, $cm) && strtolower($cm[1]) !== 'utf-8') $b = @iconv($cm[1], 'UTF-8//IGNORE', $b) ?: $b;
  return $b;
}
function wnb_txt($n) { $t = html_entity_decode(html_entity_decode(trim(preg_replace('/\s+/u', ' ', $n->textContent)), ENT_QUOTES | ENT_HTML5, 'UTF-8'), ENT_QUOTES | ENT_HTML5, 'UTF-8'); return trim($t); }
function wnb_broj_iznos($s) { return (float)str_replace(',', '', preg_replace('/[^0-9.,-]/', '', (string)$s)); }
function wnb_procitaj($raw) {
  [$z] = wnb_zaglavlja($raw);
  $subj = function_exists('iconv_mime_decode') ? (@iconv_mime_decode($z['subject'] ?? '', ICONV_MIME_DECODE_CONTINUE_ON_ERROR, 'UTF-8') ?: ($z['subject'] ?? '')) : ($z['subject'] ?? '');
  $r = ['broj' => null, 'naslov' => $subj, 'od' => $z['from'] ?? '', 'datumMejla' => $z['date'] ?? '', 'tMejla' => isset($z['date']) ? (strtotime($z['date']) ?: null) : null,
        'msgid' => $z['message-id'] ?? '', 'kupac' => '', 'pib' => '', 'mb' => '', 'mesto' => '', 'adresa' => '', 'napomena' => '', 'datum' => '', 'stavke' => [], 'ukupno' => null];
  if (preg_match('/WNB\s*0*(\d{4,9})/i', $subj, $m)) $r['broj'] = $m[1];
  $html = wnb_telo_html($raw);
  if ($html === '' || !class_exists('DOMDocument')) return $r;
  $doc = new DOMDocument(); libxml_use_internal_errors(true);
  $doc->loadHTML('<?xml encoding="utf-8"?>' . $html); libxml_clear_errors();
  $deo = '';
  foreach ($doc->getElementsByTagName('tr') as $tr) {
    $th = $tr->getElementsByTagName('th'); $td = $tr->getElementsByTagName('td');
    if ($th->length === 1 && $td->length === 0) { $t = mb_strtolower(wnb_txt($th->item(0))); $deo = strpos($t, 'kupc') !== false ? 'kupac' : (strpos($t, 'prodav') !== false ? 'prodavac' : (strpos($t, 'proizvod') !== false ? 'proizvodi' : (strpos($t, 'narud') !== false ? 'narudzbina' : $deo))); continue; }
    if ($th->length >= 2 && $td->length === 0) { $t = mb_strtolower(wnb_txt($th->item($th->length - 2))); if (strpos($t, 'ukupno') === 0) $r['ukupno'] = wnb_broj_iznos(wnb_txt($th->item($th->length - 1))); continue; }
    if ($td->length === 2 && $deo !== 'proizvodi') {
      $k = mb_strtolower(rtrim(wnb_txt($td->item(0)), ': ')); $v = wnb_txt($td->item(1));
      if ($deo === 'narudzbina') {
        if (strpos($k, 'broj') === 0 && preg_match('/0*(\d{4,9})/', $v, $m)) $r['broj'] = $r['broj'] ?: $m[1];
        elseif (strpos($k, 'datum') === 0) $r['datum'] = $v;
        elseif (strpos($k, 'napomena') === 0) $r['napomena'] = $v;
      } elseif ($deo === 'kupac') {
        if ($k === 'naziv') $r['kupac'] = $v; elseif ($k === 'pib') $r['pib'] = preg_replace('/\D/', '', $v);
        elseif (strpos($k, 'mati') === 0) $r['mb'] = preg_replace('/\D/', '', $v); elseif ($k === 'mesto') $r['mesto'] = $v; elseif ($k === 'adresa') $r['adresa'] = $v;
      }
      continue;
    }
    if ($td->length >= 9 && $deo === 'proizvodi') {
      $c = []; foreach ($td as $x) $c[] = wnb_txt($x);
      $r['stavke'][] = ['naziv' => $c[0], 'ean' => preg_replace('/\D/', '', $c[1]), 'mesto' => $c[2], 'cena' => wnb_broj_iznos($c[5]), 'kol' => wnb_broj_iznos($c[7]), 'iznos' => wnb_broj_iznos($c[8])];
    }
  }
  return $r;
}
function wnb_kratko($m) {   // za indeks (Veleprodaja Status vuče sve odjednom)
  return ['t' => $m['t'], 'tm' => $m['p']['tMejla'] ?? null, 'sha' => $m['sha'], 'kupac' => $m['p']['kupac'] ?? '', 'pib' => $m['p']['pib'] ?? '',
          'uk' => $m['p']['ukupno'] ?? null, 's' => array_map(fn($s) => [$s['ean'], $s['kol'], mb_substr(preg_split('/\s+/', trim($s['naziv']))[0] ?? '', 0, 40)], $m['p']['stavke'] ?? []),
          'dr' => count($m['druge'] ?? [])];
}
if ($a === 'wnb') {
  $wd = wnb_dir(); $idxF = "$wd/indeks.json"; $IDX = meta_read($idxF);
  if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $raw = base64_decode((string)($_POST['eml'] ?? ''), true);
    if ($raw === false || strlen($raw) < 50) odgovor(['err' => 'Prazan mejl'], 400);
    if (strlen($raw) > 3 * 1024 * 1024) odgovor(['err' => 'Prevelik mejl'], 413);
    $kan = wnb_kanon($raw); $sha = hash('sha256', $kan);
    $p = wnb_procitaj($kan);
    if (!$p['broj']) odgovor(['err' => 'Nije WNB porudžbina (nema broja)'], 400);
    $n = $p['broj']; $f = "$wd/WNB$n.eml"; $mf = "$wd/WNB$n.json";
    if (is_file($f)) {
      $m = meta_read($mf);
      if (($m['sha'] ?? '') === $sha) { odgovor(['ok' => true, 'broj' => $n, 'stanje' => 'isto', 'sha' => $sha]); }
      foreach ($m['druge'] ?? [] as $d) if ($d['sha'] === $sha) odgovor(['ok' => true, 'broj' => $n, 'stanje' => 'isto', 'sha' => $sha]);
      $ime = "WNB$n." . date('Ymd-His') . '.eml';
      file_put_contents("$wd/$ime", $kan, LOCK_EX);
      $m['druge'][] = ['ime' => $ime, 'sha' => $sha, 't' => time(), 'ko' => $KO_KLJUC, 'p' => $p];
      meta_write($mf, $m); $IDX[$n] = wnb_kratko($m); meta_write($idxF, $IDX);
      odgovor(['ok' => true, 'broj' => $n, 'stanje' => 'razlicito', 'sha' => $sha]);
    }
    file_put_contents($f, $kan, LOCK_EX);
    $m = ['broj' => $n, 'sha' => $sha, 't' => time(), 'ko' => $KO_KLJUC, 'vel' => strlen($kan), 'p' => $p, 'druge' => []];
    meta_write($mf, $m); $IDX[$n] = wnb_kratko($m); meta_write($idxF, $IDX);
    odgovor(['ok' => true, 'broj' => $n, 'stanje' => 'novo', 'sha' => $sha]);
  }
  if (isset($_GET['idx'])) {   // indeks poslednjih ~60 dana (ili ?idx=svi)
    $od = $_GET['idx'] === 'svi' ? 0 : time() - 60 * 86400; $out = [];
    foreach ($IDX as $n => $x) if (($x['tm'] ?? $x['t']) >= $od) $out[$n] = $x;
    odgovor(['ok' => true, 'wnb' => $out, 'sad' => time()]);
  }
  $n = preg_replace('/\D/', '', (string)($_GET['n'] ?? '')); $n = ltrim($n, '0');
  $mf = "$wd/WNB$n.json";
  if ($n === '' || !is_file($mf)) odgovor(['err' => 'Nema porudžbine WNB' . $n], 404);
  $m = meta_read($mf);
  $ime = "WNB$n.eml";
  if (isset($_GET['d'])) { foreach ($m['druge'] ?? [] as $d) if ($d['ime'] === basename((string)$_GET['d'])) $ime = $d['ime']; }
  $raw = (string)@file_get_contents("$wd/$ime");
  if (isset($_GET['eml'])) {   // originalni fajl za preuzimanje (otvara se u Thunderbird-u/Outlook-u)
    header('Content-Type: message/rfc822'); header('Content-Disposition: attachment; filename="' . $ime . '"');
    header('X-Sha256: ' . hash('sha256', $raw)); echo $raw; exit;
  }
  if (isset($_GET['html'])) {  // samo telo mejla, bez skripti – Veleprodaja Status ga prikaže u zatvorenom (sandbox) okviru
    $h = wnb_telo_html($raw);
    $h = preg_replace('#<(script|iframe|object|embed|form)\b[^>]*>.*?</\1>#is', '', $h);
    $h = preg_replace('/\son[a-z]+\s*=\s*("[^"]*"|\'[^\']*\'|[^\s>]+)/i', '', $h);
    header('Content-Type: text/html; charset=utf-8'); header('X-Sha256: ' . hash('sha256', $raw)); echo $h; exit;
  }
  unset($m['p']['naslov']);
  $m['shaProvera'] = hash('sha256', $raw) === $m['sha'];   // fajl na serveru i dalje ima isti otisak kao kad je stigao
  odgovor(['ok' => true, 'm' => $m]);
}

// 📋 Popis: rezervna kopija brojanja sa svakog uređaja (po ključu). Čuva se i dnevna kopija – ništa se ne gubi.
if ($a === 'popis') {
  $pd = __DIR__ . '/popis';
  if (!is_dir($pd)) mkdir($pd, 0750, true);
  if (!file_exists("$pd/.htaccess")) file_put_contents("$pd/.htaccess", "Require all denied\nDeny from all\n");
  $ime = preg_replace('/[^A-Za-z0-9_-]+/', '_', (string)$KO_KLJUC) ?: 'nepoznat';
  if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $d = (string)($_POST['d'] ?? '');
    if (strlen($d) > 5000000) odgovor(['err' => 'Prevelik popis'], 413);
    $j = json_decode($d, true);
    if (!is_array($j) || !isset($j['lok'])) odgovor(['err' => 'Neispravni podaci'], 400);
    $pid = preg_replace('/[^A-Za-z0-9_-]+/', '', (string)($j['id'] ?? 'p'));
    file_put_contents("$pd/$ime-$pid.json.tmp", $d, LOCK_EX); rename("$pd/$ime-$pid.json.tmp", "$pd/$ime-$pid.json");
    @copy("$pd/$ime-$pid.json", "$pd/$ime-$pid-" . date('Ymd') . '.json');
    odgovor(['ok' => true, 't' => time()]);
  }
  $out = [];
  foreach (glob("$pd/$ime-p*.json") ?: [] as $f) if (!preg_match('/-\d{8}\.json$/', $f)) $out[] = ['f' => basename($f), 't' => filemtime($f)];
  odgovor(['ok' => true, 'popisi' => $out]);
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
