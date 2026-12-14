const viewport = document.getElementById('diagram');
const controls = document.getElementById('zoom');
const decrease = document.getElementById('decrease');
const reset = document.getElementById('reset');
const increase = document.getElementById('increase');
const levels = [1, 1.25, 1.5, 2, 3, 4];

function displayDiagram({ svg, width, height }) {
    const diagram = new DOMParser().parseFromString(svg, 'text/html').querySelector('svg');
    if (!diagram) return false;

    viewport.replaceChildren(diagram);
    diagram.style.maxWidth = 'none';
    controls.hidden = false;
    let level = 0;

    function resize() {
        const bounds = viewport.getBoundingClientRect();
        const scale = levels[level] * Math.min(1, bounds.width / width, bounds.height / height);
        diagram.style.width = `${width * scale}px`;
        diagram.style.height = `${height * scale}px`;
    }

    function zoom(next) {
        level = next;
        decrease.disabled = level === 0;
        reset.textContent = `${levels[level] * 100} %`;
        increase.disabled = level === levels.length - 1;
        resize();
    }

    decrease.addEventListener('click', () => zoom(level - 1));
    reset.addEventListener('click', () => zoom(0));
    increase.addEventListener('click', () => zoom(level + 1));
    viewport.addEventListener('click', event => {
        if (event.target.closest('a')) event.preventDefault();
    });
    new ResizeObserver(resize).observe(viewport);
    zoom(0);
    return true;
}

function receiveDiagram(event) {
    const [port] = event.ports;
    if (event.source !== window.parent || event.origin !== location.origin || !port || typeof event.data?.svg !== 'string') return;

    window.removeEventListener('message', receiveDiagram);
    try {
        port.postMessage(displayDiagram(event.data));
    } catch {
        port.postMessage(false);
    } finally {
        port.close();
    }
}

window.addEventListener('message', receiveDiagram);
