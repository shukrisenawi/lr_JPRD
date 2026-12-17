import assert from 'node:assert/strict';
import { selectExportFamilyRange } from '../../resources/js/Utils/familyExportSelection.js';

const families = [1, 2, 3, 4, 5].map((id) => ({ id }));
const all = new Set(families.map(({ id }) => id));
assert.deepEqual([...selectExportFamilyRange(families, all, 1, null, false, false)], [1, 3, 4, 5]);
assert.deepEqual([...selectExportFamilyRange(families, all, 3, 1, false, true)], [1, 5]);
assert.deepEqual([...selectExportFamilyRange(families, new Set(), 1, 3, true, true)], [2, 3, 4]);
assert.deepEqual([...selectExportFamilyRange(families, new Set(), 4, null, true, true)], [5]);
assert.deepEqual([...all], [1, 2, 3, 4, 5]);
console.log('5 ujian pilihan keluarga lulus.');
