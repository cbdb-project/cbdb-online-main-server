# 專家工具新增「CBDB AIO Agent」入口計畫

> 狀態：**已合併（PR #1388）；白屏事故已修正並重新部署（§2）；帳號說明已更正（§3，PR #1391）；文件改用新名稱（§4）；圖示改為星芒（§5）**
> 分支：`feature/cbdb-aio-agent-expert-tool`（§3：`fix/aio-agent-account-notice-and-expert-landing`；§4：`docs/rename-qa-lab-to-aio-agent`；§5：`feature/aio-agent-sparkles-icon`）
> 關聯：`app/Support/Navigation.php`（側邊欄單一真源）、`tests/Feature/NavigationSchemaTest.php`

## 0. 背景

CBDB AIO Agent 是獨立部署的外部服務（目前位於 `https://54-249-85-91.sslip.io/`）。
需求：在側邊欄「專家工具」裡加入 **CBDB AIO Agent**，成為

1. 「專家工具」子選單的**第一項**；
2. 點開「專家工具」（父節點連結）後**直接進入**的頁面。

該頁面提供一個按鈕，點擊之後直接跳轉到 AIO Agent 網站。

## §D. 決策定案

- **D-1 做一個站內入口頁，而不是讓側邊欄直接連到外部網址。**
  - 「專家工具」父節點的 `href` 是「打開後的第一項」，它必須是站內頁面；而且
    `NavigationSchemaTest::test_every_sidebar_href_points_at_the_react_app()` 要求每條側邊欄
    連結都指 `/app/*`。
  - 站內頁可以說明這是外部服務（離開本站；以本站帳號登入，見 §3 D-10——原本寫「獨立帳號體系」是錯的），再由使用者按按鈕前往。
- **D-2 路由 `GET /app/aio-agent`（`app.aio-agent.index`）**，`auth` + `inertia` middleware，
  controller 內再檢查 `isActive()`，未啟用回 403——與「專家工具」整組的側邊欄閘門
  （`$isActive`）及 Query Playground 的後端檢查一致（AGENTS §5：不能只靠前端隱藏）。
  頁面本身不讀任何資料，閘門只是為了與選單可見性對齊。
- **D-3 外部網址由設定提供**：`config/services.php` 的 `cbdb_aio_agent.url`，
  `env('CBDB_AIO_AGENT_URL') ?: <預設>`，預設 `https://54-249-85-91.sslip.io/`；未設定或真正的空字串
  都在 config 層退回預設（sslip.io 網址綁 IP，換主機時只改 `.env`，不需改碼）。
  - controller 只放行 `http`／`https` 且有 host 的絕對網址；其他值（`javascript:`、相對路徑、
    只含空白）一律視為未設定，傳 `null` 給前端，頁面顯示「尚未設定」且不渲染連結——
    避免設定錯誤變成一條可執行腳本的連結。
  - 有設定值卻驗證失敗時寫一筆 `Log::warning`（只記失敗原因 `reason`，不記網址本身），頁面仍回
    200——否則維運端看不到設定錯了（Sourcery review）。每次瀏覽都會寫一筆，直到設定修好為止；
    頁面需登入且流量低，故不另做限流。
  - controller 的空值檢查是縱深防禦：經 `.env` 設空值時在 config 層就已退回預設，不會走到這裡；
    只含空白的值（`CBDB_AIO_AGENT_URL="   "`）不是空字串，不會退回預設，會顯示「尚未設定」。
    `missing_host` 分支同為縱深防禦（`FILTER_VALIDATE_URL` 會先擋下沒有 host 的 http／https）。
  - 走 `config()` 而非直接 `env()`，prod 的 `config:cache` 下才讀得到。
- **D-4 按鈕在同一分頁跳轉**（需求原文「點擊之後直接跳轉」），以 `<a href>` 實作（不用
  `window.location`，保留中鍵／右鍵另開分頁的能力）；加 `rel="noopener noreferrer"`，
  不把站內網址當 Referer 送給外部服務。
- **D-5 側邊欄**：`expert` 子節點最前面插入 `aio-agent`（icon `fas fa-robot`；已由 §5 D-15 改為 `fas fa-wand-magic-sparkles`），父節點 `href`
  由 Query Playground 改為 `app.aio-agent.index`。路由不存在時 `routeUrl()` 回 `null`，
  父節點退回 Query Playground（`??`），不會讓「專家工具」變成不可點（純防禦分支，路由恆存在，
  沒有測試覆蓋）。
- **D-6 i18n**：字串放 `resources/lang/{zh-TW,en}/nav.php`（`nav` 是 shared translations，
  頁面以 `useTranslation('nav')` 取用），兩語系同步。產品名「CBDB AIO Agent」兩語系相同。
- **D-7 不動 API**：沒有新增 API 端點或回應欄位，`API.md` 不需更新。

## 1. Todo list

### 環節 1：後端路由＋側邊欄＋前端頁＋測試
- [x] `config/services.php` 新增 `cbdb_aio_agent.url`；`.env.example` 補 `CBDB_AIO_AGENT_URL`（D-3）
- [x] `AioAgentController@appIndex`：`isActive()` 閘門、網址白名單驗證（D-2、D-3）
- [x] `routes/web.php` 註冊 `app/aio-agent`（D-2）
- [x] `Navigation`：`aio-agent` 成為 `expert` 第一個子節點、父節點 `href` 改指它（D-5）
- [x] `resources/js/inertia/Pages/AioAgent/Index.tsx`：說明文字＋跳轉按鈕／未設定狀態（D-4）
- [x] 翻譯 `nav.php` 兩語系（D-6）
- [x] 測試：`AioAgentPageTest`（訪客導向登入、未啟用 403、啟用 200＋component＋url prop、
      自訂網址去空白後透傳、非法網址傳 `null`）；`NavigationSchemaTest`（第一個子節點的 key／href／label、父節點 href）；
      vitest `Pages/AioAgent/Index.test.tsx`（連結屬性／未設定狀態；jsdom 31 需 Node ≥ 22.22.2 或 ≥ 24.15，
      本機 Node 22.12 過舊，需改用 Node 24 執行）
- [x] `npm run build`、受影響測試、`php-cs-fixer`
- [x] review agent（無嚴重 issue；補強：測試不依賴本機 .env、空值退回預設、移除重複的 route 層 `auth`；保留 controller 建構子的 `auth`，比照 QueryPlaygroundController）
- [x] codex review（無 critical／major；補強：前端元件測試 `Pages/AioAgent/Index.test.tsx` 鎖住 `href`、`rel`、同分頁與未設定狀態）

### 環節 2：文檔
- [x] `CHANGELOG.md`（2026-12）；`README.md` 後端模組段補一條專家工具說明（Sourcery review）
- [x] review agent（無 critical／major；補強：Node 版本說明更正、D-3 兩層空值行為說清楚、只含空白值的例外、測試清單補齊）→ codex review（無任何 issue）

### 收尾
- [x] 全套 `phpunit`（3553 綠、1 skip 為既有）、vitest（Node 24）
- [x] commit → PR #1388 → CI 全綠
- [x] Sourcery review：設定無效時寫 warning log（只記原因）、README 補說明；`AioAgentPageTest` 斷言 log 原因且不含網址
- [x] review agent（無 critical／major；補強：`missing_host` 標為縱深防禦、log 斷言改為只看本功能的 warning、連 host 都不得出現在訊息）→ codex review（無 critical／major；補強：本次請求任何 warning 的訊息與 context 都不得含網址，已做變異驗證）
- [x] rebase merge（PR #1388，2026-12-03）

## 2. 事故：部署後全站白屏（2026-12-03）

> 分支：`fix/exclude-test-files-from-page-bundle`

**經過**：PR #1388 部署到 prod（`17347899`）後全站白屏。prod 已先回滾到 `23bd0434`
（`git checkout` ＋ `./deploy.sh`），headless 瀏覽器確認登入頁恢復渲染。

**根因**：`resources/js/inertia/app.tsx` 以
`import.meta.glob('./Pages/**/*.tsx', { eager: true })` 收集頁面元件。本計畫新增的
`Pages/AioAgent/Index.test.tsx` 符合這個 glob，因而被**打包進正式 bundle 並在載入時執行**；
它頂層的 `vi.mock()` 在瀏覽器裡丟 `Vitest mocker was not initialized`，整個 app 掛不起來。
（`Pages/` 下既有的測試是 `*.test.ts`，不符合 `*.tsx`，所以之前沒有踩到。）
連帶把 vitest 本身也拉進 bundle：Caddy access log 記錄的主 bundle 傳輸量由 417 KB 增為 503 KB
（修正後本機 `gzip -c` 量得 401 KB；兩者量法不同，只供量級參考）。

**為什麼沒被擋下**：PHPUnit 只驗後端 props；vitest 在 Node 裡跑（`vi.mock` 合法）；
CI 的 `npm run prod` 會成功產出壞掉的 bundle——**沒有任何一關在瀏覽器裡執行正式 bundle**。

**決議**：
- **D-8 glob 排除測試檔**：`['./Pages/**/*.tsx', '!./Pages/**/*.test.tsx', '!./Pages/**/*.spec.tsx']`。
  測試檔維持與元件同目錄的既有慣例，不搬家。
- **D-9 build 期護欄**：`vite.config.js` 的 `forbidTestModulesInBundle()`，模組圖裡只要出現
  `*.test.*`／`*.spec.*` 或 `node_modules/vitest`、`@vitest/*` 就讓 `vite build` 失敗；不論測試檔
  從哪條 import 路徑混進來都有效。兩層：
  - `buildEnd`（`this.getModuleIds()`）是主層。**必須在這裡擋**：Vite 在 `renderStart`
    （早於 `generateBundle`）就清空 `public/build`，只在 `generateBundle` 擋的話，失敗時舊資產
    已被刪掉，prod 會從白屏變成 manifest 不存在的 500（review agent 發現）。
  - `generateBundle`（各 chunk 的 `moduleIds`）是第二層，看實際產出。
  - **真正攔住壞 PR 的是 CI 的 `npm run prod`**；`deploy.sh`（`set -e`）在 prod 上 build 失敗時
    會中止部署、舊資產保留，是最後一道。
  - 涵蓋範圍只到測試檔本身與 vitest；`@testing-library/*`、`jsdom` 等測試函式庫只會經由
    import 它們的測試檔間接被擋。

### 環節 3：修正＋護欄
- [x] `app.tsx` glob 排除測試檔（D-8）
- [x] `vite.config.js` 新增 `forbidTestModulesInBundle()`（D-9）；變異驗證：
      - 舊 glob ＋護欄：`npm run build` 失敗並列出被打包的模組，**`public/build/manifest.json` 與
        14 個舊資產都還在**；
      - 停用 `buildEnd` 只留 `generateBundle`：同樣失敗（第二層獨立有效）；
      - 修 glob 後 build 通過，bundle 不含 vitest，`AioAgent/Index` 頁仍在 bundle 內
- [x] vitest 130 綠（Node 24）；`tsc --noEmit` 錯誤數與 develop 相同（21 條既有，無新增）
- [x] review agent（major：檢查原本只在 `generateBundle`，失敗時 `public/build` 已被清空 ⇒
      改以 `buildEnd` 為主層並更正三處「舊資產不會被覆蓋」的說法；minor：註明涵蓋範圍、
      bundle 大小量法）→ 複審無 critical／major（補回 regex 的 `[\\/]`）
- [x] codex review（無 critical／major；minor：護欄 `apply: 'build'` 不管 dev server——刻意如此，
      dev 下由 glob 排除兜住）
- [x] commit → PR → CI → rebase merge（`4f69fe40`）
- [x] prod 切回 `develop` 並 `./deploy.sh`（2026-12-04 由外部核實：prod 正式 bundle 含 AIO Agent 頁、不含 vitest，`/app/aio-agent` 未登入 302 到登入頁）

## 3. 更正：AIO Agent 與本站共用帳號（2026-12-04）

> 分支：`fix/aio-agent-account-notice-and-expert-landing`

**經過**：入口頁寫著「該服務的帳號與本站不互通」（英文 "it does not share accounts with this site"）。
這句話是 D-1 撰寫時的推斷，沒有到 AIO Agent 那邊核實——**它是錯的**。

**核實（2026-12-04，只讀）**：
- AIO Agent（原名 CBDB QA Lab）的 repo 是 `cbdb-qa-lab`，也就是 [OIDC_PROVIDER.md](./OIDC_PROVIDER.md) §5.1 登記的 client（prod 上的 client 名稱仍是「CBDB QA Lab」）。
- 它的 `/api/config` 回 `auth_mode: "oidc"`、`auth_issuer` 為本站對外網址。
- 它的 `/auth/login` 302 到本站 `/oauth/authorize`（帶 `openid` scope 與 PKCE `S256`）。
- 本站 prod 的 discovery 端點回 200，表示 OIDC Provider 已開啟。

**決議**：
- **D-10 說明文字改為「以本站帳號登入該服務」**，兩語系同步。文字寫死、不依 `oidc.enabled` 切換：
  總開關開著不代表 AIO Agent 是它的 client，依開關切換反而會讓文字看起來「有根據」。
  換掉 AIO Agent 或它改回自有帳號時要一併改這句。
- **D-11「點開專家工具直接進入 `/app/aio-agent`」已是現況，不改行為**：父節點 `href` 自 PR #1388 起就是
  `app.aio-agent.index`（D-5，`NavigationSchemaTest` 鎖住後端），`SidebarNode` 把有連結的父節點標籤渲染成
  `<a href>`、只有角形鈕切換展開。白屏事故回滾期間（§2）prod 停在 PR #1388 之前的版本，那段時間點「專家工具」會進入 SQL 查詢練習場；
  重新部署後已恢復（只能由外部核實到 prod 的 bundle 與路由，沒有登入實測側邊欄）。
  前端這一側原本沒有測試，補一支元件測試鎖住它（已做變異驗證：父節點標籤改成按鈕、或標籤連結
  `preventDefault()`，測試都會紅）。
- **本機比照 prod 開啟 OIDC Provider**（只改本機、不入版控）：`.env` 設 `OIDC_PROVIDER_ENABLED=true`、
  `OIDC_ISSUER=http://localhost:8000`，跑一次 `passport:keys`、只跑 5 支 `oauth_*` migration
  （本機還有其他無關的待跑 migration，刻意不碰），`oidc:check` 通過。本機的 AIO Agent（`cbdb-qa-lab`）是
  `QA_AUTH_MODE=none`，所以沒有建 client。

### 環節 4：說明文字＋前端測試＋文檔
- [x] `resources/lang/{zh-TW,en}/nav.php` 的 `aio_agent_external_notice`（D-10）
- [x] `components/shell/SidebarNode.test.tsx`：有連結的父節點標籤是 `<a href>`、角形鈕不導覽（D-11）
- [x] `CHANGELOG.md`、本文件 D-1 更正；`OIDC_PROVIDER.md` §5.1 登記表註明產品名與主站入口
- [x] vitest 134 綠（Node 24）、受影響 phpunit 140 綠（含 OIDC，本機 `.env` 開著 OIDC 也綠）、`npm run build`
- [x] review agent（無 critical／major；補強：`<Link>` 改寫時要改斷言的註解、標籤以文字定位、CHANGELOG 補測試）→ codex review（無任何 issue；核實未改檔）
- [x] commit → PR #1391 → CI 全綠
- [x] Sourcery review：角形鈕測試沒有直接斷言「不導覽」→ 補上三道偵測：Inertia `router`（部分 mock＋Proxy，任何方法都記錄）、
      jsdom virtual console 的 `jsdomError`（跨文件導覽；spy `console.error` 抓不到，實測）、`location.href` 不變（hash 類）。
      變異驗證：角形鈕加 `location.href = …`／`location.assign(…)`／`location.hash = …`／`router.visit(…)`／`router.post(…)` 都會紅。
      review agent（兩輪；major：`href` 斷言抓不到跨文件導覽、只 mock `router` 會讓日後 import `Link` 整檔崩，皆已修）
      → codex review（無 critical／major；minor：router 只列三個方法 → 改 Proxy）
- [x] rebase merge（PR #1391，2026-12-04）

## 4. 文件改用新名稱「CBDB AIO Agent」（2026-12-04）

> 分支：`docs/rename-qa-lab-to-aio-agent`

下游產品已由「CBDB QA Lab」改名為「CBDB AIO Agent」（頁面標題 "CBDB All-in-One (AIO) Agent"）；
但 GitHub repo（`cbdb-project/cbdb-qa-lab`）、`package.json` 名稱、環境變數（`QA_*`）、檔案路徑都沒改。

**決議**：
- **D-12 產品名改新名，識別碼不動**：提到產品的地方改稱 CBDB AIO Agent；repo 名、repo 內路徑
  （`src/shared/coords.ts`、`docs/work-plans/TODO.md`）、`QA_CHGIS_TILE_ORIGIN` 原樣保留並以「repo `cbdb-qa-lab`」
  註明，否則連結與 grep 會失效。repo 日後改名時再一併處理。
- **D-13 歷史紀錄保留原名並註明現名**：CHANGELOG、`OIDC_PROVIDER_PLAN.md` 的執行紀錄寫的是當時的名稱，
  改成「CBDB QA Lab（現名 CBDB AIO Agent）」，不改寫成當時不存在的名字。
- **D-14 prod 的 OAuth client 名稱維持「CBDB QA Lab」**：`OIDC_PROVIDER.md` §5.1 以 client 名稱對照
  `passport:client` 列出的結果，文件與資料庫要一致；本站沒有同意頁，使用者看不到這個名稱，不值得為此動 prod。
- 順帶更新 `OIDC_PROVIDER_PLAN.md`：下游已切到 oidc 模式（2026-12-04 外部核實）；「以測試帳號走完整登入」
  本站沒有紀錄，照實寫。

### 環節 5：文件
- [x] `AGENTS.md`、`routes/web.php` 註解、`CHANGELOG.md`、`docs/CHGIS_MAP_PLACE_LINK.md`、
      `docs/CHGIS_TILES_FOR_EXTERNAL_SITES.md`、`docs/OIDC_PROVIDER.md`、`docs/OIDC_PROVIDER_PLAN.md`、本文件
- [x] review agent（無 critical／major；補強：CHANGELOG 舊名在前、OIDC 計畫第 9 項標明可做、標頭補分支、AGENTS.md 用語對齊）→ codex review（無 critical／major；補強：第 9 項開頭改成現況）
- [x] commit → PR #1392 → CI＋Sourcery → rebase merge
- [x] 部署到 prod（`cbdb-deploy` 流程，`8df2c15b..35390190`，deploy.sh exit 0）＋headless 瀏覽器確認登入頁渲染、無 `Uncaught`

## 5. 圖示改為星芒、配色改用主題色（2026-12-04）

> 分支：`feature/aio-agent-sparkles-icon`

**經過**：使用者認為機器人圖示不好看。原本側邊欄是 Font Awesome `fa-robot`、入口頁是 lucide `Bot` 放在紫色方塊裡：
「機器人臉」偏玩具感，16px 下糊成一個圓頭方塊；側邊欄的「AI 填充記錄」（`ai-fill-logs`）也用 `fa-robot`，兩項撞圖示；
紫色也不是本站主題色。比較過 Font Awesome 免費版的候選（魔杖星芒、六角節點、大腦、羅盤、羽毛筆、急救星等，
以實際尺寸渲染對照）與三種配色做法（淡底／實心／描邊）後，由使用者選定。

**決議**：
- **D-15 側邊欄用 `fas fa-wand-magic-sparkles`**：Font Awesome 免費版沒有單獨的星芒（`fa-sparkles` 是 Pro），
  這是免費版裡星芒意象最清楚的一個；側邊欄其他項目都是 solid，維持一致。不為此讓 `SidebarNode` 支援 lucide。
  「AI 填充記錄」維持 `fa-robot`，兩項因此不再撞圖示。
- **D-16 入口頁用 lucide `Sparkles`**：與側邊欄共用「星芒」母題，大尺寸下用細線條、與卡片文字和按鈕的線條一致。
- **D-17 配色用主題色、淡底做法**：方塊 `bg-primary/12`、圖示 `text-primary`（深色主題 `bg-primary/15`），
  色值隨 `resources/css/inertia.css` 的 `--primary`（CBDB 品牌藍）與深色主題自動切換，不寫死色票；
  與首頁統計卡片「淡底＋同色系圖示」的手法一致（那裡是各自的色票，這裡用主題色），視覺重量輕、不和下方的主色按鈕搶注意力。

### 環節 6：圖示與配色
- [x] `app/Support/Navigation.php`：`aio-agent` 的 icon（D-15）
- [x] `resources/js/inertia/Pages/AioAgent/Index.tsx`：`Sparkles`、主題色淡底（D-16、D-17）
- [x] 測試：`NavigationSchemaTest` 斷言 icon 且與 `ai-fill-logs` 不同；`Index.test.tsx` 斷言圖示方塊用主題色 class
- [x] vitest 135 綠、受影響 phpunit 21 綠、`npm run build`（確認產出 `bg-primary/12`、`dark:bg-primary/15`）、php-cs-fixer；變異驗證：圖示換回 `Bot`、配色換回 violet，各自都會紅
- [x] review agent（無 critical／major；補強：D-5 註明已改圖示、CHANGELOG 補一條並把標題 emoji 改成 ✨、D-17 用語、測試註明依賴 lucide 預設 class）→ codex review（無任何 issue；核實未改檔）
- [ ] commit → PR → CI＋Sourcery → rebase merge
- [ ] 部署到 prod ＋ headless 瀏覽器確認渲染
