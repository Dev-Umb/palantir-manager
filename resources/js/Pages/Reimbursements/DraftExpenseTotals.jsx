import { Download, Eye } from 'lucide-react';
import { useEffect, useRef, useState } from 'react';
import { expenseGroups, ExpenseTotals } from './ExpenseTotals';
import { downloadBlob, Preview, readFile } from './ReimbursementFilePreview';
import { money, request } from './shared';

export default function DraftExpenseTotals({ draft, saved = true, enabled = true, ...totals }) {
    const { voucher_pdfs_url: url, revision } = draft;
    if (!enabled || !url || !revision || !totals.items.some(item => item.attachments.length)) {
        return <ExpenseTotals {...totals} />;
    }
    return <DraftVouchers key={url + ':' + revision + ':' + saved} {...totals}
        url={url} revision={revision} saved={saved} />;
}

function DraftVouchers({ items, selected, onSelect, url, revision, saved }) {
    const [pdfs, setPdfs] = useState([]);
    const [preview, setPreview] = useState(null);
    const [error, setError] = useState('');
    const [message, setMessage] = useState('');
    const [attempt, setAttempt] = useState(0);
    const [downloading, setDownloading] = useState(false);
    const generation = useRef(0);

    useEffect(() => {
        if (!saved) return;
        let timer;
        let delay = 2500;
        let retry = attempt > 0;
        async function refresh(sequence) {
            try {
                const response = await request(url, 'POST', { revision, retry_failed: retry });
                const result = await response.json();
                if (sequence !== generation.current) return;
                retry = false;
                if (result.revision !== revision || !Array.isArray(result.voucher_pdfs)) {
                    throw Error('草稿已变化，请重新打开。');
                }
                setPdfs(result.voucher_pdfs);
                setError('');
                const pending = result.voucher_pdfs.some(pdf => pdf.status === 'pending');
                const expires = Math.min(...result.voucher_pdfs.map(pdf => pdf.expires_in || 7200), 7200) * 1000;
                if (pending || result.voucher_pdfs.some(pdf => pdf.status === 'ready')) {
                    timer = setTimeout(() => refresh(sequence), pending ? Math.min(delay, expires) : expires);
                }
                delay = Math.min(delay + 2000, 15000);
            } catch (failure) {
                if (sequence !== generation.current) return;
                setPdfs([]);
                setPreview(null);
                setError(failure.message || '合并凭证暂不可用，请查看原件。');
            }
        }
        function stop() {
            generation.current++;
            clearTimeout(timer);
        }
        function resume() {
            stop();
            setPreview(null);
            setDownloading(false);
            setPdfs([]);
            setError('');
            setMessage('');
            const sequence = generation.current;
            if (!document.hidden) timer = setTimeout(() => refresh(sequence), 400);
        }
        resume();
        document.addEventListener('visibilitychange', resume);
        return () => {
            stop();
            document.removeEventListener('visibilitychange', resume);
        };
    }, [url, revision, saved, attempt]);

    async function download(pdf) {
        const sequence = generation.current;
        setDownloading(true);
        setMessage('');
        try {
            const blob = await readFile(pdf.download_url, pdf.size);
            if (sequence !== generation.current) return;
            downloadBlob(blob, pdf.name);
            setMessage('已发起下载，请查看浏览器下载记录。');
        } catch (failure) {
            if (sequence !== generation.current) return;
            setError(failure.message);
            setPdfs([]);
        } finally {
            if (sequence === generation.current) setDownloading(false);
        }
    }

    return <section className="oa-draft-vouchers" aria-label="草稿费用汇总">
        <div className="oa-head">
            <strong>费用汇总</strong>
            <small>仅自己可见</small>
        </div>
        <small role="status">{!saved ? '保存后将自动更新合并 PDF。' : message || '按费用大类合并，修改凭证或分类并保存后自动更新。'}</small>
        {error && <div className="oa-actions" role="alert">{error}
            <button type="button" onClick={() => setAttempt(a => a + 1)}>重新获取合并凭证</button>
        </div>}
        <div className="oa-draft-voucher-grid" aria-label="费用分类汇总">
            {expenseGroups(items, pdfs).map(({ category, rows, files, total }) => {
                const pdf = pdfs.find(p => p.category === category && p.original_count === files.size);
                const ready = pdf?.status === 'ready' && pdf.preview_url && pdf.download_url;
                const summary = <>
                    <span>{category} <strong>¥{money(total)}</strong></span>
                    <small>{rows.length} 笔 · {files.size} 份原件{ready && ' · ' + pdf.page_count + ' 页'}</small>
                </>;
                return <div key={category} className="oa-draft-voucher">
                    {onSelect ? <button type="button" className="oa-draft-category" aria-pressed={selected === category}
                        onClick={() => onSelect(selected === category ? '' : category, new Set(rows))}>{summary}</button>
                        : <div className="oa-draft-category">{summary}</div>}
                    {files.size > 0 && !error && <div className="oa-draft-pdf-actions">
                        {ready ? <>
                            <button type="button" aria-label={'预览' + category + '合并 PDF'} className="oa-draft-preview"
                                onClick={() => setPreview({ ...pdf, merged: true, mime: 'application/pdf' })}>
                                <Eye size={15} />预览合并 PDF
                            </button>
                            <button type="button" aria-label={'下载' + category + '合并 PDF'} disabled={downloading}
                                onClick={() => download(pdf)}><Download size={15} />下载</button>
                        </> : pdf?.status === 'failed' ? <>
                            <span>合并失败，请查看原件</span>
                            <button type="button" onClick={() => setAttempt(a => a + 1)}>重试</button>
                        </> : <span role="status">{saved ? '合并 PDF 生成中…' : '等待保存'}</span>}
                    </div>}
                </div>;
            })}
        </div>
        {preview && <Preview file={preview} close={() => setPreview(null)} />}
    </section>;
}
