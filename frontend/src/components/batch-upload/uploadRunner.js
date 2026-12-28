import { __ } from '../../i18n';

/**
 * Upload a few files at a time. One failure never stops the others, and each
 * result is handed over as soon as it exists.
 */
export async function runUploads({
    items,
    upload,
    onState = () => {},
    onUploaded = () => {},
    signal,
    concurrency = 2
}) {
    const results = new Map();
    const failed = [];
    const queue = [...items];
    queue.forEach(item => onState(item.id, { state: 'waiting' }));

    const work = async () => {
        while (queue.length) {
            const item = queue.shift();
            if (signal?.aborted) {
                failed.push({ item, error: __('Upload cancelled.') });
                onState(item.id, { state: 'failed', error: __('Upload cancelled.') });
                continue;
            }
            try {
                onState(item.id, { state: 'uploading', progress: 0 });
                const media = await upload(item, {
                    signal,
                    onProgress: progress => onState(item.id, { state: 'uploading', progress })
                });
                results.set(item.id, media);
                onUploaded(item, media);
                onState(item.id, { state: 'done' });
            } catch (error) {
                const message = signal?.aborted ? __('Upload cancelled.') : error.message;
                failed.push({ item, error: message });
                onState(item.id, { state: 'failed', error: message });
                // Signed out or no storage: the rest would fail the same way.
                if (error.fatal) {
                    queue.splice(0).forEach(rest => {
                        failed.push({ item: rest, error: message });
                        onState(rest.id, { state: 'failed', error: message });
                    });
                }
            }
        }
    };

    await Promise.all(Array.from({ length: Math.min(concurrency, queue.length) }, work));
    return { results, failed, cancelled: Boolean(signal?.aborted) };
}
