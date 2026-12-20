#!/usr/bin/env bash
# 手元で画面を試す: tests/serve_local.sh ポート [demo]
# outputs/local/ に public の写し（シンボリックリンク）と試験用の設定を置いて php -S で開く。データは outputs/local/kbunseki_data
set -euo pipefail
cd "$(dirname "$0")/.."
port=${1:?ポート}; d=outputs/local; mkdir -p "$d"
for f in kbunseki.php kbunseki_formats.php kbunseki_paper.php kbunseki-mascot.png; do ln -sf "$PWD/public/$f" "$d/$f"; done
ln -sfn "$PWD/demo/demo_seed" "$d/demo_seed"
if [ "${2:-}" = demo ]; then
  printf "<?php\ndefine('KB_DEMO', true);\ndefine('KB_ORG_NAME', 'デモ分析センター');\n" > "$d/kbunseki_config.php"
else
  printf "<?php\ndefine('KB_API_TOKEN', 'testtoken123');\ndefine('KB_PASS', 'localtest');\ndefine('KB_ORG_NAME', '試験分析センター');\n" > "$d/kbunseki_config.php"
fi
exec php -d upload_max_filesize=64M -d post_max_size=200M -d memory_limit=512M -S 127.0.0.1:$port -t "$d"
