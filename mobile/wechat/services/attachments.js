const api = require('./api');
const files=new Set();
let fileSequence=0;
api.onClear(()=>{files.forEach(path=>wx.getFileSystemManager().unlink({filePath:path,fail(){}}));files.clear();});
async function downloadToLocal(file){
 if(!file||!file.content_url)throw new Error('附件地址无效');
 const epoch=api.epoch(),data=await api.request(file.content_url,'GET',undefined,false,true);
 if(epoch!==api.epoch())throw new Error('请重新登录');
 const extension=file.kind==='pdf'?'pdf':file.kind==='image'?'jpg':(file.name.split('.').pop()||'bin').replace(/[^a-zA-Z0-9]/g,'');
 const path=wx.env.USER_DATA_PATH+'/attachment-'+Date.now()+'-'+(++fileSequence)+'.'+extension;
 await new Promise((resolve,reject)=>wx.getFileSystemManager().writeFile({filePath:path,data,success:resolve,fail:()=>reject(new Error('附件保存失败'))}));
 if(epoch!==api.epoch()){wx.getFileSystemManager().unlink({filePath:path,fail(){}});throw new Error('请重新登录');}
 files.add(path);
 return path;
}

const previews = new Set();
let sequence = 0;

function discard(dirPath) {
 try {
  wx.getFileSystemManager().rmdirSync(dirPath,true);
  previews.delete(dirPath);
 } catch {
  previews.add(dirPath);
 }
}
api.onClear(() => previews.forEach(discard));

function createDirectory(fs) {
 const root = wx.env.USER_DATA_PATH + '/attachment-previews';
 // Native viewers still need the file after their success callback. Reclaim it on the next open.
 if (!sequence) {
  try {
   for (const entry of fs.readdirSync(root)) {
    if (/^\d+-\d+$/.test(entry)) previews.add(root + '/' + entry);
   }
  } catch {
   fs.mkdirSync(root);
  }
 }
 previews.forEach(discard);
 const dirPath = root + '/' + Date.now() + '-' + ++sequence;
 fs.mkdirSync(dirPath);
 return dirPath;
}

function fileName(file) {
 const clean = (file.name || '').replace(/[\\/:*?"<>|\x00-\x1f\x7f]/g,'_').trim();
 const suffix = clean.match(/\.[a-z0-9]{1,10}$/i)?.[0] || '';
 let extension = suffix;
 if (file.kind === 'pdf') extension = '.pdf';
 if (file.kind === 'image') {
  if (file.mime === 'image/png') extension = '.png';
  else if (file.mime === 'image/jpeg' && !/^\.jpe?g$/i.test(suffix)) extension = '.jpg';
  else if (!/^\.(png|jpe?g)$/i.test(suffix)) extension = '.jpg';
 }
 const stem = clean.slice(0,clean.length-suffix.length).replace(/^\.+/,'').trim() || '附件';
 // Leave space for the extension within a 255-byte filename, including Chinese and emoji.
 let bytes = 0, name = '';
 for (const char of stem) {
  const code = char.codePointAt(0);
  bytes += code < 128 ? 1 : code < 2048 ? 2 : code < 65536 ? 3 : 4;
  if (bytes > 240) break;
  name += char;
 }
 return name + extension;
}

function currentPage() {
 return typeof getCurrentPages === 'function' ? getCurrentPages().slice(-1)[0] : undefined;
}

async function useFile(file, {localPath, isCurrent = () => true}, action, keepPreview) {
 if (!file || (!localPath && !file.content_url)) throw Error('附件地址无效');
 const epoch = api.epoch(), page = currentPage();
 function checkSession() {
  if (epoch !== api.epoch() || !isCurrent() || currentPage() !== page) throw Error('页面或账号已变化，请重新打开附件');
 }
 const name = fileName(file);
 checkSession();
 if (localPath) return action(localPath,name);

 let dirPath;
 wx.showLoading({title:'正在准备附件',mask:true});
 try {
  const data = await api.request(file.content_url,'GET',undefined,false,true);
  checkSession();
  if (!data?.byteLength) throw Error('附件内容为空，请重试');
  const fs = wx.getFileSystemManager();
  try {
   dirPath = createDirectory(fs);
   await new Promise((resolve,reject) => fs.writeFile({filePath:dirPath+'/'+name,data,success:resolve,fail:reject}));
  } catch {
   if (dirPath) discard(dirPath);
   throw Error('附件保存失败，请检查可用空间');
  }
 } finally {
  wx.hideLoading();
 }
 try {
  checkSession();
  await action(dirPath+'/'+name,name);
  if (keepPreview && epoch === api.epoch()) previews.add(dirPath);
  else discard(dirPath);
 } catch (error) {
  discard(dirPath);
  throw error;
 }
}

function open(file, options = {}) {
 const preview = filePath => new Promise((resolve,reject) => {
  const failure = options.localPath ? (file.kind === 'pdf' ? 'PDF 预览失败' : '图片预览失败') : '无法预览此附件，请在网页打开';
  const callbacks = {success:resolve,fail:() => reject(Error(failure))};
  if (file.kind === 'image') {
   if (options.showMenu && wx.previewMedia && wx.canIUse?.('previewMedia.object.showBottomActionBar')) {
    wx.previewMedia({...callbacks,sources:[{url:filePath,type:'image'}],showBottomActionBar:true,showmenu:true});
   } else {
    wx.previewImage({...callbacks,urls:[filePath],showmenu:true});
   }
  } else {
   const fileType = options.fileType || (options.showMenu && file.kind === 'pdf' ? 'pdf' : undefined);
   wx.openDocument({...callbacks,filePath,...(fileType ? {fileType} : {}),showMenu:options.showMenu === true});
  }
 });
 // Typed exports and ordinary previews retain the original download and session cleanup contract.
 if (options.fileType || !options.showMenu) return downloadToLocal(file).then(preview);
 return useFile(file,options,preview,true);
}

async function share(file, options = {}) {
 if (typeof wx.shareFileMessage !== 'function' || wx.canIUse?.('shareFileMessage') === false) {
  throw Error('当前微信不支持直接分享文件，请在预览中转发或升级微信');
 }
 return useFile(file,options,(filePath,fileName) => new Promise((resolve,reject) => {
  wx.shareFileMessage({
   filePath,fileName,success:resolve,
   fail(error) {
    if (/cancel|取消/i.test(error?.errMsg || '')) resolve();
    else reject(Error('无法分享文件，请重试或在预览中转发'));
   }
  });
 }),false);
}

module.exports = {open,downloadToLocal,share};
