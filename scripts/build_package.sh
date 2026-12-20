#!/usr/bin/env bash
# 配布用の zip を作る（設定の見本・説明書つき。合言葉・データ・デモの設定と見本・各社の見本ファイルは入れない）
set -euo pipefail
cd "$(dirname "$0")/.."
out=outputs/kurage-bunseki.zip; tmp=$(mktemp -d); d="$tmp/kurage-bunseki"
mkdir -p "$d/docs"
cp public/kbunseki.php public/kbunseki_formats.php public/kbunseki_paper.php public/kbunseki_mcp.php public/kbunseki_config.php.example public/kbunseki-mascot.png public/.htaccess README.md LICENSE "$d/"
cp docs/01_setup.md docs/02_ai_mcp.md docs/03_formats.md "$d/docs/"
for f in kbunseki.php kbunseki_formats.php kbunseki_paper.php kbunseki_mcp.php; do php -l "$d/$f" >/dev/null; done
[ ! -e "$d/kbunseki_config.php" ] && [ ! -e "$d/kbunseki_data" ] && [ ! -e "$d/samples_ref" ] && [ ! -e "$d/demo_seed" ] || { echo "設定かデータが混ざった。止める" >&2; exit 1; }
rm -f "$out"; (cd "$tmp" && zip -qr - kurage-bunseki) > "$out"; rm -rf "$tmp"
unzip -l "$out" | tail -3
