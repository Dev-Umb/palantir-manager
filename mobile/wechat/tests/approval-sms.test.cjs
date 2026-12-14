const test = require('node:test');
const assert = require('node:assert/strict');
const vm = require('node:vm');
const fs = require('node:fs');
const source = fs.readFileSync(require.resolve('../components/approval-sms/approval-sms.js'), 'utf8');

function component(manage = false) {
  let definition, clear;
  const calls = [];
  let state = {available: true, prompt: true, phone: null, types:['待审批']};
  const api = {
    user: () => ({id:1}),
    onClear(fn) { clear = fn; },
    async request(path, method, data) {
      assert.equal(path, '/miniapp/approval-sms');
      if (method === 'POST') {
        calls.push({...data});
        state = {available:true, prompt:false, phone:data.action === 'enable' ? '138****0000' : null};
      }
      return state;
    }
  };
  vm.runInNewContext(source, {Component(value) { definition = value; }, require:()=>api, wx:{showToast(){}}});
  const instance = {...definition.methods, data:{...definition.data, manage}, setData(values){Object.assign(this.data,values);}};
  definition.lifetimes.attached.call(instance);
  return {instance, calls, clear};
}

test('跳过或拒绝授权后不再引导，不提交号码',async()=>{
  for (const refuse of [true,false]) {
    const {instance,calls} = component();
    await instance.load();
    assert.equal(instance.data.visible,true);
    assert.equal(instance.data.reminders,'待审批');
    if (refuse) await instance.authorize({detail:{errMsg:'deny'}});
    else await instance.skip();
    await instance.load();
    assert.equal(instance.data.visible,false);
    assert.deepEqual(calls,[{action:'skip'}]);
  }
});

test('我的可授权、换绑、关闭，退出清理脱敏号码',async()=>{
  const {instance,calls,clear} = component(true);
  await instance.load();
  for (const code of ['first','second']) {
    await instance.authorize({detail:{code,phoneNumber:'ignored'}});
    assert.equal(instance.data.phone,'138****0000');
    assert.deepEqual(calls.at(-1),{action:'enable',code});
  }
  await instance.disable();
  assert.equal(instance.data.phone,null);
  assert.equal(instance.data.visible,true);
  await instance.authorize({detail:{code:'again'}});
  clear();
  assert.equal(instance.data.visible,false);
  assert.equal(instance.data.phone,null);
});
