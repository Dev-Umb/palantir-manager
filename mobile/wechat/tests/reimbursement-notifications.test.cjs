const test=require('node:test'),assert=require('node:assert/strict'),fs=require('node:fs'),vm=require('node:vm'),path=require('node:path');
const root=path.join(__dirname,'..');
function load(api){let p;const visits=[];vm.runInNewContext(fs.readFileSync(path.join(root,'pages/tools/tools.js'),'utf8'),{Page:d=>p=d,require:n=>n.endsWith('/api')?api:n.endsWith('/page')?{navigate:url=>visits.push(url)}:{},setTimeout,clearTimeout});p.data=JSON.parse(JSON.stringify(p.data));p.setData=d=>Object.assign(p.data,d);p.isCurrent=()=>true;return {p,visits};}
test('personal notification center combines approval and AI results without auto-reading or losing existing messages',async()=>{
 const calls=[],rows=[{kind:'project',key:'p',id:1,project_id:2},{kind:'oa',key:'o',version_id:4},{kind:'ai',key:'a',id:'draft'},{kind:'ai',key:'v',version_id:5}];
 const {p,visits}=load({query:o=>new URLSearchParams(o).toString(),request:async url=>{calls.push(url);return {counts:{all:4},records:{data:rows,last_page:2}};}});
 await p.loadNotifications();assert.equal(p.data.inbox.length,4);assert.equal(p.data.unreadCounts.all,4);assert.deepEqual(calls,['/miniapp/inbox?scope=all&page=1']);
 for(const row of rows)p.openInbox({currentTarget:{dataset:{key:row.key}}});
 assert.deepEqual(visits,['/pages/detail/detail?id=2','/pages/reimbursements/detail?id=4','/pages/reimbursements/form?draft=draft','/pages/reimbursements/detail?id=5']);
 p.refresh=()=>{};p.noticePage({currentTarget:{dataset:{step:1}}});assert.equal(p.data.page,2);
 p.selectNoticeScope({currentTarget:{dataset:{scope:'ai'}}});assert.equal(p.data.page,1);assert.equal(p.data.noticeScope,'ai');
});
test('refresh failure keeps previously loaded rows and exposes retry',async()=>{
 const {p}=load({query:()=>'',request:async()=>{throw Error('网络异常');}});
 p.data.inbox=[{kind:'project'},{kind:'tender'}];
 await p.loadNotifications();assert.equal(p.data.inbox.length,2);assert.equal(p.data.error,'网络异常');
});
test('draft source and unread dot replace verbose header while invoice fields and submission stay visible',()=>{
 const list=fs.readFileSync(path.join(root,'pages/reimbursements/index.wxml'),'utf8'),form=fs.readFileSync(path.join(root,'pages/reimbursements/form.wxml'),'utf8'),mine=fs.readFileSync(path.join(root,'pages/mine/mine.wxml'),'utf8');
 assert.match(list,/wx:if="{{item.unread}}" class="draft-unread-dot"/);assert.match(list,/AI批量识别创建/);assert.doesNotMatch(list,/bindtap="notices"/);assert.match(mine,/data-kind="notifications" bindtap="openTool"/);
 assert.doesNotMatch(form,/AI 已整理|{{batchIssues}}/);for(const text of ['费用说明','金额（元）','开票日期','bindtap="submit"','bindtap="applyInvoice"'])assert.ok(form.includes(text),text);
});
