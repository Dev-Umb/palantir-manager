import { Head, Link, router } from '@inertiajs/react';
import { useState } from 'react';
import { amountCents } from './ExpenseTotals';
import { reviewCount } from './ExpenseMetadata';
import Layout from '../../Components/Layout';
import { money, Pages, request } from './shared';

export default function Drafts({ records, can_submit = false }) {
    const [deleting, setDeleting] = useState(null);
    const [error, setError] = useState('');
    async function deleteDraft(draft) {
        if (deleting || !window.confirm(`确定删除“${draft.payload.title || '未命名报销'}”吗？删除后无法继续编辑。`)) return;
        setDeleting(draft.id);
        setError('');
        try {
            await request(draft.url, 'DELETE', { revision: draft.revision });
            const page = records.data.length === 1 ? Math.max(1, records.current_page - 1) : records.current_page;
            router.get('/reimbursements/drafts', { page }, { replace: true, onFinish: () => setDeleting(null) });
        } catch (e) {
            setError(e.message);
            setDeleting(null);
        }
    }
    return <Layout hideHeader><Head title="我的报销草稿" /><main className="oa oa-list">
        <header className="oa-head"><div><h1>我的草稿</h1><p>未提交，仅自己可见。{can_submit && '可继续编辑，核对后提交。'}</p></div><Link href="/reimbursements">返回报销清单</Link></header>
        <section className="oa-panel">
            {error && <p className="oa-form-error" role="alert">{error} <Link href={`/reimbursements/drafts?page=${records.current_page}`}>刷新草稿</Link></p>}
            <div className="oa-table"><table>
                <thead><tr>{['报销标题', '类型', '费用合计', '附件', '保存时间', '操作'].map(label => <th key={label}>{label}</th>)}</tr></thead>
                <tbody>{records.data.map(draft => {
                    const items = draft.payload.items;
                    const cents = items.reduce((total, item) => total + (amountCents(item.amount) ?? 0), 0);
                    const fileCount = new Set(items.flatMap(item => item.attachments.map(file => file.id))).size;
                    const review = reviewCount(draft);
                    return <tr key={draft.id}>
                        <td><strong>{draft.payload.title || '未命名报销'}</strong>
                            {draft.batch_id && <small>识别草稿 {draft.unread && <span className="oa-status">未读</span>} {review > 0 && <span className="oa-status pending">{review} 笔待核对</span>}</small>}
                        </td>
                        <td>{draft.payload.type || '未选择'}</td>
                        <td>{cents ? '¥' + money(cents) : '未填写'}<small>{draft.payload.items.length} 笔费用</small></td>
                        <td>{fileCount} 个</td>
                        <td>{new Date(draft.updated_at).toLocaleString('zh-CN')}</td>
                        <td><div className="oa-actions">
                            {can_submit && <Link className="oa-create-link" href={`/reimbursements/create?draft=${draft.id}`}>继续编辑</Link>}
                            <Link href={draft.url}>查看草稿</Link>
                            {can_submit && <button type="button" disabled={!!deleting} onClick={() => deleteDraft(draft)}>{deleting === draft.id ? '删除中…' : '删除草稿'}</button>}
                        </div></td>
                    </tr>;
                })}</tbody>
            </table></div>
            {!records.data.length && <p className="oa-empty">暂无草稿</p>}
            <Pages data={records} />
        </section>
    </main></Layout>;
}
