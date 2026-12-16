<?php
// 読み取りの確かめ: php tests/parse_cli.php ファイル…
require __DIR__ . '/../public/kbunseki_formats.php';
foreach (array_slice($argv, 1) as $f) {
    $t = microtime(true);
    try {
        $r = kb_parse(basename($f), file_get_contents($f));
        if (isset($r['multi'])) { echo "== " . basename($f) . " : " . count($r['multi']) . "本に分けた（1本目を表示）\n"; $r = $r['multi'][0]; }
        printf("== %s  [%s / %s] %.2fs\n", basename($f), $r['kind'], $r['format'], microtime(true) - $t);
        foreach ($r['meta'] as $k => $v) echo "  $k: $v\n";
        if (!empty($r['series'])) printf("  series: %d点 x %.3f..%.3f ymax %.0f\n", count($r['series']['x']), min($r['series']['x']), max($r['series']['x']), max($r['series']['y']));
        $pk = $r['peaks'] ?? array(); echo "  peaks: " . count($pk) . "\n";
        foreach (array_slice($pk, 0, 8) as $p) { unset($p['spectrum']); echo '    ' . json_encode($p, JSON_UNESCAPED_UNICODE) . "\n"; }
        foreach ($r['elements'] ?? array() as $e) echo '    el ' . json_encode($e) . "\n";
    } catch (Throwable $e) { echo "== " . basename($f) . "  ERROR: " . $e->getMessage() . " @" . $e->getLine() . "\n"; }
}
