<?php
/** Data Petugas: kelola akun tb_user (khusus Admin). */
require __DIR__ . '/includes/init.php';

$user = require_login();
require_access($user, 'petugas');

$q = get('q');
$roleFilter = in_array(get('role'), ['Admin', 'Petugas'], true) ? get('role') : 'Semua';
$backUrl = url('petugas.php', ['q' => $q, 'role' => $roleFilter === 'Semua' ? '' : $roleFilter]);

$form = ['UserID' => 0, 'NamaUser' => '', 'username' => '', 'role' => 'Petugas'];
$formOpen = false;
$formError = '';

if (is_post()) {
    verify_csrf();
    $aksi = post('aksi');

    if ($aksi === 'simpan') {
        $id = (int) post('UserID');
        $isSelf = $id === (int) $user['UserID'];
        $form = ['UserID' => $id, 'NamaUser' => post('NamaUser'), 'username' => post('username'), 'role' => post('role')];
        $password = (string) ($_POST['password'] ?? '');
        $existing = $id > 0 ? db_row('SELECT UserID, role FROM tb_user WHERE UserID = ?', [$id]) : null;

        if ($id > 0 && $existing === null) {
            flash('Akun tidak ditemukan.', 'error');
            redirect($backUrl);
        }
        if ($isSelf) {
            $form['role'] = $existing['role']; // role akun sendiri tidak dapat diubah
        }

        if ($form['NamaUser'] === '' || $form['username'] === '') {
            $formError = 'Nama dan username wajib diisi.';
        } elseif (mb_strlen($form['NamaUser']) > 25 || mb_strlen($form['username']) > 25) {
            $formError = 'Nama dan username maksimal 25 karakter.';
        } elseif (!in_array($form['role'], ['Admin', 'Petugas'], true)) {
            $formError = 'Role tidak valid.';
        } elseif (db_value('SELECT COUNT(*) FROM tb_user WHERE username = ? AND UserID <> ?', [$form['username'], $id]) > 0) {
            $formError = 'Username sudah digunakan akun lain.';
        } elseif ($id === 0 && strlen($password) < 4) {
            $formError = 'Password minimal 4 karakter.';
        } elseif ($id > 0 && $password !== '' && strlen($password) < 4) {
            $formError = 'Password minimal 4 karakter.';
        }

        if ($formError === '') {
            if ($id > 0) {
                db_exec('UPDATE tb_user SET NamaUser = ?, username = ?, role = ? WHERE UserID = ?', [$form['NamaUser'], $form['username'], $form['role'], $id]);
                if ($password !== '') {
                    db_exec('UPDATE tb_user SET password = ? WHERE UserID = ?', [password_hash($password, PASSWORD_DEFAULT), $id]);
                }
                flash("Akun {$form['NamaUser']} berhasil diperbarui.");
            } else {
                db_exec('INSERT INTO tb_user (NamaUser, username, password, role) VALUES (?, ?, ?, ?)', [$form['NamaUser'], $form['username'], password_hash($password, PASSWORD_DEFAULT), $form['role']]);
                flash("Akun {$form['NamaUser']} berhasil ditambahkan.");
            }
            redirect($backUrl);
        }
        $formOpen = true;
    } elseif ($aksi === 'hapus') {
        $id = (int) post('UserID');
        $nama = db_value('SELECT NamaUser FROM tb_user WHERE UserID = ?', [$id]);
        if ($id === (int) $user['UserID']) {
            flash('Tidak dapat menghapus akun sendiri.', 'error');
        } elseif ($nama === null) {
            flash('Akun tidak ditemukan.', 'error');
        } else {
            db_exec('DELETE FROM tb_user WHERE UserID = ?', [$id]);
            flash("Akun {$nama} dihapus.");
        }
        redirect($backUrl);
    } else {
        redirect($backUrl);
    }
}

if (!$formOpen && get('edit') !== '') {
    $row = db_row('SELECT UserID, NamaUser, username, role FROM tb_user WHERE UserID = ?', [(int) get('edit')]);
    if ($row !== null) {
        $form = $row;
        $form['UserID'] = (int) $row['UserID'];
        $formOpen = true;
    }
}
if (!$formOpen && get('baru') === '1') {
    $formOpen = true;
}

$sql = 'SELECT UserID, NamaUser, username, role FROM tb_user WHERE (NamaUser LIKE ? OR username LIKE ?)';
$params = ["%{$q}%", "%{$q}%"];
if ($roleFilter !== 'Semua') {
    $sql .= ' AND role = ?';
    $params[] = $roleFilter;
}
$users = db_all($sql . ' ORDER BY UserID', $params);

$editing = $form['UserID'] > 0;
$editingSelf = $editing && $form['UserID'] === (int) $user['UserID'];
$roleQuery = $roleFilter === 'Semua' ? '' : $roleFilter;
$actions = '<a class="btn primary" href="' . e(url('petugas.php', ['q' => $q, 'role' => $roleQuery, 'baru' => '1'])) . '">' . icon('plus', 17) . ' Tambah Akun</a>';

$segmentsHtml = '';
foreach (['Semua', 'Admin', 'Petugas'] as $item) {
    $selected = $roleFilter === $item ? 'selected' : '';
    $href = e(url('petugas.php', ['q' => $q, 'role' => $item === 'Semua' ? '' : $item]));
    $segmentsHtml .= '<a class="' . $selected . '" href="' . $href . '">' . $item . '</a>';
}

$rowsHtml = '';
foreach ($users as $row) {
    $isSelf = (int) $row['UserID'] === (int) $user['UserID'];
    $selfTag = $isSelf ? '<span class="tag">Anda</span>' : '';
    $deleteBtn = $isSelf
        ? '<button type="button" class="icon-action danger" disabled="disabled" title="Tidak dapat menghapus akun sendiri">' . icon('trash', 16) . '</button>'
        : '<form method="post" action="' . e($backUrl) . '" data-confirm-title="Hapus akun?" data-confirm-message="Akun ' . e($row['NamaUser']) . ' (' . e($row['username']) . ') akan dihapus permanen dan tidak dapat login lagi." data-confirm-label="Hapus Akun">'
            . csrf_field()
            . '<input type="hidden" name="aksi" value="hapus" />'
            . '<input type="hidden" name="UserID" value="' . (int) $row['UserID'] . '" />'
            . '<button type="submit" class="icon-action danger" aria-label="Hapus ' . e($row['NamaUser']) . '">' . icon('trash', 16) . '</button>'
            . '</form>';

    $rowsHtml .= '<tr>'
        . '<td class="muted">#' . (int) $row['UserID'] . '</td>'
        . '<td><div class="person-cell"><span class="avatar small">' . e(initials($row['NamaUser'])) . '</span><strong>' . e($row['NamaUser']) . '</strong>' . $selfTag . '</div></td>'
        . '<td>' . e($row['username']) . '</td>'
        . '<td><span class="role-badge ' . e(strtolower($row['role'])) . '">' . e($row['role']) . '</span></td>'
        . '<td><div class="row-actions">'
        . '<a class="icon-action" href="' . e(url('petugas.php', ['q' => $q, 'role' => $roleQuery, 'edit' => $row['UserID']])) . '" aria-label="Ubah ' . e($row['NamaUser']) . '">' . icon('edit', 16) . '</a>'
        . $deleteBtn
        . '</div></td></tr>';
}
if (!$users) {
    $rowsHtml = empty_row(5);
}

$formModalHtml = '';
if ($formOpen) {
    $formModalHtml = '<div class="modal-layer" role="dialog" aria-modal="true" aria-labelledby="form-title" data-close-href="' . e($backUrl) . '">'
        . '<a class="modal-backdrop" href="' . e($backUrl) . '" aria-label="Tutup"></a>'
        . '<form class="modal" method="post" action="' . e($backUrl) . '">'
        . csrf_field()
        . '<input type="hidden" name="aksi" value="simpan" />'
        . '<input type="hidden" name="UserID" value="' . (int) $form['UserID'] . '" />'
        . '<div class="modal-head"><div><h2 id="form-title">' . ($editing ? 'Ubah Akun' : 'Tambah Akun') . '</h2>'
        . '<p>Password disimpan sebagai hash di server PHP (password_hash).</p></div>'
        . '<a class="icon-button" href="' . e($backUrl) . '" aria-label="Tutup">' . icon('close', 18) . '</a></div>'
        . '<div class="modal-body"><div class="form-grid">'
        . '<label class="field"><span>Nama User</span><input type="text" name="NamaUser" maxlength="25" value="' . e($form['NamaUser']) . '" /></label>'
        . '<label class="field"><span>Username</span><input type="text" name="username" maxlength="25" value="' . e($form['username']) . '" /></label>'
        . '<label class="field"><span>Password</span><input type="password" name="password" />'
        . ($editing ? '<small>Kosongkan jika tidak ingin mengganti password.</small>' : '') . '</label>'
        . '<label class="field"><span>Role</span><select name="role"' . attr_if($editingSelf, 'disabled') . '>'
        . '<option value="Admin"' . attr_if($form['role'] === 'Admin', 'selected') . '>Admin</option>'
        . '<option value="Petugas"' . attr_if($form['role'] === 'Petugas', 'selected') . '>Petugas</option>'
        . '</select>' . ($editingSelf ? '<small>Role akun sendiri tidak dapat diubah.</small>' : '') . '</label>'
        . '</div>'
        . ($formError !== '' ? '<p class="form-error">' . e($formError) . '</p>' : '')
        . '</div>'
        . '<div class="modal-foot"><a class="btn ghost" href="' . e($backUrl) . '">Batal</a><button type="submit" class="btn primary">Simpan</button></div>'
        . '</form></div>';
}

render('petugas', [
    'user' => $user,
    'activeModule' => 'petugas',
    'PAGE_HEADER' => page_header('Data Petugas', 'Kelola akun yang dapat masuk ke sistem kasir.', $actions),
    'PERMISSION_BAR' => permission_bar(ACCESS['Admin']['petugas'], 'Modul ini tidak tersedia untuk role Petugas.'),
    'SEARCH_FORM' => search_form($q, 'Cari nama atau username...', ['role' => $roleQuery]),
    'ROLE_SEGMENTS' => $segmentsHtml,
    'USER_ROWS' => $rowsHtml,
    'FORM_MODAL' => $formModalHtml,
]);