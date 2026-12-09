const test = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');

const root = path.join(__dirname, '..');
const read = file => fs.readFileSync(path.join(root, file), 'utf8');

test('native page icon sources resolve to transparent, triple-resolution PNGs', () => {
 const templates = fs.readdirSync(path.join(root, 'pages'), {recursive:true}).filter(file => file.endsWith('.wxml'));
 const icons = new Set();
 for (const file of templates) {
  for (const match of read('pages/' + file).matchAll(/src="(\/assets\/icons\/[^"]+)"/g)) {
   icons.add(match[1]);
  }
 }
 assert.ok(icons.has('/assets/icons/phone@3x.png'));
 assert.ok(icons.has('/assets/icons/search@3x.png'));
 const tabBar = JSON.parse(read('app.json')).tabBar.list;
 for (const tab of tabBar) {
  icons.add('/' + tab.iconPath);
  icons.add('/' + tab.selectedIconPath);
 }
 for (const directory of ['assets/icons', 'assets/tabs']) {
  for (const file of fs.readdirSync(path.join(root, directory))) icons.add('/' + directory + '/' + file);
 }
 for (const file of icons) {
  assert.match(file, /@3x\.png$/);
  const pixels = fs.readFileSync(path.join(root, file));
  assert.deepEqual([...pixels.subarray(0,8)], [137,80,78,71,13,10,26,10], file);
  assert.deepEqual([pixels.readUInt32BE(16), pixels.readUInt32BE(20), pixels[25]], [72,72,6], file);
 }
});

test('batch review uses a single category disclosure and preserves preview, editing and owner actions', () => {
 const form = read('pages/reimbursements/form.wxml');
 const row = form.match(/<template name="reviewExpense">([\s\S]*?)<\/template>/)[1];
 for (const action of ['previewRow','editExpense']) assert.ok(row.includes('bindtap="' + action + '"'));
 assert.doesNotMatch(row,/invoice-file/);
 assert.match(row,/voucher-label {{row.voucherTone}}/);
 assert.doesNotMatch(form,/逐笔修改费用|展开.*?份附件/);
 assert.doesNotMatch(form,/category-track/);
 const category = form.split('class="category-toggle"')[1].split('class="category-body"')[0];
 for (const token of ['category-dot','group.description','group.count','group.total','category-arrow','group.open','bindtap="toggleGroup"']) assert.ok(category.includes(token),token);
 const batchActions = form.match(/class="batch-expense-actions">([\s\S]*?)<\/view>/)[1];
 assert.match(batchActions,/bindtap="add">＋ 手动新增一笔费用/);
 assert.match(batchActions,/bindtap="chooseAttachments">＋ 追加 PDF \/ 图片/);
 assert.match(form,/<block wx:if="{{!batchId}}">[\s\S]*?class="manual-add-expense"/);
 const sheet = form.split('class="expense-sheet"')[1].split('wx:if="{{previewRowKey}}"')[0];
 assert.match(sheet,/class="editor-scroll" style="height:{{editorHeight}}px"/);
 assert.match(sheet,/class="editor-actions">[^\n]+bindtap="deleteEdited"[^\n]+bindtap="closeExpense"[^\n]+bindtap="saveExpense"/);
 assert.match(form,/batchId && reviewRows.length\?'review-pending'/);
 const detail = read('pages/reimbursements/detail.wxml');
 assert.match(detail,/!approvalEntry && record && \(record.can_withdraw \|\| record.can_resubmit\)[^\n]+class="oa-bottom owner-actions"/);
 assert.match(detail,/class="oa-bottom owner-actions"><text wx:if="{{record.status==='pending'}}" class="sub">本人只读查看 · 无审批操作<\/text>/);
 assert.doesNotMatch(detail,/展开.*?份附件/);
 const footer=detail.match(/<view wx:if="{{canApprove}}" class="oa-bottom">([^\n]+)<\/view>/)[1];
 assert.match(footer,/bindtap="openReject"/);
 assert.match(footer,/bindtap="decide"/);
 assert.doesNotMatch(footer,/<input/);
});

test('search, account actions, notifications and binding retain their native entry points', () => {
 for (const page of ['projects','customers']) {
  const template=read('pages/' + page + '/' + page + '.wxml');
  assert.match(template,/bindconfirm="search"/);
  assert.doesNotMatch(template,/bindtap="search">搜索/);
 }
 const list=read('pages/reimbursements/index.wxml');
 assert.match(list,/wx:if="{{!approval && canSubmit}}" class="create-row"/);
 assert.doesNotMatch(list,/以下文件未识别成功/);
 assert.match(list,/含 {{item.manual_names.length}} 份原件待手工补录/);
 assert.doesNotMatch(list,/{{item.manual_names}}/);
 assert.match(list,/待手工补录/);
 assert.match(list,/已全部核对/);
 assert.match(read('pages/customer/customer.wxml'),/class="cooperation-card"/);
 const project=read('pages/detail/detail.wxml');
 assert.match(project,/class="contract-file"[^>]+bindtap="attachment"/);
 assert.match(project,/class="project-actions">[^\n]+wx:if="{{canUpload}}"[^\n]+wx:if="{{canEdit}}"/);
 assert.match(read('pages/login/login.wxml'),/wx:if="{{!binding}}" class="bind-guide"/);
 assert.match(read('pages/tools/notifications.wxml'),/class="notice-kind kind-{{item.kind}}"/);
 assert.match(read('pages/tools/tools.wxss'),/\.inbox-pill\{[^}]+white-space:nowrap/);
 assert.match(read('pages/index/index.wxss'),/\.finance-amount\{[^}]*font-variant-numeric:tabular-nums/);
 const sheets=fs.readdirSync(root,{recursive:true}).filter(file=>file.endsWith('.wxss')).map(read).join('\n');
 assert.equal([...sheets.matchAll(/\.scope-tab\s*\{/g)].length,1);
});
