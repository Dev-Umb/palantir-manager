import { Head } from '@inertiajs/react';
import { ArrowLeft, Check, CheckCheck, FileText, Inbox, Mail, MessageCircle, RefreshCw, Send, Settings, X } from 'lucide-react';
import { useCallback, useEffect, useRef, useState } from 'react';
import Layout from '../../Components/Layout';

const channels = { chat: '在线咨询', rfq: '官网询价', email: '飞书来信' };
const labels = { all: '全部', unread: '未读', ...channels, closed: '已完成' };
const formatTime = (value) => value ? new Date(value).toLocaleString('zh-CN', { month: '2-digit', day: '2-digit', hour: '2-digit', minute: '2-digit', hour12: false }) : '尚未同步';
const sender = (item) => item.contact.name || item.contact.email || '访客';
const id = () => {
    const bytes = crypto.getRandomValues(new Uint8Array(16));
    bytes[6] = (bytes[6] & 15) | 64;
    bytes[8] = (bytes[8] & 63) | 128;
    return Array.from(bytes, (byte, index) => ([4,6,8,10].includes(index) ? '-' : '') + byte.toString(16).padStart(2, '0')).join('');
};

async function request(url, method = 'GET', data, signal) {
    const response = await fetch(url, {
        method, signal, cache: 'no-store', credentials: 'same-origin',
        headers: { Accept: 'application/json', 'Content-Type': 'application/json', 'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]')?.content || '' },
        body: data ? JSON.stringify(data) : undefined,
    });
    if (response.redirected || [401, 403, 419].includes(response.status)) {
        throw new Error('登录已过期或无管理员权限，请刷新页面。');
    }
    if (response.status === 429) throw new Error('操作频繁，请稍后再试。');
    if (!response.ok) throw new Error('操作未完成，请检查连接或刷新后重试。');
    return response.json();
}

function useRefresh(load, ms) {
    useEffect(() => {
        let pending = false;
        const controller = new AbortController();
        const refresh = async () => {
            if (pending || document.hidden || controller.signal.aborted) return;
            pending = true;
            try { await load(controller.signal); } finally { pending = false; }
        };
        refresh();
        const interval = setInterval(refresh, ms);
        document.addEventListener('visibilitychange', refresh);
        return () => {
            clearInterval(interval);
            document.removeEventListener('visibilitychange', refresh);
            controller.abort();
        };
    }, [load, ms]);
}

function MailSettings({ mailbox, base, refresh }) {
    const [open, setOpen] = useState(false);
    const [busy, setBusy] = useState(false);
    const [status, setStatus] = useState('');
    const connect = async (event) => {
        event.preventDefault();
        const input = event.currentTarget.elements.password;
        const password = input.value;
        input.value = '';
        setBusy(true);
        setStatus('正在核验飞书收发服务…');
        try {
            await request(base + '/mailbox/connect', 'POST', { password });
            setStatus('已加密保存，正在同步来信…');
            await sync();
        } catch {
            setStatus('连接失败，请核对专用密码及飞书 IMAP/SMTP 设置。已保存的连接保持不变。');
        } finally { setBusy(false); }
    };
    const sync = async () => {
        setBusy(true);
        setStatus('正在同步…');
        try {
            const result = await request(base + '/mailbox/sync', 'POST', {});
            setStatus(`已同步，新增 ${result.imported} 封来信`);
            refresh();
        } catch {
            setStatus('同步未完成，请检查飞书连接或稍后重试。');
        } finally { setBusy(false); }
    };
    return <div className="wi-mail">
        {mailbox.connected && <button onClick={sync} disabled={busy}><RefreshCw size={15} />同步邮件</button>}
        <button onClick={() => setOpen(!open)} aria-expanded={open}><Settings size={15} />邮箱设置</button>
        {open && <div className="wi-panel">
            <div><strong>飞书公共邮箱</strong><button aria-label="关闭邮箱设置" onClick={() => setOpen(false)}><X size={16} /></button></div>
            <b>{mailbox.address}</b>
            <p>{mailbox.connected ? (mailbox.failed ? '最近一次同步未完成' : mailbox.verified ? '已验证收发' : '已连接，待收发验证') : '尚未连接'} · {formatTime(mailbox.synced_at)}</p>
            <form onSubmit={connect}>
                <label>IMAP/SMTP 专用密码<input name="password" type="password" autoComplete="new-password" required maxLength={256} /></label>
                <p>仅接入此公共邮箱。验证通过后加密保存，原邮件和附件留在飞书。</p>
                <button disabled={busy} className="wi-primary">{mailbox.connected ? '验证并更新' : '验证并连接'}</button>
            </form>
        </div>}
        {status && <small role="status">{status}</small>}
    </div>;
}

function Conversation({ url, back, refresh }) {
    const [thread, setThread] = useState(null);
    const [text, setText] = useState('');
    const [busy, setBusy] = useState(false);
    const [error, setError] = useState('');
    const [older, setOlder] = useState([]);
    const [atStart, setAtStart] = useState(false);
    const [offline, setOffline] = useState('');
    const [sendingMail, setSendingMail] = useState(false);
    const scroll = useRef(null);
    const updated = useRef(0);
    const retry = useRef(null);
    const read = useRef(null);
    const load = useCallback(async (signal) => {
        const revision = updated.current;
        try {
            const data = await request(url, 'GET', undefined, signal);
            if (signal.aborted || revision !== updated.current) return;
            setThread(data);
            setOffline('');
            const through = data.messages[data.messages.length-1]?.id;
            if (data.unread && through && read.current !== through) {
                await request(url + '/read', 'POST', { through }, signal);
                if (!signal.aborted) { read.current = through; refresh(); }
            }
        } catch (e) {
            if (!signal.aborted) {
                setOffline(e.message);
                if (e.message.includes('权限')) setThread(null);
            }
        }
    }, [url, refresh]);
    useRefresh(load, 4000);
    const latest = thread?.messages[thread.messages.length-1]?.id;
    useEffect(() => {
        if (scroll.current && !older.length) scroll.current.scrollTop = scroll.current.scrollHeight;
    }, [latest, older.length]);
    if (!thread) return <div className="wi-empty"><button onClick={back}>返回列表</button>{offline || '正在读取对话…'}</div>;
    const mail = thread.channel === 'email';
    const contact = thread.contact;
    const history = async () => {
        setBusy(true);
        try {
            const data = await request(url + '?before=' + (older[0]?.id || thread.messages[0].id));
            setOlder((old) => [...data.messages, ...old]);
            setAtStart(!data.has_more);
        } catch (e) { setError(e.message); } finally { setBusy(false); }
    };
    const toggle = async () => {
        setBusy(true);
        setError('');
        try {
            const result = await request(url, 'PATCH', { closed: !thread.closed });
            updated.current++;
            setThread(result);
            refresh();
        } catch (e) { setError(e.message); } finally { setBusy(false); }
    };
    const send = async (event) => {
        event.preventDefault();
        if (!text.trim() || busy) return;
        if (mail && !sendingMail) { setSendingMail(true); return; }
        setBusy(true);
        setError('');
        if (!retry.current || retry.current.message !== text.trim()) {
            retry.current = { request_id: id(), message: text.trim(), channel: mail ? 'email' : 'online' };
        }
        try {
            const result = await request(url + '/reply', 'POST', retry.current);
            updated.current++;
            setThread(result.thread);
            setSendingMail(false);
            if (result.delivery === 'failed' || result.delivery === 'pending') {
                setError('未确认送达。请先在飞书核对，避免重复发送。');
            } else {
                setText('');
            }
            retry.current = null;
            refresh();
        } catch (e) { setError(e.message); } finally { setBusy(false); }
    };
    const extra = [contact.company, contact.destination, contact.project, thread.language, thread.source].filter(Boolean);
    return <article className="wi-detail">
        <div className="wi-header">
            <button onClick={back} className="wi-back" aria-label="返回咨询列表"><ArrowLeft size={18} /></button>
            <div><span>{channels[thread.channel]} · {thread.reference}</span><h2>{thread.subject}</h2></div>
            <button onClick={toggle} disabled={busy}><Check size={15}/>{thread.closed ? '重新打开' : '标记完成'}</button>
        </div>
        <div className="wi-meta">
            <strong>{sender(thread)}</strong>
            {contact.name && contact.email && <span>{contact.email}</span>}
            {extra.map((value, i) => <span key={i}>{value}</span>)}
            {contact.sent_at && <span>来信时间 {formatTime(contact.sent_at)}</span>}
        </div>
        <div className="wi-log" ref={scroll} aria-label="消息记录">
            {thread.has_more && !atStart && <button onClick={history} disabled={busy}>查看更早的消息</button>}
            {[...older, ...thread.messages].filter((m,i,items)=>items.findIndex(a=>a.id===m.id)===i).map(item=><div className={'wi-line '+(item.sender==='admin'?'wi-mine':'')} key={item.id}>
                <small>{item.sender === 'admin' ? item.author || '管理员' : sender(thread)}　{formatTime(item.time)}</small>
                <p>{item.body}</p>
                {!!item.attachments?.length && <div>附件请在飞书查看{item.attachments.map((name,i)=><span key={i}><FileText size={14}/>{name}</span>)}</div>}
                {item.sender==='admin' && <small className={item.delivery==='failed'?'wi-danger':''}>{{ online:'已发至网页',sent:'飞书已接收发送请求',failed:'未确认送达',pending:'发送状态待确认' }[item.delivery]}</small>}
            </div>)}
        </div>
        {(error || offline) && <div role="alert" className="wi-danger">{error || offline}</div>}
        {thread.closed || thread.expired || (mail && !contact.email) ?
            <div className="wi-note">{thread.closed ? '已完成。重新打开后可以继续回复。' : thread.expired ? '访客会话已过期，请通过客户留下的邮箱联系。' : '未识别发件人，请在飞书查看原件。'}</div> :
            <form className="wi-compose" onSubmit={send}>
                <textarea aria-label="回复内容" value={text} maxLength={4000} disabled={busy}
                    placeholder={mail ? '撰写邮件回复' : '输入消息，访客可在原网页查看'}
                    onChange={e=>{setText(e.target.value);setSendingMail(false);}} />
                <div><small>{mail ? '收件人 '+contact.email : '仅发送至当前网页会话'}</small>
                    {sendingMail && <button type="button" onClick={()=>setSendingMail(false)}>取消</button>}
                    <button className="wi-primary" disabled={busy || !text.trim()}><Send size={15}/>{busy ? '处理中…' : mail ? (sendingMail ? '确认发送邮件' : '回复邮件') : '发送回复'}</button>
                </div>
            </form>}
    </article>;
}

export default function WebsiteInquiries({ base }) {
    const [filter, setFilter] = useState('all');
    const [page, setPage] = useState(1);
    const [data, setData] = useState(null);
    const [selected, setSelected] = useState(null);
    const [error, setError] = useState('');
    const [epoch, setEpoch] = useState(0);
    const [reference, setReference] = useState('');
    const refresh = useCallback(() => setEpoch(n=>n+1),[]);
    const load = useCallback(async (signal) => {
        try {
            const response = await request(base+'/threads?'+new URLSearchParams({ filter, page, reference }), 'GET', undefined, signal);
            if (!signal.aborted) { setData(response); setError(''); }
        } catch(e) {
            if (signal.aborted) return;
            if (e.message.includes('权限')) { setData(null); setSelected(null); }
            setError(e.message);
        }
    },[base, filter, page, reference, epoch]);
    useRefresh(load, 7000);
    const change = (key, query = '')=>{setSelected(null);setFilter(key);setPage(1);setReference(query);setData(null);};
    return <Layout title="官网咨询" eyebrow="海外业务" hideHeader>
        <Head title="官网咨询" />
        <div className={'wi '+(selected?'wi-selected':'')}>
            <div className="wi-top"><div><h1>官网咨询</h1><span>{data ? (data.unread ? data.unread+' 条未读' : '暂无未读') : '加载中'}</span></div>
                {data?.mailbox && <MailSettings mailbox={data.mailbox} base={base} refresh={refresh}/>}
            </div>
            {error && <div className="wi-danger" role="alert">{error}</div>}
            {data?.mailbox?.failed && <div className="wi-danger">上次邮件同步未完成，网页咨询正常可用。</div>}
            <div className="wi-frame"><section className="wi-list">
                <div className="wi-filters">{Object.entries(labels).map(([key,label])=>
                    <button key={key} aria-pressed={filter===key} onClick={()=>change(key)}>{label}</button>)}</div>
                <form className="wi-find" onSubmit={e=>{e.preventDefault();change('all',e.currentTarget.elements.ref.value.trim());}}>
                    <input name="ref" aria-label="咨询编号" placeholder="按 XYC 编号查找" maxLength={24} pattern="[A-Za-z0-9\-]*"/>
                    <button>查找</button>
                    {reference && <button type="button" onClick={e=>{e.currentTarget.form.reset();change('all');}}>清除</button>}
                </form>
                <div className="wi-rows">
                    {data?.threads.map(item=>{
                        const Icon = item.channel==='email'? Mail:item.channel==='rfq'? FileText:MessageCircle;
                        return <button key={item.id} className="wi-row" aria-pressed={item.id===selected} onClick={()=>setSelected(item.id)}>
                            <span><Icon size={14}/>{channels[item.channel]} {item.unread && <b>未读</b>}{item.closed && <CheckCheck size={15} aria-label="已完成"/>}<time>{formatTime(item.time)}</time></span>
                            <strong>{sender(item)}</strong><span>{item.subject}</span>
                        </button>;
                    })}
                    {!data?.threads?.length && <div className="wi-empty"><Inbox size={28}/>{error || (data ? '暂无匹配的咨询' : '正在加载…')}</div>}
                </div>
                {(page>1 || data?.has_more) && <div className="wi-pages"><button disabled={page===1} onClick={()=>setPage(page-1)}>上一页</button>{page}<button disabled={!data?.has_more} onClick={()=>setPage(page+1)}>下一页</button></div>}
            </section>
            {selected ? <Conversation key={selected} url={base+'/threads/'+selected} refresh={refresh} back={()=>setSelected(null)} /> :
                <div className="wi-empty wi-start"><MessageCircle size={38}/><strong>选择一条咨询</strong><span>在这里回复网站访客或查看飞书来信</span></div>}
            </div>
        </div>
    </Layout>;
}
