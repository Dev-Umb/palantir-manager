import { defineConfig } from 'vite';
import laravel from 'laravel-vite-plugin';
import react from '@vitejs/plugin-react';
export default defineConfig({
    plugins: [laravel({ input: ['resources/js/website-inquiries.jsx'], buildDirectory: 'inquiries-build', refresh: false }), react()],
    build: { target: ['chrome86', 'edge86', 'firefox114', 'safari16.2', 'ios16.2'], outDir: 'public/inquiries-build', emptyOutDir: true },
});
