import { Head, Link } from '@inertiajs/react';
import Layout from '../../Components/Layout';
import { ExpenseMetadata, reviewCount } from './ExpenseMetadata';
import DraftExpenseTotals from './DraftExpenseTotals';

const evidenceLabels = { queued: '等待识别', processing: '识别中', completed: '已识别', attention: '待核对', failed: '识别失败', reviewed: '已手工核对' };

export default function Draft({ draft, can_submit = false }) {
    const p = draft.payload;
    const review = reviewCount(draft);
    return <Layout hideHeader><Head title="报销草稿" /><main className="oa">
        <header className="oa-head"><div><h1>{p.title || '未命名报销'}</h1><p>草稿 · 仅自己可见</p></div><Link href="/reimbursements/drafts">返回我的草稿</Link></header>
        <div className="oa-actions">
            {can_submit && <Link className="oa-create-link" href={`/reimbursements/create?draft=${draft.id}`}>继续编辑</Link>}
            {review > 0 && <span className="oa-status pending">{review} 笔待核对</span>}
        </div>
        <section className="oa-panel">
            <p>保存时间：{new Date(draft.updated_at).toLocaleString('zh-CN')}</p>
            <p>报销类型：{p.type || '未填写'}</p>
            <p className="oa-note">报销说明：{p.note || '未填写'}</p>
            {draft.batch_issues?.map((issue, index) => <p key={index} className="oa-form-error">{issue}</p>)}
            <DraftExpenseTotals draft={draft} items={p.items} enabled={can_submit} />
            {p.items.map((item, index) => <section key={index} className="oa-panel">
                <h2>费用 {index + 1}</h2>
                <p>金额：{item.amount || '未填写'}</p>
                <ExpenseMetadata item={item} />
                <p className="oa-note">费用说明：{item.description || '未填写'}</p>
                {item.attachments.map(file => <p key={file.id}>
                    <a href={file.url}>{file.name}</a>
                    {file.evidence_status && <span role="status" className={['attention', 'failed'].includes(file.evidence_status) ? 'oa-form-error' : undefined}>
                        {' · '}{evidenceLabels[file.evidence_status]}
                        {file.evidence_status !== 'reviewed' && file.evidence_result?.issues?.map(issue => `；第 ${issue.page} 页：${issue.message}`).join('')}
                    </span>}
                </p>)}
            </section>)}
        </section>
    </main></Layout>;
}
