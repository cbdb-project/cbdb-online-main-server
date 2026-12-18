<?php

namespace Tests\Feature;

use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * **真的執行** `scripts/weekly-sqlite-sync-and-oidc-purge.sh`，確認 BIOG_MAIN 人數上限
 * （SQLITE_LATEST_MAX_PERSONS → `cbdb:build-sqlite-latest`）只影響 latest：
 *
 *  - 有裁減時：`latest.zip`／`latest.json`／`public/latest.zip` 是裁減版；
 *    `history/…zip` 與 `metadata/…json` 仍是完整版。
 *  - 沒裁減時：latest 與 history 是同一份（加這個功能之前的行為）。
 *  - 裁減版上傳前也要過產物自檢。
 *
 * 做法沿用 ReleaseScriptSelfCheckGateTest：把假的 `php`／`zip`／`hf` 放到 PATH 最前面。
 * 假 `zip` 把各輸入檔以「[檔名]內容」串接成輸出，假 `hf upload` 把暫存目錄整份複製到擷取目錄，
 * 於是可以直接比對「每個路徑上傳了什麼」。
 */
class WeeklyScriptLatestPersonLimitTest extends TestCase {
    /** @var array<string,array{code:int, output:string, log:string, capture:string, public:string, work:string}> */
    private static array $runs = [];

    private static ?string $root = null;

    public static function tearDownAfterClass(): void {
        if (self::$root !== null) {
            self::removeDir(self::$root);
            self::$root = null;
        }
        self::$runs = [];

        parent::tearDownAfterClass();
    }

    private static function removeDir(string $dir): void {
        if (!is_dir($dir)) {
            return;
        }
        foreach (array_merge(glob($dir . '/*') ?: [], glob($dir . '/.[!.]*') ?: []) as $entry) {
            is_dir($entry) ? self::removeDir($entry) : @unlink($entry);
        }
        @rmdir($dir);
    }

    private function findBash(): ?string {
        $candidates = ['bash'];
        if (PHP_OS_FAMILY === 'Windows') {
            $candidates = [
                'C:/Program Files/Git/bin/bash.exe',
                'C:/Program Files/Git/usr/bin/bash.exe',
                'bash',
            ];
        }

        foreach ($candidates as $candidate) {
            $output = [];
            $code = 0;
            exec(escapeshellarg($candidate) . ' -c "echo ok" 2>&1', $output, $code);
            if ($code === 0 && ($output[0] ?? '') === 'ok') {
                return $candidate;
            }
        }

        return null;
    }

    private function posix(string $path): string {
        return str_replace('\\', '/', $path);
    }

    /**
     * @return array{code:int, output:string, log:string, capture:string, public:string, work:string}
     */
    private function runWeeklyScript(bool $trim, int $latestAssertExit = 0): array {
        $key = ($trim ? 'trim' : 'full') . '-' . $latestAssertExit;
        if (isset(self::$runs[$key])) {
            return self::$runs[$key];
        }

        $bash = $this->findBash();
        if ($bash === null) {
            $this->markTestSkipped('找不到可用的 bash，無法執行釋出腳本（CI 上為 ubuntu，這裡會實跑）');
        }

        self::$root ??= $this->posix(sys_get_temp_dir() . '/cbdb-weekly-latest-' . getmypid());
        $dir = self::$root . '/' . $key;
        self::removeDir($dir);
        foreach (['bin', 'work', 'public', 'capture'] as $sub) {
            mkdir($dir . '/' . $sub, 0777, true);
        }

        file_put_contents($dir . '/bin/php', implode("\n", [
            '#!/bin/bash',
            'printf "%s\n" "$*" >> "$STUB_LOG"',
            'out=""; meta=""; pos=()',
            'for arg in "$@"; do',
            '  case "$arg" in',
            '    --output=*) out="${arg#--output=}" ;;',
            '    --metadata=*) meta="${arg#--metadata=}" ;;',
            '    -*|artisan|cbdb:*|db:*|passport:*) ;;',
            '    *) pos+=("$arg") ;;',
            '  esac',
            'done',
            'case "$*" in',
            '  *cbdb:build-sqlite-latest*)',
            '    if [ "$STUB_TRIM" = "1" ]; then',
            '      printf "TRIMMED" > "${pos[1]}/$(basename "${pos[0]}")"',
            '      printf "{\"latest\":true}" > "${pos[1]}/$(basename "$meta")"',
            '    fi',
            '    exit 0 ;;',
            '  *cbdb:assert-sqlite-release-scope*)',
            '    if [ ! -f "${pos[0]}" ]; then echo "stub: 自檢目標檔不存在: ${pos[0]}" >&2; exit 3; fi',
            '    case "${pos[0]}" in */latest_*) exit "${STUB_LATEST_ASSERT_EXIT:-0}" ;; esac',
            '    exit 0 ;;',
            '  *db:export-to-sqlite*)',
            '    if [ -n "$out" ]; then printf "FULL" > "$out"; fi',
            '    exit 0 ;;',
            'esac',
            'exit 0',
            '',
        ]));
        file_put_contents($dir . '/bin/zip', implode("\n", [
            '#!/bin/bash',
            // zip -j -9 OUT IN...
            'out="$3"; shift 3',
            ': > "$out"',
            'for f in "$@"; do printf "[%s]" "$(basename "$f")" >> "$out"; cat "$f" >> "$out"; done',
            '',
        ]));
        file_put_contents($dir . '/bin/hf', implode("\n", [
            '#!/bin/bash',
            'if [ "$1" = "upload" ]; then cp -R "$3"/. "$HF_CAPTURE"/; fi',
            'exit 0',
            '',
        ]));
        foreach (['php', 'zip', 'hf'] as $stub) {
            chmod($dir . '/bin/' . $stub, 0755);
        }

        file_put_contents($dir . '/driver.sh', implode("\n", [
            '#!/bin/bash',
            'STUB_DIR="' . $dir . '/bin"',
            'if command -v cygpath >/dev/null 2>&1; then STUB_DIR="$(cygpath -u "$STUB_DIR")"; fi',
            'export PATH="$STUB_DIR:$PATH"',
            'export STUB_LOG="' . $dir . '/php-calls.log"',
            'export STUB_TRIM=' . ($trim ? '1' : '0'),
            'export STUB_LATEST_ASSERT_EXIT=' . $latestAssertExit,
            'export OUTPUT_DIR="' . $dir . '/work"',
            'export CBDB_RELEASE_PUBLIC_DIR="' . $dir . '/public"',
            'export HF_CAPTURE="' . $dir . '/capture"',
            'cd "' . $this->posix(base_path()) . '"',
            'exec bash scripts/weekly-sqlite-sync-and-oidc-purge.sh',
            '',
        ]));

        $output = [];
        $code = 0;
        exec(escapeshellarg($bash) . ' ' . escapeshellarg($dir . '/driver.sh') . ' 2>&1', $output, $code);

        return self::$runs[$key] = [
            'code' => $code,
            'output' => implode("\n", $output),
            'log' => (string) @file_get_contents($dir . '/php-calls.log'),
            'capture' => $dir . '/capture',
            'public' => $dir . '/public',
            'work' => $dir . '/work',
        ];
    }

    private function one(string $pattern): string {
        $matches = glob($pattern) ?: [];
        $this->assertCount(1, $matches, '應恰好有一個檔案符合 ' . $pattern);

        return (string) file_get_contents($matches[0]);
    }

    #[Test]
    public function with_a_trim_latest_gets_the_trimmed_file_and_history_stays_full(): void {
        $run = $this->runWeeklyScript(true);
        $this->assertSame(0, $run['code'], "腳本應正常結束。輸出：\n" . $run['output']);

        $history = $this->one($run['capture'] . '/history/cbdb_*/cbdb_*.zip');
        $this->assertStringContainsString('.sqlite3]FULL', $history, 'history 必須是完整版');
        $this->assertStringNotContainsString('TRIMMED', $history);

        $metadata = $this->one($run['capture'] . '/metadata/*/*.json');
        $this->assertStringContainsString('"huggingface_path": "history/', $metadata, 'metadata/ 必須是完整版的 metadata');
        $this->assertStringNotContainsString('"latest":true', $metadata);

        $latest = (string) file_get_contents($run['capture'] . '/latest.zip');
        $this->assertStringContainsString('.sqlite3]TRIMMED', $latest, 'latest.zip 必須是裁減版');
        $this->assertStringContainsString('{"latest":true}', $latest, 'latest.zip 內的 metadata 必須是裁減版的');
        $this->assertStringNotContainsString('FULL', $latest);

        $this->assertSame('{"latest":true}', file_get_contents($run['capture'] . '/latest.json'));
        $this->assertSame($latest, file_get_contents($run['public'] . '/latest.zip'), 'public/latest.zip 與 HF 的 latest.zip 必須相同');
    }

    #[Test]
    public function the_trimmed_file_passes_the_release_scope_check_before_upload(): void {
        $run = $this->runWeeklyScript(true);
        $this->assertSame(0, $run['code'], $run['output']);

        $calls = explode("\n", trim($run['log']));
        $buildAt = null;
        $trimmedAssertAt = null;
        foreach ($calls as $index => $line) {
            if (str_contains($line, 'cbdb:build-sqlite-latest')) {
                $buildAt = $index;
            }
            if (str_contains($line, 'cbdb:assert-sqlite-release-scope') && str_contains($line, '/latest_')) {
                $trimmedAssertAt = $index;
            }
        }

        $this->assertNotNull($buildAt, '腳本沒有呼叫 cbdb:build-sqlite-latest');
        $this->assertNotNull($trimmedAssertAt, '裁減版必須過一次產物自檢');
        $this->assertGreaterThan($buildAt, $trimmedAssertAt);

        // 輸出目錄不能是匯出檔所在目錄（命令也會拒絕，這裡確認腳本本身就沒這樣傳）。
        $this->assertMatchesRegularExpression('#cbdb:build-sqlite-latest \S+/work/cbdb_\d{8}\.sqlite3 \S+/work/latest_\d{8}\.\w+ --metadata=\S+/work/cbdb_\d{8}\.json#', $calls[$buildAt]);
    }

    #[Test]
    public function a_failing_self_check_on_the_trimmed_file_aborts_before_upload(): void {
        $run = $this->runWeeklyScript(true, 1);

        $this->assertStringContainsString('/latest_', $run['log'], '裁減版的產物自檢沒有被呼叫——測試不成立');
        $this->assertNotSame(0, $run['code'], "裁減版自檢失敗時腳本必須非零結束。輸出：\n" . $run['output']);
        $this->assertSame([], glob($run['capture'] . '/*') ?: [], '自檢失敗時不得上傳任何東西');
        $this->assertFileDoesNotExist($run['public'] . '/latest.zip');
    }

    #[Test]
    public function without_a_trim_latest_is_the_same_as_history(): void {
        $run = $this->runWeeklyScript(false);
        $this->assertSame(0, $run['code'], "腳本應正常結束。輸出：\n" . $run['output']);

        $history = $this->one($run['capture'] . '/history/cbdb_*/cbdb_*.zip');
        $this->assertStringContainsString('.sqlite3]FULL', $history);
        $this->assertSame($history, file_get_contents($run['capture'] . '/latest.zip'));
        $this->assertSame($history, file_get_contents($run['public'] . '/latest.zip'));
        $this->assertSame(
            $this->one($run['capture'] . '/metadata/*/*.json'),
            file_get_contents($run['capture'] . '/latest.json')
        );
    }

    #[Test]
    public function the_default_output_dir_handed_to_the_export_is_relative(): void {
        // db:export-to-sqlite 以 base_path() 解析 --output：若週腳本在 prod（不設 OUTPUT_DIR）把
        // 絕對路徑傳給匯出，檔案會落在 <專案>/<絕對路徑>，自檢找不到而中止（2026-12-18 prod 試跑）。
        // 上面幾條測試用假的 php、且自己傳絕對 OUTPUT_DIR，看不到這件事，所以這裡只用 bash
        // 執行腳本裡決定 OUTPUT_DIR／WORK_DIR 的那一段，在「未設定」的情況下檢查結果。
        $bash = $this->findBash();
        if ($bash === null) {
            $this->markTestSkipped('找不到可用的 bash');
        }

        $source = str_replace("\r\n", "\n", (string) file_get_contents(base_path('scripts/weekly-sqlite-sync-and-oidc-purge.sh')));
        $this->assertSame(1, preg_match('/^export OUTPUT_DIR=.*?^esac$/ms', $source, $m), '找不到決定 OUTPUT_DIR／WORK_DIR 的區段');

        $snippet = sys_get_temp_dir() . '/cbdb-weekly-outdir-' . getmypid() . '.sh';
        file_put_contents($snippet, "unset OUTPUT_DIR\nPROJECT_ROOT=/srv/app\n" . $m[0] . "\necho \"\$OUTPUT_DIR|\$WORK_DIR\"\n");
        $output = [];
        exec(escapeshellarg($bash) . ' ' . escapeshellarg($this->posix($snippet)) . ' 2>&1', $output);
        @unlink($snippet);

        $this->assertSame(['db-data|/srv/app/db-data'], $output, '未設 OUTPUT_DIR 時，交給匯出的必須是相對路徑 db-data');
    }

    #[Test]
    public function the_working_copies_are_cleaned_up(): void {
        foreach ([true, false] as $trim) {
            $run = $this->runWeeklyScript($trim);
            $this->assertSame(0, $run['code'], $run['output']);
            $this->assertSame([], glob($run['work'] . '/*') ?: [], '腳本結束後 db-data 不應留下任何產物（含 latest_* 暫存目錄）');
        }
    }
}
