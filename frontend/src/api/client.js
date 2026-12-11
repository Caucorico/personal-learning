export async function request(url, options) {
    const response = await fetch(url, options);
    if (!response.ok) {
        if (response.status === 401 && url.startsWith('/api/')) window.location.reload();
        const body = await response.json().catch(() => null);
        throw new Error(body?.error || `Erreur HTTP ${response.status}`);
    }
    return response.json();
}

export function post(url, body) {
    return request(url, {
        method: 'POST',
        headers: {
            'Content-Type': 'application/json',
            'X-CSRF-Token': document.querySelector('meta[name=csrf]').content
        },
        body: JSON.stringify(body)
    });
}

export async function action(name, args) {
    const { result } = await post('/api/action', { action: name, args });
    return result;
}
