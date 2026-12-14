import mermaid from 'mermaid';

mermaid.initialize({
    startOnLoad: false,
    securityLevel: 'strict',
    suppressErrorRendering: true
});

let nextDiagramId = 0;

window.addEventListener('message', async event => {
    const [port] = event.ports;
    if (event.source !== window.parent || event.origin !== location.origin || !port || typeof event.data !== 'string') return;

    try {
        const { svg } = await mermaid.render('diagram-' + ++nextDiagramId, event.data);
        const diagram = new DOMParser().parseFromString(svg, 'text/html').querySelector('svg');
        const { width, height } = diagram.viewBox.baseVal;
        port.postMessage({
            svg: diagram.outerHTML,
            width: width || 300,
            height: height || 150,
            title: diagram.querySelector('title')?.textContent
        });
    } catch {
        port.postMessage(null);
    } finally {
        port.close();
    }
});
