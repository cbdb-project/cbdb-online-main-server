# 專家工具新增「CBDB AIO Agent」入口計畫

> 狀態：**已合併（PR #1388）；部署後白屏事故修正中（見 §2）**
> 分支：`feature/cbdb-aio-agent-expert-tool`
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
  - 站內頁可以說明這是外部服務（離開本站、獨立帳號體系），再由使用者按按鈕前往。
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
- **D-5 側邊欄**：`expert` 子節點最前面插入 `aio-agent`（icon `fas fa-robot`），父節點 `href`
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
- [ ] commit → PR → CI → rebase merge
- [ ] prod 切回 `develop` 並 `./deploy.sh`，headless 瀏覽器確認登入頁渲染、無 `Uncaught`
