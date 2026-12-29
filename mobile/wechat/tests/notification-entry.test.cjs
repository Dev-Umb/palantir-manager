const test = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const vm = require('node:vm');
const path = require('node:path');
const root = path.join(__dirname, '..');
const pages = require('../app.json').pages;

function reimbursementList(stack, wx) {
 let page;
 vm.runInNewContext(fs.readFileSync(path.join(root,'pages/reimbursements/index.js'),'utf8'),{
  Page:p=>{page=p;}, require:()=>({attach(){}}), getCurrentPages:()=>stack, wx
 });
 page.setData=values=>Object.assign(page.data,values);
 page.onLoad(stack.at(-1).options);
 return page;
}

for (const [notice, destination] of [['approval','pages/reimbursements/index?approval=1'],['result','pages/reimbursements/index'],['drafts','pages/reimbursements/index?scope=drafts']]) {
 test(notice+' opens its registered page after cold login and reuses a warm session', async () => {
  for (const warm of [false,true]) {
   let page, logins=0, url;
   const api={user:()=>warm, wechatLogin:async()=>{logins++;}};
   vm.runInNewContext(fs.readFileSync(path.join(root,'pages/login/login.js'),'utf8'),{
    Page:p=>{page=p;}, require:()=>api, wx:{redirectTo:o=>{url=o.url;}}
   });
   await page.onLoad({notice});
   assert.equal(logins,warm?0:1);
   assert.equal(url,'/'+destination);
   assert.ok(pages.includes(destination.split('?')[0]));
   const [route,query]=destination.split('?');
   const tabs=[];
   const list=reimbursementList([{route,options:Object.fromEntries(new URLSearchParams(query))}],{
    switchTab:options=>tabs.push(options.url)
   });
   list.back();
   assert.deepEqual(tabs,['/pages/index/index']);
  }
 });
}

test('the list back arrow delegates once and returns to the previous page for in-app visits', () => {
 const template=fs.readFileSync(path.join(root,'pages/reimbursements/index.wxml'),'utf8');
 const bar=template.match(/<navigation-bar\b[^>]*>/)[0];
 assert.match(bar,/delta="\{\{0\}\}"/);
 assert.match(bar,/bind:back="back"/);
 const stack=[{route:'pages/mine/mine'},{route:'pages/reimbursements/index',options:{approval:'1'}}];
 const deltas=[];
 const list=reimbursementList(stack,{navigateBack:options=>deltas.push(options.delta)});
 list.back();
 assert.deepEqual(deltas,[1]);
});

test('failure to open the workbench gives feedback and allows a retry', () => {
 const tabs=[],messages=[];
 const list=reimbursementList([{route:'pages/reimbursements/index',options:{approval:'1'}}],{
  switchTab:options=>tabs.push(options), showToast:options=>messages.push(options.title)
 });
 list.back();
 tabs[0].fail();
 assert.match(messages[0],/工作台.*重试/);
 list.back();
 assert.equal(tabs[1].url,'/pages/index/index');
});
