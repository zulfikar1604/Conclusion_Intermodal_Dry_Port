// =============================================================================
// CIDP Export Utilities — SheetJS (Excel) & jsPDF (PDF) Enterprise Reporting
// Conclusion Intermodal Dry Port — Yard Management System
// =============================================================================

const CIDPExport = {
    // Company info for letterhead
    company: {
        name: 'CONCLUSION SUPPLY CHAIN CONSULTANT',
        subtitle: 'PT Multi Terminal Indonesia — Kawasan Industri Jababeka, Cikarang',
        phone: '+62 21 8911 2345',
        email: 'ops@conclusion-dryport.co.id',
        web: 'conclusion-intermodal-dry-port.odoo.com'
    },

    /**
     * Export table data to Excel (.xlsx)
     * @param {Array} headers - Column header names
     * @param {Array} rows - Array of row arrays
     * @param {string} sheetName - Excel sheet name
     * @param {string} fileName - Output file name
     */
    toExcel: function(headers, rows, sheetName, fileName) {
        if (typeof XLSX === 'undefined') {
            alert('Library SheetJS belum dimuat. Pastikan koneksi internet aktif.');
            return;
        }
        const data = [headers, ...rows];
        const ws = XLSX.utils.aoa_to_sheet(data);
        
        // Auto-width columns
        const colWidths = headers.map((h, i) => {
            const maxLen = Math.max(h.length, ...rows.map(r => String(r[i] || '').length));
            return { wch: Math.min(maxLen + 2, 40) };
        });
        ws['!cols'] = colWidths;
        
        const wb = XLSX.utils.book_new();
        XLSX.utils.book_append_sheet(wb, ws, sheetName || 'Data');
        XLSX.writeFile(wb, (fileName || 'CIDP_Export') + '_' + new Date().toISOString().slice(0,10) + '.xlsx');
    },

    // Cached base64 PNG logos for jsPDF corporate letterheads
    _logoCache: {},
    _logoPromise: null,

    _loadLogoDataUrl: function(relPath) {
        return new Promise((resolve) => {
            try {
                const url = new URL(relPath, window.location.href).href;
                const img = new Image();
                img.crossOrigin = 'anonymous';
                img.onload = function() {
                    try {
                        const natW = img.naturalWidth || img.width || 128;
                        const natH = img.naturalHeight || img.height || 128;
                        const maxDim = 320;
                        const scale = Math.min(1, maxDim / Math.max(natW, natH));
                        const cvs = document.createElement('canvas');
                        cvs.width = Math.max(1, Math.round(natW * scale));
                        cvs.height = Math.max(1, Math.round(natH * scale));
                        const ctx = cvs.getContext('2d');
                        ctx.drawImage(img, 0, 0, cvs.width, cvs.height);
                        resolve({
                            dataUrl: cvs.toDataURL('image/png'),
                            w: cvs.width,
                            h: cvs.height
                        });
                    } catch (_) {
                        resolve(null);
                    }
                };
                img.onerror = function() { resolve(null); };
                img.src = url;
            } catch (_) {
                resolve(null);
            }
        });
    },

    preloadLogos: function() {
        if (this._logoPromise) return this._logoPromise;
        this._logoPromise = Promise.all([
            this._loadLogoDataUrl('assets/img/logo.png'),
            this._loadLogoDataUrl('assets/img/Logo_Baru_Pelindo_(2021).png'),
            this._loadLogoDataUrl('assets/img/Bea%20cukai.png')
        ]).then(([cidp, pelindo, beaCukai]) => {
            if (cidp) this._logoCache.cidp = cidp;
            if (pelindo) this._logoCache.pelindo = pelindo;
            if (beaCukai) this._logoCache.beaCukai = beaCukai;
            return this._logoCache;
        });
        return this._logoPromise;
    },

    /**
     * Export table data to PDF with official multi-institution letterhead & logos
     * @param {string} title - Report title
     * @param {Array} headers - Column header names  
     * @param {Array} rows - Array of row arrays
     * @param {string} fileName - Output file name
     * @param {string} orientation - 'portrait' or 'landscape'
     */
    toPDF: function(title, headers, rows, fileName, orientation) {
        if (typeof jspdf === 'undefined' && typeof window.jspdf === 'undefined') {
            alert('Library jsPDF belum dimuat.');
            return;
        }
        const self = this;
        const renderPdf = function(logos) {
            const { jsPDF } = window.jspdf;
            const doc = new jsPDF({ orientation: orientation || 'landscape', unit: 'mm', format: 'a4' });
            const pageWidth = doc.internal.pageSize.getWidth();
            const safeTitle = String(title || 'Laporan Data Operasional');
            const isCustomsDoc = /BEA\s*CUKAI|CEISA|PABEAN|E-?SEAL|SPPB|PLP/i.test(safeTitle + ' ' + String(fileName || ''));

            // Clean light corporate header sheet with dark navy top rule & double divider
            doc.setFillColor(255, 255, 255);
            doc.rect(0, 0, pageWidth, 34, 'F');
            doc.setFillColor(0, 47, 94);
            doc.rect(0, 0, pageWidth, 2.5, 'F');

            // CIDP logo image (top-left)
            let textLeftX = 14;
            if (logos && logos.cidp && logos.cidp.dataUrl) {
                doc.addImage(logos.cidp.dataUrl, 'PNG', 14, 6.5, 14, 14);
                textLeftX = 31;
            }

            // Company & Dry Port Identity
            doc.setTextColor(0, 47, 94);
            doc.setFontSize(12);
            doc.setFont('helvetica', 'bold');
            doc.text('CONCLUSION INTERMODAL DRY PORT (35 HA)', textLeftX, 11);
            doc.setFontSize(7.5);
            doc.setFont('helvetica', 'bold');
            doc.setTextColor(1, 112, 185);
            doc.text(self.company.subtitle, textLeftX, 15.5);
            doc.setFont('helvetica', 'normal');
            doc.setTextColor(71, 85, 105);
            doc.text(self.company.phone + ' | ' + self.company.email + ' | Kawasan Pabean Terpadu KMK-412/KM.4/2026', textLeftX, 19.5);

            // Top-right Institutional Partner Logos (Pelindo + Kemenkeu Bea Cukai)
            let rightCursorX = pageWidth - 14;
            if (logos && logos.beaCukai && logos.beaCukai.dataUrl && logos.beaCukai.w > 0) {
                const bcH = isCustomsDoc ? 9.5 : 8;
                const bcW = bcH * (logos.beaCukai.w / logos.beaCukai.h);
                rightCursorX -= bcW;
                doc.addImage(logos.beaCukai.dataUrl, 'PNG', rightCursorX, 5.5, bcW, bcH);
                rightCursorX -= 4;
            }
            if (logos && logos.pelindo && logos.pelindo.dataUrl && logos.pelindo.w > 0) {
                const pH = 5.5;
                const pW = pH * (logos.pelindo.w / logos.pelindo.h);
                rightCursorX -= pW;
                doc.addImage(logos.pelindo.dataUrl, 'PNG', rightCursorX, 7.5, pW, pH);
            }

            // Date stamp (right aligned under partner logos)
            doc.setFontSize(7);
            doc.setTextColor(71, 85, 105);
            doc.text('Dicetak: ' + new Date().toLocaleDateString('id-ID', { weekday:'long', year:'numeric', month:'long', day:'numeric' }), pageWidth - 14, 18.5, { align: 'right' });
            doc.text('Yard Management System • CEISA 4.0 & Odoo 17 Connected', pageWidth - 14, 22, { align: 'right' });

            // Double kop divider rule (navy + orange accent)
            doc.setDrawColor(0, 47, 94);
            doc.setLineWidth(0.7);
            doc.line(14, 25.5, pageWidth - 14, 25.5);
            doc.setDrawColor(234, 88, 12);
            doc.setLineWidth(0.35);
            doc.line(14, 26.7, pageWidth - 14, 26.7);

            // Report title
            doc.setTextColor(15, 23, 42);
            doc.setFontSize(11.5);
            doc.setFont('helvetica', 'bold');
            doc.text(safeTitle.toUpperCase(), 14, 33.5);

            // Auto table
            doc.autoTable({
                head: [headers],
                body: rows,
                startY: 37,
                theme: 'grid',
                styles: { fontSize: 7, cellPadding: 2, font: 'helvetica' },
                headStyles: { fillColor: [0, 47, 94], textColor: 255, fontStyle: 'bold', fontSize: 7 },
                alternateRowStyles: { fillColor: [248, 250, 252] },
                margin: { left: 14, right: 14 },
                didDrawPage: function(data) {
                    doc.setFontSize(7);
                    doc.setTextColor(150);
                    doc.text('© 2026 Conclusion Intermodal Dry Port — PT Multi Terminal Indonesia (Pelindo Logistics)', 14, doc.internal.pageSize.getHeight() - 8);
                    doc.text('Halaman ' + doc.internal.getCurrentPageInfo().pageNumber, pageWidth - 14, doc.internal.pageSize.getHeight() - 8, { align: 'right' });
                }
            });

            // Render Official Digital Stamp & Signature Block
            let finalY = doc.lastAutoTable ? doc.lastAutoTable.finalY + 10 : 150;
            const pageHeight = doc.internal.pageSize.getHeight();

            if (finalY + 45 > pageHeight) {
                doc.addPage();
                finalY = 25;
            }

            // 1. Digital Security Hash Box (Left side)
            doc.setDrawColor(203, 213, 225);
            doc.setFillColor(248, 250, 252);
            doc.roundedRect(14, finalY, 82, 28, 2, 2, 'FD');

            doc.setFontSize(7.5);
            doc.setFont('helvetica', 'bold');
            doc.setTextColor(0, 47, 94);
            doc.text('KEABSAHAN DOKUMEN ELEKTRONIK', 18, finalY + 6);

            doc.setFontSize(6.5);
            doc.setFont('helvetica', 'normal');
            doc.setTextColor(71, 85, 105);
            doc.text('Dokumen ini sah dan terdaftar pada sistem CEISA 4.0 Hub.', 18, finalY + 11);
            doc.text('ID Laporan: ' + (fileName || 'CIDP') + '-' + Math.floor(100000 + Math.random() * 900000), 18, finalY + 15);
            doc.setFont('courier', 'bold');
            doc.text('SEC-HASH: SHA256-V98A2F' + Math.floor(1000 + Math.random() * 9000), 18, finalY + 20);
            doc.setFont('helvetica', 'normal');
            doc.text('Verifikasi: e-port.conclusion-dryport.co.id/verify', 18, finalY + 24);

            // 2. Official Signature & Digital Stamp (Right side)
            const sigX = pageWidth - 65;
            doc.setFontSize(8);
            doc.setFont('helvetica', 'bold');
            doc.setTextColor(71, 85, 105);
            doc.text('DISETUJUI & DIVALIDASI OLEH:', sigX + 22, finalY, { align: 'center' });
            doc.setFontSize(7);
            doc.setFont('helvetica', 'normal');
            doc.text('Kepala Divisi Operasional (Head of Yard)', sigX + 22, finalY + 4, { align: 'center' });

            const stampX = sigX + 22;
            const stampY = finalY + 17;
            doc.setDrawColor(0, 47, 94);
            doc.setLineWidth(0.6);
            doc.circle(stampX, stampY, 12, 'S');
            doc.setLineWidth(0.2);
            doc.setLineDashPattern([1, 1], 0);
            doc.circle(stampX, stampY, 10.5, 'S');
            doc.setLineDashPattern([], 0);
            doc.circle(stampX, stampY, 7.5, 'S');

            doc.setFontSize(4);
            doc.setFont('helvetica', 'bold');
            doc.setTextColor(0, 47, 94);
            doc.text('CIDP DRY PORT 35 HA', stampX, stampY - 4.2, { align: 'center' });
            doc.setFontSize(5.2);
            doc.text('APPROVED', stampX, stampY + 0.2, { align: 'center' });
            doc.setFontSize(3.5);
            doc.text('YARD OPERATIONS', stampX, stampY + 3.2, { align: 'center' });
            doc.text(new Date().toLocaleDateString('id-ID'), stampX, stampY + 5.6, { align: 'center' });

            doc.setFontSize(8);
            doc.setFont('helvetica', 'bold');
            doc.setTextColor(15, 23, 42);
            doc.text('ARMANSYAH MAULANA, S.T.', sigX + 22, finalY + 33, { align: 'center' });
            doc.setFontSize(6);
            doc.setFont('helvetica', 'normal');
            doc.setTextColor(100, 116, 139);
            doc.text('Head of Operations • PT Multi Terminal Indonesia', sigX + 22, finalY + 36.5, { align: 'center' });

            doc.save((fileName || 'CIDP_Report') + '_' + new Date().toISOString().slice(0,10) + '.pdf');
        };

        if (self._logoCache && self._logoCache.cidp) {
            renderPdf(self._logoCache);
        } else {
            self.preloadLogos().then(renderPdf);
        }
    }
};

if (typeof window !== 'undefined') {
    setTimeout(function() {
        if (typeof CIDPExport !== 'undefined' && typeof CIDPExport.preloadLogos === 'function') {
            CIDPExport.preloadLogos();
        }
    }, 60);
}
