const api=require('../services/api');
const wechat=require('../services/wechat');
function attach(page, empty) { page.release=api.onClear(()=>{page.sequence=(page.sequence||0)+1;page.setData({...empty,user:null,loading:false,error:'请先登录'});}); }
async function run(page, action) {
 const sequence=page.sequence=(page.sequence||0)+1, epoch=api.epoch();
 page.setData({error:'',loading:true,user:api.user()});
 try {const data=await action();if(sequence===page.sequence&&epoch===api.epoch())page.setData(data||{});}
 catch(error){if(sequence===page.sequence&&epoch===api.epoch())page.setData({error:error.message||'读取失败，请重试'});}
 finally{if(sequence===page.sequence)page.setData({loading:false,refreshing:false});}
}
const navigationTimeout = 60000;
const navigationCooldown = 500;
let navigating = null;
let cooldownUntil = 0;

function beginNavigation(ignoreCooldown = false) {
 const now = Date.now();
 if ((navigating && navigating.expiresAt > now) || (!ignoreCooldown && cooldownUntil > now)) return null;
 // A missing native callback cannot block the next attempt indefinitely.
 navigating = {expiresAt: now + navigationTimeout};
 return navigating;
}
function release(lock) {
 if (navigating === lock) navigating = null;
}
api.onClear(() => { navigating = null; cooldownUntil = 0; });

function currentPageMatches(url) {
 const pages = typeof getCurrentPages === 'function' ? getCurrentPages() : [];
 const page = pages[pages.length - 1];
 const queryStart = url.indexOf('?');
 const route = queryStart < 0 ? url : url.slice(0, queryStart);
 if (!page || '/' + page.route !== route) return false;
 const options = page.options || {};
 const query = queryStart < 0 ? '' : url.slice(queryStart + 1);
 const pairs = query ? query.split('&') : [];
 const remaining = new Set(Object.keys(options));
 if (pairs.length !== remaining.size) return false;
 return pairs.every(pair => {
  const separator = pair.indexOf('=');
  const key = decodeURIComponent(separator < 0 ? pair : pair.slice(0, separator));
  const value = decodeURIComponent(separator < 0 ? '' : pair.slice(separator + 1));
  return remaining.delete(key) && String(options[key]) === value;
 });
}
function showNavigationError(error) {
 wx.showModal({title:'无法打开页面',content:(error && (error.errMsg || error.message)) || '请返回工作台后重试',showCancel:false});
}
function open(lock, method, url, onFail = showNavigationError) {
 if (navigating !== lock || lock.opening) return;
 lock.opening = true;
 lock.expiresAt = Date.now() + navigationTimeout;
 function fail(error) {
  if (navigating !== lock) return;
  release(lock);
  onFail(error);
 }
 try {
  if (method === 'navigateTo' && currentPageMatches(url)) {
   release(lock);
   return;
  }
  wx[method]({url, fail, success() {
   if (navigating !== lock) return;
   cooldownUntil = Date.now() + navigationCooldown;
   release(lock);
  }, complete() { release(lock); }});
 } catch (error) { fail(error); }
}
function navigate(url) {
 const lock = beginNavigation();
 if (!lock) return;
 try {
  if (url.split('?')[0] !== '/pages/reimbursements/batch' && /^\/pages\/reimbursements\//.test(url) && typeof wechat.prepare === 'function' && typeof wechat.request === 'function') {
   if (currentPageMatches(url)) { release(lock); return; }
   const template = url === '/pages/reimbursements/index?approval=1' ? 'reimbursement_approval' : 'reimbursement_result';
   wechat.request([template], () => open(lock, 'navigateTo', url));
  } else {
   open(lock, 'navigateTo', url);
  }
 } catch (error) {
  try { showNavigationError(error); } finally { release(lock); }
 }
}
function redirect(url, onFail) {
 const lock = beginNavigation();
 if (lock) open(lock, 'redirectTo', url, onFail);
}
function login(notice) {
 const lock = beginNavigation(true);
 if (!lock) return;
 try {
  wx.reLaunch({url:'/pages/login/login'+(['approval','result','drafts'].includes(notice)?'?notice='+notice:''),complete(){release(lock);},fail(error){wx.showModal({title:'无法打开登录页',content:(error&&error.errMsg)||'请重新打开小程序',showCancel:false});}});
 } catch (error) { release(lock); throw error; }
}
function requireLogin(notice){if(api.user())return true;login(notice);return false;}
function unavailable(){wx.showModal({title:'暂未接入',content:'请在平台网页使用此功能。',showCancel:false});}
function openProject(e){navigate('/pages/detail/detail?id='+encodeURIComponent(e.currentTarget.dataset.id));}
function openTool(e){navigate('/pages/tools/tools?kind='+encodeURIComponent(e.currentTarget.dataset.kind));}
function unload(){this.sequence=(this.sequence||0)+1;if(this.release)this.release();}
module.exports={requireLogin,navigate,redirect,attach,run,login,unavailable,openProject,openTool,unload};
