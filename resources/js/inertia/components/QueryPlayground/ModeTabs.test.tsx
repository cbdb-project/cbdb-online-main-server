// @vitest-environment jsdom

import React, { act } from 'react';
import { createRoot, Root } from 'react-dom/client';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';

// 只驗分頁過濾；翻譯直接回傳 key，標籤文字即 mode_*。
vi.mock('../../hooks/useTranslation', () => ({
    useTranslation: () => (key: string) => key,
}));

import ModeTabs, { isPlaygroundMode } from './ModeTabs';

(globalThis as { IS_REACT_ACT_ENVIRONMENT?: boolean }).IS_REACT_ACT_ENVIRONMENT = true;

describe('ModeTabs', () => {
    let container: HTMLDivElement;
    let root: Root;

    beforeEach(() => {
        container = document.createElement('div');
        document.body.appendChild(container);
        root = createRoot(container);
    });

    afterEach(() => {
        act(() => root.unmount());
        container.remove();
    });

    const labels = () => Array.from(container.querySelectorAll('button')).map((b) => b.textContent?.match(/mode_\w+/)?.[0]);

    it('只渲染開放的分頁（後端預設 sql、qbe）', () => {
        act(() => root.render(<ModeTabs activeMode="sql" onModeChange={() => {}} enabledModes={['sql', 'qbe']} />));
        expect(labels()).toEqual(['mode_sql', 'mode_qbe']);
    });

    it('未給 enabledModes 時渲染全部分頁', () => {
        act(() => root.render(<ModeTabs activeMode="sql" onModeChange={() => {}} />));
        expect(labels()).toEqual(['mode_sql', 'mode_nl', 'mode_qbe', 'mode_qa']);
    });

    it('點分頁回報對應的 mode', () => {
        const onModeChange = vi.fn();
        act(() => root.render(<ModeTabs activeMode="sql" onModeChange={onModeChange} enabledModes={['sql', 'qbe']} />));
        act(() => container.querySelectorAll('button')[1].click());
        expect(onModeChange).toHaveBeenCalledWith('qbe');
    });

    it('isPlaygroundMode 只認四個已知值', () => {
        expect(isPlaygroundMode('qbe')).toBe(true);
        expect(isPlaygroundMode('bogus')).toBe(false);
        expect(isPlaygroundMode(null)).toBe(false);
    });
});
