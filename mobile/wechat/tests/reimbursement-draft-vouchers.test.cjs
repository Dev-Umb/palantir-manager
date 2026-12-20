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

async function setup(source=draft) {
 let page,epoch=1,next=0;
 const calls=[],actions=[],timers=new Map(),clears=[],uploads=[];
 const api={
  epoch:()=>epoch,onClear(fn){clears.push(fn);return ()=>{};},
  async request(path,method,data) {
   calls.push({path,method,data});
   if (path.endsWith('/options')) return {types:['差旅交通'],capabilities:{submit:true},users:[]};
   if (path==='/reimbursements/drafts') return {records:{data:[]}};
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
 const util={attach(){},unload(){},requireLogin:()=>true,run(p,fn){p.loaded=fn().then(result=>p.setData(result));}};
 const dependencies={'../../services/api':api,'../../services/attachments':attachments,'../../utils/page':util};
 for(const file of ['common','draft-vouchers','form']) {
  const module={exports:{}};
  vm.runInNewContext(read(file+'.js'),{
   Page:value=>{page=value;},console,wx:{showToast(){}},module,require:key=>dependencies[key],
   setTimeout(fn,ms){timers.set(++next,{fn,ms});return next;},clearTimeout(key){timers.delete(key);}
  });
  dependencies['./'+file]=module.exports;
 }
 page.setData=(patch,callback)=>{Object.assign(page.data,patch);callback?.();};
 page.onLoad(source?{draft:source.id}:{});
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
