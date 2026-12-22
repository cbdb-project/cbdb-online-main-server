<?php

/**
 * Code／lookup 表受審計更新 API 的表定義（CODE_TABLE_MUTATION_API_PLAN.md）。
 *
 * 單一 config 驅動 {@see \App\Services\Mutations\ConfigCodeTableMutationHandler}——毋須為每張表寫子類。
 * 每筆定義：
 *   - resource：回應與提案 meta 使用的正規名（須含於 aliases）。
 *   - table：實際資料表名（＝ audit_log／operations 的 table、CompositePrimaryKey::SCHEMAS 鍵、
 *     OperationsController::resourceKeyColumns() 鍵——三處主鍵登錄必須一致）。
 *   - aliases：/api/v2/mutate 的 resource 字串接受值（勿與既有人物子資源 resource 撞名）。
 *   - display_name：提案 meta 顯示名。
 *   - key_columns：主鍵欄（順序須與 CompositePrimaryKey::SCHEMAS 完全一致；基底有 500 防呆）。
 *   - allowed_fields：允許更新的欄位白名單（Phase B 首要為拼音／羅馬字欄，見 §D-6 Tier 登錄表）。
 *   - tier1_fields：保存時**後端靜默** v→ü 歸一化的欄（定義上即漢語拼音、無西文）。
 *   - tier2_fields：**可能含西文**的混合欄——後端**不**靜默轉（由前端 altname 式彈窗讓使用者決定，
 *     見 CodesController::codeTableTier2Fields()）。
 *     兩個 tier 只涵蓋**拼音／羅馬字**欄，且 tier1_fields ∪ tier2_fields ⊆ allowed_fields。
 *     早期各表的 allowed_fields 清一色是拼音欄，兩者恰好相等；自 ADDR_CODES 開放整列編輯後
 *     不再成立——中文名、年份、座標、註記與 v→ü 無關，**不可**為了湊相等而塞進 tier2
 *     （那會讓 /codes 編輯器對它們也彈 ü 轉換視窗、也會被 cbdb:migrate-code-pinyin-v --tier=tier2 掃到）。
 *     依 §D-6 Tier 登錄表（實測定案）。
 *   - integer_fields（可選，預設無）：allowed_fields 中允許以整數值更新的欄（見
 *     AbstractCodeTableMutationHandler::validateFields()）。預設所有欄一律要求 string|null；
 *     只有非拼音／文字的整數旗標欄（如 char_variant_map.c_strict_excluded）才需要登記，
 *     且僅登記該欄本身——不影響同一張表或其他表未登記欄位仍要求 string|null 的既有行為。
 *   - float_fields（可選）：允許以數值（int|float）更新的欄，用於 double 欄（經緯度）。
 *   - long_text_fields（可選）：實際型別為 text／longtext 的欄，不套預設的 255 長度上限。
 *   - not_null_fields（可選）：資料庫 NOT NULL 的欄；送 null 一律 422。不登記的話
 *     送 null 會變成資料庫層 1048 例外（500）。**數值型**的 NOT NULL 欄另外拒絕空字串
 *     （`''` 進不了 smallint）；**文字型**的 NOT NULL 欄允許空字串——那些欄多半是
 *     `NOT NULL DEFAULT ''`，`''` 正是它們「清空」的合法寫法。
 *     登記完整性由 tests/Feature/CodeTableWriteConfigDriftTest 對實際 schema 機械檢查。
 *     以上三者與 integer_fields 的判定本體與 create 端共用 {@see \App\Support\CodeTableFieldValidator}。
 *
 * 目前僅 update；c_personid 一律 0（code 表為全域代碼）。
 */

return [
    'tables' => [
        [
            'resource' => 'nianhao',
            'table' => 'NIAN_HAO',
            'aliases' => ['nianhao', 'nian_hao'],
            'display_name' => '年號',
            'key_columns' => ['c_nianhao_id'],
            'allowed_fields' => ['c_nianhao_pin'],
            'tier1_fields' => ['c_nianhao_pin'],
            'tier2_fields' => [],
        ],
        [
            'resource' => 'office_codes',
            'table' => 'OFFICE_CODES',
            'aliases' => ['office_codes', 'office_code'],
            'display_name' => '官職代碼',
            'key_columns' => ['c_office_id'],
            'allowed_fields' => ['c_office_pinyin', 'c_office_pinyin_alt'],
            'tier1_fields' => ['c_office_pinyin', 'c_office_pinyin_alt'],
            'tier2_fields' => [],
        ],
        [
            'resource' => 'dynasties',
            'table' => 'DYNASTIES',
            'aliases' => ['dynasties', 'dynasty'],
            'display_name' => '朝代',
            'key_columns' => ['c_dy'],
            'allowed_fields' => ['c_dynasty'],
            'tier1_fields' => [],
            'tier2_fields' => ['c_dynasty'],
        ],
        [
            'resource' => 'choronym_codes',
            'table' => 'CHORONYM_CODES',
            'aliases' => ['choronym_codes', 'choronym_code', 'choronym'],
            'display_name' => '郡望代碼',
            'key_columns' => ['c_choronym_code'],
            'allowed_fields' => ['c_choronym_desc'],
            'tier1_fields' => [],
            'tier2_fields' => ['c_choronym_desc'],
        ],
        [
            'resource' => 'ethnicity_tribe_codes',
            'table' => 'ETHNICITY_TRIBE_CODES',
            'aliases' => ['ethnicity_tribe_codes', 'ethnicity', 'ethnicity_tribe'],
            'display_name' => '民族部族代碼',
            'key_columns' => ['c_ethnicity_code'],
            'allowed_fields' => ['c_name', 'c_romanized', 'c_surname'],
            'tier1_fields' => ['c_name'],
            'tier2_fields' => ['c_romanized', 'c_surname'],
        ],
        [
            'resource' => 'text_codes',
            'table' => 'TEXT_CODES',
            'aliases' => ['text_codes'],
            'display_name' => '文獻代碼',
            'key_columns' => ['c_textid'],
            'allowed_fields' => ['c_title'],
            'tier1_fields' => ['c_title'],
            'tier2_fields' => [],
        ],
        [
            'resource' => 'text_instance_data',
            'table' => 'TEXT_INSTANCE_DATA',
            'aliases' => [
                'text_instance_data', 'text_instance', 'text-instance-data', 'textinstancedata', 'text-instance',
            ],
            'display_name' => '文獻版本',
            'key_columns' => ['c_textid', 'c_text_edition_id', 'c_text_instance_id'],
            // 與 config/code_table_writes.php 的 create 白名單一致（CodeTableWriteConfigDriftTest 把關）。
            'allowed_fields' => [
                'c_instance_title_chn', 'c_instance_title', 'c_instance_title_trans',
                'c_part_of_instance', 'c_part_of_instance_notes',
                'c_pub_country', 'c_pub_dy', 'c_pub_year', 'c_pub_nh_code', 'c_pub_nh_year',
                'c_pub_range_code', 'c_pub_loc', 'c_publisher', 'c_print', 'c_pub_notes',
                'c_source', 'c_pages', 'c_extant', 'c_url_api', 'c_url_homepage',
                'c_notes', 'c_number', 'c_counter', 'c_title_alt_chn',
            ],
            // 只有 c_instance_title 登記為拼音歸一欄（沿用既有行為）；c_publisher 沿用 tier2；
            // 其餘欄位與 v→ü 無關，兩個 tier 都不列。
            'tier1_fields' => ['c_instance_title'],
            'tier2_fields' => ['c_pub_year', 'c_publisher'],
            'integer_fields' => [
                'c_part_of_instance', 'c_pub_country', 'c_pub_dy', 'c_pub_year',
                'c_pub_nh_code', 'c_pub_nh_year', 'c_pub_range_code', 'c_source', 'c_extant',
            ],
            'long_text_fields' => ['c_notes'],
        ],
        [
            'resource' => 'text_biblcat_codes',
            'table' => 'TEXT_BIBLCAT_CODES',
            'aliases' => ['text_biblcat_codes', 'text_biblcat'],
            'display_name' => '文獻分類代碼',
            'key_columns' => ['c_text_cat_code'],
            'allowed_fields' => ['c_text_cat_pinyin'],
            'tier1_fields' => ['c_text_cat_pinyin'],
            'tier2_fields' => [],
            // NOT NULL DEFAULT ''：送 null 會是 1048（500）；要清空請送空字串。
            'not_null_fields' => ['c_text_cat_pinyin'],
        ],
        [
            'resource' => 'ganzhi_codes',
            'table' => 'GANZHI_CODES',
            'aliases' => ['ganzhi_codes', 'ganzhi'],
            'display_name' => '干支代碼',
            'key_columns' => ['c_ganzhi_code'],
            'allowed_fields' => ['c_ganzhi_py'],
            'tier1_fields' => ['c_ganzhi_py'],
            'tier2_fields' => [],
            // NOT NULL DEFAULT ''：送 null 會是 1048（500）；要清空請送空字串。
            'not_null_fields' => ['c_ganzhi_py'],
        ],
        [
            'resource' => 'social_institution_name_codes',
            'table' => 'SOCIAL_INSTITUTION_NAME_CODES',
            'aliases' => ['social_institution_name_codes'],
            'display_name' => '社會機構名稱代碼',
            'key_columns' => ['c_inst_name_code'],
            'allowed_fields' => ['c_inst_name_py'],
            'tier1_fields' => ['c_inst_name_py'],
            'tier2_fields' => [],
            // NOT NULL DEFAULT ''：送 null 會是 1048（500）；要清空請送空字串。
            'not_null_fields' => ['c_inst_name_py'],
        ],
        [
            // 可經 /api/v2/create 新增（config/code_table_writes.php），白名單與別名兩端一致
            // （docs/SOCIAL_INST_TYPES_BIOG_INST_CODES_V2_WRITE_PLAN.md）。resource 維持既有的
            // social_institution_types，不打斷既有提案 meta。
            'resource' => 'social_institution_types',
            'table' => 'SOCIAL_INSTITUTION_TYPES',
            'aliases' => ['social_institution_types', 'social-institution-types', 'socialinstitutiontypes'],
            'display_name' => '社會機構類型',
            'key_columns' => ['c_inst_type_code'],
            'allowed_fields' => ['c_inst_type_py', 'c_inst_type_hz'],
            // c_inst_type_py 實際存的是英文（帶拼音括注），不是純拼音：原本列在 Tier 1 會讓
            // 英文詞被靜默 v→ü。改列 Tier 2（混合欄，後端不轉、/codes 編輯器彈窗）。
            'tier1_fields' => [],
            'tier2_fields' => ['c_inst_type_py'],
        ],
        [
            // 人物與社會機構關係角色（同上計畫）。可經 /api/v2/create 新增，update 收同一組欄位。
            'resource' => 'biog_inst_codes',
            'table' => 'BIOG_INST_CODES',
            'aliases' => ['biog_inst_codes', 'biog-inst-codes', 'bioginstcodes'],
            'display_name' => '人物與社會機構關係角色',
            'key_columns' => ['c_bi_role_code'],
            'allowed_fields' => ['c_bi_role_desc', 'c_bi_role_chn', 'c_notes'],
            // c_bi_role_desc 是英文（帶拼音括注）→ Tier 2 混合欄；中文名與註記不是拼音欄。
            'tier1_fields' => [],
            'tier2_fields' => ['c_bi_role_desc'],
        ],
        [
            'resource' => 'admin_cat_codes',
            'table' => 'ADMIN_CAT_CODES',
            'aliases' => ['admin_cat_codes', 'admin_cat', 'admin-cat-codes', 'admin-cat'],
            'display_name' => '行政類別代碼',
            'key_columns' => ['c_admin_cat_code'],
            // 本表可經 /api/v2/create 新增（config/code_table_writes.php），所以 update 端
            // 收得下同一組欄位——只開拼音欄會讓「新增時填得進去、之後改不了」
            // （CodeTableWriteConfigDriftTest 會機械檢查兩端一致）。
            'allowed_fields' => ['c_admin_cat_py', 'c_admin_cat_hz', 'c_admin_cat_trans', 'c_notes'],
            'tier1_fields' => ['c_admin_cat_py'],
            // c_admin_cat_hz 是漢字、c_admin_cat_trans 是英譯、c_notes 是註記，
            // 都不是拼音欄，兩個 tier 都不列（列進 tier2 會讓 /codes 編輯器對它們彈 ü 轉換視窗）。
            'tier2_fields' => [],
            'long_text_fields' => ['c_notes'],
        ],
        [
            // 官職類型層級樹。主鍵是文本（階層路徑字串），不在 update 白名單內
            // ——改主鍵等於把節點搬到樹的另一個位置，須另行新增／刪除。
            'resource' => 'office_type_tree',
            'table' => 'OFFICE_TYPE_TREE',
            'aliases' => ['office-type-tree', 'office_type_tree', 'officetypetree'],
            'display_name' => '官職類型層級樹',
            'key_columns' => ['c_office_type_node_id'],
            'allowed_fields' => ['c_office_type_desc', 'c_office_type_desc_chn', 'c_parent_id'],
            // 中英文說明與上層節點都不是拼音欄，兩個 tier 皆空。
            'tier1_fields' => [],
            'tier2_fields' => [],
            'tree_parent_column' => 'c_parent_id',
        ],
        [
            'resource' => 'addr_codes',
            'table' => 'ADDR_CODES',
            'aliases' => ['addr_codes', 'addr-codes', 'addrcodes'],
            'display_name' => '地址代碼',
            'key_columns' => ['c_addr_id'],
            // 地名表可經 /api/v2/create 新增（config/code_table_writes.php），所以 update
            // 端也必須收得下同一組欄位——只開 c_name 會讓「新增時填得進去、之後改不了」。
            // 主鍵 c_addr_id 不在此列（改主鍵＝換一筆地名，須另行新增／刪除）。
            'allowed_fields' => [
                'c_name', 'c_name_chn', 'c_alt_names',
                'c_firstyear', 'c_lastyear',
                'c_admin_type', 'c_admin_cat_code',
                'x_coord', 'y_coord', 'CHGIS_PT_ID',
                'c_notes',
            ],
            // tier 只涵蓋拼音／羅馬字欄：本表僅 c_name 一欄（Tier 2＝可能含西文，後端不轉、
            // 由前端彈窗讓使用者決定）。其餘欄位（中文名、年份、座標、註記）與 v→ü 無關，
            // 兩個 tier 都不列——列進 tier2 會讓 /codes 編輯器對它們也彈 ü 轉換視窗。
            'tier1_fields' => [],
            'tier2_fields' => ['c_name'],
            'integer_fields' => ['c_firstyear', 'c_lastyear', 'c_admin_cat_code', 'CHGIS_PT_ID'],
            'float_fields' => ['x_coord', 'y_coord'],
            // c_notes 是 longtext，不套基底的 255 上限。
            'long_text_fields' => ['c_notes'],
            // c_admin_cat_code：NOT NULL DEFAULT 0 且帶 FK → ADMIN_CAT_CODES；
            // 送 null 會是資料庫層 1048（500）而不是 422。
            'not_null_fields' => ['c_admin_cat_code'],
        ],
        [
            // 地名隸屬關係（某地名在某年段隸屬於哪個上級地名）。四欄複合主鍵全是數值欄，
            // 主鍵不可經 update 更動——改隸屬對象或年段等於換一筆記錄，走 create + delete。
            'resource' => 'addr_belongs_data',
            'table' => 'ADDR_BELONGS_DATA',
            'aliases' => ['addr_belongs_data', 'addr-belongs-data', 'addr_belongs', 'addr-belongs'],
            'display_name' => '地址隸屬關係',
            'key_columns' => ['c_addr_id', 'c_belongs_to', 'c_firstyear', 'c_lastyear'],
            'allowed_fields' => ['c_source', 'c_pages', 'c_notes'],
            // 出處、頁碼、註記都不是拼音欄，兩個 tier 皆空。
            'tier1_fields' => [],
            'tier2_fields' => [],
            // c_source 是 FK → TEXT_CODES.c_textid（可為 null＝未註明出處）。
            'integer_fields' => ['c_source'],
        ],
        [
            // 入仕途徑代碼（docs/ENTRY_CODES_V2_WRITE_PLAN.md）。可經 /api/v2/create 新增，
            // update 端收同一組欄位。主鍵 c_entry_code 不在白名單內。
            'resource' => 'entry_codes',
            'table' => 'ENTRY_CODES',
            'aliases' => ['entry_codes', 'entry-codes', 'entrycodes'],
            'display_name' => '入仕途徑代碼',
            'key_columns' => ['c_entry_code'],
            'allowed_fields' => ['c_entry_desc', 'c_entry_desc_chn'],
            // c_entry_desc 是英文描述、不是漢語拼音，本表從未列入 §D-6 Tier 登錄表；
            // 兩個 tier 皆空（列進 tier2 會讓 /codes 編輯器對它彈 ü 轉換視窗）。
            'tier1_fields' => [],
            'tier2_fields' => [],
            // NOT NULL DEFAULT ''：送 null 在欄位校驗就回 422（不登記的話會落到資料庫層，
            // 由 handler 兜底轉成 not_null_violation）。JSON 請求的 '' 會先被全域 middleware
            // ConvertEmptyStringsToNull 轉成 null，所以經 API 無法把名稱清空。
            'not_null_fields' => ['c_entry_desc', 'c_entry_desc_chn'],
        ],
        [
            'resource' => 'char_variant_map',
            'table' => 'char_variant_map',
            'aliases' => ['char_variant_map', 'char-variant-map', 'charvariantmap'],
            'display_name' => '異體字落地替換對照',
            'key_columns' => ['id'],
            'allowed_fields' => ['c_variant_char', 'c_reference_char', 'c_strict_excluded', 'c_notes'],
            'tier1_fields' => [],
            'tier2_fields' => ['c_variant_char', 'c_reference_char', 'c_strict_excluded', 'c_notes'],
            // c_strict_excluded 是整數旗標欄（tinyint 0/1），非本檔其餘表清一色的拼音／文字欄；
            // AbstractCodeTableMutationHandler::validateFields() 預設只接受 string|null，
            // 這裡明確登記允許整數，且僅限這一欄——不影響本檔其他表仍要求 string|null 的既有行為。
            'integer_fields' => ['c_strict_excluded'],
            // NOT NULL：送 null 不擋的話是資料庫層 1048（500）而不是 422。
            'not_null_fields' => ['c_variant_char', 'c_reference_char', 'c_strict_excluded'],
        ],
    ],
];
