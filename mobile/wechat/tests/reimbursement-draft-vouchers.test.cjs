const test = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const vm = require('node:vm');
const path = require('node:path');
const read = file => fs.readFileSync(path.join(__dirname,'../pages/reimbursements',file),'utf8');
const url = '/reimbursements/drafts/d1/voucher-pdfs';
const fuel = {category:'加油费',rows:[0],original_count:1,page_count:3,status:'ready',name:'报销草稿-加油费.pdf',size:1577,
 preview_url:url+'/p1?revision=2&inline=1',download_url:url+'/p1?revision=2'};
const hotel = {category:'住宿费',rows:[1],original_count:1,status:'failed'};
const event = action => ({currentTarget:{dataset:{category:'加油费',action}}});
const draft = {
 id:'d1',revision:2,voucher_pdfs_url:url,payload:{
  title:'外勤',type:'差旅交通',note:'核对',cc:[],items:[
   {description:'汽油',amount:'16.20',attachments:[{id:'one',name:'加油.pdf'}]},
   {description:'住宿费',amount:'80.00',attachments:[{id:'two',name:'住宿.jpg'}]}
  ]
 }
};

async function setup(source=draft,previous,entry) {
 let page,epoch=1,next=0;
 const calls=[],actions=[],timers=new Map(),clears=[],uploads=[];
 const api={
  epoch:()=>epoch,onClear(fn){clears.push(fn);return ()=>{};},
  async request(path,method,data) {
   calls.push({path,method,data});
   if (path.endsWith('/options')) return {types:['差旅交通'],capabilities:{submit:true},users:[]};
   if (path==='/reimbursements/drafts' && method==='POST') return {draft:{id:data.id,revision:1}};
   if (path==='/reimbursements/drafts') return {records:{data:[]}};
   if (previous && path==='/reimbursements/versions/'+previous.id) return {record:structuredClone(previous)};
   if (path==='/reimbursements' && method==='POST') return {record:{id:42}};
   if (method==='PUT') return {draft:{revision:data.revision+1,voucher_pdfs_url:url}};
   if (path===url) return api.result(data);
   return {draft:structuredClone(source)};
  },
  result:({revision})=>({revision,voucher_pdfs:[fuel,hotel]}),
  async upload(path,file,fields) {
   uploads.push({path,file,fields});
   return {draft:{revision:2,voucher_pdfs_url:url},file:{id:'one',name:'新凭证.jpg',mime:'image/jpeg'}};
  }
 };
 const attachments={
  async open(file,options){actions.push({file,options,action:'preview'});},
  async exportPdf(file,options){actions.push({file,options,action:'download'});}
 };
 const util={attach(){},unload(){},redirect:url=>actions.push({action:'redirect',url}),requireLogin:()=>true,run(p,fn){p.loaded=fn().then(result=>p.setData(result));}};
 const dependencies={'../../services/api':api,'../../services/attachments':attachments,'../../utils/page':util};
 for(const file of ['common','draft-vouchers','form']) {
  const module={exports:{}};
  vm.runInNewContext(read(file+'.js'),{
   Page:value=>{page=value;},console,wx:{showToast(){},redirectTo(){}},module,require:key=>dependencies[key],
   setTimeout(fn,ms){timers.set(++next,{fn,ms});return next;},clearTimeout(key){timers.delete(key);}
  });
  dependencies['./'+file]=module.exports;
 }
 page.setData=(patch,callback)=>{
  for(const [path,value] of Object.entries(patch)){
   const [key,field]=path.split('.');
   if(field)page.data[key][field]=value;
   else page.data[key]=value;
  }
  callback?.();
 };
 page.onLoad(entry || (source?{draft:source.id}:previous?{id:previous.id}:{}));
 page.onShow();
 await page.loaded;
 function run(ms) {
  const task=[...timers].find(([,task])=>task.ms===ms);
  assert.ok(task,'expected timer '+ms+' got '+[...timers.values()].map(t=>t.ms));
  timers.delete(task[0]);
  return task[1].fn();
 }
 return {page,api,calls,actions,timers,run,uploads,logout(){epoch++;clears.forEach(fn=>fn());}};
}

test('manual, batch and station drafts can open the current group and export without changing review or submitting',async()=>{
 for(const meta of [{},{batch_id:'batch'},{batch_id:'batch',batch_source:'invoice_station'}]){
  const {page,calls,actions,run,timers}=await setup({...draft,...meta});
  assert.equal(page.data.withdrawal,false);
  const before=JSON.stringify(page.draftPayload());
  await run(450);
  const info=page.data.draftVouchers;
  assert.equal(info.byCategory.加油费.pages,3);
  assert.equal(info.byCategory.住宿费.status,'failed');
  assert.equal(info.unreviewed.length,0);
  assert.equal(calls.at(-1).path,url);
  assert.equal(calls.at(-1).data.revision,2);
  assert.equal(calls.at(-1).method,'POST');
  await page.draftVoucher(event('preview'));
  await page.draftVoucher(event('download'));
  await page.draftVoucher({currentTarget:{dataset:{category:'住宿费',action:'download'}}});
  assert.equal(actions.length,2);
  assert.equal(actions[0].file.content_url,fuel.preview_url);
  assert.equal(actions[0].options.showMenu,true);
  assert.equal(actions[1].file.content_url,fuel.download_url);
  assert.equal(actions[1].file.size,fuel.size);
  assert.ok(actions.every(a=>a.options.voucher && a.options.isCurrent()));
  assert.equal(page.data.total,'96.20');
  assert.equal(JSON.stringify(page.draftPayload()),before);
  page.retryDraftVouchers();
  await run(450);
  assert.equal(calls.at(-1).data.retry_failed,true);
  assert.equal(calls.some(c=>c.path==='/reimbursements'),false);
  page.onUnload();
  assert.equal(timers.size,0);
 }
 const form=read('form.wxml');
 assert.doesNotMatch(form,/草稿合并凭证|box draft-pdfs/);
 assert.equal((form.match(/class="box review-summary"/g)||[]).length,1);
 const summary=form.split('class="box review-summary"')[1].split('class="batch-expense-actions"')[0];
 assert.match(summary,/draftVouchers\.byCategory\[group\.description\]/);
 assert.ok(summary.indexOf('is="draftPdfActions"')>summary.indexOf('class="category-toggle"'));
 assert.ok(summary.indexOf('is="draftPdfActions"')<summary.indexOf('class="category-body"'));
 for(const action of ['download','preview'])assert.ok(read('form.wxml').includes('data-action="'+action+'"'));
});

const withdrawal={id:41,status:'withdrawn',can_resubmit:true,reimbursement_id:8,number:3};
const tap=dataset=>({currentTarget:{dataset}});
const field=(key,value,i)=>({...tap({key,i}),detail:{value}});

test('a withdrawn draft keeps grouped editing available when one category PDF fails and submits the saved revision',async()=>{
 const items=['290.00','290.00','214.00',...Array(10).fill('600.00'),'464.38'].map((amount,index)=>({
  description:index<3?'铁路客票':'业务费用',amount,kind:'invoice',invoice_date:'2026-12-14',
  evidence_source:{upload_id:'file'+index,candidate_id:'1-1'},
  attachments:[{id:'file'+index,name:index+'.pdf',evidence_status:index?'completed':'reviewed'}]
 }));
 const source={...draft,batch_id:null,source_version_id:41,payload:{...draft.payload,reimbursement_id:8,expected_version:3,items}};
 const {page,api,calls,run,actions}=await setup(source,withdrawal);
 api.result=({revision})=>({revision,voucher_pdfs:[
  {category:'交通费',rows:[0,1,2],original_count:3,status:'failed'},
  {...fuel,category:'其他费用',rows:items.slice(3).map((_,i)=>i+3),original_count:11,page_count:15}
 ]});
 await run(450);
 assert.equal(page.data.withdrawal,true);
 assert.equal(page.data.batchId,null);
 assert.equal(page.data.draftVouchers.byCategory.交通费.status,'failed');
 assert.equal(page.data.draftVouchers.byCategory.其他费用.pages,15);
 assert.equal(page.data.total,'7258.38');
 assert.equal(page.data.expenseGroups[0].total,'794.00');
 assert.equal(page.data.expenseGroups[0].open,false);
 page.toggleGroup(tap({category:'交通费'}));
 const i=page.data.expenseGroups[0].rows[1];
 await page.previewRow(tap({i}));
 assert.equal(actions[0].file.content_url,'/reimbursements/uploads/file1/preview');
 page.editExpense(tap({i}));
 page.editorField(field('amount','0'));
 page.saveExpense();
 assert.ok(page.data.expenseEditor.error);
 assert.equal(page.data.total,'7258.38');
 page.editorField(field('amount','290.01'));
 page.editorField(field('description','铁路客票返程'));
 page.editorField(field('date','2026-12-23'));
 page.saveExpense();
 assert.equal(page.data.expenseGroups[0].open,true);
 assert.equal(page.data.expenseGroups[0].total,'794.01');
 assert.equal(page.data.total,'7258.39');
 assert.equal(page.data.rowViews[1].amount,'290.01');
 assert.deepEqual(Object.keys(page.data.draftVouchers.byCategory),[]);
 await page.submit();
 const writes=calls.filter(call=>call.method && call.path!==url);
 assert.deepEqual(writes.map(c=>[c.method,c.path]),[['PUT','/reimbursements/drafts/d1'],['POST','/reimbursements']]);
 const [{data:saved},{data:sent}]=writes;
 assert.equal(saved.revision,2);
 assert.equal(sent.draft_revision,3);
 assert.equal(sent.draft_id,'d1');
 assert.equal(sent.manual_submission,true);
 assert.equal(sent.batch_review_confirmed,undefined);
 for(const payload of [saved.payload,sent]){
  assert.equal(payload.reimbursement_id,8);
  assert.equal(payload.expected_version,3);
  assert.equal(payload.items[0].amount,'290.00');
  assert.equal(payload.items[1].amount,'290.01');
  assert.equal(payload.items[1].description,'铁路客票返程');
  assert.equal(payload.items[1].invoice_date,'2026-12-23');
  assert.equal(payload.items[1].category,undefined);
  assert.deepEqual(Array.from(payload.items,row=>row.attachments[0]),items.map(row=>row.attachments[0].id));
  assert.deepEqual(payload.items[1].evidence_source,items[1].evidence_source);
 }
 page.onUnload();
 const form=read('form.wxml');
 assert.ok(form.includes('wx:if="{{batchId || withdrawal || draftVouchers}}" class="box review-summary"'));
 assert.ok(form.includes('wx:if="{{batchId || withdrawal}}" class="category-toggle"'));
 assert.ok(form.includes('wx:if="{{(batchId || withdrawal) && group.open}}" class="category-body"'));
 assert.ok(form.includes('is="reviewExpense" data="{{row:rowViews[idx],batchId}}"'));
 assert.ok(form.includes('wx:if="{{batchId && row.files.length===1}}" is="deleteInvoice"'));
 const styles=read('form.wxss');
 assert.match(styles,/\.draft-pdf-row \.text-button\{[^}]*width:auto/);
 assert.match(styles,/\.draft-pdf-row \.draft-pdf-meta\{[^}]*white-space:nowrap/);
});

test('withdrawn version editing preserves optional fields, payment dates and evidence checks without a draft PDF',async()=>{
 const previous={...withdrawal,...draft.payload,total_cents:1020,items:[
  {amount:10.2,cents:1020,description:'',attachments:[]},
  {amount:null,cents:null,description:'',kind:'payment',payment_date:'2026-12-20',attachments:[{id:'payment',name:'付款.jpg'}]}
 ]};
 const {page,calls}=await setup(null,previous);
 assert.equal(page.data.draftVouchers,null);
 assert.equal(page.data.withdrawal,true);
 assert.equal(page.data.items[0].amount,'10.2');
 page.editExpense(tap({i:0}));
 page.editorField(field('amount','10.21'));
 page.saveExpense();
 assert.equal(page.data.expenseGroups[0].total,'10.21');
 page.filterExpenses(tap({filter:'nonstandard'}));
 page.editExpense(tap({i:page.data.nonstandardRows[0].rowIndex}));
 assert.equal(page.data.expenseEditor.date,'2026-12-20');
 page.editorField(field('date','2026-12-21'));
 page.saveExpense();
 assert.equal(page.data.expenseEditor,null);
 assert.equal(page.data.total,'10.21');
 const file=page.data.items[1].attachments[0];
 file.evidence_status='attention';
 page.refreshAttachments();
 await page.submit();
 assert.match(page.data.error,/红点附件/);
 assert.equal(calls.some(c=>c.method),false);
 file.evidence_status='reviewed';
 page.refreshAttachments();
 await page.submit();
 const sent=calls.at(-1).data;
 assert.equal(sent.expected_version,3);
 assert.equal(sent.draft_id,page.draftId);
 assert.equal(sent.draft_revision,1);
 assert.equal(sent.items[0].description,'');
 assert.equal(sent.items[0].amount,'10.21');
 assert.equal(sent.items[1].amount,'');
 assert.equal(sent.items[1].payment_date,'2026-12-21');
 assert.equal(sent.items[1].invoice_date,null);
 page.onUnload();
 const rejected=await setup(null,{...previous,status:'rejected'});
 assert.equal(rejected.page.data.withdrawal,false);
 rejected.page.onUnload();
 assert.equal(rejected.calls.some(c=>c.method),false);
});

test('opening, cancelling and leaving a withdrawn version do not create a draft, edits use one revision sequence',async()=>{
 const previous={...withdrawal,...draft.payload,total_cents:9620};
 const {page,api,calls,run,timers}=await setup(null,previous);
 page.editExpense(tap({i:1}));
 page.editorField(field('amount','85.10'));
 page.closeExpense();
 page.onHide();
 page.onShow();
 assert.equal(timers.size,0);
 assert.equal(calls.some(c=>c.method),false);
 assert.equal(page.data.total,'96.20');
 const request=api.request;
 let release;
 api.request=async(path,method,data)=>{
  const result=await request(path,method,data);
  if(path==='/reimbursements/drafts' && method==='POST')await new Promise(resolve=>{release=resolve;});
  return result;
 };
 page.editExpense(tap({i:1}));
 page.editorField(field('amount','83.21'));
 page.saveExpense();
 const saving=run(1200);
 await Promise.resolve();
 assert.equal(page.data.draftStatus,'保存中…');
 page.itemInput(field('amount','83.22',1));
 const submitting=page.submit();
 release();
 await Promise.all([saving,submitting]);
 const writes=calls.filter(c=>c.method);
 assert.deepEqual(writes.map(c=>c.method),['POST','PUT','POST']);
 const [create,update,submit]=writes;
 assert.equal(create.path,'/reimbursements/drafts');
 assert.equal(create.data.revision,0);
 assert.equal(create.data.payload.items[1].amount,'83.21');
 assert.equal(create.data.payload.reimbursement_id,8);
 assert.equal(create.data.payload.expected_version,3);
 assert.equal(update.path,'/reimbursements/drafts/'+create.data.id);
 assert.equal(update.data.revision,1);
 assert.equal(update.data.payload.items[1].amount,'83.22');
 assert.equal(submit.path,'/reimbursements');
 assert.equal(submit.data.draft_id,create.data.id);
 assert.equal(submit.data.draft_revision,2);
 assert.equal(submit.data.items[1].amount,'83.22');
 page.onUnload();
});

test('a conflict creating the first withdrawal draft keeps local changes and reloads from the source version',async()=>{
 const {page,api,calls,actions}=await setup(null,{...withdrawal,...draft.payload,total_cents:9620});
 const request=api.request;
 api.request=async(...args)=>{
  await request(...args);
  throw Object.assign(Error('已有草稿'),{status:409});
 };
 page.itemInput(field('amount','83.22',1));
 await assert.rejects(page.flushDraft(),/已有草稿/);
 assert.equal(page.data.draftConflict,true);
 assert.equal(page.data.items[1].amount,'83.22');
 await page.submit();
 assert.equal(calls.filter(c=>c.method).length,1);
 page.reloadDraft();
 assert.equal(actions[0].url,'/pages/reimbursements/form?id=41');
 page.onUnload();
});

test('a version link uses the saved withdrawal draft and uploading first keeps the same draft ID',async()=>{
 const previous={...withdrawal,...draft.payload,total_cents:9620};
 const saved={...draft,source_version_id:41,payload:{...draft.payload,reimbursement_id:8,expected_version:3,note:'已保存的修改'}};
 const resume=await setup(saved,{...previous,withdrawal_draft_id:'d1'},{id:41});
 assert.equal(resume.page.data.note,'已保存的修改');
 assert.equal(resume.page.draftRevision,2);
 resume.page.itemInput(field('amount','85.01',1));
 await resume.page.flushDraft();
 assert.deepEqual(resume.calls.filter(c=>c.method).map(c=>c.method),['PUT']);
 resume.page.onUnload();
 const {page,uploads,calls}=await setup(null,previous);
 await page.upload(1,{name:'补充.jpg',path:'tmp/image',size:80});
 const context=JSON.parse(uploads[0].fields.draft_context);
 assert.equal(context.revision,0);
 assert.equal(context.id,page.draftId);
 assert.equal(context.payload.expected_version,3);
 page.itemInput(field('amount','83.21',1));
 await page.flushDraft();
 assert.deepEqual(calls.filter(c=>c.method).map(c=>c.method),['PUT']);
 assert.equal(calls.at(-1).path,'/reimbursements/drafts/'+context.id);
 page.onUnload();
});

test('stale PDF actions disappear on edits, return after save, and polls stop on hide or account switch',async()=>{
 const {page,api,actions,run,timers,logout}=await setup();
 await run(450);
 await page.draftVoucher(event('preview'));
 page.itemInput({currentTarget:{dataset:{i:0,key:'amount'}},detail:{value:'65.00'}});
 assert.equal(Object.keys(page.data.draftVouchers.byCategory).length,0);
 assert.equal(actions[0].options.isCurrent(),false);
 await page.draftVoucher(event('download'));
 assert.equal(actions.length,1);
 await page.flushDraft();
 assert.equal(page.draftRevision,3);
 api.result=()=>({revision:3,voucher_pdfs:[{...fuel,status:'pending'},hotel]});
 await run(450);
 assert.equal(page.data.draftVouchers.byCategory.加油费.status,'pending');
 api.result=()=>({revision:3,voucher_pdfs:[{...fuel,download_url:'new-file',page_count:4},hotel]});
 await run(2500);
 assert.equal(page.data.draftVouchers.byCategory.加油费.pages,4);
 await page.draftVoucher(event('download'));
 assert.equal(actions[1].file.content_url,'new-file');
 page.onHide();
 assert.equal(timers.size,0);
 assert.equal(actions[1].options.isCurrent(),false);
 page.onShow();
 let done;
 api.result=()=>new Promise(resolve=>{done=resolve;});
 const late=run(450);
 logout();
 done({revision:3,voucher_pdfs:[fuel]});
 await late;
 assert.equal(page.data.draftVouchers,null);
 assert.equal(timers.size,0);
});

test('an image-only first receipt creates a draft, uses its saved revision and retains the individual file',async()=>{
 const {page,api,run,uploads}=await setup(null);
 page.itemInput({currentTarget:{dataset:{i:0,key:'description'}},detail:{value:'汽油'}});
 await page.upload(0,{name:'拍照.jpg',path:'temp/photo',size:80});
 assert.equal(JSON.parse(uploads[0].fields.draft_context).revision,0);
 assert.equal(page.data.items[0].attachments[0].id,'one');
 await page.flushDraft();
 api.result=({revision})=>({revision,voucher_pdfs:[fuel]});
 await run(450);
 assert.equal(page.data.draftVouchers.byCategory.加油费.pages,3);
 assert.equal(page.data.attachmentCards[0].id,'one');
 page.onUnload();
});

test('a stale reply and a denied refresh do not unlock actions or erase draft fields',async()=>{
 const {page,api,run,actions}=await setup();
 api.result=()=>({revision:1,voucher_pdfs:[fuel]});
 await run(450);
 assert.equal(page.data.draftVouchers.retry,true);
 api.result=()=>{throw Error('草稿已更新');};
 page.retryDraftVouchers();
 await run(450);
 assert.equal(page.data.draftVouchers.hint,'草稿已更新');
 await page.draftVoucher(event('preview'));
 assert.equal(actions.length,0);
 assert.equal(page.data.note,'核对');
 page.onUnload();
});

test('one expense card keeps amount, unfolding, nonstandard filters and PDF actions independent',async()=>{
 const {page,run,actions}=await setup({...draft,batch_id:'b',batch_source:'invoice_station'});
 await run(450);
 const toggle={currentTarget:{dataset:{category:'加油费'}}};
 assert.equal(page.data.expenseGroups[0].open,false);
 assert.equal(page.data.expenseGroups[0].total,'16.20');
 await page.draftVoucher(event('preview'));
 assert.equal(page.data.expenseGroups[0].open,false);
 page.toggleGroup(toggle);
 assert.equal(page.data.expenseGroups[0].open,true);
 assert.equal(page.data.draftVouchers.byCategory.加油费.pages,3);
 page.filterExpenses({currentTarget:{dataset:{filter:'nonstandard'}}});
 assert.equal(page.data.nonstandardOnly,true);
 page.filterExpenses({currentTarget:{dataset:{filter:'all'}}});
 await page.draftVoucher(event('download'));
 assert.equal(actions.length,2);
 assert.equal(page.data.expenseGroups[0].open,true);
 page.onUnload();
});

test('pending review originals are accessible in the same summary without double counting reviewed amounts',async()=>{
 const sample=structuredClone(draft);
 sample.batch_id='batch';
 sample.payload.items[1].attachments[0].evidence_status='attention';
 const {page,run}=await setup(sample);
 await run(450);
 assert.equal(page.data.expenseGroups.length,1);
 assert.equal(page.data.expenseGroups[0].total,'16.20');
 assert.equal(page.data.draftVouchers.unreviewed.length,1);
 assert.equal(page.data.draftVouchers.unreviewed[0].category,'住宿费');
 assert.equal(page.data.reviewRows.length,1);
 assert.equal(page.data.groupedCount,1);
 page.data.items[1].attachments[0].evidence_status='reviewed';
 page.refreshAttachments();
 assert.equal(page.data.groupedCount,2);
 assert.equal(page.data.draftVouchers.unreviewed.length,0);
 assert.equal(page.data.draftVouchers.byCategory.住宿费.status,'failed');
 page.onUnload();
});
