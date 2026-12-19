const test=require('node:test'),assert=require('node:assert/strict'),fs=require('node:fs'),vm=require('node:vm'),path=require('node:path');
const commonPath=path.join(__dirname,'../pages/reimbursements/common.js');
function common(api={onClear(){}}){const module={exports:{}};vm.runInNewContext(fs.readFileSync(commonPath,'utf8'),{module,require:()=>api,wx:{}});return module.exports;}
function attachments(api,wx){
 const module={exports:{}};
 vm.runInNewContext(fs.readFileSync(path.join(__dirname,'../services/attachments.js'),'utf8'),{module,require:()=>api,wx});
 return module.exports;
}
function load(name,api,wx={}){let p;vm.runInNewContext(fs.readFileSync(path.join(__dirname,'../pages/reimbursements/'+name+'.js'),'utf8'),{setTimeout,clearTimeout,console,Page:d=>p=d,require:n=>n.endsWith('/api')?api:n==='./common'?common(api):n.endsWith('/attachments')?attachments(api,wx):{unload(){},attach(){},requireLogin:()=>true,run(page,action){page.loaded=action().then(data=>page.setData(data));return page.loaded;}},wx});p.data=JSON.parse(JSON.stringify(p.data));p.setData=(changes,callback)=>{
 for(const [key,value] of Object.entries(changes)){
  const parts=key.replace(/\[(\d+)\]/g,'.$1').split('.');let target=p.data;
  for(const part of parts.slice(0,-1))target=target[part];
  target[parts.at(-1)]=value;
 }
 callback?.();
};return p;}
test('money is exact and invalid values cannot become submit totals',()=>{const c=common();assert.equal(c.cents('0.10')+c.cents('0.20'),30);for(const v of ['0','-1','0.001','1e2','','01','00.10'])assert.equal(c.cents(v),null);assert.equal(c.money(30),'0.30');});
test('submission denies missing invoices and retries same frozen payload after uncertain timeout',async()=>{const calls=[];let fail=true;const api={onClear(){},epoch:()=>1,request:async(p,m,data)=>{calls.push(JSON.parse(JSON.stringify(data)));if(fail)throw Error('timeout');return {record:{id:9}};}};let redirect;const p=load('form',api,{redirectTo:o=>redirect=o.url});p.allowed=true;p.key='one';p.data.title='差旅';p.data.note='拜访';p.data.items=[{description:'车票',amount:'0.10',attachments:[],failed:[]}];await p.submit();assert.equal(calls.length,0);p.data.items[0].attachments=[{id:'invoice'}];await p.submit();assert.equal(calls.length,1);assert.match(p.data.error,/同一申请/);p.data.title='改动';fail=false;await p.submit();assert.deepEqual(calls[0],calls[1]);assert.equal(redirect,'/pages/reimbursements/detail?id=9');});
test('subscription denial still submits and account change discards pending authorization',async()=>{let calls=0;const api={onClear(){},epoch:()=>1,request:async(p,m,data)=>{calls++;assert.equal(data.wechat_subscribed,false);return {record:{id:1}};}};const p=load('form',api,{requestSubscribeMessage:o=>o.fail(),redirectTo(){}});p.allowed=true;p.template='template';p.key='key';Object.assign(p.data,{title:'差旅',note:'说明',items:[{description:'车票',amount:'1',attachments:[{id:'one'}],failed:[]}]});await p.submit();assert.equal(calls,1);});
test('all reimbursement WXML handlers exist, historical IDs are precomputed and administrator-only approval controls',()=>{for(const name of ['index','form','detail','notices']){const p=load(name,{onClear(){}});const wxml=fs.readFileSync(path.join(__dirname,'../pages/reimbursements/'+name+'.wxml'),'utf8');for(const m of wxml.matchAll(/bind(?:tap|input|change)="([^"]+)"/g))assert.equal(typeof p[m[1]],'function',name+':'+m[1]);assert.doesNotMatch(wxml,/演示审批人|审批记录|\.split\(/);}const detail=fs.readFileSync(path.join(__dirname,'../pages/reimbursements/detail.wxml'),'utf8');assert.match(detail,/全部原件 ZIP/);assert.match(detail,/class="eye-icon"/);assert.match(detail,/record.owner.name/);assert.match(detail,/wx:if="{{canApprove}}"/);assert.match(detail,/bindtap="decide"/);assert.doesNotMatch(detail,/data-key="info"/);});

test('empty expenses and changed account cannot submit a retained draft',async()=>{let calls=0;const api={onClear(){},epoch:()=>2,request:async()=>{calls++;return {record:{id:1}};}};const p=load('form',api,{redirectTo(){}});p.allowed=true;Object.assign(p.data,{title:'差旅',note:'说明',items:[]});await p.submit();assert.equal(calls,0);p.epoch=1;p.pending={submission_key:'old-user-draft'};await p.submit();assert.equal(calls,0);});
test('mobile cards retain status and amount hierarchy, form keeps persistent field labels',()=>{const list=fs.readFileSync(path.join(__dirname,'../pages/reimbursements/index.wxml'),'utf8');for(const text of ['record-footer','record-amount','item.status','item.reimbursement_id','data-scope="cc"','bindtap="open"'])assert.ok(list.includes(text),text);const form=fs.readFileSync(path.join(__dirname,'../pages/reimbursements/form.wxml'),'utf8');for(const label of ['报销标题','报销类型','报销说明','费用说明','金额（元）'])assert.ok(form.includes('<view class="field-label">'+label+'</view>'));assert.match(form,/合计金额/);});
test('notice dates are human readable with an invalid-date fallback',()=>{assert.equal(common().timestamp('2026-10-28T09:32:00'),'2026-10-28 09:32');assert.equal(common().timestamp('bad'),'—');});
test('invoice recognition preserves manual amount until confirmation and rejects stale results',async()=>{
 let epoch=1,confirm;const api={onClear(){},epoch:()=>epoch,request:async()=>({fields:{invoice_number:'12345678',total_cents:11300},warnings:[]})};const p=load('form',api,{showModal:o=>confirm=o.success});const file={id:'a'},row={amount:'9.00',description:'手写说明',invoice_date:'',attachments:[file]};p.data.items=[row];await p.recognizeFile(file);assert.ok(p.data.invoiceReview);assert.equal(row.amount,'9.00');p.cancelInvoiceReview();p.applyInvoice({currentTarget:{dataset:{i:0,j:0}}});p.cancelInvoiceReview();assert.equal(row.amount,'9.00');p.applyInvoice({currentTarget:{dataset:{i:0,j:0}}});p.confirmInvoiceReview();assert.equal(row.amount,'113.00');assert.equal(p.data.total,'113.00');p.applyInvoice({currentTarget:{dataset:{i:0,j:0}}});epoch=2;row.amount='8.00';p.confirmInvoiceReview();assert.equal(row.amount,'8.00');
 let done;api.request=()=>new Promise(r=>done=r);const pending=p.recognizeFile(file);p.data.items=[];done({fields:{total_cents:500},warnings:[]});await pending;assert.equal(file.recognition.fields.total_cents,11300);
});
test('failed recognition keeps the uploaded attachment and supports retry',async()=>{let fail=true;const api={onClear(){},epoch:()=>1,request:async()=>{if(fail)throw Error('暂不可用');return {fields:{total_cents:100},warnings:[]};}};const p=load('form',api),file={id:'a'};p.data.items=[{amount:'2.00',description:'手写内容',attachments:[file]}];await p.recognizeFile(file);assert.equal(file.recognitionError,'暂不可用');assert.equal(p.data.items[0].attachments.length,1);fail=false;await p.recognizeFile(file);assert.equal(file.recognition.fields.total_cents,100);assert.equal(p.data.items[0].amount,'2.00');});

test('invoice dates and descriptions preserve manual notes and do not duplicate recognized lines',()=>{
 const c=common();assert.equal(c.validInvoiceDate('2024-02-29'),true);for(const d of ['2026-02-29','2026-02-30','2026-1-01','',null])assert.equal(c.validInvoiceDate(d),false);
 const fields={invoice_number:'12345678',buyer:'测试购买方',seller:'测试销售方',invoice_date:'2026-10-29',total_cents:100};
 const first=c.invoiceDescription('手写说明',fields);assert.equal(c.invoiceDescription(first,fields),first);assert.match(first,/手写说明/);assert.match(first,/购买方：测试购买方/);assert.doesNotMatch(first,/2026-10-29|100/);
});
test('review applies complete fields, missing data preserves input and oversized notes apply nothing',()=>{
 let confirm;const p=load('form',{onClear(){},epoch:()=>1},{showModal:o=>confirm=o.success});
 const file={id:'a',recognition:{fields:{total_cents:11300,invoice_date:'2026-10-29',invoice_number:'12345678'}}};
 const row={description:'手写说明',amount:'9.00',invoice_date:'2026-10-28',attachments:[file]};p.data.items=[row];const e={currentTarget:{dataset:{i:0,j:0}}};
 p.applyInvoice(e);p.confirmInvoiceReview();assert.equal(row.invoice_date,'2026-10-29');assert.equal(row.amount,'113.00');assert.match(row.description,/手写说明\n发票号码：12345678/);
 p.applyInvoice(e);p.confirmInvoiceReview();assert.equal(row.description.split('12345678').length,2);
 file.recognition.fields={buyer:'购买方'};p.applyInvoice(e);p.confirmInvoiceReview();assert.equal(row.invoice_date,'2026-10-29');assert.equal(row.amount,'113.00');
 p.applyInvoice(e);row.description='更新的手写内容';p.confirmInvoiceReview();assert.equal(row.description,'更新的手写内容');
 row.description='长'.repeat(500);file.recognition.fields={total_cents:200,invoice_date:'2026-10-20',seller:'新销售方'};p.applyInvoice(e);assert.match(p.data.error,/500/);assert.equal(row.amount,'113.00');assert.equal(row.invoice_date,'2026-10-29');
});
test('manual attachments stay on the selected expense and retries preserve amount',async()=>{
 let fail=false,n=0;const api={onClear(){},epoch:()=>1,upload:async()=>{if(fail)throw Error('上传失败');return {file:{id:String(++n),mime:'image/png',name:'票.png'}};}};const p=load('form',api);const f={path:'one',name:'票.png',size:20};
 await p.upload(0,f);p.data.items[0].amount='10.00';p.data.items[0].description='原费用';
 fail=true;await p.upload(0,{...f,path:'two'});assert.equal(p.data.items.length,1);assert.equal(p.data.items[0].amount,'10.00');assert.equal(p.data.items[0].failed.length,1);
 fail=false;await p.upload(0,{...f,path:'two'});assert.equal(p.data.items.length,1);assert.equal(p.data.items[0].attachments.length,2);assert.equal(p.data.items[0].failed.length,0);
 p.data.items=[{attachments:Array.from({length:10},(_,i)=>({id:String(i)})),failed:[]}];await p.upload(0,{...f,path:'three'});assert.equal(p.data.items.length,1);assert.equal(n,2);assert.match(p.data.error,/10/);
});

test('recognition reviews open automatically in sequence and results are not repeated under files',async()=>{
 const api={onClear(){},epoch:()=>1,request:async()=>({fields:{total_cents:100,invoice_date:'2026-10-29'},warnings:[]})};
 const p=load('form',api);const first={id:'a',name:'第一张.pdf'},second={id:'b',name:'第二张.pdf'};
 p.data.items=[{amount:'',invoice_date:'',description:'第一项',attachments:[first]},{amount:'',invoice_date:'',description:'第二项',attachments:[second]}];
 await p.recognizeFile(first);await p.recognizeFile(second);assert.equal(p.data.invoiceReview.name,'第一张.pdf');p.confirmInvoiceReview();await new Promise(resolve=>setImmediate(resolve));assert.equal(p.data.invoiceReview.name,'第二张.pdf');p.cancelInvoiceReview();await p.invoiceReviews;assert.equal(p.data.items[0].invoice_date,'2026-10-29');assert.equal(p.data.items[1].invoice_date,'');
 const template=fs.readFileSync(path.join(__dirname,'../pages/reimbursements/form.wxml'),'utf8');assert.doesNotMatch(template,/发票识别 · 待核对|wx:for="{{file.recognitionLines}}"/);assert.match(template,/expense-fields/);assert.match(template,/review-description/);assert.match(template,/invoiceReview.descriptionLines/);
});

test('leaving the form resolves the review queue and prevents late review dialogs',async()=>{
 const api={onClear(){},epoch:()=>1,request:async()=>({fields:{total_cents:100},warnings:[]})};const p=load('form',api);const first={id:'a'},second={id:'b'};p.data.items=[{description:'a',amount:'',attachments:[first]},{description:'b',amount:'',attachments:[second]}];await p.recognizeFile(first);await p.recognizeFile(second);p.onUnload();await p.invoiceReviews;assert.equal(p.data.invoiceReview,null);assert.equal(p.data.items[0].amount,'');
});

test('draft saves incomplete input, retries same request then saves newer edits without losing attachments',async()=>{
 const calls=[];let fail=true;const api={onClear(){},epoch:()=>1,request:async(path,method,data)=>{calls.push(JSON.parse(JSON.stringify(data)));if(fail)throw Error('断网');return {draft:{revision:data.revision+1}};}};
 const p=load('form',api);p.draftId='draft';p.draftRevision=2;p.data.items=[{description:'手写',amount:'1.',invoice_date:'2026-',attachments:[{id:'pdf'}],failed:[]}];
 await assert.rejects(p.flushDraft(),/断网/);assert.match(p.data.draftStatus,/保存失败/);assert.equal(p.data.items[0].amount,'1.');
 p.data.title='新修改';fail=false;await p.flushDraft();assert.deepEqual(calls[0],calls[1]);assert.equal(calls[2].payload.title,'新修改');assert.equal(calls[2].payload.items[0].attachments[0],'pdf');assert.equal(p.data.draftStatus,'已保存');
 const count=calls.length;await p.flushDraft();assert.equal(calls.length,count);
});
test('draft conflict blocks overwrites and an account switch drops late save response',async()=>{
 const api={onClear(){},epoch:()=>1,request:async()=>{throw Object.assign(Error('版本冲突'),{status:409});}};const p=load('form',api);p.draftId='draft';p.draftRevision=1;
 await assert.rejects(p.flushDraft(),/版本冲突/);assert.equal(p.data.draftConflict,true);await assert.rejects(p.flushDraft(),/冲突/);
 let done,epoch=1;api.epoch=()=>epoch;api.request=()=>new Promise(resolve=>done=resolve);p.data.draftConflict=false;p.saveRequest=null;const request=p.flushDraft();epoch=2;done({draft:{revision:9}});await request;assert.equal(p.draftRevision,1);
});
test('PDF upload includes current draft snapshot and idempotent operation, then submission flushes edits',async()=>{
 const uploads=[],requests=[];let fail=true;const api={onClear(){},epoch:()=>1,upload:async(path,file,fields)=>{uploads.push(fields);if(fail)throw Error('timeout');return {file:{id:'pdf',name:'票.pdf',mime:'application/pdf'},draft:{revision:2}};},request:async(path,method,data)=>{requests.push({path,data});if(method==='PUT')return {draft:{revision:data.revision+1}};return {record:{id:1}};}};
 const p=load('form',api,{redirectTo(){}});p.draftId='draft';p.draftRevision=0;p.key='submit';p.allowed=true;p.recognizeFile=()=>{};const f={path:'pdf',name:'票.pdf',size:40};
 p.data.title='报销';p.data.note='说明';p.data.items[0].description='费用';p.data.items[0].amount='1';
 await p.upload(0,f);fail=false;await p.upload(0,f);assert.equal(uploads[0].draft_context,uploads[1].draft_context);assert.equal(JSON.parse(uploads[0].draft_context).payload.title,'报销');assert.equal(p.data.items[0].attachments.length,1);
 await p.submit();assert.equal(requests[0].path,'/reimbursements/drafts/draft');assert.equal(requests[1].data.draft_revision,3);assert.equal(requests[1].data.draft_id,'draft');clearTimeout(p.draftTimer);
});

test('new form offers draft recovery, starting new retains saved drafts and direct restore includes original fields',async()=>{
 const draft={id:'draft',revision:2,updated_at:'2026-10-29T08:00:00Z',payload:{title:'保留的报销',note:'说明',type:'其他',cc:[],items:[{description:'未完成',amount:'1.',invoice_date:'',attachments:[{id:'pdf'}]}]}};
 const api={onClear:()=>()=>{},epoch:()=>1,request:async(path)=>path.endsWith('/options')?{types:['差旅交通','客户招待','办公采购','其他'],capabilities:{submit:true},users:[]}:path==='/reimbursements/drafts'?{records:{data:[draft]}}:{draft}};
 let prompts=0;const fresh=load('form',api,{showModal:o=>{prompts++;o.success({confirm:false});}});fresh.onLoad({});await fresh.loaded;assert.equal(prompts,1);assert.equal(fresh.data.title,'');assert.equal(fresh.draftRevision,0);fresh.onUnload();
 const resumed=load('form',api,{showModal:o=>o.success({confirm:true})});resumed.onLoad({});await resumed.loaded;assert.equal(resumed.data.title,'保留的报销');assert.equal(resumed.data.items[0].amount,'1.');assert.equal(resumed.data.items[0].attachments[0].id,'pdf');clearTimeout(resumed.draftTimer);resumed.closed=true;
});

function deletionPage(confirm=true){
 let dialog,calls=[],epoch=1;
 const api={onClear(){},epoch:()=>epoch,request:async(...args)=>{calls.push(args);}};
 const p=load('index',api,{showModal:o=>{dialog=o;},showToast(){}});
 p.visible=true;Object.assign(p.data,{scope:'drafts',rows:[{id:'draft',revision:3,title:'差旅报销'}],page:2});
 let refreshed=0;p.refresh=async()=>{refreshed++;};
 return {p,api,calls,event:{currentTarget:{dataset:{id:'draft'}}},confirm:()=>dialog.success({confirm}),changeAccount:()=>epoch++,refreshed:()=>refreshed};
}
test('draft trash confirms and preserves cancellation and continue-edit',async()=>{
 const x=deletionPage(false);const pending=x.p.deleteDraft(x.event);assert.equal(x.calls.length,0);x.confirm();await pending;assert.equal(x.p.data.rows.length,1);assert.equal(x.calls.length,0);
 const wxml=fs.readFileSync(path.join(__dirname,'../pages/reimbursements/index.wxml'),'utf8');assert.match(wxml,/catchtap="deleteDraft"/);assert.match(wxml,/继续编辑/);assert.match(wxml,/aria-label="删除草稿/);assert.match(wxml,/wx:if="{{scope==='drafts'}}" class="draft-delete delete-icon-button"/);
});
test('draft deletion removes only after success and adjusts an emptied last page',async()=>{
 const x=deletionPage();let finish;x.api.request=(...args)=>{x.calls.push(args);return new Promise(r=>finish=r);};const pending=x.p.deleteDraft(x.event);x.confirm();await Promise.resolve();assert.equal(x.p.data.rows.length,1);await x.p.deleteDraft(x.event);assert.equal(x.calls.length,1);finish({});await pending;assert.equal(x.p.data.rows.length,0);assert.equal(x.p.data.page,1);assert.equal(x.refreshed(),1);assert.equal(x.calls[0][1],'DELETE');assert.equal(x.calls[0][2].revision,3);assert.equal(x.p.data.deleting,'');
});
test('failed delete retains card; account switch or non-draft scope sends no delete',async()=>{
 const x=deletionPage();x.api.request=async()=>{throw Error('草稿已更新');};let pending=x.p.deleteDraft(x.event);x.confirm();await pending;assert.equal(x.p.data.rows.length,1);assert.match(x.p.data.error,/草稿已更新/);
 const y=deletionPage();pending=y.p.deleteDraft(y.event);y.changeAccount();y.confirm();await pending;assert.equal(y.calls.length,0);y.p.data.scope='mine';await y.p.deleteDraft(y.event);assert.equal(y.calls.length,0);
});

test('expense red trash keeps removal, upload protection and remaining expense amounts',()=>{
 const p=load('form',{onClear(){}});p.data.items=[{amount:'113.00',attachments:[{id:'first'}]},{amount:'20.50',attachments:[{id:'second'}]}];const e={currentTarget:{dataset:{i:0}}};p.data.uploading=true;p.remove(e);assert.equal(p.data.items.length,2);p.data.uploading=false;p.remove(e);assert.equal(p.data.items.length,1);assert.equal(p.data.items[0].attachments[0].id,'second');assert.equal(p.data.total,'20.50');
 const w=fs.readFileSync(path.join(__dirname,'../pages/reimbursements/form.wxml'),'utf8');assert.match(w,/class="delete-icon-button" aria-label="删除费用/);assert.match(w,/canRemove:items.length>1/);assert.match(w,/bindtap="removeFile">移除/);const css=fs.readFileSync(path.join(__dirname,'../pages/reimbursements/common.wxss'),'utf8');assert.match(css,/color:#d93025/);
});

test('multi-ticket evidence creates editable expenses once and preserves manual edits on retry',async()=>{
 const file={id:'pdf',name:'多票.pdf'},candidates=[{id:'1-1',page:1,amount:'10.00',description:'发票 A',number:'A12345678'},{id:'2-1',page:2,amount:'20.00',description:'发票 B',number:'B12345678'}];
 const p=load('form',{onClear(){},epoch:()=>1,request:async()=>({status:'completed',result:{items:candidates}})});
 p.data.items=[{key:'row',description:'',amount:'',invoice_date:'',attachments:[file],failed:[]}];
 await p.recognizeEvidence(file);assert.equal(p.data.items.length,2);assert.equal(p.data.total,'30.00');
 p.data.items[0].amount='12.00';p.data.items[0].description='手工确认';await p.recognizeEvidence(file,true);
 assert.equal(p.data.items.length,2);assert.equal(p.data.items[0].amount,'12.00');assert.equal(p.data.items[0].description,'手工确认');assert.equal(p.draftPayload().items[1].evidence_source.candidate_id,'2-1');
});
test('evidence does not repartition a manually filled expense and ignores late account responses',async()=>{
 const file={id:'pdf',name:'票.pdf'};let epoch=1,finish;const p=load('form',{onClear(){},epoch:()=>epoch,request:()=>new Promise(r=>finish=r)});
 p.data.items=[{key:'r',description:'手填',amount:'9.00',attachments:[file],failed:[]}];
 let call=p.recognizeEvidence(file);finish({status:'completed',result:{items:[{id:'1-1',amount:'10.00'}]}});await call;
 assert.equal(p.data.items.length,1);assert.equal(p.data.items[0].amount,'9.00');assert.match(file.recognitionError,/手工/);
 call=p.recognizeEvidence(file);epoch=2;finish({status:'completed',result:{items:[{id:'2-1',amount:'99.00'}]}});await call;assert.equal(p.data.items.length,1);
});
test('batch upload retries failed file in its original expense and leaves successful files intact',async()=>{
 let fail=true,n=0;const p=load('form',{onClear(){},epoch:()=>1,upload:async()=>{if(fail)throw Error('断网');return {file:{id:String(++n),name:'a.png',mime:'image/png'}};}});
 p.recognizeEvidence=async()=>{};
 const file={path:'/a.png',name:'a.png',size:2};await p.uploadAttachments([file]);assert.equal(p.data.items.length,1);assert.equal(p.data.attachmentCards[0].red,true);
 const retry=p.localFiles[0];p.localFiles=[];fail=false;await p.uploadAttachments([retry]);assert.equal(p.data.items.length,1);assert.equal(p.data.items[0].failed.length,0);assert.equal(p.data.items[0].attachments.length,1);
});
test('local preview works before upload and does not clear failure status',async()=>{
 let preview;const wx={openDocument:o=>{preview=o;o.success();},showToast(){}};
 const p=load('form',{onClear(){},epoch:()=>1},wx);
 const event={currentTarget:{dataset:{index:0}}};
 p.data.attachmentCards=[{name:'a.pdf',path:'/queued.pdf',red:true}];
 await p.previewAttachment(event);
 assert.equal(preview.filePath,'/queued.pdf');assert.equal(preview.showMenu,true);
 wx.openDocument=o=>o.fail();
 await p.previewAttachment(event);
 assert.equal(p.data.error,'PDF 预览失败');assert.equal(p.data.attachmentCards[0].red,true);
});
test('explicitly associating payment evidence removes generated duplicate expense but preserves target amount',async()=>{
 const invoice={id:'invoice',name:'发票.pdf'},payment={id:'payment',name:'付款.png',evidence_status:'attention'};
 const p=load('form',{onClear(){},epoch:()=>1,request:async()=>({status:'reviewed'})},{showActionSheet:o=>o.success({tapIndex:0}),showModal:o=>o.success({confirm:true})});
 p.data.items=[{key:'a',description:'原始发票',amount:'60.00',attachments:[invoice],failed:[]},{key:'b',description:'付款凭证',amount:'60.00',attachments:[payment],failed:[],evidence_source:{upload_id:'payment',candidate_id:'1-1'}}];
 p.refreshAttachments();p.associateEvidence({currentTarget:{dataset:{index:1}}});await new Promise(resolve=>setImmediate(resolve));
 assert.equal(p.data.items.length,1);assert.equal(p.data.items[0].amount,'60.00');assert.equal(p.data.items[0].attachments.length,2);assert.equal(payment.evidence_status,'reviewed');assert.equal(p.data.total,'60.00');
});
test('removing attachment while recognition is in flight prevents late expense insertion',async()=>{
 let finish;const p=load('form',{onClear(){},epoch:()=>1,request:()=>new Promise(r=>finish=r)});const file={id:'a'};p.data.items[0].attachments=[file];const call=p.recognizeEvidence(file);p.removeFile({currentTarget:{dataset:{i:0,j:0}}});finish({status:'completed',result:{items:[{id:'1-1',amount:'90.00'}]}});await call;assert.equal(p.data.items.length,1);assert.equal(p.data.items[0].amount,'');assert.equal(p.data.items[0].attachments.length,0);
});

test('expense attachment picker keeps album and PDF paths alongside chat images',()=>{
 let sheet,picker,album,uploaded;const p=load('form',{onClear(){}},{showActionSheet:o=>sheet=o,chooseMessageFile:o=>picker=o,chooseMedia:o=>album=o});
 p.upload=(i,f)=>uploaded={i,f};const event={currentTarget:{dataset:{i:'2'}}};p.choose(event);
 assert.deepEqual(Array.from(sheet.itemList),['拍照或相册','聊天中的 PDF 文件','聊天中的图片']);
 sheet.success({tapIndex:2});assert.equal(picker.type,'image');assert.equal(picker.extension,undefined);
 const file={path:'chat.jpg',name:'chat.jpg',size:1};picker.success({tempFiles:[file]});assert.equal(uploaded.i,2);assert.equal(uploaded.f,file);
 sheet.success({tapIndex:1});assert.equal(picker.type,'file');assert.deepEqual(Array.from(picker.extension),['pdf']);
 sheet.success({tapIndex:0});assert.deepEqual(Array.from(album.mediaType),['image']);
 album.success({tempFiles:[{tempFilePath:'album.png',size:1}]});assert.equal(uploaded.f.path,'album.png');
 sheet=null;p.pending={};p.choose(event);assert.equal(sheet,null);
});

test('the draft list distinguishes station confirmation from direct upload and keeps exceptions visible',async()=>{
 const payload={items:[{description:'出差',amount:'16.25',attachments:[{id:'pdf',evidence_status:'completed'}]}]};
 const rows=[{id:'station',batch_id:'one',batch_source:'invoice_station',payload},
  {id:'direct',batch_id:'two',batch_source:'upload',payload},
  {id:'incomplete',batch_id:'three',batch_source:'invoice_station',manual_review_count:1,payload}];
 const page=load('index',{onClear(){},query:()=>'',request:async url=>url==='/reimbursements/options'
  ?{capabilities:{submit:true},types:[]}:{records:{last_page:1,data:rows}}});
 page.data.scope='drafts';await page.refresh();
 assert.deepEqual(Array.from(page.data.rows,row=>[row.stationDraft,row.manualCount]),[[true,0],[false,0],[true,1]]);
 const template=fs.readFileSync(path.join(__dirname,'../pages/reimbursements/index.wxml'),'utf8');
 assert.match(template,/item.stationDraft\?'发票站':'AI批量识别创建'/);
 assert.match(template,/item.stationDraft\?'确认草稿 ›'/);
 const home=fs.readFileSync(path.join(__dirname,'../pages/index/index.wxml'),'utf8');
 assert.match(home,/workspace.has_station_drafts\?'批量报销草稿':'AI 草稿已完成'/);
 const station=fs.readFileSync(path.join(__dirname,'../pages/reimbursements/station.wxml'),'utf8');
 assert.match(station,/catchtap="openLinked"[^>]+>去确认草稿/);
});

test('finished batch cards disappear while drafts, progress and failed files remain visible',async()=>{
 let batches=[
  {id:'done',status:'completed',draft_count:1,failed_names:[]},
  {id:'review',status:'attention',draft_count:1,failed_names:[]},
  {id:'running',status:'processing',failed_names:[]},
  {id:'failed',status:'attention',draft_count:1,failed_names:[],manual_names:['bad.pdf']},
  {id:'upload',status:'uploading',total:3,uploaded:2,failed_names:[]},
  {id:'unassigned',status:'attention',draft_count:0,failed_names:['original.pdf'],manual_names:['old.pdf']},
  {id:'stale',status:'attention',draft_count:0,failed_names:[],manual_names:['old.pdf']}
 ];
 const draft={id:'draft',revision:1,batch_id:'done',unread:true,payload:{title:'已生成草稿',items:[{amount:'10.00'}]}};
 const api={onClear(){},query:()=>'',request:async url=>url==='/reimbursements/options'?{batch_enabled:true,capabilities:{submit:true},types:[]}:url.startsWith('/reimbursements/batches')?{records:{last_page:1,data:batches}}:{records:{last_page:1,data:[draft]}}};
 const p=load('index',api);p.data.scope='drafts';await p.refresh();
 assert.deepEqual(Array.from(p.data.batches,b=>b.id),['running','failed','upload','unassigned']);assert.equal(p.data.rows[0].id,'draft');assert.equal(p.data.rows[0].total,'10.00');assert.equal(p.data.rows[0].unread,true);
 const unassigned=p.data.batches.find(batch=>batch.id==='unassigned');
 assert.equal(unassigned.label,'1 份原件未生成草稿');
 assert.equal(unassigned.manual_names.length,0);
 assert.equal(p.data.batches.find(batch=>batch.id==='failed').label,'已整理，请查看草稿');
 batches=batches.map(b=>({...b,status:'completed',failed_names:[]}));await p.refresh();assert.equal(p.data.batches.length,0);assert.equal(p.data.rows.length,1);
 draft.payload.items=[{amount:'10.00',description:'',attachments:[{id:'pdf'}]}];draft.manual_review_count=0;
 await p.refresh();assert.equal(p.data.rows[0].manualCount,1);
 draft.payload.items[0].description='现场差旅';await p.refresh();assert.equal(p.data.rows[0].manualCount,0);
 const template=fs.readFileSync(path.join(__dirname,'../pages/reimbursements/index.wxml'),'utf8');assert.match(template,/scope==='drafts' && batches.length/);
});

test('only the drafts tab requests batches and clears the prompt after review or after the last draft leaves',async()=>{
 const calls=[];
 const draft={id:'active',batch_id:'batch',payload:{items:[{amount:'12.00'}]}};
 let drafts=[draft];
 let batch={status:'attention',draft_count:1,failed_names:[],manual_names:['original.pdf']};
 const api={onClear(){},query:()=>'',request:async url=>{
  calls.push(url);
  if(url==='/reimbursements/options')return {batch_enabled:true,capabilities:{submit:true},types:[]};
  const data=url.startsWith('/reimbursements/batches?')?[batch]:url.startsWith('/reimbursements/drafts?')?drafts:[];
  return {records:{data,last_page:1}};
 }};
 const p=load('index',api);
 for(const scope of ['mine','cc']){
  p.data.scope=scope;await p.refresh();
  assert.equal(p.data.batchEnabled,true);
 }
 assert.equal(calls.filter(url=>url.startsWith('/reimbursements/batches?')).length,0);
 p.data.scope='drafts';await p.refresh();
 assert.equal(p.data.batches.length,1);
 batch={...batch,status:'completed',manual_names:[]};await p.refresh();
 assert.equal(p.data.batches.length,0);assert.equal(p.data.rows.length,1);
 drafts=[];batch={...batch,status:'attention',draft_count:0,manual_names:['old.pdf']};await p.refresh();
 assert.equal(p.data.batches.length,0);assert.equal(p.data.rows.length,0);
 assert.equal(calls.filter(url=>url.startsWith('/reimbursements/batches?')).length,3);
});

test('leaving drafts while options are loading avoids a late batch request',async()=>{
 const calls=[];
 let resolveOptions;
 const options=new Promise(resolve=>{resolveOptions=resolve;});
 const page=load('index',{onClear(){},query:()=>'',request:async url=>{
  calls.push(url);
  return url==='/reimbursements/options'?options:{records:{data:[],last_page:1}};
 }});
 page.data.scope='drafts';
 const draftsRequest=page.refresh();
 page.data.scope='mine';
 const mineRequest=page.refresh();
 resolveOptions({batch_enabled:true,capabilities:{submit:true},types:[]});
 await Promise.all([draftsRequest,mineRequest]);
 assert.equal(calls.some(url=>url.startsWith('/reimbursements/batches?')),false);
});

test('batch draft groups expenses, shortens displayed notes and reuses completed results for shared attachments',async()=>{
 const items=Array.from({length:44},(_,i)=>({description:(i%2?'住宿费':'物流运单')+'\n来源：原始发票信息保留',amount:'100.00',attachments:[{id:'file'+i%5,evidence_status:'completed'}],evidence_source:{upload_id:'file'+i%5,candidate_id:String(i)}}));
 const draft={id:'batch-draft',batch_id:'batch',revision:1,payload:{title:'测试',note:'说明',type:'其他',cc:[],items}};
 const api={onClear:()=>()=>{},epoch:()=>1,request:async url=>url.endsWith('/options')?{types:['其他'],capabilities:{submit:true},users:[]}:{draft}};
 const p=load('form',api);const calls=[];p.recognizeEvidence=f=>{calls.push(f.id);f.evidenceLoaded=true;};p.onLoad({draft:'batch-draft'});await p.loaded;
 assert.ok(p.data.expenseGroups.every(group=>!group.open));assert.equal(p.data.expenseGroups.length,2);assert.equal(p.data.expenseGroups.reduce((s,g)=>s+g.cents,0),440000);assert.equal(calls.length,0);
 assert.ok(p.data.items.every(i=>Array.from(i.shortDescription).length<=20));assert.match(p.draftPayload().items[0].description,/来源/);
 p.editExpense({currentTarget:{dataset:{i:0}}});p.data.expenseEditor.amount='101.00';p.saveExpense();assert.equal(p.data.expenseGroups.reduce((s,g)=>s+g.cents,0),440100);assert.equal(calls.length,0);
 p.closed=true;clearTimeout(p.draftTimer);
});
test('500 originals open, save and retry as one complete draft within the page update budget',async()=>{
 const items=Array.from({length:500},(_,i)=>{
  const id='00000000-0000-4000-8000-'+String(i).padStart(12,'0');
  const invoice=i%5===0,number='2026121900000000'+String(i).padStart(4,'0');
  const name=invoice?'电子普通发票_铁路电子客票_'+number+'.pdf':'微信支付凭证_市内出行_订单号_'+number+'.jpg';
  const source={id:'1-1',page:1,region:'整页',category:'交通费',type:'差旅交通',kind:invoice?'invoice':'payment',
   voucher_label:invoice?'电子发票':'微信支付',description:invoice?'铁路电子客票':'市内出行',amount:'12.34',number,
   invoice_date:invoice?'2026-12-19':null,payment_date:invoice?null:'2026-12-19',warnings:[]};
  const attachment={id,name,mime:invoice?'application/pdf':'image/jpeg',size:102400,evidence_status:'completed',
   url:'/reimbursements/drafts/aaaa0000-0000-4000-8000-000000000000/files/'+id,
   evidence_result:{tier:'vision',status:'completed',items:[source],issues:[],pages:1,done_pages:[1]}};
  return {category:source.category,voucher_label:source.voucher_label,kind:source.kind,description:source.description+'\n来源：'+name,
   amount:source.amount,invoice_date:source.invoice_date,payment_date:source.payment_date,attachments:[attachment],
   evidence_source:{upload_id:id,candidate_id:source.id}};
 });
 const draft={id:'draft',batch_id:'batch',revision:1,payload:{title:'交通报销',note:'出差',type:'差旅交通',cc:[],items}};
 const saves=[],submissions=[],redirects=[],sizes=[];
 const api={epoch:()=>1,onClear:()=>()=>{},request:async(url,method,payload)=>{
  if(url.endsWith('/options'))return {types:['差旅交通'],capabilities:{submit:true},users:[]};
  if(url==='/reimbursements/drafts/draft'){
   if(method==='PUT'){saves.push(payload);return {draft:{revision:2}};}
   return {draft};
  }
  assert.equal(url,'/reimbursements');
  submissions.push(JSON.parse(JSON.stringify(payload)));
  if(submissions.length===1)throw Error('timeout');
  return {record:{id:99}};
 }};
 const p=load('form',api,{redirectTo:o=>redirects.push(o.url)});
 const setData=p.setData;
 p.setData=(patch,callback)=>{sizes.push(Buffer.byteLength(JSON.stringify(patch)));setData(patch,callback);};
 p.onLoad({draft:'draft'});await p.loaded;
 assert.equal(p.data.total,'6170.00');assert.equal(p.data.expenseGroups[0].fileCount,500);
 assert.equal(p.data.attachmentCards.length,500);assert.equal(p.data.nonstandardRows.length,400);
 assert.equal(p.data.rowViews[499].files[0].id,items[499].attachments[0].id);
 p.editExpense({currentTarget:{dataset:{i:499}}});p.data.expenseEditor.amount='12.35';p.saveExpense();
 assert.equal(p.data.expenseGroups[0].total,'6170.01');assert.equal(p.data.total,'6170.01');
 await p.submit();assert.match(p.data.error,/同一申请/);await p.submit();
 assert.equal(saves.length,1);assert.equal(saves[0].payload.items.length,500);
 assert.equal(submissions.length,2);assert.deepEqual(submissions[0],submissions[1]);
 assert.deepEqual(submissions[0].items.map(row=>row.attachments),items.map(row=>[row.attachments[0].id]));
 assert.equal(submissions[0].draft_revision,2);assert.equal(submissions[0].items[499].amount,'12.35');
 assert.deepEqual(redirects,['/pages/reimbursements/detail?id=99']);
 assert.ok(Math.max(...sizes)<1024*1024,'setData sizes: '+sizes.join(','));
});

test('large review lists retain the right originals and clear stale rows after removal',async()=>{
 const items=Array.from({length:500},(_,i)=>({
  description:'',amount:'',attachments:[{id:'file-'+i,name:'出差凭证'.repeat(25)+i+'.jpg',
   evidence_status:'attention',evidence_result:{items:[],issues:[{page:1,message:'识别失败，原件已保留，请核对后补录费用。'}]}}]
 }));
 const draft={id:'draft',batch_id:'batch',revision:1,payload:{title:'待核对',note:'',type:'其他',cc:[],items}};
 const p=load('form',{onClear:()=>()=>{},epoch:()=>1,request:async url=>url.endsWith('/options')?
  {types:['其他'],capabilities:{submit:true},users:[]}:{draft}});
 const setData=p.setData;
 p.setData=(patch,callback)=>{assert.ok(Buffer.byteLength(JSON.stringify(patch))<1024*1024);setData(patch,callback);};
 p.onLoad({draft:'draft'});await p.loaded;
 assert.equal(p.data.reviewRows.length,500);assert.equal(p.data.reviewRows[499].selected.id,'file-499');
 p.remove({currentTarget:{dataset:{i:1}}});clearTimeout(p.draftTimer);
 for(const key of ['items','attachmentCards','rowViews','reviewRows'])assert.equal(p.data[key].length,499,key);
 assert.equal(p.data.reviewRows[1].selected.id,'file-2');
 assert.equal(p.data.reviewRows[498].selected.cardIndex,498);
 assert.equal(p.data.attachmentCards[498].id,'file-499');assert.equal(p.data.reviewComplete,false);
});

test('manual PDF upload does not call recognition or replace entered description and amount',async()=>{
 let ai=0;const p=load('form',{onClear(){},epoch:()=>1,upload:async()=>({file:{id:'pdf',name:'票.pdf',mime:'application/pdf'}})});
 p.recognizeEvidence=()=>ai++;p.recognizeFile=()=>ai++;p.data.items[0].amount='120.00';p.data.items[0].description='邮费';
 await p.upload(0,{name:'票.pdf',path:'/test.pdf',size:20});assert.equal(ai,0);assert.equal(p.data.items.length,1);assert.equal(p.data.items[0].amount,'120.00');assert.equal(p.data.items[0].description,'邮费');assert.equal(p.data.items[0].attachments.length,1);
});

test('submission accepts a blank invoice date alongside a dated expense', async () => {
 const requests = [];
 const api = { onClear(){}, epoch:()=>1, request:async (url, method, payload) => {
  requests.push(payload);
  return {record:{id:9}};
 }};
 const page = load('form', api, {redirectTo(){}});
 page.allowed = true;
 Object.assign(page.data, {title:'出差', note:'交通费', items:['', '2026-12-01'].map((date, index) => ({
  description:'车票', amount:'10', invoice_date:date, attachments:[{id:String(index)}], failed:[]
 }))});
 page.data.items[1].description = '';
 page.data.title = '';
 page.data.items[1].attachments = [];
 page.data.items.forEach(item => { item.amount = ''; });
 await page.submit();
 assert.equal(requests.length, 0);
 assert.equal(page.data.error, '请填写有效的报销金额');
 page.data.items[1].amount = '13501';
 await page.submit();
 assert.equal(requests.length, 1);
 assert.equal(requests[0].manual_submission, true);
 assert.equal(requests[0].items[0].invoice_date, null);
 assert.equal(requests[0].items[1].invoice_date, '2026-12-01');
});

test('a retained unreadable PDF opens on editable expenses with its original attachment',async()=>{
 const attachment={id:'original',name:'出差发票.pdf',mime:'application/pdf',evidence_status:'attention',evidence_result:{items:[],issues:[{page:1,message:'请手工补录费用'}]}};
 const draft={id:'review',batch_id:'bulk',revision:1,payload:{title:'报销',type:'其他',cc:[],items:[{amount:'',description:'出差发票.pdf：请手工补录费用',attachments:[attachment]}]}};
 const p=load('form',{onClear:()=>()=>{},epoch:()=>1,request:async url=>url.endsWith('/options')?{types:['其他'],capabilities:{submit:true},users:[]}:{draft}});
 p.recognizeEvidence=()=>assert.fail('opening a retained original should not restart recognition');
 p.onLoad({draft:'review'});await p.loaded;
 assert.equal(p.data.reviewComplete,false);assert.equal(p.data.reviewRows.length,1);assert.equal(p.data.reviewRows[0].selected.name,attachment.name);assert.equal(p.data.items[0].amount,'');
 assert.equal(p.data.attachmentCards[0].name,'出差发票.pdf');assert.equal(p.data.attachmentCards[0].red,true);
 assert.match(p.data.attachmentCards[0].message,/手工补录/);
 p.closed=true;clearTimeout(p.draftTimer);
});

async function invoiceReview(t,items,choices=[true]){
 const calls=[],modals=[],toasts=[],redirects=[];
 const draft={id:'review',batch_id:'batch',revision:3,payload:{title:'核对',type:'其他',note:'出差',cc:[],items}};
 const api={epoch:()=>1,onClear:()=>()=>{},request:async(url,method,data)=>{
  if(url.endsWith('/options'))return {types:['其他'],capabilities:{submit:true},users:[]};
  if(!method)return {draft};
  calls.push({url,method,data});
  return {draft:{revision:data.revision+1},record:{id:42}};
 }};
 const page=load('form',api,{
  showModal(options){modals.push(options);options.success({confirm:choices.shift()});},
  showToast(options){toasts.push(options.title);},redirectTo(options){redirects.push(options.url);}
 });
 page.onLoad({draft:draft.id});await page.loaded;
 t.after(()=>{page.closed=true;clearTimeout(page.draftTimer);});
 const remove=id=>page.deleteInvoice({currentTarget:{dataset:{id}}});
 return {page,api,calls,modals,toasts,redirects,remove};
}

async function appendReview(t,recognize,rows=1){
 const fixture=await invoiceReview(t,Array.from({length:rows},(_,i)=>({
  amount:'10.10',description:'既有费用'+i,attachments:[{id:'old-'+i,name:'已核对.pdf',size:1024,evidence_status:'reviewed'}]
 })));
 const {api,page,calls}=fixture,request=api.request;
 const uploads=[];
 api.upload=async(url,filePath,data)=>{
  const context=JSON.parse(data.draft_context);
  uploads.push(context);
  assert.equal(context.revision,page.draftRevision);
  const name=filePath.split('/').pop();
  return {file:{name,id:'new-'+uploads.length,mime:name.endsWith('.pdf')?'application/pdf':'image/jpeg',size:20},draft:{revision:context.revision+2}};
 };
 api.request=async(url,method,data)=>{
  if(url.endsWith('/evidence'))return recognize(url,method,data);
  if(url.endsWith('/evidence/review')){
   calls.push({url,method,data});
   return {status:'reviewed'};
  }
  return request(url,method,data);
 };
 const append=async(...names)=>{
  await page.uploadAttachments(names.map(name=>({name,path:'/tmp/'+name,size:20})));
  await new Promise(resolve=>setImmediate(resolve));
 };
 const field=(key,value)=>page.editorField({currentTarget:{dataset:{key}},detail:{value}});
 return {...fixture,uploads,append,field};
}

test('appended failed receipt offers one manual expense, saves before review and submits the exact total',async t=>{
 const {page,append,field,calls,toasts}=await appendReview(t,()=>({status:'failed',result:null}));
 await append('手写收据.jpg');
 assert.equal(page.data.expenseEditor?.manualUploadId,'new-1');
 assert.equal(page.data.expenseEditor.files[0].name,'手写收据.jpg');
 assert.equal(page.data.total,'10.10');assert.equal(page.data.groupedCount,1);
 field('amount','0.00');field('description','打印资料');
 await page.saveExpense();assert.ok(page.data.expenseEditor.error);
 field('amount','2.01');field('description','  ');await page.saveExpense();
 assert.ok(page.data.expenseEditor.error);assert.equal(page.data.total,'10.10');
 field('categoryIndex',8);field('description','打印资料');
 const first=page.saveExpense();await page.saveExpense();await first;
 assert.equal(page.data.expenseEditor,null);assert.equal(page.data.reviewComplete,true);
 assert.equal(page.data.items.length,2);assert.equal(page.data.groupedCount,2);assert.equal(page.data.total,'12.11');
 assert.equal(page.data.expenseGroups.find(group=>group.description==='办公打印费').total,'2.01');
 assert.equal(calls.at(-2).method,'PUT');assert.equal(calls.at(-2).data.payload.items[1].amount,'2.01');
 assert.equal(calls.at(-1).url,'/reimbursements/uploads/new-1/evidence/review');
 assert.equal(calls.filter(call=>call.url.endsWith('/evidence/review')).length,1);
 assert.equal(page.data.items[1].attachments[0].evidence_status,'reviewed');assert.equal(toasts.length,1);
 assert.equal(calls.some(call=>call.url==='/reimbursements'),false);
 await page.submit();
 const sent=calls.at(-1).data;
 assert.equal(calls.at(-1).url,'/reimbursements');assert.equal(sent.items.length,2);
 assert.equal(sent.items[1].invoice_date,null);assert.equal(sent.items[1].description,'打印资料');
 assert.deepEqual(Array.from(sent.items[1].attachments),['new-1']);assert.equal(sent.items[1].evidence_source,undefined);
});

test('appended empty or incomplete results open in turn, deferral retains the original and a valid undated expense is automatic',async t=>{
 const responses=[
  {status:'completed',result:{items:[]}},
  {status:'attention',result:{items:[{id:'1-1',amount:null,description:'寄件',category:'邮寄物流费',kind:'payment',payment_date:'2026-12-10',voucher_label:'微信支付'}]}},
  {status:'completed',result:{items:[{id:'1-1',page:1,amount:'0.20',description:'收费站'}]}}
 ];
 const {page,append,field,calls}=await appendReview(t,()=>responses.shift());
 page.data.stationDraft=true;
 await append('空白.pdf','付款.jpg','车票.pdf');
 assert.equal(page.data.expenseEditor?.manualUploadId,'new-1');
 assert.equal(page.data.total,'10.30');assert.equal(page.data.reviewRows.length,2);
 field('amount','25');page.closeExpense();
 assert.equal(page.data.expenseEditor?.manualUploadId,'new-2');
 assert.equal(page.data.expenseEditor.amount,'');assert.equal(page.data.expenseEditor.date,'2026-12-10');
 assert.equal(page.data.expenseEditor.description,'寄件');
 assert.equal(page.data.items[1].amount,'');assert.equal(page.data.items[1].attachments[0].id,'new-1');
 field('amount','7.05');await page.saveExpense();
 assert.equal(page.data.expenseEditor,null);assert.equal(page.data.total,'17.35');
 assert.equal(page.data.reviewRows.length,1);assert.equal(page.data.nonstandardRows.length,1);
 assert.equal(page.data.items[2].payment_date,'2026-12-10');
 assert.equal(page.data.items[2].voucher_label,'微信支付');
 assert.equal(calls.filter(call=>call.url.endsWith('/evidence/review')).length,1);
 page.editExpense({currentTarget:{dataset:{i:1}}});
 assert.equal(page.data.expenseEditor.manualUploadId,'new-1');
 field('amount','3.13');field('description','收据');await page.saveExpense();
 assert.equal(page.data.total,'20.48');assert.equal(page.data.items.length,4);
 assert.equal(page.data.reviewComplete,true);
});

test('manual fallback preserves input on failed confirmation and retries without appending a second expense',async t=>{
 const {api,page,append,field,calls,toasts}=await appendReview(t,()=>{throw Error('识别请求失败');});
 await append('资料.pdf');
 assert.equal(page.data.expenseEditor?.manualUploadId,'new-1');
 field('amount','1.10');field('description','打印');
 const request=api.request;let offline=true,reviewFails=true;
 api.request=async(url,method,data)=>{
  if(method==='PUT'&&offline){offline=false;throw Error('草稿断线');}
  if(url.endsWith('/evidence/review')&&reviewFails){reviewFails=false;throw Error('确认失败');}
  return request(url,method,data);
 };
 await page.saveExpense();assert.equal(page.data.expenseEditor.amount,'1.10');
 assert.equal(calls.some(call=>call.url.endsWith('/evidence/review')),false);
 await page.saveExpense();assert.equal(page.data.expenseEditor.description,'打印');
 assert.equal(page.data.reviewComplete,false);assert.equal(toasts.length,0);
 await page.saveExpense();assert.equal(page.data.expenseEditor,null);
 assert.equal(page.data.items.length,2);assert.equal(page.data.total,'11.20');
 assert.equal(page.data.reviewComplete,true);assert.equal(toasts.length,1);
});

test('batch manual add and append work past 50 items and the old 200 MB cap without changing final row or leaving an empty expense',async t=>{
 const {page,append,uploads}=await appendReview(t,()=>({status:'completed',result:{items:[
  {id:'1-1',page:1,amount:'1.01',description:'住宿'},{id:'2-1',page:2,amount:'2.02',description:'餐费'}
 ]}}),50);
 const original=page.data.items.at(-1);
 page.add({});assert.equal(page.data.items.length,51);assert.equal(page.data.expenseEditor?.rowIndex,50);
 page.closeExpense();assert.equal(page.data.items.length,50);
 for(const row of page.data.items)row.attachments[0].size=5*1024*1024;
 page.refreshAttachments();
 await append('多页.pdf');
 assert.equal(uploads[0].item,50);assert.equal(page.data.items.length,52);
 assert.equal(page.data.items[49],original);assert.equal(original.amount,'10.10');assert.equal(original.attachments.length,1);
 assert.equal(page.data.total,'508.03');assert.equal(page.data.expenseEditor,null);
 const buttons=fs.readFileSync(path.join(__dirname,'../pages/reimbursements/form.wxml'),'utf8').split('class="batch-expense-actions">')[1].split('</view>')[0];
 assert.doesNotMatch(buttons,/items.length>=50\b/);
});

test('actual batch limit rejects manual add and file append before touching existing expenses or starting upload',async t=>{
 const {page,append,uploads}=await appendReview(t,()=>assert.fail('unexpected recognition'),500);
 page.add({});assert.equal(page.data.expenseEditor,null);assert.match(page.data.error,/500/);
 await append('满额.jpg');
 assert.equal(page.data.items.length,500);assert.equal(uploads.length,0);assert.equal(page.data.attachmentCards.length,500);
 assert.equal(page.data.items[499].attachments.length,1);assert.equal(page.data.pendingUploads.length,0);
});

test('late append failures wait for active editing and respect removed originals, hidden pages and account changes',async t=>{
 const pending=[];
 const {page,append,field,remove,api}=await appendReview(t,()=>new Promise(resolve=>pending.push(resolve)));
 const fail=async i=>{pending[i]({status:'failed'});await new Promise(resolve=>setImmediate(resolve));};
 await append('收据.jpg','补票.pdf','车票.pdf','交通图片.jpg');
 assert.equal(page.data.recognizingAppends,4);
 page.editExpense({currentTarget:{dataset:{i:0}}});field('description','正在手改');
 await fail(0);assert.equal(page.data.expenseEditor.description,'正在手改');
 assert.equal(page.data.recognizingAppends,3);
 page.saveExpense();assert.equal(page.data.expenseEditor.manualUploadId,'new-1');
 assert.equal(page.data.items[0].description,'正在手改');
 page.closeExpense();page.onHide();await fail(1);
 assert.equal(page.data.expenseEditor,null);
 page.onShow();assert.equal(page.data.expenseEditor.manualUploadId,'new-2');
 page.closeExpense();await remove('new-3');await fail(2);
 assert.equal(page.data.expenseEditor,null);assert.equal(page.data.items.length,4);
 assert.equal(page.data.recognizingAppends,1);
 api.epoch=()=>2;await fail(3);page.onShow();
 assert.equal(page.data.expenseEditor,null);assert.equal(page.data.total,'10.10');
});

test('append interrupted before transfer stays visible and retries on its original row',async t=>{
 const {api,page,append,uploads}=await appendReview(t,()=>({status:'failed'}));
 const request=api.request;let offline=true;
 api.request=async(url,method,data)=>{
  if(method==='PUT' && offline){offline=false;throw Error('草稿未保存');}
  return request(url,method,data);
 };
 await append('收据.jpg');
 assert.equal(uploads.length,0);assert.equal(page.data.expenseEditor,null);
 assert.equal(page.data.reviewRows[0].selected.failed,true);
 assert.equal(page.data.reviewRows[0].selected.message,'草稿未保存');
 page.retryEvidence({currentTarget:{dataset:{index:1}}});await new Promise(resolve=>setImmediate(resolve));
 assert.equal(page.data.expenseEditor?.manualUploadId,'new-1');
 assert.equal(page.data.items.length,2);assert.equal(page.data.recognizingAppends,0);
 assert.equal(page.data.items[1].failed.length,0);
});

test('an upload error stays retriable and a duplicate or partially usable original never suggests double billing',async t=>{
 const states=[
  {status:'attention',result:{items:[],issues:[{page:1,message:'本单已有相同文件，请移除重复附件，或确认仅作为补充凭证。'}]}},
  {status:'attention',result:{items:[{id:'1-1',page:1,amount:'4.05',description:'快递'},{id:'2-1',amount:null,description:'待查'}]}},
  {status:'completed',result:{items:[{id:'1-1',page:1,amount:'0.00',description:'复印'}]}}
 ];
 const {api,page,append}=await appendReview(t,()=>states.shift());
 const upload=api.upload;
 api.upload=async()=>{throw Error('上传中断');};
 await append('上传失败.jpg');assert.equal(page.data.expenseEditor,null);
 assert.equal(page.data.reviewRows[0].selected.failed,true);assert.equal(states.length,3);
 api.upload=upload;
 page.retryEvidence({currentTarget:{dataset:{index:1}}});await new Promise(resolve=>setImmediate(resolve));
 assert.equal(page.data.reviewRows[0].selected.id,'new-1');assert.match(page.data.reviewRows[0].selected.message,/相同文件/);
 await append('多页.pdf');assert.equal(page.data.expenseEditor,null);assert.equal(page.data.total,'14.15');
 assert.equal(page.data.items.length,3);assert.equal(page.data.reviewRows.length,2);
 await append('金额无效.jpg');assert.equal(page.data.expenseEditor?.manualUploadId,'new-3');
 assert.equal(page.data.expenseEditor.amount,'');assert.equal(page.data.total,'14.15');
});

test('draft conflict prevents acknowledging a failed original or replacing manual input',async t=>{
 const {api,page,append,field,toasts,calls}=await appendReview(t,()=>({status:'failed'}));
 await append('停车收据.jpg');field('amount','0.40');field('description','停车');
 api.request=async()=>{throw Object.assign(Error('草稿已更新'),{status:409});};
 await page.saveExpense();
 assert.equal(page.data.draftConflict,true);assert.equal(page.data.busy,false);
 assert.equal(page.data.expenseEditor.amount,'0.40');assert.equal(page.data.reviewComplete,false);
 assert.equal(calls.some(call=>call.url.endsWith('/evidence/review')),false);assert.equal(toasts.length,0);
});

test('large batch limits use distinct original counts and total bytes, leaving space for one last valid manual expense',async t=>{
 const {page,uploads,append,field}=await appendReview(t,()=>({status:'failed'}),499);
 page.add({});field('amount','0.01');field('description','手工新增');page.saveExpense();
 assert.equal(page.data.items.length,500);assert.equal(page.data.total,'5039.91');
 page.remove({currentTarget:{dataset:{i:499}}});
 page.data.items[0].attachments.push({id:'extra',name:'补充.jpg',size:1});
 page.refreshAttachments();await append('新文件.jpg');
 assert.match(page.data.error,/500 份原件/);assert.equal(uploads.length,0);
 page.data.items[0].attachments.pop();
 for(const row of page.data.items)row.attachments[0].size=3*1024*1024;
 page.refreshAttachments();await append('新文件.jpg');
 assert.match(page.data.error,/1 GB/);assert.equal(uploads.length,0);assert.equal(page.data.items.length,499);
});

test('station drafts open on editable totals and submit the station values only on explicit confirmation',async t=>{
 const original={id:'original',name:'车票.pdf',from_invoice_station:true,evidence_status:'reviewed'};
 const draft={id:'station',batch_source:'invoice_station',batch_id:'batch',revision:5,payload:{
  title:'出差',type:'其他',note:'拜访',cc:[],items:[
   {amount:'65.31',description:'站内手改',category:'交通费',attachments:[original],evidence_source:{upload_id:'original',candidate_id:'1-1'}},
   {amount:'2.59',description:'邮费',attachments:[{id:'second',name:'快递.jpg',from_invoice_station:true,evidence_status:'completed'}]}
  ]
 }};
 const calls=[];
 const page=load('form',{epoch:()=>1,onClear:()=>()=>{},request:async(url,method,data)=>{
  calls.push({url,method,data});
  if(url.endsWith('/options'))return {types:['其他'],capabilities:{submit:true},users:[]};
  if(url==='/reimbursements/drafts/station')return {draft};
  return {record:{id:7}};
 }},{redirectTo(){}});
 t.after(()=>{page.closed=true;clearTimeout(page.draftTimer);});
 page.onLoad({draft:draft.id});await page.loaded;
 assert.equal(page.data.stationDraft,true);assert.equal(page.data.total,'67.90');
 assert.equal(page.data.reviewComplete,true);assert.equal(page.data.reviewRows.length,0);
 assert.ok(page.data.expenseGroups.every(group=>!group.open));
 page.toggleGroup({currentTarget:{dataset:{category:'交通费'}}});
 assert.ok(page.data.expenseGroups.find(group=>group.description==='交通费').open);
 assert.equal(calls.length,2);assert.ok(calls.every(call=>!call.method));
 await page.submit();
 assert.equal(calls.length,3);assert.equal(calls[2].url,'/reimbursements');
 assert.equal(calls[2].data.items[0].description,'站内手改');assert.equal(calls[2].data.items[0].amount,'65.31');
 assert.equal(calls[2].data.items[0].evidence_source.upload_id,'original');
 assert.equal(calls[2].data.batch_review_confirmed,true);
 const wxml=fs.readFileSync(path.join(__dirname,'../pages/reimbursements/form.wxml'),'utf8');
 assert.match(wxml,/stationDraft\?'确认报销草稿':'?.*核对报销草稿/);
 assert.match(wxml,/stationDraft\?'确认并提交':'提交申请'/);
});

test('a pending station file is read only, missing details stay actionable and appended evidence still starts recognition',async t=>{
 const station={id:'s',name:'旧票.pdf',from_invoice_station:true,evidence_status:'processing'};
 const added={id:'new',name:'新票.pdf',evidence_status:'queued'};
 const incomplete={id:'failed',name:'缺失.pdf',from_invoice_station:true,evidence_status:'failed'};
 const draft={id:'mixed',batch_source:'invoice_station',batch_id:'batch',revision:1,payload:{type:'其他',cc:[],items:[
  {amount:'10.10',description:'原有费用',attachments:[station]},
  {amount:'',description:'',attachments:[added]},
  {amount:'',description:'',attachments:[incomplete]}
 ]}};
 const requests=[];
 const page=load('form',{epoch:()=>1,onClear:()=>()=>{},request:async(url,method)=>{
  if(url.endsWith('/options'))return {types:['其他'],capabilities:{submit:true},users:[]};
  if(url.endsWith('/mixed'))return {draft};
  requests.push([url,method]);
  return {status:'completed',result:{items:[{id:'1-1',page:1,amount:'12.34',description:'新增费用'}]}};
 }});
 t.after(()=>{page.closed=true;clearTimeout(page.draftTimer);});
 page.onLoad({draft:draft.id});await page.loaded;await Promise.resolve();
 assert.deepEqual(requests,[['/reimbursements/uploads/s/evidence',undefined],['/reimbursements/uploads/new/evidence','POST']]);
 assert.equal(page.data.items.length,3);assert.equal(page.data.items[0].amount,'10.10');
 assert.equal(page.data.items[1].amount,'12.34');assert.equal(page.data.reviewRows.length,1);
 assert.equal(page.data.reviewRows[0].selected.id,'failed');assert.equal(page.data.reviewComplete,false);
});

test('batch review removes all rows of the chosen upload, keeps a same-name invoice and submits its edited total',async t=>{
 const pdf={id:'pdf',name:'出差.pdf',evidence_status:'completed'};
 const rows=['0.10','0.20'].map((amount,i)=>({amount,description:i?'住宿':'交通',attachments:[pdf],evidence_source:{upload_id:'pdf',candidate_id:(i+1)+'-1'}}));
 rows.push({amount:'13.80',description:'手改车费',category:'交通费',attachments:[{...pdf,id:'keep'}]});
 const {page,calls,modals,toasts,remove}=await invoiceReview(t,rows);
 await remove('pdf');
 assert.match(modals[0].content,/出差\.pdf.*2 笔费用.*¥0\.30/s);
 assert.deepEqual(toasts,['已从草稿删除']);
 assert.equal(calls.length,1);assert.equal(calls[0].method,'PUT');assert.equal(calls[0].data.revision,3);
 assert.equal(calls[0].data.payload.items.length,1);
 assert.deepEqual(Array.from(calls[0].data.payload.items[0].attachments),['keep']);
 assert.equal(page.data.attachmentCards.length,1);assert.equal(page.data.attachmentCards[0].id,'keep');
 assert.equal(page.data.total,'13.80');assert.equal(page.data.expenseGroups[0].total,'13.80');
 assert.equal(page.data.groupedCount,1);assert.equal(page.data.items[0].description,'手改车费');
 await page.submit();
 assert.equal(calls[1].method,'POST');assert.equal(calls[1].data.draft_revision,4);
 assert.equal(calls[1].data.items.length,1);assert.equal(calls[1].data.items[0].amount,'13.80');
});

test('removing an unreadable invoice clears its red card, preserves nonstandard evidence and allows cancellation',async t=>{
 const {page,remove,calls,modals}=await invoiceReview(t,[
  {amount:'',description:'',attachments:[{id:'failed',name:'坏票.pdf',evidence_status:'failed'}]},
  {amount:'6.66',description:'快递',kind:'payment',payment_date:'2026-12-01',attachments:[{id:'ok',name:'支付.jpg'}]}
 ],[false,true]);
 await remove('failed');assert.equal(calls.length,0);assert.equal(page.data.reviewRows.length,1);
 await remove('failed');assert.match(modals[1].content,/1 笔费用.*¥0\.00/);
 assert.equal(page.data.reviewRows.length,0);assert.equal(page.data.reviewComplete,true);
 assert.equal(page.data.nonstandardRows[0].payment_date,'2026-12-01');
 assert.equal(page.data.total,'6.66');assert.equal(page.data.attachmentCards.length,1);
 const wxml=fs.readFileSync(path.join(__dirname,'../pages/reimbursements/form.wxml'),'utf8');
 assert.match(wxml,/data-id="{{file.id}}" catchtap="deleteInvoice"/);
 assert.match(wxml,/is="deleteInvoice" data="{{file:row.selected}}"/);
 assert.match(wxml,/is="deleteInvoice" data="{{file:row.files\[0\]}}"/);
 assert.match(wxml,/wx:if="{{batchId}}" is="deleteInvoice" data="{{file}}"/);
});

test('supporting attachments do not deduct the primary expense and survive deletion of the source',async t=>{
 const row=()=>({amount:'17.15',description:'住宿',attachments:[{id:'source',name:'票.pdf'},{id:'support',name:'付款.jpg'}],evidence_source:{upload_id:'source',candidate_id:'1-1'}});
 const supplemental=await invoiceReview(t,[row()]);
 await supplemental.remove('support');
 assert.equal(supplemental.page.data.total,'17.15');assert.match(supplemental.modals[0].content,/金额不变/);
 assert.equal(supplemental.page.data.items[0].evidence_source.upload_id,'source');
 const primary=await invoiceReview(t,[row()]);
 await primary.remove('source');
 assert.equal(primary.page.data.total,'0.00');assert.equal(primary.page.data.reviewRows[0].selected.id,'support');
 assert.equal(primary.page.data.items[0].evidence_source,undefined);assert.equal(primary.page.data.items[0].amount,'');
 assert.match(primary.modals[0].content,/1 份附件保留/);
});

test('last invoice requires separate draft deletion approval and uses the stored revision',async t=>{
 const {page,calls,modals,redirects,remove}=await invoiceReview(t,[
  {amount:'9',description:'打车',attachments:[{id:'last',name:'行程.pdf'}]}
 ],[true,false,true,true]);
 await remove('last');assert.equal(calls.length,0);assert.equal(page.data.items.length,1);
 assert.match(modals[1].title,/删除整份草稿/);
 await remove('last');assert.equal(calls.length,1);assert.equal(calls[0].method,'DELETE');assert.equal(calls[0].data.revision,3);
 assert.equal(page.draftRevision,0);assert.match(redirects[0],/scope=drafts/);
});

test('rejected removal restores rows and totals, and stale, manual and busy forms cannot delete',async t=>{
 const {page,api,remove,modals,toasts}=await invoiceReview(t,['a','b'].map(id=>({amount:'5.01',description:id,attachments:[{id,name:id+'.pdf'}]})));
 page.data.batchId=null;await remove('a');
 page.data.batchId='batch';page.data.uploading=true;await remove('a');page.data.uploading=false;
 await remove('stale');assert.equal(modals.length,0);
 api.request=async()=>{throw Object.assign(Error('草稿已更新'),{status:409});};
 await remove('a');assert.equal(page.data.draftConflict,true);assert.equal(page.data.total,'10.02');
 assert.equal(page.data.attachmentCards.length,2);assert.equal(page.data.items.length,2);assert.equal(toasts.length,0);
 await remove('a');assert.equal(modals.length,1);
});

test('interrupted invoice removal retries the same revision without deducting twice',async t=>{
 const {page,api,remove,toasts}=await invoiceReview(t,['a','b'].map(id=>({amount:'31.05',description:id,attachments:[{id,name:id+'.pdf'}]})));
 const requests=[];
 api.request=async(url,method,data)=>{
  requests.push(data);
  if(requests.length===1)throw Error('网络中断');
  return {draft:{revision:4}};
 };
 await remove('a');
 assert.match(page.data.draftStatus,/保存失败/);assert.equal(toasts.length,0);assert.equal(page.draftRevision,3);
 await page.flushDraft();
 assert.equal(requests.length,2);assert.equal(requests[0],requests[1]);
 assert.equal(page.draftRevision,4);assert.equal(page.data.total,'31.05');assert.equal(page.data.draftStatus,'已保存');
 assert.deepEqual(Array.from(requests[1].payload.items[0].attachments),['b']);
});

test('a change while confirming invalidates the original deduction and a new session never persists it',async t=>{
 const {page,api,remove,calls,modals}=await invoiceReview(t,['a','b'].map(id=>({amount:'4.50',description:id,attachments:[{id,name:id+'.pdf'}]})),[true,true]);
 const first=remove('a');
 page.itemInput({currentTarget:{dataset:{i:0,key:'amount'}},detail:{value:'8.01'}});
 await first;
 assert.match(page.data.error,/重新确认/);assert.equal(page.data.total,'12.51');assert.equal(page.data.items.length,2);
 assert.ok(calls.every(call=>call.data.payload.items.length===2));
 const count=calls.length;
 const second=remove('a');api.epoch=()=>2;await second;
 assert.equal(modals.length,2);assert.equal(calls.length,count);assert.equal(page.data.items.length,2);
});

test('bulk review keeps originals on their own expense, folds after three, and retains expansion across edits',async()=>{
 const files=Array.from({length:4},(_,i)=>({id:'f'+i,name:'原件'+i+'.pdf',mime:'application/pdf',evidence_status:'completed'}));
 const items=[{description:'住宿费',amount:'100.00',attachments:files.slice(0,3)},
  {description:'名片制作',amount:'10.00',attachments:[files[0]]},
  {description:'',amount:'',attachments:[{...files[3],mime:'image/png',evidence_status:'failed'}]}];
 const draft={id:'layout',batch_id:'batch',revision:1,payload:{title:'分类核对',note:'',type:'其他',cc:[],items}};
 const api={onClear:()=>()=>{},epoch:()=>1,request:async url=>url.endsWith('/options')?{types:['其他'],capabilities:{submit:true},users:[]}:{draft}};
 const p=load('form',api);p.onLoad({draft:'layout'});await p.loaded;
 assert.equal(p.data.reviewRows.length,1);assert.equal(p.data.reviewRows[0].open,true);assert.equal(p.data.reviewRows[0].attentionCount,1);
 assert.deepEqual(Array.from(p.data.expenseGroups,g=>g.open),[false,false]);
 const tap=(dataset)=>({currentTarget:{dataset}});
 p.toggleGroup(tap({category:'住宿费'}));assert.equal(p.data.expenseGroups[0].open,true);
 assert.equal(p.data.expenseGroups[1].open,false);
 p.toggleFiles(tap({i:2}));assert.equal(p.data.reviewRows[0].open,true);
 assert.equal(p.data.rowViews[0].files[0].cardIndex,p.data.rowViews[1].files[0].cardIndex);
 assert.equal(p.data.reviewRows[0].files[0].id,'f3');
 p.itemInput({...tap({i:2,key:'description'}),detail:{value:'酒店房费'}});
 assert.equal(p.data.expenseGroups[0].fileCount,3);assert.equal(p.data.reviewRows[0].files[0].id,'f3');
 p.itemInput({...tap({i:2,key:'description'}),detail:{value:''}});
 p.itemInput({...tap({i:1,key:'description'}),detail:{value:'顺丰快递'}});
 assert.deepEqual(Array.from(p.data.expenseGroups,g=>g.description),['住宿费','邮寄物流费']);
 p.itemInput({...tap({i:1,key:'amount'}),detail:{value:'1.21'}});
 assert.equal(p.data.expenseGroups[1].total,'1.21');assert.equal(p.data.total,'101.21');assert.equal(p.data.reviewRows[0].open,true);
 assert.equal(p.draftPayload().items[1].attachments[0],'f0');
 const w=fs.readFileSync(path.join(__dirname,'../pages/reimbursements/form.wxml'),'utf8');
 assert.doesNotMatch(w,/wx:for="{{attachmentCards}}"/);assert.ok(w.indexOf('data-key="amount"')<w.indexOf('wx:for="{{row.files}}"'));
 p.closed=true;clearTimeout(p.draftTimer);
});

test('editing a nonstandard payment preserves the payment date, exact category and attached original',()=>{
 const p=load('form',{epoch:()=>1,onClear(){}});
 p.data.batchId='batch';p.data.items=[{key:'original',amount:'8.75',description:'寄资料',kind:'payment',voucher_label:'微信支付',payment_date:'2026-12-01',invoice_date:'',attachments:[{id:'file'}],failed:[]}];
 p.refreshAttachments();p.editExpense({currentTarget:{dataset:{i:0}}});
 assert.equal(p.data.expenseEditor.date,'2026-12-01');
 Object.assign(p.data.expenseEditor,{amount:'12.08',description:'快递样本',date:'2026-12-02',categoryIndex:6});
 p.saveExpense();p.refreshAttachments();
 assert.equal(p.data.total,'12.08');assert.equal(p.data.expenseGroups[0].description,'邮寄物流费');
 const row=p.draftPayload().items[0];
 assert.equal(row.payment_date,'2026-12-02');assert.equal(row.invoice_date,null);assert.deepEqual(Array.from(row.attachments),['file']);
 p.filterExpenses({currentTarget:{dataset:{filter:'nonstandard'}}});assert.equal(p.data.nonstandardOnly,true);assert.equal(p.data.nonstandardRows[0].voucherTone,'payment');
 p.editExpense({currentTarget:{dataset:{i:0}}});p.data.expenseEditor.amount='0';p.saveExpense();assert.equal(p.data.items[0].amount,'12.08');
});

test('historical receipt without a voucher label is filterable and explicitly merging it keeps the invoice total',async()=>{
 const api={epoch:()=>1,onClear(){},request:async()=>({})};
 const p=load('form',api,{
  showActionSheet:options=>options.success({tapIndex:0}),
  showModal:options=>options.success({confirm:true})
 });
 p.data.batchId='original-batch';
 p.data.items=[
  {key:'invoice',kind:'invoice',amount:'60.00',description:'寄件',attachments:[{id:'i'}],failed:[]},
  {key:'old',kind:'receipt',amount:'60.00',description:'纸质收据',attachments:[{id:'r'}],failed:[]}
 ];
 p.refreshAttachments();
 assert.equal(p.data.reviewComplete,true);
 assert.deepEqual(Array.from(p.data.nonstandardRows,row=>[row.key,row.voucherTone]),[['old','receipt']]);
 p.associateEvidence({currentTarget:{dataset:{index:1,source:'old'}}});
 await new Promise(resolve=>setImmediate(resolve));
 assert.equal(p.data.total,'60.00');
 assert.equal(p.data.items.length,1);
 assert.deepEqual(Array.from(p.data.items[0].attachments,file=>file.id),['i','r']);
});

test('approval timeline distinguishes completed, current and unexecuted nodes',()=>{
 const oa=common();
 const record={status:'pending',node_index:1,flow:{nodes:['部门','财务','归档'].map(name=>({name,people:[]}))}};
 const tones=status=>Array.from(oa.display({...record,status}).nodes,node=>node.tone);
 assert.deepEqual(tones('pending'),['done','current','inactive']);
 assert.deepEqual(tones('approved'),['done','done','done']);
 assert.deepEqual(tones('rejected'),['done','rejected','inactive']);
 assert.deepEqual(tones('withdrawn'),['done','inactive','inactive']);
});

test('review confirmation regroups expenses and the invoice editor updates or clears its date',async()=>{
 const draft={id:'review',batch_id:'batch',revision:1,payload:{type:'其他',title:'差旅报销',cc:[],items:[
  {amount:'18.00',description:'差旅',kind:'invoice',invoice_date:'2026-12-01',attachments:[{id:'invoice',evidence_status:'completed'}]},
  {amount:'',description:'',voucher_label:'快递发货单',attachments:[{id:'waybill',evidence_status:'attention'}]}
 ]}};
 let confirmed;const calls=[];
 const api={onClear:()=>()=>{},epoch:()=>1,request:async(url,method)=>{
  if(url.endsWith('/options'))return {types:['其他'],capabilities:{submit:true},users:[]};
  if(method==='POST')calls.push(url);
  return {draft};
 }};
 const p=load('form',api,{showActionSheet:options=>options.success({tapIndex:0}),showModal:options=>{confirmed=options.success;}});
 p.onLoad({draft:'review'});await p.loaded;
 const event=(dataset,value)=>({currentTarget:{dataset},detail:{value}});
 try {
  await p.submit();assert.match(p.data.error,/红点附件/);assert.deepEqual(calls,[]);
  p.resolveEvidence(event({index:1}));assert.equal(confirmed,undefined);
  p.setCategory(event({i:1},6));
  p.itemInput(event({i:1,key:'amount'},'11.20'));
  p.itemInput(event({i:1,key:'description'},'寄送资料'));
  assert.equal(p.data.reviewRows.length,1);
  p.resolveEvidence(event({index:1}));await confirmed({confirm:true});
  assert.deepEqual(calls,['/reimbursements/uploads/waybill/evidence/review']);
  assert.equal(p.data.reviewRows.length,0);assert.equal(p.data.reviewComplete,true);
  assert.equal(p.data.expenseGroups.find(g=>g.description==='邮寄物流费').total,'11.20');
  assert.equal(p.data.total,'29.20');
  p.filterExpenses(event({filter:'nonstandard'}));
  assert.deepEqual(Array.from(p.data.nonstandardRows,r=>r.voucherTone),['waybill']);
  p.editExpense(event({i:0}));
  p.editorField(event({key:'categoryIndex'},'3'));
  p.editorField(event({key:'amount'},'20.05'));
  p.editorField(event({key:'description'},'改'.repeat(25)));
  p.editorField(event({key:'date'},'2026-12-08'));p.saveExpense();
  let invoice=p.draftPayload().items[0];
  assert.equal(invoice.description,'改'.repeat(20));assert.equal(invoice.category,'交通费');
  assert.equal(invoice.invoice_date,'2026-12-08');assert.equal(p.data.total,'31.25');
  p.editExpense(event({i:0}));p.clearEditorDate();p.saveExpense();invoice=p.draftPayload().items[0];
  assert.equal(invoice.invoice_date,null);assert.deepEqual(Array.from(invoice.attachments),['invoice']);
  p.data.items[0].attachments[0].evidence_status='processing';p.refreshAttachments();
  await p.submit();assert.match(p.data.error,/请等待识别/);assert.equal(calls.length,1);
  p.data.items[0].attachments[0].evidence_status='completed';p.refreshAttachments();
  p.associateEvidence(event({index:1,source:p.data.items[1].key}));await confirmed({confirm:true});
  assert.equal(p.data.items.length,1);assert.equal(p.data.total,'20.05');
  assert.deepEqual(Array.from(p.draftPayload().items[0].attachments),['invoice','waybill']);
 } finally {p.closed=true;clearTimeout(p.draftTimer);}
});

const financeOptions={
 types:['其他'],capabilities:{submit:true},finance_cc:[{id:7,name:'财务甲'},{id:8,name:'财务乙'}],
 users:[{id:2,name:'同事'},{id:7,name:'财务甲'},{id:8,name:'财务乙'}]
};
const expenseForCc=()=>({description:'差旅',amount:'25.00',invoice_date:'',attachments:[{id:'ticket'}],failed:[]});

test('new applications display locked finance CC separately and submit only voluntary recipients, including with no finance users',async()=>{
 const template=fs.readFileSync(path.join(__dirname,'../pages/reimbursements/form.wxml'),'utf8');
 assert.match(template,/<checkbox checked="{{true}}" disabled="{{true}}"\/>财务（自动知会）/);
 assert.ok(template.indexOf('财务（自动知会）')<template.indexOf('bindchange="cc"'));
 assert.match(template,/bindtap="removeUnavailableCc"/);
 for(const hasFinance of [true,false]){
  const options=hasFinance?financeOptions:{...financeOptions,finance_cc:[],users:[financeOptions.users[0]]};
  let submitted;
  const p=load('form',{onClear(){},epoch:()=>1,request:async(url,method,data)=>{
   if(url.endsWith('/options'))return options;
   if(url.endsWith('/drafts'))return {records:{data:[]}};
   submitted=data;return {record:{id:1}};
  }},{redirectTo(){}});
  p.onLoad({});await p.loaded;
  assert.equal(p.data.financeNames,hasFinance?'财务甲、财务乙':'当前无可用财务账号');
  assert.deepEqual(Array.from(p.data.users,user=>user.id),[2]);
  assert.deepEqual(Array.from(p.draftPayload().cc),[]);
  p.cc({detail:{value:['2','7']}});
  assert.equal(p.data.users[0].checked,true);
  p.setData({note:'差旅报销',items:[expenseForCc()]});
  await p.submit();assert.deepEqual(Array.from(submitted.cc),[2]);
 }
});

test('editing additional draft CC preserves explicit finance and unavailable IDs until the unavailable choice is removed',async()=>{
 const draft={id:'d1',revision:5,payload:{type:'其他',title:'草稿',note:'差旅',items:[expenseForCc()],cc:[7,2,99]}};
 let saved;
 const p=load('form',{onClear(){},epoch:()=>1,request:async(url,method,data)=>{
  if(url.endsWith('/options'))return financeOptions;
  if(method==='PUT'){saved=data;return {draft:{revision:6}};}
  return {draft};
 }});
 p.onLoad({draft:'d1'});await p.loaded;
 try {
  assert.equal(p.data.financeNames,'财务甲、财务乙');
  assert.equal(p.data.users.length,1);assert.equal(p.data.users[0].checked,true);
  assert.deepEqual(Array.from(p.data.unavailableCc,person=>person.id),['99']);
  p.cc({detail:{value:[]}});
  assert.deepEqual(Array.from(p.draftPayload().cc),[7,99]);
  p.removeUnavailableCc({currentTarget:{dataset:{id:'7'}}});
  assert.deepEqual(Array.from(p.draftPayload().cc),[7,99]);
  p.removeUnavailableCc({currentTarget:{dataset:{id:99}}});
  assert.equal(p.data.unavailableCc.length,0);
  await p.flushDraft();
  assert.deepEqual(Array.from(saved.payload.cc),[7]);assert.equal(saved.revision,5);
 } finally {clearTimeout(p.draftTimer);}
});

test('resubmission distinguishes prior manual CC from current automatic finance and clears names on account switch',async()=>{
 let epoch=1,clear;
 const record={title:'出差',note:'差旅',type:'其他',total_cents:2500,items:[expenseForCc()],cc:[{id:7,name:'财务甲'},{id:99,name:'前同事'}],flow:{finance_cc:[{id:9,name:'旧财务'}]},can_resubmit:true,reimbursement_id:6,number:3};
 const p=load('form',{onClear(callback){clear=callback;},epoch:()=>epoch,request:async url=>url.endsWith('/options')?financeOptions:{record}});
 p.onLoad({id:3});await p.loaded;
 assert.equal(p.data.financeNames,'财务甲、财务乙');assert.equal(p.data.unavailableCc[0].name,'前同事');
 p.cc({detail:{value:['2']}});
 assert.deepEqual(Array.from(p.draftPayload().cc),[7,99,2]);
 epoch++;clear();p.cc({detail:{value:['2']}});
 assert.equal(p.data.financeNames,'');assert.equal(p.data.unavailableCc.length,0);
 assert.equal(p.data.users.length,0);assert.equal(p.data.cc.length,0);
});

test('a late options response after account change cannot populate finance recipients or open a draft',async()=>{
 let resolve,epoch=1,calls=0;
 const p=load('form',{onClear(){},epoch:()=>epoch,request:()=>{calls++;return new Promise(done=>{resolve=done;});}});
 p.onLoad({draft:'d1'});epoch++;resolve(financeOptions);await p.loaded;
 assert.equal(calls,1);assert.equal(p.data.financeNames,'');assert.equal(p.ready,false);
});
