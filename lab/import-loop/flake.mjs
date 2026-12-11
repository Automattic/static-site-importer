// The loop's one flake rule, shared by corpus-pr's product check
// (corpus-check.mjs recheckRegressions) and the tools gate (gates/tools.mjs).
//
// A difference the first sample reports is rechecked on a second sample:
// - one the candidate's second sample drops, or one that flips between runs
//   on either side (`flipping`), is flaky;
// - one the candidate repeats that the base (trunk) shows too is pre-existing
//   on trunk;
// - only one the candidate repeats while the base stays steady is a
//   regression.
// Neither flaky nor pre-existing differences fail a head; callers report them.
//
// differences: what the first sample reports.
// repeated(d): the candidate's second sample reports d again.
// onBase(d): the base reports d too, on its own (trunk's replay against its
//   recording, or every self-comparison).
// flipping(d): some run on either side differs from that side's other run on d.
const has = (list) => (typeof list === 'function' ? list : (d) => (list instanceof Set ? list.has(d) : (list || []).includes(d)));

export function splitFlaky(differences, { repeated, onBase = [], flipping = [] }) {
  const repeats = has(repeated), shown = has(onBase), flips = has(flipping);
  const regressed = [], flaky = [], preexisting = [];
  for (const d of differences) {
    if (repeats(d) && shown(d)) preexisting.push(d);
    else if (!repeats(d) || flips(d)) flaky.push(d);
    else regressed.push(d);
  }
  return { regressed, flaky, preexisting };
}
