<?php
/**
 * Kurage 分析データ台帳 — 分析機器が書き出したファイルを読む部分（画面から切り離した純粋な関数だけ）
 *
 *   kb_parse(ファイル名, 中身) → array('kind' => gcms|sem|eds, 'format' => …, 'meta' => …, 'series' => …, 'peaks' => …, 'elements' => …)
 *
 * 読める形式
 *   GC-MS : ANDI/AIA の netCDF（.cdf。GCMSsolution・ほかの GC-MS ソフトの「AIA 書き出し」）
 *           GCMSsolution の ASCII 書き出し（.txt）
 *   SEM   : 日本電子（JEOL）の SEM が画像の横に保存する条件のテキスト（.txt）
 *   EDS   : EMSA/MAS 形式のスペクトル（.msa・.emsa。ISO 22029）
 *           定量結果の CSV（元素・mass%・atom%）
 *
 * 機器メーカーのソフトやライブラリは使わず、公開されている形式の決まりだけで読む。
 * MIT License / (c) 株式会社エクスブリッジ
 */
declare(strict_types=1);

/* ================= 文字コード ================= */
/** 日本語の Windows のソフトは Shift_JIS（CP932）で書くことが多い。UTF-16 の BOM も見る。 */
function kb_text(string $raw): string
{
    if (strncmp($raw, "\xFF\xFE", 2) === 0) return (string)mb_convert_encoding(substr($raw, 2), 'UTF-8', 'UTF-16LE');
    if (strncmp($raw, "\xFE\xFF", 2) === 0) return (string)mb_convert_encoding(substr($raw, 2), 'UTF-8', 'UTF-16BE');
    if (strncmp($raw, "\xEF\xBB\xBF", 3) === 0) $raw = substr($raw, 3);
    if (!mb_check_encoding($raw, 'UTF-8')) $raw = (string)mb_convert_encoding($raw, 'UTF-8', 'SJIS-win');
    return str_replace(array("\r\n", "\r"), "\n", $raw);
}
function kb_num($s): ?float
{
    $s = trim(str_replace(array(',', ' '), array('', ''), (string)$s));
    return is_numeric($s) ? (float)$s : null;
}

/* ================= 形式の見分け ================= */
function kb_detect(string $name, string $raw): string
{
    $ext = strtolower(pathinfo($name, PATHINFO_EXTENSION));
    if (strncmp($raw, "CDF\x01", 4) === 0 || strncmp($raw, "CDF\x02", 4) === 0) return 'andi';
    if (strncmp($raw, "\x89HDF", 4) === 0) return 'hdf5';
    $head = kb_text(substr($raw, 0, 8192));
    if (preg_match('/^#FORMAT\s*:\s*EMSA/mi', $head)) return 'emsa';
    if (preg_match('/^\$CM_FORMAT|^\$CM_MAG|^\$CM_INSTRUMENT/m', $head)) return 'jeol_sem';
    if (preg_match('/^\[(Peak Table|LC Chromatogram|GC Chromatogram|PDA Multi Chromatogram)\(/m', $head) || preg_match('/^Application Name[\t,](LCsolution|GCsolution|LabSolutions)/mi', $head)) return 'labsolutions';
    if (preg_match('/^\[(Header|File Information|MC Peak Table|MS Chromatogram|MS Spectrum|MS Quantitative Results)\]/m', $head)) return 'shimadzu_ascii';
    if (in_array($ext, array('csv', 'txt'), true) && kb_quant_header($head) !== null) return 'eds_quant';
    if ($ext === 'qgd') return 'qgd';
    return '';
}

function kb_parse(string $name, string $raw): array
{
    $f = kb_detect($name, $raw);
    switch ($f) {
        case 'andi': return kb_parse_andi($raw);
        case 'emsa': return kb_parse_emsa($raw);
        case 'jeol_sem': return kb_parse_jeol_sem($raw);
        case 'shimadzu_ascii': return kb_parse_shimadzu_ascii($raw);
        case 'labsolutions': return kb_parse_labsolutions($raw);
        case 'eds_quant': return kb_parse_eds_quant($raw);
        case 'qgd': throw new RuntimeException('GCMSsolution のデータファイル（.qgd）はそのままでは読めません。GCMSsolution の「ファイル変換」で AIA（netCDF）か ASCII に書き出してから入れてください。');
        case 'hdf5': throw new RuntimeException('HDF5（netCDF4）のファイルは読めません。AIA（netCDF の古い形式）で書き出してください。');
    }
    throw new RuntimeException('この形式は読めません（' . $name . '）。読める形式は、GC-MS の AIA（.cdf）と GCMSsolution の ASCII、日本電子 SEM の条件の .txt、EDS の EMSA（.msa）と定量結果の CSV です。');
}

/* ================= netCDF（古い形式 CDF-1 / CDF-2）================= */
/** 戻り値: array('dims' => [名前 => 長さ], 'gatts' => [名前 => 値], 'vars' => [名前 => [dims, atts, type, size, begin]], 'numrecs', 'recsize', 'raw') */
function kb_nc_open(string $raw): array
{
    $ver = ord($raw[3]); $p = 4; $len = strlen($raw);
    $u32 = function () use (&$p, $raw, $len): int { if ($p + 4 > $len) throw new RuntimeException('netCDF が途中で切れています'); $v = unpack('N', substr($raw, $p, 4))[1]; $p += 4; return $v; };
    $off = function () use (&$p, $raw, $ver, $u32): int { if ($ver === 2) { $a = unpack('N2', substr($raw, $p, 8)); $p += 8; return ($a[1] << 32) | $a[2]; } return $u32(); };
    $name = function () use (&$p, $raw, $u32): string { $n = $u32(); $s = substr($raw, $p, $n); $p += ($n + 3) & ~3; return $s; };
    $size = array(1 => 1, 2 => 1, 3 => 2, 4 => 4, 5 => 4, 6 => 8);
    $vals = function (int $type, int $n) use (&$p, $raw, $size) {
        $b = substr($raw, $p, $n * $size[$type]); $p += ($n * $size[$type] + 3) & ~3;
        return kb_nc_decode($b, $type, $n);
    };
    $atts = function () use ($u32, $name, $vals): array {
        $tag = $u32(); $n = $u32(); $out = array();
        if ($tag === 0 && $n === 0) return $out;
        for ($i = 0; $i < $n; $i++) { $k = $name(); $t = $u32(); $c = $u32(); $out[$k] = $vals($t, $c); }
        return $out;
    };
    $numrecs = $u32();
    $dims = array(); $dimnames = array();
    $tag = $u32(); $n = $u32();
    for ($i = 0; $i < $n; $i++) { $k = $name(); $dims[$k] = $u32(); $dimnames[] = $k; }
    $gatts = $atts();
    $vars = array();
    $tag = $u32(); $n = $u32();
    for ($i = 0; $i < $n; $i++) {
        $k = $name(); $nd = $u32(); $ids = array();
        for ($j = 0; $j < $nd; $j++) $ids[] = $dimnames[$u32()];
        $va = $atts(); $t = $u32(); $vs = $u32(); $b = $off();
        $vars[$k] = array('dims' => $ids, 'atts' => $va, 'type' => $t, 'size' => $vs, 'begin' => $b);
    }
    $recsize = 0; $recdim = null;
    foreach ($dims as $k => $v) if ($v === 0) $recdim = $k;
    foreach ($vars as $v) if ($v['dims'] && $v['dims'][0] === $recdim) $recsize += $v['size'];
    return array('dims' => $dims, 'gatts' => $gatts, 'vars' => $vars, 'numrecs' => $numrecs, 'recdim' => $recdim, 'recsize' => $recsize, 'raw' => $raw);
}
function kb_nc_decode(string $b, int $type, int $n)
{
    switch ($type) {
        case 2: return rtrim($b, "\0");                                                    // char
        case 1: return array_values(unpack('c*', $b) ?: array());                          // byte
        case 3: return array_map(fn($v) => $v >= 0x8000 ? $v - 0x10000 : $v, array_values(unpack('n*', $b) ?: array()));
        case 4: return array_map(fn($v) => $v >= 0x80000000 ? $v - 0x100000000 : $v, array_values(unpack('N*', $b) ?: array()));
        case 5: return array_values(unpack('G*', $b) ?: array());                          // float（ビッグエンディアン）
        case 6: return array_values(unpack('E*', $b) ?: array());                          // double（ビッグエンディアン）
    }
    return array();
}
/** 変数の値をすべて読む（レコード変数にも対応）。 */
function kb_nc_var(array $nc, string $k)
{
    if (!isset($nc['vars'][$k])) return null;
    $v = $nc['vars'][$k]; $sz = array(1 => 1, 2 => 1, 3 => 2, 4 => 4, 5 => 4, 6 => 8)[$v['type']];
    $isrec = $v['dims'] && $v['dims'][0] === $nc['recdim'];
    if (!$isrec) {
        $count = 1; foreach ($v['dims'] as $d) $count *= $nc['dims'][$d];
        return kb_nc_decode(substr($nc['raw'], $v['begin'], $count * $sz), $v['type'], $count);
    }
    $per = 1; foreach (array_slice($v['dims'], 1) as $d) $per *= $nc['dims'][$d];
    $out = $v['type'] === 2 ? '' : array();
    $stride = count(array_filter($nc['vars'], fn($x) => $x['dims'] && $x['dims'][0] === $nc['recdim'])) === 1 ? $per * $sz : $nc['recsize'];
    for ($r = 0; $r < $nc['numrecs']; $r++) {
        $part = kb_nc_decode(substr($nc['raw'], $v['begin'] + $r * $stride, $per * $sz), $v['type'], $per);
        if (is_string($part)) $out .= $part; else array_push($out, ...$part);
    }
    return $out;
}
function kb_nc_att_str($v): string { return is_string($v) ? trim($v) : (is_array($v) ? implode(' ', $v) : ''); }

/* ================= GC-MS: ANDI/AIA（ASTM E1947）================= */
function kb_parse_andi(string $raw): array
{
    $nc = kb_nc_open($raw);
    $time = kb_nc_var($nc, 'scan_acquisition_time');
    $tic = kb_nc_var($nc, 'total_intensity');
    $idx = kb_nc_var($nc, 'scan_index');
    $cnt = kb_nc_var($nc, 'point_count');
    if ((!is_array($time) || !$time) && isset($nc['vars']['ordinate_values'])) return kb_parse_andi_chrom($nc);
    if (!is_array($time) || !$time) throw new RuntimeException('AIA（netCDF）の中に、GC-MS のスキャンもクロマトグラムもありません。');
    $mz = kb_nc_var($nc, 'mass_values'); $it = kb_nc_var($nc, 'intensity_values');
    if (!is_array($tic) || count($tic) !== count($time)) {   // TIC が無いときは各スキャンの強度を足す
        $tic = array();
        foreach ($time as $i => $_) { $s = 0.0; for ($j = 0; $j < ($cnt[$i] ?? 0); $j++) $s += $it[$idx[$i] + $j] ?? 0; $tic[] = $s; }
    }
    $g = $nc['gatts'];
    $meta = array_filter(array(
        '試料名' => kb_nc_att_str($g['experiment_title'] ?? ''),
        '測定日時' => kb_andi_date(kb_nc_att_str($g['experiment_date_time_stamp'] ?? $g['injection_date_time_stamp'] ?? '')),
        '装置' => trim(kb_nc_att_str($g['instrument_mfr'] ?? '') . ' ' . kb_nc_att_str($g['instrument_model'] ?? '')),
        'オペレーター' => kb_nc_att_str($g['operator_name'] ?? ''),
        '元のファイル' => kb_nc_att_str($g['source_file_reference'] ?? ''),
        'ソフト' => kb_nc_att_str($g['dataset_origin'] ?? ''),
        '試料の説明' => kb_nc_att_str($g['sample_name'] ?? $g['sample_id'] ?? ''),
        'スキャン数' => (string)count($time),
        '保持時間の範囲' => sprintf('%.2f〜%.2f 分', $time[0] / 60, end($time) / 60),
    ), fn($v) => $v !== '');
    $rt = array_map(fn($t) => round($t / 60, 4), $time);
    $peaks = kb_pick_peaks($rt, $tic);
    // 各ピークの頂点のスキャンのマススペクトル（強い順に上位）
    if (is_array($mz) && is_array($it)) {
        foreach ($peaks as &$pk) {
            $i = $pk['scan']; $sp = array();
            for ($j = 0; $j < ($cnt[$i] ?? 0); $j++) { $m = $mz[$idx[$i] + $j] ?? null; if ($m === null) continue; $sp[] = array(round((float)$m, 1), (float)($it[$idx[$i] + $j] ?? 0)); }
            usort($sp, fn($a, $b) => $b[1] <=> $a[1]);
            $mx = $sp[0][1] ?? 1;
            $pk['spectrum'] = array_map(fn($x) => array($x[0], round($x[1] / ($mx ?: 1) * 999)), array_slice($sp, 0, 60));
            $pk['base_peak'] = $sp[0][0] ?? null;
        }
        unset($pk);
    }
    return array('kind' => 'gcms', 'format' => 'AIA（netCDF）', 'meta' => $meta,
        'series' => array('x' => $rt, 'y' => array_map('floatval', $tic), 'xlabel' => '保持時間（分）', 'ylabel' => 'TIC'),
        'peaks' => $peaks, 'acquired_at' => $meta['測定日時'] ?? '', 'title' => $meta['試料名'] ?? '');
}
/** AIA のクロマトグラフ（ASTM E1948。GC・HPLC の検出器の信号と、積分したピークの表）。 */
function kb_parse_andi_chrom(array $nc): array
{
    $y = kb_nc_var($nc, 'ordinate_values'); $g = $nc['gatts'];
    $dt = (float)(kb_nc_var($nc, 'actual_sampling_interval')[0] ?? 1); $t0 = (float)(kb_nc_var($nc, 'actual_delay_time')[0] ?? 0);
    $x = array(); foreach ($y as $i => $_) $x[] = round(($t0 + $i * $dt) / 60, 5);
    $peaks = array(); $rt = kb_nc_var($nc, 'peak_retention_time');
    if (is_array($rt) && $rt) {
        $nm = kb_nc_var($nc, 'peak_name'); $ar = kb_nc_var($nc, 'peak_area') ?: array(); $ht = kb_nc_var($nc, 'peak_height') ?: array(); $am = kb_nc_var($nc, 'peak_amount') ?: array();
        $len = isset($nc['vars']['peak_name']) ? $nc['dims'][end($nc['vars']['peak_name']['dims'])] : 0;
        foreach ($rt as $i => $r) {
            $name = is_string($nm) && $len ? trim(substr($nm, $i * $len, $len), "\0 ") : '';
            $peaks[] = array('no' => $i + 1, 'rt' => round($r / 60, 3), 'area' => isset($ar[$i]) ? round((float)$ar[$i], 3) : null, 'height' => isset($ht[$i]) && $ht[$i] >= 0 ? round((float)$ht[$i], 4) : null, 'name' => $name !== '' ? $name : null, 'conc' => isset($am[$i]) && $am[$i] != 0 ? round((float)$am[$i], 4) : null);
        }
        $sum = array_sum(array_map(fn($p) => (float)$p['area'], $peaks)) ?: 1;
        foreach ($peaks as &$p) $p['area_pct'] = $p['area'] !== null ? round($p['area'] / $sum * 100, 2) : null;
        unset($p);
    } else $peaks = kb_pick_peaks($x, $y);
    $meta = array_filter(array(
        '試料名' => kb_nc_att_str($g['experiment_title'] ?? ''), '試料の説明' => kb_nc_att_str($g['sample_id_comments'] ?? $g['sample_name'] ?? ''),
        '測定日時' => kb_andi_date(kb_nc_att_str($g['injection_date_time_stamp'] ?? $g['dataset_date_time_stamp'] ?? '')), 'オペレーター' => kb_nc_att_str($g['operator_name'] ?? ''),
        '装置・ソフト' => kb_nc_att_str($g['dataset_owner'] ?? $g['dataset_origin'] ?? ''), '検出器' => kb_nc_att_str($g['detector_name'] ?? ''), '元のファイル' => kb_nc_att_str($g['source_file_reference'] ?? ''),
        'データ点' => (string)count($y), 'ピーク数' => (string)count($peaks),
    ), fn($v) => $v !== '');
    return array('kind' => 'chrom', 'format' => 'AIA（netCDF・クロマト）', 'meta' => $meta,
        'series' => array('x' => $x, 'y' => array_map('floatval', $y), 'xlabel' => '保持時間（分）', 'ylabel' => kb_nc_att_str($g['detector_unit'] ?? '') ?: '強度'),
        'peaks' => $peaks, 'acquired_at' => $meta['測定日時'] ?? '', 'title' => $meta['試料名'] ?? '');
}
/** ANDI の日時「YYYYMMDDhhmmss±ZZZZ」を「YYYY-MM-DD hh:mm」に。 */
function kb_andi_date(string $s): string
{
    return preg_match('/^(\d{4})(\d{2})(\d{2})(\d{2})(\d{2})/', $s, $m) ? "$m[1]-$m[2]-$m[3] $m[4]:$m[5]" : $s;
}

/**
 * TIC からピークを拾う（ベースラインより十分に高い山）。GCMSsolution の積分の代わりではなく、
 * AIA に積分結果が入っていないときに目安の一覧を作るためのもの。
 * 戻り値: [['rt', 'rt_from', 'rt_to', 'height', 'area', 'area_pct', 'scan'], …]
 */
function kb_pick_peaks(array $x, array $y, int $max = 60): array
{
    $n = count($y); if ($n < 10) return array();
    $w = 2; $s = array();
    for ($i = 0; $i < $n; $i++) { $a = 0.0; $c = 0; for ($j = max(0, $i - $w); $j <= min($n - 1, $i + $w); $j++) { $a += $y[$j]; $c++; } $s[] = $a / $c; }
    // ベースライン: 前後 W 点の最小値（ゆっくり動く底）
    $W = max(15, (int)($n / 60)); $base = array();
    for ($i = 0; $i < $n; $i++) { $m = INF; for ($j = max(0, $i - $W); $j <= min($n - 1, $i + $W); $j++) $m = min($m, $s[$j]); $base[] = $m; }
    $d = array(); for ($i = 1; $i < $n; $i++) $d[] = abs($s[$i] - $s[$i - 1]);
    sort($d); $noise = max(1e-9, $d[(int)(count($d) / 2)] * 1.4826);
    $top = max($s) - min($base); $thr = max($noise * 8, $top * 0.005);
    $peaks = array();
    for ($i = 1; $i < $n - 1; $i++) {
        if (!($s[$i] >= $s[$i - 1] && $s[$i] > $s[$i + 1])) continue;
        if ($s[$i] - $base[$i] < $thr) continue;
        $l = $i; while ($l > 0 && $s[$l - 1] < $s[$l] && $s[$l - 1] - $base[$l - 1] > $thr * 0.2) $l--;
        $r = $i; while ($r < $n - 1 && $s[$r + 1] < $s[$r] && $s[$r + 1] - $base[$r + 1] > $thr * 0.2) $r++;
        $area = 0.0; for ($k = $l; $k < $r; $k++) $area += (($y[$k] - $base[$k]) + ($y[$k + 1] - $base[$k + 1])) / 2 * ($x[$k + 1] - $x[$k]) * 60;
        $apex = $i; for ($k = $l; $k <= $r; $k++) if ($y[$k] > $y[$apex]) $apex = $k;
        $peaks[] = array('rt' => round($x[$apex], 3), 'rt_from' => round($x[$l], 3), 'rt_to' => round($x[$r], 3), 'height' => round($y[$apex] - $base[$apex]), 'area' => round(max(0, $area)), 'scan' => $apex);
    }
    usort($peaks, fn($a, $b) => $b['area'] <=> $a['area']);
    $peaks = array_slice($peaks, 0, $max);
    usort($peaks, fn($a, $b) => $a['rt'] <=> $b['rt']);
    $sum = array_sum(array_column($peaks, 'area')) ?: 1;
    foreach ($peaks as &$p) $p['area_pct'] = round($p['area'] / $sum * 100, 2);
    unset($p);
    return $peaks;
}

/* ================= EDS: EMSA/MAS（ISO 22029）================= */
function kb_parse_emsa(string $raw): array
{
    $t = kb_text($raw); $kw = array(); $x = array(); $y = array(); $in = false;
    foreach (explode("\n", $t) as $line) {
        if (preg_match('/^#\s*([A-Za-z0-9_\-]+)\s*(?:\(([^)]*)\))?\s*:\s*(.*)$/', $line, $m)) {
            $k = strtoupper($m[1]);
            if ($k === 'SPECTRUM') { $in = true; continue; }
            if ($k === 'ENDOFDATA') break;
            if (!isset($kw[$k])) $kw[$k] = trim($m[3]);
            continue;
        }
        if (!$in || trim($line) === '') continue;
        $vals = array_values(array_filter(preg_split('/[\s,;]+/', trim($line)), fn($v) => $v !== ''));
        if (strtoupper($kw['DATATYPE'] ?? 'Y') === 'XY') { for ($i = 0; $i + 1 < count($vals); $i += 2) { $x[] = (float)$vals[$i]; $y[] = (float)$vals[$i + 1]; } }
        else foreach ($vals as $v) $y[] = (float)$v;
    }
    if (!$y) throw new RuntimeException('EMSA のファイルにスペクトルのデータがありません。');
    $unit = strtolower($kw['XUNITS'] ?? 'keV');
    if (!$x) { $per = (float)($kw['XPERCHAN'] ?? 0.01); $off = (float)($kw['OFFSET'] ?? 0); foreach ($y as $i => $_) $x[] = $off + $i * $per; }
    if ($unit === 'ev') $x = array_map(fn($v) => $v / 1000, $x);
    $meta = array_filter(array(
        '題名' => $kw['TITLE'] ?? '', '測定日' => trim(($kw['DATE'] ?? '') . ' ' . ($kw['TIME'] ?? '')), '所有者' => $kw['OWNER'] ?? '',
        '加速電圧' => isset($kw['BEAMKV']) ? $kw['BEAMKV'] . ' kV' : '', 'ライブタイム' => isset($kw['LIVETIME']) ? $kw['LIVETIME'] . ' 秒' : '',
        'プローブ電流' => isset($kw['PROBECUR']) ? $kw['PROBECUR'] . ' nA' : '', '倍率' => $kw['MAGCAM'] ?? '',
        '検出器' => $kw['EDSDET'] ?? '', 'チャンネル数' => (string)count($y), '1チャンネルの幅' => isset($kw['XPERCHAN']) ? $kw['XPERCHAN'] . ' ' . ($kw['XUNITS'] ?? '') : '',
        '元の書式' => trim(($kw['FORMAT'] ?? '') . ' ' . ($kw['VERSION'] ?? '')),
    ), fn($v) => $v !== '');
    $cand = kb_eds_candidates($x, $y);
    return array('kind' => 'eds', 'format' => 'EMSA/MAS', 'meta' => $meta,
        'series' => array('x' => array_map(fn($v) => round($v, 4), $x), 'y' => $y, 'xlabel' => 'エネルギー（keV）', 'ylabel' => 'カウント'),
        'peaks' => $cand, 'acquired_at' => kb_emsa_date($kw['DATE'] ?? '', $kw['TIME'] ?? ''), 'title' => $kw['TITLE'] ?? '');
}
function kb_emsa_date(string $d, string $t): string
{
    $mon = array('JAN' => 1, 'FEB' => 2, 'MAR' => 3, 'APR' => 4, 'MAY' => 5, 'JUN' => 6, 'JUL' => 7, 'AUG' => 8, 'SEP' => 9, 'OCT' => 10, 'NOV' => 11, 'DEC' => 12);
    if (preg_match('/^(\d{1,2})-([A-Za-z]{3})-(\d{4})/', trim($d), $m) && isset($mon[strtoupper($m[2])])) return sprintf('%04d-%02d-%02d %s', $m[3], $mon[strtoupper($m[2])], $m[1], substr(trim($t), 0, 5));
    return trim($d . ' ' . $t);
}

/** 特性X線のおもな線のエネルギー（keV）。ピークの候補の目印（重なる線は並べて出す。断定はしない）。 */
function kb_xray_lines(): array
{
    return array(
        array('C', 'Kα', 0.277), array('N', 'Kα', 0.392), array('O', 'Kα', 0.525), array('F', 'Kα', 0.677), array('Na', 'Kα', 1.041),
        array('Mg', 'Kα', 1.254), array('Al', 'Kα', 1.487), array('Si', 'Kα', 1.740), array('P', 'Kα', 2.013), array('S', 'Kα', 2.307),
        array('Cl', 'Kα', 2.622), array('K', 'Kα', 3.313), array('Ca', 'Kα', 3.691), array('Ti', 'Kα', 4.511), array('V', 'Kα', 4.952),
        array('Cr', 'Kα', 5.415), array('Mn', 'Kα', 5.899), array('Fe', 'Kα', 6.404), array('Co', 'Kα', 6.930), array('Ni', 'Kα', 7.478),
        array('Cu', 'Kα', 8.048), array('Zn', 'Kα', 8.639), array('Ca', 'Kβ', 4.013), array('Fe', 'Kβ', 7.058), array('Cu', 'Lα', 0.930),
        array('Zn', 'Lα', 1.012), array('Ga', 'Lα', 1.098), array('Br', 'Lα', 1.480), array('Sr', 'Lα', 1.806), array('Zr', 'Lα', 2.042),
        array('Mo', 'Lα', 2.293), array('Ag', 'Lα', 2.984), array('Cd', 'Lα', 3.133), array('In', 'Lα', 3.287), array('Sn', 'Lα', 3.444),
        array('Sb', 'Lα', 3.605), array('Ba', 'Lα', 4.466), array('W', 'Mα', 1.775), array('Pt', 'Mα', 2.051), array('Au', 'Mα', 2.123),
        array('Pb', 'Mα', 2.346), array('Bi', 'Mα', 2.423), array('Ti', 'Lα', 0.452), array('Cr', 'Lα', 0.573), array('Fe', 'Lα', 0.705),
        array('Ni', 'Lα', 0.851),
    );
}
/** スペクトルの山を拾い、近い線（±0.06 keV）を候補として付ける。 */
function kb_eds_candidates(array $x, array $y): array
{
    $n = count($y); if ($n < 20) return array();
    $s = array(); for ($i = 0; $i < $n; $i++) { $a = 0; $c = 0; for ($j = max(0, $i - 2); $j <= min($n - 1, $i + 2); $j++) { $a += $y[$j]; $c++; } $s[] = $a / $c; }
    $W = max(10, (int)($n / 40)); $out = array();
    $mx = 0; foreach ($s as $i => $v) if ($x[$i] > 0.2) $mx = max($mx, $v);
    for ($i = 2; $i < $n - 2; $i++) {
        if ($x[$i] < 0.2) continue;
        if (!($s[$i] >= $s[$i - 1] && $s[$i] > $s[$i + 1])) continue;
        $b = INF; for ($j = max(0, $i - $W); $j <= min($n - 1, $i + $W); $j++) $b = min($b, $s[$j]);
        $h = $s[$i] - $b;
        if ($h < max(3 * sqrt(max(1, $b)), $mx * 0.01)) continue;
        $c = array(); foreach (kb_xray_lines() as $l) if (abs($l[2] - $x[$i]) <= 0.06) $c[] = $l[0] . ' ' . $l[1];
        $out[] = array('energy' => round($x[$i], 3), 'height' => round($h), 'candidates' => $c);
    }
    usort($out, fn($a, $b) => $b['height'] <=> $a['height']);
    $out = array_slice($out, 0, 20);
    usort($out, fn($a, $b) => $a['energy'] <=> $b['energy']);
    return $out;
}

/* ================= EDS: 定量結果の CSV ================= */
/** 見出しの行から、元素・mass%・atom% の列を見つける。見つからなければ null。 */
function kb_quant_header(string $text): ?array
{
    foreach (array_slice(explode("\n", kb_text($text)), 0, 40) as $no => $line) {
        $cells = kb_csv_cells($line);
        $el = $ma = $at = null;
        foreach ($cells as $i => $c) {
            $c = mb_strtolower(trim($c));
            if ($el === null && preg_match('/^(element|元素|elt\.?|el)$/u', $c)) $el = $i;
            elseif ($ma === null && preg_match('/(mass|wt|weight|質量)\s*[%％]|mass\s*\(?%|wt\.?\s*%|質量/u', $c)) $ma = $i;
            elseif ($at === null && preg_match('/(atom|at|原子)\s*\.?\s*[%％]|atom\s*\(?%|原子/u', $c)) $at = $i;
        }
        if ($el !== null && ($ma !== null || $at !== null)) return array('line' => $no, 'el' => $el, 'mass' => $ma, 'atom' => $at);
    }
    return null;
}
function kb_csv_cells(string $line): array
{
    $sep = substr_count($line, "\t") > substr_count($line, ',') ? "\t" : ',';
    return array_map('trim', str_getcsv($line, $sep));
}
function kb_parse_eds_quant(string $raw): array
{
    $t = kb_text($raw); $h = kb_quant_header($t);
    if (!$h) throw new RuntimeException('定量結果の CSV に「元素」と「mass%」か「atom%」の列が見つかりません。');
    $els = array(); $lines = explode("\n", $t);
    foreach (array_slice($lines, $h['line'] + 1) as $line) {
        $c = kb_csv_cells($line); $e = trim($c[$h['el']] ?? '');
        if (!preg_match('/^([A-Z][a-z]?)(?:\s*[KLM][αβa-z]*)?\b/u', $e, $m)) { if (trim($line) === '' && $els) break; continue; }
        $els[] = array('element' => $m[1], 'line' => trim(substr($e, strlen($m[1]))),
            'mass_pct' => $h['mass'] !== null ? kb_num($c[$h['mass']] ?? '') : null, 'atom_pct' => $h['atom'] !== null ? kb_num($c[$h['atom']] ?? '') : null);
    }
    if (!$els) throw new RuntimeException('定量結果の CSV に元素の行がありません。');
    $meta = array('元素の数' => (string)count($els));
    foreach (array_slice($lines, 0, $h['line']) as $line) { $c = kb_csv_cells($line); if (count($c) >= 2 && $c[0] !== '' && $c[1] !== '') $meta[mb_substr($c[0], 0, 30)] = mb_substr($c[1], 0, 120); }
    return array('kind' => 'eds', 'format' => '定量結果（CSV）', 'meta' => $meta, 'series' => null, 'peaks' => array(), 'elements' => $els, 'acquired_at' => '', 'title' => '');
}

/* ================= SEM: 日本電子の条件のテキスト ================= */
function kb_parse_jeol_sem(string $raw): array
{
    // 日本電子の SEM は µ を Windows-1252 の 1バイト（0xB5）で書くことがある。Shift_JIS として読む前に µ に直す
    if (!mb_check_encoding($raw, 'UTF-8')) $raw = preg_replace('/\xB5(?=m|\s|$)/m', 'u', $raw);
    $t = kb_text($raw); $kv = array();
    foreach (explode("\n", $t) as $line) if (preg_match('/^\$+([A-Z0-9_]+)\s+(.*)$/', trim($line), $m)) $kv[$m[1]] = trim($m[2]);
    $get = fn(string $k) => $kv[$k] ?? '';
    $meta = array_filter(array(
        '装置' => $get('CM_INSTRUMENT'), '画像' => $get('CM_IMAGE_NAME'), '信号' => $get('CM_SIGNAL'),
        '倍率' => $get('CM_MAG') !== '' ? '×' . $get('CM_MAG') : '',
        '加速電圧' => $get('CM_ACCEL_VOLT') !== '' ? $get('CM_ACCEL_VOLT') . ' kV' : '',
        '作動距離（WD）' => $get('SM_WD') !== '' ? $get('SM_WD') . ' mm' : ($get('CM_WD') !== '' ? $get('CM_WD') . ' mm' : ''),
        '撮影日' => trim($get('CM_DATE') . ' ' . $get('CM_TIME')), 'オペレーター' => $get('CM_OPERATOR'),
        '画素数' => $get('CM_FULL_SIZE'), 'スケールバー' => $get('SM_MICRON_MARKER') !== '' ? $get('SM_MICRON_MARKER') : '',
        '試料' => $get('CM_LABEL'), '真空' => $get('SM_VACUUM_MODE') ?: $get('CM_VACUUM'), 'スポット' => $get('SM_SPOT_SIZE'),
    ), fn($v) => $v !== '');
    // 1画素あたりの長さ（スケールバーの長さ ÷ スケールバーの画素数）
    if (preg_match('/([\d.]+)\s*(nm|um|µm|μm|mm)/i', $get('SM_MICRON_MARKER'), $m) && (float)$get('SM_MICRON_BAR') > 0) {
        $um = (float)$m[1] * (array('nm' => 0.001, 'mm' => 1000)[strtolower($m[2])] ?? 1);
        $meta['1画素の長さ'] = rtrim(rtrim(sprintf('%.4f', $um / (float)$get('SM_MICRON_BAR')), '0'), '.') . ' µm';
    }
    return array('kind' => 'sem', 'format' => '日本電子 SEM の条件（.txt）', 'meta' => $meta, 'raw_keys' => $kv, 'series' => null, 'peaks' => array(),
        'image_name' => $get('CM_IMAGE_NAME'), 'acquired_at' => kb_sem_date($get('CM_DATE'), $get('CM_TIME')), 'title' => $get('CM_LABEL') ?: $get('CM_IMAGE_NAME'));
}
function kb_sem_date(string $d, string $t): string
{
    if (preg_match('#^(\d{4})/(\d{1,2})/(\d{1,2})#', $d, $m)) return sprintf('%04d-%02d-%02d %s', $m[1], $m[2], $m[3], substr($t, 0, 5));
    if (preg_match('#^(\d{1,2})/(\d{1,2})/(\d{4})#', $d, $m)) return sprintf('%04d-%02d-%02d %s', $m[3], $m[1], $m[2], substr($t, 0, 5));
    return trim($d . ' ' . $t);
}

/* ================= GC-MS: GCMSsolution の ASCII 書き出し ================= */
/**
 * GCMSsolution（GCMS Postrun Analysis）の「ASCII 変換」の書き出し。[見出し] ごとの区切りで、区切り文字はタブかカンマ。
 * 読む見出し: [Header] [Sample Information] [MC Peak Table] [MS Similarity Search Results …] [Spectrum Process Table]
 *            [MS Chromatogram]（TIC）[MS Spectrum] [MS Quantitative Results]
 * カンマ区切りのときは化合物名にもカンマが入る（引用符なし）ので、名前は前後の列の数から切り出す。
 */
function kb_parse_shimadzu_ascii(string $raw): array
{
    $t = kb_text($raw);
    // バッチで書き出すと、1つのファイルに何本ものデータが [Header] から順に続く。1本ずつに分ける
    $parts = preg_split('/^(?=\[Header\]\s*$)/m', $t, -1, PREG_SPLIT_NO_EMPTY);
    $parts = array_values(array_filter($parts, fn($x) => strpos($x, '[') !== false && trim($x) !== ''));
    if (count($parts) > 1) {
        $list = array(); foreach ($parts as $x) { try { $list[] = kb_parse_shimadzu_one($x); } catch (RuntimeException $e) {} }
        if (!$list) throw new RuntimeException('GCMSsolution の ASCII に、読めるデータがありません。');
        return array('multi' => $list);
    }
    return kb_parse_shimadzu_one($t);
}
/** 表の1行を見出しに合わせる。カンマ区切りで名前（Name）にカンマが入ってはみ出した分は、名前に戻す。 */
function kb_row(array $c, array $hdr): array
{
    $nh = count($hdr); $ni = array_search('Name', $hdr, true);
    if ($ni !== false && count($c) > $nh) $c = array_merge(array_slice($c, 0, $ni), array(implode(',', array_slice($c, $ni, count($c) - $nh + 1))), array_slice($c, $ni + count($c) - $nh + 1));
    $r = array(); foreach ($hdr as $k => $h) $r[$h] = trim($c[$k] ?? ''); return $r;
}
function kb_parse_shimadzu_one(string $t): array
{
    $secs = array(); $cur = null;
    foreach (explode("\n", $t) as $line) {
        if (preg_match('/^\[(.+)\]\s*$/', $line, $m)) { $secs[] = array($m[1], array()); $cur = count($secs) - 1; continue; }
        if ($cur !== null) $secs[$cur][1][] = $line;
    }
    $tab = (bool)preg_match('/^[^\n]*\t/m', substr($t, 0, 2000));
    $split = fn(string $l) => $tab ? explode("\t", $l) : explode(',', $l);
    $kv = function (array $lines) use ($split): array { $o = array(); foreach ($lines as $l) { $c = $split($l); if (count($c) >= 2 && trim($c[0]) !== '') $o[trim($c[0])] = trim(implode(",", array_slice($c, 1))); } return $o; };
    $info = array(); $peaks = array(); $quant = array(); $hits = array(); $sp_top = array(); $tic = null; $spectra = array();
    foreach ($secs as [$name, $lines]) {
        if (in_array($name, array('Header', 'File Information', 'Sample Information', 'Original Files'), true)) { $info += $kv($lines); continue; }
        if ($name === 'MC Peak Table') {
            if ($peaks) continue;   // 最初の表（ふつうは TIC）だけ
            $hdr = null;
            foreach ($lines as $l) {
                $c = $split($l);
                if ($hdr === null) { if (trim($c[0]) === 'Peak#') $hdr = array_map('trim', $c); continue; }
                if (trim($l) === '' || !is_numeric(trim($c[0]))) continue;
                $r = kb_row($c, $hdr);
                $peaks[] = array('no' => (int)$r['Peak#'], 'rt' => kb_num($r['Ret.Time'] ?? ''), 'rt_from' => kb_num($r['Proc.From'] ?? ''), 'rt_to' => kb_num($r['Proc.To'] ?? ''),
                    'area' => kb_num($r['Area'] ?? ''), 'height' => kb_num($r['Height'] ?? ''), 'name' => ($r['Name'] ?? '') !== '' ? $r['Name'] : null, 'mass' => $r['Mass'] ?? '');
            }
            continue;
        }
        if ($name === 'Spectrum Process Table') {
            foreach ($lines as $l) { $c = $split($l); if (is_numeric(trim($c[0])) && isset($c[1])) $sp_top[(int)$c[0]] = (float)$c[1]; }
            continue;
        }
        if (strpos($name, 'MS Similarity Search Results') === 0) {
            $hdr = null;
            foreach ($lines as $l) {
                $c = $split($l);
                if ($hdr === null) { if (in_array(trim($c[0]), array('Spectrum#', 'ID#'), true)) $hdr = array_map('trim', $c); continue; }
                if (!is_numeric(trim($c[0]))) continue;
                $r = kb_row($c, $hdr);
                if (($r['Hit #'] ?? '1') !== '1') continue;
                $nm = trim(explode('$$', $r['Name'] ?? '')[0]);
                $hits[(int)$c[0]] = array('si' => kb_num($r['SI'] ?? ''), 'cas' => preg_replace('/\s*-\s*/', '-', $r['CAS #'] ?? ''), 'name' => $nm, 'formula' => $r['Mol.Form'] ?? '', 'mw' => $r['Mol.Weight'] ?? '', 'kind' => $hdr[0]);
            }
            continue;
        }
        if ($name === 'MS Chromatogram') {
            if ($tic !== null) continue;
            $label = ''; $x = array(); $y = array(); $go = false;
            foreach ($lines as $l) {
                $c = $split($l);
                if (!$go) { if (trim($c[0]) === 'm/z') $label = trim($c[1] ?? ''); if (trim($c[0]) === 'Ret.Time') $go = true; continue; }
                if (!is_numeric(trim($c[0]))) continue;
                $x[] = (float)$c[0]; $y[] = (float)($c[1] ?? 0);
            }
            if ($x && (stripos($label, 'TIC') !== false || $tic === null)) $tic = array('x' => $x, 'y' => $y, 'label' => $label);
            continue;
        }
        if ($name === 'MS Spectrum') {
            $top = null; $sp = array(); $go = false;
            foreach ($lines as $l) {
                $c = $split($l);
                if (!$go) { if (preg_match('/^Raw Spectrum\s*[\t,]\s*([\d.]+)\s*->\s*([\d.]+)/', $l, $m)) $top = ((float)$m[1] + (float)$m[2]) / 2; if (trim($c[0]) === 'm/z') $go = true; continue; }
                if (is_numeric(trim($c[0]))) $sp[] = array((float)$c[0], (float)($c[1] ?? 0));
            }
            if ($top !== null && $sp) $spectra[] = array($top, $sp);
            continue;
        }
        if ($name === 'MS Quantitative Results') {
            $hdr = null;
            foreach ($lines as $l) {
                $c = $split($l);
                if ($hdr === null) { if (trim($c[0]) === 'ID#') $hdr = array_map('trim', $c); continue; }
                if (!is_numeric(trim($c[0]))) continue;
                $r = kb_row($c, $hdr);
                $nf = stripos($r['Ret.Time'] ?? '', 'Not') !== false;
                $quant[] = array('no' => (int)$r['ID#'], 'name' => $r['Name'] ?? '', 'type' => $r['Type'] ?? '', 'rt' => $nf ? null : kb_num($r['Ret.Time'] ?? ''),
                    'rt_from' => kb_num($r['Start Time'] ?? ''), 'rt_to' => kb_num($r['End Time'] ?? ''), 'area' => kb_num($r['Area'] ?? ''), 'height' => kb_num($r['Height'] ?? ''),
                    'conc' => $nf ? null : kb_num($r['Conc.'] ?? ''), 'unit' => $r['Unit'] ?? '', 'si' => kb_num($r['SI'] ?? ''), 'mass' => $r['Mass'] ?? '', 'note' => $nf ? '検出されず（Not Identified）' : '');
            }
            continue;
        }
    }
    // ライブラリ検索の結果を、ピークに付ける（スペクトルの番号＝ピークの番号。ずれていたら保持時間で合わせる）
    foreach ($peaks as &$p) {
        $h = $hits[$p['no']] ?? null;
        if ($h && isset($sp_top[$p['no']]) && $p['rt'] !== null && abs($sp_top[$p['no']] - $p['rt']) > 0.05) $h = null;
        if (!$h && $sp_top) foreach ($sp_top as $sn => $tr) if ($p['rt'] !== null && abs($tr - $p['rt']) <= 0.02 && isset($hits[$sn])) { $h = $hits[$sn]; break; }
        if ($h) {
            $p['si'] = $h['si']; $p['cas'] = preg_match('/^[1-9]\d*-\d{2}-\d$/', $h['cas']) ? $h['cas'] : null;
            if ($p['name'] === null && $h['name'] !== '') $p['note'] = '検索の1位 ' . $h['name'] . '（SI ' . (int)$h['si'] . '・名前の付く基準に届かず）';
            if ($h['formula'] !== '') $p['note'] = trim(($p['note'] ?? '') . ' ' . $h['formula']);
        }
        // そのピークのスペクトル
        $best = null; foreach ($spectra as $k => $s) if ($p['rt'] !== null && abs($s[0] - $p['rt']) <= 0.03 && ($best === null || abs($s[0] - $p['rt']) < abs($spectra[$best][0] - $p['rt']))) $best = $k;
        if ($best !== null) {
            $sp = $spectra[$best][1]; usort($sp, fn($a, $b) => $b[1] <=> $a[1]); $mx = $sp[0][1] ?: 1;
            $p['spectrum'] = array_map(fn($x) => array($x[0], round($x[1] / $mx * 999)), array_slice($sp, 0, 60)); $p['base_peak'] = $sp[0][0];
        }
    }
    unset($p);
    $sum = array_sum(array_map(fn($p) => (float)$p['area'], $peaks)) ?: 1;
    foreach ($peaks as &$p) $p['area_pct'] = $p['area'] !== null ? round($p['area'] / $sum * 100, 2) : null;
    unset($p);
    if (!$peaks && $quant) $peaks = $quant;            // 定量だけの書き出し
    elseif ($quant) foreach ($quant as $q) $peaks[] = $q + array('quant' => true);
    $an = $info['Analyzed'] ?? $info['Generated'] ?? '';
    $meta = array_filter(array(
        '試料名' => $info['Sample Name'] ?? '', '試料 ID' => $info['Sample ID'] ?? '', '測定日時' => kb_us_date($an), 'オペレーター' => $info['Operator Name'] ?? '',
        '元のデータファイル' => $info['Data File Name'] ?? '', 'メソッド' => $info['Method File'] ?? '', 'チューニング' => $info['Tuning File'] ?? '',
        'ピーク数' => $peaks ? (string)count(array_filter($peaks, fn($p) => empty($p['quant']) && empty($p['type']))) : '', '定量した成分' => $quant ? (string)count($quant) : '',
        'ライブラリ' => '', 'クロマトグラム' => $tic ? $tic['label'] . '・' . count($tic['x']) . '点' : '',
    ), fn($v) => $v !== '' && $v !== '0');
    if (!$peaks && !$tic) throw new RuntimeException('GCMSsolution の ASCII に、ピークの表もクロマトグラムもありません。書き出しの設定で「ピークテーブル」か「クロマトグラム」を選んでください。');
    if ($tic && !$peaks) $peaks = kb_pick_peaks($tic['x'], $tic['y']);
    return array('kind' => 'gcms', 'format' => 'GCMSsolution の ASCII', 'meta' => $meta,
        'series' => $tic ? array('x' => $tic['x'], 'y' => $tic['y'], 'xlabel' => '保持時間（分）', 'ylabel' => 'TIC') : null,
        'peaks' => $peaks, 'acquired_at' => $meta['測定日時'] ?? '', 'title' => $meta['試料名'] ?? '');
}

/* ================= GC・HPLC: LabSolutions（LCsolution・GCsolution）の ASCII 書き出し ================= */
/** 検出器・チャンネルごとに [Peak Table(…)] と [LC/GC Chromatogram(…)] が並ぶ。チャンネルごとに1本のデータにする。 */
function kb_parse_labsolutions(string $raw): array
{
    $t = kb_text($raw); $secs = array(); $cur = null;
    foreach (explode("\n", $t) as $line) {
        if (preg_match('/^\[(.+)\]\s*$/', $line, $m)) { $secs[] = array($m[1], array()); $cur = count($secs) - 1; continue; }
        if ($cur !== null) $secs[$cur][1][] = $line;
    }
    $tab = (bool)preg_match('/^[^\n]*\t/m', substr($t, 0, 2000));
    $split = fn(string $l) => $tab ? explode("\t", $l) : explode(',', $l);
    $info = array(); $ch = array(); $comp = array(); $app = '';
    foreach ($secs as [$name, $lines]) {
        if (in_array($name, array('Header', 'File Information', 'Sample Information', 'Original Files'), true)) {
            foreach ($lines as $l) { $c = $split($l); if (count($c) >= 2 && trim($c[0]) !== '' && !isset($info[trim($c[0])])) $info[trim($c[0])] = trim(implode(',', array_slice($c, 1))); }
            continue;
        }
        if (preg_match('/^Peak Table\((.+)\)$/', $name, $m)) {
            $hdr = null; $rows = array();
            foreach ($lines as $l) {
                $c = $split($l);
                if ($hdr === null) { if (trim($c[0]) === 'Peak#') $hdr = array_map('trim', $c); continue; }
                if (!is_numeric(trim($c[0]))) continue;
                $r = kb_row($c, $hdr);
                $rows[] = array('no' => (int)$r['Peak#'], 'rt' => kb_num($r['R.Time'] ?? ''), 'rt_from' => kb_num($r['I.Time'] ?? ''), 'rt_to' => kb_num($r['F.Time'] ?? ''),
                    'area' => kb_num($r['Area'] ?? ''), 'height' => kb_num($r['Height'] ?? ''), 'name' => ($r['Name'] ?? '') !== '' ? $r['Name'] : null,
                    'conc' => ($r['Name'] ?? '') !== '' ? kb_num($r['Conc.'] ?? '') : null, 'note' => trim(($r['Tailing'] ?? '') !== '' ? 'テーリング ' . $r['Tailing'] . '・理論段数 ' . ($r['Plate #'] ?? '') : ''));
            }
            $ch[$m[1]]['peaks'] = $rows;
            continue;
        }
        if (preg_match('/^(LC|GC) Chromatogram\((.+)\)$/', $name, $m)) {
            $mul = 1.0; $unit = ''; $wl = ''; $x = array(); $y = array(); $go = false;
            foreach ($lines as $l) {
                $c = $split($l);
                if (!$go) {
                    $k = trim($c[0]);
                    if ($k === 'Intensity Multiplier') $mul = (float)($c[1] ?? 1) ?: 1.0;
                    elseif ($k === 'Intensity Units') $unit = trim($c[1] ?? '');
                    elseif ($k === 'Wavelength(nm)' && is_numeric(trim($c[1] ?? ''))) $wl = trim($c[1]);
                    elseif (stripos($k, 'R.Time') === 0) $go = true;
                    continue;
                }
                if (is_numeric(trim($c[0]))) { $x[] = (float)$c[0]; $y[] = (float)($c[1] ?? 0) * $mul; }
            }
            $ch[$m[2]]['series'] = array('x' => $x, 'y' => $y, 'xlabel' => '保持時間（分）', 'ylabel' => $unit !== '' ? $unit : '強度');
            $ch[$m[2]]['lc'] = $m[1]; $ch[$m[2]]['wl'] = $wl; $ch[$m[2]]['unit'] = $unit;
            continue;
        }
        if (preg_match('/^Compound Results\((.+)\)$/', $name, $m)) {
            $hdr = null;
            foreach ($lines as $l) {
                $c = $split($l);
                if ($hdr === null) { if (trim($c[0]) === 'ID#') $hdr = array_map('trim', $c); continue; }
                if (!is_numeric(trim($c[0]))) continue;
                $r = kb_row($c, $hdr); if (($r['Name'] ?? '') !== '') $comp[$m[1]][$r['Name']] = $r;
            }
        }
    }
    $app = $info['Application Name'] ?? '';
    $base = array_filter(array(
        '試料名' => $info['Sample Name'] ?? '', '試料 ID' => $info['Sample ID'] ?? '', '測定日時' => kb_us_date($info['Acquired'] ?? $info['Analyzed'] ?? $info['Generated'] ?? ''),
        'オペレーター' => $info['Operator Name'] ?? $info['Acquired by'] ?? '', '元のデータファイル' => $info['Data File Name'] ?? '', 'メソッド' => $info['Method File'] ?? '', 'ソフト' => trim($app . ' ' . ($info['Version'] ?? '')),
    ), fn($v) => $v !== '');
    $out = array();
    foreach ($ch as $cname => $c) {
        if (empty($c['series']['x']) && empty($c['peaks'])) continue;
        $peaks = $c['peaks'] ?? array();
        $det = preg_replace('/-Ch\d+$/', '', $cname);
        foreach ($peaks as &$p) if ($p['name'] !== null && isset($comp[$det][$p['name']])) { $r = $comp[$det][$p['name']]; $p['conc'] = kb_num($r['Conc.'] ?? '') ?? $p['conc']; $p['unit'] = $r['Unit'] ?? ''; }
        unset($p);
        $sum = array_sum(array_map(fn($p) => (float)$p['area'], $peaks)) ?: 1;
        foreach ($peaks as &$p) $p['area_pct'] = $p['area'] !== null ? round($p['area'] / $sum * 100, 2) : null;
        unset($p);
        if (!isset($c['peaks']) && !empty($c['series']['x'])) $peaks = kb_pick_peaks($c['series']['x'], $c['series']['y']);
        $meta = $base + array_filter(array('検出器' => $cname, '波長' => ($c['wl'] ?? '') !== '' ? $c['wl'] . ' nm' : '', '単位' => $c['unit'] ?? '',
            'データ点' => !empty($c['series']['x']) ? (string)count($c['series']['x']) : '', 'ピーク数' => (string)count($peaks)), fn($v) => $v !== '');
        $out[] = array('kind' => 'chrom', 'format' => ($app ?: 'LabSolutions') . ' の ASCII（' . (($c['lc'] ?? '') === 'GC' ? 'GC' : (($c['lc'] ?? '') === 'LC' ? 'HPLC' : 'クロマト')) . '）', 'meta' => $meta,
            'series' => !empty($c['series']['x']) ? $c['series'] : null, 'peaks' => $peaks, 'acquired_at' => $meta['測定日時'] ?? '', 'title' => trim(($base['試料名'] ?? '') . ' ' . $cname));
    }
    if (!$out) throw new RuntimeException('LabSolutions の ASCII に、ピークの表もクロマトグラムもありません。');
    return count($out) === 1 ? $out[0] : array('multi' => $out);
}

/** 「10/22/2018 1:32:52 PM」や「2026/6/19」を「YYYY-MM-DD hh:mm」に。 */
function kb_us_date(string $s): string
{
    $s = trim($s); if ($s === '') return '';
    if (preg_match('#^(\d{4})/(\d{1,2})/(\d{1,2})(?:\s+(\d{1,2}):(\d{2}))?#', $s, $m)) return sprintf('%04d-%02d-%02d', $m[1], $m[2], $m[3]) . (isset($m[4]) ? sprintf(' %02d:%s', $m[4], $m[5]) : '');
    $ts = strtotime($s); return $ts ? date('Y-m-d H:i', $ts) : $s;
}

/* ================= TIFF（SEM の像）================= */
/**
 * GD は TIFF を読めないので、SEM がよく書く形（無圧縮か PackBits・8/16ビットの白黒か8ビットの RGB・ストリップ）だけを読む。
 * 読めない形なら false（元の画像はそのまま保存され、ダウンロードできる）。
 */
function kb_tiff_gd(string $b)
{
    if (strlen($b) < 8) return false;
    $le = substr($b, 0, 2) === 'II'; if (!$le && substr($b, 0, 2) !== 'MM') return false;
    $u16 = fn(int $o) => unpack($le ? 'v' : 'n', substr($b, $o, 2))[1];
    $u32 = fn(int $o) => unpack($le ? 'V' : 'N', substr($b, $o, 4))[1];
    if ($u16(2) !== 42) return false;
    $ifd = $u32(4); $n = $u16($ifd); $t = array();
    for ($i = 0; $i < $n; $i++) {
        $e = $ifd + 2 + $i * 12; $tag = $u16($e); $type = $u16($e + 2); $cnt = $u32($e + 4);
        $sz = array(1 => 1, 3 => 2, 4 => 4)[$type] ?? 0; if (!$sz) continue;
        $at = $cnt * $sz <= 4 ? $e + 8 : $u32($e + 8); $vals = array();
        for ($k = 0; $k < min($cnt, 100000); $k++) $vals[] = $sz === 1 ? ord($b[$at + $k]) : ($sz === 2 ? $u16($at + $k * 2) : $u32($at + $k * 4));
        $t[$tag] = $vals;
    }
    $w = $t[256][0] ?? 0; $hh = $t[257][0] ?? 0; $bps = $t[258][0] ?? 1; $comp = $t[259][0] ?? 1; $spp = $t[277][0] ?? 1; $photo = $t[262][0] ?? 1;
    if (!$w || !$hh || $w * $hh > 40000000 || !in_array($comp, array(1, 32773), true) || !in_array($bps, array(8, 16), true) || !in_array($spp, array(1, 3, 4), true)) return false;
    $data = '';
    foreach ($t[273] ?? array() as $i => $off) {
        $chunk = substr($b, $off, $t[279][$i] ?? 0);
        if ($comp === 32773) {   // PackBits
            $o = ''; $p = 0; $L = strlen($chunk);
            while ($p < $L) { $c = ord($chunk[$p++]); if ($c < 128) { $o .= substr($chunk, $p, $c + 1); $p += $c + 1; } elseif ($c > 128) { $o .= str_repeat($chunk[$p++] ?? "\0", 257 - $c); } }
            $chunk = $o;
        }
        $data .= $chunk;
    }
    $bpp = $spp * $bps / 8; if (strlen($data) < $w * $hh * $bpp) return false;
    $im = imagecreatetruecolor($w, $hh);
    if ($spp === 1) {
        $lut = array(); for ($v = 0; $v < 256; $v++) { $g = $photo === 0 ? 255 - $v : $v; $lut[$v] = ($g << 16) | ($g << 8) | $g; }
        if ($bps === 16) { $vals = array_values(unpack(($le ? 'v' : 'n') . '*', substr($data, 0, $w * $hh * 2))); $mn = min($vals); $mx = max($vals) ?: 1; $k = 255 / max(1, $mx - $mn); }
        for ($y = 0; $y < $hh; $y++) for ($x = 0; $x < $w; $x++) {
            $v = $bps === 8 ? ord($data[$y * $w + $x]) : (int)(($vals[$y * $w + $x] - $mn) * $k);
            imagesetpixel($im, $x, $y, $lut[$v]);
        }
    } else {
        if ($bps !== 8) return false;
        for ($y = 0; $y < $hh; $y++) for ($x = 0; $x < $w; $x++) { $o = ($y * $w + $x) * $spp; imagesetpixel($im, $x, $y, (ord($data[$o]) << 16) | (ord($data[$o + 1]) << 8) | ord($data[$o + 2])); }
    }
    return $im;
}
