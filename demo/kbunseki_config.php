<?php
/** デモ（https://proto.exbridge.jp/kbunseki/）の設定。訪問者ごとに別の見本データを作り、2日で消す。AI の合言葉は配置のときに足す。 */
define('KB_ORG_NAME', 'くらげ分析センター（デモ）');
define('KB_DEMO', true);
define('KB_MAX_MB', 20);
// デモの AI は gemma4（当社サーバーの共通の中継 :18343 経由）。デモで DeepSeek は使わない。
define('KB_AI_URL', 'http://exbridge.ddns.net:18343/v1/chat/completions');
define('KB_AI_MODEL', 'gemma4:12b-it-qat');
