import fs from 'node:fs';

// The acceptance gate re-imports the site and evaluates it again. A Cook's agent
// has two hours, and a loaded runner stretches that work two to three times, so
// past this many minutes (as the pass measured them) the agent leaves the gate to
// Cook: it would be stopped mid-run, before it can confirm its change.
export const AGENT_GATE_MAX_MINUTES = 20;

/**
 * How long a Cook's agent runs before Homeboy stops it, in minutes: three times
 * the Cook steps' `timeout-ms` (loop.json), Homeboy's limit for an agent that is
 * still working.
 */
export const AGENT_SESSION_MINUTES = 120;

// A fix can break the pages that already worked, so its test holds one of those too.
export const agentTestRule = '- One focused regression test that fails before the fix and passes after, through the public interface. It covers the reduced case, and next to it a similar one that already works and must not change.';

/** The time limit as the Cook prompt states it: the agent has no other way to know it. */
export const agentSessionText = `Your session lasts at most ${AGENT_SESSION_MINUTES} minutes and is stopped then without a warning, before you can report anything. Run \`date\` first and again as you work. Get the smallest complete fix and its regression test into the worktree early. By ${AGENT_SESSION_MINUTES - 30} minutes stop looking for improvements, run the tests nearest your change, and finish; say in your report what you did not check.`;

const seconds = (file, instance) => {
  try {
    const record = JSON.parse(fs.readFileSync(file, 'utf8'));
    // A new launch can reuse a slug and iteration; ignore another instance's record.
    if (instance && record.instance && record.instance !== instance) return null;
    return Number.isFinite(record.elapsed_seconds) ? record.elapsed_seconds : null;
  } catch { return null; }
};

/**
 * Minutes this pass spent on what the gate repeats, or null when it was not
 * recorded: its import and evaluation, and its capture for a capture client fix.
 */
export function gateMinutes({ pass, timings, slot, instance }) {
  const parts = [
    seconds(`${pass}-import-timing.json`, instance),
    timings ? Object.values(timings).reduce((sum, ms) => sum + ms, 0) / 1000 : null,
    ...(slot === 'client' ? [seconds(`${pass}-capture-timing.json`, instance)] : []),
  ];
  // Partial timings are a floor: enough to rule a gate out, not to rule it in.
  const known = parts.filter((part) => part !== null);
  if (!known.length) return null;
  const minutes = Math.round(known.reduce((sum, part) => sum + part, 0) / 60);
  return known.length === parts.length || minutes > AGENT_GATE_MAX_MINUTES ? minutes : null;
}

/** What the Cook prompt says about the gate: the agent runs it when it is short enough. */
export function agentGateText(minutes) {
  const evidence = 'show each occurrence\'s evidence, which reproduce a finding without a reduced page.';
  if (minutes === null || minutes <= AGENT_GATE_MAX_MINUTES) return {
    run: `Run the scoped acceptance check yourself on your change before you finish: ${minutes === null ? '' : `it repeats work that took this pass about ${minutes} minutes, and `}when Cook's run of it fails, the fix waits for a whole new attempt.`,
    use: `set \`IMPORT_LOOP_OUT\` to a scratch directory to keep its findings, and run \`bash "$IMPORT_LOOP_GATE"\`. It prints \`{"pass":…,"own":{"before":…,"after":…}}\`. It checks the finding itself first and stops when that is not fixed. The base findings and \`$IMPORT_LOOP_OUT/after\` (\`$IMPORT_LOOP_OUT/own\` when it stopped; neither when the reduced page failed) ${evidence} Cook runs the same gate before publication, and its verdict decides.`,
    done: 'your regression test and the tests nearest your change pass, and your own run of the gate prints `"pass":true`; when it does not, read the findings it kept in `$IMPORT_LOOP_OUT`, fix, and run it again.',
    local: ' A local run creates its Studio site fresh and can differ from the pass, for example by serving a route the pass\'s import answers with 404, so a regression only your local run shows is evidence to report, not a reason to declare the task incomplete.',
  };
  return {
    run: `Do not run the acceptance gate, or a whole re-import, yourself: it repeats work that took this pass about ${minutes} minutes, and takes longer beside other Cooks, so your session would be stopped before it ends and your change might not be published. Cook runs it after you finish. Check your change with your regression test, the tests nearest your change, the reduced page when there is one, and the captured routes the cells below name (with the compile-routes.sh command, when this prompt gives one).`,
    use: `when you use one. The base findings ${evidence}`,
    done: 'and your regression test and the tests nearest your change pass. Not having run the acceptance gate is not a reason to declare the task incomplete.',
    local: '',
  };
}
