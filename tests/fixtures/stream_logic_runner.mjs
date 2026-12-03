// Node side of tests/intercepting_stream_default_logic_test.php.
//
// argv[2]: a JSON file with cases [[logic, type, stored], …]. Prints the
// resulting filters_logic as one JSON array, in the same order, so the test
// can compare it with orbitraStreamLogicForSave() in core/StreamFilters.php.
import { readFileSync } from 'node:fs';
import { streamLogicForSave } from '../../mcp/src/streamMerge.js';

const cases = JSON.parse(readFileSync(process.argv[2], 'utf8'));
process.stdout.write(JSON.stringify(cases.map(([logic, type, stored]) => streamLogicForSave(logic, type, stored))));
