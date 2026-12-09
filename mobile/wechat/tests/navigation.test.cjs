const test = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const vm = require('node:vm');
const path = require('node:path');
const read = file => fs.readFileSync(path.join(__dirname, '..', file), 'utf8');

function setup() {
 let now = 0;
 const requests = [], pushes = [], replacements = [], modals = [], stack = [];
 const wx = {
  navigateTo: options => pushes.push(options),
  redirectTo: options => replacements.push(options),
  showModal: options => modals.push(options),
 };
 const wechat = {prepare() {}, request: (keys, done) => requests.push(done)};
 const module = {exports: {}};
 vm.runInNewContext(read('utils/page.js'), {
  module, wx, getCurrentPages: () => stack, Date: {now: () => now},
  require: name => name.endsWith('/wechat') ? wechat : {onClear() {}},
 });
 return {u: module.exports, wx, wechat, requests, pushes, replacements, modals, stack, advance: ms => { now += ms; }};
}

test('repeated taps while waiting for a reimbursement subscription open only once', () => {
 const {u, requests, pushes, replacements} = setup();
 const url = '/pages/reimbursements/index';
 u.navigate(url);
 u.navigate(url);
 u.redirect('/pages/reimbursements/batch');
 assert.equal(requests.length, 1);
 assert.equal(pushes.length + replacements.length, 0);
 requests[0]();
 requests[0]();
 assert.deepEqual(pushes.map(p => p.url), [url]);
});

test('a successful push keeps the lock through complete and until 500 ms after success', () => {
 const {u, pushes, advance} = setup();
 const url = '/pages/edit/edit';
 u.navigate(url);
 advance(400);
 pushes[0].success();
 pushes[0].complete();
 advance(499);
 u.navigate(url);
 assert.equal(pushes.length, 1);
 advance(1);
 u.navigate(url);
 assert.equal(pushes.length, 2);
});

test('a failed push can retry before complete, and late callbacks cannot unlock the retry', () => {
 const {u, pushes, modals} = setup();
 const url = '/pages/edit/edit';
 u.navigate(url);
 pushes[0].fail({errMsg: 'page limit'});
 assert.equal(modals[0].content, 'page limit');
 u.navigate(url);
 pushes[0].complete();
 u.navigate(url);
 assert.equal(pushes.length, 2);
});

test('customer list taps go through the shared lock and preserve the escaped customer ID', () => {
 const {u, wx, pushes} = setup();
 let page;
 vm.runInNewContext(read('pages/customers/customers.js'), {
  wx, Page: definition => { page = definition; }, require: name => name.endsWith('/page') ? u : {},
 });
 const tap = {currentTarget: {dataset: {id: '客户/1'}}};
 page.open(tap);
 page.open(tap);
 assert.deepEqual(pushes.map(p => p.url), ['/pages/customer/customer?id=' + encodeURIComponent('客户/1')]);
});

test('a redirect failure handler can retry immediately, even before the old complete callback', () => {
 const {u, replacements} = setup();
 const url = '/pages/customer/customer?id=7';
 u.redirect(url, () => u.redirect(url));
 replacements[0].fail({errMsg: 'redirectTo:fail'});
 assert.deepEqual(replacements.map(page => page.url), [url, url]);
 replacements[0].complete();
 u.redirect(url);
 assert.equal(replacements.length, 2);
});

test('a destination reached while the subscription dialog is open is not pushed again', () => {
 const {u, stack, requests, pushes} = setup();
 u.navigate('/pages/reimbursements/form?draft=1');
 stack.push({route: 'pages/reimbursements/form', options: {draft: '1'}});
 requests[0]();
 u.navigate('/pages/edit/edit');
 assert.deepEqual(pushes.map(page => page.url), ['/pages/edit/edit']);
});

test('the current route with equivalent options is skipped while different options still open', () => {
 const {u, stack, requests, pushes} = setup();
 stack.push({route: 'pages/reimbursements/form', options: {draft: '中文&=', mode: 'review'}});
 const url = '/pages/reimbursements/form?mode=review&draft=' + encodeURIComponent('中文&=');
 u.navigate(url);
 assert.equal(requests.length, 0);
 const other = '/pages/reimbursements/form?mode=review&draft=2';
 u.navigate(other);
 requests[0]();
 assert.deepEqual(pushes.map(p => p.url), [other]);
});

test('a redirect may reload the current draft and blocks repeated redirects while pending', () => {
 const {u, stack, replacements} = setup();
 const url = '/pages/reimbursements/form?draft=1';
 stack.push({route: 'pages/reimbursements/form', options: {draft: '1'}});
 let form;
 vm.runInNewContext(read('pages/reimbursements/form.js'), {
  Page: definition => { form = definition; }, require: name => name.endsWith('/page') ? u : {uuid: () => 'test'},
 });
 form.draftId = '1';
 form.reloadDraft();
 form.reloadDraft();
 assert.deepEqual(replacements.map(p => p.url), [url]);
});

test('a missing subscription callback allows a fresh attempt and the stale callback cannot open a page', () => {
 const {u, requests, pushes, advance} = setup();
 u.navigate('/pages/reimbursements/index');
 advance(60000);
 u.navigate('/pages/reimbursements/index?approval=1');
 requests[0]();
 requests[1]();
 assert.deepEqual(pushes.map(p => p.url), ['/pages/reimbursements/index?approval=1']);
});

test('synchronous native errors show the reason and allow an immediate retry', () => {
 const {u, wx, pushes, modals} = setup();
 const navigateTo = wx.navigateTo;
 wx.navigateTo = () => { throw Error('native unavailable'); };
 u.navigate('/pages/edit/edit');
 assert.equal(modals[0].content, 'native unavailable');
 wx.navigateTo = navigateTo;
 u.navigate('/pages/edit/edit');
 assert.equal(pushes.length, 1);
});

test('repeated query keys do not match a stack entry with an additional parameter', () => {
 const {u, stack, pushes} = setup();
 stack.push({route: 'pages/edit/edit', options: {id: '1', mode: 'review'}});
 u.navigate('/pages/edit/edit?id=1&id=1');
 assert.equal(pushes.length, 1);
});

test('frequent tappable views provide immediate pressed feedback on all five entry pages', () => {
 assert.match(read('app.wxss'), /\.tap-active\s*\{\s*opacity:\s*0\.72;/);
 for (const page of ['index/index', 'projects/projects', 'customers/customers', 'reimbursements/index', 'mine/mine']) {
  const tags = read('pages/' + page + '.wxml').match(/<view\b(?:[^">]|"[^"]*")*>/g);
  const tappable = tags.filter(tag => tag.includes(' bindtap='));
  assert.ok(tappable.length > 0, page);
  for (const tag of tappable) {
   for (const attr of ['role="button"', 'hover-class="tap-active"', 'hover-stay-time="120"']) assert.ok(tag.includes(attr), page + ': ' + attr);
  }
 }
});
