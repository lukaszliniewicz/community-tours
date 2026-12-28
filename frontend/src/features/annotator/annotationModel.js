// The server's limits (class-story-media-service.php). Anything longer is cut
// off or, for the total, silently dropped.
export const MAX_ELEMENTS = 80;
export const MAX_PATH_CHARS = 5000;
export const MAX_TEXT_BYTES = 500;
export const MAX_ANNOTATION_BYTES = 32 * 1024;

const POINT_REGEX = /(-?\d+(?:\.\d+)?)\s+(-?\d+(?:\.\d+)?)/g;

export const pathPoints = (d = '') => (
    Array.from(String(d).matchAll(POINT_REGEX), match => [Number(match[1]), Number(match[2])])
);

export const pointsToPath = (points) => points
    .map(([x, y], index) => `${index ? 'L' : 'M'} ${Math.round(x)} ${Math.round(y)}`)
    .join(' ');

export const translatePath = (d, dx, dy) => String(d).replace(
    POINT_REGEX,
    (_, x, y) => `${Math.round(Number(x) + dx)} ${Math.round(Number(y) + dy)}`,
);

// One "M x y L x y ..." line, as the pen draws it.
const isStroke = (d) => /^\s*M[L0-9.\s-]*$/.test(d);

const distanceToSegment = ([px, py], [ax, ay], [bx, by]) => {
    const dx = bx - ax;
    const dy = by - ay;
    const length = dx * dx + dy * dy;
    const t = length ? Math.max(0, Math.min(1, ((px - ax) * dx + (py - ay) * dy) / length)) : 0;
    return Math.hypot(px - ax - t * dx, py - ay - t * dy);
};

// Ramer-Douglas-Peucker, without recursion so that very long strokes are safe.
function simplifyPoints(points, tolerance) {
    if (points.length < 3) return points;
    const keep = new Array(points.length).fill(false);
    keep[0] = true;
    keep[points.length - 1] = true;
    const ranges = [[0, points.length - 1]];

    while (ranges.length) {
        const [start, end] = ranges.pop();
        let furthest = 0;
        let distance = tolerance;
        for (let i = start + 1; i < end; i += 1) {
            const d = distanceToSegment(points[i], points[start], points[end]);
            if (d > distance) {
                distance = d;
                furthest = i;
            }
        }
        if (furthest) {
            keep[furthest] = true;
            ranges.push([start, furthest], [furthest, end]);
        }
    }

    return points.filter((_, index) => keep[index]);
}

export function simplifyPath(d, tolerance = 1, maxChars = MAX_PATH_CHARS) {
    if (!isStroke(d)) return d;
    const points = pathPoints(d);
    let step = Math.max(0.5, tolerance);
    let result = pointsToPath(simplifyPoints(points, step));
    while (result.length > maxChars) {
        step *= 1.5;
        result = pointsToPath(simplifyPoints(points, step));
    }
    return result;
}

export function limitBytes(text, maxBytes = MAX_TEXT_BYTES) {
    const encoder = new TextEncoder();
    let size = 0;
    let result = '';
    for (const character of String(text)) {
        size += encoder.encode(character).length;
        if (size > maxBytes) break;
        result += character;
    }
    return result;
}

// Size as PHP's wp_json_encode() counts it: \uXXXX for non-ASCII and \/ for /.
export function serverBytes(annotations) {
    const json = JSON.stringify(annotations);
    return json.replace(/[\u0080-\uffff]/g, '\\u0000').length + (json.split('/').length - 1);
}

// Room for what the server adds when it normalises each element.
const SAVE_BUDGET = MAX_ANNOTATION_BYTES - 1024;

/**
 * Fit a drawing within the server's limits. Strokes are only coarsened when it
 * does not fit otherwise. Returns null when that is not enough, so that nothing
 * is silently thrown away.
 */
export function prepareForSave(viewBox, elements) {
    if (elements.length > MAX_ELEMENTS) return null;
    const extent = Math.max(1000, ...String(viewBox).split(/\s+/).map(Number).filter(Number.isFinite));
    const fit = (tolerance, maxChars) => ({
        viewBox,
        elements: elements.map(el => (
            el.type === 'path' && el.d.length > maxChars
                ? { ...el, d: simplifyPath(el.d, tolerance, MAX_PATH_CHARS) }
                : el
        )),
    });

    let annotations = fit(extent / 2000, MAX_PATH_CHARS);
    for (let tolerance = extent / 1000; tolerance <= extent / 100; tolerance *= 1.6) {
        if (serverBytes(annotations) <= SAVE_BUDGET) break;
        annotations = fit(tolerance, 0);
    }
    return serverBytes(annotations) <= SAVE_BUDGET ? annotations : null;
}

export const createHistory = (elements) => ({ past: [], present: elements });

/** Record `next` as a new step that undo() can take back. */
export const commit = (history, next, before = history.present) => (
    next === before
        ? history
        : { past: [...history.past, before].slice(-100), present: next }
);

/** Change what is shown without recording a step, for example while dragging. */
export const preview = (history, next) => ({ ...history, present: next });

export const undo = (history) => (
    history.past.length
        ? { past: history.past.slice(0, -1), present: history.past[history.past.length - 1] }
        : history
);

const isWide = (character) => /[\u1100-\u115f\u2e80-\u9fff\ua000-\ua4cf\uac00-\ud7a3\uf900-\ufaff\ufe30-\ufe4f\uff00-\uff60\uffe0-\uffe6]|\p{Extended_Pictographic}/u.test(character);
const widthOf = (text) => Array.from(text).reduce((sum, character) => sum + (isWide(character) ? 1 : 0.56), 0);

/** Wrap text to `maxEms`, keeping line breaks. CJK may break between characters. */
export function wrapText(text, maxEms) {
    const limit = Math.max(1, maxEms);
    const lines = [];

    String(text || '').trim().split(/\r?\n/).forEach((paragraph) => {
        // [token, preceded by a space]; wide characters are tokens of their own.
        const tokens = [];
        paragraph.split(/\s+/).filter(Boolean).forEach((word, index) => {
            let space = index > 0;
            let run = '';
            const push = (token) => {
                tokens.push([token, space]);
                space = false;
            };
            Array.from(word).forEach((character) => {
                if (!isWide(character)) {
                    run += character;
                    return;
                }
                if (run) push(run);
                run = '';
                push(character);
            });
            if (run) push(run);
        });

        let line = '';
        tokens.forEach(([token, space]) => {
            const joined = line ? `${line}${space ? ' ' : ''}${token}` : token;
            if (widthOf(joined) <= limit) {
                line = joined;
                return;
            }
            if (line) lines.push(line);
            line = '';
            Array.from(token).forEach((character) => {
                if (line && widthOf(line + character) > limit) {
                    lines.push(line);
                    line = '';
                }
                line += character;
            });
        });
        lines.push(line);
    });

    return lines;
}
