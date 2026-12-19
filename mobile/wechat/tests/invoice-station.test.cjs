const test = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const vm = require('node:vm');
const read = file => fs.readFileSync(path.join(__dirname,'../pages/reimbursements',file),'utf8');
const base = '/reimbursements/invoice-station';
const event = (id,field,value,index=0) => ({currentTarget:{dataset:{id,field,index}},detail:{value}});
const invoice = (id,values={}) => ({
 id,revision:0,original_name:id+'.pdf',mime:'application/pdf',month:'2026-12',reimbursement_status:'available',
 recognition_status:'recognized',summary:'交通费',category:'交通费',voucher_label:'电子发票',amount_cents:1250,
 occurred_on:'2026-12-15',item_count:1,issues:[],...values
});

function setup(rows=[],page='station'){
 let epoch=1,p;
 const calls=[],visits=[],previews=[],timers=new Map(),clears=new Set(),modals=[];
 const wx={showToast(){},showModal:o=>modals.push(o)};
 const api={
  epoch:()=>epoch,onClear:fn=>{clears.add(fn);return ()=>clears.delete(fn);},
  query:o=>new URLSearchParams(o).toString(),
  async request(url,method='GET',data){
   calls.push({url,method,data});
   if(url==='/reimbursements/options')return {capabilities:{submit:true},batch_enabled:true,invoice_station_enabled:true,station_available:3,station_processing:1,station_available_cents:2500};
   if(url===base+'/drafts')return {draft_id:'draft-1'};
   if(method==='PUT'){
    const row=rows.find(r=>url===base+'/'+r.id);
    const lines=data.items||[data];
    Object.assign(row,{is_manually_edited:true,revision:row.revision+1,recognition_status:'recognized',manual_items:lines,
     summary:lines[0].summary,amount_cents:lines.reduce((s,r)=>s+Math.round(r.amount*100),0)});
    return {item:row};
   }
   if(method==='POST')return {};
   return {
    summary:{available_count:rows.length,available_cents:rows.reduce((s,r)=>s+(r.amount_cents||0),0),
     processing_count:rows.filter(r=>['queued','processing'].includes(r.recognition_status)).length,in_progress_count:0,reimbursed_count:0},
    records:{data:rows,total:rows.length,current_page:1,last_page:1},months:['2026-12'],categories:[{name:'交通费',count:1}],
    voucher_labels:['电子发票','微信支付'],attention_count:rows.filter(r=>r.recognition_status==='failed').length
   };
  },
 };
 const mod={exports:{}};
 vm.runInNewContext(read('common.js'),{module:mod,require:()=>api,wx});
 const u={requireLogin:()=>true,navigate:url=>visits.push(url)};
 const attachments={open:async(file,options)=>previews.push({file,options})};
 vm.runInNewContext(read(page+'.js'),{
  Page:d=>p=d,require:n=>n==='./common'?mod.exports:n.endsWith('/api')?api:n.endsWith('/attachments')?attachments:u,
  wx,setTimeout:(fn,ms)=>{timers.set(fn,ms);return fn;},clearTimeout:fn=>timers.delete(fn)
 });
 p.data=structuredClone(p.data);
 p.setData=patch=>{
  for(const [key,value] of Object.entries(patch)){
   const parts=key.replace(/\[(\d+)\]/g,'.$1').split('.');
   let ref=p.data;
   for(const part of parts.slice(0,-1))ref=ref[part];
   ref[parts.at(-1)]=value;
  }
 };
 if(page==='station')p.onLoad({});
 return {p,wx,api,calls,visits,previews,timers,modals,clear(){epoch++;clears.forEach(fn=>fn());}};
}

test('prototype cards use isolated actions, status tabs and native preview for all states',async()=>{
 const rows=[invoice('file'),invoice('photo',{mime:'image/png',recognition_status:'processing'}),invoice('paid',{reimbursement_status:'reimbursed',reimbursement_version_id:3})];
 const {p,previews,visits,clear}=setup(rows);
 await p.onShow();
 for(const row of rows)await p.previewItem(event(row.id));
 assert.deepEqual(previews.map(r=>r.file.kind),['pdf','image','pdf']);
 assert.equal(previews[0].file.content_url,base+'/file/preview');
 assert.ok(previews[0].options.showMenu&&previews[0].options.isCurrent());
 assert.equal(p.data.selectedCount,0);
 p.openLinked(event('paid'));
 assert.deepEqual(visits,['/pages/reimbursements/detail?id=3']);
 for(const id of ['photo','paid']){p.openEdit(event(id));p.toggleSelect(event(id));}
 assert.equal(p.data.editor,null);assert.equal(p.data.selectedCount,0);
 const wxml=read('station.wxml');
 for(const action of ['toggleSelect','openEdit','openActions','retryRecognition','deleteItem','openLinked'])assert.ok(wxml.includes('catchtap="'+action+'"'));
 assert.match(wxml,/bindtap="previewItem"/);
 assert.match(wxml,/class="station-tab /);
 assert.match(wxml,/class="station-tab [^>]*>\{\{item.name\}\} <text>\(\{\{item.count\}\}\)<\/text>/);
 assert.match(wxml,/class="between selection-bar"[\s\S]*?\{\{selectedAmount\}\}[\s\S]*?bindtap="createDraft"/);
 assert.match(wxml,/class="expense-sheet"[\s\S]*?catchtap="previewItem"[\s\S]*?catchtap="clearDate"[\s\S]*?catchtap="saveEdit"/);
 assert.doesNotMatch(read('station.wxss'),/\.scope-tab/);
 for(const match of wxml.matchAll(/(?:bind|catch)(?:tap|change|input|scrolltolower)="([^"]+)"/g))assert.equal(typeof p[match[1]],'function',match[1]);
 assert.ok(JSON.parse(fs.readFileSync(path.join(__dirname,'../app.json'))).pages.includes('pages/reimbursements/station'));
 clear();
 assert.equal(previews[0].options.isCurrent(),false);
 assert.equal(p.data.groups.length,0);
});

test('station keeps dates and compact actions alongside long filenames without shrinking the tabs',async()=>{
 const name='电子普通发票_'.repeat(12)+'.pdf';
 const {p,previews}=setup([invoice('dated',{original_name:name}),invoice('undated',{occurred_on:null,uploaded_on:'2026-12-19'})]);
 await p.onShow();
 const [dated,undated]=p.data.groups[0].rows;
 assert.equal(dated.date,'2026-12-15');
 assert.equal(undated.date,'上传于 2026-12-19');
 await p.previewItem(event('dated'));
 assert.equal(previews[0].file.name,name);
 const wxml=read('station.wxml'),css=read('station.wxss');
 assert.match(wxml,/class="file-date">\{\{item.date\}\}<\/text>\s*<text class="file-name truncate">· \{\{item.name\}\}/);
 assert.match(css,/\.file-date\{[^}]*flex-shrink:0/);
 assert.match(css,/\.file-name\{[^}]*flex:1[^}]*min-width:0/);
 assert.match(css,/\.card-links\{[^}]*flex-shrink:0/);
 assert.match(wxml,/<text class="selection-count">已选 <text>\{\{selectedCount\}\}<\/text> 份/);
 assert.match(css,/button\.cta,button\.link,button\.chip\{width:auto!important;margin:0!important\}/);
 assert.match(css,/\.station-tab\{[^}]*flex:1/);
});

test('failed invoice editor validates cents, date and summary, retains unsaved input on preview and saves via PUT',async()=>{
 const {p,calls,previews,modals}=setup([invoice('x',{recognition_status:'failed',amount_cents:null})]);
 await p.onShow();p.openEdit(event('x'));
 p.editField(event('x','amount','0.00'));await p.saveEdit();assert.match(p.data.editError,/金额/);
 p.editField(event('x','amount','28.05'));p.editField(event('x','summary',' '));await p.saveEdit();assert.match(p.data.editError,/说明/);
 p.editField(event('x','summary',' 车票 '));p.editField(event('x','occurred_on','2026-02-30'));await p.saveEdit();assert.match(p.data.editError,/日期/);
 p.clearDate(event('x','occurred_on'));p.editField(event('x','voucher_label','2'));p.editField(event('x','invoice_number','A-1'));
 await p.previewItem(event('x'));p.onHide();await p.onShow();
 assert.equal(previews.length,1);assert.equal(p.data.editor.lines[0].amount,'28.05');
 assert.equal(calls.filter(c=>c.method!=='GET').length,0);
 await p.saveEdit();
 const put=calls.find(c=>c.method==='PUT');
 assert.equal(put.url,base+'/x');
 assert.deepEqual({...put.data},{revision:0,category:'交通费',amount:'28.05',occurred_on:null,voucher_label:'微信支付',summary:'车票',invoice_number:'A-1'});
 assert.equal(p.data.totalAmount,'28.05');assert.equal(p.data.groups[0].rows[0].edited,true);assert.equal(p.data.editor,null);
 p.retryRecognition(event('x'));assert.match(modals[0].content,/覆盖/);modals[0].success({confirm:false});
 assert.equal(calls.filter(c=>c.url.endsWith('/retry')).length,0);
 p.retryRecognition(event('x'));modals[1].success({confirm:true});
 assert.ok(calls.some(c=>c.url===base+'/x/retry'&&c.method==='POST'));
});

test('multiple lines recalculate in cents and stale edit keeps the drawer intact',async()=>{
 const rows=[invoice('multi',{item_count:2,items:[{id:'1-1',category:'交通费',amount:'1.02',summary:'车票'},{id:'6-1',category:'加油费',amount:'2.09',summary:'加油'}]})];
 const {p,api,calls}=setup(rows);
 await p.onShow();p.openEdit(event('multi'));
 p.toggleVoucher(event('multi',null,null,1));
 assert.equal(p.data.editor.lines[1].expanded,true);
 p.editField(event('multi','voucher_label','1',1));
 p.editField(event('multi','invoice_number','Ticket-2',1));
 p.toggleVoucher(event('multi',null,null,1));
 assert.equal(p.data.editor.expanded,false);
 p.editField(event('multi','amount','13.99',1));
 assert.equal(p.data.editor.amount,'15.01');
 const request=api.request;api.request=async()=>{throw Object.assign(Error('版本冲突'),{status:409});};
 await p.saveEdit();assert.equal(p.data.editor.lines[1].amount,'13.99');assert.equal(p.data.editError,'版本冲突');
 api.request=request;
 await p.saveEdit();assert.equal(calls.find(r=>r.method==='PUT').data.items.length,2);
 assert.equal(calls.find(r=>r.method==='PUT').data.items[1].id,'6-1');
 assert.equal(calls.find(r=>r.method==='PUT').data.items[1].invoice_number,'Ticket-2');
 assert.equal(calls.find(r=>r.method==='PUT').data.items[1].voucher_label,'电子发票');
 assert.equal(p.data.totalAmount,'15.01');
});

test('poll only while visible with outstanding jobs, ignore late responses on hide, unload and account change',async()=>{
 const row=invoice('p',{recognition_status:'queued'});
 const {p,timers,api}=setup([row]);
 await p.onShow();assert.deepEqual([...timers.values()],[4000]);
 p.onHide();assert.equal(timers.size,0);
 await p.onShow();row.recognition_status='recognized';await [...timers.keys()][0]();assert.equal(timers.size,0);
 row.recognition_status='processing';await p.refresh();assert.equal(timers.size,1);
 let resolve;api.request=()=>new Promise(done=>resolve=done);
 const pending=p.refresh();p.onHide();resolve({});await pending;assert.equal(timers.size,0);
 p.onUnload();assert.equal(timers.size,0);
 const second=setup([row]);await second.p.onShow();second.clear();assert.equal(second.timers.size,0);assert.equal(second.p.rows.size,0);
});

test('signed direct upload restricts host and strips app cookies and CSRF headers, retries failures and aborts on switch',async()=>{
 const {p,api,wx,clear}=setup();
 await p.onShow();
 const awake=[],sent=[];
 let aborted=false,confirmations=0,sheet,picker;
 wx.setKeepScreenOn=o=>{awake.push(o.keepScreenOn);o.success();};
 wx.getFileSystemManager=()=>({readFile:o=>o.success({data:new ArrayBuffer(2)})});
 wx.showActionSheet=o=>sheet=o;wx.chooseMessageFile=o=>picker=o;
 p.choose();assert.equal(sheet.itemList.length,3);sheet.success({tapIndex:0});assert.equal(picker.extension[0],'pdf');
 await assert.rejects(p.put({},{url:'https://bucket.volces.com.attacker.org/key'}),/地址无效/);
 const request=api.request;
 api.request=async(url,method,data)=>{
  if(url.endsWith('/reserve'))return {files:data.files.map(f=>({file_id:f.id,url:'https://bucket.volces.com/file',headers:{Cookie:'omit','x-CSRF-token':'omit','Content-Type':f.mime}}))};
  if(url.endsWith('/confirm')){confirmations++;return {files:data.files.map(id=>({file_id:id,confirmed:confirmations>1}))};}
  return request(url,method,data);
 };
 wx.request=o=>{sent.push(o);queueMicrotask(()=>{o.success({statusCode:200});o.complete();});return {abort(){}};};
 await picker.success({tempFiles:[{name:'发票.pdf',size:2,path:'/local.pdf'}]});
 assert.equal(p.data.failedCount,1);
 await p.upload();
 assert.equal(p.data.failedCount,0);assert.equal(confirmations,2);
 assert.equal(sent[0].method,'PUT');assert.deepEqual(Object.keys(sent[0].header),['Content-Type']);
 assert.deepEqual(awake,[true,false,true,false]);
 let started;
 const sending=new Promise(resolve=>started=resolve);
 wx.request=o=>{started();return {abort(){aborted=true;o.success({statusCode:200});o.complete();}};};
 const interrupted=p.addFiles([{name:'照片.jpg',size:5,path:'/file.jpg'}]);
 await sending;clear();await interrupted;
 assert.ok(aborted);assert.equal(confirmations,2);assert.equal(awake.at(-1),false);assert.equal(p.pending.length,0);
});

test('selection across 25 pages keeps 500 originals and rejects a 501st by tap and select-all',async()=>{
 const rows=Array.from({length:501},(_,i)=>invoice(String(i+1)));
 const {p,api,wx,calls,visits}=setup(rows);
 const notices=[],request=api.request;
 wx.showToast=o=>notices.push(o.title);
 api.request=async(url,method,data)=>{
  const result=await request(url,method,data);
  if(result.records){
   const page=Number(new URLSearchParams(url.split('?')[1]).get('page'));
   result.records={data:rows.slice((page-1)*20,page*20),total:rows.length,current_page:page,last_page:26};
  }
  return result;
 };
 await p.onShow();
 for(let page=1;page<25;page++)await p.more();
 p.toggleSelectAll();
 assert.equal(p.data.selectedCount,500);
 assert.equal(p.data.selectedAmount,'6250.00');
 assert.equal(p.data.allSelected,true);
 await p.more();
 p.toggleSelect(event('501'));
 p.toggleSelectAll();
 assert.equal(notices.length,2);
 assert.ok(notices.every(title=>title.includes('500')));
 assert.equal(p.data.selectedCount,500);
 assert.equal(p.data.allSelected,false);
 p.toggleSelect(event('1'));p.toggleSelect(event('501'));
 await p.createDraft();
 const drafts=calls.filter(c=>c.url===base+'/drafts');
 assert.equal(drafts.length,1);
 assert.deepEqual(Array.from(drafts[0].data.item_ids),rows.slice(1).map(r=>r.id));
 assert.deepEqual(visits,['/pages/reimbursements/form?draft=draft-1']);
});

test('filtered selection excludes processing, totals across chips, submits once and opens the existing draft',async()=>{
 const rows=[invoice('a'),invoice('b',{recognition_status:'failed',amount_cents:null}),invoice('c',{recognition_status:'processing'})];
 const {p,calls,visits}=setup(rows);
 await p.onShow();p.toggleSelectAll();assert.equal(p.data.selectedCount,2);assert.equal(p.data.selectedAmount,'12.50');assert.ok(p.data.hasAttention);
 await p.setCategory({currentTarget:{dataset:{name:'待核对'}}});assert.match(calls.at(-1).url,/recognition=attention/);
 await p.setMonth({detail:{value:1}});assert.match(calls.at(-1).url,/month=2026-12/);
 await Promise.all([p.createDraft(),p.createDraft()]);
 const drafts=calls.filter(c=>c.url===base+'/drafts');
 assert.equal(drafts.length,1);assert.deepEqual(Array.from(drafts[0].data.item_ids),['a','b']);
 assert.deepEqual(visits,['/pages/reimbursements/form?draft=draft-1']);
 const batch=setup([],'batch');batch.p.epoch=1;await batch.p.loadOptions();batch.p.pickStation();
 assert.equal(batch.p.data.stationCount,2);assert.deepEqual(batch.visits,['/pages/reimbursements/station?mode=pick']);
 batch.p.data.busy=true;batch.p.pickStation();assert.equal(batch.visits.length,1);
});
