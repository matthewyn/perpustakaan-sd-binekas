<?= $this->extend("layout") ?>
<?= $this->section("content") ?>

<style>
.page-item.active .page-link {
    background-color: #f4f4f4;
    border-color: #dee2e6;
    color: white;
}
.result-success {
    background: #d4edda;
    border-left: 4px solid #28a745;
    padding: 1rem;
    border-radius: 4px;
    margin-top: 1rem;
    animation: slideIn 0.3s ease;
}
.result-error {
    background: #f8d7da;
    border-left: 4px solid #dc3545;
    padding: 1rem;
    border-radius: 4px;
    margin-top: 1rem;
    animation: slideIn 0.3s ease;
}
@keyframes slideIn {
    from { opacity: 0; transform: translateY(-10px); }
    to   { opacity: 1; transform: translateY(0); }
}
</style>

<div class="container mt-4">
    <nav aria-label="breadcrumb">
        <ol class="breadcrumb mt-3">
            <li class="breadcrumb-item"><a href="<?= base_url() ?>">Katalog</a></li>
            <li class="breadcrumb-item"><a href="#">Form</a></li>
            <li class="breadcrumb-item active" aria-current="page">Peminjaman Otomatis</li>
        </ol>
    </nav>

    <!-- Form Scan -->
    <div class="card border-light shadow-sm">
        <div class="card-header bg-primary text-white">
            <h5 class="mb-0"><i class="bi bi-upc-scan"></i> Peminjaman / Pengembalian Otomatis</h5>
        </div>
        <div class="card-body">
            <div class="alert alert-info" role="alert">
                <i class="bi bi-info-circle"></i> <strong>Cara Pakai:</strong><br>
                1. Scan kartu RFID <strong>user</strong> (siswa / guru)<br>
                2. Scan kartu RFID <strong>buku</strong><br>
                3. Sistem otomatis mendeteksi peminjaman atau pengembalian
            </div>

            <form id="formScan">
                <div class="mb-3">
                    <label for="user_uid" class="form-label required">
                        <i class="bi bi-person-badge"></i> UID Kartu User
                    </label>
                    <input type="text" id="user_uid" class="form-control"
                           placeholder="Tap kartu RFID user di sini"
                           autocomplete="off" required>
                    <small class="text-muted">Scan kartu RFID milik siswa atau guru</small>
                </div>

                <div class="mb-3">
                    <label for="uid" class="form-label required">
                        <i class="bi bi-upc-scan"></i> UID Kartu Buku
                    </label>
                    <input type="text" id="uid" class="form-control uid-input"
                           placeholder="Tap kartu RFID buku di sini"
                           autocomplete="off" required>
                    <small class="text-muted">Focus akan otomatis kembali ke field ini setelah scan</small>
                </div>

                <div class="d-grid gap-2">
                    <button type="submit" id="btnScan" class="btn btn-primary btn-lg">
                        <i class="bi bi-check-circle"></i> Proses Scan
                    </button>
                    <button type="button" id="btnReset" class="btn btn-outline-secondary">
                        <i class="bi bi-arrow-clockwise"></i> Reset Form
                    </button>
                </div>
            </form>

            <div id="result"></div>
        </div>
    </div>

    <!-- List Peminjaman -->
    <div class="card border-light mt-4">
        <div class="card-header d-flex align-items-center justify-content-between">
            List peminjaman
            <i class="bi bi-chevron-down" id="chevronPeminjaman" type="button"
               data-bs-toggle="collapse" data-bs-target="#collapsePeminjaman"
               aria-expanded="false"></i>
        </div>
        <div class="card-body">
            <div class="collapse" id="collapsePeminjaman">
                <div class="d-flex justify-content-end mb-3">
                    <div class="input-group input-group-sm" style="width: 250px;">
                        <input type="text" id="searchPeminjaman" class="form-control" placeholder="Cari Nama/Buku...">
                        <button class="btn btn-outline-success" type="button" id="cariPeminjaman">
                            <i class="bi bi-search"></i>
                        </button>
                    </div>
                </div>
                <table class="table table-hover table-striped">
                    <thead>
                        <tr>
                            <th scope="col">#</th>
                            <th scope="col">Nama</th>
                            <th scope="col">Buku</th>
                            <th scope="col">Kelas</th>
                            <th scope="col">Tanggal</th>
                        </tr>
                    </thead>
                    <tbody id="tbodyBorrowings">
                        <tr><td colspan="5" class="text-center">Memuat data...</td></tr>
                    </tbody>
                </table>
                <nav aria-label="Pagination untuk peminjaman">
                    <ul class="pagination" id="paginationBorrowings"></ul>
                </nav>
            </div>
        </div>
    </div>

    <!-- List Pengembalian -->
    <div class="card border-light mt-4">
        <div class="card-header d-flex align-items-center justify-content-between">
            List pengembalian
            <i class="bi bi-chevron-down" id="chevronPengembalian" type="button"
               data-bs-toggle="collapse" data-bs-target="#collapsePengembalian"
               aria-expanded="false"></i>
        </div>
        <div class="card-body">
            <div class="collapse" id="collapsePengembalian">
                <div class="d-flex justify-content-end mb-3">
                    <div class="input-group input-group-sm" style="width: 250px;">
                        <input type="text" id="searchPengembalian" class="form-control" placeholder="Cari Nama/Buku...">
                        <button class="btn btn-outline-success" type="button" id="cariPengembalian">
                            <i class="bi bi-search"></i>
                        </button>
                    </div>
                </div>
                <table class="table table-hover table-striped">
                    <thead>
                        <tr>
                            <th scope="col">#</th>
                            <th scope="col">Nama</th>
                            <th scope="col">Buku</th>
                            <th scope="col">Kelas</th>
                            <th scope="col">Tanggal</th>
                        </tr>
                    </thead>
                    <tbody id="tbodyReturns">
                        <tr><td colspan="5" class="text-center">Memuat data...</td></tr>
                    </tbody>
                </table>
                <nav aria-label="Pagination untuk pengembalian">
                    <ul class="pagination" id="paginationReturns"></ul>
                </nav>
            </div>
        </div>
    </div>
</div>

<script>
document.addEventListener('DOMContentLoaded', function () {
    const tables = {
        borrowings: { page: 1, totalPages: 1, query: '', body: 'tbodyBorrowings', pagination: 'paginationBorrowings' },
        returns: { page: 1, totalPages: 1, query: '', body: 'tbodyReturns', pagination: 'paginationReturns' }
    };
    let historyRequest = null;
    let searchTimer = null;
    let resultTimer = null;
    let processing = false;

    function escapeHtml(text) {
        const map = { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#039;' };
        return String(text ?? '').replace(/[&<>"']/g, char => map[char]);
    }

    for (const [collapse, chevron] of [['collapsePeminjaman', 'chevronPeminjaman'], ['collapsePengembalian', 'chevronPengembalian']]) {
        const element = document.getElementById(collapse);
        element.addEventListener('show.bs.collapse', () => document.getElementById(chevron).classList.replace('bi-chevron-down', 'bi-chevron-up'));
        element.addEventListener('hide.bs.collapse', () => document.getElementById(chevron).classList.replace('bi-chevron-up', 'bi-chevron-down'));
    }

    async function refreshHistory() {
        clearTimeout(searchTimer);
        if (historyRequest) historyRequest.abort();
        const request = new AbortController();
        historyRequest = request;
        const params = new URLSearchParams({
            borrow_page: tables.borrowings.page, return_page: tables.returns.page,
            borrow_search: tables.borrowings.query, return_search: tables.returns.query
        });
        try {
            const response = await fetch("<?= base_url('automate/history') ?>?" + params, { signal: request.signal });
            const data = await response.json();
            if (historyRequest !== request || request.signal.aborted) return;
            if (!response.ok || !data.success) throw new Error(data.message || 'Riwayat transaksi gagal dimuat');
            for (const [type, state] of Object.entries(tables)) {
                const page = data[type];
                state.page = page.page;
                state.totalPages = page.totalPages;
                document.getElementById(state.body).innerHTML = page.transactions.map((row, index) => `
                    <tr${type === 'borrowings' && row.status === 'active' ? ' class="table-danger"' : ''}>
                        <th scope="row">${(state.page - 1) * 25 + index + 1}</th>
                        <td>${escapeHtml(row.user_name || '-')}</td>
                        <td>${escapeHtml(row.book_title || '-')}</td>
                        <td>${escapeHtml(row.user_class_name || '-')}</td>
                        <td>${escapeHtml(row.tanggal || '-')}</td>
                    </tr>`).join('') || `<tr><td colspan="5" class="text-center">${state.query ? 'Tidak ada hasil pencarian.' : type === 'borrowings' ? 'Belum ada data peminjaman.' : 'Belum ada data pengembalian.'}</td></tr>`;
                document.getElementById(state.pagination).innerHTML = generatePaginationHTML(state.page, state.totalPages, type);
            }
        } catch (error) {
            if (error.name === 'AbortError' || historyRequest !== request) return;
            for (const state of Object.values(tables)) {
                document.getElementById(state.body).innerHTML = '<tr><td colspan="5" class="text-center">Gagal memuat data. Silakan coba lagi.</td></tr>';
            }
        }
    }

    function generatePaginationHTML(currentPage, totalPages, type) {
        const maxPagesToShow = 5;
        let startPage = Math.max(1, currentPage - Math.floor(maxPagesToShow / 2));
        let endPage   = Math.min(totalPages, startPage + maxPagesToShow - 1);
        if (endPage - startPage < maxPagesToShow - 1) startPage = Math.max(1, endPage - maxPagesToShow + 1);

        let html = '';

        html += currentPage > 1
            ? `<li class="page-item"><a href="#" class="page-link text-secondary pagination-prev" data-type="${type}" data-page="${currentPage - 1}">Previous</a></li>`
            : `<li class="page-item disabled"><a class="page-link text-secondary">Previous</a></li>`;

        if (startPage > 1) {
            html += `<li class="page-item"><a href="#" class="page-link text-secondary pagination-page" data-type="${type}" data-page="1">1</a></li>`;
            if (startPage > 2) html += `<li class="page-item disabled"><a class="page-link">...</a></li>`;
        }
        for (let i = startPage; i <= endPage; i++) {
            html += i === currentPage
                ? `<li class="page-item active"><a class="page-link text-secondary" href="#" aria-current="page">${i}</a></li>`
                : `<li class="page-item"><a href="#" class="page-link text-secondary pagination-page" data-type="${type}" data-page="${i}">${i}</a></li>`;
        }
        if (endPage < totalPages) {
            if (endPage < totalPages - 1) html += `<li class="page-item disabled"><a class="page-link">...</a></li>`;
            html += `<li class="page-item"><a href="#" class="page-link text-secondary pagination-page" data-type="${type}" data-page="${totalPages}">${totalPages}</a></li>`;
        }

        html += currentPage < totalPages
            ? `<li class="page-item"><a href="#" class="page-link text-secondary pagination-next" data-type="${type}" data-page="${currentPage + 1}">Next</a></li>`
            : `<li class="page-item disabled"><a class="page-link text-secondary">Next</a></li>`;

        return html;
    }


    for (const [type, inputId, buttonId] of [['borrowings', 'searchPeminjaman', 'cariPeminjaman'], ['returns', 'searchPengembalian', 'cariPengembalian']]) {
        const state = tables[type];
        const input = document.getElementById(inputId);
        function search(immediate = false) {
            state.query = input.value.toLowerCase().trim();
            state.page = 1;
            clearTimeout(searchTimer);
            if (historyRequest) historyRequest.abort();
            if (immediate) refreshHistory();
            else searchTimer = setTimeout(refreshHistory, 250);
        }
        input.addEventListener('input', () => search());
        document.getElementById(buttonId).addEventListener('click', () => search(true));
        document.getElementById(state.pagination).addEventListener('click', event => {
            const link = event.target.closest('a[data-page]');
            if (!link) return;
            event.preventDefault();
            state.page = Number(link.dataset.page);
            refreshHistory();
        });
    }

    const formScan = document.getElementById('formScan');
    const uidInput = document.getElementById('uid');
    const userUidInput = document.getElementById('user_uid');
    const btnScan = document.getElementById('btnScan');
    const btnReset = document.getElementById('btnReset');
    userUidInput.addEventListener('blur', function () {
        if (!processing && this.value.trim()) uidInput.focus();
    });
    btnReset.addEventListener('click', () => {
        if (processing) return;
        formScan.reset();
        clearTimeout(resultTimer);
        document.getElementById('result').replaceChildren();
        userUidInput.focus();
    });
    formScan.addEventListener('submit', async function(event) {
        event.preventDefault();
        if (processing) return;
        const uid = uidInput.value.trim();
        const userUid = userUidInput.value.trim();
        if (!uid || !userUid) { showResult('error', 'UID buku dan UID user wajib diisi!'); return; }
        processing = true;
        btnScan.disabled = true;
        btnReset.disabled = true;
        uidInput.readOnly = true;
        userUidInput.readOnly = true;
        btnScan.innerHTML = '<span class="spinner-border spinner-border-sm"></span> Memproses...';
        try {
            const response = await fetch("<?= base_url('automate/process') ?>", {
                method: 'POST', headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
                body: new URLSearchParams({ uid, user_uid: userUid })
            });
            const data = await response.json();
            if (!response.ok || !data.success) {
                if (response.status >= 500) refreshHistory();
                throw new Error(data.message || 'Transaksi gagal diproses');
            }
            const type = data.type === 'return' ? 'Pengembalian' : 'Peminjaman';
            const trustInfo = data.trust_score != null ? `<br><i class="bi bi-award"></i> Trust Score: ${escapeHtml(data.trust_score)}` : '';
            const maxInfo = data.max_borrow != null ? ` (Max: ${escapeHtml(data.max_borrow)} buku)` : '';
            const dueInfo = data.due_date ? `<br><i class="bi bi-calendar"></i> Jatuh Tempo: ${escapeHtml(data.due_date)}` : '';
            showResult('success', `<strong>${type} Berhasil!</strong><br>
                <i class="bi bi-person"></i> User: ${escapeHtml(data.user || '-')}${trustInfo}${maxInfo}<br>
                <i class="bi bi-book"></i> Buku: ${escapeHtml(data.book || '-')}${dueInfo}<br>${escapeHtml(data.message || '')}`);
            uidInput.value = '';
            refreshHistory();
        } catch (error) {
            showResult('error', escapeHtml(error.message || 'Terjadi kesalahan koneksi'));
        } finally {
            processing = false;
            btnScan.disabled = false;
            btnReset.disabled = false;
            uidInput.readOnly = false;
            userUidInput.readOnly = false;
            btnScan.innerHTML = '<i class="bi bi-check-circle"></i> Proses Scan';
            uidInput.focus();
        }
    });

    function showResult(type, message) {
        clearTimeout(resultTimer);
        const alertClass = type === 'success' ? 'result-success' : 'result-error';
        const icon = type === 'success' ? 'bi-check-circle' : 'bi-x-circle';
        document.getElementById('result').innerHTML = `<div class="${alertClass}"><i class="bi ${icon}"></i> ${message}</div>`;
        resultTimer = setTimeout(() => document.getElementById('result').replaceChildren(), 5000);
    }
    refreshHistory();
    userUidInput.focus();
});
</script>

<?= $this->endSection() ?>
