// Builds the web part of the Android app (Capacitor) into mobile/www: the same React code as the browser
// build, with the live server's address compiled in. Run `npm run mobile:build`; `npm run mobile:apk` then
// syncs it into mobile/android and runs Gradle.
//
//   AUSHVAN_SERVER=https://aushvan.example.com npm run mobile:build   (default: the TriMora production server)
import tailwindcss from '@tailwindcss/vite';
import react from '@vitejs/plugin-react';
import path from 'node:path';
import { defineConfig } from 'vite';

const server = (process.env.AUSHVAN_SERVER ?? 'https://aushvan.trimoragroup.com').replace(/\/+$/, '');
if (!/^https:\/\/[a-z0-9.-]+(:\d+)?$/i.test(server)) {
    throw new Error(`AUSHVAN_SERVER must be an https:// address without a path, got "${server}"`);
}

export default defineConfig({
    root: path.resolve(__dirname, 'mobile/web'),
    base: './',
    plugins: [react(), tailwindcss()],
    resolve: {
        alias: { '@': path.resolve(__dirname, 'resources/js') },
    },
    define: {
        'import.meta.env.VITE_API_BASE_URL': JSON.stringify(server),
    },
    build: {
        outDir: path.resolve(__dirname, 'mobile/www'),
        emptyOutDir: true,
    },
});
