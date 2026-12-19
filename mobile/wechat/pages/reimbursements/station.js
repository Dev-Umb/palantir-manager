const api = require('../../services/api');
const attachments = require('../../services/attachments');
const u = require('../../utils/page');
const oa = require('./common');

const base = '/reimbursements/invoice-station';
const colors = {
 '加油费':'#2864bd','高速过路费':'#0e7490','住宿费':'#16794f','交通费':'#2563eb','停车维保费':'#475569',
 '餐饮招待费':'#c26d00','邮寄物流费':'#6842c2','通信话费':'#0284c7','办公打印费':'#7c3aed','其他费用':'#64748b'
};
const tabs = [['available','待报销'],['in_progress','报销中'],['reimbursed','已报销']];
const monthLabel = value => value.replace('-', '年')+'月';
const isAttention = item => ['attention','failed'].includes(item.recognition_status);
const canSelect = item => item.reimbursement_status==='available' && ['recognized','attention','failed'].includes(item.recognition_status);
const editTotal = rows => oa.money(rows.reduce((sum,row)=>sum+(oa.cents(row.amount)||0),0));

function card(item, checked) {
 const processing = ['queued','processing','uploading'].includes(item.recognition_status);
 const draft = item.reimbursement_status==='in_draft';
 const archived = item.reimbursement_status==='reimbursed';
 const submitted = item.reimbursement_status==='submitted';
 const returned = item.current_version!==false && ['withdrawn','rejected'].includes(item.version_status);
 const code = item.reimbursement_code;
 const label = draft ? '草稿中' : archived ? '已报销 · '+code : submitted ? (oa.states[item.version_status]||'审批中')+' · '+code :
  processing ? '识别中' : isAttention(item) ? '待核对' : '';
 return {
  id:item.id,name:item.original_name||item.name,summary:item.summary,category:item.category||'其他费用',
  color:colors[item.category]||'#64748b',voucher:item.voucher_label||(item.mime==='application/pdf'?'PDF':'图片'),
  count:item.item_count,edited:item.is_manually_edited,processing,editable:canSelect(item),checked,
  label,tone:archived?'green':draft||returned||isAttention(item)&&!submitted?'amber':'blue',
  price:processing?'…':item.amount_cents==null?'待核对':'¥'+oa.money(item.amount_cents),
  missing:item.amount_cents==null,date:item.occurred_on||(item.uploaded_on?'上传于 '+item.uploaded_on:'日期待补'),
  warning:(item.issues||[]).join('；')||item.error_message||'',
  draft,submitted,archived,returned,code,archivedAt:archived?oa.timestamp(item.archived_at):''
 };
}

Page({
 data:{
  pickMode:false,maxBatchFiles:oa.maxBatchFiles,tab:'available',tabs:[],summary:{},totalAmount:'0.00',category:'全部',chips:['全部'],
  months:[],monthLabels:['全部月份'],monthIndex:0,groups:[],total:0,hasMore:false,loading:true,error:'',
  selectedCount:0,selectedAmount:'0.00',hasAttention:false,selectableCount:0,allSelected:false,
  busy:false,uploadCount:0,completed:0,percent:0,failedCount:0,uploadError:'',screenAwake:false,
  editor:null,editError:'',saving:false,creating:false,categories:[],vouchers:[],actions:null
 },
 ...oa.directUpload(wx,api,setTimeout),

 onLoad(options={}){
  this.epoch=api.epoch();
  this.requests=new Set();
  this.selected=new Map();
  this.rows=new Map();
  this.pending=[];
  this.sequence=0;
  this.pages=1;
  this.setData({pickMode:options.mode==='pick'});
  this.release=api.onClear(()=>{
   this.stop();
   this.setData({groups:[],summary:{},tabs:[],totalAmount:'0.00',editor:null,actions:null,selectedCount:0,selectedAmount:'0.00',
    total:0,selectableCount:0,hasMore:false,months:[],monthLabels:['全部月份'],monthIndex:0,chips:[],category:'全部',
    busy:false,failedCount:0,uploadError:'',loading:false,error:'登录已失效，请重新登录'});
  });
 },
 active(){return !this.closed && this.epoch===api.epoch();},
 onShow(){
  if(!this.active()||!u.requireLogin())return;
  this.visible=true;
  return this.refresh();
 },
 onHide(){this.visible=false;this.sequence++;clearTimeout(this.timer);},
 onUnload(){this.stop();if(this.release)this.release();},
 stop(){
  this.onHide();this.closed=true;
  if(this.wantsAwake)this.keepAwake(false);
  this.requests.forEach(task=>task.abort());this.requests.clear();
  this.selected.clear();this.rows.clear();this.pending=[];this.monthTotals={};this.validationError="";
 },
 schedule(){
  clearTimeout(this.timer);
  if(this.visible && this.active() && this.data.summary.processing_count>0){
   this.timer=setTimeout(()=>this.refresh(),4000);
  }
 },
 async refresh(more=false){
  if(!this.visible||!this.active())return;
  clearTimeout(this.timer);
  const sequence=++this.sequence;
  const current=()=>this.visible&&this.active()&&this.sequence===sequence;
  const {tab,monthIndex,months,category}=this.data;
  const month=months[monthIndex-1]||'';
  const filters={tab,month,...(category==='待核对'?{recognition:'attention'}:{category:category==='全部'?'':category})};
  this.setData({loading:true,error:''});
  try {
   const append=more===true;
   const rows=append?new Map(this.rows):new Map();
   const last=append?this.pages+1:this.pages;
   let result;
   for(let page=append?last:1;page<=last;page++){
    result=await api.request(base+'?'+api.query({...filters,page}));
    if(!current())return;
    for(const item of result.records.data)rows.set(item.id,item);
    if(page>=result.records.last_page)break;
   }
   this.rows=rows;
   this.pages=result.records.current_page;
   const {summary,records}=result;
   const categories=result.category_options||oa.categoryLabels;
   const present=new Set(result.categories.map(entry=>entry.name));
   const chips=['全部',...[...categories,'多类费用'].filter(name=>present.has(name))];
   if(result.attention_count)chips.push('待核对');
   if(!chips.includes(category))chips.push(category);
   const availableMonths=result.months.slice();
   if(month&&!availableMonths.includes(month))availableMonths.push(month);
   this.setData({summary,totalAmount:oa.money(summary.available_cents),total:records.total,hasMore:this.pages<records.last_page,
    tabs:tabs.map(([key,name])=>({key,name,count:summary[key+'_count']})),categories,vouchers:result.voucher_labels,
    chips,months:availableMonths,monthLabels:['全部月份',...availableMonths.map(monthLabel)],monthIndex:availableMonths.indexOf(month)+1});
   this.monthTotals=result.month_totals||{};
   this.renderCards();
  }catch(error){
   if(current())this.setData({error:error.message||'发票读取失败，请重试'});
  }finally{
   if(current()){this.setData({loading:false});this.schedule();}
  }
 },
 more(){if(!this.data.loading&&this.data.hasMore)return this.refresh(true);},
 filter(values){
  this.pages=1;this.rows.clear();
  this.setData({...values,groups:[],total:0,selectableCount:0,hasMore:false});
  return this.refresh();
 },
 setTab(e){return this.filter({tab:e.currentTarget.dataset.key,category:'全部',monthIndex:0});},
 setMonth(e){return this.filter({monthIndex:Number(e.detail.value)});},
 setCategory(e){return this.filter({category:e.currentTarget.dataset.name});},
 renderCards(){
  const groups=new Map();
  let selectableCount=0,checked=0;
  for(const item of this.rows.values()){
   if(canSelect(item)){
    selectableCount++;
    if(this.selected.has(item.id)){this.selected.set(item.id,item);checked++;}
   }else this.selected.delete(item.id);
   const month=item.month;
   if(!groups.has(month))groups.set(month,{month,label:monthLabel(month),rows:[],sum:0});
   const group=groups.get(month);
   group.rows.push(card(item,this.selected.has(item.id)));
   group.sum+=item.amount_cents||0;
  }
  const selected=Array.from(this.selected.values());
  this.setData({
   groups:Array.from(groups.values()).map(group=>{
    const total=this.monthTotals?.[group.month];
    return {...group,count:total?.count??group.rows.length,amount:oa.money(total?.cents??group.sum)};
   }),
   selectableCount,allSelected:selectableCount>0&&checked===selectableCount,selectedCount:selected.length,
   selectedAmount:oa.money(selected.reduce((sum,item)=>sum+(item.amount_cents||0),0)),hasAttention:selected.some(isAttention)
  });
 },
 toggleSelect(e){
  const item=this.rows.get(e.currentTarget.dataset.id);
  if(!item||!canSelect(item)||this.data.creating)return;
  if(this.selected.has(item.id))this.selected.delete(item.id);
  else if(this.selected.size>=oa.maxBatchFiles)return this.limit();
  else this.selected.set(item.id,item);
  this.renderCards();
 },
 limit(){wx.showToast({title:'每单最多选择 '+oa.maxBatchFiles+' 份发票',icon:'none'});},
 toggleSelectAll(){
  if(this.data.creating)return;
  for(const item of this.rows.values()){
   if(!canSelect(item))continue;
   if(this.data.allSelected)this.selected.delete(item.id);
   else if(!this.selected.has(item.id)&&this.selected.size>=oa.maxBatchFiles){this.limit();break;}
   else this.selected.set(item.id,item);
  }
  this.renderCards();
 },
 async createDraft(){
  if(!this.active()||this.data.creating||!this.selected.size)return;
  this.setData({creating:true,error:''});
  try{
   const result=await api.request(base+'/drafts','POST',{item_ids:Array.from(this.selected.keys())});
   if(!this.active())return;
   this.selected.clear();this.renderCards();
   u.navigate('/pages/reimbursements/form?draft='+encodeURIComponent(result.draft_id));
  }catch(error){
   if(!this.active())return;
   if(error.status===409){this.selected.clear();await this.refresh();}
   if(this.active())this.setData({error:error.message});
  }finally{if(this.active())this.setData({creating:false});}
 },

 choose(){
  if(!this.active()||this.data.busy)return;
  const fail=error=>{if(this.active()&&!/cancel/.test(error.errMsg||''))this.setData({uploadError:'选择失败，请重试'});};
  wx.showActionSheet({itemList:['聊天中的 PDF 文件','聊天中的图片','相册或拍照'],success:choice=>{
   if(!this.active())return;
   const success=result=>this.addFiles(result.tempFiles);
   if(choice.tapIndex===2)wx.chooseMedia({count:9,mediaType:['image'],sourceType:['album','camera'],success,fail});
   else wx.chooseMessageFile({count:50,...(choice.tapIndex===0?{type:'file',extension:['pdf']}:{type:'image'}),success,fail});
  }});
 },
 addFiles(files){
  if(!this.active()||this.data.busy)return;
  const errors=[];
  for(const file of files){
   const path=file.path||file.tempFilePath;
   const name=file.name||path.split('/').pop();
   const ext=name.split('.').pop().toLowerCase();
   if(!['pdf','jpg','jpeg','png'].includes(ext)||!file.size||file.size>104857600||name.length>200){
    errors.push(name+'：仅支持 100 MB 以内 PDF/JPG/PNG');continue;
   }
   if(this.pending.some(row=>row.path===path))continue;
   this.pending.push({id:oa.uuid(),path,name,size:file.size,mime:ext==='pdf'?'application/pdf':ext==='png'?'image/png':'image/jpeg'});
  }
  this.validationError=errors.join('；');
  this.setData({uploadError:this.validationError});
  if(this.pending.length)return this.upload();
 },
 progress(){
  if(!this.active())return;
  const completed=this.pending.filter(file=>file.done).length;
  if(this.data.completed!==completed)this.setData({completed,percent:Math.round(completed*100/this.pending.length)});
 },
 async upload(){
  if(!this.active()||this.data.busy||!this.pending.length)return;
  this.setData({busy:true,uploadCount:this.pending.length,completed:0,percent:0,failedCount:0,uploadError:''});
  this.keepAwake(true);
  let message='';
  try{
   for(let i=0;i<this.pending.length&&this.active();i+=50){
    await this.uploadGroup(this.pending.slice(i,i+50),base+'/uploads/reserve',base+'/uploads/confirm');
   }
  }catch(error){message=error.message;}
  finally{
   if(this.active()){
    this.keepAwake(false);
    const any=this.pending.some(file=>file.done);
    this.pending=this.pending.filter(file=>!file.done);
    const failure=this.pending[0];
    this.setData({busy:false,failedCount:this.pending.length,uploadError:[this.validationError,message||failure?.error].filter(Boolean).join('；')});
    if(any)await this.filter({tab:'available',category:'全部',monthIndex:0});
   }
  }
 },

 async previewItem(e){
  const id=e.currentTarget.dataset.id;
  const item=this.data.editor?.id===id?this.data.editor:this.rows.get(id);
  if(!item||!this.active())return;
  try{
   await attachments.open({name:item.original_name||item.name,mime:item.mime,kind:item.mime==='application/pdf'?'pdf':'image',
    content_url:base+'/'+encodeURIComponent(id)+'/preview'},{showMenu:true,isCurrent:()=>this.active()});
  }catch(error){if(this.active())wx.showToast({title:error.message||'预览失败',icon:'none'});}
 },
 openLinked(e){
  const item=this.rows.get(e.currentTarget.dataset.id);
  if(item?.draft_id)u.navigate('/pages/reimbursements/form?draft='+encodeURIComponent(item.draft_id));
  else if(item?.reimbursement_version_id)u.navigate('/pages/reimbursements/detail?id='+item.reimbursement_version_id);
 },
 openActions(e){
  const item=this.rows.get(e.currentTarget.dataset.id);
  if(item&&canSelect(item))this.setData({actions:{id:item.id,name:item.original_name}});
 },
 closeActions(){this.setData({actions:null});},
 retryRecognition(e){
  const item=this.rows.get(e.currentTarget.dataset.id);
  this.closeActions();
  if(!item||!canSelect(item))return;
  if(!item.is_manually_edited)return this.changeItem(item,'POST');
  wx.showModal({title:'重新识别',content:'重新识别将覆盖你的手工修改，是否继续？',confirmText:'重新识别',
   success:result=>{if(result.confirm)this.changeItem(item,'POST');}});
 },
 deleteItem(e){
  const item=this.rows.get(e.currentTarget.dataset.id);
  this.closeActions();
  if(!item||!canSelect(item))return;
  wx.showModal({title:'删除发票',content:'确定从发票站删除「'+item.original_name+'」？',confirmText:'删除',confirmColor:'#c9352b',
   success:result=>{if(result.confirm)this.changeItem(item,'DELETE');}});
 },
 async changeItem(item,method){
  if(!this.active()||this.changing)return;
  this.changing=true;
  try{
   await api.request(base+'/'+item.id+(method==='POST'?'/retry':''),method,{});
   if(!this.active())return;
   this.selected.delete(item.id);this.rows.delete(item.id);this.renderCards();
   await this.refresh();
  }catch(error){if(this.active())this.setData({error:error.message});}
  finally{this.changing=false;}
 },
 noop(){},
 openEdit(e){
  const item=this.rows.get(e.currentTarget.dataset.id);
  if(!item||!canSelect(item))return;
  const source=item.manual_items?.length?item.manual_items:item.items;
  const lines=(source?.length?source:[item]).map(row=>({
   id:row.id,category:row.category||'其他费用',amount:String(row.amount??(row.amount_cents==null?'':oa.money(row.amount_cents))),
   occurred_on:row.occurred_on||'',voucher_label:row.voucher_label||'',summary:row.summary||'',invoice_number:row.invoice_number||'',
   categoryIndex:Math.max(0,this.data.categories.indexOf(row.category||'其他费用')),voucherIndex:this.data.vouchers.indexOf(row.voucher_label)+1
  }));
  this.setData({editError:'',editor:{id:item.id,revision:item.revision,name:item.original_name,mime:item.mime,
   warning:(item.issues||[]).join('；')||item.error_message,lines,multi:lines.length>1,amount:editTotal(lines)},
   voucherChoices:['未指定',...this.data.vouchers]});
 },
 closeEdit(){if(!this.data.saving)this.setData({editor:null,editError:''});},
 toggleVoucher(e){
  const {editor,saving}=this.data;
  if(saving||!editor?.multi)return;
  const index=Number(e.currentTarget.dataset.index);
  const expanded=!editor.lines[index].expanded;
  this.setData({['editor.lines['+index+'].expanded']:expanded,'editor.expanded':expanded||editor.lines.some((line,i)=>index!==i&&line.expanded)});
 },
 editField(e){
  const {index,field}=e.currentTarget.dataset;
  if(!this.data.editor||this.data.saving)return;
  const lines=this.data.editor.lines.slice();
  const line={...lines[index]};
  const value=e.detail.value;
  if(field==='category'){line.categoryIndex=Number(value);line.category=this.data.categories[value];}
  else if(field==='voucher_label'){line.voucherIndex=Number(value);line.voucher_label=this.data.vouchers[Number(value)-1]||'';}
  else line[field]=value;
  lines[index]=line;
  this.setData({['editor.lines['+index+']']:line,'editor.amount':editTotal(lines),editError:''});
 },
 clearDate(e){this.editField({currentTarget:e.currentTarget,detail:{value:''}});},
 async saveEdit(){
  const editor=this.data.editor;
  if(!editor||!this.active()||this.data.saving)return;
  const items=[];
  for(const line of editor.lines){
   const summary=line.summary.trim(),invoice_number=line.invoice_number.trim()||null;
   const error=!this.data.categories.includes(line.category)?'请选择归类大类':
    !oa.cents(line.amount)?'请填写大于零的金额，最多两位小数':
    line.occurred_on&&!oa.validInvoiceDate(line.occurred_on)?'请填写有效日期':
    line.voucher_label&&!this.data.vouchers.includes(line.voucher_label)?'请选择有效凭证类型':
    !summary||summary.length>200?'请填写 1 至 200 字费用说明':invoice_number?.length>100?'凭证号码最多 100 字':'';
   if(error){this.setData({editError:(editor.multi?'第 '+(items.length+1)+' 笔：':'')+error});return;}
   items.push({...(editor.multi && line.id?{id:line.id}:{}),category:line.category,amount:line.amount,occurred_on:line.occurred_on||null,voucher_label:line.voucher_label||null,summary,invoice_number});
  }
  this.setData({saving:true,editError:''});
  try{
   const {item}=await api.request(base+'/'+editor.id,'PUT',{revision:editor.revision,...(editor.multi?{items}:items[0])});
   if(!this.active())return;
   this.rows.set(item.id,item);this.renderCards();
   this.setData({editor:null,editError:''});
   wx.showToast({title:'已保存',icon:'success'});
   await this.refresh();
  }catch(error){if(this.active())this.setData({editError:error.message||'保存失败，请重试'});}
  finally{if(this.active())this.setData({saving:false});}
 }
});
