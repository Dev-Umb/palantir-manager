import { createRoot } from 'react-dom/client';
import { createInertiaApp, router } from '@inertiajs/react';
import WebsiteInquiries from './Pages/WebsiteInquiries/Index';
import './Pages/WebsiteInquiries/inbox.css';

router.on('before', (event) => {
    const { visit } = event.detail;
    if (visit.method === 'get' && visit.url.pathname !== '/admin/website-inquiries') {
        event.preventDefault();
        window.location.assign(visit.url.href);
    }
});

createInertiaApp({
    resolve: (name) => {
        if (name !== 'WebsiteInquiries/Index') {
            window.location.reload();
            throw new Error('正在返回主平台');
        }
        return WebsiteInquiries;
    },
    setup({ el, App, props }) { createRoot(el).render(<App {...props} />); },
});
