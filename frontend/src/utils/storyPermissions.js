export function canManageStory(story, { currentUserId, canEdit = false, isAdmin = false } = {}) {
    if (!story || !currentUserId) return false;
    return parseInt(story.user_id, 10) === parseInt(currentUserId, 10) || !!canEdit || !!isAdmin;
}

export function canRotateStoryMedia(story, { currentUserId, isAdmin = false } = {}) {
    if (!story || !currentUserId) return false;
    return parseInt(story.user_id, 10) === parseInt(currentUserId, 10) || !!isAdmin;
}
