import { sortFamilyMembers } from './familyMemberOrder.js';

export async function createReviewedFamiliesWorkbook(families, { includeRemark = true, sheetName = 'Keluarga Disemak' } = {}) {
    const { default: ExcelJS } = await import('exceljs');
    const workbook = new ExcelJS.Workbook();
    const sheet = workbook.addWorksheet(sheetName, {
        views: [{ state: 'frozen', ySplit: 3, showGridLines: false }],
        pageSetup: {
            paperSize: 9, orientation: 'landscape', fitToPage: true, fitToWidth: 1, fitToHeight: 0,
            printTitlesRow: '1:3', horizontalCentered: true,
            margins: { left: 0.25, right: 0.25, top: 0.3, bottom: 0.35, header: 0.1, footer: 0.15 },
        },
        headerFooter: { oddFooter: '' },
    });
    const widths = [5, 19, 17, 30, 9, 34, 17, 10, ...(includeRemark ? [28] : []), 9, 22];
    const lastColumn = includeRemark ? 'K' : 'J';
    sheet.columns = widths.map((width) => ({ width }));
    sheet.mergeCells(`A1:${lastColumn}1`);
    sheet.getCell('A1').value = 'TARIKH & DUN : ________________';
    sheet.mergeCells(`A2:${lastColumn}2`);
    sheet.getCell('A2').value = 'NAMA & NO TELEFON PETUGAS : __________________________________________________';
    for (const number of [1, 2]) {
        sheet.getRow(number).height = 27;
        sheet.getCell(`A${number}`).font = { name: 'Arial', size: 12, bold: true };
        sheet.getCell(`A${number}`).alignment = { vertical: 'middle' };
    }
    const headers = ['Bil', 'Nama Lokaliti', 'No. K/P (Baru)', 'Nama Pemilih', 'No. Rumah', 'Alamat Kediaman', 'Tel. Bimbit', 'Kad Rumah'];
    if (includeRemark) headers.push('Remark');
    headers.push('Kod Cula', 'Catatan');
    const header = sheet.addRow(headers);
    header.height = 32;
    header.eachCell((cell) => {
        cell.font = { name: 'Arial', size: 11, bold: true };
        cell.fill = { type: 'pattern', pattern: 'solid', fgColor: { argb: 'FFE2E8F0' } };
        cell.alignment = { vertical: 'middle', horizontal: 'center', wrapText: true };
        cell.border = Object.fromEntries(['top', 'bottom', 'left', 'right'].map((edge) => [edge, { style: 'thin', color: { argb: 'FF64748B' } }]));
    });
    let bil = 0;
    for (const [familyIndex, family] of families.entries()) {
        const rows = sortFamilyMembers(family.members).map((voter) => {
            const digits = String(voter.phone_mobile || '').replace(/\D/g, '');
            const phone = digits.startsWith('60') ? `0${digits.slice(2)}` : digits;
            return [
                ++bil, voter.locality || '', voter.no_kp || '', voter.name || '', voter.no_rumah || '', voter.address || '',
                /^0\d{9,10}$/.test(phone) ? `${phone.slice(0, 3)}-${phone.slice(3)}` : String(voter.phone_mobile || ''), '',
                ...(includeRemark ? [family.remark || ''] : []),
                String(voter.cula_code ?? '').trim() === '?' ? '' : (voter.cula_code || ''), voter.catatan || '',
            ];
        });
        const heights = rows.map((values) => Math.max(34, ...values.map((value, index) => {
            const lines = String(value).split('\n').reduce((sum, line) => sum + Math.max(1, Math.ceil(line.length / Math.max(1, widths[index] - 3))), 0);
            return lines * 15 + 10;
        })));
        rows.forEach((values, index) => {
            const row = sheet.addRow(values);
            row.height = heights[index];
            row.eachCell({ includeEmpty: true }, (cell, column) => {
                cell.font = { name: 'Arial', size: 11 };
                cell.alignment = { vertical: 'middle', horizontal: [1, 3, 5, 7, 8, includeRemark ? 10 : 9].includes(column) ? 'center' : 'left', wrapText: true };
                if ([3, 5, 7].includes(column)) cell.numFmt = '@';
                cell.fill = { type: 'pattern', pattern: 'solid', fgColor: { argb: familyIndex % 2 ? 'FFF1F5F9' : 'FFFFFFFF' } };
                cell.border = {
                    top: { style: index === 0 ? 'medium' : 'thin', color: { argb: 'FF64748B' } },
                    bottom: { style: index === rows.length - 1 ? 'medium' : 'thin', color: { argb: 'FF64748B' } },
                    left: { style: 'thin', color: { argb: 'FF64748B' } },
                    right: { style: 'thin', color: { argb: 'FF64748B' } },
                };
            });
        });
    }
    sheet.pageSetup.printArea = `A1:${lastColumn}${sheet.rowCount}`;
    return workbook;
}

export async function exportReviewedFamilies(families, udm, { tab = 'reviewed' } = {}) {
    const sheetName = tab === 'unassigned' ? 'Pemilih Belum Keluarga' : tab === 'families' ? 'Senarai Keluarga' : 'Keluarga Disemak';
    const workbook = await createReviewedFamiliesWorkbook(families, { includeRemark: tab === 'reviewed', sheetName });
    const buffer = await workbook.xlsx.writeBuffer();
    const url = URL.createObjectURL(new Blob([buffer], { type: 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet' }));
    const link = document.createElement('a');
    link.href = url;
    link.download = `${sheetName.replaceAll(' ', '_')}_${String(udm).replace(/[^\p{L}\p{N}_-]/gu, '_')}.xlsx`;
    link.click();
    URL.revokeObjectURL(url);
}
