<?php
/**
 * =============================================================================
 * FILE: components/footer.php
 * FUNGSI: Footer aplikasi dan penyederhanaan teks bantu UI operasional
 * =============================================================================
 */
?>
<footer class="text-center p-6 text-xs text-gray-400 border-t border-gray-200/60 mt-auto bg-transparent font-sans">
    &copy; 2026 Conclusion Supply Chain Consultant &bull; Inland Container Depot &amp; Yard Management System (CIDP YMS)
</footer>

<script>
(function () {
    'use strict';

    window.cidpApplyUiDeclutter = function () {
        const page = new URLSearchParams(window.location.search).get('page') || 'beranda';
        const main = document.querySelector('main');
        if (!main) return;

        const hide = (element) => {
            if (element) element.classList.add('hidden');
        };
        const findHeading = (selector, text) => Array.from(main.querySelectorAll(selector))
            .find((element) => element.textContent.trim().includes(text));

        function leavesWithText(fragment) {
            return Array.from(main.querySelectorAll('p, span, h1, h2, h3, h4, div'))
                .filter((element) => element.children.length === 0 && element.textContent.trim().includes(fragment));
        }

        function hideCopy(fragment) {
            leavesWithText(fragment).forEach((leaf) => {
                const target = leaf.closest('p') || leaf;
                target.classList.add('hidden');
            });
        }

        function rename(fragment, replacement, selector) {
            const candidates = Array.from(main.querySelectorAll(selector || 'h1, h2, h3, h4, span'));
            const element = candidates.find((candidate) => candidate.textContent.trim().includes(fragment));
            if (element) element.textContent = replacement;
        }

        function hideStateFlowDiagrams() {
            const start = leavesWithText('State Machine Kontainer Isi')[0];
            if (!start) return;
            let parent = start.parentElement;
            while (parent && parent !== main) {
                if (parent.textContent.includes('State Machine Kontainer Kosong')) {
                    parent.classList.add('hidden');
                    return;
                }
                parent = parent.parentElement;
            }
        }

        switch (page) {
            case 'beranda': {
                const flowTitle = findHeading('h2', '5 Alur Operasional Dry Port Intermodal');
                if (flowTitle) {
                    const flowCard = flowTitle.closest('.bg-white.rounded-2xl');
                    hide(flowTitle.parentElement?.querySelector('p'));
                    flowCard?.querySelectorAll('.grid a p').forEach(hide);
                    flowTitle.textContent = 'Alur Operasional';
                }
                const workFlowTitle = findHeading('span', 'Alur Kerja Dry Port');
                if (workFlowTitle) workFlowTitle.textContent = 'Alur Operasional';

                const tabHint = Array.from(main.querySelectorAll('div'))
                    .find((element) => element.childElementCount === 0 && element.textContent.trim().includes('Klik tab untuk berpindah cepat'));
                if (tabHint) tabHint.textContent = 'Pilih tampilan';

                const tocTitle = findHeading('h2', 'Pusat Kendali TOC: Pelacak Kargo');
                if (tocTitle) tocTitle.textContent = 'Pelacakan Kargo & Armada';
                hide(main.querySelector('#tocResLocationDetail'));

                const consignmentTable = main.querySelector('#berandaConsignmentTable');
                const consignmentFooter = consignmentTable?.parentElement?.nextElementSibling;
                if (consignmentFooter) {
                    const helper = Array.from(consignmentFooter.children).find((element) => element.textContent.includes('Klik baris kontainer'));
                    hide(helper);
                }

                const decisionTitle = findHeading('h3', 'Keputusan & Rekomendasi Operasional');
                if (decisionTitle) {
                    decisionTitle.textContent = 'Rekomendasi Operasional';
                    hide(decisionTitle.parentElement?.querySelector('p'));
                }
                break;
            }

            case 'yard': {
                hide(main.querySelector('#yardStationRelayPanel > div:first-child p'));
                hide(main.querySelector('#yardMatrixSection > div:first-child p'));
                const auditTitle = main.querySelector('#yardAuditHistorySection h3');
                if (auditTitle) hide(auditTitle.parentElement?.querySelector('p'));
                hide(main.querySelector('#bayMatrixModalSub'));
                const matrixModalFooter = main.querySelector('#bayMatrixModalBody')?.parentElement?.nextElementSibling;
                if (matrixModalFooter) hide(matrixModalFooter.querySelector('span'));
                hide(main.querySelector('#modalYardSlotPutaway form > div:first-child > span'));
                hide(main.querySelector('#modalRelocateYardForm > div:first-child > span'));

                const yardHeading = findHeading('h1', 'Manajemen Stacking Yard & Matriks Okupansi');
                if (yardHeading) yardHeading.textContent = 'Manajemen Yard';
                const matrixHeading = main.querySelector('#yardMatrixSection h2');
                if (matrixHeading) matrixHeading.textContent = 'Matriks Okupansi Yard';
                const plannerHeading = main.querySelector('#yardStationRelayPanel h3');
                if (plannerHeading) plannerHeading.textContent = 'Alokasi Slot';
                if (auditTitle) auditTitle.textContent = 'Riwayat Yard';
                const putawayHeading = main.querySelector('#modalYardSlotPutaway h3');
                if (putawayHeading) putawayHeading.textContent = 'Alokasi Slot';
                const relocateHeading = main.querySelector('#modalRelocateYard h3');
                if (relocateHeading) relocateHeading.textContent = 'Relokasi Kontainer';
                break;
            }

            case 'kontainer':
                rename('Pelacakan Kontainer & Audit Perjalanan', 'Pelacakan Kontainer', 'h1, h2');
                hideStateFlowDiagrams();
                hideCopy('Koordinat Yard diisi otomatis oleh DGPS');
                hideCopy('Seluruh subsistem');
                hideCopy('Konsep Zero-Entry:');
                hideCopy('Audit jejak tersertifikasi oleh CIDP YMS Audit Engine.');
                rename('Kronologi 5 Milestone Perjalanan Kontainer', 'Riwayat Perjalanan', 'h4');
                break;

            case 'trucking':
                rename('Appointment Slot Kedatangan & Penjemputan Truk', 'Jadwal Truk', 'h2, h3');
                hideCopy('Perusahaan trucking wajib memesan jendela waktu');
                hideCopy('Truk Eksternal (Highway) • Head Truck Langsir Internal');
                hideCopy('Klik baris untuk detail milestone');
                hideCopy('Status awal scheduled');
                hideCopy('Status awal');
                rename('Manajemen Trucking & Armada Langsir', 'Armada Truk', 'h1, h2');
                rename('Kronologi Milestone Pergerakan Truk', 'Riwayat Perjalanan', 'h4');
                hideCopy('Aksi Pintas Lintas Modul:');
                break;

            case 'alat':
                rename('Lokasi & Status Alat Berat (Reach Stacker & RTG)', 'Alat Berat', 'h1, h2');
                rename('Antrean Perintah Kerja Alat Berat (Work Order Berprioritas)', 'Antrean Work Order', 'h3');
                hideCopy('Diurutkan otomatis berdasarkan prioritas:');
                hideCopy('Satu baris ringkas per tiket pemindahan');
                hideCopy('Sinkron dengan aset 3D Simulator:');
                rename('Tiket Pekerjaan Lapangan YMS', 'Detail Pekerjaan', 'span');
                rename('Terminal Dispatcher Command', 'Penugasan Alat', 'span');
                break;

            case 'intermodal':
                rename('Konsolidasi Ekspor Berdasar Closing Time Kapal, Manifest & Konfirmasi Pelabuhan', 'Konsolidasi Ekspor', 'h2');
                hideCopy('Kontainer ekspor berstatus NPE diprioritaskan muat ke Kereta/Truk');
                hideCopy('Muat / bongkar kontainer ke gerbong datar KA secara langsung');
                rename('Intermodal Rail Siding & KA Logistik 2-Arah', 'Rail Siding & Kereta', 'h1, h2');
                hideCopy('Shuttle Rel 2-Arah • Sensor Axle Frauscher • RMGC Rail Crane');
                hideCopy('6 siklus PP Pasoso');
                hideCopy('Pelacakan real-time KA 2518');
                hideCopy('Sensor gandar induktif dual track');
                hideCopy('Uji Frauscher RSR180 Dual Track');
                hideCopy('Manifest slot gerbong KA standar SMDG.');
                break;

            case 'reefer':
                rename('Monitor Reefer Cold Chain (300 Plugs)', 'Monitoring Reefer', 'h1, h2');
                hideCopy('Pemantauan daya 380V/32A pada 300 steker reefer');
                hideCopy('Uji telemetri cold chain, audit termal HW-16 & ATS Genset');
                hideCopy('Uplink sensor nirkabel & log kepatuhan HACCP.');
                hideCopy('Deteksi hotspot jarak jauh');
                hideCopy('Simulasi alih daya');
                hideCopy('Sampling 15 menit: Supply vs Return Air.');
                hideCopy('Dengan menekan tombol konfirmasi, steker Marechal');
                hideCopy('Pendaftaran koneksi steker Marechal');
                hideCopy('Transmisi Telemetri Riil');
                hideCopy('Terverifikasi oleh Sensor LoRaWAN Gateway');
                break;

            default:
                break;
        }
    };

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', window.cidpApplyUiDeclutter, { once: true });
    } else {
        window.cidpApplyUiDeclutter();
    }
})();
</script>
