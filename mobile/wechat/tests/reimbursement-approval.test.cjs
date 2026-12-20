const test=require('node:test'),assert=require('node:assert/strict'),fs=require('node:fs'),vm=require('node:vm'),path=require('node:path');
const root=path.join(__dirname,'..');
function setup(name='reimbursements/detail'){
 let user={id:1,roles:[{name:'admin'}],permissions:['reimbursements.submit']},epoch=0;
 const clears=[],calls=[],visits=[],modals=[];
 const record={id:7,title:'交通费',total_cents:100,status:'pending',node_index:0,can_decide:true,items:[],flow:{nodes:[{name:'经理审批',people:[],mode:'all'}]}};
 const api={user:()=>user,epoch:()=>epoch,onClear:fn=>{clears.push(fn);return ()=>{};},session:async()=>user,query:o=>new URLSearchParams(o).toString(),dashboard:async()=>({}),request:async(url,method,data)=>{calls.push({url,method,data});return url.includes('/approvals?')?{records:{data:[record],total:1,last_page:1}}:{record:{...record,can_decide:method!=='POST'}};}};
 const wx={showModal:o=>{modals.push(o);o.success({confirm:true});},navigateTo:o=>{visits.push(o.url);o.complete();},reLaunch(){}};
 function module(file){const m={exports:{}};vm.runInNewContext(fs.readFileSync(path.join(root,file),'utf8'),{module:m,require:()=>api,wx});return m.exports;}
 const oa=module('pages/reimbursements/common.js'),u=module('utils/page.js');let p;
 const timers=new Map(),files=[];
 let timer=0;
 const attachments=Object.fromEntries(['open','share','exportPdf'].map(action=>[action,async(file,options)=>files.push({action,file,options})]));
 vm.runInNewContext(fs.readFileSync(path.join(root,'pages',name+'.js'),'utf8'),{
  Page:d=>p=d,require:n=>n.endsWith('/wechat')?{prepare(){}}:n.endsWith('/api')?api:n.endsWith('/page')?u:n.endsWith('/common')||n==='./common'?oa:n.endsWith('/business')?{home:()=>({})}:n.endsWith('/attachments')?attachments:{},wx,
  setTimeout(fn,delay){timers.set(++timer,{fn,delay});return timer;},clearTimeout(id){timers.delete(id);}
 });
 p.data=structuredClone(p.data);
 p.setData=values=>{
  for(const [key,value] of Object.entries(values)){
   const path=key.replace(/\[(\d+)\]/g,'.$1').split('.');
   const last=path.pop();
   path.reduce((obj,name)=>obj[name],p.data)[last]=value;
  }
 };
 p.onLoad({id:7,approval:'1'});
 return {p,api,wx,oa,record,calls,visits,modals,files,timers,attachments,
  runTimer(delay){assert.equal(timers.size,1);const [id,timer]=timers.entries().next().value;assert.equal(timer.delay,delay);timers.delete(id);return timer.fn();},
  role(roles){user={...user,roles};},clear(){user=null;epoch++;clears.forEach(fn=>fn());}};
}
const event=decision=>({currentTarget:{dataset:{decision}}});
test('administrator workbench entry preserves ordinary create and hides after refreshed role loss',async()=>{
 const h=setup('index/index');await h.p.refresh();assert.equal(h.p.data.canApprove,true);assert.equal(h.p.data.canReimburse,true);h.p.approvals();assert.deepEqual(h.visits,['/pages/reimbursements/index?approval=1']);h.role([]);await h.p.refresh();assert.equal(h.p.data.canApprove,false);assert.equal(h.p.data.canReimburse,true);h.p.approvals();assert.equal(h.visits.length,1);
});
test('approval inbox loads actual server totals, empty and denied states never leave old rows',async()=>{
 const h=setup('reimbursements/index');await h.p.refresh();assert.equal(h.p.data.total,1);assert.match(h.calls[0].url,/^\/reimbursements\/approvals\?page=1$/);h.api.request=async()=>({records:{data:[],total:0,last_page:1}});await h.p.refresh();assert.equal(h.p.data.rows.length,0);assert.equal(h.p.data.total,0);h.role([]);await h.p.refresh();assert.match(h.p.data.error,/无权/);assert.equal(h.p.data.rows.length,0);
});
test('ordinary assigned account retains detail and files without mobile decision actions',async()=>{
 const h=setup();h.role([]);await h.p.refresh();assert.equal(h.p.data.record.id,7);assert.equal(h.p.data.canApprove,false);await h.p.decide(event('approve'));assert.equal(h.calls.filter(c=>c.method==='POST').length,0);
});
test('approve confirmation commits original node once and updates server result',async()=>{
 const h=setup();await h.p.refresh();let confirm;h.wx.showModal=o=>confirm=o.success;const pending=h.p.decide(event('approve'));await h.p.decide(event('approve'));confirm({confirm:true});await pending;const posts=h.calls.filter(c=>c.method==='POST');assert.equal(posts.length,1);assert.equal(posts[0].data.node_index,0);assert.equal(posts[0].data.decision,'approve');assert.equal(h.p.data.canApprove,false);assert.equal(h.p.data.decisionResult,'已提交通过意见');assert.equal(h.p.data.busy,false);
});
test('rejection requires reason, confirmation cancellation does not send, valid rejection sends trimmed note',async()=>{
 const h=setup();await h.p.refresh();await h.p.decide(event('reject'));assert.match(h.p.data.error,/驳回原因/);assert.equal(h.modals.length,0);h.p.note({detail:{value:'  补充发票  '}});h.wx.showModal=o=>o.success({confirm:false});await h.p.decide(event('reject'));assert.equal(h.calls.filter(c=>c.method==='POST').length,0);h.wx.showModal=o=>o.success({confirm:true});await h.p.decide(event('reject'));assert.equal(h.calls.at(-1).data.note,'补充发票');assert.equal(h.p.data.decisionNote,'');
});
test('timeout retains note and prevents retry until explicit refresh; stale node refreshes state',async()=>{
 const h=setup();await h.p.refresh();const original=h.api.request;h.p.note({detail:{value:'核对金额'}});let posts=0;h.api.request=async(url,method)=>{if(method==='POST'){posts++;throw Error('timeout');}return original(url,method);};await h.p.decide(event('approve'));assert.match(h.p.data.error,/结果尚未确认/);assert.equal(h.p.data.decisionNote,'核对金额');await h.p.decide(event('approve'));assert.equal(posts,1);await h.p.refresh();h.api.request=async(url,method)=>{if(method==='POST')throw Object.assign(Error('审批状态已变化'),{status:409});return {record:{...h.record,can_decide:false,status:'approved'}};};await h.p.decide(event('approve'));assert.equal(h.p.data.record.status,'approved');assert.equal(h.p.data.canApprove,false);assert.match(h.p.data.error,/状态已变化/);
});
test('validation keeps editable opinion and refreshed role revocation stops submission',async()=>{
 const h=setup();await h.p.refresh();h.p.note({detail:{value:'说明'}});h.api.request=async()=>{throw Object.assign(Error('意见不符合要求'),{status:422});};await h.p.decide(event('reject'));assert.equal(h.p.data.canApprove,true);assert.equal(h.p.data.decisionNote,'说明');h.api.session=async()=>{h.role([]);return h.api.user();};await h.p.decide(event('approve'));assert.equal(h.p.data.canApprove,false);assert.equal(h.p.data.record,null);
});
test('logout during confirmation or POST discards old actions and results',async()=>{
 const h=setup();await h.p.refresh();let confirm;h.wx.showModal=o=>confirm=o.success;const pending=h.p.decide(event('approve'));h.clear();confirm({confirm:true});await pending;assert.equal(h.calls.filter(c=>c.method==='POST').length,0);assert.equal(h.p.data.record,null);
 const g=setup();await g.p.refresh();let finish;g.api.request=()=>new Promise(r=>finish=r);const saving=g.p.decide(event('approve'));await new Promise(r=>setImmediate(r));g.clear();finish({record:g.record});await saving;assert.equal(g.p.data.record,null);assert.equal(g.p.data.decisionResult,'');assert.equal(g.p.data.canApprove,false);
});
test('unload or logout discards late inbox response',async()=>{
 const h=setup('reimbursements/index');let finish;h.api.request=()=>new Promise(r=>finish=r);const pending=h.p.refresh();await new Promise(r=>setImmediate(r));h.clear();finish({records:{data:[h.record],total:1,last_page:1}});await pending;assert.equal(h.p.data.rows.length,0);assert.equal(h.p.data.total,0);
});

test('compact detail retains invoice actions without verbose recognition text',()=>{const wxml=fs.readFileSync(path.join(root,'pages/reimbursements/detail.wxml'),'utf8');assert.match(wxml,/record.expenseSummary.groups/);assert.match(wxml,/record.items\[i\].attachments/);assert.match(wxml,/data-i="{{i}}" data-j="{{j}}"/);assert.ok(wxml.indexOf("record.items[i].shortDescription")<wxml.indexOf("record.items[i].attachments"));assert.match(wxml,/bindtap="zip"/);assert.doesNotMatch(wxml,/expense.description|expense.evidence_source.candidate_id|expense.invoice_date/);});

test('home approval entry precedes collection overview and reimbursement actions',()=>{
 const wxml=fs.readFileSync(path.join(root,'pages/index/index.wxml'),'utf8');
 const overview=wxml.indexOf('class="home-card finance-card"'),entry=wxml.indexOf('class="home-banner approval-banner"'),forms=wxml.indexOf('class="home-card shortcuts"');
 assert.ok(entry>=0 && entry<overview && overview<forms);
 assert.match(wxml,/<view wx:if="{{canApprove}}" class="home-banner approval-banner" role="button" bindtap="approvals" hover-class="tap-active" hover-stay-time="120">/);
 for(const action of ['reimbursements','batchReimbursement','create','projects'])assert.ok(wxml.includes('bindtap="'+action+'"'));
});
test('approval cards foreground applicant and amount while preserving ordinary cards and detail navigation',()=>{
 const wxml=fs.readFileSync(path.join(root,'pages/reimbursements/index.wxml'),'utf8');
 const approval=wxml.slice(wxml.indexOf('<block wx:if="{{approval}}">'),wxml.indexOf('<block wx:else>'));
 assert.ok(approval.indexOf('item.owner.name')<approval.indexOf('item.title'));
 assert.ok(approval.indexOf('item.total')<approval.indexOf('item.title'));
 for(const field of ['item.title','item.note','item.type','item.date','item.state','item.reimbursement_id','item.number','item.nodes[item.node_index].name'])assert.ok(approval.includes(field),field);
 assert.match(wxml,/data-id="{{item.id}}" bindtap="open"/);
 const ordinary=wxml.slice(wxml.indexOf('<block wx:else>'));
 for(const capability of ['draft-source','draft-unread-dot','catchtap="deleteDraft"','record-amount','继续编辑'])assert.ok(ordinary.includes(capability),capability);
 assert.doesNotMatch(approval,/bindtap="decide"/);
});

test('initiator can cancel confirmation or withdraw and edit the returned version',async()=>{
 const h=setup();h.role([]);h.record.can_withdraw=true;await h.p.refresh();
 h.wx.showModal=o=>o.success({confirm:false});
 await h.p.withdraw();assert.equal(h.calls.some(c=>c.method==='POST'),false);
 h.wx.showModal=o=>o.success({confirm:true});
 h.api.request=async(url,method)=>{assert.equal(url,'/reimbursements/versions/7/withdraw');assert.equal(method,'POST');return {record:{...h.record,status:'withdrawn',can_withdraw:false,can_decide:false,can_resubmit:true}};};
 await h.p.withdraw();assert.equal(h.p.data.record.state,'已撤回');assert.equal(h.p.data.record.can_resubmit,true);assert.equal(h.p.data.canApprove,false);
});

test('an actionable admin version opened from personal records keeps files and has no decision controls',async()=>{
 const h=setup();h.p.onLoad({id:7});await h.p.refresh();
 assert.equal(h.p.data.record.id,7);assert.equal(h.p.data.canApprove,false);
 await h.p.decide(event('approve'));assert.equal(h.calls.filter(c=>c.method==='POST').length,0);
});

test('timebook role hides personal reimbursement links and does not request the workspace',async()=>{
 const h=setup('index/index');
 h.role([{name:'timebook_operator'}]);await h.p.refresh();
 assert.equal(h.p.data.canViewReimbursements,false);
 assert.equal(h.calls.filter(call=>call.url==='/reimbursements/workspace').length,0);
 h.role([]);await h.p.refresh();assert.equal(h.p.data.canViewReimbursements,true);
});

test('completed tab resets pagination and opens read-only details, then restores the default inbox',async()=>{
 const h=setup('reimbursements/index');
 h.p.data.page=3;
 const tab=tab=>({currentTarget:{dataset:{tab}}});
 await h.p.approvalTab(tab('completed'));
 assert.match(h.calls[0].url,/approvals\?page=1&scope=completed$/);
 assert.equal(h.p.data.total,1);
 h.p.open({currentTarget:{dataset:{id:7}}});
 assert.equal(h.visits[0],'/pages/reimbursements/detail?id=7&approval=1&completed=1');
 await h.p.approvalTab(tab('pending'));
 assert.equal(h.calls.at(-1).url,'/reimbursements/approvals?page=1');
 h.role([]);await h.p.approvalTab(tab('completed'));
 assert.match(h.p.data.error,/无权/);assert.equal(h.p.data.rows.length,0);
 const wxml=fs.readFileSync(path.join(root,'pages/reimbursements/index.wxml'),'utf8');
 assert.match(wxml,/data-tab="completed" bindtap="approvalTab">已完成/);
 assert.match(wxml,/wx:if="{{completed}}" class="approval-footer".*查看详情/);
});

test('historical view keeps a newer actionable version read-only and shows finance recipients',async()=>{
 const h=setup();
 h.p.onLoad({id:7,approval:'1',completed:'1'});
 h.record.flow.finance_cc=[{id:2,name:'财务甲'}];
 await h.p.refresh();
 assert.equal(h.p.data.canApprove,false);assert.equal(h.p.data.record.financeCc,'财务甲');
 await h.p.decide(event('approve'));assert.equal(h.calls.some(c=>c.method==='POST'),false);
 h.p.version({currentTarget:{dataset:{id:8}}});
 assert.equal(h.visits[0],'/pages/reimbursements/detail?id=8&approval=1&completed=1');
});

test('withdrawal resumes its private draft rather than creating another version editor',async()=>{
 const h=setup();h.p.onLoad({id:7});h.record.can_withdraw=true;await h.p.refresh();
 h.api.request=async()=>({record:{...h.record,status:'withdrawn',can_withdraw:false,can_resubmit:true,withdrawal_draft_id:'existing'}});
 await h.p.withdraw();assert.match(h.p.data.decisionResult,/我的草稿/);
 h.p.resubmit();assert.equal(h.visits[0],'/pages/reimbursements/form?draft=existing');
});

const detailEvent=dataset=>({currentTarget:{dataset}});
const readyPdf={category:'加油费',rows:[0,2],page_count:3,original_count:1,status:'ready',size:1200,
 name:'BX-1-V1-加油费.pdf',preview_url:'/merged?inline=1',download_url:'/merged'};
const pendingPdf={category:'住宿费',rows:[1],original_count:1,status:'pending'};
function vouchers(){
 const h=setup();
 const invoice={id:'first',name:'发票.pdf',mime:'application/pdf',preview_url:'/original?inline=1',download_url:'/original'};
 Object.assign(h.record,{reimbursement_id:1,number:1,total_cents:600,zip_url:'/zip',voucher_pdfs:[pendingPdf,readyPdf],voucher_pdfs_url:'/pdfs',items:[
  {description:'燃油费',cents:100,attachments:[invoice]},
  {description:'住宿费',cents:200,attachments:[{id:'second',name:'小票.png',mime:'image/png',preview_url:'/img-preview',download_url:'/image'}]},
  {description:'加油',cents:300,attachments:[invoice]},
 ]});
 return h;
}
test('approval preview, export, originals and ZIP point to distinct selected sources in grouped details',async()=>{
 const h=vouchers(),p=h.p;
 await p.refresh();
 assert.equal(h.calls[0].url,'/reimbursements/versions/7?approval=1');
 const summary=p.data.record.expenseSummary;
 assert.equal(summary.groups.length,2);
 assert.deepEqual(Array.from(summary.groups[0].rows),[0,2]);
 assert.equal(summary.groups[0].total,'4.00');
 assert.equal(summary.groups[0].fileCount,1);
 assert.equal(summary.groups[0].open,false);
 assert.equal(p.data.record.originals.length,2);
 await p.voucher(detailEvent({category:'住宿费',action:'download'}));
 await p.voucher(detailEvent({category:'加油费',action:'preview'}));
 await p.voucher(detailEvent({category:'加油费',action:'download'}));
 assert.equal(h.files[0].options.showMenu,true);
 assert.equal(h.files[0].options.voucher,true);
 assert.equal(h.files[1].file.size,1200);
 p.toggleGroup(detailEvent({category:'加油费'}));
 assert.equal(summary.groups[0].open,true);
 await p.file(detailEvent({i:2,j:0,action:'preview'}));
 await p.file(detailEvent({i:2,j:0,action:'download'}));
 await p.file(detailEvent({i:1,j:0,action:'download'}));
 assert.deepEqual(h.files.map(f=>[f.action,f.file.content_url]),[
  ['open','/merged?inline=1'],['exportPdf','/merged'],['open','/original?inline=1'],['exportPdf','/original'],['share','/image']
 ]);
 let zip;
 h.oa.download=async(...args)=>{zip=args;};
 await p.zip();
 assert.deepEqual(zip,['/zip','BX-1-V1-发票.zip']);
 p.onUnload();
 assert.equal(h.timers.size,0);
});
test('status polling tolerates a slow request and transient failure, keeps the note and expansion and stops on completion',async()=>{
 const h=vouchers(),p=h.p;
 await p.refresh();
 p.toggleGroup(detailEvent({category:'住宿费'}));
 p.openReject();
 p.note({detail:{value:'缺少清单'}});
 h.api.request=async()=>{throw Error('offline');};
 await h.runTimer(3000);
 let finish;
 h.api.request=url=>{assert.equal(url,'/pdfs');return new Promise(resolve=>finish=resolve);};
 const running=h.runTimer(5000);
 p.schedulePdfUpdates();
 assert.equal(h.timers.size,0);
 finish({version_id:7,voucher_pdfs:[readyPdf,{...pendingPdf,status:'failed'}]});
 await running;
 const hotel=p.data.record.expenseSummary.groups[1];
 assert.equal(hotel.open,true);
 assert.equal(hotel.pdf.status,'failed');
 assert.equal(p.data.decisionNote,'缺少清单');
 assert.equal(p.data.rejectSheet,true);
 assert.equal(p.data.canApprove,true);
 assert.equal(h.timers.size,0);
 await p.voucher(detailEvent({category:'住宿费',action:'preview'}));
 assert.equal(h.files.length,0);
 await p.file(detailEvent({i:1,j:0,action:'preview'}));
 assert.equal(h.files[0].file.content_url,'/img-preview');
});

test('pending to ready survives approval, and completed history has file actions without decision actions',async()=>{
 const h=vouchers(),p=h.p;
 await p.refresh();
 const completed={...readyPdf,...pendingPdf,status:'ready',name:'住宿费.pdf',download_url:'/hotel'};
 h.api.request=async(url,method)=>method==='POST'
  ? {record:{...h.record,status:'approved',can_decide:false,voucher_pdfs:undefined,voucher_pdfs_url:undefined}}
  : {version_id:7,voucher_pdfs:[completed,readyPdf]};
 p.toggleGroup(detailEvent({category:'住宿费'}));
 await p.decide(event('approve'));
 assert.equal(p.data.canApprove,false);
 assert.equal(p.data.record.status,'approved');
 await h.runTimer(3000);
 const group=p.data.record.expenseSummary.groups[1];
 assert.equal(group.open,true);
 assert.equal(group.pdf.status,'ready');
 assert.equal(h.timers.size,0);
 await p.voucher(detailEvent({category:'住宿费',action:'download'}));
 assert.equal(h.files.at(-1).file.content_url,'/hotel');
 const history=vouchers();
 history.p.onLoad({id:7,approval:'1',completed:'1'});
 await history.p.refresh();
 assert.equal(history.p.data.canApprove,false);
 await history.p.voucher(detailEvent({category:'加油费',action:'preview'}));
 assert.equal(history.files.length,1);
 history.p.onUnload();
});
test('hidden, unloaded and signed-out pages discard outstanding poll results and pending actions',async()=>{
 for(const stop of ['onHide','onUnload','logout']){
  const h=vouchers(),p=h.p;
  await p.refresh();
  await p.voucher(detailEvent({category:'加油费',action:'preview'}));
  const isCurrent=h.files[0].options.isCurrent;
  assert.equal(isCurrent(),true);
  let finish;
  h.api.request=()=>new Promise(resolve=>finish=resolve);
  const running=h.runTimer(3000);
  if(stop==='logout')h.clear();else p[stop]();
  assert.equal(isCurrent(),false);
  finish({version_id:7,voucher_pdfs:[readyPdf,{...pendingPdf,status:'failed'}]});
  await running;
  assert.equal(h.timers.size,0);
  if(stop==='logout')assert.equal(p.data.record,null);
  else assert.equal(p.data.record.expenseSummary.groups[1].pdf.status,'pending');
 }
});
test('mismatched version results do not update groups and revoked permission stops pending polls',async()=>{
 const h=vouchers(),p=h.p;
 await p.refresh();
 h.api.request=async()=>({version_id:8,voucher_pdfs:[{...pendingPdf,status:'ready'}]});
 await h.runTimer(3000);
 assert.equal(p.data.record.expenseSummary.groups[1].pdf.status,'pending');
 h.api.request=async()=>{throw Object.assign(Error('无权'),{status:403});};
 await h.runTimer(5000);
 assert.equal(p.data.record,null);
 assert.equal(p.data.canApprove,false);
 assert.equal(h.timers.size,0);
 await p.voucher(detailEvent({category:'加油费',action:'download'}));
 assert.equal(h.files.length,0);
});
test('owners can preview and download grouped PDFs, follow progress and withdraw without approval controls',async()=>{
 const h=vouchers(),p=h.p;
 h.role([{name:'business'}]);
 h.record.owner={id:1,name:'本人'};
 h.record.can_withdraw=true;
 p.onLoad({id:7});
 await p.refresh();
 assert.equal(h.calls[0].url,'/reimbursements/versions/7?vouchers=1');
 assert.equal(p.data.approvalEntry,false);
 assert.equal(p.data.canApprove,false);
 await p.decide(event('approve'));
 assert.equal(h.calls.length,1);
 p.toggleGroup(detailEvent({category:'加油费'}));
 await p.voucher(detailEvent({category:'加油费',action:'preview'}));
 await p.voucher(detailEvent({category:'加油费',action:'download'}));
 await p.file(detailEvent({i:0,j:0,action:'download'}));
 assert.deepEqual(h.files.map(({action,file})=>[action,file.content_url]),[
  ['open','/merged?inline=1'],['exportPdf','/merged'],['share','/original'],
 ]);
 const completed={...pendingPdf,status:'ready',page_count:1,download_url:'/hotel'};
 h.api.request=async(url,method)=>{
  if(method==='POST'){
   assert.equal(url,'/reimbursements/versions/7/withdraw');
   return {record:{...h.record,status:'withdrawn',can_withdraw:false,can_resubmit:true,withdrawal_draft_id:'d1',voucher_pdfs:undefined,voucher_pdfs_url:undefined}};
  }
  assert.equal(url,'/pdfs');
  return {version_id:7,voucher_pdfs:[readyPdf,completed]};
 };
 await p.withdraw();
 assert.equal(p.data.record.expenseSummary.groups[0].open,true);
 assert.equal(p.data.record.expenseSummary.groups[0].pdf.download_url,'/merged');
 await h.runTimer(3000);
 await p.voucher(detailEvent({category:'住宿费',action:'download'}));
 assert.equal(h.files.at(-1).file.content_url,'/hotel');
 assert.equal(h.timers.size,0);
 p.resubmit();
 assert.equal(h.visits.at(-1),'/pages/reimbursements/form?draft=d1');
 h.clear();
 assert.equal(h.files.at(-1).options.isCurrent(),false);
 assert.equal(p.data.record,null);
});

test('non-owner, restricted and legacy details retain ordinary expansion and do not fetch voucher status',async()=>{
 for(const mode of ['personal','legacy','member','cashier']){
  const h=vouchers(),p=h.p;
  h.record.owner={id:2};
  if(mode==='personal'||mode==='cashier')p.onLoad({id:7});
  if(mode==='cashier'){h.record.owner.id=1;h.role([{name:'cashier'}]);}
  if(mode==='member')h.role([]);
  if(mode==='legacy')delete h.record.voucher_pdfs;
  await p.refresh();
  assert.equal(h.calls[0].url,'/reimbursements/versions/7'+(mode==='legacy'?'?approval=1':'?vouchers=1'));
  assert.ok(p.data.record.expenseSummary.groups.every(group=>group.open && !group.pdf));
  assert.equal(h.timers.size,0);
  await p.voucher(detailEvent({category:'加油费',action:'preview'}));
  assert.equal(h.files.length,0);
  await p.file(detailEvent({i:0,j:0,action:'download'}));
  assert.equal(h.files[0].file.content_url,'/original');
  assert.equal(h.files[0].action,mode==='legacy'?'exportPdf':'share');
 }
});
