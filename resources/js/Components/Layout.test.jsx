// @vitest-environment jsdom

import '@testing-library/jest-dom/vitest';
import { cleanup, fireEvent, render, screen, waitFor, within } from '@testing-library/react';
import { afterEach, describe, expect, it, vi } from 'vitest';
import Layout from './Layout';

const layoutUser = vi.hoisted(() => ({name: '技术员'}));
const routerMock = vi.hoisted(() => ({ post: vi.fn(), visit: vi.fn() }));
const pageState = vi.hoisted(() => ({
    url: '/objects/drawing',
    nav: null,
}));

const defaultNav = [{
    key: 'ontology',
    label: '本体工作台',
    href: '/objects',
    visible: true,
    children: [{
        label: '履约',
        items: [{
            label: '技术图纸与方案',
            href: '/objects/drawing',
            new_task_count: 3,
        }],
    }],
}, {
    key: 'rbac',
    label: '用户与权限',
    href: '/admin/rbac',
    visible: true,
    mobile_priority: 80,
}, {
    key: 'ai',
    label: 'AI 数据助手',
    href: '/ai',
    visible: true,
    mobile_priority: 60,
}, {
    key: 'team-log',
    label: '现场报工',
    href: '/team-log',
    visible: true,
    mobile_priority: 35,
}, {
    key: 'quotations',
    label: '参考报价',
    href: '/quotations',
    visible: false,
    mobile_priority: 62,
}];

vi.mock('@inertiajs/react', () => ({
    Link: ({ href, children, ...props }) => <a href={href} {...props}>{children}</a>,
    router: routerMock,
    usePage: () => ({
        url: pageState.url,
        props: {
            auth: { user: layoutUser, roles: [{ id: 1, label: '技术' }] },
            flash: {},
            nav: pageState.nav || defaultNav,
        },
    }),
}));

describe('Layout workflow task navigation', () => {
    afterEach(() => {
        cleanup();
        vi.clearAllMocks();
        pageState.url = '/objects/drawing';
        pageState.nav = null;
        try { window.localStorage.removeItem('palantir.rail-compact'); } catch { /* noop */ }
    });

    it('shows flat business modules without expanding their table items', () => {
        render(<Layout title="工作台"><div>内容</div></Layout>);

        expect(screen.getByRole('link', { name: '履约' }).getAttribute('href')).toBe('/objects/drawing');
        expect(screen.queryByRole('link', { name: /技术图纸与方案/ })).toBeNull();
        expect(screen.queryByLabelText('技术图纸与方案 3 个新任务')).toBeNull();
        expect(screen.getByText('技术')).not.toBeNull();
    });

    it('always renders the unified two-level page header without a role strip', () => {
        const { container } = render(<Layout title="技术图纸与方案" eyebrow="业务资料"><div>内容</div></Layout>);

        expect(screen.getByRole('heading', { name: '技术图纸与方案' })).not.toBeNull();
        expect(container.querySelector('.workspace-head p')?.textContent).toBe('业务资料');
        expect(container.querySelector('.role-strip')).toBeNull();
        expect(screen.getByText('内容')).not.toBeNull();
    });

    it('can omit the page header for dense table workspaces', () => {
        const { container } = render(<Layout title="客户信息" eyebrow="业务资料" hideHeader><div>内容</div></Layout>);

        expect(container.querySelector('.workspace-head')).toBeNull();
        expect(screen.queryByRole('heading', { name: '客户信息' })).toBeNull();
        expect(screen.getByText('内容')).not.toBeNull();
    });

    it('keeps secondary mobile routes out of the focus tree until More is opened', async () => {
        const { container } = render(<Layout title="技术图纸与方案"><div>内容</div></Layout>);

        expect(container.querySelector('.desktop-rail')).not.toBeNull();
        expect(screen.queryByRole('dialog', { name: '更多业务入口' })).toBeNull();

        fireEvent.click(screen.getByRole('button', { name: '更多业务入口' }));

        const dialog = screen.getByRole('dialog', { name: '更多业务入口' });
        expect(within(dialog).getByRole('link', { name: '用户与权限' })).not.toBeNull();
        expect(within(dialog).getByRole('button', { name: '退出' })).not.toBeNull();
        await waitFor(() => expect(document.activeElement).toBe(within(dialog).getByRole('button', { name: '关闭更多业务入口' })));

        fireEvent.keyDown(document, { key: 'Escape' });
        expect(screen.queryByRole('dialog', { name: '更多业务入口' })).toBeNull();
    });

    it('collapses the cockpit using only the attached arrow and restores retained navigation', () => {
        const { container } = render(<Layout title="可视化大盘" hideHeader cockpit><div>大盘金额</div></Layout>);
        const toggle = screen.getByRole('button', { name: '折叠菜单' });
        expect(toggle.className).toBe('cockpit-rail-tab');
        expect(toggle.textContent).toBe('');
        fireEvent.click(toggle);
        expect(container.querySelector('.app-shell').classList.contains('cockpit-rail-collapsed')).toBe(true);
        expect(container.querySelector('.desktop-rail').hasAttribute('inert')).toBe(true);
        expect(screen.getByText('大盘金额')).not.toBeNull();
        fireEvent.click(screen.getByRole('button', { name: '展开菜单' }));
        expect(container.querySelector('.desktop-rail').hasAttribute('inert')).toBe(false);
        expect(screen.getByRole('link', { name: '履约' })).not.toBeNull();
        expect(screen.getByRole('button', { name: '更多业务入口' })).not.toBeNull();
    });

    it('leaves non-cockpit layouts unchanged and restores a folded rail after fullscreen exits', () => {
        const { rerender, container } = render(<Layout title="普通页面"><div>内容</div></Layout>);
        expect(screen.queryByRole('button', { name: '折叠菜单' })).toBeNull();
        rerender(<Layout title="驾驶舱" cockpit presentation><div>内容</div></Layout>);
        expect(container.querySelector('.app-shell').classList.contains('cockpit-rail-collapsed')).toBe(true);
        rerender(<Layout title="驾驶舱" cockpit><div>内容</div></Layout>);
        expect(container.querySelector('.app-shell').classList.contains('cockpit-rail-collapsed')).toBe(false);
    });

    it('groups desktop navigation sections, places system entries last, toggles compact rail and opens quick jump', () => {
        const { container } = render(<Layout title="技术图纸与方案" eyebrow="业务资料"><div>内容</div></Layout>);

        const sections = [...container.querySelectorAll('.desktop-rail .nav-section')];
        expect(sections.map((section) => section.querySelector('.nav-section-label')?.textContent)).toEqual([
            '核心业务',
            '生产与工程',
            '智能协同',
            '系统管理',
        ]);
        expect(sections.at(-1)).toHaveClass('nav-section-system');
        expect(within(sections.at(-1)).getByRole('link', { name: '用户与权限' })).not.toBeNull();

        fireEvent.click(screen.getByRole('button', { name: '收起侧栏' }));
        expect(container.querySelector('.app-shell').classList.contains('rail-compact')).toBe(true);
        fireEvent.click(screen.getByRole('button', { name: '展开侧栏' }));
        expect(container.querySelector('.app-shell').classList.contains('rail-compact')).toBe(false);

        fireEvent.click(screen.getByRole('button', { name: '快捷跳转菜单' }));
        const dialog = screen.getByRole('dialog', { name: '快捷跳转' });
        fireEvent.change(within(dialog).getByRole('searchbox', { name: '搜索快捷跳转入口' }), { target: { value: 'AI' } });
        fireEvent.click(within(dialog).getByRole('option', { name: /AI 数据助手/ }));
        expect(routerMock.visit).toHaveBeenCalledWith('/ai');
        expect(screen.queryByRole('dialog', { name: '快捷跳转' })).toBeNull();

        fireEvent.keyDown(document, { key: 'k', ctrlKey: true });
        const reopened = screen.getByRole('dialog', { name: '快捷跳转' });
        expect(reopened).not.toBeNull();
        expect(within(reopened).queryByRole('option', { name: /参考报价/ })).toBeNull();
        expect(screen.queryByRole('link', { name: '参考报价' })).toBeNull();
        fireEvent.keyDown(document, { key: 'Escape' });
        expect(screen.queryByRole('dialog', { name: '快捷跳转' })).toBeNull();
    });

    it('groups procurement hub sub-navigation cleanly with a dedicated return section', () => {
        pageState.url = '/procurement-hub';
        pageState.nav = [
            { key: 'hub', label: '招采信息', href: '/procurement-hub', exact: true, visible: true },
            { key: 'hub-batches', label: '上传批次', href: '/procurement-hub/batches', visible: true },
            { key: 'hub-clients', label: '采集端管理', href: '/procurement-hub/clients', visible: true },
            { key: 'workspace', label: '返回工作台', href: '/dashboard', visible: true },
        ];

        const { container } = render(<Layout title="招采信息" eyebrow="招采信息中心"><div>内容</div></Layout>);
        const sections = [...container.querySelectorAll('.desktop-rail .nav-section')];
        expect(sections.map((section) => section.querySelector('.nav-section-label')?.textContent)).toEqual([
            '招采信息中心',
            '返回主平台',
        ]);
        expect(sections.at(-1)).toHaveClass('nav-section-system');
        expect(within(sections.at(-1)).getByRole('link', { name: '返回工作台' }).getAttribute('href')).toBe('/dashboard');
    });
});

it('hides the finance reminder while preserving the default notice elsewhere', () => {
    layoutUser.is_password_changed = false;
    try {
        const {rerender}=render(<Layout hideHeader hidePasswordReminder title="财务工作台"><div>明细</div></Layout>);
        expect(screen.queryByText('为保障账号安全，请修改密码。修改完成前将持续提醒。')).toBeNull();
        expect(screen.queryByRole('link',{name:'修改密码'})).toBeNull();
        expect(screen.queryByRole('heading',{name:'财务工作台'})).toBeNull();
        rerender(<Layout title="其他页面"><div>内容</div></Layout>);
        expect(screen.getByText('为保障账号安全，请修改密码。修改完成前将持续提醒。')).toBeTruthy();
    } finally {delete layoutUser.is_password_changed;cleanup();}
});
