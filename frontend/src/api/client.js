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
