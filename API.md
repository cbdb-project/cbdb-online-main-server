# API v2

v1 與 v2 並行提供，兩者目前同時可用。本文件分兩部分：**上半部**為 v2（`/api/v2/...`，回傳 `ok` + `data` 或 `ok` + `result` 結構）；**下半部**「舊版 API 文檔」為 v1 舊版端口（`/api/...`，如 `post_list`）。以下先介紹 v2。

v2 分成兩類端點：

- **讀取端點**：`GET /api/v2/persons`、`GET /api/v2/operations` 等，使用 `page` / `per_page` 分頁參數，回傳 `ok` + `data` + `pagination`。
- **寫入端點**：`POST /api/v2/create`、`/api/v2/mutate`、`/api/v2/delete`、`/api/v2/batch_mutate` 等，回傳 `ok` + `resource` + `mode` + `operation` + `result`。寫入一律需要認證，並依帳號角色決定是「直接寫入」還是「提交提案待審核」。

基底 URL：`https://input.cbdb.fas.harvard.edu`

### 章節導覽

| 章節 | 端點 | 用途 |
| ------ | ------ | ------ |
| 一、通用約定 | — | 認證、限流、CSRF、輸入正規化、回應與錯誤格式 |
| 二、人物清單 | `GET /api/v2/persons` | 全量／增量同步人物 ID 與修改時間 |
| 三、操作記錄清單 | `GET /api/v2/operations` | 查詢操作記錄與提案（含審核狀態） |
| 四、寫入 API 總覽 | — | direct／proposal 兩種模式、請求信封、資源一覽、錯誤碼 |
| 五、讀取單列 | `GET|POST /api/v2/get` | 依複合主鍵讀回單列，供編輯前取原值 |
| 六、新增記錄 | `POST /api/v2/create` | 新增一列 |
| 七、修改記錄 | `POST /api/v2/mutate` | 修改一列（PATCH 語義） |
| 八、刪除記錄 | `POST /api/v2/delete` | 刪除一列 |
| 九、各資源欄位參考 | — | 逐資源的主鍵、可寫欄位白名單與特殊規則 |
| 十、批次寫入 | `POST /api/v2/batch_mutate` | 一個請求送多筆變更 |
| 十一、提案重新提交 | `POST /api/v2/proposals/{id}/resubmit` | 修改自己已送出的提案（站內限定） |
| 十二、社會關係與親屬的互逆鏡像 | `POST /api/v2/relationship/opposite-edges` | 雙向關係的連帶寫入、衝突與復原 |
| 十三、代碼表與複合實體寫入 | — | 代碼表更新／新增、office 與 social-institution 聚合 |
| 十四、其他開放端點 | 見該章 | 著作查詢、帳號與 token、代碼選單、AI 輔助、MCP、人物頁 API |
| 十五、OIDC Provider（實驗性，預設關閉） | `GET /oauth/authorize`、`POST /oauth/token`、`GET /.well-known/openid-configuration`、`GET /oauth/jwks` | 把本專案的後台登入提供給其他專案（授權碼 + PKCE，回傳 id_token；含 discovery 與 JWKS） |

---

## 一、通用約定

### 1.1 認證方式

公開（不需認證）的 v2 端點只有四個：`GET /api/v2/persons`、`GET /api/v2/operations`、`GET /api/v2/texts`、`GET /api/v2/texts/{textId}`。其餘 v2 端點都需要認證。支援兩種憑證：

| 方式 | 用法 | 適用對象 |
| ------ | ------ | ------ |
| Bearer Token | `Authorization: Bearer <token>` | 外部程式、腳本、其他伺服器 |
| Session Cookie | 瀏覽器登入後自動帶上 | 站內前端頁面 |

Bearer Token 的取得：登入網站後於個人資料頁的「API Token」區塊簽發（後端為 `POST /api-tokens`，該端點本身需要 session 登入，無法只靠 token 取得新 token）。Token 明文**只在建立當次回傳**，之後無法再查看。

關於 token 能力（abilities）：目前唯一可簽發的能力是 `mcp:read`（通配 `*` 已停用），而 v2 端點**不檢查 abilities**，因此任何有效且帳號啟用的 token 都能呼叫 v2 讀寫端點；abilities 只影響 `/api/mcp`。

Token 有效期：建立時可指定 `expires_in`（1～3650 天），未指定即**永不過期**。管理員停用帳號時會連帶撤銷該帳號所有 token，之後呼叫會收到 401（而非 403）。持有 token 者可用 `GET /api/user`（帶 Bearer）取得自己的帳號資料，其中的 `id` 就是追蹤提案時 `GET /api/v2/operations?editor=` 要用的 user_id。

認證失敗的回應：

| 情況 | HTTP | message |
| ------ | ------ | ------ |
| 未帶任何憑證就呼叫需登入端點 | 401 | `Unauthenticated.` |
| 帶了 Bearer 但 token 無效／已過期／已撤銷 | 401 | `Invalid API token.` |
| Token 有效但帳號未啟用或已停用 | 403 | `帳號未啟用或已停用。` |
| 帳號啟用但無此操作權限 | 403 | `該使用者沒有權限，請聯繫管理員` |

**注意（外部客戶端請勿帶 `Origin` / `Referer`）**：v2 端點掛的是「可選認證」中間件，它先用 Sanctum 的 `EnsureFrontendRequestsAreStateful::fromFrontend()` 判斷請求是否來自站內前端——若 `Origin` 或 `Referer` 命中 `SANCTUM_STATEFUL_DOMAINS`，就只認 Session Cookie 而**忽略 Bearer Token**，結果會是 401。伺服器端呼叫時不要偽造這兩個標頭即可。

**注意（瀏覽器跨域無法帶 Bearer）**：全站 CORS 回應的 `Access-Control-Allow-Headers` 未包含 `Authorization`，且 `Access-Control-Allow-Credentials` 為 `false`。因此跨網域的瀏覽器 JS 無法帶憑證呼叫本 API，請改由伺服器端程式呼叫。

### 1.2 CSRF

寫入端點掛在 `web` 中間件群組，因此會經過 CSRF 驗證。下列端點已列入豁免清單，外部程式可直接呼叫：

`/api/v2/create`、`/api/v2/mutate`、`/api/v2/delete`、`/api/v2/batch_mutate`、`/api/v2/get`

**未**列入豁免的寫入端點只有兩個——`/api/v2/proposals/{operation}/resubmit` 與 `/api/v2/relationship/opposite-edges`。它們需要 `X-CSRF-TOKEN`（或 `_token`）與對應 session，實務上只有站內前端能呼叫；外部 Bearer 客戶端會收到 **419**（`CSRF token mismatch`）。

這件事對外部提交者有實際後果：**「修改自己的提案」與「撤回自己的提案」目前都沒有 API**（撤回與核准都只有站內頁面流程）。特別是新增提案被駁回後，同一主鍵會被該筆 `rejected` 提案持續占用（見 4.2），此時重送 `create` 只會得到 409，唯一解法是請審核人在站內處理。**提交前請先確認內容正確**，並在 `meta.comment` 寫清楚依據，以降低被駁回的機率。

### 1.3 限流

| 端點群組 | 限流 |
| ------ | ------ |
| `api` 群組（`/api/v2/persons`、`/api/v2/operations`、`/api/v2/texts`、`/api/select/*`、舊版 `/api/...`）——**`/api/mcp` 除外** | 600 次／分鐘，超過回 **429** |
| `/api/mcp` | 自己的專屬額度（預設 120 次／分鐘），不受上面那條 600 約束，見 14.6 |
| `web` 群組（`/api/v2` 的 `mutate`、`create`、`delete`、`batch_mutate`、`get`、`proposals/{id}/resubmit`、`relationship/opposite-edges`） | **應用程式路由層未配置限流**；節流責任在呼叫方，見下方建議 |
| **所有端點**：帶了 `Authorization: Bearer …` 但**認證失敗**的請求 | 每個來源 IP 每分鐘 **60 次**（部署可調），超過後**在認證之前**就回 **429** |
| 未認證的表單端點：`POST /register`、`POST /password/email`、`POST /password/reset` | 每個來源 IP 每分鐘 **30／5／10 次**（部署可調），三條各有獨立額度 |
| `GET\|POST /api/operations/token`（拿密碼換長期 token） | 每個 email+IP **5 次／分鐘**、每個 IP **20 次／分鐘**（部署可調），超過回 **429** |

最後那一條是獨立的一道閘，語義與其他幾條不同，值得單獨說清楚：

- **只管「帶 Bearer token 的認證嘗試」。** 累加與擋下都要求請求帶了 `Authorization: Bearer …`：
  - **不帶憑證的請求完全不受影響**——不會累加，被擋期間也不會被擋。包含未登入的瀏覽器、公開端點、以及 MCP 客戶端規範要求的「先發一個未帶憑證的請求換 `WWW-Authenticate`」握手。
  - **認證成功的請求不會累加**（不論多少次）。
- **認證失敗**指的是 401，**以及**「帶著 Bearer token 卻被導向登入頁」——後者是非 JSON 請求的失敗形狀（`Accept` 不是 JSON 時，未認證會 302 到登入頁而不是 401），一樣算。
- **超額後在認證之前就被擋下**，所以你會拿到 429 而不是 401，且伺服器不會再去查你的 token。回應帶 `Retry-After`、`X-RateLimit-Limit`、`X-RateLimit-Remaining`，訊息是 `Too Many Attempts.`。
- **按來源 IP 計數**，與帳號無關。這代表同一個出口 IP（例如機構的 NAT）後面若有多個 API 客戶端，**壞掉的那個會連帶擋住其他 Bearer 客戶端**——擋的是「帶 token 的請求」，不是那個 IP 的全部流量，所以瀏覽與登入不會受影響。要知道 token 有效與否就得先查一次資料庫，而那正是這道閘要封頂的成本，因此無法只擋無效 token。
- 對正常客戶端的意義：**token 失效時不要無限重試**。連續失敗就停下來換 token，否則會從 401 變成 429，且退避時間更長。

未認證表單端點那一條（#1264）也需要說明——它們原本完全沒有限流，而每次請求都有成本（寫庫、`POST /password/email` 還會同步連 SMTP 寄一封信）：

- **每一次請求都計數**，包含被驗證打回的（密碼太短、email 已存在）。上限因此按成本與「真人會重試幾次」分別定：`register` 30、`password/email` 5、`password/reset` 10。
- **超額回應依客戶端而定**：要求 JSON 的客戶端拿到 `429` ＋ `Retry-After`／`X-RateLimit-*`；瀏覽器與 Inertia 表單拿到 **302 導回表單頁 ＋ `email` 欄位的錯誤訊息**（與登入被鎖定時同一形狀）。刻意不對表單回 HTML 429——Inertia 收到非 Inertia 回應會彈全螢幕錯誤 modal，使用者看不到任何有意義的訊息。
- `POST /password/email` 另有一道**按 email** 的節流：同一個 email 60 秒內不會重發重設信。換 IP 繞不過這一條，換 email 繞不過上面那條。（per-email 那道在框架內部是「先檢查再寫入」、本身不是原子的；per-IP 那道已用 cache lock 把「檢查 ＋ 計數」串列化，因此並發突發的量會先被它壓住。）
- `POST /login` 不在此列——它本來就有 5 次／分鐘（key 為 email+IP，只在失敗時累加）。

`web` 群組這幾條在**應用程式路由層沒有任何 throttle**，所以不會由應用程式回 429——但反向代理、WAF 或日後的部署設定仍可能回，客戶端**還是要處理 429 並做指數退避**。節流責任在呼叫方，請照下列方式自律：

- **寫入請求（`create`／`mutate`／`delete`／`batch_mutate`，以及站內限定的 `proposals/{id}/resubmit`）：每秒不超過 1 次，且務必序列化。** 「序列化」是重點——**等上一個請求回應之後再發下一個**，不要按固定節拍發送、也不要並發。批次請求本身可能跑好幾秒，照秒錶發送會讓請求在伺服器上堆疊。
- 這是**整支客戶端的總速率**：不是每個端點各 1 次、不是每個資源各 1 次、不是每個執行緒各 1 次。多執行緒或多台機器共用同一個帳號時，總和仍須在每秒 1 次以內。
- **`/api/v2/get` 是唯讀端點**，不受上述寫入速率約束（它也不在 `api` 群組，所以 §4.6 提到的 600 次／分鐘同樣不適用）；但它的應用程式路由層一樣沒有 throttle，請合理使用。

要寫入大量資料時，正確做法是**加大每個請求的筆數**而不是提高頻率——把多筆變更包進一個 `batch_mutate`（見〈批次寫入〉）。但有兩個必須知道的前提：

**一、500 筆是硬上限，不是建議值。** `batch_mutate` 內部是逐筆呼叫與單筆端點相同的處理流程，沒有任何批次化，因此每批該放多少取決於**每一筆的實際成本**——而成本主要由 `mode` 決定：

| 情境 | 每筆的伺服器成本 | 建議每批筆數 |
| ------ | ------ | ------ |
| `mode=proposal`（任何資源） | 只寫一筆提案 `operations`；不動資料表、不寫 `audit_log`、不寫鏡像列 | 可用較大批次，仍建議 ≤ 150 |
| `mode=direct`，一般子資源（別名、地址、著述、事件…） | 目標列的讀寫 ＋ 一筆 `operations` ＋ 一筆 `audit_log` | 50～150 |
| `mode=direct`，親屬／社會關係 | 上述再加對面的鏡像列與其 `audit_log`（可能還要查代碼表） | 20～50 |
| `mode=direct`，複合實體聚合（office／social-institution） | 主表 ＋ **下層資料列的增刪會逐列各記一筆 `operations` ＋ `audit_log`**（官職的類型關聯、社會機構的地址增刪與別名增刪改——別名連改名同步名碼也逐列記；筆數隨關聯列數增加。少數欄位是整批更新、不逐列記） | 20～50 |

上表的筆數是**保守的起始值，不是壓測結論**——請以自己的資料實測後再調整，遇到逾時或明顯變慢就往下調。

外部協作者通常只能用 `mode=proposal`（見 4.2），成本落在第一列——真正的寫入成本要等站內核准重放時才付。

**二、請求可能被部署環境的執行時間上限中斷**，不要依賴任何固定秒數（2026-08 曾觀測到生產環境的 PHP `max_execution_time` 為 30 秒，那是當時的觀測值、不是保證值，且實際終止條件還可能來自 fpm 或反向代理）。非原子模式下（`atomic` 預設為 `false`）**已處理的筆數仍會落庫**，但你拿不到 `results`。此時**不要直接重送整批**——請先用 `/api/v2/get` 或 `GET /api/v2/operations` 對帳，確認哪幾筆已經寫入。要避免這種局面，就把每批的筆數壓小。

至於改用批次省下的是什麼：省的是 HTTP 往返與每次請求的認證開銷，也避免製造大量並發連線；**資料庫端的工作量並不會變少**。它不是「可以推更大總量」的許可。

### 1.4 請求格式與輸入正規化

- 寫入端點一律用 `POST`，請帶 `Content-Type: application/json`。後端先讀 JSON body，若 JSON body 為空才退回一般表單參數，因此 form-encoded 也可用，但巢狀結構（`target.pk`、`changes`）以 JSON 表達最不易出錯。
- **`Accept: application/json` 是必要標頭，不是建議**。401／403／419 等由中間件擋下的錯誤走 Laravel 預設錯誤處理；沒帶這個標頭時可能收到 HTML 錯誤頁，未認證甚至會拿到 302 轉向 `/login`，而不是 JSON。
- 全域中間件會對所有輸入做兩件事（**帶 `Content-Type: application/json` 時 JSON body 也會被遞歸處理**；form-encoded 則處理表單參數）：
  1. `TrimStrings`：字串前後空白一律去除（唯一例外是密碼欄）。
  2. `ConvertEmptyStringsToNull`：**空字串 `""` 一律轉成 `null`**。
- 因此「送空字串清空欄位」與「送 null」對後端是同一件事。碼／外鍵欄位若要表達「未詳」，請顯式送 `0`（部分資源也接受 `-999`，後端會正規化為 `"0"`），不要依賴空字串。
- 時間一律以伺服器時區 `+08:00` 解讀與輸出。

### 1.5 回應與錯誤格式

讀取端點（分頁）：

```json
{ "ok": true, "data": [], "pagination": {} }
```

寫入端點成功：

```json
{
  "ok": true,
  "resource": "altnames",
  "mode": "direct",
  "operation": "update",
  "result": { "pk": {}, "operation_id": 123456 }
}
```

寫入在伺服器做過**異體字替換**或**經緯度歸零**（見 13.1）時，會多一個頂層 `notices` 陣列說明改寫內容；社會機構名稱／別名被併入既有的另一個字形時，也會在這裡說明。涵蓋範圍：人物主檔與所有人物子資源、代碼表 create／update、官職與社會機構聚合。**失敗回應也可能帶 `notices`**——最典型的是 409（替換後撞既有主鍵）與 422（替換後與現值相同、「未偵測到任何修改內容」）：那些訊息若不附上替換說明會顯得毫無道理。注意其他靜默改寫（**Unicode NFC 正規化**、拼音 `v→ü`、括號正規化、哨兵值正規化）**不會**產生 `notices`，只能從回應的 `result.pk` / `result.row` 看出來。

由控制器／handler 判定的失敗（多數 4xx 與 5xx）：

```json
{
  "ok": false,
  "message": "人類可讀的錯誤說明（繁體中文或英文）",
  "errors": { "欄位或分類": ["機器可讀的錯誤代號"] }
}
```

`errors` 只在有欄位級細節時出現。**請以 HTTP 狀態碼 + `errors` 的鍵值判斷失敗原因，不要比對 `message` 字串**（訊息可能隨介面文案調整）。

**注意**：由框架／中間件層擋下的錯誤**沒有 `ok` 鍵**，只有 `{"message": "..."}`——包括 401 `Invalid API token.`、403 `帳號未啟用或已停用。`、419（CSRF）、429（限流）。客戶端請以 HTTP 狀態碼為第一判斷依據，不要假設 `ok` 一定存在。

---

## 二、人物清單

### `GET /api/v2/persons`

輸出 BIOG_MAIN 所有人物的 `c_personid` 與時間資訊，按主鍵升序，分頁輸出。**不需要登入。**

每筆人物附帶兩個時間欄位：
- `c_created_date`：該人物的建檔時間（取自 BIOG_MAIN）。
- `c_modified_date`：該人物**任何**資訊（本體 BIOG_MAIN 或其子資源：地址、別名、官職、親屬、事件、社會地位、入仕、著作、財產、社會機構、關係等）最後一次被修改的時間。此為人物聚合層級的水位線，與 BIOG_MAIN 本表的 `c_modified_date`（僅反映本列修改）語意不同。日常由系統即時維護，並可由 `php artisan cbdb:rebuild-person-change-index` 全量校正。

### 輸入參數

| 參數名 | 參數類型 | 預設值 | 說明 |
| ------ | ------ | ------ | ------ |
| per_page | 數字 | 100 | 每頁筆數，上限 1000 |
| page | 數字 | 1 | 頁碼 |
| modified_since | 日期時間字串 | 無 | 增量同步：只回傳 `c_modified_date` **大於等於**(含邊界)此時間的人物 |

`modified_since` 說明：

- 用於下游增量同步：先做一次完整抓取，之後帶上次取得的最大 `c_modified_date` 再次請求，即可只取「之後有變更」的人物。
- 接受格式：`YYYY-MM-DD`、`YYYY-MM-DD HH:MM:SS`、或帶時區的 ISO8601（如 `2026-06-15T00:00:00Z`、`2026-06-15T08:00:00+08:00`）。**不接受**相對／關鍵字（如 `now`、`+1 day`）。
- 時區：未帶時區後綴者以伺服器時區（`+08:00`）解讀；帶時區者會換算為伺服器時區後比較。
- 容錯：格式或日期無效時（含曆法非法如 `2026-02-31`、時間越界如 `24:00:00`）**忽略此參數並回傳全部**（寧可多回，不漏資料）。
- 尚未回填水位線（`c_modified_date` 為 null）的人物**不會**被 `modified_since` 命中。

### 輸入示例

`/api/v2/persons` 取第一頁（預設每頁 100 筆）  
`/api/v2/persons?per_page=500&page=2` 取第二頁，每頁 500 筆  
`/api/v2/persons?modified_since=2026-06-15%2008:00:00` 取 2026-06-15 08:00 以後有變更的人物  
`/api/v2/persons?modified_since=2026-06-15T00:00:00Z&per_page=500` 以 UTC 時間增量同步，每頁 500 筆

### 輸出格式

```json
{
  "ok": true,
  "data": [
    {"c_personid": 1, "c_created_date": "2007-05-01 00:00:00", "c_modified_date": "2026-03-12 09:21:00"},
    {"c_personid": 2, "c_created_date": "2008-01-01 00:00:00", "c_modified_date": null}
  ],
  "pagination": {
    "total": 680000,
    "per_page": 100,
    "current_page": 1,
    "last_page": 6800,
    "from": 1,
    "to": 100
  }
}
```

| 屬性名 | 屬性類型 | 說明 |
| ------ | ------ | ------ |
| ok | 布林 | 請求是否成功 |
| data | 陣列 | 人物列表 |
| data[i].c_personid | 數字 | 人物 ID |
| data[i].c_created_date | 字串/null | 人物建檔時間（`YYYY-MM-DD HH:MM:SS`），無則為 null |
| data[i].c_modified_date | 字串/null | 人物（含所有子資源）最後修改時間；尚未回填時為 null |
| pagination.total | 數字 | 資料總筆數 |
| pagination.per_page | 數字 | 每頁筆數 |
| pagination.current_page | 數字 | 當前頁碼 |
| pagination.last_page | 數字 | 最後一頁頁碼 |
| pagination.from | 數字 | 本頁第一筆的序號（空頁時為 0） |
| pagination.to | 數字 | 本頁最後一筆的序號（空頁時為 0） |

---

## 三、操作記錄清單

### `GET /api/v2/operations`

輸出操作記錄（對應 `/app/operations` 頁面；舊 URL `/operations` 只剩 302 導向），分頁輸出。**不需要登入。**

### 輸入參數

| 參數名 | 參數類型 | 預設值 | 說明 |
| ------ | ------ | ------ | ------ |
| per_page | 數字 | 20 | 每頁筆數，上限 100 |
| page | 數字 | 1 | 頁碼 |
| proposals_only | 布林 | false | `true` 只回傳提案（op_type 8/9）；`false` 只回傳一般操作 |
| editor | 字串 | — | 依修改者篩選；純數字視為 user_id 精確比對，否則模糊匹配使用者名稱 |
| op_type[] | 數字陣列 | — | 操作類型篩選（僅非提案模式有效）：1=新增、2=修改全部、3=修改部分、4=刪除 |
| status[] | 字串陣列 | — | 提案審核狀態（僅 `proposals_only=true` 有效）：`pending`、`approved`、`rejected`、`cancelled` |

排序固定為 `updated_at` 降冪（最近變動的在前）。只回傳 `crowdsourcing_status = 0` 的記錄。

**注（刪除提案的 op_type = 10）**：`proposals_only=true` 目前只涵蓋 op_type 8（提案新增）與 9（提案修改），**不含 10（提案刪除）**；而 `proposals_only=false` 只排除 8/9，因此 op_type=10 的刪除提案會出現在「一般操作」清單中。若要一併追蹤刪除提案，請以 `proposals_only=false`（不帶 `op_type[]`）取回後，在客戶端依 `op_type === 10` 與 `resource_data.__review_status` 自行過濾。

### 輸入示例

`/api/v2/operations` 取最近 20 筆一般操作記錄  
`/api/v2/operations?proposals_only=true&status[]=pending` 取待審核提案  
`/api/v2/operations?op_type[]=3&op_type[]=4` 只看修改與刪除操作  
`/api/v2/operations?editor=10` 取 user_id=10 的操作記錄

### 輸出格式

```json
{
  "ok": true,
  "data": [
    {
      "id": 12345,
      "user_id": 7,
      "c_personid": 10001,
      "op_type": 3,
      "resource": "BIOG_MAIN",
      "resource_id": "c_personid=10001",
      "resource_data": {"c_name_chn": "杜甫"},
      "resource_original": {"c_name_chn": "杜甫（舊）"},
      "crowdsourcing_status": 0,
      "created_at": "2026-05-30T08:00:00.000000Z",
      "updated_at": "2026-05-30T08:00:00.000000Z"
    }
  ],
  "pagination": {
    "total": 4200,
    "per_page": 20,
    "current_page": 1,
    "last_page": 210,
    "from": 1,
    "to": 20
  }
}
```

| 屬性名 | 屬性類型 | 說明 |
| ------ | ------ | ------ |
| ok | 布林 | 請求是否成功 |
| data | 陣列 | 操作記錄列表 |
| data[i].id | 數字 | 操作 ID |
| data[i].user_id | 數字 | 操作者的 user ID |
| data[i].c_personid | 數字 | 相關人物 ID |
| data[i].op_type | 數字 | 操作類型（1=新增、2=修改全部、3=修改部分、4=刪除、8=提案新增、9=提案修改、10=提案刪除） |
| data[i].resource | 字串 | 被操作的資料表名稱 |
| data[i].resource_id | 字串 | 被操作的資料列識別碼 |
| data[i].resource_data | 物件 | 操作後的資料內容（JSON 已解碼） |
| data[i].resource_original | 物件/null | 操作前的資料快照（JSON 已解碼；新增操作為 null） |
| data[i].crowdsourcing_status | 數字 | 眾包狀態（0=正式操作） |
| data[i].created_at | 字串 | 建立時間（ISO 8601） |
| data[i].updated_at | 字串 | 更新時間（ISO 8601） |
| pagination | 物件 | 分頁資訊（欄位同人物清單） |

---

## 四、寫入 API 總覽

### 4.1 端點一覽

| 方法 | 路徑 | 用途 | 外部 Bearer 可用 |
| ------ | ------ | ------ | ------ |
| POST | `/api/v2/create` | 新增一列 | ✔ |
| POST | `/api/v2/mutate` | 修改一列（部分欄位） | ✔ |
| POST | `/api/v2/delete` | 刪除一列 | ✔ |
| POST | `/api/v2/batch_mutate` | 一個請求內批次執行多筆 create／update／delete（單次上限 **500** 筆；可選 `atomic`） | ✔ |
| GET/POST | `/api/v2/get` | 依複合主鍵讀回單列 | ✔ |
| POST | `/api/v2/proposals/{operation}/resubmit` | 修改提案＝撤回舊提案並重發（提案人本人或審核人皆可） | ✘（需 CSRF，見 1.2） |
| POST | `/api/v2/relationship/opposite-edges` | 偵測社會關係／親屬的對面互逆鏡像現況 | ✘（需 CSRF，見 1.2） |

**注意**：`batch_mutate` 在非原子模式下**即使每一筆都失敗，HTTP 狀態碼仍是 200**（成敗看 body 的 `ok` 與 `summary`）。只看狀態碼的客戶端會把整批失敗誤判為成功，詳見〈批次寫入〉。

### 4.2 direct 與 proposal 兩種模式

所有寫入端點都以請求中的 `mode` 決定行為：

| mode | 行為 | 落地時機 |
| ------ | ------ | ------ |
| `direct`（預設） | 直接寫入資料表，同一交易內寫 `operations` 與 `audit_log` | 立即 |
| `proposal` | 不動資料表，只寫一筆待審核提案到 `operations` | 待審核人核准後才套用 |

權限矩陣（所有角色都必須帳號啟用 `is_active = 1`，未啟用一律 403）：

| 角色 | `mode=direct` | `mode=proposal` | 可審核他人提案 |
| ------ | ------ | ------ | ------ |
| 系統管理員 | ✔ | ✔ | ✔ |
| 專家 | ✔ | ✔ | ✔ |
| 一般用戶 | ✔ | ✔ | ✔ |
| **眾包用戶** | ✘（403） | ✔ | ✘ |

**眾包（crowdsourcing）帳號只能送 `mode=proposal`**；送 `mode=direct` 會得到 403 `該使用者沒有權限，請聯繫管理員`。外部協作者的帳號通常屬於此類，請一律帶 `"mode": "proposal"`。

**注意：`mode` 省略就是 `direct`**。有直接寫入權限的帳號若漏帶 `mode`，資料會**立即寫入正式資料庫**而不是進入待審佇列。要提交提案請每一筆都顯式帶 `"mode": "proposal"`（`batch_mutate` 可在頂層設一次預設，見〈批次寫入〉）。

提案送出後：

- 回應的 `result.operation_id` 就是該提案在 `operations` 表的 id，請保存下來以便追蹤。（注意：`resource_data` 內另有一個 `__operation_id`，那是 direct 寫入用的 ULID，**與 `result.operation_id` 不是同一個東西**。）
- 提案內容存於該筆 operation 的 `resource_data`，其中系統欄位包括 `__review_status`（`pending` / `approved` / `rejected` / `cancelled`）、`__proposal_meta`（提案人、時間、`comment`、`resource_type`）、`__key_columns`，副表／鏡像資料則在 `__proposal_aux`。
- `resource_data` 存的是**套用後的完整列**（原列 merge 你送的 `changes`），不是只有差異；套用前的原列存在同一筆 operation 的 `resource_original`。
- `__proposal_meta.resource_type` 的值不完全等於你送的 `resource`：人物主檔是 `biogmain`，任官的**新增**提案是 `offices`（修改／刪除提案則是 `postings`）。若要依此篩選提案，請把這些別名都算進去。
- 追蹤自己的提案：`GET /api/v2/operations?proposals_only=true&editor=<user_id 或名稱>&status[]=pending`（見第三章）。自己的 `user_id` 可用 `GET /api/user`（帶 Bearer）取得。提案的 `op_type` 為 8（新增）、9（修改）、10（刪除）；**刪除提案（10）不會被 `proposals_only=true` 涵蓋**，追蹤方式見第三章的注意事項。

提案的「占位」規則（送出前務必理解，否則會被 409 卡住）：

| 動作 | 占位判定 | 會擋下後續提交的狀態 |
| ------ | ------ | ------ |
| create（op_type 8） | 同一資料表 + 同一 `resource_id` | `pending` **或 `rejected`** |
| update（op_type 9） | 同一資料表 + 同一 `resource_id` | 僅 `pending` |
| delete（op_type 10） | 同一資料表 + 同一 `resource_id` | 僅 `pending` |

- 占位**不分提案人**：別人針對同一列送出的待審提案，也會讓你收到 409 `pending_proposal_exists`。
- 占位是**逐動作獨立**的：待審的新增提案不會擋修改提案，反之亦然（三種動作各自只掃自己的 `op_type`）。
- 占位的比對鍵 `resource_id` 是主鍵的 `http_build_query()` 編碼（欄位順序＝主鍵定義順序、值經 URL 編碼、`null` 編成字串 `NULL`、空字串保留成 `c_pages=`），例如 `c_personid=1762&c_alt_name_chn=%E5%8D%8A%E5%B1%B1&c_alt_name_type_code=4`。**修改提案用的是「改鍵後」的新主鍵**，所以改鍵提案佔的是新主鍵的位子。
- **新增提案被駁回（`rejected`）後仍然占位**，重送同主鍵的 `create` 一律 409。因為撤回／修改提案沒有對外 API（見 1.2），此時只能請站內審核人處理。
- `possessions` 的新增提案沒有任何重複防呆（主鍵是系統配發的流水號），重複送出會產生多筆提案、核准多次就產生多列，請自行避免重送。
- `postings` 的新增提案只按 `c_office_id` 防呆（同一官職上任何人的待審提案會互擋），且錯誤鍵是 `changes: ["pending_proposal_exists"]` 而非 `target.pk`。

### 4.3 通用請求信封

所有寫入端點共用同一組頂層欄位：

```json
{
  "resource": "altnames",
  "mode": "proposal",
  "operation": "update",
  "person_id": 1762,
  "target": { "pk": { "c_personid": 1762, "c_alt_name_chn": "半山", "c_alt_name_type_code": 4 } },
  "changes": { "c_notes": "補充出處頁碼" },
  "meta": { "comment": "據宋史列傳補正" }
}
```

| 欄位名 | 參數類型 | 必填 | 說明 |
| ------ | ------ | ------ | ------ |
| resource | 字串 | ✔ | 資源名或別名（後端自動轉小寫，見 4.5） |
| mode | 字串 | — | `direct`（預設）或 `proposal` |
| operation | 字串 | — | `create` / `update` / `delete`。`/api/v2/mutate` 預設 `update`；`/api/v2/create` 與 `/api/v2/delete` 固定為對應動作，帶了也會被忽略 |
| person_id | 數字 | ✔ | 該列所屬人物 ID。**必須與 `target.pk` 內的人物欄一致，也必須與資料庫該列的人物欄一致**，否則 422 `person_id: mismatch`。`possessions` 與 `postings` 的主鍵不含 `c_personid`，此時只比對資料庫該列的 `c_personid`；這兩者的 `create` **與 `update`** 都拒絕 `person_id` 為 `0`／`-999`（「未詳」人物（判定是「**轉為整數後**等於 `0` 或 `-999`」，與資料庫寫入 INTEGER 欄的轉型一致，所以 `"0e10"`、`"-999.0"`、`0.5` 這類也會被擋——它們落庫後就是 `0`／`-999`）；422 `person_id: invalid`）——`update` 的這道檢查自 2026-09 起生效，在此之前歷史髒列可被修改。**即使是與人物無關的資源（代碼表、複合實體聚合），`person_id` 仍為必填**（未提供即 422），請填相關人物 ID 或任一非空值 |
| target.pk | 物件 | ✔ | 目標列的**完整**複合主鍵，缺任一欄即 422（見 4.4）。少數 create（如 `postings`、`possessions`）的主鍵由系統配發，此時送空物件 `{}` 即可 |
| changes | 物件 | **update 必填** | 要寫入的欄位。`update` 缺 `changes` 回 422 `changes: required`、空物件回 422 `changes: empty`；**`create` 的 `changes` 非必填**（只帶完整 `target.pk` 也可能成功）。`delete`：走 `/api/v2/delete` 或 `batch_mutate` 時可省略，但**走 `/api/v2/mutate` 並帶 `operation: "delete"` 時仍必須帶 `changes` 鍵**（可為空物件），否則 422 `changes: required`；內容會被忽略 |
| meta.comment | 字串 | — | 提案說明；`direct` 模式則寫入該筆 operation 的 `__note` |
| meta.force | 布林 | — | 對「鏡像衝突／對面多筆反向列」的二次確認（見〈社會關係與親屬的互逆鏡像〉）。首次提交請勿帶；只有在收到 409 `mirror_conflict` / `mirror_suspected` / `mirror_delete_multiple` 並確認過影響範圍後才帶 |
| meta.ai_fill_log_id | 數字 | — | 內部用：標記這筆寫入來自 AI 自動填表的某筆日誌。外部提交者不需要送 |

`meta` 內以雙下底線開頭的鍵（例如 `__approving_operation_id`）是**系統核准流程保留鍵，外部呼叫不得送**。

`update` 是 **PATCH 語義，不是整頁表單覆寫**：

- **只送要改的欄位**。沒出現在 `changes` 的欄位保持原值，不會被清空。
- 顯式送 `null`（含被中間件轉成 null 的空字串）**就是清空**該欄；但碼／外鍵欄位會被正規化成 `"0"`（哨兵值「未詳」），不會寫入 null。
- 送出的值可能被伺服器改寫後才落庫：**所有文本欄**都會先做 **Unicode NFC 正規化**（把相容表意文字折疊成統一表意文字，例如「慎」U+FA87 → U+614E；canonical equivalence，兩者本是同一個字，故**靜默、無 `notices`**），再依對照表做異體字替換（人名／別名欄用 strict＝較少規則集，其餘文本欄用全量規則 lenient）、拼音欄的 `v` 會歸一化為 `ü`。若被改寫的欄位剛好是主鍵欄（例如別名的 `c_alt_name_chn`），**回應 `result.pk` 才是真正落庫的主鍵**，請以回應為準，不要沿用送出的值。發生替換時回應會多一個頂層 `notices` 陣列。

### 4.4 `target.pk`：複合主鍵

CBDB 子資源表幾乎都是複合主鍵，且不使用 Eloquent 主鍵行為。`target.pk` 必須列出該表**全部**主鍵欄位，任一欄缺失或為 `null` 都會回 422：

```json
{ "ok": false, "message": "主鍵格式不正確", "errors": { "pk": ["缺少必要的複合主鍵參數：c_sequence"] } }
```

要點：

- 主鍵欄位定義的權威來源是 `app/Support/CompositePrimaryKey.php` 的 `SCHEMAS`；各資源的主鍵欄位見〈讀取單列〉一章的資源表，以及〈各資源欄位參考〉。
- **`target.pk` 只檢查「該有的欄位有沒有到」，多送的欄位一律靜默忽略**。欄名打錯（或照舊文件多送了一個已不屬於主鍵的欄，例如 `ALTNAME_DATA` 的 `c_sequence`）不會報錯，但那個值也不會生效。
- `update` 時如果 `changes` 內含主鍵欄位，等於「改鍵」。後端會檢查新主鍵是否已被其他列占用，衝突則回 409 `target.pk: conflict`。
- **例外：`c_personid` 永遠不能改鍵。** 它不在任何子資源的 `update` 白名單內，送進 `changes` 會讓整筆請求 422 `disallowed_fields: c_personid`（`sources` 例外，回的是 `changes.c_personid: mismatch` 或 `immutable`）。要把記錄換到別的人物，只能刪除後在新人物下重建。
- 唯一允許主鍵欄為空的例外是**寫入端**的 `BIOG_SOURCE_DATA.c_pages`（`sources` 的 create／update／delete 會把它視為可空並正規化為空字串）；`/api/v2/get` **不**套用這個例外，詳見〈讀取單列〉一章的注意事項。
- 想先確認某列現值再送修改，可先呼叫 `/api/v2/get`（見〈讀取單列〉）。

**主鍵欄位的「未詳」必須用哨兵值顯式送出**：CBDB 的複合主鍵欄多為 NOT NULL，「這一欄未詳」在資料上是以哨兵值表達，而不是省略或送空值。又因為主鍵完整性檢查發生在後端正規化**之前**（且空字串已先被轉成 null），省略或送空值只會得到 422。常見哨兵值：

| 型別 | 哨兵值 | 例 |
| ------ | ------ | ------ |
| 數值碼／ID | `0` | `ENTRY_DATA` 10 個主鍵欄中未詳者一律送 `0`；`ASSOC_DATA` 的 `c_kin_code`／`c_kin_id`／`c_assoc_kin_code`／`c_assoc_kin_id` 同理 |
| 年份 | `-9999` | `ASSOC_DATA.c_assoc_first_year` |
| 文字（出處書名） | `[n/a]` | `ASSOC_DATA.c_text_title` |

（部分資源的主鍵欄也接受 `-999` 並在落庫前正規化為 `0`——例如 `ASSOC_DATA` 的 create——但這是逐資源的行為，並非通則。最保險的做法是一律直接送上表的哨兵值。）

### 4.5 資源一覽與支援的操作

`resource` 大小寫不敏感（後端一律轉小寫）。**別名逐操作獨立定義，並非全部一致**，下表的「別名」欄已標註差異；若無把握，一律使用「主名」最安全。

| 主名 | 別名 | 資料表 | create | update | delete |
| ------ | ------ | ------ | ------ | ------ | ------ |
| basicinformation | biogmain, biog_main | BIOG_MAIN | 僅 direct | direct + proposal | 僅 direct（軟刪除） |
| altnames | altname, altname_data | ALTNAME_DATA | ✔ | ✔ | ✔ |
| addresses | address, biog_addr_data | BIOG_ADDR_DATA | ✔ | ✔ | ✔ |
| entries | entry, entry_data | ENTRY_DATA | ✔ | ✔ | ✔ |
| statuses | status, status_data | STATUS_DATA | ✔ | ✔ | ✔ |
| events | event, events_data | EVENTS_DATA | ✔ | ✔ | ✔ |
| associations | association, assoc_data | ASSOC_DATA | ✔ | ✔ | ✔ |
| kinship | kin, kin_data | KIN_DATA | ✔ | ✔ | ✔ |
| possessions | possession, possession_data | POSSESSION_DATA | ✔ | ✔ | ✔ |
| texts | text, biog_text_data, text_data | BIOG_TEXT_DATA | ✔ | ✔ | ✔ |
| postings | posting, offices, posted_to_office_data | POSTED_TO_OFFICE_DATA | ✔ | ✔ | ✔ |
| social_institutions | social_institution, biog_inst_data（create／delete 另接受 socialinst） | BIOG_INST_DATA | ✔ | ✔ | ✔ |
| sources | **create／update 只接受 `sources`**；delete 另接受 source, biog_source_data | BIOG_SOURCE_DATA | ✔ | ✔ | ✔ |
| merged-person | merged_person, merged_person_data, mergedperson | MERGED_PERSON_DATA | ✔ | ✘ | ✔ |
| 可修改的代碼表（nianhao、office_codes、dynasties…） | 見〈代碼表與複合實體寫入〉 | 各代碼表 | ✘（501） | ✔ | ✘（501） |
| 可新增的代碼表（text-codes、text-instance-data、char-variant-map、addr-codes、addr-belongs-data、admin-cat-codes、office-type-tree、entry-codes、social-institution-types、biog-inst-codes） | 逐操作不同，見〈代碼表與複合實體寫入〉 | TEXT_CODES、TEXT_INSTANCE_DATA、char_variant_map、ADDR_CODES、ADDR_BELONGS_DATA、ADMIN_CAT_CODES、OFFICE_TYPE_TREE、ENTRY_CODES、SOCIAL_INSTITUTION_TYPES、BIOG_INST_CODES | 僅 direct | ✔ | ✘（403，已停用） |
| entry-code-type-rel（入仕途徑↔類型關聯） | entry_code_type_rel, entrycodetyperel | ENTRY_CODE_TYPE_REL | 僅 direct | ✘（501） | **僅 direct**（唯一可刪除的代碼表） |
| office、social-institution、text-entity（複合實體聚合） | 見〈代碼表與複合實體寫入〉 | 多表聚合 | ✔ | ✔ | ✔ |

- 表中 `✔` 表示 `direct` 與 `proposal` 兩種模式都支援。
- 人物主檔（basicinformation）的 `create` 與 `delete` **不支援 proposal**，會回 501 `mode: ["proposal_not_supported"]`；`update` 則兩種模式都支援。
- 人物主檔的 `delete` 是**軟刪除**：把 `c_name_chn` 改為 `<待删除>`（UPDATE，不是真的 DELETE，也不觸發外鍵連鎖），並記一筆 `op_type=4` 的 operation。
- 代碼表分兩組：**只能改**的一組（`config/code_table_mutations.php`，如 nianhao、office_codes、dynasties、choronym_codes、ganzhi_codes 等）送 `create`／`delete` 會回 501；**可新增**的一組是 `TEXT_CODES`、`TEXT_INSTANCE_DATA`、`char_variant_map`、`ADDR_CODES`、`ADDR_BELONGS_DATA`、`ADMIN_CAT_CODES`、`OFFICE_TYPE_TREE`、`ENTRY_CODES`、`SOCIAL_INSTITUTION_TYPES` 與 `BIOG_INST_CODES`（`config/code_table_writes.php`）。代碼表的 `delete` 原則上不開放——可新增的這十張表回 **403**（防止級聯刪除人物資料），其餘代碼表回 501。**唯一例外是純關聯表 `entry-code-type-rel`**：它可以 `create` 與 `delete`（都只支援 direct），不能 `update`（見 13.2a）。
- 不支援的 `resource` / `mode` / `operation` 組合一律回 **501**：`{"ok":false,"message":"目前尚未支援此變更模式","errors":{"resource":"...","mode":"...","operation":"..."}}`。

各資源的欄位白名單、必填規則與範例見〈各資源欄位參考〉。

### 4.6 錯誤碼總表

| HTTP | 意義 | 常見 `errors` 鍵值 |
| ------ | ------ | ------ |
| 401 | 未認證或 token 無效 | — |
| 403 | 帳號未啟用；或眾包帳號使用 `mode=direct` | — |
| 404 | 目標列不存在（訊息形如 `ALTNAME_DATA 記錄不存在`） | — |
| 409 | 主鍵衝突或狀態衝突 | `target.pk: conflict` / `duplicate` / `pending_proposal_exists`、`changes: conflict`、`mirror_conflict`、`mirror_suspected`、`mirror_delete_multiple`、`mirror: conflict` |
| 419 | CSRF token 不符（只會發生在 `resubmit`、`opposite-edges`） | — |
| 422 | 參數校驗失敗 | `target.pk: required`、`target.pk.<欄名>: required` / `numeric`（代碼表 create）、`person_id: required`、`pk`（主鍵缺欄位）、`person_id: mismatch`、`changes: required` / `empty` / `no_supported_fields` / `no_effective_changes` / `disallowed_fields: <欄位清單>` / `foreign_key_violation` / `not_null_violation` / `invalid_value` / `tree_cycle`（代碼表寫入）、各欄位級規則、`mirror_integrity: fail_closed`、`unknown_person_not_allowed`（關係類資源的未詳人物守衛） |
| 429 | 超過限流。**本章的 `/api/v2` 寫入端點在應用程式層沒有限流，不會由應用程式回 429**（見 1.3）；會回 429 的是 `api` 群組端點（600 次／分鐘）、`/api/mcp`（預設 120 次／分鐘）與少數自帶額度的端點（見 14.9） | — |
| 500 | 未預期的伺服器錯誤 | 代碼表 create 另有設定錯誤時的 `pk: schema_mismatch` / `auto_assign_unsupported` / `text_key_in_variant_scope` / `schema_unavailable`（主鍵登錄與 `CompositePrimaryKey::SCHEMAS` 不一致、複合或文本主鍵誤設自動配發、文本主鍵落在異體字替換範圍內、讀不到欄位型別），屬部署設定問題、不是呼叫端能修的 |
| 501 | `resource` / `mode` / `operation` 組合不支援 | `resource`、`mode`、`operation`（此處的值是**字串**，不是字串陣列） |

**`errors` 值的型別不統一**，請寬鬆解析：多數是「欄位 → 錯誤代號字串陣列」，但

- `mirror_conflict` → 物件 `{ table, pk, fields }`（`pk` 是**對面那一列**的主鍵）
- `mirror_suspected` → 物件 `{ table, candidates, authoritative_code, count }`
- `mirror_delete_multiple` → 物件 `{ table, candidates, count }`
- 501 的 `resource` / `mode` / `operation` → 字串

其中 `pk` 與 `candidates` 是處理鏡像衝突時唯一能定位對面資料的資訊，請務必保留，詳見〈社會關係與親屬的互逆鏡像〉。另有少數 422（例如不合法的 `c_kinship_pair`）**只有 `message`、沒有 `errors`**。

較常踩到的 422 情境：

| `errors` | 原因 |
| ------ | ------ |
| `changes: ["empty"]` | `update` 的 `changes` 是空物件 |
| `changes: ["no_supported_fields"]` | `changes` 內沒有任何該資源可寫的欄位 |
| `changes: ["disallowed_fields: c_foo, c_bar"]` | 送了白名單外的欄位。多數人物子資源的 `update`／`create` 會**整筆拒絕**（見下方警告） |
| `person_id: ["invalid"]` | `postings`／`possessions` 的 `create` 或 `update` 收到「未詳」人物的 `person_id`（判定是「**轉為整數後**等於 `0` 或 `-999`」，與資料庫寫入 INTEGER 欄的轉型一致，所以 `"0e10"`、`"-999.0"`、`0.5` 這類也會被擋——它們落庫後就是 `0`／`-999`）。`update` 含「僅改地址」那條路徑 |
| `changes: ["no_effective_changes"]` | 送出的值與現值完全相同（後端以字串比對），沒有任何實際變更 |
| `person_id: ["mismatch"]` | `person_id` 與 `target.pk` 內人物欄不符，或與資料庫該列的人物欄不符 |
| `person_id: ["unknown_person_not_allowed"]`<br>`c_kin_id`／`c_assoc_id: ["unknown_person_not_allowed"]` | `kinship`／`associations` 的擁有者或對象是「未詳」人物（轉為整數後等於 `0` 或 `-999`）。`create` 與 `update` 皆然；`delete` **不受此限**（清理歷史髒列是合法操作） |
| `pk: ["缺少必要的複合主鍵參數：..."]` | `target.pk` 缺欄位 |
| `target.pk.c_lastyear: ["required"]` | 代碼表 `create` 的複合主鍵缺欄位（逐欄回報，不是整包 `pk`） |
| `target.pk.c_firstyear: ["numeric"]` | 代碼表 `create` 的主鍵值不是整數（不會靜默轉成 `0`） |
| `target.pk.c_office_type_node_id: ["string"]` / `["max:255"]` | 文本主鍵的值不是字串／整數，或超過欄位長度 |
| `changes: ["foreign_key_violation"]` | 代碼表 `create`／`update` 的外鍵指向不存在的列（先建父列） |
| `changes: ["not_null_violation"]` | 代碼表寫入把 NOT NULL 欄寫成空（兜底；通常會先被 `<欄名> 不可為空` 擋下） |
| `changes: ["invalid_value"]` | 代碼表寫入的值超出欄位範圍或型別不符（兜底；只有 strict sql_mode 的部署會走到，通常先被欄位級規則擋下） |
| `changes: ["tree_cycle"]` | 自參照層級樹（`office-type-tree`）的上層節點會造成環：自己當自己的上層，或把節點搬到自己的子孫之下 |
| 409 `changes: ["lock_contention"]` | 代碼表寫入與其他同時進行的修改發生鎖衝突（deadlock／lock wait timeout）。交易已回滾、沒有寫入，**直接重試即可** |

**警告（欄名打錯不一定會報錯）**：白名單外的欄位並非所有資源都會整筆拒絕。下列路徑是**靜默丟棄**未知欄位，會回 `200` / `ok: true` 但該欄根本沒寫進資料庫：

- `basicinformation` 的 `update`（採黑名單過濾，未知鍵直接丟棄）與 `create`（採白名單交集，未知鍵直接丟棄）
- `postings` 的 `create`、`possessions` 的 `create`
- `sources` 的 `create`／`update`（只讀固定欄位）

因此**寫入後請比對回應的 `result.row`（或另呼叫 `/api/v2/get`）確認欄位真的落庫**，不要只看 `ok: true`。

### 4.7 寫入的稽核與追溯

每一次成功的寫入（direct）都會在同一資料庫交易內：

1. 更新目標資料表，並由系統蓋上 `c_modified_by` / `c_modified_date`（`create` 則蓋 `c_created_by` / `c_created_date`）。**請勿在 `changes` 內自行送稽核欄位**——它們不在白名單內，會導致整筆 422，或被後端剔除。
2. 寫一筆 `operations`（`op_type`：1=新增、3=修改、4=刪除），回應的 `result.operation_id` 即其 id，可用 `GET /api/v2/operations` 查詢。
3. 寫一筆 `audit_log`。

失敗時整筆交易回滾，不會留下半套資料。

（唯一已知例外：`events` 的「只改地點副表」direct 路徑不寫 `operations`／`audit_log`，見第七章的回應例外表。）

提案（proposal）路徑的落地與署名：

- 提案送出時**不動**資料表，只寫一筆 operation；核准是站內流程（沒有對外 API）。
- 核准時後端會以 `mode=direct` **重放同一個 handler 並重新驗證**。因此提案在送出當下合法、核准當下卻不合法（例如目標列已被他人改鍵或刪除、主鍵已被占用），核准會失敗並整筆回滾，提案維持待審。這也是提案送出後不宜久放的原因。
- **提案階段不做互逆鏡像偵測**：`direct` 會因對面分歧而 409 的情況，`proposal` 一律照收（200）。分歧要等核准重放時才會浮現，屆時核准會失敗。
- 核准後 `c_modified_by` 記的是雙人名——形如「審核人 (Proposed by: 提案人)」；若提案人名稱缺失或與審核人相同，則只記審核人單名。提案人不會單獨署名。
- `c_modified_date` 記的是**核准落庫的時間**，不是提案送出時間。

---

## 五、讀取單列（依複合主鍵）

### `GET /api/v2/get`（也接受 `POST`）

依複合主鍵讀回單一列的完整內容，通常用於「修改前先取得現值」或「寫入後回讀驗證」。**需要登入且帳號啟用**（眾包帳號亦可）。此端點純讀取，不寫 operations／audit_log。

### 輸入參數

| 參數名 | 參數類型 | 必填 | 說明 |
| ------ | ------ | ------ | ------ |
| resource | 字串 | ✔ | 資源名或別名，見下表 |
| person_id | 數字 | ✔ | 該列所屬人物 ID；須與該列的 `c_personid` 一致 |
| target.pk | 物件 | ✔ | 完整複合主鍵 |

支援的資源與主鍵（此端點的別名清單與寫入端點**略有差異**，以本表為準）：

| resource | 別名 | 資料表 | 主鍵欄位 |
| ------ | ------ | ------ | ------ |
| basicinformation | biogmain, biog_main | BIOG_MAIN | c_personid |
| altnames | altname, altname_data | ALTNAME_DATA | c_personid, c_alt_name_chn, c_alt_name_type_code |
| addresses | address, biog_addr_data | BIOG_ADDR_DATA | c_personid, c_addr_id, c_addr_type, c_sequence |
| entries | entry, entry_data | ENTRY_DATA | c_personid, c_entry_code, c_sequence, c_kin_code, c_assoc_code, c_kin_id, c_year, c_assoc_id, c_inst_code, c_inst_name_code |
| statuses | status, status_data | STATUS_DATA | c_personid, c_sequence, c_status_code |
| events | event, events_data | EVENTS_DATA | c_personid, c_sequence, c_event_code |
| associations | association, assoc_data | ASSOC_DATA | c_personid, c_assoc_code, c_assoc_id, c_kin_code, c_kin_id, c_assoc_kin_code, c_assoc_kin_id, c_text_title, c_assoc_first_year |
| kinship | kin, kin_data | KIN_DATA | c_personid, c_kin_id, c_kin_code |
| possessions | possession, possession_data | POSSESSION_DATA | c_possession_record_id |
| texts | text, text_data, biog_text_data | BIOG_TEXT_DATA | c_personid, c_textid, c_role_id |
| postings | posting, offices, posted_to_office_data | POSTED_TO_OFFICE_DATA | c_office_id, c_posting_id |
| social_institutions | socialinstitution, social_institution, biog_inst_data | BIOG_INST_DATA | c_personid, c_inst_code, c_inst_name_code, c_bi_role_code |
| sources | source, biog_source_data | BIOG_SOURCE_DATA | c_personid, c_textid, c_pages |
| nianhao | nian_hao | NIAN_HAO | c_nianhao_id |
| entry-code-type-rel | entry_code_type_rel, entrycodetyperel | ENTRY_CODE_TYPE_REL | c_entry_code, c_entry_type |
| social-institution-types | social_institution_types, socialinstitutiontypes | SOCIAL_INSTITUTION_TYPES | c_inst_type_code |
| biog-inst-codes | biog_inst_codes, bioginstcodes | BIOG_INST_CODES | c_bi_role_code |

**注 1：`possessions` 與 `postings` 的主鍵不含 `c_personid`，但 `person_id` 仍為必填，且後端會比對該列的 `c_personid` 是否相符。`nianhao` 不是人物資料（無人物欄），`person_id` 只需給任一非空值即可。**

**注 2（`sources` 的空頁碼讀不回來）：`BIOG_SOURCE_DATA.c_pages` 在寫入端可為空，但本端點**不**套用該例外——空字串會先被中間件轉成 `null`，主鍵驗證即回 422 `缺少必要的複合主鍵參數：c_pages`。也就是「頁碼為空的出處列」可以用 `create`／`delete` 操作，卻無法用 `/api/v2/get` 讀回；這類列請改由人物詳情頁或 `GET /api/v2/operations` 取得內容。**

**注 3：`merged-person` 可以寫入（create／delete），但本端點不支援讀取。**

**注 4（`entry-code-type-rel`）：不是人物資料，`person_id` 給任一非空值即可（同 `nianhao`）。`c_entry_type` 必須以**字串**送出且與資料庫的值**完全相同**（`"08"`，不是 `8`、不是 `"8"`）：本端點送數字回 422 `target.pk.c_entry_type: ["string"]`（寫入端 create／delete 會把整數轉成字串再比對，見 13.2a）；`c_entry_code` 必須是整數或純數字字串，否則 422 `target.pk.c_entry_code: ["numeric"]`；大小寫或寫法不同回 404。兩欄給齊時回 200＋`result.row`（關聯存在）或 404（不存在），用來在新增／刪除後確認關聯狀態。要列出某類型之下的所有途徑，見舊版 `/api/entry_list?id=<類型代碼>`（以類型代碼**前綴**比對，`id=04` 會含 `0403` 等子類型）。**

**注 5（`social-institution-types`、`biog-inst-codes`）：不是人物資料，`person_id` 仍必填、給任一非空值即可（建議 `0`）。主鍵必須是整數或整數字串（可帶負號，如 `"7"`、`"-7"`），否則 422 `target.pk.<欄名>: ["numeric"]`（`"7abc"`、`"7.0"` 都會被拒，不會被當成 7）。存在回 200＋`result.row`（整列），不存在回 404。用於 13.2 新增、13.1 修改之後讀回核對。**

### 輸入示例

以 POST（推薦）：

```json
POST /api/v2/get
Content-Type: application/json
Authorization: Bearer <token>

{
  "resource": "kinship",
  "person_id": 1762,
  "target": { "pk": { "c_personid": 1762, "c_kin_id": 1760, "c_kin_code": 180 } }
}
```

以 GET（巢狀參數用陣列語法，中文需 URL 編碼）：

```
GET /api/v2/get?resource=kinship&person_id=1762&target[pk][c_personid]=1762&target[pk][c_kin_id]=1760&target[pk][c_kin_code]=180
```

### 輸出格式

```json
{
  "ok": true,
  "resource": "kinship",
  "mode": "direct",
  "operation": "get",
  "result": {
    "pk": { "c_personid": 1762, "c_kin_id": 1760, "c_kin_code": 180 },
    "row": {
      "c_personid": 1762,
      "c_kin_id": 1760,
      "c_kin_code": 180,
      "c_source": 7596,
      "c_pages": "31",
      "c_notes": null,
      "c_autogen_notes": null,
      "c_created_by": null,
      "c_created_date": null,
      "c_modified_by": "系統匯入",
      "c_modified_date": "2024-11-03 10:22:41"
    }
  }
}
```

| 屬性名 | 屬性類型 | 說明 |
| ------ | ------ | ------ |
| ok | 布林 | 請求是否成功 |
| resource | 字串 | 解析後的資源主名 |
| mode | 字串 | 固定為 `direct` |
| operation | 字串 | 固定為 `get` |
| result.pk | 物件 | 回填請求的複合主鍵 |
| result.row | 物件 | 該列所有欄位的原值（欄位視資料表而定） |

### 錯誤

| HTTP | 情況 |
| ------ | ------ |
| 401 | 未登入 |
| 403 | 帳號未啟用或已停用 |
| 404 | 該主鍵沒有對應的列（`<表名> 記錄不存在`） |
| 422 | `target.pk` 缺欄位、缺 `person_id`、或 `person_id` 與該列不符 |
| 501 | `resource` 不在上表（`目前尚未支援此取得模式`） |

---

## 六、新增記錄

### `POST /api/v2/create`

新增一列。`operation` 固定為 `create`（帶了別的值也會被忽略）。

### 輸入參數

| 參數名 | 參數類型 | 必填 | 說明 |
| ------ | ------ | ------ | ------ |
| resource | 字串 | ✔ | 見 4.5 |
| mode | 字串 | — | `direct`（預設）或 `proposal`；眾包帳號只能 `proposal` |
| person_id | 數字 | ✔ | 新列所屬人物 ID |
| target.pk | 物件 | ✔ | 新列的**完整**複合主鍵。主鍵由系統配發的資源（`postings`、`possessions`）送空物件 `{}` |
| changes | 物件 | — | 主鍵以外的欄位。可省略（此時只寫入主鍵欄） |
| meta.comment | 字串 | — | 提案說明／操作備註 |

行為要點：

- 後端會把 `target.pk` 與 `changes` 合併成完整一列，再以白名單過濾。**主鍵欄要放在 `target.pk`**；放在 `changes` 裡雖然多數資源也接受（白名單通常含主鍵欄），但 `target.pk` 才是主鍵完整性檢查的依據。
- 主鍵已存在 → 409 `target.pk: conflict`（訊息 `目標主鍵已存在`）；`sources` 例外，回的是 `target.pk: duplicate`。
- `direct` 模式會由系統蓋上 `c_created_by` / `c_created_date`。
- 未詳的主鍵欄必須送哨兵值，見 4.4。
- `associations`／`kinship` 的新增會同時建立對面的互逆鏡像列，因此也可能回 409 `mirror_conflict` / `mirror_suspected` 或 422 `mirror_integrity`，見〈社會關係與親屬的互逆鏡像〉。

### 輸入示例（眾包帳號提交新增提案：為王安石加一個別名）

```json
POST /api/v2/create
Content-Type: application/json
Accept: application/json
Authorization: Bearer <token>

{
  "resource": "altnames",
  "mode": "proposal",
  "person_id": 1762,
  "target": {
    "pk": {
      "c_personid": 1762,
      "c_alt_name_chn": "半山",
      "c_alt_name_type_code": 4
    }
  },
  "changes": {
    "c_alt_name": "Ban shan",
    "c_source": 7596,
    "c_pages": "31",
    "c_notes": "據宋史列傳"
  },
  "meta": { "comment": "補王安石別號，出處：宋史列傳卷 327" }
}
```

### 輸出格式（proposal）

```json
{
  "ok": true,
  "resource": "altnames",
  "mode": "proposal",
  "operation": "create",
  "result": {
    "pk": { "c_personid": 1762, "c_alt_name_chn": "半山", "c_alt_name_type_code": 4 },
    "status": "proposal_created",
    "operation_id": 351902
  }
}
```

### 輸出格式（direct）

```json
{
  "ok": true,
  "resource": "altnames",
  "mode": "direct",
  "operation": "create",
  "result": {
    "pk": { "c_personid": 1762, "c_alt_name_chn": "半山", "c_alt_name_type_code": 4 },
    "operation_id": 351903,
    "row": { "c_personid": 1762, "c_alt_name_chn": "半山", "c_alt_name_type_code": 4, "c_source": 7596, "c_pages": "31", "c_notes": "據宋史列傳", "c_created_by": "王小明", "c_created_date": "2026-08-14 11:02:35" }
  }
}
```

| 屬性名 | 屬性類型 | 說明 |
| ------ | ------ | ------ |
| result.pk | 物件 | **實際落庫的主鍵**（可能與送出的值不同，例如異體字被替換、或主鍵由系統配發），請以此為準 |
| result.status | 字串 | 只在 proposal 出現，值為 `proposal_created` |
| result.operation_id | 數字 | `operations` 表 id；proposal 模式即提案編號 |
| result.row | 物件 | 只在 direct 出現，為寫入後從資料庫回讀的完整列 |
| notices | 陣列 | 只在伺服器做過**異體字替換**或**經緯度歸零**（空白／零值寫成 `NULL`，見 13.1）時出現，**成功與失敗（409／422）回應都可能有**（Unicode NFC、拼音 `v→ü`、括號正規化等改寫是靜默的，不會有 `notices`） |

**回應欄位的例外（請以「可能不存在」的方式讀取）**：

| 資源 | 例外 |
| ------ | ------ |
| `possessions`、`postings`、`basicinformation` | direct 的 `result` **沒有 `operation_id`**（只有 `pk` 與 `row`） |
| `possessions`、`postings` | proposal 的 `result` **沒有 `pk`**（主鍵尚未配發，要等核准），只有 `status` 與 `operation_id` |
| `sources` | direct 也有 `result.status`，值為 `created`（不是 `proposal_created`） |

---

## 七、修改記錄

### `POST /api/v2/mutate`

修改一列，**PATCH 語義**：只送要改的欄位，未送的欄位保持原值（詳見 4.3）。`operation` 預設 `update`；也可帶 `create` 或 `delete` 走對應流程（此時行為與第六、八章相同，但 `changes` 鍵仍必須存在）。

### 輸入參數

| 參數名 | 參數類型 | 必填 | 說明 |
| ------ | ------ | ------ | ------ |
| resource | 字串 | ✔ | 見 4.5 |
| mode | 字串 | — | `direct`（預設）或 `proposal` |
| operation | 字串 | — | 預設 `update` |
| person_id | 數字 | ✔ | 該列所屬人物 ID |
| target.pk | 物件 | ✔ | 目標列**現有**的完整複合主鍵 |
| changes | 物件 | ✔ | 要改的欄位；空物件回 422 `changes: empty` |
| meta.comment | 字串 | — | 提案說明／操作備註 |
| meta.force | 布林 | — | 僅用於鏡像衝突的二次確認（見〈社會關係與親屬的互逆鏡像〉） |

行為要點：

- **改鍵**：`changes` 內含主鍵欄位即為改鍵。後端會先檢查新主鍵是否已被占用（409 `target.pk: conflict`），`proposal` 模式則回 `目標主鍵已存在，無法建立提案`。
- **無變更即拒**：送出的值與現值完全相同（以字串比對）會回 422 `changes: no_effective_changes`，不會產生空操作記錄。
- **白名單**：多數資源對白名單外欄位整筆 422；少數靜默丟棄（見 4.6 的警告）。
- `direct` 模式會由系統蓋 `c_modified_by` / `c_modified_date`；回應的 `result.updated_fields` 只列使用者實際變更的欄位，不含這兩個稽核欄。

### 輸入示例（眾包帳號提交修改提案：補一筆地址的備註與出處頁碼）

```json
POST /api/v2/mutate
Content-Type: application/json
Accept: application/json
Authorization: Bearer <token>

{
  "resource": "addresses",
  "mode": "proposal",
  "operation": "update",
  "person_id": 1762,
  "target": {
    "pk": { "c_personid": 1762, "c_addr_id": 100513, "c_addr_type": 1, "c_sequence": 1 }
  },
  "changes": {
    "c_pages": "31-32",
    "c_notes": "據宋史列傳補正"
  },
  "meta": { "comment": "補出處頁碼" }
}
```

### 輸出格式（proposal）

```json
{
  "ok": true,
  "resource": "addresses",
  "mode": "proposal",
  "operation": "update",
  "result": {
    "pk": { "c_personid": 1762, "c_addr_id": 100513, "c_addr_type": 1, "c_sequence": 1 },
    "updated_fields": ["c_pages", "c_notes"],
    "status": "proposal_updated",
    "operation_id": 351904
  }
}
```

### 輸出格式（direct）

```json
{
  "ok": true,
  "resource": "addresses",
  "mode": "direct",
  "operation": "update",
  "result": {
    "pk": { "c_personid": 1762, "c_addr_id": 100513, "c_addr_type": 1, "c_sequence": 1 },
    "updated_fields": ["c_pages", "c_notes"],
    "operation_id": 351905,
    "row": { "c_personid": 1762, "c_addr_id": 100513, "c_addr_type": 1, "c_sequence": 1, "c_pages": "31-32", "c_notes": "據宋史列傳補正", "c_modified_by": "王小明", "c_modified_date": "2026-08-14 11:10:02" }
  }
}
```

| 屬性名 | 屬性類型 | 說明 |
| ------ | ------ | ------ |
| result.pk | 物件 | **改鍵後的新主鍵**（未改鍵時與送出的相同） |
| result.updated_fields | 陣列 | 本次變更的欄位名；direct 模式已排除自動蓋的 `c_modified_*`。**可能包含非資料表欄位**（`c_addr`、`c_addr_id`、`c_kinship_pair`、`c_assocship_pair`、`c_assoc_kinship_pair`），不要無條件當成資料表欄位處理 |
| result.status | 字串 | 只在 proposal 出現，值為 `proposal_updated` |
| result.row | 物件 | 只在 direct 出現，為更新後從資料庫回讀的完整列 |

**回應欄位的例外**：

| 情況 | 例外 |
| ------ | ------ |
| `sources` 的 update | direct 也有 `result.status`（值 `updated`），且**沒有 `updated_fields`** |
| 只改副表或只改互逆配對碼的 update（`changes` 內只有 `c_addr` / `c_addr_id` / `c_addr_cleared` / `c_assocship_pair` / `c_kinship_pair` / `c_assoc_kinship_pair`） | 走旁路，direct 的 `result` 只有 `pk` 與 `updated_fields`，**沒有 `operation_id`、沒有 `row`**。適用 `events`、`postings`、`possessions`、`associations`、`kinship` |
| `events` 的「只改地點」direct | 除了回應較精簡，這條路徑**不寫 `operations` 也不寫 `audit_log`**（是既有行為，與 4.7 的通則不同） |

---

## 八、刪除記錄

### `POST /api/v2/delete`

刪除一列。`operation` 固定為 `delete`。

### 輸入參數

| 參數名 | 參數類型 | 必填 | 說明 |
| ------ | ------ | ------ | ------ |
| resource | 字串 | ✔ | 見 4.5 |
| mode | 字串 | — | `direct`（預設）或 `proposal` |
| person_id | 數字 | ✔ | 該列所屬人物 ID |
| target.pk | 物件 | ✔ | 目標列的完整複合主鍵 |
| meta.comment | 字串 | — | 提案說明／操作備註 |
| meta.force | 布林 | — | 確認一併刪除對面多筆反向鏡像列；**只有 `kinship` 會讀這個旗標**（見〈社會關係與親屬的互逆鏡像〉） |
| changes | — | — | 不需要；帶了會被忽略 |

行為要點：

- 目標列不存在 → 404。
- **人物主檔（`basicinformation`）的刪除是軟刪除**：改名為 `<待删除>`，資料列仍在（見 4.5）。
- 資料庫層外鍵一律 `RESTRICT`（沒有 `ON DELETE CASCADE`），**不會由資料庫連鎖刪除**。若該列仍被其他資料引用，資料庫會擋下來（此時可能收到 500，請視為「不可刪除」而不是重試；`entry-code-type-rel` 另轉為 409 `referenced`，見 13.2a）。
- 但**應用層會顯式刪除該列自己的附屬子表**，且會逐列寫 operations／audit：
  - `possessions` → 一併刪 `POSSESSION_ADDR`
  - `postings` → 一併刪 `POSTED_TO_ADDR_DATA` 與 `POSTING_DATA`
  - `associations`／`kinship` → 一併處理對面的互逆鏡像列（見〈社會關係與親屬的互逆鏡像〉）
  刪除前請把這些連帶影響算進去。
- `associations`／`kinship` 的刪除會同時處理對面的互逆鏡像列，但兩者行為**不同**：
  - `kinship`：對面命中多筆時回 409 `mirror_delete_multiple`，須確認後帶 `meta.force` 重送；配對碼缺失時 fail-closed 回 422 `mirror_integrity`。
  - `associations`：不使用 `meta.force`；若無法定位對面鏡像列會**靜默跳過**（不報錯），有可能留下孤兒鏡像列。刪完社會關係建議另外確認對方人物那一側。
  詳見〈社會關係與親屬的互逆鏡像〉。

### 輸入示例

（注意：本例假設該別名列**已存在於資料表**。若第六章的新增是走 `proposal`，那筆資料在核准前並不存在，此時刪除會回 404。）

```json
POST /api/v2/delete
Content-Type: application/json
Accept: application/json
Authorization: Bearer <token>

{
  "resource": "altnames",
  "mode": "proposal",
  "person_id": 1762,
  "target": {
    "pk": { "c_personid": 1762, "c_alt_name_chn": "半山", "c_alt_name_type_code": 4 }
  },
  "meta": { "comment": "重複別名，建議刪除" }
}
```

### 輸出格式

```json
{
  "ok": true,
  "resource": "altnames",
  "mode": "proposal",
  "operation": "delete",
  "result": {
    "pk": { "c_personid": 1762, "c_alt_name_chn": "半山", "c_alt_name_type_code": 4 },
    "status": "proposal_deleted",
    "operation_id": 351906
  }
}
```

`direct` 模式的回應沒有 `status`，只有 `pk` 與 `operation_id`（刪除後無列可回讀，故無 `row`）。**例外**：`possessions` 與 `postings` 的 direct 刪除回應只有 `pk`，沒有 `operation_id`。

---

## 九、各資源欄位參考

本章逐資源列出 `target.pk` 欄位與可寫欄位白名單。**白名單以外的欄位不要送**（多數會整筆 422）。

通用約定：

- 「create 白名單」是 `target.pk` + `changes` 合併後允許保留的欄位；「update 白名單」是 `changes` 允許的欄位。
- 稽核欄（`c_created_by`／`c_created_date`／`c_modified_by`／`c_modified_date`）一律**不可送**，由系統蓋章。
- 標記為「哨兵欄」的碼／外鍵欄位，送 `null`／空字串／`-999` 都會被正規化為 `"0"`（未詳），不會寫入 null。**`create` 更進一步：連「不送這個欄位」也會落 `"0"`**（對齊舊表單「空欄送 0」的語義），所以不要期待省略就會留 `null`。
- 有三個資源另有「地點副表」，用 `changes` 內的專用鍵表達（不是普通純量欄位）：`events` 與 `possessions` 用 `c_addr_id`（陣列）、`postings` 用 `c_addr`（陣列）。`update` 時可用 `c_addr_cleared: "1"` 表示清空該副表。`proposal` 模式下這些內容存在提案的 `__proposal_aux`，核准時才寫入副表。

### 9.1 basicinformation（BIOG_MAIN，人物主檔）

- `target.pk`：`c_personid`
- **create**（只支援 `direct`）可寫欄位：`c_personid`、`c_name_chn`、`c_name`、`c_name_proper`、`c_name_rm`、`c_surname_chn`、`c_mingzi_chn`、`c_surname`、`c_mingzi`、`c_surname_proper`、`c_mingzi_proper`、`c_surname_rm`、`c_mingzi_rm`、`c_female`、`c_index_year`、`c_index_year_type_code`、`c_index_year_source_id`、`c_index_addr_id`、`c_index_addr_type_code`、`c_dy`、`c_by_intercalary`、`c_birthyear`、`c_by_nh_code`、`c_by_nh_year`、`c_by_range`、`c_by_month`、`c_by_day`、`c_by_day_gz`、`c_dy_intercalary`、`c_deathyear`、`c_dy_nh_code`、`c_dy_nh_year`、`c_dy_range`、`c_dy_month`、`c_dy_day`、`c_dy_day_gz`、`c_death_age`、`c_death_age_range`、`c_fl_earliest_year`、`c_fl_ey_nh_code`、`c_fl_ey_nh_year`、`c_fl_ey_notes`、`c_fl_latest_year`、`c_fl_ly_nh_code`、`c_fl_ly_nh_year`、`c_fl_ly_notes`、`c_ethnicity_code`、`c_household_status_code`、`c_tribe`、`c_choronym_code`、`c_notes`
  - 白名單外的欄位會被**靜默丟棄**（不報錯，回應仍是 200）。
  - 這份清單與 **update** 可寫集合對稱：凡是 `mutate` 寫得進去的欄，`create` 也收得下，不需要「先 create 再 mutate 補寫」。（生卒年月日六欄 `c_birthyear`／`c_deathyear`／`c_by_month`／`c_dy_month`／`c_by_day`／`c_dy_day` 一度只有 update 收，現已補齊；兩端對稱由 `tests/Feature/MutationCreateUpdateParityTest.php` 機械把關。）反方向的差集只有姓名合併欄與 `c_personid`，理由見 update 段。
- create 的 `c_personid` 由呼叫方指定（不是自動配發），且必須：非 0、尚未存在、且 `c_personid - 目前最大 c_personid ≤ 10000`，否則 422（`c_personid: required` / `exists` / `too_large`）。
- **update** 可寫欄位：BIOG_MAIN 除下列黑名單外的所有欄位。黑名單＝`c_personid`、`c_name_chn`、`c_name`、`c_name_proper`、`c_name_rm` 與四個稽核欄。
  - 姓名不能直接改：`c_name_chn` 等合併欄由 `c_surname_chn` + `c_mingzi_chn`（及對應拼音分欄）自動組出，請改分欄。
  - `c_mingzi_chn`／`c_mingzi` 若原值非空，**不可清空**（會 422）；原本為空者可維持為空。
  - 部分外鍵欄（`c_dy`、`c_by_nh_code`、`c_dy_nh_code`、`c_ethnicity_code`、`c_choronym_code`、`c_household_status_code` 等，共 13 欄）在收到空字串時會被寫成 `null`（不是 `0`）；其餘外鍵欄不在此清單內。
  - 另有兩條範圍驗證（direct 與 proposal 皆套用）：`c_index_year` 限 -3000～3000、`c_death_age` 限 0～200，超出即 422。
  - 未知欄位與黑名單欄位都會被靜默丟棄（見 4.6 警告）；但若 `changes` **只**含這類欄位、過濾後什麼都不剩，則回 422 `changes: no_supported_fields`。
  - `direct` 的 `update` 若送出的值與現值完全相同，回 422 `changes: no_effective_changes`（不會寫入、不會記 operation）；但 `proposal` 沒有這道守衛，同值也會成立一筆提案。
  - `result.updated_fields` 列的是「你送出且通過白名單的欄位」，不是「值真的變了的欄位」。
- **delete**（只支援 `direct`）：軟刪除，`c_name_chn` 改為 `<待删除>`。
- proposal：只有 `update` 支援；`create`／`delete` 回 501。

### 9.2 altnames（ALTNAME_DATA，別名）

- `target.pk`：`c_personid`、`c_alt_name_chn`、`c_alt_name_type_code`（3-key，**不含** `c_sequence`）
- **update** 白名單：`c_alt_name_chn`、`c_alt_name`、`c_alt_name_type_code`、`c_source`、`c_pages`、`c_notes`、`c_sequence`
- **create** 白名單：同上再加 `c_personid`
- 哨兵欄：`c_source`（另 `c_alt_name_type_code` 的 `-999` 會轉 `0`）
- 特殊行為（都會靜默改寫送出的值）：
  - `c_alt_name_chn` 與 `c_alt_name` 都會做括號正規化（全角轉半角、括號前後補空格）。
  - `c_alt_name_chn` 另會做**異體字嚴格替換**（strict：人名／別名欄專用的較少規則集，允許保留較多異體字）；因為它同時是主鍵欄，替換後的值才是落庫主鍵——**請以回應的 `result.pk` 為準**。
  - 同一列的其他文本欄（例如 `c_notes`、`c_pages`）走**全量規則**（lenient），所以會有 `c_alt_name_chn` 保留某個異體字、而 `c_notes` 裡同一個字被替換的情形——這是刻意的。
  - 若正規化後與同類型的既有別名撞主鍵，回 409（訊息會說明需先手動整理）。
  - 寫入成功後會同步重建姓名全文檢索索引（`CBDB__NAME_FTS`），這是預期的副作用。

### 9.3 addresses（BIOG_ADDR_DATA，地址）

- `target.pk`：`c_personid`、`c_addr_id`、`c_addr_type`、`c_sequence`
- **update** 白名單：`c_addr_id`、`c_addr_type`、`c_firstyear`、`c_lastyear`、`c_sequence`、`c_notes`、`c_source`、`c_pages`、`c_natal`、`c_fy_nh_code`、`c_fy_nh_year`、`c_fy_range`、`c_fy_intercalary`、`c_fy_month`、`c_fy_day`、`c_fy_day_gz`、`c_ly_nh_code`、`c_ly_nh_year`、`c_ly_range`、`c_ly_intercalary`、`c_ly_month`、`c_ly_day`、`c_ly_day_gz`
- **create** 白名單：同上再加 `c_personid`
- 哨兵欄：`c_addr_id`、`c_source`

### 9.4 entries（ENTRY_DATA，入仕）

- `target.pk`（10-key）：`c_personid`、`c_entry_code`、`c_sequence`、`c_kin_code`、`c_assoc_code`、`c_kin_id`、`c_year`、`c_assoc_id`、`c_inst_code`、`c_inst_name_code`
- **未詳的主鍵欄一律送 `0`**（10 個欄位都必須出現在 `target.pk`）。
- **update** 白名單：`c_entry_code`、`c_sequence`、`c_kin_code`、`c_assoc_code`、`c_kin_id`、`c_year`、`c_assoc_id`、`c_inst_code`、`c_inst_name_code`、`c_entry_addr_id`、`c_source`、`c_pages`、`c_notes`、`c_entry_nh_id`、`c_entry_nh_year`、`c_entry_range`、`c_exam_rank`、`c_attempt_count`、`c_exam_field`、`c_parental_status_code`、`c_age`、`c_posting_notes`
- **create** 白名單：同上再加 `c_personid`
- 哨兵欄：`c_source`、`c_entry_addr_id`

### 9.5 statuses（STATUS_DATA，社會區分）

- `target.pk`：`c_personid`、`c_sequence`、`c_status_code`
- **update** 白名單：`c_status_code`、`c_sequence`、`c_source`、`c_pages`、`c_notes`、`c_supplement`、`c_firstyear`、`c_fy_nh_code`、`c_fy_nh_year`、`c_fy_range`、`c_lastyear`、`c_ly_nh_code`、`c_ly_nh_year`、`c_ly_range`
- **create** 白名單：同上再加 `c_personid`
- 哨兵欄：`c_source`

### 9.6 events（EVENTS_DATA，事件）

- `target.pk`：`c_personid`、`c_sequence`、`c_event_code`
- **update** 白名單：`c_event_code`、`c_sequence`、`c_source`、`c_pages`、`c_notes`、`c_year`、`c_month`、`c_day`、`c_day_ganzhi`、`c_nh_code`、`c_nh_year`、`c_yr_range`、`c_intercalary`、`c_role`、`c_event`
- **create** 白名單：同上再加 `c_personid`
- 哨兵欄：`c_source`
- **地點副表**：`changes.c_addr_id` 可送**陣列**（事件地點 ID 列表），寫入 `EVENTS_ADDR`；`update` 可用 `c_addr_cleared: "1"` 清空。它刻意不在純量白名單內，但**送出不會 422**，會被當副表處理。`proposal` 模式存於 `__proposal_aux`，核准時才寫入。
- 注意：`changes` 內**只有**地點副表鍵的 direct 更新走旁路，不寫 `operations` 也不寫 `audit_log`（見第七章的回應例外表）。

### 9.7 associations（ASSOC_DATA，社會關係）

- `target.pk`（9-key）：`c_personid`、`c_assoc_code`、`c_assoc_id`、`c_kin_code`、`c_kin_id`、`c_assoc_kin_code`、`c_assoc_kin_id`、`c_text_title`、`c_assoc_first_year`
- **主鍵哨兵值**：數值欄未詳送 `0`；`c_text_title` 未詳送 `[n/a]`；`c_assoc_first_year` 未詳送 `-9999`。
- **update** 白名單：`c_assoc_code`、`c_assoc_id`、`c_kin_code`、`c_kin_id`、`c_assoc_kin_code`、`c_assoc_kin_id`、`c_text_title`、`c_assoc_first_year`、`c_assoc_last_year`、`c_assoc_fy_nh_code`、`c_assoc_fy_nh_year`、`c_assoc_fy_range`、`c_assoc_fy_intercalary`、`c_assoc_fy_month`、`c_assoc_fy_day`、`c_assoc_fy_day_gz`、`c_assoc_ly_nh_code`、`c_assoc_ly_nh_year`、`c_assoc_ly_range`、`c_assoc_ly_intercalary`、`c_assoc_ly_month`、`c_assoc_ly_day`、`c_assoc_ly_day_gz`、`c_source`、`c_pages`、`c_notes`、`c_sequence`、`c_assoc_count`、`c_topic_code`、`c_occasion_code`、`c_tertiary_personid`、`c_tertiary_type_notes`、`c_assoc_claimer_id`、`c_addr_id`、`c_inst_code`、`c_inst_name_code`
- **create** 白名單：同上再加 `c_personid`
- 哨兵欄：`c_source`
- **額外可送的非資料表欄位**（互逆鏡像用，見〈社會關係與親屬的互逆鏡像〉）：`c_assocship_pair`、`c_kinship_pair`、`c_assoc_kinship_pair`。未送時後端會以代碼表的權威反向碼（`ASSOC_CODES.c_assoc_pair`／`KINSHIP_CODES.c_kin_pair1`）自動補齊。**這三個欄位不做有效性驗證**（送不存在的碼會被靜默接受並寫進鏡像列），與 `kinship` 的 `c_kinship_pair` 會驗證的行為不同——請自行確認送的是合法配對碼。
- **這個資源的寫入會同時動到對方人物的那一列**（互逆鏡像），詳見〈社會關係與親屬的互逆鏡像〉。`update` 的「補建缺失鏡像」只在**顯式送了任一 pair 欄位**時才啟用；只改備註等欄位不會臆造鏡像。
- 兩個哨兵主鍵欄的 `update` 例外：送 `c_text_title: null` 或 `c_assoc_first_year: null` **不會清空**，會被還原成 `[n/a]`／`-9999`。
- **「未詳」人物不得作為關係的擁有者或對象**：`person_id` 或 `c_assoc_id` 為「未詳」人物（轉為整數後等於 `0` 或 `-999`）一律 422 `unknown_person_not_allowed`（`create` 與 `update` 皆然）。自 2026-09 起，**核准既有的 pending proposal** 若命中同一條件也會被中止——提案維持 `pending`、資料完全未動，審核者會看到理由訊息（提案不會被自動退回）。

### 9.8 kinship（KIN_DATA，親屬關係）

- `target.pk`：`c_personid`、`c_kin_id`、`c_kin_code`
- **update** 白名單：`c_kin_code`、`c_kin_id`、`c_source`、`c_pages`、`c_notes`、`c_autogen_notes`
- **create** 白名單：同上再加 `c_personid`
- 哨兵欄：`c_source`
- **額外可送的非資料表欄位**：`c_kinship_pair`（指定反向親屬碼）。未送時以 `KINSHIP_CODES.c_kin_pair1` 推導；送了不合法的配對碼會回 422（此回應**只有 `message`、沒有 `errors`**），且因為檢查發生在寫入之前，資料完全未動。
- **這個資源的寫入會同時動到對方人物的那一列**（互逆鏡像），詳見〈社會關係與親屬的互逆鏡像〉。與 `associations` 不同，`kinship` 的 `update` **不會**補建缺失的鏡像列（只同步已存在的那一列）。
- **「未詳」人物不得作為親屬關係的擁有者或對象**：`person_id` 或 `c_kin_id` 為「未詳」人物（轉為整數後等於 `0` 或 `-999`）一律 422 `unknown_person_not_allowed`（`create` 與 `update` 皆然）。核准既有 pending proposal 時同樣會被中止，語義同 9.7。

### 9.9 possessions（POSSESSION_DATA，財產）

- `target.pk`：`c_possession_record_id`（單一流水號主鍵）
- **create**：`c_possession_record_id` 由系統配發，`target.pk` 送空物件 `{}`。
- **`person_id` 不可為「未詳」人物**（判定是「**轉為整數後**等於 `0` 或 `-999`」，與資料庫寫入 INTEGER 欄的轉型一致，所以 `"0e10"`、`"-999.0"`、`0.5` 這類也會被擋——它們落庫後就是 `0`／`-999`），`create` 與 `update` 皆然（422 `person_id: invalid`）；`update` 含「只送 `c_addr_id`」那條僅改地址的路徑。歷史上已存在的 `c_personid = 0` 髒列因此**只能刪、不能改**（`c_personid` 本來就是不可改的定位欄，修復手段是刪除後重建）。
- **create／update** 白名單：`c_sequence`、`c_possession_act_code`、`c_possession_desc`、`c_possession_desc_chn`、`c_quantity`、`c_measure_code`、`c_possession_yr`、`c_possession_nh_code`、`c_possession_nh_yr`、`c_possession_yr_range`、`c_source`、`c_pages`、`c_notes`
- 哨兵欄：`c_source`、`c_measure_code`、`c_possession_act_code`
- **地址副表**：`changes.c_addr_id` 可送**陣列**（地點 ID 列表），寫入 `POSSESSION_ADDR`；`update` 可用 `c_addr_cleared: "1"` 清空；proposal 模式存於提案的 `__proposal_aux`，核准時才寫入。
- create 對白名單外欄位是**靜默丟棄**（不報錯）；`target.pk` 也**完全被忽略**——就算送了 `c_possession_record_id`，系統仍會配發新的 id。
- 新增提案沒有重複防呆，重送會產生多筆提案（見 4.2）。

### 9.10 texts（BIOG_TEXT_DATA，著述）

- `target.pk`：`c_personid`、`c_textid`、`c_role_id`
- **update** 白名單：`c_textid`、`c_role_id`、`c_source`、`c_pages`、`c_notes`
- **create** 白名單：同上再加 `c_personid`
- 哨兵欄：`c_textid`、`c_source`
- `c_textid` 對應 `TEXT_CODES`，可用 `GET /api/v2/texts?ids=...` 查詢（見〈其他開放端點〉）。

### 9.11 postings（POSTED_TO_OFFICE_DATA，任官）

- `target.pk`：`c_office_id`、`c_posting_id`（**不含** `c_personid`）
- **create**：`c_posting_id` 由系統配發，`target.pk` 送空物件 `{}`，但**必須在 `changes` 內帶 `c_office_id`**（否則 422 `changes: c_office_id required`）。
- **`person_id` 不可為「未詳」人物**（判定是「**轉為整數後**等於 `0` 或 `-999`」，與資料庫寫入 INTEGER 欄的轉型一致，所以 `"0e10"`、`"-999.0"`、`0.5` 這類也會被擋——它們落庫後就是 `0`／`-999`），`create` 與 `update` 皆然（422 `person_id: invalid`）；`update` 含「只送 `c_addr`」那條僅改地址的路徑。歷史上已存在的 `c_personid = 0` 髒列因此只能刪、不能改。
- **create／update** 白名單：`c_office_id`、`c_sequence`、`c_source`、`c_pages`、`c_notes`、`c_firstyear`、`c_fy_nh_code`、`c_fy_nh_year`、`c_fy_range`、`c_fy_intercalary`、`c_fy_month`、`c_fy_day`、`c_fy_day_gz`、`c_lastyear`、`c_ly_nh_code`、`c_ly_nh_year`、`c_ly_range`、`c_ly_intercalary`、`c_ly_month`、`c_ly_day`、`c_ly_day_gz`、`c_appt_code`、`c_assume_office_code`、`c_dy`、`c_inst_code`、`c_inst_name_code`、`c_office_category_id`
- 哨兵欄：`c_source`、`c_appt_code`
- **任官地址副表**：`changes.c_addr` 可送**陣列**（任官地點），寫入 `POSTED_TO_ADDR_DATA`；`update` 可用 `c_addr_cleared: "1"` 清空；proposal 模式存於 `__proposal_aux`，核准時才寫入。
- create 對白名單外欄位是**靜默丟棄**；`target.pk` 也**完全被忽略**（`c_posting_id` 一律由系統配發）。
- 新增提案的重複防呆只看 `c_office_id`：同一官職上任何人的待審新增提案都會互擋，錯誤鍵是 `changes: pending_proposal_exists`。

### 9.12 social_institutions（BIOG_INST_DATA，社會機構）

- `target.pk`：`c_personid`、`c_inst_code`、`c_inst_name_code`、`c_bi_role_code`
- **update** 白名單：`c_inst_code`、`c_inst_name_code`、`c_bi_role_code`、`c_source`、`c_pages`、`c_notes`、`c_bi_begin_year`、`c_bi_by_nh_code`、`c_bi_by_nh_year`、`c_bi_by_range`、`c_bi_end_year`、`c_bi_ey_nh_code`、`c_bi_ey_nh_year`、`c_bi_ey_range`
- **create** 白名單：同上再加 `c_personid`
- 哨兵欄：`c_source`
- 別名注意：`socialinst` 只有 `create`／`delete` 接受；`update` 請用 `social_institutions`、`social_institution` 或 `biog_inst_data`。

### 9.13 sources（BIOG_SOURCE_DATA，出處）

- `target.pk`：`c_personid`、`c_textid`、`c_pages`
- `c_pages` 是唯一允許為空的主鍵欄（寫入端會正規化為空字串）；但 `/api/v2/get` 不接受空值（見第五章注 2）。
- **可寫欄位**：`c_notes`、`c_main_source`、`c_self_bio`（後兩者是 0／1 布林旗標，`create` 未送時預設 `0`），另 `c_textid` 與 `c_pages` 可改鍵。
- `c_personid` **不可改鍵**（不能把出處搬到別的人物），送了不同值回 422 `changes.c_personid: immutable`。
- `update` 時 `target.pk` 必須含全部三個主鍵鍵名（缺少回 422 `target.pk.<欄名>: required`），且必須有實質變更（改鍵或可寫欄位之一），否則 422 `changes: no_supported_fields`；若送出的值與現值相同則回 422 `changes: no_effective_changes`。
- `c_textid` 必須存在於 `TEXT_CODES`，否則 422 `c_textid: invalid`。
- `resource` 別名不對稱：**`create`／`update` 只接受 `sources`**；`delete` 另接受 `source`、`biog_source_data`。
- `create` 時 `changes` 內的 `c_textid`／`c_pages` **優先於 `target.pk`**，兩者不一致會以 `changes` 落庫（與其他資源相反，請只在一處給值）。
- `c_pages` 會被 `trim()`；`c_main_source`／`c_self_bio` 以整數轉型收下，非數字字串會靜默變成 `0`。
- 人物不符的錯誤鍵是 `target.pk.c_personid: mismatch` 或 `changes.c_personid: mismatch`（不是其他資源的 `person_id: mismatch`）。
- 待審提案檢查在 `mode` 分支之前，因此「同主鍵已有待審新增提案」時連 `mode=direct` 的 `create` 也會 409；`update` 沒有這道檢查。
- 白名單外欄位是**靜默丟棄**。
- 回應形狀與其他資源不同：direct 也帶 `result.status`（`created`／`updated`），且 update 的 direct 回應**沒有 `updated_fields`**。

### 9.14 merged-person（MERGED_PERSON_DATA，合併人物記錄）

- `target.pk`：`c_personid`、`c_merged_from_personid`
- 只支援 `create` 與 `delete`（沒有 `update`），`direct`／`proposal` 皆可。
- **create** 白名單：`c_personid`、`c_merged_from_personid`、`c_notes`、`c_source`、`c_pages`
- `/api/v2/get` **不支援**此資源（寫得進去、讀不回來）。

---

## 十、批次寫入

### `POST /api/v2/batch_mutate`

一個請求送多筆變更，逐筆分派到與單筆端點相同的 handler——校驗、授權與稽核行為都與單筆端點**完全一致**（因此 `mode=direct` 才寫資料列＋`operations`＋`audit_log`，`mode=proposal` 只寫一筆提案 `operations`）。用途是減少 HTTP 往返，不是繞過任何檢查。

這也是大量寫入的**正確做法**，但請先讀 1.3 的節流建議：本端點的應用程式路由層同樣沒有 throttle，**送出後要等回應再發下一個**（不要按固定節拍或並發送出）；`items` 的 500 筆是硬上限而非建議值，每批該放多少取決於 `mode` 與資源型別（1.3 有分級建議，`mode=direct` 的關係類與聚合類最貴）。單一請求若撞上部署環境的執行時間上限而被中斷，非原子模式下已處理的筆數仍會落庫，屆時必須先對帳而不是重送整批。

**與單筆端點的唯一差異**：批次對 `operation` 不是 `delete` 的每一筆都要求 `changes` 鍵存在，而單筆 `POST /api/v2/create` 允許省略 `changes`。把可用的 create 請求搬進 `items` 時，記得補上 `"changes": {}`。

### 輸入參數

| 參數名 | 參數類型 | 必填 | 說明 |
| ------ | ------ | ------ | ------ |
| items | 陣列 | ✔ | 每個元素是一筆變更，欄位與單筆端點相同（`resource`／`mode`／`operation`／`person_id`／`target.pk`／`changes`／`meta`）。空陣列回 422 `items: required`；**上限 500 筆**，超過回 422 `items: ["too_many", "max:500", "count:N"]` |
| atomic | 布林 | — | 預設 `false`。`true` 表示整批放在同一個交易，任一筆失敗即整批回滾 |
| resource | 字串 | — | 頂層預設值，逐筆可覆寫 |
| mode | 字串 | — | 同上（外部提交者建議在頂層設 `"proposal"`，避免漏帶而變成 direct） |
| operation | 字串 | — | 同上，未指定時逐筆預設 `update` |
| meta | 物件 | — | 同上 |

各筆的 `changes`：`operation` 不是 `delete` 時必填（該筆回 422 `changes: required`）；`delete` 可省略。

### 輸入示例（一次送兩筆提案）

```json
POST /api/v2/batch_mutate
Content-Type: application/json
Accept: application/json
Authorization: Bearer <token>

{
  "mode": "proposal",
  "meta": { "comment": "批次補正出處" },
  "items": [
    {
      "resource": "altnames",
      "operation": "update",
      "person_id": 1762,
      "target": { "pk": { "c_personid": 1762, "c_alt_name_chn": "半山", "c_alt_name_type_code": 4 } },
      "changes": { "c_pages": "31" }
    },
    {
      "resource": "addresses",
      "operation": "update",
      "person_id": 1762,
      "target": { "pk": { "c_personid": 1762, "c_addr_id": 100513, "c_addr_type": 1, "c_sequence": 1 } },
      "changes": { "c_notes": "據宋史列傳補正" }
    }
  ]
}
```

注意兩件事：

- 頂層的 `person_id` **不會**被當成逐筆預設（只有 `resource`／`mode`／`operation`／`meta` 會），每一筆都必須自己帶 `person_id`。
- 頂層 `meta` 與逐筆 `meta` 是**取代關係、不會合併**：某一筆自帶 `meta` 時，頂層 `meta` 對那一筆整包失效。

### 輸出格式（非原子模式）

```json
{
  "ok": true,
  "atomic": false,
  "summary": { "total": 2, "ok": 2, "failed": 0 },
  "results": [
    { "index": 0, "http_status": 200, "ok": true, "resource": "altnames", "mode": "proposal", "operation": "update", "result": { "...": "同單筆端點" } },
    { "index": 1, "http_status": 200, "ok": true, "resource": "addresses", "mode": "proposal", "operation": "update", "result": { "...": "同單筆端點" } }
  ]
}
```

| 屬性名 | 屬性類型 | 說明 |
| ------ | ------ | ------ |
| ok | 布林 | **是否全部成功**；有任一筆失敗即為 `false` |
| atomic | 布林 | 回填本次是否為原子模式 |
| summary.total / ok / failed | 數字 | 總筆數／成功數／失敗數 |
| results | 陣列 | 逐筆結果，順序與 `items` 相同 |
| results[i].index | 數字 | 對應 `items` 的索引 |
| results[i].http_status | 數字 | 該筆若單獨呼叫時的 HTTP 狀態碼 |
| results[i].ok | 布林 | 該筆是否成功；其餘欄位即單筆端點的回應內容（失敗時為 `message` 與 `errors`） |

> **⚠️ 非原子模式的 HTTP 狀態碼永遠是 200**，即使每一筆都失敗。**必須檢查 body 的 `ok`／`summary.failed`／逐筆 `results[i].ok`**，只看狀態碼會把整批失敗當成成功。例如眾包帳號漏帶 `mode` 時，每一筆都會是 403，但整體仍回 200。

「永遠 200」只適用於**逐筆**結果。下列是**整批層級**的失敗，會直接回非 200 且沒有 `results`：未登入 401、帳號未啟用 403、缺 `items` 或超過 500 筆的 422。

### 輸出格式（原子模式失敗）

任一筆失敗時整批回滾，回 **409**：

```json
{
  "ok": false,
  "atomic": true,
  "message": "批次原子模式：某筆失敗，整批已回滾",
  "failed_index": 1,
  "failed": { "index": 1, "http_status": 422, "ok": false, "message": "...", "errors": {} },
  "results": [ "已執行（但已回滾）的逐筆結果" ]
}
```

原子模式失敗的回應**沒有 `summary`**，且 `results` 只包含「執行到失敗那一筆為止」的結果（後面的筆根本沒跑）。全部成功時，回應與非原子模式相同（`atomic` 為 `true`）。

### 其他注意事項

- 逐筆可能出現的其他狀態：
  - `http_status: 501` — 該筆的 `resource`／`mode`／`operation` 組合不支援；此時 `errors` 是**扁平字串映射** `{"resource":"...","mode":"...","operation":"..."}`，不是字串陣列。
  - `http_status: 422`、`errors.item = ["invalid"]` — 該筆不是物件。
  - `http_status: 500`、`errors.exception` — 該筆拋出未預期例外；非原子模式下不影響其他筆，原子模式下觸發整批回滾。
- 非原子模式下**成功的筆會即時落庫**，不會因為後面有筆失敗而回滾。
- 逐筆的提案占位檢查仍然生效：同一批次內若有兩筆針對同一主鍵的同種提案，第二筆會 409。
- 批次沒有降低授權要求：眾包帳號的每一筆都必須是 `mode=proposal`。

---

## 十一、提案重新提交

### `POST /api/v2/proposals/{operation}/resubmit`

修改一筆已送出的提案。實作方式是「撤回舊提案 ＋ 用完全相同的提交流程重發」，兩者在單一交易內完成。

> **外部 Bearer 客戶端無法呼叫此端點**（不在 CSRF 豁免清單內，會收到 419，見 1.2）。這裡記錄它是為了說明站內「修改提案」的語義，以及為什麼被駁回的新增提案需要站內協助才能解除占位。

### 路徑參數

| 參數名 | 說明 |
| ------ | ------ |
| operation | 舊提案在 `operations` 表的 id（即當初回應的 `result.operation_id`） |

### 請求主體

與 `/api/v2/mutate`／`/api/v2/create` 相同的信封（`resource`、`operation`、`person_id`、`target.pk`、`changes`、`meta`），但 **`mode` 一律被強制為 `proposal`**（送 `direct` 也不會生效）。

`target.pk`、`changes`、`person_id` **三者都必填**，缺一即 422——`changes` 在此是**無條件必填**，即使重發的是刪除提案也要帶（可為空物件）。`operation` 缺省為 `update`：重發**新增**提案（含 13.4 聚合的新增提案）必須顯式帶 `"operation": "create"`，否則會被當成 update、以「target.pk 缺主鍵」422。

### 權限與狀態限制

| 條件 | 不符時 |
| ------ | ------ |
| 路徑上的提案 id 存在 | 404 |
| 已登入且帳號啟用 | 401／403 |
| 是提案人本人**或**具審核權者（啟用且非眾包帳號） | 403 `只有提案人或審核人可以修改提案` |
| 舊提案的 `op_type` 是 8（提案新增）或 9（提案修改） | 422 `operation: not_editable_proposal`（**刪除提案 op_type=10 不可重發**） |
| 舊提案的 `__review_status` 是 `pending` 或 `rejected` | 422 `operation: not_editable_status` |
| 送出的 `resource`／`operation` 有對應的 proposal handler | 501 `目前尚未支援此變更模式` |

### 行為

1. 舊提案標記為 `cancelled`，並在 `__proposal_meta` 記 `cancelled_at`／`cancelled_by`／`cancelled_by_id`／`cancel_reason`（固定為「已重新提交（修改提案）」，外部端可據此辨識這類 cancelled）。
2. 以 `mode=proposal` 重放對應 handler——與新提交走完全相同的驗證，因此「同主鍵已有待審提案」的護欄不會誤擋（舊提案已撤回）。
3. 新舊提案互相回鏈：舊提案記 `superseded_by`，新提案記 `resubmit_of`。
4. **任何一步失敗即整筆回滾**（舊提案回到原狀態），並把 handler 的欄位級錯誤原樣回傳。若新提案的資料表與舊提案不一致，也會整筆回滾並回 422（此回應只有 `message`、沒有 `errors`）。

三個契約保證：

- 重發**新增**提案時，payload 不會帶稽核欄（`c_created_by`／`c_created_date`／`c_modified_by`／`c_modified_date`）——舊介面曾整包回寫 payload 而把系統欄位灌成 null，這條就是治本點。重發**修改**提案時，payload 是「原資料列 merge 你的 `changes`」，因此仍會含原列的稽核欄；那是審計快照，核准落庫前會由系統重新蓋章，不會原樣回寫。
- 新提案的 `comment` 取**本次** `meta.comment`，不繼承舊提案的說明。
- 社會機構聚合提案（13.4）若舊提案帶了 `alt_names`、本次重發**沒帶**，會**沿用舊提案的 `alt_names`**——站內編輯頁沒有別名欄位，表單重送不會帶它，而它的語義是「沒帶＝不動」，不沿用就會在撤回舊提案時把別名變更靜默丟掉。重發明示帶了 `alt_names`（含 `[]`）則以本次為準；因此重發無法退回「不動別名」，只能給清單或 `[]`。

成功時的回應就是重發那筆提案的回應（形狀同第六／七章的 proposal 回應）。回鏈只在 handler 有回傳 `result.operation_id` 時建立。

### `DELETE /operations/{operation}/cancel`（站內撤回，資源無關）

提案人撤回自己的提案。與 resubmit 同樣**不對外部 Bearer 客戶端開放**（web session＋CSRF），記錄於此是為了說明語義：codes／人物提案的站內撤回走 **`app/codes/{table_name}/proposals/{operation}`**（以表名為路徑段；legacy 的 `codes/{table_name}/proposals/{operation}` 已於 Blade 下架環節 4b-4a 焊死成 **410**，且不再受 kill switch 控制），13.4 聚合提案的 `resource` 是聚合名、該路徑對它必 404，故站內對聚合提案改走此端點。規則相同：登入且帳號啟用、提案人本人、提案仍為 `pending`／`rejected`；成功後 `__review_status` 轉 `cancelled`，`__proposal_meta` 記 `cancelled_at`／`cancelled_by`／`cancelled_by_id`／`cancel_reason`（請求的 `reason`，可省略）。

另外，**審核端點（`/operations/{operation}/approve`／`reject`）只接受 `__review_status` 為 `pending` 的提案**，已核准／退回／撤回者回 409——已核准的提案再核准一次會把同一份變更再套用一遍。

---

## 十二、社會關係與親屬的互逆鏡像

`ASSOC_DATA`（社會關係）與 `KIN_DATA`（親屬關係）在 CBDB 是**雙向**資料：A 對 B 有一條關係，B 對 A 就該有一條互逆關係。因此**寫這兩個資源時，後端會在同一交易內連帶建立／更新／刪除「對方人物那一列」**。這是外部提交者最容易誤解、也最容易踩到 409 的地方。

### 12.1 鏡像列是怎麼組出來的

以 `associations` 的新增為例（**這張表是 `associations` 的行為，不可外推到 `kinship`**——親屬的鏡像列不寫 `c_kin_id`，由後端在補建時填回本人），鏡像列在原列基礎上做這些改寫：

| 欄位 | 鏡像列的值 |
| ------ | ------ |
| `c_personid` | 原列的 `c_assoc_id`（對方） |
| `c_assoc_id` | 原列的 `c_personid`（本人） |
| `c_assoc_code` | **反向關係碼** |
| `c_kin_code`／`c_assoc_kin_code` | 對應的反向親屬配對碼 |
| `c_kin_id`／`c_assoc_kin_id` | 一律被寫成本人的 `person_id` |

反向碼的來源：

1. 你在 `changes` 顯式送的 `c_assocship_pair`（社會關係）／`c_kinship_pair`（親屬）／`c_assoc_kinship_pair`；
2. 未送時，以代碼表的權威反向碼推導（`ASSOC_CODES.c_assoc_pair`、`KINSHIP_CODES.c_kin_pair1`）。

驗證行為**不對稱**：`kinship` 的 `c_kinship_pair` 會驗證是否為合法配對，不合法即 422 並整筆回滾（該回應只有 `message`，沒有 `errors`）；`associations` 的三個 pair 欄位**不驗證**，送錯會被寫進鏡像列。

### 12.2 何時會補建、何時只同步

| 操作 | 行為 |
| ------ | ------ |
| `associations` create | 對面沒有互逆列時**補建**；有則同步 |
| `associations` update | **只有顯式送了任一 pair 欄位時才補建**缺失的鏡像；只改備註等欄位則不臆造鏡像 |
| `kinship` create | 對面沒有互逆列時**補建** |
| `kinship` update | 一般情況**不補建**，只同步已存在的那一列；例外是「只送 `c_kinship_pair`、沒有任何 `KIN_DATA` 欄變更」的修復路徑，那條會補建 |
| `kinship` delete | 一併刪除對面的互逆列；命中多筆需確認（`meta.force`） |
| `associations` delete | 一併刪除對面的互逆列；**定位不到、命中多筆、或代碼表無配對映射時都靜默跳過**（只留伺服器日誌，可能留下孤兒列） |

另有一個容易忽略的分支：若正向關係碼在代碼表中查不到權威反向碼，鏡像列仍會被建立，但**反向碼寫成哨兵 `0`（未詳）**且不做任何分歧偵測。也就是說對方名下會出現一條關係碼為「未詳」的列。送出前請確認關係碼有正確的配對定義。

### 12.3 三種 409 與一種 422，以及怎麼復原

| HTTP | `errors` 鍵 | 意義 | 復原方式 |
| ------ | ------ | ------ | ------ |
| 409 | `mirror_conflict` = `{ table, pk, fields }` | 對面已有對應的互逆列，但內容與本次寫入不一致（真分歧） | 先用 `pk`（**對面那一列**的主鍵）確認對面現況；確定要以本次內容覆寫，就帶 `meta.force: true` 重送 |
| 409 | `mirror_suspected` = `{ table, candidates, authoritative_code, count }` | 嚴格定位落空，但放寬後在對面找到 N 條「疑似同一關係、但關係碼已漂移」的列 | 檢視 `candidates`（**只含主鍵欄**，需要細節請自行回查）與 `authoritative_code`（權威反向碼）；確認要把它們收斂到權威碼，帶 `meta.force: true` 重送 |
| 409 | `mirror_delete_multiple` = `{ table, candidates, count }` | 刪除時對面命中多筆互逆列（只有 `kinship` 會回這個） | 檢視 `candidates`（含主鍵、`c_source` 與建立資訊），確認要一併刪除全部，帶 `meta.force: true` 重送 |
| 422 | `mirror_integrity: fail_closed` | 資料完整性不足以安全同步（代碼表缺配對碼、沒有可用的權威反向碼） | **不要用 `force` 硬推**；這代表代碼表資料有問題，請回報維護者 |

要點：

- 上述任一情況發生時，**整筆交易已回滾**——包含你原本要寫的那一列。不會出現「本人這側寫了、對方那側沒寫」的半套狀態。
- `meta.force` 只是「我已看過影響範圍並確認」的確認旗標，**不要預設帶上**。它會讓後端跳過分歧偵測直接覆寫／收斂／刪除對方人物的資料。
- `meta.force` 在 `associations` 與 `kinship` 的 **create／update** 都有效（用來解除 `mirror_conflict`／`mirror_suspected`）。**刪除時的「一併刪除多筆」確認旗標只有 `kinship` 會讀**；`associations` 的刪除不讀它。
- `meta.force` **不能**解除 `mirror_integrity`（422）：該檢查在偵測分歧之前就 fail-closed，硬帶 force 也繞不過。
- **`mode=proposal` 完全不做鏡像偵測**：direct 會 409 的情況，提案階段一律照收 200。之後分兩種結果：
  - 多數情況（create／update 的分歧、`kinship` update 對面缺鏡像）在核准重放時失敗，提案維持待審。**外部提交者送出的關係類提案遲遲未被核准，這是常見成因。**
  - **例外：親屬「刪除」提案的核准不會擋。** 核准端對刪除鏡像採用「一併刪除全部對應反向列」的語義，也就是 direct 會回 409 `mirror_delete_multiple` 要你確認的情況，**核准時會直接把對面所有候選列刪掉**。送刪除提案前請自行確認對面只有一條互逆列。

### 12.4 只修配對碼（pair-only）

`associations` 與 `kinship` 的 `update` 支援一種特殊請求：`changes` 內**只**送互逆配對碼（`c_assocship_pair`／`c_kinship_pair`／`c_assoc_kinship_pair`），不動任何真實資料表欄位。這種請求不會被「`changes` 為空」擋下，而是走專門的鏡像修復路徑：

- 用途是修正既有鏡像列的反向碼、或補建單邊缺失的鏡像（`kinship` 的這條路徑會補建，一般 update 不會）。
- 回應的 `result.updated_fields` 就是你送的那些 pair 欄位名，且**沒有 `operation_id` 也沒有 `row`**（見第七章的回應例外表）。
- 這是外部端修正單邊關係資料最乾淨的入口。

另外兩點對「多筆漂移」的處理限制：

- 帶 `meta.force` 收斂時，**只收斂第一條**候選，其餘仍留待人工處理。
- 對面那條列的關係碼若本身是合法代碼（代表它是「另一段真實關係」而不是漂移），**永不覆寫**——連 `meta.force` 也不會動它。

### 12.5 鏡像寫入的稽核足跡

外部端在比對稽核紀錄時要知道：

- 一次關係寫入只產生 **一筆 `operations`**（正向那一筆）；鏡像列不會有自己的 operation。
- `audit_log` 則是「每一列實際變更各一筆」，且**都掛在同一個 operation id 上**。典型情況是正向＋鏡像共兩筆，但也可能只有一筆（對面沒有鏡像且本次不補建）或更多筆（同步／收斂命中多列）。
- 鏡像列的稽核欄由系統蓋章：更新時蓋 `c_modified_by`／`c_modified_date`，補建時另蓋 `c_created_by`／`c_created_date`。
- 因此**對方人物那一列的最後修改者會變成你**（或核准提案時的「審核人 (Proposed by: 提案人)」雙人名）。這是預期行為，不是資料被誤改。

### 12.6 `POST /api/v2/relationship/opposite-edges`（偵測對面現況）

純讀取端點，供編輯介面在載入某一列關係時先看看對面長什麼樣。**不在 CSRF 豁免清單內，外部 Bearer 客戶端無法呼叫**（419）。

請求：

| 參數名 | 參數類型 | 必填 | 說明 |
| ------ | ------ | ------ | ------ |
| resource | 字串 | ✔ | `kinship`／`kin`／`kin_data`，或 `associations`／`association`／`assoc`／`assoc_data`；其他值回 422 |
| person_id | 數字 | ✔ | 本人 |
| forward.opposite_id | 數字 | ✔ | 對方人物 ID（非數字回 422） |
| forward.forward_code | 數字 | ✔ | 正向關係碼／親屬碼（非數字回 422） |
| forward.text_title | 字串 | — | 僅社會關係用，預設空字串。**這是精確比對條件**，漏送等於用 `''` 去比，對面會被判成 `missing` |
| forward.first_year | 數字 | — | 僅社會關係用，預設 `-9999`。同樣是精確比對條件 |
| forward.autogen_notes | 字串 | — | 僅親屬用（實際定位不採用此欄，見下） |

回應：

```json
{
  "ok": true,
  "detection": true,
  "resource": "kinship",
  "count": 1,
  "status": "single",
  "edges": [
    { "c_personid": 1760, "c_kin_id": 1762, "c_kin_code": 181, "c_source": 7596, "c_created_by": null, "c_created_date": null }
  ]
}
```

| 屬性名 | 說明 |
| ------ | ------ |
| detection | 是否實際執行偵測。**沒有直接寫入權限者（例如眾包帳號）一律回 `{"ok":true,"detection":false}`**，不做偵測 |
| count / status | 命中數與判定：`0`／`missing`（對面缺邊）、`1`／`single`（正常）、`>1`／`multiple`（一對多，需人工裁決） |
| edges | 命中的對面列摘要。兩種資源的欄位組**不同**：親屬為 `c_personid`／`c_kin_id`／`c_kin_code`／`c_source`／建立資訊；社會關係為 `c_personid`／`c_assoc_id`／`c_assoc_code`／`c_text_title`／`c_source`／建立資訊（沒有 `c_kin_id`） |

其他行為：

- 回應的 `resource` 是正規化後的值：親屬為 `kinship`，社會關係為 **`association`（單數）**。
- 未登入 401、帳號未啟用 403。
- 定位邏輯：以 `(對面 = 對方人物, 指向 = 本人, 關係碼 ∈ 定位碼集)` 判定。親屬的定位碼集是「指向我」∪「我指向」的**聯集**（涵蓋排行碼與非對稱配對），不只是單一反向碼；`c_autogen_notes` **不列入**比對條件（它在鏡像兩側天生不對稱，納入會誤判成缺邊）。

---

## 十三、代碼表與複合實體寫入

除人物資料外，`/api/v2` 也開放少量代碼表與兩個「複合實體聚合」的寫入。這些資源同樣走第四章的請求信封，**`person_id` 仍為必填**（代碼表是全域資料，慣例填 `0`）。

### 13.1 可修改的代碼表（只支援 `update`）

`direct` 與 `proposal` 皆可。每張表只開放少數欄位（多為拼音／羅馬字或名稱欄）：

| resource | 別名 | 資料表 | 主鍵 | 可寫欄位 |
| ------ | ------ | ------ | ------ | ------ |
| nianhao | nian_hao | NIAN_HAO | c_nianhao_id | c_nianhao_pin |
| office_codes | office_code | OFFICE_CODES | c_office_id | c_office_pinyin, c_office_pinyin_alt |
| dynasties | dynasty | DYNASTIES | c_dy | c_dynasty |
| choronym_codes | choronym_code, choronym | CHORONYM_CODES | c_choronym_code | c_choronym_desc |
| ethnicity_tribe_codes | ethnicity, ethnicity_tribe | ETHNICITY_TRIBE_CODES | c_ethnicity_code | c_name, c_romanized, c_surname |
| text_codes | — | TEXT_CODES | c_textid | c_title |
| text_instance_data | text_instance, text-instance-data, textinstancedata, text-instance | TEXT_INSTANCE_DATA | c_textid, c_text_edition_id, c_text_instance_id | c_instance_title_chn, c_instance_title, c_instance_title_trans, c_part_of_instance, c_part_of_instance_notes, c_pub_country, c_pub_dy, c_pub_year, c_pub_nh_code, c_pub_nh_year, c_pub_range_code, c_pub_loc, c_publisher, c_print, c_pub_notes, c_source, c_pages, c_extant, c_url_api, c_url_homepage, c_notes, c_number, c_counter, c_title_alt_chn |
| text_biblcat_codes | text_biblcat | TEXT_BIBLCAT_CODES | c_text_cat_code | c_text_cat_pinyin |
| ganzhi_codes | ganzhi | GANZHI_CODES | c_ganzhi_code | c_ganzhi_py |
| social_institution_name_codes | — | SOCIAL_INSTITUTION_NAME_CODES | c_inst_name_code | c_inst_name_py |
| social_institution_types | social-institution-types, socialinstitutiontypes | SOCIAL_INSTITUTION_TYPES | c_inst_type_code | c_inst_type_py, c_inst_type_hz |
| biog_inst_codes | biog-inst-codes, bioginstcodes | BIOG_INST_CODES | c_bi_role_code | c_bi_role_desc, c_bi_role_chn, c_notes |
| admin_cat_codes | admin_cat, admin-cat-codes, admin-cat | ADMIN_CAT_CODES | c_admin_cat_code | c_admin_cat_py, c_admin_cat_hz, c_admin_cat_trans, c_notes |
| addr_codes | addr-codes, addrcodes | ADDR_CODES | c_addr_id | c_name, c_name_chn, c_alt_names, c_firstyear, c_lastyear, c_admin_type, c_admin_cat_code, x_coord, y_coord, CHGIS_PT_ID, c_notes |
| addr_belongs_data | addr-belongs-data, addr_belongs, addr-belongs | ADDR_BELONGS_DATA | c_addr_id, c_belongs_to, c_firstyear, c_lastyear | c_source, c_pages, c_notes |
| office_type_tree | office-type-tree, officetypetree | OFFICE_TYPE_TREE | c_office_type_node_id | c_office_type_desc, c_office_type_desc_chn, c_parent_id |
| entry_codes | entry-codes, entrycodes | ENTRY_CODES | c_entry_code | c_entry_desc, c_entry_desc_chn |
| char_variant_map | char-variant-map, charvariantmap | char_variant_map | id | c_variant_char, c_reference_char, c_strict_excluded, c_notes |

規則：

- 預設值必須是**字串或 `null`**，且長度 ≤ 255 字元，否則 422（訊息形如 `<欄名> 必須為字串或 null`／`<欄名> 長度不可超過 255 字元`）。放寬與收緊都是**逐表逐欄**登記的（`config/code_table_mutations.php`／`config/code_table_writes.php`，判定見 `App\Support\CodeTableFieldValidator`）：
  - **可送整數**：`TEXT_INSTANCE_DATA` 的 `c_part_of_instance`／`c_pub_country`／`c_pub_dy`／`c_pub_year`／`c_pub_nh_code`／`c_pub_nh_year`／`c_pub_range_code`／`c_source`／`c_extant`、`char_variant_map.c_strict_excluded`、`ADDR_CODES` 的 `c_firstyear`／`c_lastyear`／`c_admin_cat_code`／`CHGIS_PT_ID`、`ADDR_BELONGS_DATA.c_source`（訊息 `<欄名> 必須為字串、整數或 null`）。
  - **可送數值（整數或小數）**：`ADDR_CODES.x_coord`／`y_coord`（訊息 `<欄名> 必須為字串、數值或 null`）。
  - 數值欄**送字串時必須真的是數字**（整數欄 `-?\d+`、浮點欄另允許小數點），否則 422 `<欄名> 必須為整數`／`必須為數值`。不擋的話 MariaDB 在本專案的非 strict sql_mode 下會把 `"not-a-year"` **靜默存成 0**，而 0 在年份／代碼欄都是合法值、事後看不出是壞資料。
  - 可為 null 的數值欄送空字串 `""` 等於**清空（寫入 null）**，不是寫 0。
  - **經緯度是一對，空白或零一律落庫為 `NULL`**（`ADDR_CODES.x_coord`／`y_coord`；`create` 與 `update` 兩端一致）。`0`、`"0"`、`"0.0"`、`"0.00000"`、`-0`、空字串、只有空白的字串都算——它們轉成 double 之後全都精確等於 0，而 `0,0` 不是座標、是「沒有座標」被寫成了一個看起來合法的數字（伺服器的 `CoordinateValidator` 讀取端早就判它無效）。**一對之中只要有任一軸符合，另一軸也會被寫成 `NULL`，即使你沒有送它**：只送 `{"x_coord": 0}` 也會把 `y_coord` 一併清空，因為只有一軸的座標對每個消費端都不可用。所以送 `{"x_coord": 105.36, "y_coord": ""}` **不會**存下那個經度——`105.36` 會被丟棄，回應的 `notices` 會說明這件事，請以 `result.row` 為準。
  - **「只送一軸」在 create 與 update 的處理刻意不同**，這是唯一的不對稱，請照下表：
    - `create`：payload 就是要寫入的完整列，所以缺席的那一軸必然落庫成 `NULL`——`{"x_coord": 105.36}`（不送 `y_coord`）會被視為半截座標，**兩欄都寫 `NULL`**。
    - `update`：逐欄更新看不到資料庫，另一軸可能本來就有值，所以`{"x_coord": 105.36}` **原樣寫入**、不動 `y_coord`。若資料庫裡的 `y_coord` 是 `NULL`，這會留下一列半截座標 `105.36, NULL`——伺服器不會替你補齊，也不會擋。要避免就兩軸一起送。
  - 這一步發生在「有沒有變更」的判斷**之前**：對一列座標本來就是 `NULL` 的資料送 `{"x_coord": 0}`，會得到 422 `changes: no_effective_changes`（而不是寫一次 `NULL` 覆蓋 `NULL`、白白蓋掉 `c_modified_*`）。這不是 bug。
  - **不是所有非法座標都會被清成 `NULL`**：非空白、非數值的值（`"east"`、`"0e0"`、`"+40.5"`）仍然回 422 `<欄名> 必須為數值`，整對都不動。**但前後帶空白的數字不算在內**：所有輸入都會先經過全域的字串修剪，`" 40.5 "` 抵達時已是 `"40.5"`，所以它是個合法數值——若同一對的另一軸是零或空白，這個 `40.5` 會跟著被清成 `NULL`（回 200，`notices` 會說明）。把它們靜默清成 `NULL` 會讓一個該報錯的請求變成「存成沒有座標」。溢位成無限大的數字（JSON 的 `1e999`）回 422 `<欄名> 必須為有限數值`。
  - 整數欄另有**值域檢查**（依該欄實際型別，如 smallint 是 -32768～32767），超出回 422 `<欄名> 必須在 <min> 與 <max> 之間`。同理由：非 strict sql_mode 下 MariaDB 會把 40000 靜默截斷成 32767，回 200 但年份是錯的。
  - 超出 PHP 整數精度的數字字串回 422 `<欄名> 整數值超出可表示範圍`（`(int)` 會飽和成最大值，讓值域檢查誤判為「剛好在範圍內」）。`bigint` 欄不做值域檢查，只做這條溢位檢查。
  - **不受 255 上限**：`ADDR_CODES.c_notes`、`ADMIN_CAT_CODES.c_notes`、`TEXT_INSTANCE_DATA.c_notes`（實際型別是 longtext）。13.2 的 create 另有 `TEXT_CODES.c_notes`——該欄只能新增時寫，不在本節的 update 白名單內。
  - **整數欄也收「小數部分為 0 的浮點數」**（`1200.0` → `1200`）：不少 JSON 序列化器就是這樣送整數的。真的帶小數時回 422，不會靜默截斷。create 與 update 兩端一致。
  - **文字欄收到 JSON 數字時，只有 `create` 會轉成字串**（`"c_pages": 12` → `"12"`，等同資料庫原本的隱式轉型）；`update` 一律回 422。這是刻意的不對稱：create 在加上型別校驗之前完全沒有檢查，改判 422 會打斷既有客戶端；update 從第一天就要求字串。**要送 update 請自己加引號。**
  - **不可為 `null`**：資料庫 NOT NULL 的欄，訊息 `<欄名> 不可為空`。數值型的（`ADDR_CODES.c_admin_cat_code`、`char_variant_map.c_strict_excluded`）連空字串也拒絕，整個不送則吃資料庫預設值；文字型的（`TEXT_BIBLCAT_CODES.c_text_cat_pinyin`、`GANZHI_CODES.c_ganzhi_py`、`SOCIAL_INSTITUTION_NAME_CODES.c_inst_name_py`、`char_variant_map.c_variant_char`／`c_reference_char`、`ENTRY_CODES.c_entry_desc`／`c_entry_desc_chn`）**照本文件建議帶 `Content-Type: application/json` 送空字串同樣回 422**：第四章所述的全域中間件會先把 `""` 轉成 `null`（只送空白的字串也一樣，先被修剪成 `""`；與上面「可為 null 的數值欄送空字串＝清空」是同一個機制），所以這些欄實務上**無法經 API 清空**。新增 `ENTRY_CODES` 時整個不送某個名稱欄，才會吃資料庫預設值 `''`；`char_variant_map` 的兩欄**沒有預設值**，新增時兩欄都必須給值。（本文件先前寫「允許送空字串」，與實際行為不符，已更正。不帶 JSON Content-Type 時中間件不處理 JSON body，`""` 會原樣抵達並被接受——那是未定義的用法，請勿依賴。）
- 純拼音欄位在保存時會**靜默**把 `v` 正規化為 `ü`（`create` 與 `update` 兩端一致）（只轉「`l`／`n` 之後、且後面不接 `a`／`i`／`o`／`u`」的 `v`，例如 `lv`→`lü`、`nv`→`nü`）。可能含西文的混合欄不做這個轉換——注意這是**逐表逐欄**登記的，同一個欄名在不同表可能不同：`ETHNICITY_TRIBE_CODES.c_name` 與 `TEXT_CODES.c_title` 會轉，`ADDR_CODES.c_name`、`DYNASTIES.c_dynasty`、`CHORONYM_CODES.c_choronym_desc`、`ETHNICITY_TRIBE_CODES.c_romanized`、`SOCIAL_INSTITUTION_TYPES.c_inst_type_py`、`BIOG_INST_CODES.c_bi_role_desc` 不轉。（`c_inst_type_py` 在 2026-12 之前會轉；它實際存的是帶拼音括注的英文，已改為不轉。這兩欄屬「混合欄」：站內 `/codes` 編輯器遇到疑似 `lv`／`nv` 的字串會彈窗讓使用者決定，API 一律原樣保存。）
- **`v→ü` 正規化發生在「有沒有變更」的判斷之前**：若庫內已是 `lü` 而你送 `lv`，兩者正規化後相同，會得到 422 `changes: no_effective_changes`。這不是 bug。
- 改後的值與其他列的唯一鍵衝突 → 409 `changes: conflict`。`social_institution_types.c_inst_type_hz`／`c_inst_type_py`、`biog_inst_codes.c_bi_role_chn` 沒有唯一鍵，update 改成與他列同名**不會**被擋（名稱查重只在 create，見 13.2）。
- 外鍵欄指向不存在的列 → 422 `changes: ["foreign_key_violation"]`（`ADDR_CODES.c_admin_cat_code` → `ADMIN_CAT_CODES`、`ADDR_BELONGS_DATA.c_source` → `TEXT_CODES`）。NOT NULL 欄仍被寫成空 → 422 `changes: ["not_null_violation"]`（正常情況下會先被上面的欄位級規則擋在 `<欄名> 不可為空`）。
- 其餘錯誤與人物子資源一致：白名單外欄位 422 `disallowed_fields`、`changes` 整包為空 422 `changes: empty`、有送但值相同 422 `changes: no_effective_changes`、找不到列 404。
- 回應 `result` 含 `pk`／`updated_fields`／`operation_id`／`row`；proposal 的 payload 另含 `__key_columns` 與 `__proposal_meta`。
- **`updated_fields` 可能包含你沒有送的欄位**：目前唯一的來源是上面的經緯度成對規則——送 `{"x_coord": 0}` 會得到 `updated_fields: ["x_coord", "y_coord"]`，因為 `y_coord` 也被一併寫成了 `NULL`。請不要假設 `updated_fields` 是你送出的 `changes` 鍵集合的子集。
- 更新成功時系統會蓋 `c_modified_by`／`c_modified_date`（表有這兩欄時；署名經 `AuditActor`）；`c_created_*` 只在新增時蓋、之後永遠沿用。
- **代碼表 `update` 寫入 `operations` 時，`c_personid` 一律被記成 `0`**（不論你送什麼 `person_id`）。13.2 的 `create` 則是原樣記錄你送的 `person_id`——兩者不一致，追蹤時請注意。

### 13.2 可新增的代碼表（只支援 `create`、只支援 `direct`）

目前開放新增的有十張表（另有 13.2a 的關聯表 `entry-code-type-rel`，可新增也可刪除）：

> **`text-instance-data` 與 `text-entity` 聚合的關係**：聚合更新（13.4）會以「送來的版本集合」對賬整個文獻的 `TEXT_INSTANCE_DATA`——表單載入後才經本入口新增的版本列，會被下一次聚合更新視為「不在集合內」而刪除；反之聚合不會動本入口寫入的、聚合不認得的欄位（如 `c_print`）。同一文獻請擇一路徑維護版本列。create 回應的 `resource` 是 `text-instance-data`，update 回應是 `text_instance_data`（各表同一慣例）。

> **與 13.4 的 `text-entity` 聚合並存**：`TEXT_CODES` 兩條寫入路徑都在役——本節的裸表 create 是「就這一列、就這些欄」的機器化寫入（S5 起同樣會做異體字落地替換）；聚合資源另外處理拼音派生、書名字形／標點正規化與 `TEXT_INSTANCE_DATA` 版本列。要建立一筆語義完整的文獻，用 13.4；只補一列原始資料，用本節。

| resource | 別名 | 資料表 | 主鍵 | 可寫欄位 |
| ------ | ------ | ------ | ------ | ------ |
| text-codes | text_codes, textcodes | TEXT_CODES | c_textid（可自動配發） | c_title_chn, c_title, c_title_trans, c_text_type_id, c_text_year, c_text_nh_code, c_text_nh_year, c_text_range_code, c_bibl_cat_code, c_extant, c_text_country, c_text_dy, c_source, c_pages, c_url_api, c_url_api_coda, c_url_homepage, c_notes, c_title_alt_chn |
| char-variant-map | char_variant_map, charvariantmap | char_variant_map | id（可自動配發） | c_variant_char, c_reference_char, c_strict_excluded, c_notes |
| addr-codes | addr_codes, addrcodes | ADDR_CODES | c_addr_id（可自動配發） | c_name, c_name_chn, c_alt_names, c_firstyear, c_lastyear, c_admin_type, c_admin_cat_code, x_coord, y_coord, CHGIS_PT_ID, c_notes |
| addr-belongs-data | addr_belongs_data, addr_belongs, addr-belongs | ADDR_BELONGS_DATA | c_addr_id, c_belongs_to, c_firstyear, c_lastyear（**四欄都必填、不配發**） | c_source, c_pages, c_notes |
| text-instance-data | text_instance_data, textinstancedata, text-instance, text_instance | TEXT_INSTANCE_DATA | c_textid, c_text_edition_id, c_text_instance_id（**三欄都必填、不配發**） | c_instance_title_chn, c_instance_title, c_instance_title_trans, c_part_of_instance, c_part_of_instance_notes, c_pub_country, c_pub_dy, c_pub_year, c_pub_nh_code, c_pub_nh_year, c_pub_range_code, c_pub_loc, c_publisher, c_print, c_pub_notes, c_source, c_pages, c_extant, c_url_api, c_url_homepage, c_notes, c_number, c_counter, c_title_alt_chn |
| admin-cat-codes | admin_cat_codes, admin-cat, admin_cat | ADMIN_CAT_CODES | c_admin_cat_code（可自動配發） | c_admin_cat_py, c_admin_cat_hz, c_admin_cat_trans, c_notes |
| office-type-tree | office_type_tree, officetypetree | OFFICE_TYPE_TREE | c_office_type_node_id（**文本主鍵、必填、不配發**） | c_office_type_desc, c_office_type_desc_chn, c_parent_id |
| entry-codes | entry_codes, entrycodes | ENTRY_CODES | c_entry_code（可自動配發；smallint） | c_entry_desc, c_entry_desc_chn |
| social-institution-types | social_institution_types, socialinstitutiontypes | SOCIAL_INSTITUTION_TYPES | c_inst_type_code（可指定或自動配發；smallint） | c_inst_type_py, c_inst_type_hz |
| biog-inst-codes | biog_inst_codes, bioginstcodes | BIOG_INST_CODES | c_bi_role_code（可指定或自動配發；smallint） | c_bi_role_desc, c_bi_role_chn, c_notes |

- 主鍵可放在 `target.pk` 或 `changes`；**單一主鍵的表在兩處都沒給值時，由伺服器以 `max(主鍵)+1` 自動配發**。但 `target` 這個鍵本身仍必須存在——請送 `"target": {"pk": {}}`，完全省略會被控制器層 422 擋下。
- **複合主鍵的表（`addr-belongs-data`、`text-instance-data`）沒有自動配發**：全部主鍵欄（前者四欄、後者三欄）一個都不能少，缺哪一欄就回 422 `target.pk.<欄名>: ["required"]`。
- **`OFFICE_TYPE_TREE` 是本節十張表中唯一的文本主鍵表**（13.2a 的 `entry-code-type-rel` 另有文本主鍵欄 `c_entry_type`）：`c_office_type_node_id` 是零填補的階層路徑字串（`06`、`0601`、`060102`），請**原樣以字串送出**——它不會被轉成數字，前導零有意義（`'06'` 與 `'6'` 是不同的節點）。超過欄位長度回 422 `target.pk.<欄名>: ["max:255"]`；非字串／非整數回 `["string"]`。其餘表的主鍵仍是數值，適用下面兩條。
- 主鍵值必須是整數（或可解析為整數的字串），否則 422 `target.pk.<欄名>: ["numeric"]`——不會靜默轉成 `0`；超出 PHP 整數精度的字串同樣回 `numeric`（`(int)` 會飽和成最大值而非報錯）。
- 文本主鍵送非字串／非整數回 422 `target.pk.<欄名>: ["string"]`（`create` 與 `update` 兩端都是）。
- 主鍵值也受**值域檢查**（依該欄實際型別），超出回 422 `target.pk.<欄名>: ["out_of_range:<min>..<max>"]`。非 strict sql_mode 下不擋的話，`ADDR_BELONGS_DATA.c_firstyear`（smallint）收到 40000 會被截斷成 32767——那一列就被建在**你沒有指定的主鍵**上，回應顯示 40000、實際存 32767，之後照回應的鍵去改或刪一律 404。
- **自動配發也受同一個值域約束**：若現有最大主鍵已等於欄位型別上限（例如 smallint 的 `ENTRY_CODES.c_entry_code` 已有 32767），`max(主鍵)+1` 會超出值域，回 422 `target.pk.<欄名>: ["auto_assign_exhausted:<min>..<max>"]`、不寫入任何資料。此時請在 `target.pk` 明確指定一個未使用的代碼（區間中段可能還有空號）。
- 顯式指定且已存在 → 409 `target.pk: conflict`；並發撞號 → 409（訊息會提示重試）。**非主鍵的唯一鍵撞值時也回 409**，而 `errors` 仍是 `target.pk: conflict`（例如 `char_variant_map.c_variant_char` 重複）。
- 白名單外欄位 → 422，`errors.changes` 是單一字串 `"disallowed_fields: c_xxx"`（稽核欄 `c_created_by` 等也在白名單外，不可自行指定署名）。
- 欄位型別／長度／NOT NULL 的校驗規則與 13.1 完全相同（同一份登記、同一套判定），唯一的差異是文字欄收到 JSON 數字時 create 會轉成字串、update 會 422（見 13.1 的說明）。
- **外鍵指向不存在的列 → 422 `changes: ["foreign_key_violation"]`**（例如 `addr-belongs-data` 的 `c_belongs_to` 上級地名尚未建立、或 `c_source` 指向不存在的 `TEXT_CODES.c_textid`）。先建父列再建子列。
- **自參照層級樹（`office-type-tree`）另有環路守衛 → 422 `changes: ["tree_cycle"]`**：節點不可以自己為上層，`update` 也不可把節點搬到自己的子孫之下；把節點掛到一個**本來就在環上**的分支同樣被拒。這幾種寫法都滿足外鍵、資料庫擋不住，而成環的樹沒有任何消費者能安全走訪。守衛在**六條寫入路徑**上都會跑：`/api/v2/create`、`/api/v2/mutate`、提案核准、operations 還原、`/codes` UI 的新增與修改、眾包核准（提案會躺好幾天，提交時合法的搬移在核准時可能已經成環）。v2 的兩條另外在寫入交易內以鎖定複查一次（`SELECT … FOR UPDATE` 走訪祖先鏈），關掉「檢查後才寫」的並發窗口；其餘四條是單一管理者的互動操作，只有無鎖的單次檢查。兩個方向相反的重掛會以不同順序取鎖，資料庫可能挑一方回滾——那一方得到 409 `changes: ["lock_contention"]`，交易已回滾、沒有寫出環，直接重試即可。注意這張表**以「自己是自己的上層」表示根節點**（`'0'`），那是既有慣例、不算環——掛在根之下是合法的。
- 環路守衛的祖先走訪有 **200 層上限**，超過一律以 `tree_cycle` 拒絕（無上限的話守衛自己會在既有的環上無窮迴圈）。現庫最深只有 7 層，正常操作碰不到。
- `office-type-tree` 的 `c_parent_id` **可為 null**，所以新增時不帶它、或修改時清空，會產生一個不掛在樹上的孤立節點（現庫 2739 列都有上層，這條 API 是第一個能造出孤立節點的入口）。API 不強制——節點該掛哪裡是錄入判斷——但請自己帶上 `c_parent_id`。
- 節點 id 與上層的關係**不由 API 校驗**：站內的階層查詢是對 **id 字串**做 `LIKE '<上層 id>%'` 前綴比對，所以新節點的 id 應該是其上層 id 的延伸（`060102` 之下用 `06010204`）。送一個不符前綴慣例的 id 會成功寫入，但那個節點在前綴走訪中不會出現在它的上層之下。
- 只支援 `mode=direct`；送 `mode=proposal` 會得到 **501**（找不到 handler），不是 403。注意這與 13.1 的 `update` 不對稱：**代碼表可以提案修改、但不能提案新增**，眾包帳號只能改不能增。
- 回應：`result.pk`、`result.status: "created"`、`result.operation_id`、`result.row`；**表有稽核欄時**系統會蓋 `c_created_by`／`c_created_date`。多數代碼表（含 `ADMIN_CAT_CODES`）沒有那組欄位，此時不蓋——操作者與時間仍完整記在 `operations` 與 `audit_log`。
- 可以放進 `batch_mutate` 一起送。
- **本節的表除了 `social-institution-types` 與 `biog-inst-codes` 之外都沒有 `/api/v2/get` 定義**（可讀取的非人物資源是 `nianhao`、這兩張表與 13.2a 的 `entry-code-type-rel`，見〈讀取單列〉注 5）：新增後要拿到伺服器配發的主鍵，直接看回應的 `result.pk` 與 `result.row`（整列都在裡面）。
- **新增前請自行查重**（`social-institution-types`／`biog-inst-codes` 例外，見下一條）：本節的表都沒有「同名就重用」的邏輯，也沒有 read 端點可查——`ADMIN_CAT_CODES.c_admin_cat_hz` 之類的名稱欄**沒有唯一鍵**（現庫本來就有同名的類別），送兩次就是兩列。批次匯入前請先用 `/codes` 或 Query Playground 把既有代碼查出來，否則 `ADDR_CODES.c_admin_cat_code` 會分散指向兩個同義類別。`ENTRY_CODES` 同理：`c_entry_desc_chn` 沒有唯一鍵，同名的入仕途徑送兩次就是兩個代碼，之後 `ENTRY_DATA.c_entry_code` 會分散指向兩者。
- **`entry-codes`**：自動配發的代碼一律落在現有最大碼之後（`max(0, 現有最大碼)+1`）；CBDB 的入仕途徑碼習慣按類別分段，若要放進特定區段請在 `target.pk` 明確指定。別名刻意不含 `entry`／`entries`／`entry_data`——那些是人物子資源 `ENTRY_DATA`（人物的入仕記錄）。新代碼要掛到入仕類型上，接著用 13.2a 的 `entry-code-type-rel` 建立關聯。
- **`social-institution-types`／`biog-inst-codes`**：
  - **代碼可明確指定**（`target.pk.c_inst_type_code`／`c_bi_role_code`），照用；已存在 → 409 `target.pk: ["conflict"]`。不給時 `max(0, 現有最大碼)+1`。
  - **新增時查重名**（只有這兩張表）：`SOCIAL_INSTITUTION_TYPES.c_inst_type_hz`／`c_inst_type_py`（兩欄各自查，兩欄都撞時只回報 `c_inst_type_hz`）、`BIOG_INST_CODES.c_bi_role_chn` 與既有列相同 → 409 `changes.<欄名>: ["duplicate_of:<主鍵>=<代碼>"]`（例如 `["duplicate_of:c_bi_role_code=3"]`），不寫入（指定的代碼已存在時先回上一條的 `target.pk: ["conflict"]`，不會走到名稱查重）。比對前兩側都經異體字歸一（既有「淸修院」與新送的「清修院」算同名），且整個欄值當成一個名稱比較（`山長/院長` 與 `院長/山長` 不同名）；名稱欄不送或為空不查。**只有 create 查重**：經 `/api/v2/mutate` 或提案把名稱改成與他列相同不會被擋；`c_bi_role_desc`、`c_notes` 不查重。（`c_inst_type_py` 要查，是因為它和 `c_inst_type_hz` 一樣被社會機構匯入當「類型標籤」比對：同一個名稱對應兩個類型時，用它查只會命中較小的代碼。）
  - 名稱欄裡的分隔符（`c_bi_role_chn` 的「/」、`c_inst_type_hz` 的「、」）不受異體字落地替換影響，原樣保存。
  - 新增的類型**立即**可在社會機構的類型下拉、`social-institution` 聚合（含同一個 `batch_mutate` 之內）與批次匯入中使用，伺服器端不需清快取或重啟。新增的角色在人物編輯器的角色下拉中，**已開著的頁面要重新整理**才看得到（瀏覽器端快取了清單）。
  - 別名刻意避開人物子資源 `BIOG_INST_DATA`（`social_institutions`、`socialinstitution`、`social_institution`、`biog_inst_data`）與 13.4 的 `social-institution` 聚合。
- **地名相關**：`ADDRESSES` 是由 `ADDR_CODES` + `ADDR_BELONGS_DATA` 派生的反正規化快取表，只由 `php artisan cbdb:regenerate-addresses-table` 重建。經本 API 新增的地名，在重建之前不會出現在依賴該快取的功能（官職地點自動填表、朝代同名地消歧、部分自然語言查詢）。批次匯入地名後請安排重建。
- `TEXT_CODES` 的新增與修改是**兩份不同的定義**，別名清單不對稱：`create` 接受 `text-codes`／`text_codes`／`textcodes`，而 `update` **只接受 `text_codes`**（送 `text-codes` 做 update 會 501）。最保險是 create 用 `text-codes`、update 用 `text_codes`。

### 13.2a 入仕途徑↔類型關聯（`entry-code-type-rel`）：create／delete

`ENTRY_CODE_TYPE_REL` 把入仕途徑（`ENTRY_CODES`）掛到入仕類型（`ENTRY_TYPES`，如 `"08"`）上。它是純關聯表：只有兩欄複合主鍵、沒有其他欄。

| resource | 別名 | 資料表 | 主鍵 | 可寫欄位 | 支援端點 |
| ------ | ------ | ------ | ------ | ------ | ------ |
| entry-code-type-rel | entry_code_type_rel, entrycodetyperel | ENTRY_CODE_TYPE_REL | c_entry_code（smallint）, c_entry_type（**文本**）——**兩欄都必填、不配發** | （無） | 寫入：`/api/v2/create`、`/api/v2/delete`（皆僅 direct）；唯讀：`/api/v2/get` |

- 別名刻意不含 `entry`／`entries`／`entry_data`（人物子資源 `ENTRY_DATA`），也不與 `entry-codes` 重疊。
- **`c_entry_type` 是帶前導零的字串**，請原樣以字串送出：`"08"` 與 `8`／`"8"` 是不同的值。create 收到數字 `8` 會轉成 `"8"`（不是 422 `string`），接著因不存在於 `ENTRY_TYPES` 而回 422 `target.pk.c_entry_type: ["not_found:ENTRY_TYPES"]`。前後空白會先被全域中間件修掉（`" 08 "` → `"08"`）。
- **兩欄的參照存在性都會檢查**（落庫前、排在重複檢查之前）：`c_entry_code` 不在 `ENTRY_CODES` → 422 `target.pk.c_entry_code: ["not_found:ENTRY_CODES"]`；`c_entry_type` 不在 `ENTRY_TYPES` → 422 `target.pk.c_entry_type: ["not_found:ENTRY_TYPES"]`（兩欄都錯時兩個鍵都會出現）。`c_entry_type` 經全域中間件移除前後空白後，仍須與 `ENTRY_TYPES` 的實際值**完全相同**——資料庫定序雖不分大小寫，API 不接受大小寫或寫法不同的值。新的入仕途徑請先以 `entry-codes`（13.2）建立，再建關聯。
- 缺任一主鍵欄 → 422 `target.pk.<欄名>: ["required"]`；`c_entry_code` 非整數 → `["numeric"]`、超出 smallint → `["out_of_range:-32768..32767"]`。
- 關聯已存在 → 409 `target.pk: ["conflict"]`。`changes` 帶主鍵以外的欄位 → 422 `disallowed_fields`（本表沒有非主鍵欄；主鍵也可以放在 `changes`，同 13.2）。單筆 `/api/v2/create` 可省略 `changes`；**放進 `batch_mutate` 時 create 那筆須帶 `"changes": {}`**，否則 422 `changes: required`。
- **不支援 `update`**（`/api/v2/mutate` 回 501）：改掛到另一個類型＝刪掉舊關聯、建立新關聯，兩筆可以放進同一個 `batch_mutate`（`atomic: true` 時任一筆失敗整批回滾）。
- **`delete`（`/api/v2/delete`，只支援 `mode=direct`）**：權限與 create 相同（已啟用、非眾包帳號）。兩欄主鍵都必填（缺 → 422 `required`）；`c_entry_code` 非整數 → 422 `numeric`；`c_entry_type` **請一律以字串送出**：既不是字串也不是整數的值（小數、布林、陣列）→ 422 `string`；整數會先轉成字串（`8` → `"8"`）再精確比對，因此不會命中 `"08"`，回 404。成功回 `result.pk`、`result.status: "deleted"`、`result.operation_id` 與 `result.row`（被刪那一列）。會寫一筆 `op_type=4` 的 operation（快照為被刪列）與 audit_log，管理員可在 operations 頁以「還原」重建。極少數情形：關聯在你刪除前已被別人刪掉 → 404；若資料庫回報該列仍被引用（現行 schema 沒有任何表引用本表，正常不會發生）→ 409 `target.pk: ["referenced"]`；鎖衝突 → 409 `target.pk: ["lock_contention"]`，可直接重試。
- **讀回**：`/api/v2/get` 支援本資源（見〈讀取單列〉注 4）。
- 寫入 `operations` 時 `c_personid` 記錄你送的 `person_id`（轉為整數；建議送 `0`）；`resource_id` 形如 `c_entry_code=400&c_entry_type=08`。
- **對人物指數年（`BIOG_MAIN.c_index_year`）的影響**：指數年的入仕規則以本表判斷「哪些途徑屬於某類型」。關聯的新增或刪除**不會立即**重算指數年，要等下一次 `php artisan cbdb:rebuild-index-year`（全量重算）才生效。
- `/codes` UI 的刪除仍然停用；本節只開放 token API。

### 13.3 代碼表刪除：原則上不開放

一般代碼表被大量人物資料以外鍵引用，刪一列可能影響數萬筆記錄且難以乾淨復原，因此刪除**已停用**（唯一例外見本節最後一點）：

- 13.2 那十張可新增的表、且 `mode=direct` → **403**（`代碼表刪除已停用（防止級聯刪除人物資料）`）
- 其他代碼表，或 `mode=proposal` → **501**（找不到對應 handler）
- **唯一例外：`entry-code-type-rel`（13.2a）**。全庫沒有任何外鍵引用這張關聯表，刪一列不會影響其他資料，而掛錯的關聯必須能撤掉。這個前提有自動化護欄：日後若有 migration 宣告引用它的外鍵，測試會先擋下；不經 migration 的外鍵則由資料庫擋下，執行期回 409 `referenced`（不會靜默刪除）；其他資料庫錯誤依一般錯誤處理。

### 13.4 複合實體聚合：office、social-institution 與 text-entity

這三個「實體」各自跨多張表（官職涵蓋 `OFFICE_CODES` + `OFFICE_CODE_TYPE_REL`；社會機構涵蓋 `SOCIAL_INSTITUTION_CODES` + `SOCIAL_INSTITUTION_NAME_CODES` + `SOCIAL_INSTITUTION_ADDR` + 別名 `SOCIAL_INSTITUTION_ALTNAME_DATA`；文獻涵蓋 `TEXT_CODES` + `TEXT_INSTANCE_DATA` 版本列），由聚合服務統一寫入。**新增、刪除，以及會牽動多表一致性的結構性欄位，一律要走這裡的聚合資源**，不要自己拼底層表。（13.1 開放的那幾個底層代碼表欄位——例如 `OFFICE_CODES.c_office_pinyin`、`SOCIAL_INSTITUTION_NAME_CODES.c_inst_name_py`——是單欄拼音修正，走 13.1 的 `update` 是可以的。）

| resource | 別名 | 主鍵欄 | 支援操作 |
| ------ | ------ | ------ | ------ |
| office | offices, office-load | c_office_id | create／update／delete |
| social-institution | social-institutions, social-institution-load, socialinst-load | c_inst_code | create／update／delete |
| text-entity | text-entities, book, books | c_textid | create／update／delete |

- `direct` 與 `proposal` **都支援**（眾包帳號可以送這兩個聚合的提案）。
- `target.pk` 接受帶前綴或不帶前綴的鍵名：`{"c_office_id": 123}` 或 `{"office_id": 123}` 皆可。負數或非數字視為未提供（422）；`0` 會被當成合法 id 去查，因此得到的是 404（找不到官職／社會機構）而不是 422。
- **`offices` 這個別名同時是任官子資源（`POSTED_TO_OFFICE_DATA`）的別名，且任官會先被匹配到。**要寫官職實體請用 `office`。
- **`text`／`texts` 是人物著述子資源（`BIOG_TEXT_DATA`）的既有別名，不屬於文獻實體。**要寫文獻實體請用 `text-entity`（或 `book`／`books`）。
- **`target.pk` 這個鍵必填**（新增時送空物件 `{}`），與 13.2 同理。
- 輸入欄位用**語義短名**，也接受對應的資料表欄名：
  - 官職（create／update 共用）**必填**：`name`（或 `c_office_chn`）、`type_ids`（陣列；也接受 `type_id`／`c_office_tree_id` 單值）、`source_id`（或 `c_source`，須存在於 `TEXT_CODES`）、`dynasty_code`（或 `c_dy`；也可送 `dynasty_label` 由後端查碼）。選填：`translation`、`name_alt`、`translation_alt`、`pinyin`、`pinyin_alt`、`pages`、`notes`。未給 `pinyin` 時會依名稱自動派生。
  - 社會機構 **create** 必填：`name`（或 `c_inst_name_hz`）、`type_code`（或 `c_inst_type_code`／`type_label`）、`dynasty_code`（或 `c_inst_begin_dy`／`dynasty_label`）、`addr_id`（或 `c_inst_addr_id`）、`source_id`（或 `c_source`）。
  - 社會機構 **update** 的地址改用 **`addresses` 陣列**（不是 `addr_id`），且**至少要有一列**，每列需含 `addr_id`。缺少即 422 `addresses: required`／`addresses.N.addr_id: required_integer`。
  - 社會機構的**別名**（`SOCIAL_INSTITUTION_ALTNAME_DATA`）用選填的 **`alt_names` 陣列**，create 與 update 都收：
    - **鍵不存在＝別名不動**；鍵存在（含空陣列 `[]`）＝以這份清單為準做集合對賬（`[]` 會刪除全部別名；空物件 `{}` 解碼後與 `[]` 無從區分，同樣會刪除全部別名）。**這是全欄覆寫的唯一例外**（見下方「聚合的 `update` 是全欄覆寫」一條），刻意如此：編輯頁與既有呼叫端的整份 payload 都沒有這個鍵，照全欄覆寫解讀會在第一次存檔時清掉所有別名。**送 `"alt_names": null` 不等於不帶**，會回 422 `alt_names: invalid`——要不動別名請整個不帶這個鍵。
    - ⚠️ **改別名前無法經 API 讀出現有清單**（別名沒有 `/api/v2/get`，也沒有其他 API 端點；站內 `/app/codes/SOCIAL_INSTITUTION_ALTNAME_DATA` 頁面可以瀏覽，但那不是穩定的 API 契約），而帶了 `alt_names` 的 update 會**刪除清單外的全部既有別名**。請以上一次寫入回應的 `row.alt_names`（或每週 SQLite 發佈檔）為底稿，整份改好再送；沒有可靠底稿時不要帶 `alt_names`。
    - 每列：`name`（或 `c_inst_altname_hz`）必填、至多 255 字；`type_code`（或 `c_inst_altname_type`）選填，鍵不存在預設 `0`（`[未詳]`），**明示 `null`（或空字串）則保留 `null`**，給值須存在於 `SOCIAL_INSTITUTION_ALTNAME_CODES`；`source_id`（或 `c_source`）選填，須存在於 `TEXT_CODES`；`pinyin`（`c_inst_altname_py`）與 `pages`（`c_pages`）選填、各至多 255 字；`notes`（`c_notes`）選填。
    - 列的識別是「類型＋名稱」：先找同類型、**字面相同**的既有別名；沒有，再找同類型、**異體字歸一後相同**的既有別名——找到則視為同一列、**沿用既有字形**，並在 `notices` 說明。配對到既有列時，該列的 `source_id`／`pages`／`notes` **以本次為準**（沒帶就寫成 `null`），只有 `pinyin` 未提供、為 `null` 或空字串時保留原值；未配對的請求列是新增，`pinyin` 沒帶時由名稱派生。**類型為 `null` 的既有列送回時須明示 `"type_code": null`**，否則會被當成類型 `0` 的新別名、原列被刪除。
    - 新別名的名稱，以及各列的 `pages`／`notes`，落庫前經異體字替換（寬鬆模式，與機構名同）；替換說明在頂層 `notices`。因此原樣送回的既有列，其 `pages`／`notes` 若含變體字也會被改寫（計入 `alt_names_updated`）。
    - 校驗錯誤（422）：`alt_names: invalid`（不是陣列，或為 `null`）、`alt_names.N: invalid`（該列是純量，不是物件）、`alt_names.N.name: required`／`too_long`、`alt_names.N.name|pinyin|pages|notes: invalid`（非純量）、`alt_names.N.pinyin|pages: too_long`、`alt_names.N.type_code: integer`／`not_found_in_altname_codes`、`alt_names.N.source_id: integer`／`not_found_in_text_codes`、`alt_names.N: duplicate`（同一請求內同類型同名；或兩列歸一後相同、而兩個字形並非都是既有別名）。
    - 409（皆整筆回滾、不寫入；回應形如 `{"ok": false, "message": "…", "errors": {"alt_names": ["…"]}}`）：
      - `alt_names: existing_duplicate_rows`：該機構既有別名裡有字面完全相同的重複列。這張表**在資料庫沒有主鍵**，那種列無法逐列區分；**API 無法清理，須由管理者直接處理資料庫**。此檢查在提交當下就做（含 `mode=proposal`），不會留下提案；不帶 `alt_names` 的一般更新不受影響。
      - `alt_names: already_exists`：新增的別名在寫入當下已存在（例如並發寫入剛建立）。此時無法經 API 讀到剛建立的那一列；確認後重送時請注意，清單外的別名（含對方剛建立的）會被刪除。
      - `alt_names: unexpected_row_count`：改／刪影響的列數不符預期（**刪除機構時也可能出現**）。不要重試，回報管理者。
      - `alt_names: code_out_of_range`：機構碼或名稱碼超過別名表欄位上限（有號 SMALLINT，32767）。寫入會被截斷而掛錯機構，故整筆擋下；回報管理者。
    - 名稱為 `null` 的既有列無法以本 API 指稱，對賬時原樣保留；刪除機構時一併刪除。
  - 文獻（create／update 共用同一形狀）**必填只有 `title`**（或 `c_title_chn`）。選填：`title_pinyin`（或 `c_title`；留空由伺服器派生——去卷冊註記＋異體字歸一化逐字轉拼音，給值則僅做空白／大小寫與 v→ü 正規化）、`title_trans`、`title_alt_chn`、`type_id`（`c_text_type_id`，須存在於 `TEXT_TYPE`）、`year`、`nh_code`（須存在於 `NIAN_HAO`）、`nh_year`、`range_code`（`YEAR_RANGE_CODES`）、`bibl_cat_code`（`TEXT_BIBLCAT_CODES`）、`extant`（`EXTANT_CODES`）、`country`（`COUNTRY_CODES`）、`dynasty_code`（`c_text_dy`）、`source_id`（`c_source`，著錄來源樹的上層節點，須存在於 `TEXT_CODES`；**可為 null**——樹需要根節點）、`pages`、`url_api`、`url_api_coda`、`url_homepage`、`notes`。書名落庫前一律經 `char_variant_map` 寬鬆字形標準化與空白／括號／冒號正規化（與批量匯入同語義），回應 `result.variant_replacements` 列出被替換的字。
  - 文獻的**版本列**用 `instances` 陣列（選填、可空；update 為集合對賬——同鍵改值、僅增刪差異）。每列**必填 `edition_id` 與 `instance_id`**（正整數，於文獻內定位版本；同一請求內不可重複，違者 422 `instances.N.key: duplicate`），選填 `title_chn`、`title_pinyin`（留空且有 `title_chn` 時派生）、`publisher`、`pub_loc`、`pub_year`、`pub_dy`、`pub_nh_code`、`pub_nh_year`、`source_id`、`pages`、`extant`、`notes`。**對賬只認上述欄位**：同鍵保留的列，其未列入的實體欄位（如 `c_part_of_instance`、`c_print`）不受影響；但整列被移除再重加會丟失那些欄位。
- **聚合的 `update` 是「全欄覆寫」，不是第七章的 PATCH 語義**：沒帶到的選填欄會被寫成 `null`（例如漏帶 `name_alt`／`pages` 就會清掉既有值）。更新前請先讀出現值、補齊整份 payload。**唯一例外是社會機構的 `alt_names`**：沒帶＝不動（見上）。
- 校驗錯誤是語義鍵而非資料表欄名，例如 `name: required`、`type_ids: required` / `not_found_in_office_type_tree`、`type: invalid`、`type_label: not_found`、`source_id: required_integer` / `not_found_in_text_codes`、`dynasty: invalid`、`dynasty_label: not_found`、`addr_id: required_integer` / `not_found_in_addr_codes`、`addresses: required`、`addresses.N.addr_id: required_integer`，以及各選填整數欄的 `integer`、`floruit_dy`／`end_dy: invalid`、`by_nianhao_code`／`ey_nianhao_code: not_found_in_nian_hao`、`by_year_range`／`ey_year_range: not_found_in_year_range_codes`。
- 引用護欄：
  - 官職 `delete`：仍被人物任官引用時回 **409** `c_office_id: referenced_by_postings`，並附 `reference_count`。
  - 社會機構 `delete`：仍被人物資料引用時回 **409** `c_inst_code: referenced_by_person_data`。
  - 社會機構 `update`：機構名稱仍被引用時不得改名，回 **409** `name: rename_blocked_while_referenced`。
  - 文獻 `delete`：仍被任何資料引用時回 **409** `c_textid: referenced_by_other_records`，並附 `reference_count`。計數涵蓋人物出處（`BIOG_SOURCE_DATA`）／著述（`BIOG_TEXT_DATA`）、各人物與實體表的 `c_source` 出處欄、**以此文獻為來源的子文獻**（`TEXT_CODES.c_source` 自引用樹）與其他文獻的版本列；自己的版本列隨聚合一併刪除、不計入。
  - 文獻 `update`：`source_id` 指向自己或自己的後代（會使著錄來源樹成環）時回 **422** `source_id: source_cycle`。
- 回應 `result` 除了 `pk`／`status`（`created`／`updated`／`deleted`）／`operation_id` 外，還有實體專屬欄位：
  - 官職：create／update 帶 `row`（含 `type_ids`），update 另帶 `types_added`／`types_removed`，delete 帶 `rel_deleted`。
  - 社會機構：create 帶 `name_created`／`alt_names_added`，update 帶 `name_changed`／`addr_added`／`addr_removed`／`alt_names_added`／`alt_names_removed`／`alt_names_updated`（沒帶 `alt_names` 時三者皆 0），delete 帶 `addr_deleted`／`alt_names_deleted`。create／update 的 `row.alt_names` 是**寫入後實際落庫的別名清單**——別名沒有 `/api/v2/get`，這是呼叫端唯一的讀回（create 未帶 `alt_names` 時為空陣列）。每列的鍵同請求（`type_code`／`name`／`pinyin`／`source_id`／`pages`／`notes`；`name` 可能為 `null`），依類型、名稱排序，可直接作為下次 `alt_names` 的底稿（`name` 為 `null` 的列須先剔除；剔除不會刪除它，見上）。只有 `direct` 回應帶 `row`。
  - 文獻：create 帶 `instances_added`／`variant_replacements`／`row`，update 帶 `instances_added`／`instances_removed`／`instances_updated`／`row`，delete 帶 `instances_deleted`。
- 社會機構的 `create` 回應 `result.pk` 有**兩個鍵**（`c_inst_code` + `c_inst_name_code`），與表格所列的單一主鍵欄不同——請以回應為準。
- `proposal` 模式存的是「聚合意圖」（`__entity_aggregate`、`__entity_resource`、`__entity_operation`、`__entity_pk` 與原始 `changes`），核准時以 `direct` 重放；因此 create 提案的 `result.pk` 為 `null`（主鍵尚未配發）。核准後提案的 `resource_data` 另記 `__applied_operation_id`（實際落庫的 direct operation id）與配發的識別鍵（create），`__review_status` 轉 `approved`。
- 聚合提案的 `operations.resource` 存的是**聚合名**（`office`／`social-institution`／`text-entity`），不是資料表名——用 `GET /api/v2/operations` 追蹤時要以此篩選。
- 聚合提案可用第十一章的 resubmit 端點修改（站內），**新增提案重發時信封要帶 `operation: "create"`**（該端點缺 `operation` 時當 update，會回 422 `c_office_id: required_integer` 之類的「target.pk 缺識別鍵」）。
- `delete` 的引用護欄在**提案提交當下**就會擋（回 409，不會留下提案），不是等到核准才發現。
- 稽核足跡：`direct` 的聚合寫入除主表外，**下層資料列的增刪會逐列各寫一筆 `operations` 與 `audit_log`**（官職的每一筆類型關聯、社會機構的每一筆地址增刪都各算一筆，筆數隨關聯列數增加），但回應只回主表那一筆的 `operation_id`。少數欄位是整批更新（例如社會機構改名時同步 `SOCIAL_INSTITUTION_ADDR` 的名碼），那類更新不逐列記。**別名列例外**：別名的增刪改、以及改名時同步的名碼，**每一列都各記一筆**（各帶自己的前後快照；`operations.resource` 為 `SOCIAL_INSTITUTION_ALTNAME_DATA`，`resource_id` 是邏輯鍵 `c_inst_code`／`c_inst_altname_type`／`c_inst_altname_hz`）。這張表沒有主鍵，`/app/operations` 的「還原」對別名列不提供（頁面提示「該類操作暫不支援復原」）；要恢復請把快照**併入完整的現有別名清單**後再送 `alt_names`——它是整份清單的集合對賬，只送快照那一列會刪除其他所有別名；沒有可靠的完整清單時不要送（機構已刪除者也無法以此恢復）。`operations` 與 `audit_log` 皆保存與操作相符的快照（更新保存前後快照、新增保存新增後快照、刪除保存刪除前快照），是改動前狀態僅有的紀錄。
- 社會機構改名時，若目標名稱已存在於名稱代碼表，會**複用既有名碼**而不新增；舊名碼不會回收。
- 眾包帳號在這裡與代碼表不同：**聚合的 `proposal` 是真的支援**（`direct` 403、`proposal` 200）；而代碼表的 `create`／`delete` 只有 `direct`，送 `proposal` 會 501。

權威定義：`config/entity_aggregates.php` 與 `app/Services/Mutations/EntityAggregate/*AggregateDefinition.php`。

---

## 十四、其他開放端點

本章收錄前面章節之外、目前仍開放的端點。多數是站內介面在用的輔助接口，一併記錄以便外部整合時知道有什麼可用、以及哪些不該用。

### 14.1 著作／文獻查詢（公開）

`GET /api/v2/texts?ids=...` — 批次依 `c_textid` 取 `TEXT_CODES`，用於把出處 id 換成書名。**不需認證。**

| 參數名 | 參數類型 | 必填 | 說明 |
| ------ | ------ | ------ | ------ |
| ids | 字串或陣列 | ✔ | 以逗號或空白分隔的 id 清單（也可用 `ids[]=` 陣列形式）。非數字片段會被忽略、重複值會去重。解析後為空即 422 `ids: required` |

回應：

```json
{
  "ok": true,
  "data": [
    { "c_textid": 7596, "c_title_chn": "宋史", "c_title": "Song shi", "c_source": 0, "c_source_title_chn": null, "c_source_title": null, "c_url_api": null, "c_url_api_coda": null, "c_url_homepage": null }
  ],
  "meta": { "requested_ids": [7596, 99999999], "found_count": 1, "missing_ids": [99999999] }
}
```

- `data` 依 `ids` 的順序回傳（查無的 id 不佔位，改列在 `meta.missing_ids`）。
- 每筆除 `TEXT_CODES` 全欄外，另附該文獻之來源書目資訊（`c_source_title_chn`／`c_source_title`／`c_source_url_*`，來自 `c_source` 自關聯）。

`GET /api/v2/texts/{textId}` — 單筆版本，回 `{ "ok": true, "data": {...} }`；查無回 **404** `TEXT_CODES 記錄不存在`。

### 14.2 帳號與 API Token

| 方法 | 路徑 | 認證 | 說明 |
| ------ | ------ | ------ | ------ |
| GET | `/api/user` | Bearer（`auth:sanctum`） | 回傳目前 token 對應的帳號資料（欄位見下）。追蹤提案時 `GET /api/v2/operations?editor=` 要用的就是這裡的 `id`。帳號未啟用時回 403 |
| GET | `/api-tokens` | Session | 列出自己的 token（不含明文） |
| POST | `/api-tokens` | Session | 簽發新 token。可帶 `name`（必填）、`abilities`（預設 `["mcp:read"]`，通配 `*` 已停用）、`expires_in`（1～3650 天，未帶＝永不過期）。**明文只在此回傳一次** |
| DELETE | `/api-tokens/{tokenId}` | Session | 撤銷指定 token |
| DELETE | `/api-tokens` | Session | 撤銷自己全部 token |

`/api-tokens` 系列掛在 `web` 群組且需要登入 session，**無法只憑既有 token 換發新 token**；請在網站個人資料頁操作。

`GET /api/user` 回傳固定的白名單欄位：

```json
{
  "id": 42,
  "name": "王小明",
  "email": "u@example.com",
  "institution": "Harvard",
  "avatar": "avatar0.png",
  "is_admin": 0,
  "is_active": 1,
  "created_at": "2026-03-01T02:11:04.000000Z",
  "updated_at": "2026-08-14T03:22:41.000000Z"
}
```

| 屬性名 | 屬性類型 | 說明 |
| ------ | ------ | ------ |
| id | 數字 | 帳號 ID，即 `GET /api/v2/operations?editor=` 要用的值 |
| name | 字串 | 顯示名稱（也是稽核欄 `c_created_by`／`c_modified_by` 會蓋的署名） |
| email | 字串 | 帳號 email |
| institution | 字串/null | 所屬機構 |
| avatar | 字串 | 頭像檔名，資料庫預設 `avatar0.png`（NOT NULL，實務上不會是 null） |
| is_admin | 數字 | 角色：0=一般、1=專家、2=眾包、3=系統管理員 |
| is_active | 數字 | 帳號啟用狀態。此端點在帳號未啟用時直接回 403，因此**成功回應中恆為 `1`** |
| created_at | 字串 | 建立時間（ISO 8601，UTC） |
| updated_at | 字串 | 更新時間（ISO 8601，UTC） |

**不回傳**任何憑證欄位（`password`、`remember_token`、`confirmation_token`），也不回傳使用者偏好 `settings`。若日後需要新欄位，請在 `Api\UserController::show()` 顯式加入並同步本節。

**`POST /api/v1/user/login` 已下架（回 `410 Gone`）**：它是 OAuth 時代的遺留，**從來不可能成功**——帳密驗證通過後會轉發到早已不存在的 `oauth/token` 路由（回 404、拿不到任何憑證，且驗證成功時還會先留下一個已登入的 session cookie），而帳密錯誤時會呼叫一個不存在的方法、回 **500**。它同時是一條沒有節流的密碼驗證端點。因此 2026-08（#1264）起改為固定回 410 並附說明，**不再驗證任何密碼**。要程式化存取請改用上表簽發的 Bearer token。

```json
{
  "message": "This endpoint has been retired. Use a personal access token (Bearer) instead; create one on the /profile page."
}
```

### 14.3 眾包舊通道（不建議使用）

v2 提案流程上線前的舊機制，仍在線但**建議一律改用 `/api/v2/*` 的 `mode=proposal`**。

使用 `token` 端點前先看兩件事：

- **取一次就好、快取重用**：`confirmation_token` 長期有效，而這條端點有專屬限流且**成功的請求也計數**（每個 email+IP 5 次／分鐘）。每寫一筆記錄就重取一次 token 會很快撞上 429。
- **用 POST，不要用 GET**：兩種方法都支援，但 GET 會把密碼放進 query string（存取日誌、`Referer`、瀏覽器歷史、中間 proxy 都會留下明文）。

| 方法 | 路徑 | 參數 | 說明 |
| ------ | ------ | ------ | ------ |
| GET/POST | `/api/operations/token` | `q`＝email、`p`＝密碼 | 換取長期 token（成功時 **200**，body 就是 token 字串）。**僅眾包身分且帳號啟用者可取得**；帳密錯誤回 **401**、帳號未啟用或非眾包身分回 **403**（body 仍是中文說明字串，不是 token）。有專屬限流：每個 email+IP 5 次／分鐘、每個 IP 20 次／分鐘，超過回 **429** |
| POST | `/api/operations/add` | `token`、`resource`（表名）、`json`（整包資料） | 新增一筆待處理記錄（`op_type=1`） |
| POST | `/api/operations/update` | `token`、`resource`、`json`，另依表別帶 `c_personid`（`BIOG_MAIN`）或 `pId`（`OFFICE_CODES`／`OFFICE_TYPE_TREE`；`OFFICE_CODE_TYPE_REL` 的 `pId` 格式是 `c_office_id-c_office_tree_id`） | 修改（`op_type=3`） |
| POST | `/api/operations/delete` | `token`、`resource`，另依表別帶 `c_personid` 或 `pId`；**不讀 `json`** | 刪除（`op_type=4`） |

差異與風險：

- 這條通道寫入的是 `operations` 表且 `crowdsourcing_status = 2`，**與 v2 的提案（`op_type` 8／9／10、`__review_status`）是兩套不同的機制**，也不會出現在 `GET /api/v2/operations`（該端點只回 `crowdsourcing_status = 0`）。此處的 `op_type` 1／3／4 與第三章「一般操作」的編碼相同，但語義是「待處理的眾包投稿」，不是已落庫的操作。
- 它不做欄位白名單、不驗證複合主鍵，寫入 `add`／`update`／`delete` 時也不寫 `audit_log`（只有 `token` 端點會記安全審計）；`json` 是整包字串。
- **`json` 裡的文本值會先做異體字落地替換才存進 `operations.resource_data`**（與 v2 同一套規則：人名／別名欄 strict、其餘文本欄用全量規則 lenient；`resource` 必須是註冊表內的**精確拼寫**，大小寫或前後空白不符時**整包不替換**）。
- `resource_original`（`update` 與 `delete` 會寫，`add` 不寫；部分 delete 分支寫 `null`）是**寫入前的既有列快照**，不是使用者送出的內容，且刻意不替換——那是「當時實際長什麼樣」的事實。由於既有資料不做回溯校正，既有列仍保留原字形，因此審核畫面的 diff 會多出「字形被改寫」那幾行，這是預期現象。
- 眾包核准回填（`confirm()`）**會再替換一次**：舊提案可能早於落地替換上線，所以那裡是最後一道；重複套用是幂等的（對照表以閉包終點儲存），不會二次漂移。
- token 是**長期有效且無到期機制**的憑證（帳號的 `confirmation_token`），與 14.2 的 Sanctum token 不同，請勿外流。
- 回應形狀不一致且**狀態碼不可靠**：`add` 成功回 JSON `{"status_code":200,"message":"..."}`，`update`／`delete` 成功回裸字串 `'200'`；權限不足回 `'403'`（HTTP 403），但**參數缺漏回裸字串 `'500'` 而 HTTP 狀態碼其實是 200**——只看狀態碼會把失敗當成功。

### 14.4 代碼選單與自動完成（公開）

站內編輯介面的下拉選單與自動完成資料來源，目前**都不需認證**。

- 整表取回（`GET`，回傳**裸資料列陣列**）：`/api/select/{dynasty,nianhao,ganzhi,ethnicity,choronym,household,appttype,assumeoffice,officecate,parentstatus,measure,possact,birole,topic,occasion,role,range,altcode,biogaddr}`
- 關鍵字查詢（`GET`，多接受 `q` 或 `search` 等查詢參數，逐端點略有差異）：`/api/select/search/{addr,assoccode,assocpair,biog,entry,event,kincode,kinpair,office,officetype,pinyin,socialinst,socialinstaddr,socialinstcode,status,text,textauthor,textperson}`
- 其他：`/api/code/addr`（地址代碼查詢，`GET`）、`/api/name`（依條件查人名，接受 `GET` 或 `POST`）

**回應形狀不統一**，接前請先確認：

| 類型 | 回應 |
| ------ | ------ |
| 整表取回、`search/kinpair`、`search/assocpair` | 裸資料列陣列 |
| 其餘 `search/*`、`/api/code/addr`、`/api/name` | **Laravel 分頁物件**（`{current_page, data: [...], total, ...}`）——它也有 `data` 鍵，但不是 v2 的 `ok`／`data`／`pagination` 信封 |
| `search/pinyin` | **純文字**（拼音字串；查無親屬對應時另帶 `X-Pinyin-Kinship-Unmatched` 標頭） |

權威定義：`app/Http/Controllers/ApiController.php`（`/api/select/*`、`/api/code/addr`）與 `app/Http/Controllers/Api/NameController.php`。這些端點主要為站內 UI 服務，**回應格式不保證穩定**，外部整合請優先用 v2 端點。

### 14.5 AI 輔助（需登入）

| 方法 | 路徑 | 說明 |
| ------ | ------ | ------ |
| POST | `/api/ai/code-lookup/suggest` | 由自然語言描述推薦代碼。參數：`query`（必填，≤500 字）、`table`（必填，只允許 `ASSOC_CODES` 或 `STATUS_CODES`）、`person_id`／`route_name`／`route_url`（選填） |
| POST | `/api/ai/posting/extract` | 從史料文字抽取任官資訊。參數：`source_text`（必填，≤5000 字）、`person_id`（必填）、`route_name`／`route_url`（選填） |

兩者都掛 `web` + `auth`（Session），且會再檢查帳號啟用（未啟用回 403，body 為 `{"success": false, "error": "..."}`）。因為在 `web` 群組且**不在 CSRF 豁免清單內**，實務上只有站內前端能呼叫。

### 14.6 MCP（Model Context Protocol）

`POST /api/mcp` — 供 AI 客戶端以 MCP 協定唯讀查詢 CBDB。需要 **Bearer token 且具備 `mcp:read` 能力**（見 14.2）。這是全站唯一會檢查 token abilities 的端點。

限流：MCP 有自己的專屬額度（**預設 120 次／分鐘**，可由部署設定調整，但不會超過 600），獨立於其他 `/api/*` 端點共用的 600 次／分鐘（兩者互不排擠——打其他 API 不會消耗 MCP 的額度，反之亦然）。計數方式依請求而定：通過認證的 `POST` 按**帳號**計數；未帶憑證的 `GET` 按**來源 IP** 計數。

**注意**：未帶（或帶錯）憑證的 `POST` 會在認證階段就被擋下回 401，**不會**進到這個 120 次／分鐘的限流（框架的中間件順序是認證先於限流，這是全站 `auth` 路由的共同行為）。**帶錯**憑證的那種會受另一道「失敗認證」的額度限制（見 1.3）；完全不帶憑證的探測請求（MCP 握手用來換 `WWW-Authenticate` 的那一發）刻意不算在內。

同一路徑的 `GET` 只是 MCP 協定要求的 SSE 佔位，**恆回 405**（意思是「本伺服器不支援 SSE」）。它刻意不要求認證——回應不含任何資料，加認證會讓探測階段拿到 401 而非協定所期待的 405——但同樣受上述 120 次／分鐘的限流保護。不要拿它當健康檢查。

**協定版本（`laravel/mcp` 1.x 起）**：伺服器預設說 MCP **`2026-07-28`**，同時**向下相容仍以 `initialize` 開場的舊客戶端**。對外提供 7 個唯讀工具：`list_allowed_tables`、`query_table_schema`、`get_table_row_by_id`、`get_sample_data`、`query_table`、`query_read_only_sql`、`search_person_by_name`，兩種流程看到的工具與結果相同。

| 客戶端類型 | 開場方式 | 後續請求的要求 |
| ------ | ------ | ------ |
| 新（`2026-07-28`） | `server/discover`（取代 `initialize`） | 每個有 `id` 的 JSON-RPC 請求，其 `params._meta` 都要帶 `io.modelcontextprotocol/protocolVersion` 與 `io.modelcontextprotocol/clientCapabilities`；HTTP 另需 `MCP-Protocol-Version` 與 `Mcp-Method` 標頭（值須與請求本體一致），`tools/call` 另需 `Mcp-Name`（＝ `params.name`；`prompts/get` 同，`resources/read` 用 `params.uri`——本伺服器沒有 prompts／resources）。套件不對 notification 執行這些檢查。標頭不一致或缺漏回 **400**，JSON-RPC 錯誤碼 **`-32020`**；`_meta` 缺鍵為 `-32602`；`_meta` 裡的協定版本不是 `2026-07-28` 為 `-32022` |
| 舊（`2025-11-25`／`2025-06-18`／`2025-03-26`） | `initialize` | **不需要** `_meta` 與 `Mcp-Method`／`Mcp-Name`；伺服器以客戶端要求的版本回應。這類客戶端在 `initialize` 之後的每個請求會帶 `MCP-Protocol-Version: <協商出的版本>`，在允許集合內，照常通過 |
| 最舊（`2024-11-05`） | `initialize` | 伺服器**改回 `2025-11-25`**（不再原樣回 `2024-11-05`；任何不認得的版本都一樣）。依 MCP 規範，客戶端若不支援被提議的版本可以斷線——仍停在 `2024-11-05` 的客戶端請升級 |

**行為變動（對照升級前）：**
1. **JSON-RPC 錯誤現在對應 HTTP 4xx／5xx**：方法不存在 `404`、內部錯誤 `500`、其餘（含 `-32602` 無效參數、`-32020`、`-32022`）`400`；回應本體仍是標準 JSON-RPC error。升級前**一律回 HTTP 200**（本體才有 error）。只看 HTTP 狀態碼、或遇到 4xx 就丟掉回應本體的客戶端會看到以前沒有的錯誤。工具**執行失敗**（回應 `result.isError: true`）不是 JSON-RPC 錯誤，仍是 200。通知（無 `id`）回 202。
2. **沒有 `_meta` 的舊式請求若帶了不受支援的 `MCP-Protocol-Version` 標頭**（不在 `2025-11-25`／`2025-06-18`／`2025-03-26` 內，例如 `2024-11-05` 或 `2099-01-01`）→ **400 + `-32022`**。升級前不檢查這個標頭。
3. **不再有 session**：移除 `MCP-Session-Id` 標頭，每個 HTTP 請求獨立處理，不先 `initialize` 直接 `tools/list`／`tools/call` 也可行。
4. 回應新增 `resultType`、`_meta["io.modelcontextprotocol/serverInfo"]`，`tools/list` 的每個工具多 `title`（純增量，舊客戶端會忽略）。`resources/read` 找不到 URI 的錯誤碼由 `-32002` 改為 `-32602`（本伺服器不提供 resources，無實際影響）。

協定相容性由 `tests/Feature/McpProtocolCompatibilityTest.php` 走真實 HTTP 流程把關。

### 14.7 人物頁 API

`GET /cbdbapi/person`（等同舊路徑 `/cbdbapi/person.php`）——依 `id` 或 `name` 取單一人物資料。**完全公開，不需認證；它在 `web` 群組，應用程式路由層也未配置限流**（同 1.3：不代表永遠不會遇到 429，反向代理／WAF 仍可能回，客戶端請照樣處理）。

| 參數名 | 說明 |
| ------ | ------ |
| id | 人物 ID，1～7 位數字且 ≥ 1 |
| name | 人名（≤255 字） |
| mode（或 `o`） | 輸出格式：`json` 或 `xml` 走 API 分支；**其他任何值（含省略或拼錯）都會得到 HTML 頁面** |

`id` 與 `name` 至少要給一個，否則 422（`json`／`xml` 模式回 `{"error": {"code": 422, "message": "Validation failed.", "details": [...]}}`，`html` 模式回錯誤頁）。

### 14.8 機器可讀規格

`GET /openapi.yaml` — 回傳 `docs/openapi/openapi.yaml`（`Content-Type: application/yaml; charset=UTF-8`）。**注意該檔目前只涵蓋四個端點**（`/api/v2/create`、`/api/v2/mutate`、`/api/v2/delete`、`/api/v2/get`），缺 `batch_mutate`、`proposals/{id}/resubmit`、`relationship/opposite-edges`，以及所有讀取端點（`persons`／`operations`／`texts`）。有衝突時**以本文件為準**。

### 14.9 其他公開的 JSON／檔案端點

這些不是「API」設計出來的對外介面，而是站內頁面用的資料來源，但目前**都不需認證**，一併記錄以免誤以為受保護：

| 方法 | 路徑 | 說明 |
| ------ | ------ | ------ |
| GET | `/app/codes/text-title/{textId}` | 依 `c_textid` 取書名（限流 60 次／分）。功能與 14.1 的 `/api/v2/texts` 重疊，外部整合請優先用 14.1 |
| GET | `/codes/{table_name}/export` | 代碼表全量 CSV 匯出（限流 6 次／分） |
| GET | `/app/basicinformation/{id}/summary` | 人物摘要 JSON |
| GET | `/app/basicinformation/{id}/tabs/{tabKey}` | 人物詳情分頁資料 JSON |
| GET | `/basicinformation/{id}/map-points` | 人物地點座標 JSON |
| GET | `/chgis-map/status`、`/chgis-map/tiles/{z}/{x}/{y}` | CHGIS 底圖狀態與圖磚。**圖磚端點不使用 session、回應不帶 `Set-Cookie`**，可由其他網站跨站直接載入（`<img>`／Leaflet tile layer）；回 PNG，超出範圍或未命中回 1×1 透明 PNG，底圖未就緒回 503；`Cache-Control: public, no-cache` 搭配 `ETag` 驗證。已有下游依賴這個端點的路徑與無狀態性（見 `docs/CHGIS_MAP_PLACE_LINK.md` §5.1.1）。外部網站接入方式見 [`docs/CHGIS_TILES_FOR_EXTERNAL_SITES.md`](./docs/CHGIS_TILES_FOR_EXTERNAL_SITES.md) |
| GET | `/metrics` | Prometheus 指標 |
| GET | `/sanctum/csrf-cookie` | 取得 CSRF cookie。**只有 cookie-based（session）客戶端需要**；用 Bearer token 呼叫 `/api/v2/*` 不需要它 |

這些端點的回應格式隨頁面需求調整，**不提供穩定性保證**。另外 Query Playground 的 JSON／SSE 端點（`/query-playground/*`）雖然也是 JSON 介面，但需要登入 session、且設計上專供站內頁面使用，不在本文件的對外 API 範圍內。


---

## 十五、OIDC Provider（實驗性，預設關閉）

把本專案的後台登入提供給其他專案使用（本專案是 OpenID Connect Provider，下游是 Relying Party）。設計、決議與風險見 [docs/OIDC_PROVIDER_PLAN.md](./docs/OIDC_PROVIDER_PLAN.md)；開關、建立與管理 client、疑難排解見 [docs/OIDC_PROVIDER.md](./docs/OIDC_PROVIDER.md)。

> **預設關閉**：沒有設定環境變數 `OIDC_PROVIDER_ENABLED=true` 時，下列端點都不存在（404）。開啟前請先完成上線前檢查（`php artisan oidc:check`，見 15.6）並讀過 15.5 的限制。`/oauth/userinfo` 刻意不提供（id_token 已含所需 claims）。

| 方法 | 路徑 | 說明 |
| ------ | ------ | ------ |
| GET | `/oauth/authorize` | 授權端點。瀏覽器導向；需要登入 session，未登入會被導到 `/login` 並在登入後回跳（完整 URL 含 query 保留） |
| GET | `/.well-known/openid-configuration` | OpenID Connect Discovery 文件，見 15.6。公開、沒有 session，下游伺服器抓取，不需要 CORS |
| GET | `/oauth/jwks` | JWKS：id_token 的驗章公鑰，見 15.6 |
| POST | `/oauth/token` | 令牌端點。伺服器對伺服器呼叫（不帶 session／CSRF）。具名限流器 `oidc-token`，預設 60 次／分／IP（`OIDC_TOKEN_RATE_LIMIT_PER_MINUTE`，0／負數會退回 60、上限 600）；計數存在預設 cache store，**多節點部署必須用共享 store**（redis／database），否則實際上限是「節點數 × 上限」 |

沒有其他 `/oauth/*` 端點：Passport 的 client 管理 JSON API、personal access token、裝置授權、核准／拒絕路由一律不存在。client 由管理員以 `php artisan passport:client` 手動建立，沒有自助註冊。

### 15.1 授權請求（`GET /oauth/authorize`）

| 參數 | 必填 | 說明 |
| ------ | ------ | ------ |
| `response_type` | 是 | 固定 `code` |
| `client_id` | 是 | client 的 UUID |
| `redirect_uri` | 是 | 必須與 client 登記的位址**逐字相同**（不支援萬用字元、不做前綴比對） |
| `scope` | **是，且必須含 `openid`** | 空白分隔，只接受 `openid`、`profile`、`email`；其他（含 `phone`、`address`、`mcp:use`）回 `invalid_scope`。缺少 `openid`（含完全不帶 scope、只帶 `profile`／`email`）回 `400` JSON `{"error":"invalid_scope"}`，**不**重導向。這是把關的一環，不只是規範：停用帳號的檢查在簽發 id_token 時，而沒有 `openid` 就不會簽發 id_token |
| `state` | 建議 | 原樣回傳 |
| `nonce` | 建議 | 原樣寫入 id_token |
| `code_challenge` | **是** | **恰好 43 字元**，`[A-Za-z0-9-_]`。S256 的 challenge 是 SHA-256 經 base64url、去掉填充，長度固定 43；更長的值永遠無法兌換，所以直接拒絕 |
| `code_challenge_method` | **是** | **只接受 `S256`**（對所有 client 一律強制，包含有 secret 的 confidential client） |
| `prompt` | 否 | `none`、`login`；見下 |

- **PKCE 缺漏或不合法**：直接回 `400` JSON `{"error":"invalid_request", ...}`，**不**重導向（此時 `redirect_uri` 尚未驗證）。
- **成功**：`302` 到 `redirect_uri?code=...&state=...`。
- **沒有同意頁**。first-party client（沒有擁有者者，即管理員建立的）自動核准。`prompt=consent`、或有擁有者的 client，一律以 `302` 帶 `error=consent_required` 回到 `redirect_uri`。
- **`prompt=none`**：未登入回 `error=login_required`；**已被停用的帳號與未登入無法區分**（同樣回 `login_required`），不洩漏帳號狀態。`prompt=login` 會強制重新登入。
- **已停用的帳號**（`is_active` 不是 1，含保留帳號）即使 session 仍有效也拿不到授權碼，session 會被登出。
- 錯誤 `redirect_uri`、不存在的 client：回 JSON 錯誤，**不會**重導向。

### 15.2 令牌請求（`POST /oauth/token`）

`application/x-www-form-urlencoded`。**只接受 `grant_type=authorization_code`**，帶 `client_id`、`redirect_uri`、`code`、`code_verifier`；confidential client 另帶 `client_secret`（public client 不帶 secret，靠 PKCE）。其他 `grant_type`（`refresh_token`、`client_credentials`、`password`、裝置授權、缺漏）一律回 `400` JSON `{"error":"unsupported_grant_type"}`，**即使 client 自己的 `grant_types` 欄位允許**——`client_credentials` 不需要使用者，管理員若誤建了這種 client 也不該變成漏洞；`refresh_token` 不開放：本專案不簽發 refresh token（見下）。

回應 `200` JSON：`token_type`（`Bearer`）、`expires_in`（秒，預設約 600）、`access_token`、`scope`、`id_token`。**沒有 `refresh_token` 欄位**（見下）。

- access token 預設 **10 分鐘**（`OIDC_ACCESS_TOKEN_TTL_MINUTES`）。Passport 自己的預設是一年，本專案一律明確指定。
- 授權碼有效期 10 分鐘、**id_token 有效期 1 小時**，兩者由套件寫死，無法設定。id_token 只是「登入當下的身分斷言」，RP **不可**把它當成工作階段。
- **不簽發 refresh token，也不接受 `grant_type=refresh_token`**。這是設計決議：下游只需要在登入那一刻拿到 id_token 確認身分，沒有單點登出、下游自己管工作階段；refresh token 是長壽憑證，必須在每次使用時重查帳號狀態、處理輪換與重用偵測，與其做對不如不簽發，攻擊面整個消失。下游的工作階段壽命請自行決定；使用者需要重新驗證時，重新走一次授權流程即可。
- **授權碼只能兌換一次**，且「檢查是否已用過」與「標記為已用」是同一條條件式 `UPDATE`，並發兌換只有一個會成功。取捨：消耗發生在 PKCE 驗證**之前**，所以一次失敗的兌換（例如 `code_verifier` 不對）也會燒掉這張碼，使用者重新登入即可。
- **兌換時若帳號已被停用，回錯誤，且不留下任何 token 記錄**：簽發 access token 之前先檢查帳號狀態，檢查與落庫在同一個交易、鎖同一列 `users`，不論 `scope`。與停用帳號的撤銷用同一把鎖，所以兩種先後順序都不會漏。

### 15.3 id_token

JWT，RS256。`iss` 為 `OIDC_ISSUER`（未設則 `APP_URL`），`aud` 為 client id。

| claim | 說明 |
| ------ | ------ |
| `sub` | `users.id` 的**字串**形式（內部穩定鍵）。**RP 必須以 `sub` 識別使用者，不可用 email** |
| `nonce` | 授權請求帶了才有，原樣回傳 |
| `name` | 需 scope `profile` |
| `email`、`email_verified` | 需 scope `email`。`email_verified` **恆為 `false`**：註冊沒有 email 所有權驗證，使用者也能自行修改 email |

只有上述 claim。**不會**出現角色、權限、`is_admin`、`is_active`、設定、機構等任何其他欄位（沒有角色權限 claim 是刻意的決議）。

**誰能登入下游**：本專案只證明「這是一個被管理員啟用過的 CBDB 帳號」，含一般與眾包帳號。要限制誰能進下游，由**下游自己**以 `sub` 維護白名單。

### 15.4 RP 必須做的驗證

驗證 `iss`、`aud`（必須等於自己的 client id）、`exp`、`nonce`、簽章，且**鎖定 RS256**（拒絕 `none`、HS256）。access token 本身也是 JWT、與 id_token 共用金鑰，**不可把 access token 當成身分證明**。沒有單點登出：使用者在本專案登出，下游不會同步登出，下游的工作階段壽命請自行控制。

### 15.5 停用帳號、憑證撤銷與已知限制

**管理介面停用、軟刪除帳號或變更其角色時**，以及 **`php artisan cbdb:manage-user` 把帳號改成停用時**（CLI 只在帳號變成停用時撤銷，不含角色變更；只有管理介面在角色變更時也撤銷），除了原本的 Sanctum token，現在也會撤銷該帳號所有的 OIDC 憑證：access token、尚未兌換的授權碼（以及若存在的 refresh token）。撤銷是把 `revoked` 設為 true、**保留列**供事後追溯，並寫一筆 `oidc_tokens_revoked_on_deactivation` 的審計；過期滿一天的列（含已撤銷但尚未過期者，要等過期後一天才會被清）由排程每日 04:15 以 `php artisan passport:purge --expired --hours=24` 清理（由 prod 每週六本來就在跑的釋出腳本 `scripts/weekly-sqlite-sync-and-oidc-purge.sh` 順便執行，失敗只警告、不影響釋出；`Kernel::schedule()` 另有每日排程，需要 `schedule:run` 的 cron 才會生效，prod 目前沒有，無妨。不清理只是過期列留著，不影響登入，也可手動執行該命令）。

仍存在的限制（誠實列出）：

- **已簽出的 id_token 無法撤回，這不是可以修掉的缺陷，是任何身分提供方共有的性質**：id_token 是「某個時間點的身分斷言」，停用前一毫秒簽出的和窗口內簽出的本質上無法區分，也沒有人能撤回一張已簽出的 JWT。能做的是縮短它被誤用的機會：它有效期有限（最長 1 小時），且 RP 不該把它當成工作階段（見 15.4）。下面這一條說的只是這個窗口出現在哪裡：
- **已評估、未實作的緩解**：把整個 token 請求包進外層交易、讓列鎖一直持有到 id_token 建構完成。它**能做到**的是：停用帳號的更新必須等整個簽發（含 id_token 建構）結束，所以停用不會再夾在「access token 已落庫」與「id_token 的最後確認」之間。它**做不到**的是：鎖必須在回應送達 RP 之前釋放，所以「id_token 建構完成」到「RP 收到回應」之間仍有窗口，而已簽出的斷言無法撤回；簽發後再複查同理。所以它只能把窗口從「簽發途中」縮到「簽發完成之後、送達之前」，不能消除。在「id_token 只用於登入當下證明身分、不用來存取任何受保護資源」的設計下，殘餘風險就是「在帳號被停用的瞬間放行一次登入」，與其付出把鎖持有跨越整個回應建構的代價，不如接受它。
- **id_token 在簽發那一刻的最後確認不在鎖內**：`UserIdentityRepository` 在簽發 id_token 時再確認一次帳號狀態，但那一步沒有鎖；停用帳號發生在這一步與回應送出之間（毫秒級）時，RP 仍會收到一張 id_token。id_token 只是登入當下的身分斷言、沒有被用來呼叫任何受保護資源，這個窗口的影響只是「在帳號被停用的瞬間放行一次登入」。access token 的簽發則在鎖內，不受此限。
- **鎖定行為：PHPUnit 只驗證語意，列鎖本身另以 MariaDB 手動實測**：`lockForUpdate()` 在 SQLite 是 no-op，測試套件只能證明「檢查通過才落庫、停用後不落庫、撤銷看得到所有已落庫的 token」。列鎖序列化已在 MariaDB 10.11.14（與 prod 同版）、REPEATABLE-READ 下以兩個並發連線實測（2026-11-05）：持鎖的簽發交易會擋住另一個交易對同一 `users` 列的 `SELECT … FOR UPDATE`，擋到對方提交為止（持鎖 5 秒、競爭者晚 1 秒進場，實測等了 3.98 秒）；停用先提交時，簽發交易即使先做過一致性讀（讀到舊值 1），其鎖定讀仍讀到最新值 0。⚠️ 限定範圍：那是用原生 PDO 重現等價的鎖定讀（主鍵等值的 `SELECT … FOR UPDATE`；Laravel 的 `lockForUpdate()` 在 MySQL grammar 下實際產生 `select * from users where id = ? for update`（欄名引號省略；`->value()`／`->first()` 另帶 `limit 1`），已確認）；停用端的 UPDATE 本身沒有直接測，其「必須等鎖」依 InnoDB 標準行為，**不是把 `ActiveUserAccessTokenRepository` 本身放在 MariaDB 上並發執行**——測試套件的 `CreatesApplication` 強制 SQLite，所以沒有這條自動化回歸。
- **`oidc:check` 只檢查本機**：多節點部署時所有節點必須使用同一對簽章金鑰（見 15.6），命令無法跨節點驗證。

### 15.6 Discovery、JWKS 與金鑰

**下游只需要設定 issuer**（`OIDC_ISSUER`，未設則 `APP_URL`），標準函式庫（例如 Node.js 的 `openid-client`）會自己讀 `{issuer}/.well-known/openid-configuration`。

**discovery 的每一項都對應一個實際的強制點**，不多宣稱：

| 欄位 | 值 | 強制點 |
| ------ | ------ | ------ |
| `response_types_supported` | `["code"]` | 只有授權碼流程 |
| `grant_types_supported` | `["authorization_code"]` | `RestrictOidcGrantTypes`（單一真源；開放 refresh 時 discovery 會自動跟上） |
| `code_challenge_methods_supported` | `["S256"]` | `RequirePkceS256`（**不接受 `plain`**） |
| `id_token_signing_alg_values_supported` | `["RS256"]` | |
| `scopes_supported` | `["openid","profile","email"]` | `config/openid.php` |
| `claims_supported` | `sub iss aud exp iat nonce name email email_verified` | `UserIdentityRepository` 的白名單 |
| `token_endpoint_auth_methods_supported` | `client_secret_basic`、`client_secret_post`、`none` | `none` 給 public client（靠 PKCE） |

沒有 `userinfo_endpoint`、`end_session_endpoint`、`registration_endpoint`、`revocation_endpoint`、`introspection_endpoint`。**端點網址以 issuer 為基底**（`{issuer}/oauth/authorize` 等），**不**依當下請求的 Host 標頭產生：issuer 來自設定、是可信的，Host 不是，偽造的 Host 不會讓文件公布指向別處的端點。scheme 因此由 issuer 決定，`oidc:check` 要求非 local／testing 環境的 issuer 是 `https`。**沒有明確 issuer 時，authorize、token、discovery 三個端點一律回 `503`（`server_error`）**：套件在 `issuedBy` 為 `laravel`／`server` 時會從請求的 Host 標頭推導 issuer，連 id_token 的 `iss` 也是，而 Host 是攻擊者可控的輸入；`OIDC_ISSUER` 與 `APP_URL` 都沒設時就會退回 `laravel`，所以這是「忘了設環境變數」就會發生的事，必須在執行期 fail-closed，不能靠人記得跑 `oidc:check`。**issuer 不可帶路徑**（discovery 只在主機根路徑 `/.well-known/openid-configuration` 提供；OIDC Discovery 規定的 `{issuer}/.well-known/...` 在帶路徑時會是 404），`oidc:check` 會擋。

**JWKS**（`/oauth/jwks`）只有**一把** RSA 簽章公鑰（`alg: RS256`、`use: sig`），`kid` 是公鑰的 RFC 7638 指紋，id_token 頭部帶同一個 `kid`。

**金鑰輪換**：換掉 `storage/oauth-private.key`／`oauth-public.key`（或環境變數 `PASSPORT_PRIVATE_KEY`／`PASSPORT_PUBLIC_KEY`）並重新部署即可，`kid` 會自動跟著變。RP 的函式庫遇到不認得的 `kid` 會重抓 JWKS，不需要人工介入；換鑰前簽出的 id_token（有效期最長 1 小時）之後無法再被驗證，這沒有影響，因為 id_token 只是登入當下的斷言、RP 不該拿它當工作階段。**沒有新舊兩把鑰並存的過渡期**（套件一次只發布一把），所以換鑰瞬間仍在進行中的登入會失敗一次、重試即可。

**第一次部署**：在 prod 執行**一次** `php artisan passport:keys`（只做一次；**之後不要加 `--force`**，那會換掉簽章金鑰）。金鑰在 `storage/*.key`（已被 `.gitignore`，部署不會動它），私鑰**不可被其他使用者讀取**（`oidc:check` 檢查「其他人」位元為 0）：檔案擁有者就是網頁伺服器的使用者時用 `0600`；擁有者是部署帳號、網頁伺服器用另一個使用者時，把檔案群組改成網頁伺服器的群組並用 `0640`（prod 就是 `ubuntu:www-data`、`0640`——`passport:keys` 預設產生的 `0600` 會讓 PHP-FPM 讀不到私鑰）。

**上線前檢查**：`php artisan oidc:check`（`deploy.sh` 在開關開啟時會自動跑，失敗只警告、不中斷部署）。檢查 `ext-sodium`；`APP_KEY` 不只要非空，還要能被 Laravel 的 encrypter 接受（長度須符合 cipher）；**公鑰與私鑰各自獨立**檢查是否存在（來源可以是環境變數 `PASSPORT_PUBLIC_KEY`／`PASSPORT_PRIVATE_KEY` 或檔案，兩邊可以不同）、私鑰檔案的權限、公鑰是有效的 RSA 公鑰、**公私鑰是同一對**（不成對時 JWKS 公布 A 的公鑰、id_token 卻用 B 的私鑰簽，RP 永遠驗不過）；**RSA 至少 2048 位元**（`passport:keys` 預設 4096；更短的可被分解，攻擊者就能偽造 id_token）；issuer 是有效的 URL、不帶路徑與使用者資訊（`user:pass@`）、非 local／testing 環境必須是 https；Passport 的 scope 沒被 `mcp:use` 污染；cache store 是 `file`／`array` 時警告；**無條件**提醒「多節點必須用同一對簽章金鑰」（與 cache store 無關，用 redis 的多節點部署一樣會中）。

**多節點部署的兩個前提**（`oidc:check` 只看得到本機，無法跨節點驗證，所以只能提醒）：① 限流計數存在預設 cache store，必須用共享 store（redis／database），否則實際上限是「節點數 × 上限」；② **所有節點必須使用同一對簽章金鑰**——相同的 `PASSPORT_PUBLIC_KEY`／`PASSPORT_PRIVATE_KEY` 環境變數，或共享掛載的金鑰目錄。JWKS 只公布一把鑰，若每個節點各用自己的 `storage/oauth-*.key`，一個節點簽的 id_token 在另一個節點的 JWKS 下驗不過，登入成不成功取決於請求落在哪個節點。

### 15.7 下游（Node.js）接入說明

本節的 `openid-client` 呼叫（`discovery`、`buildAuthorizationUrl`、`authorizationCodeGrant`…）與 `scripts/oidc-e2e/e2e.mjs`（端到端驗證，見 [scripts/oidc-e2e/README.md](./scripts/oidc-e2e/README.md)）完全相同，API 名稱與簽章都對照 v6.8.9 驗證過；差別只在驗證腳本以 `http://127.0.0.1` 的本機 issuer 跑（所以多帶了 `allowInsecureRequests`，prod 的 https 不需要），而下面的範例另外加了 Express 的 session 處理。

**1. 管理員為下游建立 client**（沒有自助註冊）：

```bash
php artisan passport:client --name="下游專案名稱" --redirect_uri="https://rp.example/callback"
```

預設就是**授權碼型、有 secret 的 confidential client**（輸出會顯示 `client_id` 與只出現一次的 `client_secret`，請轉交下游保存）。`redirect_uri` 必須與下游登記的**逐字相同**。不要加 `--client`（client_credentials）、`--password`、`--implicit`、`--device`：這些 grant 會被伺服器拒絕。

**2. 下游設定**：只需要 issuer（`OIDC_ISSUER`，即 `https://input.cbdb.fas.harvard.edu` 之類，不帶路徑）、`client_id`、`client_secret`、自己的 `redirect_uri`。

**3. 以 `openid-client`（v6）接入**：

```js
import * as client from 'openid-client';

// 啟動時做一次：自動讀 {issuer}/.well-known/openid-configuration，並逐字比對 issuer。
const config = await client.discovery(new URL(process.env.CBDB_OIDC_ISSUER), CLIENT_ID, CLIENT_SECRET);

// ① 使用者按「以 CBDB 帳號登入」：產生 PKCE、state、nonce，存進**使用者自己的 session**，再導向授權端。
const codeVerifier = client.randomPKCECodeVerifier();
const state = client.randomState();
const nonce = client.randomNonce();
req.session.oidc = { codeVerifier, state, nonce };
res.redirect(client.buildAuthorizationUrl(config, {
  redirect_uri: REDIRECT_URI,
  scope: 'openid profile email',        // 必須含 openid；只接受 openid／profile／email
  state,
  nonce,
  code_challenge: await client.calculatePKCECodeChallenge(codeVerifier),
  code_challenge_method: 'S256',        // 只接受 S256，所有 client 一律強制
}).href);

// ② 回呼：函式庫會自己抓 JWKS、驗簽章，並驗 iss／aud／exp／nonce／state。
const tokens = await client.authorizationCodeGrant(config, new URL(req.originalUrl, BASE_URL), {
  pkceCodeVerifier: req.session.oidc.codeVerifier,
  expectedState: req.session.oidc.state,
  expectedNonce: req.session.oidc.nonce,
  idTokenExpected: true,
});
const claims = tokens.claims();
// 以 claims.sub 識別使用者（users.id 的字串形式）。**不要用 email 當身份鍵**：email 未驗證且使用者可自行修改。
```

**4. 下游必須自己處理的事**：

- **用 `sub` 建立與比對使用者**，不要用 `email`。
- **下游自己管工作階段**：本專案沒有單點登出，使用者在這裡登出或被停用，下游不會被通知。id_token 只是登入當下的斷言（有效期最長 1 小時），**不要當成工作階段**；也不要用 access token 證明身分（它沒有受保護的資源可呼叫）。下游的 session 壽命請自行決定，需要重新驗證時重新走一次授權流程。
- **誰能登入下游由下游決定**：本專案只證明「這是一個被管理員啟用過的 CBDB 帳號」（含一般與眾包帳號）。要限制範圍，請在下游以 `sub` 維護白名單。
- **沒有 refresh token**：這是設計決議（見 15.2）。需要時重新走授權流程即可。
- 授權請求被拒絕（`login_required`、`consent_required`、`invalid_scope`…）時，錯誤會以 `error` 參數帶回 `redirect_uri`；PKCE 缺漏、缺 `openid`、`redirect_uri` 不符等**不會**重導向，直接回 400 JSON。

---

# 舊版 API 文檔

## 使用方法
將下文輸入示例中 /api... 前接 input.cbdb.fas.harvard.edu

形如: [https://input.cbdb.fas.harvard.edu/api/post_list?id=06&start=0&list=100](https://input.cbdb.fas.harvard.edu/api/post_list?id=06&start=0&list=100)

### 現況與注意事項（2026-08 校對）

下文記錄的 14 個查詢端點目前**全部仍然可用**，但有幾件事必須先知道：

- **這些端點掛的是「訪客專用」中間件**：已登入且帳號啟用者會被 302 轉向 `/home` 而不是拿到資料。實際會不會踩到，取決於 session 有沒有被啟動——`api` 群組本身不啟動 session，只有當請求帶著命中站內網域的 `Origin`／`Referer` 標頭時（Sanctum 判定為「來自前端」）才會。因此**瀏覽器或同源 fetch 帶著 cookie 呼叫會被導開**，而伺服器端不帶這兩個標頭的呼叫即使帶了 cookie 也照樣拿到資料。最省事的做法是別帶站內 cookie。Bearer token 對它們沒有作用，也不需要。
- 限流：本節這 14 個端點都繼承 `api` 群組的 600 次／分鐘，超過回 429。
- 回應是舊格式（`total`／`start`／`end`／`data`），與 v2 的 `ok`／`data`／`pagination` 不同。
- 仍存在但**未收錄於本文件**的舊端點：`/api/query_relatives` 與 `/api/query_relatives_1`（第九節 `query_relatives_2` 的早期版本，請優先用 `_2`）、`/api/OFFICE_CODES`、`/api/OFFICE_CODE_TYPE_REL`、`/api/OFFICE_TYPE_TREE`。
- `/api/v1/` 底下的舊 CRUD 端點（`searchC_presonid`／`addC_presonid`／`updateC_presonid`／`deleteC_presonid`／`userC_presonid`）**已整組下架**（下架前它們全部已是回 500 的死碼），寫入請改用 v2（第四～十三章）；`POST /api/v1/user/login` 已改為固定回 `410 Gone`（見 14.2）。
- 新的整合工作請優先使用 v2；舊端點只維持相容、不再擴充。

## 一、根據官職類別代碼獲取其下屬官職列表
### 輸入參數:
| 參數名| 參數類型 | 說明 |
| ------ | ------ | ------ |
| id | 數字 | 官職類別代碼|
| start | 數字 | 開始筆數 |
| list | 數字 | 列表長度 |
### 輸入示例: 
`/api/post_list?id=06&start=0&list=100`獲取【唐朝】下的前100個官職(開始筆數 =0，結束筆數=99, ⻑度=100）  
`/api/post_list?id=06&start=100&list=100` 獲取【唐朝】下的第100-200個官職 (開始筆數=100，結束筆數=199, ⻑度=100)  
`/api/post_list?id=0601` 獲取【唐朝-帝后制度類】下的全部官職  

### 輸出格式:  
數據類型：`物件`  
```json
{
    "total":100,
    "start":1,
    "end":2,
    "data":[
        {"pId":"27","pName":"shang shu sheng gong bu shang shu","pNameChn":"尚書省工部尚書","pNameChnAlt":"工部尚書;尚書;工部一書;工書;冬卿;冬卿常伯"},
        {"pId":"28","pName":"shang shu sheng gong bu shi lang","pNameChn":"尚書省工部侍郎","pNameChnAlt":"工部侍郎;工侍;小司空;司平少常伯;冬官之貳;共工之貳"}        
    ]
}
```
| 屬性名| 屬性類型 | 說明 |
| ------ | ------ | ------ |
| total |  數字 | 數據總筆數 |
| start | 數字 | 當前數據開始筆數 |
| end | 數字 | 當前數據結束筆數 |
| data | 陣列 | 官職列表 |
| data[`i`].pId | 數字 | office_id |
| data[`i`].pName | 字符串 | 官職名，英文 |
| data[`i`].pNameChn | 字符串 | 官職名，中文 | 
| data[`i`].pNameChnAlt | 字符串 | 官職別名，中文 [OFFICE_CODES].[c_office_chn_alt] |  

## 二、根據入仕途徑類別代碼獲取其下屬的入仕途徑
### 輸入參數:
| 參數名| 參數類型 | 說明 |
| ------ | ------ | ------ |
| id | 字串 | 入仕類型代碼（`ENTRY_TYPES.c_entry_type`，**前綴比對**，須保留前導零如 `04`）；一個途徑掛在多個子類型下時會出現多次；省略時列出全部關聯 |
| start | 數字 | 開始筆數 |
| list | 數字 | 列表長度 |
### 輸入示例: 
`/api/entry_list?id=04` 獲取【科舉門】下的所有入仕途徑  
`/api/entry_list?id=0403` 獲取【科舉門-制舉】下的所有入仕途徑    

### 預期輸出:  
數據類型：`物件`  
```json
{
    "total":100,
    "start":1,
    "end":2,
    "data":[
        {"eId":"47","eName":"school: licentiate ","eNameChn":"學校：生員（庠生）"},
        {"eId":"173","eName":"county school student","eNameChn":"縣學生員"}        
    ]
}
```
| 屬性名| 屬性類型 | 說明 |
| ------ | ------ | ------ |
| total |  數字 | 數據總筆數 |
| start | 數字 | 當前數據開始筆數 |
| end | 數字 | 當前數據結束筆數 |
| data | 陣列 | 入仕途徑列表 |
| data[`i`].eId | 數字 | entry_code |
| data[`i`].eName | 字符串 | 入仕途徑名，英文 |
| data[`i`].eNameChn | 字符串 | 入仕途徑名，中文 |

## 三、根據名稱、存在時間等條件獲取地點
| 參數名| 參數類型 | 說明 |
| ------ | ------ | ------ |
| name | 字符串 | 地點名稱，中文或英文(必須) |
| startTime | 數字 | 起始時間(可選) |
| endTime | 數字 | 結束時間(可選) |
| accurate| 數字 | 是否精確匹配，若精確匹配為`0`，若部分匹配，為`1` ~~是的你沒看錯，真的是這樣~~ |
| start | 數字 | 開始筆數|
| list | 數字 | 列表長度 |

### 輸入示例: 
`/api/place_list?name=%E6%99%AE%E6%B4%B2%E9%81%93&accurate=1` 模糊匹配地名為“普洱道”的所有地點  
`/api/place_list?name=Puer&accurate=0` 精確匹配名稱為“Puer”的地點

### 輸出格式:  
數據類型：`物件`  
```json
{
    "total":100,
    "start":1,
    "end":2,
    "data":[
            {"pId":9099,
            "pName":"Guangzhou Shi",
            "pNameChn":"廣州市",
            "pStartTime":1912,
            "pEndTime":1949,
            "pBName":"Guangdong sheng",
            "pBNameChn":"廣東省"
            },
            {"pId":9102,
            "pName":"Guangzhou Shi",
            "pNameChn":"廣州市",
            "pStartTime":1912,
            "pEndTime":1949,
            "pBName":"Guangxi sheng",
            "pBNameChn":"廣西省"}
            ]    
}
```
| 屬性名| 屬性類型 | 說明 |
| ------ | ------ | ------ |
| total |  數字 | 數據總筆數 |
| start | 數字 | 當前數據開始筆數 |
| end | 數字 | 當前數據結束筆數 |
| data | 陣列 | 入仕途徑列表 |
| data[`i`].pId | 數字 | 地點代碼 |
| data[`i`].pName | 字符串 | 地點名稱，英文 |
| data[`i`].pNameChn | 字符串 | 地點名稱，中文 |
| data[`i`].pStartTime | 數字 | 地點起始時間|
| data[`i`].pEndTime | 數字 | 地點結束時間 |
| data[`i`].pBName | 字符串 | 上一級地點名稱，英文 |
| data[`i`].pBNameChn | 字符串 | 上一級地點名稱，中文 |

## 四、搜尋該地點下的所有地點
| 參數名| 參數類型 | 說明 |
| ------ | ------ | ------ |
| id | 數字 | 地點代碼 |
| start | 數字 |開始筆數 |
| list | 數字 | 列表⻑度 |

### 輸入示例: 
`/api/place_belongs_to?id=16773` 搜索屬於“安⻄都護府”的所有地點  

### 輸出格式:  
數據類型：`物件`  
```json
{
    "total":100,
    "start":1,
    "end":2,
    "data":[
            {"pId":9099,
            "pName":"Guangzhou Shi",
            "pNameChn":"廣州市",
            "pStartTime":1912,
            "pEndTime":1949,
            "pBName":"Guangdong sheng",
            "pBNameChn":"廣東省"
            },
            {"pId":9102,
            "pName":"Guangzhou Shi",
            "pNameChn":"廣州市",
            "pStartTime":1912,
            "pEndTime":1949,
            "pBName":"Guangxi sheng",
            "pBNameChn":"廣西省"}
            ]    
}
```
| 屬性名| 屬性類型 | 說明 |
| ------ | ------ | ------ |
| total |  數字 | 數據總筆數 |
| start | 數字 | 當前數據開始筆數 |
| end | 數字 | 當前數據結束筆數 |
| data | 陣列 | 入仕途徑列表 |
| data[`i`].pId | 數字 | 地點代碼 |
| data[`i`].pName | 字符串 | 地點名稱，英文 |
| data[`i`].pNameChn | 字符串 | 地點名稱，中文 |
| data[`i`].pStartTime | 數字 | 地點起始時間|
| data[`i`].pEndTime | 數字 | 地點結束時間 |
| data[`i`].pBName | 字符串 | 上一級地點名稱，英文 |
| data[`i`].pBNameChn | 字符串 | 上一級地點名稱，中文 |

**注：**
*  在ACCESS系統中，不論一個地點下面是否有其他地點屬於它，結果中都會返回這一地點本身。
此處亦應遵守此原則。
* 為了保證返回數據的一致性，API返回查詢結果之前應該按照相同的標準進行排序。用輸入參數中id所對應的當前表格中的id進行排序(此處為地點的id)

## 五、根據官職中英文名獲取官職列表
### 輸入參數:

| 參數名| 參數類型 | 說明 |
| ------ | ------ | ------ |
| pName | 字符串 | 官職名稱，中文或英文，經過轉碼 |
| start | 數字 | 開始筆數 |
| list | 數字 | 列表長度 |
| accurate|數字|是否採用精確匹配，是=1，否=0|

### 輸入示例: 
`/api/office_list_by_name?pName=%E5%B0%9A%E6%9B%B8%E7%9C%81%E5%B7%A5%E9%83%A8&start=1&list=2&accurate=0`搜尋所有名稱含有**尚書省工部**的官職，從第1筆開始，至多2筆結果  
`/api/office_list_by_name?pName=%E5%B0%9A%E6%9B%B8%E7%9C%81%E5%B7%A5%E9%83%A8%E4%BE%8D%E9%83%8E&start=1&list=2&accurate=1`精確匹配名稱為**尚書省工部侍郎**的官職，從第1筆開始，至多返回2筆結果

### 輸出格式示例:    
數據類型：`物件` 
```json
{
    "total":100,
    "start":1,
    "end":2,
    "data":[
        {"pId":"27","pName":"shang shu sheng gong bu shang shu","pNameChn":"尚書省工部尚書","pNameChnAlt":"工部尚書;尚書;工部一書;工書;冬卿;冬卿常伯"},
        {"pId":"28","pName":"shang shu sheng gong bu shi lang","pNameChn":"尚書省工部侍郎","pNameChnAlt":"工部侍郎;工侍;小司空;司平少常伯;冬官之貳;共工之貳"}        
    ]
}
```
| 屬性名| 屬性類型 | 說明 |
| ------ | ------ | ------ |
| total |  數字 | 數據總筆數 |
| start | 數字 | 當前數據開始筆數 |
| end | 數字 | 當前數據結束筆數 |
| data | 陣列 | 官職列表 |
| data[`i`].pId | 數字 | office_id |
| data[`i`].pName | 字符串 | 官職名，英文 |
| data[`i`].pNameChn| 字符串 | 官職名，中文 |  
| data[`i`].pNameChnAlt | 字符串 | 官職別名，中文 [OFFICE_CODES].[c_office_chn_alt] |  

## 六、根據入仕途徑中英文名獲取入仕途徑列表
### 輸入參數:
| 參數名| 參數類型 | 說明 |
| ------ | ------ | ------ |
| eName | 字符串 | 入仕途徑名稱，中文或英文，經過轉碼 |
| start | 數字 | 開始筆數 |
| list | 數字 | 列表長度 |
| accurate|數字|是否採用精確匹配，是=1，否=0|

### 輸入示例: 
`/api/entry_list_by_name?eName=%%E7%94%9F%E5%93%A1&start=1&list=2&accurate=0`搜尋所有名稱含有**生員**的入仕途徑,從第1筆開始，至多2筆結果    
`/api/entry_list_by_name?eName=%%E7%B8%A3%E5%AD%B8%E7%94%9F%E5%93%A1&start=1&list=2&accurate=1`精確匹配名稱為**縣學生員**的官職，從第1筆開始，至多2筆結果  

### 輸出格式:    
數據類型：`物件` 
示例：
```json
{
    "total":100,
    "start":0,
    "end":2,
    "data":[
        {"eId":"47","eName":"school: licentiate ","eNameChn":"學校：生員（庠生）"},
        {"eId":"173","eName":"county school student","eNameChn":"縣學生員"}        
    ]
}
```
| 屬性名| 屬性類型 | 說明 |
| ------ | ------ | ------ |
| total |  數字 | 數據總筆數 |
| start | 數字 | 當前數據開始筆數 |
| end | 數字 | 當前數據結束筆數 |
| data | 陣列 | 入仕途徑列表 |
| data[`i`].eId | 數字 | entry_code |
| data[`i`].eName | 字符串 | 入仕途徑名，英文 |
| data[`i`].eNameChn | 字符串 | 入仕途徑名，中文 |

## 七、查詢除授記錄（Office Postings）

### 輸入參數:

| 參數名         | 參數類型 | 說明                                            |
| -------------- | -------- | ----------------------------------------------- |
| office         | 陣列     | 要查詢的職官 ID 列表                            |
| useOfficePlace | 數字     | 是否啟用與職官相關的地點這一條件。是=1，否=0    |
| officePlace    | 陣列     | 與職官相關的地點列表                            |
| usePeoplePlace | 數字     | 是否啟用與人物相關的地點這一條件。是=1，否=0    |
| peoplePlace    | 陣列     | 與人物相關的地點列表                            |
| useDate        | 數字     | 是否採用日期這一條件，是=1，否=0                |
| dateType       | 字串     | 採用指數年抑或是朝代。指數年=index 朝代=dynasty |
| indexStartTime | 數字     | 指數年開始日期                                  |
| indexEndTime   | 數字     | 指數年結束日期                                  |
| dynStart       | 數字     | 開始朝代                                        |
| dynEnd         | 數字     | 結束朝代                                        |
| useXy          | 數字     | 是否使用 xy 座標，是=1，否=0                    |
| start          | 數字     | 結果開始筆數                                    |
| list           | 數字     | 列表長度                                        |

**注：`useOfficePlace` `usePeoplePlace` `useDate` 的優先級高於`officePlace` `peoplePlace` `indexYearStartTime` `indexYearEndTime` `dynStart` `dynEnd`，即若以`use`開頭的三個變數取值為 0，就不使用相應的條件（不論其陣列是否為空）**
**注：如果使用朝代作為條件，返回的結果中應包括`dynStart` `dynEnd`中指定的朝代**

### 輸入示例:

**注：採用 POST 方法，Content-Type: application/json**
`/api/query_office_postings`

```json
RequestPayload:{
    "office":[920,1022,1023],
    "useOfficePlace":0,
    "officePlace":[],
    "usePeoplePlace":1,
    "peoplePlace":[2928,10522,12553,13947,13949],
    "useDate":1,
    "dateType":"index",
    "indexStartTime":960,
    "indexEndTime":1250,
    "dynStart":null,
    "dynEnd":null,
    "useXy":1,
    "start":11,
    "list":10
}
```

#### 查詢示例 (by POST)

```
https://input.cbdb.fas.harvard.edu/api/query_office_postings?RequestPayload={"office":[920,1022,1023],"useOfficePlace":0,"officePlace":[],"usePeoplePlace":0,"peoplePlace":[],"useDate":0,"dateType":"index","indexStartTime":960,"indexEndTime":1250,"dynStart":null,"dynEnd":null,"useXy":0,"start":0,"list":65535}
```

說明：查找所有曾擔任宰相、左丞相、右丞相（宋朝），且人物地點為興化/興化軍，指數年介於 960 和 1250 年間的人的任官記錄。返回結果的第 11 筆到第 20 筆。

### 輸出格式:

數據類型：`物件`
示例

```json
{
    "total":100,
    "start":11,
    "end":20,
    "data":[
        {"PersonID":332,"Name": "Zhang Yong", "NameChn": "張詠", "Sex": "M", "IndexYear": 1005, "AddrID": 11273, "AddrType":"Basic Affiliation","AddrTypeChn":"籍貫（基本地址）","AddrName": "Juancheng", "AddrChn": "鄄城", "X": 115.5583, "Y": 35.61019, "OfficeCode":2383,"OfficeName":"Left Assistant Director of the Department of Affairs(Hucker)","OfficeNameChn":"尚書省左丞","FirstYear":1010,"LastYear":0,"Dynasty":"未詳","OfficeAddrID":0,"OfficeAddrName":"[Unknown]","OfficeAddrChn":"[未詳]","OfficeX":"","OfficeY":"","office_xy_count": " 6", "PostingID":63598,"ApptType":"","ApptTypeChn":"","AssumedOffice":"","AssumedOfficeChn":"","Notes":"LZL MasterFileLineID12259"}
        ...
        ]
}
```

| 屬性名                        | 屬性類型 | 說明             |
| ----------------------------- | -------- | ---------------- |
| total                         | 數字     | 數據總筆數       |
| start                         | 數字     | 當前數據開始筆數 |
| end                           | 數字     | 當前數據結束筆數 |
| data                          | 陣列     | 除授記錄列表     |
| data[`i`].PersonID            | 數字     | 人物 ID          |
| data[`i`].Name                | 字符串   | 人物名，英文     |
| data[`i`].NameChn             | 字符串   | 人物名，中文     |
| data[`i`].Sex                 | 字符串   | 人物性別         |
| data[`i`].IndexYear           | 數字     | 人物指數年       |
| data[`i`].AddrID              | 數字     | 人物地點 ID      |
| data[`i`].AddrType            | 字符串   | 地點類型，英文   |
| data[`i`].AddrTypeChn         | 字符串   | 地點類型，中文   |
| data[`i`].AddrName            | 字符串   | 人物地點，英文   |
| data[`i`].AddrChn             | 字符串   | 人物地點，中文   |
| data[`i`].X                   | 數字     | 人物地點經度座標 |
| data[`i`].Y                   | 數字     | 人物地點緯度座標 |
| data[`i`].OfficeCode          | 數字     | 官職 ID          |
| data[`i`].OfficeName          | 字符串   | 官職名，英文     |
| data[`i`].OfficeNameChn       | 字符串   | 官職名，中文     |
| data[`i`].FirstYear           | 數字     | 任官開始年       |
| data[`i`].LastYear            | 數字     | 任官結束年       |
| data[`i`].Dynasty             | 字符串   | 朝代             |
| data[`i`].OfficeAddrID        | 數字     | 官職地點 ID      |
| data[`i`].OfficeAddrName      | 字符串   | 官職地點名，英文 |
| data[`i`].OfficeAddrChn       | 字符串   | 官職地點名，中文 |
| data[`i`].OfficeX             | 數字     | 官職地點經度座標 |
| data[`i`].OfficeY             | 數字     | 官職地點緯度座標 |
| data[`i`].office_xy_count     | 數字     | 職官地址數       |
| data[`i`].PostingID           | 數字     | 除授記錄         |
| data[`i`].ApptType            | 字符串   | 除授類型，英文   |
| data[`i`].ApptTypeChn         | 字符串   | 除授類型，中文   |
| data[`i`].AssumptionOffice    | 字符串   | 赴任情況，英文   |
| data[`i`].AssumptionOfficeChn | 字符串   | 赴任情況，中文   |
| data[`i`].Notes               | 字符串   | 備註             |

#### 補充說明：

若要忽略地址只檢索官職，示例如下：

宋代所有地區的知州(office_id = 950)

```/api/query_office_postings?RequestPayload={"office":[950],"useOfficePlace":0,"officePlace":[],"usePeoplePlace":0,"peoplePlace":[],"useDate":0,"dateType":"index","indexStartTime":960,"indexEndTime":1250,"dynStart":null,"dynEnd":null,"useXy":0,"start":0,"list":65535}```

若要忽略官職檢索本地區的所有任官者，可使用「通過地區查詢」API 進行檢索。（「查詢除授記錄（Office Postings）」API 中官職 ID 是必填項。）

## 八、通過入仕途徑查詢人物

### 輸入參數:

| 參數名         | 參數類型 | 說明                                                                                       |
| -------------- | -------- | ------------------------------------------------------------------------------------------ |
| entry          | 陣列     | 要查詢的入仕途徑 ID 列表                                                                   |
| usePeoplePlace | 數字     | 是否啟用與人物相關的地點這一條件。是=1，否=0                                               |
| peoplePlace    | 陣列     | 與人物相關的地點列表                                                                       |
| locationType   | 字符串   | 與人物相關的地點的類型 pAddr 為僅查找人物地點 eAddr 為僅查找入仕地點 peAddr 為同時查找兩者 |
| useDate        | 數字     | 是否採用年份這一條件，是=1，否=0                                                           |
| dateType       | 字符串   | 年份類型 entry 為入仕年 index 為指數年 dynasty 為朝代                                      |
| dateStartTime  | 數字     | 年份開始日期                                                                               |
| dateEndTime    | 數字     | 年份結束日期                                                                               |
| dynStart       | 數字     | 朝代開始                                                                                   |
| dynEnd         | 數字     | 朝代結束                                                                                   |
| useXy          | 數字     | 是否使用 xy 座標，是=1，否=0                                                               |
| start          | 數字     | 結果開始筆數                                                                               |
| list           | 數字     | 列表長度                                                                                   |

**注：`usePeoplePlace` `useDate` 的優先級高於`peoplePlace` `locationType` `dateType` `dateStartTime` `dateEndTime`，即若以`use`開頭的 2 個變數取值為 0，就不使用後面的條件（不論陣列是否為空）**
**注：當 `dateType` 取值為 `entry` 或 `index` 時，僅考慮 `dateStartTime` 與 `dateEndTime` 兩個字段的值，不考慮 `dynStart` 與 `dynEnd` 的取值。反之， 當 `dateType` 取值為 `dynasty` 時，僅考慮 `dynStart` 與 `dynEnd` 的取值，不考慮 `dateStartTime` 與 `dateEndTime` 兩個字段的值**

### 輸入示例:

**注：採用 POST 方法，Content-Type: application/json**
`/api/query_entry_postings`

```json
RequestPayload:{
    "entry": [36],
    "usePeoplePlace": 0,
    "peoplePlace":[],
    "locationType": "peAddr",
    "useDate": 1,
    "dateType": "entry",
    "dateStartTime": 1368,
    "dynStart": null,
    "dynEnd": null,
    "dateEndTime": 1644,
    "useXy": 1,
    "start": 1,
    "list": 10
}
```

#### 查詢示例 (by POST)

```https://input.cbdb.fas.harvard.edu/api/query_entry_postings?RequestPayload={"entry":[36],"usePeoplePlace":0,"peoplePlace":[],"locationType":"peAddr","useDate":1,"dateType":"entry","dateStartTime":1368,"dynStart":null,"dynEnd":null,"dateEndTime":1644,"useXy":1,"start":1,"list":10}```

說明：查找入仕途徑為科舉：進士（籠統）且入仕年介於 1368-1644 的所有人物。返回第 1-10 筆結果

```json
RequestPayload:{
    "entry":[36],
    "usePeoplePlace":0,
    "peoplePlace":[],
    "locationType":"peAddr",
    "useDate":1,
    "dateType":"entry",
    "dateStartTime":null,
    "dateEndTime":null,
    "dynStart": 17,
    "dynEnd": 20,
    "useXy":1,
    "start":1,
    "list":10
}
```

#### 查詢示例 (by POST)

```
https://input.cbdb.fas.harvard.edu/api/query_entry_postings?RequestPayload={"entry":[36],"usePeoplePlace":0,"peoplePlace":[],"locationType":"peAddr","useDate":1,"dateType":"entry","dateStartTime":1115,"dynStart":17,"dynEnd":20,"dateEndTime":1644,"useXy":1,"start":1,"list":10}
```

說明：查找入仕途徑為科舉：進士（籠統）且入仕年介於 金朝 到 清朝 的所有人物。返回第 1-10 筆結果

### 輸出格式:

數據類型：`物件`
示例

```json
{
    "total":100,
    "start":1,
    "end":10,
    "data":[
        {"PersonID":26219,"Name": "Sheng Yingyang", "NameChn": "盛應陽", "Sex": "M", "IndexYear": 1553, "EntryDesc":"examination: jinshi (general)","EntryChn":"科舉: 進士(籠統)","EntryYear":1526,"EntryRank":0,"KinType":"U","KinName":"Wei Xiang","KinChn":"未詳","Association":"[Undefined]","AssocName":"Wei Xiang","AssocChn":"未詳","AddrType":"Basic Affiliation","AddrTypeChn":"籍貫（基本地址）","AddrName": "Wu Xian", "AddrChn": "吳縣", "X": 120.61862, "Y": 31.31271,"xy_count":17,"ParentState":"[Unknown]","ParentStateChn":"未詳","EntryPlace":"","EntryPlaceChn":"","EntryX":"","EntryY":"","entry_xy_count":""}
        ...
        ]
}
```

| 屬性名| 屬性類型 | 說明 |
| ------ | ------ | ------ |
| total |  數字 | 數據總筆數 |
| start | 數字 | 當前數據開始筆數 |
| end | 數字 | 當前數據結束筆數 |
| data | 陣列 | 除授記錄列表 |
| data[`i`].PersonID | 數字 | 人物ID |
| data[`i`].Name | 字符串 | 人物名，英文 |
| data[`i`].NameChn | 字符串 | 人物名，中文 |
| data[`i`].Sex | 字符串 | 人物性別 |
| data[`i`].IndexYear | 數字 | 人物指數年 |
| data[`i`].EntryDesc | 字符串 | 入仕途徑，英文 |
| data[`i`].EntryChn | 字符串 | 入仕途徑，中文 |
| data[`i`].EntryYear | 數字 | 入仕年 |
| data[`i`].EntryRank | 數字 | 考試排名 |
| data[`i`].KinType | 字符串 | 親屬關係 |
| data[`i`].KinName | 字符串 | 親屬姓名，英文 |
| data[`i`].KinChn | 字符串 | 親屬姓名，中文 |
| data[`i`].Association | 字符串 | 社會關係 |
| data[`i`].AssocName | 字符串 | 社會關係人姓名，英文 |
| data[`i`].AssocChn | 字符串 | 社會關係人姓名，中文 |
| data[`i`].AddrID | 數字 | 人物地點ID |
| data[`i`].AddrName | 字符串 | 人物地點，英文 |
| data[`i`].AddrChn | 字符串 | 人物地點，中文 |
| data[`i`].X | 數字 | 人物地點經度座標 |
| data[`i`].Y | 數字 | 人物地點緯度座標 |
| data[`i`].xy_count | 數字 | 結果同一人物地點的人物數 |
| data[`i`].ParentState | 字符串 | 父母情況，英文 |
| data[`i`].ParentStateChn | 字符串 | 父母情況，中文 |
| data[`i`].EntryPlace | 字符串 | 入仕地點，英文 |
| data[`i`].EntryPlaceChn | 字符串 | 入仕地點，中文 |
| data[`i`].EntryX | 數字 | 入仕地點經度座標 |
| data[`i`].EntryY | 數字 | 入仕地點緯度座標 |
| data[`i`].dynasty | 數字 | 朝代 英文 |
| data[`i`].dynastyChn| 數字 | 朝代 中文 |
| data[`i`].entry_xy_count | 數字 | 結果同一入仕地點的人物數 |


## 九、根據給定人物陣列查詢人物親屬
### 輸入參數:
數據類型：`物件`
| 參數名| 參數類型 | 說明 |
| ------ | ------ | ------ |
| people | 陣列 | 要查詢的人物ID列表 |
| mCircle|數字|是否採用五服查詢，是=1，否=0|
| MAncGen | 數字 | 最大祖先距離 |
| MDecGen | 數字 | 最大後代距離 |
| MColLink | 數字 | 最大同輩距離 |
| MMarLink | 數字 | 最大姻親距離 |
| MLoop | 數字 | 最大循環次數 |

**注：`mCircle` 的優先級高於`MAncGen` `MDecGen` `MColLink` `MMarLink` `MLoop `，即若以`mCircle`開頭的變數取值為0，則查詢列表人物的五服親屬，不論`MAncGen` `MDecGen` `MColLink` `MMarLink` `MLoop `取值為何**
### 輸入示例: 
**注：採用POST方法，Content-Type: application/json**
`/api/query_relatives_2`
```json
RequestPayload:{
    "people":[1762],
    "mCircle":0,
    "MAncGen":1,
    "MDecGen":1,
    "MColLink":1,
    "MMarLink":1,
    "MLoop":2
}
```

#### 查詢示例 (by POST)

```
https://input.cbdb.fas.harvard.edu/api/query_relatives_2?RequestPayload={"people":[1762],"mCircle":0,"MAncGen":1,"MDecGen":1,"MColLink":1,"MMarLink":1,"MLoop":2}
```

說明：查找王安石的親屬，採用自定義參數查找。最大向上1層，最大向下1層，最大同輩關係為1層，最大婚姻關係為1層   

### 預期輸出示例:    
數據類型：`物件` 
```json
{
    "total":100,
    "start":1,
    "end":2,
    "data":[
        {"rId":"1762","rName":"Wang Anshi","rNameChn":"王安石","pId":"1762","pName":"Wang Anshi","pNameChn":"王安石","pAddrID":"100513","pAddrType":"Basic Affiliation","pAddrTypeChn":"籍貫（基本地址）","pAddrName":"Linchuan","pAddrNameChn":"臨川","pX":"116.351341","pY":"27.984781","Id":"7404","Name":"Ye Tao","NameChn":"葉濤","IndexYear":"1080","sex":"M","pkinship":"DH","rKinship":"DH","up":0,"down":1,"col":0,"mar":1,"AddrID":"100650","AddrType":"Basic Affiliation","AddrTypeChn":"籍貫（基本地址）","AddrName":"Longquan","AddrNameChn":"龍泉","X":"119.12091","Y":"28.082565","xy_count":1,"pDistance":"272.04077877","rDistance":"272.04077877","KinRelCal":"","Notes":"據宋史列傳CBDB宋史分傳#1055"},
        {"rId":"1762","rName":"Wang Anshi","rNameChn":"王安石","pId":"1760","pName":"Wang Anli","pNameChn":"王安禮","pAddrID":"100513","pAddrType":"Basic Affiliation","pAddrTypeChn":"籍貫（基本地址）","pAddrName":"Linchuan","pAddrNameChn":"臨川","pX":"116.351341","pY":"27.984781","Id":"20583","Name":"Wang Jian","NameChn":"王瑊","IndexYear":"1093","sex":"M","pkinship":"SSS","rKinship":"BSSS","up":0,"down":3,"col":1,"mar":0,"AddrID":"100513","AddrType":"Basic Affiliation","AddrTypeChn":"籍貫（基本地址）","AddrName":"Linchuan","AddrNameChn":"臨川","X":"116.351341","Y":"27.984781","xy_count":17,"pDistance":"0","rDistance":"0","KinRelCal":"","Notes":""}       
    ]
}
```
| 屬性名| 屬性類型 | 說明 |
| ------ | ------ | ------ |
| total |  數字 | 數據總筆數 |
| start | 數字 | 當前數據開始筆數 |
| end | 數字 | 當前數據結束筆數 |
| data | 陣列 | 結果列表 |
| data[`i`].rId | 數字 | 中心人物ID |
| data[`i`].rName | 字符串 | 中心人物名，英文 |
| data[`i`].rNameChn | 字符串 | 中心人物名，中文 ||
| data[`i`].Id | 數字 | 親屬關係目標人物ID |
| data[`i`].Name | 字符串 | 親屬關係目標人物名，英文 |
| data[`i`].NameChn | 字符串 | 親屬關係目標人物名，中文 |
| data[`i`].Sex | 字符串 | 親屬關係目標人物性別 |
| data[`i`].IndexYear | 數字 | 親屬關係目標人物指數年 |
| data[`i`].rKinship | 字符串 | 與中心人物的親屬關係 |
| data[`i`].up | 數字 | 向上查找的距離 |
| data[`i`].down | 數字 | 向下查找的距離 |
| data[`i`].col | 數字 | 同輩關係查找的距離 |
| data[`i`].mar | 數字 | 姻親關係查找的距離 |
| data[`i`].AddrID | 數字 | 親屬關係目標人物地點ID |
| data[`i`].AddrType | 字符串 | 親屬關係目標人物地點類型，英文 |
| data[`i`].AddrTypeChn | 字符串 | 親屬關係目標人物地點類型，中文 |
| data[`i`].AddrName | 字符串 |親屬關係目標人物地點名，英文 |
| data[`i`].AddrNameChn | 字符串 | 親屬關係目標人物地點名，中文 |
| data[`i`].X | 數字 | 親屬關係目標人物地點經度座標 |
| data[`i`].Y | 數字 | 親屬關係目標人物地點緯度座標 |
| data[`i`].rDistance | 數字 | 親屬關係目標人物所的點與中心人物的地點之距離 |
| data[`i`].xy_count | 數字 | 結果中親屬關係目標人物所在地點的總人物數 |
| data[`i`].Notes  | 字符串 | 備註 |

**注：返回中心人物記錄時`rKinship`取值為`'ego'`，以p開頭的變數返回`''`（空字符串）即可**

## 十、根據社會關係類型代碼獲取社會關係
### 輸入參數:
| 參數名| 參數類型 | 說明 |
| ------ | ------ | ------ |
| aType| 數字 | 社會關係類型代碼 |

### 輸入示例: 
**注：採用GET方法**
`/api/get_assoc?aType=0406`
說明：獲取薦舉保任下的所有社會關係   
  
### 預期輸出示例:    
數據類型：`物件` 
```json
{
    "total":10,
    "start":1,
    "end":2,
    "data":[
        {"aId":"351","aName":"Posthumous titular office prosposed for","aNameChn":"提議封贈Y"},       
    ]
}
```
| 屬性名| 屬性類型 | 說明 |
| ------ | ------ | ------ |
| total |  數字 | 數據總筆數 |
| start | 數字 | 當前數據開始筆數 |
| end | 數字 | 當前數據結束筆數 |
| data | 陣列 | 結果列表 |
| data[`i`].aId | 數字 | 社會關係code |
| data[`i`].aName | 字符串 | 社會關係名，英文 |
| data[`i`].aNameChn | 字符串 | 社會關係名，中文 |

## 十一、查找社會關係
### 輸入參數:
| 參數名| 參數類型 | 說明 |
| ------ | ------ | ------ |
| aName| 字符串 | 社會關係名，中文或英文 |

### 輸入示例: 
**注：採用GET方法**
**注：採用模糊匹配**
`/api/find_assoc?aName=%E9%96%80%E4%BA%BA`
說明：匹配所有含有“門人”的記錄
  
### 預期輸出示例:    
數據類型：`物件` 
```json
{
    "total":10,
    "start":1,
    "end":2,
    "data":[
        {"aId":351,
        "aName":"Posthumous titular office prosposed for","aNameChn":"提議封贈Y"
        },       
    ]
}
```
| 屬性名| 屬性類型 | 說明 |
| ------ | ------ | ------ |
| total |  數字 | 數據總筆數 |
| start | 數字 | 當前數據開始筆數 |
| end | 數字 | 當前數據結束筆數 |
| data | 陣列 | 結果列表 |
| data[`i`].aId | 數字 | 社會關係code |
| data[`i`].aName | 字符串 | 社會關係名，英文 |
| data[`i`].aNameChn | 字符串 | 社會關係名，中文 |

## 十二、查詢社會關係
### 輸入參數:
數據類型：`物件`
| 參數名| 參數類型 | 說明 |
| ------ | ------ | ------ |
| association | 陣列 | 要查詢的社會關係列表 |
| place|陣列|人物地點列表|
| usePeoplePlace | 數字 | 是否啟用人物地點列表，是=1，否=0 |
| useXy|數字|是否使用xy座標，是=1，否=0|
| indexYear|數字|是否採用指數年，是=1，否=0|
| indexStartTime|數字|指數年開始日期|
| indexEndTime|數字|指數年結束日期|
| broad|數字|行政區域範圍是廣義的還是狹義的。廣義=1，狹義=0。廣義 `+/- 0.06` 狹義 `+/- 0.03`|

**注：`usePeoplePlace` 的優先級高於`place`，即若以`usePeoplePlace`開頭的變數取值為0，則不採用人物地點列表，不論其取值是否為空**
### 輸入示例: 
**注：採用POST方法，Content-Type: application/json**
`/api/query_associates`
```json
RequestPayload:{
    "association":[22],
    "place":[101125],
    "usePeoplePlace":1,
    "useXy":1,
    "indexYear":1,
    "indexStartTime":960,
    "indexEndTime":1250,
    "broad":0
}
```

#### 查詢示例 (by POST)

```
https://input.cbdb.fas.harvard.edu/api/query_associates?RequestPayload={"association":[22],"place":[101125],"usePeoplePlace":1,"useXy":1,"indexYear":1,"indexStartTime":960,"indexEndTime":1250,"broad":0}
```

說明：查找滿足下列關係的Y：所有指數年在960年至1250年間，地點在“建州”的人物（X），其有“為Y之學生”關係。換句話說就是：查找960年至1250年間且地點在“建州”的人物（X）的老師（Y）  

`/api/query_associates`
```json
RequestPayload:{
    "association":[23],
    "place":[101125],
    "usePeoplePlace":1
}
```

#### 查詢示例 (by POST)

```
https://input.cbdb.fas.harvard.edu/api/query_associates?RequestPayload={"association":[23],"place":[101125],"usePeoplePlace":1,"useXy":1,"indexYear":0,"indexStartTime":null,"indexEndTime":null,"broad":0}
```

說明：查找滿足下列關係的Y：所有地點在“建州”的人物（X），其有“為Y之老師”關係。換句話說就是要查找地點在“建州”的人物（X）的學生（Y）  

### 預期輸出示例:    
數據類型：`物件` 
```json
{
    "total":100,
    "start":1,
    "end":2,
    "data":[
        {"pId":"46398","pName":"Liang Zhuan","pNameChn":"梁瑑","aId":"3257","aName":"Zhu Xi","aNameChn":"朱熹","pIndexYear":"","pSex":"M","aIndexYear":"1189","aSex":"M","pAddrID":"100577","pAddrName":"Shaowu","pAddrNameChn":"邵武","pX":"114.483398","pY":"27.337692","aAddrID":"101125","aAddrName":"Jianzhou","aAddrNameChn":"建州","aX":"118.32378387","aY":"27.038864136","pKinshipRelation":"U","pKinshipRelationChn":"未詳","pKinName":"Wei Xiang","pKinNameChn":"未詳","aKinshipRelation":"U","aKinshipRelationChn":"未詳","aKinName":"Wei Xiang","aKinNameChn":"未詳","distance":"89.516896410","p_xy_count":17,"a_xy_count":7,"KinRelCal":""},       
    ]
}
```
| 屬性名| 屬性類型 | 說明 |
| ------ | ------ | ------ |
| total |  數字 | 數據總筆數 |
| start | 數字 | 當前數據開始筆數 |
| end | 數字 | 當前數據結束筆數 |
| data | 陣列 | 結果列表 |
| data[`i`].pId | 數字 | 中心人物ID |
| data[`i`].pName | 字符串 | 中心人物名，英文 |
| data[`i`].pNameChn | 字符串 | 中心人物名，中文 |
| data[`i`].pSex | 字符串 | 中心人物性別 |
| data[`i`].pIndexYear | 數字 | 中心人物指數年 |
| data[`i`].pAddrID | 數字 | 中心人物的地點ID |
| data[`i`].pAddrName | 字符串 | 中心人物的地點名，英文 |
| data[`i`].pAddrNameChn | 字符串 | 中心人物的地點名，中文 |
| data[`i`].pX | 數字 | 中心人物的地點經度座標 |
| data[`i`].pY | 數字 | 中心人物的地點緯度座標 |
| data[`i`].p_xy_count | 數字 | 結果中中心人物所在地點的總人物數| 
| data[`i`].pKinshipRelation | 字符串 | 中心人物的親屬關係名，英文 |
| data[`i`].pKinshipRelationChn | 字符串 | 中心人物的親屬關係名，中文 |
| data[`i`].pKinName | 字符串 | 中心人物的親屬姓名，英文 |
| data[`i`].pKinNameChn | 字符串 | 中心人物的親姓名，中文 |
| data[`i`].pAddrNameChn | 字符串 | 中心人物的地點名，中文 |
| data[`i`].aId | 數字 | 社會關係人ID |
| data[`i`].aName | 字符串 | 社會關係人物名，英文 |
| data[`i`].aNameChn | 字符串 | 社會關係人物名，中文 |
| data[`i`].aSex | 字符串 | 社會關係人物性別 |
| data[`i`].aIndexYear | 數字 | 社會關係人物指數年 |
| data[`i`].aAddrID | 數字 | 社會關係人地點ID |
| data[`i`].aAddrName | 字符串 |社會關係人地點名，英文 |
| data[`i`].aAddrNameChn | 字符串 | 社會關係人地點名，中文 |
| data[`i`].aX | 數字 | 社會關係人地點經度座標 |
| data[`i`].aY | 數字 | 社會關係人地點緯度座標 |
| data[`i`].a_xy_count | 數字 |結果中社會關係人所在地點的總人物數 人物數 |
| data[`i`].aKinshipRelation | 字符串 | 社會關係人的親屬關係名，英文 |
| data[`i`].aKinshipRelationChn | 字符串 | 社會關係人的親屬關係名，中文 |
| data[`i`].aKinName | 字符串 | 社會關係人的親屬姓名，英文 |
| data[`i`].aKinNameChn | 字符串 | 社會關係人的親姓名，中文 |
| data[`i`].distance | 數字 | 中心人物與社會關係人之間的距離|

## 十三、查詢社會關係網路

### 輸入參數:

數據類型：`物件`

| 參數名| 參數類型 | 說明 |
| ------ | ------ | ------ |
| people | 陣列 | 要查詢的人物ID列表 |
| assocCode | 陣列 | 要查詢的社會關係代碼 |
| assocType | 陣列 | 要查詢的社會關係大類 |
| maxNodeDist | 數字 | 最大N度分隔步數。取值為 0, 1, 2. 默認為 1 |
| place | 陣列 | 人物地點列表|
| usePeoplePlace | 數字 | 是否啟用人物地點列表，是=1，否=0. 默認為 0 |
| useXy | 數字 | 是否使用xy座標，是=1，否=0. 默認為 0 |
| broad |數字 | 行政區域範圍是廣義的還是狹義的。廣義=1，狹義=0. 廣義 `+/- 0.06` 狹義 `+/- 0.03`. 默認為 0 |
| indexYear | 數字 | 是否採用指數年，是=1，否=0. 默認為 0 |
| indexStartTime | 數字 | 指數年開始日期 |
| indexEndTime | 數字 | 指數年結束日期 |
| useDy | 數字 | 是否採用朝代，是=1，否=0. 默認為 0 |
| dynStart | 數字 | 開始朝代 |
| dynEnd | 數字 | 結束朝代 |
| includeMale | 數字 | 是否包含男性，是=1，否=0. 默認為 1 |
| includeFemale | 數字 | 是否包含女性，是=1，否=0. 默認為 1 |
| start | 數字 | 開始筆數 |
| list | 數字 | 列表長度 |

#### 輸入示例:

注：採用POST方法，Content-Type: application/json ```/api/query_assoc_network```

```
RequestPayload:{
    "people":[1762, 3767],
    "assocCode": [429]
    "assocType":[02],
    "maxNodeDist":1,
    "place":[13305],
    "usePeoplePlace":1,
    "broad":0,
    "useDy":1,
    "dynStart":15,
    "dynEnd":15,
    "includeMale",1,
    "includeFemale",1,
}
```

#### 查詢示例 (by POST)

```
https://input.cbdb.fas.harvard.edu/api/query_assoc_network?RequestPayload={"people":[1762,3767],"assocCode":[429],"assocType":["02"],"maxNodeDist":1,"place":[13305],"usePeoplePlace":1,"broad":0,"useDy":1,"dynStart":15,"dynEnd":15,"includeMale":1,"includeFemale":1, "start":0, "list":10}
```

說明：查找王安石（1762）和蘇軾（3767）的社會網路，查詢條件是所有和他們之間有直接（單步關係 "usePeoplePlace":1）的社會關係為：致書（ "assocCode": [429]）和學術關係（"assocType":[02]）的宋代（"dynStart":15,"dynEnd":15,）眉山（"place":[13305]）附近（"broad":0）的人物。並且查詢出這些人物之間的關係。例如，蘇軾致書的對象弟弟蘇轍 1493，以及蘇軾的老師劉巨 26417. 這兩個人物自己其實也有關係（劉巨也是蘇轍的老師）。在蘇軾的 maxNodeDist = 1 查詢中也希望呈現劉巨和蘇轍的關係。

##### 查詢細節：

##### 在 ASSOC_DATA 表中透過以下多條件(and 關係)進行查詢（以 maxNodeDist = 1 為例）

- c_personid 欄位的為值 1762 與 3767。（王安石和蘇軾）

- c_assoc_code 欄位為 429; 以及符合 assocType 為 02 的所有 c_assoc_code, 查詢方法如下：

```
SELECT ASSOC_CODE_TYPE_REL.c_assoc_code
FROM ASSOC_CODE_TYPE_REL
WHERE ASSOC_CODE_TYPE_REL.c_assoc_type_id in
(SELECT ASSOC_TYPES.c_assoc_type_id FROM ASSOC_TYPES WHERE ASSOC_TYPES.c_assoc_type_parent_id = '02')
```

- 使用 ASSOC_DATA.c_assoc_id join 到 BIOG_MAIN 的 c_personid, 查詢所有 c_dy 為 15 的記錄（c_personid 和 c_assoc_id 必須都為 15）

- 使用 ASSOC_DATA.c_personid, ASSOC_DATA.c_assoc_id join 到 BIOG_MAIN 的 c_index_addr_id, 查詢所有 c_index_addr_id 為 13305 的記錄。broad 的演算法與「查詢社會關係網路」相同：使用 c_index_addr_id join 到 ADDR_CODES.c_addr_id, 找到 x_coord, y_coord. 透過廣義 `+/- 0.06` 狹義 `+/- 0.03` 從 ADDR_CODES 獲取範圍內的 c_addr_id. 再使用獲得的 c_addr_id 作為條件，過濾 BIOG_MAIN 的 c_index_addr_id 對應 personid 的 ASSOC_DATA.c_assoc_id 記錄。

- 將查詢到的所有人物置入 ASSOC_DATA 查詢所有人物之間的關係。

  ##### 過濾條件為 OR 連接的三個條件：
    
  - 若此人物 ASSOC_DATA.c_personid 在 URL 的 "people":[...] 中，且此人在 ASSOC_DATA 中有符合條件之記錄，那麼
      
      - 若其關係人 ASSOC_DATA.c_assoc_id 不在 "people":[...] 中，其關係人 ASSOC_DATA.c_assoc_id 之 c_addr_id 需為 13305.
      
      - 若其關係人 ASSOC_DATA.c_assoc_id 亦在 "people":[...] 中，則此條 ASSOC_DATA 記錄需要保留。（此狀況中，關係中雙方 c_addr_id 可均非 13305）.
        
  - 若此關係人 ASSOC_DATA.c_assoc_id 在 URL 的 "people":[...] 中，且此人在 ASSOC_DATA 中有符合條件之記錄，那麼
      
      - 若其 ASSOC_DATA.c_personid 不在 "people":[...] 中，此 ASSOC_DATA.c_person 之 c_addr_id 需為 13305.
      
      - 若其 ASSOC_DATA.c_personid 亦在 "people":[...] 中，則此條 ASSOC_DATA 記錄需要保留。（此狀況中，關係中雙方 c_addr_id 可均非 13305）.
        
  - ASSOC_DATA.c_personid, ASSOC_DATA.c_assoc_id 的 c_addr_id 都需要為 13305
    
##### 關於 maxNodeDist 的設定

- 當 maxNodeDist 為 0 時，查詢 people（本例中為 "people":[1762, 3767]）中相互的社會網路關係，即 ASSOC_DATA 中 c_personid 与 c_assoc_id 均为 people（本例中為 "people":[1762, 3767]）陣列裡的 id. 來自使用者的地址、時間、性別等查詢條件均有效。其地址限制條件與[過濾條件為 OR 連接的三個條件](https://github.com/cbdb-project/cbdb-online-main-server/blob/develop/API.md#%E9%81%8E%E6%BF%BE%E6%A2%9D%E4%BB%B6%E7%82%BA-or-%E9%80%A3%E6%8E%A5%E7%9A%84%E4%B8%89%E5%80%8B%E6%A2%9D%E4%BB%B6)一致

- 當 maxNodeDist 為 2 時，首先查詢方式和 maxNodeDist = 1 相同。在獲得的 maxNodeDist = 1 查詢結果中，將 ASSOC_DATA.c_assoc_id 作為 ASSOC_DATA.personid, 再進行一次 maxNodeDist = 1 查詢。（一定當心不要重覆查回前一次查詢的結果。即避免 a>>b, b>>a）將兩次查詢的結果合併，以 c_personid, c_assoc_id, c_assoc_code, c_text_title 去重。其地址限制條件與[過濾條件為 OR 連接的三個條件](https://github.com/cbdb-project/cbdb-online-main-server/blob/develop/API.md#%E9%81%8E%E6%BF%BE%E6%A2%9D%E4%BB%B6%E7%82%BA-or-%E9%80%A3%E6%8E%A5%E7%9A%84%E4%B8%89%E5%80%8B%E6%A2%9D%E4%BB%B6)一致

- 當 maxNodeDist 大於 2 時，返回：「API 暫不支援 maxNodeDist 大於 2 之查詢」。考慮到 maxNodeDist 帶來的運算量以及返回資料的數量，線上 API 暫時忽略 maxNodeDist > 2 的查詢請求

注：在查詢結果中，希望包含被查詢出來所有人之間的關係。譬如，蘇軾的老師是劉巨，蘇軾曾經致書蘇轍，***蘇轍的老師也是劉巨***。我們在用蘇軾作為查詢對象查 maxNodeDist >= 1 的時候，不僅希望能看到蘇軾的老師是劉巨，蘇軾曾經致書蘇轍，也希望能查到蘇轍的老師也是劉巨。

### 預期輸出示例:  

數據類型：`物件` 

```json
{
    "total":100,
    "start":1,
    "end":2,
    "data":[
        {"pId":"1493","pName":"Su Zhe","pNameChn":"蘇轍","aId":"3257","aName":"Liu Ju(2)","aNameChn":"劉巨","pIndexYear":"1039","pSex":"M","aIndexYear":"","aSex":"M","pAddrID":"13305","pAddrName":"Meishan","pAddrNameChn":"眉山","pX":"103.831459","pY":"30.050497","aAddrID":"13305","aAddrName":"Meishan","aAddrNameChn":"眉山","aX":"103.831459","aY":"30.050497","pAssocRelationId":"22", "pAssocRelation":"Student of","pAssocRelationChn":"為Y之學生","distance":"0","count":1},       
    ]
}
```

| 屬性名                        | 屬性類型 | 說明                   |  對應欄位  |
| ---------------------------- | -------- | ---------------------- | --------- |
| total                        | 數字     | 數據總筆數              |           |
| start                        | 數字     | 當前數據開始筆數         |           |
| end                          | 數字     | 當前數據結束筆數         |           |
| data                         | 陣列     | 除授記錄列表            |           |
| data[`i`].pId                | 數字     | 人物 ID                 | ASSOC_DATA.c_personid  |
| data[`i`].pName              | 字串     | 人物名，英文            | ASSOC_DATA.c_personid join BIOG_MAIN.c_personid to get BIOG_MAIN.c_name |
| data[`i`].pNameChn           | 字串     | 人物名，中文           | ASSOC_DATA.c_personid join BIOG_MAIN.c_personid to get BIOG_MAIN.c_name_chn |
| data[`i`].aId                | 數字     | 社會關係人 ID          | ASSOC_DATA.c_assoc_id |
| data[`i`].aName              | 字串     | 社會關係人名，英文      | ASSOC_DATA.c_assoc_id join BIOG_MAIN.c_personid to get BIOG_MAIN.c_name |
| data[`i`].aNameChn           | 字串     | 社會關係人名，中文      | ASSOC_DATA.c_assoc_id join BIOG_MAIN.c_personid to get BIOG_MAIN.c_name_chn |
| data[`i`].pIndexYear         | 數字     | 人物指數年            | ASSOC_DATA.c_personid join BIOG_MAIN.c_personid to get BIOG_MAIN.c_index_year |
| data[`i`].pSex               | 數字     | 人物性別              | ASSOC_DATA.c_personid join BIOG_MAIN.c_personid to BIOG_MAIN.get c_female |
| data[`i`].aIndexYear         | 數字     | 社會關係人指數年       | ASSOC_DATA.c_assoc_id join BIOG_MAIN.c_personid to get BIOG_MAIN.c_index_year |
| data[`i`].aSex               | 數字     | 社會關係人性別         | ASSOC_DATA.c_assoc_id join BIOG_MAIN.c_personid to BIOG_MAIN.get c_female |
| data[`i`].pAddrID            | 數字     | 人物指數地址 ID        | ASSOC_DATA.c_personid join BIOG_MAIN.c_personid to get BIOG_MAIN.c_index_addr_id |
| data[`i`].pAddrName          | 字串     | 人物指數地址，英文      | Base on data[`i`].pAddrID join ADDR_CODES to get ADDR_CODES.c_name |
| data[`i`].pAddrNameChn       | 字串     | 人物指數地址，中文      | Base on data[`i`].pAddrID join ADDR_CODES to get ADDR_CODES.c_name_chn |
| data[`i`].pX                 | 數字     | 人物指數地址經度       | Base on data[`i`].pAddrID join ADDR_CODES to get ADDR_CODES.x_coord |
| data[`i`].pY                 | 數字     | 人物指數地址緯度       | Base on data[`i`].pAddrID join ADDR_CODES to get ADDR_CODES.y_coord |
| data[`i`].aAddrID            | 數字     | 社會關係人指數地址 ID  | ASSOC_DATA.c_assoc_id join BIOG_MAIN.c_personid to get BIOG_MAIN.c_index_addr_id |
| data[`i`].aAddrName          | 字串     | 社會關係人指數地址，英文| Base on data[`i`].aAddrID join ADDR_CODES to get ADDR_CODES.c_name | 
| data[`i`].aAddrNameChn       | 字串     | 社會關係人指數地址，中文| Base on data[`i`].aAddrID join ADDR_CODES to get ADDR_CODES.c_name_chn | 
| data[`i`].aX                 | 數字     | 社會關係人指數地址經度  | Base on data[`i`].aAddrID join ADDR_CODES to get ADDR_CODES.x_coord |
| data[`i`].aY                 | 數字     | 社會關係人指數地址緯度  | Base on data[`i`].aAddrID join ADDR_CODES to get ADDR_CODES.y_coord |
| data[`i`].pAssocRelationId   | 數字     | 社會關係類型 ID        | ASSOC_DATA.c_assoc_code |
| data[`i`].pAssocRelation     | 字串     | 社會關係類型，英文     | ASSOC_DATA.c_assoc_code join ASSOC_CODES to get ASSOC_CODES.c_assoc_desc |
| data[`i`].pAssocRelationChn  | 字串     | 社會關係類型，中文     | ASSOC_DATA.c_assoc_code join ASSOC_CODES to get ASSOC_CODES.c_assoc_desc_chn |
| data[`i`].distance           | 數字     | 人物與社會關係人之間距離 | The distance between (data[`i`].pX, data[`i`].pY) and (data[`i`].aX, data[`i`].aY) |
| data[`i`].count              | 數字     | 社會關係發生次數       | ASSOC_DATA.c_assoc_count |



## 十四、通過地區查詢

### 輸入參數:

| 參數名        | 參數類型 | 說明                                                                                                                                                                      |
| ------------- | -------- | ------------------------------------------------------------------------------------------------------------------------------------------------------------------------- |
| peoplePlace   | 陣列     | 要查詢的地點 ID 的陣列                                                                                                                                                    |
| placeType     | 陣列     | 地點類型的陣列。取值包括：`individual`人 `entry`入仕 `association` 社會關係`officePosting`職官 `institutional`社交機構 `kinship`親屬 `associate` 社會關係的人             |
| useDate       | 數字     | 是否啟用“時間”條件。1 代表啟用，0 代表不啟用。這一變數的優先級高於下面的 `dateType` `dateStartTime` ` dateEndTime` `dynStart` `dynEnd` 。如果其取值為 0，則無視上述參數。 |
| dateType      | 字串     | 時間條件的類型（指數年：`index`，朝代：`dynasty`）                                                                                                                        |
| dateStartTime | 數字     | 指數年開始日期期                                                                                                                                                          |
| dateEndTime   | 數字     | 指數年結束日期期                                                                                                                                                          |
| dynStart      | 數字     | 朝代開始                                                                                                                                                                  |
| dynEnd        | 數字     | 朝代結束                                                                                                                                                                  |
| useXy         | 數字     | 是否使用 xy 座標，是=1，否=0                                                                                                                                              |
| start         | 數字     | 結果開始筆數                                                                                                                                                              |
| list          | 數字     | 列表長度                                                                                                                                                                  |

**注：`useDate` 的優先級高於 `dateType` `dateStartTime` `dateEndTime` `dynStart` `dynEnd`，即若變數取值為 0，就不使用後面的條件（不論陣列是否為空）**
**注：當 `dateType` 取值為 `entry` 或 `index` 時，僅考慮 `dateStartTime` 與 `dateEndTime` 兩個字段的值，不考慮 `dynStart` 與 `dynEnd` 的取值。反之， 當 `dateType` 取值為 `dynasty` 時，僅考慮 `dynStart` 與 `dynEnd` 的取值，不考慮 `dateStartTime` 與 `dateEndTime` 兩個字段的值**

### 輸入示例:

**注：採用 POST 方法，Content-Type: application/json**
`/api/query_place`

```json
RequestPayload:{
    "peoplePlace":[2928,10522,12553,13947,13949],
    "placeType": ["individual","entry","officePosting"],
    "useDate": 1,
    "dateType": "index",
    "dateStartTime": 1200,
    "dateEndTime": 1644,
    "dynStart": null,
    "dynEnd": null,
    "useXy": 1,
    "start": 1,
    "list": 10
}
```

#### 查詢示例 (by POST)

```
https://input.cbdb.fas.harvard.edu/api/query_place?RequestPayload={"peoplePlace":[2928,10522,12553,13947,13949],"placeType":["individual","entry","officePosting"],"useDate":1,"dateType":"index","dateStartTime":1200,"dateEndTime":1644,"dynStart":null,"dynEnd":null,"useXy":1,"start":1,"list":10}
```

說明：查找人物地點為`2928` `10522` `12553` `13947` `13949`，地點類型為“人”“入仕”“職官”，指數年年介於 1200-1644 的所有人物。返回第 1-10 筆結果

```json
RequestPayload:{
    "peoplePlace":[2928,10522,12553,13947,13949],
    "placeType": ["individual","entry","officePosting"],
    "useDate": 1,
    "dateType": "dynasty",
    "dateStartTime": null,
    "dateEndTime": null,
    "dynStart": 17,
    "dynEnd": 22,
    "useXy": 1,
    "start": 1,
    "list": 10
}
```

#### 查詢示例 (by POST)

```
https://input.cbdb.fas.harvard.edu/api/query_place?RequestPayload={"peoplePlace":[2928,10522,12553,13947,13949],"placeType":["individual","entry","officePosting"],"useDate":1,"dateType":"dynasty","dateStartTime":null,"dateEndTime":null,"dynStart":17,"dynEnd":22,"useXy":1,"start":1,"list":10}
```

說明：查找人物地點為`2928` `10522` `12553` `13947` `13949`，地點類型為“人”“入仕”“職官”，朝代介於 金朝 到 清朝 的所有人物。返回第 1-10 筆結果

### 輸出格式:

數據類型：`物件`
示例

```json
{
    "total":100,
    "start":1,
    "end":10,
    "data":[
        {},
        ...
        ]
}
```

| 屬性名                       | 屬性類型 | 說明                   |
| ---------------------------- | -------- | ---------------------- |
| total                        | 數字     | 數據總筆數             |
| start                        | 數字     | 當前數據開始筆數       |
| end                          | 數字     | 當前數據結束筆數       |
| data                         | 陣列     | 除授記錄列表           |
| data[`i`].PersonID           | 數字     | 人物 ID                |
| data[`i`].Name               | 字串     | 人物名，英文           |
| data[`i`].NameChn            | 字串     | 人物名，中文           |
| data[`i`].Sex                | 字串     | 人物性別               |
| data[`i`].IndexYear          | 數字     | 人物指數年             |
| data[`i`].IndexYearType      | 字串     | 指數年類型，英文       |
| data[`i`].IndexYearTypeChn   | 字串     | 指數年類型，中文       |
| data[`i`].IndexYearCode      | 字串     | 指數年類型代碼         |
| data[`i`].PlaceName          | 字串     | 地址名稱，英文         |
| data[`i`].PlaceNameChn       | 字串     | 地址名稱，中文         |
| data[`i`].PlaceAssocName     | 字串     | 地區關係人姓名，英文   |
| data[`i`].PlaceAssocChn      | 字串     | 地區關係人姓名，中文   |
| data[`i`].PlaceAssocStart    | 數字     | 地區關係開始年        |
| data[`i`].PlaceAssocEnd      | 數字     | 地區關係結束年        |
| data[`i`].PlaceType          | 字串     | 地址關係類別           |
| data[`i`].PlaceTypeDetail    | 字串     | 地址關係詳細類別，英文 |
| data[`i`].PlaceTypeDetailChn | 字串     | 地址關係詳細類別，中文 |
| data[`i`].X                  | 數字     | 人物地點經度座標       |
| data[`i`].Y                  | 數字     | 人物地點緯度座標       |
