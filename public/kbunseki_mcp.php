<?php
/**
 * Kurage 分析データ台帳 — MCP サーバー（手元の PC に置くブリッジ・1ファイル・依存ライブラリなし）。
 *
 * サーバーに置いた kbunseki.php の AI の窓口（?api=mcp）を、HTTPS 越しに Claude Code / Claude Desktop / Codex などの AI につなぐ。
 * AI は読むだけ：試料の一覧・試料のデータの要約（ピーク・化合物名の候補・元素・撮影の条件・所見・実験方法・解析の記録）・化合物名や元素での横断検索・試料 × 化合物の量の表。
 * 試料の登録、データの取り込み・削除、所見の保存はできない（決めるのは人）。
 *
 * サーバー側の準備: kbunseki_config.php に合言葉を入れる（未定義・空なら窓口は閉じている）
 *   define('KB_API_TOKEN', '（php -r "echo bin2hex(random_bytes(32));" で作った文字列）');
 *
 * 手元の PC での登録（Claude Code）:
 *   claude mcp add kbunseki \
 *     -e KBUNSEKI_URL=https://example.co.jp/bunseki/kbunseki.php \
 *     -e KBUNSEKI_TOKEN=（サーバーに入れた合言葉） \
 *     -- php /path/to/kbunseki_mcp.php
 *
 * プロトコル: MCP stdio transport（JSON-RPC 2.0・1行1メッセージ）。
 * MIT License / (c) 株式会社エクスブリッジ
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

$URL = getenv('KBUNSEKI_URL') ?: '';
$TOKEN = getenv('KBUNSEKI_TOKEN') ?: '';
$AGENT = getenv('KBUNSEKI_AGENT') ?: 'AI';

if ($URL === '' || $TOKEN === '') {
    fwrite(STDERR, "KBUNSEKI_URL と KBUNSEKI_TOKEN を環境変数で渡してください。\n例: claude mcp add kbunseki -e KBUNSEKI_URL=https://example.co.jp/bunseki/kbunseki.php -e KBUNSEKI_TOKEN=xxxx -- php " . __FILE__ . "\n");
    exit(1);
}
if (stripos($URL, 'https://') !== 0 && stripos($URL, 'http://127.0.0.1') !== 0 && stripos($URL, 'http://localhost') !== 0) {
    fwrite(STDERR, "KBUNSEKI_URL は https:// で指定してください（合言葉が平文で流れるため）。\n");
    exit(1);
}

function kb_api(string $cmd, array $args): array
{
    $ch = curl_init($GLOBALS['URL'] . (strpos($GLOBALS['URL'], '?') === false ? '?' : '&') . 'api=mcp');
    curl_setopt_array($ch, [
        CURLOPT_POST => true,
        CURLOPT_POSTFIELDS => json_encode(['cmd' => $cmd, 'args' => $args, 'agent' => $GLOBALS['AGENT']], JSON_UNESCAPED_UNICODE),
        CURLOPT_HTTPHEADER => ['Content-Type: application/json', 'X-KBUNSEKI-Token: ' . $GLOBALS['TOKEN']],
        CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 30, CURLOPT_CONNECTTIMEOUT => 10, CURLOPT_FOLLOWLOCATION => false,
    ]);
    $body = curl_exec($ch); $err = curl_error($ch); $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE); curl_close($ch);
    if ($body === false) { return [false, 'サーバーにつながりません: ' . $err]; }
    $j = json_decode((string)$body, true);
    if (!is_array($j)) { return [false, 'API の応答が JSON ではありません（HTTP ' . $code . '）。KBUNSEKI_URL が kbunseki.php を指しているか確かめてください。']; }
    if (empty($j['ok'])) { return [false, (string)($j['error'] ?? 'エラー（HTTP ' . $code . '）')]; }
    return [true, json_encode($j['result'], JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT)];
}

$S = fn(array $props, array $req = []) => ['type' => 'object', 'properties' => $props ?: new stdClass(), 'required' => $req];
$str = fn(string $d) => ['type' => 'string', 'description' => $d];
$TOOLS = [
    ['name' => 'kb_samples', 'description' => '試料の一覧（ID・依頼番号・試料名・依頼者・受付日・状態）。q で試料名・依頼番号・依頼者を絞れる。新しい順に100件まで。', 'inputSchema' => $S(['q' => $str('絞り込む言葉（例: 異臭、20261216、○○工業）。省くと全部')])],
    ['name' => 'kb_sample', 'description' => '試料1件の中身：目的・所見・実験方法・解析の記録（ソフトと版・設定）と、取り込んだデータごとの条件、GC-MS のピーク（面積の大きい順・化合物名の候補と SI）、EDS の元素（定量）と線の候補。id か no（依頼番号）で指定。', 'inputSchema' => $S(['id' => ['type' => 'integer', 'description' => '試料の ID'], 'no' => $str('依頼番号')])],
    ['name' => 'kb_matrix', 'description' => '量の表：データごとに、化合物（CAS があれば CAS で束ねる）の面積・面積%・濃度、または EDS の定量結果の元素の mass%・atom% を並べる。統計の解析や論文の表の元。化合物名は候補で同定ではない。', 'inputSchema' => $S(['kind' => $str('gcms（既定）・chrom（GC・HPLC）・eds（元素）'), 'value' => $str('化合物は area（既定）・area_pct・conc、元素は mass_pct（既定）・atom_pct'), 'min' => ['type' => 'integer', 'description' => 'いくつ以上のデータに出た化合物だけにする（既定 1）']])],
    ['name' => 'kb_find', 'description' => '化合物名（候補）・CAS 番号・元素記号（Fe など。大文字小文字を区別）・試料名で、過去の試料を横断して探す。', 'inputSchema' => $S(['q' => $str('探す言葉（例: Toluene、108-88-3、Si）')], ['q'])],
];
$MAP = ['kb_samples' => 'samples', 'kb_sample' => 'sample', 'kb_find' => 'find', 'kb_matrix' => 'matrix'];

function reply($id, array $result): void { fwrite(STDOUT, json_encode(['jsonrpc' => '2.0', 'id' => $id, 'result' => $result], JSON_UNESCAPED_UNICODE) . "\n"); fflush(STDOUT); }
function reply_err($id, int $code, string $msg): void { fwrite(STDOUT, json_encode(['jsonrpc' => '2.0', 'id' => $id, 'error' => ['code' => $code, 'message' => $msg]], JSON_UNESCAPED_UNICODE) . "\n"); fflush(STDOUT); }

while (($line = fgets(STDIN)) !== false) {
    $line = trim($line);
    if ($line === '') { continue; }
    $m = json_decode($line, true);
    if (!is_array($m)) { reply_err(null, -32700, 'Parse error'); continue; }
    $id = $m['id'] ?? null;
    $method = (string)($m['method'] ?? '');
    if ($id === null) { continue; }   // 通知（notifications/initialized など）には返事をしない
    switch ($method) {
        case 'initialize':
            reply($id, ['protocolVersion' => (string)($m['params']['protocolVersion'] ?? '2025-06-18'), 'capabilities' => ['tools' => new stdClass()],
                'serverInfo' => ['name' => 'kbunseki', 'version' => '1.0.0'],
                'instructions' => 'Kurage 分析データ台帳（分析機器が書き出したファイルを試料ごとに取り込む台帳）を読むだけの窓口です。過去に同じ化合物・元素が出た試料を探す、報告書の所見の下書きを手伝う、といった使い方をします。化合物名はライブラリ検索の候補で、同定ではありません。試料の登録・データの取り込み・所見の保存はできません。']);
            break;
        case 'ping': reply($id, []); break;
        case 'tools/list': reply($id, ['tools' => $TOOLS]); break;
        case 'tools/call':
            $name = (string)($m['params']['name'] ?? '');
            $args = (array)($m['params']['arguments'] ?? []);
            if (!isset($MAP[$name]) || (false)) {
                reply($id, ['content' => [['type' => 'text', 'text' => 'この道具は使えません: ' . $name]], 'isError' => true]); break;
            }
            [$ok, $text] = kb_api($MAP[$name], $args);
            reply($id, ['content' => [['type' => 'text', 'text' => $text]], 'isError' => !$ok]);
            break;
        default: reply_err($id, -32601, 'Method not found: ' . $method);
    }
}
