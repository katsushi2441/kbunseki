<?php
/**
 * Kurage 分析データ台帳（kbunseki）
 *
 * 分析機器が書き出したファイル（GC-MS・SEM・EDS）を、依頼・試料ごとの台帳に取り込む。
 * クロマトグラム・マススペクトル・SEM の像と撮影条件・EDS のスペクトルと元素を1つの画面で見て、
 * 化合物名・元素で過去の試料を探し、報告書の形で印刷する。所見の下書きは AI が書き、決めるのは人。
 *
 *   ?p=            試料の一覧・検索
 *   ?p=sample&id=  試料（データの取り込み・所見・報告書）
 *   ?p=data&id=    データ1件（グラフ・ピーク・条件）
 *   ?p=find&q=     化合物名・元素・試料名で探す
 *   ?p=report&id=  報告書（印刷）
 *   ?p=compare / fig / figcsv / matrix / pack  論文・研究のための機能（kbunseki_paper.php）
 *
 * 置くもの: kbunseki.php / kbunseki_formats.php / kbunseki_paper.php / kbunseki_config.php（任意）/ kbunseki-mascot.png
 * データ : kbunseki_data/（SQLite と元のファイル。.htaccess で外から読めないようにする）
 * 必要  : PHP 8.1 以上・PDO SQLite・mbstring・GD・zlib
 *
 * MIT License / (c) 株式会社エクスブリッジ
 */
declare(strict_types=1);
date_default_timezone_set('Asia/Tokyo');
require __DIR__ . '/kbunseki_formats.php';
require __DIR__ . '/kbunseki_paper.php';
// 設定とデータは、URL で開かれた kbunseki.php の置き場に置く（リンクで置いたときも、その置き場）
define('KB_HOME', PHP_SAPI === 'cli' && !getenv('KB_WEB_TEST') ? __DIR__ : dirname((string)($_SERVER['SCRIPT_FILENAME'] ?? __FILE__)));
if (is_file(KB_HOME . '/kbunseki_config.php')) require KB_HOME . '/kbunseki_config.php';
function kb_def(string $k, $v): void { if (!defined($k)) define($k, $v); }
kb_def('KB_ORG_NAME', 'サンプル分析センター');   // 画面と報告書に出す会社・部署の名前
kb_def('KB_PASS', '');                            // 入る合言葉（空のままでは入れない。デモを除く）
kb_def('KB_DATA_DIR', KB_HOME . '/kbunseki_data');
kb_def('KB_DEMO', false);                         // デモ（訪問者ごとに別のデータを作り、2日で消す）
kb_def('KB_MAX_MB', 64);                          // 1ファイルの上限（MB）。php.ini の upload_max_filesize も合わせる
kb_def('KB_AI_URL', '');                          // 所見の下書きに使う AI（OpenAI 互換の /v1/chat/completions）。空なら AI のボタンを出さない
kb_def('KB_AI_KEY', '');
kb_def('KB_AI_MODEL', '');
kb_def('KB_API_TOKEN', '');                       // AI（MCP）の窓口の合言葉（空なら窓口は閉じている）
kb_def('KB_BRAND_COLOR', '#2f6fb3');
kb_def('KB_STATUSES', array('受付', '測定中', '報告済'));

/* ================= 共通 ================= */
function h($s): string { return htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8'); }
function kb_self(): string { return strtok((string)($_SERVER['REQUEST_URI'] ?? '/kbunseki.php'), '?'); }
function kb_u(string $p = '', array $q = array()): string { $q = ($p !== '' ? array('p' => $p) : array()) + $q; return kb_self() . ($q ? '?' . http_build_query($q) : ''); }
function kb_https(): bool { return isset($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off'; }
function kb_now(): string { return date('Y-m-d H:i:s'); }
function kb_kind_name(string $k): string { return array('gcms' => 'GC-MS', 'chrom' => 'GC・HPLC', 'sem' => 'SEM', 'eds' => 'EDS')[$k] ?? $k; }
function kb_fmt($v, int $d = 0): string { return $v === null || $v === '' ? '' : number_format((float)$v, $d); }

/** デモのときの、訪問者ごとの置き場の記号。 */
function kb_sandbox(): string
{
    static $id = null;
    if ($id !== null) return $id;
    $id = '';
    if (!KB_DEMO) return $id;
    $c = (string)($_COOKIE['kb_d'] ?? '');
    if (preg_match('/^[a-f0-9]{16}$/', $c) && is_dir(KB_DATA_DIR . '/demo/' . $c)) $id = $c;
    elseif (preg_match('/bot|crawl|spider|slurp|preview|fetch|curl|python|http|monitor/i', (string)($_SERVER['HTTP_USER_AGENT'] ?? 'bot'))) return $id = '0000000000000000';
    else $id = bin2hex(random_bytes(8));
    if ($id !== $c && PHP_SAPI !== 'cli') setcookie('kb_d', $id, array('expires' => time() + 86400 * 2, 'path' => dirname(kb_self()) . '/', 'secure' => kb_https(), 'httponly' => true, 'samesite' => 'Lax'));
    return $id;
}
function kb_dir(): string
{
    $d = KB_DATA_DIR . (KB_DEMO ? '/demo/' . kb_sandbox() : '');
    if (!is_dir($d)) {
        mkdir($d, 0700, true);
        if (!is_file(KB_DATA_DIR . '/.htaccess')) file_put_contents(KB_DATA_DIR . '/.htaccess', "Require all denied\n");
        if (KB_DEMO) kb_demo_sweep();
    }
    return $d;
}
function kb_rmtree(string $d): void
{
    foreach (glob($d . '/{,.}[!.,!..]*', GLOB_BRACE) ?: array() as $f) is_dir($f) ? kb_rmtree($f) : @unlink($f);
    @rmdir($d);
}
function kb_demo_sweep(): void
{
    foreach (glob(KB_DATA_DIR . '/demo/*', GLOB_ONLYDIR) ?: array() as $d) if (filemtime($d) < time() - 86400 * 2) kb_rmtree($d);
}
function kb_db(): PDO
{
    static $db = null;
    if ($db) return $db;
    $path = kb_dir() . '/kbunseki.sqlite'; $new = !is_file($path);
    $db = new PDO('sqlite:' . $path, null, null, array(PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC));
    $db->exec('PRAGMA journal_mode=' . (KB_DEMO ? 'DELETE' : 'WAL') . '; PRAGMA busy_timeout=5000; PRAGMA foreign_keys=ON;');
    $db->exec('CREATE TABLE IF NOT EXISTS samples (id INTEGER PRIMARY KEY AUTOINCREMENT, no TEXT NOT NULL, name TEXT NOT NULL, client TEXT, received TEXT, status TEXT NOT NULL, purpose TEXT, findings TEXT, created_at TEXT NOT NULL, updated_at TEXT NOT NULL)');
    $db->exec('CREATE TABLE IF NOT EXISTS datasets (id INTEGER PRIMARY KEY AUTOINCREMENT, sample_id INTEGER NOT NULL REFERENCES samples(id) ON DELETE CASCADE, kind TEXT NOT NULL, format TEXT NOT NULL, title TEXT, acquired_at TEXT, file_name TEXT NOT NULL, image_name TEXT, meta TEXT NOT NULL, created_at TEXT NOT NULL)');
    $db->exec('CREATE TABLE IF NOT EXISTS peaks (id INTEGER PRIMARY KEY AUTOINCREMENT, dataset_id INTEGER NOT NULL REFERENCES datasets(id) ON DELETE CASCADE, no INTEGER, rt REAL, rt_from REAL, rt_to REAL, area REAL, height REAL, area_pct REAL, name TEXT, cas TEXT, si REAL, base_peak REAL, energy REAL, candidates TEXT, spectrum TEXT, conc REAL, unit TEXT, note TEXT, ptype TEXT)');
    $db->exec('CREATE TABLE IF NOT EXISTS elements (id INTEGER PRIMARY KEY AUTOINCREMENT, dataset_id INTEGER NOT NULL REFERENCES datasets(id) ON DELETE CASCADE, element TEXT NOT NULL, line TEXT, mass_pct REAL, atom_pct REAL)');
    $db->exec('CREATE INDEX IF NOT EXISTS peaks_ds ON peaks(dataset_id); CREATE INDEX IF NOT EXISTS peaks_name ON peaks(name); CREATE INDEX IF NOT EXISTS el_ds ON elements(dataset_id); CREATE INDEX IF NOT EXISTS ds_sample ON datasets(sample_id)');
    kb_paper_schema($db);
    if ($new && KB_DEMO) kb_demo_seed($db);
    if (KB_DEMO) @touch(kb_dir());
    return $db;
}
function kb_files(int $ds): string { $d = kb_dir() . '/files/' . $ds; if (!is_dir($d)) mkdir($d, 0700, true); return $d; }
function kb_sample(int $id): ?array { $s = kb_db()->prepare('SELECT * FROM samples WHERE id = ?'); $s->execute(array($id)); return $s->fetch() ?: null; }
function kb_dataset(int $id): ?array { $s = kb_db()->prepare('SELECT * FROM datasets WHERE id = ?'); $s->execute(array($id)); return $s->fetch() ?: null; }
function kb_series(int $ds): ?array { $f = kb_dir() . '/files/' . $ds . '/series.json.gz'; return is_file($f) ? json_decode((string)gzdecode((string)file_get_contents($f)), true) : null; }
function kb_next_no(): string
{
    $p = date('Ymd') . '-'; $s = kb_db()->prepare('SELECT no FROM samples WHERE no LIKE ? ORDER BY no DESC LIMIT 1'); $s->execute(array($p . '%'));
    $last = (string)($s->fetchColumn() ?: ''); return $p . sprintf('%02d', (int)substr($last, strlen($p)) + 1);
}

/* ================= 取り込み ================= */
/**
 * 1回の送信で来たファイルをまとめて取り込む。SEM の条件の .txt と同じ名前の画像は組にする。
 * 戻り値: [取り込んだ件数, [エラー…]]
 */
function kb_import(int $sample_id, array $files): array
{
    $imgs = array(); $rest = array(); $errs = array(); $n = 0;
    foreach ($files as $f) {
        $ext = strtolower(pathinfo($f['name'], PATHINFO_EXTENSION));
        if (in_array($ext, array('bmp', 'tif', 'tiff', 'jpg', 'jpeg', 'png', 'gif'), true)) $imgs[strtolower(pathinfo($f['name'], PATHINFO_FILENAME))] = $f; else $rest[] = $f;
    }
    $used = array();
    foreach ($rest as $f) {
        try {
            $raw = (string)file_get_contents($f['tmp']);
            $r = kb_parse($f['name'], $raw);
            if (isset($r['multi'])) {   // バッチの書き出し（1つのファイルに何本も）は1本ずつのデータにする
                foreach ($r['multi'] as $k => $one) { kb_store($sample_id, $f['name'] . ' #' . ($k + 1), $k === 0 ? $raw : '', $one, null); $n++; }
                continue;
            }
            $img = null;
            if ($r['kind'] === 'sem') {
                $base = strtolower(pathinfo($f['name'], PATHINFO_FILENAME)); $named = strtolower(pathinfo((string)($r['image_name'] ?? ''), PATHINFO_FILENAME));
                foreach (array($base, $named) as $k) if ($k !== '' && isset($imgs[$k])) { $img = $imgs[$k]; $used[$k] = true; break; }
            }
            kb_store($sample_id, $f['name'], $raw, $r, $img);
            $n++;
        } catch (Throwable $e) { $errs[] = $f['name'] . '：' . $e->getMessage(); }
    }
    foreach ($imgs as $k => $f) {   // 条件の .txt が無い画像は、画像だけのデータにする
        if (isset($used[$k])) continue;
        try { kb_store($sample_id, $f['name'], '', array('kind' => 'sem', 'format' => '画像のみ（条件のファイルなし）', 'meta' => array(), 'series' => null, 'peaks' => array(), 'title' => $f['name'], 'acquired_at' => ''), $f); $n++; }
        catch (Throwable $e) { $errs[] = $f['name'] . '：' . $e->getMessage(); }
    }
    kb_db()->prepare('UPDATE samples SET updated_at = ?, status = CASE status WHEN ? THEN ? ELSE status END WHERE id = ?')->execute(array(kb_now(), KB_STATUSES[0], KB_STATUSES[1], $sample_id));
    return array($n, $errs);
}
function kb_store(int $sample_id, string $name, string $raw, array $r, ?array $img): int
{
    $db = kb_db(); $db->beginTransaction();
    try {
        $db->prepare('INSERT INTO datasets (sample_id, kind, format, title, acquired_at, file_name, image_name, meta, created_at) VALUES (?,?,?,?,?,?,?,?,?)')
           ->execute(array($sample_id, $r['kind'], $r['format'], mb_substr((string)($r['title'] ?? ''), 0, 200), (string)($r['acquired_at'] ?? ''), $name, $img['name'] ?? null, json_encode($r['meta'], JSON_UNESCAPED_UNICODE), kb_now()));
        $id = (int)$db->lastInsertId(); $dir = kb_files($id);
        $ins = $db->prepare('INSERT INTO peaks (dataset_id, no, rt, rt_from, rt_to, area, height, area_pct, name, cas, si, base_peak, energy, candidates, spectrum, conc, unit, note, ptype) VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)');
        foreach (array_values($r['peaks'] ?? array()) as $i => $p) {
            $ins->execute(array($id, $p['no'] ?? $i + 1, $p['rt'] ?? null, $p['rt_from'] ?? null, $p['rt_to'] ?? null, $p['area'] ?? null, $p['height'] ?? null, $p['area_pct'] ?? null,
                $p['name'] ?? null, $p['cas'] ?? null, $p['si'] ?? null, $p['base_peak'] ?? null, $p['energy'] ?? null,
                isset($p['candidates']) ? implode(' / ', $p['candidates']) : null, isset($p['spectrum']) ? json_encode($p['spectrum']) : null,
                $p['conc'] ?? null, ($p['unit'] ?? '') !== '' ? $p['unit'] : null, ($p['note'] ?? '') !== '' ? $p['note'] : null, !empty($p['type']) ? '定量:' . $p['type'] : null));
        }
        $el = $db->prepare('INSERT INTO elements (dataset_id, element, line, mass_pct, atom_pct) VALUES (?,?,?,?,?)');
        foreach ($r['elements'] ?? array() as $e) $el->execute(array($id, $e['element'], $e['line'] ?? '', $e['mass_pct'], $e['atom_pct']));
        if ($raw !== '') file_put_contents($dir . '/original', $raw);
        if (!empty($r['series'])) file_put_contents($dir . '/series.json.gz', gzencode(json_encode($r['series']), 6));
        if ($img) {
            copy($img['tmp'], $dir . '/image');
            $gd = kb_image_open($dir . '/image', $img['name']);
            if ($gd) {
                $w = imagesx($gd); $s = $w > 1600 ? imagescale($gd, 1600) : $gd; imagejpeg($s, $dir . '/preview.jpg', 88);
                // 条件の画素数（$CM_FULL_SIZE）と保存した画像の幅が違うときは、1画素の長さを画像の幅に合わせて直す
                $m = $r['meta'];
                if (isset($m['1画素の長さ'], $m['画素数']) && preg_match('/^(\d+)/', (string)$m['画素数'], $fw) && (int)$fw[1] > 0 && (int)$fw[1] !== $w) {
                    $m['1画素の長さ'] = rtrim(rtrim(sprintf('%.4f', (float)$m['1画素の長さ'] * (int)$fw[1] / $w), '0'), '.') . ' µm（保存した画像 ' . $w . '×' . imagesy($gd) . ' に合わせて換算）';
                    $db->prepare('UPDATE datasets SET meta = ? WHERE id = ?')->execute(array(json_encode($m, JSON_UNESCAPED_UNICODE), $id));
                }
            }
        }
        $db->commit();
        return $id;
    } catch (Throwable $e) { $db->rollBack(); throw $e; }
}
/** 画像を GD で開く。TIFF は GD が読めないので、無圧縮・PackBits の TIFF を自前で読む。 */
function kb_image_open(string $path, string $name)
{
    $ext = strtolower(pathinfo($name, PATHINFO_EXTENSION));
    if ($ext === 'tif' || $ext === 'tiff') return kb_tiff_gd((string)file_get_contents($path));
    return @imagecreatefromstring((string)file_get_contents($path)) ?: (function_exists('imagecreatefrombmp') ? @imagecreatefrombmp($path) : false);
}

/* ================= AI（所見の下書き）================= */
/** 試料のデータを、AI に渡す要約の文にする（数字はデータベースにあるものだけ）。MCP でも使う。 */
function kb_sample_digest(array $s): array
{
    $db = kb_db(); $out = array('no' => $s['no'], 'name' => $s['name'], 'client' => (string)$s['client'], 'received' => (string)$s['received'], 'status' => $s['status'], 'purpose' => (string)$s['purpose'], 'findings' => (string)$s['findings'], 'methods' => (string)($s['methods'] ?? ''), 'analyses' => array(), 'data' => array());
    foreach (kb_analyses((int)$s['id']) as $a) $out['analyses'][] = array_filter(array('done_on' => $a['done_on'], 'software' => $a['software'], 'version' => $a['version'], 'data_file' => $a['dfile'], 'settings' => $a['settings'], 'result' => $a['result']), fn($v) => $v !== null && $v !== '');
    $q = $db->prepare('SELECT * FROM datasets WHERE sample_id = ? ORDER BY id'); $q->execute(array($s['id']));
    foreach ($q->fetchAll() as $d) {
        $x = array('id' => (int)$d['id'], 'kind' => kb_kind_name($d['kind']), 'format' => $d['format'], 'file' => $d['file_name'], 'acquired_at' => (string)$d['acquired_at'], 'conditions' => json_decode($d['meta'], true));
        if ($d['kind'] === 'gcms' || $d['kind'] === 'chrom') {
            $p = $db->prepare('SELECT no, rt, area_pct, name, cas, si, conc, unit, note FROM peaks WHERE dataset_id = ? ORDER BY area DESC LIMIT 20'); $p->execute(array($d['id']));
            $x['peaks_by_area'] = array_map(fn($r) => array_filter(array('rt_min' => $r['rt'], 'area_pct' => $r['area_pct'], 'name' => $r['name'] ?: '（名前なし）', 'cas' => $r['cas'], 'si' => $r['si'], 'conc' => $r['conc'] !== null ? $r['conc'] . ' ' . $r['unit'] : null, 'note' => $r['note']), fn($v) => $v !== null && $v !== ''), $p->fetchAll());
        } elseif ($d['kind'] === 'eds') {
            $e = $db->prepare('SELECT element, line, mass_pct, atom_pct FROM elements WHERE dataset_id = ? ORDER BY mass_pct DESC'); $e->execute(array($d['id']));
            $x['elements'] = $e->fetchAll();
            $p = $db->prepare('SELECT energy, height, candidates FROM peaks WHERE dataset_id = ? ORDER BY height DESC LIMIT 6'); $p->execute(array($d['id']));
            $x['spectrum_peaks_with_line_candidates'] = $p->fetchAll();
        }
        $out['data'][] = $x;
    }
    return $out;
}
function kb_ai_draft(array $s): string
{
    if (KB_AI_URL === '') throw new RuntimeException('AI の設定（KB_AI_URL）がありません。');
    $dig = kb_sample_digest($s);
    if (!$dig['data']) throw new RuntimeException('データがまだありません。先にファイルを取り込んでください。');
    $sys = 'あなたは分析会社の報告書を手伝う人です。渡されたデータ（JSON）だけを根拠に、報告書の「所見」の下書きを日本語で書きます。'
         . "決まり:\n- 数字・化合物名・元素はデータにあるものだけを書く。データに無いものを足さない。\n"
         . "- GC-MS の化合物名は、ライブラリ検索の候補（類似度 si があればその値も）として書き、同定と言い切らない。名前が無いピークは「保持時間◯分のピーク（未同定）」と書く。\n"
         . "- EDS の線の候補は、重なる線がある（例: S Kα と Mo Lα と Pb Mα）ので、候補として書く。定量値があるときはそちらを使う。\n"
         . "- 保持時間・面積%・SI は、表の行の値をそのまま書く。別の行の値と組み合わせない。\n"
         . "- EDS は大きい山の上位だけを書き、線の候補を全部並べない。\n"
         . "- SEM は撮影の条件（倍率・加速電圧）を書くだけで、像の中身は推測しない。\n"
         . "- 最後に「確かめてほしいこと」を箇条書きで2〜4個書く（追加の測定・標準品での確認など）。\n- 400〜700字。見出しや記号の飾りは使わない。";
    $body = array('model' => KB_AI_MODEL, 'temperature' => 0.2, 'max_tokens' => 1200, 'messages' => array(
        array('role' => 'system', 'content' => $sys),
        array('role' => 'user', 'content' => "試料のデータ:\n" . json_encode($dig, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT))));
    $ch = curl_init(KB_AI_URL);
    curl_setopt_array($ch, array(CURLOPT_POST => true, CURLOPT_POSTFIELDS => json_encode($body, JSON_UNESCAPED_UNICODE), CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 120, CURLOPT_CONNECTTIMEOUT => 10,
        CURLOPT_HTTPHEADER => array_values(array_filter(array('Content-Type: application/json', KB_AI_KEY !== '' ? 'Authorization: Bearer ' . KB_AI_KEY : '')))));
    $res = curl_exec($ch); $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE); $err = curl_error($ch); curl_close($ch);
    if ($res === false) throw new RuntimeException('AI につながりません：' . $err);
    $j = json_decode((string)$res, true);
    $txt = trim((string)($j['choices'][0]['message']['content'] ?? ''));
    if ($code >= 400 || $txt === '') throw new RuntimeException('AI から下書きが返りませんでした（HTTP ' . $code . '）。');
    return preg_replace('/^#+\s*|\*\*/m', '', $txt);
}

/* ================= 画面の共通部品 ================= */
function kb_head(string $title): void
{
    header('Content-Type: text/html; charset=utf-8'); header('X-Robots-Tag: noindex'); header('Cache-Control: no-store');
    $c = h(KB_BRAND_COLOR);
    echo '<!doctype html><html lang="ja"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1,viewport-fit=cover">'
       . '<meta name="robots" content="noindex"><meta name="color-scheme" content="light only"><meta name="theme-color" content="' . $c . '"><title>' . h($title) . '</title><style>'
       . ':root{--b:' . $c . ';--bd:#1d4f86;--ink:#14202e;--mut:#5d6b7a;--line:#dbe3ec;--paper:#f3f6fa;--ng:#c62828;--ok:#0a8f5b;--soft:#e8f0fa}'
       . '*{box-sizing:border-box}html,body{overflow-x:hidden;max-width:100%}'
       . 'body{margin:0;background:var(--paper);color:var(--ink);font-family:-apple-system,BlinkMacSystemFont,"Segoe UI","Hiragino Sans","Noto Sans JP",Meiryo,sans-serif;line-height:1.7;-webkit-text-size-adjust:100%}'
       . 'img{max-width:100%}.wrap{max-width:1080px;margin:0 auto;padding:14px}'
       . 'header.top{background:#fff;border-bottom:3px solid var(--b)}header.top .wrap{display:flex;align-items:center;gap:10px;padding:9px 14px;flex-wrap:wrap}'
       . 'a.brand{display:flex;align-items:center;gap:8px;color:var(--ink);text-decoration:none;font-weight:900;font-size:17px;min-width:0}a.brand img{width:32px;height:36px;object-fit:contain;flex:0 0 auto}a.brand small{display:block;font-size:11px;font-weight:400;color:var(--mut);line-height:1.2}'
       . 'nav.tabs{display:flex;gap:6px;flex-wrap:wrap;margin-left:auto;align-items:center}nav.tabs a{font-size:13px;padding:5px 11px;border:1px solid var(--line);border-radius:99px;text-decoration:none;color:var(--mut);background:#fff;white-space:nowrap}nav.tabs a.on{border-color:var(--b);color:var(--bd);font-weight:800}'
       . 'form.find{display:flex;gap:6px;min-width:0}form.find input{width:220px;max-width:46vw;font-size:14px;padding:6px 10px;border-radius:99px}'
       . '.card{background:#fff;border:1px solid var(--line);border-radius:16px;padding:16px;margin:12px 0;min-width:0}'
       . 'h1{font-size:21px;margin:2px 0 8px;line-height:1.4;word-break:break-word}h2{font-size:16.5px;margin:0 0 8px}h3{font-size:15px;margin:12px 0 6px}p{margin:0 0 8px}.mut{color:var(--mut);font-size:13.5px}'
       . '.btn{display:inline-flex;align-items:center;justify-content:center;gap:6px;background:var(--b);color:#fff;border:0;border-radius:12px;padding:11px 18px;font-size:15px;font-weight:800;cursor:pointer;text-decoration:none;font-family:inherit;-webkit-appearance:none}'
       . '.btn.ghost{background:#fff;color:var(--bd);border:2px solid var(--b)}.btn.gray{background:#fff;color:var(--mut);border:2px solid #b9c7d2}.btn.sm{font-size:13px;padding:6px 12px;border-radius:9px}.btn[disabled]{opacity:.5}'
       . '.tag{display:inline-block;border-radius:99px;padding:1px 10px;font-size:12px;font-weight:800;white-space:nowrap;border:1px solid var(--line);background:#fff;color:var(--mut)}.tag.gcms{background:#e8f0fa;color:#1d4f86;border-color:#b9cfe8}.tag.sem{background:#efeaf8;color:#4b2f86;border-color:#cdbfe8}.tag.eds{background:#e7f6ee;color:#0a5c3b;border-color:#a9d9bf}.tag.chrom{background:#fff1e6;color:#8a4300;border-color:#efc8a6}'
       . '.st{font-weight:800;font-size:12px;border-radius:6px;padding:1px 8px;white-space:nowrap}.st.s0{background:#fff4d6;color:#7a5500}.st.s1{background:#e8f0fa;color:#1d4f86}.st.s2{background:#e7f6ee;color:#0a5c3b}'
       . 'input[type=text],input[type=password],input[type=date],input[type=search],select,textarea{width:100%;font-size:16px;font-family:inherit;border:2px solid var(--line);border-radius:11px;padding:9px 12px;background:#fff;color:var(--ink)}textarea{min-height:90px;line-height:1.7}'
       . 'label.f{display:block;font-size:13.5px;font-weight:800;margin:10px 0 4px}'
       . '.grid2{display:grid;grid-template-columns:minmax(0,1fr) minmax(0,1fr);gap:12px}.grid2>*{min-width:0}.grid3{display:grid;grid-template-columns:repeat(3,minmax(0,1fr));gap:10px}.grid3>*{min-width:0}'
       . '.scroll-x{overflow-x:auto;-webkit-overflow-scrolling:touch;max-width:100%}table{border-collapse:collapse;width:100%;font-size:13.5px}th,td{border-bottom:1px solid var(--line);padding:7px 9px;text-align:left;vertical-align:top;word-break:break-word}th{background:#f1f5fa;white-space:nowrap;font-size:12.5px}td.n,th.n{text-align:right;font-variant-numeric:tabular-nums;white-space:nowrap}'
       . 'tr.pk{cursor:pointer}tr.pk:hover td{background:#f6f9fd}tr.pk.on td{background:var(--soft)}'
       . 'dl.meta{display:grid;grid-template-columns:max-content minmax(0,1fr);gap:3px 14px;margin:0;font-size:13.5px}dl.meta dt{color:var(--mut)}dl.meta dd{margin:0;word-break:break-word}'
       . '.ds{display:grid;grid-template-columns:200px minmax(0,1fr);gap:14px;padding:12px 0;border-bottom:1px solid var(--line);text-decoration:none;color:var(--ink)}.ds:last-child{border-bottom:0}.ds .th{background:#f7f9fc;border:1px solid var(--line);border-radius:10px;height:110px;display:flex;align-items:center;justify-content:center;overflow:hidden}.ds .th img{width:100%;height:100%;object-fit:cover}.ds .th svg{width:100%;height:100%}'
       . '.sm-row{display:flex;gap:12px;align-items:center;padding:11px 4px;border-bottom:1px solid var(--line);text-decoration:none;color:var(--ink)}.sm-row:last-child{border-bottom:0}.sm-row>div{flex:1;min-width:0}.sm-row b{display:block;font-size:15px;word-break:break-word}'
       . '.chart{position:relative;background:#fff;border:1px solid var(--line);border-radius:12px;touch-action:none}.chart canvas{display:block;width:100%;height:340px}.chart .rd{position:absolute;right:10px;top:6px;font-size:12px;color:var(--mut);background:rgba(255,255,255,.85);padding:0 6px;border-radius:6px;pointer-events:none}'
       . '.drop{border:2px dashed #9db6d6;border-radius:14px;padding:18px;text-align:center;background:#f7faff}.drop.on{background:var(--soft);border-color:var(--b)}'
       . '.demo{background:#fff8e6;border:1px solid #e3b440;color:#6b4d00;border-radius:10px;padding:8px 12px;font-size:13px;margin:10px 0}.err{background:#fdeaea;border:1px solid #eab6b6;color:#8a2f2f;border-radius:10px;padding:8px 12px;font-size:14px;margin:10px 0}.ok-msg{background:#e7f6ee;border:1px solid #9ed3b6;color:#0a5c3b;border-radius:10px;padding:8px 12px;font-size:14px;margin:10px 0}'
       . '.semimg{position:relative;display:inline-block;max-width:100%}.semimg img{display:block;border-radius:8px;border:1px solid var(--line)}'
       . '[hidden]{display:none!important}footer{text-align:center;font-size:12px;color:var(--mut);padding:14px 0 calc(26px + env(safe-area-inset-bottom))}footer a{color:var(--mut)}'
       . '@media(max-width:700px){.grid2,.grid3{grid-template-columns:minmax(0,1fr)}.ds{grid-template-columns:minmax(0,1fr)}.ds .th{height:130px}nav.tabs{margin-left:0;width:100%}form.find{width:100%}form.find input{width:100%;max-width:none}.chart canvas{height:260px}}'
       . '@media print{header.top,.noprint,footer,.demo{display:none!important}body{background:#fff}.card{border:0;padding:0;margin:0 0 10px}.wrap{max-width:none;padding:0}.rep-block{break-inside:avoid}}'
       . '</style></head><body>';
}
function kb_top(string $on = ''): void
{
    $tabs = array('' => '試料', 'compounds' => '化合物・元素', 'compare' => '重ねて比べる', 'matrix' => '量の表', 'new' => '試料を登録');
    echo '<header class="top"><div class="wrap"><a class="brand" href="' . h(kb_u()) . '"><img src="kbunseki-mascot.png" width="32" height="36" alt="Kurage"><span>Kurage 分析データ台帳<small>' . h(KB_ORG_NAME) . '</small></span></a><nav class="tabs">';
    foreach ($tabs as $p => $t) echo '<a class="' . ($p === $on ? 'on' : '') . '" href="' . h(kb_u($p)) . '">' . h($t) . '</a>';
    echo '<form class="find" method="get" action="' . h(kb_self()) . '"><input type="hidden" name="p" value="find"><input type="search" name="q" placeholder="化合物名・元素・試料名で探す" value="' . h($on === 'find' ? (string)($_GET['q'] ?? '') : '') . '"></form>';
    echo '</nav></div></header><div class="wrap">';
    if (KB_DEMO) echo '<div class="demo">これはデモです。入っているのは見本のデータで、あなた専用です（ほかの人には見えません）。2日たつと消えます。手元の分析データのファイルを入れて試すこともできます。</div>';
}
function kb_foot(): void
{
    echo '</div><footer>Kurage 分析データ台帳';
    if (KB_DEMO) echo '<p style="margin:6px 0">これはデモです。<a href="./#ref=kbunseki-demo-foot">製品の説明を見る</a></p><script src="https://kurage.exbridge.jp/partner-bar.js" defer></script>';
    echo '</footer></body></html>';
}
function kb_csrf(): string { if (empty($_SESSION['kb_csrf'])) $_SESSION['kb_csrf'] = bin2hex(random_bytes(16)); return '<input type="hidden" name="csrf" value="' . h($_SESSION['kb_csrf']) . '">'; }
function kb_csrf_ok(): bool { return isset($_SESSION['kb_csrf'], $_POST['csrf']) && hash_equals((string)$_SESSION['kb_csrf'], (string)$_POST['csrf']); }
// ログインの印は、置いたフォルダと合言葉から作る（同じホストに複数置いても混ざらない・合言葉を変えると入り直し）
function kb_fp(): string { return hash('sha256', __DIR__ . "\0" . (string)KB_PASS); }
function kb_in(): bool { return KB_DEMO || (isset($_SESSION['kb_in']) && hash_equals(kb_fp(), (string)$_SESSION['kb_in'])); }
function kb_status_tag(string $s): string { $i = array_search($s, KB_STATUSES, true); return '<span class="st s' . (int)$i . '">' . h($s) . '</span>'; }

/** 小さな折れ線（一覧・報告書用）。SVG を返す。 */
function kb_svg_line(array $x, array $y, int $w = 600, int $hh = 160, array $marks = array(), bool $axis = false): string
{
    $n = count($y); if ($n < 2) return '';
    [$x, $y] = kb_decimate($x, $y, $w * 2);
    $x0 = min($x); $x1 = max($x); $y0 = min(0, min($y)); $y1 = max($y) ?: 1;
    $pl = $axis ? 46 : 2; $pb = $axis ? 22 : 2; $pw = $w - $pl - 6; $ph = $hh - $pb - 8;
    $sx = fn($v) => $pl + ($v - $x0) / (($x1 - $x0) ?: 1) * $pw; $sy = fn($v) => 6 + $ph - ($v - $y0) / (($y1 - $y0) ?: 1) * $ph;
    $pts = array(); foreach ($x as $i => $v) $pts[] = round($sx($v), 1) . ',' . round($sy($y[$i]), 1);
    $o = '<svg viewBox="0 0 ' . $w . ' ' . $hh . '" xmlns="http://www.w3.org/2000/svg" preserveAspectRatio="none" role="img">';
    if ($axis) {
        $o .= '<line x1="' . $pl . '" y1="' . (6 + $ph) . '" x2="' . ($pl + $pw) . '" y2="' . (6 + $ph) . '" stroke="#9aa7b4"/>';
        foreach (kb_ticks($x0, $x1, 8) as $t) $o .= '<text x="' . round($sx($t), 1) . '" y="' . ($hh - 6) . '" font-size="10" text-anchor="middle" fill="#5d6b7a">' . h(rtrim(rtrim(sprintf('%.2f', $t), '0'), '.')) . '</text>';
    }
    $o .= '<polyline fill="none" stroke="' . h(KB_BRAND_COLOR) . '" stroke-width="1.1" points="' . implode(' ', $pts) . '"/>';
    foreach ($marks as $m) if (isset($m[0], $m[1])) $o .= '<text x="' . round($sx($m[0]), 1) . '" y="' . max(10, round($sy($m[1]) - 4, 1)) . '" font-size="9.5" text-anchor="middle" fill="#14202e">' . h($m[2] ?? '') . '</text>';
    return $o . '</svg>';
}
/** 点が多すぎるときに、区間ごとの最大・最小を残して間引く（山を消さない）。 */
function kb_decimate(array $x, array $y, int $target): array
{
    $n = count($y); if ($n <= $target) return array($x, $y);
    $b = (int)ceil($n / ($target / 2)); $ox = array(); $oy = array();
    for ($i = 0; $i < $n; $i += $b) {
        $lo = $hi = $i; for ($j = $i; $j < min($n, $i + $b); $j++) { if ($y[$j] < $y[$lo]) $lo = $j; if ($y[$j] > $y[$hi]) $hi = $j; }
        foreach ($lo < $hi ? array($lo, $hi) : array($hi, $lo) as $k) { $ox[] = $x[$k]; $oy[] = $y[$k]; }
    }
    return array($ox, $oy);
}
function kb_ticks(float $a, float $b, int $n): array
{
    $span = $b - $a; if ($span <= 0) return array($a);
    $step = pow(10, floor(log10($span / $n))); foreach (array(1, 2, 5, 10) as $m) if ($span / ($step * $m) <= $n) { $step *= $m; break; }
    $out = array(); for ($t = ceil($a / $step) * $step; $t <= $b + 1e-9; $t += $step) $out[] = round($t, 6);
    return $out;
}
function kb_thumb(array $d): string
{
    if ($d['kind'] === 'sem' && is_file(kb_dir() . '/files/' . $d['id'] . '/preview.jpg')) return '<img src="' . h(kb_u('img', array('id' => $d['id']))) . '" alt="" loading="lazy">';
    $s = kb_series((int)$d['id']);
    if ($s) return kb_svg_line($s['x'], $s['y'], 400, 110);
    if ($d['kind'] === 'eds') {
        $q = kb_db()->prepare('SELECT element, mass_pct FROM elements WHERE dataset_id = ? ORDER BY mass_pct DESC LIMIT 4'); $q->execute(array($d['id']));
        return '<div style="font-size:13px;text-align:center;padding:6px">' . implode('<br>', array_map(fn($r) => '<b>' . h($r['element']) . '</b> ' . h(kb_fmt($r['mass_pct'], 1)) . ' mass%', $q->fetchAll())) . '</div>';
    }
    return '<span class="mut">（グラフなし）</span>';
}
function kb_meta_dl(array $m): string
{
    if (!$m) return '<p class="mut">条件の情報はありません。</p>';
    $o = '<dl class="meta">'; foreach ($m as $k => $v) $o .= '<dt>' . h($k) . '</dt><dd>' . h(is_array($v) ? implode(' ', $v) : $v) . '</dd>'; return $o . '</dl>';
}

/* ================= 入口 ================= */
if (PHP_SAPI !== 'cli' || getenv('KB_WEB_TEST')) {
    session_name('kbunseki_' . substr(hash('sha256', __DIR__), 0, 12)); session_start();
    $p = (string)($_GET['p'] ?? '');
    if (($_GET['api'] ?? '') === 'mcp') { kb_api_mcp(); exit; }
    if ($p === 'login' || !kb_in()) { kb_page_login(); exit; }
    switch ($p) {
        case 'new': kb_page_edit(0); break;
        case 'edit': kb_page_edit((int)($_GET['id'] ?? 0)); break;
        case 'sample': kb_page_sample(); break;
        case 'data': kb_page_data(); break;
        case 'img': kb_page_img(); break;
        case 'dl': kb_page_dl(); break;
        case 'csv': kb_page_csv(); break;
        case 'find': kb_page_find(); break;
        case 'compounds': kb_page_compounds(); break;
        case 'report': kb_page_report(); break;
        case 'compare': kb_page_compare(); break;
        case 'fig': kb_page_fig(); break;
        case 'figcsv': kb_page_figcsv(); break;
        case 'matrix': kb_page_matrix(); break;
        case 'pack': kb_page_pack(); break;
        case 'logout': $_SESSION = array(); header('Location: ' . kb_u()); break;
        default: kb_page_home();
    }
}

/* ================= 画面 ================= */
function kb_page_login(): void
{
    $err = '';
    if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
        if (KB_PASS !== '' && hash_equals((string)KB_PASS, (string)($_POST['pass'] ?? ''))) { session_regenerate_id(true); $_SESSION['kb_in'] = kb_fp(); header('Location: ' . kb_u()); return; }
        $err = KB_PASS === '' ? '合言葉（KB_PASS）が設定されていません。kbunseki_config.php に書いてください。' : '合言葉が違います。';
        usleep(600000);
    }
    kb_head('ログイン｜Kurage 分析データ台帳'); kb_top('login');
    echo '<div class="card" style="max-width:420px;margin:30px auto"><h1>ログイン</h1>' . ($err ? '<div class="err">' . h($err) . '</div>' : '')
       . '<form method="post"><label class="f">合言葉</label><input type="password" name="pass" autocomplete="current-password" autofocus><p style="margin-top:12px"><button class="btn">入る</button></p></form></div>';
    kb_foot();
}

function kb_page_home(): void
{
    $db = kb_db(); $st = (string)($_GET['st'] ?? '');
    $sql = 'SELECT s.*, (SELECT COUNT(*) FROM datasets d WHERE d.sample_id = s.id) n, (SELECT GROUP_CONCAT(DISTINCT kind) FROM datasets d WHERE d.sample_id = s.id) kinds FROM samples s';
    $args = array(); if ($st !== '' && in_array($st, KB_STATUSES, true)) { $sql .= ' WHERE status = ?'; $args[] = $st; }
    $q = $db->prepare($sql . ' ORDER BY s.received DESC, s.id DESC LIMIT 300'); $q->execute($args); $rows = $q->fetchAll();
    $cnt = array(); foreach ($db->query('SELECT status, COUNT(*) c FROM samples GROUP BY status') as $r) $cnt[$r['status']] = (int)$r['c'];
    kb_head('試料｜Kurage 分析データ台帳'); kb_top('');
    echo '<div class="card"><div style="display:flex;gap:10px;align-items:center;flex-wrap:wrap"><h1 style="margin:0">試料</h1><span style="flex:1"></span><a class="btn" href="' . h(kb_u('new')) . '">＋ 試料を登録</a></div>';
    echo '<p class="mut" style="margin-top:8px">';
    echo '<a href="' . h(kb_u()) . '"' . ($st === '' ? ' style="font-weight:800"' : '') . '>すべて（' . array_sum($cnt) . '）</a>';
    foreach (KB_STATUSES as $s) echo '　<a href="' . h(kb_u('', array('st' => $s))) . '"' . ($st === $s ? ' style="font-weight:800"' : '') . '>' . h($s) . '（' . ($cnt[$s] ?? 0) . '）</a>';
    echo '</p>';
    if (!$rows) echo '<p class="mut">まだ試料がありません。「試料を登録」から始めてください。</p>';
    foreach ($rows as $r) {
        echo '<a class="sm-row" href="' . h(kb_u('sample', array('id' => $r['id']))) . '"><div><b>' . h($r['name']) . '</b><span class="mut">' . h($r['no']) . ($r['client'] ? '・' . h($r['client']) : '') . ($r['received'] ? '・受付 ' . h($r['received']) : '') . '</span></div>';
        foreach (array_filter(explode(',', (string)$r['kinds'])) as $k) echo '<span class="tag ' . h($k) . '">' . h(kb_kind_name($k)) . '</span>';
        echo '<span class="mut">' . (int)$r['n'] . '件</span>' . kb_status_tag($r['status']) . '</a>';
    }
    echo '</div>';
    kb_foot();
}

function kb_page_edit(int $id): void
{
    $s = $id ? kb_sample($id) : null; if ($id && !$s) { kb_404(); return; }
    $err = '';
    if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
        $v = array_map(fn($k) => trim((string)($_POST[$k] ?? '')), array('no' => 'no', 'name' => 'name', 'client' => 'client', 'received' => 'received', 'status' => 'status', 'purpose' => 'purpose'));
        if (!kb_csrf_ok()) $err = '画面を開き直してから、もう一度保存してください。';
        elseif ($v['name'] === '') $err = '試料名を入れてください。';
        elseif ($v['received'] !== '' && !preg_match('/^\d{4}-\d{2}-\d{2}$/', $v['received'])) $err = '受付日は 2026-12-16 の形で入れてください。';
        else {
            if (!in_array($v['status'], KB_STATUSES, true)) $v['status'] = KB_STATUSES[0];
            if ($v['no'] === '') $v['no'] = kb_next_no();
            $db = kb_db();
            if (!empty($_POST['delete']) && $s) { $db->prepare('DELETE FROM samples WHERE id = ?')->execute(array($id)); kb_rmtree_ds($id); header('Location: ' . kb_u()); return; }
            if ($s) $db->prepare('UPDATE samples SET no=?, name=?, client=?, received=?, status=?, purpose=?, updated_at=? WHERE id=?')->execute(array($v['no'], $v['name'], $v['client'], $v['received'], $v['status'], $v['purpose'], kb_now(), $id));
            else { $db->prepare('INSERT INTO samples (no, name, client, received, status, purpose, findings, created_at, updated_at) VALUES (?,?,?,?,?,?,?,?,?)')->execute(array($v['no'], $v['name'], $v['client'], $v['received'], $v['status'], $v['purpose'], '', kb_now(), kb_now())); $id = (int)$db->lastInsertId(); }
            header('Location: ' . kb_u('sample', array('id' => $id))); return;
        }
        $s = array_merge($s ?: array(), $v);
    }
    $s = $s ?: array('no' => '', 'name' => '', 'client' => '', 'received' => date('Y-m-d'), 'status' => KB_STATUSES[0], 'purpose' => '');
    kb_head(($id ? '試料を直す' : '試料を登録') . '｜Kurage 分析データ台帳'); kb_top($id ? '' : 'new');
    echo '<div class="card" style="max-width:720px"><h1>' . ($id ? '試料を直す' : '試料を登録') . '</h1>' . ($err ? '<div class="err">' . h($err) . '</div>' : '') . '<form method="post">' . kb_csrf();
    echo '<div class="grid2"><div><label class="f">依頼番号（空なら自動）</label><input type="text" name="no" value="' . h($s['no']) . '" placeholder="' . h(kb_next_no()) . '"></div><div><label class="f">受付日</label><input type="date" name="received" value="' . h($s['received']) . '"></div></div>';
    echo '<label class="f">試料名</label><input type="text" name="name" value="' . h($s['name']) . '" required placeholder="例：樹脂部品の異臭成分">';
    echo '<div class="grid2"><div><label class="f">依頼者</label><input type="text" name="client" value="' . h($s['client']) . '" placeholder="例：○○工業 品質保証課"></div><div><label class="f">状態</label><select name="status">';
    foreach (KB_STATUSES as $x) echo '<option' . ($x === $s['status'] ? ' selected' : '') . '>' . h($x) . '</option>';
    echo '</select></div></div><label class="f">分析の目的・依頼の内容</label><textarea name="purpose" placeholder="例：異臭の原因となる揮発成分の推定。異物の元素組成。">' . h($s['purpose']) . '</textarea>';
    echo '<p style="margin-top:14px;display:flex;gap:8px;flex-wrap:wrap"><button class="btn">保存</button><a class="btn gray" href="' . h($id ? kb_u('sample', array('id' => $id)) : kb_u()) . '">戻る</a>';
    if ($id) echo '<span style="flex:1"></span><button class="btn gray sm" name="delete" value="1" onclick="return confirm(\'この試料と、取り込んだデータをすべて消します。よろしいですか？\')">試料を消す</button>';
    echo '</p></form></div>';
    kb_foot();
}
function kb_rmtree_ds(int $sample_id): void
{
    // 試料を消したあと、どの試料にも属さないデータのフォルダを消す
    $live = array_map('intval', kb_db()->query('SELECT id FROM datasets')->fetchAll(PDO::FETCH_COLUMN));
    foreach (glob(kb_dir() . '/files/*', GLOB_ONLYDIR) ?: array() as $d) if (!in_array((int)basename($d), $live, true)) kb_rmtree($d);
}
function kb_404(): void { http_response_code(404); kb_head('見つかりません｜Kurage 分析データ台帳'); kb_top(''); echo '<div class="card"><h1>見つかりません</h1><a class="btn" href="' . h(kb_u()) . '">試料の一覧へ</a></div>'; kb_foot(); }

function kb_page_sample(): void
{
    $id = (int)($_GET['id'] ?? 0); $s = kb_sample($id); if (!$s) { kb_404(); return; }
    $msg = ''; $err = ''; $draft = null; $mdraft = null;
    if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
        $act = (string)($_POST['act'] ?? '');
        if (!kb_csrf_ok()) $err = '画面を開き直してから、もう一度やってください。';
        elseif (($pr = kb_paper_post($act, $s)) !== null) { [$msg, $e2, $mdraft] = $pr; if ($e2 !== '') $err = h($e2); }
        elseif ($act === 'upload') {
            $files = array(); $fs = $_FILES['files'] ?? null;
            if ($fs && is_array($fs['name'])) foreach ($fs['name'] as $i => $n) {
                if ($fs['error'][$i] === UPLOAD_ERR_NO_FILE) continue;
                if ($fs['error'][$i] !== UPLOAD_ERR_OK || $fs['size'][$i] > KB_MAX_MB * 1048576) { $err .= h($n) . '：大きすぎるか、送れませんでした（1ファイル ' . KB_MAX_MB . 'MB まで）。<br>'; continue; }
                $files[] = array('name' => basename((string)$n), 'tmp' => $fs['tmp_name'][$i]);
            }
            if (!$files && $err === '') $err = 'ファイルを選んでください。';
            if ($files) { [$n, $errs] = kb_import($id, $files); if ($n) $msg = $n . '件を取り込みました。'; foreach ($errs as $e) $err .= h($e) . '<br>'; }
        } elseif ($act === 'findings') {
            kb_db()->prepare('UPDATE samples SET findings = ?, updated_at = ? WHERE id = ?')->execute(array(trim((string)($_POST['findings'] ?? '')), kb_now(), $id)); $msg = '所見を保存しました。';
        } elseif ($act === 'ai') {
            $hits = array_values(array_filter($_SESSION['kb_ai'] ?? array(), fn($t) => $t > time() - 3600));
            try {
                if (KB_DEMO && count($hits) >= 5) throw new RuntimeException('デモでは、AI の下書きは1時間に5回までです。');
                $hits[] = time(); $_SESSION['kb_ai'] = $hits;
                $draft = kb_ai_draft($s); $msg = 'AI が所見の下書きを書きました。読んで直してから「所見を保存」を押してください（押すまで保存されません）。'; }
            catch (Throwable $e) { $err = h($e->getMessage()); }
        } elseif ($act === 'delds') {
            $d = kb_dataset((int)($_POST['ds'] ?? 0));
            if ($d && (int)$d['sample_id'] === $id) { kb_db()->prepare('DELETE FROM datasets WHERE id = ?')->execute(array($d['id'])); kb_rmtree(kb_dir() . '/files/' . (int)$d['id']); $msg = 'データを1件消しました。'; }
        }
        $s = kb_sample($id);
    }
    $q = kb_db()->prepare("SELECT * FROM datasets WHERE sample_id = ? ORDER BY CASE kind WHEN 'gcms' THEN 0 WHEN 'chrom' THEN 1 WHEN 'eds' THEN 2 ELSE 3 END, acquired_at, id"); $q->execute(array($id)); $ds = $q->fetchAll();
    kb_head($s['name'] . '｜Kurage 分析データ台帳'); kb_top('');
    echo '<div class="card"><div style="display:flex;gap:10px;align-items:flex-start;flex-wrap:wrap"><div style="flex:1;min-width:0"><p class="mut" style="margin:0">' . h($s['no']) . '・受付 ' . h($s['received']) . '</p><h1>' . h($s['name']) . '</h1>'
       . '<p class="mut">' . ($s['client'] ? '依頼者：' . h($s['client']) . '　' : '') . kb_status_tag($s['status']) . '</p></div>'
       . '<div class="noprint" style="display:flex;gap:6px;flex-wrap:wrap"><a class="btn ghost sm" href="' . h(kb_u('edit', array('id' => $id))) . '">試料の情報を直す</a><a class="btn sm" href="' . h(kb_u('report', array('id' => $id))) . '" target="_blank">報告書を印刷</a></div></div>';
    if ($s['purpose']) echo '<p style="white-space:pre-wrap;margin-top:6px">' . h($s['purpose']) . '</p>';
    echo '</div>';
    if ($msg) echo '<div class="ok-msg">' . h($msg) . '</div>'; if ($err) echo '<div class="err">' . $err . '</div>';

    echo '<div class="card"><h2>データ（' . count($ds) . '件）</h2>';
    if (!$ds) echo '<p class="mut">まだデータがありません。下の「データを入れる」から、機器が書き出したファイルを入れてください。</p>';
    foreach ($ds as $d) {
        $m = json_decode($d['meta'], true) ?: array();
        $line = array_slice(array_filter($m, fn($k) => in_array($k, array('装置', '倍率', '加速電圧', 'スキャン数', '保持時間の範囲', 'ライブタイム', '元素の数', '信号', '検出器', '波長', 'ピーク数', '定量した成分'), true), ARRAY_FILTER_USE_KEY), 0, 4, true);
        $np = (int)kb_db()->query('SELECT COUNT(*) FROM peaks WHERE dataset_id = ' . (int)$d['id'] . ' AND name IS NOT NULL AND name <> ""')->fetchColumn();
        echo '<a class="ds" href="' . h(kb_u('data', array('id' => $d['id']))) . '"><div class="th">' . kb_thumb($d) . '</div><div><span class="tag ' . h($d['kind']) . '">' . h(kb_kind_name($d['kind'])) . '</span> <b>' . h($d['title'] ?: $d['file_name']) . '</b>'
           . '<p class="mut" style="margin:2px 0">' . h($d['file_name']) . ($d['image_name'] ? '＋' . h($d['image_name']) : '') . '・' . h($d['format']) . ($d['acquired_at'] ? '・測定 ' . h($d['acquired_at']) : '') . '</p>'
           . '<p class="mut" style="margin:0">' . h(implode('・', array_merge(array_map(fn($k, $v) => $k . ' ' . $v, array_keys($line), $line), $np ? array('化合物名つきのピーク ' . $np . '件') : array()))) . '</p></div></a>';
    }
    echo '</div>';

    echo '<div class="card noprint"><h2>データを入れる</h2><form method="post" enctype="multipart/form-data" id="up">' . kb_csrf() . '<input type="hidden" name="act" value="upload">'
       . '<div class="drop" id="drop"><p><b>ファイルをここに落とすか、選んでください</b>（いくつでもまとめて）</p><input type="file" name="files[]" multiple id="fi"><p class="mut" id="fl" style="margin-top:6px"></p></div>'
       . '<p class="mut" style="margin-top:8px">読める形式：GC-MS は AIA（.cdf）と GCMSsolution の ASCII（.txt）。SEM は日本電子の条件の .txt と、同じ名前の画像（.bmp・.tif・.jpg）を一緒に。EDS は EMSA（.msa）と定量結果の CSV。GCMSsolution のデータファイル（.qgd）は、GCMSsolution の「ファイル変換」で AIA か ASCII に書き出してから入れてください。</p>'
       . '<p><button class="btn">取り込む</button></p></form></div>'
       . '<script>(function(){var d=document.getElementById("drop"),f=document.getElementById("fi"),l=document.getElementById("fl");function show(){l.textContent=Array.prototype.map.call(f.files,function(x){return x.name}).join("、")}f.addEventListener("change",show);'
       . '["dragenter","dragover"].forEach(function(e){d.addEventListener(e,function(v){v.preventDefault();d.classList.add("on")})});["dragleave","drop"].forEach(function(e){d.addEventListener(e,function(v){v.preventDefault();d.classList.remove("on")})});'
       . 'd.addEventListener("drop",function(v){f.files=v.dataTransfer.files;show()})})();</script>';

    $text = $draft ?? (string)$s['findings'];
    echo '<div class="card noprint"><h2>所見</h2><p class="mut">報告書に載せる所見です。' . (KB_AI_URL !== '' ? '「AI に下書きを書かせる」を押すと、取り込んだデータ（ピーク・化合物名の候補・元素・撮影の条件）だけを根拠に AI が下書きを書きます。保存するのは人です。' : '') . '</p>'
       . '<form method="post">' . kb_csrf() . '<input type="hidden" name="act" value="findings"><textarea name="findings" style="min-height:200px"' . ($draft !== null ? ' autofocus' : '') . '>' . h($text) . '</textarea>'
       . '<p style="margin-top:10px;display:flex;gap:8px;flex-wrap:wrap"><button class="btn">所見を保存</button></form>';
    if (KB_AI_URL !== '' && $ds) echo '<form method="post" onsubmit="this.querySelector(\'button\').disabled=true;this.querySelector(\'button\').textContent=\'AI が書いています…（30秒ほど）\'">' . kb_csrf() . '<input type="hidden" name="act" value="ai"><button class="btn ghost">AI に下書きを書かせる</button></form>';
    echo '</p></div>';
    kb_paper_cards($s, $ds, $mdraft);
    kb_foot();
}

function kb_page_data(): void
{
    $d = kb_dataset((int)($_GET['id'] ?? 0)); if (!$d) { kb_404(); return; }
    $s = kb_sample((int)$d['sample_id']); $m = json_decode($d['meta'], true) ?: array(); $series = kb_series((int)$d['id']);
    $q = kb_db()->prepare('SELECT * FROM peaks WHERE dataset_id = ? ORDER BY COALESCE(rt, energy)'); $q->execute(array($d['id'])); $peaks = $q->fetchAll();
    $q = kb_db()->prepare('SELECT * FROM elements WHERE dataset_id = ? ORDER BY mass_pct DESC'); $q->execute(array($d['id'])); $els = $q->fetchAll();
    kb_head(($d['title'] ?: $d['file_name']) . '｜Kurage 分析データ台帳'); kb_top('');
    echo '<p class="mut" style="margin:4px 0"><a href="' . h(kb_u('sample', array('id' => $s['id']))) . '">← ' . h($s['no'] . ' ' . $s['name']) . '</a></p>';
    echo '<div class="card"><span class="tag ' . h($d['kind']) . '">' . h(kb_kind_name($d['kind'])) . '</span><h1>' . h($d['title'] ?: $d['file_name']) . '</h1><p class="mut">' . h($d['file_name']) . '・' . h($d['format']) . '・取り込み ' . h(substr($d['created_at'], 0, 16)) . '</p>';
    if ($series) {
        $sx = kb_decimate($series['x'], array_map('floatval', $series['y']), 6000);
        $mk = array();
        foreach ($peaks as $p) {
            if ($p['rt'] !== null) $mk[] = array((float)$p['rt'], $p['name'] ? mb_strimwidth((string)$p['name'], 0, 22, '…') : sprintf('%.2f', $p['rt']), (float)($p['area'] ?? $p['height'] ?? 0));
            elseif ($p['energy'] !== null) $mk[] = array((float)$p['energy'], $p['candidates'] ? explode(' / ', (string)$p['candidates'])[0] : '', (float)$p['height']);
        }
        echo '<div class="chart" id="ch"><canvas></canvas><div class="rd"></div></div><p class="mut" style="margin-top:4px">横にドラッグすると拡大、ダブルクリックで元に戻ります。' . ($d['kind'] === 'gcms' && $peaks ? 'ピークの行を押すと、そのピークのマススペクトルが出ます。' : '') . '</p>';
        echo '<script>var KB={x:' . json_encode($sx[0]) . ',y:' . json_encode($sx[1]) . ',xl:' . json_encode($series['xlabel'] ?? '', JSON_UNESCAPED_UNICODE) . ',yl:' . json_encode($series['ylabel'] ?? '', JSON_UNESCAPED_UNICODE) . ',mk:' . json_encode($mk, JSON_UNESCAPED_UNICODE) . ',c:' . json_encode(KB_BRAND_COLOR) . '};</script>';
    }
    if (is_file(kb_dir() . '/files/' . $d['id'] . '/preview.jpg')) echo '<div class="semimg"><img src="' . h(kb_u('img', array('id' => $d['id']))) . '" alt="SEM の像"></div>';
    echo '<div class="noprint" style="margin-top:10px;display:flex;gap:6px;flex-wrap:wrap;align-items:center">';
    if (is_file(kb_dir() . '/files/' . $d['id'] . '/original')) echo '<a class="btn gray sm" href="' . h(kb_u('dl', array('id' => $d['id']))) . '">元のファイル</a>';
    if (is_file(kb_dir() . '/files/' . $d['id'] . '/image')) echo '<a class="btn gray sm" href="' . h(kb_u('dl', array('id' => $d['id'], 'f' => 'image'))) . '">元の画像</a>';
    if ($peaks || $els) echo '<a class="btn gray sm" href="' . h(kb_u('csv', array('id' => $d['id']))) . '">表を CSV で</a>';
    if ($series) echo '<a class="btn gray sm" href="' . h(kb_u('fig', array('ids' => $d['id'], 'size' => 'single', 'pk' => 10, 'dl' => 1))) . '">論文用の図（SVG）</a><a class="btn gray sm" href="' . h(kb_u('compare', array('ids' => $d['id']))) . '">ほかのデータと重ねる</a>';
    echo '<form method="post" action="' . h(kb_u('sample', array('id' => $s['id']))) . '" style="margin-left:auto" onsubmit="return confirm(\'このデータを消します。よろしいですか？\')">' . kb_csrf() . '<input type="hidden" name="act" value="delds"><input type="hidden" name="ds" value="' . (int)$d['id'] . '"><button class="btn gray sm">このデータを消す</button></form></div></div>';

    if (in_array($d['kind'], array('gcms', 'chrom'), true) && $peaks) {
        $named = (bool)array_filter($peaks, fn($p) => (string)$p['name'] !== '');
        $hasconc = (bool)array_filter($peaks, fn($p) => $p['conc'] !== null);
        $gc = $d['kind'] === 'gcms' && $named;
        $hassp = (bool)array_filter($peaks, fn($p) => (string)$p['spectrum'] !== '');
        $note = $d['kind'] === 'gcms' && !$named && str_starts_with((string)$d['format'], 'AIA') ? '<p class="mut">化合物名は入っていません（AIA には積分とライブラリ検索の結果が入らないため、TIC から山を拾った目安です）。GCMSsolution の ASCII 書き出しを入れると、検索結果の化合物名が付きます。</p>' : '';
        echo '<div class="' . ($hassp ? 'grid2' : '') . '"><div class="card"><h2>ピーク（' . count($peaks) . '）</h2>' . $note . '<div class="scroll-x" style="max-height:640px;overflow-y:auto"><table id="pk"><tr><th class="n">#</th><th class="n">保持時間</th><th class="n">面積%</th>' . ($named ? '<th>' . ($d['kind'] === 'gcms' ? '化合物名（候補）' : '成分名') . '</th>' : '')
           . ($hasconc ? '<th class="n">濃度</th>' : '') . ($d['kind'] === 'gcms' ? ($gc ? '<th class="n">SI</th>' : '') . '<th class="n">基準ピーク</th>' : '<th class="n">面積</th><th>メモ</th>') . '</tr>';
        foreach ($peaks as $i => $p) {
            echo '<tr class="pk" data-i="' . $i . '"><td class="n">' . (int)$p['no'] . '</td><td class="n">' . h($p['rt'] !== null ? sprintf('%.3f', $p['rt']) : '—') . '</td><td class="n">' . h(kb_fmt($p['area_pct'], 2)) . '</td>' . ($named ? '<td>' . h($p['name']) . ($p['ptype'] ? ' <span class="tag">定量</span>' : '')
               . ($p['cas'] ? '<br><span class="mut">CAS ' . h($p['cas']) . '</span>' : '') . ($d['kind'] === 'gcms' && $p['note'] ? '<br><span class="mut">' . h($p['note']) . '</span>' : '') . '</td>' : '')
               . ($hasconc ? '<td class="n">' . h($p['conc'] !== null ? rtrim(rtrim(sprintf('%.5f', $p['conc']), '0'), '.') . ' ' . (string)$p['unit'] : '') . '</td>' : '');
            if ($d['kind'] === 'gcms') echo ($gc ? '<td class="n">' . h($p['si'] !== null ? (string)(int)$p['si'] : '') . '</td>' : '') . '<td class="n">' . h($p['base_peak'] !== null ? rtrim(rtrim((string)$p['base_peak'], '0'), '.') : '') . '</td>';
            else echo '<td class="n">' . h(kb_fmt($p['area'], 0)) . '</td><td class="mut">' . h($p['note']) . '</td>';
            echo '</tr>';
        }
        echo '</table></div></div>';
        if ($hassp) {
            echo '<div class="card" style="align-self:start;position:sticky;top:10px"><h2 id="spt">マススペクトル</h2><div class="chart" id="sp"><canvas></canvas><div class="rd"></div></div><p class="mut" id="spn">ピークの行を押してください。</p></div>';
            echo '<script>var KBS=' . json_encode(array_map(fn($p) => array('t' => sprintf('#%d  %s 分  %s', $p['no'], $p['rt'] !== null ? sprintf('%.3f', $p['rt']) : '—', (string)$p['name']), 's' => json_decode((string)$p['spectrum'], true) ?: array()), $peaks), JSON_UNESCAPED_UNICODE) . ';</script>';
        }
        echo '</div>';
    }
    if ($d['kind'] === 'eds' && ($els || $peaks)) {
        echo '<div class="grid2">';
        if ($els) {
            echo '<div class="card"><h2>元素（定量）</h2><div class="scroll-x"><table><tr><th>元素</th><th>線</th><th class="n">mass%</th><th class="n">atom%</th></tr>';
            foreach ($els as $e) echo '<tr><td><b>' . h($e['element']) . '</b></td><td>' . h($e['line']) . '</td><td class="n">' . h(kb_fmt($e['mass_pct'], 2)) . '</td><td class="n">' . h(kb_fmt($e['atom_pct'], 2)) . '</td></tr>';
            echo '</table></div></div>';
        }
        if ($peaks) {
            echo '<div class="card"><h2>スペクトルの山と線の候補</h2><p class="mut">山のエネルギーに近い特性X線（±0.06 keV）を並べた目安です。近い線が重なるもの（S Kα・Mo Lα・Pb Mα など）は、定量や標準試料で確かめてください。</p><div class="scroll-x"><table><tr><th class="n">エネルギー（keV）</th><th class="n">高さ</th><th>線の候補</th></tr>';
            foreach ($peaks as $p) echo '<tr><td class="n">' . h(sprintf('%.3f', $p['energy'])) . '</td><td class="n">' . h(kb_fmt($p['height'])) . '</td><td>' . h($p['candidates'] ?: '（該当なし）') . '</td></tr>';
            echo '</table></div></div>';
        }
        echo '</div>';
    }
    echo '<div class="card"><h2>条件・ファイルの情報</h2>' . kb_meta_dl($m) . '</div>';
    if ($series || $peaks) echo '<script>' . kb_chart_js() . '</script>';
    kb_foot();
}
/** グラフ（canvas）。横ドラッグで拡大・ダブルクリックで戻る・指でも動く。 */
function kb_chart_js(): string
{
    return <<<'JS'
function kbChart(box,o){var cv=box.querySelector("canvas"),rd=box.querySelector(".rd"),ctx=cv.getContext("2d"),v=null,drag=null,hx=null;
function full(){var a=Math.min.apply(null,o.x),b=Math.max.apply(null,o.x);return[a,b]}v=full();
function fmt(n){return Math.abs(n)>=1e5?n.toExponential(2):(+n.toFixed(Math.abs(n)<10?3:1)).toLocaleString()}
function draw(){var r=window.devicePixelRatio||1,W=cv.clientWidth,H=cv.clientHeight;cv.width=W*r;cv.height=H*r;ctx.setTransform(r,0,0,r,0,0);ctx.clearRect(0,0,W,H);
var L=58,R=12,T=14,B=34,pw=W-L-R,ph=H-T-B,ym=0;for(var i=0;i<o.x.length;i++)if(o.x[i]>=v[0]&&o.x[i]<=v[1]&&o.y[i]>ym)ym=o.y[i];ym=ym*1.12||1;
var X=function(x){return L+(x-v[0])/(v[1]-v[0]||1)*pw},Y=function(y){return T+ph-y/ym*ph};
ctx.strokeStyle="#dbe3ec";ctx.fillStyle="#5d6b7a";ctx.font="11px sans-serif";ctx.lineWidth=1;
var st=Math.pow(10,Math.floor(Math.log10((v[1]-v[0])/8||1)));[1,2,5,10].some(function(m){if((v[1]-v[0])/(st*m)<=8){st*=m;return true}});
ctx.textAlign="center";for(var t=Math.ceil(v[0]/st)*st;t<=v[1];t+=st){ctx.beginPath();ctx.moveTo(X(t),T);ctx.lineTo(X(t),T+ph);ctx.stroke();ctx.fillText(+t.toFixed(4),X(t),H-B+15)}
ctx.textAlign="right";for(var k=0;k<=4;k++){var yv=ym*k/4;ctx.fillText(fmt(yv),L-5,Y(yv)+4)}
ctx.textAlign="center";ctx.fillText(o.xl||"",L+pw/2,H-4);
ctx.save();ctx.beginPath();ctx.rect(L,T,pw,ph);ctx.clip();ctx.strokeStyle=o.c;ctx.lineWidth=1.2;
if(o.bar){ctx.fillStyle=o.c;for(var i=0;i<o.x.length;i++){if(o.x[i]<v[0]||o.x[i]>v[1])continue;ctx.fillRect(X(o.x[i])-1,Y(o.y[i]),2,T+ph-Y(o.y[i]))}}
else{ctx.beginPath();var s=false;for(var i=0;i<o.x.length;i++){if(o.x[i]<v[0]-(v[1]-v[0])*.02||o.x[i]>v[1]+(v[1]-v[0])*.02)continue;var px=X(o.x[i]),py=Y(o.y[i]);s?ctx.lineTo(px,py):ctx.moveTo(px,py);s=true}ctx.stroke()}
ctx.fillStyle="#14202e";ctx.font="10.5px sans-serif";var used=[];(o.mk||[]).slice().sort(function(a,b){return (b[2]||0)-(a[2]||0)}).forEach(function(m){if(m[0]<v[0]||m[0]>v[1]||!m[1])return;var px=X(m[0]),best=0;for(var i=0;i<o.x.length;i++)if(Math.abs(o.x[i]-m[0])<(v[1]-v[0])/pw*3&&o.y[i]>best)best=o.y[i];
var py=Math.max(T+9,Y(best)-6),w=ctx.measureText(m[1]).width+6;for(var u=0;u<used.length;u++)if(Math.abs(used[u][0]-px)<(used[u][2]+w)/2&&Math.abs(used[u][1]-py)<12)return;used.push([px,py,w]);ctx.fillText(m[1],px,py)});
if(drag&&drag[1]!=null){ctx.fillStyle="rgba(47,111,179,.12)";ctx.fillRect(Math.min(drag[0],drag[1]),T,Math.abs(drag[1]-drag[0]),ph)}
if(hx!=null){ctx.strokeStyle="#9aa7b4";ctx.beginPath();ctx.moveTo(hx,T);ctx.lineTo(hx,T+ph);ctx.stroke()}ctx.restore();
box._X=function(px){return v[0]+(px-L)/pw*(v[1]-v[0])};box._L=L;box._pw=pw}
function pos(e){var b=cv.getBoundingClientRect(),c=e.touches?e.touches[0]||e.changedTouches[0]:e;return c.clientX-b.left}
function near(x){var bi=0,bd=Infinity;for(var i=0;i<o.x.length;i++){var d=Math.abs(o.x[i]-x);if(d<bd){bd=d;bi=i}}return bi}
function down(e){drag=[pos(e),null]}function move(e){var p=pos(e);hx=p;var i=near(box._X(p));rd.textContent=(o.xl?o.xl.replace(/（.*/,""):"x")+" "+fmt(o.x[i])+"　"+(o.yl||"y")+" "+fmt(o.y[i]);if(drag)drag[1]=p;draw();if(e.touches&&drag)e.preventDefault()}
function up(){if(drag&&drag[1]!=null&&Math.abs(drag[1]-drag[0])>8){var a=box._X(Math.min(drag[0],drag[1])),b=box._X(Math.max(drag[0],drag[1]));v=[a,b]}drag=null;draw()}
cv.addEventListener("mousedown",down);cv.addEventListener("mousemove",move);window.addEventListener("mouseup",up);cv.addEventListener("mouseleave",function(){hx=null;draw()});
cv.addEventListener("touchstart",down,{passive:true});cv.addEventListener("touchmove",move,{passive:false});cv.addEventListener("touchend",up);
cv.addEventListener("dblclick",function(){v=full();draw()});window.addEventListener("resize",draw);box._set=function(n){o=n;v=full();draw()};draw();return box}
if(window.KB)kbChart(document.getElementById("ch"),KB);
if(window.KBS){var sp=document.getElementById("sp"),c=null;function pick(i){var p=KBS[i];document.querySelectorAll("tr.pk").forEach(function(r){r.classList.toggle("on",+r.dataset.i===i)});
document.getElementById("spt").textContent="マススペクトル "+p.t;var x=p.s.map(function(a){return a[0]}),y=p.s.map(function(a){return a[1]});
if(!x.length){document.getElementById("spn").textContent="このピークにはスペクトルが入っていません。";return}document.getElementById("spn").textContent="強い順の上位"+x.length+"本（最大を999にそろえた相対強度）。";
var mk=p.s.slice(0,10).map(function(a){return[a[0],String(Math.round(a[0])),a[1]]});var o={x:x,y:y,xl:"m/z",yl:"相対強度",mk:mk,c:KB.c,bar:true};
var lo=Math.min.apply(null,x),hi=Math.max.apply(null,x);o.x=o.x.concat([Math.max(0,lo-10),hi+10]);o.y=o.y.concat([0,0]);c?c._set(o):(c=kbChart(sp,o))}
document.querySelectorAll("tr.pk").forEach(function(r){r.addEventListener("click",function(){pick(+r.dataset.i)})});if(KBS.length){var bi=0;KBS.forEach(function(p,i){if(p.s.length&&(KBS[bi].s.length===0))bi=i});pick(bi)}}
JS;
}

function kb_page_img(): void
{
    $d = kb_dataset((int)($_GET['id'] ?? 0)); $f = $d ? kb_dir() . '/files/' . (int)$d['id'] . '/preview.jpg' : '';
    if (!$d || !is_file($f)) { http_response_code(404); return; }
    header('Content-Type: image/jpeg'); header('Cache-Control: private, max-age=86400'); readfile($f);
}
function kb_page_dl(): void
{
    $d = kb_dataset((int)($_GET['id'] ?? 0)); $img = ($_GET['f'] ?? '') === 'image';
    $f = $d ? kb_dir() . '/files/' . (int)$d['id'] . '/' . ($img ? 'image' : 'original') : '';
    if (!$d || !is_file($f)) { http_response_code(404); return; }
    $name = $img ? (string)$d['image_name'] : (string)$d['file_name'];
    header('Content-Type: application/octet-stream'); header("Content-Disposition: attachment; filename*=UTF-8''" . rawurlencode($name)); header('X-Content-Type-Options: nosniff'); readfile($f);
}
function kb_page_csv(): void
{
    $d = kb_dataset((int)($_GET['id'] ?? 0)); if (!$d) { http_response_code(404); return; }
    header('Content-Type: text/csv; charset=utf-8'); header("Content-Disposition: attachment; filename*=UTF-8''" . rawurlencode(pathinfo($d['file_name'], PATHINFO_FILENAME) . '_table.csv'));
    $o = fopen('php://output', 'w'); kb_table_csv($o, $d); fclose($o);
}
/** データ1件の表（ピークか元素）を CSV で書く（BOM つき）。補足資料の zip でも使う。 */
function kb_table_csv($o, array $d): void
{
    fwrite($o, "\xEF\xBB\xBF");
    if (in_array($d['kind'], array('gcms', 'chrom'), true)) {   // GC-MS と GC・HPLC はピークの表（GC・HPLC には化合物名の代わりに成分名・濃度が入る）
        fputcsv($o, array('#', '保持時間（分）', '開始', '終了', '面積', '高さ', '面積%', '化合物名', 'CAS', 'SI', '基準ピーク', '濃度', '単位', 'メモ'));
        $q = kb_db()->prepare('SELECT * FROM peaks WHERE dataset_id = ? ORDER BY rt'); $q->execute(array($d['id']));
        foreach ($q as $p) fputcsv($o, array($p['no'], $p['rt'], $p['rt_from'], $p['rt_to'], $p['area'], $p['height'], $p['area_pct'], $p['name'], $p['cas'], $p['si'], $p['base_peak'], $p['conc'], $p['unit'], $p['note']));
    } else {
        fputcsv($o, array('元素', '線', 'mass%', 'atom%'));
        $q = kb_db()->prepare('SELECT * FROM elements WHERE dataset_id = ?'); $q->execute(array($d['id'])); foreach ($q as $e) fputcsv($o, array($e['element'], $e['line'], $e['mass_pct'], $e['atom_pct']));
        fputcsv($o, array()); fputcsv($o, array('エネルギー（keV）', '高さ', '線の候補'));
        $q = kb_db()->prepare('SELECT * FROM peaks WHERE dataset_id = ? ORDER BY energy'); $q->execute(array($d['id'])); foreach ($q as $p) fputcsv($o, array($p['energy'], $p['height'], $p['candidates']));
    }
}

/** 化合物名・元素・試料名・依頼者・ファイル名で探す。 */
function kb_find(string $q): array
{
    $db = kb_db(); $like = '%' . $q . '%'; $out = array('peaks' => array(), 'elements' => array(), 'samples' => array());
    $s = $db->prepare('SELECT p.*, d.sample_id, d.file_name, s.no, s.name sname FROM peaks p JOIN datasets d ON d.id = p.dataset_id JOIN samples s ON s.id = d.sample_id WHERE p.name LIKE ? OR p.cas = ? ORDER BY s.received DESC, p.area_pct DESC LIMIT 200');
    $s->execute(array($like, $q)); $out['peaks'] = $s->fetchAll();
    if (preg_match('/^[A-Z][a-z]?$/', $q)) {
        $s = $db->prepare('SELECT e.*, d.sample_id, d.file_name, s.no, s.name sname FROM elements e JOIN datasets d ON d.id = e.dataset_id JOIN samples s ON s.id = d.sample_id WHERE e.element = ? ORDER BY e.mass_pct DESC LIMIT 200');
        $s->execute(array($q)); $out['elements'] = $s->fetchAll();
        $s = $db->prepare("SELECT p.energy, p.candidates, d.sample_id, d.file_name, s.no, s.name sname FROM peaks p JOIN datasets d ON d.id = p.dataset_id JOIN samples s ON s.id = d.sample_id WHERE d.kind = 'eds' AND (' / ' || p.candidates || ' ') LIKE ? LIMIT 200");
        $s->execute(array('% ' . $q . ' %')); $out['lines'] = $s->fetchAll();
    }
    $s = $db->prepare('SELECT DISTINCT s.* FROM samples s LEFT JOIN datasets d ON d.sample_id = s.id WHERE s.name LIKE ? OR s.no LIKE ? OR s.client LIKE ? OR s.purpose LIKE ? OR s.findings LIKE ? OR d.file_name LIKE ? OR d.title LIKE ? ORDER BY s.received DESC LIMIT 100');
    $s->execute(array_fill(0, 7, $like)); $out['samples'] = $s->fetchAll();
    return $out;
}
function kb_page_find(): void
{
    $q = trim((string)($_GET['q'] ?? '')); $r = $q === '' ? null : kb_find($q);
    kb_head('「' . $q . '」を探す｜Kurage 分析データ台帳'); kb_top('find');
    echo '<div class="card"><h1>「' . h($q) . '」を探す</h1><p class="mut">GC-MS の化合物名（候補）と CAS 番号、EDS の元素記号（Fe・Si など。大文字と小文字を区別）、試料名・依頼者・ファイル名・所見から探します。</p></div>';
    if ($r) {
        if ($r['peaks']) {
            echo '<div class="card"><h2>GC-MS で「' . h($q) . '」が候補に出たピーク（' . count($r['peaks']) . '）</h2><div class="scroll-x"><table><tr><th>試料</th><th class="n">保持時間</th><th class="n">面積%</th><th>化合物名（候補）</th><th class="n">SI</th></tr>';
            foreach ($r['peaks'] as $p) echo '<tr><td><a href="' . h(kb_u('data', array('id' => $p['dataset_id']))) . '">' . h($p['no'] . ' ' . $p['sname']) . '</a></td><td class="n">' . h(sprintf('%.3f', $p['rt'])) . '</td><td class="n">' . h(kb_fmt($p['area_pct'], 2)) . '</td><td>' . h($p['name']) . '</td><td class="n">' . h($p['si'] !== null ? (string)(int)$p['si'] : '') . '</td></tr>';
            echo '</table></div></div>';
        }
        if (!empty($r['elements'])) {
            echo '<div class="card"><h2>EDS の定量に「' . h($q) . '」がある試料（' . count($r['elements']) . '）</h2><div class="scroll-x"><table><tr><th>試料</th><th>ファイル</th><th class="n">mass%</th><th class="n">atom%</th></tr>';
            foreach ($r['elements'] as $e) echo '<tr><td><a href="' . h(kb_u('data', array('id' => $e['dataset_id']))) . '">' . h($e['no'] . ' ' . $e['sname']) . '</a></td><td>' . h($e['file_name']) . '</td><td class="n">' . h(kb_fmt($e['mass_pct'], 2)) . '</td><td class="n">' . h(kb_fmt($e['atom_pct'], 2)) . '</td></tr>';
            echo '</table></div></div>';
        }
        if (!empty($r['lines'])) {
            echo '<div class="card"><h2>EDS のスペクトルで「' . h($q) . '」の線が候補に出た山（' . count($r['lines']) . '）</h2><p class="mut">山のエネルギーが近いだけの候補です。</p><div class="scroll-x"><table><tr><th>試料</th><th class="n">keV</th><th>線の候補</th></tr>';
            foreach ($r['lines'] as $p) echo '<tr><td><a href="' . h(kb_u('sample', array('id' => $p['sample_id']))) . '">' . h($p['no'] . ' ' . $p['sname']) . '</a></td><td class="n">' . h(sprintf('%.3f', $p['energy'])) . '</td><td>' . h($p['candidates']) . '</td></tr>';
            echo '</table></div></div>';
        }
        echo '<div class="card"><h2>試料（' . count($r['samples']) . '）</h2>';
        foreach ($r['samples'] as $s) echo '<a class="sm-row" href="' . h(kb_u('sample', array('id' => $s['id']))) . '"><div><b>' . h($s['name']) . '</b><span class="mut">' . h($s['no']) . ($s['client'] ? '・' . h($s['client']) : '') . '</span></div>' . kb_status_tag($s['status']) . '</a>';
        if (!$r['samples']) echo '<p class="mut">試料名・依頼者・ファイル名・所見には見つかりませんでした。</p>';
        echo '</div>';
    }
    kb_foot();
}
function kb_page_compounds(): void
{
    $db = kb_db();
    $c = $db->query("SELECT p.name, COUNT(DISTINCT d.sample_id) n, MAX(p.si) si, MAX(p.cas) cas FROM peaks p JOIN datasets d ON d.id = p.dataset_id WHERE d.kind = 'gcms' AND p.name IS NOT NULL AND p.name <> '' GROUP BY p.name ORDER BY n DESC, p.name LIMIT 300")->fetchAll();
    $e = $db->query("SELECT e.element, COUNT(DISTINCT d.sample_id) n, MAX(e.mass_pct) mx FROM elements e JOIN datasets d ON d.id = e.dataset_id GROUP BY e.element ORDER BY n DESC, e.element")->fetchAll();
    kb_head('化合物・元素｜Kurage 分析データ台帳'); kb_top('compounds');
    echo '<div class="grid2"><div class="card"><h2>GC-MS で出た化合物（候補）</h2><p class="mut">何件の試料で候補に出たか。名前を押すと、その試料とピークが出ます。</p>';
    if (!$c) echo '<p class="mut">化合物名の入ったデータがまだありません（GCMSsolution の ASCII 書き出しを入れると入ります）。</p>';
    else { echo '<div class="scroll-x"><table><tr><th>化合物名（候補）</th><th class="n">試料数</th><th>CAS</th></tr>'; foreach ($c as $r) echo '<tr><td><a href="' . h(kb_u('find', array('q' => $r['name']))) . '">' . h($r['name']) . '</a></td><td class="n">' . (int)$r['n'] . '</td><td>' . h($r['cas']) . '</td></tr>'; echo '</table></div>'; }
    echo '</div><div class="card"><h2>EDS で定量した元素</h2>';
    if (!$e) echo '<p class="mut">定量結果の入ったデータがまだありません。</p>';
    else { echo '<div class="scroll-x"><table><tr><th>元素</th><th class="n">試料数</th><th class="n">最大 mass%</th></tr>'; foreach ($e as $r) echo '<tr><td><a href="' . h(kb_u('find', array('q' => $r['element']))) . '"><b>' . h($r['element']) . '</b></a></td><td class="n">' . (int)$r['n'] . '</td><td class="n">' . h(kb_fmt($r['mx'], 2)) . '</td></tr>'; echo '</table></div>'; }
    echo '</div></div>';
    kb_foot();
}

function kb_page_report(): void
{
    $s = kb_sample((int)($_GET['id'] ?? 0)); if (!$s) { kb_404(); return; }
    $db = kb_db(); $q = $db->prepare("SELECT * FROM datasets WHERE sample_id = ? ORDER BY CASE kind WHEN 'gcms' THEN 0 WHEN 'chrom' THEN 1 WHEN 'eds' THEN 2 ELSE 3 END, acquired_at, id"); $q->execute(array($s['id'])); $ds = $q->fetchAll();
    kb_head('報告書 ' . $s['no'] . '｜Kurage 分析データ台帳');
    echo '<div class="wrap" style="max-width:820px"><p class="noprint" style="margin:10px 0"><button class="btn" onclick="print()">印刷する</button> <a class="btn gray" href="' . h(kb_u('sample', array('id' => $s['id']))) . '">戻る</a></p>';
    echo '<div class="card"><p style="text-align:right;margin:0" class="mut">' . h(KB_ORG_NAME) . '　' . date('Y年n月j日') . '</p><h1 style="text-align:center;font-size:24px;margin:10px 0 16px">分析結果報告書</h1>';
    echo '<table><tr><th style="width:9em">依頼番号</th><td>' . h($s['no']) . '</td></tr><tr><th>試料名</th><td>' . h($s['name']) . '</td></tr><tr><th>依頼者</th><td>' . h($s['client']) . '</td></tr><tr><th>受付日</th><td>' . h($s['received']) . '</td></tr>'
       . ($s['purpose'] ? '<tr><th>目的</th><td style="white-space:pre-wrap">' . h($s['purpose']) . '</td></tr>' : '') . '</table></div>';
    foreach ($ds as $d) {
        $m = json_decode($d['meta'], true) ?: array();
        echo '<div class="card rep-block"><h2>' . h(kb_kind_name($d['kind'])) . '：' . h($d['title'] ?: $d['file_name']) . '</h2>';
        $series = kb_series((int)$d['id']);
        $p = $db->prepare('SELECT * FROM peaks WHERE dataset_id = ? ORDER BY area DESC'); $p->execute(array($d['id'])); $pk = $p->fetchAll();
        if ($series) {
            $marks = array();
            foreach (array_slice($pk, 0, 10) as $x) { if ($x['rt'] !== null) { $i = 0; $best = 0; foreach ($series['x'] as $j => $xv) if (abs($xv - $x['rt']) < 0.02 && $series['y'][$j] > $best) $best = $series['y'][$j]; $marks[] = array((float)$x['rt'], $best, sprintf('%.2f', $x['rt'])); } }
            echo '<div style="border:1px solid var(--line);border-radius:8px">' . kb_svg_line($series['x'], array_map('floatval', $series['y']), 760, 220, $marks, true) . '</div><p class="mut" style="text-align:center">' . h($series['xlabel'] ?? '') . '</p>';
        }
        if (is_file(kb_dir() . '/files/' . $d['id'] . '/preview.jpg')) echo '<p style="text-align:center"><img src="' . h(kb_u('img', array('id' => $d['id']))) . '" style="max-height:330px" alt=""></p>';
        if (in_array($d['kind'], array('gcms', 'chrom'), true) && $pk) {
            usort($pk, fn($a, $b) => ($a['rt'] ?? 1e9) <=> ($b['rt'] ?? 1e9));
            $gc = $d['kind'] === 'gcms'; $hasconc = (bool)array_filter($pk, fn($x) => $x['conc'] !== null);
            echo '<table><tr><th class="n">保持時間（分）</th><th class="n">面積%</th><th>' . ($gc ? '化合物名（ライブラリ検索の候補）' : '成分名') . '</th>' . ($hasconc ? '<th class="n">濃度</th>' : '') . ($gc ? '<th class="n">SI</th>' : '') . '</tr>';
            foreach (array_filter($pk, fn($x) => (float)$x['area_pct'] >= 0.5 || $x['name']) as $x) echo '<tr><td class="n">' . h($x['rt'] !== null ? sprintf('%.3f', $x['rt']) : '—') . '</td><td class="n">' . h(kb_fmt($x['area_pct'], 2)) . '</td><td>' . h($x['name'] ?: ($gc ? '（未同定）' : '')) . ($x['note'] && $x['rt'] === null ? '（' . h($x['note']) . '）' : '') . '</td>'
                . ($hasconc ? '<td class="n">' . h($x['conc'] !== null ? rtrim(rtrim(sprintf('%.5f', $x['conc']), '0'), '.') . ' ' . (string)$x['unit'] : '') . '</td>' : '') . ($gc ? '<td class="n">' . h($x['si'] !== null ? (string)(int)$x['si'] : '') . '</td>' : '') . '</tr>';
            echo '</table>';
        }
        $e = $db->prepare('SELECT * FROM elements WHERE dataset_id = ? ORDER BY mass_pct DESC'); $e->execute(array($d['id'])); $els = $e->fetchAll();
        if ($els) { echo '<table><tr><th>元素</th><th class="n">mass%</th><th class="n">atom%</th></tr>'; foreach ($els as $x) echo '<tr><td>' . h($x['element'] . ' ' . $x['line']) . '</td><td class="n">' . h(kb_fmt($x['mass_pct'], 2)) . '</td><td class="n">' . h(kb_fmt($x['atom_pct'], 2)) . '</td></tr>'; echo '</table>'; }
        $keep = array_intersect_key($m, array_flip(array('装置', '測定日時', '測定日', '撮影日', '信号', '倍率', '加速電圧', '作動距離（WD）', 'ライブタイム', 'スキャン数', '保持時間の範囲')));
        if ($keep) echo '<p class="mut" style="margin-top:6px">' . h(implode('　', array_map(fn($k, $v) => $k . '：' . $v, array_keys($keep), $keep))) . '</p>';
        echo '</div>';
    }
    if (trim((string)($s['methods'] ?? '')) !== '') echo '<div class="card rep-block"><h2>実験方法</h2><p style="white-space:pre-wrap">' . h($s['methods']) . '</p></div>';
    echo '<div class="card rep-block"><h2>所見</h2><p style="white-space:pre-wrap">' . h($s['findings'] ?: '（未記入）') . '</p></div></div><script>document.title=' . json_encode('報告書_' . $s['no'], JSON_UNESCAPED_UNICODE) . '</script></body></html>';
}

/* ================= AI（MCP）の窓口：読むだけ ================= */
function kb_api_mcp(): void
{
    header('Content-Type: application/json; charset=utf-8'); header('Cache-Control: no-store');
    $out = function (int $c, array $a): void { http_response_code($c); echo json_encode($a, JSON_UNESCAPED_UNICODE); };
    $tok = (string)KB_API_TOKEN;
    if ($tok === '' || KB_DEMO) { $out(404, array('ok' => false, 'error' => 'AI の窓口は閉じています（KB_API_TOKEN が空）')); return; }
    if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') { $out(405, array('ok' => false, 'error' => 'POST で呼んでください')); return; }
    $ff = kb_dir() . '/mcp_fail.json'; $now = time(); $ip = (string)($_SERVER['REMOTE_ADDR'] ?? '');
    $fails = is_file($ff) ? (json_decode((string)file_get_contents($ff), true) ?: array()) : array();
    $mine = array_values(array_filter($fails[$ip] ?? array(), fn($t) => $t > $now - 600));
    if (count($mine) >= 10) { $out(429, array('ok' => false, 'error' => '合言葉の間違いが続いたため、しばらく止めています')); return; }
    $sent = (string)($_SERVER['HTTP_X_KBUNSEKI_TOKEN'] ?? '');
    if ($sent === '' || !hash_equals($tok, $sent)) { $mine[] = $now; $fails[$ip] = $mine; @file_put_contents($ff, json_encode($fails), LOCK_EX); $out(401, array('ok' => false, 'error' => '合言葉（トークン）が違います')); return; }
    $in = json_decode((string)file_get_contents('php://input'), true);
    if (!is_array($in)) { $out(400, array('ok' => false, 'error' => '本文は JSON で送ってください')); return; }
    $cmd = (string)($in['cmd'] ?? ''); $a = is_array($in['args'] ?? null) ? $in['args'] : array(); $db = kb_db();
    if ($cmd === 'samples') {
        $q = '%' . trim((string)($a['q'] ?? '')) . '%';
        $s = $db->prepare('SELECT id, no, name, client, received, status FROM samples WHERE name LIKE ? OR no LIKE ? OR client LIKE ? ORDER BY received DESC, id DESC LIMIT 100'); $s->execute(array($q, $q, $q));
        $res = $s->fetchAll();
    } elseif ($cmd === 'sample') {
        $s = kb_sample((int)($a['id'] ?? 0));
        if (!$s && !empty($a['no'])) { $x = $db->prepare('SELECT * FROM samples WHERE no = ?'); $x->execute(array((string)$a['no'])); $s = $x->fetch() ?: null; }
        if (!$s) { $out(404, array('ok' => false, 'error' => '試料が見つかりません')); return; }
        $res = kb_sample_digest($s);
    } elseif ($cmd === 'find') {
        $q = trim((string)($a['q'] ?? '')); if ($q === '') { $out(400, array('ok' => false, 'error' => 'q を入れてください')); return; }
        $r = kb_find($q);
        $res = array('gcms_peaks' => array_map(fn($p) => array('sample_no' => $p['no'], 'sample' => $p['sname'], 'rt' => (float)$p['rt'], 'area_pct' => $p['area_pct'], 'name' => $p['name'], 'si' => $p['si']), $r['peaks']),
            'eds_elements' => array_map(fn($e) => array('sample_no' => $e['no'], 'sample' => $e['sname'], 'mass_pct' => $e['mass_pct'], 'atom_pct' => $e['atom_pct']), $r['elements'] ?? array()),
            'samples' => array_map(fn($s) => array('id' => (int)$s['id'], 'no' => $s['no'], 'name' => $s['name'], 'status' => $s['status']), $r['samples']));
    } elseif ($cmd === 'matrix') {
        $m = kb_matrix((string)($a['kind'] ?? 'gcms'), (string)($a['value'] ?? 'area'), max(1, (int)($a['min'] ?? 1)), array());
        $res = array('value' => $m['col'], 'datasets' => array_map(fn($d) => array('id' => (int)$d['id'], 'sample_no' => $d['no'], 'sample' => $d['name'], 'data' => $d['title'] ?: $d['file_name']), $m['datasets']),
            ($m['kind'] === 'eds' ? 'elements' : 'compounds') => array_map(fn($r) => $m['kind'] === 'eds' ? array('element' => $r['name'], 'values_by_dataset_id' => $r['v']) : array('name' => $r['name'], 'cas' => $r['cas'], 'values_by_dataset_id' => $r['v']), array_slice($m['rows'], 0, 300)), 'unnamed_peaks_skipped' => $m['unnamed']);
    } else { $out(400, array('ok' => false, 'error' => '知らない cmd です: ' . $cmd)); return; }
    $out(200, array('ok' => true, 'result' => $res));
}

/* ================= デモの見本 ================= */
function kb_demo_seed(PDO $db): void
{
    $f = KB_HOME . '/demo_seed/seed.php';
    if (is_file($f)) { require $f; kb_demo_seed_run($db); }
}
