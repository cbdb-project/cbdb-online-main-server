#!/bin/bash
#
# 每週 SQLite 匯出並同步到 HuggingFace，最後順便清理 OIDC 過期 token
#
# 功能：
#   1. 執行 export-daily-sqlite.sh 匯出資料庫
#   2. 壓縮為 cbdb_YYYYMMDD.zip（zip 內為平面檔名）
#   3. 若設了 SQLITE_LATEST_MAX_PERSONS 且 BIOG_MAIN 超量，另產生裁減版給 latest.zip／latest.json
#      （history/ 與 metadata/ 一律是完整版，見 docs/SQLITE_DATA_RELEASE.md）
#   4. 上傳到 HuggingFace datasets/cbdb/cbdb-sqlite
#   5. （附帶）php artisan passport:purge --expired --hours=24，失敗不影響釋出
#
# 前置要求：
#   - zip (zip 命令)
#   - hf CLI (pipx install huggingface-hub)
#   - HuggingFace 認證（二擇一）：
#     1. hf auth login（推薦，token 存於 ~/.cache/huggingface/）
#     2. HF_TOKEN 環境變數
#
# 使用方式：
#   ./scripts/weekly-sqlite-sync-and-oidc-purge.sh
#
# Cron 設定範例（每週日凌晨 3 點）：
#   0 3 * * 0 /path/to/scripts/weekly-sqlite-sync-and-oidc-purge.sh >> /var/log/cbdb-sqlite-sync.log 2>&1
#

set -e

# 確保 HOME 環境變量已設置（cron 環境可能缺少）
if [ -z "$HOME" ]; then
    if command -v getent &> /dev/null; then
        export HOME=$(getent passwd "$(id -un)" | cut -d: -f6)
    else
        # macOS 或其他無 getent 的系統
        export HOME=$(eval echo "~$(id -un)")
    fi
fi

# 確保 pipx/pip 安裝的工具（如 hf CLI）可被找到（cron 環境 PATH 可能不含 ~/.local/bin）
if [ -d "$HOME/.local/bin" ] && [[ ":$PATH:" != *":$HOME/.local/bin:"* ]]; then
    export PATH="$HOME/.local/bin:$PATH"
fi

# 前置檢查：確認必要工具已安裝
check_requirements() {
    local missing=()

    if ! command -v zip &> /dev/null; then
        missing+=("zip (請安裝: sudo apt-get install zip)")
    fi

    if ! command -v hf &> /dev/null; then
        missing+=("hf (請安裝: pipx install huggingface-hub)")
    fi

    if [ ${#missing[@]} -gt 0 ]; then
        echo "錯誤: 缺少必要工具："
        for tool in "${missing[@]}"; do
            echo "  - $tool"
        done
        exit 1
    fi

    # 檢查 HuggingFace 認證（支持 hf auth login 或 HF_TOKEN 環境變數）
    # 嘗試驗證認證有效性（支持不同版本的 hf CLI）
    local auth_ok=false

    # 方法 1: hf auth whoami（新版本標準命令）
    if hf auth whoami &> /dev/null; then
        auth_ok=true
    # 方法 2: hf whoami（部分版本使用此命令）
    elif hf whoami &> /dev/null; then
        auth_ok=true
    # 方法 3: 檢查 token 檔案或環境變數（fallback，無法驗證有效性）
    elif [ -n "$HF_TOKEN" ] || [ -f "$HOME/.cache/huggingface/token" ]; then
        echo "警告: 無法驗證 HuggingFace token 有效性（whoami 命令不可用）"
        echo "將在 hf upload 時進行實際驗證"
        echo ""
        auth_ok=true
    fi

    if [ "$auth_ok" = false ]; then
        echo "錯誤: 未找到 HuggingFace 認證"
        echo ""
        echo "請使用以下任一方式設定："
        echo "  1. hf auth login（推薦）"
        echo "  2. export HF_TOKEN=hf_你的token"
        echo ""
        echo "Token 可在此建立: https://huggingface.co/settings/tokens"
        echo "需要的權限: Repositories → Write"
        exit 1
    fi
}

# 顯示環境資訊（便於除錯）
show_environment() {
    echo "環境資訊:"
    echo "  - USER: $(whoami)"
    echo "  - HOME: $HOME"
    if [ -n "$HF_TOKEN" ]; then
        echo "  - HF 認證: HF_TOKEN 環境變數"
    else
        echo "  - HF 認證: hf auth login"
    fi
    echo ""
}

check_requirements

# 設定
SCRIPT_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
PROJECT_ROOT="$(dirname "$SCRIPT_DIR")"
# OUTPUT_DIR 與 export-daily-sqlite.sh 共用（兩邊必須指向同一處，否則這裡找不到匯出檔）。
# 🔴 預設值必須是**相對路徑** db-data：db:export-to-sqlite 一律以 base_path() 解析 --output，
# 傳絕對路徑會變成 <專案>/<絕對路徑>（2026-12-18 prod 試跑實際踩到：匯出檔落在
# /home/ubuntu/cbdb_input/home/ubuntu/cbdb_input/db-data/，自檢找不到而中止）。
# 只有測試（假的 php）會傳絕對路徑。CBDB_RELEASE_PUBLIC_DIR 也只給測試用。
export OUTPUT_DIR="${OUTPUT_DIR:-db-data}"
case "$OUTPUT_DIR" in
    /*|[A-Za-z]:/*) WORK_DIR="$OUTPUT_DIR" ;;
    *) WORK_DIR="${PROJECT_ROOT}/${OUTPUT_DIR}" ;;
esac
PUBLIC_DIR="${CBDB_RELEASE_PUBLIC_DIR:-${PROJECT_ROOT}/public}"
HF_DATASET_REPO="cbdb/cbdb-sqlite"
HF_STAGE_DIR=$(mktemp -d)

# cleanup 會讀的變數一律先清空：沒清空的話，在它們被賦值之前就失敗時，cleanup 會去刪
# 從環境繼承來的同名路徑（LATEST_DIR 是 rm -rf）。
SQLITE_FILE=""
ZIP_FILE=""
META_FILE=""
LATEST_DIR=""

# 清理函數
cleanup() {
    echo "清理暫存檔案..."
    if [ -n "$HF_STAGE_DIR" ] && [ -d "$HF_STAGE_DIR" ]; then
        rm -rf "$HF_STAGE_DIR"
    fi
    rm -f "${WORK_DIR}/latest.db"
    rm -f "${WORK_DIR}/latest.zip"
    # 刪除當天產生的原始 sqlite 匯出檔
    if [ -n "$SQLITE_FILE" ] && [ -f "$SQLITE_FILE" ]; then
        echo "刪除原始匯出檔: $SQLITE_FILE"
        rm -f "$SQLITE_FILE"
    fi
    if [ -n "$ZIP_FILE" ] && [ -f "$ZIP_FILE" ]; then
        echo "刪除原始 zip: $ZIP_FILE"
        rm -f "$ZIP_FILE"
    fi
    if [ -n "$META_FILE" ] && [ -f "$META_FILE" ]; then
        echo "刪除原始 metadata: $META_FILE"
        rm -f "$META_FILE"
    fi
    if [ -n "$LATEST_DIR" ] && [ -d "$LATEST_DIR" ]; then
        echo "刪除 latest 裁減版暫存: $LATEST_DIR"
        rm -rf "$LATEST_DIR"
    fi
}
trap cleanup EXIT

cd "$PROJECT_ROOT"

echo "================================================"
echo "CBDB SQLite 每週同步（HuggingFace）"
echo "================================================"
echo "時間: $(date '+%Y-%m-%d %H:%M:%S')"
echo ""

show_environment

# Step 1: 執行匯出腳本
echo "[1/4] 執行 SQLite 匯出腳本..."
bash scripts/export-daily-sqlite.sh

# 找到今天產生的檔案
DATE_SUFFIX=$(date +%Y%m%d)
SQLITE_FILE="${WORK_DIR}/cbdb_${DATE_SUFFIX}.sqlite3"
ZIP_FILE="${WORK_DIR}/cbdb_${DATE_SUFFIX}.zip"
ZIP_NAME="cbdb_${DATE_SUFFIX}.zip"
HF_MONTH="cbdb_${DATE_SUFFIX:0:6}"
HF_DATE="cbdb_${DATE_SUFFIX}"
HF_ZIP_PATH="history/${HF_MONTH}/${ZIP_NAME}"

if [ ! -f "$SQLITE_FILE" ]; then
    echo "錯誤: 找不到匯出檔案 $SQLITE_FILE"
    exit 1
fi

echo "匯出檔案: $SQLITE_FILE"

# Step 2: 複製並重新命名
echo ""
echo "[2/4] 準備打包來源..."

# Step 3: 壓縮為 zip（含 metadata）
echo ""
echo "[3/4] 壓縮為 ${ZIP_NAME}..."

# 上傳邊界再驗一次（#1251）：export-daily-sqlite.sh 已經自檢過，但那裡到 hf upload 之間隔了
# 一整個腳本。這裡對真正要打包的那個檔案再跑一次，成本一行；裸呼叫 + set -e，非零即中止。
#
# 不帶 --min-tables：這個腳本沒有 allowlist，預設值就是完整的 allowlist 長度（見
# AssertSqliteReleaseScope），所以「產物被換成只含一張表的檔案」在這裡也擋得住。
php artisan cbdb:assert-sqlite-release-scope "$SQLITE_FILE" --no-interaction

rm -f "$ZIP_FILE"
META_FILE="${WORK_DIR}/cbdb_${DATE_SUFFIX}.json"
if [ -f "$META_FILE" ]; then
    zip -j -9 "$ZIP_FILE" "$SQLITE_FILE" "$META_FILE" > /dev/null
else
    zip -j -9 "$ZIP_FILE" "$SQLITE_FILE" > /dev/null
fi

FILE_SIZE=$(ls -lh "$ZIP_FILE" | awk '{print $5}')
echo "壓縮完成，檔案大小: $FILE_SIZE"

# latest 版本：BIOG_MAIN 人數上限（SQLITE_LATEST_MAX_PERSONS，見 config/sqlite_release.php）。
# 命令只在需要裁減時才在 LATEST_DIR 寫出裁減版（檔名與完整版相同）＋ latest 專用 metadata；
# 不需要時什麼都不寫，latest 就沿用完整版。上限設錯（非整數）時命令非零，set -e 直接中止。
# 完整版 $SQLITE_FILE／$ZIP_FILE／$META_FILE 不會被修改：它們是 history/ 與 metadata/ 的內容。
echo ""
echo "[latest] 檢查 BIOG_MAIN 人數上限..."
# 每次執行用自己的目錄（mktemp），cleanup 只會刪自己這一次的，不會波及同一天的另一次執行。
LATEST_DIR=$(mktemp -d "${WORK_DIR}/latest_${DATE_SUFFIX}.XXXXXX")
# SQLITE_TMPDIR：VACUUM 的暫存資料庫放在同一個目錄（同一個檔案系統、隨 cleanup 一起刪），不落到 /tmp。
SQLITE_TMPDIR="$LATEST_DIR" php artisan cbdb:build-sqlite-latest "$SQLITE_FILE" "$LATEST_DIR" --metadata="$META_FILE" --no-interaction

LATEST_SQLITE="${LATEST_DIR}/$(basename "$SQLITE_FILE")"
if [ -f "$LATEST_SQLITE" ]; then
    # 裁減版也是要公開的檔案，同樣過一次產物自檢（裸呼叫 + set -e）。
    php artisan cbdb:assert-sqlite-release-scope "$LATEST_SQLITE" --no-interaction

    LATEST_META="${LATEST_DIR}/$(basename "$META_FILE")"
    LATEST_ZIP="${LATEST_DIR}/latest.zip"
    zip -j -9 "$LATEST_ZIP" "$LATEST_SQLITE" "$LATEST_META" > /dev/null
    # 壓完就刪裁減版 SQLite，別讓它佔著磁碟撐過上傳。
    rm -f "$LATEST_SQLITE"
    LATEST_SIZE=$(ls -lh "$LATEST_ZIP" | awk '{print $5}')
    echo "latest 為裁減版，檔案大小: $LATEST_SIZE"
else
    LATEST_ZIP="$ZIP_FILE"
    LATEST_META="$META_FILE"
    LATEST_SIZE="$FILE_SIZE"
    echo "latest 與 history 相同"
fi

# Step 4: 上傳到 HuggingFace
echo ""
echo "[4/4] 上傳到 HuggingFace ${HF_DATASET_REPO}..."

# 上傳 zip 與 metadata
META_DATE="${DATE_SUFFIX:0:4}-${DATE_SUFFIX:4:2}-${DATE_SUFFIX:6:2}"
META_MONTH="${DATE_SUFFIX:0:4}-${DATE_SUFFIX:4:2}"
META_PATH="metadata/${META_MONTH}/${META_DATE}.json"

# 準備暫存目錄，模擬 repo 內的檔案結構
mkdir -p "${HF_STAGE_DIR}/history/${HF_MONTH}"
cp "$ZIP_FILE" "${HF_STAGE_DIR}/${HF_ZIP_PATH}"
cp "$LATEST_ZIP" "${HF_STAGE_DIR}/latest.zip"

if [ -f "$META_FILE" ]; then
    mkdir -p "${HF_STAGE_DIR}/metadata/${META_MONTH}"
    cp "$META_FILE" "${HF_STAGE_DIR}/${META_PATH}"
    echo "上傳 ${HF_ZIP_PATH}、latest.zip、${META_PATH}..."
else
    echo "警告: 找不到 metadata 檔案 $META_FILE，不上傳 ${META_PATH}"
fi
# latest.json 跟著 latest.zip 走：裁減版即使在完整版沒有 metadata 時也有自己的 metadata。
if [ -f "$LATEST_META" ]; then
    cp "$LATEST_META" "${HF_STAGE_DIR}/latest.json"
    echo "上傳 latest.json..."
else
    echo "警告: 沒有 latest 的 metadata，不上傳 latest.json"
fi

# 上傳整個目錄（所有檔案在同一個 commit）
hf upload "$HF_DATASET_REPO" \
    "$HF_STAGE_DIR" . \
    --repo-type dataset \
    --commit-message "Update CBDB SQLite (${META_DATE})"

SYNC_STATUS="已上傳"

echo ""
echo "將 latest.zip 複製到 public 目錄..."
mkdir -p "$PUBLIC_DIR"
cp "$LATEST_ZIP" "${PUBLIC_DIR}/latest.zip"

echo ""
echo "================================================"
echo "同步完成!"
echo "================================================"
echo "目標: https://huggingface.co/datasets/${HF_DATASET_REPO}"
echo "狀態: $SYNC_STATUS"
echo "檔案大小: $FILE_SIZE（history）／$LATEST_SIZE（latest）"
echo "時間: $(date '+%Y-%m-%d %H:%M:%S')"
echo "================================================"

# 附帶步驟（不影響上面的釋出結果）：清理 OIDC Provider 的過期 token 列。
# 放在最後、且刻意「失敗也不中止」：set -e 之下裸呼叫會讓清理失敗把整個腳本變成非零結束碼，
# 而那個結束碼對外代表「SQLite 釋出失敗」。清理只是整理，不該蓋掉釋出的成功與否。
# --expired：只刪過期超過 24 小時的列；不加的話 purge 會無條件刪掉所有已撤銷的列。
# OIDC 總開關關閉時，表是空的或根本沒資料，這一步等於 no-op。
echo ""
echo "[附帶] 清理 OIDC 過期 token（失敗不影響上面的釋出）..."
php artisan passport:purge --expired --hours=24 --no-interaction || echo "警告: passport:purge 失敗（已忽略，不影響 SQLite 釋出）"
