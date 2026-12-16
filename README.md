# Kurage 分析データ台帳（kbunseki）

分析機器が書き出したファイル（GC-MS・GC/HPLC・SEM・EDS）を、依頼・試料ごとの台帳に取り込むシステム。
クロマトグラムとピーク・マススペクトル・SEM の像と撮影の条件・EDS のスペクトルを1つの画面で見て、
化合物名や元素で過去の試料を探し、報告書の形で印刷する。所見の下書きは AI が書き、決めるのは人。

- MIT License / 株式会社エクスブリッジ
- 置き方: [docs/01_setup.md](docs/01_setup.md)
- AI（所見の下書き・Claude などから読む MCP）: [docs/02_ai_mcp.md](docs/02_ai_mcp.md)
- 機器からの書き出し方と、読める形式: [docs/03_formats.md](docs/03_formats.md)

## できること

- 試料（依頼番号・試料名・依頼者・受付日・目的・状態）の登録と一覧
- 機器が書き出したファイルを、いくつでもまとめてドラッグして取り込む（形式は中身で見分ける）
- GC-MS：TIC のクロマトグラム、ピークの表（保持時間・面積%・ライブラリ検索の候補・SI・CAS）、ピークを押すとマススペクトル
- GC・HPLC：検出器・チャンネルごとのクロマトグラムとピークの表（濃度・単位があれば一緒に）
- SEM：像と撮影の条件（装置・信号・倍率・加速電圧・WD・撮影日・スケールバー・1画素の長さ）
- EDS：スペクトルと、山ごとの特性X線の線の候補（重なる線は並べて出す）、定量結果（mass%・atom%）
- 化合物名・CAS 番号・元素記号・試料名で、過去の試料を横断して探す。化合物・元素ごとに何件の試料で出たかの一覧
- 報告書の印刷（試料の情報・グラフ・ピークの表・元素・撮影の条件・所見）。表は CSV でも出せる
- AI に所見の下書きを書かせる（取り込んだ数字だけを根拠に。保存するのは人）
- AI（MCP）の窓口。Claude などから、試料・データの要約を読み、化合物名・元素で探せる（読むだけ）

## 読める形式

| 機器 | 形式 |
|---|---|
| GC-MS | AIA（ANDI netCDF・.cdf）／島津 GCMSsolution の ASCII 書き出し（.txt。ピークの表・ライブラリ検索の結果・TIC・スペクトル・定量の結果。バッチで1つのファイルに何本も入ったものは1本ずつに分ける） |
| GC・HPLC | 島津 LabSolutions（LCsolution・GCsolution）の ASCII 書き出し／AIA（.cdf のクロマトグラム） |
| SEM | 日本電子の SEM が画像の横に保存する条件の .txt と、同じ名前の画像（.bmp・.jpg・.png・無圧縮の .tif） |
| EDS | EMSA/MAS（.msa・.emsa。ISO 22029）／定量結果の CSV（「元素」と「mass%」か「atom%」の列があるもの） |

日本語の Windows のソフトが書く Shift_JIS のファイルも読む。機器メーカーのソフトや外部のライブラリは使わず、公開されている形式の決まりだけで読む。

## できないこと

- 機器のデータファイルそのもの（GCMSsolution の .qgd、LabSolutions の .lcd など）は読めない。機器のソフトで AIA か ASCII に書き出してから入れる
- 機器の操作・測定の自動化はしない
- 化合物の同定はしない（GC-MS の化合物名は、機器のソフトのライブラリ検索の結果をそのまま載せる。AIA には名前が入らない）
- EDS の線の候補は、山のエネルギーが近い線を並べた目安。元素の判定は定量や標準試料で人が確かめる

## 置き方（要約）

必要: PHP 8.1 以上・PDO SQLite・mbstring・GD・zlib（curl は AI を使うときだけ）。データベースサーバーは不要。

1. `public/` の中身（`kbunseki.php`・`kbunseki_formats.php`・`kbunseki-mascot.png`・`.htaccess`）をサーバーに置く
2. `kbunseki_config.php.example` を `kbunseki_config.php` という名前で同じ場所に置き、会社名と合言葉を書く
3. `kbunseki.php` を開いて合言葉で入り、試料を登録してファイルを入れる

データは `kbunseki_data/`（SQLite と元のファイル）に入る。初回に `.htaccess`（外から読めない設定）を自動で置く。

## 中身

| 場所 | 内容 |
|---|---|
| `public/kbunseki.php` | 画面（試料・データ・検索・報告書・AI の窓口） |
| `public/kbunseki_formats.php` | ファイルを読む部分（netCDF・GCMSsolution・LabSolutions・日本電子 SEM・EMSA・定量 CSV・TIFF） |
| `public/kbunseki_mcp.php` | 手元の PC に置く MCP のブリッジ |
| `demo/` | デモ（proto.exbridge.jp）の説明ページ・設定・見本のデータ（出どころは `demo/demo_seed/NOTICE.txt`） |
| `tests/` | 読み取りの確かめ（`parse_cli.php`）・手元で画面を開く（`serve_local.sh`）・通しの試験（`e2e.py`） |
| `scripts/build_package.sh` | 配布用の zip を作る |

試験に使った各社の見本ファイル（`samples_ref/`）は、ライセンスの都合で配布物にもリポジトリにも入れない。
