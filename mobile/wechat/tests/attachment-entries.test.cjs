const test=require('node:test'),assert=require('node:assert/strict'),fs=require('node:fs'),vm=require('node:vm'),path=require('node:path');
const tap=dataset=>({currentTarget:{dataset}});

function load(name){
 const read=extension=>fs.readFileSync(path.join(__dirname,'../pages',name+'.'+extension),'utf8');
 const calls=[];
 const attachments={
  open(file,options){calls.push(['preview',file.content_url,options?.localPath,options?.showMenu]);},
  share(file,options){calls.push(['share',file.content_url,options?.localPath,file.name]);},
 };
 const common={uuid:()=>'row',download:(url,name)=>calls.push(['zip',url,name])};
 const api={epoch:()=>1};
 let page;
 vm.runInNewContext(read('js'),{
  Page:definition=>page=definition,wx:{showToast(){}},require:n=>n.endsWith('/attachments')?attachments:n.endsWith('/api')?api:n==='./common'?common:{}
 });
 page.setData=patch=>Object.assign(page.data,patch);
 const wxml=read('wxml');
 const shares=wxml.match(/<[^<>]*data-action="share"[^<>]*>/g)||[];
 return {page,calls,attachments,wxml,shares};
}

test('read-only contract viewers can preview the row or share only the selected file',async()=>{
 const {page,calls,wxml,shares}=load('detail/detail');
 const file=id=>({name:'合同.pdf',kind:'pdf',content_url:'/content/'+id,download_url:'/download/'+id});
 page.data.contracts=[{id:'a',files:[file(1),file(2)]},{id:'b',files:[file(3),file(4)]}];
 const target={contract:'b',index:1};
 await page.attachment(tap(target));
 await page.attachment(tap({...target,action:'share'}));
 assert.deepEqual(calls,[['preview','/content/4',undefined,true],['share','/content/4',undefined,'合同.pdf']]);
 assert.equal(page.data.canUpload,false);
 assert.match(wxml,/class="contract-file"[^>]*bindtap="attachment"/);
 assert.ok(shares.some(tag=>tag.includes('catchtap="attachment"')&&tag.includes('data-contract="{{item.id}}"')&&tag.includes('data-index="{{fileIndex}}"')));
});

test('reimbursement originals and expense rows share the selected download while preview and ZIP stay distinct',async()=>{
 const {page,calls,wxml,shares}=load('reimbursements/detail');
 const file=id=>({id,name:'付款.png',mime:'image/png',preview_url:'/inline/'+id,download_url:'/download/'+id});
 page.data.record={reimbursement_id:7,number:2,zip_url:'/zip/2',items:[{attachments:[file(1)]},{attachments:[file(2),file(3)]}]};
 for(const action of ['preview','download','share'])await page.file(tap({action,i:1,j:1}));
 await page.zip();
 assert.deepEqual(calls,[
  ['preview','/inline/3',undefined,true],['share','/download/3',undefined,'付款.png'],
  ['share','/download/3',undefined,'付款.png'],['zip','/zip/2','BX-7-V2-发票.zip']
 ]);
 assert.equal(page.data.busy,false);
 assert.equal(page.data.canApprove,false);
 assert.match(wxml,/data-action="download"[^>]*>下载\s*\/\s*分享/);
 assert.ok(shares.some(tag=>tag.includes('catchtap="file"')&&tag.includes('data-i="{{item.i}}"')&&tag.includes('data-j="{{item.j}}"')));
});

test('failed sharing releases the page for preview and preserves pending approval input',async()=>{
 const {page,calls,attachments}=load('reimbursements/detail');
 page.data.record={items:[{attachments:[{name:'票.pdf',mime:'application/pdf',preview_url:'/inline',download_url:'/file'}]}]};
 page.data.canApprove=true;
 page.data.decisionNote='核对中';
 attachments.share=async()=>{throw Error('当前账号无权访问');};
 await page.file(tap({action:'share',i:0,j:0}));
 assert.equal(page.data.error,'当前账号无权访问');
 assert.equal(page.data.busy,false);
 assert.equal(page.data.decisionNote,'核对中');
 assert.equal(page.data.canApprove,true);
 await page.file(tap({action:'preview',i:0,j:0}));
 assert.deepEqual(calls,[['preview','/inline',undefined,true]]);
});

test('draft shares use the chosen local source or restored upload without changing review state',async()=>{
 const {page,calls,shares}=load('reimbursements/form');
 page.data.attachmentCards=[{name:'车票.pdf',path:'/queued.pdf',red:true},{name:'车票.pdf',id:'abc',mime:'application/pdf'}];
 const before=structuredClone(page.data.attachmentCards);
 await page.previewAttachment(tap({action:'share',index:0}));
 await page.previewAttachment(tap({index:1}));
 await page.previewAttachment(tap({action:'share',index:1}));
 assert.equal(calls.length,3);
 assert.deepEqual(calls[0].slice(2),['/queued.pdf','车票.pdf']);
 assert.equal(calls[0][0],'share');
 assert.deepEqual(calls.slice(1),[
  ['preview','/reimbursements/uploads/abc/preview',undefined,true],
  ['share','/reimbursements/uploads/abc/preview',undefined,'车票.pdf']
 ]);
 assert.deepEqual(page.data.attachmentCards,before);
 assert.ok(shares.some(tag=>tag.includes('tap="previewAttachment"')&&tag.includes('data-index="{{file.cardIndex}}"')));
});

test('a changed draft index and duplicate taps cannot forward another receipt',async()=>{
 const {page,attachments}=load('reimbursements/form');
 page.data.attachmentCards=[{name:'票.pdf',key:'new',id:'new',mime:'image/png'}];
 const chosen=[];
 let finish;
 attachments.share=file=>new Promise(resolve=>{chosen.push(file.kind);finish=resolve;});
 const share=key=>page.previewAttachment(tap({index:0,action:'share',key}));
 await share('old');
 assert.equal(chosen.length,0);
 const pending=share('new');
 await share('new');
 assert.deepEqual(chosen,['image']);
 finish();
 await pending;
 assert.equal(page.openingAttachment,false);
});
