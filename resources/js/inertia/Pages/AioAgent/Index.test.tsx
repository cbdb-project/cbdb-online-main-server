// @vitest-environment jsdom

import React from 'react';
import { act } from 'react';
import { createRoot, Root } from 'react-dom/client';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';

// 測試不起 Inertia：假造 usePage；props 由各測試透過 pageProps 設定。
let pageProps: Record<string, unknown> = {};
vi.mock('@inertiajs/react', () => ({
    usePage: () => ({ props: pageProps }),
}));

// DashboardLayout 會拉進整個殼（側邊欄、navbar…），與本頁行為無關，換成只渲染標題與內容的替身。
vi.mock('../../Layouts/DashboardLayout', () => ({
    default: ({ title, children }: { title?: string; children: React.ReactNode }) => (
        <div>
            <h1>{title}</h1>
            {children}
        </div>
    ),
}));

import AioAgentIndex from './Index';

(globalThis as any).IS_REACT_ACT_ENVIRONMENT = true;

const nav = {
    cbdb_aio_agent: 'CBDB AIO Agent',
    aio_agent_intro: '介紹',
    aio_agent_external_notice: '將離開本站',
    aio_agent_open: '前往 CBDB AIO Agent',
    aio_agent_not_configured: '尚未設定',
};

let container: HTMLDivElement;
let root: Root;

function render(agentUrl: string | null) {
    pageProps = { agentUrl, translations: { nav } };
    act(() => { root.render(<AioAgentIndex />); });
}

beforeEach(() => {
    container = document.createElement('div');
    document.body.appendChild(container);
    root = createRoot(container);
});

afterEach(() => {
    act(() => root.unmount());
    container.remove();
});

describe('AioAgent/Index', () => {
    it('renders a same-tab link to the agent URL without leaking the referrer', () => {
        render('https://54-249-85-91.sslip.io/');

        const link = container.querySelector<HTMLAnchorElement>('a');
        expect(link).not.toBeNull();
        expect(link!.getAttribute('href')).toBe('https://54-249-85-91.sslip.io/');
        expect(link!.getAttribute('rel')).toBe('noopener noreferrer');
        // D-4：同一分頁跳轉。
        expect(link!.hasAttribute('target')).toBe(false);
        expect(link!.textContent).toContain('前往 CBDB AIO Agent');
        expect(container.querySelector('[role="alert"]')).toBeNull();
    });

    it('shows a not-configured message and no link when the URL is null', () => {
        render(null);

        expect(container.querySelector('a')).toBeNull();
        expect(container.querySelector('[role="alert"]')?.textContent).toBe('尚未設定');
    });
});
