<?= $this->extend("layout") ?>
<?= $this->section("content") ?>
<style>
    .page-item.active .page-link {
        background-color: #f4f4f4;
        border-color: #dee2e6;
        color: white;
    }
    .selection-box {
        border: 1px solid #dee2e6;
        border-radius: 4px;
        padding: 10px;
        max-height: 300px;
        overflow-y: auto;
    }
    .selection-item {
        padding: 8px;
        margin-bottom: 5px;
        background: #f8f9fa;
        border-radius: 4px;
        cursor: pointer;
        display: flex;
        align-items: center;
        gap: 8px;
        transition: background 0.2s;
    }
    .selection-item:hover {
        background: #e9ecef;
    }
    .selection-item input[type="checkbox"] {
        cursor: pointer;
    }
    .required::after {
        content: "*";
        color: red;
        margin-left: 2px;
    }
</style>

<div class="container mt-4">
    <nav aria-label="breadcrumb">
        <ol class="breadcrumb mt-3">
            <li class="breadcrumb-item"><a href="<?= base_url() ?>">Katalog</a></li>
            <li class="breadcrumb-item active">Manajemen Kelas</li>
        </ol>
    </nav>

    <div class="d-flex justify-content-end gap-2 mt-4">
        <button type="button" class="btn btn-outline-danger btn-sm" id="btnHapusSiswaKelas6">
            <i class="bi bi-trash"></i> Hapus Siswa Kelas 6
        </button>
        <button type="button" class="btn btn-outline-secondary btn-sm" id="btnResetKelas">
            <i class="bi bi-arrow-counterclockwise"></i> Reset Kelas
        </button>
        <button type="button" class="btn btn-primary btn-sm" id="btnTambahKelas">
            <i class="bi bi-plus"></i> Tambah Kelas
        </button>
    </div>

    <div class="card border-light mt-4">
        <div class="card-header d-flex align-items-center justify-content-between">
            List Kelas
            <i class="bi bi-chevron-down" type="button" data-bs-toggle="collapse" 
               data-bs-target="#collapseKelas"></i>
        </div>
        <div class="card-body">
            <div class="collapse show" id="collapseKelas">
                <div class="input-group input-group-sm mb-3 justify-content-end">
                    <input type="text" id="searchKelas" class="form-control" 
                           placeholder="Cari Nama Kelas" style="max-width: 250px;">
                    <button class="btn btn-success" type="button">Cari</button>
                </div>
                <div class="table-responsive">
                    <table class="table table-hover table-striped">
                        <thead>
                            <tr>
                                <th>#</th>
                                <th>Nama Kelas</th>
                                <th>Jumlah Siswa</th>
                                <th>Tanggal Dibuat</th>
                                <th>Aksi</th>
                            </tr>
                        </thead>
                        <tbody id="kelasTableBody">
                            <?php
                            $i = 1;
                            foreach ($classes as $class): ?>
                                <tr data-class-id="<?= $class["id"] ?>">
                                    <td><?= $i++ ?></td>
                                    <td><?= esc(
                                        $class["nama_kelas"] ?? "-"
                                    ) ?></td>
                                    <td><?= $class["student_count"] ??
                                        0 ?> siswa</td>
                                    <td><?= isset($class["created_at"])
                                        ? date(
                                            "d/m/Y",
                                            strtotime($class["created_at"])
                                        )
                                        : "-" ?></td>
                                    <td>
                                        <button class="btn btn-sm btn-info btn-view-class">Detail</button>
                                        <button class="btn btn-sm btn-warning btn-edit-class">Edit</button>
                                        <button class="btn btn-sm btn-danger btn-delete-class">Hapus</button>
                                    </td>
                                </tr>
                            <?php endforeach;
                            ?>
                        </tbody>
                    </table>
                </div>
            </div>
        </div>
    </div>
</div>

<div class="modal fade" id="deleteStudentsClassModal" tabindex="-1">
  <div class="modal-dialog">
    <form id="deleteStudentsClassForm" class="modal-content">
      <div class="modal-header">
        <h5 class="modal-title">Hapus Siswa Kelas 6</h5>
        <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
      </div>
      <div class="modal-body">
        <div class="mb-3">
            <label for="deleteStudentsClassId" class="form-label required">Pilih Kelas</label>
            <select id="deleteStudentsClassId" name="class_id" class="form-select" required>
                <option value="">Pilih kelas 6</option>
                <?php foreach (($gradeSixClasses ?? []) as $class): ?>
                    <option value="<?= $class["id"] ?>">
                        <?= esc($class["nama_kelas"] ?? "-") ?> (<?= $class["student_count"] ?? 0 ?> siswa)
                    </option>
                <?php endforeach; ?>
            </select>
        </div>
      </div>
      <div class="modal-footer">
        <button type="submit" class="btn btn-danger">Hapus Siswa</button>
        <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Batal</button>
      </div>
    </form>
  </div>
</div>

<div class="modal fade" id="addKelasModal" tabindex="-1">
  <div class="modal-dialog">
    <form id="kelasForm" class="modal-content">
      <div class="modal-header">
        <h5 class="modal-title">Tambah Kelas</h5>
        <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
      </div>
      <div class="modal-body">
        <div class="mb-3">
            <label for="namaKelas" class="form-label required">Nama Kelas</label>
            <input type="text" name="nama_kelas" id="namaKelas" class="form-control" 
                   placeholder="Contoh: Kelas 7A" required>
        </div>
      </div>
      <div class="modal-footer">
        <button type="submit" class="btn btn-primary">Simpan</button>
        <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Batal</button>
      </div>
    </form>
  </div>
</div>

<div class="modal fade" id="editKelasModal" tabindex="-1">
  <div class="modal-dialog modal-xl">
    <form id="editKelasForm" class="modal-content">
      <div class="modal-header">
        <h5 class="modal-title">Edit Kelas</h5>
        <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
      </div>
      <div class="modal-body">
        <input type="hidden" id="editKelasId" name="id">
        
        <div class="mb-3">
            <label for="editNamaKelas" class="form-label required">Nama Kelas</label>
            <input type="text" name="nama_kelas" id="editNamaKelas" class="form-control" required>
        </div>

        <div class="mb-4">
            <h6 class="mb-3">Atur Siswa</h6>
            <div class="row">
                <div class="col-md-6">
                    <label class="form-label">Siswa Tersedia</label>
                    <input type="text" id="searchAvailableStudents" class="form-control form-control-sm mb-2" placeholder="Cari siswa...">
                    <div class="selection-box" id="availableStudents"></div>
                </div>
                <div class="col-md-6">
                    <label class="form-label">Siswa di Kelas Ini</label>
                    <input type="text" id="searchAssignedStudents" class="form-control form-control-sm mb-2" placeholder="Cari siswa...">
                    <div class="selection-box" id="assignedStudents"></div>
                </div>
            </div>
        </div>
      </div>
      <div class="modal-footer">
        <button type="submit" class="btn btn-primary">Simpan Perubahan</button>
        <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Batal</button>
      </div>
    </form>
  </div>
</div>

<div class="modal fade" id="detailKelasModal" tabindex="-1">
  <div class="modal-dialog modal-lg">
    <div class="modal-content">
      <div class="modal-header">
        <h5 class="modal-title">Detail Kelas: <span id="detailNamaKelas"></span></h5>
        <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
      </div>
      <div class="modal-body">
        <div class="row">
            <div class="col-md-12">
                <h6>Daftar Siswa (<span id="detailStudentCount">0</span>)</h6>
                <div class="list-group" id="detailStudentsList"></div>
            </div>
        </div>
      </div>
    </div>
  </div>
</div>

<script>
document.addEventListener('DOMContentLoaded', function() {
    const addModal = bootstrap.Modal.getOrCreateInstance(document.getElementById('addKelasModal'));
    const editModal = bootstrap.Modal.getOrCreateInstance(document.getElementById('editKelasModal'));
    const detailModal = bootstrap.Modal.getOrCreateInstance(document.getElementById('detailKelasModal'));
    const deleteStudentsClassModal = bootstrap.Modal.getOrCreateInstance(document.getElementById('deleteStudentsClassModal'));
    let currentClassId = null;
    let memberRequest = null;
    const pendingActions = new Set();

    async function requestJson(url, options = {}) {
        const response = await fetch(url, options);
        const data = await response.json().catch(() => null);
        if (!response.ok || !data || !data.success) {
            throw new Error(data?.message || 'Permintaan gagal. Silakan coba lagi.');
        }
        return data;
    }

    async function mutate(key, url, body, button, onSuccess) {
        if (pendingActions.has(key)) return;
        pendingActions.add(key);
        if (button) button.disabled = true;
        let succeeded = false;
        try {
            const data = await requestJson(url, { method: 'POST', body });
            succeeded = true;
            onSuccess?.();
            showToast(data.message || 'Perubahan berhasil disimpan', 'success');
            setTimeout(() => location.reload(), 1500);
        } catch (error) {
            showToast(error.message, 'error');
        } finally {
            if (!succeeded) {
                pendingActions.delete(key);
                if (button) button.disabled = false;
            }
        }
    }

    document.getElementById('btnTambahKelas').addEventListener('click', () => {
        document.getElementById('kelasForm').reset();
        addModal.show();
    });
    document.getElementById('btnHapusSiswaKelas6').addEventListener('click', () => {
        document.getElementById('deleteStudentsClassForm').reset();
        deleteStudentsClassModal.show();
    });
    document.getElementById('deleteStudentsClassForm').addEventListener('submit', function(e) {
        e.preventDefault();
        const select = document.getElementById('deleteStudentsClassId');
        const className = select.options[select.selectedIndex]?.textContent.trim() || 'kelas ini';
        if (!select.value || !confirm(`Yakin ingin menghapus seluruh data siswa dari ${className}?`)) return;
        mutate('delete-students', "<?= base_url('classes/delete-students') ?>", new FormData(this), this.querySelector('[type="submit"]'), () => deleteStudentsClassModal.hide());
    });
    document.getElementById('btnResetKelas').addEventListener('click', function() {
        if (!confirm('Yakin ingin melepas seluruh siswa dari kelasnya?')) return;
        mutate('reset', "<?= base_url('classes/reset-students') ?>", undefined, this);
    });
    document.getElementById('kelasForm').addEventListener('submit', function(e) {
        e.preventDefault();
        const formData = new FormData(this);
        const name = String(formData.get('nama_kelas') || '').trim();
        if (!name) {
            showToast('Nama kelas wajib diisi dan tidak boleh hanya berisi spasi.', 'error');
            document.getElementById('namaKelas').focus();
            return;
        }
        formData.set('nama_kelas', name);
        mutate('add', "<?= base_url('classes/add') ?>", formData, this.querySelector('[type="submit"]'), () => addModal.hide());
    });

    async function loadMembers(classId, forEdit) {
        if (memberRequest) memberRequest.abort();
        const request = new AbortController();
        memberRequest = request;
        try {
            const suffix = forEdit ? '?include_available=1' : '';
            const data = await requestJson("<?= base_url('classes/getClassMembers') ?>/" + encodeURIComponent(classId) + suffix, { signal: request.signal });
            if (memberRequest !== request || request.signal.aborted) return;
            if (forEdit) {
                currentClassId = classId;
                document.getElementById('editKelasId').value = classId;
                document.getElementById('editNamaKelas').value = data.class.nama_kelas;
                document.getElementById('searchAvailableStudents').value = '';
                document.getElementById('searchAssignedStudents').value = '';
                renderStudentBox('availableStudents', data.available_students || [], false);
                renderStudentBox('assignedStudents', data.students || [], true);
                editModal.show();
            } else {
                document.getElementById('detailNamaKelas').textContent = data.class.nama_kelas;
                document.getElementById('detailStudentCount').textContent = data.students.length;
                const list = document.getElementById('detailStudentsList');
                list.replaceChildren();
                for (const student of data.students) {
                    const item = document.createElement('div');
                    item.className = 'list-group-item';
                    item.textContent = `${student.nama} (${student.nisn})`;
                    list.appendChild(item);
                }
                if (!data.students.length) list.innerHTML = '<div class="text-muted">Tidak ada siswa</div>';
                detailModal.show();
            }
        } catch (error) {
            if (error.name !== 'AbortError' && memberRequest === request) showToast(error.message, 'error');
        }
    }

    function renderStudentBox(boxId, students, assigned) {
        const box = document.getElementById(boxId);
        const fragment = document.createDocumentFragment();
        for (const student of students) {
            const item = document.createElement('div');
            item.className = 'selection-item';
            const input = document.createElement('input');
            input.type = 'checkbox';
            input.value = student.id;
            input.className = assigned ? 'student-checkbox-assigned' : 'student-checkbox-available';
            input.checked = assigned;
            const label = document.createElement('span');
            label.textContent = `${student.nama} (${student.nisn})`;
            item.append(input, label);
            fragment.appendChild(item);
        }
        box.replaceChildren(fragment);
        ensureEmptyMessage(box, assigned);
    }

    function ensureEmptyMessage(box, assigned) {
        if (!box.querySelector('.selection-item')) {
            box.innerHTML = `<div class="text-muted">${assigned ? 'Belum ada siswa' : 'Tidak ada siswa tersedia'}</div>`;
        }
    }

    for (const assigned of [false, true]) {
        const box = document.getElementById(assigned ? 'assignedStudents' : 'availableStudents');
        box.addEventListener('change', function(event) {
            const input = event.target;
            if (!input.matches('input[type="checkbox"]')) return;
            const target = document.getElementById(input.checked ? 'assignedStudents' : 'availableStudents');
            target.querySelector('.text-muted')?.remove();
            input.className = input.checked ? 'student-checkbox-assigned' : 'student-checkbox-available';
            const item = input.closest('.selection-item');
            target.appendChild(item);
            ensureEmptyMessage(box, assigned);
            filterStudentBox(target);
        });
        document.getElementById(assigned ? 'searchAssignedStudents' : 'searchAvailableStudents').addEventListener('input', () => filterStudentBox(box));
    }

    function filterStudentBox(box) {
        const input = document.getElementById(box.id === 'assignedStudents' ? 'searchAssignedStudents' : 'searchAvailableStudents');
        const query = input.value.toLowerCase();
        box.querySelectorAll('.selection-item').forEach(item => {
            item.style.display = item.textContent.toLowerCase().includes(query) ? '' : 'none';
        });
    }

    document.getElementById('editKelasForm').addEventListener('submit', function(e) {
        e.preventDefault();
        if (!currentClassId) return;
        const name = document.getElementById('editNamaKelas').value.trim();
        if (!name) { showToast('Nama kelas harus diisi', 'error'); return; }
        const studentIds = Array.from(document.querySelectorAll('.student-checkbox-assigned:checked'), cb => cb.value);
        const formData = new FormData();
        formData.set('nama_kelas', name);
        formData.set('student_ids', JSON.stringify(studentIds));
        mutate('edit', "<?= base_url('classes/update') ?>/" + encodeURIComponent(currentClassId), formData, this.querySelector('[type="submit"]'), () => editModal.hide());
    });

    document.getElementById('kelasTableBody').addEventListener('click', function(event) {
        const button = event.target.closest('button');
        const row = button?.closest('tr[data-class-id]');
        if (!row) return;
        const id = row.dataset.classId;
        if (button.matches('.btn-edit-class')) loadMembers(id, true);
        else if (button.matches('.btn-view-class')) loadMembers(id, false);
        else if (button.matches('.btn-delete-class') && confirm('Yakin ingin menghapus kelas ini?')) {
            mutate('delete-' + id, "<?= base_url('classes/delete') ?>/" + encodeURIComponent(id), undefined, button);
        }
    });
    const classRows = Array.from(document.querySelectorAll('#kelasTableBody tr'), row => ({ row, text: row.textContent.toLowerCase() }));
    const search = document.getElementById('searchKelas');
    function filterClasses() {
        const query = search.value.toLowerCase();
        classRows.forEach(({row, text}) => { row.style.display = text.includes(query) ? '' : 'none'; });
    }
    search.addEventListener('input', filterClasses);
    search.nextElementSibling.addEventListener('click', filterClasses);
});
</script>



<?= $this->endSection() ?>
