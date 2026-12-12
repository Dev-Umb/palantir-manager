import { Head, Link, router } from '@inertiajs/react';
import { useEffect, useState } from 'react';
import Layout from '../../Components/Layout';
import { types, statuses, money, Status, Pages, request } from './shared';

const approvalScopes = { pending: '待我审批', completed: '已完成审批' };

function ReimbursementTable({ records, approval_ui }) {
    return (
        <div className="oa-table"><table><thead><tr>{['申请 / 单号', '发起人', '类型', '报销金额', '提交时间', '状态', '操作'].map((x) => <th key={x}>{x}</th>)}</tr></thead>
            <tbody>{records.data.map((r) => <tr key={r.id}>
                <td><strong>{r.title}</strong><small>BX-{r.reimbursement_id} · V{r.number}</small></td>
                <td><span className="oa-owner"><span className="oa-avatar" aria-hidden="true">{Array.from(r.owner?.name || '?')[0]}</span>{r.owner?.name}</span></td>
                <td>{r.type}</td><td><strong>¥{money(r.total_cents)}</strong></td>
                <td><time dateTime={r.created_at} title={new Date(r.created_at).toLocaleString('zh-CN')}>{new Date(r.created_at).toLocaleDateString('sv-SE')}</time></td>
                <td><Status value={r.status} />{r.blocked && <small role="alert">审批人失效，流程阻塞</small>}</td>
                <td><Link href={r.url} className={(approval_ui && r.can_decide) || r.can_withdraw ? 'oa-action-link' : undefined}>
                    {approval_ui && r.can_decide ? '审批 / 打回' : r.can_withdraw ? '查看 / 撤回' : '查看详情'} ›
                </Link></td>
            </tr>)}</tbody>
        </table>{records.data.length === 0 && <p className="oa-empty">暂无符合条件的报销申请</p>}</div>
    );
}

function ApprovalQueue({ scope }) {
    const [page, setPage] = useState(1);
    const [records, setRecords] = useState(null);
    const [error, setError] = useState('');
    const [retry, setRetry] = useState(0);
    useEffect(() => {
        let active = true;
        setRecords(null);
        setError('');
        request(`/reimbursements/approvals?scope=${scope}&page=${page}`)
            .then(response => response.json())
            .then(result => { if (active) setRecords(result.records); })
            .catch(e => { if (active) setError(e.message); });
        return () => { active = false; };
    }, [scope, page, retry]);

    return <section className="oa-panel oa-list-panel" aria-label={approvalScopes[scope]}>
        <h2>{approvalScopes[scope]}</h2>
        {error ? <p role="alert">{error} <button onClick={() => setRetry(retry + 1)}>重试</button></p>
            : !records ? <p role="status">正在加载审批记录…</p>
                : <>
                    <ReimbursementTable records={records} approval_ui />
                    <nav className="oa-actions" aria-label="分页">
                        <span>共 {records.total} 条 · 第 {page} 页</span>
                        {page > 1 && <button onClick={() => setPage(page - 1)}>上一页</button>}
                        {page < records.last_page && <button onClick={() => setPage(page + 1)}>下一页</button>}
                    </nav>
                </>}
    </section>;
}

export default function Index({ records, filters, capabilities, pending_count = 0, approval_ui = false, can_review = false, notice_unread_count = 0 }) {
    const [queue, setQueue] = useState('');
    const activeQueue = can_review && queue;
    const [form, setForm] = useState(filters);
    useEffect(() => setForm(filters), [filters]);
    const title = approval_ui ? '报销与审批' : '报销申请';
    const scopes = [
        ['mine', '我的报销'],
        ...(approval_ui ? [['review', '分配给我的审批']] : []),
        ...(approval_ui && capabilities.manage ? [['all', '全部报销']] : []),
        ['cc', '知会我的'],
    ];
    const field = (key) => ({ value: form[key] || '', onChange: (e) => setForm({ ...form, [key]: e.target.value }) });
    const selectStatus = (status) => {
        const next = { ...form, status };
        setForm(next);
        router.get('/reimbursements', next);
    };
    return <Layout hideHeader><Head title={title} /><main className="oa oa-list">
        <header className="oa-head">
            <div><h1>{title}</h1><p>每一笔费用，清晰有据</p></div>
            <div className="oa-list-tools">
                {approval_ui && !activeQueue && <span className="oa-pending" title="当前范围与筛选条件下的待审批单据，不代表全部需要由你处理">{pending_count} 笔待审批</span>}
                <div className="oa-actions">
                    {capabilities.submit && <Link className="oa-create-link" href="/reimbursements/create">＋ 发起报销</Link>}
                    <Link href="/reimbursements/drafts">我的草稿</Link>
                    <Link href="/reimbursements/notices">报销通知</Link>
                    {approval_ui && capabilities.configure && <Link href="/reimbursements/workflow">流程配置</Link>}
                </div>
            </div>
        </header>
        <nav className="oa-tabs" aria-label="报销范围">
            {scopes.map(([scope, label]) => <button key={scope} aria-current={!activeQueue && filters.scope === scope ? 'page' : undefined}
                onClick={() => {
                    setQueue('');
                    router.get('/reimbursements', { ...form, scope, workspace: approval_ui && scope !== 'mine' ? 'approval' : 'application' });
                }}>
                {label}{scope === 'cc' && approval_ui && notice_unread_count > 0 ? `（${notice_unread_count} 未读）` : ''}
            </button>)}
            {can_review && Object.entries(approvalScopes).map(([scope, label]) => <button key={scope}
                aria-current={activeQueue === scope ? 'page' : undefined} onClick={() => setQueue(scope)}>{label}</button>)}
        </nav>
        {activeQueue ? <ApprovalQueue key={activeQueue} scope={activeQueue} /> : <>
        <nav className="oa-tabs" aria-label="报销状态">
            {[['', '全部申请'], ['pending', approval_ui && filters.scope !== 'mine' ? '待审批' : '审批中'], ['approved', '已通过'], ['rejected', '已驳回'], ['withdrawn', '已撤回']].map(([value, label]) => <button key={value} type="button" aria-current={(filters.status || '') === value ? 'page' : undefined} onClick={() => selectStatus(value)}>{label}</button>)}
        </nav>
        <section className="oa-panel oa-list-panel" aria-label="报销申请列表">
            <form className="oa-list-filters" onSubmit={(e) => { e.preventDefault(); router.get('/reimbursements', form); }}>
                <label>发起人<input {...field('owner')} placeholder="输入姓名" /></label>
                <label>报销类型<select {...field('type')}><option value="">全部类型</option>{types.map((type) => <option key={type}>{type}</option>)}</select></label>
                <label>开始日期<input type="date" {...field('from')} /></label>
                <label>结束日期<input type="date" {...field('to')} min={form.from || undefined} /></label>
                <label>状态<select {...field('status')}><option value="">全部状态</option>{Object.entries(statuses).map(([key, label]) => <option key={key} value={key}>{label}</option>)}</select></label>
                <label>范围<select {...field('scope')}>{scopes.map(([scope, label]) => <option key={scope} value={scope}>{label}</option>)}</select></label>
                <div className="oa-filter-actions"><button className="oa-primary">查询</button><button type="button" className="oa-secondary" onClick={() => { const next = { scope: filters.scope, ...(filters.workspace ? { workspace: filters.workspace } : {}) }; setForm(next); router.get('/reimbursements', next); }}>重置</button></div>
            </form>
            <ReimbursementTable records={records} approval_ui={approval_ui} />
            <Pages data={records} />
        </section>
        </>}
    </main></Layout>;
}
