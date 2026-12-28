// Keep the public check name, but give the new unit its own measurement
// coverage and finding signature. Old findings remain readable as history.
export const WRAPPER_CHECK = 'block_wrapper_heavy';
export const WRAPPER_MEASUREMENT = 'block_wrapper_redundancy';
export const WRAPPER_SUBJECT = 'redundant_block_wrappers';
export const LEGACY_WRAPPER_SUBJECT = 'block_wrappers';
export const FINDINGS_SCHEMA = 'import-loop/findings/v3';
export const wrapperVersionChanged = (before, after) => (before.schema === FINDINGS_SCHEMA) !== (after.schema === FINDINGS_SCHEMA);
export const hasWrapperMeasurement = (state) => state.coverage?.some(({ check, status }) => check === WRAPPER_MEASUREMENT && status === 'measured');
export const isLegacyWrapper = (finding) => finding?.check === WRAPPER_CHECK && finding.subject === LEGACY_WRAPPER_SUBJECT;
