import { useEffect } from 'react';

export function useVoucherPdfUpdates(record, approval, setRecord, setPreview, setMessage) {
    const { id, voucher_pdfs_url: url } = record;
    const pending = approval && record.voucher_pdfs?.some(pdf => pdf.status === 'pending');

    useEffect(() => {
        if (!pending || !url) return;
        let delay = 3000;
        let timer;
        let request;

        function stop() {
            clearTimeout(timer);
            request?.abort();
        }

        async function refresh() {
            request = new AbortController();
            const { signal } = request;
            try {
                const response = await fetch(url, { headers: { Accept: 'application/json' }, credentials: 'same-origin', signal });
                if (signal.aborted) return;
                if (response.redirected || [401, 403, 404, 419].includes(response.status)) {
                    setRecord(current => ({ ...current, can_decide: false, voucher_pdfs: [], voucher_pdfs_url: null }));
                    setPreview(null);
                    setMessage('审批权限或记录已变化，请刷新页面核对。');
                    return;
                }
                if (response.ok) {
                    const data = await response.json();
                    if (!signal.aborted && data.version_id === id && Array.isArray(data.voucher_pdfs)) {
                        setRecord(current => current.voucher_pdfs_url === url ? { ...current, voucher_pdfs: data.voucher_pdfs } : current);
                        if (!data.voucher_pdfs.some(pdf => pdf.status === 'pending')) return;
                    }
                }
            } catch {
                // A temporary interruption must not reset an in-progress approval.
            }
            if (!signal.aborted) {
                delay = Math.min(delay + 2000, 15000);
                timer = setTimeout(refresh, delay);
            }
        }

        function resume() {
            stop();
            if (!document.hidden) timer = setTimeout(refresh, delay);
        }
        resume();
        document.addEventListener('visibilitychange', resume);
        return () => {
            stop();
            document.removeEventListener('visibilitychange', resume);
        };
    }, [id, url, pending, setRecord, setPreview, setMessage]);
}
