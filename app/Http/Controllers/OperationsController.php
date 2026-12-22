<?php

namespace App\Http\Controllers;

use App\Models\BiogMain;
use App\Models\OfficeCode;
use App\Models\OfficeCodeTypeRel;
use App\Models\OfficeTypeTree;
use App\Models\Operation;
use App\Repositories\OperationRepository;
use App\Services\CharVariantMapService;
use App\Support\BasicInformationHistory;
use App\Support\CompositePrimaryKey;
use App\Support\CoordinatePairNormalizer;
use App\Support\EntityAggregateRegistry;
use App\Support\SelfReferencingTreeGuard;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

class OperationsController extends Controller {
    protected $operationRepository;
    protected array $auditCurrentRowCache = [];
    /** @var array<string, true> 已記過的現況查詢降級警告，同一次請求內去重。 */
    protected array $loggedDegradations = [];

    public function __construct(OperationRepository $operationRepository) {
        $this->operationRepository = $operationRepository;
    }

    // 原本這裡有一個空的 store()（body 整段被註解掉），唯一入口是
    // `Route::resource('operations', ...)` 生出的 POST /operations。該 resource 已於 #1250
    // 移除（它同時生出五條指向不存在方法的路由），空 store 因此完全無入口，一併刪除。
    // 操作紀錄的寫入一律經 v2 mutation handler 或 OperationRepository，不從這裡進來。

    protected function buildOperationsListing(Request $request): array {
        $proposalsOnly = filter_var($request->input('proposals_only', false), FILTER_VALIDATE_BOOLEAN);
        $historyContext = $this->resolveHistoryContext($request);

        $query = Operation::where('crowdsourcing_status', 0);
        $statusFilters = [];

        if ($proposalsOnly) {
            $rawStatuses = $request->input('status', []);
            if (!is_array($rawStatuses)) {
                $rawStatuses = [$rawStatuses];
            }
            $allowedStatuses = ['pending', 'approved', 'rejected', 'cancelled'];
            $statusFilters = array_values(array_intersect($rawStatuses, $allowedStatuses));

            $query->whereIn('op_type', [
                Operation::TYPE_PROPOSAL_CREATE,
                Operation::TYPE_PROPOSAL_UPDATE,
            ]);

            if (!empty($statusFilters)) {
                $query->where(function ($subQuery) use ($statusFilters) {
                    foreach ($statusFilters as $status) {
                        $subQuery->orWhere('resource_data', 'like', '%"__review_status":"' . $status . '"%');
                    }
                });
            }
        } else {
            $query->whereNotIn('op_type', [
                Operation::TYPE_PROPOSAL_CREATE,
                Operation::TYPE_PROPOSAL_UPDATE,
            ]);
        }

        // 修改人篩選（支援 user_id 或 name 模糊匹配）
        $editorFilter = trim($request->input('editor', ''));
        if ($editorFilter !== '') {
            $query->whereHas('user', function ($q) use ($editorFilter) {
                if (ctype_digit($editorFilter)) {
                    $q->where('id', (int) $editorFilter);
                } else {
                    $q->where('name', 'like', '%' . $editorFilter . '%');
                }
            });
        }

        // 修改類型篩選（多選 op_type，僅非 proposals 模式）
        if (!$proposalsOnly) {
            $rawOpTypes = $request->input('op_type', []);
            if (!is_array($rawOpTypes)) {
                $rawOpTypes = [$rawOpTypes];
            }
            $opTypeFilter = array_values(array_intersect(
                array_filter(array_map('intval', $rawOpTypes)),
                [1, 2, 3, 4, 8, 9]
            ));
            if (!empty($opTypeFilter)) {
                $query->whereIn('op_type', $opTypeFilter);
            }
        }

        if ($historyContext !== null) {
            $this->applyHistoryFilter($query, $historyContext);
        }

        $lists = $query->orderBy('updated_at', 'desc')->paginate(20);
        $lists->appends($request->except('page'));
        //將物件轉為陣列進行陣列比對
        $listsArr = $this->operationRepository->objectToArray($lists);
        $dataRows = isset($listsArr['data']) && is_array($listsArr['data']) ? $listsArr['data'] : [];
        $auditLogsByOperation = $this->loadAuditLogsByOperation($dataRows);
        $all = count($dataRows);
        for ($x = 0;$x < $all;$x++) {
            $c_personid = '';
            $arr3 = [];
            $resource = $dataRows[$x]['resource'];
            $arr1 = $dataRows[$x]['resource_data'];
            $arr2 = $dataRows[$x]['resource_original'];
            $operationId = (string) ($dataRows[$x]['id'] ?? '');
            $auditLogsForOperation = $auditLogsByOperation[$operationId] ?? [];
            $lists[$x]->setAttribute('audit_logs', $auditLogsForOperation);
            $lists[$x]->setAttribute(
                'affected_person_ids',
                $this->extractAffectedPersonIds($dataRows[$x], $auditLogsForOperation)
            );
            //20191225實時比對的程式判斷
            if (!empty($c_personid = $dataRows[$x]['c_personid']) && $dataRows[$x]['resource'] == "BIOG_MAIN") {
                // 提案尚未核准（人物還沒建出來）或人物已被合併／刪除時 find() 會是 null，
                // 直接 ->toArray() 會炸掉整頁；查不到就當「沒有現況」。
                $biogMain = BiogMain::find($c_personid);
                $arr3 = $biogMain ? $biogMain->toArray() : null;
            } elseif (!empty($resource_id = $dataRows[$x]['resource_id']) && !empty($resource = $dataRows[$x]['resource'])) {
                // 新格式：query-string 格式的 resource_id（由 buildStoredResourceId() 產生）
                // 若 schema key 驗證失敗（舊格式值恰好含 '='），自動回退到舊格式 switch/case
                $usedNewFormat = false;
                if (str_contains($resource_id, '=') && !str_contains($resource_id, '_._')) {
                    $parsedPk = CompositePrimaryKey::parseStoredResourceId($resource_id, $resource);
                    if ($parsedPk !== null) {
                        // id 已確認是新格式，即使下面查不了也不能回退舊格式 switch——
                        // 那會拿同一串去按 '-' 亂切，切出來的欄值是錯的。
                        $usedNewFormat = true;
                        // BIOG_TEXT_DATA 在 SCHEMAS 中有別名 TEXT_DATA，但資料表名為 BIOG_TEXT_DATA
                        $tableName = ($resource === 'TEXT_DATA') ? 'BIOG_TEXT_DATA' : $resource;
                        // resource 對不到實體表、或主鍵欄名已被 migration 改掉時別硬查，
                        // 否則 SQL 例外會把整頁打成 500（現況欄降級為「未取得」即可）。
                        // 表不存在時 getColumnListing() 回空陣列，等於「每個欄位都缺」，不需另外 hasTable。
                        $missingPkColumns = $this->missingColumnsForTable($tableName, array_keys($parsedPk));

                        if (!empty($missingPkColumns)) {
                            $tableExists = !empty($this->getColumnListing($tableName));
                            $this->logCurrentRowDegradationOnce(
                                $tableExists
                                    ? '操作紀錄現況比對：主鍵欄名在現行 schema 已不存在，略過現況查詢'
                                    : '操作紀錄現況比對：resource 對不到實體表，略過現況查詢',
                                [
                                    'resource' => $resource,
                                    'resource_id' => $resource_id,
                                    'table_name' => $tableName,
                                    // 表不存在時這裡會是整組主鍵欄，屬預期（沒有任何欄位對得上）。
                                    'missing_columns' => $missingPkColumns,
                                    'operation_id' => $dataRows[$x]['id'] ?? null,
                                ]
                            );
                            $arr3 = null;
                        } else {
                            $currentRowQuery = DB::table($tableName);
                            foreach ($parsedPk as $col => $val) {
                                if ($val === 'NULL' || $val === null) {
                                    $currentRowQuery->whereNull($col);
                                } else {
                                    $currentRowQuery->where($col, '=', $val);
                                }
                            }

                            if ($resource === 'POSTED_TO_ADDR_DATA') {
                                // POSTED_TO_ADDR_DATA 使用 rows 格式
                                $personId = $dataRows[$x]['c_personid'] ?? null;
                                if ($personId === null) {
                                    $decoded = json_decode($arr1, true);
                                    if (is_array($decoded) && isset($decoded['rows'][0]['c_personid'])) {
                                        $personId = (int) $decoded['rows'][0]['c_personid'];
                                    }
                                }
                                if ($personId !== null) {
                                    $currentRowQuery->where('c_personid', $personId);
                                }
                                $arr3 = $this->mapPostedToAddrRows($currentRowQuery, $resource_id, $dataRows[$x]['id'] ?? null);
                            } else {
                                $arr3 = json_decode(json_encode($currentRowQuery->first()), true);
                            }
                        }
                    }
                }
                if (!$usedNewFormat) {
                    switch ($resource) {
                        case "OFFICE_CODES":
                            if ($office = OfficeCode::find($resource_id)) {
                                $arr3 = $office->toArray();
                            }

                            break;
                        case "OFFICE_CODE_TYPE_REL":
                            if (strpos($resource_id, '_._') !== false) {
                                $temp_l = explode('_._', $resource_id);
                            } else {
                                $temp_l = explode('-', $resource_id);
                            }
                            if (!$this->hasEnoughIdSegments($temp_l, 2, $resource, $resource_id, $dataRows[$x]['id'] ?? null)) {
                                $arr3 = null;

                                break;
                            }
                            $relation = OfficeCodeTypeRel::where('c_office_id', $temp_l[0])
                                ->where('c_office_tree_id', $temp_l[1])
                                ->first();
                            if ($relation) {
                                $arr3 = $relation->toArray();
                            }

                            break;
                        case "OFFICE_TYPE_TREE":
                            if ($tree = OfficeTypeTree::find($resource_id)) {
                                $arr3 = $tree->toArray();
                            }

                            break;
                            //20251213新增差異比對紀錄
                        case "BIOG_ADDR_DATA":
                            $addr_l = explode("-", $resource_id);
                            if (!$this->hasEnoughIdSegments($addr_l, 4, $resource, $resource_id, $dataRows[$x]['id'] ?? null)) {
                                $arr3 = null;

                                break;
                            }
                            $arr3 = DB::table('BIOG_ADDR_DATA')->where([
                                ['c_personid', '=', $addr_l[0]],
                                ['c_addr_id', '=', $addr_l[1]],
                                ['c_addr_type', '=', $addr_l[2]],
                                ['c_sequence', '=', $addr_l[3]],
                            ])->first();
                            $arr3 = json_encode($arr3);
                            $arr3 = json_decode($arr3, true);

                            break;
                        case "ALTNAME_DATA":
                            // 使用 CompositePrimaryKey 解析 resource_id（支援歷史 4-key 與新 3-key），返回 3-key 查詢
                            $parsedAlt = CompositePrimaryKey::parseStoredResourceId($resource_id, 'ALTNAME_DATA');
                            // 與上方新格式路徑同一道把關：ALTNAME_DATA 的主鍵組合本身就變動過
                            // （4-key → 3-key，#834），欄名對不上就別硬查，免得 SQL 例外打掛整頁。
                            if ($parsedAlt !== null
                                && empty($this->missingColumnsForTable('ALTNAME_DATA', array_keys($parsedAlt)))) {
                                $altQuery = DB::table('ALTNAME_DATA');
                                foreach ($parsedAlt as $col => $val) {
                                    if ($val === 'NULL' || $val === null) {
                                        $altQuery->whereNull($col);
                                    } else {
                                        $altQuery->where($col, '=', $val);
                                    }
                                }
                                $arr3 = $altQuery->first();
                            } else {
                                $this->logCurrentRowDegradationOnce('操作紀錄現況比對：ALTNAME_DATA resource_id 無法解析或欄名對不上，略過現況查詢', [
                                    'resource' => $resource,
                                    'resource_id' => $resource_id,
                                    'operation_id' => $dataRows[$x]['id'] ?? null,
                                ]);
                                $arr3 = null;
                            }
                            $arr3 = json_encode($arr3);
                            $arr3 = json_decode($arr3, true);

                            break;
                            //20251214新增差異比對紀錄
                        case "BIOG_TEXT_DATA":
                            $temp_l = explode("-", $resource_id);
                            if (!$this->hasEnoughIdSegments($temp_l, 3, $resource, $resource_id, $dataRows[$x]['id'] ?? null)) {
                                $arr3 = null;

                                break;
                            }
                            $arr3 = DB::table('BIOG_TEXT_DATA')->where([
                                ['c_personid', '=', $temp_l[0]],
                                ['c_textid', '=', $temp_l[1]],
                                ['c_role_id', '=', $temp_l[2]],
                            ])->first();
                            $arr3 = json_encode($arr3);
                            $arr3 = json_decode($arr3, true);

                            break;
                        case "POSTED_TO_OFFICE_DATA":
                            // 檢測分隔符類型：支持兩種格式 '_._'（代碼表／複合主鍵提案）或 '-'（舊版人物提案）。
                            // 兩種格式的欄位順序都與 CompositePrimaryKey::SCHEMAS 一致（c_office_id、c_posting_id）。
                            if (strpos($resource_id, '_._') !== false) {
                                $temp_l = explode('_._', $resource_id);
                            } else {
                                $temp_l = explode('-', $resource_id);
                            }
                            if (!$this->hasEnoughIdSegments($temp_l, 2, $resource, $resource_id, $dataRows[$x]['id'] ?? null)) {
                                $arr3 = null;

                                break;
                            }
                            $_officeid = $temp_l[0];
                            $_postingid = $temp_l[1];
                            $arr3 = DB::table('POSTED_TO_OFFICE_DATA')->where([['c_office_id' , '=', $_officeid], ['c_posting_id' , '=', $_postingid]])->first();
                            $arr3 = json_encode($arr3);
                            $arr3 = json_decode($arr3, true);

                            break;
                        case "POSTED_TO_ADDR_DATA":
                            // resource_id 沿用 POSTED_TO_OFFICE_DATA 格式，同樣有 '_._'／'-' 兩種分隔符。
                            $addrParts = strpos($resource_id, '_._') !== false
                                ? explode('_._', $resource_id)
                                : explode('-', $resource_id);
                            $postingOfficeId = $addrParts[0] ?? null;
                            $postingId = $addrParts[1] ?? null;
                            $personId = $dataRows[$x]['c_personid'] ?? null;
                            if ($personId === null) {
                                $decoded = json_decode($arr1, true);
                                if (is_array($decoded) && isset($decoded['rows'][0]['c_personid'])) {
                                    $personId = (int) $decoded['rows'][0]['c_personid'];
                                }
                            }
                            if ($personId !== null && $postingId !== null) {
                                $currentRowQuery = DB::table('POSTED_TO_ADDR_DATA')
                                    ->where('c_personid', $personId)
                                    ->where('c_posting_id', $postingId);
                                if ($postingOfficeId !== null && $postingOfficeId !== '') {
                                    $currentRowQuery->where('c_office_id', $postingOfficeId);
                                }
                                $arr3 = $this->mapPostedToAddrRows($currentRowQuery, $resource_id, $dataRows[$x]['id'] ?? null);
                            } else {
                                $arr3 = [];
                            }

                            break;
                            //20251205新增入仕差異比對紀錄
                        case "ENTRY_DATA":
                            // 檢測分隔符類型：支持兩種格式 '_._' (CodesController) 或 '-' (BasicInformationProposalController)
                            if (strpos($resource_id, '_._') !== false) {
                                // 使用 _._格式
                                $entry_1 = explode('_._', $resource_id);
                            } else {
                                // 使用 - 格式
                                $alt = str_replace("--", "-minus", $resource_id);
                                //聯合主鍵保留字弱點防禦函式，解析保留字。
                                $alt = $this->unionPKDef_decode($alt);
                                $entry_1 = explode("-", $alt);
                                foreach ($entry_1 as $key => $value) {
                                    // 注意：必須先處理 (minus) 再處理 minus
                                    $value = str_replace("(minus)", "-", $value);
                                    $entry_1[$key] = str_replace("minus", "-", $value);
                                }
                            }
                            if (!$this->hasEnoughIdSegments($entry_1, 10, $resource, $resource_id, $dataRows[$x]['id'] ?? null)) {
                                $arr3 = null;

                                break;
                            }
                            $arr3 = DB::table('ENTRY_DATA')->where([
                                            ['c_personid', '=', $entry_1[0]],
                                            ['c_entry_code', '=', $entry_1[1]],
                                            ['c_sequence', '=', $entry_1[2]],
                                            ['c_kin_code', '=', $entry_1[3]],
                                            ['c_assoc_code', '=', $entry_1[4]],
                                            ['c_kin_id', '=', $entry_1[5]],
                                            ['c_year', '=', $entry_1[6]],
                                            ['c_assoc_id', '=', $entry_1[7]],
                                            ['c_inst_code', '=', $entry_1[8]],
                                            ['c_inst_name_code', '=', $entry_1[9]],
                            ])->first();
                            $arr3 = json_encode($arr3);
                            $arr3 = json_decode($arr3, true);

                            //dd($arr3);
                            break;
                            //20251208新增事件差異比對紀錄
                        case "EVENTS_DATA":
                            // 支持新格式 "c_personid-c_sequence-c_event_code" 和舊格式 "c_sequence"
                            $eventParts = explode('-', $resource_id);
                            $eventQuery = DB::table('EVENTS_DATA')->where('c_personid', $c_personid);
                            if (count($eventParts) >= 3) {
                                // 新格式：resource_id = "c_personid-c_sequence-c_event_code"
                                $eventQuery->where('c_sequence', $eventParts[1])
                                           ->where('c_event_code', $eventParts[2]);
                            } else {
                                // 舊格式：resource_id = "c_sequence"
                                $eventQuery->where('c_sequence', $resource_id);
                            }
                            $arr3 = $eventQuery->first();
                            $arr3 = json_encode($arr3);
                            $arr3 = json_decode($arr3, true);

                            break;
                            //20251208新增社會區別差異比對紀錄
                        case "STATUS_DATA":
                            // 檢測分隔符類型：支持兩種格式 '_._' (CodesController) 或 '-' (BasicInformationProposalController)
                            if (strpos($resource_id, '_._') !== false) {
                                // 使用 _._格式
                                $status_1 = explode('_._', $resource_id);
                            } else {
                                // 使用 - 格式
                                $alt = str_replace("--", "-minus", $resource_id);
                                //聯合主鍵保留字弱點防禦函式，解析保留字。
                                $alt = $this->unionPKDef_decode($alt);
                                $status_1 = explode("-", $alt);
                                foreach ($status_1 as $key => $value) {
                                    // 注意：必須先處理 (minus) 再處理 minus
                                    $value = str_replace("(minus)", "-", $value);
                                    $status_1[$key] = str_replace("minus", "-", $value);
                                }
                            }
                            if (!$this->hasEnoughIdSegments($status_1, 3, $resource, $resource_id, $dataRows[$x]['id'] ?? null)) {
                                $arr3 = null;

                                break;
                            }
                            $arr3 = DB::table('STATUS_DATA')->where([
                                ['c_personid', '=', $status_1[0]],
                                ['c_sequence', '=', $status_1[1]],
                                ['c_status_code', '=', $status_1[2]],
                            ])->first();
                            $arr3 = json_encode($arr3);
                            $arr3 = json_decode($arr3, true);

                            break;
                            //20251208新增親屬差異比對紀錄
                        case "KIN_DATA":
                            // 檢測分隔符類型：支持兩種格式 '_._' (CodesController) 或 '-' (BasicInformationProposalController)
                            if (strpos($resource_id, '_._') !== false) {
                                // 使用 _._格式
                                $kin_1 = explode('_._', $resource_id);
                            } else {
                                // 使用 - 格式
                                $alt = str_replace("--", "-minus", $resource_id);
                                //聯合主鍵保留字弱點防禦函式，解析保留字。
                                $alt = $this->unionPKDef_decode($alt);
                                $kin_1 = explode("-", $alt);
                                foreach ($kin_1 as $key => $value) {
                                    // 注意：必須先處理 (minus) 再處理 minus
                                    $value = str_replace("(minus)", "-", $value);
                                    $kin_1[$key] = str_replace("minus", "-", $value);
                                }
                            }
                            if (!$this->hasEnoughIdSegments($kin_1, 3, $resource, $resource_id, $dataRows[$x]['id'] ?? null)) {
                                $arr3 = null;

                                break;
                            }
                            $arr3 = DB::table('KIN_DATA')->where([
                                ['c_personid', '=', $kin_1[0]],
                                ['c_kin_id', '=', $kin_1[1]],
                                ['c_kin_code', '=', $kin_1[2]],
                            ])->first();
                            $arr3 = json_encode($arr3);
                            $arr3 = json_decode($arr3, true);

                            break;
                            //20251208新增社會關係差異比對紀錄
                        case "ASSOC_DATA":
                            // 檢測分隔符類型：支持兩種格式 '_._' (CodesController) 或 '-' (BasicInformationProposalController)
                            if (strpos($resource_id, '_._') !== false) {
                                // 使用 _._格式
                                // 分隔符是照原始 id 嗅探的，而 c_text_title 是自由文字——標題本身含
                                // '_._' 時，dash 格式的 id 會誤走這條分支而切不出 9 段，故先擋片段數。
                                $assoc_1 = explode('_._', $resource_id);
                                if (!$this->hasEnoughIdSegments($assoc_1, 7, $resource, $resource_id, $dataRows[$x]['id'] ?? null)) {
                                    $arr3 = null;

                                    break;
                                }
                                $arr3 = DB::table('ASSOC_DATA')->where([
                                    ['c_personid', '=', $assoc_1[0]],
                                    ['c_assoc_code', '=', $assoc_1[1]],
                                    ['c_assoc_id', '=', $assoc_1[2]],
                                    ['c_kin_code', '=', $assoc_1[3]],
                                    ['c_kin_id', '=', $assoc_1[4]],
                                    ['c_assoc_kin_code', '=', $assoc_1[5]],
                                    ['c_assoc_kin_id', '=', $assoc_1[6]],
                                    ['c_text_title', '=', $assoc_1[7] ?? ''],
                                    ['c_assoc_first_year', '=', $assoc_1[8] ?? '-9999'],
                                ])->first();
                            } else {
                                // 使用 - 格式
                                // 策略：先嘗試新格式（不做 -- 替換），如果找不到再嘗試舊格式（做 -- 替換）
                                // 這樣可以正確處理新格式中空 c_text_title 導致的 -- 情況

                                // 輔助函數：解碼保留字（不包括 -- 和 minus）
                                $decodeReserved = function ($str) {
                                    $str = str_replace("(slash)", "/", $str);
                                    $str = str_replace("(backslash)", "\\", $str);
                                    $str = str_replace("(brackets)", "{", $str);
                                    $str = str_replace("(brackets_r)", "}", $str);
                                    $str = str_replace("(question)", "?", $str);
                                    $str = str_replace("(hash)", "#", $str);
                                    $str = str_replace("(amp)", "&", $str);

                                    return $str;
                                };

                                // 輔助函數：解析 segments 中的 minus 編碼
                                $decodeMinusInSegments = function ($segments) {
                                    foreach ($segments as $key => $value) {
                                        // 注意：必須先處理 (minus) 再處理 minus，否則 (minus) 會變成 (-)
                                        $value = str_replace("(minus)", "-", $value);  // 新版 (minus) 編碼
                                        $value = str_replace("minus", "-", $value);  // 舊版 -- 格式的向後兼容
                                        $segments[$key] = $value;
                                    }

                                    return $segments;
                                };

                                $arr3 = null;

                                // 第一次嘗試：新格式（不做 -- 替換，保留空欄位邊界）
                                $alt_new = $decodeReserved($resource_id);
                                $assoc_1_new = explode("-", $alt_new);
                                $assoc_1_new = $decodeMinusInSegments($assoc_1_new);

                                $totalParts = count($assoc_1_new);
                                if ($totalParts >= 9) {
                                    $c_assoc_first_year_new = $assoc_1_new[$totalParts - 1];
                                    if ($totalParts > 9) {
                                        $c_text_title_new = implode('-', array_slice($assoc_1_new, 7, $totalParts - 8));
                                    } else {
                                        $c_text_title_new = $assoc_1_new[7] ?? '';
                                    }

                                    $arr3 = DB::table('ASSOC_DATA')->where([
                                        ['c_personid', '=', $assoc_1_new[0]],
                                        ['c_assoc_code', '=', $assoc_1_new[1]],
                                        ['c_assoc_id', '=', $assoc_1_new[2]],
                                        ['c_kin_code', '=', $assoc_1_new[3]],
                                        ['c_kin_id', '=', $assoc_1_new[4]],
                                        ['c_assoc_kin_code', '=', $assoc_1_new[5]],
                                        ['c_assoc_kin_id', '=', $assoc_1_new[6]],
                                        ['c_text_title', '=', $c_text_title_new],
                                        ['c_assoc_first_year', '=', $c_assoc_first_year_new],
                                    ])->first();
                                }

                                // 第二次嘗試：舊格式（做 -- 替換，用於向後兼容舊版 ID）
                                if (!$arr3) {
                                    $alt_old = str_replace("--", "-minus", $resource_id);
                                    $alt_old = $decodeReserved($alt_old);
                                    $assoc_1_old = explode("-", $alt_old);
                                    $assoc_1_old = $decodeMinusInSegments($assoc_1_old);

                                    $totalPartsOld = count($assoc_1_old);

                                    // 嘗試新 9-field 格式（舊編碼）
                                    if ($totalPartsOld >= 9) {
                                        $c_assoc_first_year_try = $assoc_1_old[$totalPartsOld - 1];
                                        if ($totalPartsOld > 9) {
                                            $c_text_title_try = implode('-', array_slice($assoc_1_old, 7, $totalPartsOld - 8));
                                        } else {
                                            $c_text_title_try = $assoc_1_old[7] ?? '';
                                        }

                                        $arr3 = DB::table('ASSOC_DATA')->where([
                                            ['c_personid', '=', $assoc_1_old[0]],
                                            ['c_assoc_code', '=', $assoc_1_old[1]],
                                            ['c_assoc_id', '=', $assoc_1_old[2]],
                                            ['c_kin_code', '=', $assoc_1_old[3]],
                                            ['c_kin_id', '=', $assoc_1_old[4]],
                                            ['c_assoc_kin_code', '=', $assoc_1_old[5]],
                                            ['c_assoc_kin_id', '=', $assoc_1_old[6]],
                                            ['c_text_title', '=', $c_text_title_try],
                                            ['c_assoc_first_year', '=', $c_assoc_first_year_try],
                                        ])->first();
                                    }

                                    // 嘗試舊 8-field 格式
                                    if (!$arr3 && $totalPartsOld >= 8) {
                                        $c_text_title_old = implode('-', array_slice($assoc_1_old, 7));
                                        $c_assoc_first_year_old = '-9999';

                                        $arr3 = DB::table('ASSOC_DATA')->where([
                                            ['c_personid', '=', $assoc_1_old[0]],
                                            ['c_assoc_code', '=', $assoc_1_old[1]],
                                            ['c_assoc_id', '=', $assoc_1_old[2]],
                                            ['c_kin_code', '=', $assoc_1_old[3]],
                                            ['c_kin_id', '=', $assoc_1_old[4]],
                                            ['c_assoc_kin_code', '=', $assoc_1_old[5]],
                                            ['c_assoc_kin_id', '=', $assoc_1_old[6]],
                                            ['c_text_title', '=', $c_text_title_old],
                                            ['c_assoc_first_year', '=', $c_assoc_first_year_old],
                                        ])->first();
                                    }
                                }
                            }
                            $arr3 = json_encode($arr3);
                            $arr3 = json_decode($arr3, true);

                            break;
                            //20251208新增財產差異比對紀錄
                        case "POSSESSION_DATA":
                            $arr3 = DB::table('POSSESSION_DATA')->where('c_possession_record_id', $resource_id)->first();
                            $arr3 = json_encode($arr3);
                            $arr3 = json_decode($arr3, true);

                            break;
                            //20251208新增社交機構差異比對紀錄
                        case "BIOG_INST_DATA":
                            // 檢測分隔符類型：支持兩種格式 '_._' (CodesController) 或 '-' (BasicInformationProposalController)
                            if (strpos($resource_id, '_._') !== false) {
                                // 使用 _._格式
                                $inst_1 = explode('_._', $resource_id);
                            } else {
                                // 使用 - 格式
                                $alt = str_replace("--", "-minus", $resource_id);
                                //聯合主鍵保留字弱點防禦函式，解析保留字。
                                $alt = $this->unionPKDef_decode($alt);
                                $inst_1 = explode("-", $alt);
                                foreach ($inst_1 as $key => $value) {
                                    // 注意：必須先處理 (minus) 再處理 minus
                                    $value = str_replace("(minus)", "-", $value);
                                    $inst_1[$key] = str_replace("minus", "-", $value);
                                }
                                if (($inst_1[1] ?? null) === '') {
                                    $inst_1[1] = null;
                                }
                                if (($inst_1[2] ?? null) === '') {
                                    $inst_1[2] = null;
                                }
                            }
                            if (!$this->hasEnoughIdSegments($inst_1, 4, $resource, $resource_id, $dataRows[$x]['id'] ?? null)) {
                                $arr3 = null;

                                break;
                            }
                            $arr3 = DB::table('BIOG_INST_DATA')->where([
                                ['c_personid', '=', $inst_1[0]],
                                ['c_inst_code', '=', $inst_1[1]],
                                ['c_inst_name_code', '=', $inst_1[2]],
                                ['c_bi_role_code', '=', $inst_1[3]],
                            ])->first();
                            $arr3 = json_encode($arr3);
                            $arr3 = json_decode($arr3, true);

                            break;
                            //20251208新增出處差異比對紀錄
                        case "BIOG_SOURCE_DATA":
                            // 檢測分隔符類型：支持兩種格式 '_._' (CodesController) 或 '-' (BasicInformationProposalController)
                            if (strpos($resource_id, '_._') !== false) {
                                // 使用 _._格式
                                $source_1 = explode('_._', $resource_id);
                            } else {
                                // 使用 - 格式
                                $alt = str_replace("--", "-minus", $resource_id);
                                //聯合主鍵保留字弱點防禦函式，解析保留字。
                                $alt = $this->unionPKDef_decode($alt);
                                $source_1 = explode("-", $alt);
                                foreach ($source_1 as $key => $value) {
                                    // 注意：必須先處理 (minus) 再處理 minus
                                    $value = str_replace("(minus)", "-", $value);
                                    $source_1[$key] = str_replace("minus", "-", $value);
                                }
                                //防止c_pages欄位內含負號所做的字串重組
                                $new_c_pages = '';
                                if (!empty($source_1[3])) {
                                    for ($i = 2; $i < count($source_1); $i++) {
                                        if (empty($new_c_pages)) {
                                            $new_c_pages .= $source_1[$i];
                                        } else {
                                            $new_c_pages .= "-".$source_1[$i];
                                        }
                                    }
                                    $source_1[2] = $new_c_pages;
                                }

                            }

                            // 檢查陣列長度是否足夠（BIOG_SOURCE_DATA 需要 3 個欄位）
                            if (!$this->hasEnoughIdSegments($source_1, 3, $resource, $resource_id, $dataRows[$x]['id'] ?? null)) {
                                $arr3 = null;

                                break;
                            }

                            $arr3 = DB::table('BIOG_SOURCE_DATA')->where([
                                ['c_personid', '=', $source_1[0]],
                                ['c_textid', '=', $source_1[1]],
                                ['c_pages', '=', $source_1[2]],
                            ])->first();
                            $arr3 = json_encode($arr3);
                            $arr3 = json_decode($arr3, true);

                            break;
                        default:
                            $arr3 = [];

                            break;
                    }
                } // end if (!$usedNewFormat)
            } else {
                $arr3 = [];
            }

            $arr1Decoded = $arr1 ? json_decode($arr1, true) : null;
            $arr2Decoded = $arr2 ? json_decode($arr2, true) : null;
            $arr1Decoded = is_array($arr1Decoded) ? $arr1Decoded : [];
            $arr2Decoded = is_array($arr2Decoded) ? $arr2Decoded : [];

            if ($resource === 'POSTED_TO_ADDR_DATA') {
                // buildPostedToAddrDiff() 的參數宣告為 array，`?? []` 只擋 missing／null，
                // 擋不到「存在但不是陣列」（例如 payload 為 {"rows":""}）——那會是 TypeError → 500。
                $rowsOrEmpty = static fn ($value) => is_array($value) ? $value : [];
                $diffPayload = $this->operationRepository->buildPostedToAddrDiff(
                    $rowsOrEmpty($arr1Decoded['rows'] ?? null),
                    $rowsOrEmpty($arr2Decoded['rows'] ?? null),
                    $rowsOrEmpty(is_array($arr3) ? ($arr3['rows'] ?? null) : null)
                );
                $lists[$x]->setAttribute('resource_diff', $diffPayload);
            } elseif (!empty($arr2)) {
                $ans = $this->operationRepository->getArrDiff($arr1Decoded, $arr2Decoded, $arr3);
                $lists[$x]->setAttribute('resource_diff', $ans);
            } else {
                $lists[$x]->setAttribute('resource_diff', null);
            }
        }
        $this->attachAffectedPeople($lists);

        return [
            'lists' => $lists,
            'proposalsOnly' => $proposalsOnly,
            'statusFilters' => $statusFilters,
            'historyContext' => $historyContext,
        ];
    }

    // index() 是 legacy Blade 版，已隨 Blade 下架環節 4a-3 連同視圖一併刪除。
    // 共用的取資料 helper 全部保留給 appIndex() 使用。

    public function appIndex(Request $request) {
        $data = $this->buildOperationsListing($request);
        $lists = $data['lists'];
        $proposalsOnly = $data['proposalsOnly'];
        $statusFilters = $data['statusFilters'];
        $historyContext = $data['historyContext'];

        $codeTableKeys = array_keys(config('codes.tables', []));
        $codeTables = array_map('strtoupper', $codeTableKeys);

        $rows = collect($lists->items())
            ->map(fn ($item) => $this->serializeOperationRow($item, $codeTables))
            ->all();

        $appHistoryContext = null;
        if ($historyContext !== null) {
            $appHistoryContext = [
                'person_id' => $historyContext['person_id'],
                'page' => $historyContext['page'],
                'label' => $historyContext['label'],
            ];
        }

        return \Inertia\Inertia::render('Admin/Operations/Index', [
            'lists' => $rows,
            'pagination' => [
                'current_page' => $lists->currentPage(),
                'last_page' => $lists->lastPage(),
                'per_page' => $lists->perPage(),
                'total' => $lists->total(),
                'from' => $lists->firstItem(),
                'to' => $lists->lastItem(),
            ],
            'proposals_only' => $proposalsOnly,
            'status_filters' => $statusFilters,
            'history_context' => $appHistoryContext,
            'filters' => [
                'editor' => trim((string) $request->input('editor', '')),
                'op_type' => array_values(array_map('intval', (array) $request->input('op_type', []))),
            ],
            'urls' => [
                'index' => route('app.operations.index', [], false),
            ],
            'page_translations' => [
                'operations' => __('operations'),
                'codes' => __('codes'),
                'common' => __('common'),
            ],
        ]);
    }

    /**
     * 將單筆操作序列化為 React 列表所需的扁平結構，
     * 完整對齊 operations/index.blade.php 每列的 @php 計算（含受影響人物、差異、提案動作閘門）。
     */
    protected function serializeOperationRow($item, array $codeTables): array {
        $rawResourceId = (string) $item->resource_id;
        $resourceName = (string) $item->resource;

        $formatResourceDescription = function ($resName, $resourceId) {
            if (!is_string($resourceId) || trim($resourceId) === '') {
                return '';
            }
            $parsed = CompositePrimaryKey::parseStoredResourceId($resourceId, (string) $resName);
            if (is_array($parsed) && !empty($parsed)) {
                $parts = [];
                foreach ($parsed as $column => $value) {
                    $parts[] = $column . '：' . (($value === 'NULL' || $value === null) ? '(null)' : (string) $value);
                }

                return implode("\n", $parts);
            }

            return unionPKDef_decode_for_convert(unionPKDef($resourceId));
        };

        $resourceDescription = $formatResourceDescription($resourceName, $rawResourceId);

        // resource_data 與 Blade 同樣經過 unionPKDef → unionPKDef_decode_for_convert，再 json_decode。
        $resourceDataRaw = unionPKDef_decode_for_convert(unionPKDef($item->resource_data));
        $resourceDataParsed = json_decode($resourceDataRaw, true);
        if (!is_array($resourceDataParsed)) {
            $resourceDataParsed = is_string($resourceDataRaw) ? trim($resourceDataRaw) : $resourceDataRaw;
        }

        // 受影響人物（含 Blade 的 biogmain 回退）。
        $biogmain = $item->biogmain;
        $affectedPeople = is_array($item->affected_people ?? null) ? $item->affected_people : [];
        if (empty($affectedPeople)) {
            if (!empty($biogmain) && (int) ($item->c_personid ?? 0) !== 0) {
                $affectedPeople[] = [
                    'id' => (int) $item->c_personid,
                    'name_chn' => $biogmain->c_name_chn ?? '',
                    'name' => $biogmain->c_name ?? '',
                    'is_primary' => true,
                ];
            } else {
                $affectedPeople[] = ['id' => null, 'name_chn' => '', 'name' => '', 'is_primary' => false];
            }
        }
        $personRowspan = count($affectedPeople);

        $opType = (int) $item->op_type;
        $isCodeResource = in_array(strtoupper($resourceName), $codeTables, true);
        // 實體級提案（§4.5）：resource 是聚合名而非表名，payload 存聚合意圖；三條連結
        // （資源／修改提案／撤回）都不能走表名路徑，各自另有分支。
        $isEntityProposal = is_array($resourceDataParsed) && (bool) ($resourceDataParsed['__entity_aggregate'] ?? false);
        $showPerPersonResourceButtons = in_array(strtoupper($resourceName), ['KIN_DATA', 'ASSOC_DATA'], true) && $personRowspan > 1;

        // 主資源連結（非 per-person 模式）。
        // 不可直接用 $rawResourceId：提案的 resource_id 是「提案完成後」的主鍵，先於現實寫入，
        // 拿去開 edit-v2 會 404。見 resolveLinkResourceId()。
        $id = $item->c_personid;
        $linkResourceId = $this->resolveLinkResourceId($item, is_array($resourceDataParsed) ? $resourceDataParsed : null);
        $resourceSpecificLink = null;
        if ((int) $id !== 0 && $opType !== 4 && $linkResourceId !== null) {
            $resourceSpecificLink = CompositePrimaryKey::buildResourceEditUrl($resourceName, $linkResourceId, $id);
        }
        $hasPersonLink = (int) $id !== 0 && !empty($biogmain);
        $resourceLink = null;
        if ($hasPersonLink && $resourceSpecificLink) {
            $resourceLink = $resourceSpecificLink;
        } elseif ($isEntityProposal) {
            $resourceLink = $this->entityProposalResourceLink($opType, $resourceDataParsed);
        } elseif ($isCodeResource && $opType !== 4 && $linkResourceId !== null) {
            // 同樣用 $linkResourceId：ALTNAME_DATA 這類「既是人物子資源、也在 codes.tables 裡」的表，
            // 提案在上面的分支被擋掉後會落到這裡，若沿用 $rawResourceId 等於換一條路徑撞同一個 404。
            $resourceLink = $this->codeResourceLink(
                $resourceName,
                $linkResourceId,
                is_array($resourceDataParsed) ? $resourceDataParsed : null,
                $item
            );
        }

        // 每位受影響人物附上編輯連結與資源描述。
        $people = [];
        foreach ($affectedPeople as $p) {
            $name = trim((string) ($p['name_chn'] ?? '') . ' ' . (string) ($p['name'] ?? ''));
            $people[] = [
                'id' => $p['id'] ?? null,
                'name_chn' => $p['name_chn'] ?? '',
                'name' => $p['name'] ?? '',
                'display_name' => $name !== '' ? $name : (string) ($p['id'] ?? ''),
                'is_primary' => (bool) ($p['is_primary'] ?? false),
                'person_edit_url' => !empty($p['id']) ? person_page_url($p['id'], 'edit') : null,
                'resource_id' => $p['resource_id'] ?? null,
                'resource_link' => $p['resource_link'] ?? null,
                'resource_description' => !empty($p['resource_id'])
                    ? $formatResourceDescription($resourceName, (string) $p['resource_id'])
                    : '',
            ];
        }

        // 審計紀錄與差異。
        $auditLogs = is_array($item->audit_logs ?? null) ? $item->audit_logs : [];
        $auditTableNames = [];
        foreach ($auditLogs as $audit) {
            $tn = trim((string) ($audit['table_name'] ?? ''));
            if ($tn !== '') {
                $auditTableNames[] = $tn;
            }
        }
        $auditTableNames = array_values(array_unique($auditTableNames));
        $resourceDisplay = !empty($auditTableNames) ? implode(' / ', $auditTableNames) : $resourceName;

        $diffSource = $item->resource_diff ?? $item->resource_original;
        $hasAuditLogs = !empty($auditLogs);
        $hasDiffContent = false;
        if (is_array($diffSource)) {
            if (($diffSource['type'] ?? null) === 'POSTED_TO_ADDR_DATA') {
                $hasDiffContent = !empty($diffSource['addresses'] ?? []);
            } else {
                $hasDiffContent = !empty($diffSource['rows'] ?? []);
            }
        } elseif (is_string($diffSource) && trim($diffSource) !== '') {
            $hasDiffContent = true;
        }
        $canCompare = ($hasAuditLogs || $hasDiffContent) && $opType !== 4;

        // 提案中繼資料與備註。
        $isProposal = in_array($opType, [Operation::TYPE_PROPOSAL_CREATE, Operation::TYPE_PROPOSAL_UPDATE], true);
        $proposalMeta = is_array($resourceDataParsed) ? ($resourceDataParsed['__proposal_meta'] ?? []) : [];
        $reviewStatus = is_array($resourceDataParsed) ? ($resourceDataParsed['__review_status'] ?? null) : null;
        $reviewComment = is_array($resourceDataParsed) ? ($resourceDataParsed['__review_comment'] ?? null) : null;
        $reviewedBy = is_array($resourceDataParsed) ? ($resourceDataParsed['__reviewed_by'] ?? null) : null;
        $reviewedAt = is_array($resourceDataParsed) ? ($resourceDataParsed['__reviewed_at'] ?? null) : null;
        $primaryNoteLabel = $isProposal ? __('operations.proposal_desc') : __('operations.modification_desc');

        $operationNotes = [];
        $directNote = is_array($resourceDataParsed) ? trim((string) ($resourceDataParsed['__note'] ?? '')) : '';
        if ($directNote !== '') {
            $operationNotes[] = ['label' => $primaryNoteLabel, 'content' => $directNote];
        }
        $proposalComment = is_array($proposalMeta) ? trim((string) ($proposalMeta['comment'] ?? '')) : '';
        if ($proposalComment !== '') {
            $operationNotes[] = ['label' => __('operations.proposal_desc'), 'content' => $proposalComment];
        }
        $reviewCommentText = trim((string) ($reviewComment ?? ''));
        if ($reviewCommentText !== '') {
            $operationNotes[] = ['label' => __('operations.review_notes'), 'content' => $reviewCommentText];
        }
        $cancelReasonText = is_array($proposalMeta) ? trim((string) ($proposalMeta['cancel_reason'] ?? '')) : '';
        if ($cancelReasonText !== '') {
            $operationNotes[] = ['label' => __('operations.withdrawal_reason'), 'content' => $cancelReasonText];
        }
        $hasOperationNotes = !empty($operationNotes);
        $noteTooltip = implode(' ｜ ', array_map(function ($note) {
            return ($note['label'] ?? __('operations.remarks')) . '：' . ($note['content'] ?? '');
        }, $operationNotes));
        $noteTooltipShort = mb_strimwidth($noteTooltip, 0, 120, '…', 'UTF-8');

        // 提案時間欄位。
        [$submittedDisplay, $submittedUtc] = $this->formatProposalTime($proposalMeta['submitted_at'] ?? null);
        [$reviewedDisplay, $reviewedUtc] = $this->formatProposalTime($reviewedAt);
        [$cancelledDisplay, $cancelledUtc] = $this->formatProposalTime($proposalMeta['cancelled_at'] ?? null);

        $submittedById = $proposalMeta['submitted_by_id'] ?? null;
        $isProposalOwner = Auth::check() && $submittedById !== null && (int) Auth::id() === (int) $submittedById;
        $canEditProposal = $isProposalOwner && in_array($reviewStatus, ['pending', 'rejected'], true);
        $canReviewProposal = $isProposal && Auth::check() && Auth::user()->canReviewProposals() && $reviewStatus === 'pending';
        $canRestore = Auth::check() && Auth::user()->isAdmin() && in_array($opType, [3, 4], true)
            && $resourceName !== 'POSTED_TO_ADDR_DATA' && $canCompare;

        // 內容快照（過濾 __ 開頭欄位）。
        $resourceDataDisplay = $resourceDataParsed;
        if (is_array($resourceDataDisplay)) {
            $resourceDataDisplay = array_filter($resourceDataDisplay, function ($value, $key) {
                return strpos($key, '__') !== 0;
            }, ARRAY_FILTER_USE_BOTH);
        }

        [$updatedDisplay, $updatedUtc] = $this->formatProposalTime($item->updated_at, true);

        $opTypeLabels = [
            1 => '1-' . __('operations.op_create'),
            2 => '2-' . __('operations.op_overwrite'),
            3 => '3-' . __('operations.op_update'),
            4 => '4-' . __('operations.op_delete'),
            Operation::TYPE_PROPOSAL_CREATE => '8-' . __('operations.op_proposal_create'),
            Operation::TYPE_PROPOSAL_UPDATE => '9-' . __('operations.op_proposal_update'),
        ];

        return [
            'id' => $item->id,
            'people' => $people,
            'resource' => $resourceName,
            'resource_display' => $resourceDisplay,
            'resource_link' => $resourceLink,
            'resource_description' => $resourceDescription,
            'show_per_person_resource_buttons' => $showPerPersonResourceButtons,
            'op_type' => $opType,
            'op_type_label' => $opTypeLabels[$opType] ?? (string) $opType,
            'user_name' => Auth::check() ? ($item->user->name ?? ('User ' . $item->user_id)) : ('User ' . $item->user_id),
            'updated_display' => $updatedDisplay,
            'updated_utc' => $updatedUtc,
            'is_proposal' => $isProposal,
            'review_status' => $reviewStatus,
            'review_comment' => $reviewComment,
            'reviewed_by' => $reviewedBy,
            'reviewed_display' => $reviewedDisplay,
            'reviewed_utc' => $reviewedUtc,
            'proposal_comment' => $proposalMeta['comment'] ?? null,
            'submitted_by' => $proposalMeta['submitted_by'] ?? null,
            'submitted_display' => $submittedDisplay,
            'submitted_utc' => $submittedUtc,
            'cancelled_by' => $proposalMeta['cancelled_by'] ?? null,
            'cancelled_display' => $cancelledDisplay,
            'cancelled_utc' => $cancelledUtc,
            'cancel_reason' => $proposalMeta['cancel_reason'] ?? null,
            'primary_note_label' => $primaryNoteLabel,
            'operation_notes' => array_values($operationNotes),
            'has_operation_notes' => $hasOperationNotes,
            'note_tooltip_short' => $noteTooltipShort,
            'resource_data_display' => is_array($resourceDataDisplay) ? $resourceDataDisplay : (string) $resourceDataDisplay,
            'audit_logs' => array_map(function ($audit) {
                return [
                    'table_name' => $audit['table_name'] ?? null,
                    'operation' => $audit['operation'] ?? null,
                    'row_pk_text' => $audit['row_pk_text'] ?? null,
                    'diff' => $audit['diff'] ?? null,
                ];
            }, $auditLogs),
            'has_audit_logs' => $hasAuditLogs,
            'diff_source' => $diffSource,
            'has_diff_content' => $hasDiffContent,
            'can_compare' => $canCompare,
            'can_restore' => $canRestore,
            'can_edit_proposal' => $canEditProposal,
            'can_review_proposal' => $canReviewProposal,
            'urls' => [
                'restore' => route('operations.restore', $item->id, false),
                'approve' => route('operations.proposals.approve', $item->id, false),
                'reject' => route('operations.proposals.reject', $item->id, false),
                'edit_proposal' => $isEntityProposal
                    ? $this->entityProposalEditUrl($item, $resourceDataParsed)
                    : $this->buildProposalEditUrl($item, $resourceName, $resourceDataParsed),
                // ⚠️ 這個三元式的 **else 分支是 codes 表提案**（$isEntityProposal 只在
                // resource_data.__entity_aggregate === true 時為真）。原本它指 legacy
                // `codes.proposals.cancel`——manifest 曾寫「legacy 這條實際無人呼叫」，那句話
                // **只對 entity 提案成立**，漏看了這一半。環節 4b-1 封掉那條 DELETE 之後，
                // codes 表提案的提案人在 /app/operations 按「撤回」會拿到 410。
                // `CodesController@proposalCancel` 是新舊共用 method、結尾無條件 redirect 到
                // app.operations.index，所以改指 React 版是乾淨的 drop-in。
                'cancel_proposal' => $isEntityProposal
                    ? route('operations.proposals.cancel', $item->id, false)
                    : route('app.codes.proposals.cancel', ['table_name' => $resourceName, 'operation' => $item->id], false),
            ],
        ];
    }

    /** 人物資源表 → edit-v2 路由名（「修改提案」改連各資源自己的編輯器，見 MutationController::resubmit）。 */
    private const PERSON_PROPOSAL_EDITV2_ROUTES = [
        'ALTNAME_DATA' => 'app.basicinformation.altnames.editv2',
        'BIOG_ADDR_DATA' => 'app.basicinformation.addresses.editv2',
        'ENTRY_DATA' => 'app.basicinformation.entries.editv2',
        'STATUS_DATA' => 'app.basicinformation.statuses.editv2',
        'BIOG_TEXT_DATA' => 'app.basicinformation.texts.editv2',
        'BIOG_SOURCE_DATA' => 'app.basicinformation.sources.editv2',
        'BIOG_INST_DATA' => 'app.basicinformation.socialinst.editv2',
        'POSTED_TO_OFFICE_DATA' => 'app.basicinformation.offices.editv2',
        'POSSESSION_DATA' => 'app.basicinformation.possession.editv2',
        'EVENTS_DATA' => 'app.basicinformation.events.editv2',
        'KIN_DATA' => 'app.basicinformation.kinship.editv2',
        'ASSOC_DATA' => 'app.basicinformation.assoc.editv2',
    ];

    /**
     * 「修改提案」連結：人物子資源提案（op_type 8/9）導向各資源自己的 edit-v2 編輯器
     * （?proposal={id} 預填、經 /api/v2 resubmit 重發——與發提案同一介面同一管線）；
     * update 提案（9）附原列 PK 查詢參數使編輯器進入 edit 模式。codes 表、BIOG_MAIN 與
     * delete 提案維持 codes 通用編輯頁。
     */
    protected function buildProposalEditUrl($item, string $resourceName, $resourceDataParsed): string {
        $table = (string) ($item->resource ?? '');
        $opType = (int) ($item->op_type ?? 0);
        $routeName = self::PERSON_PROPOSAL_EDITV2_ROUTES[$table] ?? null;

        if ($routeName !== null && in_array($opType, [Operation::TYPE_PROPOSAL_CREATE, Operation::TYPE_PROPOSAL_UPDATE], true)) {
            $payload = is_array($resourceDataParsed) ? $resourceDataParsed : [];
            $original = json_decode((string) ($item->resource_original ?? ''), true);
            $original = is_array($original) ? $original : [];
            $personId = (int) ($payload['c_personid'] ?? $original['c_personid'] ?? ($item->c_personid ?: 0));

            $params = ['id' => $personId, 'proposal' => $item->id];
            if ($opType === Operation::TYPE_PROPOSAL_UPDATE) {
                // 以原列 PK 進入編輯器 edit 模式；overlay（提案內容）由 edit-v2 控制器另傳。
                $keyColumns = is_array($payload['__key_columns'] ?? null) ? $payload['__key_columns'] : [];
                foreach ($keyColumns as $column) {
                    if ($column !== 'c_personid' && array_key_exists($column, $original)) {
                        $params[$column] = $original[$column];
                    }
                }
            }

            return route($routeName, $params, false);
        }

        // 指 React 版（`Codes/ProposalEdit`）。這一行**沒有 `Route::has()` 保護**，所以它指向的
        // 路由一旦消失就會拋 RouteNotFoundException、讓 `/app/operations` 整頁 500。
        // 原本指 legacy `codes.proposals.edit`，等於把整個 React operations 頁繫在一條 legacy
        // 路由上（manifest 的 A 類「動了就壞」就是這條）。改指 `app.codes.proposals.edit` 之後，
        // 三條 `codes/{t}/proposals/{op}` 才能在環節 4b 安全下架。
        return route('app.codes.proposals.edit', ['table_name' => $resourceName, 'operation' => $item->id], false);
    }

    /**
     * 實體級提案的「修改提案」連結：新增提案指實體的新增頁、修改提案指該實體的編輯頁，
     * 都帶 ?proposal={id} 讓表單預填提案內容、送出改打 resubmit（同人物子資源的 edit-v2 流程）。
     * 刪除提案沒有可修改的內容、或註冊表解不出路由，一律 null（前端不出按鈕），
     * 不退回 codes 通用編輯頁——那條路徑以表名為路徑段，對聚合名必 404。
     *
     * @param array<string, mixed> $payload 已解碼的 resource_data（含 __entity_aggregate）
     */
    protected function entityProposalEditUrl($item, array $payload): ?string {
        $entity = EntityAggregateRegistry::entityForResource((string) ($payload['__entity_resource'] ?? ''));
        $opType = (int) ($item->op_type ?? 0);
        if ($entity === null || !in_array($opType, [Operation::TYPE_PROPOSAL_CREATE, Operation::TYPE_PROPOSAL_UPDATE], true)) {
            return null;
        }
        // update 提案的編輯頁以實體為宿主，實體不在了就沒有頁面可預填（編輯頁會 404）。
        $pk = $opType === Operation::TYPE_PROPOSAL_UPDATE ? $this->entityProposalTargetPk($entity, $opType, $payload) : null;
        if ($opType === Operation::TYPE_PROPOSAL_UPDATE && $pk === null) {
            return null;
        }

        return EntityAggregateRegistry::formUrl($entity, $pk, ['proposal' => (int) $item->id]);
    }

    /**
     * 實體級提案的「資源」連結：指向提案所針對的實體編輯頁；此刻沒有實體可指就回 null。
     * 連結同封寫表的「查閱」：打不開表單頁的身分（訪客／能力不足）不出連結。
     *
     * @param array<string, mixed> $payload 已解碼的 resource_data（含 __entity_aggregate）
     */
    protected function entityProposalResourceLink(int $opType, array $payload): ?string {
        $entity = EntityAggregateRegistry::entityForResource((string) ($payload['__entity_resource'] ?? ''));
        if ($entity === null || !EntityAggregateRegistry::userCanReachForm($entity)) {
            return null;
        }

        $pk = $this->entityProposalTargetPk($entity, $opType, $payload);

        return $pk === null ? null : EntityAggregateRegistry::formUrl($entity, $pk);
    }

    /**
     * 實體級提案此刻指向的實體識別鍵；沒有可指的實體回 null。
     *
     * 與 resolveLinkResourceId() 同一套語義，只是識別鍵直接取自聚合意圖：
     *  - create：核准前實體不存在；核准後 updateProposalStatus() 把配發的識別鍵記回 payload。
     *  - update：識別鍵是實體身分、不隨提案改變，核准前後都指同一個實體。
     *  - delete：核准後實體已刪除。
     * 最後再以聚合根的讀取路徑確認實體**現在**還在：提案送出後實體可能已被別的操作刪掉，
     * 光憑意圖裡的識別鍵會發出一條必然 404 的連結。
     *
     * @param array<string, mixed> $entity  config/entity_aggregates.php 的實體項
     * @param array<string, mixed> $payload 已解碼的 resource_data
     */
    protected function entityProposalTargetPk(array $entity, int $opType, array $payload): ?int {
        $applied = (string) ($payload['__review_status'] ?? 'pending') === 'approved';
        $pk = match ($opType) {
            Operation::TYPE_PROPOSAL_CREATE => $applied ? ($payload[(string) ($entity['pk'] ?? '')] ?? null) : null,
            Operation::TYPE_PROPOSAL_DELETE => $applied ? null : ($payload['__entity_pk'] ?? null),
            default => $payload['__entity_pk'] ?? null,
        };
        if (!is_scalar($pk) || !ctype_digit((string) $pk)) {
            return null;
        }

        $service = is_string($entity['service'] ?? null) ? app($entity['service']) : null;
        if (!$service instanceof \App\Services\Import\EntityAggregateService || $service->load((int) $pk) === null) {
            return null;
        }

        return (int) $pk;
    }

    /**
     * 「資源」連結該指向哪一個 resource_id（null＝此刻沒有可指向的實體列，不出連結）。
     *
     * operations.resource_id 對提案存的是「提案完成後」的主鍵，是**先於現實**寫進去的：
     * - create 提案：核准前那一列根本不存在；
     * - update 提案：只要改到任一主鍵成員（ALTNAME_DATA.c_alt_name_chn、ASSOC_DATA.c_text_title、
     *   BIOG_SOURCE_DATA.c_pages 這類文本型，或 c_addr_type／c_kin_code 這類代碼型都算），
     *   resource_id 就是尚不存在的新鍵；
     * - delete 提案：核准後舊鍵那一列已被刪掉。
     * 直接拿它開 edit-v2，編輯器以主鍵查不到列就 abort(404)——這是所有複合主鍵子資源共通的問題，
     * 不限別名。
     *
     * 未核准的 update 提案改以 resource_original 的主鍵指向「現存那一列」，與核准路徑
     * （OperationsProposalController::applyViaMutationHandler() 一律以 original 定位）同一套語義。
     */
    protected function resolveLinkResourceId($item, ?array $payload = null): ?string {
        $rawResourceId = (string) ($item->resource_id ?? '');
        $opType = (int) ($item->op_type ?? 0);

        $proposalTypes = [
            Operation::TYPE_PROPOSAL_CREATE,
            Operation::TYPE_PROPOSAL_UPDATE,
            Operation::TYPE_PROPOSAL_DELETE,
        ];
        if (!in_array($opType, $proposalTypes, true)) {
            return $rawResourceId;
        }

        if ($payload === null) {
            $decoded = json_decode((string) ($item->resource_data ?? ''), true);
            $payload = is_array($decoded) ? $decoded : [];
        }
        $applied = (string) ($payload['__review_status'] ?? 'pending') === 'approved';

        // create：核准後 resource_id 已被 updateProposalStatus() 改指實際建立的列；核准前無實體。
        if ($opType === Operation::TYPE_PROPOSAL_CREATE) {
            return $applied ? $rawResourceId : null;
        }

        // delete：核准前 resource_id 即現存列；核准後該列已刪除。
        if ($opType === Operation::TYPE_PROPOSAL_DELETE) {
            return $applied ? null : $rawResourceId;
        }

        // update：核准後 resource_id（新鍵）即現況；核准前指向原列。
        if ($applied) {
            return $rawResourceId;
        }

        $keyColumns = is_array($payload['__key_columns'] ?? null) ? $payload['__key_columns'] : [];
        $original = json_decode((string) ($item->resource_original ?? ''), true);
        if (empty($keyColumns) || !is_array($original)) {
            return null;
        }

        $originalPk = [];
        foreach ($keyColumns as $column) {
            if (!is_string($column) || !array_key_exists($column, $original)) {
                // 原始快照缺主鍵欄 → 無從定位；寧可不出連結，也不要送使用者去撞 404。
                return null;
            }
            $originalPk[$column] = $original[$column];
        }

        return CompositePrimaryKey::buildStoredResourceId($originalPk);
    }

    /**
     * 代碼表資源的「查閱」連結。
     *
     * 已被實體聚合封寫的下層表（OFFICE_CODES、SOCIAL_INSTITUTION_*）**不能**再指向泛用
     * codes 編輯頁：那條路徑早在 #1174 就被 `CodesController::isReadOnlyTable()` 擋死，
     * 點進去只會吃到「該代碼表為只讀，禁止編輯。」再被彈回列表。封寫時只改了守衛、沒改
     * 這個連結出口，就是這個 bug 的全部成因。
     *
     * 三種結果：
     *  - 未封寫的表：維持原本 flag-aware 的 codes 編輯頁連結。
     *  - 已封寫且使用者打得開實體表單：改指實體聚合編輯頁。
     *  - 已封寫但打不開（訪客／權限不足），或識別鍵無從定位：不出連結。前端會顯示
     *    「無資源頁面」，比一條必然 403／必然撞牆的連結誠實。
     *
     * @param array<string, mixed>|null $payload 已解碼的 resource_data
     */
    protected function codeResourceLink(string $resource, string $linkResourceId, ?array $payload, $item): ?string {
        if (EntityAggregateRegistry::isClosedByEntity($resource)) {
            if (!EntityAggregateRegistry::canReachEditForm($resource)) {
                return null;
            }

            return EntityAggregateRegistry::editUrl(
                $resource,
                $linkResourceId,
                $this->entityPkFromOperationPayload($resource, $payload, $item)
            );
        }

        // flag-aware：codes flag=new 時開 React 版編輯頁，不要從 React 操作紀錄掉回舊 Blade 頁。
        $codeRouteId = CompositePrimaryKey::normalizeSingleKeyResourceIdForCodeRoute($resource, $linkResourceId);

        return code_table_edit_url($resource, $codeRouteId);
    }

    /**
     * 從該筆 operation 的快照取實體識別鍵（resource_id 解不出來時的補救）。
     *
     * 為什麼非有不可：codes UI 封寫前寫進 operations 的 resource_id 用的是
     * `CodesController::buildCompositeId()` 的位置式格式，欄序來自
     * `$tablePrimaryKeyOverrides`，與 `CompositePrimaryKey::SCHEMAS` 不同源——
     * SOCIAL_INSTITUTION_CODES 存成裸值 `3983`、SOCIAL_INSTITUTION_ADDR 存成 `3983-5348`，
     * 兩者都解不出 `c_inst_code`。而**壞掉的連結正是這批**（封寫後由實體頁寫入的那些
     * 反而解得出來），所以少了這一步等於沒修到票上說的情境。
     *
     * 一般情況先看 resource_data 再看 resource_original：update 的 `$data` 只有被改的欄、
     * 未必含主鍵，但 `$original` 是完整原始列。
     *
     * **未核准的更新提案例外，只看 resource_original**：`resolveLinkResourceId()` 對這種
     * operation 刻意回「原列」的主鍵（提案還沒套用，新鍵在現實中不存在）。若這裡照一般順序
     * 先讀 resource_data，就會拿到提案「想改成」的識別鍵——例如一筆把 c_inst_code 從 3983
     * 改成 5000 的待審提案，連結會指向 5000，而現存的列其實還是 3983。那與同一段程式碼
     * 上游的定位語義自相矛盾，且送出去的是一條 404。
     *
     * 兩邊都沒有就回 null——例如 SOCIAL_INSTITUTION_NAME_CODES 的快照只有
     * (c_inst_name_code, c_inst_name_hz, c_inst_name_py)，而名稱碼跨機構共用、本來就不唯一
     * 決定一個機構，猜一個送使用者過去比不出連結糟得多。
     *
     * @param array<string, mixed>|null $payload 已解碼的 resource_data
     */
    protected function entityPkFromOperationPayload(string $resource, ?array $payload, $item): ?string {
        $entity = EntityAggregateRegistry::entityForClosedTable($resource);
        $pkColumn = (string) ($entity['pk'] ?? '');
        if ($pkColumn === '') {
            return null;
        }

        $original = json_decode((string) ($item->resource_original ?? ''), true);
        $original = is_array($original) ? $original : null;

        $pendingProposalUpdate = (int) ($item->op_type ?? 0) === Operation::TYPE_PROPOSAL_UPDATE
            && (string) ($payload['__review_status'] ?? 'pending') !== 'approved';
        $sources = $pendingProposalUpdate ? [$original] : [$payload, $original];

        foreach ($sources as $source) {
            if (is_array($source) && isset($source[$pkColumn]) && is_scalar($source[$pkColumn])) {
                return (string) $source[$pkColumn];
            }
        }

        return null;
    }

    /**
     * 解析時間字串／Carbon → [顯示字串, ISO8601 UTC]，對齊 Blade 的時區處理。
     */
    protected function formatProposalTime($raw, bool $allowEmptyString = false): array {
        if ($raw instanceof Carbon) {
            return [(string) $raw, $raw->copy()->setTimezone('UTC')->toIso8601String()];
        }
        if (is_string($raw) && trim($raw) !== '') {
            $display = trim($raw);

            try {
                $utc = Carbon::parse($raw, config('app.timezone', 'Asia/Shanghai'))->setTimezone('UTC')->toIso8601String();
            } catch (\Exception $e) {
                $utc = $display;
            }

            return [$display, $utc];
        }

        return ['', ''];
    }

    public function restore(Request $request, Operation $operation) {
        if (!Auth::check()) {
            flash(__('operations.restore_login_required'), 'error');

            return redirect()->back();
        }
        if (!Auth::user()->canRestoreOperations()) {
            flash(__('operations.restore_permission_denied'), 'error');

            return redirect()->back();
        }

        // SOCIAL_INSTITUTION_ALTNAME_DATA：資料庫沒有主鍵、名稱欄是 general_ci（增補平面漢字彼此
        // 相等），泛用還原的 where 可能一次改到或刪到他列；重建被刪列也會繞過聚合的去重、在
        // 機構已刪後留下孤兒。這張表只經社會機構聚合（alt_names）寫入，要恢復請在那裡重送。
        if (in_array($operation->resource, ['POSTED_TO_ADDR_DATA', 'SOCIAL_INSTITUTION_ALTNAME_DATA'], true)) {
            flash(__('operations.restore_not_supported'), 'warning');

            return redirect()->back();
        }

        try {
            $result = DB::transaction(function () use ($operation) {
                return $this->performRestore($operation);
            });
            $this->recordRestoreOperation($operation, (array) $result);
            flash(__('operations.restore_success', ['time' => Carbon::now()]), 'success');
            // 還原若順手把座標歸零了，還原者必須看見。
            $this->flashCoordinateNoticesOnRestore();
        } catch (\Throwable $e) {
            Log::error('Operation restore failed', [
                'operation_id' => $operation->id,
                'error' => $e->getMessage(),
            ]);
            flash(__('operations.restore_failed', ['error' => $e->getMessage(), 'time' => Carbon::now()]), 'error');
        }

        return redirect()->route('app.operations.index');
    }

    protected function performRestore(Operation $operation) {
        $result = match ((int) $operation->op_type) {
            3 => $this->restoreUpdate($operation),
            4 => $this->restoreDelete($operation),
            default => throw new \RuntimeException(__('operations.restore_unsupported_type')),
        };

        // 還原了對照表本身 ⇒ 行程內的閉包／環快取已陳舊，清掉讓下次替換重新載入。
        if (strtolower((string) $operation->resource) === 'char_variant_map') {
            CharVariantMapService::reset();
        }

        return $result;
    }

    protected function restoreUpdate(Operation $operation) {
        $table = $operation->resource;
        $current = $this->decodeJson($operation->resource_data);

        // 優先使用 resource_original（操作時保存的原始快照），因為它是最準確的「修改前」狀態。
        // 當主鍵欄位（如 c_office_id）有變動時，用 resource_id 去搜尋前一筆操作的 resource_data
        // 可能找到的是「更早之前同 resource_id」的操作（主鍵值相同但不是本次的直接前身），
        // 導致復原到錯誤的狀態。
        // getPreviousSnapshot 僅在 resource_original 為空時作為回退方案。
        $target = $this->decodeJson($operation->resource_original);
        if (empty($target)) {
            $target = $this->getPreviousSnapshot($operation);
        }
        if (empty($target)) {
            throw new \RuntimeException(__('operations.restore_no_data'));
        }
        $conditions = $this->buildKeyConditions($operation, $current, $target);
        if (empty($conditions)) {
            throw new \RuntimeException(__('operations.restore_no_pk'));
        }
        $payload = $this->filterColumns($table, $target);
        if (empty($payload)) {
            throw new \RuntimeException(__('operations.restore_empty_data'));
        }

        if (in_array('updated_at', array_keys($payload))) {
            $payload['updated_at'] = Carbon::now();
        } elseif ($this->hasColumn($table, 'updated_at')) {
            $payload['updated_at'] = Carbon::now();
        }
        // 還原也是一次實際寫入：c_modified_* 蓋還原人＋還原時刻，不回填快照裡的舊值
        // （2026-08-05 語義定案：last modified＝最後一次寫入）。c_created_* 維持快照值。
        if ($this->hasColumn($table, 'c_modified_by')) {
            $payload['c_modified_by'] = \App\Support\AuditActor::currentName();
        }
        if ($this->hasColumn($table, 'c_modified_date')) {
            $payload['c_modified_date'] = Carbon::now();
        }
        $query = DB::table($table)->where($conditions);
        if (!$query->exists()) {
            throw new \RuntimeException(__('operations.restore_row_not_found'));
        }
        // 位置刻意排在「目標列存在」檢查之後、與下面兩道結構守衛並列：否則「列已經不在了」
        // 加上「快照裡的座標是壞值」會報出座標訊息，而還原者真正需要知道的是前者。
        // 經緯度歸零：還原歷史快照時同樣要做。
        //
        // 這**刻意不同於** AGENTS.md §1.3 對異體字替換的處理（restore 不做內容替換），
        // 而理由不是隨意選的：那條豁免存在是因為「歷史字形本身就是事實」——D6 之下既有列
        // 合法地帶著變體形，改寫還原內容會造出一列從未存在過的字形，那是**資訊的損失**。
        // `0,0` 不屬於這一類：它不承載任何資訊（`CoordinateValidator` 判它為 zero_axis、
        // 不可連結），而且會**主動製造錯誤答案**（v1 的鄰近地點自連接讓所有 0,0 列互為鄰居）。
        // 還原一個 0,0 快照不是還原一個歷史值，是重新武裝一個 bug。
        //
        // 而且 restore 本來就不是位元級忠實重放：下面幾行就會把 `c_modified_*` 與
        // `updated_at` 蓋成還原人與此刻（§1.2「還原也是一次實際寫入」）。§1.3 的豁免針對的是
        // **內容替換**，不是「restore 神聖不可改」——同一個方法裡的
        // `assertCharVariantMapWritable()` 與樹成環守衛就是結構驗證照跑的先例。
        //
        // 非數值的座標（`"0e0"`）在這裡選擇中止還原而不是靜默清成 NULL：快照裡有個不是數的
        // 座標是壞資料，不該由系統代為決定丟掉它。
        //
        // 要說清楚這與核准端的差別：核准被擋下時審核者可以「退回提案請人修正」，是個可行
        // 動作；而還原者**改不動已存的 `operations` 快照**，所以這條等於把那一筆還原永久
        // 封死，只能走資料庫備份。之所以仍選中止，是因為替代方案更糟（靜默把一個不明值
        // 變成 NULL，或讓 MariaDB 把它轉成 0）。實務風險很低：快照是 JSON 編碼的資料庫
        // 讀取結果，座標欄只會是 float 或 null。
        if (CoordinatePairNormalizer::handles($table)) {
            $invalidCoordinates = CoordinatePairNormalizer::invalidColumns($payload, $table);
            if ($invalidCoordinates !== []) {
                throw new \RuntimeException(__('coordinate.not_numeric', [
                    'columns' => implode('、', array_keys($invalidCoordinates)),
                ]));
            }
            $coordinateResult = CoordinatePairNormalizer::normalizeRow($payload, $table);
            $payload = $coordinateResult['data'];
            $this->coordinateClearedOnRestore = array_merge(
                $this->coordinateClearedOnRestore,
                $coordinateResult['cleared']
            );
        }

        // char_variant_map 是對照表本身：還原一筆被改／被刪的對照，可能重新引入環或
        // 多字元 key，繞過其餘 9 個寫入端的 guard（見 docs/CHAR_VARIANT_MAP_TEXT_COLUMN_ROLLOUT_PLAN.md S1）。
        // 注意這與「restore 不做內容替換」不衝突：那是不對還原內容做落地替換（保留歷史字形），
        // 這裡是對這張表的寫入做結構驗證。
        $this->assertCharVariantMapWritable($table, $payload, $conditions);

        // 自參照層級樹（OFFICE_TYPE_TREE）：還原的是一個舊快照，而樹在那之後已經動過
        // ——快照裡的上層節點可能已經變成這個節點的子孫，寫回去就成環。兩條邊各自都滿足
        // 自參照外鍵，資料庫不會擋，而成環的樹沒有任何消費者能安全走訪。
        // 理由與上一行對 char_variant_map 做結構驗證完全相同。
        $treeCycleError = SelfReferencingTreeGuard::findCycleForRowWrite(
            $table,
            $this->resourceKeyColumns($table),
            $payload,
            (array) $query->first(),
        );
        if ($treeCycleError !== null) {
            throw new \RuntimeException('無法還原：' . $treeCycleError);
        }

        $query->update($payload);

        return [
            'restored' => $payload,
            'previous' => $current,
        ];
    }

    protected function restoreDelete(Operation $operation) {
        $table = $operation->resource;
        $target = $this->decodeJson($operation->resource_data);
        if (empty($target)) {
            throw new \RuntimeException(__('operations.restore_no_delete_data'));
        }
        $payload = $this->filterColumns($table, $target);
        if ($this->hasColumn($table, 'created_at') && !isset($payload['created_at'])) {
            $payload['created_at'] = Carbon::now();
        }
        if ($this->hasColumn($table, 'updated_at')) {
            $payload['updated_at'] = Carbon::now();
        }
        // 同 restoreUpdate：重建被刪列也是一次寫入，c_modified_* 蓋還原人＋還原時刻；
        // c_created_*（建檔事實）維持快照值。
        if ($this->hasColumn($table, 'c_modified_by')) {
            $payload['c_modified_by'] = \App\Support\AuditActor::currentName();
        }
        if ($this->hasColumn($table, 'c_modified_date')) {
            $payload['c_modified_date'] = Carbon::now();
        }
        $conditions = $this->buildKeyConditions($operation, $target, $target);
        // 經緯度歸零：還原歷史快照時同樣要做。
        //
        // 這**刻意不同於** AGENTS.md §1.3 對異體字替換的處理（restore 不做內容替換），
        // 而理由不是隨意選的：那條豁免存在是因為「歷史字形本身就是事實」——D6 之下既有列
        // 合法地帶著變體形，改寫還原內容會造出一列從未存在過的字形，那是**資訊的損失**。
        // `0,0` 不屬於這一類：它不承載任何資訊（`CoordinateValidator` 判它為 zero_axis、
        // 不可連結），而且會**主動製造錯誤答案**（v1 的鄰近地點自連接讓所有 0,0 列互為鄰居）。
        // 還原一個 0,0 快照不是還原一個歷史值，是重新武裝一個 bug。
        //
        // 而且 restore 本來就不是位元級忠實重放：下面幾行就會把 `c_modified_*` 與
        // `updated_at` 蓋成還原人與此刻（§1.2「還原也是一次實際寫入」）。§1.3 的豁免針對的是
        // **內容替換**，不是「restore 神聖不可改」——同一個方法裡的
        // `assertCharVariantMapWritable()` 就是結構驗證照跑的先例。
        //（樹成環守衛只掛在 restoreUpdate，不在本方法：重建一列被刪的資料不會把別人
        // 搬到它之下。）
        //
        // 非數值的座標（`"0e0"`）在這裡選擇中止還原而不是靜默清成 NULL：快照裡有個不是數的
        // 座標是壞資料，不該由系統代為決定丟掉它。
        //
        // 要說清楚這與核准端的差別：核准被擋下時審核者可以「退回提案請人修正」，是個可行
        // 動作；而還原者**改不動已存的 `operations` 快照**，所以這條等於把那一筆還原永久
        // 封死，只能走資料庫備份。之所以仍選中止，是因為替代方案更糟（靜默把一個不明值
        // 變成 NULL，或讓 MariaDB 把它轉成 0）。實務風險很低：快照是 JSON 編碼的資料庫
        // 讀取結果，座標欄只會是 float 或 null。
        if (CoordinatePairNormalizer::handles($table)) {
            $invalidCoordinates = CoordinatePairNormalizer::invalidColumns($payload, $table);
            if ($invalidCoordinates !== []) {
                throw new \RuntimeException(__('coordinate.not_numeric', [
                    'columns' => implode('、', array_keys($invalidCoordinates)),
                ]));
            }
            // **整列模式**：`restoreDelete` 是把一整列重建回去（下面走 insert／
            // updateOrInsert），所以快照裡缺席的那一軸必然落庫成 NULL——「只有經度」的
            // 快照在這裡已經是半截座標。`restoreUpdate` 那一側刻意不同：它可能只寫回
            // 部分欄位，另一軸在資料庫裡可能本來就有值。
            //
            // 第一版兩邊都用逐欄模式，於是只帶一軸的刪除快照會還原出 `105.36, NULL`
            //（審查端到端證明過）。實務可達性低（正常快照來自 `SELECT *`，兩欄都在），
            // 但那是資料形狀的巧合、不是結構保證。
            // **半截對的快照，在目標列已存在時一律中止還原。**
            //
            // `restoreDelete` 走 `updateOrInsert()`——那同時是 update 也是 insert。兩位審查者
            // 各用執行證據指出相反的危害，而兩個都對：對一個只帶 `x_coord` 的快照、
            // 而目標列已存在且帶著真實的 `y_coord = 41.4`——
            //   整列模式：寫出 `NULL, NULL`，**毀掉那個真實的 41.4**；
            //   逐欄模式：寫出 `105.36, 41.4`，**憑空造出一對兩種狀態下都不存在過的座標**，
            //             而且是靜默的。
            // 捏造比「有通知的遺失」更糟，但兩者都不該發生。所以這裡不在 true／false 之間
            // 二選一，而是認定「一對之中只有一軸出現在快照裡」本身就是**壞快照**，比照
            // 上面那條「座標不是數值」一樣中止——不猜、不捏造、也不替使用者決定丟掉哪個值。
            //
            // 目標列**不存在**時（真正的 insert）沒有受害者：缺席的那一軸必然落庫成 NULL，
            // 清成一對 NULL 是誠實的「沒有座標」，所以照樣走整列模式。
            // 實務上這條中止走不到：刪除快照來自 `SELECT *`，兩欄一定都在。
            $targetRowExists = !empty($conditions) && DB::table($table)->where($conditions)->exists();
            if ($targetRowExists) {
                foreach (CoordinatePairNormalizer::pairsFor($table) as $pair) {
                    $present = array_filter(
                        $pair,
                        static fn (string $column): bool => array_key_exists($column, $payload)
                    );
                    if ($present !== [] && count($present) !== count($pair)) {
                        throw new \RuntimeException(__('coordinate.half_pair_snapshot', [
                            'columns' => implode('、', $pair),
                        ]));
                    }
                }
            }
            $coordinateResult = CoordinatePairNormalizer::normalizeRow($payload, $table, true);
            $payload = $coordinateResult['data'];
            $this->coordinateClearedOnRestore = array_merge(
                $this->coordinateClearedOnRestore,
                $coordinateResult['cleared']
            );
        }
        // char_variant_map 是對照表本身：還原一筆被改／被刪的對照，可能重新引入環或
        // 多字元 key，繞過其餘 9 個寫入端的 guard（見 docs/CHAR_VARIANT_MAP_TEXT_COLUMN_ROLLOUT_PLAN.md S1）。
        // 注意這與「restore 不做內容替換」不衝突：那是不對還原內容做落地替換（保留歷史字形），
        // 這裡是對這張表的寫入做結構驗證。
        $this->assertCharVariantMapWritable($table, $payload, $conditions);

        if (!empty($conditions)) {
            DB::table($table)->updateOrInsert($conditions, $payload);
        } else {
            DB::table($table)->insert($payload);
        }

        return [
            'restored' => $payload,
            'previous' => [],
        ];
    }

    protected function getPreviousSnapshot(Operation $operation) {
        // 排除提案操作（op_type 8/9），因為提案的 resource_data 存的是「修改後的值」，
        // 不是「修改前的快照」，用於復原會導致恢復到修改後的狀態（等於沒復原）。
        $previous = Operation::where('resource', $operation->resource)
            ->where('resource_id', $operation->resource_id)
            ->where('id', '<', $operation->id)
            ->whereNotIn('op_type', [Operation::TYPE_PROPOSAL_CREATE, Operation::TYPE_PROPOSAL_UPDATE])
            ->orderBy('id', 'desc')
            ->first();

        if ($previous) {
            $decoded = $this->decodeJson($previous->resource_data);
            if (!empty($decoded)) {
                return $decoded;
            }
        }

        // ALTNAME 跨格式回退 (#834)
        // 同一 ALTNAME 行的操作可能以不同格式儲存 resource_id（4-key vs 3-key），
        // 精確匹配會遺漏。透過解析 resource_id 再逐一比對來搜尋前次操作。
        if ($previous === null && $operation->resource === 'ALTNAME_DATA') {
            $previous = $this->findPreviousAltnameOperation($operation);
            if ($previous) {
                $decoded = $this->decodeJson($previous->resource_data);
                if (!empty($decoded)) {
                    return $decoded;
                }
            }
        }

        $original = $this->decodeJson($operation->resource_original);

        return $original ?? [];
    }

    /**
     * 跨格式搜尋前一筆 ALTNAME 操作 (#834)
     *
     * 先從當前操作的 resource_id 解析出 3-key 值，
     * 再比對歷史操作的 resource_id（解析後）是否指向同一行。
     */
    protected function findPreviousAltnameOperation(Operation $operation): ?Operation {
        $parsed = CompositePrimaryKey::parseStoredResourceId(
            $operation->resource_id ?? '',
            'ALTNAME_DATA'
        );
        if ($parsed === null) {
            return null;
        }

        // 以 c_personid 縮小範圍（operations 表直接欄位），
        // 避免全域掃描導致目標操作超出固定窗口而遺漏。
        $candidates = Operation::where('resource', 'ALTNAME_DATA')
            ->where('c_personid', $operation->c_personid)
            ->where('id', '<', $operation->id)
            ->orderBy('id', 'desc')
            ->get();

        foreach ($candidates as $candidate) {
            $candidateParsed = CompositePrimaryKey::parseStoredResourceId(
                $candidate->resource_id ?? '',
                'ALTNAME_DATA'
            );
            if ($candidateParsed !== null && $candidateParsed == $parsed) {
                return $candidate;
            }
        }

        return null;
    }

    protected function decodeJson($payload) {
        if (is_array($payload)) {
            return $payload;
        }
        if (empty($payload)) {
            return [];
        }
        if (is_string($payload)) {
            $decoded = json_decode($payload, true);
            if (json_last_error() === JSON_ERROR_NONE && is_array($decoded)) {
                return $decoded;
            }
        }

        return [];
    }

    /**
     * char_variant_map 的還原路徑結構把關（單一 codepoint、不成環）。
     *
     * 這張表在 resourceKeyColumns() 有明文登記，所以 restore 對它是刻意支援的；
     * 但它同時是所有落地替換的資料來源，還原一筆壞對照會讓全站的替換降級。
     *
     * restore 是 10 個寫入入口中**唯一不在 S2／S5／S6 編輯範圍內**的那條，所以在 S1 就掛。
     * 其餘 9 個（Codes UI 5、token API 2、提案核准 2）的 guard **尚未掛上**，
     * 分別由計畫的 S2／S5／S6 補（見 docs/CHAR_VARIANT_MAP_TEXT_COLUMN_ROLLOUT_PLAN.md）。
     *
     * @param array<string,mixed> $payload
     * @param array<string,mixed> $conditions
     */
    protected function assertCharVariantMapWritable($table, array $payload, array $conditions): void {
        if (strtolower((string) $table) !== 'char_variant_map') {
            return;
        }

        // $excludeId 必須取得，否則會把「更新既有列」誤判成新增而誤報環
        // （表有 乙→甲、甲→丙 時，把那列改成 丙→乙 是合法的，但把被取代的舊邊算進去
        // 就會看到假的環 乙→甲→丙→乙）。
        //
        // 這張表的 key 只有單一欄 id（resourceKeyColumns()），所以 $conditions 只可能是
        // [] 或 ['id' => N]：restoreUpdate 走到這裡時 $conditions 一定非空（它在上面已
        // 對 empty($conditions) 拋 restore_no_pk），restoreDelete 則可能是 [] 而
        // $excludeId = null 正是該路徑的正確語義（被還原的列已被刪、不在任何邊上）。
        //
        // 附註：若 operation.resource 存成大寫 CHAR_VARIANT_MAP，resourceKeyColumns() 的
        // 字面查表會回 []，restoreUpdate 會**先**以 restore_no_pk 失敗、走不到這裡。
        $excludeId = isset($conditions['id']) ? (int) $conditions['id'] : null;

        CharVariantMapService::assertWritable($payload, $excludeId);
    }

    /**
     * 本次還原過程中被歸零的座標欄（欄名 → 原因）。
     *
     * 控制器每個 request 一個實例，所以不需要 reset。
     *
     * @var array<string,string>
     */
    protected array $coordinateClearedOnRestore = [];

    /**
     * 把還原過程中的座標歸零通知 flash 給還原者。
     *
     * 必須說：還原一個帶 `x=113.5, y=0` 的半髒快照時，那個真實的 113.5 會被一併清掉，
     * 而還原者的意圖是「把資料變回快照的樣子」——系統沒有照字面做，就要講。
     */
    protected function flashCoordinateNoticesOnRestore(): void {
        foreach (CoordinatePairNormalizer::buildNotices($this->coordinateClearedOnRestore) as $notice) {
            flash($notice, 'warning');
        }
    }

    protected function filterColumns($table, array $data) {
        $columns = $this->getColumnListing($table);
        if (empty($columns)) {
            return $data;
        }

        return array_intersect_key($data, array_flip($columns));
    }

    protected $columnCache = [];

    protected function getColumnListing($table) {
        if (!isset($this->columnCache[$table])) {
            try {
                $this->columnCache[$table] = Schema::getColumnListing($table);
            } catch (\Throwable $e) {
                $this->columnCache[$table] = [];
            }
        }

        return $this->columnCache[$table];
    }

    protected function hasColumn($table, $column) {
        $columns = $this->getColumnListing($table);

        return in_array($column, $columns, true);
    }

    protected function buildKeyConditions(Operation $operation, array $current, array $fallback) {
        $resource = $operation->resource;
        $keys = $this->resourceKeyColumns($resource);
        if (empty($keys)) {
            return [];
        }

        $conditions = [];
        foreach ($keys as $column) {
            if (array_key_exists($column, $current)) {
                $conditions[$column] = $current[$column];
            } elseif (array_key_exists($column, $fallback)) {
                $conditions[$column] = $fallback[$column];
            }
        }

        if (count($conditions) !== count($keys)) {
            // 優先嘗試 query-string 格式（新格式）
            $namedParsed = CompositePrimaryKey::parseStoredResourceId(
                $operation->resource_id ?? '',
                $resource
            );
            if ($namedParsed !== null) {
                foreach ($keys as $column) {
                    if ((!array_key_exists($column, $conditions) || $conditions[$column] === null || $conditions[$column] === '')
                        && array_key_exists($column, $namedParsed)) {
                        $val = $namedParsed[$column];
                        $conditions[$column] = ($val === 'NULL') ? null : $val;
                    }
                }
            } else {
                // 回退到舊格式位置解析
                $parsed = $this->parseCompoundKey($operation->resource_id);
                if (count($parsed) === count($keys)) {
                    foreach ($keys as $index => $column) {
                        if (!array_key_exists($column, $conditions) || $conditions[$column] === null || $conditions[$column] === '') {
                            $conditions[$column] = $parsed[$index];
                        }
                    }
                }
            }
        }

        return $conditions;
    }

    protected function parseCompoundKey($key) {
        if ($key === null) {
            return [];
        }
        $decoded = str_replace(['(slash)', '(backslash)', '(brackets)', '(brackets_r)'], ['/', '\\', '{', '}'], $key);
        $decoded = str_replace(['(brackets)(brackets)', '(brackets_r)(brackets_r)'], ['{ { ', '} } '], $decoded);
        $segments = explode('-', $decoded);
        foreach ($segments as $index => $segment) {
            // 注意：必須先處理 (minus) 再處理 minus，否則 (minus) 會變成 (-)
            $segment = str_replace('(minus)', '-', $segment);  // 新版 (minus) 編碼
            $segments[$index] = str_replace('minus', '-', $segment);  // 舊版 -- 格式
        }

        return $segments;
    }

    /**
     * 使用 3-key 查詢 ALTNAME_DATA 現行資料列
     */
    protected function fetchAltnameCurrentRow(array $operation) {
        $decoded = $this->decodeJson($operation['resource_data'] ?? null);
        $decoded = is_array($decoded) ? $decoded : [];

        $personId = $decoded['c_personid'] ?? null;
        $altNameChn = $decoded['c_alt_name_chn'] ?? null;
        $typeCode = $decoded['c_alt_name_type_code'] ?? null;

        // 從 resource_id 補齊缺少的欄位
        if ($personId === null || $altNameChn === null || $typeCode === null) {
            $namedParts = CompositePrimaryKey::parseStoredResourceId(
                $operation['resource_id'] ?? '',
                'ALTNAME_DATA'
            );
            if ($namedParts !== null) {
                if ($personId === null && isset($namedParts['c_personid'])) {
                    $val = $namedParts['c_personid'];
                    $personId = ($val === 'NULL') ? null : (int) $val;
                }
                if ($altNameChn === null && isset($namedParts['c_alt_name_chn'])) {
                    $val = $namedParts['c_alt_name_chn'];
                    $altNameChn = ($val === 'NULL') ? null : $val;
                }
                if ($typeCode === null && isset($namedParts['c_alt_name_type_code'])) {
                    $val = $namedParts['c_alt_name_type_code'];
                    $typeCode = ($val === 'NULL') ? null : (int) $val;
                }
            }
        }

        if ($personId !== null && $altNameChn !== null && $typeCode !== null) {
            return DB::table('ALTNAME_DATA')->where([
                ['c_personid', '=', $personId],
                ['c_alt_name_chn', '=', $altNameChn],
                ['c_alt_name_type_code', '=', $typeCode],
            ])->first();
        }

        return null;
    }

    protected function resourceKeyColumns($resource) {
        $map = [
            'BIOG_MAIN' => ['c_personid'],
            'BIOG_ADDR_DATA' => ['c_personid','c_addr_id','c_addr_type','c_sequence'],
            // ALTNAME_DATA 使用 3-key，c_sequence 不參與定位 (#834)
            'ALTNAME_DATA' => ['c_personid','c_alt_name_chn','c_alt_name_type_code'],
            'BIOG_TEXT_DATA' => ['c_personid','c_textid','c_role_id'],
            'POSTED_TO_OFFICE_DATA' => ['c_office_id','c_posting_id'],
            'OFFICE_CODES' => ['c_office_id'],
            'OFFICE_CODE_TYPE_REL' => ['c_office_id','c_office_tree_id'],
            'OFFICE_TYPE_TREE' => ['c_office_type_node_id'],
            'BIOG_SOURCE_DATA' => ['c_personid','c_textid','c_pages'],
            'ENTRY_DATA' => ['c_personid', 'c_entry_code', 'c_sequence', 'c_kin_code',  'c_assoc_code',  'c_kin_id',  'c_year', 'c_assoc_id',  'c_inst_code',  'c_inst_name_code'],
            'STATUS_DATA' => ['c_personid','c_sequence','c_status_code'],
            'KIN_DATA' => ['c_personid','c_kin_id','c_kin_code'],
            'POSSESSION_DATA' => ['c_possession_record_id'],
            'TEXT_CODES' => ['c_textid'],
            'BIOG_INST_DATA' => ['c_personid','c_inst_code','c_inst_name_code','c_bi_role_code'],
            'EVENTS_DATA' => ['c_personid','c_sequence','c_event_code'],
            'ASSOC_DATA' => ['c_personid','c_assoc_code','c_assoc_id','c_kin_code','c_kin_id','c_assoc_kin_code','c_assoc_kin_id','c_text_title','c_assoc_first_year'],
            // Phase B code 表（與 CompositePrimaryKey::SCHEMAS、config/code_table_mutations.php 一致）
            'NIAN_HAO' => ['c_nianhao_id'],
            'DYNASTIES' => ['c_dy'],
            'CHORONYM_CODES' => ['c_choronym_code'],
            'ETHNICITY_TRIBE_CODES' => ['c_ethnicity_code'],
            'TEXT_INSTANCE_DATA' => ['c_textid','c_text_edition_id','c_text_instance_id'],
            'TEXT_BIBLCAT_CODES' => ['c_text_cat_code'],
            'GANZHI_CODES' => ['c_ganzhi_code'],
            'SOCIAL_INSTITUTION_NAME_CODES' => ['c_inst_name_code'],
            'SOCIAL_INSTITUTION_TYPES' => ['c_inst_type_code'],
            'BIOG_INST_CODES' => ['c_bi_role_code'],
            'SOCIAL_INSTITUTION_CODES' => ['c_inst_code','c_inst_name_code'],
            'SOCIAL_INSTITUTION_ADDR' => ['c_inst_addr_id','c_inst_addr_type_code','c_inst_code','c_inst_name_code','inst_xcoord','inst_ycoord'],
            // 機構別名：表無主鍵，這是聚合的邏輯列鍵（見 CompositePrimaryKey::SCHEMAS 同名項）。
            'SOCIAL_INSTITUTION_ALTNAME_DATA' => ['c_inst_code','c_inst_altname_type','c_inst_altname_hz'],
            'ADMIN_CAT_CODES' => ['c_admin_cat_code'],
            'ADDR_CODES' => ['c_addr_id'],
            'ADDR_BELONGS_DATA' => ['c_addr_id', 'c_belongs_to', 'c_firstyear', 'c_lastyear'],
            'ENTRY_CODES' => ['c_entry_code'],
            'ENTRY_CODE_TYPE_REL' => ['c_entry_code', 'c_entry_type'],
            // 親屬關係化簡規則表：可經泛用 /codes 介面寫入，所以會產生 operations 列，
            // 而「還原」按鈕的顯示條件（admin ＋ opType 3/4 ＋ can_compare）不看這份 map——
            // 漏登錄的症狀是按鈕出現、按下去卻 restore_no_pk。順序須與 migration 的
            // primary(['c_kinrel_target', 'c_sex']) 一致。
            'KINREL_REDUCTION' => ['c_kinrel_target', 'c_sex'],
            // char_variant_map 的實際資料表名是小寫，AbstractCodeTableMutationHandler::handleDirect()/
            // handleProposal() 傳給 OperationRepository::store() 的 $resource 參數就是 tableName()
            // 回傳的原始表名字串（此處即小寫 'char_variant_map'），resourceKeyColumns() 這裡是直接依
            // 字面值查陣列鍵、不像 CompositePrimaryKey::lookup() 會 strtoupper() 正規化，
            // 因此鍵名必須完全比照實際表名大小寫，不能像其他 Phase B 表一樣使用大寫。
            'char_variant_map' => ['id'],
        ];

        return $map[$resource] ?? [];
    }

    protected function recordRestoreOperation(Operation $originalOperation, array $result): void {
        if (!Auth::check()) {
            return;
        }

        $restored = isset($result['restored']) ? (array) $result['restored'] : [];
        if (empty($restored)) {
            return;
        }

        $previous = isset($result['previous']) ? (array) $result['previous'] : [];
        $personId = $this->resolvePersonId($originalOperation, $restored, $previous);

        // 正規化 resource_id，確保新紀錄一律使用最新格式
        $resourceId = $this->normalizeResourceId(
            $originalOperation->resource,
            $originalOperation->resource_id,
            $restored
        );

        // operations.c_personid is NOT NULL with a FK to BIOG_MAIN in the
        // production schema (database/migrations/2025_01_01_000000_import_cbdb_schema.php).
        // Non-person resources (TEXT_CODES, OFFICE_*, …) have no person id to
        // resolve, so coerce null to 0 — matching the CREATE-time convention
        // used by every batch importer in this codebase.
        $auditPersonId = $personId ?? 0;

        $this->operationRepository->store(
            Auth::id(),
            $auditPersonId,
            3,
            $originalOperation->resource,
            $resourceId,
            $restored,
            $previous
        );
    }

    /**
     * 正規化 resource_id
     *
     * 對於有 resourceKeyColumns 定義的資源，嘗試從 $data 提取 key 欄位
     * 並重建 query-string 格式 resource_id。確保新寫入的操作紀錄一律使用最新格式，
     * 且 resource_id 反映復原後的實際 key 值。
     */
    protected function normalizeResourceId(string $resource, string $originalResourceId, array $data): string {
        $keys = $this->resourceKeyColumns($resource);
        if (empty($keys)) {
            return $originalResourceId;
        }

        $pk = [];
        foreach ($keys as $col) {
            if (!array_key_exists($col, $data)) {
                return $originalResourceId;
            }
            $pk[$col] = $data[$col];
        }

        return CompositePrimaryKey::buildStoredResourceId($pk);
    }

    protected function resolvePersonId(Operation $operation, array $restored, array $previous): ?int {
        if (!empty($operation->c_personid)) {
            return (int) $operation->c_personid;
        }

        if (isset($restored['c_personid'])) {
            return (int) $restored['c_personid'];
        }

        if (isset($previous['c_personid'])) {
            return (int) $previous['c_personid'];
        }

        $decoded = $this->decodeJson($operation->resource_data);
        if (isset($decoded['c_personid'])) {
            return (int) $decoded['c_personid'];
        }

        $original = $this->decodeJson($operation->resource_original);
        if (isset($original['c_personid'])) {
            return (int) $original['c_personid'];
        }

        return null;
    }

    protected function unionPKDef_decode($key) {
        $key = str_replace("(slash)", "/", $key);
        $key = str_replace("(backslash)", "\\", $key);
        $key = str_replace("(brackets)", "{", $key);
        $key = str_replace("(brackets_r)", "}", $key);
        // URL 特殊字符處理
        $key = str_replace("(question)", "?", $key);
        $key = str_replace("(hash)", "#", $key);
        $key = str_replace("(amp)", "&", $key);
        // 複合主鍵分隔符處理
        $key = str_replace("(minus)", "-", $key);
        $result = $key;

        return $result;
    }

    protected function loadAuditLogsByOperation(array $dataRows): array {
        if (empty($dataRows) || !Schema::hasTable('audit_log')) {
            return [];
        }

        $operationIds = [];
        // 提案核准走 v2 handler 重放後，audit_log 掛在 handler 新建的 direct operation id（記於提案
        // payload 的 __applied_operation_id），不再掛提案列自身 id——此處把套用列的 audit 一併認領回
        // 提案列，否則核准後的提案在列表上撈不到 audit、「比較」按鈕會灰掉。
        $appliedToProposal = [];
        foreach ($dataRows as $row) {
            if (!isset($row['id'])) {
                continue;
            }
            $operationIds[] = (string) $row['id'];

            $payload = json_decode((string) ($row['resource_data'] ?? ''), true);
            $appliedId = is_array($payload) ? (string) ($payload['__applied_operation_id'] ?? '') : '';
            if ($appliedId !== '') {
                $operationIds[] = $appliedId;
                $appliedToProposal[$appliedId][] = (string) $row['id'];
            }
        }
        $operationIds = array_values(array_unique($operationIds));
        if (empty($operationIds)) {
            return [];
        }

        $logs = DB::table('audit_log')
            ->whereIn('operation_id', $operationIds)
            ->orderBy('id')
            ->get([
                'id',
                'operation_id',
                'table_name',
                'operation',
                'row_pk',
                'row_pk_text',
                'old_data',
                'new_data',
            ]);

        $grouped = [];
        foreach ($logs as $log) {
            $operationId = (string) ($log->operation_id ?? '');
            if ($operationId === '') {
                continue;
            }

            $oldData = $this->decodeJsonNullable($log->old_data ?? null);
            $newData = $this->decodeJsonNullable($log->new_data ?? null);
            $rowPk = $this->decodeJsonNullable($log->row_pk ?? null);
            $currentData = $this->resolveAuditCurrentRow((string) $log->table_name, $rowPk);

            $entry = [
                'id' => (int) $log->id,
                'table_name' => (string) $log->table_name,
                'operation' => (string) $log->operation,
                'row_pk_text' => (string) $log->row_pk_text,
                'row_pk' => $rowPk,
                'old_data' => $oldData,
                'new_data' => $newData,
                'diff' => $this->buildAuditDiff($oldData, $newData, $currentData),
            ];
            $grouped[$operationId][] = $entry;

            // 認領：套用列的 audit 也算到對應提案列頭上（見上方 __applied_operation_id 註解）。
            foreach ($appliedToProposal[$operationId] ?? [] as $proposalId) {
                $grouped[$proposalId][] = $entry;
            }
        }

        return $grouped;
    }

    protected function extractAffectedPersonIds(array $operationRow, array $auditLogs): array {
        $personIds = [];
        $pushId = static function ($value) use (&$personIds): void {
            if ($value === null || $value === '' || !is_numeric($value)) {
                return;
            }

            $id = (int) $value;
            if ($id <= 0) {
                return;
            }

            $personIds[] = $id;
        };

        $pushId($operationRow['c_personid'] ?? null);

        foreach ($auditLogs as $audit) {
            if (!is_array($audit)) {
                continue;
            }

            $tableName = strtoupper(trim((string) ($audit['table_name'] ?? '')));
            $rowPk = is_array($audit['row_pk'] ?? null) ? $audit['row_pk'] : [];
            $oldData = is_array($audit['old_data'] ?? null) ? $audit['old_data'] : [];
            $newData = is_array($audit['new_data'] ?? null) ? $audit['new_data'] : [];

            $pushId($rowPk['c_personid'] ?? null);
            $pushId($oldData['c_personid'] ?? null);
            $pushId($newData['c_personid'] ?? null);

            if (in_array($tableName, ['KIN_DATA', 'ASSOC_DATA'], true)) {
                $pushId($rowPk['c_kin_id'] ?? null);
                $pushId($oldData['c_kin_id'] ?? null);
                $pushId($newData['c_kin_id'] ?? null);
            }
        }

        $personIds = array_values(array_unique($personIds));
        sort($personIds);

        return $personIds;
    }

    protected function attachAffectedPeople($lists): void {
        $allPersonIds = [];
        foreach ($lists as $item) {
            $ids = $item->affected_person_ids ?? [];
            if (is_array($ids)) {
                foreach ($ids as $id) {
                    if (is_numeric($id) && (int) $id > 0) {
                        $allPersonIds[] = (int) $id;
                    }
                }
            }
        }
        $allPersonIds = array_values(array_unique($allPersonIds));

        $peopleMap = [];
        if (!empty($allPersonIds) && Schema::hasTable('BIOG_MAIN')) {
            $peopleMap = DB::table('BIOG_MAIN')
                ->whereIn('c_personid', $allPersonIds)
                ->get(['c_personid', 'c_name_chn', 'c_name'])
                ->keyBy('c_personid');
        }

        foreach ($lists as $item) {
            $ids = $item->affected_person_ids ?? [];
            if (!is_array($ids) || empty($ids)) {
                $item->setAttribute('affected_people', []);

                continue;
            }

            $primaryId = is_numeric($item->c_personid ?? null) ? (int) $item->c_personid : null;
            $resourceTargets = $this->resolveAffectedPeopleResourceTargets($item);
            $people = [];
            foreach ($ids as $id) {
                if (!is_numeric($id) || (int) $id <= 0) {
                    continue;
                }
                $personId = (int) $id;
                $person = $peopleMap[$personId] ?? null;
                $people[] = [
                    'id' => $personId,
                    'name_chn' => $person->c_name_chn ?? '',
                    'name' => $person->c_name ?? '',
                    'is_primary' => $primaryId !== null && $personId === $primaryId,
                    'resource_id' => $resourceTargets[$personId]['resource_id'] ?? null,
                    'resource_link' => $resourceTargets[$personId]['resource_link'] ?? null,
                ];
            }

            usort($people, function ($a, $b) {
                if (($a['is_primary'] ?? false) !== ($b['is_primary'] ?? false)) {
                    return ($a['is_primary'] ?? false) ? -1 : 1;
                }

                return ($a['id'] ?? 0) <=> ($b['id'] ?? 0);
            });

            $item->setAttribute('affected_people', $people);
        }
    }

    protected function resolveAffectedPeopleResourceTargets($item): array {
        $resource = strtoupper((string) ($item->resource ?? ''));
        if (!in_array($resource, ['KIN_DATA', 'ASSOC_DATA'], true)) {
            return [];
        }

        // linkResourceId 為 null＝此刻沒有實體列可指（未核准的 create 提案、已核准的 delete 提案），
        // 連 audit 推導出的 per-person 連結也一併不出——已核准的刪除提案有 audit 卻沒有列。
        $linkResourceId = $this->resolveLinkResourceId($item);
        $allowEditLink = (int) ($item->op_type ?? 0) !== Operation::TYPE_DELETE && $linkResourceId !== null;
        $targets = [];
        $auditLogs = is_array($item->audit_logs ?? null) ? $item->audit_logs : [];
        foreach ($auditLogs as $audit) {
            if (!is_array($audit)) {
                continue;
            }

            $tableName = strtoupper(trim((string) ($audit['table_name'] ?? '')));
            if ($tableName !== $resource) {
                continue;
            }

            $rowPk = is_array($audit['row_pk'] ?? null) ? $audit['row_pk'] : [];
            $personId = $rowPk['c_personid'] ?? null;
            if (!is_numeric($personId) || (int) $personId <= 0) {
                continue;
            }
            $personId = (int) $personId;

            $personResourceId = trim((string) ($audit['row_pk_text'] ?? ''));
            if ($personResourceId === '' && !empty($rowPk)) {
                $personResourceId = CompositePrimaryKey::buildStoredResourceId($rowPk);
            }

            if ($personResourceId === '') {
                continue;
            }

            $targets[$personId] = [
                'resource_id' => $personResourceId,
                'resource_link' => $allowEditLink
                    ? CompositePrimaryKey::buildResourceEditUrl($resource, $personResourceId, $personId)
                    : null,
            ];
        }

        // 提案沒有 audit_logs（尚未落庫），會落到這個回退分支；resource_id 是「提案完成後」的
        // 主鍵，未核准時指向不存在的列 ⇒ 與主資源連結同一個 404，這裡套同一套解析。
        $primaryId = $item->c_personid ?? null;
        $primaryResourceId = trim((string) ($linkResourceId ?? ''));
        if (is_numeric($primaryId) && (int) $primaryId > 0 && $primaryResourceId !== '') {
            $primaryId = (int) $primaryId;
            if (!isset($targets[$primaryId])) {
                $targets[$primaryId] = [
                    'resource_id' => $primaryResourceId,
                    'resource_link' => $allowEditLink
                        ? CompositePrimaryKey::buildResourceEditUrl($resource, $primaryResourceId, $primaryId)
                        : null,
                ];
            }
        }

        return $targets;
    }

    protected function resolveHistoryContext(Request $request): ?array {
        $personId = trim((string) $request->input('c_personid', ''));
        if ($personId === '' || !ctype_digit($personId) || (int) $personId <= 0) {
            return null;
        }

        $historyConfig = BasicInformationHistory::resolveFromPage($request->input('history_page'));
        if ($historyConfig === null || empty($historyConfig['tables'])) {
            return null;
        }

        return [
            'person_id' => (int) $personId,
            'page' => $historyConfig['page'],
            'tables' => $historyConfig['tables'],
            'label' => $historyConfig['label'],
        ];
    }

    protected function applyHistoryFilter($query, array $historyContext): void {
        $personId = (int) ($historyContext['person_id'] ?? 0);
        $tables = BasicInformationHistory::normalizeTables((array) ($historyContext['tables'] ?? []));

        if ($personId <= 0 || empty($tables)) {
            return;
        }

        $query->where(function ($historyQuery) use ($personId, $tables) {
            $historyQuery->where(function ($legacyQuery) use ($personId, $tables) {
                $legacyQuery->where('c_personid', $personId)
                    ->whereIn('resource', $tables);
            });

            $mirrorFallbackTables = $this->historyLegacyMirrorFallbackTables($tables);
            if (!empty($mirrorFallbackTables)) {
                $historyQuery->orWhere(function ($mirrorQuery) use ($personId, $mirrorFallbackTables) {
                    foreach ($mirrorFallbackTables as $table => $keys) {
                        $mirrorQuery->orWhere(function ($tableQuery) use ($personId, $table, $keys) {
                            $tableQuery->where('resource', $table)
                                ->where(function ($resourceIdQuery) use ($personId, $keys) {
                                    foreach ($keys as $key) {
                                        $this->appendResourceIdPersonKeyLike($resourceIdQuery, $key, $personId);
                                    }
                                });
                        });
                    }
                });
            }

            if (!Schema::hasTable('audit_log')) {
                return;
            }

            $historyQuery->orWhereExists(function ($auditQuery) use ($personId, $tables) {
                $auditQuery->select(DB::raw(1))
                    ->from('audit_log')
                    ->whereColumn('audit_log.operation_id', 'operations.id')
                    ->whereIn('audit_log.table_name', $tables)
                    ->where(function ($personQuery) use ($personId) {
                        foreach (['row_pk_text', 'row_pk', 'old_data', 'new_data'] as $column) {
                            $this->appendAuditPersonIdLike($personQuery, $column, $personId);
                        }
                    });
            });
        });
    }

    protected function historyLegacyMirrorFallbackTables(array $tables): array {
        $definitions = [
            'KIN_DATA' => ['c_kin_id'],
            'ASSOC_DATA' => ['c_assoc_id', 'c_kin_id', 'c_assoc_kin_id'],
        ];

        $resolved = [];
        foreach ($tables as $table) {
            $tableName = strtoupper(trim((string) $table));
            if (isset($definitions[$tableName])) {
                $resolved[$tableName] = $definitions[$tableName];
            }
        }

        return $resolved;
    }

    protected function appendAuditPersonIdLike($query, string $column, int $personId): void {
        if ($column === 'row_pk_text') {
            $query->orWhere(function ($columnQuery) use ($column, $personId) {
                $columnQuery->where($column, 'c_personid=' . $personId)
                    ->orWhere($column, 'like', 'c_personid=' . $personId . '&%')
                    ->orWhere($column, 'like', '%&c_personid=' . $personId)
                    ->orWhere($column, 'like', '%&c_personid=' . $personId . '&%');
            });

            return;
        }

        $patterns = [
            '%"c_personid":' . $personId . ',%',
            '%"c_personid":' . $personId . '}%',
            '%"c_personid": ' . $personId . ',%',
            '%"c_personid": ' . $personId . '}%',
            '%"c_personid":"' . $personId . '",%',
            '%"c_personid":"' . $personId . '"}%',
            '%"c_personid": "' . $personId . '",%',
            '%"c_personid": "' . $personId . '"}%',
        ];

        $query->orWhere(function ($columnQuery) use ($column, $patterns) {
            foreach ($patterns as $pattern) {
                $columnQuery->orWhere($column, 'like', $pattern);
            }
        });
    }

    protected function appendResourceIdPersonKeyLike($query, string $key, int $personId): void {
        $needle = trim($key) . '=' . $personId;
        if ($needle === '=' . $personId) {
            return;
        }

        $query->orWhere(function ($resourceIdQuery) use ($needle) {
            $resourceIdQuery->where('resource_id', $needle)
                ->orWhere('resource_id', 'like', $needle . '&%')
                ->orWhere('resource_id', 'like', '%&' . $needle)
                ->orWhere('resource_id', 'like', '%&' . $needle . '&%');
        });
    }

    protected function decodeJsonNullable($payload): ?array {
        if ($payload === null || $payload === '') {
            return null;
        }

        if (is_array($payload)) {
            return $payload;
        }

        if (is_string($payload)) {
            $decoded = json_decode($payload, true);
            if (json_last_error() === JSON_ERROR_NONE && is_array($decoded)) {
                return $decoded;
            }
        }

        return null;
    }

    protected function buildAuditDiff(?array $oldData, ?array $newData, ?array $currentData = null): ?array {
        $oldArr = is_array($oldData) ? $oldData : [];
        $newArr = is_array($newData) ? $newData : [];
        $currentArr = is_array($currentData) ? $currentData : [];
        $allKeys = array_unique(array_merge(array_keys($oldArr), array_keys($newArr)));
        if (empty($allKeys)) {
            return null;
        }

        $formatValue = function ($value) {
            if (is_array($value) || is_object($value)) {
                return json_encode($value, JSON_UNESCAPED_UNICODE);
            }
            if ($value === null) {
                return '(null)';
            }
            if (is_bool($value)) {
                return $value ? 'true' : 'false';
            }

            return (string) $value;
        };

        $normalizeValue = function ($value) {
            if (is_array($value) || is_object($value)) {
                return json_encode($value);
            }
            if ($value === null) {
                return '';
            }
            if (is_bool($value)) {
                return $value ? '1' : '0';
            }

            return trim((string) $value);
        };

        $rows = [];
        foreach ($allKeys as $key) {
            if (in_array($key, ['_method', '_token'], true)) {
                continue;
            }
            $beforeRaw = array_key_exists($key, $oldArr) ? $oldArr[$key] : null;
            $afterRaw = array_key_exists($key, $newArr) ? $newArr[$key] : null;
            if ($normalizeValue($beforeRaw) === $normalizeValue($afterRaw)) {
                continue;
            }
            $currentExists = array_key_exists($key, $currentArr);
            $currentRaw = $currentExists ? $currentArr[$key] : null;
            $rows[] = [
                'field' => $key,
                'before' => $formatValue($beforeRaw),
                'after' => $formatValue($afterRaw),
                'current' => $currentExists ? $formatValue($currentRaw) : '(未取得)',
                'matches_current' => $currentExists && $normalizeValue($afterRaw) === $normalizeValue($currentRaw),
                'matches_before' => $currentExists && $normalizeValue($beforeRaw) === $normalizeValue($currentRaw),
            ];
        }

        return !empty($rows) ? ['rows' => $rows] : null;
    }

    protected function resolveAuditCurrentRow(string $tableName, ?array $rowPk): ?array {
        $tableName = trim($tableName);
        if ($tableName === '' || empty($rowPk) || !Schema::hasTable($tableName)) {
            return null;
        }

        $cacheKey = $tableName . '|' . json_encode($rowPk, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        if (array_key_exists($cacheKey, $this->auditCurrentRowCache)) {
            return $this->auditCurrentRowCache[$cacheKey];
        }

        // audit_log.row_pk 是寫入當下的快照，欄名可能已被後續 migration 改名或移除
        // （例：pinyin.lastname_chn 於 2026_07_10 改名為 c_chn）。直接拿去組 WHERE 會噴
        // SQLSTATE[42S22] 讓整頁 500，故先比對現行 schema；欄位對不上就當「取不到現況」降級。
        $missingColumns = $this->missingColumnsForTable($tableName, array_keys($rowPk));
        if (!empty($missingColumns)) {
            $this->logCurrentRowDegradationOnce('操作紀錄現況比對：audit_log.row_pk 含現行 schema 已不存在的欄位，略過現況查詢', [
                'table_name' => $tableName,
                'row_pk' => $rowPk,
                'missing_columns' => $missingColumns,
            ]);
            $this->auditCurrentRowCache[$cacheKey] = null;

            return null;
        }

        $query = DB::table($tableName);
        foreach ($rowPk as $column => $value) {
            if ($value === null || $value === 'NULL') {
                $query->whereNull($column);
            } else {
                $query->where($column, '=', $value);
            }
        }

        $row = $query->first();
        $normalized = $row ? json_decode(json_encode($row), true) : null;
        $this->auditCurrentRowCache[$cacheKey] = $normalized;

        return $normalized;
    }

    /**
     * 回傳 $columns 中在 $tableName 現行 schema 找不到的欄名（表不存在時＝全部都缺）。
     * 欄名比對不分大小寫（MariaDB 欄名本身不分大小寫，SQLite 亦然）。
     * 沿用本類別既有的 getColumnListing()，共用同一份快取與 try/catch。
     */
    protected function missingColumnsForTable(string $tableName, array $columns): array {
        $existing = array_map('strtolower', $this->getColumnListing($tableName));

        $missing = [];
        foreach ($columns as $column) {
            if (!in_array(strtolower((string) $column), $existing, true)) {
                $missing[] = (string) $column;
            }
        }

        return $missing;
    }

    /**
     * 舊式（'-' 或 '_._' 分隔）resource_id 拆出的片段數是否足夠組出完整主鍵條件。
     * 不足時記警告並回傳 false，呼叫端一律降級成「查不到現況」，
     * 而不是讓 undefined array key 在 Laravel 的錯誤處理下變成 ErrorException 把整頁打成 500。
     */
    protected function hasEnoughIdSegments(array $segments, int $expected, string $resource, string $resourceId, $operationId): bool {
        if (count($segments) >= $expected) {
            return true;
        }

        $this->logCurrentRowDegradationOnce('操作紀錄現況比對：resource_id 片段不足，略過現況查詢', [
            'resource' => $resource,
            'resource_id' => $resourceId,
            'expected_count' => $expected,
            'actual_count' => count($segments),
            'operation_id' => $operationId,
        ]);

        return false;
    }

    /**
     * POSTED_TO_ADDR_DATA 的現況以 rows 格式回傳。
     *
     * 這裡讀的 4 個欄位不在 resource_id 的主鍵組合裡（該表的 resource_id 沿用
     * POSTED_TO_OFFICE_DATA 的 2-key 別名），所以主鍵欄的檢查蓋不到它們；
     * 任一欄被改名或移除，`$row->c_addr_id` 就會變成 undefined property →
     * ErrorException → 整頁 500（與本次修的成因一模一樣）。故落庫前先確認欄位都在。
     */
    protected function mapPostedToAddrRows($query, string $resourceId, $operationId): array {
        $columns = ['c_personid', 'c_posting_id', 'c_office_id', 'c_addr_id'];
        $missing = $this->missingColumnsForTable('POSTED_TO_ADDR_DATA', $columns);
        if (!empty($missing)) {
            $this->logCurrentRowDegradationOnce('操作紀錄現況比對：POSTED_TO_ADDR_DATA 欄位對不上現行 schema，略過現況查詢', [
                'resource' => 'POSTED_TO_ADDR_DATA',
                'resource_id' => $resourceId,
                'missing_columns' => $missing,
                'operation_id' => $operationId,
            ]);

            return [];
        }

        $rows = $query->get()->map(function ($row) {
            return [
                'c_personid' => (int) $row->c_personid,
                'c_posting_id' => (int) $row->c_posting_id,
                'c_office_id' => (int) $row->c_office_id,
                'c_addr_id' => (int) $row->c_addr_id,
            ];
        })->values()->all();

        return ['rows' => $rows];
    }

    /**
     * 現況查詢降級的警告：同一次請求內同訊息＋同 context 只記一次。
     * 這些是「歷史資料長得不合現行 schema」的常駐狀況，每次翻頁都重複記整批
     * 只會把 laravel.log 灌滿而淹掉真正的新訊號。
     */
    protected function logCurrentRowDegradationOnce(string $message, array $context): void {
        $key = md5($message . '|' . json_encode($context, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
        if (isset($this->loggedDegradations[$key])) {
            return;
        }
        $this->loggedDegradations[$key] = true;

        Log::warning($message, $context);
    }
}
