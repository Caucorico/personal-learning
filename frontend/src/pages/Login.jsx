import { useState } from 'react';
import { post } from '../api/client';

export function Login() {
    const [pending, setPending] = useState(false);
    const [error, setError] = useState('');

    async function signIn(event) {
        event.preventDefault();
        const credentials = new FormData(event.currentTarget);
        setError('');
        setPending(true);
        try {
            await post('/auth/login', {
                username: credentials.get('username'),
                password: credentials.get('password')
            });
            window.location.reload();
        } catch (error) {
            setError(error.message);
            setPending(false);
        }
    }

    return <main className="login">
        <section className="login-card" aria-labelledby="login-title">
            <span className="mark" aria-hidden="true">a.</span>
            <h1 id="login-title">Connexion à l’atelier</h1>
            <form method="post" onSubmit={signIn}>
                <label>Identifiant
                    <input name="username" autoComplete="username" autoCapitalize="none" spellCheck={false} maxLength={64} required />
                </label>
                <label>Mot de passe
                    <input name="password" type="password" autoComplete="current-password" maxLength={1024} required />
                </label>
                <p className="form-error" role="alert">{error}</p>
                <button type="submit" disabled={pending}>{pending ? 'Connexion…' : 'Se connecter'}</button>
            </form>
        </section>
    </main>;
}
