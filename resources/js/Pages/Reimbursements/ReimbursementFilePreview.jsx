import { Download } from 'lucide-react';
import { useEffect, useRef, useState } from 'react';
import { useDialogFocus } from '../../Components/useDialogFocus';
import { request } from './shared';

export async function readFile(url, expectedSize) {
    const response = await request(url);
    const blob = await response.blob();
    if (expectedSize && blob.size !== expectedSize) throw new Error('合并件下载不完整，请重试或查看原件。');
    return blob;
}

export function Preview({ file, close }) {
    const panel = useRef(null);
    const [url, setUrl] = useState(''); const [error, setError] = useState('');
    const [reader, setReader] = useState(null);
    const useReader = file.merged || (file.grouped && file.mime === 'application/pdf');
    const Pdf = reader?.Pdf;
    useDialogFocus(true, panel);
    useEffect(() => {
        let active = true;
        let blobUrl;
        readFile(file.preview_url, file.merged && file.size).then(async blob => {
            if (!active) return;
            blobUrl = URL.createObjectURL(blob);
            setUrl(blobUrl);
            if (useReader) {
                try {
                    const [{ default: Pdf }, buffer] = await Promise.all([import('../../Components/PdfAttachment'), blob.arrayBuffer()]);
                    if (active) setReader({ Pdf, data: new Uint8Array(buffer) });
                } catch {
                    if (active) setError('PDF 预览加载失败，请重试或下载文件。');
                }
            }
        }).catch(e => { if (active) setError(e.message); });
        return () => {
            active = false;
            if (blobUrl) URL.revokeObjectURL(blobUrl);
        };
    }, [file.preview_url, file.merged, file.size, useReader]);
    return <div className="oa-overlay" onClick={close}>
        <section ref={panel} className="oa-preview" role="dialog" aria-modal="true" aria-label={file.merged ? '合并凭证预览' : '发票预览'}
            onClick={e => e.stopPropagation()} onKeyDown={e => { if (e.key === 'Escape') close(); }}>
            <header className="oa-head">
                <strong>{file.name}</strong>
                {useReader && url && <a href={url} download={file.name}><Download size={16} />下载 PDF</a>}
                <button type="button" onClick={close}>关闭</button>
            </header>
            {error ? <p role="alert">{error}</p> : !url || (useReader && !Pdf) ? <p>加载中…</p>
                : Pdf ? <div className="attachment-reader"><Pdf data={reader.data} onError={setError} /></div>
                : file.mime === 'application/pdf' ? <iframe title={file.name} src={url} /> : <img alt={file.name} src={url} />}
        </section>
    </div>;
}


export function downloadBlob(blob, name) {
    const target = URL.createObjectURL(blob);
    const anchor = document.createElement('a');
    anchor.href = target;
    anchor.download = name;
    anchor.click();
    setTimeout(() => URL.revokeObjectURL(target), 10000);
}
