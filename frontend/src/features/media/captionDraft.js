const captionOf = (data) => data.media[data.index]?.caption || '';

/**
 * Holds a caption being typed until the field is left, so that it is saved once,
 * only when it changed, and kept for another try when saving fails.
 */
export function createCaptionDraft() {
    let pending = null;

    return {
        edit(before, data) {
            const key = `${data.storyId}:${data.index}`;
            const original = pending?.key === key ? pending.original : before || '';
            pending = { key, original, data };
        },
        async flush(save) {
            const draft = pending;
            pending = null;
            if (!draft || !save || captionOf(draft.data) === draft.original) return;
            try {
                await save(draft.data);
            } catch (error) {
                pending ??= draft;
                throw error;
            }
        },
    };
}
