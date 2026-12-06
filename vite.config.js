import fs from 'node:fs';
import path from 'node:path';
import { defineConfig } from 'vite';
import react from '@vitejs/plugin-react';

function arknoxVite(entries) {
    const hotFile = path.resolve(process.cwd(), 'public/hot');
    let serverAddress = 'http://localhost:5173';

    return {
        name: 'arknox-vite',
        configureServer(server) {
            server.httpServer?.once('listening', () => {
                const addr = server.httpServer?.address();
                if (addr && typeof addr === 'object') {
                    const host = addr.address === '::' || addr.address === '0.0.0.0' ? 'localhost' : addr.address;
                    serverAddress = `http://${host}:${addr.port}`;
                }
                fs.mkdirSync(path.dirname(hotFile), { recursive: true });
                fs.writeFileSync(hotFile, serverAddress);
            });

            const cleanup = () => {
                if (fs.existsSync(hotFile)) {
                    fs.unlinkSync(hotFile);
                }
            };
            process.on('exit', cleanup);
            process.on('SIGINT', () => {
                cleanup();
                process.exit(0);
            });
        },
        config: () => ({
            publicDir: false,
            build: {
                outDir: 'public/build',
                emptyOutDir: true,
                manifest: 'manifest.json',
                rollupOptions: {
                    input: entries,
                },
            },
        }),
    };
}

export default defineConfig({
    plugins: [
        react(),
        arknoxVite(['resources/css/app.css', 'resources/js/app.jsx']),
    ],
});
