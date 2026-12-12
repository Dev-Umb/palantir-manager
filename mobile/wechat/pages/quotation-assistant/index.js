const api = require('../../services/api');
const attachments = require('../../services/attachments');
const u = require('../../utils/page');
const root = '/miniapp/quotation-assistant/sessions';
const empty = {
  enabled: false, sessionId: '', title: '', messages: [], input: '', answers: {}, answerInputs: {}, card: null,
  plan: null, busy: false, running: false, error: '', edit: null,
  history: [], historyPage: 0, historyMore: false, historyOpen: false, anchor: ''
};

function uuid() {
  return 'xxxxxxxx-xxxx-4xxx-yxxx-xxxxxxxxxxxx'.replace(/[xy]/g, c => {
    const r = Math.floor(Math.random() * 16);
    return (c === 'x' ? r : (r & 3 | 8)).toString(16);
  });
}

function present(card) {
  if (card.type === 'file_upload' || card.type === 'excel_result') {
    return {...card, kb: (card.size_bytes / 1024).toFixed(1), extension: card.name.split('.').pop().toUpperCase()};
  }
  if (card.type === 'fill_plan_preview') return {...card, target_labels:(card.target_labels || []).join('；')};
  if (card.type === 'template_blueprint') return {...card, highlights: card.highlights.join('、')};
  if (card.type === 'web_search_evidence') {
    const references = [];
    for (const item of card.items) {
      const status = item.confirmed ? '已确认' : '待确认';
      if (item.base) {
        references.push({title: item.base + ' / ' + item.quote, url: item.source_url,
          source: item.available ? item.source_name + ' · ' + item.as_of_date : item.limitations.join(' '),
          value: item.available ? '1 ' + item.base + ' = ' + item.rate + ' ' + item.quote : '请手填', status});
      } else if (!item.candidates.length) {
        references.push({title: item.item_name, value:'请手填', source:item.limitations.join(' '), status});
      } else {
        for (const [index, ref] of item.candidates.entries()) {
          references.push({title: ref.item_name, url: ref.source_url, status: index ? '其他来源' : status,
            value: ref.price_range.join('–') + ' 元/' + ref.unit,
            source: ref.source_title + ' · ' + ref.retrieved_at.slice(0, 10) + ' · ' + ref.conversion_note +
              (!index && ref.suggested_price ? ' · 建议 ¥' + ref.suggested_price : '')});
        }
      }
    }
    return {...card, references};
  }
  return card;
}

Page({
  data: {...empty},
  onLoad() {
    this.epoch = api.epoch();
    this.release = api.onClear(() => {
      clearTimeout(this.timer);
      this.pending = null;
      this.setData({...empty, error: '请先登录'});
    });
  },
  onShow() {
    this.hidden = false;
    if (!u.requireLogin() || this.data.busy || this.choosing) return;
    return this.act(async () => {
      await api.session();
      if (!this.current()) return;
      if (!api.excelQuotationEnabled()) {
        this.setData({...empty, error:'当前账号无法使用报价单助手'});
        return;
      }
      this.setData({enabled:true});
      if (this.data.sessionId && !this.data.edit && !this.data.historyOpen) this.apply(await api.request(this.path()));
    });
  },
  onHide() { this.hidden = true; clearTimeout(this.timer); },
  onUnload() { this.onHide(); this.disposed = true; this.release?.(); },
  current() { return !this.disposed && this.epoch === api.epoch(); },
  path(suffix = '') { return root + '/' + this.data.sessionId + suffix; },
  async act(action) {
    if (!this.current() || this.data.busy) return;
    this.setData({busy: true, error: ''});
    try {
      await action();
    } catch (error) {
      if (!this.current()) return;
      if ([403,404].includes(error.status)) {
        clearTimeout(this.timer);
        this.setData({...empty,error:error.message});
        return;
      }
      if (error.status === 409 && this.data.sessionId) {
        try { this.apply(await api.request(this.path())); } catch (_) {}
      }
      if (this.current()) this.setData({error: error.message || '请求失败，请重试'});
    } finally {
      if (this.current()) {
        this.setData({busy: false});
        this.schedule();
      }
    }
  },
  schedule() {
    clearTimeout(this.timer);
    if (!this.hidden && !this.data.historyOpen && this.data.running) this.timer = setTimeout(() => this.refresh(), 2000);
  },
  apply(snapshot) {
    if (!this.current()) return;
    const running = ['queued', 'running'].includes(snapshot.active_run_status);
    const card = snapshot.parameter_ledger?.clarification_card || null;
    const plan = snapshot.fill_plan;
    const sameCard = card && snapshot.id === this.data.sessionId && card.id === this.data.card?.id;
    const answers = sameCard ? this.data.answers : {};
    const answerInputs = sameCard ? this.data.answerInputs : {};
    if (card && !sameCard) {
      for (const q of card.questions) {
        // Financial references require an explicit choice.
        const needsChoice = q.options.length > 1 && q.options.some(o => ['core_fx', 'web', 'blank'].includes(o.value));
        answers[q.key] = needsChoice ? '' : q.options[0].value;
      }
    }
    const messages = snapshot.messages.map(m => ({id:m.id, role:m.role, content:m.content, status:m.status,
      cards:(m.cards || []).map(c => c.type === 'clarification_card' && !running && card?.id === c.id
        ? {...card,active:true} : present(c))}));
    this.setData({sessionId:snapshot.id, title:snapshot.template_file_id ? snapshot.title : '',
      messages, running, answers, answerInputs, card, edit:null, historyOpen:false, error:snapshot.active_run_error || '',
      plan:plan ? {version:plan.plan_version, rows:plan.calculated_rows, fx:plan.fx_rate, mode:plan.target_columns} : null,
      anchor:messages.length ? 'm' + messages[messages.length - 1].id : ''});
  },
  refresh() { return this.act(async () => this.apply(await api.request(this.path()))); },
  newQuote() {
    if (this.data.busy || this.choosing) return;
    clearTimeout(this.timer);
    this.pending = null;
    this.setData({...empty,enabled:this.data.enabled});
  },
  history() { return this.fetchHistory(1); },
  more() { if (this.data.historyMore) return this.fetchHistory(this.data.historyPage + 1); },
  fetchHistory(page) {
    return this.act(async () => {
      const list = await api.request(root + '?page=' + page);
      if (this.current()) this.setData({historyOpen:true, historyPage:page, historyMore:page < list.last_page,
        history:[...(page === 1 ? [] : this.data.history), ...list.data]});
    });
  },
  restore(e) {
    const id = e.currentTarget.dataset.id;
    return this.act(async () => {
      const snapshot = await api.request(root + '/' + id);
      if (!this.current()) return;
      this.pending = null;
      this.setData({input:''});
      this.apply(snapshot);
    });
  },
  choose() {
    if (this.data.busy || this.data.running || this.choosing) return;
    this.choosing = true;
    wx.chooseMessageFile({count:1, type:'file', extension:['xlsx','xls'],
      success:r => {
        this.choosing = false;
        return this.upload(r.tempFiles[0]);
      }, fail:err => {
        this.choosing = false;
        if (this.current() && !/cancel/i.test(err.errMsg)) this.setData({error:'无法选择模板，请重试'});
      }});
  },
  upload(file) {
    return this.act(async () => {
      if (!/\.(xlsx|xls)$/i.test(file.name) || file.size > 20 * 1024 * 1024) throw Error('请选择 20 MB 以内的 .xlsx 或 .xls 文件');
      const session = await api.request(root,'POST',{});
      if (!this.current()) return;
      const snapshot = await api.upload(root + '/' + session.id + '/template',file.path,{original_name:file.name});
      this.pending = null;
      this.apply(snapshot);
    });
  },
  type(e) { this.setData({input:e.detail.value}); },
  send() {
    const content = this.data.input.trim();
    if (content) return this.submit({content});
  },
  select(e) {
    const {key,value} = e.currentTarget.dataset;
    this.setData({answers:{...this.data.answers, [key]:value},error:''});
  },
  answerInput(e) {
    const {key,field,suggestion} = e.currentTarget.dataset;
    const {answerInputs} = this.data;
    const value = String(suggestion ?? e.detail.value);
    this.setData({answerInputs:{...answerInputs,[key]:{...answerInputs[key],[field]:value}},error:''});
  },
  confirm() {
    const {card,answers,answerInputs} = this.data;
    if (!card || this.data.running) return;
    const inputs = {};
    for (const q of card.questions) {
      const option = q.options.find(o => o.value === answers[q.key]);
      if (!option) return this.setData({error:'请点选每一题，确认汇率和网价'});
      const values = {};
      for (const field of option.fields || []) {
        const value = (answerInputs[q.key]?.[field.key] || '').trim();
        if (!value) {
          if (field.required) return this.setData({error:'请填写' + field.label});
          continue;
        }
        if (field.input_type === 'digit' && (!/^\d{1,12}(?:\.\d{1,8})?$/.test(value) || Number(value) <= 0)) {
          return this.setData({error:field.label + '请输入大于 0 的数值，整数最多 12 位，小数最多 8 位'});
        }
        if (field.input_type === 'text' && Array.from(value).length > 2000) {
          return this.setData({error:field.label + '不能超过 2000 字'});
        }
        values[field.key] = value;
      }
      if (Object.keys(values).length) inputs[q.key] = values;
      else if (q.key === 'remaining' && option.value === 'custom_prices') {
        return this.setData({error:'请至少填写一项单价，未填行将留空'});
      }
    }
    return this.submit({card_id:card.id,answers,inputs});
  },
  submit(payload) {
    if (this.data.running || !this.data.title) return;
    return this.act(async () => {
      const key = JSON.stringify(payload);
      if (this.pending?.key !== key) this.pending = {key,id:uuid()};
      await api.request(this.path('/messages'),'POST',{...payload,client_request_id:this.pending.id});
      if (!this.current()) return;
      this.pending = null;
      this.setData({running:true, ...(payload.content ? {input:''} : {})});
      this.apply(await api.request(this.path()));
    });
  },
  editRow(e) {
    if (e.currentTarget.dataset.version !== this.data.plan?.version) return;
    const row = this.data.plan?.rows[e.currentTarget.dataset.index];
    if (row) this.setData({edit:{...row, kind:'row'},error:''});
  },
  editFx() {
    const plan = this.data.plan;
    if (plan) this.setData({edit:{kind:'fx',fx_rate:plan.fx || '',target_columns:plan.mode},error:''});
  },
  field(e) { this.setData({edit:{...this.data.edit,[e.currentTarget.dataset.key]:e.detail.value}}); },
  mode(e) { this.setData({edit:{...this.data.edit,target_columns:e.currentTarget.dataset.mode}}); },
  close() { this.setData({edit:null,historyOpen:false}); this.schedule(); },
  save() {
    const {edit,plan} = this.data;
    if (!edit || !plan) return;
    const patch = edit.kind === 'row'
      ? {sheet:edit.sheet,row:edit.row,unit_price_cny:edit.unit_price_cny,qty:edit.qty}
      : {target_columns:edit.target_columns,...(edit.fx_rate ? {fx_rate:edit.fx_rate} : {})};
    for (const key of ['unit_price_cny','qty','fx_rate']) {
      if (key in patch && !(Number(patch[key]) > 0)) return this.setData({error:'请输入大于 0 的数值'});
    }
    return this.act(async () => this.apply(await api.request(this.path('/fill-plan'),'PATCH',{plan_version:plan.version,...patch})));
  },
  generate() {
    if (!this.data.plan || this.data.running) return;
    return this.act(async () => this.apply(await api.request(this.path('/generate'),'POST',{plan_version:this.data.plan.version})));
  },
  review() {
    const current = this.data.messages.find(m => m.cards.some(c => c.type === 'fill_plan_preview' && c.plan_version === this.data.plan?.version));
    if (current) this.setData({anchor:'m' + current.id});
  },
  copySource(e) { if (e.currentTarget.dataset.url) wx.setClipboardData({data:e.currentTarget.dataset.url}); },
  result(e) { return this.data.messages.find(m => m.id === e.currentTarget.dataset.id).cards[0]; },
  preview(e) {
    return this.act(() => attachments.open(this.result(e),{fileType:'xlsx',showMenu:true}));
  },
  share(e) {
    return this.act(async () => {
      const file = this.result(e);
      const fallback = async () => {
        await attachments.open(file,{fileType:'xlsx',showMenu:true});
        wx.showToast({title:'请点击右上角 ⋯ 转发给客户',icon:'none'});
      };
      if (typeof wx.shareFileMessage !== 'function' || (wx.canIUse && !wx.canIUse('shareFileMessage'))) return fallback();
      const filePath = await attachments.downloadToLocal(file);
      if (!this.current()) return;
      await new Promise((resolve,reject) => wx.shareFileMessage({filePath,fileName:file.name,success:resolve,
        fail:err => /cancel/i.test(err.errMsg) ? resolve() : reject(err)})).catch(fallback);
    });
  }
});
