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

    function setText(selector, replacement) {
        document.querySelectorAll(selector).forEach((element) => {
            element.textContent = replacement;
        });
    }

    function hideElements(selectors) {
        selectors.forEach((selector) => {
            document.querySelectorAll(selector).forEach((element) => element.classList.add('hidden'));
        });
    }

    function declutterNextStep() {
        const main = document.querySelector('main');
        if (!main) return;

        // Gate: keep lane, status, anomaly and action buttons; remove long explanatory helpers.
        hideElements([
            '#gateHeaderDescription',
            '#gateTechnicalExplanation',
            '.segment-legend',
            '[data-gate-copy="explanation"]'
        ]);

        setText('#gatePageHeading', 'Gerbang & EIR');

        main.querySelectorAll('p, div, span').forEach((element) => {
            if (element.children.length !== 0) return;
            const copy = element.textContent.trim();
            if (copy.startsWith('Halaman ini khusus') || copy.startsWith('Data Real-Time') || copy.startsWith('Segment Legend')) {
                element.classList.add('hidden');
            }
        });

        // CFS: shorten process descriptions and hide technical implementation footers.
        setText('#cfsPageHeading', 'Gudang CFS');
        setText('#cfsWorkPanelHeading', 'Work Order CFS');
        setText('#cfsHistoryHeading', 'Riwayat CFS');
        hideElements([
            '[data-cfs-copy="process-explanation"]',
            '[data-cfs-copy="database-sync"]'
        ]);

        // Customs: preserve lane status and clearance data, shorten headings.
        setText('#customsPageHeading', 'Bea Cukai');
        setText('#customsReleaseHeading', 'Status Pabean');
        setText('#customsBehandleHeading', 'Pemeriksaan Fisik');
        hideElements([
            '[data-customs-copy="workflow"]',
            '[data-customs-copy="technical-explanation"]'
        ]);

        // Digital Twin remains focused on views and live telemetry.
        setText('#twinPageHeading', 'Digital Twin');
        hideElements(['[data-twin-copy="description"]']);

        // Billing: retain invoice value, status and actions; remove explanatory tariff copy.
        setText('#billingPageHeading', 'Billing');
        hideElements([
            '[data-billing-copy="erp-description"]',
            '[data-billing-copy="calculation-explanation"]'
        ]);
    }

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', declutterNextStep, { once: true });
    } else {
        declutterNextStep();
    }
})();
</script>
