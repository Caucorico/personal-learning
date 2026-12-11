import { createRoot } from 'react-dom/client';
import { App } from './App';
import { Login } from './pages/Login';
import './styles/app.css';

const root = document.getElementById('atelier-root');
const { username } = root.dataset;
createRoot(root).render(username ? <App username={username} /> : <Login />);
