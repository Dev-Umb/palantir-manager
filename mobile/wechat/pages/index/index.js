const api=require('../../services/api');const wechat=require('../../services/wechat');
const b=require('../../services/business');
const u=require('../../utils/page');
const oa=require('../reimbursements/common');
Page({
 data:{user:null,unpaid:'—',occurred:'—',paid:'—',projectCount:'—',coverage:'',projects:[],notices:[],count:0,workspace:null,canViewReimbursements:false,canCreate:false,canReimburse:false,canApprove:false,excelQuotationEnabled:false,canProcurement:false,error:'',loading:false},
 onLoad(){u.attach(this,{unpaid:'—',occurred:'—',paid:'—',projectCount:'—',coverage:'',projects:[],notices:[],count:0,workspace:null,canViewReimbursements:false,canCreate:false,canReimburse:false,canApprove:false,excelQuotationEnabled:false,canProcurement:false});},
 onUnload:u.unload,onShow(){if(u.requireLogin())this.refresh();},
 refresh(){wechat.prepare();this.setData({excelQuotationEnabled:false,canApprove:false});return u.run(this,async()=>{if(!api.user())return {};await api.session();const [p,workspace]=await Promise.all([api.dashboard(),oa.workspace()]);return {workspace,canViewReimbursements:oa.canViewReimbursements(),canApprove:oa.isAdmin(),...b.home(p),excelQuotationEnabled:api.excelQuotationEnabled?.()===true,canProcurement:(p.nav||[]).some(n=>n.key==='hub'&&n.visible===true),canCreate:(api.user().permissions||[]).includes('object.project.create'),canReimburse:(api.user().permissions||[]).includes('reimbursements.submit')};});},
 station(){if(this.data.canReimburse && this.data.workspace?.invoice_station_enabled)u.navigate('/pages/reimbursements/station');},
 batchReimbursement(){if((api.user()?.permissions||[]).includes('reimbursements.submit'))u.navigate('/pages/reimbursements/batch');},
 approvals(){if(oa.isAdmin())u.navigate('/pages/reimbursements/index?approval=1');},
 reimbursements(){u.navigate('/pages/reimbursements/index');},
 reviewDraft(){const id=this.data.workspace?.single_ai_id;u.navigate(id?'/pages/reimbursements/form?draft='+encodeURIComponent(id):'/pages/reimbursements/index?scope=drafts');},
 drafts(){u.navigate('/pages/reimbursements/index?scope=drafts');},pending(){u.navigate('/pages/reimbursements/index?status=pending');},
 quotationAssistant(){if(this.data.excelQuotationEnabled)u.navigate('/pages/quotation-assistant/index');},login:u.login,openProject:u.openProject,openTool:u.openTool,
 projects(){wx.switchTab({url:'/pages/projects/projects'});},
 create(){u.navigate('/pages/edit/edit');}
});
