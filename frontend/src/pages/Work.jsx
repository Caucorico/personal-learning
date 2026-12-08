import { Link, Panel, Pending, Row } from '../components/ui';
import { useResource } from '../hooks/useResource';

export function Work({ id }) {
    const { data: work, error } = useResource('/api/work?id=' + encodeURIComponent(id || ''));
    if (!work) return <Pending error={error} />;
    return <Panel title={work.title} side={work.project && <Link to={'projects/' + work.project}>Projet</Link>}>
        <p className="prose">{work.content}</p>
        {work.sources && <Row title="Sources" description={work.sources} />}
    </Panel>;
}
