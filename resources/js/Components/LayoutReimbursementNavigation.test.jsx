// @vitest-environment jsdom
import '@testing-library/jest-dom/vitest';
import { cleanup, render, screen } from '@testing-library/react';
import { afterEach, expect, it, vi } from 'vitest';
import Layout from './Layout';
const state = vi.hoisted(() => ({ url: '/reimbursements', admin: true }));
vi.mock('@inertiajs/react', () => ({
    Link: ({ children, ...props }) => <a {...props}>{children}</a>, router: { post: vi.fn() },
    usePage: () => ({ url: state.url, props: { auth: { user: { name: '测试' }, roles: [] }, flash: {}, nav: [
        { key: 'reimbursements', label: state.admin ? '报销与审批' : '报销申请', href: state.admin ? '/reimbursements?workspace=approval' : '/reimbursements', visible: true },
    ] } }),
}));
afterEach(() => { cleanup(); state.admin = true; state.url = '/reimbursements'; });
it.each(['?workspace=approval', '?scope=review', '/create', '/versions/5', '?scope=mine'])('highlights one shared entry on /reimbursements%s', (path) => {
    state.url = '/reimbursements' + path;
    render(<Layout><div>内容</div></Layout>);
    expect(screen.getAllByRole('link', { name: '报销与审批' })[0]).toHaveClass('active');
    expect(screen.queryByRole('link', { name: 'OA 审批' })).toBeNull();
});
it('ordinary users retain their applicant entry without the OA navigation', () => {
    state.admin = false; render(<Layout><div>内容</div></Layout>);
    expect(screen.getAllByRole('link', { name: '报销申请', exact: true })[0]).toHaveClass('active');
    expect(screen.queryByRole('link', { name: 'OA 审批', exact: true })).toBeNull();
});
