const api = require('../../services/api');
const states = {pending:'审批中',approved:'审批通过',rejected:'已驳回',withdrawn:'已撤回'};
function cents(value) {if(!/^(?:0|[1-9]\d{0,6})(\.\d{1,2})?$/.test(value))return null;const [a,b='']=String(value).split('.');const n=Number(a)*100+Number(b.padEnd(2,'0'));return n>0?n:null;}
function timestamp(value){const date=new Date(value);if(Number.isNaN(date.getTime()))return '—';const pad=n=>String(n).padStart(2,'0');return `${date.getFullYear()}-${pad(date.getMonth()+1)}-${pad(date.getDate())} ${pad(date.getHours())}:${pad(date.getMinutes())}`;}
function money(value){return (value/100).toFixed(2);}
function uuid(){return 'xxxxxxxx-xxxx-4xxx-yxxx-xxxxxxxxxxxx'.replace(/[xy]/g,c=>{const r=Math.floor(Math.random()*16);return (c==='x'?r:(r&3)|8).toString(16);});}
function shortDescription(value){return Array.from((value||'').split('\n')[0].trim()).slice(0,20).join('');}
const expenseCategories = [
 ['加油费', /成品油|汽油|柴油|燃油费|车用(?:天然气|乙醇)|加油(?!站)|充电服务|充电费|新能源充电/],
 ['高速过路费', /高速(?:公路)?(?:通行|费)|过路|过桥费|路桥费|通行费|通行服务|\bETC\b/i],
 ['住宿费', /住宿|房费|客房费/],
 ['交通费', /差旅交通费?$|交通费|^(?:航空|高德)$|客运|旅客运输|铁路(?:电子)?(?:客票|车票|票价|退票|改签|乘车)|(?:一等|二等|商务)座|高铁|动车|火车票|机票|飞机票|航空(?:电子客票|运输客票|行程单|旅客|退票|改签|票价)|航空运输电子客票|出租车|网约车|滴滴|高德打车|打车|公交|地铁/],
 ['停车维保费', /停车|洗车|车辆(?:维修|保养|维保)|汽车(?:修理|维修|保养)|修车|维修保养|养车费/],
 ['餐饮招待费', /餐饮|餐费|工作餐|用餐|宴请|招待|烟酒|茶水|礼品|土特产/],
 ['邮寄物流费', /邮寄|邮费|邮政|收派|物流|货物运输|货运|运输服务[*＊]货物|顺丰|快递|寄件|寄标书|快运/],
 ['通信话费', /通信|通讯费|话费|电信服务|流量费|宽带/],
 ['办公打印费', /办公打印|办公用品|文具|印刷|打字|复印|打印|装订|晒图|名片/],
];
const otherCategory = '其他费用';
const categoryLabels=[...expenseCategories.map(([label])=>label),otherCategory];
const maxBatchFiles = 500;
const attachmentFoldLimit = 3;
function expenseCategory(item) {
 if (categoryLabels.includes(item.category)) return item.category;
 const firstLine = (item.description || '').split('\n')[0].trim();
 const text = firstLine.split(/(?:[，,；;]\s*)?(?:收款单位|收款方|销售方|购买方|商户名称)[为：:]/)[0].trim();
 if (!text || /(?:有限公司|有限责任公司)$/.test(text) && !/[*＊]/.test(text)) return otherCategory;
 // Prefer explicit charge lines over incidental words in the rest of an invoice note.
 const taxLine = /[*＊]([^*＊\s]+)[*＊]\s*([^\s*＊，,；;]+)/g;
 const match = value => expenseCategories.filter(([, pattern]) => pattern.test(value)).map(([label]) => label);
 const tags = new Set();
 let line;
 while ((line = taxLine.exec(text)) !== null) {
  const [, tag, charge] = line;
  const specific = match(charge);
  for (const label of specific.length ? specific : match(tag)) tags.add(label);
 }
 const matches = tags.size ? [...tags] : match(text);
 if (matches.length) return matches.length === 1 ? matches[0] : otherCategory;
 const source = item.evidence_source;
 if (!source) return otherCategory;
 const file = (item.attachments || []).find(f => f.id === source.upload_id);
 const candidate = item.recognized_expense || file?.evidence_result?.items?.find(c => c.id === source.candidate_id);
 if (firstLine !== (candidate?.description || '').split('\n')[0].trim()) return otherCategory;
 return ({'加油费':'加油费','高速费':'高速过路费','住宿费':'住宿费','话费':'通信话费','客户招待':'餐饮招待费'})[candidate.type] || otherCategory;
}
function expenseSummary(items, voucherPdfs = []) {
 const grouped = new Map(), allFiles = new Set();
 const categories = new Map(), pdfs = new Map();
 for(const pdf of voucherPdfs){
  if(!categoryLabels.includes(pdf.category) || !Array.isArray(pdf.rows))continue;
  pdfs.set(pdf.category,pdf);
  for(const i of pdf.rows)categories.set(i,pdf.category);
 }
 items.forEach((item, i) => {
  const category = categories.get(i) || expenseCategory(item);
  if (!grouped.has(category)) grouped.set(category, { description:category, cents:0, count:0, pending:0, rows:[], files:new Set() });
  const group = grouped.get(category);
  group.rows.push(i);
  group.count++;
  const amount = item.cents ?? cents(item.amount);
  if (amount == null) group.pending++;
  else group.cents += amount;
  for (const file of item.attachments || []) {
   group.files.add(file.id);
   allFiles.add(file.id);
  }
 });
 const groups = [...expenseCategories.map(([label]) => label), otherCategory].filter(label => grouped.has(label)).map(label => {
  const { files, ...group } = grouped.get(label);
  const pdf = pdfs.get(label);
  const merged = pdf && pdf.original_count===files.size && files.size>0;
  return {...group, fileCount:files.size, open:!merged && allFiles.size<=attachmentFoldLimit, total:money(group.cents), ...(merged?{pdf}:{})};
 });
 return {groups, attachmentCount:allFiles.size};
}
function nodeTone(status,index,current){
 if(status==='approved' || index<current)return 'done';
 if(index!==current)return 'inactive';
 return {pending:'current',rejected:'rejected'}[status] || 'inactive';
}
function display(r){
 const originals=new Map();
 (r.items||[]).forEach((item,i)=>(item.attachments||[]).forEach((file,j)=>{
  if(!originals.has(file.id))originals.set(file.id,{id:file.id,name:file.name,i,j});
 }));
 return {...r,originals:Array.from(originals.values()),expenseSummary:expenseSummary(r.items||[],r.voucher_pdfs||[]),versions:(r.versions||[]).map(v=>({...v,id:v.url.split('/').pop()})),state:states[r.status],total:money(r.total_cents),date:(r.created_at||'').slice(0,10),items:(r.items||[]).map(i=>({...i,shortDescription:shortDescription(i.description),total:i.cents == null ? null : money(i.cents),attachments:i.attachments.map(a=>({...a,kind:a.mime==='application/pdf'?'PDF':'图片'}))})),nodes:(r.flow?.nodes||[]).map((n,i)=>({...n,tone:nodeTone(r.status,i,r.node_index),peopleText:n.people.map(p=>p.name).join('、'),state:i<r.node_index?'已通过':i===r.node_index?states[r.status]:r.status==='withdrawn'?'未执行':'待处理',decisions:(r.decisions||[]).filter(d=>d.node===i).map(d=>({...d,label:d.decision==='approve'?'同意':'驳回'}))})),financeCc:r.flow?.finance_cc?(r.flow.finance_cc.map(p=>p.name).join('、')||'无可用财务账号'):'',fixedCc:(r.flow?.cc||[]).map(p=>p.name).join('、')||'无',extraCc:(r.cc||[]).map(p=>p.name).join('、')||'无'};}
const files=new Set();api.onClear(()=>{files.forEach(p=>wx.getFileSystemManager().unlink({filePath:p,fail(){}}));files.clear();});
async function download(url,name){const epoch=api.epoch();const data=await api.request(url,'GET',undefined,false,true);if(epoch!==api.epoch())throw Error('账号已变化');const path=wx.env.USER_DATA_PATH+'/'+Date.now()+'-'+name.replace(/[\/\\\x00-\x1f]/g,'_');await new Promise((resolve,reject)=>wx.getFileSystemManager().writeFile({filePath:path,data,success:resolve,fail:()=>reject(Error('保存失败，请检查可用空间'))}));if(epoch!==api.epoch()){wx.getFileSystemManager().unlink({filePath:path,fail(){}});throw Error('账号已变化');}files.add(path);await new Promise((resolve,reject)=>wx.shareFileMessage({filePath:path,fileName:name,success:resolve,fail:()=>reject(Error('已取消或无法导出文件，可重试'))}));}
function validInvoiceDate(value){if(!/^\d{4}-\d{2}-\d{2}$/.test(value||''))return false;const d=new Date(value+'T00:00:00Z');return !Number.isNaN(d.getTime()) && d.toISOString().slice(0,10)===value;}
function invoiceDescription(previous,fields){const lines=previous.trim()?previous.trim().split('\n'):[];for(const [key,label] of [['invoice_number','发票号码'],['invoice_code','发票代码'],['buyer','购买方'],['seller','销售方']]){if(typeof fields[key]!=='string' || !fields[key].trim())continue;const line=label+'：'+fields[key].trim();if(!lines.includes(line))lines.push(line);}return lines.join('\n');}
function canViewReimbursements(){return !!api.user() && !(api.user().roles||[]).some(role=>role.name==='timebook_operator');}
async function workspace(){
 if(!canViewReimbursements())return null;
 try{const summary=await api.request('/reimbursements/workspace');const latest=summary.latest_approval;
  const latestApproval=latest?'最新：'+[latest.owner,latest.title,'¥'+money(latest.total_cents)].filter(Boolean).join(' '):'';
  return {...summary,stationAmount:money(summary.station_available_cents||0),latestApproval,approvalAmount:money(summary.approval_cents),pendingAmount:money(summary.pending_cents)};}
 catch{return null;}
}
function isAdmin(){const roles=api.user()?.roles||[];return roles.some(r=>r.name==='admin')&&!roles.some(r=>r.name==='timebook_operator');}
function directUpload(wx,api,setTimeout){
 return {
 read(path){return new Promise((resolve,reject)=>wx.getFileSystemManager().readFile({filePath:path,success:r=>resolve(r.data),fail:()=>reject(Error('本地文件已失效，请重新选择'))}));},
 async batchRequest(path,method,data,file){for(let attempt=0;attempt<3;attempt++){if(!this.active())throw Error('上传已暂停');try{return await api.request(path,method,data);}catch(e){if(e.status!==429||attempt===2)throw e;if(file){file.state='请求较多，稍后自动继续';this.setData({local:this.data.local});}await new Promise(resolve=>setTimeout(resolve,61000));}}},
 keepAwake(enabled){
  this.wantsAwake=enabled;
  if(!enabled && !this.closed)this.setData({screenAwake:false});
  if(wx.setKeepScreenOn)wx.setKeepScreenOn({keepScreenOn:enabled,success:()=>{
   if(enabled && this.wantsAwake && this.active())this.setData({screenAwake:true});
  }});
 },
 async put(file,signed){
  if(!/^https:\/\/[a-z0-9.-]+\.volces\.com\//i.test(signed.url))throw Error('上传地址无效');
  const headers={};
  for(const key of Object.keys(signed.headers||{})){
   if(!/^(cookie|x-csrf-token)$/i.test(key.trim()))headers[key]=signed.headers[key];
  }
  const bytes=await this.read(file.path);
  for(let attempt=0;attempt<3;attempt++){
   if(!this.active())throw Error('上传已暂停');
   try{
    await new Promise((resolve,reject)=>{
     let task;task=wx.request({url:signed.url,method:'PUT',data:bytes,header:headers,timeout:120000,
      success:response=>response.statusCode>=200&&response.statusCode<300?resolve():reject(Error('上传失败，请重试')),
      fail:error=>reject(Error(/domain list/i.test(error.errMsg||'')?'当前微信未放行上传域名，请完全退出小程序后重试；仍失败请联系管理员':'上传中断，请重试')),
      complete:()=>this.requests.delete(task)});
     this.requests.add(task);
    });return;
   }catch(error){if(attempt===2||error.message.includes('域名'))throw error;await new Promise(resolve=>setTimeout(resolve,attempt===0?1000:3000));}
  }
 },
 async uploadGroup(group,path,confirmPath){
  const payload=group.map(({id,name,size,mime})=>({id,name,size,mime}));
  const response=await this.batchRequest(confirmPath?path:path+'/files/bulk','POST',{files:payload});
  if(!this.active())return;
  const signed=new Map(response.files.map(row=>[row.file_id,row]));
  const small=group.filter(f=>f.size<=10*1024*1024),large=group.filter(f=>f.size>10*1024*1024);
  const send=async file=>{
   try{
    const ticket=signed.get(file.id);if(!ticket)throw Error('未取得上传地址，请重试');
    file.reserved=true;file.error='';
    if(ticket.confirmed){file.done=true;file.state='已上传';return;}
    if(!file.sent){file.state='正在上传';this.progress(file);await this.put(file,ticket);file.sent=true;}
    file.state='校验中';
   }catch(error){file.error=error.message;file.state='上传失败';}
   finally{this.progress(file);}
  };
  const drain=async largeAllowed=>{
   while(this.active()){
    const file=(largeAllowed&&large.shift())||small.shift();if(!file)break;
    await send(file);
   }
  };
  await Promise.all(Array.from({length:5},(_,i)=>drain(i<2)));
  const pending=group.filter(f=>f.sent&&!f.done&&!f.error);
  for(let i=0;i<pending.length&&this.active();){
   let count=1;while(count<10 && i+count<pending.length && pending[i].size<=10*1024*1024 && pending[i+count].size<=10*1024*1024)count++;
   const chunk=pending.slice(i,i+count);i+=count;
   const result=await this.batchRequest(confirmPath||path+'/files/bulk-confirm','POST',{files:chunk.map(f=>f.id)});
   if(!this.active())return;
   const entries=new Map(result.files.map(row=>[row.file_id,row]));
   for(const file of chunk){
    const row=entries.get(file.id);file.done=!!row?.confirmed;
    file.state=file.done?'已上传':'待重试';file.error=file.done?'':(row?.message||'确认失败，请重试');
    if(!file.done)file.sent=false;this.progress(file);
   }
  }
 },
 };
}
module.exports={directUpload,workspace,canViewReimbursements,categoryLabels,expenseCategory,maxBatchFiles,attachmentFoldLimit,shortDescription,expenseSummary,isAdmin,validInvoiceDate,invoiceDescription,timestamp,cents,money,uuid,display,download,states};
