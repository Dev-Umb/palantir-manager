import { amountCents } from './ExpenseTotals';
import { needsReview } from './draftExpenses';

export function reviewCount(draft) {
    if (!draft.batch_id) return 0;
    const incomplete = draft.payload.items.filter(item => !amountCents(item.amount) || !item.description?.trim()
        || !item.attachments.length || item.attachments.some(needsReview));
    return Math.max(incomplete.length, draft.manual_review_count || 0);
}

export function ExpenseMetadata({ item }) {
    const [page, number] = item.evidence_source?.candidate_id?.split('-') || [];
    return <>
        {item.category && <p>费用类别：{item.category}</p>}
        {item.voucher_label && <p>票据类型：{item.voucher_label}</p>}
        {(!item.kind || item.kind === 'invoice' || item.invoice_date) && <p>开票日期：{item.invoice_date || '未填写'}</p>}
        {(item.payment_date || ['receipt', 'payment'].includes(item.kind)) && <p>支付日期：{item.payment_date || '未填写'}</p>}
        {page && <p>凭证来源：第 {page} 页 · 凭证 {number}</p>}
    </>;
}
