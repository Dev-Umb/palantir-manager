import { money } from './shared';

export function amountCents(value) {
    if (!/^(?:0|[1-9]\d{0,6})(\.\d{1,2})?$/.test(value || '')) return null;
    const [whole, fraction = ''] = String(value).split('.');
    const cents = Number(whole) * 100 + Number(fraction.padEnd(2, '0'));
    return cents > 0 ? cents : null;
}

// Match the mini program's display grouping for legacy items without a stored category.
const expenseCategories = [
 ['加油费', /成品油|汽油|柴油|燃油费|车用(?:天然气|乙醇)|加油(?!站)|充电服务|充电费|新能源充电/],
 ['高速过路费', /高速(?:公路)?(?:通行|费)|过路|过桥费|路桥费|通行费|通行服务|\bETC\b/i],
 ['住宿费', /住宿|房费|客房费/],
 ['交通费', /差旅交通费?$|交通费|^(?:航空|高德)$|客运|旅客运输|铁路(?:电子)?(?:客票|车票|票价|退票|改签|乘车)|(?:一等|二等|商务)座|高铁|动车|火车票|机票|飞机票|航空(?:电子客票|运输客票|行程单|旅客|退票|改签|票价)|航空运输电子客票|出租车|网约车|滴滴|高德打车|打车|公交|地铁/],
 ['停车维保费', /停车|洗车|车辆(?:维修|保养|维保)|汽车(?:修理|维修|保养)|修车|维修保养|养车费/],
 ['餐饮招待费', /餐饮|餐费|工作餐|用餐|宴请|招待|烟酒|茶水|礼品|土特产/],
 ['邮寄物流费', /邮寄|邮费|邮政|收派|物流|货物运输|货运|运输服务[*＊]货物|顺丰|快递|寄件|寄标书|快运/],
 ['通信话费', /通信|通讯费|话费|电信服务|流量费|宽带/],
 ['办公打印费', /办公打印|办公用品|文具|印刷|打字|复印|打印|装订|晒图|名片/],
];
const otherCategory = '其他费用';
export const categoryLabels=[...expenseCategories.map(([label])=>label),otherCategory];
export function expenseCategory(item) {
 if (categoryLabels.includes(item.category)) return item.category;
 const firstLine = (item.description || '').split('\n')[0].trim();
 const text = firstLine.split(/(?:[，,；;]\s*)?(?:收款单位|收款方|销售方|购买方|商户名称)[为：:]/)[0].trim();
 if (!text || /(?:有限公司|有限责任公司)$/.test(text) && !/[*＊]/.test(text)) return otherCategory;
 // Prefer explicit charge lines over incidental words in the rest of an invoice note.
 const taxLine = /[*＊]([^*＊\s]+)[*＊]\s*([^\s*＊，,；;]+)/g;
 const match = value => expenseCategories.filter(([, pattern]) => pattern.test(value)).map(([label]) => label);
 const tags = new Set();
 let line;
 while ((line = taxLine.exec(text)) !== null) {
  const [, tag, charge] = line;
  const specific = match(charge);
  for (const label of specific.length ? specific : match(tag)) tags.add(label);
 }
 const matches = tags.size ? [...tags] : match(text);
 if (matches.length) return matches.length === 1 ? matches[0] : otherCategory;
 const source = item.evidence_source;
 if (!source) return otherCategory;
 const file = (item.attachments || []).find(f => f.id === source.upload_id);
 const candidate = item.recognized_expense || file?.evidence_result?.items?.find(c => c.id === source.candidate_id);
 if (firstLine !== (candidate?.description || '').split('\n')[0].trim()) return otherCategory;
 return ({'加油费':'加油费','高速费':'高速过路费','住宿费':'住宿费','话费':'通信话费','客户招待':'餐饮招待费'})[candidate.type] || otherCategory;
}

export function expenseGroups(items, pdfs = []) {
    const assigned = new Map();
    for (const pdf of pdfs) {
        if (categoryLabels.includes(pdf.category)) {
            for (const index of pdf.rows) assigned.set(index, pdf.category);
        }
    }
    const groups = new Map();
    items.forEach((item, index) => {
        const category = assigned.get(index) || expenseCategory(item);
        const group = groups.get(category) || { category, rows: [], total: 0, files: new Set() };
        group.rows.push(index);
        group.total += amountCents(item.amount) ?? item.cents ?? 0;
        for (const file of item.attachments) group.files.add(file.id);
        groups.set(category, group);
    });
    return categoryLabels.filter(label => groups.has(label)).map(label => groups.get(label));
}

export function ExpenseTotals({ items, selected, onSelect }) {
    return <div className="oa-expense-totals" aria-label="费用分类汇总">
        {expenseGroups(items).map(({ category: label, rows, total, files }) => {
            const content = <>{label} <strong>¥{money(total)}</strong><small>{rows.length} 笔 · {files.size} 份凭证</small></>;
            return onSelect
                ? <button type="button" key={label} aria-pressed={selected === label} onClick={() => onSelect(selected === label ? '' : label)}>{content}</button>
                : <div key={label}>{content}</div>;
        })}
    </div>;
}
