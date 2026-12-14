import { useEffect, useState } from 'react';

let renderer;

function loadRenderer() {
    if (!renderer) {
        renderer = new Promise((resolve, reject) => {
            const frame = document.createElement('iframe');
            frame.className = 'mermaid-renderer';
            frame.title = 'Moteur de rendu Mermaid';
            frame.setAttribute('aria-hidden', 'true');
            frame.setAttribute('sandbox', 'allow-scripts');
            frame.src = '/mermaid-renderer';
            const timeout = window.setTimeout(() => {
                frame.remove();
                renderer = undefined;
                reject(new Error('Le moteur Mermaid ne répond pas.'));
            }, 15000);
            frame.addEventListener('load', () => {
                window.clearTimeout(timeout);
                resolve(frame.contentWindow);
            }, { once: true });
            document.body.append(frame);
        });
    }
    return renderer;
}

function sendDiagram(frame, data) {
    return new Promise(resolve => {
        const { port1, port2 } = new MessageChannel();
        const timeout = window.setTimeout(() => finish(null), 15000);

        function finish(diagram) {
            window.clearTimeout(timeout);
            port1.close();
            resolve(diagram);
        }

        port1.onmessage = event => finish(event.data);
        // The sandboxed document has an opaque origin. Replies use this private port.
        frame.postMessage(data, '*', [port2]);
    });
}

export function MermaidDiagram({ source, children }) {
    const [diagram, setDiagram] = useState();

    useEffect(() => {
        let mounted = true;
        loadRenderer().then(frame => sendDiagram(frame, source)).catch(() => null).then(result => {
            if (mounted) setDiagram(result);
        });
        return () => { mounted = false; };
    }, [source]);

    if (diagram) {
        return <div className="mermaid-view" style={{
            width: Math.max(diagram.width, 140),
            '--diagram-ratio': `${diagram.width} / ${diagram.height}`
        }}>
            <iframe src="/mermaid-viewer" sandbox="allow-scripts" title={diagram.title || 'Diagramme Mermaid'}
                onLoad={async event => {
                    const displayed = await sendDiagram(event.currentTarget.contentWindow, diagram).catch(() => false);
                    if (!displayed) setDiagram(null);
                }} />
        </div>;
    }

    return <div className="message-diagram">
        {diagram === null && <small className="warn">Impossible d’afficher le diagramme Mermaid.</small>}
        <pre>{children}</pre>
    </div>;
}
