const test = require('node:test');
const assert = require('node:assert/strict');
const vm = require('node:vm');
const fs = require('node:fs');
const path = require('node:path');

test('direct chat routes stay closed until fresh access and close on foreground refresh', async () => {
  for (const kind of ['ai', 'quote', 'unknown']) {
    let definition, allowed = false, restored = 0;
    const api = {epoch: () => 1, onClear() {}, canUseChat: async () => allowed};
    vm.runInNewContext(fs.readFileSync(path.join(__dirname, '../pages/tools/tools.js'), 'utf8'), {
      Page(value) { definition = value; },
      require: name => name.endsWith('/api') ? api : {},
      clearTimeout, setTimeout,
    });
    const page = {...definition, setData(data) { Object.assign(this.data, data); }, restoreAi() { restored++; }};
    page.onLoad({kind});
    page.visible = true;
    await page.refreshChatAccess();
    assert.equal(page.data.kind, '');
    assert.equal(restored, 0);
    allowed = true;
    await page.refreshChatAccess();
    assert.equal(page.data.kind, kind === 'quote' ? 'quote' : 'ai');
    assert.equal(restored, 1);
    page.onHide();
    allowed = false;
    page.onShow();
    await new Promise(resolve => setImmediate(resolve));
    assert.equal(page.data.kind, '');
    assert.equal(page.isCurrent(), false);
  }
});
