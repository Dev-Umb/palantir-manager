const api=require('../../services/api'),u=require('../../utils/page'),oa=require('./common'),attachments=require('../../services/attachments');
Page({data:{record:null,loading:false,error:'',progress:true,cc:true,busy:false,canApprove:false,decisionNote:'',decisionResult:''},onLoad(o){this.id=o.id;this.approvalEntry=o.approval==='1';this.completed=o.completed==='1';u.attach(this,{record:null,showOriginals:false,approvalEntry:false,rejectSheet:false,canApprove:false,decisionNote:'',decisionResult:'',busy:false});},onUnload:u.unload,onShow(){if(u.requireLogin())this.refresh();},refresh(){if(this.data.busy)return;this.setData({canApprove:false,record:null});return u.run(this,async()=>{await api.session();const record=oa.display((await api.request('/reimbursements/versions/'+this.id)).record);return {record,approvalEntry:this.approvalEntry && oa.isAdmin(),canApprove:this.approvalEntry&&!this.completed&&oa.isAdmin()&&record.can_decide};});},toggle(e){const k=e.currentTarget.dataset.key;this.setData({[k]:!this.data[k]});},version(e){u.navigate('/pages/reimbursements/detail?id='+e.currentTarget.dataset.id+(this.approvalEntry?'&approval=1':'')+(this.completed?'&completed=1':''));},resubmit(){
  if(!this.data.record?.can_resubmit || this.approvalEntry)return;
  const draft=this.data.record.withdrawal_draft_id;
  u.navigate('/pages/reimbursements/form?'+(draft?'draft='+draft:'id='+this.id));
 },
 toggleGroup(e){
  const groups=this.data.record.expenseSummary.groups;
  const index=groups.findIndex(group=>group.description===e.currentTarget.dataset.category);
  if(index>=0)this.setData({['record.expenseSummary.groups['+index+'].open']:!groups[index].open});
 },
 toggleOriginals(){this.setData({showOriginals:!this.data.showOriginals});},
 openReject(){if(this.data.canApprove&&!this.data.busy)this.setData({rejectSheet:true});},closeReject(){if(!this.data.busy)this.setData({rejectSheet:false});},
 note(e){if(!this.data.busy)this.setData({decisionNote:e.detail.value});},
 async withdraw(){
  const record=this.data.record;
  if(!record?.can_withdraw || this.data.busy || this.data.loading)return;
  const epoch=api.epoch(),sequence=this.sequence;
  const current=()=>epoch===api.epoch() && sequence===this.sequence;
  this.setData({busy:true,error:'',decisionResult:''});
  let refresh=false;
  try{
   const confirmed=await new Promise((resolve,reject)=>wx.showModal({title:'撤回这笔报销申请？',content:'审批将停止，费用和附件自动保存到我的草稿，已有审批记录会保留。',confirmText:'撤回申请',success:r=>resolve(r.confirm),fail:reject}));
   if(!confirmed || !current())return;
   const result=await api.request('/reimbursements/versions/'+record.id+'/withdraw','POST',{});
   if(current())this.setData({record:oa.display(result.record),canApprove:false,decisionResult:result.record.withdrawal_draft_id?'已撤回，已保存到我的草稿':'已撤回申请'});
  }catch(e){if(current()){refresh=true;this.setData({error:e.message || '请刷新核对申请状态'});}}
  finally{if(current())this.setData({busy:false});}
  if(refresh && current()){const message=this.data.error;await this.refresh();if(epoch===api.epoch() && this.sequence===sequence+1)this.setData({error:message});}
 },
 async decide(e){
  if(this.data.busy||this.data.loading||!this.data.canApprove||!oa.isAdmin())return;
  const decision=e.currentTarget.dataset.decision,record=this.data.record,note=this.data.decisionNote.trim();
  if(!['approve','reject'].includes(decision))return;
  if(decision==='reject'&&!note){this.setData({error:'请填写驳回原因'});return;}
  const epoch=api.epoch(),sequence=this.sequence,actor=api.user().id;
  const current=()=>epoch===api.epoch()&&sequence===this.sequence;
  this.setData({busy:true,error:'',decisionResult:''});
  let refresh=false,sent=false;
  try{
   const confirmed=await new Promise((resolve,reject)=>wx.showModal({title:decision==='approve'?'确认通过报销？':'确认驳回报销？',content:record.title+' · ¥'+record.total,success:r=>resolve(r.confirm),fail:()=>reject(Error('无法确认，请重试'))}));
   if(!current()||!confirmed)return;
   await api.session();
   if(!current())return;
   if(api.user()?.id!==actor||!oa.isAdmin()){this.setData({canApprove:false,record:null,decisionNote:''});throw Error('当前账号无权审批，请刷新');}
   sent=true;
   const response=await api.request('/reimbursements/versions/'+record.id+'/decision','POST',{node_index:record.node_index,decision,note});
   if(!current())return;
   const updated=oa.display(response.record);
   this.setData({rejectSheet:false,record:updated,canApprove:this.approvalEntry&&oa.isAdmin()&&updated.can_decide,decisionNote:'',decisionResult:decision==='approve'?'已提交通过意见':'已驳回'});
  }catch(error){
   if(current()){
    refresh=error.status===403||error.status===409;
    this.setData({canApprove:error.status===422&&oa.isAdmin(),error:!error.status&&sent?error.message+'；审批结果尚未确认，请刷新核对后再操作':error.message});
   }
  }finally{if(current())this.setData({busy:false});}
  if(refresh&&current()){
   const message=this.data.error;
   await this.refresh();
   if(epoch===api.epoch()&&this.sequence===sequence+1)this.setData({error:message});
  }
 },
 async file(e){
  if(this.data.busy)return;
  const {i,j,action}=e.currentTarget.dataset;
  const file=this.data.record?.items[i]?.attachments[j];
  if(!file || !['preview','download','share'].includes(action))return;
  const sequence=this.sequence,isCurrent=()=>this.sequence===sequence;
  const attachment={name:file.name,mime:file.mime,kind:file.mime==='application/pdf'?'pdf':'image'};
  this.setData({busy:true,error:''});
  try{
   if(action==='preview')await attachments.open({...attachment,content_url:file.preview_url},{showMenu:true,isCurrent});
   else await attachments.share({...attachment,content_url:file.download_url},{isCurrent});
  }catch(error){
   if(isCurrent()){
    this.setData({error:error.message});
    wx.showToast({title:error.message,icon:'none'});
   }
  }finally{if(isCurrent())this.setData({busy:false});}
 },
 async zip(){if(this.data.busy)return;this.setData({busy:true,error:''});try{const r=this.data.record;await oa.download(r.zip_url,'BX-'+r.reimbursement_id+'-V'+r.number+'-发票.zip');}catch(e){this.setData({error:e.message});}finally{this.setData({busy:false});}}
});
