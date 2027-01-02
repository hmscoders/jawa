<?php
/**
 * PHP File Manmmmmmager — satu file, PHP 5.3 s/d 8.x
 * Upload, Unzip/Untar (.zip .tar .tar.gz .tgz .tar.bz2 .gz), CRUD file & folder.
 * GANTI PASSWORD sebelum dipasang di server publik.
 */
$CONFIG = array(
    'password'        => '',         // password akses (teks biasa) — abaikan jika hash diisi
    'password_bcrypt' => '$2a$12$7Hh1umYoei3P3pmZjPR6C.5iJ2WXPP4Dn.6CFPIh3Z9BqDlGzOPdW', // hash bcrypt (prioritas tertinggi, PHP 5.3+)
    'password_sha256' => '',         // opsional: hash sha256, dipakai jika bcrypt kosong
    'root'            => '',         // folder yang dikelola, kosong = folder file ini
    'title'           => 'File Manager',
    'max_edit_size'   => 5242880,    // batas file yang bisa diedit (byte)
    'places'          => array('/tmp'), // lokasi tambahan di sidebar (abaikan yang tidak ada)
    'allow_fs'        => true,       // true = boleh jelajah seluruh filesystem (naik di atas root via breadcrumb & lokasi "/")
);

@ini_set('display_errors', '0');
error_reporting(E_ALL);
if (function_exists('date_default_timezone_set')) @date_default_timezone_set(@date_default_timezone_get());
define('FM_WIN', DIRECTORY_SEPARATOR === '\\');

if (version_compare(PHP_VERSION, '5.4.0', '<') && function_exists('get_magic_quotes_gpc') && get_magic_quotes_gpc()) {
    function fm_strip($v) { return is_array($v) ? array_map('fm_strip', $v) : stripslashes($v); }
    $_GET = fm_strip($_GET); $_POST = fm_strip($_POST);
}

/* ---------- helper ---------- */
function h($s) {
    $s = (string)$s; $f = ENT_QUOTES | (defined('ENT_SUBSTITUTE') ? ENT_SUBSTITUTE : 0);
    $r = htmlspecialchars($s, $f, 'UTF-8');
    if ($r === '' && $s !== '') $r = htmlspecialchars(function_exists('mb_convert_encoding') ? mb_convert_encoding($s, 'UTF-8', 'Windows-1252') : preg_replace('/[\x80-\xFF]/', '?', $s), ENT_QUOTES, 'UTF-8');
    return $r;
}
function fm_eq($a, $b) {
    if (function_exists('hash_equals')) return hash_equals((string)$a, (string)$b);
    if (strlen($a) !== strlen($b)) return false;
    $r = 0; for ($i = 0; $i < strlen($a); $i++) $r |= ord($a[$i]) ^ ord($b[$i]);
    return $r === 0;
}
function fm_utf8($s) {
    $s = (string)$s;
    if (function_exists('iconv')) { $c = @iconv('UTF-8', 'UTF-8//IGNORE', $s); if ($c !== false) return $c; }
    if (function_exists('mb_convert_encoding')) { $c = @mb_convert_encoding($s, 'UTF-8', 'UTF-8'); if ($c !== false) return $c; }
    return preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x80-\xFF]/', '?', $s);
}
function fm_json($a) {
    if (isset($a['out'])) $a['out'] = fm_utf8($a['out']);
    $j = json_encode($a);
    return $j === false ? '{"out":"(keluaran tidak dapat ditampilkan)","code":-1,"cwd":""}' : $j;
}
function fm_rand() {
    if (function_exists('random_bytes')) { try { return bin2hex(random_bytes(16)); } catch (Exception $e) {} }
    if (function_exists('openssl_random_pseudo_bytes')) return bin2hex(openssl_random_pseudo_bytes(16));
    return md5(uniqid(mt_rand(), true));
}
function g($k) { return isset($_GET[$k]) && is_string($_GET[$k]) ? $_GET[$k] : ''; }
function p($k) { return isset($_POST[$k]) && is_string($_POST[$k]) ? $_POST[$k] : ''; }
function ends($s, $e) { return substr(strtolower($s), -strlen($e)) === $e; }
function norm($p) { return str_replace('\\', '/', (string)$p); }
function bname($p) { $p = rtrim(norm($p), '/'); $i = strrpos($p, '/'); return $i === false ? $p : substr($p, $i + 1); }
function fsize($b) { $u = array('B', 'KB', 'MB', 'GB', 'TB'); $i = 0; $b = (float)$b; while ($b >= 1024 && $i < 4) { $b /= 1024; $i++; } return ($i ? number_format($b, 1) : (int)$b) . ' ' . $u[$i]; }
function ini_bytes($v) { $v = trim($v); $n = (float)$v; $m = strtolower(substr($v, -1)); return $m == 'g' ? $n * 1073741824 : ($m == 'm' ? $n * 1048576 : ($m == 'k' ? $n * 1024 : $n)); }
function url($q) { global $BI; if (!empty($BI) && !array_key_exists('b', $q)) $q['b'] = $BI; if (isset($q['b']) && (string)$q['b'] === '0') unset($q['b']); $q = http_build_query($q, '', '&'); return bname(isset($_SERVER['SCRIPT_NAME']) ? $_SERVER['SCRIPT_NAME'] : '') . ($q !== '' ? '?' . $q : ''); }
function base_url() { $s = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') || (isset($_SERVER['SERVER_PORT']) && $_SERVER['SERVER_PORT'] == 443); $host = isset($_SERVER['HTTP_HOST']) ? $_SERVER['HTTP_HOST'] : (isset($_SERVER['SERVER_NAME']) ? $_SERVER['SERVER_NAME'] : 'localhost'); return ($s ? 'https' : 'http') . '://' . $host . (isset($_SERVER['SCRIPT_NAME']) ? $_SERVER['SCRIPT_NAME'] : ''); }
function go($q) { if (p('ajax') === '1') { echo 'ok'; exit; } header('Location: ' . url($q)); exit; }
function flash($m, $ok) { $_SESSION['fm_flash'][] = array($m, $ok); }

/* ---------- session & root ---------- */
session_name('FMSESSID');
@session_set_cookie_params(0, '/', '', false, true);
if (session_id() === '') session_start();
if (empty($_SESSION['fm_token'])) $_SESSION['fm_token'] = fm_rand();
define('TOKEN', $_SESSION['fm_token']);
function token_ok() { return p('token') !== '' && fm_eq(TOKEN, p('token')); }

// Daftar lokasi (base): index 0 = root utama, sisanya dari $CONFIG['places'] yang benar2 ada.
$BASES = array();
$mainRoot = realpath($CONFIG['root'] !== '' ? $CONFIG['root'] : dirname(__FILE__));
if ($mainRoot === false) { echo 'Folder root tidak ditemukan'; exit; }
$BASES[] = array('label' => 'root', 'icon' => 'drive', 'root' => rtrim(norm($mainRoot), '/'));
if (!empty($CONFIG['places']) && is_array($CONFIG['places'])) foreach ($CONFIG['places'] as $pl) {
    $rp = @realpath($pl);
    if ($rp !== false && @is_dir($rp)) $BASES[] = array('label' => bname($rp) !== '' ? bname($rp) : $rp, 'icon' => 'drive', 'root' => rtrim(norm($rp), '/'));
}
// Base filesystem penuh (root = '') agar bisa menjelajah di atas folder root, mis. via breadcrumb.
if (!empty($CONFIG['allow_fs']) && !FM_WIN) $BASES[] = array('label' => '/', 'icon' => 'drive', 'root' => '', 'fs' => true);
$BI = (int)g('b'); if ($BI < 0 || $BI >= count($BASES)) $BI = 0;
define('ROOT', $BASES[$BI]['root']);
define('SELF', norm(realpath(__FILE__)));

function cmp($p) { return FM_WIN ? strtolower($p) : $p; }
function clean_rel($r) {
    $out = array();
    foreach (explode('/', norm($r)) as $s) {
        if ($s === '' || $s === '.') continue;
        if ($s === '..' || strpos($s, "\0") !== false) return false;
        $out[] = $s;
    }
    return implode('/', $out);
}
function absp($rel) { return $rel === '' ? (ROOT === '' ? '/' : ROOT) : ROOT . '/' . $rel; }
function perm_sym($pth) {
    $p = @fileperms($pth);
    if ($p === false) return '----------';
    if (($p & 0xC000) == 0xC000) $s = 's';
    elseif (($p & 0xA000) == 0xA000) $s = 'l';
    elseif (($p & 0x8000) == 0x8000) $s = '-';
    elseif (($p & 0x6000) == 0x6000) $s = 'b';
    elseif (($p & 0x4000) == 0x4000) $s = 'd';
    elseif (($p & 0x2000) == 0x2000) $s = 'c';
    elseif (($p & 0x1000) == 0x1000) $s = 'p';
    else $s = 'u';
    $s .= ($p & 0x0100) ? 'r' : '-';
    $s .= ($p & 0x0080) ? 'w' : '-';
    $s .= ($p & 0x0040) ? (($p & 0x0800) ? 's' : 'x') : (($p & 0x0800) ? 'S' : '-');
    $s .= ($p & 0x0020) ? 'r' : '-';
    $s .= ($p & 0x0010) ? 'w' : '-';
    $s .= ($p & 0x0008) ? (($p & 0x0400) ? 's' : 'x') : (($p & 0x0400) ? 'S' : '-');
    $s .= ($p & 0x0004) ? 'r' : '-';
    $s .= ($p & 0x0002) ? 'w' : '-';
    $s .= ($p & 0x0001) ? (($p & 0x0200) ? 't' : 'x') : (($p & 0x0200) ? 'T' : '-');
    return $s;
}
function owner_sym($pth) {
    $u = @fileowner($pth); $g = @filegroup($pth);
    if ($u === false && $g === false) return '-';
    $un = $u; $gn = $g;
    if ($u !== false && function_exists('posix_getpwuid')) { $i = @posix_getpwuid($u); if (is_array($i) && isset($i['name'])) $un = $i['name']; }
    if ($g !== false && function_exists('posix_getgrgid')) { $i = @posix_getgrgid($g); if (is_array($i) && isset($i['name'])) $gn = $i['name']; }
    return $un . ':' . $gn;
}
function inside($abs) {
    $r = realpath($abs); if ($r === false) return false;
    $r = cmp(rtrim(norm($r), '/')); $root = cmp(ROOT);
    return $r === $root || strpos($r . '/', $root . '/') === 0;
}
function valid_name($n) { return is_string($n) && $n !== '' && $n !== '.' && $n !== '..' && !preg_match(FM_WIN ? '#[/\\\\\0<>:"|?*]#' : '#[/\\\\\0]#', $n); }
function is_self($abs) { $r = realpath($abs); return $r !== false && cmp(norm($r)) === cmp(SELF); }
function join_rel($rel, $n) { return $rel === '' ? $n : $rel . '/' . $n; }
function parent_rel($rel) { $i = strrpos($rel, '/'); return $i === false ? '' : substr($rel, 0, $i); }
function mkdirs($d) { return is_dir($d) || @mkdir($d, 0755, true); }
function ls($d) { if ($d === '') $d = '/'; $r = @scandir($d); return $r ? $r : array(); }
function rrm($d) {
    if (is_link($d) || !is_dir($d)) return @unlink($d);
    foreach (ls($d) as $i) if ($i !== '.' && $i !== '..' && !rrm($d . '/' . $i)) return false;
    return @rmdir($d);
}
function ftype($n) {
    if (arc_type($n) !== '') return 'archive';
    $e = strtolower(substr(strrchr($n, '.'), 1));
    if (in_array($e, array('jpg', 'jpeg', 'png', 'gif', 'webp', 'bmp', 'ico', 'svg'))) return 'image';
    if (in_array($e, array('php', 'js', 'ts', 'css', 'html', 'htm', 'json', 'xml', 'py', 'sh', 'sql', 'vue', 'jsx', 'tsx', 'yml', 'yaml', 'ini'))) return 'code';
    if (in_array($e, array('txt', 'md', 'log', 'csv', 'env', 'htaccess'))) return 'text';
    return 'file';
}
function mime_img($n) { $e = strtolower(substr(strrchr($n, '.'), 1)); $m = array('jpg' => 'jpeg', 'jpeg' => 'jpeg', 'png' => 'png', 'gif' => 'gif', 'webp' => 'webp', 'bmp' => 'bmp', 'ico' => 'x-icon', 'svg' => 'svg+xml'); return isset($m[$e]) ? 'image/' . $m[$e] : ''; }
function is_text($abs) { $f = @fopen($abs, 'rb'); if (!$f) return false; $c = fread($f, 8192); fclose($f); return strpos((string)$c, "\0") === false; }

/* ---------- arsip ---------- */
function arc_type($n) {
    if (ends($n, '.zip')) return 'zip';
    if (ends($n, '.tar.gz') || ends($n, '.tgz')) return 'tgz';
    if (ends($n, '.tar.bz2') || ends($n, '.tbz2') || ends($n, '.tbz')) return 'tbz';
    if (ends($n, '.tar')) return 'tar';
    if (ends($n, '.gz')) return 'gz';
    return '';
}
function arc_base($n) {
    foreach (array('.tar.gz', '.tar.bz2', '.tgz', '.tbz2', '.tbz', '.tar', '.zip', '.gz') as $e)
        if (ends($n, $e)) { $b = substr($n, 0, -strlen($e)); return $b === '' ? 'extracted' : $b; }
    return $n . '_extracted';
}
/* normalisasi nama entri; false bila mencoba keluar folder (zip-slip) */
function safe_entry($n) {
    $out = array();
    foreach (explode('/', norm($n)) as $i => $s) {
        if (($i === 0 && preg_match('/^[A-Za-z]:$/', $s)) || $s === '' || $s === '.') continue;
        if ($s === '..' || strpos($s, "\0") !== false) return false;
        $out[] = FM_WIN ? preg_replace('/[<>:"|?*]/', '_', $s) : $s;
    }
    return count($out) ? implode('/', $out) : false;
}
function entry_target($dest, $safe) { $t = $dest . '/' . $safe; return (mkdirs(dirname($t)) && !is_dir($t)) ? $t : false; }

function extract_arc($file, $dest, &$st, &$err) {
    $st = array('files' => 0, 'dirs' => 0, 'skipped' => 0);
    @set_time_limit(0);
    if (!mkdirs($dest)) { $err = 'tidak bisa membuat folder tujuan'; return false; }
    $t = arc_type(bname($file));
    $gz = function_exists('gzopen'); $bz = function_exists('bzopen');
    if ($t === 'zip') return (class_exists('ZipArchive') && unzip_native($file, $dest, $st)) || unzip_manual($file, $dest, $st, $err);
    if ($t === 'tar') return untar($file, $dest, $gz ? 'gz' : '', $st, $err);
    if ($t === 'tgz') { if (!$gz) { $err = 'ekstensi zlib tidak tersedia'; return false; } return untar($file, $dest, 'gz', $st, $err); }
    if ($t === 'tbz') { if (!$bz) { $err = 'ekstensi bz2 tidak tersedia'; return false; } return untar($file, $dest, 'bz2', $st, $err); }
    if ($t === 'gz') {
        if (!$gz) { $err = 'ekstensi zlib tidak tersedia'; return false; }
        $in = @gzopen($file, 'rb'); $out = @fopen($dest . '/' . arc_base(bname($file)), 'wb');
        if (!$in || !$out) { $err = 'gagal membuka file'; return false; }
        while (!gzeof($in)) { $b = gzread($in, 65536); if ($b === false || $b === '') break; fwrite($out, $b); }
        gzclose($in); fclose($out); $st['files'] = 1; return true;
    }
    $err = 'format tidak didukung'; return false;
}
function unzip_native($file, $dest, &$st) {
    $z = new ZipArchive();
    if ($z->open($file) !== true) return false;
    for ($i = 0; $i < $z->numFiles; $i++) {
        $n = $z->getNameIndex($i); $safe = safe_entry($n);
        if ($safe === false) { $st['skipped']++; continue; }
        if (substr(norm($n), -1) === '/') { if (mkdirs($dest . '/' . $safe)) $st['dirs']++; continue; }
        $t = entry_target($dest, $safe); $in = $t ? $z->getStream($n) : false; $out = $in ? @fopen($t, 'wb') : false;
        if (!$out) { $st['skipped']++; if ($in) fclose($in); continue; }
        while (!feof($in)) fwrite($out, fread($in, 65536));
        fclose($in); fclose($out); $st['files']++;
    }
    $z->close(); return true;
}
/* fallback tanpa ZipArchive: metode stored & deflate */
function unzip_manual($file, $dest, &$st, &$err) {
    $err = 'bukan file zip yang valid';
    if (!function_exists('gzinflate') || !($fp = @fopen($file, 'rb'))) { $err = 'zlib tidak tersedia'; return false; }
    fseek($fp, 0, SEEK_END); $size = ftell($fp); $tail = min($size, 65557);
    fseek($fp, $size - $tail); $buf = fread($fp, $tail); $pos = strrpos($buf, "PK\x05\x06");
    if ($pos === false || strlen($buf) < $pos + 22) { fclose($fp); return false; }
    $e = unpack('vd/vcd/vde/vn/Vsz/Voff', substr($buf, $pos + 4, 16));
    fseek($fp, $e['off']); $list = array();
    for ($i = 0; $i < $e['n']; $i++) {
        $hd = fread($fp, 46);
        if (strlen($hd) < 46 || substr($hd, 0, 4) !== "PK\x01\x02") break;
        $c = unpack('vver/vneed/vflag/vmethod/vtime/vdate/Vcrc/Vcsize/Vusize/vnlen/vxlen/vclen/vdisk/vint/Vext/Voffset', substr($hd, 4));
        $c['name'] = $c['nlen'] ? fread($fp, $c['nlen']) : '';
        if ($c['xlen'] + $c['clen']) fseek($fp, $c['xlen'] + $c['clen'], SEEK_CUR);
        $list[] = $c;
    }
    foreach ($list as $c) {
        $safe = safe_entry($c['name']);
        if ($safe === false || ($c['flag'] & 1)) { $st['skipped']++; continue; }
        if (substr(norm($c['name']), -1) === '/') { if (mkdirs($dest . '/' . $safe)) $st['dirs']++; continue; }
        fseek($fp, $c['offset']); $lh = fread($fp, 30);
        if (strlen($lh) < 30 || substr($lh, 0, 4) !== "PK\x03\x04") { $st['skipped']++; continue; }
        $l = unpack('vn/vx', substr($lh, 26, 4));
        fseek($fp, $c['offset'] + 30 + $l['n'] + $l['x']);
        $data = ''; $rem = $c['csize'];
        while ($rem > 0 && ($ch = fread($fp, min($rem, 1048576))) !== false && $ch !== '') { $data .= $ch; $rem -= strlen($ch); }
        $data = $c['method'] == 8 ? @gzinflate($data) : ($c['method'] == 0 ? $data : false);
        $t = $data === false ? false : entry_target($dest, $safe);
        if ($t === false || @file_put_contents($t, $data) === false) { $st['skipped']++; continue; }
        $st['files']++;
    }
    fclose($fp); return true;
}
function s_open($f, $c) { return $c === 'gz' ? @gzopen($f, 'rb') : ($c === 'bz2' ? @bzopen($f, 'r') : @fopen($f, 'rb')); }
function s_close($h, $c) { if ($c === 'gz') gzclose($h); elseif ($c === 'bz2') bzclose($h); else fclose($h); }
function s_read($h, $c, $len) {
    $out = '';
    while (strlen($out) < $len) {
        $w = min($len - strlen($out), 65536);
        $b = $c === 'gz' ? gzread($h, $w) : ($c === 'bz2' ? bzread($h, $w) : fread($h, $w));
        if ($b === false || $b === '') break;
        $out .= $b;
    }
    return $out;
}
function cstr($s) { $i = strpos($s, "\0"); return $i === false ? $s : substr($s, 0, $i); }
function oct($s) { $s = preg_replace('/[^0-7]/', '', cstr($s)); return $s === '' ? 0 : octdec($s); }
/* ekstraksi tar manual (plain/gzip/bzip2); symlink & device dilewati */
function untar($file, $dest, $c, &$st, &$err) {
    if (!($h = s_open($file, $c))) { $err = 'gagal membuka arsip'; return false; }
    $long = null; $first = true;
    while (strlen($hd = s_read($h, $c, 512)) === 512 && trim($hd, "\0") !== '') {
        $sum = array_sum(unpack('C*', substr($hd, 0, 148) . '        ' . substr($hd, 156)));
        if (oct(substr($hd, 148, 8)) != $sum) { if ($first) { s_close($h, $c); $err = 'bukan file tar yang valid'; return false; } break; }
        $first = false;
        $name = cstr(substr($hd, 0, 100)); $size = oct(substr($hd, 124, 12)); $type = substr($hd, 156, 1);
        if (substr($hd, 257, 5) === 'ustar' && ($pre = cstr(substr($hd, 345, 155))) !== '') $name = $pre . '/' . $name;
        $pad = (int)(ceil($size / 512) * 512);
        if ($type === 'L' || $type === 'x' || $type === 'g') {
            $d = substr(s_read($h, $c, $pad), 0, $size);
            if ($type === 'L') $long = cstr($d);
            elseif ($type === 'x' && preg_match('/(?:^|\n)\d+ path=([^\n]*)\n/', $d, $m)) $long = $m[1];
            continue;
        }
        if ($long !== null) { $name = $long; $long = null; }
        $safe = safe_entry($name);
        if ($type === '5') { if ($safe !== false && mkdirs($dest . '/' . $safe)) $st['dirs']++; }
        elseif ($type === '0' || $type === "\0" || $type === '7') {
            $t = $safe === false ? false : entry_target($dest, $safe); $out = $t ? @fopen($t, 'wb') : false;
            for ($rem = $size; $rem > 0; $rem -= strlen($b)) { $b = s_read($h, $c, min($rem, 65536)); if ($b === '') break; if ($out) fwrite($out, $b); }
            $pad -= $size;
            if ($out) { fclose($out); $st['files']++; } else $st['skipped']++;
        } else $st['skipped']++;
        if ($pad > 0) s_read($h, $c, $pad);
    }
    s_close($h, $c); return true;
}

/* ---------- ikon (lucide) ---------- */
function ico($n) {
    $f = '<path d="M15 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V7Z"/><path d="M14 2v4a2 2 0 0 0 2 2h4"/>';
    $d = '<path d="M20 20a2 2 0 0 0 2-2V8a2 2 0 0 0-2-2h-7.9a2 2 0 0 1-1.69-.9L9.6 3.9A2 2 0 0 0 7.93 3H4a2 2 0 0 0-2 2v13a2 2 0 0 0 2 2Z"/>';
    $i = array(
        'folder' => $d, 'file' => $f,
        'text' => $f . '<path d="M16 13H8M16 17H8M10 9H8"/>',
        'code' => $f . '<path d="m10 13-2 2 2 2M14 17l2-2-2-2"/>',
        'image' => '<rect width="18" height="18" x="3" y="3" rx="2"/><circle cx="9" cy="9" r="2"/><path d="m21 15-3.1-3.1a2 2 0 0 0-2.8 0L6 21"/>',
        'archive' => '<rect width="20" height="5" x="2" y="3" rx="1"/><path d="M4 8v11a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V8M10 12h4"/>',
        'extract' => '<rect width="20" height="5" x="2" y="3" rx="1"/><path d="M4 8v11a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V8M9 15l3-3 3 3M12 12v6"/>',
        'upload' => '<path d="M21 15v4a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2v-4M17 8l-5-5-5 5M12 3v12"/>',
        'download' => '<path d="M21 15v4a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2v-4M7 10l5 5 5-5M12 15V3"/>',
        'fplus' => $d . '<path d="M12 10v6M9 13h6"/>',
        'nplus' => $f . '<path d="M9 15h6M12 18v-6"/>',
        'pencil' => '<path d="M21.2 6.8a1 1 0 0 0-4-4L3.8 16.2a2 2 0 0 0-.5.8l-1.3 4.4a.5.5 0 0 0 .6.6l4.4-1.3a2 2 0 0 0 .8-.5zM15 5l4 4"/>',
        'trash' => '<path d="M3 6h18M19 6v14c0 1-1 2-2 2H7c-1 0-2-1-2-2V6M8 6V4c0-1 1-2 2-2h4c1 0 2 1 2 2v2M10 11v6M14 11v6"/>',
        'search' => '<circle cx="11" cy="11" r="8"/><path d="m21 21-4.3-4.3"/>',
        'logout' => '<path d="M9 21H5a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2h4M16 17l5-5-5-5M21 12H9"/>',
        'drive' => '<path d="M22 12H2M5.5 5.1 2 12v6a2 2 0 0 0 2 2h16a2 2 0 0 0 2-2v-6l-3.5-6.9A2 2 0 0 0 16.8 4H7.2a2 2 0 0 0-1.7 1.1zM6 16h.01M10 16h.01"/>',
        'chev' => '<path d="m9 18 6-6-6-6"/>',
        'up' => '<path d="M14 9 9 4 4 9M20 20h-7a4 4 0 0 1-4-4V4"/>',
        'x' => '<path d="M18 6 6 18M6 6l12 12"/>',
        'back' => '<path d="m12 19-7-7 7-7M19 12H5"/>',
        'info' => '<circle cx="12" cy="12" r="10"/><path d="M12 16v-4M12 8h.01"/>',
        'zap' => '<path d="M4 14a1 1 0 0 1-.78-1.63l9.9-10.2a.5.5 0 0 1 .86.46l-1.92 6.02A1 1 0 0 0 13 10h7a1 1 0 0 1 .78 1.63l-9.9 10.2a.5.5 0 0 1-.86-.46l1.92-6.02A1 1 0 0 0 11 14z"/>',
        'key' => '<circle cx="7.5" cy="15.5" r="5.5"/><path d="m21 2-9.6 9.6M15.5 7.5l3 3L22 7l-3-3"/>',
        'term' => '<rect width="18" height="16" x="3" y="4" rx="2"/><path d="m7 9 3 3-3 3M13 15h4"/>',
    );
    return '<svg viewBox="0 0 24 24" aria-hidden="true">' . $i[$n] . '</svg>';
}

/* ---------- info server ---------- */
function sval($k) { return isset($_SERVER[$k]) && $_SERVER[$k] !== '' ? $_SERVER[$k] : '-'; }
function ext_badge($ok) { return '<span class="st ' . ($ok ? 'y' : 'n') . '">' . ($ok ? 'tersedia' : 'tidak') . '</span>'; }
function server_info() {
    $user = function_exists('get_current_user') ? get_current_user() : '';
    if (function_exists('posix_geteuid') && function_exists('posix_getpwuid')) {
        $pw = @posix_getpwuid(@posix_geteuid());
        if (is_array($pw) && isset($pw['name'])) $user = $pw['name'] . ' (uid ' . $pw['uid'] . ')';
    }
    if ($user === '' || $user === false) $user = getenv('USERNAME') ? getenv('USERNAME') : (getenv('USER') ? getenv('USER') : '-');
    $uname = @php_uname(); if (!$uname) $uname = PHP_OS;
    $sec = array(
        'Server' => array(
            array('Perangkat lunak', h(sval('SERVER_SOFTWARE'))),
            array('Protokol', h(sval('SERVER_PROTOCOL'))),
            array('Host', h(sval('HTTP_HOST'))),
            array('Alamat server', h(sval('SERVER_ADDR')) . ':' . h(sval('SERVER_PORT'))),
            array('Sistem (uname)', h($uname)),
            array('Pengguna (whoami)', h($user)),
            array('Direktori kerja (pwd)', h(getcwd())),
            array('Document root', h(sval('DOCUMENT_ROOT'))),
            array('Folder dikelola', h(ROOT)),
            array('Waktu server', h(date('Y-m-d H:i:s')) . ' &middot; ' . h(date_default_timezone_get())),
        ),
        'PHP' => array(
            array('Versi', h(PHP_VERSION)),
            array('Antarmuka (SAPI)', h(php_sapi_name())),
            array('Batas memori', h(ini_get('memory_limit'))),
            array('Maks upload', h(ini_get('upload_max_filesize'))),
            array('Maks POST', h(ini_get('post_max_size'))),
            array('Maks eksekusi', h(ini_get('max_execution_time')) . ' s'),
            array('Maks file / unggahan', h(ini_get('max_file_uploads'))),
        ),
        'Ekstensi' => array(
            array('ZipArchive', ext_badge(class_exists('ZipArchive'))),
            array('zlib (gzip)', ext_badge(function_exists('gzopen'))),
            array('bz2 (bzip2)', ext_badge(function_exists('bzopen'))),
            array('mbstring', ext_badge(function_exists('mb_convert_encoding'))),
            array('GD', ext_badge(function_exists('imagecreatetruecolor'))),
            array('cURL', ext_badge(function_exists('curl_init'))),
            array('OpenSSL', ext_badge(extension_loaded('openssl'))),
            array('fileinfo', ext_badge(function_exists('finfo_open'))),
        ),
    );
    if (function_exists('disk_total_space') && ($tot = @disk_total_space(absp(''))) && ($free = @disk_free_space(absp(''))) !== false) {
        $sec['Penyimpanan'] = array(
            array('Total', fsize($tot)),
            array('Terpakai', fsize($tot - $free) . ' (' . round(($tot - $free) / $tot * 100) . '%)'),
            array('Bebas', fsize($free)),
        );
    }
    $out = '';
    foreach ($sec as $title => $rows) {
        $out .= '<div class="isec"><h4>' . h($title) . '</h4><dl>';
        foreach ($rows as $r) $out .= '<dt>' . $r[0] . '</dt><dd>' . $r[1] . '</dd>';
        $out .= '</dl></div>';
    }
    return $out;
}

/* ---------- layout ---------- */
function head($title) {
    header('Content-Type: text/html; charset=UTF-8');
    header('X-Frame-Options: SAMEORIGIN');
    echo '<!DOCTYPE html><html lang="id"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><meta name="robots" content="noindex"><title>' . h($title) . '</title><style>';
    ?>
:root{--bg:#fafafa;--sf:#fff;--rs:#f4f4f5;--sd:#f4f4f5;--tx:#171717;--t2:#525252;--t3:#737373;--ln:rgba(23,23,23,.09);--ac:#2f5fd0;--as:rgba(47,95,208,.09);--red:#dc2626;--grn:#16a34a;--pb:#171717;--pt:#fff;--ov:rgba(250,250,250,.85);--mo:ui-monospace,"Cascadia Mono",Consolas,monospace}
@media(prefers-color-scheme:dark){:root{--bg:#141415;--sf:#19191b;--rs:#232325;--sd:#0f0f10;--tx:#ededed;--t2:#a1a1a6;--t3:#85858b;--ln:rgba(237,237,237,.08);--ac:#7aa2ff;--as:rgba(122,162,255,.11);--red:#e5484d;--grn:#4cc38a;--pb:#ededed;--pt:#141415;--ov:rgba(20,20,21,.85)}}
*{box-sizing:border-box;scrollbar-width:none;-ms-overflow-style:none}*::-webkit-scrollbar{width:0;height:0;display:none}
body{margin:0;background:var(--bg);color:var(--tx);font:14px/1.5 system-ui,-apple-system,"Segoe UI",Roboto,sans-serif}a{color:inherit;text-decoration:none}
svg{width:16px;height:16px;flex:none;fill:none;stroke:currentColor;stroke-width:1.5;stroke-linecap:round;stroke-linejoin:round}
.mono{font-family:var(--mo);font-size:12px}.mut{color:var(--t3)}:focus-visible{outline:2px solid var(--ac);outline-offset:2px}
.app{display:grid;grid-template-columns:248px minmax(0,1fr);min-height:100vh}
.side{position:sticky;top:0;height:100vh;display:flex;flex-direction:column;gap:24px;padding:16px 12px;background:var(--sd);border-right:1px solid var(--ln)}
.brand{display:flex;align-items:center;gap:10px;padding:4px 8px;font-size:15px;font-weight:600}.mark{width:24px;height:24px;border-radius:6px;display:grid;place-items:center;background:var(--pb);color:var(--pt)}
.nav{overflow-y:auto;min-height:0}.nav h2{margin:0 8px 8px;font-size:12px;font-weight:500;color:var(--t3)}
.nav a{display:flex;align-items:center;gap:10px;height:32px;padding:0 8px;margin-bottom:2px;border-radius:8px;color:var(--t2);white-space:nowrap;transition:background .15s,color .15s}.nav a span{overflow:hidden;text-overflow:ellipsis}
.nav a:hover,.nav a.on{background:var(--rs);color:var(--tx)}.nav a.on{box-shadow:inset 0 0 0 1px var(--ln)}.nav a.sub{margin-left:12px;height:30px}.nav a.sub svg{width:15px;color:var(--t3)}
.sideacts{display:flex;flex-direction:column;gap:8px}.sideacts .btn{justify-content:center}.sideacts .row{display:flex;gap:8px}.sideacts .row .btn{flex:1;min-width:0}
.sidefoot{margin-top:auto;display:flex;flex-direction:column;gap:12px}.sideinfo{display:flex;flex-direction:column;gap:8px}
.disk{padding:12px;border:1px solid var(--ln);border-radius:12px;background:var(--sf)}.disk b{font-weight:500}
.bar{height:6px;margin:10px 0 8px;border-radius:3px;background:var(--rs);overflow:hidden}.bar i{display:block;height:100%;border-radius:3px;background:var(--ac)}
.top{position:sticky;top:0;z-index:10;height:56px;display:flex;align-items:center;gap:12px;padding:0 24px;background:var(--bg);border-bottom:1px solid var(--ln)}
.crumb{flex:1;min-width:0;display:flex;align-items:center;gap:2px;overflow-x:auto;white-space:nowrap}.crumb a{padding:4px 6px;border-radius:6px;color:var(--t2)}.crumb a:hover{background:var(--rs);color:var(--tx)}.crumb a:last-child{color:var(--tx)}.crumb svg{width:14px;color:var(--t3)}
.search{position:relative;width:240px}.search svg{position:absolute;left:10px;top:10px;color:var(--t3)}.search input[type=search]{width:100%;padding-left:32px}
input[type=text],input[type=password],input[type=search]{height:36px;padding:0 12px;border:1px solid var(--ln);border-radius:8px;background:var(--sf);color:var(--tx);font:inherit;outline:none;transition:border-color .15s}input:focus{border-color:var(--ac)}
.head{display:flex;align-items:flex-end;justify-content:space-between;gap:16px;flex-wrap:wrap;padding:24px 24px 16px}.head h1{margin:0;font-size:24px;font-weight:500;line-height:1.2;overflow-wrap:anywhere}.head p{margin:4px 0 0;color:var(--t3)}.pwd{font-size:12px;display:flex;align-items:center;flex-wrap:wrap;gap:1px;overflow-wrap:anywhere}.pwd a{color:var(--t2);padding:2px 5px;border-radius:5px}.pwd a:hover{background:var(--rs);color:var(--ac)}.pwd a:last-of-type{color:var(--tx)}.pwd span{color:var(--t3)}.pwd .ro{color:var(--red)}
.acts{display:flex;gap:8px;flex-wrap:wrap;align-items:center}
.btn{display:inline-flex;align-items:center;gap:8px;height:36px;padding:0 14px;border:1px solid var(--ln);border-radius:8px;background:var(--sf);color:var(--tx);font:inherit;font-weight:500;cursor:pointer;transition:background .15s,opacity .15s,transform .15s}.btn:hover{background:var(--rs)}.btn:active{transform:scale(.98)}
.btn.pri{background:var(--pb);color:var(--pt);border-color:transparent}.btn.pri:hover{opacity:.88}.btn.dan{background:var(--red);color:#fff;border-color:transparent}.btn.dan:hover{opacity:.88}.btn.sm{height:32px;padding:0 10px}
.ib{width:32px;height:32px;display:inline-grid;place-items:center;border:0;border-radius:8px;background:none;color:var(--t3);cursor:pointer;transition:background .15s,color .15s}.ib:hover{background:var(--rs);color:var(--tx)}.ib.del:hover{color:var(--red)}
.card{margin:0 24px 24px;background:var(--sf);border:1px solid var(--ln);border-radius:12px;overflow:hidden}
table{width:100%;border-collapse:collapse}th{height:36px;padding:0 12px;text-align:left;font-size:12px;font-weight:500;color:var(--t3);border-bottom:1px solid var(--ln)}td{height:44px;padding:0 12px;border-bottom:1px solid var(--ln)}
tbody tr:last-child td{border-bottom:0}tbody tr{transition:background .12s}tbody tr:hover{background:var(--rs)}tbody tr.sel{background:var(--as)}
.nm{display:flex;align-items:center;gap:10px;min-width:0;max-width:100%}.nm svg{color:var(--t3)}.nm span{overflow:hidden;text-overflow:ellipsis;white-space:nowrap}.nm.dir{font-weight:500}
.num{color:var(--t2);white-space:nowrap;font-variant-numeric:tabular-nums}.r{width:1%;text-align:right;white-space:nowrap}.ck{width:1%}.nw{white-space:nowrap}
input[type=checkbox],input[type=radio]{width:16px;height:16px;margin:0;accent-color:var(--ac);cursor:pointer}
.selbar{display:none;align-items:center;gap:12px;padding:8px 12px;background:var(--as);border-bottom:1px solid var(--ln)}.selbar.on{display:flex}
.empty{padding:64px 24px;text-align:center;color:var(--t3)}.empty svg{width:32px;height:32px;margin-bottom:8px}.empty b{display:block;color:var(--tx);font-weight:500}
.toasts{position:fixed;right:16px;bottom:16px;z-index:50;display:flex;flex-direction:column;gap:8px;width:min(400px,calc(100vw - 32px))}
.toast{display:flex;align-items:flex-start;gap:10px;padding:10px 6px 10px 14px;background:var(--sf);border:1px solid var(--ln);border-radius:10px;box-shadow:0 8px 24px rgba(0,0,0,.12);animation:up .3s cubic-bezier(.22,1,.36,1)}
.toast>i{width:8px;height:8px;margin-top:6px;border-radius:50%;background:var(--grn);flex:none}.toast.err>i{background:var(--red)}.toast p{flex:1;margin:0;padding-top:1px;overflow-wrap:anywhere}.toast .ib{width:24px;height:24px}
@keyframes up{from{opacity:0;transform:translateY(8px)}}
.modal{position:fixed;inset:0;z-index:40;display:none;align-items:center;justify-content:center;padding:16px;background:rgba(0,0,0,.45)}.modal.on{display:flex}
.dlg{width:100%;max-width:400px;padding:20px;background:var(--sf);border:1px solid var(--ln);border-radius:16px;animation:up .22s cubic-bezier(.22,1,.36,1)}.dlg h3{margin:0 0 4px;font-size:16px;font-weight:500}.dlg p{margin:0 0 16px;color:var(--t2);overflow-wrap:anywhere}
.dlg label.f{display:block;margin-bottom:6px;font-size:13px;color:var(--t2)}.dlg input[type=text]{width:100%}.dlg .acts{justify-content:flex-end;margin-top:20px}
.opt{display:flex;gap:10px;padding:10px 12px;margin-bottom:8px;border:1px solid var(--ln);border-radius:8px;cursor:pointer}.opt input{margin-top:2px}.opt:has(input:checked){border-color:var(--ac);background:var(--as)}
.permgrid{width:100%;border-collapse:collapse;margin:2px 0 12px}.permgrid th,.permgrid td{padding:6px 4px;text-align:center}.permgrid thead th{font-size:12px;font-weight:500;color:var(--t3)}.permgrid tbody th{text-align:left;font-size:13px;font-weight:500;color:var(--t2)}.permgrid tbody tr+tr th,.permgrid tbody tr+tr td{border-top:1px solid var(--ln)}.permgrid input{width:18px;height:18px;cursor:pointer;accent-color:var(--ac)}
.presets{display:flex;align-items:center;flex-wrap:wrap;gap:6px;margin-bottom:10px}.chip{padding:4px 10px;border:1px solid var(--ln);border-radius:6px;background:var(--sf);color:var(--t2);font:inherit;font-size:12px;cursor:pointer}.chip:hover{border-color:var(--ac);color:var(--ac);background:var(--as)}
.octview{padding:8px 10px;background:var(--rs);border-radius:8px;font-size:13px;color:var(--t2)}.octview b{color:var(--tx);font-size:14px}
.dlg.term{max-width:760px;position:relative;display:flex;flex-direction:column}.dlg.term .cwd{margin:0 0 10px;font-family:var(--mo);font-size:12px;color:var(--t3);overflow-wrap:anywhere}.dlg.term .acts{justify-content:flex-start}
.xclose{position:absolute;top:12px;right:12px}
.termout{height:46vh;min-height:220px;overflow:auto;padding:12px 14px;background:#0b0b0d;color:#e5e5e5;border:1px solid var(--ln);border-radius:10px;font-family:var(--mo);font-size:12.5px;line-height:1.55;white-space:pre-wrap;overflow-wrap:anywhere}
.termout .cmd{color:#7aa2ff}.termout .cmd b{color:#4cc38a;font-weight:600}.termout .cmd .pth{color:#4cc38a}.termout .er{color:#e5484d}.termout .hint{color:#85858b}
.termin{display:flex;align-items:center;gap:6px;margin-top:10px}.termin .ps{flex:0 1 auto;min-width:24px;max-width:55%;overflow:hidden;text-overflow:ellipsis;white-space:nowrap;direction:rtl;text-align:left;font-family:var(--mo);font-size:13px;color:var(--grn);font-weight:600}.termin .psd{flex:0 0 auto;font-family:var(--mo);font-size:13px;color:var(--grn);font-weight:600}.termin .tinwrap{position:relative;flex:1;min-width:0}.termin .tinwrap input{width:100%;height:38px;padding-right:42px;font-family:var(--mo);font-size:13px}.termin .trun{position:absolute;right:5px;top:50%;transform:translateY(-50%);width:28px;height:28px;display:grid;place-items:center;border:0;border-radius:6px;background:var(--ac);color:#fff;cursor:pointer}.termin .trun:hover{opacity:.9}.termin .trun svg{width:16px}.termin .trun:disabled{opacity:.5;cursor:default}
.dlg.edit{max-width:720px;position:relative;display:flex;flex-direction:column}.dlg.edit input[type=text]{width:100%;margin-bottom:12px}
.ecode{width:100%;height:44vh;min-height:220px;resize:vertical;padding:12px;border:1px solid var(--ln);border-radius:10px;background:var(--sd);color:var(--tx);font-family:var(--mo);font-size:12.5px;line-height:1.55;white-space:pre;overflow:auto;outline:none}.ecode:focus{border-color:var(--ac)}
.epreview{text-align:center;padding:8px;background:var(--sd);border:1px solid var(--ln);border-radius:10px}.epreview img{max-width:100%;max-height:50vh;border-radius:6px}
.enote{padding:14px;background:var(--rs);border-radius:10px;color:var(--t2)}.enote a{color:var(--ac);text-decoration:underline}
.dlg.info{max-width:560px;max-height:85vh;display:flex;flex-direction:column}.dlg.info h3{margin-bottom:12px}.dlg.info .body{overflow:auto;margin:0 -4px;padding:0 4px}.dlg.info .acts{margin-top:16px}
.isec{margin-bottom:16px}.isec:last-child{margin-bottom:0}.isec h4{margin:0 0 4px;font-size:12px;font-weight:500;color:var(--t3)}
.isec dl{margin:0;display:grid;grid-template-columns:148px minmax(0,1fr)}.isec dt,.isec dd{padding:6px 10px 6px 0;border-bottom:1px solid var(--ln);font-size:13px}.isec dt{color:var(--t2)}.isec dd{margin:0;padding-right:0;font-family:var(--mo);font-size:12px;overflow-wrap:anywhere}
.st{display:inline-block;font-family:system-ui,sans-serif;font-size:11px;padding:1px 8px;border-radius:999px}.st.y{color:var(--grn);background:rgba(22,163,74,.13)}.st.n{color:var(--t3);background:var(--rs)}.opt small{display:block;color:var(--t3);overflow-wrap:anywhere}
.drop{position:fixed;inset:12px;z-index:30;display:none;align-items:center;justify-content:center;gap:10px;border:2px dashed var(--ac);border-radius:16px;background:var(--ov);font-size:16px;font-weight:500;pointer-events:none}.drop.on{display:flex}.drop svg{width:20px;height:20px;color:var(--ac)}
.prog{position:fixed;top:0;left:0;z-index:60;height:2px;width:0;background:var(--ac);transition:width .2s}
textarea{display:block;width:100%;min-height:calc(100vh - 190px);padding:16px;border:0;background:var(--sf);color:var(--tx);font:13px/1.6 var(--mo);tab-size:4;white-space:pre;resize:vertical;outline:none}
.dirty{display:none;align-items:center;gap:6px;color:var(--t2)}.dirty.on{display:inline-flex}.dirty i{width:6px;height:6px;border-radius:50%;background:var(--ac)}
.preview{padding:24px;text-align:center}.preview img{max-width:100%;height:auto;border-radius:8px}
.login{min-height:100vh;display:grid;place-items:center;padding:16px}.login form{width:100%;max-width:360px;padding:24px;background:var(--sf);border:1px solid var(--ln);border-radius:16px}.login h1{margin:16px 0 4px;font-size:20px;font-weight:500}.login input{width:100%;margin-bottom:12px}.login .btn{width:100%;justify-content:center}.login .er{margin:-4px 0 12px;color:var(--red);font-size:13px}
@media(max-width:900px){.app{grid-template-columns:1fr}.side,.hm{display:none}.top,.head{padding-left:16px;padding-right:16px}.card{margin:0 16px 16px}.search{width:150px}input[type=text],input[type=search],input[type=password]{font-size:16px}}
@media(prefers-reduced-motion:reduce){*{animation:none!important;transition:none!important}}
<?php
    echo '</style></head><body>';
}
function toasts() {
    echo '<div class="toasts" role="status" aria-live="polite" id="toasts">';
    if (!empty($_SESSION['fm_flash'])) foreach ($_SESSION['fm_flash'] as $f)
        echo '<div class="toast' . ($f[1] ? '' : ' err') . '"><i></i><p>' . h($f[0]) . '</p><button class="ib" aria-label="Tutup" onclick="this.parentNode.remove()">' . ico('x') . '</button></div>';
    $_SESSION['fm_flash'] = array();
    echo '</div>';
}
function shell($rel, $file, $max = 0) {
    global $CONFIG, $BASES, $BI;
    echo '<div class="app"><aside class="side"><a class="brand" href="' . h(url(array())) . '"><span class="mark">' . ico('folder') . '</span>' . h($CONFIG['title']) . '</a>';
    if ($file === '') echo '<div class="sideacts"><button class="btn pri" id="upBtn" title="Maks ' . fsize($max) . ' per unggahan">' . ico('upload') . 'Upload</button><div class="row"><button class="btn" data-new="mkdir" title="Folder baru">' . ico('fplus') . 'Folder</button><button class="btn" data-new="mkfile" title="File baru">' . ico('nplus') . 'File</button></div><button class="btn" id="termBtn" title="Jalankan perintah di folder ini">' . ico('term') . 'Terminal</button></div><input type="file" id="upIn" multiple hidden>';
    echo '<nav class="nav"><h2>Lokasi</h2>';
    $top = strpos($rel, '/') === false ? $rel : substr($rel, 0, strpos($rel, '/'));
    foreach ($BASES as $bi => $bz) {
        $act = ($bi === $BI);
        echo '<a href="' . h(url(array('b' => $bi))) . '"' . ($act && $rel === '' && !$file ? ' class="on"' : '') . '>' . ico($bz['icon']) . '<span>' . h($bz['label']) . '</span></a>';
        if (!$act) continue;
        $n = 0;
        foreach (ls(absp('')) as $d) {
            if ($d === '.' || $d === '..' || !is_dir(absp($d))) continue;
            if (++$n > 15) break;
            echo '<a class="sub' . ($top === $d ? ' on' : '') . '" href="' . h(url(array('p' => $d))) . '">' . ico('folder') . '<span>' . h($d) . '</span></a>';
        }
    }
    echo '</nav><div class="sidefoot">';
    if ($file === '') echo '<div class="sideinfo"><button class="btn" id="purgeBtn">' . ico('zap') . 'Purge cache</button><a class="btn" href="' . h(url(array('do' => 'phpinfo'))) . '" target="_blank" rel="noopener">' . ico('code') . 'PHP info</a><button class="btn" id="srvBtn">' . ico('info') . 'Info server</button></div>';
    if (function_exists('disk_total_space') && ($tot = @disk_total_space(absp(''))) && ($free = @disk_free_space(absp(''))) !== false) {
        $pct = round(($tot - $free) / $tot * 100);
        echo '<div class="disk"><div><b>Penyimpanan</b></div><div class="bar" role="meter" aria-valuenow="' . $pct . '" aria-valuemin="0" aria-valuemax="100" aria-label="Disk terpakai"><i style="width:' . $pct . '%"></i></div><div class="mono mut">' . fsize($tot - $free) . ' / ' . fsize($tot) . ' &middot; ' . $pct . '%</div></div>';
    }
    echo '<div class="mono mut" style="padding:0 8px">PHP ' . h(PHP_VERSION) . '</div></div></aside><main><header class="top"><nav class="crumb mono" aria-label="Lokasi folder"><a href="' . h(url(array())) . '" title="Buka root file manager">' . h(base_url()) . '</a>';
    $acc = '';
    foreach ($rel === '' ? array() : explode('/', $rel) as $s) { $acc = join_rel($acc, $s); echo ico('chev') . '<a href="' . h(url(array('p' => $acc))) . '">' . h($s) . '</a>'; }
    if ($file) echo ico('chev') . '<a href="#">' . h($file) . '</a>';
    echo '</nav>';
    if (!$file) echo '<label class="search">' . ico('search') . '<input type="search" id="q" placeholder="Cari" aria-label="Cari di folder ini"></label>';
    echo '<form method="post" action="' . h(url(array())) . '"><input type="hidden" name="token" value="' . h(TOKEN) . '"><button class="ib" name="action" value="logout" title="Keluar" aria-label="Keluar">' . ico('logout') . '</button></form></header>';
}

/* ================= LOGIN ================= */
function check_pw($in) {
    global $CONFIG;
    $in = (string)$in;
    // 1) bcrypt (paling aman) — verifikasi lewat crypt(), jalan di PHP 5.3+
    $bc = isset($CONFIG['password_bcrypt']) ? trim($CONFIG['password_bcrypt']) : '';
    if ($bc !== '') { $c = crypt($in, $bc); return (is_string($c) && strlen($c) >= 13) ? fm_eq($bc, $c) : false; }
    // 2) sha256
    $g = hash('sha256', $in);
    if (isset($CONFIG['password_sha256']) && $CONFIG['password_sha256'] !== '') return fm_eq(strtolower(trim($CONFIG['password_sha256'])), $g);
    // 3) teks biasa
    return $CONFIG['password'] !== '' ? fm_eq(hash('sha256', $CONFIG['password']), $g) : false;
}
$isPost = isset($_SERVER['REQUEST_METHOD']) && $_SERVER['REQUEST_METHOD'] === 'POST';
if (empty($_SESSION['fm_auth'])) {
    $err = '';
    if ($isPost && p('action') === 'login') {
        if (!token_ok()) $err = 'Sesi kedaluwarsa, coba lagi';
        elseif (check_pw(p('password'))) { session_regenerate_id(true); $_SESSION['fm_auth'] = true; $_SESSION['fm_token'] = fm_rand(); go(array()); }
        else { sleep(1); $err = 'Password salah'; }
    }
    head('Masuk · ' . $CONFIG['title']);
    echo '<div class="login"><form method="post" action="' . h(url(array())) . '"><span class="mark">' . ico('folder') . '</span><h1>' . h($CONFIG['title']) . '</h1><p class="mut" style="margin:0 0 20px">Masukkan password untuk membuka folder server</p>'
        . '<input type="hidden" name="action" value="login"><input type="hidden" name="token" value="' . h(TOKEN) . '"><label class="mut" for="pw" style="display:block;font-size:13px;margin-bottom:6px">Password</label>'
        . '<input type="password" id="pw" name="password" autocomplete="current-password" required autofocus' . ($err ? ' aria-describedby="er" aria-invalid="true"' : '') . '>'
        . ($err ? '<p class="er" id="er" role="alert">' . h($err) . '</p>' : '') . '<button class="btn pri">Masuk</button></form></div></body></html>';
    exit;
}

/* ================= AKSI ================= */
$rel = clean_rel(g('p'));
if ($rel === false || !is_dir(absp($rel)) || !inside(absp($rel))) $rel = '';
$cur = absp($rel);

if ($isPost) {
    $back = array('p' => $rel);
    if (empty($_POST)) { flash('Ukuran upload melebihi batas server (post_max_size ' . ini_get('post_max_size') . ')', false); go($back); }
    if (!token_ok()) { flash('Sesi kedaluwarsa, muat ulang halaman', false); go($back); }
    $a = p('action'); $name = trim(p('name'));
    if ($a === 'logout') { $_SESSION = array(); session_destroy(); go(array()); }
    elseif ($a === 'term') {
        while (ob_get_level()) @ob_end_clean();
        header('Content-Type: application/json; charset=UTF-8');
        $cmd = (string)p('cmd');
        $startdir = (string)p('cwd');
        if ($startdir === '' || !@is_dir($startdir)) $startdir = $cur;
        $res = array('cwd' => $startdir, 'code' => 0, 'out' => '');
        if (trim($cmd) === '') { echo fm_json($res); exit; }
        $disabled = array(); foreach (explode(',', (string)@ini_get('disable_functions')) as $df) $disabled[strtolower(trim($df))] = true;
        @set_time_limit(60);
        $win = (DIRECTORY_SEPARATOR === '\\');
        $marker = "\x01FMCWD\x01";
        // Di Unix: bungkus perintah agar `cd` bertahan antar-perintah — pindah ke cwd, jalankan,
        // lalu laporkan pwd akhir memakai penanda unik yang dipotong dari keluaran di sisi server.
        if (!$win) {
            $run = 'cd ' . escapeshellarg($startdir) . " 2>/dev/null\nexec 2>&1\n" . $cmd . "\n__fmrc=\$?\nprintf '\\n\\001FMCWD\\001%s' \"\$(pwd)\"\nexit \$__fmrc\n";
        } else { $run = $cmd; }
        if (function_exists('proc_open') && empty($disabled['proc_open'])) {
            $descr = array(0 => array('pipe', 'r'), 1 => array('pipe', 'w'), 2 => array('pipe', 'w'));
            $pipes = array(); $pp = @proc_open($run, $descr, $pipes, $startdir);
            if (is_resource($pp)) {
                fclose($pipes[0]);
                $o = stream_get_contents($pipes[1]); fclose($pipes[1]);
                $e = stream_get_contents($pipes[2]); fclose($pipes[2]);
                $res['code'] = proc_close($pp); $res['out'] = $o . $e;
            } else { $res['code'] = -1; $res['out'] = 'Gagal menjalankan perintah.'; }
        } elseif (function_exists('shell_exec') && empty($disabled['shell_exec'])) {
            if (!$win) { $res['out'] = (string)@shell_exec('( ' . $run . ' ) 2>&1'); }
            else { $old = @getcwd(); @chdir($startdir); $res['out'] = (string)@shell_exec($cmd . ' 2>&1'); if ($old !== false) @chdir($old); }
        } else { $res['code'] = -1; $res['out'] = 'Eksekusi perintah dinonaktifkan di server ini (disable_functions).'; }
        if (!$win) {
            $pos = strrpos($res['out'], $marker);
            if ($pos !== false) {
                $nc = trim(substr($res['out'], $pos + strlen($marker)));
                $res['out'] = rtrim(substr($res['out'], 0, $pos), "\r\n");
                if ($nc !== '' && @is_dir($nc)) $res['cwd'] = $nc;
            }
        }
        echo fm_json($res); exit;
    }
    elseif ($a === 'mkdir' || $a === 'mkfile') {
        if (!valid_name($name)) flash('Nama tidak valid', false);
        elseif (file_exists($cur . '/' . $name)) flash('"' . $name . '" sudah ada', false);
        elseif ($a === 'mkdir') flash(@mkdir($cur . '/' . $name, 0755) ? 'Folder "' . $name . '" dibuat' : 'Gagal membuat folder', is_dir($cur . '/' . $name));
        elseif (@file_put_contents($cur . '/' . $name, '') !== false) { flash('File "' . $name . '" dibuat', true); go(array('do' => 'edit', 'f' => join_rel($rel, $name))); }
        else flash('Gagal membuat file', false);
    } elseif ($a === 'upload') {
        @set_time_limit(0); $ok = 0;
        $F = isset($_FILES['files']) ? $_FILES['files'] : array('name' => array(), 'tmp_name' => array(), 'error' => array());
        $msg = array(1 => 'melebihi upload_max_filesize', 2 => 'terlalu besar', 3 => 'terunggah sebagian', 6 => 'folder temp tidak ada', 7 => 'gagal menulis ke disk', 8 => 'diblokir ekstensi PHP');
        foreach ((array)$F['name'] as $i => $n) {
            $e = (int)(is_array($F['error']) ? $F['error'][$i] : $F['error']); $tmp = is_array($F['tmp_name']) ? $F['tmp_name'][$i] : $F['tmp_name'];
            $n = bname($n); $t = $cur . '/' . $n;
            if ($e === 4) continue;
            if ($e) flash('"' . $n . '" gagal: ' . (isset($msg[$e]) ? $msg[$e] : 'error ' . $e), false);
            elseif (!valid_name($n) || is_dir($t) || is_self($t)) flash('"' . $n . '" tidak bisa disimpan dengan nama ini', false);
            elseif (@move_uploaded_file($tmp, $t)) $ok++;
            else flash('Gagal menyimpan "' . $n . '"', false);
        }
        if ($ok) flash($ok . ' file diunggah', true);
    } elseif ($a === 'rename') {
        $old = p('old'); $o = $cur . '/' . $old;
        if (!valid_name($old) || !file_exists($o) || !inside($o)) flash('Item tidak ditemukan', false);
        elseif (!valid_name($name)) flash('Nama baru tidak valid', false);
        elseif (is_self($o)) flash('File manager ini tidak bisa diganti namanya', false);
        elseif ($old !== $name && file_exists($cur . '/' . $name) && strtolower($old) !== strtolower($name)) flash('"' . $name . '" sudah ada', false);
        elseif ($old !== $name) flash(@rename($o, $cur . '/' . $name) ? '"' . $old . '" diganti menjadi "' . $name . '"' : 'Gagal mengganti nama', file_exists($cur . '/' . $name));
    } elseif ($a === 'chmod') {
        $t = $cur . '/' . $name; $mode = preg_replace('/[^0-7]/', '', p('mode'));
        if (!valid_name($name) || !file_exists($t) || !inside($t)) flash('Item tidak ditemukan', false);
        elseif (is_self($t)) flash('File manager ini tidak bisa diubah izinnya', false);
        elseif ($mode === '' || strlen($mode) > 4) flash('Izin tidak valid (contoh: 755 atau 0644)', false);
        else { $oct = intval($mode, 8); $ok = @chmod($t, $oct); flash($ok ? 'Izin "' . $name . '" diubah ke ' . sprintf('%04o', $oct) : 'Gagal mengubah izin "' . $name . '" (harus jadi pemilik file)', $ok); }
    } elseif ($a === 'delete') {
        $ok = 0; $items = isset($_POST['items']) ? (array)$_POST['items'] : array();
        foreach ($items as $n) {
            $t = $cur . '/' . $n;
            if (!valid_name($n) || !(file_exists($t) || is_link($t)) || (!inside($t) && !is_link($t))) continue;
            if (is_self($t)) { flash('File manager ini tidak bisa dihapus', false); continue; }
            if (rrm($t)) $ok++; else flash('Gagal menghapus "' . $n . '"', false);
        }
        if ($ok) flash($ok . ' item dihapus', true);
    } elseif ($a === 'extract') {
        $t = $cur . '/' . $name;
        if (!valid_name($name) || !is_file($t) || !inside($t) || arc_type($name) === '') flash('Arsip tidak ditemukan', false);
        else {
            $here = p('mode') === 'here'; $dest = $cur . '/' . arc_base($name);
            for ($i = 1; !$here && file_exists($dest); $i++) $dest = $cur . '/' . arc_base($name) . '_' . $i;
            $st = array(); $err = '';
            if (extract_arc($t, $here ? $cur : $dest, $st, $err))
                flash('"' . $name . '" diekstrak ke ' . ($here ? 'folder ini' : '"' . bname($dest) . '"') . ': ' . $st['files'] . ' file, ' . $st['dirs'] . ' folder' . ($st['skipped'] ? ', ' . $st['skipped'] . ' dilewati' : ''), true);
            else flash('Gagal ekstrak: ' . $err, false);
        }
    } elseif ($a === 'save') {
        $f = clean_rel(p('f')); $t = $f ? absp($f) : '';
        if (!$f || !is_file($t) || !inside($t)) flash('File tidak ditemukan', false);
        else {
            $c = p('content'); $o = @file_get_contents($t);
            if ($o !== false && strpos($o, "\r\n") === false) $c = str_replace("\r\n", "\n", $c);
            flash(@file_put_contents($t, $c) !== false ? 'Perubahan disimpan' : 'Gagal menyimpan, periksa izin tulis', is_writable($t));
            go(array('do' => 'edit', 'f' => $f));
        }
    } elseif ($a === 'edit') {
        $f = clean_rel(p('f')); $t = $f ? absp($f) : '';
        if (!$f || !is_file($t) || !inside($t)) { flash('File tidak ditemukan', false); go($back); }
        $old = bname($f); $dir = parent_rel($f); $newname = trim(p('name'));
        $hasC = array_key_exists('content', $_POST);
        $ok = false; $msg = array();
        if ($hasC) {
            // isi file manager pun boleh diedit oleh admin (rename-nya yang diblokir)
            if (@is_writable($t)) {
                $c = p('content'); $o = @file_get_contents($t);
                if ($o !== false && strpos($o, "\r\n") === false) $c = str_replace("\r\n", "\n", $c);
                if (@file_put_contents($t, $c) !== false) { $ok = true; $msg[] = 'isi disimpan'; }
                else $msg[] = 'gagal menyimpan isi (izin tulis?)';
            } else $msg[] = 'file tidak dapat ditulis';
        }
        if ($newname !== '' && $newname !== $old) {
            $nt = dirname($t) . '/' . $newname;
            if (is_self($t)) $msg[] = 'nama file manager ini tidak bisa diubah';
            elseif (!valid_name($newname)) $msg[] = 'nama baru tidak valid';
            elseif (file_exists($nt) && strtolower($old) !== strtolower($newname)) $msg[] = '"' . $newname . '" sudah ada';
            elseif (@rename($t, $nt)) { $ok = true; $msg[] = 'nama diubah menjadi "' . $newname . '"'; }
            else $msg[] = 'gagal mengubah nama';
        }
        if (!$msg) $msg[] = 'tidak ada perubahan';
        $m = implode(', ', $msg); $m = strtoupper(substr($m, 0, 1)) . substr($m, 1);
        flash($m, $ok);
        go(array('p' => $dir));
    } elseif ($a === 'purge') {
        @set_time_limit(30);
        $done = array(); $skip = array();
        // 1. OPcache (opcode) — PHP 5.5+
        if (function_exists('opcache_reset')) { if (@opcache_reset()) $done[] = 'OPcache'; else $skip[] = 'OPcache (nonaktif/dibatasi)'; }
        // 2. APCu (user cache)
        if (function_exists('apcu_clear_cache')) { if (@apcu_clear_cache()) $done[] = 'APCu'; }
        // 3. APC (opcode+user, PHP 5.x lama)
        if (function_exists('apc_clear_cache')) { @apc_clear_cache(); @apc_clear_cache('user'); $done[] = 'APC'; }
        // 4. WinCache (Windows/IIS)
        if (function_exists('wincache_ucache_clear')) { if (@wincache_ucache_clear()) $done[] = 'WinCache'; }
        if (function_exists('wincache_refresh_if_changed')) @wincache_refresh_if_changed();
        // 5. Redis (phpredis) — flush DB aktif di localhost
        if (class_exists('Redis')) { try { $rd = new Redis(); if (@$rd->connect('127.0.0.1', 6379, 1.0)) { @$rd->flushDB(); $done[] = 'Redis'; @$rd->close(); } else $skip[] = 'Redis (tak terhubung)'; } catch (Exception $e) { $skip[] = 'Redis (error)'; } }
        // 6. Memcached (ext memcached)
        if (class_exists('Memcached')) { try { $mc = new Memcached(); $mc->addServer('127.0.0.1', 11211); if (@$mc->flush()) $done[] = 'Memcached'; else $skip[] = 'Memcached (tak terhubung)'; } catch (Exception $e) { $skip[] = 'Memcached (error)'; } }
        // 7. Memcache (ext lama)
        if (class_exists('Memcache')) { try { $mm = new Memcache(); if (@$mm->connect('127.0.0.1', 11211, 1)) { @$mm->flush(); $done[] = 'Memcache'; @$mm->close(); } } catch (Exception $e) {} }
        // 8. realpath + stat cache (selalu ada)
        if (function_exists('clearstatcache')) { @clearstatcache(true); $done[] = 'realpath/stat'; }
        if (function_exists('gc_collect_cycles')) @gc_collect_cycles();
        $m = $done ? 'Cache dibersihkan: ' . implode(', ', $done) : 'Tidak ada cache yang bisa dibersihkan di server ini';
        if ($skip) $m .= ' &middot; dilewati: ' . implode(', ', $skip);
        flash($m, true);
    } else flash('Aksi tidak dikenal', false);
    go($back);
}

/* ================= UNDUH / GAMBAR ================= */
$do = g('do');
if ($do === 'phpinfo') {
    while (ob_get_level()) @ob_end_clean();
    header('X-Frame-Options: SAMEORIGIN');
    if (!function_exists('phpinfo')) { header('Content-Type: text/plain; charset=UTF-8'); echo 'phpinfo() dinonaktifkan di server ini.'; exit; }
    header('Content-Type: text/html; charset=UTF-8');
    phpinfo();
    exit;
}
if ($do === 'download' || $do === 'raw' || $do === 'edit') {
    $f = clean_rel(g('f')); $t = $f ? absp($f) : '';
    if (!$f || !is_file($t) || !inside($t)) { flash('File tidak ditemukan', false); go(array('p' => $rel)); }
    $name = bname($f);
}
if ($do === 'download' || $do === 'raw') {
    while (ob_get_level()) @ob_end_clean();
    @set_time_limit(0);
    if ($do === 'raw' && mime_img($name)) { header('Content-Type: ' . mime_img($name)); header('X-Content-Type-Options: nosniff'); header("Content-Security-Policy: default-src 'none'; style-src 'unsafe-inline'; sandbox"); }
    else { header('Content-Type: application/octet-stream'); header('Content-Disposition: attachment; filename="' . preg_replace('/[^\x20-\x7E]|"/', '_', $name) . '"; filename*=UTF-8\'\'' . rawurlencode($name)); }
    header('Content-Length: ' . filesize($t));
    $fh = fopen($t, 'rb'); while (!feof($fh)) { echo fread($fh, 65536); flush(); } fclose($fh);
    exit;
}

/* ================= EDITOR ================= */
if ($do === 'edit') {
    $dir = parent_rel($f); $size = filesize($t); $back = h(url(array('p' => $dir)));
    $edit = !mime_img($name) && $size <= $CONFIG['max_edit_size'] && is_text($t);
    head($name . ' · ' . $CONFIG['title']); shell($dir, $name);
    echo '<div class="head"><div><h1>' . h($name) . '</h1><p class="mono">' . fsize($size) . ' &middot; diubah ' . date('Y-m-d H:i', filemtime($t)) . ' &middot; ' . substr(sprintf('%o', fileperms($t)), -4) . '</p></div><div class="acts">'
        . '<span class="dirty" id="dirty"><i></i>Belum disimpan</span><a class="btn" href="' . $back . '">' . ico('back') . 'Kembali</a><a class="btn" href="' . h(url(array('do' => 'download', 'f' => $f))) . '">' . ico('download') . 'Unduh</a>'
        . ($edit && is_writable($t) ? '<button class="btn pri" form="ed" title="Ctrl+S">Simpan</button>' : '') . '</div></div><div class="card">';
    if (mime_img($name)) echo '<div class="preview"><img src="' . h(url(array('do' => 'raw', 'f' => $f))) . '" alt="' . h($name) . '"></div>';
    elseif (!$edit) echo '<div class="empty">' . ico('file') . '<b>Pratinjau tidak tersedia</b>' . ($size > $CONFIG['max_edit_size'] ? 'File lebih besar dari ' . fsize($CONFIG['max_edit_size']) : 'File biner') . ', silakan unduh</div>';
    else echo '<form method="post" id="ed" action="' . $back . '"><input type="hidden" name="token" value="' . h(TOKEN) . '"><input type="hidden" name="action" value="save"><input type="hidden" name="f" value="' . h($f) . '"><textarea name="content" id="code" spellcheck="false" aria-label="Isi file"' . (is_writable($t) ? '' : ' readonly') . '>' . h(file_get_contents($t)) . '</textarea></form>';
    echo '</div></main></div>';
    toasts();
    ?>
<script>
(function(){var t=document.getElementById('code'),f=document.getElementById('ed'),d=document.getElementById('dirty'),dirty=false;
if(t){t.oninput=function(){dirty=true;d.className='dirty on'};
t.onkeydown=function(e){if(e.keyCode===9){e.preventDefault();var s=t.selectionStart;t.value=t.value.slice(0,s)+'\t'+t.value.slice(t.selectionEnd);t.selectionStart=t.selectionEnd=s+1;t.oninput()}};
document.onkeydown=function(e){if((e.ctrlKey||e.metaKey)&&e.keyCode===83){e.preventDefault();dirty=false;f.submit()}};
f.onsubmit=function(){dirty=false};window.onbeforeunload=function(){return dirty?'Perubahan belum disimpan':undefined}}
setTimeout(function(){var o=document.querySelectorAll('.toast:not(.err)');for(var i=0;i<o.length;i++)o[i].remove()},5000)})();
</script></body></html>
<?php
    exit;
}

/* ================= DAFTAR FILE ================= */
$rows = array(); $nd = 0;
foreach (ls($cur) as $n) {
    if ($n === '.' || $n === '..') continue;
    $pth = $cur . '/' . $n; $dir = is_dir($pth); $nd += $dir;
    $sz = $dir ? 0 : @filesize($pth);
    $img = (!$dir && mime_img($n)) ? 1 : 0;
    $ed = (!$dir && !$img && $sz !== false && $sz <= $CONFIG['max_edit_size'] && is_text($pth)) ? 1 : 0;
    $rows[] = array('n' => $n, 'd' => $dir, 's' => $dir ? 0 : $sz, 'm' => @filemtime($pth), 'p' => perm_sym($pth), 'o' => substr(sprintf('%o', @fileperms($pth)), -4), 'og' => owner_sym($pth), 'self' => !$dir && is_self($pth), 'ed' => $ed, 'img' => $img, 'w' => (!$dir && @is_writable($pth)) ? 1 : 0);
}
function sort_rows($a, $b) { return $a['d'] !== $b['d'] ? ($a['d'] ? -1 : 1) : strnatcasecmp($a['n'], $b['n']); }
usort($rows, 'sort_rows');
$max = min(ini_bytes(ini_get('upload_max_filesize')), ini_bytes(ini_get('post_max_size')));
$U = h(url(array('p' => $rel)));

head(($rel === '' ? 'root' : $rel) . ' · ' . $CONFIG['title']); shell($rel, '', $max);
// Breadcrumb pwd: pecah seluruh jalur jadi tautan per-folder. Bila base filesystem aktif,
// folder leluhur di atas root pun bisa diklik (mis. /var/www/html -> mundur ke /var/www).
$FSB = -1; foreach ($BASES as $fbi => $fbz) { if ($fbz['root'] === '') { $FSB = $fbi; break; } }
$crumbs = array();
if ($FSB >= 0) {
    $crumbs[] = array('/', url(array('b' => $FSB)));
    $segs = ROOT === '' ? array() : explode('/', ltrim(ROOT, '/')); $accAbs = ''; $ns = count($segs);
    for ($i = 0; $i < $ns; $i++) { $accAbs .= '/' . $segs[$i];
        $crumbs[] = array($segs[$i], ($i === $ns - 1) ? url(array()) : url(array('b' => $FSB, 'p' => ltrim($accAbs, '/'))));
    }
} else { $crumbs[] = array(ROOT === '' ? '/' : ROOT, url(array())); }
$pwacc = '';
foreach ($rel === '' ? array() : explode('/', $rel) as $pws) { $pwacc = join_rel($pwacc, $pws); $crumbs[] = array($pws, url(array('p' => $pwacc))); }
$pwd = ''; $prev = null;
foreach ($crumbs as $cr) { if ($prev !== null && $prev !== '/') $pwd .= '<span>/</span>'; $pwd .= '<a href="' . h($cr[1]) . '" title="Ganti ke direktori ini">' . h($cr[0]) . '</a>'; $prev = $cr[0]; }
echo '<div class="head"><div><h1>' . h($rel === '' ? 'root' : bname($rel)) . '</h1><p class="pwd mono">' . $pwd . (is_writable($cur) ? '' : ' <span class="ro">&middot; read-only</span>') . '</p></div></div>';
echo '<div class="card"><form method="post" id="lf" action="' . $U . '"><input type="hidden" name="token" value="' . h(TOKEN) . '"><input type="hidden" name="action" value="delete">'
    . '<div class="selbar" id="sb"><span id="sc"></span><button type="button" class="btn sm dan" id="bulkDel">' . ico('trash') . 'Hapus</button><button type="button" class="btn sm" id="selNone">Batal</button></div>';
if (!$rows && $rel === '') echo '<div class="empty">' . ico('upload') . '<b>Folder ini kosong</b>Tarik file ke sini atau klik Upload</div>';
else {
    echo '<table><thead><tr><th class="ck"><input type="checkbox" id="all" aria-label="Pilih semua"></th><th>Nama</th><th class="hm">Ukuran</th><th class="hm">Diubah</th><th class="hm">Pemilik</th><th class="hm">Izin</th><th class="r"><span class="mut" style="font-weight:400">Aksi</span></th></tr></thead><tbody>';
    if ($rel !== '') echo '<tr><td></td><td colspan="6"><a class="nm" href="' . h(url(array('p' => parent_rel($rel)))) . '">' . ico('up') . '<span class="mut">Folder atas</span></a></td></tr>';
    foreach ($rows as $r) {
        $ir = join_rel($rel, $r['n']); $n = h($r['n']); $at = $r['d'] ? '' : arc_type($r['n']);
        echo '<tr data-n="' . h(strtolower($r['n'])) . '"><td class="ck">' . ($r['self'] ? '' : '<input type="checkbox" name="items[]" value="' . $n . '" aria-label="Pilih ' . $n . '">') . '</td>'
            . '<td style="max-width:0;width:60%"><a class="nm' . ($r['d'] ? ' dir' : '') . '"' . ($r['d'] ? '' : ' data-a="edit" data-n="' . $n . '" data-f="' . h($ir) . '" data-ed="' . $r['ed'] . '" data-img="' . $r['img'] . '" data-w="' . $r['w'] . '" data-self="' . ($r['self'] ? '1' : '0') . '"') . ' href="' . h(url($r['d'] ? array('p' => $ir) : array('do' => 'edit', 'f' => $ir))) . '" title="' . $n . '">' . ico($r['d'] ? 'folder' : ftype($r['n'])) . '<span>' . $n . '</span>' . ($r['self'] ? '<span class="mono mut">ini</span>' : '') . '</a></td>'
            . '<td class="num hm">' . ($r['d'] ? '<span class="mut">&ndash;</span>' : fsize($r['s'])) . '</td><td class="num hm">' . ($r['m'] ? date('Y-m-d H:i', $r['m']) : '') . '</td><td class="hm mono mut nw">' . h($r['og']) . '</td><td class="hm mono mut nw">' . h($r['p']) . '</td><td class="r">'
            . ($at ? '<button type="button" class="ib" data-a="extract" data-n="' . $n . '" data-b="' . h(arc_base($r['n'])) . '" title="Ekstrak" aria-label="Ekstrak ' . $n . '">' . ico('extract') . '</button>' : '')
            . ($r['d'] ? '' : '<a class="ib" href="' . h(url(array('do' => 'download', 'f' => $ir))) . '" title="Unduh" aria-label="Unduh ' . $n . '">' . ico('download') . '</a>')
            . ($r['self'] ? '' : '<button type="button" class="ib" data-a="chmod" data-n="' . $n . '" data-m="' . h($r['o']) . '" data-d="' . ($r['d'] ? '1' : '0') . '" title="Ubah izin" aria-label="Ubah izin ' . $n . '">' . ico('key') . '</button><button type="button" class="ib" data-a="edit" data-n="' . $n . '" data-f="' . h($ir) . '" data-ed="' . $r['ed'] . '" data-img="' . $r['img'] . '" data-w="' . $r['w'] . '" data-self="0" title="Edit" aria-label="Edit ' . $n . '">' . ico('pencil') . '</button><button type="button" class="ib del" data-a="delete" data-n="' . $n . '" title="Hapus" aria-label="Hapus ' . $n . '">' . ico('trash') . '</button>')
            . '</td></tr>';
    }
    if (!$rows) echo '<tr><td></td><td colspan="6" class="mut">Folder ini kosong. Tarik file ke sini untuk mengunggah</td></tr>';
    echo '</tbody></table>';
}
echo '</form></div></main></div><div id="srvdata" hidden>' . server_info() . '</div><div class="modal" id="md" role="dialog" aria-modal="true" aria-labelledby="mt"></div><div class="drop" id="drop">' . ico('upload') . 'Lepaskan untuk mengunggah ke <span class="mono">/' . h($rel) . '</span></div><div class="prog" id="prog"></div>';
toasts();
?>
<script>
(function(){
var T=<?php echo json_encode(TOKEN); ?>,U=<?php echo json_encode(url(array('p' => $rel))); ?>,MAX=<?php echo (float)$max; ?>,CWD=<?php echo json_encode($cur); ?>,SELF=<?php echo json_encode(bname(isset($_SERVER['SCRIPT_NAME']) ? $_SERVER['SCRIPT_NAME'] : '')); ?>,B=<?php echo (int)$BI; ?>,XICO=<?php echo json_encode(ico('x')); ?>,CHEV=<?php echo json_encode(ico('chev')); ?>,D=document,$=function(s){return D.getElementById(s)},md=$('md'),last;
function esc(s){return String(s).replace(/[&<>"]/g,function(c){return{'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;'}[c]})}
function post(d){var f=D.createElement('form');f.method='post';f.action=U;d.token=T;for(var k in d){var v=[].concat(d[k]);for(var i=0;i<v.length;i++){var e=D.createElement('input');e.type='hidden';e.name=k;e.value=v[i];f.appendChild(e)}}D.body.appendChild(f);f.submit()}
function toast(m,err){var t=D.createElement('div');t.className='toast'+(err?' err':'');t.innerHTML='<i></i><p>'+esc(m)+'</p><button class="ib" aria-label="Tutup"><?php echo addslashes(ico('x')); ?></button>';t.lastChild.onclick=function(){t.remove()};$('toasts').appendChild(t);if(!err)setTimeout(function(){t.remove()},5000)}
function close(){md.className='modal';if(last)last.focus()}
/* o: t judul, p teks, l label input, v nilai, r opsi radio, ok label tombol, dan merah, cb(nilai) */
function ask(o){last=D.activeElement;var h='<form class="dlg"><h3 id="mt">'+esc(o.t)+'</h3>'+(o.p?'<p>'+o.p+'</p>':'');
if(o.l)h+='<label class="f" for="mi">'+esc(o.l)+'</label><input type="text" id="mi" required value="'+esc(o.v||'')+'" autocomplete="off">';
if(o.r)for(var i=0;i<o.r.length;i++)h+='<label class="opt"><input type="radio" name="m" value="'+o.r[i][0]+'"'+(i?'':' checked')+'><span>'+esc(o.r[i][1])+'<small>'+esc(o.r[i][2])+'</small></span></label>';
md.innerHTML=h+'<div class="acts"><button type="button" class="btn" id="mc">Batal</button><button class="btn '+(o.dan?'dan':'pri')+'">'+esc(o.ok)+'</button></div></form>';md.className='modal on';
var f=md.firstChild,i=$('mi');$('mc').onclick=close;(i||f.querySelector('.btn:last-child')).focus();if(i&&o.v){var x=o.v.lastIndexOf('.');i.setSelectionRange(0,x>0?x:o.v.length)}
f.onsubmit=function(e){e.preventDefault();var r=f.querySelector('input[name=m]:checked');o.cb(i?i.value.trim():(r?r.value:''))}}
function chmodDlg(n,m,isdir){last=D.activeElement;m=(''+m).replace(/[^0-7]/g,'');var cur=m.length>=3?m.slice(-3):'644';
var rows=['Pemilik','Grup','Lainnya'],cols=[['Baca (r)',4],['Tulis (w)',2],['Eksekusi (x)',1]];
var h='<form class="dlg"><h3 id="mt">Ubah izin</h3><p>'+esc(n)+' &middot; sekarang 0'+cur+'</p><table class="permgrid"><thead><tr><th></th><th>'+cols[0][0]+'</th><th>'+cols[1][0]+'</th><th>'+cols[2][0]+'</th></tr></thead><tbody>';
for(var i=0;i<3;i++){var dg=parseInt(cur.charAt(i),8);h+='<tr><th>'+rows[i]+'</th>';for(var j=0;j<3;j++){var v=cols[j][1];h+='<td><input type="checkbox" data-g="'+i+'" data-v="'+v+'"'+((dg&v)?' checked':'')+' aria-label="'+rows[i]+' '+cols[j][0]+'"></td>'}h+='</tr>'}
h+='</tbody></table><div class="presets"><span class="mut">Preset:</span>';
var ps=[['755','rwxr-xr-x'],['644','rw-r--r--'],['700','rwx------'],['600','rw-------'],['775','rwxrwxr-x'],['777','rwxrwxrwx']];
for(var p=0;p<ps.length;p++)h+='<button type="button" class="chip" data-v="'+ps[p][0]+'" title="'+ps[p][1]+'">'+ps[p][0]+'</button>';
h+='</div><div class="octview">Hasil: <b id="octo"></b> &middot; <span id="symo" class="mono"></span></div>';
md.innerHTML=h+'<div class="acts"><button type="button" class="btn" id="mc">Batal</button><button class="btn pri">Terapkan</button></div></form>';
md.className='modal on';var f=md.firstChild,cbs=f.querySelectorAll('input[type=checkbox]');
function calc(){var d=[0,0,0];for(var i=0;i<cbs.length;i++)if(cbs[i].checked)d[+cbs[i].getAttribute('data-g')]+=+cbs[i].getAttribute('data-v');return d}
function sym(d){var s=isdir?'d':'-',c='rwx',b=[4,2,1];for(var i=0;i<3;i++)for(var j=0;j<3;j++)s+=(d[i]&b[j])?c.charAt(j):'-';return s}
function upd(){var d=calc();$('octo').textContent='0'+d[0]+d[1]+d[2];$('symo').textContent=sym(d)}
for(var i=0;i<cbs.length;i++)cbs[i].onchange=upd;
var ch=f.querySelectorAll('.chip');for(var c=0;c<ch.length;c++)ch[c].onclick=function(){var v=this.getAttribute('data-v');for(var i=0;i<cbs.length;i++){var g=+cbs[i].getAttribute('data-g');cbs[i].checked=(parseInt(v.charAt(g),8)&+cbs[i].getAttribute('data-v'))>0}upd()};
upd();$('mc').onclick=close;f.querySelector('.btn.pri').focus();
f.onsubmit=function(e){e.preventDefault();var d=calc();post({action:'chmod',name:n,mode:''+d[0]+d[1]+d[2]})}}
function termDlg(){last=D.activeElement;
md.innerHTML='<form class="dlg term"><button type="button" class="ib xclose" id="mc" aria-label="Tutup">'+XICO+'</button><h3 id="mt">Terminal</h3>'
+'<div class="termout" id="tout"><span class="hint">Perintah dijalankan di folder berjalan (lihat di sebelah kiri input). `cd` berpindah folder dan bertahan. Enter untuk menjalankan, panah atas/bawah untuk riwayat.</span>\n</div>'
+'<div class="termin"><span class="ps" id="tps"></span><span class="psd">$</span><span class="tinwrap"><input type="text" id="tin" autocomplete="off" autocapitalize="off" autocorrect="off" spellcheck="false" placeholder="mis. ls -la"><button type="button" class="trun" id="trun" aria-label="Jalankan">'+CHEV+'</button></span></div>'
+'<div class="acts"><button type="button" class="btn" id="tclr">Bersihkan</button></div></form>';
md.className='modal on';var f=md.firstChild,out=$('tout'),inp=$('tin'),busy=false,hist=[],hi=0,dir=CWD;
function setdir(d){dir=d;CWD=d;var e=$('tps');e.textContent=d;e.title=d}
setdir(CWD);
function add(cls,txt){var s=D.createElement('span');if(cls)s.className=cls;s.textContent=txt;out.appendChild(s);out.scrollTop=out.scrollHeight}
function run(){if(busy)return;var c=inp.value;if(!c.replace(/\s/g,''))return;
hist.push(c);hi=hist.length;inp.value='';
var ln=D.createElement('div');ln.className='cmd';ln.innerHTML='<span class="pth">'+esc(dir)+'</span> <b>$</b> '+esc(c);out.appendChild(ln);out.scrollTop=out.scrollHeight;
busy=true;$('trun').disabled=true;
var x=new XMLHttpRequest();x.open('POST',U);x.setRequestHeader('Content-Type','application/x-www-form-urlencoded');
x.onload=function(){busy=false;$('trun').disabled=false;var r;try{r=JSON.parse(x.responseText)}catch(e){r=null}
if(!r){add('er',(x.responseText||'Gagal menjalankan perintah')+'\n');inp.focus();return}
if(r.out&&r.out.length)add('',r.out.replace(/\n$/,'')+'\n');
if(r.code)add('er','[kode keluar '+r.code+']\n');
if(r.cwd)setdir(r.cwd);
out.scrollTop=out.scrollHeight;inp.focus()};
x.onerror=function(){busy=false;$('trun').disabled=false;add('er','Koneksi gagal\n');inp.focus()};
x.send('action=term&token='+encodeURIComponent(T)+'&ajax=1&cwd='+encodeURIComponent(dir)+'&cmd='+encodeURIComponent(c))}
inp.onkeydown=function(e){if(e.keyCode===13){e.preventDefault();run()}else if(e.keyCode===38){if(hi>0){hi--;inp.value=hist[hi]||''}e.preventDefault()}else if(e.keyCode===40){if(hi<hist.length-1){hi++;inp.value=hist[hi]||''}else{hi=hist.length;inp.value=''}e.preventDefault()}};
$('trun').onclick=run;$('tclr').onclick=function(){out.innerHTML='';inp.focus()};$('mc').onclick=close;inp.focus()}
md.onclick=function(e){if(e.target===md)close()};D.addEventListener('keydown',function(e){if(e.keyCode===27&&md.className==='modal on')close()});
var nw=D.querySelectorAll('[data-new]');for(var i=0;i<nw.length;i++)nw[i].onclick=function(){var a=this.getAttribute('data-new');ask({t:a==='mkdir'?'Folder baru':'File baru',l:'Nama',v:'',ok:'Buat',cb:function(v){if(v)post({action:a,name:v})}})};
if($('purgeBtn'))$('purgeBtn').onclick=function(){ask({t:'Purge cache',p:'Bersihkan SEMUA cache yang terdeteksi di server: OPcache, APC/APCu, WinCache, Redis, Memcached, realpath/stat. Data di Redis/Memcached akan di-flush. File tidak dihapus.',ok:'Purge',cb:function(){post({action:'purge'})}})};
if($('termBtn'))$('termBtn').onclick=termDlg;
if($('srvBtn'))$('srvBtn').onclick=function(){last=D.activeElement;md.innerHTML='<div class="dlg info"><h3 id="mt">Informasi server</h3><div class="body">'+$('srvdata').innerHTML+'</div><div class="acts"><button type="button" class="btn pri" id="mc">Tutup</button></div></div>';md.className='modal on';$('mc').onclick=close;$('mc').focus()};
var lf=$('lf'),tb=lf.querySelector('tbody');
function editDlg(o){last=D.activeElement;
var rawU=SELF+'?do=raw&f='+encodeURIComponent(o.f)+(B?'&b='+B:''),dlU=SELF+'?do=download&f='+encodeURIComponent(o.f)+(B?'&b='+B:''),body;
if(o.ed)body='<textarea id="ecode" class="ecode" spellcheck="false"'+(o.w?'':' readonly')+' aria-label="Isi file">Memuat…</textarea>';
else if(o.img)body='<div class="epreview"><img src="'+rawU+'" alt=""></div>';
else body='<div class="enote">Isi file ini tidak bisa diedit di sini (biner atau terlalu besar). <a href="'+dlU+'">Unduh file</a></div>';
md.innerHTML='<form class="dlg edit"><button type="button" class="ib xclose" id="mc" aria-label="Tutup">'+XICO+'</button><h3 id="mt">Edit</h3>'
+'<label class="f" for="ename">Nama file</label><input type="text" id="ename" value="'+esc(o.n)+'" autocomplete="off"'+(o.self?' readonly':'')+'>'
+(o.self?'<p class="mut" style="margin:-8px 0 12px;font-size:12px">Nama file manager ini tidak bisa diubah.</p>':'')
+body+'<div class="acts"><button type="button" class="btn" id="mcx">Batal</button><button class="btn pri" id="esave">Simpan</button></div></form>';
md.className='modal on';var f=md.firstChild,ta=$('ecode'),nm=$('ename');$('mc').onclick=close;$('mcx').onclick=close;
if(o.ed&&ta){var x=new XMLHttpRequest();x.open('GET',rawU);x.onload=function(){ta.value=x.status<400?x.responseText:'';if(x.status>=400)toast('Gagal memuat isi file',1)};x.onerror=function(){ta.value='';toast('Gagal memuat isi file',1)};x.send();
ta.onkeydown=function(e){if(e.keyCode===9){e.preventDefault();var s=ta.selectionStart;ta.value=ta.value.slice(0,s)+'\t'+ta.value.slice(ta.selectionEnd);ta.selectionStart=ta.selectionEnd=s+1}}}
f.onsubmit=function(e){e.preventDefault();var nn=nm.value.trim(),changed=(nn!==''&&nn!==o.n),saveC=(o.ed&&o.w);if(!changed&&!saveC){close();return}var d={action:'edit',f:o.f,name:nn};if(saveC)d.content=ta.value;post(d)};
((o.ed&&o.w&&ta)?ta:nm).focus()}
if(tb)tb.onclick=function(e){var b=e.target.closest?e.target.closest('[data-a]'):null;if(!b)return;var a=b.getAttribute('data-a'),n=b.getAttribute('data-n');
if(a==='chmod')chmodDlg(n,b.getAttribute('data-m'),b.getAttribute('data-d')==='1');
if(a==='edit'){if(e.ctrlKey||e.metaKey||e.shiftKey||e.button===1)return;e.preventDefault();editDlg({n:n,f:b.getAttribute('data-f'),ed:b.getAttribute('data-ed')==='1',img:b.getAttribute('data-img')==='1',w:b.getAttribute('data-w')==='1',self:b.getAttribute('data-self')==='1'})}
if(a==='delete')ask({t:'Hapus item',p:'<b>'+esc(n)+'</b> akan dihapus permanen, termasuk seluruh isinya jika berupa folder.',ok:'Hapus',dan:1,cb:function(){post({action:'delete','items[]':n})}});
if(a==='extract')ask({t:'Ekstrak arsip',p:esc(n),r:[['here','Ke folder ini','File dengan nama sama akan ditimpa'],['folder','Ke folder baru',b.getAttribute('data-b')]],ok:'Ekstrak',cb:function(m){post({action:'extract',name:n,mode:m})}})};
function sel(){var c=lf.querySelectorAll('input[name="items[]"]'),k=0;for(var i=0;i<c.length;i++){c[i].parentNode.parentNode.className=c[i].checked?'sel':'';k+=c[i].checked}$('sb').className='selbar'+(k?' on':'');$('sc').textContent=k+' dipilih';if($('all'))$('all').checked=k&&k===c.length;return k}
lf.onchange=function(e){if(e.target.id==='all'){var c=lf.querySelectorAll('input[name="items[]"]');for(var i=0;i<c.length;i++)if(c[i].closest('tr').style.display!=='none')c[i].checked=e.target.checked}sel()};
$('selNone').onclick=function(){var c=lf.querySelectorAll('input[type=checkbox]');for(var i=0;i<c.length;i++)c[i].checked=false;sel()};
$('bulkDel').onclick=function(){var k=sel();ask({t:'Hapus '+k+' item',p:'Item terpilih akan dihapus permanen, termasuk isi folder.',ok:'Hapus',dan:1,cb:function(){lf.submit()}})};
if($('q'))$('q').oninput=function(){var q=this.value.toLowerCase(),r=lf.querySelectorAll('tr[data-n]');for(var i=0;i<r.length;i++)r[i].style.display=r[i].getAttribute('data-n').indexOf(q)>-1?'':'none'};
function upload(files){if(!files||!files.length)return;var fd=new FormData(),sz=0;for(var i=0;i<files.length;i++){fd.append('files[]',files[i]);sz+=files[i].size}
if(MAX&&sz>MAX)return toast('Total ukuran melebihi batas server ('+Math.round(MAX/1048576)+' MB)',1);
fd.append('action','upload');fd.append('token',T);fd.append('ajax','1');var x=new XMLHttpRequest(),p=$('prog');x.open('POST',U);
x.upload.onprogress=function(e){if(e.lengthComputable)p.style.width=(e.loaded/e.total*100)+'%'};x.onload=function(){p.style.width='100%';location.reload()};x.onerror=function(){p.style.width=0;toast('Upload gagal, periksa koneksi',1)};x.send(fd);toast('Mengunggah '+files.length+' file')}
$('upBtn').onclick=function(){$('upIn').click()};$('upIn').onchange=function(){upload(this.files)};
var dz=$('drop'),dc=0;function isF(e){var t=e.dataTransfer&&e.dataTransfer.types;return t&&[].indexOf.call(t,'Files')>-1}
D.addEventListener('dragenter',function(e){if(isF(e)){dc++;dz.className='drop on'}});D.addEventListener('dragleave',function(e){if(isF(e)&&--dc<=0){dc=0;dz.className='drop'}});
D.addEventListener('dragover',function(e){if(isF(e))e.preventDefault()});D.addEventListener('drop',function(e){if(!isF(e))return;e.preventDefault();dc=0;dz.className='drop';upload(e.dataTransfer.files)});
setTimeout(function(){var o=D.querySelectorAll('.toast:not(.err)');for(var i=0;i<o.length;i++)o[i].remove()},5000);
})();
</script></body></html>
///////////////////////////////
