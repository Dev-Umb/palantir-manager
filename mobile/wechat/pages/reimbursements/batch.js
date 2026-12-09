const api=require('../../services/api'),u=require('../../utils/page'),oa=require('./common');
Page({data:{id:'',local:[],task:null,busy:false,error:'',completed:0,totalBytes:0},
 onLoad(q){this.closed=false;this.epoch=api.epoch();this.requests=new Set();this.release=api.onClear(()=>{this.closed=true;clearTimeout(this.timer);this.requests.forEach(r=>r.abort());this.setData({local:[],task:null,error:'登录已失效，请重新登录'});});if(!u.requireLogin())return;this.setData({id:q.id||oa.uuid()});this.loadOptions().then(()=>this.refresh()).catch(e=>this.fail(e));},
 active(){return !this.closed&&this.epoch===api.epoch();},fail(e){if(this.active())this.setData({error:e.message||'操作失败，请重试'});},
 onShow(){if(this.initialized)this.refresh();},onHide(){clearTimeout(this.timer);},onUnload(){this.closed=true;clearTimeout(this.timer);this.requests.forEach(r=>r.abort());if(this.release)this.release();},
 async loadOptions(){const o=await api.request('/reimbursements/options');if(!this.active())return;if(!o.batch_enabled||!o.capabilities.submit)throw Error('批量报销暂未开放或无权限');this.noticeTemplate=o.draft_notice_template;this.initialized=true;},
 async refresh(){if(!this.active()||!this.initialized)return;try{const r=await api.request('/reimbursements/batches/'+this.data.id);if(!this.active())return;this.setData({task:r.batch});if(!this.data.busy && r.batch.status!=='uploading')wx.redirectTo({url:'/pages/reimbursements/index?scope=drafts'});}catch(e){if(e.status!==404)this.fail(e);}},
 choose(){if(this.data.busy)return;wx.showActionSheet({itemList:['聊天中的 PDF 文件','聊天中的图片','选择相册图片'],success:r=>{if(r.tapIndex<2)wx.chooseMessageFile({count:100,...(r.tapIndex===0?{type:'file',extension:['pdf']}:{type:'image'}),success:r=>this.addFiles(r.tempFiles),fail:e=>{if(!/cancel/.test(e.errMsg||''))this.fail(Error('选择失败，请重试'));}});else wx.chooseMedia({count:9,mediaType:['image'],sourceType:['album'],success:r=>this.addFiles(r.tempFiles.map(f=>({path:f.tempFilePath,name:f.tempFilePath.split('/').pop(),size:f.size}))),fail:e=>{if(!/cancel/.test(e.errMsg||''))this.fail(Error('选择失败，请重试'));}});}});},
 addFiles(files){if(!this.active())return;const current=this.data.local.slice(),server=(this.data.task?.files||[]).filter(f=>!current.some(l=>l.id===f.id));let size=current.reduce((s,f)=>s+f.size,0)+server.reduce((s,f)=>s+f.size,0);const errors=[];for(const f of files){const ext=(f.name||'').split('.').pop().toLowerCase();if(!['pdf','jpg','jpeg','png'].includes(ext)||!f.size||f.size>100*1024*1024){errors.push((f.name||'文件')+'：仅支持 100 MB 以内 PDF/JPG/PNG');continue;}if(current.some(x=>x.path===f.path))continue;const reserved=server.findIndex(r=>r.status==='uploading' && r.name===f.name && r.size===f.size);if(reserved>=0){const [r]=server.splice(reserved,1);current.push({...f,id:r.id,mime:r.mime,reserved:true,state:'待上传'});continue;}if(current.length+server.length>=300||size+f.size>1073741824){errors.push('每批最多 300 份、累计 1 GB');break;}current.push({...f,id:oa.uuid(),mime:ext==='pdf'?'application/pdf':ext==='png'?'image/png':'image/jpeg',state:'待上传'});size+=f.size;}this.setData({local:current,totalBytes:size,error:errors.join('；')});},
 remove(e){if(this.data.busy)return;const file=this.data.local.find(f=>f.id===e.currentTarget.dataset.id);if(file?.reserved){this.fail(Error('此文件已经开始上传，请完成本批上传后在草稿中核对。'));return;}this.setData({local:this.data.local.filter(f=>f.id!==e.currentTarget.dataset.id)});},
 read(path){return new Promise((resolve,reject)=>wx.getFileSystemManager().readFile({filePath:path,success:r=>resolve(r.data),fail:()=>reject(Error('本地文件已失效，请重新选择'))}));},
 async batchRequest(path,method,data,file){for(let attempt=0;attempt<3;attempt++){if(!this.active())throw Error('上传已暂停');try{return await api.request(path,method,data);}catch(e){if(e.status!==429||attempt===2)throw e;if(file){file.state='请求较多，稍后自动继续';this.setData({local:this.data.local});}await new Promise(resolve=>setTimeout(resolve,61000));}}},
 async send(file){file.state='申请上传';this.setData({local:this.data.local});try{const signed=await this.batchRequest('/reimbursements/batches/'+this.data.id+'/files','POST',{id:file.id,name:file.name,size:file.size,mime:file.mime},file);if(!this.active())return;file.reserved=true;if(!signed.confirmed){const bytes=await this.read(file.path);if(!this.active())return;file.state='正在上传';this.setData({local:this.data.local});if(!/^https:\/\/[^/]+\.volces\.com\//i.test(signed.url))throw Error('上传地址无效');await new Promise((resolve,reject)=>{let req;req=wx.request({url:signed.url,method:'PUT',data:bytes,header:signed.headers,timeout:120000,success:r=>r.statusCode>=200&&r.statusCode<300?resolve():reject(Error('上传失败，请重试')),fail:e=>reject(Error(/domain list/i.test(e.errMsg||'')?'当前微信未放行上传域名，请完全退出小程序后重试；仍失败请联系管理员':'上传中断，请重试')),complete:()=>this.requests.delete(req)});this.requests.add(req);});if(!this.active())return;file.state='校验中';this.setData({local:this.data.local});await this.batchRequest('/reimbursements/batches/'+this.data.id+'/files/'+file.id+'/confirm','POST',{},file);}file.state='已上传';file.done=true;file.error='';}catch(e){file.state='上传失败';file.error=e.message;}if(this.active())this.setData({local:this.data.local,completed:this.data.local.filter(f=>f.done).length});},
 async upload(){if(this.data.busy||!this.data.local.length)return;this.setData({busy:true,error:''});try{await this.requestNotice();if(!this.active())return;await api.request('/reimbursements/batches','POST',{id:this.data.id});if(!this.active())return;const pending=this.data.local.filter(f=>!f.done);let index=0;await Promise.all(Array.from({length:Math.min(3,pending.length)},async()=>{while(index<pending.length&&this.active()){await this.send(pending[index++]);}}));if(!this.active())return;if(this.data.local.some(f=>!f.done)){this.setData({error:'有文件未上传成功，请重试。已上传的文件会保留。'});}else await this.start();}catch(e){this.fail(e);}finally{if(this.active())this.setData({busy:false});}},
 async requestNotice(){
  if(this.noticeAccepted || !this.noticeTemplate || !wx.requestSubscribeMessage)return;
  this.noticeAccepted=await new Promise(resolve=>wx.requestSubscribeMessage({
   tmplIds:[this.noticeTemplate],success:r=>resolve(r[this.noticeTemplate]==='accept'),fail:()=>resolve(false)
  }));
 },
 async resume(){
  if(this.data.busy)return;
  this.setData({busy:true,error:''});
  try{await this.requestNotice();if(this.active())await this.start();}
  catch(e){this.fail(e);}
  finally{if(this.active())this.setData({busy:false});}
 },
 async start(){
  const path='/reimbursements/batches/'+this.data.id;
  const {batch}=await this.batchRequest(path,'GET');
  if(!this.active())return;
  const confirmed=batch.files.filter(f=>f.status==='uploaded').map(f=>f.id);
  if(batch.status==='uploading' && (!confirmed.length || batch.files.some(f=>f.status==='uploading') || this.data.local.some(f=>!f.done || !confirmed.includes(f.id)))){
   throw Error('请等本批全部文件上传成功后再开始识别。');
  }
  const result=batch.status==='uploading'?await this.batchRequest(path+'/start','POST',{files:confirmed,draft_notice:!!this.noticeAccepted}):{batch};
  if(!this.active())return;
  this.setData({local:[],task:result.batch});
  const reminder=result.batch.draft_notice_requested?'草稿完成后会通过微信提醒你到体验版核对。':'稍后请到体验版“我的草稿”核对。';
  await new Promise(resolve=>wx.showModal({title:'上传完成，可以退出',content:'后台会继续识别。'+reminder,showCancel:false,confirmText:'知道了',complete:resolve}));
  if(this.active())wx.redirectTo({url:'/pages/reimbursements/index?scope=drafts'});
 },
});
