export const idsMatch = (left, right) => String(left) === String(right);

export const findById = (items, id) => {
    if (id === null || typeof id === 'undefined') return null;
    return (items || []).find(item => idsMatch(item?.id, id)) || null;
};
