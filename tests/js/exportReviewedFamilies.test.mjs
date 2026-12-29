import assert from 'node:assert/strict';
import { inflateRawSync } from 'node:zlib';
import { createReviewedFamiliesWorkbook } from '../../resources/js/Utils/exportReviewedFamilies.js';

function readZipEntry(buffer, name) {
    for (let offset = 0; offset < buffer.length - 46; offset++) {
        if (buffer.readUInt32LE(offset) !== 0x02014b50) continue;
        const nameLength = buffer.readUInt16LE(offset + 28);
        if (buffer.toString('utf8', offset + 46, offset + 46 + nameLength) !== name) continue;
        const size = buffer.readUInt32LE(offset + 20);
        const localOffset = buffer.readUInt32LE(offset + 42);
        const start = localOffset + 30 + buffer.readUInt16LE(localOffset + 26) + buffer.readUInt16LE(localOffset + 28);
        const data = buffer.subarray(start, start + size);
        return (buffer.readUInt16LE(offset + 10) === 8 ? inflateRawSync(data) : data).toString('utf8');
    }
    throw new Error(`ZIP entry missing: ${name}`);
}

const families = [
    { remark: 'Nota keluarga', members: [
        { name: 'Ibu', no_kp: '600101020002', locality: 'LOKALITI A', no_rumah: '001', address: 'Alamat panjang '.repeat(20), catatan: '=SUM(A1:A2)' },
        { name: 'Anak', no_kp: '000101020002', locality: 'LOKALITI A', phone_mobile: '+601112345678', cula_code: '?' },
        { name: 'Ahli lokaliti lain', no_kp: '800101020001', locality: 'LOKALITI B' },
    ] },
    { members: [{ name: 'Keluarga kedua', no_kp: '700101020001', locality: 'LOKALITI B', cula_code: '2' }] },
    { members: [{ name: 'Tiada KP', locality: 'LOKALITI B' }, { name: 'Tiada lokaliti', no_kp: '900101020001' }] },
];

for (const tab of ['reviewed', 'families', 'unassigned']) {
    const includeRemark = tab === 'reviewed';
    const includeHouseCard = tab === 'reviewed';
    const workbook = await createReviewedFamiliesWorkbook(families, { includeRemark, includeHouseCard });
    const sheet = workbook.worksheets[0];
    const headers = ['Bil', 'No. K/P (Baru)', 'Nama Pemilih', 'No. Rumah', 'Alamat Kediaman', 'Tel. Bimbit', ...(includeHouseCard ? ['Kad Rumah'] : []), ...(includeRemark ? ['Remark'] : []), 'Kod Cula', 'Catatan'];
    assert.equal(sheet.pageSetup.paperSize, 9);
    assert.equal(sheet.pageSetup.orientation, 'landscape');
    assert.equal(sheet.pageSetup.fitToPage, true);
    assert.equal(sheet.pageSetup.fitToWidth, 1);
    assert.equal(sheet.pageSetup.fitToHeight, 0);
    assert.equal(sheet.pageSetup.printTitlesRow, '1:2');
    assert.equal(sheet.columnCount, includeRemark ? 10 : 8);
    assert.equal(sheet.getRow(4).values.includes('Kad Rumah'), includeHouseCard);
    assert.equal(sheet.getCell('A1').value, 'TARIKH & DUN : ________________');
    assert.match(sheet.getCell('A2').value, /^NAMA & NO TELEFON PETUGAS : _+$/);
    assert.equal(sheet.getCell('A3').value, 'LOKALITI: LOKALITI A');
    assert.deepEqual(sheet.getRow(4).values.slice(1), headers);
    assert.equal(sheet.getCell('C5').value, 'Anak');
    assert.equal(sheet.getCell('C6').value, 'Ibu');
    assert.equal(sheet.getCell('B5').value, '000101020002');
    assert.equal(sheet.getCell('D6').value, '001');
    assert.equal(sheet.getCell('D6').numFmt, '@');
    assert.equal(sheet.getCell('F5').value, '011-12345678');
    assert.equal(sheet.getCell(includeRemark ? 'I5' : 'G5').value, '');
    assert.equal(sheet.getCell(includeRemark ? 'J6' : 'H6').value, '=SUM(A1:A2)');
    assert.equal(sheet.getCell(includeRemark ? 'J6' : 'H6').type, 3);
    assert.equal(sheet.getCell(includeRemark ? 'I9' : 'G9').value, '2');
    assert.ok(sheet.getRow(6).height > 34);
    assert.equal(sheet.getCell('A7').value, 'LOKALITI: LOKALITI B');
    assert.deepEqual(sheet.getRow(8).values.slice(1), headers);
    assert.equal(sheet.getCell('C9').value, 'Keluarga kedua');
    assert.equal(sheet.getCell('C10').value, 'Ahli lokaliti lain');
    assert.equal(sheet.getCell('C11').value, 'Tiada KP');
    assert.equal(sheet.getCell('A9').value, 1);
    assert.equal(sheet.getCell('A12').value, 'LOKALITI: Tiada Lokaliti');
    assert.deepEqual(sheet.rowBreaks.map((entry) => entry.id), [6, 11]);
    assert.equal(sheet.pageSetup.printArea, `A1:${includeRemark ? 'J' : 'H'}14`);
    if (includeRemark) {
        assert.equal(sheet.getCell('H5').value, 'Nota keluarga');
        assert.equal(sheet.getCell('H10').value, 'Nota keluarga');
    }
    const restored = new workbook.constructor();
    const buffer = Buffer.from(await workbook.xlsx.writeBuffer());
    const xml = readZipEntry(buffer, 'xl/worksheets/sheet1.xml');
    // ExcelJS writes manual breaks but does not restore them through its reader.
    assert.match(xml, /<rowBreaks count="2" manualBreakCount="2">/);
    assert.match(xml, /<brk id="6"[^>]*man="1"/);
    assert.match(xml, /<brk id="11"[^>]*man="1"/);
    await restored.xlsx.load(buffer);
    const copy = restored.worksheets[0];
    assert.equal(copy.getCell('B5').value, '000101020002');
    assert.deepEqual(copy.getRow(4).values.slice(1), headers);
    assert.equal(copy.pageSetup.fitToPage, true);
    assert.equal(copy.pageSetup.fitToWidth, 1);
    assert.equal(copy.pageSetup.fitToHeight, 0);
}
const empty = await createReviewedFamiliesWorkbook([]);
assert.equal(empty.worksheets[0].rowBreaks.length, 0);
console.log('Ujian eksport Excel lulus: tajuk dan page break lokaliti, susunan KP, data teks dan kolum remark.');
