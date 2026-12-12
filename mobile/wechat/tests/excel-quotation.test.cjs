const test = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const api = require('../services/api');
const attachments = require('../services/attachments');
const read = file => fs.readFileSync(path.join(__dirname, '..', file), 'utf8');
const root = '/miniapp/quotation-assistant/sessions';
const event = dataset => ({currentTarget:{dataset}});
const uploaded = {id:'s', title:'询价.xlsx', template_file_id:'f', messages:[
  {id:'a',role:'user',cards:[{type:'file_upload',name:'询价.xlsx',size_bytes:123}]},
  {id:'b',role:'assistant',cards:[{type:'template_blueprint',highlights:['H 国内出厂价']}]}
]};
const result = {id:'r',role:'assistant',cards:[{type:'excel_result',name:'成品.xlsx',size_bytes:1234,content_url:'/file'}]};

function pageFor(file) {
  let page;
  global.Page = definition => { page = {...definition,data:structuredClone(definition.data),
    setData(changes){Object.assign(this.data, changes);}}; };
  delete require.cache[require.resolve(file)];
  require(file);
  page.onLoad();
  return page;
}

function setup(t) {
  const calls = [], responses = [], opened = [], shared = [], deleted = [], tips = [];
  function request(opts) {
    calls.push(opts);
    assert.ok(responses.length, 'unexpected request ' + opts.url);
    const data = responses.shift();
    if (data instanceof Error) return opts.fail(data);
    if (data.statusCode) return opts.success(data);
    opts.success({statusCode:200, data});
  }
  global.wx = {request,uploadFile:request,env:{USER_DATA_PATH:'/private'},
    getFileSystemManager:()=>({writeFile:o=>o.success(),unlink:o=>deleted.push(o.filePath)}),
    openDocument:o=>{opened.push(o);o.success();},shareFileMessage:o=>{shared.push(o);o.success();},
    showToast:o=>tips.push(o.title)};
  const page = pageFor('../pages/quotation-assistant/index.js');
  t.after(()=>{api.clear();page.onUnload();});
  return {page,calls,responses,opened,shared,deleted,tips};
}

test('independent session flag and both navigation locks preserve old tools', async t => {
  const {responses} = setup(t);
  for (const name of ['index','mine']) {
    const template = read('pages/'+name+'/'+name+'.wxml');
    assert.match(template,/wx:if="{{excelQuotationEnabled}}"[^>]+bindtap="quotationAssistant"/);
    assert.match(template,/报价单助手/);
    const entry = pageFor('../pages/'+name+'/'+name+'.js');
    const urls = [];
    wx.navigateTo = o => {urls.push(o.url);o.success();};
    for (const enabled of [false,true]) {
      responses.push({excelQuotationEnabled:enabled,aiChatEnabled:false,user:{id:1}});
      await api.session();
      entry.setData({excelQuotationEnabled:api.excelQuotationEnabled()});
      entry.quotationAssistant();
      entry.quotationAssistant();
      assert.equal(urls.length,enabled ? 1 : 0);
      api.clear();
      assert.equal(entry.data.excelQuotationEnabled,false);
    }
    assert.deepEqual(urls,['/pages/quotation-assistant/index']);
    entry.onUnload();
  }
  assert.match(read('pages/mine/mine.wxml'),/wx:if="{{chatEnabled}}"[^>]+data-kind="quote"/);
  for (const label of ['批量报销','我的报销','新建项目','招采信息']) assert.ok(read('pages/index/index.wxml').includes(label));
});

test('only one chat Excel can be uploaded and renders blueprint with the original name',async t=>{
  const {page,calls,responses}=setup(t);
  let select;
  wx.chooseMessageFile=o=>{ select=o; };
  page.choose();
  assert.deepEqual(select.extension,['xlsx','xls']);
  assert.equal(select.count,1);
  assert.equal(select.type,'file');
  await page.upload({name:'chat.png',size:10});
  await page.upload({name:'huge.xls',size:21*1024*1024});
  assert.equal(calls.length,0);
  responses.push({id:'s'},uploaded);
  await select.success({tempFiles:[{name:'询价.xlsx',path:'/tmp/test.xlsx',size:123}]});
  assert.ok(calls[1].url.endsWith(root+'/s/template'));
  assert.equal(calls[1].formData.original_name,'询价.xlsx');
  assert.equal(page.data.messages[1].cards[0].highlights,'H 国内出厂价');
  assert.equal(page.data.title,'询价.xlsx');
});

test('multi-question selection explicitly confirms online references and polls once submitted',async t=>{
  const {page,calls,responses}=setup(t);
  const card = {id:'c1',type:'clarification_card',questions:[
    {key:'quantity',options:[{value:'G'},{value:'E'}]},
    {key:'columns',options:[{value:'core_fx'},{value:'cny'}]},
    {key:'remaining',options:[{value:'web'},{value:'blank'}]}
  ]};
  page.apply({...uploaded,parameter_ledger:{clarification_card:card}});
  await page.confirm();
  assert.equal(calls.length,0);
  for (const [key,value] of Object.entries({quantity:'E',columns:'core_fx',remaining:'web'})) page.select(event({key,value}));
  responses.push({id:'m'},{...uploaded,active_run_status:'queued'});
  await page.confirm();
  assert.deepEqual(calls[0].data.answers,{quantity:'E',columns:'core_fx',remaining:'web'});
  assert.equal(calls[0].data.card_id,'c1');
  assert.equal(page.data.running,true);
  assert.ok(page.timer);
  await page.submit({content:'重复'});
  assert.equal(calls.length,2);
});

function clarification(questions, id = 'card') {
  const card = {type:'clarification_card',id,questions};
  return {...uploaded,parameter_ledger:{clarification_card:card},
    messages:[...uploaded.messages,{id:'confirm',role:'assistant',cards:[card]}]};
}

const digit = (key,label,unit,required = true,suggested_value = null) =>
  ({key,label,unit,required,suggested_value,input_type:'digit',placeholder:'请填写'});
const note = key => ({key,label:'补充说明',input_type:'text',required:true,placeholder:'请输入说明'});
const input = (page,key,field,value) => page.answerInput({...event({key,field}),detail:{value}});

test('the active card combines choices, reference values and typed fields in one submission',async t=>{
  const {page,calls,responses}=setup(t);
  const rate = digit('fx_rate','自定义汇率','CNY/USD',true,'7.25');
  const price = digit('0:17','木模板','元/m²',false,'38');
  const snapshot = clarification([
    {key:'quantity',options:[{value:'G'},{value:'E'}]},
    {key:'columns',options:[{value:'core_fx'},{value:'custom_fx',fields:[rate]}]},
    {key:'large',options:[{value:'ok'},{value:'custom_prices',fields:[digit('0:11','挂篮单价','元/t')]}]},
    {key:'terms',options:[{value:'custom_note',fields:[note('note')]}]},
    {key:'remaining',options:[{value:'blank'},{value:'custom_prices',fields:[price,digit('0:16','胶合板','元/t',false)]}]}
  ]);
  page.apply(snapshot);
  assert.equal(page.data.messages.at(-1).cards[0].active,true);
  assert.equal(page.data.answers.terms,'custom_note');
  assert.equal(page.data.answers.columns,'');
  assert.equal(page.data.answers.remaining,'');
  const answers = {quantity:'E',columns:'custom_fx',large:'custom_prices',terms:'custom_note',remaining:'custom_prices'};
  for (const [key,value] of Object.entries(answers)) page.select(event({key,value}));
  await page.confirm();
  assert.match(page.data.error,/请填写自定义汇率/);
  assert.deepEqual(page.data.answerInputs,{});
  input(page,'columns','fx_rate','7.20');
  input(page,'large','0:11','6200');
  input(page,'terms','note','   450 公里已含运费  ');
  await page.confirm();
  assert.match(page.data.error,/至少填写一项单价/);
  assert.equal(calls.length,0);
  page.answerInput(event({key:'remaining',field:price.key,suggestion:price.suggested_value}));
  assert.equal(page.data.answerInputs.remaining['0:17'],'38');
  responses.push({id:'confirmed'},{...snapshot,active_run_status:'queued'});
  await page.confirm();
  assert.equal(calls.filter(call=>call.method==='POST').length,1);
  assert.ok(calls[0].url.endsWith(root+'/s/messages'));
  const {client_request_id,...payload} = calls[0].data;
  assert.match(client_request_id,/^[0-9a-f-]{36}$/);
  assert.deepEqual(payload,{card_id:'card',answers,inputs:{
    columns:{fx_rate:'7.20'},large:{'0:11':'6200'},terms:{note:'450 公里已含运费'},remaining:{'0:17':'38'}
  }});
});

test('polling preserves same-card edits and choices through running state but clears them on a new card',async t=>{
  const {page,responses}=setup(t);
  const questions = [
    {key:'columns',options:[{value:'custom_fx',fields:[digit('fx_rate','汇率','CNY/USD')]}]},
    {key:'terms',options:[{value:'included'},{value:'custom_note',fields:[note('note')]}]}
  ];
  const snapshot=clarification(questions);
  page.apply(snapshot);
  assert.equal(page.data.answers.columns,'custom_fx');
  page.select(event({key:'terms',value:'custom_note'}));
  input(page,'terms','note','未完成的说明  ');
  input(page,'columns','fx_rate','7.');
  responses.push({...snapshot,active_run_status:'running'},snapshot,clarification(questions,'next'));
  await page.refresh();
  assert.ok(!page.data.messages.at(-1).cards[0].active);
  await page.refresh();
  assert.deepEqual(page.data.answers,{columns:'custom_fx',terms:'custom_note'});
  assert.deepEqual(page.data.answerInputs,{columns:{fx_rate:'7.'},terms:{note:'未完成的说明  '}});
  await page.refresh();
  assert.deepEqual(page.data.answerInputs,{});
  assert.equal(page.data.answers.terms,'included');
});

test('missing quantity requires a positive decimal within the API precision limits',async t=>{
  const {page,calls,responses}=setup(t);
  page.apply(clarification([{key:'terms',options:[{value:'fill_quantities',fields:[digit('0:3','重量','t')]}]}]));
  await page.confirm();
  assert.match(page.data.error,/请填写重量/);
  for (const bad of ['-2','0.0','1e2','7.','1234567890123','1.000000001']) {
    input(page,'terms','0:3',bad);
    await page.confirm();
    assert.match(page.data.error,/大于 0/);
  }
  assert.equal(calls.length,0);
  input(page,'terms','0:3','0.00000001');
  responses.push({id:'confirmed'},uploaded);
  await page.confirm();
  assert.deepEqual(calls[0].data.inputs,{terms:{'0:3':'0.00000001'}});
  assert.deepEqual(page.data.answerInputs,{});
});

test('switching to web sends only unmatched fields and allows them to stay empty',async t=>{
  const {page,calls,responses}=setup(t);
  const unmatched = digit('1:13','木板','元/m²',false);
  const snapshot = clarification([{key:'remaining',options:[
    {value:'web',fields:[unmatched]},
    {value:'custom_prices',fields:[digit('1:12','钢构','元/t',false,'4600'),unmatched]}
  ]}]);
  page.apply(snapshot);
  page.select(event({key:'remaining',value:'custom_prices'}));
  input(page,'remaining','1:12','5500');
  page.select(event({key:'remaining',value:'web'}));
  responses.push(Error('offline'),{id:'confirmed'},uploaded);
  await page.confirm();
  assert.deepEqual(calls[0].data.inputs,{});
  input(page,'remaining','1:13','37.8');
  await page.confirm();
  assert.deepEqual(calls[1].data.inputs,{remaining:{'1:13':'37.8'}});
  assert.notEqual(calls[1].data.client_request_id,calls[0].data.client_request_id);
});

test('bulk note validates trimmed length and preserves the idempotency key on retry',async t=>{
  const {page,calls,responses}=setup(t);
  page.apply(clarification([{key:'remaining',options:[{value:'custom_prices',fields:[note('bulk_note')]}]}]));
  for (const [value,error] of [['  ',/请填写/],['项'.repeat(2001),/2000 字/]]) {
    input(page,'remaining','bulk_note',value);
    await page.confirm();
    assert.match(page.data.error,error);
  }
  assert.equal(calls.length,0);
  input(page,'remaining','bulk_note','  承台5850\n其他5900  ');
  responses.push(Error('offline'),{id:'confirmed'},uploaded);
  await page.confirm();
  await page.confirm();
  assert.deepEqual(calls[0].data.inputs,{remaining:{bulk_note:'承台5850\n其他5900'}});
  assert.deepEqual(calls[0].data,calls[1].data);
});

test('Skyline reveals selected fields inline with units, reference action and keyboard clearance',()=>{
  const wxml=read('pages/quotation-assistant/index.wxml').split("c.type==='clarification_card'")[1].split("c.type==='fill_plan_preview'")[0];
  assert.match(wxml,/answers\[q.key\]===option.value && option.fields/);
  assert.match(wxml,/wx:for="{{option.fields}}"/);
  assert.match(wxml,/field.unit/);
  assert.match(wxml,/data-suggestion="{{field.suggested_value}}" bindtap="answerInput"/);
  for (const tag of ['input type="digit"','textarea wx:else auto-height']) {
    const element=wxml.split('<'+tag)[1].split('/>')[0];
    assert.match(element,/cursor-spacing="24" adjust-position="{{true}}"/);
    assert.match(element,/answerInputs\[q.key\]\[field.key\]/);
    assert.match(element,/bindinput="answerInput"/);
  }
});

test('text retry reuses the idempotency key and logout erases quotation state',async t=>{
  const {page,calls,responses}=setup(t);
  page.apply(uploaded);
  page.type({detail:{value:'第一行\n第二行'}});
  responses.push(Error('offline'),{id:'m'},uploaded);
  await page.send();
  await page.send();
  assert.equal(calls[0].data.content,'第一行\n第二行');
  assert.equal(calls[0].data.client_request_id,calls[1].data.client_request_id);
  api.clear();
  assert.deepEqual(page.data.messages,[]);
  assert.equal(page.data.sessionId,'');
});

test('row, weight, FX and target mode use server totals and version conflict reloads',async t=>{
  const {page,calls,responses}=setup(t);
  function snapshot(version) {
    const plan = {plan_version:version,fx_rate:'7.1',target_columns:'core',
      calculated_rows:[{sheet:'报价',row:5,qty:'15',unit_price_cny:'5100'}],totals:{cny_wan:String(version)}};
    return {...uploaded,fill_plan:plan,messages:[{id:'p'+version,cards:[{type:'fill_plan_preview',...plan}]}]};
  }
  page.apply(snapshot(1));
  page.editRow(event({index:0,version:1}));
  const input = (key,value)=>page.field({...event({key}),detail:{value}});
  input('qty','19');
  input('unit_price_cny','6000');
  responses.push(snapshot(2),snapshot(3),{statusCode:409,data:{message:'版本冲突'}},snapshot(4));
  await page.save();
  assert.equal(calls[0].method,'PATCH');
  assert.ok(calls[0].url.endsWith('/fill-plan'));
  assert.deepEqual(calls[0].data,{sheet:'报价',row:5,plan_version:1,qty:'19',unit_price_cny:'6000'});
  assert.equal(page.data.messages[0].cards[0].totals.cny_wan,'2');
  page.editFx();
  input('fx_rate','7.2');
  page.mode(event({mode:'cny'}));
  await page.save();
  assert.deepEqual(calls[1].data,{plan_version:2,fx_rate:'7.2',target_columns:'cny'});
  await page.generate();
  assert.equal(calls[2].data.plan_version,3);
  assert.equal(page.data.plan.version,4);
  assert.match(page.data.error,/冲突/);
});

test('Excel menu and forwarding, legacy fallback, ordinary attachment defaults and cleanup',async t=>{
  const {page,responses,opened,shared,deleted,tips}=setup(t);
  page.apply({...uploaded,messages:[result]});
  const e=event({id:'r'});
  responses.push(...Array.from({length:4},()=>new ArrayBuffer(10)));
  await page.preview(e);
  assert.equal(opened[0].fileType,'xlsx');
  assert.equal(opened[0].showMenu,true);
  await page.share(e);
  assert.equal(shared[0].fileName,'成品.xlsx');
  assert.match(shared[0].filePath,/\.xlsx$/);
  delete wx.shareFileMessage;
  await page.share(e);
  assert.equal(opened[1].showMenu,true);
  assert.match(tips[0],/右上角/);
  await attachments.open({name:'合同.pdf',kind:'pdf',content_url:'/normal'});
  assert.equal(opened[2].showMenu,false);
  assert.equal(opened[2].fileType,undefined);
  api.clear();
  assert.ok(deleted.includes(opened[0].filePath));
  assert.ok(deleted.includes(shared[0].filePath));
});

test('Skyline page exposes six assistant cards plus upload bubble and pressed feedback',()=>{
  const wxml=read('pages/quotation-assistant/index.wxml');
  for (const kind of ['file_upload','template_blueprint','parameter_ledger','web_search_evidence','clarification_card','fill_plan_preview','excel_result']) {
    assert.ok(wxml.includes("c.type==='"+kind+"'"));
  }
  for (const tag of wxml.match(/<(?:view|button)\b[^>]*bindtap=[^>]*>/g)) {
    assert.match(tag,/hover-class="tap-active" hover-stay-time="120"/);
  }
  assert.doesNotMatch(wxml,/\.svg|chooseImage/);
});

test('history restores the selected conversation and foreground revocation hides all cards',async t=>{
  const {page,responses,calls}=setup(t);
  const access={user:{id:1},excelQuotationEnabled:true,aiChatEnabled:false};
  responses.push(access,access,{data:[{id:'s',title:'询价.xlsx'}],last_page:1},uploaded,{...access,excelQuotationEnabled:false});
  await api.session();
  await page.onShow();
  assert.equal(page.data.enabled,true);
  await page.history();
  assert.equal(page.data.historyOpen,true);
  await page.restore(event({id:'s'}));
  assert.ok(calls[3].url.endsWith('/sessions/s'));
  assert.equal(page.data.title,'询价.xlsx');
  page.onHide();
  await page.onShow();
  assert.equal(page.data.enabled,false);
  assert.equal(page.data.messages.length,0);
});

test('manual adjustment stays open on invalid input and older preview cannot edit the new plan',async t=>{
  const {page,calls}=setup(t);
  page.apply({...uploaded,fill_plan:{plan_version:3,calculated_rows:[{sheet:'报价',row:5,qty:'3',unit_price_cny:'5'}]}});
  page.editRow(event({index:0,version:2}));
  assert.equal(page.data.edit,null);
  page.editRow(event({index:0,version:3}));
  page.field({...event({key:'qty'}),detail:{value:'0'}});
  await page.save();
  assert.match(page.data.error,/大于 0/);
  assert.equal(page.data.edit.qty,'0');
  assert.equal(calls.length,0);
});

test('clients without native PATCH preserve the Laravel method on quotation edits only',async t=>{
  const {calls,responses}=setup(t);
  wx.canIUse=()=>false;
  responses.push({ok:true},{ok:true});
  await api.request(root+'/s/fill-plan','PATCH',{plan_version:1,fx_rate:'7'});
  assert.equal(calls[0].method,'POST');
  assert.equal(calls[0].header['X-HTTP-Method-Override'],'PATCH');
  await api.request('/miniapp/inbox/read','PATCH',{scope:'all'});
  assert.equal(calls[1].method,'PATCH');
  assert.equal(calls[1].header['X-HTTP-Method-Override'],undefined);
});

test('return from native Excel picker does not race foreground session refresh',async t=>{
  const {page,calls,responses}=setup(t);
  responses.push({user:{id:1},excelQuotationEnabled:true},{id:'s'},uploaded);
  await api.session();
  let picker;
  wx.chooseMessageFile=o=>{ picker=o; };
  page.choose();
  page.onHide();
  const returning=page.onShow();
  await picker.success({tempFiles:[{name:'询价.xlsx',path:'/tmp/example.xlsx',size:123}]});
  await returning;
  assert.equal(page.data.title,'询价.xlsx');
  assert.equal(calls.length,3);
  assert.ok(calls[2].url.endsWith('/sessions/s/template'));
});
