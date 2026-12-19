import { isValidElement, memo, useId } from 'react';
import Markdown from 'react-markdown';
import remarkBreaks from 'remark-breaks';
import remarkGfm from 'remark-gfm';
import { MermaidDiagram } from './MermaidDiagram';

const remarkPlugins = [remarkGfm, remarkBreaks];
const labelElements = ['code', 'del', 'em', 'strong'];

export const MarkdownLabel = memo(function MarkdownLabel({ text }) {
    const firstLine = text.trimStart().split(/\r?\n/, 1)[0];
    const fence = firstLine.match(/^(?:`{3,}|~{3,})\s*(\S*)/);
    if (fence) return fence[1].toLowerCase() === 'mermaid' ? 'Diagramme Mermaid' : 'Bloc de code';

    return <Markdown remarkPlugins={remarkPlugins} allowedElements={labelElements} unwrapDisallowed>
        {firstLine}
    </Markdown>;
});

function CodeBlock({ node, children, ...props }) {
    if (isValidElement(children) && /^language-mermaid$/i.test(children.props.className)) {
        const source = children.props.children ?? '';
        return <MermaidDiagram key={source} source={source}>{children}</MermaidDiagram>;
    }
    return <pre {...props}>{children}</pre>;
}

function followFootnote(event) {
    const fragment = event.currentTarget.getAttribute('href');
    const target = document.getElementById(fragment.slice(1));
    if (!target) return;
    event.preventDefault();
    target.scrollIntoView({ block: 'nearest' });
}

export const MessageMarkdown = memo(function MessageMarkdown({ text }) {
    const id = useId();
    const footnoteLabelId = 'message-notes-' + id;

    return <div className="message-markdown">
        <Markdown remarkPlugins={remarkPlugins}
            remarkRehypeOptions={{
                clobberPrefix: 'message-' + id + '-',
                footnoteLabel: 'Notes de bas de page',
                footnoteBackLabel: 'Revenir à la référence'
            }}
            components={{
                pre: CodeBlock,
                table: ({ node, ...props }) => <div className="tablewrap"><table {...props} /></div>,
                h2: ({ node, id, ...props }) =>
                    <h2 {...props} id={id === 'footnote-label' ? footnoteLabelId : id} />,
                a: ({ node, ...props }) => {
                    if (Object.hasOwn(props, 'data-footnote-ref')) {
                        return <a {...props} aria-describedby={footnoteLabelId} onClick={followFootnote} />;
                    }
                    if (Object.hasOwn(props, 'data-footnote-backref')) {
                        return <a {...props} onClick={followFootnote} />;
                    }
                    return <a {...props} />;
                }
            }}>
            {text}
        </Markdown>
    </div>;
});
