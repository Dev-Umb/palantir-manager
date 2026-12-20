const api = require('../../services/api');
const attachments = require('../../services/attachments');
const oa = require('./common');

module.exports = function draftVouchers(page, url) {
 let token = 0, timer, revision, files = [], opening = false;
 const visible = () => page.ready && page.allowed && !page.hidden && !page.closed && page.epoch === api.epoch();
 function saved() {
  return visible() && !page.pending && !page.data.draftConflict && !page.data.uploading &&
   !page.data.busy && !page.data.loading && !page.saveRequest && page.draftRevision &&
   page.savedPayload === JSON.stringify(page.draftPayload());
 }
 function stop() {
  token++;
  clearTimeout(timer);
  revision = null;
  opening = false;
  files = [];
 }
 function sync(retry = false) {
  if (!visible() || !page.data.items.some(item => item.attachments.some(file => file.id))) {
   stop();
   if (!page.closed && page.data.draftVouchers) page.setData({draftVouchers:null});
   return;
  }
  if (!saved()) {
   stop();
   const hint = page.data.draftConflict ? '草稿已在其他页面更新，请重新打开。' : '保存后将自动更新合并 PDF。';
   if (page.data.draftVouchers?.hint !== hint) page.setData({draftVouchers:{hint,byCategory:{},unreviewed:[]}});
   return;
  }
  if (!retry && revision === page.draftRevision) return;
  stop();
  revision = page.draftRevision;
  const sequence = token;
  page.setData({draftVouchers:{hint:'正在准备合并 PDF…',byCategory:{},unreviewed:[]}});
  timer = setTimeout(() => refresh(sequence, retry, 2500), 450);
 }
 function unreviewedGroups(groups) {
  const shown = new Set(page.data.expenseGroups.map(group => group.description));
  return groups.filter(group => !shown.has(group.category));
 }
 function regroup() {
  const state = page.data.draftVouchers;
  if (!state?.byCategory) return;
  const unreviewed = unreviewedGroups(Object.values(state.byCategory));
  if (unreviewed.length !== state.unreviewed.length || unreviewed.some((pdf,i) => pdf.category !== state.unreviewed[i].category)) {
   page.setData({draftVouchers:{...state,unreviewed}});
  }
 }
 function current(sequence) {
  return sequence === token && revision === page.draftRevision && saved();
 }
 async function refresh(sequence, retry, delay) {
  if (!current(sequence)) return;
  try {
   const result = await api.request(url,'POST',{revision,retry_failed:retry});
   if (!current(sequence)) return;
   if (result.revision !== revision || !Array.isArray(result.voucher_pdfs)) throw Error('草稿已变化，请重新打开');
   const summary = oa.expenseSummary(page.data.items,result.voucher_pdfs);
   files = summary.groups.filter(group => group.pdf).map(group => group.pdf);
   const groups = files.map(pdf => ({
    category:pdf.category, count:pdf.rows.length, originalCount:pdf.original_count, pages:pdf.page_count || 0,
    status:pdf.status === 'ready' && pdf.preview_url && pdf.download_url ? 'ready' : pdf.status === 'pending' ? 'pending' : 'failed'
   }));
   if (!groups.length) throw Error('凭证已变化，请重新打开草稿');
   const byCategory = Object.fromEntries(groups.map(group => [group.category,group]));
   const unreviewed = unreviewedGroups(groups);
   page.setData({draftVouchers:{byCategory,unreviewed}});
   const pending = groups.some(group => group.status === 'pending');
   const expires = Math.min(...files.map(pdf => pdf.expires_in || 7200),7200) * 1000;
   if (pending || groups.some(group => group.status === 'ready')) {
    timer = setTimeout(() => refresh(sequence,false,Math.min(delay + 2000,15000)),pending ? Math.min(delay,expires) : expires);
   }
  } catch (error) {
   if (!current(sequence)) return;
   files = [];
   page.setData({draftVouchers:{hint:error.message || '合并凭证暂不可用，请查看原件。',byCategory:{},unreviewed:[],retry:true}});
  }
 }
 async function open({category,action}) {
  const sequence = token;
  if (opening || !current(sequence) || !['preview','download'].includes(action)) return;
  const pdf = files.find(file => file.category === category);
  if (!pdf || pdf.status !== 'ready' || !pdf.preview_url || !pdf.download_url) return;
  const isCurrent = () => current(sequence) && files.some(file => file.download_url === pdf.download_url);
  const file = {name:pdf.name,kind:'pdf',mime:'application/pdf',size:pdf.size,
   content_url:action === 'preview' ? pdf.preview_url : pdf.download_url};
  opening = true;
  try {
   if (action === 'preview') await attachments.open(file,{showMenu:true,isCurrent,voucher:true});
   else await attachments.exportPdf(file,{isCurrent,voucher:true});
  } catch (error) {
   if (isCurrent()) {
    wx.showToast({title:error.message || '合并件暂不可用，请查看原件',icon:'none'});
    stop();
    sync();
   }
  } finally {
   if (token === sequence) opening = false;
  }
 }
 return {sync,stop,open,regroup};
};
