// @vitest-environment jsdom

import '@testing-library/jest-dom/vitest';
import { cleanup, render, screen } from '@testing-library/react';
import { afterEach, describe, expect, it, vi } from 'vitest';
import NotificationsIndex from './Index';

vi.mock('@inertiajs/react', () => ({
    Head: () => null,
    Link: ({ children, ...props }) => <a {...props}>{children}</a>,
    router: { patch: vi.fn() },
}));

vi.mock('../../Components/Layout', () => ({
    default: ({ children, title, eyebrow }) => <main data-title={title} data-eyebrow={eyebrow}>{children}</main>,
}));

afterEach(cleanup);

describe('notification list layout', () => {
    it('uses the unified page header contract', () => {
        const { container } = render(
            <NotificationsIndex notifications={{ data: [], links: [] }} unreadCount={0} />,
        );

        expect(container.querySelector('main')).toHaveAttribute('data-title', '通知中心');
        expect(container.querySelector('main')).toHaveAttribute('data-eyebrow', '通知中心');
    });

    it('renders tender deadlines with the precise time and tender entry point', () => {
        render(
            <NotificationsIndex
                notifications={{ data: [], links: [] }}
                tenderNotifications={{
                    data: [{
                        id: 7,
                        status: 'active',
                        read_at: null,
                        type_label: '投标截止（今日）',
                        message: '招投标「厂房标的」即将到达投标截止时间。',
                        deadline_at: '2026-08-03T10:30:00+08:00',
                        tender: { code: 'ZB-001', name: '厂房标的' },
                        tender_url: '/objects/tender?record=tender-1&mode=detail',
                        read_url: '/tender-notifications/7/read',
                    }],
                    links: [],
                }}
                unreadCount={1}
            />,
        );

        expect(screen.getByText('投标截止（今日）')).toBeInTheDocument();
        expect(screen.getByText('ZB-001')).toBeInTheDocument();
        expect(screen.getByText('2026/08/03 10:30')).toBeInTheDocument();
        expect(screen.getByRole('link', { name: /查看招投标/ })).toHaveAttribute(
            'href',
            '/objects/tender?record=tender-1&mode=detail',
        );
    });

    it('preserves the 6-column notification table order and applies semantic status badge tones', () => {
        const { container } = render(
            <NotificationsIndex
                notifications={{
                    data: [
                        { id: 1, status: 'active', read_at: null, type_label: '回款提醒', message: '未读消息', triggered_at: '2026-08-03T10:00:00+08:00', project: { project_no: 'XYC-1', name: '项目甲' } },
                        { id: 2, status: 'active', read_at: '2026-08-03T11:00:00+08:00', type_label: '合同提醒', message: '已读消息', triggered_at: '2026-08-03T10:05:00+08:00', project: { project_no: 'XYC-2', name: '项目乙' } },
                        { id: 3, status: 'resolved', read_at: '2026-08-03T12:00:00+08:00', type_label: '回款提醒', message: '已处理消息', triggered_at: '2026-08-03T10:10:00+08:00', project: { project_no: 'XYC-3', name: '项目丙' } },
                    ],
                    links: [],
                }}
                unreadCount={1}
            />,
        );

        const headers = [...container.querySelectorAll('thead th')].map((th) => th.textContent);
        expect(headers).toEqual(['状态', '类型', '项目', '提醒内容', '触发时间', '操作']);
        expect(screen.getByText('未读')).toHaveClass('pill', 'is-unread');
        expect(screen.getByText('已读')).toHaveClass('pill', 'is-read');
        expect(screen.getByText('已处理')).toHaveClass('pill', 'is-resolved');
    });
});
