const test = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs'), vm = require('node:vm'), path = require('node:path');
const moduleUnderTest = {exports:{}};
vm.runInNewContext(fs.readFileSync(path.join(__dirname,'../pages/reimbursements/common.js'),'utf8'),{module:moduleUnderTest,require:()=>({onClear(){}})});
const summarize = items => JSON.parse(JSON.stringify(moduleUnderTest.exports.expenseSummary(items)));

test('summary follows all ten categories, tax lines and legacy labels in fixed order', () => {
 const examples = {
  '加油费':['成品油','*乙醇汽油*95号','车用天然气','充电服务','柴油'],
  '高速过路费':['高速费','过路费','*经营租赁*通行费','*交通运输服务*通行费','ETC','过路过桥费'],
  '住宿费':['*住宿服务*房费','酒店房费','民宿房费'],
  '交通费':['铁路电子客票','铁路票价','铁路车票','二等座车票','航空退票费','航空改签费','动车','航空行程单','航空运输电子客票行程单','出租车','滴滴','高德打车','地铁','*运输服务*旅客运输'],
  '停车维保费':['路边停车','*停车服务*临停','洗车','车辆保养','汽车维修'],
  '餐饮招待费':['*餐饮服务*工作餐','餐费','客户招待','宴请','招待用烟酒茶水','礼品','土特产'],
  '邮寄物流费':['*收派服务*揽收','*物流辅助服务*装卸','*运输服务*货物','顺丰','快递','寄标书','物流运单'],
  '通信话费':['*电信服务*流量','话费','宽带费','通信费'],
  '办公打印费':['*文具*纸张','印刷品','打字复印','标书打印装订','晒图','名片费','复印纸'],
  '其他费用':['住宿和快递','电瓶','航空货物保险','杂项\n来源：住宿费.pdf','某某加油站有限公司',''],
 };
 const items = Object.values(examples).flat().reverse().map(description=>({description,cents:101,attachments:[]}));
 const before = JSON.stringify(items), result = summarize(items);
 assert.deepEqual(result.groups.map(g=>[g.description,g.count,g.cents]),Object.entries(examples).map(([label,rows])=>[label,rows.length,101*rows.length]));
 assert.equal(JSON.stringify(items),before);
 assert.deepEqual(summarize([]),{groups:[],attachmentCount:0});
});

test('only matching source candidates can clarify a vague label and manual edits take precedence',()=>{
 const source={upload_id:'a',candidate_id:'2-1'};
 const candidate={id:'2-1',description:'95号\n凭证号码：1',type:'加油费'};
 const file={id:'a',evidence_result:{items:[{...candidate,id:'1-1',type:'住宿费'},candidate]}};
 const common={evidence_source:source,description:'95号\n来源：旅馆.pdf',amount:'100.00',attachments:[file]};
 const result=summarize([common,{...common,attachments:[],recognized_expense:{description:'95号',type:'加油费'}},
  {...common,description:'名片制作',amount:'0.10'},{...common,description:'已更正的杂费',amount:'0.20'}]);
 assert.deepEqual(result.groups.map(g=>[g.description,g.total]),[['加油费','200.00'],['办公打印费','0.10'],['其他费用','0.20']]);
});

test('shared originals retain every association, expense cents are counted once and blanks stay pending',()=>{
 const file={id:'a',name:'杂费住宿.pdf'};
 const items=[{description:'快递',cents:32,attachments:[file]},{description:'邮寄',cents:101,attachments:[file,{id:'b'}]},{description:'住宿费',amount:'100.00',attachments:[file]},{description:'待补录',amount:'',attachments:[{id:'c'}]}];
 let result=summarize(items);
 assert.equal(result.attachmentCount,3);
 assert.deepEqual(result.groups.map(g=>[g.description,g.total,g.rows,g.fileCount,g.pending,g.open]),[
  ['住宿费','100.00',[2],1,0,true],['邮寄物流费','1.33',[0,1],2,0,true],['其他费用','0.00',[3],1,1,true]]);
 items[0].attachments.push({id:'d'});
 result=summarize(items);
 assert.ok(result.groups.every(g=>!g.open));
 assert.equal(result.groups.reduce((sum,g)=>sum+g.cents,0),10133);
});
