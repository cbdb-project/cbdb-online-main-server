<?php

/**
 * config 驅動的 code 表「新增／刪除」定義（供 CodeTableCreateHandler / CodeTableDeleteHandler）。
 *
 * 與 config/code_table_mutations.php（只做 update）不同：此處是讓 code／查找表可經
 * /api/v2/{create,delete} 與 batch_mutate 機器化寫入（token、operations + AuditLog、可回滾）。
 *
 * 每項欄位：
 * - resource / aliases：請求 resource 別名。
 * - table：資料表名。
 * - key_columns：主鍵欄（**陣列**，順序須與 CompositePrimaryKey::SCHEMAS 及
 *   OperationsController::resourceKeyColumns() 完全一致；handler 有防呆會擋不一致）。
 * - auto_assign_id：create 未給主鍵時，服務端以 max(key)+1 分配（低頻；並發撞號由唯一鍵兜底 409）。
 *   **僅單一主鍵欄的表可用**——複合主鍵沒有「下一個 id」的語義，handler 會擋。
 * - allowed_fields：create 允許寫入的非主鍵欄白名單。
 * - integer_fields / float_fields / long_text_fields / not_null_fields（皆可選）：欄位型別登記，
 *   語義與 config/code_table_mutations.php 相同，判定本體共用 {@see \App\Support\CodeTableFieldValidator}。
 *   未登記的欄一律要求 string|null 且長度 ≤ 255。
 * - key_references（可選）：[欄名 => ['table' => 被參照表, 'column' => 被參照欄]]。create 落庫前
 *   逐欄確認被參照列存在，不存在回 422（`target.pk.<欄>` 或 `changes.<欄>` = `not_found:<表>`），
 *   比資料庫外鍵兜底（不指名欄位的 foreign_key_violation）明確。文本欄要求與被參照列的實際值
 *   **精確相等**——general_ci 不分大小寫／PAD SPACE，`'XA'` 等於 `'xa'`、外鍵也放行。
 *   只能指向 key_columns 或 allowed_fields（CodeTableWriteConfigDriftTest 把關）。
 * - duplicate_label_fields（可選）：名稱欄查重。create 時若既有列該欄在**異體字歸一後**與本次
 *   落庫值相同，回 409 `changes.<欄>: ["duplicate_of:<主鍵查詢字串>"]`、不寫入。給「沒有唯一鍵、
 *   但同名兩列就是資料錯誤」的字典表用。交易內鎖全表比對（**只適合小字典表**，幾十到幾百列）。
 *   空值不查；只管 create（update 改名不查重）。必須是 allowed_fields 的子集（Drift 測試把關）。
 * - allow_delete（可選，預設 false）：是否開放 /api/v2/delete。**代碼表刪除預設全面停用**
 *   （多被人物資料以外鍵引用）；只有確認「全庫沒有任何外鍵引用本表」的純關聯表才可設 true，
 *   並要補上鎖住那個前提的護欄測試。
 *
 * 主鍵型別：handler 依**實際 schema** 逐欄判斷是數值還是文本（文本主鍵不做 `(int)`
 * 轉型，見 `HandlesCodeTableWrites::isTextColumn()`）。所以數值與文本主鍵都可登錄，
 * 但**文本主鍵有一個硬性前提**：該欄必須不在異體字落地替換的範圍內。
 * 否則就得先補上 D7「兩形並存」查重——`VariantEquivalentLookup::findExistingRow()`
 * 在「主鍵全部都在替換範圍內」時只記 warning 就跳過（沒有能收斂候選集的 SQL 條件），
 * 單一文本主鍵正好落在那個分支，於是替換會**製造**重複列而唯一鍵擋不住。
 * handler 會 fail-closed 地重新檢查這件事（違反回 500 `pk: text_key_in_variant_scope`），
 * 不是靠這段註解——但登錄新表時請先自己確認，別讓部署期間才炸。
 * 文本主鍵另外禁止 `auto_assign_id`（`max(key)+1` 對路徑字串沒有意義）。
 */
return [
    'tables' => [
        'TEXT_CODES' => [
            'resource' => 'text-codes',
            'aliases' => ['text-codes', 'text_codes', 'textcodes'],
            'table' => 'TEXT_CODES',
            'display_name' => '文本／出處目錄',
            'key_columns' => ['c_textid'],
            'auto_assign_id' => true,
            'allowed_fields' => [
                'c_title_chn', 'c_title', 'c_title_trans', 'c_text_type_id', 'c_text_year',
                'c_text_nh_code', 'c_text_nh_year', 'c_text_range_code', 'c_bibl_cat_code',
                'c_extant', 'c_text_country', 'c_text_dy', 'c_source', 'c_pages',
                'c_url_api', 'c_url_api_coda', 'c_url_homepage', 'c_notes', 'c_title_alt_chn',
            ],
            // 歷史行為：本表登錄時 create 端完全沒有型別校驗，任何欄位送什麼都往下丟。
            // 現在 create 端與 update 端共用校驗，為了不改變既有呼叫端的可用性，
            // 這裡把本表實際的數值欄與長文欄如實登記出來。
            // 逐欄對照 prod schema：以下全是 smallint／int（c_text_type_id 是 varchar(128)，不在列）。
            'integer_fields' => [
                'c_text_year', 'c_text_nh_code', 'c_text_nh_year', 'c_text_range_code',
                'c_bibl_cat_code', 'c_extant', 'c_text_country', 'c_text_dy', 'c_source',
            ],
            'long_text_fields' => ['c_notes'],
        ],
        // 文獻版本表（TEXT_INSTANCE_DATA）：三欄複合主鍵（文獻、版本、版本實例）全由呼叫端給定，
        // 沒有 auto_assign。原本只有 update 端、且只開 c_instance_title／c_pub_year／c_publisher 三欄，
        // 沒有新增入口。與 text-entity 聚合並存：聚合負責「一整筆文獻＋其版本集合」，本入口是
        // 「就這一列、就這些欄」的機器化寫入。刪除仍全面停用。
        'TEXT_INSTANCE_DATA' => [
            'resource' => 'text-instance-data',
            'aliases' => [
                'text-instance-data', 'text_instance_data', 'textinstancedata',
                'text-instance', 'text_instance',
            ],
            'table' => 'TEXT_INSTANCE_DATA',
            'display_name' => '文獻版本',
            'key_columns' => ['c_textid', 'c_text_edition_id', 'c_text_instance_id'],
            'auto_assign_id' => false,
            'allowed_fields' => [
                'c_instance_title_chn', 'c_instance_title', 'c_instance_title_trans',
                'c_part_of_instance', 'c_part_of_instance_notes',
                'c_pub_country', 'c_pub_dy', 'c_pub_year', 'c_pub_nh_code', 'c_pub_nh_year',
                'c_pub_range_code', 'c_pub_loc', 'c_publisher', 'c_print', 'c_pub_notes',
                'c_source', 'c_pages', 'c_extant', 'c_url_api', 'c_url_homepage',
                'c_notes', 'c_number', 'c_counter', 'c_title_alt_chn',
            ],
            // 逐欄對照 schema：以下全是 smallint／int（外鍵欄 c_pub_country／c_pub_dy／
            // c_pub_nh_code／c_pub_range_code／c_source 指向不存在的列時由 handler 回 422）。
            'integer_fields' => [
                'c_part_of_instance', 'c_pub_country', 'c_pub_dy', 'c_pub_year',
                'c_pub_nh_code', 'c_pub_nh_year', 'c_pub_range_code', 'c_source', 'c_extant',
            ],
            'long_text_fields' => ['c_notes'],
        ],
        'char_variant_map' => [
            'resource' => 'char-variant-map',
            'aliases' => ['char-variant-map', 'char_variant_map', 'charvariantmap'],
            'table' => 'char_variant_map',
            'display_name' => '異體字落地替換對照表',
            'key_columns' => ['id'],
            'auto_assign_id' => true,
            'allowed_fields' => ['c_variant_char', 'c_reference_char', 'c_strict_excluded', 'c_notes'],
            'integer_fields' => ['c_strict_excluded'],
            // NOT NULL：送 null 不擋的話是資料庫層 1048（500）而不是 422。
            'not_null_fields' => ['c_variant_char', 'c_reference_char', 'c_strict_excluded'],
        ],
        // 地名表（#報告：「API 無法新增地名表記錄」）。ADDR_CODES 原本只有 update 端、
        // 且只開放 c_name 一欄；新增與隸屬關係完全沒有 v2 入口。
        'ADDR_CODES' => [
            'resource' => 'addr-codes',
            'aliases' => ['addr-codes', 'addr_codes', 'addrcodes'],
            'table' => 'ADDR_CODES',
            'display_name' => '地址代碼',
            'key_columns' => ['c_addr_id'],
            'auto_assign_id' => true,
            'allowed_fields' => [
                'c_name', 'c_name_chn', 'c_alt_names',
                'c_firstyear', 'c_lastyear',
                'c_admin_type', 'c_admin_cat_code',
                'x_coord', 'y_coord', 'CHGIS_PT_ID',
                'c_notes',
            ],
            'integer_fields' => ['c_firstyear', 'c_lastyear', 'c_admin_cat_code', 'CHGIS_PT_ID'],
            'float_fields' => ['x_coord', 'y_coord'],
            'long_text_fields' => ['c_notes'],
            // NOT NULL DEFAULT 0 且帶 FK → ADMIN_CAT_CODES：可以整個不送（吃預設值 0），
            // 但送 null／空字串是明確的錯誤，要在 422 就擋下。
            'not_null_fields' => ['c_admin_cat_code'],
        ],
        // 行政類別代碼（州／府／縣…）。原本只能 update 拼音欄、沒有新增入口，
        // 於是要建一個新的行政類別只能走 /codes UI（機器化匯入地名時卡在這裡）。
        // 被 ADDR_CODES.c_admin_cat_code 與 ADMIN_CAT_CODE_TYPE_REL 以外鍵引用，
        // 所以刪除仍然停用（與其他代碼表一致）。
        'ADMIN_CAT_CODES' => [
            'resource' => 'admin-cat-codes',
            'aliases' => ['admin-cat-codes', 'admin_cat_codes', 'admin-cat', 'admin_cat'],
            'table' => 'ADMIN_CAT_CODES',
            'display_name' => '行政類別代碼',
            'key_columns' => ['c_admin_cat_code'],
            'auto_assign_id' => true,
            'allowed_fields' => ['c_admin_cat_py', 'c_admin_cat_hz', 'c_admin_cat_trans', 'c_notes'],
            'long_text_fields' => ['c_notes'],
            // 本表沒有 c_created_by／c_modified_* 那組稽核欄，**刻意不補**：v2 的每一次寫入
            // 都已經在 operations 與 audit_log 留下操作者與時間，補欄只會讓 /codes 列表多出
            // 四個永遠是空的欄。CodeTableCreateHandler 按實際欄位蓋章，缺欄不會 500
            // （ADDR_CODES 當年就是因為缺欄而必然新增失敗，那張表選擇補欄是因為它已經有
            // 姊妹表 ADDR_BELONGS_DATA 帶著同一組欄位、補齊才一致）。
        ],
        // 官職類型層級樹。原本完全沒有 v2 寫入口（只能走 /codes UI 或眾包端）。
        //
        // 這是本檔**第一張文本主鍵**的表：c_office_type_node_id 是零填補的階層路徑字串
        // （'06'、'0601'、'060102'），所以 handler 對它不做 (int) 轉型。上面「只能登錄
        // 數值主鍵」的前提之所以能在這裡放行，是因為 D7 的先決條件成立——該欄與
        // c_parent_id 都在 VariantReplaceScope 的排除清單內（它們是跨表 join 的代碼鍵），
        // 替換永遠不會動到主鍵，於是「兩形並存查重」的問題不存在。handler 會 fail-closed
        // 地重新驗證這件事（文本主鍵若在替換範圍內回 500），不是靠這段註解。
        //
        // 主鍵不可自動配發：路徑字串的「下一個」沒有意義，且新節點的 id 必須與它在樹中
        // 的位置一致（由錄入者決定）。
        'OFFICE_TYPE_TREE' => [
            'resource' => 'office-type-tree',
            'aliases' => ['office-type-tree', 'office_type_tree', 'officetypetree'],
            'table' => 'OFFICE_TYPE_TREE',
            'display_name' => '官職類型層級樹',
            'key_columns' => ['c_office_type_node_id'],
            'auto_assign_id' => false,
            'allowed_fields' => ['c_office_type_desc', 'c_office_type_desc_chn', 'c_parent_id'],
            // 自參照樹的「上層」欄位：handler 據此擋掉成環的修改（自己當自己的父節點
            // 滿足外鍵，資料庫擋不住；成環之後前綴走訪與往上找根的迴圈都會壞掉）。
            'tree_parent_column' => 'c_parent_id',
        ],
        // 地名隸屬關係：四欄複合主鍵（地名、上級地名、起訖年）全部由呼叫端給定——
        // 沒有 auto_assign 的餘地，也不該有：換上級或換年段就是另一筆記錄。
        'ADDR_BELONGS_DATA' => [
            'resource' => 'addr-belongs-data',
            'aliases' => ['addr-belongs-data', 'addr_belongs_data', 'addr-belongs', 'addr_belongs'],
            'table' => 'ADDR_BELONGS_DATA',
            'display_name' => '地址隸屬關係',
            'key_columns' => ['c_addr_id', 'c_belongs_to', 'c_firstyear', 'c_lastyear'],
            'auto_assign_id' => false,
            'allowed_fields' => ['c_source', 'c_pages', 'c_notes'],
            'integer_fields' => ['c_source'],
        ],
        // 入仕途徑代碼（docs/ENTRY_CODES_V2_WRITE_PLAN.md）。原本只能走 /codes UI 新增，
        // 機器化錄入新的入仕途徑時無 token 入口。被 ENTRY_DATA 與 ENTRY_CODE_TYPE_REL
        // 以外鍵引用，刪除仍停用。別名刻意避開 entry／entries／entry_data（人物子資源 ENTRY_DATA）。
        // 與 ADMIN_CAT_CODES 一樣沒有稽核欄、刻意不補。
        'ENTRY_CODES' => [
            'resource' => 'entry-codes',
            'aliases' => ['entry-codes', 'entry_codes', 'entrycodes'],
            'table' => 'ENTRY_CODES',
            'display_name' => '入仕途徑代碼',
            'key_columns' => ['c_entry_code'],
            'auto_assign_id' => true,
            'allowed_fields' => ['c_entry_desc', 'c_entry_desc_chn'],
            // 兩欄皆 NOT NULL DEFAULT ''：送 null 擋在 422。注意 JSON 請求的 '' 會先被全域
            // middleware ConvertEmptyStringsToNull 轉成 null，所以送 '' 同樣 422；
            // 只有「整個不送」才會吃預設值 ''。經 API 無法把名稱清空。
            'not_null_fields' => ['c_entry_desc', 'c_entry_desc_chn'],
        ],
        // 入仕途徑↔入仕類型關聯（docs/ENTRY_CODE_TYPE_REL_V2_WRITE_PLAN.md）。純關聯表：
        // 兩欄複合主鍵、沒有任何非主鍵欄，所以 allowed_fields 為空、不開 update（改鍵＝刪＋建）。
        // c_entry_type 是**文本主鍵**（'08' 帶前導零，絕不轉 int）；它在 VariantReplaceScope
        // 的排除清單內（跨表 join 鍵），符合本檔頭的文本主鍵前提。
        // 別名刻意避開 entry／entries／entry_data（人物子資源）與 entry-codes 的別名。
        'ENTRY_CODE_TYPE_REL' => [
            'resource' => 'entry-code-type-rel',
            'aliases' => ['entry-code-type-rel', 'entry_code_type_rel', 'entrycodetyperel'],
            'table' => 'ENTRY_CODE_TYPE_REL',
            'display_name' => '入仕途徑與類型關聯',
            'key_columns' => ['c_entry_code', 'c_entry_type'],
            'auto_assign_id' => false,
            'allowed_fields' => [],
            'key_references' => [
                'c_entry_code' => ['table' => 'ENTRY_CODES', 'column' => 'c_entry_code'],
                'c_entry_type' => ['table' => 'ENTRY_TYPES', 'column' => 'c_entry_type'],
            ],
            // 唯一開放刪除的代碼表：全庫沒有任何外鍵引用本表（由
            // CodeTableWriteConfigDriftTest::tables_open_for_delete_are_not_referenced_by_any_foreign_key() 鎖住），刪一列不會牽動任何其他列，
            // 而掛錯的關聯必須能撤掉。其他代碼表的刪除維持 403。
            'allow_delete' => true,
        ],
        // 社會機構類型（docs/SOCIAL_INST_TYPES_BIOG_INST_CODES_V2_WRITE_PLAN.md）。扁平字典，
        // 被 SOCIAL_INSTITUTION_CODES.c_inst_type_code 以外鍵引用，刪除仍停用。
        // 別名刻意避開 social-institution（實體聚合）與人物子資源 BIOG_INST_DATA 的
        // social_institutions／socialinstitution／social_institution／biog_inst_data。
        // 主鍵 smallint：項目組會明確指定代碼；未給時 max+1。無稽核欄、刻意不補。
        'SOCIAL_INSTITUTION_TYPES' => [
            'resource' => 'social-institution-types',
            'aliases' => ['social-institution-types', 'social_institution_types', 'socialinstitutiontypes'],
            'table' => 'SOCIAL_INSTITUTION_TYPES',
            'display_name' => '社會機構類型',
            'key_columns' => ['c_inst_type_code'],
            'auto_assign_id' => true,
            'allowed_fields' => ['c_inst_type_py', 'c_inst_type_hz'],
            // 名稱欄沒有唯一鍵；兩欄**都**是社會機構匯入「類型標籤→代碼」的精確比對鍵
            // （SocialInstituteImportService::typeMapAndCodes() 以 hz 與 py 建 VariantLabelMap），
            // 同名兩列會在對照表裡碰撞、後建的那個代碼永遠對不到，所以兩欄都查。
            'duplicate_label_fields' => ['c_inst_type_hz', 'c_inst_type_py'],
        ],
        // 人物與社會機構關係角色（同上計畫）。被 BIOG_INST_DATA.c_bi_role_code 以外鍵引用，
        // 刪除仍停用。別名避開的對象同上。c_bi_role_chn 可用「/」分多個詞，整串是一個值。
        'BIOG_INST_CODES' => [
            'resource' => 'biog-inst-codes',
            'aliases' => ['biog-inst-codes', 'biog_inst_codes', 'bioginstcodes'],
            'table' => 'BIOG_INST_CODES',
            'display_name' => '人物與社會機構關係角色',
            'key_columns' => ['c_bi_role_code'],
            'auto_assign_id' => true,
            'allowed_fields' => ['c_bi_role_desc', 'c_bi_role_chn', 'c_notes'],
            'duplicate_label_fields' => ['c_bi_role_chn'],
        ],
    ],
];
