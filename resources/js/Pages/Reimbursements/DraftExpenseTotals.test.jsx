// @vitest-environment jsdom
import '@testing-library/jest-dom/vitest';
import { act, cleanup, fireEvent, render, screen } from '@testing-library/react';
import { afterEach, beforeEach, expect, it, vi } from 'vitest';
import Draft from './Draft';
import Form from './Form';

vi.mock('@inertiajs/react', () => ({ Head: () => null, Link: ({ children, ...props }) => <a {...props}>{children}</a>, router: { visit: vi.fn(), on: vi.fn() } }));
vi.mock('../../Components/Layout', () => ({ default: ({ children }) => <div>{children}</div> }));
vi.mock('../../Components/PdfAttachment', () => ({ default: ({ data }) => <canvas aria-label={'PDF 阅读器 ' + data.byteLength + ' 字节'} /> }));

const url = '/reimbursements/drafts/first/voucher-pdfs';
const attachment = { id: 'a', name: '加油.pdf', url: '/original/a', mime: 'application/pdf' };
const draft = {
    id: 'first', revision: 2, voucher_pdfs_url: url, updated_at: '2026-12-20T00:00:00Z',
    payload: { title: '出差', note: '外勤', type: '差旅交通', cc: [], items: [
        { amount: '128.50', description: '燃油费', attachments: [attachment] },
        { amount: '210.00', description: '住宿费', attachments: [{ ...attachment, id: 'b', name: '住宿.jpg', url: '/original/b' }] },
    ] },
};
const fuel = { category: '加油费', status: 'ready', name: '报销草稿-加油费.pdf', rows: [0], original_count: 1, page_count: 3, size: 3,
    preview_url: url + '/one?revision=2&inline=1', download_url: url + '/one?revision=2' };
const hotel = { category: '住宿费', status: 'failed', rows: [1], original_count: 1 };
const response = data => ({ ok: true, json: async () => data, blob: async () => new Blob(['pdf']) });
const result = (revision = 2, pdf = fuel) => response({ revision, voucher_pdfs: [pdf, hotel] });
const tick = ms => act(async () => { await vi.advanceTimersByTimeAsync(ms); });
const button = name => screen.getByRole('button', { name });

beforeEach(() => {
    vi.useFakeTimers();
    vi.stubGlobal('fetch', vi.fn(async () => result()));
    URL.createObjectURL = vi.fn(() => 'blob:local');
    URL.revokeObjectURL = vi.fn();
});
afterEach(() => {
    cleanup();
    vi.useRealTimers();
    vi.restoreAllMocks();
    vi.unstubAllGlobals();
    vi.clearAllMocks();
});

it.each(['detail', 'editor'])('shows owner-only private drafts in %s without submitting, even with a failed category', async page => {
    const names = [];
    vi.spyOn(HTMLAnchorElement.prototype, 'click').mockImplementation(function () { names.push(this.download); });
    if (page === 'detail') render(<Draft draft={draft} can_submit />);
    else render(<Form draft={draft} types={['差旅交通']} />);
    expect(fetch).not.toHaveBeenCalled();
    expect(screen.getAllByText('费用汇总')).toHaveLength(1);
    expect(screen.queryByText('草稿合并凭证')).toBeNull();
    expect(screen.getByLabelText('费用分类汇总')).toHaveTextContent('加油费');
    await tick(400);
    expect(screen.getByLabelText('费用分类汇总')).toContainElement(button('预览加油费合并 PDF'));
    expect(fetch).toHaveBeenCalledWith(url, expect.objectContaining({ method: 'POST', credentials: 'same-origin' }));
    expect(JSON.parse(fetch.mock.calls[0][1].body)).toEqual({ revision: 2, retry_failed: false });
    expect(screen.getByLabelText('费用分类汇总')).toHaveTextContent('1 份原件 · 3 页');
    expect(screen.getByText('合并失败，请查看原件')).toBeVisible();
    expect(screen.queryByLabelText('下载住宿费合并 PDF')).toBeNull();
    expect(screen.getByRole('link', { name: '加油.pdf' })).toHaveAttribute('href', '/original/a');
    fireEvent.click(button('预览加油费合并 PDF'));
    await tick(1);
    expect(fetch.mock.calls.at(-1)[0]).toBe(fuel.preview_url);
    expect(screen.getByRole('dialog')).toHaveTextContent(fuel.name);
    expect(screen.getByLabelText('PDF 阅读器 3 字节')).toBeVisible();
    fireEvent.click(button('关闭'));
    expect(URL.revokeObjectURL).toHaveBeenCalledWith('blob:local');
    fireEvent.click(button('下载加油费合并 PDF'));
    await tick(1);
    expect(fetch.mock.calls.at(-1)[0]).toBe(fuel.download_url);
    expect(names).toEqual([fuel.name]);
    if (page === 'editor') {
        expect(button('提交申请')).toBeEnabled();
        fireEvent.click(button(/加油费.*128/));
        expect(screen.getByLabelText('费用说明 1')).toHaveValue('燃油费');
        expect(screen.queryByLabelText('费用说明 2')).toBeNull();
    } else expect(screen.getByRole('link', { name: '继续编辑' })).toBeVisible();
    fireEvent.click(button('重试'));
    await tick(400);
    expect(JSON.parse(fetch.mock.calls.at(-1)[1].body).retry_failed).toBe(true);
    expect(fetch.mock.calls.some(([path]) => path === '/reimbursements')).toBe(false);
});

it('invalidates actions instantly on edits and only offers the result for the new autosave revision', async () => {
    fetch.mockResolvedValueOnce(result()).mockResolvedValueOnce(response({ draft: { ...draft, revision: 3 } }))
        .mockResolvedValueOnce(result(3, { ...fuel, status: 'pending' })).mockResolvedValueOnce(result(3, { ...fuel, page_count: 5 }));
    render(<Form draft={draft} types={['差旅交通']} />);
    await tick(400);
    expect(button('下载加油费合并 PDF')).toBeEnabled();
    fireEvent.change(screen.getByLabelText('金额 1（元）'), { target: { value: '135.60' } });
    expect(screen.queryByText('预览合并 PDF')).toBeNull();
    expect(screen.getByText('保存后将自动更新合并 PDF。')).toBeVisible();
    await tick(1500);
    expect(fetch.mock.calls[1][1].method).toBe('PUT');
    await tick(400);
    expect(JSON.parse(fetch.mock.calls[2][1].body).revision).toBe(3);
    expect(screen.getByText('合并 PDF 生成中…')).toBeVisible();
    await tick(2500);
    expect(screen.getByText(/1 份原件 · 5 页/)).toBeVisible();
    expect(screen.getByLabelText('金额 1（元）')).toHaveValue('135.60');
    expect(screen.getByText('合计 ¥345.60')).toBeVisible();
});

it('ignores in-flight downloads, hidden requests, stale responses and denied or conflicting saves', async () => {
    let finish;
    const hidden = vi.spyOn(document, 'hidden', 'get').mockReturnValue(true);
    const click = vi.spyOn(HTMLAnchorElement.prototype, 'click').mockImplementation(() => {});
    render(<Form draft={draft} types={['差旅交通']} />);
    await tick(400);
    expect(fetch).not.toHaveBeenCalled();
    hidden.mockReturnValue(false);
    fireEvent(document, new Event('visibilitychange'));
    await tick(400);
    fetch.mockImplementationOnce(() => new Promise(resolve => { finish = resolve; }));
    fireEvent.click(button('下载加油费合并 PDF'));
    fireEvent.change(screen.getByLabelText('报销标题'), { target: { value: '其他端冲突' } });
    finish(response({}));
    fetch.mockResolvedValueOnce({ ok: false, status: 409, json: async () => ({ message: '草稿已更新' }) });
    await tick(3000);
    expect(click).not.toHaveBeenCalled();
    expect(screen.getByText('草稿已更新')).toBeVisible();
    expect(screen.queryByText('预览合并 PDF')).toBeNull();
    expect(screen.getByLabelText('报销标题')).toHaveValue('其他端冲突');
});

it('ignores late status results from a switched draft and keeps legacy or read-only draft links intact', async () => {
    let resolve;
    fetch.mockImplementationOnce(() => new Promise(done => { resolve = done; }));
    const { rerender } = render(<Draft draft={draft} can_submit />);
    await tick(400);
    rerender(<Draft draft={{ ...draft, revision: 3 }} can_submit />);
    resolve(result());
    await tick(1);
    expect(screen.queryByText('预览合并 PDF')).toBeNull();
    await tick(400);
    expect(screen.getByRole('alert')).toHaveTextContent('草稿已变化');
    rerender(<Draft draft={draft} can_submit={false} />);
    await tick(5000);
    expect(fetch).toHaveBeenCalledTimes(2);
    expect(screen.getByRole('link', { name: '加油.pdf' })).toBeVisible();
    expect(screen.queryByText('预览合并 PDF')).toBeNull();
});
