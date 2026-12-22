<?php

namespace App\Services\Mutations;

use App\Models\Operation;
use App\Repositories\OperationRepository;
use App\Repositories\ToolsRepository;
use App\Services\AuditLogService;
use App\Support\CodeTableFieldValidator;
use App\Support\CompositePrimaryKey;
use App\Support\PinyinUmlaut;
use App\Support\SelfReferencingTreeGuard;
use App\Support\VariantLabelMap;
use App\Support\VariantReplaceScope;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * config 驅動的 code／查找表「新增」handler。定義見 config/code_table_writes.php。
 *
 * 與 person-subresource create 的差異：無 c_personid，且單一數值主鍵的表支援
 * 「服務端自動分配 id」（auto_assign_id：未給主鍵時取 max(key)+1）。複合主鍵的表
 * （如 ADDR_BELONGS_DATA）則要求呼叫端把全部主鍵欄給齊。走既有授權
 * （direct → canWriteDirectly）+ operations + AuditLog，回傳 operation_id 可回滾；
 * token 可用；batch_mutate 逐筆復用本 handler。
 *
 * person_id 對本表無意義：呼叫端仍須帶（controller 要求），本 handler 僅將其原樣記入 operations.c_personid。
 */
class CodeTableCreateHandler extends AbstractMutationHandler {
    use \App\Services\Mutations\Concerns\AppliesVariantReplacement;
    use \App\Services\Mutations\Concerns\GuardsCharVariantMapWrites;
    use \App\Services\Mutations\Concerns\NormalizesCoordinatePairs;
    use \App\Services\Mutations\Concerns\WritesNoticeAggregate;
    use \App\Services\Mutations\Concerns\HandlesCodeTableWrites;
    protected array $definitions;
    protected OperationRepository $operationRepository;
    protected AuditLogService $auditLogService;

    public function __construct(OperationRepository $operationRepository, AuditLogService $auditLogService) {
        $this->operationRepository = $operationRepository;
        $this->auditLogService = $auditLogService;
        $this->definitions = config('code_table_writes.tables', []);
    }

    public function supports(string $resource, string $mode, string $operation): bool {
        return $operation === 'create'
            && $mode === 'direct'
            && $this->findDefinition($resource) !== null;
    }

    protected function findDefinition(string $resource): ?array {
        foreach ($this->definitions as $def) {
            if (in_array($resource, $def['aliases'] ?? [], true)) {
                return $def;
            }
        }

        return null;
    }

    public function handle(string $resource, string $mode, string $operation, int $personId, array $targetPk, array $changes, array $meta = []): JsonResponse {
        $authError = $this->authorizeDirect();
        if ($authError) {
            return $authError;
        }

        $def = $this->findDefinition($resource);
        if ($def === null) {
            return $this->errorResponse('目前尚未支援此 code 表', 501, ['resource' => [$resource]]);
        }

        $table = $def['table'];
        $keyColumns = $def['key_columns'];
        $allowed = $def['allowed_fields'];
        $autoAssign = !empty($def['auto_assign_id']);

        // 防呆：key_columns 必須與 CompositePrimaryKey::SCHEMAS 登錄的主鍵完全一致（順序＋欄名）。
        // 少登一欄就會讓「重複主鍵」檢查只比對部分鍵，把合法的新列誤判成 409；
        // 多登／錯登則讓 resource_id 與 audit_log.row_pk 指向一個不存在的鍵。
        $schemaKeys = CompositePrimaryKey::getSchema($table);
        if ($schemaKeys === null || $keyColumns !== $schemaKeys) {
            return $this->errorResponse($table . ' 主鍵宣告與登錄不一致（設定錯誤）', 500, ['pk' => ['schema_mismatch']]);
        }

        // 型別讀不到就不要寫。isTextColumn() 在讀不到時一律回 false，於是文本主鍵會被
        // (int) 轉型建到錯鍵上，而 D7 與 auto_assign 兩個守衛也都掛在 isTextColumn() 之下、
        // 會一起失效——三個保護同時無聲消失。寧可 500 也不要寫壞一列。
        if ($this->schemaUnavailable($table)) {
            return $this->errorResponse($table . ' 讀不到欄位型別，為避免寫錯主鍵已中止', 500, ['pk' => ['schema_unavailable']]);
        }

        // auto_assign_id 只在單一數值主鍵欄時有語義（複合主鍵沒有「下一個 id」；
        // 文本主鍵的 max(key)+1 更是毫無意義——`'060102' + 1` 不是一個階層路徑）。
        if ($autoAssign && count($keyColumns) !== 1) {
            return $this->errorResponse($table . ' 複合主鍵不支援自動分配主鍵（設定錯誤）', 500, ['pk' => ['auto_assign_unsupported']]);
        }
        if ($autoAssign && $this->isTextColumn($table, $keyColumns[0])) {
            return $this->errorResponse($table . ' 文本主鍵不支援自動分配主鍵（設定錯誤）', 500, ['pk' => ['auto_assign_unsupported']]);
        }

        // D7 前提：文本主鍵只在**該欄不在異體字落地替換範圍內**時才可登錄。
        // 若替換會動到主鍵，就必須先實作「兩形並存」查重（VariantEquivalentLookup 在
        // 「主鍵全部都在替換範圍內」時只記 warning 就跳過），否則替換會**製造**重複列
        // 而唯一鍵擋不住（不同字形＝不同鍵值）——那比完全不替換更糟。fail-closed。
        foreach ($keyColumns as $keyColumn) {
            if ($this->isTextColumn($table, $keyColumn)
                && VariantReplaceScope::modeFor($table, $keyColumn) !== null
            ) {
                return $this->errorResponse(
                    $table . '.' . $keyColumn . ' 是文本主鍵且在異體字替換範圍內，尚未支援（設定錯誤）',
                    500,
                    ['pk' => ['text_key_in_variant_scope']]
                );
            }
        }

        // 白名單校驗（可含主鍵欄）
        $disallowed = array_diff(array_keys($changes), array_merge($allowed, $keyColumns));
        if (!empty($disallowed)) {
            return $this->errorResponse('包含不允許的欄位', 422, [
                'changes' => ['disallowed_fields: ' . implode(', ', $disallowed)],
            ]);
        }

        // 決定主鍵：顯式（target.pk 或 changes 帶主鍵欄）優先；單鍵表未給時可自動分配。
        $explicitPk = [];
        $missingKeys = [];
        $badKeys = [];
        foreach ($keyColumns as $col) {
            $value = $targetPk[$col] ?? ($changes[$col] ?? null);
            if ($value === null || $value === '') {
                $missingKeys[] = $col;

                continue;
            }
            // 文本主鍵：**絕對不可以** (int) 轉型。OFFICE_TYPE_TREE 的節點 id 是零填補的
            // 階層路徑（'06'、'060102'），轉型會把 '06' 變成 6、把新節點建在錯誤的鍵上。
            if ($this->isTextColumn($table, $col)) {
                if (!is_string($value) && !is_int($value)) {
                    $badKeys[$col] = 'string';

                    continue;
                }
                $stringValue = (string) $value;
                $maxLength = $this->columnTypes($table)[strtolower($col)]['max_length'] ?? 255;
                if ($maxLength !== null && mb_strlen($stringValue) > $maxLength) {
                    $badKeys[$col] = 'max:' . $maxLength;

                    continue;
                }
                $explicitPk[$col] = $stringValue;

                continue;
            }

            // 數值主鍵：非數值一律是呼叫端錯誤。不擋的話 `(int) 'abc'` 會靜默變成 0
            // ——而 0 在 CBDB 往往是合法值（c_firstyear = 0 就是），於是憑空生出一列
            // 鍵值錯誤、事後看不出異常的記錄。
            // 順帶擋掉超出 PHP int 精度的字串：`(int) '99999999999999999999'` 會**飽和**成
            // PHP_INT_MAX 而不是報錯，於是值域檢查會看到一個「剛好在範圍內」的數字。
            if (!is_int($value) && !(is_string($value)
                && preg_match('/\A-?\d+\z/', $value) === 1
                && (string) (int) preg_replace('/\A(-?)0+(?=\d)/', '$1', $value) === preg_replace('/\A(-?)0+(?=\d)/', '$1', $value))) {
                $badKeys[$col] = 'numeric';

                continue;
            }
            $explicitPk[$col] = (int) $value;
        }

        if (!empty($badKeys)) {
            $errors = [];
            foreach ($badKeys as $col => $rule) {
                $errors['target.pk.' . $col] = [$rule];
            }

            return $this->errorResponse('主鍵格式不正確：' . implode('、', array_keys($badKeys)), 422, $errors);
        }

        // 主鍵也要驗值域。主鍵在白名單化時就被抽出去了，不會經過
        // CodeTableFieldValidator，所以這裡要自己驗——漏掉的話
        // `ADDR_BELONGS_DATA` 的 c_firstyear（smallint）收到 40000 會被非 strict 的
        // MariaDB 靜默截斷成 32767，於是這一列被建在一個**呼叫端沒有指定的主鍵**上：
        // 回應說建好了 40000，實際存的是 32767，之後照回應的鍵去改／刪都會 404。
        $ranges = $this->integerRanges($table);
        $outOfRangeKeys = [];
        foreach ($explicitPk as $col => $value) {
            $range = $ranges[strtolower($col)] ?? null;
            if ($range !== null && is_int($value) && ($value < $range[0] || $value > $range[1])) {
                $outOfRangeKeys[$col] = $range;
            }
        }

        if (!empty($outOfRangeKeys)) {
            $errors = [];
            foreach ($outOfRangeKeys as $col => $range) {
                $errors['target.pk.' . $col] = ['out_of_range:' . $range[0] . '..' . $range[1]];
            }

            return $this->errorResponse('主鍵超出欄位允許範圍：' . implode('、', array_keys($outOfRangeKeys)), 422, $errors);
        }

        if (!empty($missingKeys)) {
            // 單鍵＋auto_assign：允許整個主鍵缺席，服務端分配。
            if (!($autoAssign && count($missingKeys) === count($keyColumns))) {
                $errors = [];
                foreach ($missingKeys as $col) {
                    $errors['target.pk.' . $col] = ['required'];
                }

                return $this->errorResponse('缺少主鍵 ' . implode('、', $missingKeys), 422, $errors);
            }
            $explicitPk = [];
        }

        // 主鍵欄的參照存在性（config key_references）：排在重複檢查之前——指向不存在代碼的
        // 請求，先告訴呼叫端輸入錯在哪一欄，而不是回一個「已存在」或不指名的外鍵違反。
        // 主鍵欄不在落地替換範圍內（上面 fail-closed 檢查過），所以這裡驗的就是最終落庫值。
        $references = (array) ($def['key_references'] ?? []);
        $missingPkRefs = $this->findMissingReferences(
            array_intersect_key($explicitPk, $references),
            $references
        );
        if (!empty($missingPkRefs)) {
            $errors = [];
            foreach ($missingPkRefs as $col => $refTable) {
                $errors['target.pk.' . $col] = ['not_found:' . $refTable];
            }

            return $this->errorResponse('參照的代碼不存在：' . implode('、', array_keys($missingPkRefs)), 422, $errors);
        }

        // 顯式主鍵：先擋重複（TOCTOU 由交易內唯一鍵兜底）。
        if (!empty($explicitPk) && $this->whereByPk(DB::table($table), $explicitPk)->exists()) {
            return $this->errorResponse('目標主鍵已存在', 409, ['target.pk' => ['conflict']]);
        }

        $row = array_intersect_key($changes, array_flip($allowed));

        // 經緯度「空白／零值 → NULL」。掛鉤點與 update 端對稱（見
        // AbstractCodeTableMutationHandler 同一處的註解與 NormalizesCoordinatePairs 的
        // trait 註解）：**必須早於下面的 normalize() 與 validate()**，否則使用者留空的那
        // 一軸會先被轉成 null、不再可辨識，通知就消失了。
        //
        // create／update 兩端的掛鉤點必須對稱，這是硬約束而不是潔癖：只在單邊做會造出
        // 「新增進得去、之後改回同一個值卻 422」這種最難查的不對稱（理由詳見
        // CodeTableFieldValidator 的類註）。
        //
        // 表名**必須顯式傳**：本類別的表由請求決定、沒有 tableName()，省略會 fallback
        // 到不存在的方法而在 runtime 炸掉（不是靜態錯誤）。
        //
        // 一樣要呼叫 dropNoOpCoordinateNotices()，傳空陣列：新增沒有原始列，所以「沒送來、
        // 而且原值是 NULL」對每一個補寫的伙伴欄都成立，那些通知會被濾掉。這是對的——
        // 欄位是 `double DEFAULT NULL`，insert 時補一個 NULL 是真正的 no-op，沒有任何
        // 既存值被丟掉，說「另一軸也清空了」只會是雜訊。使用者自己送的那一欄（零／空白）
        // 仍然會留下通知，因為 submitted 的欄永遠不被濾。
        // **兩個累積器都必須在這裡重置，而不是各自在自己的掛鉤旁邊。**
        // handler 是容器解析的單例，`batch_mutate` 會用同一個實例跑完整批（實測各 item 的
        // spl_object_id 相同）。而下面有幾個 return 早於異體字掛鉤卻仍要掛通知（交易外的
        // tree_cycle 422），若 `resetVariantReplaced()` 留在掛鉤旁邊，那些 return 讀到的是
        // **上一個 item** 的 `variantReplaced`——回應會告訴使用者「你送的『淸』已正規化為
        // 『清』」，而這一筆他根本沒送那個字。`OFFICE_TYPE_TREE` 同時有 `c_parent_id` 與
        // 可替換的 `c_office_type_desc_chn`，所以這條路徑是真的走得到的。
        $this->resetVariantReplaced();
        $this->resetCoordinateCleared();
        $row = $this->applyCoordinateNormalization($row, $table, true);
        $this->dropNoOpCoordinateNotices([]);

        // 型別正規化 + 校驗：與 update 端共用同一份判定（CodeTableFieldValidator）。
        // 未登記型別的欄位一律要求 string|null 且 ≤ 255；不擋的話型別不合會變成資料庫層 500。
        // 第三個參數（文字欄接受 JSON 數字）**只有 create 端開啟**——這條路徑在加上校驗
        // 之前完全沒有型別檢查，突然改判 422 會打斷既有的外部 token 客戶端；update 端的
        // 嚴格要求則是刻意驗過的契約，不為了對稱而拆。理由詳見 normalize() 的類註。
        $row = CodeTableFieldValidator::normalize($row, $def, true);
        $validationErrors = CodeTableFieldValidator::validate($row, $def + ['integer_ranges' => $this->integerRanges($table)]);
        if (!empty($validationErrors)) {
            // 帶上座標通知：正規化已經跑過了，被 422 擋下來時使用者更需要知道
            // 「我送的座標被改成 NULL 了」。
            return $this->withCoordinateNotices($this->errorResponse('參數校驗失敗', 422, $validationErrors));
        }

        // 自參照樹：擋掉「自己當自己的上層」。父節點必須存在由資料庫的自參照外鍵保證
        // （違反 → 1452 → 422），但自我引用滿足外鍵、DB 擋不住。新增時只可能成 1-環
        // （新節點還不可能是誰的祖先）。
        //
        // 位置與 update 端一致：**在拼音歸一化與落地替換之前**。今天 c_parent_id 既不是
        // 拼音欄也不在替換範圍內，所以順序等價；但若哪天其中一項變了，「驗處理前的值、
        // 落庫處理後的值」正是 AGENTS §1.3 點名的那個陷阱——兩端保持同一個順序，
        // 才不會只有一邊踩到。
        $treeParentColumn = $def['tree_parent_column'] ?? null;
        if ($treeParentColumn !== null && count($keyColumns) === 1 && !empty($explicitPk)) {
            $cycleError = $this->findTreeCycle(
                $table,
                $keyColumns[0],
                $treeParentColumn,
                $explicitPk[$keyColumns[0]],
                $row[$treeParentColumn] ?? null
            );
            if ($cycleError !== null) {
                // 交易外的這條與交易內的孿生分支（下方 QueryException 那組）必須一致地掛上通知。
                // **這條是真的走得到的**：`OFFICE_TYPE_TREE` 同時有 `c_parent_id`（樹的上層欄）
                // 與可替換的 `c_office_type_desc_chn`，所以「改了字形又同時成環」是一個實際的請求。
                // 座標那一半確實走不到（沒有表同時登記 tree_parent_column 與座標對），但那是 config
                // 的巧合、不是結構保證。
                //
                // 這裡曾經出過一個 bug 值得記著：本條 return 早於下方的異體字掛鉤，所以一旦
                // `resetVariantReplaced()` 留在那個掛鉤旁邊，它讀到的就是**上一個 batch item** 的
                // 替換紀錄——回應會說「你送的『淸』已正規化」而這一筆根本沒送那個字。
                // 兩個累積器現在都在方法上方一起重置，就是為了這件事。
                return $this->withWriteNotices($this->errorResponse($cycleError, 422, ['changes' => ['tree_cycle']]));
            }
        }

        // §D-6 保存止血：Tier 1 拼音欄的 v→ü 靜默歸一化。**create 端原本沒有這一步**，
        // 於是同一個 `lv` 走 /api/v2/create 存 `lv`、走 /api/v2/mutate 或 /codes 存 `lü`
        // ——同一欄兩種寫法，而 §D-6 的承諾是「保存時一律歸一」。Tier 定義只有一份
        // （config/code_table_mutations.php），這裡按表名去查，不在本檔複製一份 tier 清單。
        // 順序比照 update 端：歸一化在落地替換之前。
        $row = PinyinUmlaut::normalizeFields($row, $this->tier1FieldsFor($table));

        // 異體字落地替換（型別驅動）。掛在白名單化之後、落庫（與 ToolsRepository::timestamp()
        // 蓋稽核欄）之前；稽核欄本來就在排除清單裡。char_variant_map 自身在 EXCLUDED_TABLES
        // （替換等於自我吞噬），所以對照表的維護不會被自己改寫。
        //
        // 這一步也修掉 G4 的不一致：TEXT_CODES.c_title_chn 走 Codes UI／書名批次匯入會被歸一，
        // 走 token API 卻不會——同一個輸入落庫兩種字形。
        // 「替換必須早於 PK 計算」在這條路徑上自然成立：主鍵在上面就已經決定，而文本
        // 主鍵只在「該欄不在替換範圍內」時才准登錄（上面的 fail-closed 檢查），
        // 所以替換不可能動到任何主鍵欄。
        // 第二個參數**必須顯式傳**：本類別沒有 tableName()，省略會 fallback 到不存在的
        // 方法而在 runtime 炸掉（不是靜態錯誤）。
        $row = $this->applyVariantReplacement($row, $table);

        // 非主鍵欄的參照存在性：必須排在落地替換**之後**（AGENTS §1.3：查表鍵要用落庫值），
        // 也因此回應要掛上替換通知。null 表示「不參照任何列」，不檢查。
        $missingFieldRefs = $this->findMissingReferences(
            array_filter(array_intersect_key($row, $references), static fn ($v) => $v !== null),
            $references
        );
        if (!empty($missingFieldRefs)) {
            $errors = [];
            foreach ($missingFieldRefs as $col => $refTable) {
                $errors['changes.' . $col] = ['not_found:' . $refTable];
            }

            return $this->withWriteNotices($this->errorResponse('參照的代碼不存在：' . implode('、', array_keys($missingFieldRefs)), 422, $errors));
        }

        $operationId = (string) Str::ulid();
        $operation = null;
        $insertedArray = [];
        $comment = is_string($meta['comment'] ?? null) ? trim($meta['comment']) : '';

        // char_variant_map：落庫前驗結構（單一 codepoint、不成環），否則成環的對照會讓
        // dropCycleEdges() 靜默丟掉整組邊、該組字的替換在全站停止（見 trait 註解）。
        if (($guardError = $this->guardCharVariantMapWrite($table, $row)) !== null) {
            return $guardError;
        }


        $duplicateLabelFields = (array) ($def['duplicate_label_fields'] ?? []);

        try {
            DB::transaction(function () use (&$operation, &$insertedArray, $table, $keyColumns, $explicitPk, $autoAssign, $row, $personId, $operationId, $comment, $treeParentColumn, $duplicateLabelFields) {
                // 名稱查重（config duplicate_label_fields）：排在配號與 INSERT 之前、同一個交易內。
                // $row 已經過落地替換，比的是落庫值（AGENTS §1.3）。
                foreach ($duplicateLabelFields as $labelColumn) {
                    $existingPk = $this->findDuplicateLabel($table, $keyColumns, $labelColumn, $row[$labelColumn] ?? null);
                    if ($existingPk !== null) {
                        throw new DuplicateCodeLabelException($labelColumn, $existingPk);
                    }
                }

                if (!empty($explicitPk)) {
                    $pk = $explicitPk;
                } else {
                    $keyColumn = $keyColumns[0];
                    $next = max(0, (int) DB::table($table)->max($keyColumn)) + 1;
                    // 顯式主鍵在上面驗過值域，自動配發的值不經那一道（見例外類註解）。
                    $range = $this->integerRanges($table)[strtolower($keyColumn)] ?? null;
                    if ($range !== null && $next > $range[1]) {
                        throw new AutoAssignedKeyOutOfRangeException($keyColumn, $range);
                    }
                    $pk = [$keyColumn => $next];
                }

                // 自參照樹：交易內鎖定複查（理由同 update 端——handle() 裡那次是「檢查後
                // 才寫」，鎖住走訪路徑才收斂得掉並發）。新增只可能成 1-環，但兩個同時
                // 新增互指的節點一樣可以繞過無鎖的檢查。
                if ($treeParentColumn !== null && count($keyColumns) === 1) {
                    $lockedCycleError = SelfReferencingTreeGuard::findCycle(
                        $table,
                        $keyColumns[0],
                        $treeParentColumn,
                        $pk[$keyColumns[0]],
                        $row[$treeParentColumn] ?? null,
                        true,
                    );
                    if ($lockedCycleError !== null) {
                        throw new TreeCycleException($lockedCycleError);
                    }
                }

                $rowData = array_merge($row, $pk);
                $rowData = $this->stampAuditColumns($table, $rowData);

                DB::table($table)->insert($rowData);

                $inserted = $this->whereByPk(DB::table($table), $pk)->first();
                $insertedArray = $this->auditLogService->normalizeRow($inserted);

                $resourceData = array_merge($insertedArray, ['__operation_id' => $operationId]);
                if ($comment !== '') {
                    $resourceData['__note'] = $comment;
                }

                $operation = $this->operationRepository->store(
                    Auth::id(),
                    $personId,
                    Operation::TYPE_CREATE,
                    $table,
                    CompositePrimaryKey::buildStoredResourceId($pk),
                    $resourceData,
                    []
                );

                $this->auditLogService->write(
                    $table,
                    'INSERT',
                    $pk,
                    null,
                    $insertedArray,
                    'user',
                    (string) Auth::id(),
                    $operation ? (string) $operation->id : null
                );
            });
        } catch (DuplicateCodeLabelException $e) {
            // 落地替換之後才走得到，所以要掛通知（使用者送「淸」被擋下時要知道比對的是「清」）。
            return $this->withWriteNotices($this->errorResponse(
                $e->getMessage() . '，未新增',
                409,
                ['changes.' . $e->column => ['duplicate_of:' . http_build_query($e->existingPk)]]
            ));
        } catch (TreeCycleException $e) {
            // 交易內的鎖定複查擋下的競態；與上面那次同樣回 422 tree_cycle。
            return $this->withWriteNotices($this->errorResponse($e->getMessage(), 422, ['changes' => ['tree_cycle']]));
        } catch (AutoAssignedKeyOutOfRangeException $e) {
            // 現有最大碼已到值域上限，但中間可能還有空號：請呼叫端在 target.pk 明確指定。
            return $this->withWriteNotices($this->errorResponse(
                $e->getMessage() . '，請在 target.pk 明確指定主鍵',
                422,
                ['target.pk.' . $e->column => ['auto_assign_exhausted:' . $e->range[0] . '..' . $e->range[1]]]
            ));
        } catch (\Illuminate\Database\QueryException $e) {
            // 這幾個回應都在落地替換之後，所以**必須**帶 notices（AGENTS §1.3：成功、409、
            // 422 都要掛）——被擋下來時使用者更需要知道自己輸入的字被正規化了，否則交易
            // 回滾後他重送的內容會與他以為送出的不同。
            //
            // 判定順序不可調換：SQLite 的 UNIQUE／FOREIGN KEY／NOT NULL 共用 errno 19，
            // trait 內以訊息互斥（見 HandlesCodeTableWrites）。
            //
            // 外鍵指向不存在的列（如 ADDR_BELONGS_DATA 的上級地名尚未建立）是呼叫端的
            // 輸入問題，要回 422 而不是把資料庫例外冒成 500。
            // 鎖競爭（deadlock／lock wait timeout）：交易已回滾、沒有寫出環，
            // 是可直接重試的暫時性衝突，回 409 而不是 500。自參照樹的鎖定走訪會讓
            // 兩個方向相反的重掛以不同順序取鎖，資料庫因此可能挑一方回滾。
            if ($this->isLockContention($e)) {
                return $this->withWriteNotices($this->errorResponse('與其他同時進行的修改發生鎖衝突，請重試', 409, ['changes' => ['lock_contention']]));
            }
            if ($this->isForeignKeyViolation($e)) {
                return $this->withWriteNotices($this->errorResponse('關聯的記錄不存在（外鍵約束）', 422, ['changes' => ['foreign_key_violation']]));
            }
            // NOT NULL／CHECK：理論上已由 not_null_fields 在 422 擋下，這裡是登記漏了時的兜底。
            if ($this->isNotNullOrCheckViolation($e)) {
                return $this->withWriteNotices($this->errorResponse('欄位不可為空', 422, ['changes' => ['not_null_violation']]));
            }
            // 值轉換／超出範圍（strict sql_mode 才會拋）：同樣是輸入問題，兜底轉 422。
            if ($this->isValueRangeOrConversionViolation($e)) {
                return $this->withWriteNotices($this->errorResponse('欄位值超出允許範圍或型別不符', 422, ['changes' => ['invalid_value']]));
            }
            // 顯式撞號 TOCTOU、或 auto-assign 並發搶到同 id → 唯一鍵衝突轉 409（呼叫端可重試）。
            if ($this->isUniqueConstraintViolation($e)) {
                return $this->withWriteNotices($this->errorResponse('目標主鍵已存在（並發衝突，請重試）', 409, ['target.pk' => ['conflict']]));
            }

            throw $e;
        }

        $this->resetVariantMapCacheIfNeeded($table);

        $resultPk = [];
        foreach ($keyColumns as $col) {
            // 文本主鍵不可轉 int（會把 '060102' 變成 60102，呼叫端拿著回應的鍵回來就查不到）。
            $resultPk[$col] = $this->isTextColumn($table, $col)
                ? (string) ($insertedArray[$col] ?? '')
                : (int) ($insertedArray[$col] ?? 0);
        }

        return $this->withWriteNotices(response()->json([
            'ok' => true,
            'resource' => $def['resource'],
            'mode' => 'direct',
            'operation' => 'create',
            'result' => [
                'pk' => $resultPk,
                'status' => 'created',
                'operation_id' => $operation?->id,
                'row' => $insertedArray,
            ],
        ]));
    }

    /**
     * 逐欄確認被參照列存在（config `key_references`）。
     *
     * 文本欄要求與被參照列的實際值**精確相等**：prod 是 utf8mb4_general_ci（不分大小寫、
     * PAD SPACE），SQL 比較下 `'XA'` 等於 `'xa'`、`'08 '` 等於 `'08'`，外鍵也放行，於是會建出
     * 一列鍵值與被參照列不同形的關聯。所以取回實際值，用 PHP 嚴格比較。（經 HTTP 進來的
     * 前後空白已先被全域 TrimStrings 修掉，實際走得到的是大小寫那一半。）
     *
     * @param array<string,mixed> $values 欄名 => 要落庫的值
     * @param array<string,array{table:string,column:string}> $references
     * @return array<string,string> 找不到參照的欄名 => 被參照表
     */
    protected function findMissingReferences(array $values, array $references): array {
        $missing = [];
        foreach ($values as $col => $value) {
            $refTable = (string) ($references[$col]['table'] ?? '');
            $refColumn = (string) ($references[$col]['column'] ?? '');
            if ($refTable === '' || $refColumn === '') {
                // 設定錯誤：寧可擋下也不要當作「參照存在」放行。
                $missing[$col] = $refTable !== '' ? $refTable : '?';

                continue;
            }

            if ($this->isTextColumn($refTable, $refColumn)) {
                $found = DB::table($refTable)->where($refColumn, (string) $value)->pluck($refColumn)
                    ->contains(static fn ($stored) => (string) $stored === (string) $value);
            } else {
                // 數值參照只收整數或純數字字串：MariaDB 會把 '1abc' 當成 1 比較，
                // 讓一個格式錯誤的值「剛好」找到參照。
                $found = (is_int($value) || (is_string($value) && preg_match('/\A-?\d+\z/', $value) === 1))
                    && DB::table($refTable)->where($refColumn, $value)->exists();
            }

            if (!$found) {
                $missing[$col] = $refTable;
            }
        }

        return $missing;
    }

    /**
     * 名稱查重：既有列中第一筆「異體字歸一後與 $value 相同」的主鍵；沒有則 null。
     *
     * **兩側都歸一**（AGENTS §1.3「兩形並存」）：D6 不回溯校正，既有列可能存變體形「淸」，
     * 而本次落庫值已是參考形「清」——只做 SQL 精確比對會漏掉，鑄出同義兩列。歸一函式用
     * `VariantLabelMap::normalizeLabel()`，與社會機構匯入的「類型標籤→代碼」對照同一個：
     * 查重放行的值，在對照表裡就不會與既有列碰撞。
     *
     * 全表讀取並 `lockForUpdate()`：只給小字典表用（見 config 註解）。必須在交易內呼叫——
     * InnoDB 對全表掃描加 next-key lock，並發的同名新增會在這裡排隊，不留 TOCTOU。
     * 比對在 PHP 端做嚴格相等（general_ci 不分大小寫／PAD SPACE，不能交給 SQL）。
     *
     * @param array<int,string> $keyColumns
     * @return array<string,mixed>|null
     */
    protected function findDuplicateLabel(string $table, array $keyColumns, string $column, mixed $value): ?array {
        if (!is_string($value)) {
            return null;
        }
        $normalized = VariantLabelMap::normalizeLabel($value, $table, $column);
        if ($normalized === '') {
            return null;
        }

        $candidates = DB::table($table)
            ->whereNotNull($column)
            ->orderBy($keyColumns[0])
            ->lockForUpdate()
            ->get(array_merge($keyColumns, [$column]));

        foreach ($candidates as $candidate) {
            if (VariantLabelMap::normalizeLabel((string) $candidate->{$column}, $table, $column) === $normalized) {
                $pk = [];
                foreach ($keyColumns as $keyColumn) {
                    $pk[$keyColumn] = $candidate->{$keyColumn};
                }

                return $pk;
            }
        }

        return null;
    }

    /**
     * 該表的 §D-6 Tier 1 拼音欄（純拼音、無西文，保存時靜默 v→ü）。
     *
     * Tier 的定義只存在於 `config/code_table_mutations.php`（update 端的 config）；
     * 這裡按**表名**去查而不是在 code_table_writes 複製一份，否則兩份 tier 清單一定會漂移
     * ——而漂移的症狀是「同一個值在新增與修改後落庫成不同字形」，最難查的那一類。
     * 沒登錄在那份 config 的表（純新增表）回空陣列＝不做歸一。
     *
     * @return array<int,string>
     */
    protected function tier1FieldsFor(string $table): array {
        foreach ((array) config('code_table_mutations.tables', []) as $definition) {
            if (($definition['table'] ?? null) === $table) {
                return (array) ($definition['tier1_fields'] ?? []);
            }
        }

        return [];
    }

    /**
     * 蓋建檔稽核欄（AGENTS.md §1.2，經 AuditActor）。
     *
     * 為什麼要先看 schema：ToolsRepository::timestamp() 無條件塞 c_created_by／c_created_date，
     * 而 CBDB 的表不是每張都有這組欄位。缺欄的表會直接以「Unknown column」失敗——
     * 這正是 ADDR_CODES 在補上 2026_09_10 那支 migration 之前必然新增失敗的原因。
     * 這裡按實際欄位過濾，讓 config 登錄新表時不必先確認稽核欄是否齊全。
     *
     * @param array<string,mixed> $rowData
     * @return array<string,mixed>
     */
    protected function stampAuditColumns(string $table, array $rowData): array {
        $stamped = app(ToolsRepository::class)->timestamp($rowData, true);

        $columns = $this->columnListing($table);
        // 查不到欄位（連線／權限異常）時**不剔除**：寧可讓插入以「Unknown column」失敗，
        // 也不要靜默插進一列沒有署名與時間的資料（那正是 §1.2 要防的反面）。
        if ($columns === []) {
            return $stamped;
        }

        foreach (['c_created_by', 'c_created_date'] as $column) {
            if (!in_array(strtolower($column), $columns, true)) {
                unset($stamped[$column]);
            }
        }

        return $stamped;
    }
}
