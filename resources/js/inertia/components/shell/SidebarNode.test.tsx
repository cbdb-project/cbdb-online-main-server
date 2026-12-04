// @vitest-environment jsdom

import React from 'react';
import { act } from 'react';
import { createRoot, Root } from 'react-dom/client';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';

// SidebarNode 目前不用 Inertia；只換掉 router（其他匯出保留真的），是為了在它日後改用
// router 導覽時，「角形鈕只切換、不導覽」那條仍看得到導覽（Sourcery review）。
// 部分 mock：日後 import `Link`／`usePage` 不會讓整個檔案因「mock 沒有這個匯出」而崩。
// router 用 Proxy：任何方法（visit／get／post／replace…）都回一個記錄呼叫的 spy，
// 不會因為呼叫了沒列出的方法而丟錯、讓「有導覽」變成另一種失敗。
const routerCalls = vi.hoisted(() => {
    const calls: string[] = [];
    const router = new Proxy({}, { get: (_t, method) => (..._args: unknown[]) => { calls.push(String(method)); } });
    return { calls, router };
});
vi.mock('@inertiajs/react', async (importOriginal) => ({
    ...(await importOriginal<typeof import('@inertiajs/react')>()),
    router: routerCalls.router,
}));

import type { NavNode } from '../../types/page';
import SidebarNode, { buildActiveContext } from './SidebarNode';

/**
 * 有子節點、又有實際連結的父節點（例如「專家工具」）：點標籤要導覽到父節點的 href，
 * 角形鈕只切換展開、不導覽（docs/CBDB_AIO_AGENT_ENTRY_PLAN.md D-5／D-11）。
 *
 * 後端「父節點 href＝AIO Agent 入口頁」由 `NavigationSchemaTest` 鎖住；這支鎖住前端
 * 確實把那個 href 渲染成可點的連結，兩邊合起來才是「點開專家工具直接進入 /app/aio-agent」。
 */

(globalThis as any).IS_REACT_ACT_ENVIRONMENT = true;

function node(partial: Partial<NavNode> & { key: string }): NavNode {
    return {
        label: partial.key,
        icon: 'fas fa-circle',
        href: null,
        suffix: null,
        badge: null,
        children: [],
        ...partial,
    };
}

const expert = node({
    key: 'expert',
    label: '專家工具',
    href: '/app/aio-agent',
    children: [
        node({ key: 'aio-agent', label: 'CBDB AIO Agent', href: '/app/aio-agent' }),
        node({ key: 'query-playground', label: 'SQL 查詢練習場', href: '/app/query-playground' }),
    ],
});

let container: HTMLDivElement;
let root: Root;

function render(tree: NavNode, pageUrl: string) {
    const ctx = buildActiveContext([tree], pageUrl);
    act(() => {
        root.render(
            <ul>
                <SidebarNode node={tree} ctx={ctx} />
            </ul>
        );
    });
}

/** 父節點的標籤連結：以文字找，不綁 DOM 層級。 */
function parentLabelLink(): HTMLAnchorElement | null {
    return [...container.querySelectorAll<HTMLAnchorElement>('a')].find((a) => a.textContent?.includes('專家工具')) ?? null;
}

function toggleButton(): HTMLButtonElement {
    const button = container.querySelector<HTMLButtonElement>('button[aria-label="toggle submenu"]');
    expect(button).not.toBeNull();
    return button!;
}

beforeEach(() => {
    container = document.createElement('div');
    document.body.appendChild(container);
    root = createRoot(container);
});

afterEach(() => {
    act(() => root.unmount());
    container.remove();
    routerCalls.calls.length = 0;
});

describe('SidebarNode：有連結的父節點', () => {
    it('renders the parent label as a link to its own href', () => {
        render(expert, '/app/codes');

        const link = parentLabelLink();
        expect(link).not.toBeNull();
        expect(link!.getAttribute('href')).toBe('/app/aio-agent');
        expect(link!.textContent).toContain('專家工具');
    });

    // 目前是原生 <a href> 整頁導覽。若改用 Inertia <Link>（它會 preventDefault 再自己導覽），
    // 這條要改成斷言 router.visit 收到父節點的 href，而不是直接刪掉。
    it('does not cancel navigation when the parent label is clicked', () => {
        render(expert, '/app/codes');

        // React 的事件監聽掛在 root container（createRoot 時註冊）；這個監聽後註冊、同一節點，
        // 所以在 React 處理完之後才跑：先記下 React 有沒有取消導覽，再自己取消，免得 jsdom 真的去導覽。
        let preventedByComponent: boolean | null = null;
        container.addEventListener('click', (e) => {
            preventedByComponent = e.defaultPrevented;
            e.preventDefault();
        });

        act(() => { parentLabelLink()!.dispatchEvent(new MouseEvent('click', { bubbles: true, cancelable: true })); });

        expect(preventedByComponent).toBe(false);
    });

    it('only toggles the submenu from the chevron, without navigating', () => {
        render(expert, '/app/codes');
        expect(container.querySelectorAll('li li')).toHaveLength(0);

        // 角形鈕不在任何連結裡，點它不會觸發連結的預設導覽（若被包進 <a>，點展開就會跳頁）。
        expect(toggleButton().closest('a')).toBeNull();
        const hrefBefore = window.location.href;
        // jsdom 不實作跨文件導覽：`location.href = …`／`location.assign(…)` 不會改 href，
        // 只會在 virtual console 發一個 `jsdomError`（「Not implemented: navigation …」）——要抓的是這個。
        // vitest 的 jsdom 環境把 JSDOM 實例掛在全域 `jsdom`；spy console.error 抓不到（實測）。
        const virtualConsole = (globalThis as any).jsdom.virtualConsole;
        const navigationErrors: string[] = [];
        const onJsdomError = (e: Error) => {
            if (/navigation/i.test(e.message)) {
                navigationErrors.push(e.message);
            }
        };
        virtualConsole.on('jsdomError', onJsdomError);

        try {
            act(() => { toggleButton().dispatchEvent(new MouseEvent('click', { bubbles: true, cancelable: true })); });
        } finally {
            virtualConsole.off('jsdomError', onJsdomError);
        }

        expect(toggleButton().getAttribute('aria-expanded')).toBe('true');
        expect(container.querySelectorAll('li li')).toHaveLength(2);
        // handler 自己導覽的三條路：Inertia router（任何方法）；改寫 location 做跨文件導覽（看 jsdom 的報錯）；
        // 會改到網址的同文件變化，例如 hash（看 href；不改網址的 pushState／replaceState 不在此列）。
        expect(navigationErrors).toEqual([]);
        expect(routerCalls.calls).toEqual([]);
        expect(window.location.href).toBe(hrefBefore);
    });

    it('opens the branch and highlights the AIO Agent item on the landing page', () => {
        render(expert, '/app/aio-agent');

        expect(toggleButton().getAttribute('aria-expanded')).toBe('true');
        const items = [...container.querySelectorAll<HTMLAnchorElement>('li li > a')];
        expect(items.map((a) => a.getAttribute('href'))).toEqual(['/app/aio-agent', '/app/query-playground']);
        expect(items[0].className).toContain('bg-sidebar-primary');
        expect(items[1].className).not.toContain('bg-sidebar-primary');
    });
});
