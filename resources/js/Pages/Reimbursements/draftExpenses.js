import { amountCents } from './ExpenseTotals';

export function candidateOf(item) {
    const source = item.evidence_source;
    return source && item.attachments.find(file => file.id === source.upload_id)?.evidence_result?.items?.find(row => row.id === source.candidate_id);
}

export function isNonstandard(item) {
    const candidate = candidateOf(item);
    return ['receipt', 'payment'].includes(item.kind || candidate?.kind)
        || ['快递发货单', '微信支付', '纸质收据'].includes(item.voucher_label || candidate?.voucher_label);
}

export function isProcessing(file) {
    return ['queued', 'processing'].includes(file.evidence_status);
}

export function needsReview(file) {
    return ['failed', 'attention'].includes(file.evidence_status);
}

export function itemError(item, batch) {
    if (batch && !item.description.trim()) return '请填写费用说明';
    if (Array.from(item.description).length > 500) return '费用说明不能超过 500 字';
    if ((batch || item.amount) && !amountCents(item.amount)) return '请填写有效金额';
    for (const date of [item.invoice_date, item.payment_date]) {
        if (!date) continue;
        const parsed = new Date(date + 'T00:00:00Z');
        if (Number.isNaN(parsed.getTime()) || parsed.toISOString().slice(0, 10) !== date) return '请重新选择或清除日期';
    }
    if (batch && !item.attachments.length) return '请上传凭证';
    if (item.attachments.some(isProcessing)) return '请等待凭证识别完成';
    if (item.attachments.some(needsReview)) return '请先核对原件';
    return '';
}

export function withFiles(item, attachments) {
    const next = { ...item, attachments };
    const source = item.evidence_source;
    if (source && !attachments.some(file => file.id === source.upload_id)) next.evidence_source = null;
    return next;
}

export function updateOriginal(items, id, result) {
    return items.map(item => ({
        ...item,
        attachments: item.attachments.map(file => file.id === id
            ? { ...file, evidence_status: result.status, evidence_result: result.result }
            : file),
    }));
}

export function associateOriginal(items, file, from, target) {
    const result = [];
    for (const [index, item] of items.entries()) {
        if (index === target) {
            result.push(withFiles(item, [...item.attachments, file]));
            continue;
        }
        if (!item.attachments.some(other => other.id === file.id)) {
            result.push(item);
            continue;
        }
        const next = withFiles(item, item.attachments.filter(other => other.id !== file.id));
        if (next.attachments.length || (index !== from && item.evidence_source?.upload_id !== file.id)) result.push(next);
    }
    return result;
}
