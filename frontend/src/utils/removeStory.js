/**
 * The store's story lists without one story and its replies. Removing it in
 * place keeps the later pages that have already been loaded.
 */
export function withoutStory(state, storyId) {
    const id = String(storyId);
    const keep = (list) => (list || []).filter(
        story => String(story.id) !== id && String(story.parent_id) !== id,
    );

    return {
        allTourStories: keep(state.allTourStories),
        slideshowStories: keep(state.slideshowStories),
        myStories: keep(state.myStories),
        stories: Object.fromEntries(
            Object.entries(state.stories || {}).map(([stopId, list]) => [stopId, keep(list)]),
        ),
    };
}
