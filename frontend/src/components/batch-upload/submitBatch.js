import { buildStoryRequests, toStoryMedia } from './batchUploadModel.js';

/**
 * Upload what is left, then post. Nothing is posted unless every file in the
 * stories is on the server, and `onPosted` reports each request that got through.
 * `approve` is asked before the upload, and again before posting, because photos
 * can be moved in between.
 */
export async function submitBatch({ getStories, approve = async () => true, upload, post, onPosted }) {
    // Looked up again after each round: a photo can be moved into a story
    // while the others are uploading.
    const pending = () => getStories()
        .flatMap(story => story.files)
        .filter(file => !file.uploadedMedia)
        .map(file => file.id);

    let photos = 0;
    let stories = 0;
    if (!(await approve())) return { photos, stories, declined: true };
    for (let ids = pending(); ids.length; ids = pending()) {
        const { failed, cancelled } = await upload(ids);
        if (failed || cancelled) return { photos, stories, failed, cancelled };
    }

    if (!(await approve())) return { photos, stories, declined: true };
    for (const request of buildStoryRequests(getStories(), toStoryMedia)) {
        try {
            await post(request.batches);
        } catch (error) {
            return { photos, stories, error };
        }
        onPosted(request);
        photos += request.fileIds.length;
        stories += request.batches.length;
    }
    return { photos, stories };
}
