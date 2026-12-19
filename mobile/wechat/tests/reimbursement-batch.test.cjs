const test=require('node:test'),assert=require('node:assert/strict'),fs=require('node:fs'),vm=require('node:vm'),path=require('node:path');
function load(api={},wx={}){let p;const module={exports:{}};const context={module,require:()=>({onClear(){}}),wx:{}};vm.runInNewContext(fs.readFileSync(path.join(__dirname,'../pages/reimbursements/common.js'),'utf8'),context);api={epoch:()=>1,...api};vm.runInNewContext(fs.readFileSync(path.join(__dirname,'../pages/reimbursements/batch.js'),'utf8'),{Page:d=>p=d,require:n=>n.endsWith('/api')?api:n==='./common'?module.exports:{redirect:url=>wx.redirectTo({url})},wx,setTimeout,clearTimeout,console});p.data=JSON.parse(JSON.stringify(p.data));p.setData=d=>{for(const[k,v]of Object.entries(d)){const parts=k.replace(/\[(\d+)\]/g,'.$1').split('.');let node=p.data;for(const part of parts.slice(0,-1))node=node[part];node[parts.at(-1)]=v;}};p.epoch=1;p.requests=new Set();return p;}
test('five chat selections fill one 500-file batch and a 501st file leaves the selection intact',()=>{
 let picker;
 const p=load({},{showActionSheet:o=>o.success({tapIndex:0}),chooseMessageFile:o=>picker=o});
 assert.equal(p.data.maxBatchFiles,500);
 const wxml=fs.readFileSync(path.join(__dirname,'../pages/reimbursements/batch.wxml'),'utf8');
 assert.match(wxml,/单批上限 \{\{maxBatchFiles\}\} 份/);
 assert.match(wxml,/<text>已识别待报销 <text[^>]*>\{\{stationCount\}\}<\/text> 份（¥\{\{stationAmount\}\}）<\/text>/);
 assert.match(wxml,/每单最多选 \{\{maxBatchFiles\}\} 份/);
 assert.match(wxml,/每次最多选 100 份，可分次添加/);
 for(let selection=0;selection<5;selection++){
  p.choose();
  assert.equal(picker.count,100);
  picker.success({tempFiles:Array.from({length:100},(_,i)=>({name:i+'.pdf',path:selection+'/'+i,size:1}))});
  assert.equal(p.data.count,100*(selection+1));assert.equal(p.data.error,'');
 }
 const selected=p.data.local.map(file=>file.id);
 p.addFiles([{name:'额外凭证.jpg',path:'extra',size:1}]);
 assert.match(p.data.error,/最多 500 份/);assert.deepEqual(p.data.local.map(file=>file.id),selected);
 assert.equal(p.data.totalBytes,500);
});
test('batch accepts PDF and images up to one GiB without dropping prior selections',()=>{
 const p=load(),mib=1024*1024;
 p.addFiles([{name:'票.pdf',path:'1',size:20*mib},{name:'a.jpg',path:'2',size:4*mib},{name:'bad.zip',path:'3',size:40}]);
 assert.equal(p.data.local.length,2);assert.match(p.data.error,/PDF/);
 p.addFiles(Array.from({length:10},(_,i)=>({name:i+'.pdf',path:'n'+i,size:100*mib})));
 assert.equal(p.data.totalBytes,1024*mib);assert.equal(p.data.error,'');
 p.addFiles([{name:'extra.png',path:'extra',size:1}]);
 assert.equal(p.data.count,12);assert.equal(p.data.totalBytes,1024*mib);assert.match(p.data.error,/累计 1 GB/);
});
test('500 mixed reservations, five transfers, two large reads, failed files block handoff',async()=>{
 let active=0,largeActive=0,max=0,largeMax=0,started=0,groups=0,confirmed=0,manifest;
 const p=load({request:async(url,method,payload)=>{
  if(url.endsWith('/files/bulk')){groups++;assert.equal(payload.files.length,groups<=16?30:groups===17?20:1);return {files:payload.files.map(f=>({file_id:f.id,url:'signed'}))};}
  if(url.endsWith('/bulk-confirm')){assert.ok(payload.files.length<=10 && payload.files.length>0);confirmed+=payload.files.length;return {files:payload.files.map(id=>({file_id:id,confirmed:true}))};}
  manifest=payload.files;return {};
 }});
 p.data.local=Array.from({length:500},(_,i)=>({id:String(i),size:i%10===0?20000000:1}));
 p.put=async file=>{active++;if(file.size>10000000)largeActive++;max=Math.max(max,active);largeMax=Math.max(largeMax,largeActive);
  await new Promise(r=>setTimeout(r,1));active--;if(file.size>10000000)largeActive--;if(file.id==='3')throw Error('断网');};
 p.start=async()=>started++;await p.upload();
 assert.equal(manifest.length,500);assert.equal(groups,17);assert.equal(max,5);assert.equal(largeMax,2);
 assert.equal(confirmed,499);assert.equal(started,0);assert.match(p.data.error,/未上传成功/);
 p.put=async file=>assert.equal(file.id,'3');await p.upload();assert.equal(confirmed,500);assert.equal(started,1);
});
test('fully uploaded batch starts once after uploads and no work continues after account switch',async()=>{
 let epoch=1,started=0;const p=load({epoch:()=>epoch,request:async()=>({})});
 p.data.local=[{id:'a'}];p.uploadGroup=async files=>files.forEach(f=>f.done=true);p.start=async()=>started++;
 await p.upload();assert.equal(started,1);epoch=2;p.addFiles([{name:'x.pdf',path:'x',size:2}]);assert.equal(p.data.local.length,1);
});
test('TOS upload does not use application cookies and waits for confirmation',async()=>{
 const calls=[];const p=load({request:async(url,method,data)=>{calls.push(url);return {files:data.files.map(f=>typeof f==='string'?{file_id:f,confirmed:true}:{file_id:f.id,url:'https://bucket.tos-s3-cn-beijing.volces.com/a',headers:{'Content-Type':'application/pdf'}})};}},
 {getFileSystemManager:()=>({readFile:o=>o.success({data:new ArrayBuffer(2)})}),request:o=>{assert.equal(o.header.Cookie,undefined);assert.equal(o.method,'PUT');queueMicrotask(()=>o.success({statusCode:200}));return {abort(){}};}});
 const file={id:'f',name:'a.pdf',size:2,mime:'application/pdf'};p.data.local=[file];await p.uploadGroup([file],'/b');p.flushProgress();assert.equal(file.done,true);assert.deepEqual(calls,['/b/files/bulk','/b/files/bulk-confirm']);
});
test('all batch template actions exist and manual entry remains visible',()=>{const p=load();const wxml=fs.readFileSync(path.join(__dirname,'../pages/reimbursements/batch.wxml'),'utf8');for(const m of wxml.matchAll(/(?:bind(?:tap|input|change)|catchtouchmove)="([^"]+)"/g))assert.equal(typeof p[m[1]],'function',m[1]);const index=fs.readFileSync(path.join(__dirname,'../pages/reimbursements/index.wxml'),'utf8');assert.match(index,/bindtap="create"/);assert.match(index,/bindtap="batch"/);assert.doesNotMatch(wxml,/bindtap="submit"|聊天框/);});
test('after durable handoff user sees exit acknowledgement before opening drafts',async()=>{
 let target,modal,started=false;
 const p=load({request:async(path,method,data)=>{
  if(method==='POST'){assert.deepEqual(Object.keys(data),['files']);assert.deepEqual(Array.from(data.files),['a']);started=true;return {batch:{status:'processing'}};}
  return {batch:{status:'uploading',files:[{id:'a',status:'uploaded'}]}};
 }},{requestSubscribeMessage:()=>assert.fail('upload must not request subscription'),showModal:o=>{assert.ok(started);modal=o;},redirectTo:o=>target=o.url});
 await p.start();
 assert.equal(started,true);assert.equal(p.data.handedOff,true);assert.equal(target,undefined);assert.equal(modal,undefined);
 p.drafts();assert.equal(target,'/pages/reimbursements/index?scope=drafts');p.another();assert.equal(target,'/pages/reimbursements/batch');
 const template=fs.readFileSync(path.join(__dirname,'../pages/reimbursements/batch.wxml'),'utf8');assert.doesNotMatch(template,/review-sheet|调整分类|重新识别|按类型整理的草稿/);assert.match(template,/上传并交给 AI/);});

test('domain rejection explains the upload failure and keeps the original selection',async()=>{
 const p=load({}, {getFileSystemManager:()=>({readFile:o=>o.success({data:new ArrayBuffer(2)})}),request:o=>{queueMicrotask(()=>o.fail({errMsg:'request:fail url not in domain list'}));return {abort(){}};}});
 await assert.rejects(p.put({path:'original'},{url:'https://bucket.volces.com/a',headers:{}}),/当前微信未放行上传域名/);
});

test('batch chat image picker is separate from PDF files and retains album selection',()=>{
 let sheet,picker,album;const p=load({}, {showActionSheet:o=>sheet=o,chooseMessageFile:o=>picker=o,chooseMedia:o=>album=o});
 p.addFiles([{name:'existing.pdf',path:'existing',size:1}]);p.choose();
 assert.deepEqual(Array.from(sheet.itemList),['聊天中的 PDF 文件','聊天中的图片','相册或拍照']);
 sheet.success({tapIndex:1});assert.equal(picker.type,'image');assert.equal(picker.extension,undefined);
 picker.success({tempFiles:[{name:'chat.jpg',path:'chat',size:1}]});assert.equal(p.data.local.length,2);
 picker.fail({errMsg:'chooseMessageFile:fail cancel'});assert.equal(p.data.error,'');
 picker.fail({errMsg:'chooseMessageFile:fail unavailable'});assert.match(p.data.error,/选择失败/);
 sheet.success({tapIndex:0});assert.equal(picker.type,'file');assert.deepEqual(Array.from(picker.extension),['pdf']);
 sheet.success({tapIndex:2});assert.deepEqual(Array.from(album.sourceType),['album','camera']);assert.deepEqual(Array.from(album.mediaType),['image']);
 album.success({tempFiles:[{tempFilePath:'album.png',size:1}]});assert.equal(p.data.local.length,3);
 sheet=null;p.data.busy=true;p.choose();assert.equal(sheet,null);
});

test('accepts exactly 100 MiB and keeps that file when another exceeds the limit',()=>{
 const p=load(), limit=100*1024*1024;
 p.addFiles([{name:'ok.pdf',path:'ok',size:limit},{name:'large.pdf',path:'large',size:limit+1}]);
 assert.equal(p.data.local.length,1);
 assert.equal(p.data.local[0].path,'ok');
 assert.match(p.data.error,/100 MB/);
});

test('resuming at capacity counts each remote reservation once and starts all 500 confirmed files',async()=>{
 const files=Array.from({length:499},(_,i)=>({id:String(i),name:i+'.pdf',size:1,mime:'application/pdf',status:'uploaded'}));
 files.push({id:'missing',name:'b.pdf',size:2,mime:'application/pdf',status:'uploading'});
 let started;
 const p=load({request:async(url,method,data)=>{
  if(method==='GET')return {batch:{status:'uploading',files}};
  started=Array.from(data.files);return {batch:{status:'processing',total:500}};
 }});
 p.data.task={files};
 p.addFiles([{path:'local-b',name:'b.pdf',size:2}]);
 assert.equal(p.data.local.length,1);assert.equal(p.data.local[0].id,'missing');assert.equal(p.data.totalBytes,501);
 assert.equal(p.data.count,500);assert.equal(p.data.completed,499);assert.equal(p.data.error,'');
 p.addFiles([{path:'extra',name:'extra.pdf',size:1}]);assert.match(p.data.error,/最多 500 份/);
 await assert.rejects(p.start(),/全部文件/);assert.equal(started,undefined);
 p.data.local[0].done=true;files[499].status='uploaded';
 await p.start();assert.deepEqual(started,files.map(file=>file.id));assert.equal(p.data.finishedCount,500);
});

test('unconfirmed upload prevents exit acknowledgement and start even after returning',async()=>{
 const requests=[];const p=load({request:async(path,method)=>{requests.push(method);return {batch:{status:'uploading',files:[{id:'a',status:'uploaded'},{id:'b',status:'uploading'}]}};}},{showModal:()=>assert.fail('premature acknowledgement')});
 await assert.rejects(p.start(),/全部文件上传成功/);assert.deepEqual(requests,['GET']);
});

test('collapsed list keeps failures above recent files; retrying one failure retains all other reservations',async()=>{
 const p=load();p.addFiles(Array.from({length:100},(_,i)=>({name:i+'.pdf',path:String(i),size:1500})));
 assert.equal(p.data.preview.length,3);const [first,second]=p.data.local;first.error='断网';second.error='连接失败';
 p.refreshPreview();assert.equal(p.data.preview[0].id,first.id);assert.equal(p.data.preview[0].error,first.error);assert.equal(p.data.preview[0].sizeLabel,'2 KB');assert.equal(p.data.preview.length,5);
 const calls=[];p.batchRequest=async()=>({});p.uploadGroup=async files=>{calls.push(...files);files.forEach(f=>f.done=true);};p.start=async()=>assert.fail('premature handoff');
 await p.upload({currentTarget:{dataset:{id:first.id}}});assert.equal(calls.length,1);assert.equal(calls[0],first);assert.equal(p.data.local.length,100);
});

test('screen-on badge reflects the device acknowledgement only during an active upload',()=>{
 let success;
 const p=load({},{setKeepScreenOn:options=>{success=options.success;}});
 p.keepAwake(true);assert.ok(!p.data.screenAwake);success();assert.equal(p.data.screenAwake,true);
 p.keepAwake(true);const late=success;p.keepAwake(false);late();assert.equal(p.data.screenAwake,false);
});

test('98 of 100 confirmations cannot start recognition, including after reopening the batch',async()=>{
 const files=Array.from({length:100},(_,i)=>({id:String(i),status:i<98?'uploaded':'uploading'}));
 const starts=[];
 const p=load({request:async(url,method,payload)=>{
  if(method==='POST'){starts.push([...payload.files]);return {batch:{status:'processing',total:100}};}
  return {batch:{status:'uploading',total:100,files}};
 }});
 await assert.rejects(p.start(),/全部文件/);
 assert.deepEqual(starts,[]);
 files[98].status='uploaded';
 await assert.rejects(p.start(),/全部文件/);
 files[99].status='uploaded';
 await p.start();
 assert.deepEqual(starts,[files.map(file=>file.id)]);
 assert.equal(p.data.finishedCount,100);
});
