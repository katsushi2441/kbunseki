# AI のつなぎ方

AI には2つの使い方がある。どちらも設定しなければ動かない（閉じている）。

## 1. 所見の下書き（画面のボタン）

試料の画面の「AI に下書きを書かせる」で、取り込んだデータ（ピーク・化合物名の候補と SI・元素・撮影の条件）だけを根拠に、報告書の所見の下書きを書く。
下書きは入力欄に入るだけで、「所見を保存」を押すまで保存されない。

`kbunseki_config.php` に、OpenAI 互換の chat/completions の URL・鍵・モデルを書く。

```php
// 社内の Ollama（分析データを社外に出さない）
define('KB_AI_URL', 'http://192.168.0.10:11434/v1/chat/completions');
define('KB_AI_KEY', '');
define('KB_AI_MODEL', 'gemma3:12b');
```

AI に送るのは、ピークの表の上位・元素・撮影の条件・試料名と目的。元のファイルや画像は送らない。
社外の AI（クラウドの API）を使うときは、試料名や依頼者名が送られることを社内の決まりに照らして確かめる。

AI への指示（`kb_ai_draft()`）の決まり:
- 数字・化合物名・元素はデータにあるものだけ。化合物名は「ライブラリ検索の候補」として書き、同定と言い切らない
- EDS の重なる線は候補として書く。SEM は条件だけで、像の中身は推測しない
- 最後に「確かめてほしいこと」を2〜4個

## 2. Claude などから読む（MCP）

Claude Code・Claude Desktop などの AI から、試料とデータを読み、化合物名・元素で過去の試料を探し、量の表を読める。`kb_sample` には解析の記録と実験方法も入る。読むだけで、登録・取り込み・削除・所見の保存はできない。

サーバー側: `kbunseki_config.php` に合言葉を書く。

```php
define('KB_API_TOKEN', '（php -r "echo bin2hex(random_bytes(32));" で作った文字列）');
```

手元の PC: `kbunseki_mcp.php` を置いて登録する（PHP 8 と curl が要る）。

```
claude mcp add kbunseki \
  -e KBUNSEKI_URL=https://example.co.jp/bunseki/kbunseki.php \
  -e KBUNSEKI_TOKEN=（サーバーに入れた合言葉） \
  -- php /path/to/kbunseki_mcp.php
```

道具:

| 名前 | 中身 |
|---|---|
| `kb_samples` | 試料の一覧（q で絞り込み） |
| `kb_sample` | 試料1件の中身（目的・所見・データごとの条件・ピーク・元素） |
| `kb_find` | 化合物名・CAS・元素記号・試料名で横断して探す |
| `kb_matrix` | 試料 × 化合物（GC-MS・GC/HPLC）か試料 × 元素の量の表 |

合言葉の間違いが10分に10回を超えた接続元は、しばらく止める。URL は https で指定する。
