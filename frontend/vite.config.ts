import tailwindcss from '@tailwindcss/vite';
import react from '@vitejs/plugin-react';
import { fileURLToPath, URL } from 'node:url';
import { defineConfig, loadEnv } from 'vite';

export default defineConfig(({ command, mode }) => {
    const env = loadEnv(mode, process.cwd(), '');
    // Laravel API (../backend). In development the browser only talks to Vite, which forwards these paths,
    // so the session cookie stays same-origin.
    const backend = env.VITE_BACKEND_URL || 'http://127.0.0.1:8000';

    return {
        // The production build is served by Laravel (backend/public/spa, see SpaController), so its files live under /spa/.
        base: command === 'build' ? '/spa/' : '/',
        plugins: [react(), tailwindcss()],
        resolve: {
            alias: { '@': fileURLToPath(new URL('./src', import.meta.url)) },
        },
        build: {
            outDir: '../backend/public/spa',
            emptyOutDir: true,
        },
        server: {
            port: 5173,
            strictPort: true,
            proxy: {
                '/api': { target: backend, changeOrigin: false },
                '/sanctum': { target: backend, changeOrigin: false },
                // Sign in with Google: the redirect to Google and Google's callback (Laravel web routes).
                '/auth': { target: backend, changeOrigin: false },
            },
        },
    };
});
