<?php
// デモのトップ：Kurage 分析データ台帳 の説明。台帳の画面は kbunseki.php
$url = 'https://proto.exbridge.jp/kbunseki/';
$kapp = '46e84150d5cf5968';   // kappstore の商品ID（出品したら入れる）
$title = '分析データ管理システム｜GC-MS・HPLC・SEM・EDSのデータを試料ごとに台帳へ（Kurage 分析データ台帳）';
$desc = '島津GCMSsolution・LabSolutionsのASCII書き出し、AIA（netCDF）、日本電子SEMの条件ファイルと画像、EDSのEMSAを取り込み、試料ごとの台帳にする分析データ管理システムのデモです。クロマトグラム・マススペクトル・SEM像を1画面で見て、化合物名や元素で過去の試料を探し、報告書を印刷できます。';
$share = '【Kurage 分析データ台帳】GC-MS・HPLC・SEM・EDSが書き出したファイルを試料ごとの台帳に取り込み、化合物名や元素で過去の試料を探せる分析データ管理システムのデモ。';
$faq = array(
    array('どの分析機器のデータを取り込めますか？', '島津のGC-MS（GCMSsolutionのASCII書き出しとAIA）、島津のGC・HPLC（LabSolutions・LCsolution・GCsolutionのASCII書き出し）、日本電子のSEM（画像と、横に保存される条件の.txt）、EDSのスペクトル（EMSA形式）と定量結果のCSVです。他社のGC・HPLC・GC-MSも、AIA（netCDF）に書き出せば取り込めます。'),
    array('GCMSsolutionのデータファイル（.qgd）をそのまま入れられますか？', '入れられません。.qgdは島津のソフトの中の形式なので、GCMSsolutionの「ファイル変換」でASCIIかAIAに書き出してから入れます。化合物名（ライブラリ検索の結果）を台帳に載せたいときはASCIIで書き出します。'),
    array('化合物の同定はしてくれますか？', 'しません。GC-MSの化合物名は、機器のソフトのライブラリ検索の結果（候補と類似度SI）をそのまま載せます。AIAには検索の結果が入らないので、ピークの位置とマススペクトルだけが出ます。'),
    array('過去に同じ成分が出た試料を探せますか？', '探せます。化合物名・CAS番号・元素記号（FeやSiなど）・試料名で、取り込んだすべての試料を横断して探せます。化合物・元素ごとに、何件の試料で出たかの一覧もあります。'),
    array('AIは何をしますか？', '取り込んだデータ（ピークの表・化合物名の候補・元素・撮影の条件）だけを根拠に、報告書の所見の下書きを書きます。保存するのは人です。社内のOllamaなどにつなげば、分析データを社外に出さずに使えます。'),
    array('データはどこに置かれますか？', '自社のサーバーやレンタルサーバーに置いたPHPとSQLiteのファイルに入ります。外部のクラウドサービスへは送りません（AIを社外のサービスにつないだときは、所見の下書きのための要約だけが送られます）。'),
);
$ld = array('@context' => 'https://schema.org', '@graph' => array(
    array('@type' => 'WebPage', 'name' => $title, 'url' => $url, 'description' => $desc, 'inLanguage' => 'ja'),
    array('@type' => 'SoftwareApplication', 'name' => 'Kurage 分析データ台帳', 'applicationCategory' => 'BusinessApplication', 'operatingSystem' => 'Web（PHP）',
          'url' => $url, 'image' => $url . 'kbunseki-ogp.png', 'description' => $desc, 'publisher' => array('@type' => 'Organization', 'name' => '株式会社エクスブリッジ', 'url' => 'https://exbridge.jp/')),
    array('@type' => 'FAQPage', 'mainEntity' => array_map(fn($q) => array('@type' => 'Question', 'name' => $q[0], 'acceptedAnswer' => array('@type' => 'Answer', 'text' => $q[1])), $faq)),
    array('@type' => 'BreadcrumbList', 'itemListElement' => array(
        array('@type' => 'ListItem', 'position' => 1, 'name' => 'デモ一覧', 'item' => 'https://proto.exbridge.jp/'),
        array('@type' => 'ListItem', 'position' => 2, 'name' => 'Kurage 分析データ台帳', 'item' => $url))),
));
function e($s) { return htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8'); }
?><!doctype html>
<html lang="ja"><head>
<meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">
<title><?= e($title) ?></title>
<meta name="description" content="<?= e($desc) ?>">
<link rel="canonical" href="<?= e($url) ?>">
<meta name="robots" content="index,follow,max-image-preview:large">
<meta name="color-scheme" content="light only">
<meta property="og:type" content="website"><meta property="og:site_name" content="株式会社エクスブリッジ">
<meta property="og:title" content="<?= e($title) ?>"><meta property="og:description" content="<?= e($desc) ?>">
<meta property="og:url" content="<?= e($url) ?>"><meta property="og:image" content="<?= e($url) ?>kbunseki-ogp.png"><meta property="og:image:width" content="1200"><meta property="og:image:height" content="630"><meta property="og:locale" content="ja_JP">
<meta name="twitter:card" content="summary_large_image"><meta name="twitter:image" content="<?= e($url) ?>kbunseki-ogp.png">
<script type="application/ld+json"><?= json_encode($ld, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_HEX_TAG) ?></script>
<style>
:root{--b:#2f6fb3;--bd:#1d4f86;--ink:#12202f;--mut:#5d6b7a;--line:#dbe3ec;--paper:#f3f6fa}
*{box-sizing:border-box}html,body{overflow-x:hidden;max-width:100%}
body{margin:0;background:var(--paper);color:var(--ink);font-family:-apple-system,BlinkMacSystemFont,"Segoe UI","Hiragino Sans","Noto Sans JP",sans-serif;line-height:1.8}
img{max-width:100%;height:auto}
.wrap{width:min(1060px,calc(100% - 32px));margin:0 auto}
header{background:#fff;border-bottom:1px solid var(--line)}
header .wrap{display:flex;align-items:center;gap:10px;padding:12px 0}
header a.brand{display:flex;align-items:center;gap:9px;color:var(--ink);text-decoration:none;font-weight:900}
.brand-mark{width:32px;height:32px;object-fit:contain}
.hero{display:grid;grid-template-columns:minmax(0,1.4fr) minmax(0,.8fr);gap:28px;align-items:center;padding:36px 0 18px}
.hero>*{min-width:0}
.eyebrow{display:inline-block;background:#e8f0fa;color:var(--bd);border-radius:99px;padding:4px 12px;font-size:12.5px;font-weight:900}
h1{font-size:clamp(25px,5.4vw,40px);line-height:1.35;margin:12px 0}
.lead{color:var(--mut);font-size:16.5px;margin:0 0 14px}
.mascot{width:240px;height:auto;object-fit:contain;justify-self:center}
.btns{display:flex;gap:10px;flex-wrap:wrap}
.btn{display:inline-flex;align-items:center;gap:6px;background:var(--b);color:#fff;font-weight:900;text-decoration:none;padding:13px 24px;border-radius:999px;border:0;font-size:16px;font-family:inherit;cursor:pointer}
.btn.ghost{background:#fff;color:var(--bd);border:1.5px solid var(--b)}
.pshare{display:flex;gap:8px;flex-wrap:wrap;align-items:center;margin:0 0 18px}
.pshare .btn{padding:7px 15px;font-size:13.5px;background:#fff;color:var(--ink);border:1.5px solid #b9c7d2}
.pshare .btn.xb{background:#12202f;color:#fff;border-color:#12202f}.pshare .ok{font-size:13px;color:var(--bd);font-weight:800}
.hint{font-size:13px;color:var(--mut);margin-top:8px}
section{padding:22px 0}
h2{font-size:23px;margin:0 0 12px}
.grid3{display:grid;grid-template-columns:repeat(3,minmax(0,1fr));gap:14px}
.grid2{display:grid;grid-template-columns:repeat(2,minmax(0,1fr));gap:14px}
.card{background:#fff;border:1px solid var(--line);border-radius:16px;padding:18px 20px;box-shadow:0 1px 2px rgba(18,32,47,.04);min-width:0}
.card h3{margin:0 0 6px;font-size:17px}.card p{margin:0;font-size:15px;color:#33454f}
.tag{display:inline-block;font-size:12px;font-weight:900;color:var(--bd);background:#e8f0fa;border-radius:99px;padding:2px 10px;margin-bottom:8px}
.rule{border-left:6px solid var(--b)}
.steps{counter-reset:s;display:grid;grid-template-columns:repeat(3,minmax(0,1fr));gap:14px}
.steps .card::before{counter-increment:s;content:counter(s);display:inline-flex;width:30px;height:30px;border-radius:50%;background:var(--b);color:#fff;font-weight:900;align-items:center;justify-content:center;margin-bottom:8px}
details{background:#fff;border:1px solid var(--line);border-radius:12px;padding:12px 16px;margin:0 0 10px}
summary{font-weight:800;cursor:pointer}details p{margin:8px 0 0;color:#33454f}
footer{padding:26px 0 36px;text-align:center;font-size:13px;color:var(--mut)}footer a{color:var(--mut)}
[hidden]{display:none!important}
@media(max-width:760px){.hero,.grid3,.grid2,.steps{grid-template-columns:minmax(0,1fr)}.mascot{width:170px}}
</style><script>(function(){var s=document.createElement("script");s.src="https://kurage.exbridge.jp/simpletrack.php?url="+encodeURIComponent(location.href)+"&ref="+encodeURIComponent(document.referrer);s.async=true;document.head.appendChild(s)})();</script></head><body>
<header><div class="wrap"><a class="brand" href="./"><img class="brand-mark" src="https://exbridge.jp/images/logo-mark-128.png" width="32" height="32" alt="株式会社エクスブリッジ">Kurage 分析データ台帳</a></div></header>
<main class="wrap">
<div class="hero">
  <div>
    <span class="eyebrow">GC-MS・HPLC・SEM・EDS の分析データの管理に</span>
    <h1>機器が書き出したファイルを、試料ごとの台帳に。</h1>
    <p class="lead">GC-MS・HPLC・SEM・EDS のファイルをまとめて落とすだけで、試料ごとの台帳に入ります。クロマトグラムとマススペクトル、SEM の像と撮影の条件、EDS のスペクトルを1つの画面で見て、化合物名や元素で過去の試料を探せます。</p>
    <div class="pshare">
      <a class="btn xb" target="_blank" rel="noopener" href="https://x.com/intent/post?<?= e(http_build_query(array('text' => $share, 'url' => $url . '#ref=x-share-kbunseki'))) ?>">𝕏 Xで共有</a>
      <button class="btn cp" type="button" data-copy="<?= e($share . "\n" . $url . '#ref=copy-kbunseki') ?>">紹介文とURLをコピー</button>
      <span class="ok" hidden>コピーしました</span>
    </div>
    <div class="btns"><a class="btn" href="kbunseki.php">デモを開く</a></div>
    <p class="hint">デモには、公開されている試験データ（GC-MS・HPLC・SEM・EDS）の見本が入っています。手元の機器が書き出したファイルを入れて試すこともできます（あなた専用で、2日で消えます）。</p>
  </div>
  <img class="mascot" src="https://kurage.exbridge.jp/images/kurage-mascot-cutout.png" width="240" height="240" alt="Kurage のマスコット">
</div>

<section><h2>できること</h2><div class="grid3">
  <div class="card"><span class="tag">取り込み</span><h3>ファイルをまとめて落とすだけ</h3><p>形式は中身で見分けます。GCMSsolution のバッチ書き出し（1つのファイルに何本も）や、HPLC の複数の検出器は、1本ずつのデータに分けて入ります。</p></div>
  <div class="card"><span class="tag">GC-MS</span><h3>ピークを押すと、マススペクトル</h3><p>TIC のクロマトグラムとピークの表（保持時間・面積%・ライブラリ検索の候補・SI・CAS）。ピークの行を押すと、そのピークのマススペクトルが出ます。</p></div>
  <div class="card"><span class="tag">GC・HPLC</span><h3>検出器ごとのクロマトグラム</h3><p>LabSolutions の書き出しから、検出器・チャンネルごとのグラフとピークの表、定量した成分の濃度を取り込みます。</p></div>
  <div class="card"><span class="tag">SEM</span><h3>像と撮影の条件をいっしょに</h3><p>日本電子の SEM が画像の横に保存する条件のファイルから、倍率・加速電圧・WD・撮影日・スケールバーと1画素の長さを読みます。</p></div>
  <div class="card"><span class="tag">EDS</span><h3>スペクトルと線の候補</h3><p>EMSA 形式のスペクトルの山ごとに、近い特性X線の線を候補として並べます。定量結果の CSV からは元素の mass%・atom% を取り込みます。</p></div>
  <div class="card"><span class="tag">検索・報告</span><h3>化合物名・元素で過去の試料を探す</h3><p>トルエンが出た試料、鉄が出た試料を横断して探せます。試料ごとの報告書を、グラフ・表・所見つきで印刷できます。</p></div>
</div></section>

<section><h2>論文・研究のために</h2><div class="grid3">
  <div class="card"><span class="tag">重ねて比べる</span><h3>試料をまたいでクロマトグラムを重ねる</h3><p>最大12本。最大を100にそろえる、縦にずらす、横軸の範囲を絞る、凡例の文字を書き替える、ができます。</p></div>
  <div class="card"><span class="tag">論文用の図</span><h3>幅85mm・170mm の SVG で保存</h3><p>投稿先の1段組・2段組の幅で、拡大しても線がぼやけない図を出します。軸は日本語か英語、白黒（線の種類で見分ける）も選べます。</p></div>
  <div class="card"><span class="tag">量の表</span><h3>試料 × 化合物、試料 × 元素の表</h3><p>GC-MS の面積・面積%、HPLC の濃度、EDS の mass% を試料ごとの列に並べ、CSV で出します。統計のソフトにそのまま渡せます。</p></div>
  <div class="card"><span class="tag">解析の記録</span><h3>使ったソフト・版・設定を残す</h3><p>機器のソフトや OSS で解析したときの条件を、試料ごとに残します。あとから論文を書くときに「何で解析したか」で困りません。</p></div>
  <div class="card"><span class="tag">実験方法</span><h3>測定の条件から「実験方法」の下書き</h3><p>取り込んだ装置・カラム・加速電圧などの条件と解析の記録から、ひな形を書き出します。AI に日本語・英語で整えさせることもできます。</p></div>
  <div class="card"><span class="tag">補足資料</span><h3>元データ一式を zip で</h3><p>元のファイル・表・図・条件・実験方法と SHA-256 を1つにまとめます。依頼者・目的・所見は入れません。</p></div>
</div></section>

<section><h2>使い方</h2><div class="steps">
  <div class="card"><h3>試料を登録する</h3><p>依頼番号・試料名・依頼者・目的を入れます。依頼番号は空なら日付から自動で付きます。</p></div>
  <div class="card"><h3>ファイルを落とす</h3><p>機器のソフトで書き出したファイル（ASCII・AIA・SEM の条件と画像・EMSA）を、まとめて落として取り込みます。</p></div>
  <div class="card"><h3>見て、所見を書いて、印刷</h3><p>グラフと表を見て所見を書きます。AI に下書きを書かせることもできます。報告書の形で印刷します。</p></div>
</div></section>

<section><h2>できないこと</h2><div class="grid2">
  <div class="card rule"><h3>機器のデータファイルそのものは読めません</h3><p>GCMSsolution の .qgd や LabSolutions の .lcd は、機器のソフトで ASCII か AIA に書き出してから入れます。</p></div>
  <div class="card rule"><h3>化合物の同定や元素の判定はしません</h3><p>化合物名は機器のソフトのライブラリ検索の候補をそのまま載せます。EDS の線は候補の目安です。決めるのは分析する人です。</p></div>
</div></section>

<section><h2>よくあるご質問</h2>
<?php foreach ($faq as $q): ?><details><summary><?= e($q[0]) ?></summary><p><?= e($q[1]) ?></p></details>
<?php endforeach; ?>
</section>

<section><div class="card" style="text-align:center"><h2 style="margin-bottom:6px">自社の分析室で使いたい方へ</h2>
<p>PHP が動く社内のサーバーやレンタルサーバーに置くだけで動くシステムです。ソースコードごとお渡しするので、月額はかかりません。お使いの機器の書き出しファイルに合わせた調整や、既存のデータの取り込み、設置までご相談いただけます。</p>
<p class="btns" style="justify-content:center;margin-top:12px"><?php if ($kapp !== ''): ?><a class="btn" href="https://kappstore.exbridge.jp/app.php?id=<?= e($kapp) ?>#ref=kbunseki-demo">導入版を見る</a><?php endif; ?><a class="btn ghost" href="https://exbridge.jp/contact.php?ref=kbunseki-demo&amp;subject=<?= rawurlencode('「Kurage 分析データ台帳」の導入について') ?>#form">導入について相談する</a></p></div></section>
<section><p class="hint">デモの見本のデータ: ANDI プロジェクトの試験データ（LGPL-2.1）、Andrew Tolonen 氏の LabSolutions の書き出し（MIT）、probelab-reimager の SEM・EDS の試験データ（MIT）。</p></section>
</main>
<footer><a href="https://proto.exbridge.jp/">デモ一覧</a>　｜　<a href="https://exbridge.jp/">株式会社エクスブリッジ</a>
<p style="margin:6px 0">これはデモです。</p><script src="https://kurage.exbridge.jp/partner-bar.js" defer></script></footer>
<script>document.querySelectorAll("[data-copy]").forEach(function(b){b.onclick=function(){var t=b.dataset.copy,ok=b.parentNode.querySelector(".ok");function done(){if(ok){ok.hidden=false;setTimeout(function(){ok.hidden=true},2500)}}
if(navigator.clipboard&&navigator.clipboard.writeText){navigator.clipboard.writeText(t).then(done)}else{var a=document.createElement("textarea");a.value=t;document.body.appendChild(a);a.select();document.execCommand("copy");a.remove();done()}}});</script>
</body></html>
