const test = require('node:test');
const assert = require('node:assert/strict');
const api = require('../services/api');
const attachments = require('../services/attachments');

const pdf = {kind:'pdf',name:'销售合同（签章）.pdf',content_url:'/attachments/one'};
const image = {kind:'image',name:'收据.png',content_url:'/attachments/two'};

function setup() {
 const requests=[], previews=[], shares=[], saved=new Map(), directories=new Set(), loading=[];
 const fs={
  readdirSync(){return [];},
  unlink({filePath}){saved.delete(filePath);},
  mkdirSync(dir){assert.ok(!directories.has(dir));directories.add(dir);},
  writeFile({filePath,data,success}){saved.set(filePath,data);success();},
  rmdirSync(dirPath,recursive){
   assert.equal(recursive,true);
   assert.ok(directories.delete(dirPath));
   for(const path of saved.keys())if(path.startsWith(dirPath+'/'))saved.delete(path);
  }
 };
 const preview=options=>{previews.push(options);options.success();};
 global.wx={
  env:{USER_DATA_PATH:'wxfile://usr'},getFileSystemManager:()=>fs,
  showLoading(){loading.push(true);},hideLoading(){loading.pop();},
  request(options){
   requests.push(options);
   options.success({statusCode:200,header:{},data:Buffer.from(options.url.split('/').pop())});
  },
  previewImage:preview,openDocument:preview,
  shareFileMessage(options){shares.push(options);options.success();}
 };
 return {requests,previews,shares,saved,directories,fs,loading};
}
test.afterEach(()=>{api.clear();delete global.wx;delete global.getCurrentPages;});

test('document menu is opt-in, with distinct local copies for same-name files and no automatic share',async()=>{
 const {previews,shares,saved,directories}=setup();
 await Promise.all([attachments.open(pdf,{showMenu:true}),attachments.open({...pdf,content_url:'/attachments/other'},{showMenu:true})]);
 assert.deepEqual(previews.map(o=>saved.get(o.filePath).toString()),['one','other']);
 assert.ok(previews.slice(0,2).every(o=>o.fileType==='pdf' && o.filePath.endsWith('/'+pdf.name)));
 await attachments.open({...pdf,content_url:'/next'},{showMenu:true});
 assert.equal(saved.size,1);
 assert.equal(saved.get(previews[2].filePath).toString(),'next');
 await attachments.open({kind:'pdf',name:'quotation.pdf',content_url:'/quotation'});
 assert.deepEqual(previews.map(o=>o.showMenu),[true,true,true,false]);
 assert.equal(previews[3].fileType,undefined);
 assert.equal(saved.get(previews[3].filePath).toString(),'quotation');
 assert.equal(shares.length,0);
 api.clear();
 assert.equal(saved.size+directories.size,0);
});

test('a cold start reclaims only generated preview directories and retries cleanup failures',async()=>{
 const {fs,directories}=setup();
 const old='wxfile://usr/attachment-previews/100-1';
 directories.add(old);
 fs.readdirSync=()=>['100-1','other-files'];
 const remove=fs.rmdirSync;
 const removed=[];
 fs.rmdirSync=(dir,recursive)=>{
  removed.push(dir);
  if(removed.length===1)throw Error('in use');
  remove(dir,recursive);
 };
 const service=require.resolve('../services/attachments');
 delete require.cache[service];
 const fresh=require(service);
 await fresh.share(image);
 assert.deepEqual(removed.filter(path=>path===old),[old]);
 assert.ok(!removed.some(path=>path.endsWith('other-files')));
 api.clear();
 assert.equal(directories.size,0);
});

test('image preview supports long press and uses the bottom action bar when available',async()=>{
 const {previews,shares}=setup();
 await attachments.open(image,{showMenu:true});
 assert.equal(previews[0].showmenu,true);
 assert.ok(previews[0].urls[0].endsWith('/收据.png'));
 wx.canIUse=key=>key==='previewMedia.object.showBottomActionBar';
 wx.previewMedia=wx.previewImage;
 await attachments.open(image,{showMenu:true,localPath:'/local.png'});
 assert.equal(previews[1].showBottomActionBar,true);
 assert.equal(previews[1].sources[0].url,'/local.png');
 assert.equal(shares.length,0);
});

test('share reads the selected authorized binary and passes only a local file and name to WeChat',async()=>{
 const {requests,previews,saved}=setup();
 let chosen;
 wx.shareFileMessage=options=>{
  chosen=options;
  assert.equal(saved.get(options.filePath).toString(),'two');
  options.success();
 };
 await attachments.share({...image,path:'/ignored.pdf'});
 assert.equal(requests.length,1);
 assert.equal(requests[0].responseType,'arraybuffer');
 assert.equal(requests[0].method,'GET');
 assert.ok(requests[0].url.endsWith(image.content_url));
 assert.deepEqual(Object.keys(chosen).sort(),['fail','fileName','filePath','success']);
 assert.match(chosen.filePath,/^wxfile:\/\/usr\/attachment-previews\/[^/]+\/收据\.png$/);
 assert.equal(chosen.fileName,image.name);
 assert.equal(previews.length+saved.size,0);
});

test('local upload paths survive sharing, cancellation and account cleanup without a request',async()=>{
 const {requests,directories}=setup();
 const localPath='wxfile://tmp/upload.pdf';
 wx.shareFileMessage=options=>{
  assert.equal(options.filePath,localPath);
  assert.equal(options.fileName,pdf.name);
  options.fail({errMsg:'shareFileMessage:fail cancel'});
 };
 await attachments.share(pdf,{localPath});
 api.clear();
 assert.equal(requests.length+directories.size,0);
});

test('unsafe or very long names stay inside a single directory and retain a useful extension',async()=>{
 const {shares}=setup();
 await attachments.share({...pdf,name:'../客户\\资料\n'+ '票据'.repeat(90)+'.exe'});
 const {filePath,fileName}=shares[0];
 assert.match(fileName,/客户_资料_票据.*\.pdf$/);
 assert.doesNotMatch(fileName,/[\\/\n]/);
 assert.ok(Buffer.byteLength(fileName)<=255);
 assert.equal(filePath.split('/').pop(),fileName);
});

test('access denial, empty responses, write failure and page changes prevent the file dialog',async()=>{
 const {shares,saved,directories,fs}=setup();
 const request=wx.request;
 wx.request=o=>o.success({statusCode:403});
 await assert.rejects(attachments.share(pdf),/无权/);
 wx.request=o=>o.success({statusCode:200,data:new ArrayBuffer(0)});
 await assert.rejects(attachments.share(pdf),/为空/);
 wx.request=request;
 fs.writeFile=o=>o.fail();
 await assert.rejects(attachments.share(pdf),/保存失败/);
 let active=true;
 fs.writeFile=o=>{active=false;o.success();};
 await assert.rejects(attachments.share(pdf,{isCurrent:()=>active}),/变化/);
 assert.equal(shares.length+saved.size+directories.size,0);
});

test('session changes during fetch or disk write prevent both preview and sharing',async()=>{
 const {fs,previews,shares,directories}=setup();
 let complete;
 const request=wx.request;
 wx.request=options=>{complete=options.success;};
 const pending=attachments.share(pdf);
 api.clear();
 complete({statusCode:200,data:Buffer.from('old')});
 await assert.rejects(pending,/变更/);
 wx.request=request;
 fs.writeFile=options=>{api.clear();options.success();};
 await assert.rejects(attachments.open(pdf,{showMenu:true}),/变化/);
 await assert.rejects(attachments.share(pdf),/变化/);
 assert.equal(previews.length+shares.length+directories.size,0);
});

test('leaving a page while preparing a file dismisses loading and cannot share on the new page',async()=>{
 const {fs,loading,shares,directories}=setup();
 const pages=[{}];
 global.getCurrentPages=()=>pages;
 fs.writeFile=options=>{pages.push({});options.success();};
 await assert.rejects(attachments.share(pdf),/页面/);
 assert.equal(loading.length+shares.length+directories.size,0);
});

test('unsupported clients and native errors explain how to retry while retaining preview',async()=>{
 const {requests,previews,directories}=setup();
 delete wx.shareFileMessage;
 await assert.rejects(attachments.share(pdf),/预览中转发/);
 assert.equal(requests.length,0);
 wx.shareFileMessage=o=>o.fail({errMsg:'shareFileMessage:fail other'});
 await assert.rejects(attachments.share(pdf),/无法分享/);
 assert.equal(directories.size,0);
 await attachments.open(pdf,{showMenu:true});
 assert.equal(previews.length,1);
});

const voucher={kind:'pdf',name:'BX-7-V1-住宿费.pdf',size:3,content_url:'/reimbursements/versions/7/voucher-pdfs/abc'};
test('approval PDF can be saved to desktop, sent to WeChat or cancelled before download',async()=>{
 const {requests,shares,previews,saved,directories}=setup();
 const saves=[];
 wx.getDeviceInfo=()=>({platform:'mac'});
 wx.saveFileToDisk=options=>{saves.push(options.filePath);assert.equal(saved.get(options.filePath).toString(),'abc');options.success();};
 wx.showActionSheet=o=>o.fail({errMsg:'cancel'});
 await attachments.exportPdf(voucher,{voucher:true});
 assert.equal(requests.length,0);
 wx.showActionSheet=o=>o.success({tapIndex:0});
 await attachments.exportPdf(voucher,{voucher:true});
 assert.ok(saves[0].endsWith('/'+voucher.name));
 assert.equal(shares.length+previews.length+directories.size,0);
 wx.showActionSheet=o=>o.success({tapIndex:1});
 await attachments.exportPdf(voucher,{voucher:true});
 assert.equal(shares[0].fileName,voucher.name);
 assert.equal(saved.size,0);
 wx.getDeviceInfo=()=>({platform:'ios'});
 await attachments.exportPdf(voucher,{voucher:true});
 assert.equal(saves.length,1);
 assert.equal(shares.length,2);
 delete wx.shareFileMessage;
 await attachments.exportPdf(voucher,{voucher:true});
 assert.equal(previews[0].fileType,'pdf');
 assert.equal(previews[0].showMenu,true);
});
test('large PDFs stream to a private named file with session cookies and are discarded after export',async()=>{
 const {fs,requests,shares,directories,loading}=setup();
 const large={...voucher,size:6000000};
 const request=wx.request;
 wx.request=o=>o.success({statusCode:200,cookies:['sample=fake; Path=/reimbursements','other=test; Path=/other'],data:{}});
 await api.request('/reimbursements');
 wx.request=request;
 let download;
 wx.downloadFile=o=>{download=o;o.success({statusCode:200,filePath:o.filePath});};
 fs.statSync=path=>{assert.equal(path,download.filePath);return {size:large.size};};
 await attachments.exportPdf(large,{voucher:true});
 assert.equal(download.header.Cookie,'sample=fake');
 assert.equal(download.filePath,shares[0].filePath);
 assert.equal(shares[0].fileName,large.name);
 assert.ok(download.url.endsWith(large.content_url));
 assert.equal(requests.length+loading.length+directories.size,0);
 assert.throws(()=>api.downloadVoucherPdf('https://example.org/voucher.pdf','ignored'),/地址无效/);
 assert.throws(()=>api.downloadVoucherPdf('/reimbursements/versions/7/voucher-pdfs/a/../files','ignored'),/地址无效/);
 assert.throws(()=>api.downloadVoucherPdf('/other','ignored'),/地址无效/);
});
test('bad lengths, denial and late native completion after logout never open or share incomplete data',async()=>{
 const {fs,previews,shares,directories,loading}=setup();
 await assert.rejects(attachments.exportPdf({...voucher,size:9},{voucher:true}),/不完整/);
 const large={...voucher,size:6000000,content_url:voucher.content_url+'?inline=1'};
 const open=()=>attachments.open(large,{showMenu:true,voucher:true});
 fs.statSync=()=>({size:3});
 wx.downloadFile=o=>o.success({statusCode:200,filePath:o.filePath});
 await assert.rejects(open(),/不完整/);
 wx.downloadFile=o=>o.success({statusCode:403});
 await assert.rejects(open(),/无权/);
 wx.downloadFile=o=>o.success({statusCode:200,filePath:'wrong-file'});
 await assert.rejects(open(),/不可用/);
 wx.downloadFile=o=>{api.clear();o.success({statusCode:200,filePath:o.filePath});};
 await assert.rejects(open(),/账号已变更/);
 assert.equal(loading.length+shares.length+previews.length+directories.size,0);
});

test('large draft PDFs preserve revision and inline mode and reject paths outside the protected draft route',async()=>{
 const {fs,previews,shares}=setup();
 const root='/reimbursements/drafts/035073bd-d07f-4afb-825c-150add01259d/voucher-pdfs/8c5a2627-3dc8-4ee7-9cef-6a6dac1ea567';
 const path=root+'?revision=4';
 const large={...voucher,name:'报销草稿-加油费.pdf',size:6400000,content_url:path};
 const urls=[];
 wx.downloadFile=opts=>{urls.push(opts.url);opts.success({statusCode:200,filePath:opts.filePath});};
 fs.statSync=()=>({size:large.size});
 await attachments.exportPdf(large,{voucher:true});
 await attachments.open({...large,content_url:path+'&inline=1'},{showMenu:true,voucher:true});
 assert.equal(shares.length,1);
 assert.equal(previews.length,1);
 assert.ok(urls[0].endsWith(path));
 assert.ok(urls[1].endsWith(path+'&inline=1'));
 for(const invalid of [root,root+'?revision=0',path+'&revision=2',path+'&redirect=x',root+'/../other','https://example.org'+path]){
  assert.throws(()=>api.downloadVoucherPdf(invalid,'ignored'),/地址无效/);
 }
 assert.equal(urls.length,2);
});
