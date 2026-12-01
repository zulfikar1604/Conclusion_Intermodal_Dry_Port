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
        const headingByText = (selector, text) => Array.from(main.querySelectorAll(selector))
            .find((element) => element.textContent.trim().includes(text));

        // Beranda: keep flow names, live counts and actions; remove explanatory prose.
        const flowTitle = headingByText('h2', '5 Alur Operasional Dry Port Intermodal');
        const flowCard = flowTitle?.closest('div.bg-white');
        if (flowCard) {
            const flowHeader = flowTitle.closest('.border-b');
            hide(flowHeader?.querySelector('p'));
            flowCard.querySelectorAll('.grid a p').forEach(hide);
            flowTitle.textContent = 'Alur Operasional';
        }

        const workFlowTitle = headingByText('span', 'Alur Kerja Dry Port');
        if (workFlowTitle) {
            workFlowTitle.textContent = 'Alur Operasional';
        }
        hide(headingByText('div', 'Klik tab untuk berpindah cepat tanpa scroll panjang'));

        const tocTitle = headingByText('h2', 'Pusat Kendali TOC: Pelacak Kargo');
        if (tocTitle) tocTitle.textContent = 'Pelacakan Kargo & Armada';
        hide(main.querySelector('#tocResLocationDetail'));
        hide(main.querySelector('#berandaConsignmentTable')?.parentElement?.nextElementSibling?.querySelector('span.text-\\[\\#0170b9\\]'));

        const decisionTitle = headingByText('h3', 'Keputusan & Rekomendasi Operasional');
        if (decisionTitle) {
            decisionTitle.textContent = 'Rekomendasi Operasional';
            hide(decisionTitle.parentElement?.querySelector('p'));
        }

        // Yard: retain live metrics, validations, alerts and controls; remove instructions and implementation notes.
        hide(main.querySelector('#yardStationRelayPanel > div:first-child p'));
        hide(main.querySelector('#yardMatrixSection > div:first-child p'));
        hide(main.querySelector('#yardAuditHistorySection h3')?.parentElement?.querySelector('p'));
        hide(main.querySelector('#bayMatrixModalSub'));
        hide(main.querySelector('#bayMatrixModalBody')?.parentElement?.nextElementSibling?.querySelector('span'));
        hide(main.querySelector('#modalYardSlotPutaway form > div:first-child span'));
        hide(main.querySelector('#modalRelocateYardForm > div:first-child span'));
        hide(main.querySelector('#yardStationRelayPanel div strong')?.parentElement?.nextElementSibling);

        const yardHeading = headingByText('h1', 'Manajemen Stacking Yard & Matriks Okupansi');
        if (yardHeading) yardHeading.textContent = 'Manajemen Yard';

        const matrixHeading = main.querySelector('#yardMatrixSection h2');
        if (matrixHeading) matrixHeading.textContent = 'Matriks Okupansi Yard';
        const plannerHeading = main.querySelector('#yardStationRelayPanel h3');
        if (plannerHeading) plannerHeading.textContent = 'Alokasi Slot';
        const historyHeading = main.querySelector('#yardAuditHistorySection h3');
        if (historyHeading) historyHeading.textContent = 'Riwayat Yard';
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
