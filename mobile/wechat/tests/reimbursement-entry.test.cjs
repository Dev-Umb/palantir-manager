const test=require('node:test'),assert=require('node:assert/strict'),fs=require('node:fs'),vm=require('node:vm'),path=require('node:path');
const root=path.join(__dirname,'..');
function page(name,permissions){let result;const visits=[];const user={permissions,roles:[]};const api={session:async()=>user,user:()=>user,dashboard:async()=>({})};const u={navigate:url=>visits.push(url),run:async(p,fn)=>Object.assign(p.data,await fn())};vm.runInNewContext(fs.readFileSync(path.join(root,`pages/${name}/${name}.js`),'utf8'),{Page:p=>result=p,require:n=>n.endsWith('/wechat')?{prepare(){}}:n.endsWith('/api')?api:n.endsWith('/business')?{home:()=>({})}:n.endsWith('/common')?{canViewReimbursements:()=>true,isAdmin:()=>false,workspace:async()=>({batch_enabled:true})}:u});result.setData=o=>Object.assign(result.data,o);return {p:result,visits};}
test('home opens the reimbursement center, while personal page retains reimbursement queries',async()=>{
 const {p,visits}=page('index',['reimbursements.submit','object.project.create']);await p.refresh();assert.equal(p.data.canReimburse,true);assert.equal(p.data.canCreate,true);p.reimbursements();p.batchReimbursement();assert.deepEqual(visits,['/pages/reimbursements/index','/pages/reimbursements/batch']);
 const home=fs.readFileSync(path.join(root,'pages/index/index.wxml'),'utf8');const grid=home.slice(home.indexOf('class="home-card shortcuts"'),home.indexOf('class="home-card expense-progress"'));
 for(const handler of ['reimbursements','batchReimbursement','create','openTool'])assert.ok(grid.includes('bindtap="'+handler+'"'));
 assert.doesNotMatch(home,/手工发起报销|bindtap="createReimbursement"/);assert.match(fs.readFileSync(path.join(root,'pages/reimbursements/index.wxml'),'utf8'),/bindtap="create"/);assert.match(home,/bindtap="projects"/);assert.match(home,/bindtap="drafts"/);assert.match(home,/bindtap="pending"/);
 const account=page('mine',[]);account.p.reimbursements();assert.deepEqual(account.visits,['/pages/reimbursements/index']);const mine=fs.readFileSync(path.join(root,'pages/mine/mine.wxml'),'utf8');for(const label of ['我的报销','通知中心','账号信息','退出登录'])assert.ok(mine.includes(label));
});
test('home does not expose or navigate a create entry without submit permission',async()=>{
 const {p,visits}=page('index',[]);await p.refresh();assert.equal(p.data.canReimburse,false);p.batchReimbursement();assert.deepEqual(visits,[]);assert.match(fs.readFileSync(path.join(root,'pages/index/index.wxml'),'utf8'),/wx:if="{{canReimburse && workspace.batch_enabled}}"/);
});
