<?php

namespace Tests\Feature;

use PDO;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * `cbdb:build-sqlite-latest`：latest.zip 的 BIOG_MAIN 人數上限（SQLITE_LATEST_MAX_PERSONS）。
 *
 * 要守住的事：
 *  - 來源檔（history 版本）位元組不變；
 *  - 裁減只發生在 BIOG_MAIN，保留 c_personid（數值）最小的 N 筆；其他表不動；
 *  - 不需要裁減時什麼都不寫（腳本以「輸出檔存不存在」判斷 latest 用哪一份）；
 *  - 設定值不合法時 fail-closed，不會退化成「不限制」。
 */
class BuildSqliteLatestTest extends TestCase {
    private string $dir;

    private string $source;

    private string $outDir;

    private string $metadata;

    protected function setUp(): void {
        parent::setUp();

        $this->dir = sys_get_temp_dir() . '/cbdb-build-latest-' . getmypid() . '-' . bin2hex(random_bytes(4));
        mkdir($this->dir . '/work', 0777, true);
        mkdir($this->dir . '/latest', 0777, true);

        $this->source = $this->dir . '/work/cbdb_20261219.sqlite3';
        $this->outDir = $this->dir . '/latest';
        $this->metadata = $this->dir . '/work/cbdb_20261219.json';

        $pdo = new PDO('sqlite:' . $this->source, null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        $pdo->exec('CREATE TABLE "BIOG_MAIN" (c_personid INTEGER NOT NULL, c_name_chn TEXT, PRIMARY KEY (c_personid))');
        $pdo->exec('CREATE TABLE "ALTNAME_DATA" (c_personid INTEGER NOT NULL, c_alt_name_chn TEXT)');
        // 刻意打亂插入順序、跨位數（9 與 10、100），確認是依數值而非插入順序或字典序。
        foreach ([100, 3, 10, 0, 9, 2, 55, 1] as $id) {
            $pdo->exec(sprintf("INSERT INTO BIOG_MAIN VALUES (%d, '人%d')", $id, $id));
            $pdo->exec(sprintf("INSERT INTO ALTNAME_DATA VALUES (%d, '別%d')", $id, $id));
        }
        $pdo = null;

        file_put_contents($this->metadata, json_encode([
            'sqlite_filename' => 'cbdb_20261219.sqlite3',
            'sha256' => hash_file('sha256', $this->source),
            'generated_at_utc' => '2026-12-19T11:00:00Z',
            'format' => 'sqlite3',
            'huggingface_path' => 'history/cbdb_202612/cbdb_20261219.zip',
            'huggingface_url' => 'https://huggingface.co/datasets/cbdb/cbdb-sqlite/resolve/main/history/cbdb_202612/cbdb_20261219.zip',
        ]));
    }

    protected function tearDown(): void {
        $this->removeDir($this->dir);

        parent::tearDown();
    }

    private function removeDir(string $dir): void {
        if (!is_dir($dir)) {
            return;
        }
        foreach (glob($dir . '/*') ?: [] as $entry) {
            is_dir($entry) ? $this->removeDir($entry) : @unlink($entry);
        }
        @rmdir($dir);
    }

    /** @return array<int,int> */
    private function personIds(string $file, string $table = 'BIOG_MAIN'): array {
        $pdo = new PDO('sqlite:' . $file, null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);

        return array_map('intval', $pdo->query("SELECT c_personid FROM \"{$table}\" ORDER BY c_personid")
            ->fetchAll(PDO::FETCH_COLUMN));
    }

    private function outputFile(): string {
        return $this->outDir . '/cbdb_20261219.sqlite3';
    }

    private function outputMetadata(): string {
        return $this->outDir . '/cbdb_20261219.json';
    }

    private function runCommand(array $options = []): int {
        return $this->artisan('cbdb:build-sqlite-latest', array_merge([
            'source' => $this->source,
            'output-dir' => $this->outDir,
            '--metadata' => $this->metadata,
        ], $options))->run();
    }

    #[Test]
    public function it_keeps_the_smallest_person_ids_and_leaves_the_source_untouched(): void {
        $sourceHash = hash_file('sha256', $this->source);

        $this->assertSame(0, $this->runCommand(['--max-persons' => '5']));

        $this->assertSame($sourceHash, hash_file('sha256', $this->source), 'history 版本（來源檔）不得被修改');
        $this->assertSame([0, 1, 2, 3, 9, 10, 55, 100], $this->personIds($this->source));

        $this->assertFileExists($this->outputFile());
        $this->assertSame([0, 1, 2, 3, 9], $this->personIds($this->outputFile()), '應保留 c_personid 數值最小的 5 筆');
        $this->assertSame(
            [0, 1, 2, 3, 9, 10, 55, 100],
            $this->personIds($this->outputFile(), 'ALTNAME_DATA'),
            '只裁 BIOG_MAIN，其他表不動'
        );
    }

    #[Test]
    public function it_writes_latest_metadata_describing_the_trimmed_file(): void {
        $this->assertSame(0, $this->runCommand(['--max-persons' => '5']));

        $meta = json_decode((string) file_get_contents($this->outputMetadata()), true);
        $original = json_decode((string) file_get_contents($this->metadata), true);

        $this->assertSame(hash_file('sha256', $this->outputFile()), $meta['sha256'], 'sha256 必須是裁減後那個檔案的');
        $this->assertSame('cbdb_20261219.sqlite3', $meta['sqlite_filename']);
        $this->assertSame('latest.zip', $meta['huggingface_path']);
        $this->assertSame('https://huggingface.co/datasets/cbdb/cbdb-sqlite/resolve/main/latest.zip', $meta['huggingface_url']);
        $this->assertSame([
            'max_persons' => 5,
            'original_count' => 8,
            'kept_count' => 5,
            'removed_count' => 3,
            'kept_max_personid' => 9,
        ], array_intersect_key($meta['biog_main_trimmed'], array_flip([
            'max_persons', 'original_count', 'kept_count', 'removed_count', 'kept_max_personid',
        ])));
        $this->assertSame($original['sha256'], $meta['full_release']['sha256']);
        $this->assertSame($original['huggingface_path'], $meta['full_release']['huggingface_path']);
        $this->assertSame(8, $meta['full_release']['biog_main_count']);

        // 完整版 metadata（metadata/ 底下那份）不得被改。
        $this->assertSame('history/cbdb_202612/cbdb_20261219.zip', $original['huggingface_path']);
    }

    #[Test]
    public function it_reads_the_limit_from_config_when_the_option_is_omitted(): void {
        config(['sqlite_release.latest_max_persons' => '2']);

        $this->assertSame(0, $this->runCommand());
        $this->assertSame([0, 1], $this->personIds($this->outputFile()));
    }

    #[Test]
    public function it_writes_nothing_when_no_limit_is_configured(): void {
        foreach ([null, '', '   ', '0'] as $value) {
            config(['sqlite_release.latest_max_persons' => $value]);

            $this->assertSame(0, $this->runCommand(), '未設上限應該正常結束：' . var_export($value, true));
            $this->assertSame([], glob($this->outDir . '/*'), '未設上限時不得產生任何輸出：' . var_export($value, true));
        }
    }

    #[Test]
    public function it_writes_nothing_when_the_count_is_within_the_limit(): void {
        $this->assertSame(0, $this->runCommand(['--max-persons' => '8']));
        $this->assertSame([], glob($this->outDir . '/*'));

        $this->assertSame(0, $this->runCommand(['--max-persons' => '649533']));
        $this->assertSame([], glob($this->outDir . '/*'));
    }

    #[Test]
    public function an_invalid_limit_fails_instead_of_meaning_unlimited(): void {
        // true：env() 會把字面 true 轉成布林，(string) true === "1" 會變成「只留 1 人」。
        foreach (['abc', '-5', '1.5', '5 persons', true, false] as $value) {
            config(['sqlite_release.latest_max_persons' => $value]);

            $this->assertNotSame(0, $this->runCommand(), '不合法的上限必須失敗：' . var_export($value, true));
            $this->assertSame([], glob($this->outDir . '/*'));
        }
    }

    #[Test]
    public function it_refuses_to_write_into_the_source_directory(): void {
        $sourceHash = hash_file('sha256', $this->source);

        $this->assertNotSame(0, $this->runCommand(['output-dir' => dirname($this->source), '--max-persons' => '3']));
        $this->assertSame($sourceHash, hash_file('sha256', $this->source));
        $this->assertCount(8, $this->personIds($this->source));
    }

    #[Test]
    public function it_refuses_to_overwrite_an_existing_output(): void {
        file_put_contents($this->outputFile(), 'stale');

        $this->assertNotSame(0, $this->runCommand(['--max-persons' => '3']));
        $this->assertSame('stale', file_get_contents($this->outputFile()));
    }

    #[Test]
    public function a_metadata_name_equal_to_the_source_name_is_refused(): void {
        // 否則 metadata 會寫在裁減好的資料庫上，命令卻回報成功。
        $this->assertNotSame(0, $this->runCommand([
            '--metadata' => $this->dir . '/elsewhere/cbdb_20261219.sqlite3',
            '--max-persons' => '3',
        ]));
        $this->assertSame([], glob($this->outDir . '/*'));
    }

    #[Test]
    public function a_missing_source_fails_without_creating_it(): void {
        $missing = $this->dir . '/work/nope.sqlite3';

        $this->assertNotSame(0, $this->runCommand(['source' => $missing, '--max-persons' => '3']));
        $this->assertFileDoesNotExist($missing);
    }

    #[Test]
    public function a_source_without_biog_main_fails(): void {
        $other = $this->dir . '/work/other.sqlite3';
        $pdo = new PDO('sqlite:' . $other);
        $pdo->exec('CREATE TABLE "ADDR_CODES" (c_addr_id INTEGER)');
        $pdo = null;

        $this->assertNotSame(0, $this->runCommand(['source' => $other, '--max-persons' => '3']));
        $this->assertSame([], glob($this->outDir . '/*'));
    }

    #[Test]
    public function a_failure_after_the_copy_removes_the_partial_output(): void {
        // BIOG_MAIN 數得出人數（會走到複製），但沒有 c_personid 欄，DELETE 會失敗。
        $other = $this->dir . '/work/broken.sqlite3';
        $pdo = new PDO('sqlite:' . $other);
        $pdo->exec('CREATE TABLE "BIOG_MAIN" (person INTEGER)');
        $pdo->exec('INSERT INTO BIOG_MAIN VALUES (1), (2), (3), (4)');
        $pdo = null;
        $sourceHash = hash_file('sha256', $other);

        $this->assertNotSame(0, $this->runCommand(['source' => $other, '--max-persons' => '2']));
        $this->assertSame([], glob($this->outDir . '/*'), '複製之後失敗也不得留下寫到一半的輸出');
        $this->assertSame($sourceHash, hash_file('sha256', $other));
    }

    #[Test]
    public function invalid_source_metadata_fails_and_cleans_up(): void {
        file_put_contents($this->metadata, 'not json');

        $this->assertNotSame(0, $this->runCommand(['--max-persons' => '3']));
        $this->assertSame([], glob($this->outDir . '/*'), '失敗時不得留下寫到一半的輸出');
    }

    #[Test]
    public function the_limit_is_wired_to_the_env_file_example(): void {
        $example = (string) file_get_contents(base_path('.env.example'));
        $this->assertMatchesRegularExpression('/^SQLITE_LATEST_MAX_PERSONS=$/m', $example);

        $config = (string) file_get_contents(base_path('config/sqlite_release.php'));
        $this->assertStringContainsString("env('SQLITE_LATEST_MAX_PERSONS')", $config);
    }
}
