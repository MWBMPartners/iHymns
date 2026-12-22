/**
 * iHymns — the decision register keeps its shape.
 *
 * ELI5: runs the shared checker over docs/decisions/ so a badly formed or unlisted record fails the tests.
 *
 * The rules themselves live in tools/audit-checks/check_decisions_recorded.py (copied from the shared starter).
 * It cannot tell whether a decision is still true.
 */
import path from 'node:path';
import { spawnSync } from 'node:child_process';
import { fileURLToPath } from 'node:url';

const ROOT = path.resolve(path.dirname(fileURLToPath(import.meta.url)), '..');
const run = spawnSync('python3', ['-I', '-B', path.join(ROOT, 'tools/audit-checks/check_decisions_recorded.py')], { encoding: 'utf8' });
process.stdout.write(`${run.stdout ?? ''}${run.stderr ?? ''}`);
if (run.error) console.error(`could not run python3: ${run.error.message}`);
process.exit(run.status === 0 ? 0 : 1);
