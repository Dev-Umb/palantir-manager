const api=require('../../services/api'),u=require('../../utils/page'),oa=require('./common');
function manualReviewCount(draft){
 if(!draft.batch_id)return 0;
 const incomplete=draft.payload.items.filter(item=>
  !oa.cents(item.amount) || (typeof item.description==='string' && !item.description.trim()) ||
  (Array.isArray(item.attachments) && (!item.attachments.length || item.attachments.some(file=>['attention','failed'].includes(file?.evidence_status))))
 );
 return Math.max(draft.manual_review_count||0,incomplete.length);
}
Page({data:{approval:false,completed:false,total:0,scope:'mine',status:'',type:'',rows:[],page:1,last:1,loading:false,deleting:'',error:'',canSubmit:false,batchEnabled:false,batches:[],batchPage:1,batchLast:1,statusLabels:['全部状态','审批中','审批通过','已驳回','已撤回'],types:['全部类型','差旅交通','客户招待','办公采购','其他'],statusIndex:0,typeIndex:0},
 onLoad(q={}){this.setData({approval:q.approval==='1'});if(q.status==='pending')this.setData({status:'pending',statusIndex:1});if(!this.data.approval && q.scope==='drafts')this.setData({scope:'drafts'});u.attach(this,{rows:[],total:0,canSubmit:false,stationEnabled:false,stationCount:0,stationAmount:""});},onUnload(){clearTimeout(this.batchTimer);this.visible=false;u.unload.call(this);},onHide(){this.visible=false;clearTimeout(this.batchTimer);},onShow(){this.visible=true;if(u.requireLogin(this.data.approval?'approval':this.data.scope==='drafts'?'drafts':'result'))this.refresh();},
 back(){
  if(getCurrentPages().length>1){
   wx.navigateBack({delta:1});
   return;
  }
  wx.switchTab({url:'/pages/index/index',fail:()=>wx.showToast({title:'无法打开工作台，请重试',icon:'none'})});
 },
 refresh(){
  clearTimeout(this.batchTimer);
  if(this.data.approval)this.setData({rows:[],total:0,last:1});
  const scope=this.data.scope;
  return u.run(this,async()=>{
   const sequence=this.sequence;
   if(this.data.approval){
    await api.session();
    if(!oa.isAdmin())throw Error('当前账号无权审批');
    const r=await api.request('/reimbursements/approvals?'+api.query({page:this.data.page,...(this.data.completed?{scope:'completed'}:{})}));
    return {rows:r.records.data.map(oa.display),total:r.records.total,last:r.records.last_page,canSubmit:false};
   }
   const isDrafts=scope==='drafts';
   const [r,o]=await Promise.all([
    api.request((isDrafts?'/reimbursements/drafts?':'/reimbursements?')+api.query({scope,status:this.data.status,type:this.data.type,page:this.data.page})),
    api.request('/reimbursements/options')
   ]);
   let batches=[],batchLast=1;
   if(isDrafts && this.sequence===sequence && this.data.scope===scope && o.batch_enabled && o.capabilities.submit){
    const result=await api.request('/reimbursements/batches?page='+this.data.batchPage);
    batchLast=result.records.last_page;
    batches=result.records.data.filter(batch=>{
     if(batch.status==='uploading')return batch.total>0;
     if(batch.status==='attention')return batch.failed_names.length>0 || (batch.draft_count>0 && batch.manual_names?.length>0);
     return batch.status==='processing';
    }).slice(0,5).map(batch=>({...batch,
     manual_names:batch.draft_count>0?(batch.manual_names||[]):[],
     percent:batch.total?Math.round(100*(batch.status==='uploading'?batch.uploaded:batch.processed)/batch.total):0,
     label:batch.status==='attention' && batch.failed_names.length
      ? batch.failed_names.length+' 份原件未生成草稿'
      : {uploading:'等待上传',processing:'正在识别',attention:'已整理，请查看草稿'}[batch.status]
    }));
   }
   if(this.visible && this.sequence===sequence && this.data.scope==='drafts' && batches.some(b=>b.status==='processing'))this.batchTimer=setTimeout(()=>this.refresh(),5000);
   const rows=r.records.data.map(row=>isDrafts?{
    id:row.id,revision:row.revision,title:row.payload.title||'未命名报销',batchId:row.batch_id,stationDraft:row.batch_source==='invoice_station',
    itemCount:row.payload.items.length,manualCount:manualReviewCount(row),unread:row.unread,type:row.payload.type||'未选择类型',
    date:oa.timestamp(row.updated_at),state:'草稿',total:oa.money(row.payload.items.reduce((sum,item)=>sum+(oa.cents(item.amount)||0),0))
   }:oa.display(row));
   return {stationEnabled:o.invoice_station_enabled===true,stationCount:o.station_available||0,stationAmount:oa.money(o.station_available_cents||0),unreadDrafts:r.unread_drafts,batchLast,batchEnabled:o.batch_enabled,batches,types:['全部类型',...o.types],
    typeLabels:['全部类型',...o.types.map(t=>t==='差旅交通'?'差旅交通费':t)],rows,last:r.records.last_page,canSubmit:o.capabilities.submit};
  });
 },
 approvalTab(e){
  const completed=e.currentTarget.dataset.tab==='completed';
  if(!this.data.approval || this.data.completed===completed)return;
  this.setData({completed,page:1});
  return this.refresh();
 },
 scope(e){this.setData({scope:e.currentTarget.dataset.scope,page:1});this.refresh();},filter(e){const key=e.currentTarget.dataset.key,index=Number(e.detail.value);this.setData(key==='status'?{status:['','pending','approved','rejected','withdrawn'][index],statusIndex:index,page:1}:{type:index?this.data.types[index]:'',typeIndex:index,page:1});this.refresh();},
 previous(){if(this.data.page>1){this.setData({page:this.data.page-1});this.refresh();}},next(){if(this.data.page<this.data.last){this.setData({page:this.data.page+1});this.refresh();}},
 async deleteDraft(e){
  const id=e.currentTarget.dataset.id,row=this.data.rows.find(r=>r.id===id);
  if(this.data.scope!=='drafts'||!row||this.data.deleting)return;
  const epoch=api.epoch();this.setData({deleting:id});
  try{
   const result=await new Promise(resolve=>wx.showModal({title:'删除草稿',content:'确定删除“'+row.title+'”吗？删除后无法继续编辑。',confirmText:'删除',confirmColor:'#c0392b',cancelText:'取消',success:resolve,fail:()=>resolve({confirm:false})}));
   if(!result.confirm||epoch!==api.epoch()||!this.visible)return;
   await api.request('/reimbursements/drafts/'+id,'DELETE',{revision:row.revision});
   if(epoch!==api.epoch()||!this.visible)return;
   if(this.data.scope==='drafts')this.setData({rows:this.data.rows.filter(r=>r.id!==id),page:this.data.rows.length===1?Math.max(1,this.data.page-1):this.data.page});
   wx.showToast({title:'草稿已删除',icon:'success'});await this.refresh();
  }catch(error){if(epoch===api.epoch()&&this.visible)this.setData({error:error.message||'删除失败，请重试'});}
  finally{this.setData({deleting:''});}
 },
 station(){if(this.data.stationEnabled && this.data.canSubmit)u.navigate('/pages/reimbursements/station');},
 open(e){u.navigate((this.data.scope==='drafts'?'/pages/reimbursements/form?draft=':'/pages/reimbursements/detail?id=')+e.currentTarget.dataset.id+(this.data.approval?'&approval=1':'')+(this.data.completed?'&completed=1':''));},batch(e){u.navigate('/pages/reimbursements/batch'+(e.currentTarget.dataset.id?'?id='+e.currentTarget.dataset.id:''));},create(){u.navigate('/pages/reimbursements/form');},notices(){u.navigate('/pages/reimbursements/notices');}
});
