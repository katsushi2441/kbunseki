<?php
/**
 * デモの見本（訪問者ごとの置き場を作るときに1回だけ取り込む）。
 * 見本のファイルは、公開されている試験データのうち、デモで使ってよいライセンスのものだけ（出どころは NOTICE.txt）。
 */
function kb_demo_seed_run(PDO $db): void
{
    $dir = __DIR__ . '/files/';
    $samples = array(
        array('GC-MS の見本（公開の試験データ）', '見本：ANDI プロジェクトの試験データ', 'GC-MS の AIA（netCDF）の取り込みの見本。化合物名は入っていないので、TIC から山を拾って、山ごとのマススペクトルを出す。',
            array('HP_MS.CDF')),
        array('HPLC の見本（公開の試験データ）', '見本：LabSolutions と AIA の試験データ', 'HPLC の取り込みの見本。LabSolutions の ASCII 書き出し（検出器・チャンネルごとに1本）と、AIA のクロマトグラム（積分の結果つき）。',
            array('tolonen_multichannel_chrom.txt', 'VARIAN1.CDF')),
        array('鉱物試料の SEM 観察と EDS（公開の試験データ）', '見本：probelab-reimager の試験データ', '日本電子の装置（条件のファイルの装置名は 8530F）で撮った像と撮影の条件、EDS のスペクトル（EMSA）の取り込みの見本。',
            array('probelab_Standard_BSE_640-800.txt', 'probelab_Standard_BSE_640-800.bmp', 'probelab_Standard_BSE_100x_1024.txt', 'probelab_Standard_BSE_100x_1024.jpg', 'probelab_Extracted_Spectrum.emsa', 'probelab_128_pt1.psmsa')),
    );
    $day = 0;
    foreach ($samples as [$name, $client, $purpose, $files]) {
        $no = date('Ymd', strtotime('-' . (3 - $day) . ' days')) . '-01';
        $db->prepare('INSERT INTO samples (no, name, client, received, status, purpose, findings, created_at, updated_at) VALUES (?,?,?,?,?,?,?,?,?)')
           ->execute(array($no, $name, $client, date('Y-m-d', strtotime('-' . (3 - $day) . ' days')), KB_STATUSES[0], $purpose, '', kb_now(), kb_now()));
        $id = (int)$db->lastInsertId();
        $list = array(); foreach ($files as $f) $list[] = array('name' => $f, 'tmp' => $dir . $f);
        kb_import($id, $list);
        $day++;
    }
}
