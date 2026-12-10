import { useEffect, useMemo, useRef, useState } from 'react';
import { fmt } from '../../utils/format';

function verticalScale(series) {
    const max = series.reduce((peak, line) => line.counts.reduce((value, count) => Math.max(value, count), peak), 0);
    if (max <= 5) return { limit: Math.max(1, max), step: 1 };
    const order = 10 ** Math.floor(Math.log10(max / 5));
    const step = [1, 2, 5, 10].find(factor => factor * order >= max / 5) * order;
    return { limit: Math.ceil(max / step) * step, step };
}

function plotBounds(width, height, limit) {
    return { left: Math.max(33, fmt.format(limit).length * 8 + 12), right: width - 18, top: 16, bottom: height - 31 };
}

function horizontalDateFormat(timezone, unit) {
    const options = unit === 'month' ? { month: 'short', year: '2-digit' } : { day: '2-digit', month: '2-digit' };
    if (unit === 'minute' || unit === 'hour') Object.assign(options, { hour: '2-digit', minute: '2-digit' });
    return new Intl.DateTimeFormat('fr-FR', { timeZone: timezone, ...options });
}

function draw(canvas, size, bounds, scale, buckets, series, tickDate, cursor) {
    const { width, height } = size;
    const { left, right, top, bottom } = bounds;
    if (right <= left || bottom <= top) return;
    const ratio = window.devicePixelRatio || 1;
    canvas.width = Math.round(width * ratio);
    canvas.height = Math.round(height * ratio);
    const ctx = canvas.getContext('2d');
    ctx.setTransform(ratio, 0, 0, ratio, 0, 0);
    ctx.font = '12px system-ui, sans-serif';
    ctx.fillStyle = '#58695f';
    ctx.strokeStyle = '#d6dbd0';
    ctx.textBaseline = 'middle';
    ctx.textAlign = 'right';

    const x = index => buckets.length === 1 ? (left + right) / 2 : left + index / (buckets.length - 1) * (right - left);
    const y = count => bottom - count / scale.limit * (bottom - top);
    for (let value = 0; value <= scale.limit; value += scale.step) {
        ctx.beginPath();
        ctx.moveTo(left, y(value));
        ctx.lineTo(right, y(value));
        ctx.stroke();
        ctx.fillText(fmt.format(value), left - 8, y(value));
    }
    const labels = Math.min(buckets.length, Math.max(2, Math.floor((right - left) / 105)));
    for (let index = 0; index < labels; ++index) {
        const bucket = labels === 1 ? 0 : Math.round(index / (labels - 1) * (buckets.length - 1));
        ctx.textAlign = labels === 1 ? 'center' : index === 0 ? 'left' : index === labels - 1 ? 'right' : 'center';
        ctx.fillText(tickDate.format(new Date(buckets[bucket])), x(bucket), bottom + 16);
    }

    if (cursor !== null) {
        ctx.strokeStyle = '#8b9a91';
        ctx.setLineDash([3, 4]);
        ctx.beginPath();
        ctx.moveTo(x(cursor), top);
        ctx.lineTo(x(cursor), bottom);
        ctx.stroke();
    }
    for (const line of series) {
        ctx.strokeStyle = ctx.fillStyle = line.color;
        ctx.lineWidth = 2;
        ctx.lineJoin = 'round';
        ctx.setLineDash(line.dashed ? [6, 4] : []);
        ctx.beginPath();
        ctx.moveTo(x(0), y(line.counts[0]));
        for (let index = 1; index < line.counts.length; ++index) {
            ctx.lineTo(x(index), y(line.counts[index]));
        }
        ctx.stroke();
        const point = cursor ?? (buckets.length === 1 ? 0 : null);
        if (point !== null) {
            ctx.beginPath();
            ctx.arc(x(point), y(line.counts[point]), 3.5, 0, 2 * Math.PI);
            ctx.fill();
        }
    }
}

export function DecisionTimelineChart({ buckets, unit, series, timezone }) {
    const canvas = useRef(null);
    const [size, setSize] = useState({ width: 0, height: 0 });
    const [cursor, setCursor] = useState(null);
    const scale = useMemo(() => verticalScale(series), [series]);
    const bounds = plotBounds(size.width, size.height, scale.limit);
    const tickDate = useMemo(() => horizontalDateFormat(timezone, unit), [timezone, unit]);
    const point = cursor !== null && buckets[cursor] ? cursor : null;

    useEffect(() => {
        const observer = new ResizeObserver(([entry]) => {
            const { width, height } = entry.contentRect;
            setSize({ width, height });
        });
        observer.observe(canvas.current);
        return () => observer.disconnect();
    }, []);

    useEffect(() => {
        draw(canvas.current, size, plotBounds(size.width, size.height, scale.limit), scale, buckets, series, tickDate, point);
    }, [size, scale, buckets, series, tickDate, point]);

    function movePointer(event) {
        const position = event.clientX - event.currentTarget.getBoundingClientRect().left;
        const fraction = Math.max(0, Math.min(1, (position - bounds.left) / Math.max(1, bounds.right - bounds.left)));
        setCursor(Math.round(fraction * (buckets.length - 1)));
    }

    function moveKeyboard(event) {
        const offset = { ArrowLeft: -1, ArrowRight: 1, Home: -buckets.length, End: buckets.length }[event.key];
        if (offset === undefined) return;
        event.preventDefault();
        setCursor(current => Math.min(buckets.length - 1, Math.max(0, (current ?? 0) + offset)));
    }

    const selectedDate = point === null ? null : new Intl.DateTimeFormat('fr-FR', {
        timeZone: timezone, year: 'numeric', month: 'short', day: 'numeric',
        ...(unit === 'minute' || unit === 'hour' ? { hour: '2-digit', minute: '2-digit', timeZoneName: 'shortOffset' } : {})
    }).format(new Date(buckets[point]));

    return <div className="decision-timeline-chart">
        <canvas ref={canvas} tabIndex={0} aria-label="Nombre de décisions. Utilise les flèches gauche et droite pour lire les valeurs."
            onFocus={() => setCursor(current => current ?? 0)} onKeyDown={moveKeyboard}
            onPointerMove={movePointer} onPointerDown={movePointer} onPointerLeave={() => setCursor(null)} />
        <div className="decision-timeline-reading" role="status">
            {point !== null && <>
                <strong>{selectedDate}</strong>
                <ul>{series.map(line => <li key={line.id}>
                    <span className="decision-timeline-swatch" style={{ color: line.color }} data-dashed={line.dashed || undefined} aria-hidden="true" />
                    {line.label} <b>{fmt.format(line.counts[point])}</b>
                </li>)}</ul>
            </>}
        </div>
    </div>;
}
