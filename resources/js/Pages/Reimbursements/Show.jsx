import { Head, Link } from '@inertiajs/react';
import { Check, Download, Undo2 } from 'lucide-react';
import { useEffect, useRef, useState } from 'react';
import Layout from '../../Components/Layout';
import { useDialogFocus } from '../../Components/useDialogFocus';
import { request, money, Status } from './shared';
import { ExpenseDetails } from './ExpenseDetails';
import { useVoucherPdfUpdates } from './useVoucherPdfUpdates';

async function readFile(url, expectedSize) {
    const response = await request(url);
    const blob = await response.blob();
    if (expectedSize && blob.size !== expectedSize) throw new Error('合并件下载不完整，请重试或查看原件。');
    return blob;
}

function Preview({ file, close }) {
    const panel = useRef(null);
    const [url, setUrl] = useState(''); const [error, setError] = useState('');
    const [reader, setReader] = useState(null);
    const useReader = file.merged || (file.grouped && file.mime === 'application/pdf');
    const Pdf = reader?.Pdf;
    useDialogFocus(true, panel);
    useEffect(() => {
        let active = true;
        let blobUrl;
        readFile(file.preview_url, file.merged && file.size).then(async blob => {
            if (!active) return;
            blobUrl = URL.createObjectURL(blob);
            setUrl(blobUrl);
            if (useReader) {
                try {
                    const [{ default: Pdf }, buffer] = await Promise.all([import('../../Components/PdfAttachment'), blob.arrayBuffer()]);
                    if (active) setReader({ Pdf, data: new Uint8Array(buffer) });
                } catch {
                    if (active) setError('PDF 预览加载失败，请重试或下载文件。');
                }
            }
        }).catch(e => { if (active) setError(e.message); });
        return () => {
            active = false;
            if (blobUrl) URL.revokeObjectURL(blobUrl);
        };
    }, [file.preview_url, file.merged, file.size, useReader]);
    return <div className="oa-overlay" onClick={close}>
        <section ref={panel} className="oa-preview" role="dialog" aria-modal="true" aria-label={file.merged ? '合并凭证预览' : '发票预览'}
            onClick={e => e.stopPropagation()} onKeyDown={e => { if (e.key === 'Escape') close(); }}>
            <header className="oa-head">
                <strong>{file.name}</strong>
                {useReader && url && <a href={url} download={file.name}><Download size={16} />下载 PDF</a>}
                <button onClick={close}>关闭</button>
            </header>
            {error ? <p role="alert">{error}</p> : !url || (useReader && !Pdf) ? <p>加载中…</p>
                : Pdf ? <div className="attachment-reader"><Pdf data={reader.data} onError={setError} /></div>
                : file.mime === 'application/pdf' ? <iframe title={file.name} src={url} /> : <img alt={file.name} src={url} />}
        </section>
    </div>;
}
export default function Show(props) {
    return <VersionDetails key={props.record.id} {...props} />;
}

function VersionDetails({ record, approval_ui = false, approval_view = false }) {
    const [r, setRecord] = useState(record); const [preview, setPreview] = useState(null); const [note, setNote] = useState(''); const [busy, setBusy] = useState(false); const [message, setMessage] = useState(''); const lock = useRef(false);
    const opinion = useRef(null);
    const canDecide = approval_ui && r.status === 'pending' && r.can_decide;
    const canAct = canDecide || r.can_withdraw;
    const showVouchers = !approval_view && (approval_ui || Boolean(r.voucher_pdfs_url));
    useEffect(() => { setRecord(record); setNote(''); setMessage(''); setPreview(null); }, [record]);
    useVoucherPdfUpdates(r, showVouchers, setRecord, setPreview, setMessage);
    async function act(decision) {
        if (lock.current) return;
        if (decision === 'reject' && !note.trim()) {
            setMessage('请填写打回原因，方便申请人修改。');
            opinion.current.focus();
            return;
        }
        const withdraw = decision === 'withdraw';
        const prompt = withdraw
            ? '确认撤回这笔报销申请？审批将停止，费用和附件将保存到“我的草稿”，已有审批记录会保留。'
            : `确认${decision === 'approve' ? '通过' : '打回'}报销申请“${r.title}”（¥${money(r.total_cents)}）？`;
        if (!window.confirm(prompt)) return;
        lock.current = true; setBusy(true); setMessage('');
        try {
            const response = withdraw
                ? await request(`${r.url}/withdraw`, 'POST')
                : await request(`${r.url}/decision`, 'POST', { node_index: r.node_index, decision, note: note.trim() });
            const updated = (await response.json()).record;
            setRecord(current => current.id === updated.id && current.voucher_pdfs_url
                ? { ...updated, voucher_pdfs: current.voucher_pdfs, voucher_pdfs_url: current.voucher_pdfs_url } : updated);
            setNote('');
            setMessage(withdraw ? (updated.withdrawal_draft_id ? '申请已撤回，已保存到我的草稿。' : '申请已撤回。') : decision === 'reject' ? '已打回给申请人。' : '审批已保存。');
        } catch (e) {
            setMessage(e.message);
            if ([403, 409].includes(e.status) || !e.status || e.status >= 500) {
                try {
                    const view = approval_ui ? 'approval=1' : 'vouchers=1';
                    const response = await request(r.voucher_pdfs_url ? `${r.url}?${view}` : r.url);
                    const updated = (await response.json()).record;
                    setRecord(updated);
                    if (!updated.can_decide || updated.node_index !== r.node_index) setNote('');
                    if (!e.status || e.status >= 500) setMessage('操作结果未确认，已刷新审批状态，请核对后再操作。');
                } catch {
                    setRecord({ ...r, can_decide: false, can_withdraw: false, voucher_pdfs: [], voucher_pdfs_url: null });
                    setMessage('无法确认最新审批状态，请刷新页面后再操作。');
                }
            }
        } finally { lock.current = false; setBusy(false); }
    }
    async function download(url, name, expectedSize) {
        if (lock.current) return; lock.current = true; setBusy(true); setMessage('正在准备下载…');
        try { const blob = await readFile(url, expectedSize); const target = URL.createObjectURL(blob); const a = document.createElement('a'); a.href = target; a.download = name; a.click(); setTimeout(() => URL.revokeObjectURL(target), 10000); setMessage('已发起下载，请查看浏览器下载记录。'); }
        catch (e) { setMessage(e.message); } finally { lock.current = false; setBusy(false); }
    }
    return <Layout hideHeader><Head title={r.title} /><main className="oa oa-detail"><header className="oa-head"><div><Link href={approval_ui || approval_view ? "/reimbursements?workspace=approval" : "/reimbursements"}>← 报销清单</Link><h1>{r.title}</h1><span>BX-{r.reimbursement_id} · V{r.number}</span></div><Status value={r.status} /></header>
        {canAct && <section className="oa-decision" aria-label={canDecide ? '审批处理' : '申请操作'}>
            {canDecide && <>
                <div><h2>审批处理</h2><small>{r.flow.nodes[r.node_index]?.name}</small></div>
                <label>审批意见<textarea ref={opinion} rows={2} value={note} disabled={busy} maxLength={2000} onChange={e => setNote(e.target.value)} placeholder="打回时请填写原因" /></label>
            </>}
            {!canDecide && <div><h2>申请正在审批中</h2><small>撤回后自动保存到我的草稿</small></div>}
            <div className="oa-actions">
                {r.can_withdraw && <button className="oa-return" disabled={busy} onClick={() => act('withdraw')}><Undo2 size={17} />撤回申请</button>}
                {canDecide && <>
                    <button className="oa-return" disabled={busy} onClick={() => act('reject')}><Undo2 size={17} />打回给申请人</button>
                    <button className="oa-primary" disabled={busy} onClick={() => act('approve')}><Check size={17} />同意</button>
                </>}
            </div>
        </section>}
        {approval_ui && !canAct && <section className="oa-panel"><h2>审批处理</h2><p>{
            r.status === 'approved' ? '审批已通过，不代表已付款。'
                : r.status === 'rejected' ? '本轮已结束，申请人可修改后重新提交。'
                    : r.status === 'withdrawn' ? '发起人已撤回申请，本轮审批已结束。'
                        : '当前账号无法处理此节点。仅当前审批人可打回，发起人可撤回。'
        }</p></section>}
        {r.can_resubmit && <Link className="oa-create-link" href={r.withdrawal_draft_id ? `/reimbursements/create?draft=${r.withdrawal_draft_id}` : `/reimbursements/create?version=${r.id}`}>{r.withdrawal_draft_id ? '继续编辑草稿' : '修改后重新提交'}</Link>}
        <section className="oa-panel"><h2>申请信息</h2><dl className="oa-info"><div><dt>发起人</dt><dd>{r.owner?.name}</dd></div><div><dt>报销类型</dt><dd>{r.type}</dd></div><div><dt>报销总额</dt><dd className="oa-amount">¥{money(r.total_cents)}</dd></div><div><dt>提交时间</dt><dd>{new Date(r.created_at).toLocaleString('zh-CN')}</dd></div></dl><p className="oa-note">{r.note}</p><div className="oa-actions"><span>提交版本</span>{r.versions.map((v) => <Link key={v.number} href={v.url} aria-current={v.number === r.number ? 'page' : undefined}>V{v.number}</Link>)}</div></section>
        <details className="oa-panel" open>
            <summary>费用明细 <span>¥{money(r.total_cents)}</span></summary>
            <ExpenseDetails record={r} showVouchers={showVouchers} preview={setPreview} download={download} busy={busy} />
        </details>
        <details className="oa-panel" open><summary>审批进度</summary>{r.blocked && <p role="alert">当前节点存在失效审批人，请联系管理员处理；流程不会自动跳过。</p>}{r.flow.nodes.map((node, i) => <div className={`oa-node ${i < r.node_index ? 'done' : i === r.node_index ? 'current' : ''}`} key={i}><h3>{i + 1}. {node.name} <small>{node.mode === 'all' ? '会签' : '或签'} · {i < r.node_index ? '已通过' : r.status === 'withdrawn' ? (i === r.node_index ? '已撤回' : '未执行') : i === r.node_index ? r.status === 'rejected' ? '已驳回' : '处理中' : '待处理'}</small></h3><p>{node.people.map((p) => p.name).join('、')}</p>{r.decisions.filter((d) => d.node === i).map((d) => <p key={d.user_id}>{d.name} · {d.decision === 'approve' ? '同意' : '驳回'} · {new Date(d.at).toLocaleString('zh-CN')}{d.note && <span className="oa-note">：{d.note}</span>}</p>)}</div>)}</details>
        <details className="oa-panel" open><summary>知会人员</summary>
            {r.flow.finance_cc && <p>提交时自动知会财务：{r.flow.finance_cc.map(p => p.name).join('、') || '无可用财务账号'}</p>}
            <p>流程固定：{r.flow.cc.map((p) => p.name).join('、') || '无'}</p><p>申请追加：{r.cc.map((p) => p.name).join('、') || '无'}</p>
        </details>
        <p role="status" className="oa-feedback">{message}</p>{preview && <Preview file={preview} close={() => setPreview(null)} />}</main></Layout>;
}
