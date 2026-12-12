// @vitest-environment jsdom
import '@testing-library/jest-dom/vitest';
import { afterEach, expect, it, vi } from 'vitest';
import { cleanup, fireEvent, render, screen } from '@testing-library/react';
import InvoiceRecognition from './InvoiceRecognition';

const file = { id: 'pdf-1', name: '发票.pdf' };
const item = { amount: '30.00', invoice_date: '2026-12-01', description: '加油\n发票号码：001' };
const props = { file, item, onApply: vi.fn() };
const result = (fields, warnings = []) => ({ ok: true, json: async () => ({ fields, warnings }) });
afterEach(() => { cleanup(); vi.unstubAllGlobals(); vi.clearAllMocks(); });

it('only requests a single PDF on demand and shows previous values before filling confirmed fields', async () => {
    vi.stubGlobal('fetch', vi.fn(async () => result({
        total_cents: 123456, invoice_date: '2026-12-05', invoice_number: '001', invoice_code: '002', seller: '加油站',
    }, ['请核对原件'])));
    render(<InvoiceRecognition {...props} />);
    expect(fetch).not.toHaveBeenCalled();
    fireEvent.click(screen.getByText('识别发票'));
    expect(await screen.findByText('请核对原件')).toBeVisible();
    expect(fetch).toHaveBeenCalledWith('/reimbursements/uploads/pdf-1/recognize', expect.objectContaining({ method: 'POST' }));
    expect(screen.getByText(/原金额 ¥30.00/)).toBeVisible();
    expect(screen.getByText(/原日期 2026-12-01/)).toBeVisible();
    expect(props.onApply).not.toHaveBeenCalled();
    fireEvent.click(screen.getByText('确认填入'));
    expect(props.onApply).toHaveBeenCalledWith({ amount: '1234.56', invoice_date: '2026-12-05', description: '加油\n发票号码：001\n发票代码：002\n销售方：加油站' });
});

it('keeps the file after failure, ignores invalid amounts and dates and allows cancellation', async () => {
    vi.stubGlobal('fetch', vi.fn().mockRejectedValueOnce(Error('识别失败')).mockResolvedValue(result({
        total_cents: -100, invoice_date: '2026-02-30', buyer: '购买单位',
    })));
    render(<InvoiceRecognition {...props} />);
    fireEvent.click(screen.getByText('识别发票'));
    expect(await screen.findByRole('alert')).toHaveTextContent('识别失败');
    fireEvent.click(screen.getByText('重试识别'));
    fireEvent.click(await screen.findByText('取消'));
    expect(props.onApply).not.toHaveBeenCalled();
    fireEvent.click(screen.getByText('识别发票'));
    fireEvent.click(await screen.findByText('确认填入'));
    expect(props.onApply).toHaveBeenCalledWith({ description: '加油\n发票号码：001\n购买方：购买单位' });
});

it('shows the reason for unrecognized documents and does not offer to fill them', async () => {
    vi.stubGlobal('fetch', vi.fn(async () => result({ total_cents: null }, ['请拆分或手动核对。'])));
    render(<InvoiceRecognition {...props} />);
    fireEvent.click(screen.getByText('识别发票'));
    expect(await screen.findByRole('alert')).toHaveTextContent('请拆分或手动核对。');
    expect(screen.queryByText('确认填入')).not.toBeInTheDocument();
});

it('does not overwrite newer edits, retain a review across file changes or truncate descriptions', async () => {
    vi.stubGlobal('fetch', vi.fn(async () => result({ total_cents: 1000, invoice_code: '123' })));
    const { rerender } = render(<InvoiceRecognition {...props} />);
    fireEvent.click(screen.getByText('识别发票'));
    await screen.findByText('确认填入');
    rerender(<InvoiceRecognition {...props} item={{ ...item, amount: '66.00' }} />);
    expect(screen.getByText('确认填入')).toBeDisabled();
    rerender(<InvoiceRecognition {...props} file={{ ...file, id: 'different' }} item={{ ...item, description: '长'.repeat(500) }} />);
    expect(screen.queryByText('确认填入')).not.toBeInTheDocument();
    fireEvent.click(screen.getByText('识别发票'));
    expect(await screen.findByRole('alert')).toHaveTextContent('超过 500 字');
    expect(props.onApply).not.toHaveBeenCalled();
});
