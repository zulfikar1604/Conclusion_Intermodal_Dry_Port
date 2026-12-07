/**
 * CIDP Grid.js Integration Layer (Modern-Matte)
 * Mengonversi <table data-cidp-grid="1"> menjadi Grid.js interaktif (sort, search, pagination)
 * sambil menjaga HTML cell, tombol aksi Zero-Reload (action-guard.js), row click handler,
 * dan kompatibilitas filter bawaan halaman (CIDPTableTools).
 */
(function () {
    'use strict';

    var GRID_LANG_ID = {
        search: {
            placeholder: 'Cari data dalam tabel...'
        },
        sort: {
            sortAsc: 'Urutkan menaik',
            sortDesc: 'Urutkan menurun'
        },
        pagination: {
            previous: 'Sebelumnya',
            next: 'Berikutnya',
            navigate: function (page, pages) {
                return 'Halaman ' + page + ' dari ' + pages;
            },
            page: function (page) {
                return 'Halaman ' + page;
            },
            showing: 'Menampilkan',
            of: 'dari',
            to: '-',
            results: 'baris'
        },
        loading: 'Memuat data...',
        noRecordsFound: 'Tidak ada data yang sesuai.',
        error: 'Terjadi kesalahan saat memuat tabel.'
    };

    var registry = typeof WeakMap === 'function' ? new WeakMap() : null;

    function normalizeText(raw) {
        return String(raw || '')
            .replace(/\s+/g, ' ')
            .trim();
    }

    function isPlaceholderRow(tr) {
        if (!tr) return true;
        if (tr.hasAttribute && tr.hasAttribute('data-empty-row')) return true;
        if (tr.dataset && tr.dataset.emptyRow === '1') return true;
        var cells = tr.children;
        if (!cells || cells.length === 0) return true;
        if (cells.length === 1 && cells[0].hasAttribute('colspan')) return true;
        return false;
    }

    function extractHeaders(table) {
        var headers = [];
        var ths = table.querySelectorAll('thead tr th');
        ths.forEach(function (th, idx) {
            var label = normalizeText(th.innerText || th.textContent);
            var forceNoSort = th.dataset && th.dataset.sort === 'false';
            var isIndexCol = /^(no\.?|#)$/i.test(label);
            var isActionCol = /(aksi|sop|tindakan|opsi|eksekusi|cetak|pelunasan|pengambilan|langkah|lanjut|jejak|remote|penyelesaian)/i.test(label) || (th.dataset && th.dataset.colRole === 'actions');
            var isTimestampCol = /(waktu|timestamp|tanggal|jadwal)/i.test(label) || (th.dataset && th.dataset.colRole === 'timestamp');
            var isUtilityCol = isIndexCol || isActionCol;
            var isRightAligned = th.classList.contains('text-right') || th.classList.contains('text-center');
            headers.push({
                index: idx,
                name: label || ('Kolom ' + (idx + 1)),
                sortable: !forceNoSort && !isUtilityCol,
                isIndex: isIndexCol,
                isAction: isActionCol,
                isTimestamp: isTimestampCol,
                align: th.classList.contains('text-right')
                    ? 'right'
                    : (th.classList.contains('text-center') ? 'center' : 'left'),
                thClass: th.className || '',
                isRightAligned: isRightAligned
            });
        });
        return headers;
    }

    function extractRows(table, colCount) {
        var tbody = table.tBodies && table.tBodies[0];
        if (!tbody) return [];
        var metaRows = [];
        var rows = Array.prototype.slice.call(tbody.rows);
        rows.forEach(function (tr) {
            if (isPlaceholderRow(tr)) return;
            var tds = Array.prototype.slice.call(tr.cells);
            if (tds.length === 0) return;

            var cellsText = [];
            var cellsHtml = [];
            for (var c = 0; c < colCount; c++) {
                var td = tds[c];
                if (!td) {
                    cellsText.push('');
                    cellsHtml.push('');
                    continue;
                }
                var txt = normalizeText(td.innerText || td.textContent);
                cellsText.push(txt);
                cellsHtml.push(td.innerHTML);
            }

            metaRows.push({
                tr: tr,
                filteredOut: tr.dataset && tr.dataset.filteredOut === '1',
                hasClick: typeof tr.onclick === 'function' || tr.hasAttribute('onclick'),
                cellsText: cellsText,
                cellsHtml: cellsHtml
            });
        });
        return metaRows;
    }

    function buildVisibleDataset(metaRows) {
        var data = [];
        metaRows.forEach(function (item, ridx) {
            if (item.filteredOut) return;
            data.push(item.cellsText.concat([ridx]));
        });
        return data;
    }

    function buildColumns(headers, metaRowsRef) {
        var cols = headers.map(function (h, colIdx) {
            return {
                name: h.name,
                sort: h.sortable,
                attributes: function (cell, row) {
                    var attrs = {};
                    if (h.align === 'right') {
                        attrs['data-align'] = 'right';
                    } else if (h.align === 'center') {
                        attrs['data-align'] = 'center';
                    }
                    if (h.isAction) {
                        attrs['data-col-role'] = 'actions';
                    } else if (h.isTimestamp) {
                        attrs['data-col-role'] = 'timestamp';
                    } else if (h.isIndex) {
                        attrs['data-col-role'] = 'index';
                    }
                    if (!row && cell === null) {
                        return attrs;
                    }
                    return attrs;
                },
                formatter: function (_cell, row) {
                    var metaRows = metaRowsRef.current;
                    var lastCell = row && row.cells ? row.cells[row.cells.length - 1] : null;
                    var ridx = lastCell ? Number(lastCell.data) : -1;
                    var item = metaRows[ridx];
                    if (!item) return '';
                    var html = item.cellsHtml[colIdx] || '';
                    if (h.isAction && html && html.indexOf('cidp-cell-actions') === -1) {
                        var alignAttr = h.align === 'center' ? 'center' : 'right';
                        html = '<div class="cidp-cell-actions" data-align="' + alignAttr + '">' + html + '</div>';
                    }
                    if (colIdx === 0) {
                        var clickFlag = item.hasClick ? '1' : '0';
                        html = '<span class="hidden" data-cidp-ridx="' + ridx + '" data-cidp-clickable="' + clickFlag + '"></span>' + html;
                    }
                    return window.gridjs.html(html);
                }
            };
        });

        cols.push({
            id: '_cidp_ridx',
            name: '_ridx',
            hidden: true,
            sort: false
        });
        return cols;
    }

    function toggleLegacyLimitControl(table, hide) {
        if (!table.id) return;
        var selector = 'select[data-limit-target="#' + table.id + '"]';
        var selectEl = document.querySelector(selector);
        if (!selectEl) return;
        var wrapper = selectEl.closest('div');
        if (wrapper && wrapper.children.length <= 2) {
            wrapper.classList.toggle('hidden', !!hide);
        } else {
            selectEl.classList.toggle('hidden', !!hide);
        }
    }

    function attachDelegatedRowClick(host, metaRowsRef) {
        if (host.dataset.cidpClickBound === '1') return;
        host.dataset.cidpClickBound = '1';

        host.addEventListener('click', function (ev) {
            if (ev.target.closest('a, button, input, select, textarea, form, label, [data-no-row-click]')) {
                return;
            }
            var gridTr = ev.target.closest('tbody.gridjs-tbody tr.gridjs-tr');
            if (!gridTr) return;
            var marker = gridTr.querySelector('[data-cidp-ridx]');
            if (!marker || marker.dataset.cidpClickable !== '1') return;

            var ridx = Number(marker.dataset.cidpRidx);
            var item = metaRowsRef.current[ridx];
            if (!item || !item.tr) return;

            if (typeof item.tr.onclick === 'function') {
                item.tr.onclick.call(item.tr, ev);
            } else {
                item.tr.click();
            }
        });
    }

    function computeVisibleSignature(metaRows) {
        var parts = [];
        metaRows.forEach(function (item, idx) {
            if (!item.filteredOut) {
                parts.push(idx + ':' + item.cellsText.join('|'));
            }
        });
        return parts.join('\n');
    }

    function unmountTable(table, state) {
        if (!table) return;
        if (state && state.grid) {
            try { state.grid.destroy(); } catch (e) {}
        }
        if (state && state.host && state.host.parentNode) {
            state.host.parentNode.removeChild(state.host);
        }
        table.classList.remove('hidden');
        delete table.dataset.cidpGridMounted;
        toggleLegacyLimitControl(table, false);
        if (registry) {
            registry.delete(table);
        } else {
            delete table._cidpGridState;
        }
    }

    function createFreshGrid(table, host, headers, metaRowsRef) {
        var limitAttr = parseInt(table.dataset.gridLimit || '10', 10);
        var pageLimit = isNaN(limitAttr) || limitAttr <= 0 ? 10 : limitAttr;
        var enableSearch = table.dataset.gridSearch !== 'false';
        var fixedHeader = table.dataset.gridFixedHeader === 'true';

        var grid = new window.gridjs.Grid({
            columns: buildColumns(headers, metaRowsRef),
            data: buildVisibleDataset(metaRowsRef.current),
            search: enableSearch,
            sort: true,
            fixedHeader: fixedHeader,
            pagination: {
                limit: pageLimit,
                summary: true
            },
            language: GRID_LANG_ID,
            className: {
                container: 'cidp-gridjs-container',
                table: 'cidp-gridjs-table',
                th: 'cidp-gridjs-th',
                td: 'cidp-gridjs-td',
                search: 'cidp-gridjs-search',
                footer: 'cidp-gridjs-footer',
                pagination: 'cidp-gridjs-pagination'
            }
        });

        // Lindungi pipeline Grid.js 6.2.0 dari race condition cache saat Search/Sort/Limit terdaftar asinkron
        if (grid && grid.config && grid.config.pipeline) {
            var pipe = grid.config.pipeline;
            if (typeof pipe.register === 'function') {
                var origRegister = pipe.register.bind(pipe);
                pipe.register = function () {
                    this.lastProcessorIndexUpdated = -1;
                    return origRegister.apply(this, arguments);
                };
            }
            if (typeof pipe.process === 'function') {
                var origProcess = pipe.process.bind(pipe);
                pipe.process = function () {
                    var steps = this.steps || [];
                    for (var si = 0; si < steps.length; si++) {
                        if (!this.cache || !this.cache.has(steps[si].id)) {
                            this.lastProcessorIndexUpdated = Math.min(
                                typeof this.lastProcessorIndexUpdated === 'number' ? this.lastProcessorIndexUpdated : -1,
                                si - 1
                            );
                            if (this.lastProcessorIndexUpdated > si || si === 0) {
                                this.lastProcessorIndexUpdated = -1;
                            }
                            break;
                        }
                    }
                    return origProcess.apply(this, arguments);
                };
            }
            if (typeof pipe.on === 'function') {
                pipe.on('error', function () {
                    var curState = registry ? registry.get(table) : table._cidpGridState;
                    if (curState) unmountTable(table, curState);
                });
            }
        }

        host.innerHTML = '';
        grid.render(host);
        return grid;
    }

    function mountTable(table) {
        if (!table || typeof window.gridjs === 'undefined') return null;

        var headers = extractHeaders(table);
        if (headers.length === 0) return null;

        var metaRows = extractRows(table, headers.length);
        var visibleData = buildVisibleDataset(metaRows);
        // Jangan ganti tabel kosong awal (biarkan banner empty state bawaan tampil)
        if (metaRows.length === 0 || visibleData.length === 0) {
            if (registry && registry.has(table)) {
                unmountTable(table, registry.get(table));
            } else if (table._cidpGridState) {
                unmountTable(table, table._cidpGridState);
            }
            return null;
        }

        if ((registry && registry.has(table)) || table._cidpGridState) {
            refreshForTable(table);
            return registry ? registry.get(table) : table._cidpGridState;
        }

        var metaRowsRef = { current: metaRows };
        var host = document.createElement('div');
        host.className = 'cidp-grid-host';

        table.classList.add('hidden');
        table.dataset.cidpGridMounted = '1';
        table.parentNode.insertBefore(host, table.nextSibling);
        toggleLegacyLimitControl(table, true);

        attachDelegatedRowClick(host, metaRowsRef);
        var grid;
        try {
            grid = createFreshGrid(table, host, headers, metaRowsRef);
        } catch (err) {
            unmountTable(table, { host: host });
            return null;
        }

        var state = {
            table: table,
            host: host,
            grid: grid,
            headers: headers,
            metaRowsRef: metaRowsRef,
            lastVisibleSig: computeVisibleSignature(metaRows)
        };

        if (registry) {
            registry.set(table, state);
        } else {
            table._cidpGridState = state;
        }
        return state;
    }

    function refreshForTable(tableOrSelector) {
        var table = typeof tableOrSelector === 'string'
            ? document.querySelector(tableOrSelector)
            : tableOrSelector;
        if (!table) return;

        var state = registry ? registry.get(table) : table._cidpGridState;
        if (!state) {
            mountTable(table);
            return;
        }

        var updatedRows = extractRows(table, state.headers.length);
        var visibleData = buildVisibleDataset(updatedRows);
        if (updatedRows.length === 0 || visibleData.length === 0) {
            unmountTable(table, state);
            return;
        }

        var nextSig = computeVisibleSignature(updatedRows);
        if (state.lastVisibleSig === nextSig) {
            return;
        }
        state.lastVisibleSig = nextSig;

        var prevSearchEl = state.host ? state.host.querySelector('.gridjs-search-input') : null;
        var prevSearchVal = prevSearchEl ? prevSearchEl.value : '';

        state.metaRowsRef.current = updatedRows;
        if (state.grid) {
            try { state.grid.destroy(); } catch (e) {}
        }
        try {
            state.grid = createFreshGrid(table, state.host, state.headers, state.metaRowsRef);
            if (prevSearchVal) {
                var nextSearchEl = state.host.querySelector('.gridjs-search-input');
                if (nextSearchEl) {
                    nextSearchEl.value = prevSearchVal;
                    nextSearchEl.dispatchEvent(new Event('input', { bubbles: true }));
                }
            }
        } catch (err) {
            unmountTable(table, state);
        }
    }

    function initAll() {
        if (typeof window.gridjs === 'undefined') return;
        var tables = document.querySelectorAll('table[data-cidp-grid="1"]');
        tables.forEach(function (table) {
            if (table.dataset.cidpGridMounted === '1' && ((registry && registry.has(table)) || table._cidpGridState)) {
                refreshForTable(table);
            } else {
                mountTable(table);
            }
        });
    }

    window.CIDPGrid = {
        initAll: initAll,
        mountTable: mountTable,
        refreshForTable: refreshForTable
    };

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', initAll);
    } else {
        initAll();
    }
})();
