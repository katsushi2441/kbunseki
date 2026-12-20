# 置き方

## 必要なもの

- PHP 8.1 以上（PDO SQLite・mbstring・GD・zlib。AI を使うときは curl）
- Apache なら `.htaccess` がそのまま効く。ほかのサーバーでは `kbunseki_data/` と `kbunseki_config.php` を外から読めないようにする
- データベースサーバーは不要（SQLite のファイル1つ）

社内のサーバーでも、PHP が動くレンタルサーバーでも動く。分析データを社外に置きたくないときは、社内のサーバーに置く。

## 手順

1. `public/` の中身をサーバーの好きな場所（例 `/bunseki/`）に置く
   - `kbunseki.php`・`kbunseki_formats.php`・`kbunseki_paper.php`・`kbunseki-mascot.png`・`.htaccess`
   - 前の版から上げるときは、3つの .php を置き換えるだけでよい（足りない表と列は、開いたときに自動で足す）
2. `kbunseki_config.php.example` を `kbunseki_config.php` に名前を変えて同じ場所に置き、次を書く
   - `KB_ORG_NAME`：画面と報告書に出す会社・部署の名前
   - `KB_PASS`：入る合言葉（長いものに）
3. ブラウザで `kbunseki.php` を開き、合言葉で入る
4. 「試料を登録」→ 試料の画面で、機器が書き出したファイルをまとめて落として「取り込む」

## 大きなファイル

GC-MS の ASCII（スペクトルを全部書き出したもの）や AIA は数十MBになることがある。PHP の設定を合わせる。

```
upload_max_filesize = 64M
post_max_size = 200M
memory_limit = 512M
```

`KB_MAX_MB`（1ファイルの上限）も同じ値にする。

## データの置き場と控え

- `kbunseki_data/kbunseki.sqlite`：試料・データ・ピーク・元素
- `kbunseki_data/files/<番号>/`：元のファイル・画像・グラフのデータ

控えは `kbunseki_data/` をまるごと写す。元のファイルも入っているので、取り込み直しもできる。

## heteml などのレンタルサーバー

PHP のバージョンを `.htaccess` で選ぶサーバーでは、`.htaccess` の先頭の行のコメントを外して、そのサーバーの書式で PHP 8 を指定する。
