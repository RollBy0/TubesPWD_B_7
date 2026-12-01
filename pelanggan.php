<?php
/** Member: data tb_pelanggan. Petugas boleh mendaftarkan & mengubah alamat/telepon saja. */
require __DIR__ . '/includes/init.php';

$user = require_login();
require_access($user, 'pelanggan');
$role = $user['role'];
$canCreate = can($role, 'pelanggan', 'create');
$canUpdate = can($role, 'pelanggan', 'update');
$canDelete = can($role, 'pelanggan', 'delete');
$editable = EDITABLE_PELANGGAN[$role];

$q = get('q');
$backUrl = url('pelanggan.php', ['q' => $q]);

$form = ['PelangganID' => 0, 'NamaPelanggan' => '', 'Alamat' => '', 'NomorTelepon' => ''];
$formOpen = false;
$formError = '';

if (is_post()) {
    verify_csrf();
    $aksi = post('aksi');

    if ($aksi === 'simpan') {
        $id = (int) post('PelangganID');
        $existing = $id > 0 ? db_row('SELECT * FROM tb_pelanggan WHERE PelangganID = ?', [$id]) : null;
        if (!($id > 0 ? $canUpdate && $existing !== null : $canCreate)) {
            flash('Aksi tidak diizinkan atau data tidak ditemukan.', 'error');
            redirect($backUrl);
        }

        $form = ['PelangganID' => $id, 'NamaPelanggan' => post('NamaPelanggan'), 'Alamat' => post('Alamat'), 'NomorTelepon' => post('NomorTelepon')];
        if ($existing !== null && !in_array('NamaPelanggan', $editable, true)) {
            $form['NamaPelanggan'] = $existing['NamaPelanggan']; // kolom terkunci untuk role ini
        }

        if ($form['NamaPelanggan'] === '' || $form['Alamat'] === '' || $form['NomorTelepon'] === '') {
            $formError = 'Semua kolom wajib diisi.';
        } elseif (mb_strlen($form['NamaPelanggan']) > 25) {
            $formError = 'Nama pelanggan maksimal 25 karakter.';
        } elseif (!preg_match('/^[0-9+]{8,15}$/', $form['NomorTelepon'])) {
            $formError = 'Nomor telepon harus 8–15 digit angka.';
        }

        if ($formError === '') {
            if ($existing !== null) {
                db_exec('UPDATE tb_pelanggan SET NamaPelanggan = ?, Alamat = ?, NomorTelepon = ? WHERE PelangganID = ?', [$form['NamaPelanggan'], $form['Alamat'], $form['NomorTelepon'], $id]);
                flash("Data member {$form['NamaPelanggan']} diperbarui.");
            } else {
                db_exec('INSERT INTO tb_pelanggan (NamaPelanggan, Alamat, NomorTelepon) VALUES (?, ?, ?)', [$form['NamaPelanggan'], $form['Alamat'], $form['NomorTelepon']]);
                flash("Member {$form['NamaPelanggan']} berhasil didaftarkan.");
            }
            redirect($backUrl);
        }
        $formOpen = true;
    } elseif ($aksi === 'hapus' && $canDelete) {
        $id = (int) post('PelangganID');
        $nama = db_value('SELECT NamaPelanggan FROM tb_pelanggan WHERE PelangganID = ?', [$id]);
        if ($nama === null) {
            flash('Member tidak ditemukan.', 'error');
        } elseif (db_value('SELECT COUNT(*) FROM tb_penjualan WHERE PelangganID = ?', [$id]) > 0) {
            flash('Member memiliki riwayat transaksi sehingga tidak dapat dihapus.', 'error');
        } else {
            db_exec('DELETE FROM tb_pelanggan WHERE PelangganID = ?', [$id]);
            flash("Member {$nama} dihapus.");
        }
        redirect($backUrl);
    } else {
        flash('Aksi tidak diizinkan untuk role Anda.', 'error');
        redirect($backUrl);
    }
}

if (!$formOpen && $canUpdate && get('edit') !== '') {
    $row = db_row('SELECT * FROM tb_pelanggan WHERE PelangganID = ?', [(int) get('edit')]);
    if ($row !== null) {
        $form = $row;
        $form['PelangganID'] = (int) $row['PelangganID'];
        $formOpen = true;
    }
}
if (!$formOpen && $canCreate && get('baru') === '1') {
    $formOpen = true;
}

$like = "%{$q}%";
$pelanggan = db_all(
    'SELECT pl.*, (SELECT COUNT(*) FROM tb_penjualan p WHERE p.PelangganID = pl.PelangganID) AS jumlah_transaksi
     FROM tb_pelanggan pl
     WHERE pl.NamaPelanggan LIKE ? OR pl.NomorTelepon LIKE ? OR pl.Alamat LIKE ?
     ORDER BY pl.PelangganID',
    [$like, $like, $like]
);
$total = (int) db_value('SELECT COUNT(*) FROM tb_pelanggan');

$editing = $form['PelangganID'] > 0;
$namaLocked = $editing && !in_array('NamaPelanggan', $editable, true);
$actions = $canCreate ? '<a class="btn primary" href="' . e(url('pelanggan.php', ['q' => $q, 'baru' => '1'])) . '">' . icon('plus', 17) . ' Daftarkan Member</a>' : '';

$rowsHtml = '';
foreach ($pelanggan as $member) {
    $count = (int) $member['jumlah_transaksi'];
    $rowActions = '';
    if ($canUpdate) {
        $rowActions .= '<a class="icon-action" href="' . e(url('pelanggan.php', ['q' => $q, 'edit' => $member['PelangganID']])) . '" aria-label="Ubah ' . e($member['NamaPelanggan']) . '">' . icon('edit', 16) . '</a>';
    }
    if ($canDelete) {
        if ($count > 0) {
            $rowActions .= '<button type="button" class="icon-action danger" disabled="disabled" title="Member memiliki riwayat transaksi">' . icon('trash', 16) . '</button>';
        } else {
            $rowActions .= '<form method="post" action="' . e($backUrl) . '" data-confirm-title="Hapus member?" data-confirm-message="Data member ' . e($member['NamaPelanggan']) . ' akan dihapus permanen." data-confirm-label="Hapus Member">'
                . csrf_field()
                . '<input type="hidden" name="aksi" value="hapus" />'
                . '<input type="hidden" name="PelangganID" value="' . (int) $member['PelangganID'] . '" />'
                . '<button type="submit" class="icon-action danger" aria-label="Hapus ' . e($member['NamaPelanggan']) . '">' . icon('trash', 16) . '</button>'
                . '</form>';
        }
    }
    $rowsHtml .= '<tr>'
        . '<td class="muted">#' . (int) $member['PelangganID'] . '</td>'
        . '<td><div class="person-cell"><span class="avatar small">' . e(initials($member['NamaPelanggan'])) . '</span><strong>' . e($member['NamaPelanggan']) . '</strong></div></td>'
        . '<td class="wrap-cell">' . e($member['Alamat']) . '</td>'
        . '<td>' . e($member['NomorTelepon']) . '</td>'
        . '<td>' . $count . 'x</td>'
        . '<td><div class="row-actions">' . $rowActions . '</div></td>'
        . '</tr>';
}
if (!$pelanggan) {
    $rowsHtml = empty_row(6);
}

$formModalHtml = '';
if ($formOpen) {
    $formModalHtml = '<div class="modal-layer" role="dialog" aria-modal="true" aria-labelledby="form-title" data-close-href="' . e($backUrl) . '">'
        . '<a class="modal-backdrop" href="' . e($backUrl) . '" aria-label="Tutup"></a>'
        . '<form class="modal" method="post" action="' . e($backUrl) . '">'
        . csrf_field()
        . '<input type="hidden" name="aksi" value="simpan" />'
        . '<input type="hidden" name="PelangganID" value="' . (int) $form['PelangganID'] . '" />'
        . '<div class="modal-head"><div><h2 id="form-title">' . ($editing ? 'Ubah Data Member' : 'Daftarkan Member') . '</h2>'
        . ($namaLocked ? '<p>Sebagai Petugas, Anda hanya dapat mengubah nomor telepon dan alamat.</p>' : '')
        . '</div><a class="icon-button" href="' . e($backUrl) . '" aria-label="Tutup">' . icon('close', 18) . '</a></div>'
        . '<div class="modal-body"><div class="form-grid">'
        . '<label class="field"><span>Nama Pelanggan</span>'
        . '<input type="text" name="NamaPelanggan" maxlength="25" value="' . e($form['NamaPelanggan']) . '"' . attr_if($namaLocked, 'disabled') . attr_if(!$editing, 'autofocus') . ' />'
        . ($namaLocked ? '<small>Terkunci untuk role Petugas.</small>' : '')
        . '</label>'
        . '<label class="field"><span>Nomor Telepon</span>'
        . '<input type="text" name="NomorTelepon" maxlength="15" value="' . e($form['NomorTelepon']) . '" />'
        . '</label>'
        . '<div class="span-2"><label class="field"><span>Alamat</span>'
        . '<textarea name="Alamat" rows="3" cols="40">' . e($form['Alamat']) . '</textarea>'
        . '</label></div></div>'
        . ($formError !== '' ? '<p class="form-error">' . e($formError) . '</p>' : '')
        . '</div>'
        . '<div class="modal-foot"><a class="btn ghost" href="' . e($backUrl) . '">Batal</a><button type="submit" class="btn primary">Simpan</button></div>'
        . '</form></div>';
}

render('pelanggan', [
    'user' => $user,
    'activeModule' => 'pelanggan',
    'PAGE_HEADER' => page_header('Member', 'Data pelanggan yang terdaftar sebagai member toko.', $actions),
    'PERMISSION_BAR' => permission_bar(ACCESS[$role]['pelanggan'], $role === 'Petugas' ? 'Update terbatas pada Nomor Telepon dan Alamat.' : ''),
    'SEARCH_FORM' => search_form($q, 'Cari nama, telepon, atau alamat...'),
    'TOTAL_MEMBER' => $total,
    'PELANGGAN_ROWS' => $rowsHtml,
    'FORM_MODAL' => $formModalHtml,
]);