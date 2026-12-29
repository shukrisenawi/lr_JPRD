import assert from 'node:assert/strict';
import { createReviewedFamiliesWorkbook } from '../../resources/js/Utils/exportReviewedFamilies.js';

const families = [
    { remark: 'Nota keluarga', members: [
        { name: 'Anak', no_kp: '000101020002', locality: 'LOKALITI A', phone_mobile: '+601112345678', cula_code: '?' },
        { name: 'Ibu', no_kp: '600101020002', no_rumah: '001', address: 'Alamat panjang '.repeat(20), catatan: '=SUM(A1:A2)' },
    ] },
    { members: [{ name: 'Keluarga kedua', no_kp: '700101020001', cula_code: '2' }] },
];
const workbook = await createReviewedFamiliesWorkbook(families);
const sheet = workbook.worksheets[0];
assert.equal(sheet.pageSetup.paperSize, 9);
assert.equal(sheet.pageSetup.orientation, 'landscape');
assert.equal(sheet.pageSetup.fitToWidth, 1);
assert.equal(sheet.pageSetup.fitToHeight, 0);
assert.equal(sheet.pageSetup.printTitlesRow, '1:3');
assert.equal(sheet.rowBreaks.length, 0);
assert.equal(sheet.getCell('A1').value, 'TARIKH & DUN : ________________');
assert.match(sheet.getCell('A2').value, /^NAMA & NO TELEFON PETUGAS : _+$/);
assert.deepEqual(sheet.getRow(3).values.slice(1), ['Bil', 'Nama Lokaliti', 'No. K/P (Baru)', 'Nama Pemilih', 'No. Rumah', 'Alamat Kediaman', 'Tel. Bimbit', 'Kad Rumah', 'Remark', 'Kod Cula', 'Catatan']);
assert.equal(sheet.getCell('D4').value, 'Ibu');
assert.equal(sheet.getCell('D5').value, 'Anak');
assert.equal(sheet.getCell('D6').value, 'Keluarga kedua');
assert.equal(sheet.getCell('E4').value, '001');
assert.equal(sheet.getCell('C5').value, '000101020002');
assert.equal(sheet.getCell('G5').value, '011-12345678');
assert.equal(sheet.getCell('G4').value, '');
assert.equal(sheet.getCell('J5').value, '');
assert.equal(sheet.getCell('J6').value, '2');
assert.equal(sheet.getCell('K4').value, '=SUM(A1:A2)');
assert.equal(sheet.getCell('K4').type, 3);
assert.equal(sheet.getCell('H4').value, '');
assert.equal(sheet.getCell('H6').value, '');
assert.equal(sheet.getCell('D4').fill.fgColor.argb, sheet.getCell('D5').fill.fgColor.argb);
assert.notEqual(sheet.getCell('D5').fill.fgColor.argb, sheet.getCell('D6').fill.fgColor.argb);
assert.ok(sheet.getRow(4).height > 34);
const buffer = await workbook.xlsx.writeBuffer();
const restored = new workbook.constructor();
await restored.xlsx.load(buffer);
assert.equal(restored.worksheets[0].getCell('C5').value, '000101020002');
assert.equal(restored.worksheets[0].getCell('I4').value, 'Nota keluarga');
assert.equal(restored.worksheets[0].getCell('I5').value, 'Nota keluarga');
assert.equal(restored.worksheets[0].getCell('I6').value, '');
assert.equal(restored.worksheets[0].pageSetup.printArea, 'A1:K6');
assert.ok(!restored.worksheets[0].headerFooter?.oddFooter);
for (const sheetName of ['Senarai Keluarga', 'Pemilih Belum Keluarga']) {
    const withoutRemark = await createReviewedFamiliesWorkbook(families, { includeRemark: false, sheetName });
    const exported = withoutRemark.worksheets[0];
    assert.equal(exported.name, sheetName);
    assert.equal(exported.columnCount, 10);
    assert.equal(exported.getRow(3).values.includes('Remark'), false);
    assert.equal(exported.pageSetup.printArea, 'A1:J6');
    assert.deepEqual(exported.getRow(3).values.slice(1), ['Bil', 'Nama Lokaliti', 'No. K/P (Baru)', 'Nama Pemilih', 'No. Rumah', 'Alamat Kediaman', 'Tel. Bimbit', 'Kad Rumah', 'Kod Cula', 'Catatan']);
    assert.equal(exported.getCell('C5').value, '000101020002');
    assert.equal(exported.getCell('E4').value, '001');
    assert.equal(exported.getCell('F4').value, families[0].members[1].address);
    assert.equal(exported.getCell('I6').value, '2');
    assert.equal(exported.getCell('J4').value, '=SUM(A1:A2)');
    const copy = new withoutRemark.constructor();
    await copy.xlsx.load(await withoutRemark.xlsx.writeBuffer());
    assert.equal(copy.worksheets[0].columnCount, 10);
}
console.log('Ujian eksport Excel lulus: susunan umur, kumpulan keluarga, data teks dan tetapan cetakan.');
