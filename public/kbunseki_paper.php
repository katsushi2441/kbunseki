<?php
/**
 * Kurage 分析データ台帳 — 論文・研究のための機能（kbunseki.php から読み込む）
 *
 *   ?p=compare     何本ものクロマトグラム・スペクトルを重ねて比べる（画面）
 *   ?p=fig         論文に載せる図（SVG。ids=1,2,…・size=single|double・norm・stack・from・to・lw・pk・lang・bw・dl）
 *   ?p=figcsv      重ねた図の数値（CSV・長い形）
 *   ?p=matrix      試料 × 化合物の量の表（画面・csv=1 で CSV）
 *   ?p=pack&id=    論文の補足資料のまとめ（zip：元のファイル・条件・表・図・解析の記録・実験方法・SHA-256）
 *   試料の画面     解析の記録（どのソフトのどの版で、どう解析したか）と、実験方法の下書き（条件から／AI）
 *
 * 解析そのもの（同定・定量の計算・曲線の当てはめ）はしない。台帳に入っている数字を並べ、図と表にするだけ。
 * MIT License / (c) 株式会社エクスブリッジ
 */
declare(strict_types=1);

/** 表を足す（kb_db から呼ぶ）。古い台帳にもそのまま足せるように、あとから足す列は ALTER で。 */
function kb_paper_schema(PDO $db): void
{
    $db->exec('CREATE TABLE IF NOT EXISTS analyses (id INTEGER PRIMARY KEY AUTOINCREMENT, sample_id INTEGER NOT NULL REFERENCES samples(id) ON DELETE CASCADE, dataset_id INTEGER REFERENCES datasets(id) ON DELETE SET NULL, done_on TEXT, software TEXT NOT NULL, version TEXT, settings TEXT, result TEXT, created_at TEXT NOT NULL)');
    $db->exec('CREATE INDEX IF NOT EXISTS an_sample ON analyses(sample_id)');
    $cols = array_column($db->query('PRAGMA table_info(samples)')->fetchAll(), 'name');
    if (!in_array('methods', $cols, true)) $db->exec('ALTER TABLE samples ADD COLUMN methods TEXT');
}

/* ================= 図（SVG） ================= */
const KB_FIG_COLORS = array('#0072B2', '#D55E00', '#009E73', '#CC79A7', '#E69F00', '#56B4E9', '#000000', '#882255', '#44AA99', '#999933', '#AA4499', '#332288');
const KB_FIG_DASH = array('', '5,3', '2,2', '7,3,2,3', '1,3', '9,4');
const KB_FIG_MAX = 12;

/** 横軸・縦軸の名前を英語にする（lang=en）。 */
function kb_fig_label(string $s, string $lang): string
{
    if ($lang !== 'en') return $s;
    $map = array('保持時間（分）' => 'Retention time (min)', 'エネルギー（keV）' => 'Energy (keV)', '強度' => 'Intensity', 'カウント' => 'Counts', 'TIC' => 'TIC', '相対強度（%）' => 'Relative intensity (%)', 'm/z' => 'm/z');
    return $map[$s] ?? $s;
}
/** ids=1,2,3 か ids[]= を数の配列にする。 */
function kb_fig_ids(): array
{
    $v = $_GET['ids'] ?? array();
    $a = is_array($v) ? $v : explode(',', (string)$v);
    return array_slice(array_values(array_unique(array_filter(array_map('intval', $a), fn($x) => $x > 0))), 0, KB_FIG_MAX);
}
/** 図の設定を GET から読む（範囲を外れた値は既定に戻す）。 */
function kb_fig_opts(array $g): array
{
    $f = fn($k) => isset($g[$k]) && $g[$k] !== '' && is_numeric($g[$k]) ? (float)$g[$k] : null;
    $lw = $f('lw'); $st = $f('stack'); $pk = $f('pk');
    return array(
        'size' => in_array($g['size'] ?? '', array('single', 'double', 'screen'), true) ? $g['size'] : 'single',
        'norm' => !empty($g['norm']), 'stack' => $st !== null && $st >= 0 && $st <= 100 ? $st : 0.0,
        'from' => $f('from'), 'to' => $f('to'), 'lw' => $lw !== null && $lw >= 0.25 && $lw <= 3 ? $lw : 0.8,
        'pk' => $pk !== null && $pk >= 0 && $pk <= 30 ? (int)$pk : 0, 'lang' => ($g['lang'] ?? '') === 'en' ? 'en' : 'ja', 'bw' => !empty($g['bw']),
        'xl' => mb_substr(trim((string)($g['xl'] ?? '')), 0, 60), 'yl' => mb_substr(trim((string)($g['yl'] ?? '')), 0, 60), 'leg' => ($g['leg'] ?? '') === 'file' ? 'file' : 'sample',
        'lab' => array_slice(array_map(fn($v) => mb_substr(trim($v), 0, 60), preg_split('/\r\n|\r|\n/', (string)($g['lab'] ?? ''))), 0, KB_FIG_MAX),
    );
}
/** 重ねるデータを集める。横軸の違うデータ（保持時間とエネルギー）が混ざっていたらエラー。 */
function kb_fig_items(array $ids, array $o): array
{
    $items = array(); $xl = null;
    foreach ($ids as $id) {
        $d = kb_dataset($id); if (!$d) continue;
        $s = kb_series($id); if (!$s || count($s['x']) < 2) continue;
        if ($xl !== null && ($s['xlabel'] ?? '') !== $xl) throw new RuntimeException('横軸の違うデータ（' . $xl . ' と ' . ($s['xlabel'] ?? '') . '）は重ねられません。');
        $xl = (string)($s['xlabel'] ?? '');
        $sm = kb_sample((int)$d['sample_id']);
        $x = array(); $y = array();
        foreach ($s['x'] as $i => $xv) { $xv = (float)$xv; if (($o['from'] !== null && $xv < $o['from']) || ($o['to'] !== null && $xv > $o['to'])) continue; $x[] = $xv; $y[] = (float)$s['y'][$i]; }
        if (count($x) < 2) continue;
        $label = $o['leg'] === 'file' ? (string)($d['title'] ?: $d['file_name']) : trim($sm['no'] . ' ' . $sm['name']);
        $items[] = array('id' => $id, 'd' => $d, 'label' => $label, 'x' => $x, 'y' => $y, 'xlabel' => $xl, 'ylabel' => (string)($s['ylabel'] ?? ''));
    }
    if (!$items) throw new RuntimeException('重ねられるデータがありません（グラフのあるデータを選び、横軸の範囲を確かめてください）。');
    // 同じ試料の名前が並ぶとき（同じ試料の別のチャンネルなど）は、ファイル名を足して見分けられるようにする
    $cnt = array_count_values(array_column($items, 'label'));
    foreach ($items as &$it) if ($cnt[$it['label']] > 1) $it['label'] .= '（' . ($it['d']['title'] ?: $it['d']['file_name']) . '）';
    unset($it);
    foreach ($items as $i => &$it) if (($o['lab'][$i] ?? '') !== '') $it['label'] = $o['lab'][$i];   // 凡例の文字を人が書き替えたとき（上から順に）
    unset($it);
    if ($o['norm']) foreach ($items as &$it) { $m = max($it['y']) ?: 1; $it['y'] = array_map(fn($v) => $v / $m * 100, $it['y']); } unset($it);
    return $items;
}
/** 縦軸の目盛りの数字が大きいときは、×10^n にまとめる。 */
function kb_fig_exp(float $ymax): int { return $ymax >= 1e4 ? (int)floor(log10($ymax)) : 0; }
function kb_fig_num(float $v): string { $s = rtrim(rtrim(sprintf('%.4f', $v), '0'), '.'); return $s === '-0' ? '0' : $s; }

/** 論文に載せる図を SVG で作る。 */
function kb_fig_svg(array $items, array $o): string
{
    $mm = array('single' => array(85, 62), 'double' => array(170, 90), 'screen' => array(240, 130))[$o['size']];
    $W = round($mm[0] / 25.4 * 96, 1); $H = round($mm[1] / 25.4 * 96, 1);
    $fs = $o['size'] === 'double' ? 10.5 : 9.5;       // 文字の大きさ（px）。1段組で約7pt
    $n = count($items); $off = 0.0;
    // 凡例は線に重ならないよう、描く場所の上の余白に置き、その分だけ図を縦に伸ばす（幅は段組のまま）
    $lfs = round($fs * 0.88, 1); $lh = $fs * 1.25;
    $lcols = $n < 2 ? 0 : ($n <= 3 ? 1 : ($o['size'] === 'single' ? 2 : 3));
    $lrows = $lcols ? (int)ceil($n / $lcols) : 0;
    $legH = $lrows ? $lrows * $lh + $fs * 0.5 : 0.0;
    if ($legH) { $H = round($H + $legH, 1); $mm[1] = round($H / 96 * 25.4, 1); }
    $gmax = 0.0; foreach ($items as $it) $gmax = max($gmax, max($it['y']));
    $step = $gmax * $o['stack'] / 100;
    $x0 = INF; $x1 = -INF; $y0 = 0.0; $y1 = -INF;
    foreach ($items as $i => $it) { $x0 = min($x0, min($it['x'])); $x1 = max($x1, max($it['x'])); $y0 = min($y0, min($it['y']) + $i * $step); $y1 = max($y1, max($it['y']) + $i * $step); }
    if ($o['from'] !== null) $x0 = $o['from']; if ($o['to'] !== null) $x1 = $o['to'];
    $y1 = $y1 > $y0 ? $y1 + ($y1 - $y0) * ($o['pk'] ? 0.14 : 0.06) : $y0 + 1;
    $e = $o['norm'] ? 0 : kb_fig_exp(max(abs($y0), abs($y1)));
    $L = $fs * 4.6; $B = $fs * 3.4; $T = $fs * 0.9 + $legH; $R = $fs * 0.9;
    $pw = $W - $L - $R; $ph = $H - $T - $B;
    $sx = fn($v) => round($L + ($v - $x0) / (($x1 - $x0) ?: 1) * $pw, 2);
    $sy = fn($v) => round($T + $ph - ($v - $y0) / (($y1 - $y0) ?: 1) * $ph, 2);
    $font = "Arial, Helvetica, 'Noto Sans JP', 'Hiragino Sans', sans-serif";
    $xl = $o['xl'] !== '' ? $o['xl'] : kb_fig_label($items[0]['xlabel'], $o['lang']);
    $ylab = $o['norm'] ? kb_fig_label('相対強度（%）', $o['lang']) : kb_fig_label($items[0]['ylabel'] ?: '強度', $o['lang']);
    if ($o['yl'] !== '') $ylab = $o['yl'];
    $out = '<svg xmlns="http://www.w3.org/2000/svg" width="' . $mm[0] . 'mm" height="' . $mm[1] . 'mm" viewBox="0 0 ' . $W . ' ' . $H . '" font-family="' . h($font) . '" font-size="' . $fs . '">';
    $out .= '<rect x="0" y="0" width="' . $W . '" height="' . $H . '" fill="#ffffff"/>';
    // 軸（左と下）と目盛り（外向き）
    $out .= '<g stroke="#000" stroke-width="0.8" fill="none"><line x1="' . $L . '" y1="' . ($T + $ph) . '" x2="' . ($L + $pw) . '" y2="' . ($T + $ph) . '"/><line x1="' . $L . '" y1="' . $T . '" x2="' . $L . '" y2="' . ($T + $ph) . '"/></g>';
    $out .= '<g fill="#000" text-anchor="middle">';
    foreach (kb_ticks($x0, $x1, $o['size'] === 'single' ? 6 : 10) as $t) { $px = $sx($t); $out .= '<line x1="' . $px . '" y1="' . ($T + $ph) . '" x2="' . $px . '" y2="' . ($T + $ph + 3.5) . '" stroke="#000" stroke-width="0.8"/><text x="' . $px . '" y="' . round($T + $ph + 3.5 + $fs, 1) . '">' . h(kb_fig_num($t)) . '</text>'; }
    $out .= '<text x="' . round($L + $pw / 2, 1) . '" y="' . round($H - $fs * 0.6, 1) . '">' . h($xl) . '</text></g>';
    if ($step == 0.0) {   // ずらして重ねるときは縦軸の数字に意味が無いので目盛りを出さない
        $out .= '<g fill="#000" text-anchor="end">';
        foreach (kb_ticks($y0, $y1, 5) as $t) { $py = $sy($t); $out .= '<line x1="' . ($L - 3.5) . '" y1="' . $py . '" x2="' . $L . '" y2="' . $py . '" stroke="#000" stroke-width="0.8"/><text x="' . round($L - 5, 1) . '" y="' . round($py + $fs * 0.35, 1) . '">' . h(kb_fig_num($e ? $t / pow(10, $e) : $t)) . '</text>'; }
        $out .= '</g>';
    }
    $yt = $ylab . ($e ? ' (×10' : '');
    $out .= '<text transform="translate(' . round($fs * 1.1, 1) . ' ' . round($T + $ph / 2, 1) . ') rotate(-90)" text-anchor="middle" fill="#000">' . h($yt) . ($e ? '<tspan baseline-shift="super" font-size="' . round($fs * 0.75, 1) . '">' . $e . '</tspan>)' : '') . '</text>';
    // 線
    $out .= '<defs><clipPath id="kbplot"><rect x="' . $L . '" y="' . ($T - 1) . '" width="' . $pw . '" height="' . ($ph + 1) . '"/></clipPath></defs><g clip-path="url(#kbplot)" fill="none" stroke-linejoin="round">';
    foreach ($items as $i => $it) {
        [$dx, $dy] = kb_decimate($it['x'], $it['y'], (int)($pw * 4));
        $pts = array(); foreach ($dx as $k => $v) $pts[] = $sx($v) . ',' . $sy($dy[$k] + $i * $step);
        $col = $o['bw'] ? '#000000' : KB_FIG_COLORS[$i % count(KB_FIG_COLORS)];
        $dash = $o['bw'] ? KB_FIG_DASH[$i % count(KB_FIG_DASH)] : '';
        $out .= '<polyline points="' . implode(' ', $pts) . '" stroke="' . $col . '" stroke-width="' . $o['lw'] . '"' . ($dash !== '' ? ' stroke-dasharray="' . $dash . '"' : '') . '/>';
    }
    $out .= '</g>';
    // ピークの名前（1本だけのとき。面積の大きい順に pk 本）
    if ($o['pk'] && $n === 1) {
        $q = kb_db()->prepare('SELECT rt, name FROM peaks WHERE dataset_id = ? AND rt IS NOT NULL ORDER BY COALESCE(area, height, 0) DESC LIMIT ' . (int)$o['pk']); $q->execute(array($items[0]['id']));
        $used = array(); $out .= '<g fill="#000" text-anchor="middle" font-size="' . round($fs * 0.8, 1) . '">';
        foreach ($q->fetchAll() as $p) {
            $rt = (float)$p['rt']; if ($rt < $x0 || $rt > $x1) continue;
            $best = 0.0; foreach ($items[0]['x'] as $k => $xv) if (abs($xv - $rt) <= ($x1 - $x0) / 400 + 0.005 && $items[0]['y'][$k] > $best) $best = $items[0]['y'][$k];
            $px = $sx($rt); $py = max($T + $fs, $sy($best) - 3);
            $txt = $p['name'] !== null && $p['name'] !== '' ? mb_strimwidth((string)$p['name'], 0, 26, '…') : kb_fig_num(round($rt, 2));
            $w = mb_strwidth($txt) * $fs * 0.42;
            foreach ($used as $u) if (abs($u[0] - $px) < ($u[2] + $w) / 2 && abs($u[1] - $py) < $fs) continue 2;
            $used[] = array($px, $py, $w); $out .= '<text x="' . $px . '" y="' . round($py, 1) . '">' . h($txt) . '</text>';
        }
        $out .= '</g>';
    }
    // 凡例（2本以上のとき。描く場所の上の余白に、列に分けて）
    if ($lcols) {
        $cw = ($W - $L - $R) / $lcols;
        $maxw = max(6, (int)floor(($cw - $fs * 3) / ($lfs * 0.5)));    // 1列に入る文字の幅（半角で数えた数）
        $out .= '<g font-size="' . $lfs . '">';
        foreach ($items as $i => $it) {
            $bx = $L + intdiv($i, $lrows) * $cw; $yy = round($fs * 0.6 + ($i % $lrows) * $lh + $lh / 2, 1);
            $it['label'] = mb_strimwidth($it['label'], 0, $maxw, '…');
            $col = $o['bw'] ? '#000000' : KB_FIG_COLORS[$i % count(KB_FIG_COLORS)]; $dash = $o['bw'] ? KB_FIG_DASH[$i % count(KB_FIG_DASH)] : '';
            $out .= '<line x1="' . round($bx, 1) . '" y1="' . $yy . '" x2="' . round($bx + $fs * 2, 1) . '" y2="' . $yy . '" stroke="' . $col . '" stroke-width="' . max(1.0, $o['lw']) . '"' . ($dash !== '' ? ' stroke-dasharray="' . $dash . '"' : '') . '/>'
                  . '<text x="' . round($bx + $fs * 2.5, 1) . '" y="' . round($yy + $fs * 0.33, 1) . '" fill="#000">' . h($it['label']) . '</text>';
        }
        $out .= '</g>';
    }
    return $out . '</svg>';
}
function kb_page_fig(): void
{
    $o = kb_fig_opts($_GET);
    try { $items = kb_fig_items(kb_fig_ids(), $o); }
    catch (Throwable $e) { http_response_code(400); header('Content-Type: text/plain; charset=utf-8'); echo $e->getMessage(); return; }
    header('Content-Type: image/svg+xml; charset=utf-8'); header('X-Content-Type-Options: nosniff'); header('Cache-Control: no-store');
    if (!empty($_GET['dl'])) header("Content-Disposition: attachment; filename*=UTF-8''" . rawurlencode('figure_' . implode('-', array_column($items, 'id')) . '_' . $o['size'] . '.svg'));
    echo '<?xml version="1.0" encoding="UTF-8"?>' . "\n" . kb_fig_svg($items, $o);
}
function kb_page_figcsv(): void
{
    $o = kb_fig_opts($_GET); $o['stack'] = 0.0;
    try { $items = kb_fig_items(kb_fig_ids(), $o); }
    catch (Throwable $e) { http_response_code(400); header('Content-Type: text/plain; charset=utf-8'); echo $e->getMessage(); return; }
    header('Content-Type: text/csv; charset=utf-8'); header("Content-Disposition: attachment; filename*=UTF-8''" . rawurlencode('figure_data_' . implode('-', array_column($items, 'id')) . '.csv'));
    $f = fopen('php://output', 'w'); fwrite($f, "\xEF\xBB\xBF");
    fputcsv($f, array('データ', '試料・ファイル', $items[0]['xlabel'], $o['norm'] ? '相対強度（%）' : ($items[0]['ylabel'] ?: '強度')));
    foreach ($items as $it) foreach ($it['x'] as $k => $xv) fputcsv($f, array($it['id'], $it['label'], $xv, $it['y'][$k]));
    fclose($f);
}

/* ================= データを選ぶ部品（重ねる・量の表） ================= */
/** 試料をまたいでデータを並べ、チェックで選ばせる。$kinds は対象の種類。 */
function kb_pick_list(array $kinds, array $sel, bool $need_series): string
{
    $in = implode(',', array_map(fn($k) => kb_db()->quote($k), $kinds));
    $rows = kb_db()->query('SELECT d.id, d.kind, d.title, d.file_name, d.acquired_at, s.id sid, s.no, s.name FROM datasets d JOIN samples s ON s.id = d.sample_id WHERE d.kind IN (' . $in . ') ORDER BY s.received DESC, s.id DESC, d.id LIMIT 400')->fetchAll();
    if ($need_series) $rows = array_values(array_filter($rows, fn($r) => is_file(kb_dir() . '/files/' . $r['id'] . '/series.json.gz')));
    if (!$rows) return '<p class="mut">対象のデータがまだありません。</p>';
    $o = '<div class="scroll-x" style="max-height:360px;overflow-y:auto;border:1px solid var(--line);border-radius:10px"><table><tr><th></th><th>試料</th><th>データ</th><th>種類</th></tr>';
    foreach ($rows as $r) {
        $o .= '<tr><td><input type="checkbox" name="ids[]" value="' . (int)$r['id'] . '"' . (in_array((int)$r['id'], $sel, true) ? ' checked' : '') . ' aria-label="選ぶ"></td><td>' . h($r['no'] . ' ' . $r['name']) . '</td><td>' . h($r['title'] ?: $r['file_name']) . ($r['acquired_at'] ? '<br><span class="mut">測定 ' . h($r['acquired_at']) . '</span>' : '') . '</td><td><span class="tag ' . h($r['kind']) . '">' . h(kb_kind_name($r['kind'])) . '</span></td></tr>';
    }
    return $o . '</table></div>';
}

/* ================= 重ねて比べる（画面） ================= */
function kb_page_compare(): void
{
    $ids = kb_fig_ids(); $o = kb_fig_opts($_GET + array('size' => 'screen'));
    kb_head('重ねて比べる｜Kurage 分析データ台帳'); kb_top('compare');
    echo '<div class="card"><h1>重ねて比べる</h1><p class="mut">クロマトグラム（GC-MS の TIC・GC・HPLC）や EDS のスペクトルを、試料をまたいで重ねます。最大 ' . KB_FIG_MAX . ' 本。図はそのまま論文や報告書に載せられる SVG（線の図）で保存でき、数値は CSV で取り出せます。横軸の違うデータ（保持時間とエネルギー）は重ねられません。</p></div>';
    $err = ''; $items = array();
    if ($ids) { try { $items = kb_fig_items($ids, $o); } catch (Throwable $e) { $err = $e->getMessage(); } }
    if ($err) echo '<div class="err">' . h($err) . '</div>';
    if ($items) {
        $q = array('ids' => implode(',', $ids), 'lab' => implode("\n", $o['lab']) !== '' ? implode("\n", $o['lab']) : null, 'norm' => $o['norm'] ? 1 : null, 'stack' => $o['stack'] ?: null, 'from' => $o['from'], 'to' => $o['to'], 'lw' => $o['lw'], 'lang' => $o['lang'], 'bw' => $o['bw'] ? 1 : null, 'xl' => $o['xl'] ?: null, 'yl' => $o['yl'] ?: null, 'leg' => $o['leg']);
        $q = array_filter($q, fn($v) => $v !== null && $v !== '');
        if (!$o['norm'] && count(array_unique(array_column($items, 'ylabel'))) > 1) echo '<div class="err">縦軸の単位が違うデータ（' . h(implode('・', array_unique(array_column($items, 'ylabel')))) . '）が混ざっています。そのままの強度で重ねると、小さいほうが平らに見えます。「それぞれの最大を100にそろえる」を選んでください。</div>';
        echo '<div class="card"><div style="background:#fff;border:1px solid var(--line);border-radius:10px;padding:6px;overflow:hidden">' . str_replace('<svg ', '<svg style="width:100%;height:auto;display:block" ', kb_fig_svg($items, $o)) . '</div>';
        echo '<p class="noprint" style="margin-top:10px;display:flex;gap:6px;flex-wrap:wrap"><a class="btn sm" href="' . h(kb_u('fig', $q + array('size' => 'single', 'dl' => 1))) . '">SVG で保存（1段組・幅85mm）</a><a class="btn sm" href="' . h(kb_u('fig', $q + array('size' => 'double', 'dl' => 1))) . '">SVG で保存（2段組・幅170mm）</a><a class="btn gray sm" href="' . h(kb_u('figcsv', $q)) . '">数値を CSV で</a></p>';
        echo '<p class="mut">SVG は Illustrator・Inkscape・PowerPoint・Word で開け、拡大しても線がぼやけません。投稿先が TIFF や EPS を求めるときは、Inkscape などで書き出してください。</p></div>';
    }
    echo '<form method="get" action="' . h(kb_self()) . '" class="card"><input type="hidden" name="p" value="compare"><h2>重ねるデータを選ぶ</h2>' . kb_pick_list(array('gcms', 'chrom', 'eds'), $ids, true);
    echo '<h2 style="margin-top:14px">図の設定</h2><div class="grid3">'
       . '<div><label class="f">縦軸</label><select name="norm"><option value="">そのままの強度</option><option value="1"' . ($o['norm'] ? ' selected' : '') . '>それぞれの最大を100にそろえる</option></select></div>'
       . '<div><label class="f">縦にずらす（最大の何%ずつ）</label><input type="text" name="stack" inputmode="decimal" value="' . h($o['stack'] ? kb_fig_num($o['stack']) : '') . '" placeholder="0（ずらさない）"></div>'
       . '<div><label class="f">線の太さ（pt）</label><input type="text" name="lw" inputmode="decimal" value="' . h(kb_fig_num($o['lw'])) . '"></div>'
       . '<div><label class="f">横軸の範囲（から）</label><input type="text" name="from" inputmode="decimal" value="' . h($o['from'] !== null ? kb_fig_num($o['from']) : '') . '" placeholder="全体"></div>'
       . '<div><label class="f">横軸の範囲（まで）</label><input type="text" name="to" inputmode="decimal" value="' . h($o['to'] !== null ? kb_fig_num($o['to']) : '') . '" placeholder="全体"></div>'
       . '<div><label class="f">凡例</label><select name="leg"><option value="sample">試料番号と試料名</option><option value="file"' . ($o['leg'] === 'file' ? ' selected' : '') . '>データの名前（ファイル）</option></select></div>'
       . '<div><label class="f">軸の言葉</label><select name="lang"><option value="ja">日本語</option><option value="en"' . ($o['lang'] === 'en' ? ' selected' : '') . '>英語（Retention time (min) など）</option></select></div>'
       . '<div><label class="f">横軸の名前（空なら自動）</label><input type="text" name="xl" value="' . h($o['xl']) . '"></div>'
       . '<div><label class="f">縦軸の名前（空なら自動）</label><input type="text" name="yl" value="' . h($o['yl']) . '"></div>'
       . '</div><label class="f">凡例の文字（1行に1本、上の表で選んだ順。空の行はそのまま）</label><textarea name="lab" style="min-height:70px" placeholder="例：&#10;試料A（加熱前）&#10;試料A（200 ℃・1 h）">' . h(implode("\n", $o['lab'])) . '</textarea>'
       . '<label style="display:inline-flex;gap:6px;align-items:center;margin-top:10px"><input type="checkbox" name="bw" value="1"' . ($o['bw'] ? ' checked' : '') . '> 白黒（線の種類で見分ける）</label>'
       . '<p style="margin-top:12px"><button class="btn">重ねる</button></p></form>';
    kb_foot();
}

/* ================= 試料 × 化合物の量の表 ================= */
/** 量の表を作る。行＝化合物（CAS があれば CAS で束ねる）、列＝データ。同じデータに同じ化合物が何本あれば足す。 */
function kb_matrix(string $kind, string $val, int $min_n, array $ids): array
{
    $kind = in_array($kind, array('chrom', 'eds'), true) ? $kind : 'gcms';
    $col = $kind === 'eds' ? (array('mass' => 'mass_pct', 'mass_pct' => 'mass_pct', 'atom' => 'atom_pct', 'atom_pct' => 'atom_pct')[$val] ?? 'mass_pct')
                           : (array('area' => 'area', 'area_pct' => 'area_pct', 'conc' => 'conc')[$val] ?? 'area');
    $db = kb_db();
    $sql = 'SELECT d.id, d.title, d.file_name, s.no, s.name FROM datasets d JOIN samples s ON s.id = d.sample_id WHERE d.kind = ?'
         . ($kind === 'eds' ? ' AND EXISTS (SELECT 1 FROM elements e WHERE e.dataset_id = d.id AND e.' . $col . ' IS NOT NULL)' : '');
    $args = array($kind);
    if ($ids) { $sql .= ' AND d.id IN (' . implode(',', array_map('intval', $ids)) . ')'; }
    $ds = $db->prepare($sql . ' ORDER BY s.received, s.id, d.id LIMIT 200'); $ds->execute($args); $ds = $ds->fetchAll();
    $rows = array(); $unnamed = 0;
    foreach ($ds as $d) {
        // EDS は定量の結果の元素ごと（元素記号を名前に、CAS は無し）
        $q = $db->prepare($kind === 'eds' ? 'SELECT element name, NULL cas, ' . $col . ' v FROM elements WHERE dataset_id = ?' : 'SELECT name, cas, ' . $col . ' v FROM peaks WHERE dataset_id = ?'); $q->execute(array($d['id']));
        foreach ($q as $p) {
            if ($p['name'] === null || $p['name'] === '') { $unnamed++; continue; }
            if ($p['v'] === null) continue;
            $key = $p['cas'] ? 'CAS ' . $p['cas'] : 'N ' . ($kind === 'eds' ? trim((string)$p['name']) : mb_strtolower(trim((string)$p['name'])));
            if (!isset($rows[$key])) $rows[$key] = array('name' => (string)$p['name'], 'cas' => (string)($p['cas'] ?? ''), 'v' => array());
            $rows[$key]['v'][$d['id']] = ($rows[$key]['v'][$d['id']] ?? 0) + (float)$p['v'];
        }
    }
    $rows = array_filter($rows, fn($r) => count($r['v']) >= max(1, $min_n));
    uasort($rows, fn($a, $b) => count($b['v']) <=> count($a['v']) ?: strcmp($a['name'], $b['name']));
    return array('datasets' => $ds, 'rows' => array_values($rows), 'unnamed' => $unnamed, 'col' => $col, 'kind' => $kind);
}
function kb_page_matrix(): void
{
    $kind = in_array($_GET['kind'] ?? '', array('chrom', 'eds'), true) ? $_GET['kind'] : 'gcms'; $val = (string)($_GET['val'] ?? ''); $min = max(1, (int)($_GET['min'] ?? 1)); $ids = kb_fig_ids();
    $m = kb_matrix($kind, $val, $min, $ids); $eds = $kind === 'eds';
    $vals = $eds ? array('mass_pct' => 'mass%', 'atom_pct' => 'atom%') : array('area' => '面積', 'area_pct' => '面積%', 'conc' => '濃度（定量した成分）');
    $vname = $vals[$m['col']]; $what = $eds ? '元素' : '化合物';
    if (!empty($_GET['csv'])) {
        header('Content-Type: text/csv; charset=utf-8'); header("Content-Disposition: attachment; filename*=UTF-8''" . rawurlencode('matrix_' . $kind . '_' . $m['col'] . '.csv'));
        $f = fopen('php://output', 'w'); fwrite($f, "\xEF\xBB\xBF");
        fputcsv($f, array_merge($eds ? array('元素', '', '出たデータの数') : array('化合物名（候補）', 'CAS', '出たデータの数'), array_map(fn($d) => $d['no'] . ' ' . $d['name'] . ' / ' . ($d['title'] ?: $d['file_name']), $m['datasets'])));
        foreach ($m['rows'] as $r) fputcsv($f, array_merge(array($r['name'], $r['cas'], count($r['v'])), array_map(fn($d) => isset($r['v'][$d['id']]) ? $r['v'][$d['id']] : '', $m['datasets'])));
        fclose($f); return;
    }
    kb_head('量の表｜Kurage 分析データ台帳'); kb_top('matrix');
    if ($eds) echo '<div class="card"><h1>試料 × 元素の量の表</h1><p class="mut">EDS の定量の結果（CSV）を入れたデータごとに、元素の ' . h($vname) . ' を並べた表です。統計の解析や論文の表の元に、CSV で取り出せます。値は取り込んだ定量の結果そのままで、台帳では計算し直していません。</p>';
    else echo '<div class="card"><h1>試料 × 化合物の量の表</h1><p class="mut">データごとに、化合物（' . ($kind === 'gcms' ? 'ライブラリ検索の候補' : '成分名') . '）の' . h($vname) . 'を並べた表です。CAS 番号があれば CAS で、無ければ名前でまとめ、同じデータに同じ化合物のピークが何本かあれば足します。統計の解析や論文の表の元に、CSV で取り出せます。名前の無いピークは入りません' . ($m['unnamed'] ? '（今回は ' . (int)$m['unnamed'] . ' 本）' : '') . '。化合物名は候補で、同定ではありません。</p>';
    echo '<form method="get" action="' . h(kb_self()) . '"><input type="hidden" name="p" value="matrix"><div class="grid3">'
       . '<div><label class="f">データの種類</label><select name="kind" onchange="this.form.val.selectedIndex=-1;this.form.submit()"><option value="gcms">GC-MS（化合物）</option><option value="chrom"' . ($kind === 'chrom' ? ' selected' : '') . '>GC・HPLC（化合物）</option><option value="eds"' . ($eds ? ' selected' : '') . '>EDS（元素）</option></select></div>'
       . '<div><label class="f">並べる値</label><select name="val">' . implode('', array_map(fn($k, $t) => '<option value="' . $k . '"' . ($m['col'] === $k ? ' selected' : '') . '>' . $t . '</option>', array_keys($vals), $vals)) . '</select></div>'
       . '<div><label class="f">いくつ以上のデータに出た' . $what . '</label><input type="text" name="min" inputmode="numeric" value="' . $min . '"></div></div>'
       . '<details style="margin-top:10px"' . ($ids ? ' open' : '') . '><summary>データを選ぶ（選ばなければ全部・200件まで）</summary>' . kb_pick_list(array($kind), $ids, false) . '</details>'
       . '<p style="margin-top:10px;display:flex;gap:6px;flex-wrap:wrap"><button class="btn sm">表を作る</button>';
    $q = array_filter(array('kind' => $kind, 'val' => $m['col'], 'min' => $min, 'ids' => $ids ? implode(',', $ids) : null, 'csv' => 1), fn($v) => $v !== null);
    if ($m['rows']) echo '<a class="btn gray sm" href="' . h(kb_u('matrix', $q)) . '">CSV で</a>';
    echo '</p></form></div>';
    echo '<div class="card"><h2>' . count($m['rows']) . ' ' . $what . ' × ' . count($m['datasets']) . ' データ</h2>';
    if (!$m['rows']) echo '<p class="mut">表にできる' . $what . 'がありません。' . ($eds ? 'EDS の定量結果の CSV（「元素」と「mass%」か「atom%」の列があるもの）を入れると、元素の表になります。' : '') . ($kind === 'gcms' ? 'GCMSsolution の ASCII 書き出し（ピークテーブルと類似度検索の結果）を入れると、化合物名が入ります。' : '成分名の入った LabSolutions の書き出しを入れてください。') . '</p>';
    else {
        echo '<div class="scroll-x" style="max-height:70vh;overflow-y:auto"><table><tr><th>' . ($eds ? '元素' : '化合物名（候補）') . '</th><th>' . ($eds ? '' : 'CAS') . '</th><th class="n">数</th>';
        foreach ($m['datasets'] as $d) echo '<th class="n" title="' . h($d['title'] ?: $d['file_name']) . '"><a href="' . h(kb_u('data', array('id' => $d['id']))) . '">' . h($d['no']) . '</a><br><span class="mut" style="font-weight:400">' . h(mb_strimwidth((string)($d['title'] ?: $d['file_name']), 0, 18, '…')) . '</span></th>';
        echo '</tr>';
        foreach (array_slice($m['rows'], 0, 500) as $r) {
            echo '<tr><td>' . h($r['name']) . '</td><td>' . h($r['cas']) . '</td><td class="n">' . count($r['v']) . '</td>';
            foreach ($m['datasets'] as $d) echo '<td class="n">' . (isset($r['v'][$d['id']]) ? h(kb_fig_num($m['col'] === 'area' ? round($r['v'][$d['id']]) : round($r['v'][$d['id']], 4))) : '') . '</td>';
            echo '</tr>';
        }
        echo '</table></div>' . (count($m['rows']) > 500 ? '<p class="mut">画面には500行まで出しています。CSV には全部入ります。</p>' : '');
    }
    echo '</div>';
    kb_foot();
}

/* ================= 解析の記録と、実験方法 ================= */
function kb_analyses(int $sample_id): array
{
    $q = kb_db()->prepare('SELECT a.*, d.title dtitle, d.file_name dfile, d.kind dkind FROM analyses a LEFT JOIN datasets d ON d.id = a.dataset_id WHERE a.sample_id = ? ORDER BY COALESCE(a.done_on, a.created_at), a.id'); $q->execute(array($sample_id));
    return $q->fetchAll();
}
/** 試料の画面の POST（解析の記録・実験方法）。扱ったら [msg, err, methods の下書き] を返す。扱わなければ null。 */
function kb_paper_post(string $act, array $s): ?array
{
    $id = (int)$s['id']; $db = kb_db();
    if ($act === 'an_add') {
        $sw = trim((string)($_POST['software'] ?? ''));
        if ($sw === '') return array('', '解析に使ったソフト（または方法）の名前を入れてください。', null);
        $on = trim((string)($_POST['done_on'] ?? '')); if ($on !== '' && !preg_match('/^\d{4}-\d{2}-\d{2}$/', $on)) return array('', '解析した日は 2026-12-21 の形で入れてください。', null);
        $ds = (int)($_POST['dataset_id'] ?? 0); $d = $ds ? kb_dataset($ds) : null; if ($d && (int)$d['sample_id'] !== $id) $d = null;
        $db->prepare('INSERT INTO analyses (sample_id, dataset_id, done_on, software, version, settings, result, created_at) VALUES (?,?,?,?,?,?,?,?)')
           ->execute(array($id, $d ? (int)$d['id'] : null, $on, mb_substr($sw, 0, 120), mb_substr(trim((string)($_POST['version'] ?? '')), 0, 60), mb_substr(trim((string)($_POST['settings'] ?? '')), 0, 4000), mb_substr(trim((string)($_POST['result'] ?? '')), 0, 4000), kb_now()));
        return array('解析の記録を1件足しました。', '', null);
    }
    if ($act === 'an_del') {
        $db->prepare('DELETE FROM analyses WHERE id = ? AND sample_id = ?')->execute(array((int)($_POST['an'] ?? 0), $id));
        return array('解析の記録を1件消しました。', '', null);
    }
    if ($act === 'methods') {
        $db->prepare('UPDATE samples SET methods = ?, updated_at = ? WHERE id = ?')->execute(array(trim((string)($_POST['methods'] ?? '')), kb_now(), $id));
        return array('実験方法を保存しました。', '', null);
    }
    if ($act === 'methods_tpl') return array('取り込んだ条件と解析の記録から、実験方法のひな形を書き出しました。直してから「実験方法を保存」を押してください（押すまで保存されません）。', '', kb_methods_template($s));
    if ($act === 'methods_ai') {
        $hits = array_values(array_filter($_SESSION['kb_ai'] ?? array(), fn($t) => $t > time() - 3600));
        try {
            if (KB_DEMO && count($hits) >= 5) throw new RuntimeException('デモでは、AI の下書きは1時間に5回までです。');
            $hits[] = time(); $_SESSION['kb_ai'] = $hits;
            $lang = ($_POST['lang'] ?? '') === 'en' ? 'en' : 'ja';
            return array('AI が実験方法の下書きを書きました。条件の数字を元のデータと見比べ、直してから「実験方法を保存」を押してください（押すまで保存されません）。', '', kb_ai_methods($s, $lang));
        } catch (Throwable $e) { return array('', $e->getMessage(), null); }
    }
    return null;
}
/** 条件から実験方法のひな形を作る（AI を使わない。条件にある値だけを並べる）。 */
function kb_methods_template(array $s): string
{
    $dig = kb_sample_digest($s); $by = array();
    foreach ($dig['data'] as $d) $by[$d['kind']][] = $d;
    $skip = array('ファイル', '元のデータファイル', '測定日時', '撮影日', 'データ点', 'メソッド', 'オペレーター', '試料名', '試料 ID', 'ピーク数', 'スキャン数', '保持時間の範囲', '画素数', 'スケールバー', '1画素の長さ', '元素の数', '定量した成分');
    $out = array();
    foreach ($by as $kind => $list) {
        $out[] = '■ ' . $kind;
        foreach ($list as $d) {
            $c = array_filter((array)$d['conditions'], fn($v, $k) => !in_array($k, $skip, true) && $v !== '' && $v !== null && !is_array($v), ARRAY_FILTER_USE_BOTH);
            $line = ($d['acquired_at'] ? $d['acquired_at'] . ' に測定。' : '') . ($c ? implode('、', array_map(fn($k, $v) => $k . ' ' . $v, array_keys($c), $c)) . '。' : '');
            $out[] = '・' . $d['file'] . '（' . $d['format'] . '）：' . ($line !== '' ? $line : '条件の情報は書き出しのファイルにありません。');
        }
    }
    $an = kb_analyses((int)$s['id']);
    if ($an) {
        $out[] = '■ 解析';
        foreach ($an as $a) $out[] = '・' . ($a['done_on'] ? $a['done_on'] . '　' : '') . $a['software'] . ($a['version'] ? ' ' . $a['version'] : '') . ($a['dfile'] ? '（' . $a['dfile'] . '）' : '') . ($a['settings'] ? '：' . preg_replace('/\s+/u', ' ', $a['settings']) : '') . ($a['result'] ? '　結果：' . preg_replace('/\s+/u', ' ', $a['result']) : '');
    }
    $out[] = '';
    $out[] = '（このひな形は、取り込んだファイルの条件と解析の記録をそのまま並べたものです。カラム・温度プログラム・前処理など、書き出しのファイルに無い条件は書き足してください。）';
    return implode("\n", $out);
}
/** AI に実験方法の下書きを書かせる（条件と解析の記録だけを根拠に）。 */
function kb_ai_methods(array $s, string $lang): string
{
    if (KB_AI_URL === '') throw new RuntimeException('AI の設定（KB_AI_URL）がありません。');
    $dig = kb_sample_digest($s);
    if (!$dig['data']) throw new RuntimeException('データがまだありません。先にファイルを取り込んでください。');
    unset($dig['client'], $dig['findings']);
    foreach ($dig['data'] as &$d) unset($d['peaks_by_area'], $d['spectrum_peaks_with_line_candidates'], $d['elements']); unset($d);
    $sys = ($lang === 'en' ? 'You help a researcher write the "Experimental / Methods" section of a paper. Write in English, past tense, passive voice where natural.' : 'あなたは研究者が論文の「実験方法」の節を書くのを手伝う人です。日本語の論文の文体（である調・過去形）で書きます。')
         . "\n決まり:\n- 渡された JSON（装置・測定の条件・解析の記録）にある事実だけを書く。装置の型番・条件の数値・ソフトの名前と版は、そのまま写す。\n"
         . "- JSON に無い条件（カラム・温度プログラム・前処理・標準試料など）は作らない。足りない所は「［要記入：カラム］」のように角かっこで残す。\n"
         . "- 測定の結果（ピーク・化合物・元素の値）は書かない。方法だけを書く。\n"
         . "- 装置の種類ごとに段落を分ける。解析に使ったソフトは、版とあわせて書く。\n- 見出しや記号の飾りは使わない。300〜600字（英語なら150〜350語）。";
    $body = array('model' => KB_AI_MODEL, 'temperature' => 0.2, 'max_tokens' => 1400, 'messages' => array(
        array('role' => 'system', 'content' => $sys),
        array('role' => 'user', 'content' => "試料の測定条件と解析の記録:\n" . json_encode($dig, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT))));
    $ch = curl_init(KB_AI_URL);
    curl_setopt_array($ch, array(CURLOPT_POST => true, CURLOPT_POSTFIELDS => json_encode($body, JSON_UNESCAPED_UNICODE), CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 120, CURLOPT_CONNECTTIMEOUT => 10,
        CURLOPT_HTTPHEADER => array_values(array_filter(array('Content-Type: application/json', KB_AI_KEY !== '' ? 'Authorization: Bearer ' . KB_AI_KEY : '')))));
    $res = curl_exec($ch); $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE); $err = curl_error($ch); curl_close($ch);
    if ($res === false) throw new RuntimeException('AI につながりません：' . $err);
    $j = json_decode((string)$res, true); $txt = trim((string)($j['choices'][0]['message']['content'] ?? ''));
    if ($code >= 400 || $txt === '') throw new RuntimeException('AI から下書きが返りませんでした（HTTP ' . $code . '）。');
    return preg_replace('/^#+\s*|\*\*/m', '', $txt);
}
/** 試料の画面に出す「解析の記録」「実験方法」「補足資料」。 */
function kb_paper_cards(array $s, array $ds, ?string $mdraft): void
{
    $id = (int)$s['id']; $an = kb_analyses($id);
    echo '<div class="card noprint" id="analyses"><h2>解析の記録（' . count($an) . '件）</h2><p class="mut">機器のソフトやオープンソースのソフトで、このデータをどう解析したかを残します。ソフトの名前と版、設定や手順、結果のメモ。論文の実験方法や、半年後に聞かれたときの答えになります。</p>';
    if ($an) {
        echo '<div class="scroll-x"><table><tr><th>日付</th><th>ソフト・版</th><th>対象</th><th>設定・手順／結果</th><th></th></tr>';
        foreach ($an as $a) echo '<tr><td style="white-space:nowrap">' . h($a['done_on']) . '</td><td><b>' . h($a['software']) . '</b> ' . h($a['version']) . '</td><td>' . h($a['dfile'] ?: '試料全体') . '</td><td style="white-space:pre-wrap">' . h($a['settings']) . ($a['result'] ? "\n<span class=\"mut\">結果：</span>" . h($a['result']) : '') . '</td>'
            . '<td><form method="post" onsubmit="return confirm(\'この記録を消します。よろしいですか？\')">' . kb_csrf() . '<input type="hidden" name="act" value="an_del"><input type="hidden" name="an" value="' . (int)$a['id'] . '"><button class="btn gray sm">消す</button></form></td></tr>';
        echo '</table></div>';
    }
    echo '<details style="margin-top:10px"' . ($an ? '' : ' open') . '><summary><b>記録を足す</b></summary><form method="post">' . kb_csrf() . '<input type="hidden" name="act" value="an_add"><div class="grid3">'
       . '<div><label class="f">ソフト・方法の名前</label><input type="text" name="software" placeholder="例：GCMSsolution・chromConverter・XMapTools" required></div>'
       . '<div><label class="f">版</label><input type="text" name="version" placeholder="例：4.53・0.7.5"></div>'
       . '<div><label class="f">解析した日</label><input type="date" name="done_on" value="' . h(date('Y-m-d')) . '"></div></div>'
       . '<label class="f">対象のデータ</label><select name="dataset_id"><option value="0">試料全体</option>';
    foreach ($ds as $d) echo '<option value="' . (int)$d['id'] . '">' . h(kb_kind_name($d['kind']) . '：' . ($d['title'] ?: $d['file_name'])) . '</option>';
    echo '</select><label class="f">設定・手順</label><textarea name="settings" placeholder="例：ベースライン補正 なし。ピークの検出 しきい値 1000。NIST17 で類似度検索。"></textarea>'
       . '<label class="f">結果のメモ（任意）</label><textarea name="result" style="min-height:60px" placeholder="例：保持時間 12.3 分のピークを標準品と比べた。図は figures/fig2.svg。"></textarea>'
       . '<p style="margin-top:10px"><button class="btn sm">記録を足す</button></p></form></details></div>';

    $text = $mdraft ?? (string)($s['methods'] ?? '');
    echo '<div class="card noprint" id="methods"><h2>実験方法</h2><p class="mut">論文や報告書の「実験方法」の節です。「条件から書き出す」は、取り込んだファイルの条件（装置・加速電圧・倍率など）と解析の記録を並べたひな形を作ります。' . (KB_AI_URL !== '' ? '「AI に下書きを書かせる」は、同じ条件と記録だけを根拠に文章にします。ファイルに無い条件は「［要記入］」で残します。' : '') . '保存するのは人です。</p>'
       . '<form method="post">' . kb_csrf() . '<input type="hidden" name="act" value="methods"><textarea name="methods" style="min-height:180px"' . ($mdraft !== null ? ' autofocus' : '') . '>' . h($text) . '</textarea>'
       . '<p style="margin-top:10px;display:flex;gap:8px;flex-wrap:wrap"><button class="btn">実験方法を保存</button></form>';
    if ($ds) {
        echo '<form method="post">' . kb_csrf() . '<input type="hidden" name="act" value="methods_tpl"><button class="btn ghost">条件から書き出す</button></form>';
        if (KB_AI_URL !== '') echo '<form method="post" style="display:flex;gap:6px" onsubmit="this.querySelector(\'button\').disabled=true;this.querySelector(\'button\').textContent=\'AI が書いています…（30秒ほど）\'">' . kb_csrf() . '<input type="hidden" name="act" value="methods_ai"><select name="lang" style="width:auto"><option value="ja">日本語</option><option value="en">英語</option></select><button class="btn ghost">AI に下書きを書かせる</button></form>';
    }
    echo '</p></div>';
    if ($ds) echo '<div class="card noprint"><h2>論文の補足資料</h2><p class="mut">この試料の元のファイル・測定の条件・ピークと元素の表・図（SVG）・解析の記録・実験方法を、1つの zip にまとめます。ファイルごとの SHA-256 の一覧も入るので、データを公開するサイトや、投稿先の補足資料に出す元になります。依頼者・目的・所見は入れません。</p>'
        . '<p><a class="btn ghost" href="' . h(kb_u('pack', array('id' => $id))) . '">補足資料を zip で</a></p></div>';
}

/* ================= 補足資料の zip ================= */
/** 小さな zip の書き手（ZipArchive が無いサーバーでも動くように、deflate は gzdeflate で）。 */
final class KbZip
{
    private $fh; private int $off = 0; private array $cd = array(); private int $n = 0;
    public function __construct($fh) { $this->fh = $fh; }
    public function add(string $name, string $data): void
    {
        $name = str_replace('\\', '/', $name);
        $crc = crc32($data); $z = gzdeflate($data, 6); $method = 8;
        if ($z === false || strlen($z) >= strlen($data)) { $z = $data; $method = 0; }
        [$t, $d] = $this->dos();
        $h = pack('VvvvvvVVVvv', 0x04034b50, 20, 0x0800, $method, $t, $d, $crc, strlen($z), strlen($data), strlen($name), 0);
        fwrite($this->fh, $h . $name); fwrite($this->fh, $z);
        $this->cd[] = pack('VvvvvvvVVVvvvvvVV', 0x02014b50, 20, 20, 0x0800, $method, $t, $d, $crc, strlen($z), strlen($data), strlen($name), 0, 0, 0, 0, 0, $this->off) . $name;
        $this->off += strlen($h) + strlen($name) + strlen($z); $this->n++;
    }
    public function close(): void
    {
        $cd = implode('', $this->cd); fwrite($this->fh, $cd);
        fwrite($this->fh, pack('VvvvvVVv', 0x06054b50, 0, 0, $this->n, $this->n, strlen($cd), $this->off, 0));
    }
    private function dos(): array { $t = getdate(); return array(($t['hours'] << 11) | ($t['minutes'] << 5) | intdiv($t['seconds'], 2), (($t['year'] - 1980) << 9) | ($t['mon'] << 5) | $t['mday']); }
}
function kb_safe_name(string $s): string { $s = preg_replace('/[\\\\\/:*?"<>|\x00-\x1f]+/u', '_', $s); return trim(mb_substr((string)$s, 0, 120), ' .') ?: 'file'; }
function kb_page_pack(): void
{
    $s = kb_sample((int)($_GET['id'] ?? 0)); if (!$s) { kb_404(); return; }
    $db = kb_db(); $q = $db->prepare('SELECT * FROM datasets WHERE sample_id = ? ORDER BY id'); $q->execute(array($s['id'])); $ds = $q->fetchAll();
    $total = 0; foreach ($ds as $d) foreach (array('original', 'image') as $f) { $p = kb_dir() . '/files/' . $d['id'] . '/' . $f; if (is_file($p)) $total += filesize($p); }
    if ($total > 300 * 1048576) { http_response_code(413); header('Content-Type: text/plain; charset=utf-8'); echo '元のファイルが合わせて300MBを超えるので、zip にまとめられません。データを分けてください。'; return; }
    $files = array(); $manifest = array();
    $put = function (string $name, string $data) use (&$files, &$manifest) { $files[$name] = $data; $manifest[] = hash('sha256', $data) . '  ' . $name; };
    $meta = array('sample' => array('no' => $s['no'], 'name' => $s['name'], 'received' => $s['received']), 'datasets' => array(), 'analyses' => array(), 'generated_at' => date('c'), 'generator' => 'Kurage 分析データ台帳（kbunseki）');
    foreach ($ds as $d) {
        $dir = kb_dir() . '/files/' . $d['id'] . '/'; $base = $d['id'] . '_' . kb_safe_name((string)$d['file_name']);
        $x = array('id' => (int)$d['id'], 'kind' => kb_kind_name($d['kind']), 'format' => $d['format'], 'title' => (string)$d['title'], 'file' => $d['file_name'], 'image' => (string)$d['image_name'], 'acquired_at' => (string)$d['acquired_at'], 'conditions' => json_decode($d['meta'], true));
        if (is_file($dir . 'original')) { $put('data/' . $base, (string)file_get_contents($dir . 'original')); $x['original_in_zip'] = 'data/' . $base; }
        if (is_file($dir . 'image')) { $n = 'data/' . $d['id'] . '_' . kb_safe_name((string)$d['image_name']); $put($n, (string)file_get_contents($dir . 'image')); $x['image_in_zip'] = $n; }
        $t = fopen('php://temp', 'w+'); kb_table_csv($t, $d); rewind($t); $csv = (string)stream_get_contents($t); fclose($t);
        if (substr_count($csv, "\n") > 1) { $put('tables/' . $d['id'] . '_table.csv', $csv); $x['table_in_zip'] = 'tables/' . $d['id'] . '_table.csv'; }
        if (is_file($dir . 'series.json.gz')) {
            try { $o = kb_fig_opts(array('size' => 'single', 'pk' => 10)); $put('figures/' . $d['id'] . '.svg', '<?xml version="1.0" encoding="UTF-8"?>' . "\n" . kb_fig_svg(kb_fig_items(array((int)$d['id']), $o), $o)); $x['figure_in_zip'] = 'figures/' . $d['id'] . '.svg'; } catch (Throwable $e) { }
        }
        $meta['datasets'][] = $x;
    }
    foreach (kb_analyses((int)$s['id']) as $a) $meta['analyses'][] = array('done_on' => $a['done_on'], 'software' => $a['software'], 'version' => $a['version'], 'dataset_id' => $a['dataset_id'] !== null ? (int)$a['dataset_id'] : null, 'settings' => $a['settings'], 'result' => $a['result']);
    $put('metadata.json', json_encode($meta, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
    if (trim((string)($s['methods'] ?? '')) !== '') $put('methods.txt', "\xEF\xBB\xBF" . str_replace("\n", "\r\n", (string)$s['methods']) . "\r\n");
    $readme = '補足資料：' . $s['no'] . ' ' . $s['name'] . "\r\n作成：" . date('Y-m-d H:i') . '（Kurage 分析データ台帳）' . "\r\n\r\n"
        . "data/       機器が書き出した元のファイル（取り込んだときのまま）\r\n"
        . "tables/     ピークの表・元素の表（CSV・UTF-8）\r\n"
        . "figures/    クロマトグラム・スペクトルの図（SVG・幅85mm）\r\n"
        . "metadata.json  データごとの形式・測定日時・条件と、解析の記録\r\n"
        . (isset($files['methods.txt']) ? "methods.txt    実験方法\r\n" : '')
        . "SHA256SUMS.txt ファイルごとの SHA-256（sha256sum -c で確かめられる）\r\n\r\n"
        . "依頼者・分析の目的・所見は入れていません。化合物名はライブラリ検索の候補で、同定ではありません。\r\n公開する前に、元のファイルに社外に出せない情報（試料名・オペレーター名など）が入っていないかを確かめてください。\r\n";
    $put('README.txt', "\xEF\xBB\xBF" . $readme);
    $files['SHA256SUMS.txt'] = implode("\n", $manifest) . "\n";
    $root = kb_safe_name('supplementary_' . $s['no']);
    header('Content-Type: application/zip'); header("Content-Disposition: attachment; filename*=UTF-8''" . rawurlencode($root . '.zip')); header('X-Content-Type-Options: nosniff'); header('Cache-Control: no-store');
    $out = fopen('php://output', 'wb'); $z = new KbZip($out);
    foreach ($files as $n => $data) $z->add($root . '/' . $n, $data);
    $z->close(); fclose($out);
}
