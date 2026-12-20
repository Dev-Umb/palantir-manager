import { ChevronDown, Download, Eye } from 'lucide-react';
import { useState } from 'react';
import { ExpenseMetadata } from './ExpenseMetadata';
import { expenseGroups, ExpenseTotals } from './ExpenseTotals';
import { money } from './shared';

function ExpenseLine({ item, index, grouped = false, preview, download, busy }) {
    return <article className="oa-expense">
        <div className="oa-head">
            <strong className="oa-note">{index + 1}. {item.description || '未填写费用说明'}</strong>
            <b>{grouped && item.cents == null ? '金额未填' : `¥${money(item.cents)}`}</b>
        </div>
        <ExpenseMetadata item={item} />
        {item.attachments.map((file) => <div className="oa-file" key={file.id}>
            <span>{file.name}<small>{file.mime === 'application/pdf' ? 'PDF' : '图片'} · {(file.size / 1024).toFixed(1)} KB</small></span>
            <button aria-label={`预览 ${file.name}`} onClick={() => preview({ ...file, grouped })}><Eye size={17} /></button>
            <button disabled={busy} aria-label={`下载 ${file.name}`} onClick={() => download(file.download_url, file.name)}><Download size={17} /></button>
        </div>)}
    </article>;
}

function VoucherGroup({ group, pdf, items, actions }) {
    const { category, files, total, rows } = group;
    const [open, setOpen] = useState(!pdf);
    const ready = pdf?.status === 'ready' && pdf.preview_url && pdf.download_url;
    const unpriced = rows.every(index => items[index].cents == null);
    const label = open ? '收起明细' : '明细与原件';

    return <section aria-label={category} className="oa-voucher-group">
        <div className="oa-voucher-row">
            <div className="oa-voucher-title">
                {pdf && <span className="oa-pdf-icon" aria-hidden="true">PDF</span>}
                <div><strong>{category}</strong><small>{rows.length} 笔 · {files.size} 份原件{ready && ` · ${pdf.page_count} 页`}</small></div>
            </div>
            <strong className="oa-voucher-amount">{unpriced ? '金额未填' : `¥${money(total)}`}</strong>
            <div className="oa-voucher-actions">
                {ready ? <>
                    <button className="oa-voucher-preview" aria-label={`预览${category}合并 PDF`}
                        onClick={() => actions.preview({ ...pdf, mime: 'application/pdf', merged: true })}>
                        <Eye size={16} />预览合并 PDF
                    </button>
                    <button disabled={actions.busy} aria-label={`下载${category}合并 PDF`}
                        onClick={() => actions.download(pdf.download_url, pdf.name, pdf.size)}>
                        <Download size={16} />下载 PDF
                    </button>
                </> : <span aria-live="polite" className={pdf?.status === 'failed' ? 'oa-voucher-failed' : undefined}>
                    {pdf?.status === 'pending' ? '正在合并，完成后自动更新' : files.size ? '合并失败，请查看原件' : '未附凭证'}
                </span>}
                <button className="oa-voucher-toggle" aria-label={`${category} · ${label}`} aria-expanded={open}
                    onClick={() => setOpen(!open)}>{label}<ChevronDown size={16} /></button>
            </div>
        </div>
        {open && <div className="oa-voucher-lines">{rows.map(index =>
            <ExpenseLine key={index} item={items[index]} index={index} grouped {...actions} />
        )}</div>}
    </section>;
}

export function ExpenseDetails({ record, showVouchers, ...actions }) {
    const { items, voucher_pdfs: pdfs } = record;
    const zip = () => actions.download(record.zip_url, `BX-${record.reimbursement_id}-V${record.number}-发票.zip`);
    if (!showVouchers || !pdfs?.length) {
        return <>
            <ExpenseTotals items={items} />
            <button disabled={actions.busy} onClick={zip}>一键下载全部发票</button>
            {items.map((item, index) => <ExpenseLine key={index} item={item} index={index} {...actions} />)}
        </>;
    }
    const groups = expenseGroups(items, pdfs);
    return <div className="oa-vouchers" aria-label="费用分类汇总">
        <div className="oa-voucher-bar">
            {groups.length} 类费用 · {items.length} 笔明细
            <button disabled={actions.busy} onClick={zip}><Download size={16} />一键下载全部发票（ZIP）</button>
        </div>
        {groups.map(group => <VoucherGroup key={group.category} group={group} items={items} actions={actions}
            pdf={pdfs.find(pdf => pdf.category === group.category && pdf.original_count === group.files.size)} />)}
    </div>;
}
