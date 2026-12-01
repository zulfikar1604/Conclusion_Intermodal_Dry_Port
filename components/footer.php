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

    function declutterOperationalCopy() {
        const main = document.querySelector('main');
        if (!main) return;

        const hide = (element) => {
            if (element) element.classList.add('hidden');
        };
        const findHeading = (selector, text) => Array.from(main.querySelectorAll(selector))
            .find((element) => element.textContent.trim().includes(text));

        // Beranda: keep live counts and actions, but remove duplicate instructions.
        const flowTitle = findHeading('h2', '5 Alur Operasional Dry Port Intermodal');
        if (flowTitle) {
            const flowCard = flowTitle.closest('.bg-white.rounded-2xl');
            hide(flowTitle.parentElement?.querySelector('p'));
            flowCard?.querySelectorAll('.grid a p').forEach(hide);
            flowTitle.textContent = 'Alur Operasional';
        }

        const workFlowTitle = findHeading('span', 'Alur Kerja Dry Port');
        if (workFlowTitle) workFlowTitle.textContent = 'Alur Operasional';

        // The helper is an exact text node in the tab toolbar; replace rather than hide its parent.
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

        // Yard: preserve counts, live status, validations and warnings; remove tutorial/implementation copy.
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
    }

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', declutterOperationalCopy, { once: true });
    } else {
        declutterOperationalCopy();
    }
})();
</script>
