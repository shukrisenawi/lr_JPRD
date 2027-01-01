export async function createReviewedFamiliesWorkbook(families, { includeRemark = true, includeCatatan = true, includeHouseCard = true, sheetName = 'Keluarga Disemak' } = {}) {
    const { default: ExcelJS } = await import('exceljs');
    const workbook = new ExcelJS.Workbook();
    const sheet = workbook.addWorksheet(sheetName, {
        views: [{ state: 'frozen', ySplit: 2, showGridLines: false }],
        pageSetup: {
            paperSize: 9, orientation: 'landscape', fitToPage: true, fitToWidth: 1, fitToHeight: 0,
            printTitlesRow: '1:2', horizontalCentered: true,
            margins: { left: 0.25, right: 0.25, top: 0.3, bottom: 0.35, header: 0.1, footer: 0.15 },
        },
        headerFooter: { oddFooter: '' },
    });
    const widths = [5, 17, 30, 9, 34, 17, ...(includeHouseCard ? [10] : []), ...(includeRemark ? [28] : []), 9, ...(includeCatatan ? [22] : [])];
    const lastColumn = String.fromCharCode(64 + widths.length);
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
    const headers = ['Bil', 'No. K/P (Baru)', 'Nama Pemilih', 'No. Rumah', 'Alamat Kediaman', 'Tel. Bimbit'];
    if (includeHouseCard) headers.push('Kad Rumah');
    if (includeRemark) headers.push('Remark');
    headers.push('Kod Cula');
    if (includeCatatan) headers.push('Catatan');
    const localities = new Map();
    families.forEach((family, familyIndex) => {
        family.members.forEach((voter) => {
            const locality = String(voter.locality || '').trim() || 'Tiada Lokaliti';
            if (!localities.has(locality)) localities.set(locality, []);
            localities.get(locality).push({ voter, family, familyIndex });
        });
    });
    const icKey = (voter) => String(voter.no_kp || '').replace(/\D/g, '');
    for (const [localityIndex, [locality, entries]] of [...localities.entries()].sort(([a], [b]) => a.localeCompare(b, 'ms')).entries()) {
        if (localityIndex > 0) sheet.getRow(sheet.rowCount).addPageBreak();
        const title = sheet.addRow([`LOKALITI: ${locality}`]);
        sheet.mergeCells(`A${title.number}:${lastColumn}${title.number}`);
        title.height = 30;
        title.getCell(1).font = { name: 'Arial', size: 13, bold: true };
        title.getCell(1).alignment = { vertical: 'middle', wrapText: true };
        const header = sheet.addRow(headers);
        header.height = 32;
        header.eachCell((cell) => {
            cell.font = { name: 'Arial', size: 11, bold: true };
            cell.fill = { type: 'pattern', pattern: 'solid', fgColor: { argb: 'FFE2E8F0' } };
            cell.alignment = { vertical: 'middle', horizontal: 'center', wrapText: true };
            cell.border = Object.fromEntries(['top', 'bottom', 'left', 'right'].map((edge) => [edge, { style: 'thin', color: { argb: 'FF64748B' } }]));
        });
        entries.sort((a, b) => {
            const left = icKey(a.voter);
            const right = icKey(b.voter);
            return Number(!left) - Number(!right) || left.localeCompare(right)
                || String(a.voter.name || '').localeCompare(String(b.voter.name || ''), 'ms');
        });
        entries.forEach(({ voter, family, familyIndex }, index) => {
            const digits = String(voter.phone_mobile || '').replace(/\D/g, '');
            const phone = digits.startsWith('60') ? `0${digits.slice(2)}` : digits;
            const values = [
                index + 1, voter.no_kp || '', voter.name || '', voter.no_rumah || '', voter.address || '',
                /^0\d{9,10}$/.test(phone) ? `${phone.slice(0, 3)}-${phone.slice(3)}` : String(voter.phone_mobile || ''),
                ...(includeHouseCard ? [''] : []),
                ...(includeRemark ? [family.remark || ''] : []),
                String(voter.cula_code ?? '').trim() === '?' ? '' : (voter.cula_code || ''), ...(includeCatatan ? [voter.catatan || ''] : []),
            ];
            const height = Math.max(34, ...values.map((value, index) => {
                const lines = String(value).split('\n').reduce((sum, line) => sum + Math.max(1, Math.ceil(line.length / Math.max(1, widths[index] - 3))), 0);
                return lines * 15 + 10;
            }));
            const row = sheet.addRow(values);
            row.height = height;
            row.eachCell({ includeEmpty: true }, (cell, column) => {
                cell.font = { name: 'Arial', size: 11 };
                cell.alignment = { vertical: 'middle', horizontal: [1, 2, 4, 6, ...(includeHouseCard ? [7] : []), headers.indexOf('Kod Cula') + 1].includes(column) ? 'center' : 'left', wrapText: true };
                if ([2, 4, 6].includes(column)) cell.numFmt = '@';
                cell.fill = { type: 'pattern', pattern: 'solid', fgColor: { argb: familyIndex % 2 ? 'FFF1F5F9' : 'FFFFFFFF' } };
                cell.border = {
                    top: { style: 'thin', color: { argb: 'FF64748B' } },
                    bottom: { style: 'thin', color: { argb: 'FF64748B' } },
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
    const workbook = await createReviewedFamiliesWorkbook(families, { includeRemark: false, includeCatatan: false, includeHouseCard: tab === 'reviewed', sheetName });
    const buffer = await workbook.xlsx.writeBuffer();
    const url = URL.createObjectURL(new Blob([buffer], { type: 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet' }));
    const link = document.createElement('a');
    link.href = url;
    link.download = `${sheetName.replaceAll(' ', '_')}_${String(udm).replace(/[^\p{L}\p{N}_-]/gu, '_')}.xlsx`;
    link.click();
    URL.revokeObjectURL(url);
}
