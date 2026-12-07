const api=require('../../services/api');const u=require('../../utils/page');
const ai=require('./ai');const intake=require('./intake');const procurement=require('./procurement');
const titles={ai:'AI 助手',quote:'报价单',upload:'上传合同',procurement:'招采信息',notifications:'通知中心'};
function notificationRows(rows){return rows.map(item=>{const value=new Date(item.triggered_at);const valid=item.triggered_at&&!Number.isNaN(value.getTime());const date=valid?new Date(value.getTime()+8*60*60*1000):null;return {...item,displayDate:date?date.toISOString().slice(0,10):''};});}
Page({
 data:{kind:'',title:'业务工具',items:[],tenders:[],reimbursementNotices:[],aiDraftNotices:[],reimbursementPage:1,reimbursementLast:1,aiNoticePage:1,aiNoticeLast:1,reimbursementNoticesError:'',page:1,last:1,tenderPage:1,tenderLast:1,error:'',loading:false,busy:false,prompt:'',run:null,conversation:'',messages:[],aiArtifacts:[],sources:[],aiStatus:'',aiActive:false,aiError:'',formValues:{},quoteId:'',quoteGenerated:false,quote:null,intakes:[],uploadFile:null,intake:null,intakeActive:false,intakeFields:{},intakeProject:null,intakeProjects:[],contractChoice:'',projectSearch:'',projectWeight:'',intakePreview:null,updateAmount:false,procurementQuery:'',procurementPage:1,procurementLast:1,procurementTotal:0,notices:[],notice:null,noticeReport:[],procurementFilters:{method:'',priority:'',time:'published',start:'',end:''},procurementDraft:{},procurementMethods:['全部采购方式'],procurementTotals:{},procurementLoaded:false,procurementSheet:false,procurementWarnings:[],procurementScrollTop:0,canAnalyzeProcurement:false},
 onLoad(q){this.disposed=false;this.sessionEpoch=api.epoch();this.release=api.onClear(()=>{clearTimeout(this.timer);this.pendingAi=null;this.chatInitialized=false;this.accessCheck=(this.accessCheck||0)+1;this.setData({...(this.chatRoute?{kind:'',title:'业务工具'}:{}),items:[],tenders:[],reimbursementNotices:[],aiDraftNotices:[],run:null,messages:[],aiArtifacts:[],sources:[],quote:null,intakes:[],intake:null,intakeFields:{},intakeProject:null,intakeProjects:[],intakePreview:null,notices:[],notice:null,noticeReport:[],procurementFilters:{method:'',priority:'',time:'published',start:'',end:''},procurementDraft:{},procurementMethods:['全部采购方式'],procurementTotals:{},procurementLoaded:false,procurementSheet:false,procurementWarnings:[],procurementScrollTop:0,canAnalyzeProcurement:false,prompt:'',conversation:'',formValues:{},quoteId:'',uploadFile:null,projectSearch:'',projectWeight:'',busy:false,aiActive:false,intakeActive:false,error:'登录已失效，请重新登录'});});const kind=Object.prototype.hasOwnProperty.call(titles,q.kind)?q.kind:'ai';
  this.chatRoute=['ai','quote'].includes(kind)?kind:null;
  this.procurementId=q.procurementId;
  if(!this.chatRoute){this.setData({kind,title:titles[kind]});this.refresh();}
 },
 async refreshChatAccess(){
  const check=this.accessCheck=(this.accessCheck||0)+1;
  this.setData({canAnalyzeProcurement:false,...(this.chatRoute?{kind:'',title:'业务工具'}:{})});
  clearTimeout(this.timer);
  const allowed=await api.canUseChat();
  if(this.disposed || !this.visible || check!==this.accessCheck || this.sessionEpoch!==api.epoch())return;
  if(!this.chatRoute){this.setData({canAnalyzeProcurement:allowed});return;}
  if(!allowed){this.setData({error:'此功能暂未开放',busy:false,aiActive:false});return;}
  this.setData({kind:this.chatRoute,title:titles[this.chatRoute],error:''});
  if(!this.chatInitialized){
   this.chatInitialized=true;
   if(this.chatRoute==='quote')this.setData({prompt:'请帮我制作固定模板报价单，先询问所需资料。'});
   this.restoreAi();
   if(this.chatRoute==='ai' && /^\d+$/.test(this.procurementId||''))this.setData({prompt:[this.data.prompt,'请分析招采记录 ID '+this.procurementId+'，核对采购规模、资格条件、截止时间和待核实事项，并给出跟进建议。'].filter(Boolean).join('\n\n')});
  }
  this.setData({busy:false,aiActive:['queued','running'].includes(this.data.run?.status)});
  this.schedule();
 },
 onShow(){this.visible=true;if(this.chatRoute || this.data.kind==='procurement')this.refreshChatAccess();if(this.sessionEpoch!==api.epoch()&&api.user()){this.sessionEpoch=api.epoch();this.refresh();}if(this.data.kind==='notifications'&&!this.data.busy)this.refresh();if(this.data.run)this.setData({aiActive:['queued','running'].includes(this.data.run.status)});this.schedule();},
 onHide(){this.visible=false;if(this.chatRoute)this.setData({kind:'',title:'业务工具'});clearTimeout(this.timer);},
 onUnload(){this.disposed=true;clearTimeout(this.timer);if(this.release)this.release();},
 isCurrent(){return (!this.chatRoute||this.data.kind===this.chatRoute)&&!this.disposed&&this.sessionEpoch===api.epoch();},
 safeData(data){if(this.isCurrent())this.setData(data);},
 async act(fn){if(this.data.busy||!this.isCurrent())return;this.safeData({busy:true,error:''});try{return await fn();}catch(e){this.safeData({error:e.message||'操作失败，请重试'});}finally{this.safeData({busy:false});}},
 confirmAction(title,content,fn){if(this.data.busy||!this.isCurrent())return;wx.showModal({title,content,success:r=>{if(r.confirm)this.act(fn);}});},
 schedule(){clearTimeout(this.timer);if(!this.visible||!this.isCurrent()||(!this.data.aiActive&&!this.data.intakeActive))return;this.timer=setTimeout(async()=>{if(this.data.aiActive)await this.pollAi();else if(this.data.intakeActive)await this.pollIntake();if(!this.data.error)this.schedule();},2000);},
 refresh(){if(this.chatRoute && !this.data.kind)return this.refreshChatAccess();if(this.data.kind==='notifications')return this.loadNotifications();if(this.data.kind==='upload')return this.data.intake?this.pollIntake().then(()=>this.schedule()):this.loadIntakes();if(this.data.kind==='procurement')return this.loadProcurement();return this.pollAi().then(()=>this.schedule());},
 async loadNotifications(){return this.act(async()=>{const r=await api.page('/notifications?'+api.query({page:this.data.page,tender_page:this.data.tenderPage}));this.safeData({items:notificationRows(r.notifications.data),tenders:notificationRows(r.tenderNotifications.data),last:r.notifications.last_page,tenderLast:r.tenderNotifications.last_page});try{const oa=await api.request('/reimbursements/notices?'+api.query({page:this.data.reimbursementPage,ai_page:this.data.aiNoticePage}));this.safeData({reimbursementNotices:notificationRows(oa.notices.data.map(n=>({...n,triggered_at:n.created_at}))),aiDraftNotices:notificationRows((oa.aiDraftNotices?.data||[]).map(n=>({...n,triggered_at:n.created_at}))),reimbursementLast:oa.notices.last_page,aiNoticeLast:oa.aiDraftNotices?.last_page||1,reimbursementNoticesError:''});}catch(e){this.safeData({reimbursementNotices:[],aiDraftNotices:[],reimbursementNoticesError:e.status===403?'':e.message||'报销通知加载失败，请重试'});}});},
 openReimbursementNotice(e){u.navigate('/pages/reimbursements/detail?id='+e.currentTarget.dataset.id);},openAiDraftNotice(e){const {id,version}=e.currentTarget.dataset;u.navigate(version?'/pages/reimbursements/detail?id='+version:'/pages/reimbursements/form?draft='+id);},noticePage(e){const {kind,step}=e.currentTarget.dataset;const key=kind==='ai'?'aiNoticePage':'reimbursementPage',last=kind==='ai'?this.data.aiNoticeLast:this.data.reimbursementLast;const page=this.data[key]+Number(step);if(page>=1&&page<=last){this.setData({[key]:page});this.refresh();}},
 next(){if(this.data.page<this.data.last){this.setData({page:this.data.page+1});this.refresh();}},previous(){if(this.data.page>1){this.setData({page:this.data.page-1});this.refresh();}},tenderNext(){if(this.data.tenderPage<this.data.tenderLast){this.setData({tenderPage:this.data.tenderPage+1});this.refresh();}},tenderPrevious(){if(this.data.tenderPage>1){this.setData({tenderPage:this.data.tenderPage-1});this.refresh();}},openProject:u.openProject,login:u.login,
 read(e){return this.confirmAction('标记已读','此操作会更新线上通知状态。',async()=>{await api.request('/notifications/'+encodeURIComponent(e.currentTarget.dataset.id)+'/read','PATCH');if(!this.isCurrent())return;const r=await api.page('/notifications?'+api.query({page:this.data.page,tender_page:this.data.tenderPage}));this.safeData({items:notificationRows(r.notifications.data),tenders:notificationRows(r.tenderNotifications.data)});});},
 ...ai,...intake,...procurement
});
