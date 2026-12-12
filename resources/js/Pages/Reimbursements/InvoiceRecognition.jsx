import { useState } from 'react';
import { request } from './shared';

function recognizedChanges(item, fields) {
    const patch = {};
    if (Number.isInteger(fields.total_cents) && fields.total_cents > 0 && fields.total_cents <= 999999999) {
        patch.amount = (fields.total_cents / 100).toFixed(2);
    }
    if (/^\d{4}-\d{2}-\d{2}$/.test(fields.invoice_date)) {
        const date = new Date(fields.invoice_date + 'T00:00:00Z');
        if (!Number.isNaN(date.getTime()) && date.toISOString().startsWith(fields.invoice_date)) {
            patch.invoice_date = fields.invoice_date;
        }
    }
    const lines = (item.description || '').split('\n');
    const added = [];
    for (const [key, label] of [['invoice_number', '发票号码'], ['invoice_code', '发票代码'], ['buyer', '购买方'], ['seller', '销售方']]) {
        if (typeof fields[key] !== 'string' || !fields[key].trim()) continue;
        const line = label + '：' + fields[key].trim();
        if (!lines.includes(line)) added.push(line);
    }
    if (added.length) patch.description = [item.description, ...added].filter(Boolean).join('\n');
    return patch;
}

function FileRecognition({ file, item, onApply }) {
    const [loading, setLoading] = useState(false);
    const [error, setError] = useState('');
    const [review, setReview] = useState(null);

    async function recognize() {
        setLoading(true);
        setError('');
        try {
            const response = await request('/reimbursements/uploads/' + file.id + '/recognize', 'POST', {});
            const { fields, warnings } = await response.json();
            const patch = recognizedChanges(item, fields || {});
            if (!Object.keys(patch).length) setError(warnings?.join(' ') || '没有可填入的信息，请手动填写或重试。');
            else if (Array.from(patch.description || '').length > 500) setError('填入后费用说明超过 500 字，请先整理说明再重试。');
            else setReview({ previous: item, patch, warnings });
        } catch (failure) {
            setError(failure.message || '识别失败，请手动填写或重试。');
        } finally {
            setLoading(false);
        }
    }

    if (!review) return <div>
        <button type="button" disabled={loading} onClick={recognize}>{loading ? '正在识别…' : error ? '重试识别' : '识别发票'}</button>
        {error && <p className="oa-form-error" role="alert">{error}</p>}
    </div>;

    const { previous, patch, warnings } = review;
    const stale = Object.keys(patch).some(key => previous[key] !== item[key]);
    function confirm() {
        if (stale) return;
        onApply(patch);
        setReview(null);
    }

    return <section aria-label="发票识别结果">
        <strong>请核对 {file.name}</strong>
        {patch.amount && <p>价税合计 ¥{patch.amount}{previous.amount && previous.amount !== patch.amount && '（原金额 ¥' + previous.amount + '）'}</p>}
        {patch.invoice_date && <p>开票日期 {patch.invoice_date}{previous.invoice_date && previous.invoice_date !== patch.invoice_date && '（原日期 ' + previous.invoice_date + '）'}</p>}
        {patch.description && <p className="oa-note">{patch.description}</p>}
        {warnings?.map((warning, i) => <p key={i}>{warning}</p>)}
        {stale && <p className="oa-form-error" role="alert">费用已修改，请取消后重新识别。</p>}
        <div className="oa-actions">
            <button type="button" disabled={stale} onClick={confirm} className="oa-primary">确认填入</button>
            <button type="button" onClick={() => setReview(null)}>取消</button>
        </div>
    </section>;
}

export default function InvoiceRecognition({ file, item, onApply }) {
    return <FileRecognition key={file.id} file={file} item={item} onApply={onApply} />;
}
