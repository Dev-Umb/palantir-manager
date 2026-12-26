const api=require('../../services/api'),u=require('../../utils/page'),oa=require('./common');
const maxBatchExpenses=500;
const batchLimitMessage='每份草稿最多 '+maxBatchExpenses+' 笔费用，请拆单或先移除不需要的费用';
const emptyItem=()=>({key:oa.uuid(),description:'',invoice_date:'',amount:'',attachments:[],failed:[]});
function planInvoiceRemoval(rows,id){
 const items=[];
 let count=0,deduction=0,retained=0;
 for(const row of rows){
  const attachments=row.attachments.filter(file=>file.id!==id);
  if(attachments.length===row.attachments.length){items.push(row);continue;}
  if(attachments.length && row.evidence_source?.upload_id!==id){
   items.push({...row,attachments});
   continue;
  }
  count++;
  deduction+=oa.cents(row.amount)||0;
  if(attachments.length || row.failed?.length){
   retained+=attachments.length+(row.failed?.length||0);
   items.push({...emptyItem(),attachments,failed:row.failed||[]});
  }
 }
 return {items,count,deduction,retained};
}

function confirmRemoval(title,content,confirmText){
 return new Promise(resolve=>wx.showModal({
  title,content,confirmText,confirmColor:'#c0392b',cancelText:'取消',
  success:result=>resolve(result.confirm),fail:()=>resolve(false)
 }));
}
function setFormData(setData, data, callback) {
 // Leave room for UTF-8 expansion and indexed paths under the 1 MiB setData limit.
 const budget=300*1024;
 if ((!data.items && !data.rowViews) || JSON.stringify(data).length<=budget) return setData(data,callback);
 const rest={...data};
 for (const key of ['items','attachmentCards','rowViews','reviewRows','nonstandardRows']) {
  const rows=rest[key];
  if (!rows?.length) continue;
  delete rest[key];
  let start=0, size=0;
  for (let i=0;i<=rows.length;i++) {
   const length=i<rows.length?JSON.stringify(rows[i]).length+32:0;
   if (i===rows.length || (i>start && size+length>budget)) {
    const chunk=rows.slice(start,i);
    // Replace the first slice to discard stale rows after removal, then append in order.
    setData(start===0?{[key]:chunk}:Object.fromEntries(chunk.map((row,j)=>[key+'['+(start+j)+']',row])));
    start=i;size=0;
   }
   size+=length;
  }
 }
 setData(rest,callback);
}
function submissionError(form) {
 const manual = !form.batchId;
 if (!manual && !form.title.trim()) return '请填写报销标题';
 if (!form.note.trim()) return '请填写报销说明';
 if (!form.items.length || (manual && !form.items.some(item => oa.cents(item.amount)))) return '请填写有效的报销金额';
 if (manual && !form.items.some(item => item.attachments.length)) return '请至少上传一份报销凭证';
 for (const [index, item] of form.items.entries()) {
  const label = '第 ' + (index + 1) + ' 项费用：';
  if (!manual && !item.description.trim()) return label + '请填写费用说明';
  if ((!manual || item.amount) && !oa.cents(item.amount)) return label + '请填写有效金额';
  if (item.invoice_date && !oa.validInvoiceDate(item.invoice_date)) return label + '请重新选择或清除开票日期';
  if (item.failed.length) return label + '请处理上传失败的附件';
  if (!manual && !item.attachments.length) return label + '请上传凭证';
 }
 return '';
}
function metadata(row){
 const fields=Object.fromEntries(['category','voucher_label','kind'].filter(key=>row[key]).map(key=>[key,row[key]]));
 if(Object.prototype.hasOwnProperty.call(row,'payment_date'))fields.payment_date=row.payment_date || null;
 return fields;
}
const categoryColors={'加油费':'#2864BD','高速过路费':'#0E7490','住宿费':'#16794F','交通费':'#2563EB','停车维保费':'#475569','餐饮招待费':'#C26D00','邮寄物流费':'#6842C2','通信话费':'#0284C7','办公打印费':'#7C3AED','其他费用':'#64748B'};
function ccChoices(options,selected,previous){
 const finance=options.finance_cc||[];
 const financeIds=new Set(finance.map(person=>String(person.id)));
 const users=options.users.filter(person=>!financeIds.has(String(person.id)))
  .map(person=>({...person,checked:selected.includes(String(person.id))}));
 const available=new Set([...financeIds,...users.map(person=>String(person.id))]);
 const unavailableCc=selected.filter(id=>!available.has(id)).map(id=>({
  id,name:previous?.cc?.find(person=>String(person.id)===id)?.name||'账号 '+id
 }));
 return {users,unavailableCc,financeNames:finance.map(person=>person.name).join('、')||
  (options.finance_cc?'当前无可用财务账号':'提交时按财务角色知会')};
}

Page({data:{categoryLabels:oa.categoryLabels,expenseEditor:null,nonstandardOnly:false,expenseGroups:[],attachmentCards:[],title:'',note:'',typeIndex:0,types:['差旅交通','客户招待','办公采购','其他'],items:[emptyItem()],cc:[],users:[],financeNames:'',unavailableCc:[],total:'0.00',busy:false,uploading:false,error:'',loading:false,draftStatus:'',draftConflict:false,draftVouchers:null},
 onLoad(o){this.closed=false;this.ready=false;this.draftId=oa.uuid();this.draftRevision=0;
 const originalSetData=this.setData.bind(this);this.setData=(data,callback)=>{setFormData(originalSetData,data,callback);if(Object.prototype.hasOwnProperty.call(data,'items')){this.refreshAttachments();if(this.ready && this.data.batchId && !this.batchEvidence){const seen=new Set();for(const f of this.data.items.flatMap(r=>r.attachments)){if(seen.has(f.id))continue;seen.add(f.id);if(['queued','processing'].includes(f.evidence_status) && !f.evidencePolling && !f.evidenceLoaded)this.recognizeEvidence(f);}}}if(this.ready && ['title','note','typeIndex','items','cc'].some(k=>Object.prototype.hasOwnProperty.call(data,k)))this.scheduleDraft();
 if(this.vouchers && data.expenseGroups)this.vouchers.regroup();
 if(this.vouchers && ['title','note','typeIndex','items','cc','draftStatus','draftConflict','busy','loading','uploading'].some(k=>Object.prototype.hasOwnProperty.call(data,k)))this.vouchers.sync();
 };this.key=oa.uuid();this.epoch=api.epoch();this.clearDraft=api.onClear(()=>{clearTimeout(this.draftTimer);this.ready=false;this.draftRevision=0;this.saveRequest=null;this.vouchers?.stop();this.vouchers=null;this.setData({draftVouchers:null,withdrawal:false});this.localFiles=[];this.manualOffers?.clear();this.setData({cc:[],users:[],financeNames:'',unavailableCc:[],expenseEditor:null,previewRowKey:null,association:null,attachmentCards:[],reviewRows:[],rowViews:[],expenseGroups:[],pendingUploads:[]});this.cancelInvoiceReview();this.pending=null;this.previous=null;this.allowed=false;this.setData({busy:false,uploading:false});});u.attach(this,{items:[],users:[],title:'',note:'',cc:[],total:'0.00'});if(!u.requireLogin())return;u.run(this,async()=>{const options=await api.request('/reimbursements/options');if(this.closed || this.epoch!==api.epoch())return {};this.setData({types:options.types,typeLabels:options.types.map(t=>t==='差旅交通'?'差旅交通费':t)});this.template=options.wechat_template;this.allowed=options.capabilities.submit;if(!this.allowed)throw Error('当前账号不能发起报销');let values={items:this.data.items};let draftId=o.draft;if(!o.id && !draftId){const drafts=(await api.request('/reimbursements/drafts')).records.data;if(this.closed || this.epoch!==api.epoch())return {};if(drafts.length){const latest=drafts[0];const choice=await new Promise(resolve=>wx.showModal({title:'有未完成的报销草稿',content:(latest.payload.title||'未命名报销')+'\n保存于 '+oa.timestamp(latest.updated_at),confirmText:'继续编辑',cancelText:'新建报销',success:resolve,fail:()=>resolve({confirm:false})}));if(this.closed || this.epoch!==api.epoch())return {};if(choice.confirm)draftId=latest.id;}}
  if(o.id && !draftId){
   const record=(await api.request('/reimbursements/versions/'+o.id)).record;
   if(this.closed || this.epoch!==api.epoch())return {};
   if(!record.can_resubmit)throw Error('此申请不可修改重提');
   this.previous=record;
   if(record.status==='withdrawn')draftId=record.withdrawal_draft_id;
   if(!draftId){
    values={title:record.title,note:record.note,typeIndex:this.data.types.indexOf(record.type),
     items:record.items.map(i=>({...i,key:oa.uuid(),failed:[]})),cc:record.cc.map(p=>String(p.id)),total:oa.money(record.total_cents)};
   }
  }
  if(draftId){
   const draft=(await api.request('/reimbursements/drafts/'+draftId)).draft;
   if(this.closed || this.epoch!==api.epoch())return {};
   const r=draft.payload;
   if(this.previous && draft.source_version_id!==this.previous.id)throw Error('原申请已变化，请从报销清单重新打开');
   if(r.reimbursement_id && !this.previous){
    const previous=(await api.request('/reimbursements/versions/'+draft.source_version_id)).record;
    if(this.closed || this.epoch!==api.epoch())return {};
    if(!previous.can_resubmit)throw Error('原申请已变化，请从报销清单重新打开');
    this.previous=previous;
   }
   this.draftId=draft.id;
   this.setDraftRevision(draft);
   values={batchId:draft.batch_id,stationDraft:draft.batch_source==='invoice_station',
    batchPendingReview:draft.batch_pending_review,batchIssues:(draft.batch_issues||[]).join('；'),
    title:r.title||'',note:r.note||'',typeIndex:Math.max(0,this.data.types.indexOf(r.type)),
    items:r.items.map(i=>({...i,description:i.description||'',amount:i.amount||'',invoice_date:i.invoice_date||'',key:oa.uuid(),failed:[]})),
    cc:r.cc.map(String),draftStatus:'已保存',total:oa.money(r.items.reduce((sum,i)=>sum+(oa.cents(i.amount)||0),0))};
  }
  values.withdrawal=!values.batchId && this.previous?.status==='withdrawn';
  if(values.withdrawal){
   for(const row of values.items){
    row.amount=String(row.amount??'');
    row.description=row.description||'';
   }
  }
  if(this.draftRevision || values.withdrawal)this.savedPayload=JSON.stringify(this.draftPayload({...this.data,...values}));
  this.ready=true;
  return {...values,...ccChoices(options,values.cc||[],this.previous)};
 });},
 onShow(){this.hidden=false;this.vouchers?.sync();this.showNextManualExpense();},
 onHide(){this.hidden=true;this.vouchers?.stop();this.flushDraft().catch(()=>{});},
 onUnload(){this.vouchers?.stop();clearTimeout(this.draftTimer);this.flushDraft().catch(()=>{});this.closed=true;this.cancelInvoiceReview();if(this.clearDraft)this.clearDraft();u.unload.call(this);},

 setDraftRevision(draft){
  this.draftRevision=draft.revision;
  if(draft.voucher_pdfs_url && !this.vouchers)this.vouchers=require('./draft-vouchers')(this,draft.voucher_pdfs_url);
 },
 draftVoucher(e){return this.vouchers?.open(e.currentTarget.dataset);},
 retryDraftVouchers(){this.vouchers?.sync(true);},

 draftPayload(data=this.data){return {title:data.title,note:data.note,type:data.types[data.typeIndex],cc:data.cc.map(Number),items:data.items.map(i=>({description:i.description,amount:i.amount,...metadata(i),invoice_date:i.invoice_date||null,attachments:i.attachments.map(a=>a.id),...(i.evidence_source?{evidence_source:i.evidence_source}:{})})),...(this.previous?{reimbursement_id:this.previous.reimbursement_id,expected_version:this.previous.number}:{})};},
 scheduleDraft(){
  if((!this.draftRevision && !this.data.withdrawal) || this.pending || this.closed || this.data.draftConflict)return;
  if(!this.saveRequest && this.savedPayload===JSON.stringify(this.draftPayload()))return;
  clearTimeout(this.draftTimer);
  this.setData({draftStatus:'待保存'});
  this.draftTimer=setTimeout(()=>this.flushDraft().catch(()=>{}),1200);
 },
 async flushDraft(){
  clearTimeout(this.draftTimer);
  if((!this.draftRevision && !this.data.withdrawal) || this.pending || this.data.uploading || this.closed)return;
  if(this.data.draftConflict)throw Error('草稿有更新冲突，请重新打开草稿');
  if(this.draftSaving){await this.draftSaving;return this.flushDraft();}
  const payload=this.draftPayload();
  if(!this.saveRequest && this.savedPayload===JSON.stringify(payload))return;
  const epoch=api.epoch();
  this.saveRequest=this.saveRequest||{...(!this.draftRevision?{id:this.draftId}:{}),revision:this.draftRevision,payload};
  this.setData({draftStatus:'保存中…'});
  this.draftSaving=(async()=>{
   try{
    const result=this.saveRequest.revision
     ?await api.request('/reimbursements/drafts/'+this.draftId,'PUT',this.saveRequest)
     :await api.request('/reimbursements/drafts','POST',this.saveRequest);
    if(epoch!==api.epoch())return;
    this.setDraftRevision(result.draft);
    this.savedPayload=JSON.stringify(this.saveRequest.payload);
    this.saveRequest=null;
    if(!this.closed)this.setData({draftStatus:'已保存'});
   }catch(e){
    if(!this.closed && epoch===api.epoch())this.setData({draftStatus:'保存失败，点击重试',draftConflict:e.status===409,error:e.message});
    throw e;
   }finally{this.draftSaving=null;}
  })();
  await this.draftSaving;
  if(!this.closed && epoch===api.epoch() && this.savedPayload!==JSON.stringify(this.draftPayload()))return this.flushDraft();
 },
 retryDraft(){this.flushDraft().catch(()=>{});},
 reloadDraft(){
  const target=this.data.withdrawal && !this.draftRevision?'id='+this.previous.id:'draft='+this.draftId;
  u.redirect('/pages/reimbursements/form?'+target);
 },
 input(e){if(this.pending || this.ready===false)return;this.setData({[e.currentTarget.dataset.key]:e.detail.value});},type(e){if(!this.pending)this.setData({typeIndex:Number(e.detail.value)});},
 clearDate(e){this.itemInput({...e,detail:{value:''}});},
 itemInput(e){if(this.pending)return;const {i,key}=e.currentTarget.dataset,items=this.data.items;items[i][key]=key==='description'?oa.shortDescription(e.detail.value):e.detail.value;this.setData({items,total:oa.money(items.reduce((sum,r)=>sum+(oa.cents(r.amount)||0),0))});},
 add(e){
  if(this.pending || this.data.busy || this.data.uploading || (e && this.data.expenseEditor))return;
  if(this.data.items.length>=(this.data.batchId?maxBatchExpenses:50)){
   if(this.data.batchId)this.setData({error:batchLimitMessage});
   return;
  }
  const item=emptyItem();
  this.setData({items:[...this.data.items,item],error:''});
  if(e && this.data.batchId)this.editExpense({currentTarget:{dataset:{i:this.data.items.length-1}}},true);
 },remove(e){if(this.pending || this.data.uploading)return;const items=this.data.items.filter((_,i)=>i!==Number(e.currentTarget.dataset.i));this.setData({items,total:oa.money(items.reduce((sum,r)=>sum+(oa.cents(r.amount)||0),0))});},
 cc(e){
  if(!this.ready || this.pending || this.data.busy || this.epoch!==api.epoch())return;
  const checked=new Set(e.detail.value.map(String));
  const users=this.data.users.map(person=>({...person,checked:checked.has(String(person.id))}));
  const editable=new Set(users.map(person=>String(person.id)));
  // Keep explicit legacy finance and unavailable recipients until deliberately removed.
  const cc=this.data.cc.filter(id=>!editable.has(id)||checked.has(id));
  for(const person of users)if(person.checked&&!cc.includes(String(person.id)))cc.push(String(person.id));
  this.setData({cc,users});
 },
 removeUnavailableCc(e){
  if(!this.ready || this.pending || this.data.busy || this.epoch!==api.epoch())return;
  const id=String(e.currentTarget.dataset.id);
  if(!this.data.unavailableCc.some(person=>person.id===id))return;
  this.setData({cc:this.data.cc.filter(value=>value!==id),unavailableCc:this.data.unavailableCc.filter(person=>person.id!==id)});
 },
 refreshAttachments(){
  const cards=[], byId=new Map(), rowViews=[], reviewRows=[];
  const states={queued:'等待识别',processing:'识别中',completed:'已识别',attention:'待核对',failed:'识别失败',reviewed:'已手工核对'};
  const localByPath=new Map((this.localFiles||[]).map(file=>[file.path,file]));
  const placed=new Set();
  const attachmentCount=new Set(this.data.items.flatMap(row=>row.attachments.map(file=>file.id))).size;
  for(const [rowIndex,row] of this.data.items.entries()){
   const files=row.attachments.map((file,j)=>{
    if(!byId.has(file.id)){
     byId.set(file.id,cards.length);
     cards.push({id:file.id,key:file.id,name:file.name,mime:file.mime,path:file.path,size:file.size,state:file.evidence_status||'已上传',
      manualEntry:!!file.manualEntry,stateLabel:file.manualEntry?'待手动补录':states[file.evidence_status]||'已上传',
      red:!!file.manualEntry||!!(file.evidence_status && file.recognitionError)||['failed','attention'].includes(file.evidence_status),
      message:file.recognitionError||(file.evidence_status==='reviewed'?'':file.evidence_result?.issues?.map(issue=>'第 '+issue.page+' 页：'+issue.message).join('；'))||''});
    }
    const cardIndex=byId.get(file.id);
    return {...cards[cardIndex],cardIndex,j,canApply:!!file.recognitionLines?.length,canRecognize:!file.from_invoice_station&&file.mime==='application/pdf'&&!file.evidence_status&&!file.recognizing};
   });
   for(const [j,file] of (row.failed||[]).entries()){
    const local=localByPath.get(file.path);
    placed.add(file.path);
    const card={key:local?.localKey||file.path,path:file.path,name:file.name,red:true,stateLabel:'上传失败',message:local?.error||'',failed:true,j,localBatch:!!local,cardIndex:cards.length};
    cards.push(card); files.push(card);
   }
   const attentionCount=files.filter(file=>file.red).length;
   const needsReview=!!(this.data.batchId && files.length && (attentionCount || !oa.cents(row.amount) || !row.description?.trim()));
   row.shortDescription=oa.shortDescription(row.description);
   const source=row.attachments.find(file=>file.id===row.evidence_source?.upload_id)?.evidence_result?.items?.find(candidate=>candidate.id===row.evidence_source?.candidate_id);
   const kind=row.kind||source?.kind;
   const voucher=row.voucher_label||source?.voucher_label||({invoice:'电子发票',payment:'支付凭证',receipt:'收据'})[kind]||'原始凭证';
   const view={category:oa.expenseCategory(row),voucher,kind,voucherTone:voucher==='快递发货单'?'waybill':kind==='payment'||voucher==='微信支付'?'payment':kind==='receipt'||voucher==='纸质收据'?'receipt':kind==='invoice'||voucher==='电子发票'?'invoice':'unknown',nonstandard:kind==='receipt'||kind==='payment'||['快递发货单','微信支付','纸质收据'].includes(voucher),payment_date:(Object.prototype.hasOwnProperty.call(row,'payment_date')?row.payment_date:source?.payment_date)||'',warning:(source?.warnings||[]).join('；')||(source?.lodging_nights?'原票 '+source.original_amount+' 元 · 住宿 '+source.lodging_nights+' 晚':''),key:row.key,rowIndex,description:row.shortDescription,amount:row.amount,invoice_date:row.invoice_date,
    files,attentionCount,needsReview,open:needsReview || (this.fileExpansion?.[row.key] ?? (attachmentCount<=oa.attachmentFoldLimit && files.length<=oa.attachmentFoldLimit))};
   view.categoryIndex=oa.categoryLabels.indexOf(view.category);
   rowViews.push(view);
   if(needsReview){
    const selected=files.find(file=>file.key===this.reviewSelection?.[row.key]) || files.find(file=>file.red) || files[0];
    reviewRows.push({...view,selected});
   }
  }
  const pendingUploads=[];
  for(const file of this.localFiles||[]){
   if(file.uploadedId || file.error || placed.has(file.path))continue;
   const card={key:file.localKey,path:file.path,name:file.name,stateLabel:file.uploading?'上传中':'等待上传',cardIndex:cards.length};
   cards.push(card);pendingUploads.push(card);
  }
  const recognizingAppends=cards.filter(file=>file.id && ['queued','processing'].includes(file.state) &&
   localByPath.get(file.path)?.uploadedId===file.id).length;
  const eligible=rowViews.filter(row=>!row.needsReview);
  const grouped=oa.expenseSummary(eligible.map(row=>({...this.data.items[row.rowIndex],cents:oa.cents(row.amount)})));
  const expenseGroups=grouped.groups.map(group=>{
   const regular=group.rows.map(i=>eligible[i].rowIndex);
   return {...group,color:categoryColors[group.description],rows:regular,
    open:this.groupExpansion?.[group.description] ?? (!this.data.stationDraft && attachmentCount<=oa.attachmentFoldLimit)};
  });
  const editor=this.data.expenseEditor;
  const current=editor && rowViews.find(row=>row.key===editor.key);
  this.setData({attachmentCards:cards,reviewRows,rowViews,expenseGroups,groupedCount:eligible.length,pendingUploads,recognizingAppends,
   reviewComplete:rowViews.length>0 && !pendingUploads.length && rowViews.every(row=>row.files.length && !row.needsReview && oa.cents(row.amount) && row.description && row.files.every(file=>!['queued','processing'].includes(file.state))),
   nonstandardRows:rowViews.filter(row=>row.nonstandard && !row.needsReview),allExpanded:expenseGroups.length>0 && expenseGroups.every(group=>group.open),
   ...(editor?{expenseEditor:current?{...editor,files:current.files,rowIndex:current.rowIndex}:null}:{})},()=>this.fitExpenseEditor());
 },
 setCategory(e){
  const {i}=e.currentTarget.dataset;
  this.itemInput({currentTarget:{dataset:{i,key:'category'}},detail:{value:oa.categoryLabels[Number(e.detail.value)]}});
 },
 showNextManualExpense(){
  if(!this.manualOffers?.size || !this.data.batchId || this.closed || this.hidden || this.pending || this.batchEvidence ||
   this.removingInvoice || this.data.busy || this.data.uploading || this.data.draftConflict || this.data.expenseEditor ||
   this.data.association || this.data.previewRowKey || this.data.invoiceReview || this.epoch!==api.epoch())return;
  for(const id of this.manualOffers){
   this.manualOffers.delete(id);
   const i=this.data.items.findIndex(row=>row.attachments.length===1 && row.attachments[0].id===id &&
    row.attachments[0].manualEntry && !row.evidence_source && !row.amount && !row.description);
   if(i<0)continue;
   this.editExpense({currentTarget:{dataset:{i}}});
   return;
  }
 },
 editExpense(e,newExpense=false){
  if(this.pending||this.data.busy||this.data.uploading)return;
  const row=this.data.rowViews[Number(e.currentTarget.dataset.i)];
  if(!row)return;
  const file=this.data.items[row.rowIndex].attachments[0];
  const edit={...row,newExpense,manageFiles:newExpense,date:row.kind && row.kind!=='invoice'?row.payment_date:row.invoice_date};
  if(row.files.length===1 && file?.manualEntry){
   this.manualOffers?.delete(file.id);
   edit.manualUploadId=file.id;
   const candidates=file.evidence_result?.items||[];
   if(candidates.length===1){
    const candidate=candidates[0];
    edit.kind=row.kind||candidate.kind;
    edit.voucher_label=candidate.voucher_label;
    edit.voucher=candidate.voucher_label||row.voucher;
    edit.description=row.description||oa.shortDescription(candidate.description);
    edit.categoryIndex=oa.categoryLabels.indexOf(this.data.items[row.rowIndex].category||oa.expenseCategory(candidate));
    const date=edit.kind && edit.kind!=='invoice'?candidate.payment_date:candidate.invoice_date;
    if(!edit.date && oa.validInvoiceDate(date))edit.date=date;
    if(!edit.amount && oa.cents(candidate.amount))edit.amount=candidate.amount;
   }
   edit.warning=file.evidence_result?.issues?.length?row.files[0].message:'';
  }
  this.setData({editorHeight:300,expenseEditor:edit},()=>this.fitExpenseEditor());
 },
 fitExpenseEditor(){
  const key=this.data.expenseEditor?.key;
  if(!key||!this.createSelectorQuery)return;
  this.createSelectorQuery().select('.editor-fields').boundingClientRect(rect=>{
   if(rect?.height>0 && this.data.expenseEditor?.key===key){
    const height=Math.ceil(rect.height);
    if(height!==this.data.editorHeight)this.setData({editorHeight:height});
   }
  }).exec();
 },
 editorField(e){
  if(!this.data.expenseEditor || this.data.busy)return;
  this.setData({['expenseEditor.'+e.currentTarget.dataset.key]:e.detail.value,'expenseEditor.error':''});
 },
 clearEditorDate(){if(this.data.expenseEditor && !this.data.busy)this.setData({'expenseEditor.date':''});},
 closeExpense(){
  if(this.data.busy || this.data.uploading)return;
  const edit=this.data.expenseEditor;
  const blank=edit?.newExpense && this.data.items.find(row=>row.key===edit.key && !row.amount && !row.description && !row.attachments.length && !row.failed.length);
  this.setData({expenseEditor:null,...(blank?{items:this.data.items.filter(row=>row!==blank)}:{})});
  this.showNextManualExpense();
 },
 saveExpense(){
  const edit=this.data.expenseEditor,items=this.data.items;
  if(!edit||this.pending||this.data.busy||this.data.uploading||this.closed||this.epoch!==undefined && this.epoch!==api.epoch())return;
  const row=items.find(item=>item.key===edit.key);
  if(!row)return this.closeExpense();
  const requiresDetails=!this.data.withdrawal;
  if(((requiresDetails || edit.amount!=='') && !oa.cents(edit.amount)) || (requiresDetails && !edit.description.trim()) || (edit.date && !oa.validInvoiceDate(edit.date))){
   this.setData({'expenseEditor.error':'请填写有效的金额、说明或日期'},()=>this.fitExpenseEditor());return;
  }
  if(edit.manualUploadId && (row.attachments.length!==1 || row.attachments[0].id!==edit.manualUploadId || !row.attachments[0].manualEntry)){
   this.setData({'expenseEditor.error':'原件已变化，请重新打开核对'});return;
  }
  const dateKey=edit.kind && edit.kind!=='invoice'?'payment_date':'invoice_date';
  const category=oa.categoryLabels[Number(edit.categoryIndex)];
  if(!this.data.withdrawal || edit.date!==edit[dateKey])row[dateKey]=edit.date||'';
  row.amount=edit.amount;
  if(!this.data.withdrawal || category!==edit.category)row.category=category;
  if(edit.kind && !this.data.withdrawal)row.kind=edit.kind;
  if(edit.voucher_label)row.voucher_label=edit.voucher_label;
  if(edit.description!==oa.shortDescription(row.description))row.description=oa.shortDescription(edit.description);
  const total=oa.money(items.reduce((sum,item)=>sum+(oa.cents(item.amount)||0),0));
  if(edit.manualUploadId)return this.saveManualExpense(edit,items,total);
  this.setData({expenseEditor:null,items,total});
  this.showNextManualExpense();
 },
 async saveManualExpense(edit,items,total){
  const id=edit.manualUploadId;
  const current=()=>!this.closed && this.epoch===api.epoch() && !this.pending && this.data.expenseEditor?.key===edit.key &&
   this.data.items.some(row=>row.key===edit.key && row.attachments.length===1 && row.attachments[0].id===id);
  if(!current())return;
  this.setData({items,total,busy:true,error:'','expenseEditor.error':''});
  try{
   await this.flushDraft();
   if(!current())return;
   await api.request('/reimbursements/uploads/'+id+'/evidence/review','POST',{});
   if(!current())return;
   const file=this.data.items.find(row=>row.key===edit.key).attachments[0];
   file.evidence_status='reviewed';file.recognitionError='';file.manualEntry=false;
   this.setData({expenseEditor:null,items:this.data.items,error:''});
   wx.showToast({title:'已补录费用',icon:'success'});
  }catch(error){
   const message=error.status===409 && !this.data.draftConflict?'草稿已保存，原件暂时无法确认，请稍后重试。':error.message;
   if(current())this.setData({'expenseEditor.error':message||'补录未完成，请重试'},()=>this.fitExpenseEditor());
  }finally{
   if(!this.closed && this.epoch===api.epoch()){
    this.setData({busy:false});
    this.showNextManualExpense();
   }
  }
 },
 selectReviewFile(e){
  const row=this.data.rowViews[e.currentTarget.dataset.i],file=row.files[Number(e.detail.value)];
  if(file){this.reviewSelection={...this.reviewSelection,[row.key]:file.key};this.refreshAttachments();}
 },
 previewRow(e){
  const row=this.data.rowViews[e.currentTarget.dataset.i];if(!row?.files.length)return;
  if(row.files.length===1)return this.previewAttachment({currentTarget:{dataset:{index:row.files[0].cardIndex}}});
  this.setData({previewRowKey:row.key});
 },
 closeOriginals(){this.setData({previewRowKey:null});this.showNextManualExpense();},
 async deleteInvoice(e){
  const id=e.currentTarget.dataset.id;
  const file=this.data.attachmentCards.find(card=>card.id===id);
  if(!id||!file||!this.data.batchId||!this.draftRevision||this.removingInvoice)return;
  const current=()=>this.ready&&!this.closed&&this.epoch===api.epoch();
  const available=()=>current()&&!this.pending&&!this.data.busy&&!this.data.uploading&&!this.batchEvidence&&!this.data.draftConflict;
  if(!available())return;
  this.removingInvoice=true;
  const before=JSON.stringify(this.draftPayload());
  let saving=false,rollback=null;
  const {items,count,deduction,retained}=planInvoiceRemoval(this.data.items,id);
  const impact=count?'将移除 '+count+' 笔费用，合计扣减 ¥'+oa.money(deduction)+'。':'仅移除此补充凭证，费用金额不变。';
  const extra=retained?'另有 '+retained+' 份附件保留在待补录区。':'';
  try{
   if(!await confirmRemoval('从草稿删除整份发票？','「'+file.name+'」\n'+impact+extra+'原始文件会保留。','删除发票')||!available())return;
   if(!items.length && !await confirmRemoval('同时删除整份草稿？','删除后草稿将没有费用。确认后将删除整份草稿，取消则保留发票和草稿。','删除草稿'))return;
   if(!available())return;
   saving=true;
   this.setData({busy:true,error:'',previewRowKey:null});
   await this.flushDraft();
   if(!current())return;
   if(before!==JSON.stringify(this.draftPayload())){
    this.setData({error:'费用已更新，请重新确认要删除的发票。'});
    return;
   }
   if(!items.length){
    await api.request('/reimbursements/drafts/'+this.draftId,'DELETE',{revision:this.draftRevision});
    if(!current())return;
    this.ready=false;this.draftRevision=0;
    clearTimeout(this.draftTimer);
    wx.redirectTo({url:'/pages/reimbursements/index?scope=drafts'});
    return;
   }
   rollback={items:this.data.items,total:this.data.total};
   this.setData({items,total:oa.money(items.reduce((sum,row)=>sum+(oa.cents(row.amount)||0),0))});
   await this.flushDraft();
   if(current()){
    this.localFiles=this.localFiles?.filter(local=>local.uploadedId!==id);
    wx.showToast({title:'已从草稿删除',icon:'success'});
   }
  }catch(error){
   if(!current())return;
   if(rollback && error.status>=400 && error.status<500 && this.savedPayload===before){
    this.saveRequest=null;
    this.setData({...rollback,draftStatus:'删除未保存'});
   }
   this.setData({error:error.message||'删除失败，请重试',draftConflict:error.status===409});
  }finally{
   this.removingInvoice=false;
   if(saving && current())this.setData({busy:false});
   this.showNextManualExpense();
  }
 },
 filterExpenses(e){this.setData({nonstandardOnly:e.currentTarget.dataset.filter==='nonstandard'});},
 expandGroups(){
  const open=!this.data.allExpanded;
  this.groupExpansion=Object.fromEntries(oa.categoryLabels.map(label=>[label,open]));this.refreshAttachments();
 },
 toggleEditorFiles(){if(this.data.expenseEditor)this.setData({'expenseEditor.manageFiles':!this.data.expenseEditor.manageFiles},()=>this.fitExpenseEditor());},
 deleteEdited(){
  const edit=this.data.expenseEditor;
  if(!edit||this.data.items.length<2)return;
  wx.showModal({title:'删除这笔费用？',content:'该笔金额及其附件关联将从此草稿移除。',success:choice=>{
   if(!choice.confirm||this.closed||this.data.expenseEditor?.key!==edit.key)return;
   const i=this.data.items.findIndex(row=>row.key===edit.key);if(i>=0)this.remove({currentTarget:{dataset:{i}}});this.closeExpense();
  }});
 },
 toggleGroup(e){
  const group=this.data.expenseGroups.find(g=>g.description===e.currentTarget.dataset.category);
  if(!group)return;
  this.groupExpansion={...this.groupExpansion,[group.description]:!group.open};
  this.refreshAttachments();
 },
 toggleFiles(e){
  const row=this.data.rowViews[Number(e.currentTarget.dataset.i)];
  if(!row)return;
  this.fileExpansion={...this.fileExpansion,[row.key]:!row.open};
  this.refreshAttachments();
 },
 chooseAttachments(){if(this.pending || this.data.busy || this.data.uploading || this.batchEvidence)return;wx.showActionSheet({itemList:['聊天中的 PDF 文件','聊天中的图片','拍照或相册'],success:r=>{
  const success=r=>this.uploadAttachments(r.tempFiles.map(f=>({path:f.path||f.tempFilePath,name:f.name||(f.tempFilePath||f.path).split('/').pop(),size:f.size})));
  if(r.tapIndex===0)wx.chooseMessageFile({count:9,type:'file',extension:['pdf'],success});
  else if(r.tapIndex===1)wx.chooseMessageFile({count:9,type:'image',success});
  else wx.chooseMedia({count:9,mediaType:['image'],success});
 }});},
 async uploadAttachments(files){
  if(this.pending || this.data.busy || this.batchEvidence || this.data.uploading || this.closed || this.ready===false)return;
  this.localFiles=this.localFiles||[];
  const valid=files.filter(f=>f.size<=100*1024*1024 && /\.(pdf|jpe?g|png)$/i.test(f.name));
  if(valid.length!==files.length){this.setData({error:'请选择 100 MB 以内的 PDF、JPG、PNG 文件'});return;}
  const existing=new Set(this.localFiles.map(f=>f.path));
  const added=valid.filter(f=>!existing.has(f.path)).map(f=>({...f,localKey:oa.uuid()}));
  if(!this.data.batchId && (this.data.items[0]?.attachments.length||0)+added.length>10){this.setData({error:'每项费用最多10份附件，请新增费用后上传'});return;}
  if(!added.length && valid.length && this.data.batchId){this.setData({error:'文件已在当前草稿中，请在原件处核对或重试'});return;}
  const originals=this.data.attachmentCards.filter(f=>f.id);
  if(this.data.batchId){
   const slots=this.data.items.filter(row=>!row.amount && !row.description && !row.attachments.length && !row.failed.length).length;
   const needed=added.filter(file=>!this.data.items.some(row=>row.failed.some(f=>f.path===file.path))).length;
   if(this.data.items.length+needed-slots>maxBatchExpenses){this.setData({error:batchLimitMessage});return;}
   if(originals.length+added.length>oa.maxBatchFiles){this.setData({error:'每份草稿最多 '+oa.maxBatchFiles+' 份原件，请拆单处理'});return;}
  }
  const total=originals.reduce((n,f)=>n+(f.size||0),0)+added.reduce((n,f)=>n+f.size,0);
  if(total>(this.data.batchId?1073741824:200*1024*1024)){this.setData({error:'附件累计不能超过 '+(this.data.batchId?'1 GB':'200 MB')});return;}
  this.localFiles.push(...added);
  this.batchEvidence=true;
  const epoch=api.epoch();
  try{
   for(const file of added){
    if(this.closed || epoch!==api.epoch())break;
    file.uploading=true;
    this.refreshAttachments();
    let i=this.data.items.findIndex(row=>row.failed.some(f=>f.path===file.path));
    if(i<0 && !this.data.batchId)i=0;
    if(i<0)i=this.data.items.findIndex(row=>!row.amount && !row.description && !row.attachments.length && !row.failed.length);
    if(i<0){i=this.data.items.length;this.add();if(!this.data.items[i])break;}
    const uploaded=await this.upload(i,file);
    if(this.closed || epoch!==api.epoch())break;
    file.uploading=false;
    if(uploaded){
     file.uploadedId=uploaded.id;
     uploaded.path=file.path;
     if(this.data.batchId){uploaded.evidence_status='queued';this.recognizeEvidence(uploaded);}
    }else file.error=this.data.error||'上传失败，请重试';
    this.refreshAttachments();
   }
  }finally{
   this.batchEvidence=false;
   if(!this.closed && epoch===api.epoch()){this.refreshAttachments();this.showNextManualExpense();}
  }
 },
 async previewAttachment(e){
  const {index,key,action}=e.currentTarget.dataset;
  const file=this.data.attachmentCards[Number(index)];
  if(!file || this.openingAttachment || this.closed)return;
  if(key && file.key!==key){wx.showToast({title:'附件已更新，请重新选择',icon:'none'});return;}
  const attachments=require('../../services/attachments');
  const isCurrent=()=>!this.closed && (this.epoch===undefined || this.epoch===api.epoch());
  const attachment={
   name:file.name,mime:file.mime,kind:(file.mime?file.mime==='application/pdf':/\.pdf$/i.test(file.name))?'pdf':'image',
   content_url:file.id?'/reimbursements/uploads/'+encodeURIComponent(file.id)+'/preview':undefined
  };
  this.openingAttachment=true;
  try{
   const options={localPath:file.path,isCurrent};
   if(action==='share')await attachments.share(attachment,options);
   else await attachments.open(attachment,{...options,showMenu:true});
  }catch(error){
   if(isCurrent()){
    if(action!=='share')this.setData({error:error.message});
    wx.showToast({title:error.message,icon:'none'});
   }
  }finally{this.openingAttachment=false;}
 },
 async recognizeEvidence(file,retry=false){
  if(file.evidencePolling)return;file.evidencePolling=true;const epoch=api.epoch();
  const active=()=>!this.closed && epoch===api.epoch() && !this.pending && this.data.items.some(r=>r.attachments.includes(file));
  const appended=this.data.batchId && this.localFiles?.some(local=>local.uploadedId===file.id);
  if(retry){file.manualEntry=false;this.manualOffers?.delete(file.id);}
  try{
   const url='/reimbursements/uploads/'+file.id+'/evidence';
   const reuseStationResult=file.from_invoice_station && !retry;
   let state=reuseStationResult?await api.request(url):await api.request(url,'POST',{retry});
   let polls=0;
   while(active() && ['queued','processing'].includes(state.status)){if(++polls>600)throw Error('识别仍在处理中，请稍后重试查询');file.evidence_status=state.status;file.evidence_result=state.result;this.refreshAttachments();await new Promise(resolve=>setTimeout(resolve,2500));if(!active())return;state=await api.request(url);}
   if(!active())return;file.evidence_status=state.status;file.evidence_result=state.result;file.recognitionError=state.status==='failed'?'识别失败，请重试或手工补录':'';
   file.evidenceLoaded=true;if(reuseStationResult || state.status==='reviewed'){this.refreshAttachments();return;}
   if(this.data.items.some(r=>r.attachments.includes(file) && !r.evidence_source && (r.amount || r.description))){file.recognitionError='此附件已有手工费用，请核对识别结果后手工补录';this.refreshAttachments();return;}
   for(const candidate of state.result?.items||[]){
    if(!oa.cents(candidate.amount)||!candidate.description?.trim())continue;
    if(this.data.items.some(r=>r.evidence_source?.upload_id===file.id && r.evidence_source?.candidate_id===candidate.id))continue;
    if(candidate.number && this.data.items.some(r=>r.description.includes(candidate.number))){file.recognitionError='发现疑似重复凭证，请核对后手工处理';continue;}
    let row=this.data.items.find(r=>r.attachments.includes(file) && !r.amount && !r.description && !r.evidence_source);
    if(!row){
     if(this.data.items.length+(this.data.pendingUploads?.length||0)>=maxBatchExpenses){file.recognitionError=batchLimitMessage;break;}
     row=emptyItem();row.attachments=[file];this.data.items.push(row);
    }
    Object.assign(row,metadata(candidate));row.amount=candidate.amount;row.invoice_date=candidate.invoice_date||'';row.description=(candidate.description+'\n来源：'+file.name+'，第 '+candidate.page+' 页 '+(candidate.region||'')).slice(0,500);row.evidence_source={upload_id:file.id,candidate_id:candidate.id};
   }
   this.setData({items:this.data.items,total:oa.money(this.data.items.reduce((n,r)=>n+(oa.cents(r.amount)||0),0))});
  }catch(error){
   if(active()){file.recognitionError='识别未完成，请手动补录或重试';file.evidence_status='failed';this.refreshAttachments();}
  }finally{
   file.evidencePolling=false;file.evidenceLoaded=true;
   if(appended && active() && file.evidence_status!=='reviewed')this.offerManualExpense(file);
  }
 },
 offerManualExpense(file){
  const row=this.data.items.find(item=>item.attachments.includes(file));
  if(!row || row.attachments.length!==1 || row.amount || row.description || row.evidence_source)return;
  const issues=file.evidence_result?.issues||[];
  if(file.recognitionError?.includes('重复凭证') || issues.some(issue=>/已有相同文件|重复凭证/.test(issue.message)))return;
  file.manualEntry=true;
  if(this.data.expenseEditor?.key===row.key){
   this.setData({'expenseEditor.manualUploadId':file.id});
  }else{
   this.manualOffers=this.manualOffers||new Set();
   this.manualOffers.add(file.id);
  }
  this.refreshAttachments();this.showNextManualExpense();
 },
 retryEvidence(e){const card=this.data.attachmentCards[Number(e.currentTarget.dataset.index)];if(!card?.id){const local=this.localFiles?.find(f=>f.localKey===card?.key);if(local){this.localFiles=this.localFiles.filter(f=>f!==local);this.uploadAttachments([local]);}return;}const file=this.data.items.flatMap(r=>r.attachments).find(f=>f.id===card.id);if(file)this.recognizeEvidence(file,true);},
 associateEvidence(e){
  const card=this.data.attachmentCards[Number(e.currentTarget.dataset.index)];
  if(!card?.id||this.pending||this.data.busy)return;
  const targets=this.data.items.filter(row=>row.attachments.length<10&&!row.attachments.some(file=>file.id===card.id)&&oa.cents(row.amount)&&row.description);
  if(!targets.length){this.setData({error:'请先填写另一项费用，再关联此补充凭证'});return;}
  const sourceKey=e.currentTarget.dataset.source;
  const options=targets.map(row=>({key:row.key,label:oa.shortDescription(row.description)+' ¥'+row.amount}));
  if(targets.length>6){this.setData({association:{fileId:card.id,sourceKey,options}});return;}
  wx.showActionSheet({itemList:options.map(item=>item.label),success:choice=>this.confirmAssociation(card.id,targets[choice.tapIndex],sourceKey)});
 },
 selectAssociation(e){
  const association=this.data.association;
  if(!association)return;
  const key=e.currentTarget.dataset.key;
  this.setData({association:null});
  this.confirmAssociation(association.fileId,this.data.items.find(row=>row.key===key),association.sourceKey);
 },
 closeAssociation(){this.setData({association:null});},
 confirmAssociation(id,target,sourceKey){
  if(!target)return;
  const epoch=api.epoch(),active=()=>!this.closed&&epoch===api.epoch()&&!this.pending&&this.data.items.includes(target);
  wx.showModal({title:'关联为补充凭证',content:sourceKey?'此原件将并入所选费用，这笔费用的金额不再重复计入。':'原件将移到所选费用。由这个原件生成的费用行会移除，保留手工费用。',success:async choice=>{
   if(!choice.confirm||!active())return;
   try{
    await api.request('/reimbursements/uploads/'+id+'/evidence/review','POST',{});
    if(!active())return;
    const file=this.data.items.flatMap(row=>row.attachments).find(file=>file.id===id);
    if(!file||target.attachments.some(file=>file.id===id)||target.attachments.length>=10)return;
    const items=this.data.items.filter(row=>{
     const generated=row.evidence_source?.upload_id===id;
     const selected=sourceKey && row.key===sourceKey && row.attachments[0]?.id===id;
     return row.attachments.length!==1 || row.failed?.length || !(generated || selected);
    });
    for(const row of items){
     row.attachments=row.attachments.filter(file=>file.id!==id);
     if(row.evidence_source?.upload_id===id)delete row.evidence_source;
    }
    file.evidence_status='reviewed';file.recognitionError='';file.manualEntry=false;target.attachments.push(file);
    this.setData({expenseEditor:null,items,total:oa.money(items.reduce((sum,row)=>sum+(oa.cents(row.amount)||0),0))});
    this.showNextManualExpense();
   }catch(error){if(active())this.setData({error:error.message});}
  }});
 },
 resolveEvidence(e){const card=this.data.attachmentCards[Number(e.currentTarget.dataset.index)];if(!card?.id)return;
  if(this.data.batchId && this.data.items.some(row=>row.attachments.some(f=>f.id===card.id)&&(!oa.cents(row.amount)||!row.description.trim()))){this.setData({error:'请先填写此原件对应的金额和费用说明'});return;}
  wx.showModal({title:'手工核对完成',content:'请确认此附件的所有费用已手工补录，或已作为现有费用的补充凭证。金额不会自动增加。',success:async r=>{if(!r.confirm)return;try{await this.flushDraft();await api.request('/reimbursements/uploads/'+card.id+'/evidence/review','POST',{});for(const row of this.data.items)for(const f of row.attachments)if(f.id===card.id){f.recognitionError='';f.evidence_status='reviewed';f.manualEntry=false;}this.setData({items:this.data.items,error:''});}catch(error){this.setData({error:error.message});}}});},
 choose(e){if(this.pending || this.data.uploading)return;const i=Number(e.currentTarget.dataset.i);wx.showActionSheet({itemList:['拍照或相册','聊天中的 PDF 文件','聊天中的图片'],success:r=>{if(r.tapIndex===0)wx.chooseMedia({count:1,mediaType:['image'],success:r=>{const f=r.tempFiles[0];this.upload(i,{path:f.tempFilePath,name:f.tempFilePath.split('/').pop(),size:f.size});}});else wx.chooseMessageFile({count:1,...(r.tapIndex===1?{type:'file',extension:['pdf']}:{type:'image'}),success:r=>this.upload(i,r.tempFiles[0])});}});},
 async upload(i,file){
  if(this.ready===false || this.data.uploading || this.data.busy || this.pending)return;
  if(file.size>100*1024*1024 || !/\.(pdf|jpe?g|png)$/i.test(file.name)){this.setData({error:'请选择 100 MB 以内的 PDF、JPG 或 PNG'});return;}
  const epoch=api.epoch();let row=this.data.items[i];if(!row)return;
  const retry=row.failed.some(f=>f.path===file.path);
  if(!retry && !this.data.batchId && row.attachments.length>=10){this.setData({error:'每项费用最多10份附件'});return;}
  if(this.data.batchId && !retry && (row.attachments.length || row.failed.length)){
   if(this.data.items.length>=maxBatchExpenses){this.setData({error:batchLimitMessage});return;}
   row=emptyItem();this.data.items.push(row);
  }
  try{await this.flushDraft();}catch(e){
   if(this.closed || epoch!==api.epoch() || !this.data.items.includes(row))return;
   if(this.data.batchId && this.batchEvidence && !retry)row.failed.push(file);
   this.setData({items:this.data.items,error:e.message});return;
  }
  if(this.closed || epoch!==api.epoch() || !this.data.items.includes(row))return;
  const started=Date.now();this.setData({items:this.data.items,uploading:true,error:''});
  try{if(!file.draftContext)file.draftContext={id:this.draftId,revision:this.draftRevision,operation:oa.uuid(),item:this.data.items.indexOf(row),payload:this.draftPayload()};const result=await api.upload('/reimbursements/uploads',file.path,file.draftContext?{draft_context:JSON.stringify(file.draftContext)}:{});if(this.closed || epoch!==api.epoch() || !this.data.items.includes(row))return;if(result.draft){this.setDraftRevision(result.draft);this.savedPayload=null;this.saveRequest=null;}
   console.info('reimbursement.upload_timing',{total_ms:Date.now()-started,...result.timing});
   row.attachments.push(result.file);row.failed=row.failed.filter(f=>f.path!==file.path);this.setData({items:this.data.items});
   if(this.data.batchId && !this.batchEvidence && this.localFiles?.some(f=>f.path===file.path)){const local=this.localFiles.find(f=>f.path===file.path);local.uploadedId=result.file.id;result.file.path=file.path;result.file.evidence_status='queued';this.recognizeEvidence(result.file);}else if(this.data.batchId && !this.batchEvidence && result.file.mime==='application/pdf')this.recognizeFile(result.file);
   return result.file;
  }catch(e){if(this.closed || epoch!==api.epoch() || !this.data.items.includes(row))return;if(!row.failed.some(f=>f.path===file.path))row.failed.push(file);this.setData({items:this.data.items,error:e.message});}
  finally{if(!this.closed && epoch===api.epoch()){this.setData({uploading:false});this.scheduleDraft();this.showNextManualExpense();}}
 },
 async recognizeFile(file){if(file.recognizing || this.pending || this.data.busy)return;const epoch=api.epoch();file.recognizing=true;file.recognitionError='';this.setData({items:this.data.items});try{const result=await api.request('/reimbursements/uploads/'+file.id+'/recognize','POST',{});if(this.closed || epoch!==api.epoch() || this.pending || this.data.busy || !this.data.items.some(r=>r.attachments.includes(file)))return;file.recognition=result;if(!Object.values(result.fields||{}).some(value=>value!==null && value!==undefined))file.recognitionError='未识别出可填写信息，请手动填写或重新识别。';this.invoiceReviews=(this.invoiceReviews||Promise.resolve()).then(()=>{const i=this.data.items.findIndex(row=>row.attachments.includes(file));if(this.closed || epoch!==api.epoch() || this.pending || this.data.busy || i<0)return;return this.applyInvoice({currentTarget:{dataset:{i,j:this.data.items[i].attachments.indexOf(file)}}});});file.recognitionLines=[['发票号码',result.fields.invoice_number],['发票代码',result.fields.invoice_code],['开票日期',result.fields.invoice_date],['购买方',result.fields.buyer],['销售方',result.fields.seller],['价税合计',result.fields.total_cents?oa.money(result.fields.total_cents)+' 元':null]].filter(p=>p[1]).map(p=>p[0]+'：'+p[1]);}catch(e){if(!this.closed && epoch===api.epoch() && !this.pending)file.recognitionError=e.message;}finally{if(!this.closed && epoch===api.epoch()){file.recognizing=false;this.setData({items:this.data.items});}}},
 recognize(e){const {i,j}=e.currentTarget.dataset;this.recognizeFile(this.data.items[i].attachments[j]);},
 applyInvoice(e){
  if(this.closed || this.pending || this.data.busy)return;
  const {i,j}=e.currentTarget.dataset,row=this.data.items[i],file=row.attachments[j],fields=file.recognition?.fields;
  if(!fields || !Object.values(fields).some(value=>value!==null && value!==undefined))return;
  const epoch=api.epoch(),previous={amount:row.amount,date:row.invoice_date||'',description:row.description};
  const amount=Number.isInteger(fields.total_cents) && fields.total_cents>0?oa.money(fields.total_cents):previous.amount;
  const date=oa.validInvoiceDate(fields.invoice_date)?fields.invoice_date:previous.date;
  const description=oa.invoiceDescription(previous.description,fields);
  if([...description].length>500){this.setData({error:'回填后费用说明超过 500 字，请先整理说明再重试。'});return;}
  if(this.reviewContext)return;
  return new Promise(resolve=>{
   this.reviewContext={row,file,epoch,previous,resolve};
   this.setData({invoiceReview:{amount,date,description,descriptionLines:description.split('\n'),name:file.name||'发票',previousAmount:previous.amount && previous.amount!==amount?previous.amount:'',previousDate:previous.date && previous.date!==date?previous.date:'',warnings:file.recognition.warnings||[]}});
  });
 },
 stopReviewTouch(){},
 cancelInvoiceReview(){const review=this.reviewContext;this.reviewContext=null;this.setData({invoiceReview:null});if(review)review.resolve();},
 confirmInvoiceReview(){
  const review=this.reviewContext,next=this.data.invoiceReview;if(!review || !next)return;
  const {row,file,epoch,previous}=review;
  if(!this.closed && !this.pending && !this.data.busy && epoch===api.epoch() && this.data.items.includes(row) && row.attachments.includes(file) && row.amount===previous.amount && (row.invoice_date||'')===previous.date && row.description===previous.description){
   row.amount=next.amount;row.invoice_date=next.date;row.description=next.description;
   if(this.data.expenseEditor?.key===row.key)this.closeExpense();
   this.setData({items:this.data.items,total:oa.money(this.data.items.reduce((sum,r)=>sum+(oa.cents(r.amount)||0),0))});
  }
  this.cancelInvoiceReview();
 },
 retry(e){const {i,j}=e.currentTarget.dataset;this.upload(i,this.data.items[i].failed[j]);},removeFile(e){if(this.pending || this.data.uploading || this.data.busy)return;const {i,j,failed}=e.currentTarget.dataset,items=this.data.items;const removed=items[i][failed?'failed':'attachments'].splice(j,1)[0];if(items[i].evidence_source?.upload_id===removed?.id)delete items[i].evidence_source;this.setData({items});},
 async submit(){if(this.batchEvidence || this.data.attachmentCards?.some(f=>f.red || ['queued','processing'].includes(f.state))){this.setData({error:'请等待识别完成，并处理红点附件后提交'});return;}if(this.epoch!==undefined && this.epoch!==api.epoch())return;if(this.ready===false || this.data.busy || this.data.uploading || !this.allowed)return;const d=this.data;const error=this.pending?'':submissionError(d);if(error){this.setData({error});return;}const epoch=api.epoch();this.setData({busy:true,error:''});try{if(!this.pending){await this.flushDraft();let subscribed=false;if(this.template){subscribed=await new Promise(resolve=>wx.requestSubscribeMessage({tmplIds:[this.template],success:r=>resolve(r[this.template]==='accept'),fail:()=>resolve(false)}));}if(this.closed || epoch!==api.epoch())return;this.pending={submission_key:this.key,...(this.data.batchId?{batch_review_confirmed:true}:{manual_submission:true}),...(this.draftRevision?{draft_id:this.draftId,draft_revision:this.draftRevision}:{}),title:d.title.trim(),note:d.note.trim(),type:d.types[d.typeIndex],items:d.items.map(i=>({description:i.description.trim(),amount:i.amount,...metadata(i),invoice_date:i.invoice_date||null,attachments:i.attachments.map(a=>a.id),...(i.evidence_source?{evidence_source:i.evidence_source}:{})})),cc:d.cc.map(Number),wechat_subscribed:subscribed,...(this.previous?{reimbursement_id:this.previous.reimbursement_id,expected_version:this.previous.number}:{})};}const result=await api.request('/reimbursements','POST',this.pending);if(this.closed || epoch!==api.epoch())return;this.ready=false;clearTimeout(this.draftTimer);wx.redirectTo({url:'/pages/reimbursements/detail?id='+result.record.id});}catch(e){if(this.closed || epoch!==api.epoch())return;if(e.status>=400 && e.status<500){this.pending=null;this.key=oa.uuid();}this.setData({error:e.message+(this.pending?'；再次提交将重试同一申请，填写内容暂时锁定。':'')});}finally{if(!this.closed && epoch===api.epoch())this.setData({busy:false});}}
});
