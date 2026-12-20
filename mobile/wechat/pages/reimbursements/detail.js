const api=require('../../services/api'),u=require('../../utils/page'),oa=require('./common'),attachments=require('../../services/attachments');

function canReadVouchers(record,approvalEntry){
 const user=api.user();
 if(!user || user.roles?.some(role=>['cashier','timebook_operator'].includes(role.name)))return false;
 return approvalEntry?oa.isAdmin():user.id!=null && record?.owner?.id===user.id;
}

function displayRecord(raw,approvalEntry,previous){
 const record=oa.display(canReadVouchers(raw,approvalEntry)?raw:{...raw,voucher_pdfs:[],voucher_pdfs_url:null});
 if(previous?.id===record.id && record.voucher_pdfs?.length){
  for(const group of record.expenseSummary.groups){
   const old=previous.expenseSummary.groups.find(g=>g.description===group.description);
   if(old)group.open=old.open;
  }
 }
 return record;
}

function afterAction(raw,approvalEntry,previous){
 const pdfs=previous?.id===raw.id && previous.voucher_pdfs ? {voucher_pdfs:previous.voucher_pdfs,voucher_pdfs_url:previous.voucher_pdfs_url} : {};
 return displayRecord({...raw,...pdfs},approvalEntry,previous);
}

Page({
 data:{record:null,loading:false,error:'',progress:true,cc:true,busy:false,canApprove:false,decisionNote:'',decisionResult:''},
 onLoad(o){
  this.id=o.id;
  this.approvalEntry=o.approval==='1';
  this.completed=o.completed==='1';
  this.hidden=false;
  u.attach(this,{record:null,showOriginals:false,approvalEntry:false,rejectSheet:false,canApprove:false,decisionNote:'',decisionResult:'',busy:false});
  this.releasePdfUpdates=api.onClear(()=>this.stopPdfUpdates());
 },
 onUnload(){this.hidden=true;this.stopPdfUpdates();this.releasePdfUpdates?.();u.unload.call(this);},
 onHide(){this.hidden=true;this.stopPdfUpdates();},
 onShow(){
  this.hidden=false;
  if(this.data.busy)return this.schedulePdfUpdates();
  if(u.requireLogin())return this.refresh();
 },
 async refresh(){
  if(this.data.busy)return;
  this.stopPdfUpdates();
  const previous=this.data.record;
  this.setData({canApprove:false,record:null});
  await u.run(this,async()=>{
   await api.session();
   const approvalEntry=this.approvalEntry && oa.isAdmin();
   const result=await api.request('/reimbursements/versions/'+this.id+(approvalEntry?'?approval=1':'?vouchers=1'));
   const record=displayRecord(result.record,approvalEntry,previous);
   return {record,approvalEntry,canApprove:approvalEntry&&!this.completed&&record.can_decide};
  });
  this.schedulePdfUpdates();
 },
 stopPdfUpdates(){
  if(this.pdfTimer!=null)clearTimeout(this.pdfTimer);
  this.pdfTimer=null;
  this.pdfSequence=(this.pdfSequence||0)+1;
 },
 schedulePdfUpdates(delay=3000){
  const record=this.data.record;
  if(this.hidden || this.pdfTimer!=null || !record?.voucher_pdfs_url || !canReadVouchers(record,this.data.approvalEntry) ||
     !record.voucher_pdfs?.some(pdf=>pdf.status==='pending'))return;
  const epoch=api.epoch(), token=this.pdfSequence, id=record.id, url=record.voucher_pdfs_url;
  const current=()=>epoch===api.epoch() && token===this.pdfSequence && !this.hidden &&
   this.data.record?.id===id && canReadVouchers(this.data.record,this.data.approvalEntry);
  this.pdfTimer=setTimeout(async()=>{
   try{
    if(!current())return;
    const result=await api.request(url);
    if(!current() || result.version_id!==id || !Array.isArray(result.voucher_pdfs))return;
    const pdfs=result.voucher_pdfs;
    const groups=this.data.record.expenseSummary.groups.map(group=>{
     const pdf=pdfs.find(p=>p.category===group.description && p.original_count===group.fileCount);
     return group.pdf && pdf ? {...group,pdf} : group;
    });
    this.setData({'record.voucher_pdfs':pdfs,'record.expenseSummary.groups':groups});
   }catch(error){
    if(!current())return;
    if(error.status===403 || error.status===404){
     this.setData({canApprove:false,record:null,approvalEntry:false,rejectSheet:false,error:'凭证访问权限或记录已变化，请刷新'});
    }
   }finally{
    if(token===this.pdfSequence)this.pdfTimer=null;
    if(current())this.schedulePdfUpdates(Math.min(delay+2000,15000));
   }
  },delay);
 },
 toggle(e){const k=e.currentTarget.dataset.key;this.setData({[k]:!this.data[k]});},
 version(e){u.navigate('/pages/reimbursements/detail?id='+e.currentTarget.dataset.id+(this.approvalEntry?'&approval=1':'')+(this.completed?'&completed=1':''));},
 resubmit(){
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
   if(current())this.setData({record:afterAction(result.record,false,this.data.record),canApprove:false,decisionResult:result.record.withdrawal_draft_id?'已撤回，已保存到我的草稿':'已撤回申请'});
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
   const previous=this.data.record;
   if(!previous || !this.data.approvalEntry || !oa.isAdmin())return;
   const updated=afterAction(response.record,true,previous);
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
 async voucher(e){
  if(this.data.busy || !canReadVouchers(this.data.record,this.data.approvalEntry))return;
  const {category,action}=e.currentTarget.dataset;
  const pdf=this.data.record?.expenseSummary.groups.find(group=>group.description===category)?.pdf;
  if(!pdf || pdf.status!=='ready' || !['preview','download'].includes(action))return;
  const sequence=this.sequence,epoch=api.epoch(),id=this.data.record.id;
  const isCurrent=()=>!this.hidden && this.sequence===sequence && api.epoch()===epoch &&
   this.data.record?.id===id && canReadVouchers(this.data.record,this.data.approvalEntry);
  const file={name:pdf.name,mime:'application/pdf',kind:'pdf',size:pdf.size,
   content_url:action==='preview'?pdf.preview_url:pdf.download_url};
  this.setData({busy:true,error:''});
  try{
   if(action==='preview')await attachments.open(file,{showMenu:true,isCurrent,voucher:true});
   else await attachments.exportPdf(file,{isCurrent,voucher:true});
  }catch(error){
   if(isCurrent()){
    const message=error.message || '合并件暂不可用，请展开费用查看原件';
    this.setData({error:message});
    wx.showToast({title:message,icon:'none'});
   }
  }finally{
   if(sequence===this.sequence && epoch===api.epoch()){
    this.setData({busy:false});
    this.schedulePdfUpdates();
   }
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
   else if(action==='download' && this.data.approvalEntry && attachment.kind==='pdf')await attachments.exportPdf({...attachment,content_url:file.download_url},{isCurrent});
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
