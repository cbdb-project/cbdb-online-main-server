# 社會機構類型／人物與社會機構關係角色代碼表 v2 寫入計畫

> 狀態：**已實作（§D 為權威）**
> 分支：`feature/code-table-create-inst-types-biog-inst-codes`
> 關聯：[入仕途徑代碼表 v2 寫入計畫](./ENTRY_CODES_V2_WRITE_PLAN.md)（樣板，commit 407a4e02）、
> [代碼表受審計寫入 API 建設計畫](./CODE_TABLE_MUTATION_API_PLAN.md)、API.md §13.1／§13.2／§13.3

## 0. 背景

項目組已定好一批新代碼（`SOCIAL_INSTITUTION_TYPES` 與 `BIOG_INST_CODES` 共 11 行，代碼 7–11、26–31），
要由 cbdb-inputter-agent 經 token API 寫入，以留下 operations／audit_log。本變更之前：

- `/api/v2/create` 不認這兩張表（501）。
- `SOCIAL_INSTITUTION_TYPES` 的 update 只開 `c_inst_type_py`；`BIOG_INST_CODES` 完全沒有 update。
- 讀取：`BIOG_INST_CODES` 只有 `/api/select/birole`（全量清單）；`SOCIAL_INSTITUTION_TYPES` 沒有公開讀取端點；
  兩者都沒有 `/api/v2/get` 定義。

**不用 migration／seeder 插入資料**——資料由下游經 API 寫入。

## §D. 決策定案

- **D-1 範圍：create（只支援 direct）＋ update（direct／proposal），delete 維持停用（403）。**
  `BIOG_INST_DATA.c_bi_role_code` 與 `SOCIAL_INSTITUTION_CODES.c_inst_type_code` 以外鍵引用這兩張表。
- **D-2 主鍵（皆 smallint）：呼叫端明確指定時照用、撞號 409；未給時 `max(0, 最大碼)+1`。**
  沿用 `CodeTableCreateHandler` 既有語義與值域守衛（`out_of_range`、`auto_assign_exhausted`），不另寫。
- **D-3 白名單**：
  - `SOCIAL_INSTITUTION_TYPES`：`c_inst_type_py`、`c_inst_type_hz`（create 與 update 一致；update 原本只有前者）。
  - `BIOG_INST_CODES`：`c_bi_role_desc`、`c_bi_role_chn`、`c_notes`。
  五個文字欄（含 `c_notes`）都是 `varchar(255) NULL`，沿用預設 `string|null ≤255`，不登記任何型別 registry。
- **D-4 拼音 Tier：`c_inst_type_py` 由 Tier 1 改為 Tier 2；`c_bi_role_desc` 登記 Tier 2。**
  兩欄存的是**英文（帶拼音括注）**，不是純拼音——Tier 1 的靜默 v→ü 會改壞英文詞。依 config 定義，
  「可能含西文的混合欄」就是 Tier 2：後端**不**靜默轉，`/codes` 編輯器以彈窗讓使用者決定。
  `c_inst_type_hz`／`c_bi_role_chn`／`c_notes` 不是拼音欄，兩個 tier 都不列。
  ⚠️ 這改變了 `c_inst_type_py` 的既有行為（update 不再靜默 v→ü、`cbdb:migrate-code-pinyin-v --tier=tier1`
  不再掃它），是本次刻意的修正，CHANGELOG 記錄。
- **D-5 別名**：
  - `social-institution-types`、`social_institution_types`、`socialinstitutiontypes`（create、update、get 三處一致；
    update 的 resource 名維持既有的 `social_institution_types`，不打斷既有提案 meta）。
  - `biog-inst-codes`、`biog_inst_codes`、`bioginstcodes`。
  - 不得與人物子資源 `BIOG_INST_DATA`（`social_institutions`／`socialinstitution`／`social_institution`／
    `biog_inst_data`）或實體聚合 `social-institution` 撞名；測試逐一斷言。
- **D-6 名稱查重（create 限定）**：config 新增可選鍵 `duplicate_label_fields`
  （`SOCIAL_INSTITUTION_TYPES` → `c_inst_type_hz`、`c_inst_type_py`——兩欄都是社會機構匯入的類型標籤鍵，PR #1411 Sourcery review 後補上 py；`BIOG_INST_CODES` → `c_bi_role_chn`）。
  create 時若既有列在**異體字歸一後**與本次落庫值相同 → 409
  `changes.<欄>: ["duplicate_of:<主鍵查詢字串>"]`，不寫入。
  - 比對用 `VariantLabelMap::normalizeLabel()` 歸一**兩側**（AGENTS §1.3「兩形並存」）——與
    `SocialInstituteImportService` 的「標籤→代碼」對照用同一個歸一，查重通過的列在同一欄的對照表裡就不會碰撞。
  - 在交易內以 `lockForUpdate()` 讀全表比對（兩張表都是幾十列的字典），與 INSERT 同一交易，
    InnoDB 的 next-key lock 讓並發的同名新增序列化，不留 TOCTOU。
  - 空值／空白不查重（可為 NULL 的欄）。
  - **只做 create**：update 改名不查重（update 端是另一個基底與提案／核准重放路徑，擴充屬另一題）。
    API.md 註明。
- **D-7 主鍵三處登錄**：`CompositePrimaryKey::SCHEMAS`、`OperationsController::resourceKeyColumns()`
  加 `BIOG_INST_CODES`（`SOCIAL_INSTITUTION_TYPES` 已有）。
- **D-8 讀回：`MutationReadService` 新增兩個定義**（`person_id_column` 為 null），別名同 D-5。
  新增 `strict_keys` 旗標：數值主鍵只收整數或純數字字串（否則 MariaDB 會把 `'7abc'` 當 7 比較），
  與既有「登記 text_key_columns 即嚴格」同一段邏輯，不改其他資源的既有寬鬆行為。
- **D-9 新類型立即可見**：
  - `SocialInstitutionEntityController::typeOptions()`、`AdminBatchLoadSocialInstitutesController::getTypeMap()`
    每次請求直接查表，無快取。
  - `SocialInstituteImportService::typeMapAndCodes()` 有**實例級 memo**；`MutationHandlerRegistry`
    在一次請求內共用同一組 handler，所以同一個 `batch_mutate` 裡「先建 social-institution、再建類型、
    再建用新類型的 social-institution」時，第三項會讀到舊 memo 而判 `invalid`。
    修法：`SocialInstitutionAggregateDefinition::validate()` 開頭清掉 memo（`forgetLookupMemos()`）；
    memo 原本的用途（同一次校驗內 typeMap()／typeCodes() 共用一次查詢）不受影響。
  - 人物編輯器的角色下拉（`CodeAutocomplete` model=birole）有**瀏覽器端模組級快取**：已開著的頁面要
    重新整理才看得到新角色。伺服器端不需重啟或清快取。API.md 註明。
- **D-10 異體字落地替換**：兩表已在 `config/codes.php`，`VariantReplaceScope` 視為已知表，四個文字欄
  lenient 替換、由 `CodeTableCreateHandler`／`AbstractCodeTableMutationHandler` 自動生效。
  替換是逐字元（單一 codepoint）對照，加上 NFC；「/」與「、」都不在對照表、NFC 下不變，不會被改動。
  `VariantLabelMap` 把整個欄值當成**一個**標籤（不切分），所以「書院、精舍」是一個鍵，不會被拆。
  測試釘住這兩點。
- **D-11 無稽核欄、無座標欄**：比照 ADMIN_CAT_CODES／ENTRY_CODES 不補稽核欄；不涉 §1.4。

## 1. Todo list

### 環節 1：後端登錄＋查重＋讀回＋測試
- [x] `config/code_table_writes.php` 新增兩表（D-1～D-3、D-5、D-6）
- [x] `config/code_table_mutations.php`：`SOCIAL_INSTITUTION_TYPES` 擴白名單／別名、tier 改 tier2；新增 `BIOG_INST_CODES`
- [x] `CompositePrimaryKey::SCHEMAS`、`OperationsController::resourceKeyColumns()` 登錄 `BIOG_INST_CODES`
- [x] `CodeTableCreateHandler`：`duplicate_label_fields` 查重（D-6）＋ `DuplicateCodeLabelException`
- [x] `MutationReadService`／`MutationController::get()`：兩表定義＋`strict_keys`（D-8）
- [x] `SocialInstituteImportService::forgetLookupMemos()`，`SocialInstitutionAggregateDefinition::validate()` 呼叫（D-9）
- [x] `CodeTableWriteConfigDriftTest`：`duplicate_label_fields ⊆ allowed_fields` 護欄
- [x] Feature tests：create 成功（指定碼／自動配發）、撞號 409、未知欄位 422、delete 403、update 白名單、
      別名不撞人物子資源、查重 409（含異體字兩形）、分隔符不被改、tier、get 200／404／strict、
      batch 內新類型立即可用
- [x] review agent → codex review 至無嚴重 issue（review：無 critical／major；409 訊息去掉重複欄名；文件類 minor 併入環節 2。codex：唯一 major「無名稱時並發配號撞號」經查為既有行為，唯一鍵兜底回 409 並已文件化，不改）

### 環節 2：文檔
- [x] `API.md` §13 總表、§13.1、§13.2（八→十張）、§13.3、get 支援清單、查重與快取說明
- [x] `CHANGELOG.md`
- [x] review agent → codex review 至無嚴重 issue（review：補 §13.1 漏列的 biog_inst_codes、§13.1 註明 update 不查重、409 優先順序、計數與 CHANGELOG 格式；codex：get 主鍵可帶負號的措辭）

### 收尾
- [x] 全套 `phpunit`（3616 綠、1 skip 為既有）、`php-cs-fixer`
- [ ] commit → PR → 等 CI → rebase merge
