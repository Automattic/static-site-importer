export const EDITING_LIMIT_MS = 300_000;
export const EDITING_TIMEOUT = 'The editing check ran out of its five-minute budget.';
export const notMeasured = (reason) => ({ status: 'not measured', reason });
export const unmeasuredEditing = (reason) => ({
  heading: notMeasured(reason), paragraph: notMeasured(reason), link: notMeasured(reason),
  pictures: [notMeasured(reason), notMeasured(reason)], unchanged_save: notMeasured(reason),
});

export function editingCounts(editing) {
  const cases = Object.entries(editing ?? {}).flatMap(([key, value]) => key === 'pictures' ? value : [value]);
  const passed = cases.filter(({ status }) => status === 'passed').length;
  const tried = passed + cases.filter(({ status }) => status === 'failed').length;
  const unmeasured = cases.filter(({ status }) => status === 'not measured').length;
  return { passed, tried, unmeasured, all: tried > 0 && passed === tried && !unmeasured };
}

export function describeEditing(editing) {
  if (!editing) return '?';
  const { passed, tried, unmeasured } = editingCounts(editing);
  return `${passed} of ${tried}${unmeasured ? ` (${unmeasured} not measured)` : ''}`;
}
