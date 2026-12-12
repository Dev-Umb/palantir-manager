// @vitest-environment jsdom
import '@testing-library/jest-dom/vitest';
import { cleanup, fireEvent, render, screen, waitFor } from '@testing-library/react';
import { afterEach, expect, it, vi } from 'vitest';
import { router } from '@inertiajs/react';
import Form, { amountCents } from './Form';
vi.mock('@inertiajs/react', () => ({ Head: () => null, Link: ({ children, ...props }) => <a {...props}>{children}</a>, router: { visit: vi.fn(), on: vi.fn() } }));
vi.mock('../../Components/Layout', () => ({ default: ({ children }) => <div>{children}</div> }));
const response = data => ({ ok: true, json: async () => data });
const failure = (status, message) => ({ ok: false, status, json: async () => ({ message }) });
const file = { id: 'file-1', name: '住宿.pdf', url: '/private/file', mime: 'application/pdf' };
const payload = { title: '出差报销', type: '住宿费', note: '拜访客户', cc: [], items: [{ description: '住宿费', amount: '100.10', invoice_date: '', attachments: [file] }] };
const draft = { id: 'draft-1', revision: 2, payload };
const props = { types: ['住宿费', '其他'], users: [{ id: 12, name: '知会人' }] };
function fill() {
    fireEvent.change(screen.getByLabelText('报销标题'), { target: { value: '出差报销' } });
    fireEvent.change(screen.getByLabelText('报销说明'), { target: { value: '拜访客户' } });
    fireEvent.change(screen.getByLabelText('费用说明 1'), { target: { value: '住宿费' } });
    fireEvent.change(screen.getByLabelText('金额 1（元）'), { target: { value: '100.10' } });
}
afterEach(() => { cleanup(); vi.useRealTimers(); vi.unstubAllGlobals(); vi.clearAllMocks(); });
it('computes money in integer cents and rejects invalid or zero values', () => {
    expect(amountCents('100.10')).toBe(10010); expect(amountCents('0.01')).toBe(1);
    for (const value of ['0', '-1', '1e3', '0.001', '01', '10000000', '']) expect(amountCents(value)).toBeNull();
});
it('creates an incomplete private manual draft without invoking AI', async () => {
    vi.stubGlobal('fetch', vi.fn(async (url, options) => {
        const body = JSON.parse(options.body);
        return response({ draft: { id: body.id, revision: 1, payload: body.payload } });
    }));
    render(<Form {...props} />); fill();
    fireEvent.click(screen.getByRole('button', { name: '保存草稿' }));
    await screen.findByText('草稿已保存，可在网页或小程序继续编辑');
    expect(fetch).toHaveBeenCalledTimes(1);
    expect(fetch.mock.calls[0][0]).toBe('/reimbursements/drafts');
    expect(JSON.parse(fetch.mock.calls[0][1].body).payload.items[0].attachments).toEqual([]);
    expect(screen.getByText('合计 ¥100.10')).toBeVisible();
});
it('uploads an attachment into the same expense with its draft context and no recognition', async () => {
    vi.stubGlobal('fetch', vi.fn(async (url, options) => {
        const context = JSON.parse(options.body.get('draft_context'));
        return response({ draft: { id: context.id, revision: 2, payload: { ...context.payload, items: [{ ...context.payload.items[0], attachments: [file] }] } } });
    }));
    render(<Form {...props} />); fill();
    fireEvent.change(screen.getByLabelText('上传附件 1'), { target: { files: [new File(['pdf'], '住宿.pdf', { type: 'application/pdf' })] } });
    await screen.findByRole('link', { name: '住宿.pdf' });
    expect(fetch).toHaveBeenCalledTimes(1); expect(fetch.mock.calls[0][0]).toBe('/reimbursements/uploads');
    expect(screen.getAllByRole('heading', { name: /^费用 \d/ })).toHaveLength(1);
    expect(screen.getByLabelText('费用说明 1')).toHaveValue('住宿费');
});
it('retries an uncertain upload with the same operation and preserves entered content', async () => {
    let calls = 0;
    vi.stubGlobal('fetch', vi.fn(async (url, options) => {
        if (++calls === 1) throw Error('网络中断');
        const context = JSON.parse(options.body.get('draft_context'));
        return response({ draft: { id: context.id, revision: 2, payload: { ...context.payload, items: [{ ...context.payload.items[0], attachments: [file] }] } } });
    }));
    render(<Form {...props} />); fill();
    fireEvent.change(screen.getByLabelText('上传附件 1'), { target: { files: [new File(['pdf'], '住宿.pdf')] } });
    await screen.findByText('住宿.pdf 上传未完成');
    expect(screen.getByLabelText('报销标题')).toBeDisabled();
    fireEvent.click(screen.getByRole('button', { name: '重试上传' }));
    await screen.findByRole('link', { name: '住宿.pdf' });
    expect(fetch.mock.calls[0][1].body.get('draft_context')).toBe(fetch.mock.calls[1][1].body.get('draft_context'));
});
it('submits an existing draft and retries the exact payload after lost response', async () => {
    let calls = 0;
    vi.stubGlobal('fetch', vi.fn(async () => { if (++calls === 1) throw Error('网络中断'); return response({ record: { url: '/reimbursements/versions/100' } }); }));
    render(<Form {...props} draft={draft} />);
    fireEvent.click(screen.getByRole('button', { name: '提交申请' }));
    await screen.findByRole('button', { name: '重试提交' });
    await waitFor(() => expect(screen.getByRole('button', { name: '重试提交' })).toBeEnabled());
    expect(screen.getByLabelText('费用说明 1')).toBeDisabled();
    fireEvent.click(screen.getByRole('button', { name: '重试提交' }));
    await waitFor(() => expect(router.visit).toHaveBeenCalledWith('/reimbursements/versions/100'));
    expect(fetch.mock.calls[0][0]).toBe('/reimbursements');
    expect(fetch.mock.calls[0][1].body).toBe(fetch.mock.calls[1][1].body);
    const body = JSON.parse(fetch.mock.calls[0][1].body);
    expect(body.draft_revision).toBe(2); expect(body.items[0].attachments).toEqual(['file-1']);
});
it('preserves input on draft conflict and does not submit a stale version', async () => {
    vi.stubGlobal('fetch', vi.fn(async () => failure(409, '另一端已修改草稿')));
    render(<Form {...props} draft={draft} />);
    fireEvent.change(screen.getByLabelText('报销说明'), { target: { value: 'PC新内容' } });
    fireEvent.click(screen.getByRole('button', { name: '提交申请' }));
    await screen.findByText('另一端已修改草稿');
    expect(screen.getByLabelText('报销说明')).toHaveValue('PC新内容');
    expect(screen.getByRole('button', { name: '提交申请' })).toBeDisabled();
    expect(fetch).toHaveBeenCalledTimes(1); expect(fetch.mock.calls[0][0]).toBe('/reimbursements/drafts/draft-1');
});
it('preserves full historical descriptions and allows corrections without truncating source lines', () => {
    vi.stubGlobal('fetch', vi.fn());
    const description = '这是一条原始费用说明需要用户确认后才能进行缩短处理';
    render(<Form {...props} source={{ ...payload, id: 9, reimbursement_id: 9, number: 1, items: [{ ...payload.items[0], description }] }} />);
    expect(screen.getByLabelText('费用说明 1')).toHaveValue(description);

    fireEvent.change(screen.getByLabelText('费用说明 1'), { target: { value: description + '修改' } });
    expect(screen.getByLabelText('费用说明 1')).toHaveValue(description + '修改');
    expect(fetch).not.toHaveBeenCalled();
});


it('continues incomplete drafts whose nullable fields are normalized by the server', () => {
    render(<Form {...props} draft={{ ...draft, payload: { ...payload, title: null, note: null, items: [{ description: null, amount: null, invoice_date: null, attachments: [] }] } }} />);
    expect(screen.getByLabelText('费用说明 1')).toHaveValue('');
    expect(screen.getByLabelText('金额 1（元）')).toHaveValue('');
    expect(screen.getByText('合计 ¥0.00')).toBeVisible();
    expect(screen.getByRole('button', { name: '保存草稿' })).toBeEnabled();
});


it('preserves evidence links for retained files and clears only a removed source reference', async () => {
    const other = { ...file, id: 'other', name: '补充附件.pdf' };
    vi.stubGlobal('fetch', vi.fn(async (url, options) => {
        const body = JSON.parse(options.body);
        return response({ draft: { ...draft, revision: body.revision + 1, payload: { ...body.payload, items: body.payload.items.map(item => ({ ...item, attachments: item.attachments.map(id => [file, other].find(value => value.id === id)) })) } } });
    }));
    render(<Form {...props} draft={{ ...draft, payload: { ...payload, items: [{ ...payload.items[0], attachments: [file, other], evidence_source: { upload_id: file.id, candidate_id: '1-1' } }] } }} />);
    fireEvent.click(screen.getByRole('button', { name: '移除 补充附件.pdf' }));
    fireEvent.click(screen.getByRole('button', { name: '保存草稿' }));
    await screen.findByText('草稿已保存，可在网页或小程序继续编辑');
    expect(JSON.parse(fetch.mock.calls[0][1].body).payload.items[0].evidence_source).toEqual({ upload_id: file.id, candidate_id: '1-1' });
    fireEvent.click(screen.getByRole('button', { name: '移除 住宿.pdf' }));
    fireEvent.click(screen.getByRole('button', { name: '保存草稿' }));
    await waitFor(() => expect(fetch).toHaveBeenCalledTimes(2));
    expect(JSON.parse(fetch.mock.calls[1][1].body).payload.items[0]).not.toHaveProperty('evidence_source');
});

it('shows automatic finance CC independently from editable additional recipients', async () => {
    vi.stubGlobal('fetch', vi.fn(async () => response({ draft })));
    const finance = { id: 10, name: '财务甲' };
    render(<Form {...props} users={[finance, ...props.users]} finance_cc={[finance]} draft={draft} />);
    expect(screen.getByText('财务（提交时自动知会）')).toBeVisible();
    expect(screen.getByLabelText('财务甲')).toBeChecked();
    expect(screen.getByLabelText('财务甲')).toBeDisabled();
    expect(screen.getByLabelText('知会人')).not.toBeChecked();
    fireEvent.click(screen.getByLabelText('知会人'));
    fireEvent.click(screen.getByRole('button', { name: '保存草稿' }));
    await waitFor(() => expect(fetch).toHaveBeenCalledTimes(1));
    expect(JSON.parse(fetch.mock.calls[0][1].body).payload.cc).toEqual([12]);
});

it('resubmits a withdrawn cross-client draft with shared supporting documents and original metadata', async () => {
    const items = [{ ...payload.items[0], category: '住宿费', attachments: [] }, { description: '', amount: null, attachments: [file] }];
    vi.stubGlobal('fetch', vi.fn(async () => response({ record: { url: '/reimbursements/versions/2' } })));
    render(<Form {...props} draft={{ ...draft, source_status: 'withdrawn', payload: { ...payload, items, reimbursement_id: 1, expected_version: 1 } }} />);
    fireEvent.click(screen.getByRole('button', { name: '重新提交' }));
    await waitFor(() => expect(router.visit).toHaveBeenCalledWith('/reimbursements/versions/2'));
    const body = JSON.parse(fetch.mock.calls[0][1].body);
    expect(body).toMatchObject({ manual_submission: true, reimbursement_id: 1, expected_version: 1, draft_id: draft.id, draft_revision: 2 });
    expect(body.items[0].category).toBe('住宿费');
    expect(body.items[1].attachments).toEqual([file.id]);
});

it('opens an identified draft, preserves multi-line evidence, saves the same revision and confirms before submission', async () => {
    const confirm = vi.fn().mockReturnValueOnce(false).mockReturnValueOnce(true);
    vi.stubGlobal('confirm', confirm);
    const description = '汽油费\n凭证号码：12345678901234567890\n来源：原件.pdf，第 1 页 整页';
    const source = { upload_id: file.id, candidate_id: '1-1' };
    const original = { ...file, evidence_status: 'completed' };
    const item = { ...payload.items[0], category: '加油费', voucher_label: '电子发票', kind: 'invoice', attachments: [original], description, evidence_source: source };
    const recognized = { ...draft, batch_id: 'batch', payload: { ...payload, note: null, items: [item] } };
    vi.stubGlobal('fetch', vi.fn(async (url, options) => {
        if (options.method === 'PUT') return response({ draft: { ...recognized, revision: 3 } });
        return response({ record: { url: '/reimbursements/versions/3' } });
    }));
    render(<Form {...props} draft={recognized} />);
    expect(screen.getByLabelText('费用说明 1')).toHaveValue(description);
    expect(screen.getByRole('link', { name: file.name })).toHaveAttribute('href', file.url);
    expect(screen.queryByText('批量识别')).toBeNull();
    const submit = screen.getByRole('button', { name: '核对并提交' });
    fireEvent.click(submit);
    expect(screen.getByRole('alert')).toHaveTextContent('请填写报销说明');
    fireEvent.change(screen.getByLabelText('报销说明'), { target: { value: '核对原件后申请' } });
    fireEvent.change(screen.getByLabelText('金额 1（元）'), { target: { value: '387.64' } });
    fireEvent.click(submit);
    expect(fetch).not.toHaveBeenCalled();
    fireEvent.click(submit);
    await waitFor(() => expect(router.visit).toHaveBeenCalledWith('/reimbursements/versions/3'));
    expect(fetch.mock.calls[0][0]).toBe('/reimbursements/drafts/draft-1');
    expect(JSON.parse(fetch.mock.calls[0][1].body)).toMatchObject({ id: draft.id, revision: 2 });
    const body = JSON.parse(fetch.mock.calls[1][1].body);
    expect(body).toMatchObject({ draft_id: draft.id, draft_revision: 3, batch_review_confirmed: true, note: '核对原件后申请' });
    expect(body).not.toHaveProperty('manual_submission');
    expect(body.items[0]).toMatchObject({ description, amount: '387.64', category: '加油费', evidence_source: source, attachments: [file.id] });
});

it('requires manual proof across the application and accepts amount and file on separate rows', async () => {
    const items = [{ description: '', amount: '23.99', attachments: [] }, { description: '', amount: null, attachments: [file] }];
    vi.stubGlobal('fetch', vi.fn(async () => response({ record: { url: '/new' } })));
    render(<Form {...props} draft={{ ...draft, payload: { ...payload, items, title: null } }} />);
    const submit = screen.getByRole('button', { name: '提交申请' });
    fireEvent.change(screen.getByLabelText('金额 1（元）'), { target: { value: '0' } });
    fireEvent.click(submit);
    expect(screen.getByRole('alert')).toHaveTextContent('有效的报销金额');
    fireEvent.change(screen.getByLabelText('金额 1（元）'), { target: { value: '23.99' } });
    fireEvent.click(submit);
    await waitFor(() => expect(router.visit).toHaveBeenCalledWith('/new'));
    expect(JSON.parse(fetch.mock.calls[0][1].body)).toMatchObject({ manual_submission: true, items: [{ amount: '23.99', attachments: [] }, { amount: '', attachments: [file.id] }] });
});

it('does not submit unresolved originals, supports review and clears optional payment dates without losing other metadata', async () => {
    vi.stubGlobal('confirm', vi.fn(() => true));
    const receipt = { ...file, evidence_status: 'failed' };
    const row = { ...payload.items[0], attachments: [receipt], kind: 'payment', voucher_label: '微信支付', payment_date: '2026-12-03' };
    const record = { ...draft, batch_id: 'batch', payload: { ...payload, items: [row] } };
    vi.stubGlobal('fetch', vi.fn(async url => {
        if (url.endsWith('/review')) return response({ status: 'reviewed', result: null });
        if (url.includes('/drafts/')) return response({ draft: { ...record, revision: 3 } });
        return response({ record: { url: '/success' } });
    }));
    render(<Form {...props} draft={record} />);
    const submit = screen.getByRole('button', { name: '核对并提交' });
    fireEvent.click(submit);
    expect(screen.getByRole('alert')).toHaveTextContent('核对原件');
    expect(fetch).not.toHaveBeenCalled();
    fireEvent.click(screen.getByRole('button', { name: '非标凭证' }));
    expect(screen.getByLabelText('支付日期 1（选填）')).toHaveValue('2026-12-03');
    fireEvent.click(screen.getByText('清除日期'));
    fireEvent.change(screen.getByLabelText('费用类别 1'), { target: { value: '餐饮招待费' } });
    fireEvent.click(screen.getByRole('button', { name: '手工核对完成' }));
    await waitFor(() => expect(submit).toBeEnabled());
    expect(fetch.mock.calls[1][0]).toBe('/reimbursements/uploads/file-1/evidence/review');
    expect(screen.queryByText('重试识别')).toBeNull();
    fireEvent.click(submit);
    await waitFor(() => expect(router.visit).toHaveBeenCalledWith('/success'));
    expect(JSON.parse(fetch.mock.calls[2][1].body).items[0]).toMatchObject({ payment_date: null, kind: 'payment', voucher_label: '微信支付', category: '餐饮招待费' });
});

it('keeps one total when moving an original to an expense as additional proof', async () => {
    vi.stubGlobal('confirm', vi.fn(() => true));
    const items = [payload.items[0], { ...payload.items[0], attachments: [{ ...file, id: 'b' }] }];
    vi.stubGlobal('fetch', vi.fn(async url => url.endsWith('/review') ? response({ status: 'reviewed' }) : response({ draft: { ...draft, revision: 3 } })));
    render(<Form {...props} draft={{ ...draft, batch_id: 'group', payload: { ...payload, items } }} />);
    expect(screen.getByText('合计 ¥200.20')).toBeVisible();
    fireEvent.click(screen.getAllByText('关联为补充凭证')[1]);
    fireEvent.change(screen.getByLabelText('选择要补充的费用'), { target: { value: '0' } });
    await screen.findByText('合计 ¥100.10');
    fireEvent.click(screen.getByText('保存草稿'));
    await waitFor(() => expect(fetch).toHaveBeenCalledTimes(2));
    expect(JSON.parse(fetch.mock.calls[1][1].body).payload.items).toMatchObject([{ attachments: [file.id, 'b'] }]);
});

it('retains newer input while autosave is in flight and reuses the returned revision', async () => {
    vi.useFakeTimers();
    const { act } = await import('@testing-library/react');
    let finish;
    vi.stubGlobal('fetch', vi.fn().mockImplementationOnce(() => new Promise(resolve => { finish = resolve; }))
        .mockResolvedValueOnce(response({ draft: { ...draft, revision: 4 } })));
    render(<Form {...props} draft={draft} />);
    const note = screen.getByLabelText('报销说明');
    fireEvent.change(note, { target: { value: '修改一' } });
    await act(async () => { await vi.advanceTimersByTimeAsync(1600); });
    fireEvent.change(note, { target: { value: '修改二' } });
    await act(async () => { finish(response({ draft: { ...draft, revision: 3 } })); });
    expect(note).toHaveValue('修改二');
    await act(async () => { await vi.advanceTimersByTimeAsync(1600); });
    expect(JSON.parse(fetch.mock.calls[1][1].body)).toMatchObject({ revision: 3, payload: { note: '修改二' } });
});

it('keeps the amount input in place through all digits while reviewing incomplete expenses', () => {
    const items = [{ ...payload.items[0], amount: null }, { ...payload.items[0], category: '住宿费' }];
    render(<Form {...props} draft={{ ...draft, batch_id: 'batch', payload: { ...payload, items } }} />);
    fireEvent.click(screen.getByRole('button', { name: '待核对 1' }));
    const amount = screen.getByLabelText('金额 1（元）');
    amount.focus();
    for (const value of ['1', '12', '123.45']) {
        fireEvent.change(amount, { target: { value } });
        expect(amount).toHaveFocus();
    }
    expect(screen.queryByLabelText('金额 2（元）')).toBeNull();
    fireEvent.click(screen.getByRole('button', { name: '全部 2' }));
    expect(screen.getByText('合计 ¥223.55')).toBeVisible();
});

it('supports older single-file drafts that still require review without imposing per-line amounts', async () => {
    vi.stubGlobal('confirm', vi.fn(() => true));
    vi.stubGlobal('fetch', vi.fn(async () => response({ status: 'reviewed' })));
    const items = [{ ...payload.items[0], description: '', attachments: [{ ...file, evidence_status: 'attention' }] }];
    render(<Form {...props} draft={{ ...draft, payload: { ...payload, items } }} />);
    fireEvent.click(screen.getByText('手工核对完成'));
    await waitFor(() => expect(screen.queryByText('手工核对完成')).toBeNull());
    expect(fetch.mock.calls[0][0]).toBe('/reimbursements/uploads/file-1/evidence/review');
});

it('uploads one image to an existing recognized draft, retains its original, and blocks an oversized replacement locally', async () => {
    const record = { ...draft, batch_id: 'batch' };
    const photo = { ...file, id: 'img', mime: 'image/jpeg', name: '补充凭证.jpg' };
    vi.stubGlobal('fetch', vi.fn(async () => response({ draft: { ...record, revision: 4, payload: { ...payload, items: [{ ...payload.items[0], attachments: [file, photo] }] } } })));
    render(<Form {...props} draft={record} />);
    const picker = screen.getByLabelText('上传附件 1');
    expect(picker).not.toHaveAttribute('multiple');
    fireEvent.change(picker, { target: { files: [{ name: photo.name, size: 104857601 }] } });
    expect(screen.getByRole('alert')).toHaveTextContent('100 MB');
    expect(fetch).not.toHaveBeenCalled();
    fireEvent.change(picker, { target: { files: [new File(['jpg'], photo.name, { type: photo.mime })] } });
    await screen.findByRole('link', { name: photo.name });
    expect(screen.getByRole('link', { name: file.name })).toBeVisible();
    expect(fetch).toHaveBeenCalledTimes(1);
    expect(fetch.mock.calls[0][0]).toBe('/reimbursements/uploads');
    expect(JSON.parse(fetch.mock.calls[0][1].body.get('draft_context'))).toMatchObject({
        id: draft.id, revision: 2, item: 0, payload: { items: [{ attachments: [file.id] }] },
    });
});

it('prechecks finance on new applications and preserves old explicit recipients on resubmission', async () => {
    const finance = { id: 10, name: '财务甲' };
    const options = { ...props, users: [finance, ...props.users], finance_cc: [finance] };
    const fresh = render(<Form {...options} />);
    expect(screen.getByLabelText('财务甲')).toBeChecked();
    fresh.unmount();
    vi.stubGlobal('fetch', vi.fn(async () => response({ draft: { ...draft, revision: 3 } })));
    render(<Form {...options} draft={{ ...draft, payload: { ...payload, cc: [10], reimbursement_id: 2, expected_version: 1 } }} />);
    expect(screen.getAllByLabelText('财务甲')).toHaveLength(1);
    fireEvent.click(screen.getByLabelText('知会人'));
    fireEvent.click(screen.getByText('保存草稿'));
    await waitFor(() => expect(fetch).toHaveBeenCalledTimes(1));
    expect(JSON.parse(fetch.mock.calls[0][1].body).payload.cc).toEqual([10, 12]);
});

it('keeps manual CC available without finance and lets the applicant remove a deleted recipient', async () => {
    vi.stubGlobal('fetch', vi.fn(async () => response({ draft: { ...draft, revision: 3 } })));
    render(<Form {...props} draft={{ ...draft, payload: { ...payload, cc: [92, 12] } }} />);
    expect(screen.getByText('暂无可用财务账号')).toBeVisible();
    fireEvent.click(screen.getByLabelText(/知会人已失效/));
    expect(screen.getByLabelText('知会人')).toBeChecked();
    fireEvent.click(screen.getByText('保存草稿'));
    await waitFor(() => expect(fetch).toHaveBeenCalledTimes(1));
    expect(JSON.parse(fetch.mock.calls[0][1].body).payload.cc).toEqual([12]);
});
