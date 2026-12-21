// @vitest-environment jsdom
import '@testing-library/jest-dom/vitest';
import { act, cleanup, fireEvent, render, screen, waitFor } from '@testing-library/react';
import { afterEach, expect, it, vi } from 'vitest';
import Show from './Show';
import Drafts from './Drafts';
import Draft from './Draft';
import Index from './Index';
import Workflow from './Workflow';
import { router } from '@inertiajs/react';
vi.mock('@inertiajs/react', () => ({ Head: () => null, Link: ({ children, ...props }) => <a {...props}>{children}</a>, router: { get: vi.fn() } }));
vi.mock('../../Components/Layout', () => ({ default: ({ children }) => <div>{children}</div> }));
vi.mock('../../Components/PdfAttachment', () => ({ default: ({ data }) => <canvas aria-label={`PDF 阅读器 ${data.byteLength} 字节`} /> }));
const record = { id: 1, reimbursement_id: 1, number: 1, title: '客户拜访', type: '差旅交通', note: '出差', total_cents: 30, owner: { name: '业务员' }, status: 'pending', created_at: '2026-10-28T08:00:00Z', can_decide: true, node_index: 0, url: '/reimbursements/versions/1', zip_url: '/zip', versions: [{ number: 1, url: '/v1' }], flow: { nodes: [{ name: '经理审批', mode: 'any', people: [{ id: 2, name: '经理' }] }], cc: [] }, cc: [], decisions: [], items: [{ description: '交通', cents: 30, attachments: [{ id: 'a', name: '发票.pdf', mime: 'application/pdf', size: 100, preview_url: '/preview', download_url: '/download' }] }] };
const response = (data) => ({ ok: true, json: async () => data, blob: async () => new Blob(['pdf']) });
afterEach(() => { cleanup(); vi.useRealTimers(); vi.restoreAllMocks(); vi.unstubAllGlobals(); vi.clearAllMocks(); });
it('keeps information and actions expanded, only three sections collapsible and preview on demand', async () => {
    vi.stubGlobal('fetch', vi.fn(async () => response({})));
    URL.createObjectURL = vi.fn(() => 'blob:preview'); URL.revokeObjectURL = vi.fn();
    const { container } = render(<Show approval_ui={true} record={record} />);
    expect(container.querySelectorAll('details')).toHaveLength(3);
    expect(screen.getByText('申请信息').closest('details')).toBeNull();
    expect(screen.getByText('审批处理').closest('details')).toBeNull();
    expect(screen.queryByText('审批记录')).toBeNull(); expect(screen.queryByText('演示审批人')).toBeNull();
    expect(screen.queryByRole('dialog')).toBeNull(); expect(fetch).not.toHaveBeenCalled();
    fireEvent.click(screen.getByRole('button', { name: '预览 发票.pdf' }));
    expect(await screen.findByRole('dialog')).toBeVisible();
    await waitFor(() => expect(container.querySelector('iframe')).not.toBeNull());
    fireEvent.click(screen.getByRole('button', { name: '关闭' }));
    expect(screen.queryByRole('dialog')).toBeNull(); expect(URL.revokeObjectURL).toHaveBeenCalled();
    expect(screen.getByRole('button', { name: '一键下载全部发票' })).toBeVisible();
});
it('requires rejection note, sends logged-in decision once and updates final status', async () => {
    vi.stubGlobal('confirm', vi.fn(() => true));
    let finish; vi.stubGlobal('fetch', vi.fn(() => new Promise((r) => { finish = r; })));
    render(<Show approval_ui={true} record={record} />);
    fireEvent.click(screen.getByRole('button', { name: '打回给申请人' })); expect(fetch).not.toHaveBeenCalled();
    expect(screen.getByLabelText('审批意见')).toHaveFocus();
    expect(screen.getByRole('status')).toHaveTextContent('请填写');
    fireEvent.click(screen.getByRole('button', { name: '同意' }));
    fireEvent.click(screen.getByRole('button', { name: '同意' })); expect(fetch).toHaveBeenCalledTimes(1);
    expect(JSON.parse(fetch.mock.calls[0][1].body)).toEqual({ node_index: 0, decision: 'approve', note: '' });
    finish(response({ record: { ...record, status: 'approved', node_index: 1, can_decide: false } }));
    expect(await screen.findByText('审批已通过，不代表已付款。')).toBeVisible();
    expect(screen.queryByRole('button', { name: '同意' })).toBeNull();
});
it('retains filters and hides configuration for unprivileged viewers', () => {
    render(<Index records={{ data: [], total: 0, current_page: 1 }} filters={{ scope: 'mine' }} capabilities={{ manage: false, configure: false }} />);
    expect(screen.queryByText('流程配置')).toBeNull(); expect(screen.getByText('报销通知')).toBeVisible();
    fireEvent.change(screen.getByLabelText('发起人'), { target: { value: '张三' } });
    fireEvent.change(screen.getByLabelText('状态'), { target: { value: 'pending' } });
    fireEvent.click(screen.getByRole('button', { name: '查询' }));
    expect(router.get).toHaveBeenCalledWith('/reimbursements', { scope: 'mine', owner: '张三', status: 'pending' });
});
it('workflow uses dropdown multiselect and preserves trigger association when sorting', async () => {
    vi.stubGlobal('fetch', vi.fn(async () => response({ workflow: { revision: 1, definition: { nodes: [], cc: [], triggers: [] } } })));
    render(<Workflow users={[{ id: 1, name: '张经理' }, { id: 2, name: '李经理' }]} workflow={{ revision: 0, definition: { nodes: [{ name: '一审', mode: 'all', people: [1] }, { name: '二审', mode: 'any', people: [2] }], cc: [], triggers: ['node:0'] } }} />);
    expect(screen.getByRole('button', { name: '张经理' })).toBeVisible();
    fireEvent.click(screen.getByRole('button', { name: '张经理' }));
    expect(screen.getByPlaceholderText('搜索审批人')).toBeVisible();
    fireEvent.click(screen.getByRole('button', { name: /完成/ }));
    fireEvent.click(screen.getAllByRole('button', { name: '下移' })[0]);
    fireEvent.click(screen.getByRole('button', { name: '保存流程' }));
    const payload = JSON.parse(fetch.mock.calls[0][1].body);
    expect(payload.nodes[0].name).toBe('二审'); expect(payload.triggers).toEqual(['node:1']);
    await screen.findByText('已保存，仅影响后续新提交版本。');
});
it('restores prototype list hierarchy without dropping scope, dates, pagination or real statuses', () => {
    const { container } = render(<Index records={{ data: [record], total: 21, current_page: 1, next_page_url: '/reimbursements?page=2' }} approval_ui={true} pending_count={21} filters={{ workspace: 'approval', scope: 'review', from: '2026-10-01', to: '2026-10-31' }} capabilities={{ manage: false, configure: true }} />);
    expect(screen.getByText('每一笔费用，清晰有据')).toBeVisible();
    expect(screen.getByText('21 笔待审批')).toBeVisible();
    expect(screen.getByText('客户拜访').tagName).toBe('STRONG');
    expect(screen.getByText('¥0.30').tagName).toBe('STRONG');
    expect(container.querySelector('.oa-avatar')).toHaveTextContent('业');
    const panel = screen.getByRole('region', { name: '报销申请列表' });
    expect(panel).toContainElement(screen.getByRole('table'));
    expect(panel).toContainElement(screen.getByLabelText('发起人'));
    expect(screen.getByRole('link', { name: '下一页' })).toHaveAttribute('href', '/reimbursements?page=2');
    expect(screen.queryByRole('option', { name: '全部报销' })).toBeNull();
    fireEvent.click(screen.getByRole('button', { name: '已通过' }));
    expect(router.get).toHaveBeenLastCalledWith('/reimbursements', { workspace: 'approval', scope: 'review', from: '2026-10-01', to: '2026-10-31', status: 'approved' });
    fireEvent.click(screen.getByRole('button', { name: '重置' }));
    expect(router.get).toHaveBeenLastCalledWith('/reimbursements', { workspace: 'approval', scope: 'review' });
});

it('displays invoice dates and preserves legacy expense details and approval controls', () => {
    const dated = {...record, items: [{...record.items[0], invoice_date: '2026-10-29'}, {...record.items[0], description: '旧费用', attachments: []}]};
    render(<Show approval_ui={true} record={dated} />);
    expect(screen.getByText('开票日期：2026-10-29')).toBeVisible();
    expect(screen.getByText('开票日期：未填写')).toBeVisible();
    expect(screen.getByRole('button', {name: '预览 发票.pdf'})).toBeVisible();
    expect(screen.getByRole('button', {name: '同意'})).toBeVisible();
});

it('draft list and read-only detail preserve incomplete fields without approval controls', () => {
    const draft = { id: 'draft', url: '/reimbursements/drafts/draft', updated_at: '2026-10-29T08:00:00Z', payload: { title: '', type: '其他', note: '未完成说明', cc: [], items: [{ amount: '1.', description: '手工说明\n发票号码：12345678', invoice_date: '', attachments: [{ id: 'pdf', name: '发票.pdf', url: '/private-file' }] }] } };
    const { unmount } = render(<Drafts records={{ data: [draft], links: [] }} />);
    expect(screen.getByText('未命名报销')).toBeVisible();
    expect(screen.getByRole('link', { name: '查看草稿' })).toHaveAttribute('href', draft.url);
    unmount(); render(<Draft draft={draft} />);
    expect(screen.getByText('金额：1.')).toBeVisible();
    expect(screen.getByText('开票日期：未填写')).toBeVisible();
    expect(screen.getByRole('link', { name: '发票.pdf' })).toHaveAttribute('href', '/private-file');
    expect(screen.queryByRole('button', { name: /审批|提交/ })).toBeNull();
});

it('new reimbursement categories coexist with historical filters', () => {
    render(<Index records={{ data: [], total: 0, current_page: 1 }} filters={{ scope: 'mine' }} capabilities={{ manage: false, configure: false }} />);
    for (const name of ['住宿费', '加油费', '话费', '高速费', '差旅交通', '客户招待', '办公采购', '其他']) {
        expect(screen.getByRole('option', { name })).toBeInTheDocument();
    }
});

it('shows multi-ticket source while preserving original preview and manual description', () => {
 render(<Show approval_ui={true} record={{...record,items:[{...record.items[0],description:'手工核对金额',evidence_source:{upload_id:'a',candidate_id:'3-2'}}]}} />);
 expect(screen.getByText('凭证来源：第 3 页 · 凭证 2')).toBeVisible();
 expect(screen.getByText('1. 手工核对金额')).toBeVisible();
 expect(screen.getByRole('button',{name:'预览 发票.pdf'})).toBeVisible();
});


it('ordinary applicants retain personal and CC views without OA controls', () => {
    const { unmount } = render(<Index approval_ui={false} records={{ data: [record] }} filters={{ scope: 'mine', workspace: 'application' }} capabilities={{ submit: true, manage: true, configure: true }} />);
    expect(screen.getByRole('heading', { name: '报销申请' })).toBeVisible();
    expect(screen.getByRole('link', { name: '＋ 发起报销' })).toHaveAttribute('href', '/reimbursements/create');
    expect(screen.getByRole('button', { name: '知会我的' })).toBeVisible();
    expect(screen.queryByText('流程配置')).not.toBeInTheDocument();
    expect(screen.queryByRole('option', { name: '分配给我的审批' })).not.toBeInTheDocument();
    expect(screen.queryByRole('option', { name: '全部报销' })).not.toBeInTheDocument();
    expect(screen.queryByRole('link', { name: /审批 \/ 打回/ })).not.toBeInTheDocument();
    unmount();
    render(<Show record={{ ...record, status: 'rejected', can_resubmit: true }} approval_ui={false} />);
    expect(screen.queryByText('审批处理')).not.toBeInTheDocument();
    expect(screen.getByText('审批进度')).toBeVisible();
    expect(screen.getByRole('link', { name: '修改后重新提交' })).toHaveAttribute('href', '/reimbursements/create?version=1');
    expect(screen.getByRole('button', { name: '预览 发票.pdf' })).toBeVisible();
});
it('shows cashier notices while preserving read-only OA links', () => {
    render(<Index records={{ data: [{ ...record, can_decide: false }], links: [] }} filters={{ workspace: 'approval', scope: 'all' }} capabilities={{ manage: true, submit: false, configure: false }} approval_ui notice_unread_count={2} />);
    expect(screen.getByRole('button', { name: '知会我的（2 未读）' })).toBeVisible();
    expect(screen.queryByRole('button', { name: /待我审批|已完成审批/ })).toBeNull();
    expect(screen.getByRole('link', { name: /查看详情/ })).toBeVisible();
    expect(screen.queryByRole('link', { name: /发起报销/ })).toBeNull();
    expect(screen.queryByRole('link', { name: '流程配置' })).toBeNull();
});

it('keeps personal and OA scopes on one screen with distinct authorized actions', () => {
    const props = { records: { data: [record] }, filters: { scope: 'mine', workspace: 'application', type: '住宿费' }, capabilities: { manage: true, submit: true, configure: true } };
    const { rerender } = render(<Index {...props} approval_ui />);
    expect(screen.getByRole('heading', { name: '报销与审批' })).toBeVisible();
    for (const name of ['我的报销', '全部报销', '知会我的']) expect(screen.getByRole('button', { name })).toBeVisible();
    for (const name of ['我的草稿', '报销通知', '流程配置', '＋ 发起报销']) expect(screen.getByRole('link', { name })).toBeVisible();
    fireEvent.click(screen.getByRole('button', { name: '分配给我的审批' }));
    expect(router.get).toHaveBeenCalledWith('/reimbursements', { scope: 'review', workspace: 'approval', type: '住宿费' });
    expect(screen.getByRole('link', { name: /审批 \/ 打回/ })).toHaveAttribute('href', record.url);
    rerender(<Index {...props} records={{ data: [{ ...record, can_decide: false, can_withdraw: true }] }} />);
    expect(screen.getByRole('link', { name: /查看 \/ 撤回/ })).toHaveAttribute('href', record.url);
    expect(screen.queryByRole('button', { name: '分配给我的审批' })).toBeNull();
});

it('returns with an opinion from above the files and displays all CC sources', async () => {
    vi.stubGlobal('confirm', vi.fn(() => true));
    vi.stubGlobal('fetch', vi.fn(async () => response({ record: { ...record, status: 'rejected', can_decide: false } })));
    render(<Show approval_ui record={{ ...record, flow: { ...record.flow, finance_cc: [{ name: '财务甲' }], cc: [{ name: '固定甲' }] }, cc: [{ name: '追加乙' }] }} />);
    const button = screen.getByRole('button', { name: '打回给申请人' });
    expect(button.compareDocumentPosition(screen.getByText('费用明细')) & Node.DOCUMENT_POSITION_FOLLOWING).toBeTruthy();
    expect(screen.queryByRole('button', { name: '撤回申请' })).toBeNull();
    for (const name of ['提交时自动知会财务：财务甲', '流程固定：固定甲', '申请追加：追加乙']) expect(screen.getByText(name)).toBeVisible();
    fireEvent.change(screen.getByLabelText('审批意见'), { target: { value: ' 补发票 ' } });
    fireEvent.click(button);
    await screen.findByText('已打回给申请人。');
    expect(JSON.parse(fetch.mock.calls[0][1].body)).toEqual({ node_index: 0, decision: 'reject', note: '补发票' });
    expect(screen.queryByRole('button', { name: '同意' })).toBeNull();
});

it('requires owner confirmation, handles a stale withdrawal and resumes the returned draft', async () => {
    const owner = { ...record, can_decide: false, can_withdraw: true };
    vi.stubGlobal('confirm', vi.fn().mockReturnValueOnce(false).mockReturnValue(true));
    vi.stubGlobal('fetch', vi.fn()
        .mockResolvedValueOnce({ ok: false, status: 409, json: async () => ({ message: '状态已变化，请刷新' }) })
        .mockResolvedValueOnce(response({ record: { ...owner, status: 'withdrawn', can_withdraw: false, can_resubmit: true, withdrawal_draft_id: 'd1' } })));
    render(<Show record={owner} />);
    const button = screen.getByRole('button', { name: '撤回申请' });
    expect(screen.queryByRole('button', { name: '同意' })).toBeNull();
    expect(screen.queryByText(/提交时自动知会财务/)).toBeNull();
    fireEvent.click(button);
    expect(fetch).not.toHaveBeenCalled();
    fireEvent.click(button);
    await screen.findByText('状态已变化，请刷新');
    expect(fetch).toHaveBeenCalledWith(owner.url, expect.objectContaining({ method: 'GET' }));
    expect(fetch).toHaveBeenCalledTimes(2);
    expect(await screen.findByRole('link', { name: '继续编辑草稿' })).toHaveAttribute('href', '/reimbursements/create?draft=d1');
    expect(fetch).toHaveBeenCalledWith(record.url + '/withdraw', expect.objectContaining({ method: 'POST' }));
    expect(screen.queryByRole('button', { name: '撤回申请' })).toBeNull();
    expect(screen.getByRole('button', { name: '预览 发票.pdf' })).toBeVisible();
});

it('keeps cashier and non-current approver views read-only', () => {
    const { rerender } = render(<Show approval_view record={{ ...record, can_decide: false }} />);
    expect(screen.queryByText('审批处理')).toBeNull();
    rerender(<Show approval_ui record={{ ...record, can_decide: false }} />);
    expect(screen.getByText(/仅当前审批人可打回/)).toBeVisible();
    expect(screen.queryByRole('button', { name: /同意|打回|撤回/ })).toBeNull();
    expect(screen.getByText('审批进度')).toBeVisible();
});

const recognizedDraft = {
    id: 'd1', url: '/reimbursements/drafts/d1', revision: 7, batch_id: 'b1', unread: true, updated_at: '2026-11-10T08:00:00Z',
    payload: { title: '油费草稿', type: '其他', items: [{
        amount: '12.30', description: '加油', kind: 'payment', payment_date: '2026-11-08', evidence_source: { upload_id: 'a', candidate_id: '2-1' },
        attachments: [{ id: 'a', name: '小票.png', url: '/private', evidence_status: 'attention' }],
    }] },
};

it('opens recognized drafts for editing from both entries and keeps original details readable', () => {
    const records = { data: [recognizedDraft], current_page: 1, total: 1 };
    const { rerender } = render(<Drafts can_submit records={records} />);
    expect(screen.getByText('未读')).toBeVisible();
    expect(screen.getByText('1 笔待核对')).toBeVisible();
    expect(screen.getByRole('link', { name: '查看草稿' })).toHaveAttribute('href', recognizedDraft.url);
    expect(screen.getByRole('link', { name: '继续编辑' })).toHaveAttribute('href', '/reimbursements/create?draft=d1');
    rerender(<Draft can_submit draft={recognizedDraft} />);
    expect(screen.getByRole('link', { name: '继续编辑' })).toHaveAttribute('href', '/reimbursements/create?draft=d1');
    expect(screen.getByText('支付日期：2026-11-08')).toBeVisible();
    expect(screen.getByText('凭证来源：第 2 页 · 凭证 1')).toBeVisible();
    expect(screen.getByRole('link', { name: '小票.png' })).toHaveAttribute('href', '/private');
    rerender(<Draft draft={recognizedDraft} />);
    expect(screen.queryByRole('link', { name: '继续编辑' })).toBeNull();
    expect(screen.getByRole('link', { name: '小票.png' })).toBeVisible();
    rerender(<Drafts records={records} />);
    expect(screen.queryByRole('button', { name: '删除草稿' })).toBeNull();
    expect(screen.getByRole('link', { name: '查看草稿' })).toBeVisible();
});

it('confirms a revision-aware draft deletion and keeps a stale row until reloaded', async () => {
    vi.stubGlobal('confirm', vi.fn().mockReturnValueOnce(false).mockReturnValue(true));
    vi.stubGlobal('fetch', vi.fn()
        .mockResolvedValueOnce({ ok: false, status: 409, json: async () => ({ message: '草稿已在其他设备修改' }) })
        .mockResolvedValueOnce(response({ deleted: true })));
    render(<Drafts can_submit records={{ data: [recognizedDraft], total: 21, current_page: 2 }} />);
    const button = screen.getByRole('button', { name: '删除草稿' });
    fireEvent.click(button);
    expect(fetch).not.toHaveBeenCalled();
    fireEvent.click(button);
    expect(fetch).toHaveBeenCalledWith(recognizedDraft.url, expect.objectContaining({ method: 'DELETE', body: JSON.stringify({ revision: 7 }) }));
    expect(await screen.findByRole('alert')).toHaveTextContent('草稿已在其他设备修改');
    expect(screen.getByText('油费草稿')).toBeVisible();
    expect(router.get).not.toHaveBeenCalled();
    fireEvent.click(button);
    await waitFor(() => expect(router.get).toHaveBeenCalledWith('/reimbursements/drafts', { page: 1 }, expect.objectContaining({ replace: true })));
});

it('paginates actionable approvals and reads historical completed versions separately from the original filters', async () => {
    const historical = { ...record, title: '上次申请', status: 'rejected', can_decide: false };
    vi.stubGlobal('fetch', vi.fn()
        .mockResolvedValueOnce(response({ records: { data: [record], total: 21, last_page: 2 } }))
        .mockResolvedValueOnce(response({ records: { data: [{ ...record, title: '第二页申请' }], total: 21, last_page: 2 } }))
        .mockResolvedValueOnce(response({ records: { data: [historical], total: 1, last_page: 1 } })));
    render(<Index can_review approval_ui records={{ data: [], total: 0, current_page: 1 }} capabilities={{ manage: true }} filters={{ scope: 'mine', owner: '王五' }} />);
    fireEvent.click(screen.getByRole('button', { name: '待我审批' }));
    expect(await screen.findByRole('link', { name: /审批 \/ 打回/ })).toBeVisible();
    expect(fetch.mock.calls[0][0]).toBe('/reimbursements/approvals?scope=pending&page=1');
    fireEvent.click(screen.getByRole('button', { name: '下一页' }));
    expect(await screen.findByText('第二页申请')).toBeVisible();
    expect(fetch.mock.calls[1][0]).toBe('/reimbursements/approvals?scope=pending&page=2');
    fireEvent.click(screen.getByRole('button', { name: '已完成审批' }));
    expect(await screen.findByText('上次申请')).toBeVisible();
    expect(fetch.mock.calls[2][0]).toBe('/reimbursements/approvals?scope=completed&page=1');
    expect(screen.queryByRole('link', { name: /审批 \/ 打回/ })).toBeNull();
    expect(screen.getByRole('link', { name: /查看详情/ })).toHaveAttribute('href', historical.url);
    fireEvent.click(screen.getByRole('button', { name: '我的报销' }));
    expect(screen.getByLabelText('发起人')).toHaveValue('王五');
    expect(router.get).toHaveBeenCalledWith('/reimbursements', { scope: 'mine', workspace: 'application', owner: '王五' });
});

it('confirms approval and refreshes changed permissions without repeating the decision', async () => {
    vi.stubGlobal('confirm', vi.fn().mockReturnValueOnce(false).mockReturnValue(true));
    vi.stubGlobal('fetch', vi.fn()
        .mockResolvedValueOnce({ ok: false, status: 403, json: async () => ({ message: '审批权限已变化' }) })
        .mockResolvedValueOnce(response({ record: { ...record, can_decide: false } })));
    render(<Show approval_ui record={record} />);
    expect(screen.getByLabelText('费用分类汇总')).toHaveTextContent('¥0.30');
    const button = screen.getByRole('button', { name: '同意' });
    fireEvent.click(button);
    expect(fetch).not.toHaveBeenCalled();
    fireEvent.click(button);
    await waitFor(() => expect(screen.queryByRole('button', { name: '同意' })).toBeNull());
    expect(fetch).toHaveBeenCalledTimes(2);
    expect(fetch).toHaveBeenLastCalledWith(record.url, expect.objectContaining({ method: 'GET' }));
    expect(screen.getByText('审批权限已变化')).toBeVisible();
    expect(screen.getByRole('button', { name: '预览 发票.pdf' })).toBeVisible();
});

const merged = {
    category: '加油费', rows: [0, 2], original_count: 1, status: 'ready', page_count: 3,
    name: 'BX-1-V1-加油费.pdf', preview_url: '/merged?inline=1', download_url: '/merged', size: 3,
};
const hotel = { category: '住宿费', rows: [1], original_count: 1, status: 'pending' };
const grouped = {
    ...record, total_cents: 120, voucher_pdfs: [hotel, merged], voucher_pdfs_url: '/pdfs',
    items: [
        { ...record.items[0], description: '燃油费', invoice_date: '2026-12-10', evidence_source: { candidate_id: '2-1' } },
        { description: '住宿', cents: 45, kind: 'receipt', voucher_label: '收据', payment_date: '2026-12-11',
            attachments: [{ id: 'b', name: '凭证.jpg', mime: 'image/jpeg', size: 20, preview_url: '/photo', download_url: '/photo-file' }] },
        { ...record.items[0], description: '加油补充', cents: 15 },
        { description: '打印费', cents: 30, attachments: [] },
    ],
};
const button = name => screen.getByRole('button', { name });
const tick = delay => act(() => vi.advanceTimersByTimeAsync(delay));

it('distinguishes unfilled manual amounts from zero while keeping the category PDF accessible', () => {
    const manual = {
        ...record, total_cents: 0, items: [{ ...record.items[0], cents: null, amount: null }],
        voucher_pdfs: [{ ...merged, rows: [0] }],
    };
    render(<Show approval_ui record={manual} />);
    const group = screen.getByRole('region', { name: '加油费' });
    expect(group).toHaveTextContent('金额未填');
    expect(group).not.toHaveTextContent('¥0.00');
    expect(button('预览加油费合并 PDF')).toBeVisible();
    fireEvent.click(button('加油费 · 明细与原件'));
    expect(screen.getAllByText('金额未填')).toHaveLength(2);
    expect(button('下载 发票.pdf')).toBeVisible();
});

it.each(['owner', 'approver', 'cc recipient', 'unassigned admin'])('places one verified PDF in the correct category and retains fields, amounts and individual file actions for the %s', async (view) => {
    vi.stubGlobal('fetch', vi.fn(async () => response({})));
    URL.createObjectURL = vi.fn(() => 'blob:merged');
    URL.revokeObjectURL = vi.fn();
    const approval = view === 'approver';
    const owner = view === 'owner';
    const { container } = render(<Show approval_ui={approval || view === 'unassigned admin'}
        record={{ ...grouped, can_decide: approval, can_withdraw: owner }} />);
    expect(container.querySelectorAll('details')).toHaveLength(3);
    const totals = screen.getByLabelText('费用分类汇总');
    expect(totals).toHaveTextContent('3 类费用 · 4 笔明细');
    const fuel = screen.getByRole('region', { name: '加油费' });
    expect(fuel).toHaveTextContent('2 笔 · 1 份原件 · 3 页');
    expect(fuel).toHaveTextContent('¥0.45');
    expect(screen.getByText('未附凭证')).toBeVisible();
    expect(screen.getByText('4. 打印费')).toBeVisible();
    expect(screen.queryByText('1. 燃油费')).toBeNull();
    expect(screen.queryByRole('button', { name: '下载住宿费合并 PDF' })).toBeNull();
    expect(fetch).not.toHaveBeenCalled();
    fireEvent.click(button('预览加油费合并 PDF'));
    expect(await screen.findByLabelText('PDF 阅读器 3 字节')).toBeVisible();
    expect(screen.getByText(merged.name)).toBeVisible();
    expect(fetch).toHaveBeenCalledWith(merged.preview_url, expect.objectContaining({ credentials: 'same-origin' }));
    expect(screen.getByRole('link', { name: '下载 PDF' })).toHaveAttribute('download', merged.name);
    fireEvent.keyDown(screen.getByRole('dialog'), { key: 'Escape' });
    expect(URL.revokeObjectURL).toHaveBeenCalledWith('blob:merged');
    fireEvent.click(button('加油费 · 明细与原件'));
    expect(screen.getByText('1. 燃油费')).toBeVisible();
    expect(screen.getByText('3. 加油补充')).toBeVisible();
    expect(screen.getByText('开票日期：2026-12-10')).toBeVisible();
    expect(screen.getByText('凭证来源：第 2 页 · 凭证 1')).toBeVisible();
    expect(screen.getAllByRole('button', { name: '下载 发票.pdf' })).toHaveLength(2);
    fireEvent.click(screen.getAllByRole('button', { name: '预览 发票.pdf' })[0]);
    expect(await screen.findByLabelText('PDF 阅读器 3 字节')).toBeVisible();
    expect(fetch).toHaveBeenLastCalledWith('/preview', expect.anything());
    fireEvent.click(button('关闭'));
    fireEvent.click(button('住宿费 · 明细与原件'));
    expect(screen.getByText('票据类型：收据')).toBeVisible();
    expect(screen.getByText('支付日期：2026-12-11')).toBeVisible();
    fireEvent.click(button('预览 凭证.jpg'));
    expect(await screen.findByAltText('凭证.jpg')).toBeVisible();
    expect(fetch).toHaveBeenLastCalledWith('/photo', expect.anything());
    fireEvent.click(button('关闭'));
    fireEvent.click(button('加油费 · 收起明细'));
    expect(screen.queryByText('1. 燃油费')).toBeNull();
    expect(button('下载加油费合并 PDF')).toBeVisible();
    expect(button('一键下载全部发票（ZIP）')).toBeVisible();
    if (owner) {
        expect(button('撤回申请')).toBeVisible();
    } else {
        expect(screen.queryByRole('button', { name: '撤回申请' })).toBeNull();
    }
    if (approval) {
        expect(button('打回给申请人')).toBeVisible();
    } else {
        expect(screen.queryByRole('button', { name: '同意' })).toBeNull();
        expect(screen.queryByLabelText('审批意见')).toBeNull();
        expect(screen.queryByRole('button', { name: '打回给申请人' })).toBeNull();
    }
});

it.each(['owner', 'approver'])('downloads the correct merged PDF, originals and ZIP and rejects incomplete downloads for the %s', async (view) => {
    const names = [];
    vi.spyOn(HTMLAnchorElement.prototype, 'click').mockImplementation(function () { names.push(this.download); });
    vi.stubGlobal('fetch', vi.fn(async () => response({})));
    URL.createObjectURL = vi.fn(() => 'blob:file');
    URL.revokeObjectURL = vi.fn();
    render(<Show approval_ui={view === 'approver'} record={grouped} />);
    fireEvent.click(button('住宿费 · 明细与原件'));
    for (const [label, url, name] of [
        ['下载加油费合并 PDF', '/merged', merged.name],
        ['下载 凭证.jpg', '/photo-file', '凭证.jpg'],
        ['一键下载全部发票（ZIP）', '/zip', 'BX-1-V1-发票.zip'],
    ]) {
        fireEvent.click(button(label));
        await waitFor(() => expect(button(label)).toBeEnabled());
        expect(fetch).toHaveBeenLastCalledWith(url, expect.anything());
        expect(names.at(-1)).toBe(name);
    }
    fetch.mockResolvedValueOnce({ ok: true, blob: async () => new Blob(['x']) });
    fireEvent.click(button('下载加油费合并 PDF'));
    expect(await screen.findByText(/合并件下载不完整/)).toBeVisible();
    expect(names).toHaveLength(3);
});

it('refreshes only visible pending groups without erasing opinions or closing expanded originals, then stops on failure', async () => {
    vi.useFakeTimers();
    vi.stubGlobal('fetch', vi.fn().mockRejectedValueOnce(new Error('offline'))
        .mockResolvedValueOnce(response({ version_id: 1, voucher_pdfs: [merged, { ...hotel, status: 'failed' }] })));
    const hidden = vi.spyOn(document, 'hidden', 'get').mockReturnValue(true);
    render(<Show approval_ui record={grouped} />);
    fireEvent.change(screen.getByLabelText('审批意见'), { target: { value: '已核对原件' } });
    fireEvent.click(button('住宿费 · 明细与原件'));
    await tick(4500);
    expect(fetch).not.toHaveBeenCalled();
    hidden.mockReturnValue(false);
    fireEvent(document, new Event('visibilitychange'));
    await tick(3000);
    expect(fetch).toHaveBeenCalledWith('/pdfs', expect.anything());
    expect(screen.getByText(/正在合并/)).toBeVisible();
    await tick(5000);
    expect(screen.getByText('合并失败，请查看原件')).toBeVisible();
    expect(button('下载 凭证.jpg')).toBeVisible();
    expect(screen.getByLabelText('审批意见')).toHaveValue('已核对原件');
    expect(button('同意')).toBeEnabled();
    expect(button('预览加油费合并 PDF')).toBeVisible();
    await tick(30000);
    expect(fetch).toHaveBeenCalledTimes(2);
});

it('discards delayed status results on version changes and hides voucher actions after access loss', async () => {
    vi.useFakeTimers();
    let finish;
    vi.stubGlobal('fetch', vi.fn().mockImplementationOnce(() => new Promise(resolve => { finish = resolve; }))
        .mockResolvedValueOnce({ ok: false, status: 403 }));
    const { rerender } = render(<Show approval_ui record={grouped} />);
    await tick(3000);
    rerender(<Show approval_ui record={{ ...record, id: 2 }} />);
    expect(fetch.mock.calls[0][1].signal.aborted).toBe(true);
    await act(async () => finish(response({ version_id: 1, voucher_pdfs: [merged] })));
    expect(screen.queryByText('预览合并 PDF')).toBeNull();
    expect(button('预览 发票.pdf')).toBeVisible();
    rerender(<Show approval_ui record={grouped} />);
    await tick(3000);
    expect(screen.queryByText('预览合并 PDF')).toBeNull();
    expect(screen.queryByRole('button', { name: '同意' })).toBeNull();
    expect(screen.getByRole('status')).toHaveTextContent('凭证访问权限或记录已变化');
    await tick(30000);
    expect(fetch).toHaveBeenCalledTimes(2);
});

it('keeps finished approvals readable and pending voucher updates alive when the decision response has no voucher fields', async () => {
    vi.useFakeTimers();
    vi.stubGlobal('confirm', vi.fn(() => true));
    const done = { ...grouped, can_decide: false, status: 'approved', node_index: 1 };
    delete done.voucher_pdfs;
    delete done.voucher_pdfs_url;
    vi.stubGlobal('fetch', vi.fn().mockResolvedValueOnce(response({ record: done }))
        .mockResolvedValueOnce(response({ version_id: 1, voucher_pdfs: [merged, { ...merged, ...hotel, status: 'ready', name: '住宿.pdf' }] })));
    render(<Show approval_ui record={grouped} />);
    await act(async () => fireEvent.click(button('同意')));
    expect(screen.getByText('审批已通过，不代表已付款。')).toBeVisible();
    expect(button('下载加油费合并 PDF')).toBeVisible();
    await tick(3000);
    expect(button('下载住宿费合并 PDF')).toBeVisible();
    expect(screen.queryByRole('button', { name: '同意' })).toBeNull();
    await tick(15000);
    expect(fetch).toHaveBeenCalledTimes(2);
});

it('keeps the same owner vouchers and expanded originals on withdrawal and refreshes a pending group', async () => {
    vi.useFakeTimers();
    vi.stubGlobal('confirm', vi.fn().mockReturnValue(true));
    const owner = { ...grouped, can_decide: false, can_withdraw: true };
    const withdrawn = { ...owner, can_withdraw: false, can_resubmit: true, status: 'withdrawn', withdrawal_draft_id: 'd1' };
    delete withdrawn.voucher_pdfs;
    delete withdrawn.voucher_pdfs_url;
    vi.stubGlobal('fetch', vi.fn()
        .mockResolvedValueOnce(response({ record: withdrawn }))
        .mockResolvedValueOnce(response({ version_id: 1, voucher_pdfs: [merged, { ...merged, ...hotel, status: 'ready', name: '住宿.pdf' }] })));
    render(<Show record={owner} />);
    fireEvent.click(button('加油费 · 明细与原件'));
    await act(async () => fireEvent.click(button('撤回申请')));
    expect(fetch).toHaveBeenCalledWith(record.url + '/withdraw', expect.objectContaining({ method: 'POST' }));
    expect(screen.getByText('继续编辑草稿')).toHaveAttribute('href', '/reimbursements/create?draft=d1');
    expect(button('预览加油费合并 PDF')).toBeVisible();
    await tick(3000);
    expect(fetch).toHaveBeenLastCalledWith('/pdfs', expect.anything());
    expect(button('下载住宿费合并 PDF')).toBeVisible();
    expect(screen.getByText('1. 燃油费')).toBeVisible();
    expect(screen.queryByRole('button', { name: '同意' })).toBeNull();
    expect(screen.queryByRole('button', { name: '撤回申请' })).toBeNull();
});

it('preserves the ordinary detail and does not poll in a read-only cashier view', async () => {
    vi.useFakeTimers();
    vi.stubGlobal('fetch', vi.fn());
    render(<Show approval_view record={grouped} />);
    expect(screen.queryByText('预览合并 PDF')).toBeNull();
    expect(button('下载 凭证.jpg')).toBeVisible();
    expect(button('一键下载全部发票')).toBeVisible();
    await tick(20000);
    expect(fetch).not.toHaveBeenCalled();
});
