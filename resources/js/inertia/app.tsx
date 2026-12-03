import { createInertiaApp, type ResolvedComponent } from '@inertiajs/react';
import { createRoot } from 'react-dom/client';
// Tailwind v4 + 設計 token（僅此 inertia bundle 載入，不影響 Blade/AdminLTE）
import '../../css/inertia.css';
// Source Sans Pro / Noto Sans TC 由 inertia.blade.php 的 Google Fonts link 載入（與 dashboard-v3 同法）；
// 不再由 @fontsource 進入 Vite bundle，避免每次 build 產生大量 hashed Noto webfont。
import { installNumberInputWheelGuard } from '../utils/disableNumberInputWheel';

installNumberInputWheelGuard();

createInertiaApp({
    resolve: (name) => {
        // v3 的 resolve 必須回傳元件（v2 接受 unknown），所以替 glob 結果標上型別。
        // 必須排除測試檔：eager glob 會把匹配到的檔案全部打包並在載入時執行，
        // `*.test.tsx` 頂層的 `vi.mock()` 在瀏覽器裡丟例外 ⇒ 全站白屏（2026-12-03 事故）。
        // vite.config.js 的 forbidTestModulesInBundle() 會在 build 時兜底擋下。
        const pages = import.meta.glob<{ default: ResolvedComponent }>(
            ['./Pages/**/*.tsx', '!./Pages/**/*.test.tsx', '!./Pages/**/*.spec.tsx'],
            { eager: true },
        );
        return pages[`./Pages/${name}.tsx`];
    },
    setup({ el, App, props }) {
        createRoot(el).render(<App {...props} />);
    },
});
