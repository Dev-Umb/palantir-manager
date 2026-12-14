const api = require('../../services/api');
const endpoint = '/miniapp/approval-sms';

Component({
  properties: { manage: Boolean },
  data: { visible: false, available: false, phone: null, busy: false },
  lifetimes: {
    attached() {
      this.release = api.onClear(() => this.reset());
      this.load();
    },
    detached() { this.release?.(); this.sequence++; }
  },
  pageLifetimes: { show() { this.load(); } },
  methods: {
    reset() {
      this.sequence = (this.sequence || 0) + 1;
      this.setData({ visible: false, phone: null, busy: false });
    },
    async load() {
      if (this.data.busy) return;
      this.reset();
      if (!api.user()) return;
      const sequence = this.sequence;
      try {
        const state = await api.request(endpoint);
        if (sequence === this.sequence) this.display(state);
      } catch (_) { /* 授权状态获取失败不影响报销办理 */ }
    },
    display({available, prompt, phone, types = []}) {
      const visible = this.data.manage ? !!(available || phone) : available && prompt;
      this.setData({visible, available, phone, reminders:types.join('、')});
    },
    authorize(event) {
      const code = event.detail.code;
      if (code) return this.save('enable', code);
      if (!this.data.manage) return this.skip();
    },
    skip() { return this.save('skip'); },
    disable() { return this.save('disable'); },
    async save(action, code) {
      if (this.data.busy || !this.data.visible) return;
      const sequence = this.sequence;
      this.setData({busy: true});
      try {
        const result = await api.request(endpoint, 'POST', code ? {action, code} : {action});
        if (sequence !== this.sequence) return;
        this.display(result);
        if (action !== 'skip') wx.showToast({title: result.phone ? '已开启审批短信' : '已关闭审批短信', icon:'none'});
      } catch (error) {
        if (sequence !== this.sequence) return;
        if (action === 'skip') this.setData({visible:false});
        else wx.showToast({title: error.message || '操作失败，请重试', icon:'none'});
      } finally {
        if (sequence === this.sequence) this.setData({busy:false});
      }
    }
  }
});
