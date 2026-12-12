const attachments=require('../../services/attachments');const api=require('../../services/api');const b=require('../../services/business');const u=require('../../utils/page');
Page({data:{p:null,fields:[],contracts:[],tab:'概况',tabs:['概况','合同','回款明细'],canUpload:false,canEdit:false,error:'',loading:false},onLoad(q){this.id=q.id;u.attach(this,{p:null,fields:[],contracts:[],canUpload:false,canEdit:false});},onUnload:u.unload,onShow(){this.refresh();},refresh(){return u.run(this,async()=>{const r=await b.detail(this.id);return {p:r.project,fields:b.rows(r.selectedRecord,r.currentObject.fields),contracts:(r.selectedRecord.contracts||[]).map(c=>({...c,amountText:b.money(c.payload.amount),files:Object.values(c.attachment_previews||{}).flat()})),canUpload:!!(r.can.manage_contracts&&r.can.update&&r.selectedRecord.can_update!==false),canEdit:r.can.update&&r.selectedRecord.can_update!==false};});},tab(e){this.setData({tab:e.currentTarget.dataset.tab});},toggleContract(e){const id=e.currentTarget.dataset.id;this.setData({contracts:this.data.contracts.map(contract=>contract.id===id?{...contract,expanded:!contract.expanded}:contract)});},edit(){u.navigate('/pages/edit/edit?id='+encodeURIComponent(this.id));},
 async attachment(e){
  const {contract,index,action}=e.currentTarget.dataset;
  const file=this.data.contracts.find(c=>c.id===contract)?.files[Number(index)];
  if(!file || this.openingAttachment)return;
  const sequence=this.sequence,isCurrent=()=>this.sequence===sequence;
  this.openingAttachment=true;
  this.setData({error:''});
  try{
   if(action==='share')await attachments.share(file,{isCurrent});
   else await attachments.open(file,{showMenu:true,isCurrent});
  }catch(error){
   if(isCurrent()){
    this.setData({error:error.message});
    wx.showToast({title:error.message,icon:'none'});
   }
  }finally{this.openingAttachment=false;}
 },
 upload(e){if(this.data.canUpload)u.navigate('/pages/contract-upload/contract-upload?project='+encodeURIComponent(this.id)+'&contract='+encodeURIComponent(e.currentTarget.dataset.id||''));}});