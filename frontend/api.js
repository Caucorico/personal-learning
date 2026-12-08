import { useEffect, useState } from 'react';

export async function request(url, options) {
    const response = await fetch(url, options);
    if (!response.ok) {
        const body = await response.json().catch(() => null);
        throw new Error(body?.error || `Erreur HTTP ${response.status}`);
    }
    return response.json();
}

export async function action(name, args) {
    const { result } = await request('/api/action', {
        method: 'POST',
        headers: {
            'Content-Type': 'application/json',
            'X-CSRF-Token': document.querySelector('meta[name=csrf]').content
        },
        body: JSON.stringify({ action: name, args })
    });
    return result;
}

export function useResource(url, { interval = 0, revision, fingerprint } = {}) {
    const [result, setResult] = useState(null);

    useEffect(() => {
        if (!url) return;

        const controller = new AbortController();
        const { signal } = controller;
        let timer;

        async function load() {
            try {
                const data = await request(url, { signal });
                if (signal.aborted) return;
                const signature = fingerprint?.(data);
                setResult(previous => fingerprint && previous?.url === url && previous.signature === signature && !previous.error
                    ? previous : { url, data, signature });
            } catch (error) {
                if (!signal.aborted) {
                    setResult(previous => ({
                        url,
                        data: previous?.url === url ? previous.data : undefined,
                        error: error.message
                    }));
                }
            }
        }

        async function poll() {
            if (!document.hidden) await load();
            if (!signal.aborted) timer = setTimeout(poll, interval);
        }

        load().then(() => {
            if (interval && !signal.aborted) timer = setTimeout(poll, interval);
        });

        return () => {
            clearTimeout(timer);
            controller.abort();
        };
    }, [url, interval, revision, fingerprint]);

    return result && result.url === url ? result : {};
}
