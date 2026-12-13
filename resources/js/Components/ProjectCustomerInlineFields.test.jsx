// @vitest-environment jsdom

import '@testing-library/jest-dom/vitest';
import { useState } from 'react';
import { act, cleanup, fireEvent, render, screen } from '@testing-library/react';
import { afterEach, describe, expect, it, vi } from 'vitest';
import ProjectCustomerInlineFields, {
    CustomerProfileConflictDialog,
    normalizedProjectCustomerProfile,
} from './ProjectCustomerInlineFields';

const profile = {
    customer_id: 'customer-1',
    name: '甲客户',
    address: '武汉市江岸区',
    level: 'A',
    customer_nature: '国央企',
    overwrite_confirmed: false,
    contacts: [
        { id: 'contact-1', name: '李经理', phone: '13800000000' },
        { id: '', name: '王经理', phone: '13900000000' },
    ],
};

function CustomerEditor({ onLoading = vi.fn() }) {
    const [data, setData] = useState(profile);
    return (
        <ProjectCustomerInlineFields
            profile={data}
            onChange={setData}
            onContactLoadingChange={onLoading}
            customerOptions={{ items: [
                { id: 'customer-1', label: '甲客户' },
                { id: 'customer-2', label: '乙客户' },
                { id: 'customer-3', label: '丙客户', meta: { can_update: false } },
            ] }}
            contactOptions={{
                search_url: '/contacts',
                search_context: { customer_id: data.customer_id },
                selectedItems: [{ id: 'old', label: '旧联系人' }],
            }}
        />
    );
}

function pick(name) {
    fireEvent.change(screen.getByLabelText('客户名称'), { target: { value: name } });
    fireEvent.focus(screen.getByLabelText('客户名称'));
    fireEvent.click(screen.getByRole('button', { name: new RegExp(name) }));
}

function response(...items) {
    return { ok: true, json: async () => ({ items }) };
}

const option = { id: 'second', label: '赵经理', meta: { customer_id: 'customer-2', name: '赵经理', phone: '12345' } };

describe('ProjectCustomerInlineFields', () => {
    afterEach(() => {
        cleanup();
        vi.restoreAllMocks();
        vi.useRealTimers();
    });

    it('preserves drafts on reselection and ignores a late result after another switch', async () => {
        let resolveOld;
        const request = vi.spyOn(globalThis, 'fetch')
            .mockReturnValueOnce(new Promise((resolve) => { resolveOld = resolve; }))
            .mockResolvedValueOnce(response(
                option,
                { id: 'disabled', meta: { customer_id: 'customer-3', name: '停用人员', status: '停用' } },
                { id: 'third', meta: { customer_id: 'customer-3', name: '张经理' } },
            ));
        render(<CustomerEditor />);
        pick('甲客户');
        expect(screen.getByDisplayValue('李经理')).toBeVisible();
        expect(screen.getByDisplayValue('王经理')).toBeVisible();
        expect(request).not.toHaveBeenCalled();
        pick('乙客户');
        expect(screen.queryByLabelText('联系人姓名*')).not.toBeInTheDocument();
        pick('丙客户');
        expect(await screen.findByDisplayValue('张经理')).toHaveAttribute('readonly');
        expect(request.mock.calls[0][1].signal.aborted).toBe(true);
        await act(async () => resolveOld(response(option)));
        expect(screen.getByLabelText('联系人姓名*')).toHaveValue('张经理');
        expect(screen.getByLabelText('手机号')).toHaveValue('');
        fireEvent.click(screen.getByRole('button', { name: '移除联系人 张经理' }));
        pick('丙客户');
        expect(request).toHaveBeenCalledTimes(2);
        expect(screen.queryByLabelText('联系人姓名*')).not.toBeInTheDocument();
    });

    it('cancels a pending default when clearing the customer and offers no contacts until another selection', async () => {
        vi.useFakeTimers();
        let finish;
        const request = vi.spyOn(globalThis, 'fetch')
            .mockReturnValueOnce(new Promise((resolve) => { finish = resolve; }))
            .mockResolvedValue(response(option));
        const loading = vi.fn();
        render(<CustomerEditor onLoading={loading} />);
        pick('乙客户');
        fireEvent.click(screen.getByRole('button', { name: '清空客户' }));
        expect(loading).toHaveBeenLastCalledWith(false);
        expect(request.mock.calls[0][1].signal.aborted).toBe(true);
        await act(async () => finish(response(option)));
        expect(screen.getByLabelText('客户名称')).toHaveValue('');
        expect(screen.queryByDisplayValue('赵经理')).not.toBeInTheDocument();
        fireEvent.click(screen.getByRole('button', { name: '未选择' }));
        await act(async () => vi.advanceTimersByTimeAsync(300));
        expect(request).toHaveBeenCalledTimes(1);
        expect(screen.getByText('没有可选项')).toBeInTheDocument();
        pick('乙客户');
        await act(async () => vi.advanceTimersByTimeAsync(0));
        expect(screen.getByLabelText('联系人姓名*')).toHaveValue('赵经理');
    });

    it('allows a remote manual choice while default loading is still pending', async () => {
        let resolveDefault;
        const request = vi.spyOn(globalThis, 'fetch')
            .mockReturnValueOnce(new Promise((resolve) => { resolveDefault = resolve; }))
            .mockResolvedValue(response(option));
        const loading = vi.fn();
        render(<CustomerEditor onLoading={loading} />);
        pick('乙客户');
        fireEvent.click(screen.getByRole('button', { name: '未选择' }));
        fireEvent.click(await screen.findByRole('button', { name: '赵经理' }));
        expect(loading).toHaveBeenLastCalledWith(false);
        expect(request.mock.calls[0][1].signal.aborted).toBe(true);
        await act(async () => resolveDefault(response({ id: 'late', meta: { customer_id: 'customer-2', name: '迟到的默认值' } })));
        expect(screen.getByLabelText('联系人姓名*')).toHaveValue('赵经理');
        expect(screen.getByLabelText('手机号')).toHaveValue('12345');
    });

    it('releases the save lock when the contact request never returns', async () => {
        vi.useFakeTimers();
        const request = vi.spyOn(globalThis, 'fetch').mockReturnValue(new Promise(() => {}));
        const loading = vi.fn();
        render(<CustomerEditor onLoading={loading} />);
        pick('乙客户');
        expect(loading).toHaveBeenLastCalledWith(true);
        await act(async () => vi.advanceTimersByTimeAsync(10000));
        expect(request.mock.calls[0][1].signal.aborted).toBe(true);
        expect(loading).toHaveBeenLastCalledWith(false);
        expect(screen.getByRole('alert')).toHaveTextContent('手动选择');
    });

    it('does not use historical contacts for empty or failed lookups and allows manual entry', async () => {
        vi.spyOn(globalThis, 'fetch').mockResolvedValueOnce(response()).mockResolvedValueOnce({ ok: false });
        const loading = vi.fn();
        render(<CustomerEditor onLoading={loading} />);
        pick('丙客户');
        expect(await screen.findByText('暂无联系人，可从下拉选择。')).toBeVisible();
        expect(loading).toHaveBeenLastCalledWith(false);
        pick('乙客户');
        expect(await screen.findByRole('alert')).toHaveTextContent('手动选择');
        expect(loading).toHaveBeenLastCalledWith(false);
        expect(screen.queryByLabelText('联系人姓名*')).not.toBeInTheDocument();
        fireEvent.click(screen.getByRole('button', { name: '添加联系人行' }));
        expect(screen.getByLabelText('联系人姓名*')).toHaveValue('');
        expect(screen.queryByRole('alert')).not.toBeInTheDocument();
    });

    it('flattens the complete customer profile and only unlinks a removed contact', () => {
        const onChange = vi.fn();
        render(<ProjectCustomerInlineFields profile={profile} onChange={onChange} />);

        expect(screen.getByLabelText('客户名称')).toHaveValue('甲客户');
        expect(screen.getByLabelText('客户地址')).toHaveValue('武汉市江岸区');
        expect(screen.getByLabelText('客户等级')).toHaveValue('A');
        expect(screen.getByLabelText('客户性质')).toHaveValue('国央企');
        expect(screen.queryByText('客户备注')).not.toBeInTheDocument();

        fireEvent.click(screen.getByRole('button', { name: '移除联系人 李经理' }));

        expect(onChange).toHaveBeenCalledWith({
            ...profile,
            overwrite_confirmed: false,
            contacts: [{ id: '', name: '王经理', phone: '13900000000' }],
        });
    });

    it('selects an existing customer by name and address and resets project contacts', () => {
        const onChange = vi.fn();
        render(
            <ProjectCustomerInlineFields
                profile={{ ...profile, customer_id: '', name: '', address: '', contacts: [] }}
                onChange={onChange}
                customerOptions={{
                    items: [{
                        id: 'customer-2',
                        label: '乙客户',
                        meta: { name: '乙客户', address: '武汉市武昌区', level: 'B', customer_nature: '私企' },
                    }],
                }}
            />,
        );

        fireEvent.focus(screen.getByLabelText('客户名称'));
        fireEvent.click(screen.getByRole('button', { name: /乙客户/ }));

        expect(onChange).toHaveBeenCalledWith({
            customer_id: 'customer-2',
            name: '乙客户',
            address: '武汉市武昌区',
            level: 'B',
            customer_nature: '私企',
            overwrite_confirmed: false,
            contacts: [],
        });
    });

    it('normalizes unique-key fields and excludes unfinished blank contact rows', () => {
        expect(normalizedProjectCustomerProfile({
            ...profile,
            name: ' 甲客户 ',
            address: ' 武汉市江岸区 ',
            contacts: [
                { id: '', name: ' ', phone: '123' },
                { id: '', name: ' 李经理 ', phone: ' 13800000000 ' },
            ],
        }, true)).toEqual({
            customer_id: 'customer-1',
            name: '甲客户',
            address: '武汉市江岸区',
            level: 'A',
            customer_nature: '国央企',
            overwrite_confirmed: true,
            contacts: [{ id: null, name: '李经理', phone: '13800000000' }],
        });
    });

    it('requires an explicit confirmation before shared customer fields are overwritten', () => {
        const onCancel = vi.fn();
        const onConfirm = vi.fn();
        render(
            <CustomerProfileConflictDialog
                conflicts={[{ field: 'level', label: '客户等级', current: 'B', submitted: 'A' }]}
                onCancel={onCancel}
                onConfirm={onConfirm}
            />,
        );

        expect(screen.getByText('客户资料存在冲突')).toBeInTheDocument();
        fireEvent.click(screen.getByRole('button', { name: '取消，返回修改' }));
        fireEvent.click(screen.getByRole('button', { name: '确认覆盖并保存' }));
        expect(onCancel).toHaveBeenCalledOnce();
        expect(onConfirm).toHaveBeenCalledOnce();
    });
});
