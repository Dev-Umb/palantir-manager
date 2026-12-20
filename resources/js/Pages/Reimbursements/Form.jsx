import { Head, Link, router } from '@inertiajs/react';
import { useEffect, useRef, useState } from 'react';
import Layout from '../../Components/Layout';
import { requestId } from '../SupportLibrary/api';
import { money, request } from './shared';
import DraftExpenseTotals from './DraftExpenseTotals';
import ExpenseAttachment from './ExpenseAttachment';
import { amountCents, categoryLabels, expenseCategory } from './ExpenseTotals';
import { associateOriginal, candidateOf, isNonstandard, isProcessing, itemError, needsReview, updateOriginal, withFiles } from './draftExpenses';
export { amountCents } from './ExpenseTotals';

const emptyItem = () => ({ description: '', amount: '', invoice_date: '', attachments: [] });
function initialValues(draft, source, types) {
    const data = draft?.payload || source;
    return data ? {
        title: data.title || '', type: data.type || types[0], note: data.note || '',
        items: data.items?.length ? data.items.map(item => ({ ...item, description: item.description || '', amount: item.amount || '', invoice_date: item.invoice_date || '' })) : [emptyItem()],
        cc: (data.cc || []).map(person => typeof person === 'object' ? person.id : Number(person)),
        ...(source ? { reimbursement_id: source.reimbursement_id, expected_version: source.number } :
            data.reimbursement_id ? { reimbursement_id: data.reimbursement_id, expected_version: data.expected_version } : {}),
    } : { title: '', type: types[0], note: '', items: [emptyItem()], cc: [] };
}
function payloadOf(values) {
    return { ...values, items: values.items.map(item => ({
        ...Object.fromEntries(['category', 'voucher_label', 'kind', 'payment_date'].filter(key => key in item).map(key => [key, item[key] || null])),
        description: item.description, amount: item.amount, invoice_date: item.invoice_date || null,
        attachments: item.attachments.map(file => file.id),
        ...(item.evidence_source ? { evidence_source: item.evidence_source } : {}),
    })) };
}

export default function Form({ draft = null, source = null, types = [], users = [], finance_cc = [], categories = categoryLabels, voucher_labels = [], max_items = 500 }) {
    const [values, setValues] = useState(() => initialValues(draft, source, types));
    const batch = !!draft?.batch_id;
    const financeIds = new Set(finance_cc.map(person => person.id));
    const [category, setCategory] = useState('');
    const [filter, setFilter] = useState('');
    const [page, setPage] = useState(0);
    const [filteredRows, setFilteredRows] = useState(null);
    const [issues, setIssues] = useState(draft?.batch_issues || []);
    const [activeUpload, setActiveUpload] = useState('');
    const [session] = useState(() => ({ id: draft?.id || requestId(), revision: draft?.revision || 0, voucher_pdfs_url: draft?.voucher_pdfs_url, key: requestId() }));
    const [busy, setBusy] = useState(false);
    const [message, setMessage] = useState(draft ? '草稿已保存' : '填写费用并上传附件后提交');
    const [error, setError] = useState('');
    const [conflict, setConflict] = useState(false);
    const [failedUpload, setFailedUpload] = useState(null);
    const [pendingSubmission, setPendingSubmission] = useState(null);
    const dirty = useRef(false);
    const lock = useRef(false);
    const saved = useRef(draft ? JSON.stringify(payloadOf(values)) : null);
    const saving = useRef(null);
    const latest = useRef(values);
    const blocked = busy || conflict || !!pendingSubmission || !!failedUpload;
    const total = values.items.reduce((sum, item) => sum + (amountCents(item.amount) || 0), 0);

    useEffect(() => {
        const beforeUnload = event => { if (dirty.current || lock.current) { event.preventDefault(); event.returnValue = ''; } };
        window.addEventListener('beforeunload', beforeUnload);
        const stop = router.on?.('before', event => {
            if ((dirty.current || lock.current) && !window.confirm('当前有未保存或未完成的操作，确定离开？')) event.preventDefault();
        });
        return () => { window.removeEventListener('beforeunload', beforeUnload); stop?.(); };
    }, []);
    useEffect(() => {
        if (blocked || !dirty.current) return;
        const timer = setTimeout(() => {
            if (!lock.current && dirty.current) saveDraft().catch(reportFailure);
        }, 1500);
        return () => clearTimeout(timer);
    }, [values, blocked]);

    function change(next) {
        dirty.current = true;
        latest.current = next;
        setValues(next);
        setError('');
        setMessage('有未保存的修改');
    }
    function changeItem(index, patch) {
        change({ ...values, items: values.items.map((item, i) => i === index ? { ...item, ...patch } : item) });
    }
    function reportFailure(failure) {
        setError(failure.message);
        if (failure.status === 409) setConflict(true);
    }
    function markSaved(snapshot) {
        if (latest.current !== snapshot) return;
        dirty.current = false;
        setMessage('草稿已保存，可在网页或小程序继续编辑');
    }
    async function saveDraft() {
        const snapshot = values;
        while (saving.current) await saving.current;
        if (snapshot !== latest.current) return;
        const payload = payloadOf(snapshot);
        const serialized = JSON.stringify(payload);
        if (saved.current === serialized) {
            markSaved(snapshot);
            return;
        }
        const write = async () => {
            const response = await request(session.revision ? `/reimbursements/drafts/${session.id}` : '/reimbursements/drafts', session.revision ? 'PUT' : 'POST', {
                id: session.id, revision: session.revision, payload,
            });
            const { draft: record } = await response.json();
            session.revision = record.revision;
            session.voucher_pdfs_url = record.voucher_pdfs_url;
            saved.current = serialized;
            setIssues(record.batch_issues || []);
            markSaved(snapshot);
        };
        saving.current = write().finally(() => { saving.current = null; });
        await saving.current;
    }
    async function run(action) {
        if (lock.current || conflict) return;
        lock.current = true;
        setBusy(true);
        setError('');
        try {
            while (saving.current) await saving.current;
            await action();
        } catch (failure) {
            reportFailure(failure);
        } finally {
            lock.current = false;
            setBusy(false);
        }
    }
    function upload(index, file, retry = null) {
        if (!file || pendingSubmission) return;
        if (file.size > 100 * 1024 * 1024 || !/\.(pdf|jpe?g|png)$/i.test(file.name)) {
            setError('请选择 100 MB 以内的 PDF、JPG 或 PNG 文件。');
            return;
        }
        if (values.items[index].attachments.length >= 10) { setError('每项费用最多上传10个附件'); return; }
        run(async () => {
            const context = retry?.context || { id: session.id, revision: session.revision, operation: requestId(), item: index, payload: payloadOf(values) };
            dirty.current = true;
            setActiveUpload(file.name);
            try {
                const body = new FormData();
                body.append('file', file);
                body.append('draft_context', JSON.stringify(context));
                const response = await request('/reimbursements/uploads', 'POST', body);
                const { draft: record } = await response.json();
                const next = initialValues(record, null, types);
                session.revision = record.revision;
                session.voucher_pdfs_url = record.voucher_pdfs_url;
                saved.current = JSON.stringify(payloadOf(next));
                latest.current = next;
                setValues(next);
                setIssues(record.batch_issues || []);
                markSaved(next);
                setFailedUpload(null);
            } catch (failure) {
                setFailedUpload({ index, file, context, uncertain: !failure.status || failure.status >= 500 });
                throw failure;
            } finally { setActiveUpload(''); }
        });
    }
    function evidence(file, action, from, target) {
        const review = action === 'review' || action === 'associate';
        if (action === 'review') {
            if (batch && values.items.some(row => row.attachments.some(a => a.id === file.id) && (!amountCents(row.amount) || !row.description.trim()))) {
                setError('请先补全这份原件对应的金额和费用说明。');
                return;
            }
            if (!window.confirm('确认已对照原件补录所有费用，或已将它作为补充凭证？核对不会自动增加金额。')) return;
        }
        let items = values.items;
        if (action === 'associate') {
            const associated = associateOriginal(items, file, from, target);
            const removed = items.length - associated.length;
            if (!window.confirm(`将「${file.name}」移到费用 ${target + 1} 作为补充凭证？${removed ? '将移除 ' + removed + ' 笔仅使用这份原件的费用及相应金额。' : '其他费用金额保持不变。'}`)) return;
            items = associated;
        }
        run(async () => {
            await saveDraft();
            const path = `/reimbursements/uploads/${file.id}/evidence`;
            try {
                const response = action === 'refresh' ? await request(path)
                    : await request(review ? path + '/review' : path, 'POST', review ? {} : { retry: true });
                const state = await response.json();
                const next = { ...values, items: updateOriginal(items, file.id, state) };
                if (action === 'associate') {
                    change(next);
                    showAll();
                } else {
                    latest.current = next;
                    setValues(next);
                    setMessage(review ? '已手工核对' : '识别状态已更新，请核对原件');
                }
                if (review) setIssues(current => current.filter(issue => !issue.startsWith(file.name + '：')));
            } catch (failure) { setError(failure.message); }
        });
    }
    function showAll(nextPage = 0) {
        setFilter('');
        setCategory('');
        setFilteredRows(null);
        setPage(nextPage);
    }
    function submit(event) {
        event.preventDefault();
        if (lock.current || conflict || failedUpload) return;
        if (!pendingSubmission) {
            if (batch && !values.title.trim()) { setError('请填写报销标题'); return; }
            if (!values.note.trim()) { setError('请填写报销说明'); return; }
            if (!batch && !total) { setError('请填写有效的报销金额'); return; }
            if (!batch && !values.items.some(item => item.attachments.length)) { setError('请至少上传一份报销凭证'); return; }
            const invalid = values.items.findIndex(item => itemError(item, batch));
            if (invalid !== -1) {
                showAll(Math.floor(invalid / pageSize));
                setError(`第 ${invalid + 1} 项费用，${itemError(values.items[invalid], batch)}`);
                return;
            }
            if (batch && !window.confirm(`请确认已核对全部原件，提交 ${values.items.length} 笔费用，合计 ¥${money(total)}？`)) return;
        }
        run(async () => {
            let body = pendingSubmission;
            if (!body) {
                await saveDraft();
                body = {
                    ...payloadOf(values), ...(batch ? { batch_review_confirmed: true } : { manual_submission: true }),
                    submission_key: session.key, draft_id: session.id, draft_revision: session.revision,
                };
                setPendingSubmission(body);
            }
            try {
                const response = await request('/reimbursements', 'POST', body);
                const record = (await response.json()).record;
                dirty.current = false;
                lock.current = false;
                setPendingSubmission(null);
                router.visit(record.url);
            } catch (failure) {
                if (failure.status && failure.status < 500) {
                    setPendingSubmission(null);
                    throw failure;
                }
                setError(`${failure.message} 提交结果尚未确认，请点击“重试提交”，不会重复创建申请。`);
            }
        });
    }
    const title = values.reimbursement_id ? '修改后重新提交' : draft ? '编辑报销草稿' : '发起报销';
    const pageSize = 20;
    const rows = values.items.map((item, index) => ({ item, index, problem: itemError(item, batch) }));
    const pending = rows.filter(row => row.problem).length;
    function applyFilter(label, mode, groupRows) {
        setCategory(label);
        setFilter(mode);
        setPage(0);
        // Freeze membership while typing so the first valid digit cannot hide the focused row.
        const matches = rows.filter(({ item, problem, index }) =>
            (!label || (groupRows ? groupRows.has(index) : label === expenseCategory(item))) &&
            (!mode || (mode === 'review' ? problem : isNonstandard(item))));
        setFilteredRows(label || mode ? new Set(matches.map(row => row.index)) : null);
    }
    const visible = filteredRows ? rows.filter(row => filteredRows.has(row.index)) : rows;
    const pageCount = Math.max(1, Math.ceil(visible.length / pageSize));
    const currentPage = Math.min(page, pageCount - 1);
    const start = currentPage * pageSize;

    return <Layout hideHeader><Head title={title} /><main className="oa oa-form">
        <header className="oa-head">
            <div><Link href="/reimbursements">← 报销申请</Link><h1>{title}</h1>
                <p>{batch ? '对照原件核对每笔费用，确认后提交审批。' : '填写报销说明、金额，并上传至少一份凭证。'}</p>
            </div>
            <Link href="/reimbursements/drafts">我的草稿</Link>
        </header>
        <form onSubmit={submit} noValidate>
            <fieldset disabled={blocked}>
                <section className="oa-panel"><h2>申请信息</h2>
                    <div className="oa-application-fields">
                        <label>报销标题<input required={batch} maxLength={120} placeholder={batch ? '请填写标题' : '选填，默认使用报销类型'} value={values.title} onChange={e => change({ ...values, title: e.target.value })} /></label>
                        <label>报销类型<select value={values.type} onChange={e => change({ ...values, type: e.target.value })}>{types.map(type => <option key={type}>{type}</option>)}</select></label>
                    </div>
                    <label>报销说明<textarea required maxLength={4000} placeholder="必填，请说明报销事由" value={values.note} onChange={e => change({ ...values, note: e.target.value })} /></label>
                </section>
                <section className="oa-panel">
                    <h2>费用与附件</h2>
                    <DraftExpenseTotals draft={session} items={values.items} selected={category}
                        saved={!blocked && !dirty.current} onSelect={(label, indexes) => applyFilter(label, '', indexes)} />
                    {issues.length > 0 && <details className="oa-draft-warnings"><summary>原件核对提示（{issues.length}）</summary>{issues.map((issue, i) => <p key={i}>{issue}</p>)}</details>}
                    {(batch || values.items.length > 1 || category) && <nav className="oa-actions oa-form-filters" aria-label="筛选费用">
                        <button type="button" aria-pressed={!filter && !category} onClick={() => showAll()}>全部 {rows.length}</button>
                        <button type="button" aria-pressed={filter === 'nonstandard'} onClick={() => applyFilter('', 'nonstandard')}>非标凭证</button>
                        <button type="button" aria-pressed={filter === 'review'} onClick={() => applyFilter('', 'review')}>待核对 {pending}</button>
                    </nav>}
                    {visible.length === 0 && <p>当前筛选下没有费用。</p>}
                    {visible.slice(start, start + pageSize).map(({ item, index, problem }) => {
                        const source = candidateOf(item);
                        const payment = ['payment', 'receipt'].includes(item.kind || source?.kind);
                        const dateKey = payment ? 'payment_date' : 'invoice_date';
                        const date = dateKey in item ? item[dateKey] : source?.[dateKey];
                        const extraDate = payment ? 'invoice_date' : 'payment_date';
                        const files = item.attachments.map(file => <ExpenseAttachment key={file.id} file={file} items={values.items} index={index} batch={batch}
                            onApply={patch => changeItem(index, patch)}
                            onRemove={() => changeItem(index, withFiles(item, item.attachments.filter(a => a.id !== file.id)))}
                            onEvidence={action => evidence(file, action, index)}
                            onAssociate={target => evidence(file, 'associate', index, target)} />);
                        return <article className="oa-expense" key={index}>
                            <div className="oa-head">
                                <h3>费用 {index + 1}</h3>
                                {problem && <span className="oa-form-error">{problem}</span>}
                                {values.items.length > 1 && <button type="button" onClick={() => {
                                    if (item.attachments.length && !window.confirm('确认移除这笔费用及其附件关联？')) return;
                                    showAll(currentPage);
                                    change({ ...values, items: values.items.filter((_, i) => i !== index) });
                                }}>删除费用 {index + 1}</button>}
                            </div>
                            {item.evidence_source && <p>凭证来源：第 {item.evidence_source.candidate_id.split('-')[0]} 页 · 凭证 {item.evidence_source.candidate_id.split('-')[1]}</p>}
                            {source?.warnings?.map((warning, i) => <p key={i}>{warning}</p>)}
                            <div className="oa-form-grid">
                                <label>费用说明 {index + 1}<textarea required={batch} placeholder={batch ? '请填写费用说明' : '选填'} value={item.description} onChange={e => changeItem(index, { description: e.target.value })} /></label>
                                <div>
                                    <label>金额 {index + 1}（元）<input required={batch} inputMode="decimal" value={item.amount} onChange={e => changeItem(index, { amount: e.target.value })} /></label>
                                    <label>费用类别 {index + 1}<select value={item.category || ''} onChange={e => { changeItem(index, { category: e.target.value }); }}>
                                        <option value="">自动 · {expenseCategory({ ...item, category: null })}</option>
                                        {categories.map(label => <option key={label}>{label}</option>)}
                                    </select></label>
                                </div>
                                <div>
                                    <label>{payment ? '支付日期' : '开票日期'} {index + 1}（选填）<input type="date" value={date || ''} onChange={e => changeItem(index, { [dateKey]: e.target.value || null })} /></label>
                                    {date && <button type="button" className="oa-clear-date" onClick={() => changeItem(index, { [dateKey]: null })}>清除日期</button>}
                                    {item[extraDate] && <button type="button" className="oa-clear-date" onClick={() => changeItem(index, { [extraDate]: null })}>清除{payment ? '开票' : '支付'}日期 {item[extraDate]}</button>}
                                    <label>凭证类型 {index + 1}<select value={item.voucher_label || source?.voucher_label || ''} onChange={e => {
                                        const label = e.target.value;
                                        const kind = label === '电子发票' ? 'invoice' : label === '微信支付' ? 'payment' : 'receipt';
                                        changeItem(index, { voucher_label: label, kind });
                                    }}>
                                        <option value="" disabled>原始凭证</option>
                                        {voucher_labels.map(label => <option key={label}>{label}</option>)}
                                    </select></label>
                                </div>
                            </div>
                            {files.length > 3 && !item.attachments.some(file => needsReview(file) || isProcessing(file))
                                ? <details><summary>查看本笔附件（{files.length}）</summary>{files}</details> : files}
                            <label className="oa-upload">上传附件 {index + 1}<input type="file" accept="application/pdf,image/jpeg,image/png" disabled={item.attachments.length >= 10} onChange={e => { const file = e.target.files?.[0]; e.target.value = ''; upload(index, file); }} /></label>
                            <small>每次选择一个 PDF、JPG 或 PNG，单个不超过 100 MB，每项最多 10 个。</small>
                        </article>;
                    })}
                    <div className="oa-actions">
                        <button type="button" disabled={values.items.length >= max_items} onClick={() => {
                            showAll(Math.floor(values.items.length / pageSize));
                            change({ ...values, items: [...values.items, emptyItem()] });
                        }}>＋ 添加费用</button>
                        {pageCount > 1 && <>
                            <button type="button" disabled={!currentPage} onClick={() => setPage(currentPage - 1)}>上一页费用</button>
                            <span>第 {currentPage + 1} / {pageCount} 页</span>
                            <button type="button" disabled={currentPage + 1 >= pageCount} onClick={() => setPage(currentPage + 1)}>下一页费用</button>
                        </>}
                    </div>
                </section>
                <section className="oa-panel"><h2>知会人员</h2>
                    <h3>财务（提交时自动知会）</h3>
                    {finance_cc.length ? <div className="oa-checks">
                        {finance_cc.map(person => <label key={person.id}>
                            <input type="checkbox" checked disabled />{person.name}
                        </label>)}
                    </div> : <p>暂无可用财务账号</p>}
                    <h3>追加知会人</h3>
                    {values.cc.filter(id => !financeIds.has(id) && !users.some(user => user.id === id)).map(id =>
                        <label key={id}><input type="checkbox" checked onChange={() => change({ ...values, cc: values.cc.filter(value => value !== id) })} />知会人已失效（编号 {id}），请取消勾选</label>)}
                    <div className="oa-checks">{users.filter(user => !financeIds.has(user.id)).map(user => <label key={user.id}><input type="checkbox" checked={values.cc.includes(user.id)} onChange={e => change({ ...values, cc: e.target.checked ? [...values.cc, user.id] : values.cc.filter(id => id !== user.id) })} />{user.name}</label>)}</div>
                </section>
            </fieldset>
            <footer className="oa-panel oa-form-footer">
                {error && <p role="alert" className="oa-form-error">{error}</p>}
                {conflict && <p>当前输入已保留，请核对后<Link href={`/reimbursements/create?draft=${session.id}`}>重新打开草稿</Link>，不会覆盖另一端的修改。</p>}
                {failedUpload && !conflict && <div className="oa-actions"><span>{failedUpload.file.name} 上传未完成</span><button type="button" disabled={busy} onClick={() => upload(failedUpload.index, failedUpload.file, failedUpload)}>重试上传</button>{!failedUpload.uncertain && <button type="button" disabled={busy} onClick={() => setFailedUpload(null)}>重新选择附件</button>}</div>}
                <strong>合计 ¥{money(total)}</strong>
                <span role="status">{activeUpload ? `正在上传 ${activeUpload}…` : busy ? '正在处理…' : message}</span>
                <div className="oa-actions">
                    <button type="button" disabled={blocked} onClick={() => run(saveDraft)}>保存草稿</button>
                    <button className="oa-primary" disabled={busy || conflict || !!failedUpload} type="submit">{pendingSubmission ? '重试提交' : values.reimbursement_id ? '重新提交' : batch ? '核对并提交' : '提交申请'}</button>
                </div>
            </footer>
        </form>
    </main></Layout>;
}
