<?php

/*
|--------------------------------------------------------------------------
| 每週 SQLite 釋出（HuggingFace cbdb/cbdb-sqlite）
|--------------------------------------------------------------------------
|
| 由 scripts/weekly-sqlite-sync-and-oidc-purge.sh 經 artisan 讀取。詳見
| docs/SQLITE_DATA_RELEASE.md。改了 .env 之後要重跑 config:cache。
|
*/

return [
    // latest.zip／latest.json／public/latest.zip 裡 BIOG_MAIN 的人數上限。
    //
    // 超過時，**只在 latest 那一份**從 BIOG_MAIN 刪掉 c_personid 最大的那些列，保留最小的 N 筆；
    // history/ 底下的版本與 metadata/ 底下的逐日 metadata 一律是完整匯出，不受影響。
    // 只刪 BIOG_MAIN：其他表裡指向被刪人物的列照樣保留（釋出檔不帶外鍵約束）。
    //
    // 留空或 0＝不限制（預設，行為與加這個設定之前相同）。其他非正整數的值會讓釋出失敗
    // （fail-closed：設錯了寧可這週不發，也不要悄悄發出一份沒有裁減的 latest）。
    //
    // 保留原始字串，由 cbdb:build-sqlite-latest 驗證；不要在這裡 (int) 轉型——那會把 "abc"
    // 靜默變成 0（＝不限制）。
    'latest_max_persons' => env('SQLITE_LATEST_MAX_PERSONS'),
];
