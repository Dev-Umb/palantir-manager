// @vitest-environment jsdom
import React from 'react';
import { cleanup, fireEvent, render, screen, waitFor } from '@testing-library/react';
import { afterEach, describe, expect, it, vi } from 'vitest';
import WebsiteInquiries from './Index';

vi.mock('@inertiajs/react', () => ({ Head: () => null }));
vi.mock('../../Components/Layout', () => ({ default: ({children})=><main>{children}</main> }));

const base='/admin/website-inquiries';
const item={ id:12, channel:'chat', reference:'XYC-EXAMPLE', subject:'Pier caps', contact:{name:'Buyer',email:'buyer@example.org'}, unread:true, time:'2026-12-15T01:00:00Z' };
const mailbox={address:'sales@en.xygmb.com',connected:false};
function server(kind='chat', status=mailbox) {
    const entry={...item,channel:kind};
    const messages=[{id:1,sender:'visitor',body:'<script>foreign()</script>',time:item.time,attachments:['A.pdf']}];
    const fetch=vi.fn(async (url, options)=>{
        const data=options.body && JSON.parse(options.body);
        let result={ok:true};
        if(url.includes('threads?')) result={threads:[entry],unread:1,mailbox:status};
        else if (url.endsWith('/mailbox/sync')) result={ok:true,imported:0};
        else if (url.endsWith('/12/reply')) result={delivery:'online',thread:{...entry,messages:[...messages,{id:2,body:data.message,sender:'admin',delivery:'online'}]}};
        else if (url.endsWith('/12')) result={...entry,messages,closed:data?.closed};
        return {ok:true,status:200,json:async()=>result};
    });
    vi.stubGlobal('fetch',fetch);
    return fetch;
}
afterEach(()=>{cleanup();vi.unstubAllGlobals();});

describe('website inbox',()=>{
    it('shows escaped messages and can read, answer, and close a conversation',async()=>{
        const fetch=server();
        render(<WebsiteInquiries base={base}/>);
        fireEvent.click(await screen.findByText('Pier caps'));
        expect(await screen.findByText('<script>foreign()</script>')).toBeTruthy();
        expect(document.querySelector('script')).toBeNull();
        expect(screen.getByText('A.pdf')).toBeTruthy();
        await waitFor(()=>expect(fetch.mock.calls.some(([url])=>url.endsWith('/12/read'))).toBe(true));
        fireEvent.change(screen.getByLabelText('回复内容'),{target:{value:'Please send drawings'}});
        fireEvent.click(screen.getByText('发送回复'));
        expect(await screen.findByText('Please send drawings')).toBeTruthy();
        fireEvent.click(screen.getByText('标记完成'));
        expect(await screen.findByText('重新打开')).toBeTruthy();
        expect(screen.queryByLabelText('回复内容')).toBeNull();
    });
    it('requires a separate email confirmation and never accepts a custom recipient',async()=>{
        const fetch=server('email');
        render(<WebsiteInquiries base={base}/>);
        fireEvent.click(await screen.findByText('Pier caps'));
        fireEvent.change(await screen.findByLabelText('回复内容'),{target:{value:'Thanks'}});
        fireEvent.click(screen.getByText('回复邮件'));
        expect(fetch.mock.calls.filter(([url])=>url.endsWith('/reply'))).toHaveLength(0);
        expect(screen.getByText('收件人 buyer@example.org')).toBeTruthy();
        fireEvent.click(screen.getByText('确认发送邮件'));
        await screen.findByText('Thanks');
        const [,options]=fetch.mock.calls.find(([url])=>url.endsWith('/reply'));
        const payload=JSON.parse(options.body);
        expect(payload.channel).toBe('email');
        expect(payload.to).toBeUndefined();
    });
    it('keeps the mailbox status and manual sync without any credential inputs',async()=>{
        const fetch=server('email',{...mailbox,connected:true,verified:true,synced_at:item.time});
        render(<WebsiteInquiries base={base}/>);
        fireEvent.click(await screen.findByText('邮箱状态'));
        expect(screen.getByText(mailbox.address)).toBeTruthy();
        expect(screen.getByText(/已验证收发/)).toBeTruthy();
        expect(document.querySelector('input[type="password"]')).toBeNull();
        expect(screen.queryByText('验证并更新')).toBeNull();
        fireEvent.click(screen.getByText('同步邮件'));
        expect(await screen.findByText('已同步，新增 0 封来信')).toBeTruthy();
        expect(fetch.mock.calls.some(([url])=>url.endsWith('/mailbox/sync'))).toBe(true);
        expect(fetch.mock.calls.some(([url])=>url.endsWith('/mailbox/connect'))).toBe(false);
    });
    it('shows disconnected status without any browser configuration affordance',async()=>{
        server();
        render(<WebsiteInquiries base={base}/>);
        fireEvent.click(await screen.findByText('邮箱状态'));
        expect(screen.getByText(/尚未连接/)).toBeTruthy();
        expect(screen.queryByText('同步邮件')).toBeNull();
        expect(screen.queryByText('验证并连接')).toBeNull();
        expect(document.querySelector('input[type="password"]')).toBeNull();
    });
    it('reports lost access without retaining previously visible records',async()=>{
        const fetch=server();
        render(<WebsiteInquiries base={base}/>);
        await screen.findByText('Pier caps');
        fetch.mockResolvedValue({status:403,ok:false});
        fireEvent.click(screen.getByText('未读',{selector:'button'}));
        await screen.findByRole('alert');
        expect(screen.queryByText('Pier caps')).toBeNull();
        expect(screen.queryByText('邮箱状态')).toBeNull();
    });
});
