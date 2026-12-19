const test=require('node:test');const assert=require('node:assert/strict');
const api=require('../services/api');const b=require('../services/business');const u=require('../utils/page');
let calls=[],queue=[];
global.wx={request(options){calls.push(options);const next=queue.shift();if(typeof next==='function')next(options);else options.success({statusCode:200,header:{},...next});}};
function reset(){api.clear();calls=[];queue=[];}
const boot={csrfToken:'test-csrf',version:'test-version',user:{id:1,permissions:['object.project.view']}};
async function signed(){queue.push({data:boot});await api.session();}
test('only large batch submissions get extra time for original verification',async()=>{
 reset();
 const batch={batch_review_confirmed:true,items:Array.from({length:500},(_,i)=>({attachments:[String(i)]}))};
 for(const [path,data,timeout] of [
  ['/reimbursements',batch,120000],
  ['/reimbursements',{...batch,items:batch.items.slice(0,100)},20000],
  ['/reimbursements',{manual_submission:true,items:batch.items},20000],
  ['/reimbursements/invoice-station/drafts',batch,20000],
 ]){
  queue.push({data:{}});
  await api.request(path,'POST',data);
  assert.equal(calls.at(-1).timeout,timeout);
 }
});
test('fixed origin, cookie scope, CSRF and no credentials persisted',async()=>{reset();queue.push({data:boot,cookies:['session=a; Path=/; Secure; HttpOnly','foreign=secret; Domain=evil.example; Path=/','private=x; Path=/private','expired=x; Max-Age=0; Path=/']});await api.session();queue.push({data:{props:{records:[]}}});await api.page('/objects/project');assert.equal(calls[1].url,'https://palantir.umb.ink/objects/project');assert.equal(calls[1].header.Cookie,'session=a');assert.equal(calls[1].header['X-CSRF-TOKEN'],'test-csrf');assert.equal(calls[1].header['X-Inertia-Version'],'test-version');assert.throws(()=>api.request('//evil.example'),/无效/);assert.throws(()=>api.request('https://evil.example'),/无效/);assert.throws(()=>api.request('/\\evil.example'),/无效/);});
test('login uses bootstrap, trimmed email and returns server identity',async()=>{reset();queue.push({data:{...boot,user:null}},{data:boot});await api.login(' admin@example.test ','not-a-real-secret');assert.equal(calls[1].method,'POST');assert.deepEqual(calls[1].data,{email:'admin@example.test',password:'not-a-real-secret'});assert.equal(api.user().id,1);});
test('409 recovers once without logging out; repeated 409 surfaces error',async()=>{reset();await signed();queue.push({statusCode:409,data:{}},{data:{...boot,version:'new'}},{data:{props:{value:7}}});assert.deepEqual(await api.page('/dashboard'),{value:7});assert.equal(calls.at(-1).header['X-Inertia-Version'],'new');queue.push({statusCode:409,data:{}},{data:boot},{statusCode:409,data:{}});await assert.rejects(api.page('/dashboard'));assert.equal(api.user().id,1);});
test('401/419 clears session and old responses cannot restore it',async()=>{for(const statusCode of [401,419]){reset();await signed();let pending;queue.push(options=>pending=options);const old=api.page('/dashboard');queue.push({statusCode,data:{}});await assert.rejects(api.page('/notifications'),/失效/);pending.success({statusCode:200,data:{props:{secret:true}},cookies:['session=old; Path=/']});await assert.rejects(old,/变更/);assert.equal(api.user(),null);}});
test('403/422/network error never become empty success',async()=>{reset();await signed();queue.push({statusCode:403,data:{}});await assert.rejects(api.page('/objects/project'),/无权/);queue.push({statusCode:422,data:{errors:{'payload.name':['名称必填']}}});await assert.rejects(api.request('/objects/project','POST',{}),/名称必填/);queue.push(options=>options.fail());await assert.rejects(api.page('/dashboard'),/网络/);assert.equal(api.user().id,1);});
test('logout clears local identity even when network fails',async()=>{reset();await signed();queue.push(options=>options.fail());await assert.rejects(api.logout());assert.equal(api.user(),null);});
test('latest search wins and logout clears hidden page state',async()=>{reset();await signed();const page={data:{},setData(v){Object.assign(this.data,v);}};u.attach(page,{projects:[]});let first,second;const a=u.run(page,()=>new Promise(r=>first=r));const c=u.run(page,()=>new Promise(r=>second=r));second({projects:['new']});await c;first({projects:['old']});await a;assert.deepEqual(page.data.projects,['new']);api.clear();assert.deepEqual(page.data.projects,[]);page.release();});
test('preserves hidden fields, zero and negative money; omits attachment paths and contracts',()=>{const record={payload:{name:'original',paid_amount:0,unpaid_amount:-12,remark:'hidden',other_attachments:['private-path'],informed_business_user_ids:['1']},contracts:[{id:'c'}]};const result=b.savePayload(record,{name:'new'},[{key:'other_attachments',type:'files'}]);assert.deepEqual(result,{payload:{name:'new',paid_amount:0,unpaid_amount:-12,remark:'hidden',informed_business_user_ids:['1']}});assert.equal(b.money(0),'0.00');assert.equal(b.money(null),'—');assert.equal(b.project({payload:{occurred_amount:0,paid_amount:0}}).progress,'—');assert.equal(b.project({payload:{occurred_amount:100,paid_amount:20}}).progress,'20.0%');});
test('server-side filter query retains bracket notation',()=>{assert.equal(api.query({'filters[0][field]':'overall_status',page:2}), 'filters%5B0%5D%5Bfield%5D=overall_status&page=2');});

test('domain restriction explains required configuration without disabling checks',async()=>{reset();queue.push(options=>options.fail({errMsg:'request:fail url not in domain list'}));await assert.rejects(api.session(),/request 合法域名/);});

test('HTML login redirects clear expired identity for ordinary JSON requests',async()=>{reset();await signed();queue.push({data:'<script type="application/json" data-page="app">{"component":"Auth/Login","props":{}}</script>'});await assert.rejects(api.request('/project-customers/test'),/失效/);assert.equal(api.user(),null);});
test('preview dashboard uses server totals and real unread reminders, never list sums',()=>{const home=b.home({cockpit:{panels:{project_amounts:{projects_count:337,company:[{key:'unpaid_amount',value:0,coverage:{valid:3,total:337}},{key:'occurred_amount',value:100000000},{key:'paid_amount',value:null}]}}},recentProjects:[{id:'p1',payload:{unpaid_amount:999}}],notificationUnreadCount:251,notificationRisks:[{id:1,read:true},{id:2,read:false,type_label:'回款提醒'}]});assert.equal(home.unpaid,'0.00');assert.equal(home.occurred,'1.00 亿');assert.equal(home.paid,'—');assert.equal(home.projectCount,337);assert.equal(home.count,251);assert.deepEqual(home.notices.map(n=>n.id),[2]);assert.equal(home.projects.length,1);assert.equal(b.home({}).unpaid,'—');assert.equal(b.home({}).projectCount,'—');assert.equal(b.compactMoney(-10000),'-1.00 万');});
test('multipart upload keeps same-origin session and CSRF without overriding multipart boundary',async()=>{reset();queue.push({data:boot,cookies:['session=abc; Path=/']});await api.session();let upload;wx.uploadFile=o=>{upload=o;o.success({statusCode:202,data:'{"id":"intake1","status":"staged"}',header:{}});};const result=await api.upload('/ai/contracts','/tmp/example.pdf');assert.equal(result.id,'intake1');assert.equal(upload.url,'https://palantir.umb.ink/ai/contracts');assert.equal(upload.header.Cookie,'session=abc');assert.equal(upload.header['X-CSRF-TOKEN'],'test-csrf');assert.equal(upload.header['Content-Type'],undefined);assert.equal(upload.name,'file');assert.equal(upload.filePath,'/tmp/example.pdf');assert.throws(()=>api.upload('//outside.test/upload','/tmp/x'),/无效/);});
test('navigation rejects duplicate taps and exposes native failure',()=>{let options,modal,count=0;wx.navigateTo=o=>{options=o;count++;};wx.showModal=o=>{modal=o;};u.navigate('/pages/edit/edit');u.navigate('/pages/edit/edit');assert.equal(count,1);options.fail({errMsg:'navigateTo:fail page limit exceeded'});assert.match(modal.content,/page limit/);options.complete();u.navigate('/pages/edit/edit');assert.equal(count,2);options.complete();});
test('wechat login exchanges fresh native code, never sends account password and rejects stale wx callback',async()=>{reset();queue=[{data:{...boot,user:null,wechatConfigured:true}},{data:boot}];wx.login=o=>o.success({code:'wx-native'});await api.wechatLogin('ABCDEF0123456789');assert.deepEqual(calls[1].data,{code:'wx-native',binding_code:'ABCDEF0123456789'});assert.match(calls[1].url,/miniapp\/wechat\/login$/);reset();queue=[{data:{...boot,user:null,wechatConfigured:true}}];wx.login=o=>{api.clear();o.success({code:'stale'});};await assert.rejects(api.wechatLogin(),/账号已变更/);assert.equal(calls.length,1);});
test('wechat unconfigured does not call native login and login page has no password form',async()=>{reset();queue=[{data:{...boot,user:null,wechatConfigured:false}}];wx.login=()=>assert.fail('native login must not run');await assert.rejects(api.wechatLogin(),/尚未配置/);const fs=require('node:fs'),path=require('node:path');const template=fs.readFileSync(path.join(__dirname,'../pages/login/login.wxml'),'utf8');assert.doesNotMatch(template,/password|data-field="email"/);assert.match(template,/绑定已有账号/);});
test('unauthenticated tabs go directly to the single login screen, authenticated tabs remain',async()=>{reset();let navigation;wx.reLaunch=o=>{navigation=o;o.complete();};assert.equal(u.requireLogin(),false);assert.equal(navigation.url,'/pages/login/login');queue=[{data:boot}];await api.session();navigation=null;assert.equal(u.requireLogin(),true);assert.equal(navigation,null);const fs=require('node:fs'),path=require('node:path');const app=JSON.parse(fs.readFileSync(path.join(__dirname,'../app.json'),'utf8'));assert.equal(app.pages[0],'pages/login/login');assert.equal(app.tabBar.list.length,4);for(const name of ['index','projects','customers','mine']){const template=fs.readFileSync(path.join(__dirname,'../pages',name,name+'.wxml'),'utf8');assert.doesNotMatch(template,/登录后查看平台业务数据/);}const login=fs.readFileSync(path.join(__dirname,'../pages/login/login.js'),'utf8');assert.doesNotMatch(login,/navigateBack/);assert.match(login,/switchTab/);});

test('cold WeChat login carries session and CSRF when native cookie list is empty', async () => {
  reset();
  queue.push({
    data: {...boot, user: null, wechatConfigured: true},
    cookies: [],
    header: {'SET-COOKIE': ['xsrf=x; Path=/; Expires=Wed, 01 Jan 2098 00:00:00 GMT, session=fresh; Path=/; HttpOnly']}
  }, {data: boot});
  wx.login = options => options.success({code: 'native'});
  await api.wechatLogin();
  assert.equal(calls[1].header.Cookie, 'xsrf=x; session=fresh');
  assert.equal(calls[1].header['X-CSRF-TOKEN'], boot.csrfToken);
});

test('AI chat requires explicit enablement and existing permission on each refresh', async () => {
  reset();
  const user = {id: 1, permissions: ['ai.harness.view']};
  for (const [data, expected] of [
    [{user}, false],
    [{user, aiChatEnabled: false}, false],
    [{user, aiChatEnabled: true}, true],
    [{user: boot.user, aiChatEnabled: true}, false],
  ]) {
    queue.push({data});
    assert.equal(await api.canUseChat(), expected);
  }
  queue.push(options => options.fail({errMsg: 'offline'}));
  assert.equal(await api.canUseChat(), false);
});
