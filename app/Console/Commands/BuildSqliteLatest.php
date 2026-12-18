<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use PDO;

/**
 * 每週釋出的 latest 版本：BIOG_MAIN 人數超過上限時，產生一份裁減過的 SQLite 給 latest.zip 用。
 *
 * 呼叫端是 `scripts/weekly-sqlite-sync-and-oidc-purge.sh`。契約：
 *  - **來源檔一律不動**：它就是要上傳到 `history/` 的那一份。裁減發生在 `{output-dir}` 裡的複本上，
 *    而且輸出目錄不得是來源檔所在的目錄（同名檔會直接蓋掉來源）。
 *  - **不需要裁減時什麼都不寫**（上限未設、為 0、或人數未超過），結束碼 0。腳本以「輸出檔存不存在」
 *    決定 latest 用裁減版還是完整版，所以這個命令不能在不需要時也複製一份——那等於每週多佔一份
 *    資料庫大小的磁碟（prod 磁碟一向吃緊）。
 *  - **裁減規則**：保留 c_personid 最小的 N 筆（依數值排序），刪除其餘。只刪 BIOG_MAIN；其他表裡
 *    指向被刪人物的列照樣保留（釋出檔本來就不帶外鍵約束）。刪除後 VACUUM，檔案才會真的變小。
 *  - 一律 fail-closed：上限不是非負整數、來源不存在、沒有 BIOG_MAIN、輸出檔已存在、裁減後人數不等於
 *    上限，都以非零結束碼收尾，並清掉寫到一半的輸出。腳本 `set -e`，非零就不會上傳。
 *
 * 輸出：
 *  - `{output-dir}/{來源檔名}`：裁減後的 SQLite（檔名與來源相同，下游解壓後拿到的檔名不變）。
 *  - `{output-dir}/{metadata 檔名}`：latest 專用的 metadata。`sha256` 是**裁減後**那個檔案的，
 *    `huggingface_path` 指向 `latest.zip`；完整版的位置與雜湊放在 `full_release`，裁減資訊放在
 *    `biog_main_trimmed`。
 */
class BuildSqliteLatest extends Command {
    protected $signature = 'cbdb:build-sqlite-latest
                            {source : 完整的 SQLite 釋出檔（history 版本，不會被修改）}
                            {output-dir : 裁減版的輸出目錄（必須已存在，且不是來源檔所在目錄）}
                            {--metadata= : 完整版的 metadata JSON 路徑（用來產生 latest 的 metadata）}
                            {--max-persons= : BIOG_MAIN 人數上限；省略時讀 config sqlite_release.latest_max_persons}';

    protected $description = '依 SQLITE_LATEST_MAX_PERSONS 產生 latest.zip 用的 SQLite（BIOG_MAIN 超量時裁減，history 不動）';

    private const TABLE = 'BIOG_MAIN';

    private const LATEST_HF_PATH = 'latest.zip';

    public function handle(): int {
        $limit = $this->resolveLimit();
        if ($limit === false) {
            return self::FAILURE;
        }

        $source = (string) $this->argument('source');
        if (!is_file($source)) {
            // 不讓 PDO 對不存在的路徑順手建一個空資料庫。
            $this->error(sprintf('✗ 找不到來源檔或不是普通檔案: %s', $source));

            return self::FAILURE;
        }

        if ($limit === null) {
            $this->info('latest 不設人數上限（SQLITE_LATEST_MAX_PERSONS 未設或為 0），latest 與 history 相同');

            return self::SUCCESS;
        }

        try {
            $count = $this->countPersons($this->open($source));
        } catch (\Throwable $e) {
            $this->error(sprintf('✗ 無法讀取來源檔的 %s（%s）: %s', self::TABLE, $source, $e->getMessage()));

            return self::FAILURE;
        }

        if ($count <= $limit) {
            $this->info(sprintf('%s 共 %d 人，未超過上限 %d，latest 與 history 相同', self::TABLE, $count, $limit));

            return self::SUCCESS;
        }

        $outputDir = (string) $this->argument('output-dir');
        if (!is_dir($outputDir)) {
            $this->error(sprintf('✗ 輸出目錄不存在: %s', $outputDir));

            return self::FAILURE;
        }
        if (realpath($outputDir) === realpath(dirname($source))) {
            $this->error('✗ 輸出目錄不得是來源檔所在的目錄（同名輸出會蓋掉 history 版本）');

            return self::FAILURE;
        }

        $target = rtrim($outputDir, '/\\') . DIRECTORY_SEPARATOR . basename($source);
        $metadataTarget = rtrim($outputDir, '/\\') . DIRECTORY_SEPARATOR . $this->metadataFilename($source);
        if (basename($metadataTarget) === basename($target)) {
            // 否則寫 metadata 會蓋掉剛裁減好的資料庫，命令卻回報成功。
            $this->error('✗ --metadata 的檔名不得與來源 SQLite 檔名相同');

            return self::FAILURE;
        }
        foreach ([$target, $metadataTarget] as $path) {
            if (file_exists($path)) {
                $this->error(sprintf('✗ 輸出檔已存在，拒絕覆寫: %s', $path));

                return self::FAILURE;
            }
        }

        try {
            $baseMetadata = $this->readBaseMetadata();

            if (!copy($source, $target)) {
                throw new \RuntimeException(sprintf('複製 %s → %s 失敗', $source, $target));
            }

            $pdo = $this->open($target);
            // 這是一次性的複本，失敗就整個刪掉：不需要 rollback journal。少了這行，DELETE 與 VACUUM
            // 的 journal 會讓磁碟峰值再多出接近一整份資料庫（prod 磁碟一向吃緊）。
            // VACUUM 的暫存資料庫位置由呼叫端的 SQLITE_TMPDIR 決定（週腳本指向輸出目錄）。
            $pdo->exec('PRAGMA journal_mode = OFF');
            $pdo->beginTransaction();
            // 以數值排序（不依賴欄位親和性），用 rowid 定位：NOT IN 若遇到 NULL 的 c_personid 會整句不刪。
            $statement = $pdo->prepare(sprintf(
                'DELETE FROM "%1$s" WHERE rowid NOT IN ('
                    . 'SELECT rowid FROM "%1$s" ORDER BY CAST(c_personid AS INTEGER), c_personid LIMIT :limit)',
                self::TABLE
            ));
            $statement->bindValue(':limit', $limit, PDO::PARAM_INT);
            $statement->execute();
            // 釋放 statement：它也握著連線，不放掉的話失敗時（Windows）刪不掉複本。
            $statement = null;
            $pdo->commit();
            $pdo->exec('VACUUM');

            $kept = $this->countPersons($pdo);
            if ($kept !== $limit) {
                throw new \RuntimeException(sprintf('裁減後 %s 有 %d 人，預期 %d 人', self::TABLE, $kept, $limit));
            }
            $keptMaxPersonId = $pdo->query(sprintf('SELECT MAX(CAST(c_personid AS INTEGER)) FROM "%s"', self::TABLE))
                ->fetchColumn();
            $pdo = null;

            $metadata = $this->buildMetadata($baseMetadata, $source, $target, [
                'max_persons' => $limit,
                'original_count' => $count,
                'kept_count' => $kept,
                'removed_count' => $count - $kept,
                'kept_max_personid' => $keptMaxPersonId === null ? null : (int) $keptMaxPersonId,
                'rule' => 'kept the persons with the smallest c_personid; only BIOG_MAIN was trimmed, '
                    . 'rows in other tables referring to removed persons were kept',
            ]);

            $json = json_encode($metadata, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
            $json = $json === false ? false : $json . "\n";
            // 部分寫入也算失敗（file_put_contents 可能回傳小於內容長度的位元組數）。
            if ($json === false || file_put_contents($metadataTarget, $json) !== strlen($json)) {
                throw new \RuntimeException(sprintf('寫入 metadata 失敗: %s', $metadataTarget));
            }
        } catch (\Throwable $e) {
            $statement = null;
            $pdo = null;
            @unlink($target);
            @unlink($metadataTarget);
            $this->error('✗ 產生 latest 版本失敗: ' . $e->getMessage());

            return self::FAILURE;
        }

        $this->info(sprintf(
            '✓ latest 版本 %s：%d → %d 人（刪除 c_personid > %s 的 %d 筆）；history 版本未變動',
            self::TABLE,
            $count,
            $kept,
            (string) $keptMaxPersonId,
            $count - $kept
        ));
        $this->line('  ' . $target);
        $this->line('  ' . $metadataTarget);

        return self::SUCCESS;
    }

    /**
     * @return int|null|false 正整數＝上限；null＝不限制；false＝設定值不合法（已輸出錯誤）
     */
    private function resolveLimit(): int|null|false {
        $raw = $this->option('max-persons');
        $origin = '--max-persons';
        if ($raw === null) {
            $raw = config('sqlite_release.latest_max_persons');
            $origin = 'SQLITE_LATEST_MAX_PERSONS';
        }

        if ($raw === null || (is_string($raw) && trim($raw) === '')) {
            return null;
        }

        // env() 會把 true／false 轉成布林；(string) true === "1" 會變成「只留 1 人」。
        if (!is_string($raw) && !is_int($raw)) {
            $this->error(sprintf('✗ %s 必須是非負整數（留空或 0＝不限制），收到: %s', $origin, var_export($raw, true)));

            return false;
        }

        $value = trim((string) $raw);
        if (preg_match('/^\d+$/', $value) !== 1) {
            $this->error(sprintf('✗ %s 必須是非負整數（留空或 0＝不限制），收到: %s', $origin, $value));

            return false;
        }

        $limit = (int) $value;

        return $limit === 0 ? null : $limit;
    }

    private function open(string $path): PDO {
        return new PDO('sqlite:' . $path, null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    }

    private function countPersons(PDO $pdo): int {
        return (int) $pdo->query(sprintf('SELECT COUNT(*) FROM "%s"', self::TABLE))->fetchColumn();
    }

    private function metadataFilename(string $source): string {
        $metadata = $this->option('metadata');
        if (is_string($metadata) && $metadata !== '') {
            return basename($metadata);
        }

        return pathinfo($source, PATHINFO_FILENAME) . '.json';
    }

    /**
     * @return array<string,mixed>
     */
    private function readBaseMetadata(): array {
        $path = $this->option('metadata');
        if (!is_string($path) || $path === '' || !is_file($path)) {
            // 完整版沒有 metadata 時（腳本那邊只印警告），latest 仍然要有自己的 metadata：
            // 裁減過的檔案若沒有說明，下游無從得知它不是完整資料。
            return [];
        }

        $decoded = json_decode((string) file_get_contents($path), true);
        if (!is_array($decoded)) {
            throw new \RuntimeException(sprintf('完整版 metadata 不是合法的 JSON 物件: %s', $path));
        }

        return $decoded;
    }

    /**
     * @param  array<string,mixed>  $base
     * @param  array<string,mixed>  $trim
     * @return array<string,mixed>
     */
    private function buildMetadata(array $base, string $source, string $target, array $trim): array {
        $fullUrl = $base['huggingface_url'] ?? null;
        $fullPath = $base['huggingface_path'] ?? null;
        $latestUrl = null;
        if (is_string($fullUrl) && is_string($fullPath) && $fullPath !== '' && str_ends_with($fullUrl, $fullPath)) {
            $latestUrl = substr($fullUrl, 0, -strlen($fullPath)) . self::LATEST_HF_PATH;
        }

        return [
            'sqlite_filename' => basename($target),
            'sha256' => hash_file('sha256', $target),
            'generated_at_utc' => $base['generated_at_utc'] ?? gmdate('Y-m-d\TH:i:s\Z'),
            'format' => $base['format'] ?? 'sqlite3',
            'huggingface_path' => self::LATEST_HF_PATH,
            'huggingface_url' => $latestUrl,
            'biog_main_trimmed' => $trim,
            'full_release' => [
                'sqlite_filename' => $base['sqlite_filename'] ?? basename($source),
                'sha256' => $base['sha256'] ?? hash_file('sha256', $source),
                'biog_main_count' => $trim['original_count'],
                'huggingface_path' => $fullPath,
                'huggingface_url' => $fullUrl,
            ],
        ];
    }
}
