import { useState } from 'react';
import { isProcessing, needsReview } from './draftExpenses';
import InvoiceRecognition from './InvoiceRecognition';

const states = {
    queued: '等待识别', processing: '识别中', completed: '已识别',
    failed: '识别失败，请手工核对或重试', attention: '待核对', reviewed: '已手工核对',
};

export default function ExpenseAttachment({ file, items, index, batch, onApply, onRemove, onEvidence, onAssociate }) {
    const [choosing, setChoosing] = useState(false);
    const status = file.evidence_status;
    const item = items[index];
    const awaiting = isProcessing(file);
    const reviewable = (batch || needsReview(file)) && !awaiting && status !== 'reviewed';
    const issues = status !== 'reviewed' && file.evidence_result?.issues;
    const targets = choosing && items.map((row, i) => ({ row, i })).filter(({ row, i }) =>
        i !== index && row.attachments.length < 10 && !row.attachments.some(other => other.id === file.id));

    return <div className="oa-file oa-expense-file">
        <span>
            <a href={file.url || file.preview_url} target="_blank" rel="noreferrer">{file.name}</a>
            <small className={needsReview(file) ? 'oa-form-error' : undefined}>{states[status] || '已上传'}</small>
            {issues && issues.map((issue, i) => <small key={i}>{issue.page && `第 ${issue.page} 页 · `}{issue.message || String(issue)}</small>)}
        </span>
        <div className="oa-actions">
            {file.mime === 'application/pdf' && !status && !['receipt', 'payment'].includes(item.kind) &&
                <InvoiceRecognition file={file} item={item} onApply={onApply} />}
            {needsReview(file) && <button type="button" onClick={() => onEvidence('retry')}>重试识别</button>}
            {awaiting && <button type="button" onClick={() => onEvidence('refresh')}>刷新识别结果</button>}
            {reviewable && <button type="button" onClick={() => onEvidence('review')}>手工核对完成</button>}
            {batch && !awaiting && items.length > 1 && <button type="button" onClick={() => setChoosing(!choosing)}>{choosing ? '取消关联' : '关联为补充凭证'}</button>}
            <button type="button" aria-label={`移除 ${file.name}`} onClick={onRemove}>移除</button>
        </div>
        {choosing && <label>选择要补充的费用
            <select value="" onChange={e => { if (e.target.value) { onAssociate(Number(e.target.value)); setChoosing(false); } }}>
                <option value="">{targets.length ? '请选择费用' : '没有可关联的其他费用'}</option>
                {targets.map(({ row, i }) => <option key={i} value={i}>费用 {i + 1} · {row.description.split('\n')[0] || '未填写说明'} · {row.amount || '未填金额'}</option>)}
            </select>
        </label>}
        {batch && !awaiting && status !== 'reviewed' && file.evidence_result?.items?.length > 0 &&
            <details><summary>查看识别结果</summary>
                {file.evidence_result.items.map((row, i) => <p key={i} className="oa-note">第 {row.page} 页 · {row.description} · {row.amount || '金额待核对'}</p>)}
            </details>}
    </div>;
}
