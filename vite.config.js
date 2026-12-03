import { defineConfig } from 'vite';
import { fileURLToPath, URL } from 'node:url';
import laravel from 'laravel-vite-plugin';
import react from '@vitejs/plugin-react';
import tailwindcss from '@tailwindcss/vite';

/**
 * 護欄：測試檔與測試框架絕不能進正式 bundle。
 *
 * 2026-12-03 事故：`app.tsx` 以 `import.meta.glob('./Pages/**\/*.tsx', { eager: true })` 收頁面，
 * 新加的 `Pages/AioAgent/Index.test.tsx` 因此被打包；它頂層的 `vi.mock()` 在瀏覽器裡丟例外，
 * 整個 app 掛不起來，全站白屏。glob 已排除測試檔，這裡再從模組圖兜底——不論測試檔從哪條
 * import 路徑混進來，`vite build` 都會直接失敗。
 *
 * ⚠️ 檢查放在 `buildEnd`：Vite 在 `renderStart`（早於 `generateBundle`）就清空 `public/build`，
 * 若只在 `generateBundle` 擋，失敗時舊資產已被刪掉，prod 會從白屏變成 manifest 不存在的 500。
 * `buildEnd` 在清空之前，所以本機與 prod 的 `deploy.sh` build 失敗時舊資產仍在。
 * `generateBundle` 那道是第二層（看實際產出的 chunk）。真正攔住壞 PR 的是 CI 的 `npm run prod`。
 */
const TEST_MODULE = /(\.(test|spec)\.[cm]?[jt]sx?$)|([\\/]node_modules[\\/](vitest|@vitest)[\\/])/;

function findTestModules(ids) {
    const leaked = new Set();
    for (const id of ids) {
        const path = id.replace(/^\0/, '').split('?')[0];
        if (TEST_MODULE.test(path)) leaked.add(path);
    }
    return [...leaked];
}

function failOnTestModules(ctx, leaked) {
    if (leaked.length === 0) return;
    ctx.error(
        `測試檔或測試框架被打包進正式 bundle（會讓頁面在瀏覽器白屏）：\n  ${leaked.join('\n  ')}\n`
        + '請檢查 import.meta.glob 是否排除了 *.test.* / *.spec.*，以及正式程式碼是否 import 了測試模組。',
    );
}

function forbidTestModulesInBundle() {
    return {
        name: 'cbdb-forbid-test-modules-in-bundle',
        apply: 'build',
        buildEnd(error) {
            if (error) return;
            failOnTestModules(this, findTestModules(this.getModuleIds()));
        },
        generateBundle(_options, bundle) {
            const ids = Object.values(bundle)
                .filter((output) => output.type === 'chunk')
                .flatMap((chunk) => chunk.moduleIds ?? Object.keys(chunk.modules ?? {}));
            failOnTestModules(this, findTestModules(ids));
        },
    };
}

export default defineConfig({
    plugins: [
        laravel({
            // ── 2026-09-15（Blade 下架環節 5b）─────────────────────────────
            // 這裡原本還有兩個入口：`resources/js/app.js`（AdminLTE v3 + jQuery + Vue 掛載，
            // 1,283 行）與 `resources/js/datatables.js`。兩者的唯一消費端是 AdminLTE layout，
            // 已於環節 5a 實體刪除 ⇒ 入口與檔案一併移除。
            // **不要把 jquery-global.js 找回來**：它不是 entry，是被那兩支 import 的模組。
            input: [
                'resources/js/historical-maps/app.js',
                // CHGIS 地圖 modal（addresses/offices Place Name 連結）
                'resources/js/chgis-map/app.js',
                // Inertia + React entry（Tailwind 樣式由 app.tsx 內 import inertia.css 載入）
                'resources/js/inertia/app.tsx',
            ],
            refresh: true,
        }),
        // Tailwind v4：只有 resources/css/inertia.css 含 @import 'tailwindcss'，
        // 故樣式僅打包進 inertia bundle（另外兩個入口是地圖，不吃 Tailwind）。
        tailwindcss(),
        // ── 2026-09-15（環節 5b）：`vue()` plugin 已移除——全站唯一的 .vue 檔
        // （`resources/js/components/Select.vue`，只被 app.js 使用）隨本環節刪除。
        react(),
        forbidTestModulesInBundle(),
    ],
    resolve: {
        alias: {
            // 'vue' 別名已於環節 5b 移除（無 .vue 檔、無 Vue 執行期）。
            // shadcn/ui 慣例別名，指向 inertia 原始碼根目錄（與 tsconfig paths 對齊）
            '@': fileURLToPath(new URL('./resources/js/inertia', import.meta.url)),
            '@inertia': fileURLToPath(new URL('./resources/js/inertia', import.meta.url)),
        },
    },
});
