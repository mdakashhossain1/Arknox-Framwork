import React, { useState } from 'react';
import { createRoot } from 'react-dom/client';
import '../css/app.css';

export function ArknoxApp({ framework = 'Arknox Framework', phpVersion = '8.2+' }) {
    const [count, setCount] = useState(0);

    return (
        <main className="arknox-shell">
            <span className="arknox-badge">React + Vite + {framework}</span>
            <h1>Full-Stack PHP 8.2 + React Frontend</h1>
            <p>
                Powered by <strong>{framework}</strong> (PHP {phpVersion}) with Node.js Vite bundling,
                Strict AOT compilation, Traditional + AI SEO, and Keep-Alive Turbo serving.
            </p>
            <button type="button" className="arknox-btn" onClick={() => setCount((c) => c + 1)}>
                Interactive State Counter: {count}
            </button>
        </main>
    );
}

const rootEl = document.getElementById('arknox-react-root');
if (rootEl) {
    createRoot(rootEl).render(
        <ArknoxApp
            framework={rootEl.dataset.framework || 'Arknox Framework'}
            phpVersion={rootEl.dataset.php || '8.2+'}
        />
    );
}
