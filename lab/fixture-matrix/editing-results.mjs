export const EDITING_LIMIT_MS = 300_000;
export const EDITING_TIMEOUT = 'The editing check ran out of its five-minute budget.';
export const notMeasured = (reason) => ({ status: 'not measured', ...(reason && { reason }) });
export const unmeasuredEditing = (reason) => ({
  heading: notMeasured(), paragraph: notMeasured(), link: notMeasured(),
  pictures: [notMeasured(), notMeasured()], unchanged_save: notMeasured(),
  ...(reason && { reason }),
});

export function normalizeEditing(editing) {
  if (!editing || Array.isArray(editing.pictures)) return editing;
  // Older artifacts can contain a single picture verdict rather than an array.
  return { ...editing, pictures: editing.pictures ? [editing.pictures] : [] };
}

export function editingCounts(editing) {
  const cases = editing ? [editing.heading, editing.paragraph, editing.link, ...normalizeEditing(editing).pictures, editing.unchanged_save].filter(Boolean) : [];
  const passed = cases.filter(({ status }) => status === 'passed').length;
  const tried = passed + cases.filter(({ status }) => status === 'failed').length;
  const unmeasured = cases.filter(({ status }) => status === 'not measured').length;
  return { passed, tried, unmeasured, all: tried > 0 && passed === tried && !unmeasured };
}

export function describeEditing(editing) {
  if (!editing) return '?';
  const { passed, tried, unmeasured } = editingCounts(editing);
  return `${passed} of ${tried}${unmeasured ? ` (${unmeasured} not measured)` : ''}${editing.reason ? `: ${editing.reason.replaceAll('|', ' ')}` : ''}`;
}
