export function selectExportFamilyRange(families, selectedIds, index, anchorIndex, checked, shiftKey) {
    const next = new Set(selectedIds);
    const start = shiftKey && anchorIndex !== null ? Math.min(index, anchorIndex) : index;
    const end = shiftKey && anchorIndex !== null ? Math.max(index, anchorIndex) : index;
    for (let position = start; position <= end; position += 1) {
        if (checked) next.add(families[position].id);
        else next.delete(families[position].id);
    }
    return next;
}
