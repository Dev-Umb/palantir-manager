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
