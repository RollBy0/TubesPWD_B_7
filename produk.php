<?php
/** Produk: katalog, harga, dan stok (CRUD Admin, baca saja untuk Petugas). */
require __DIR__ . '/includes/init.php';

$user = require_login();
require_access($user, 'produk');
$role = $user['role'];
$canCreate = can($role, 'produk', 'create');
$canUpdate = can($role, 'produk', 'update');
$canDelete = can($role, 'produk', 'delete');

$q = get('q');
$lowOnly = get('menipis') === '1';
$backUrl = url('produk.php', ['q' => $q, 'menipis' => $lowOnly ? '1' : '']);

$form = ['ProdukID' => 0, 'NamaProduk' => '', 'Harga' => '', 'Stok' => ''];
$formOpen = false;
$formError = '';

if (is_post()) {
    verify_csrf();
    $aksi = post('aksi');

    if ($aksi === 'simpan') {
        $form = ['ProdukID' => (int) post('ProdukID'), 'NamaProduk' => post('NamaProduk'), 'Harga' => post('Harga'), 'Stok' => post('Stok')];
        $editing = $form['ProdukID'] > 0;
        if (!($editing ? $canUpdate : $canCreate)) {
            flash('Aksi tidak diizinkan untuk role Anda.', 'error');
            redirect($backUrl);
        }

        if ($form['NamaProduk'] === '') {
            $formError = 'Nama produk wajib diisi.';
        } elseif (mb_strlen($form['NamaProduk']) > 25) {
            $formError = 'Nama produk maksimal 25 karakter.';
        } elseif (!is_numeric($form['Harga']) || (float) $form['Harga'] <= 0) {
            $formError = 'Harga harus lebih dari 0.';
        } elseif (!ctype_digit($form['Stok'])) {
            $formError = 'Stok harus berupa bilangan bulat ≥ 0.';
        }

        if ($formError === '') {
            if ($editing) {
                db_exec('UPDATE tb_produk SET NamaProduk = ?, Harga = ?, Stok = ? WHERE ProdukID = ?', [$form['NamaProduk'], (float) $form['Harga'], (int) $form['Stok'], $form['ProdukID']]);
                flash("Produk {$form['NamaProduk']} diperbarui.");
            } else {
                db_exec('INSERT INTO tb_produk (NamaProduk, Harga, Stok) VALUES (?, ?, ?)', [$form['NamaProduk'], (float) $form['Harga'], (int) $form['Stok']]);
                flash("Produk {$form['NamaProduk']} ditambahkan.");
            }
            redirect($backUrl);
        }
        $formOpen = true; // tampilkan lagi form beserta pesan kesalahan
    } elseif ($aksi === 'hapus' && $canDelete) {
        $id = (int) post('ProdukID');
        $nama = db_value('SELECT NamaProduk FROM tb_produk WHERE ProdukID = ?', [$id]);
        if ($nama === null) {
            flash('Produk tidak ditemukan.', 'error');
        } elseif (db_value('SELECT COUNT(*) FROM tb_detail_penjualan WHERE ProdukID = ?', [$id]) > 0) {
            flash('Produk tercatat pada detail penjualan sehingga tidak dapat dihapus.', 'error');
        } else {
            db_exec('DELETE FROM tb_produk WHERE ProdukID = ?', [$id]);
            flash("Produk {$nama} dihapus.");
        }
        redirect($backUrl);
    } else {
        flash('Aksi tidak diizinkan untuk role Anda.', 'error');
        redirect($backUrl);
    }
}

if (!$formOpen && $canUpdate && get('edit') !== '') {
    $row = db_row('SELECT ProdukID, NamaProduk, Harga, Stok FROM tb_produk WHERE ProdukID = ?', [(int) get('edit')]);
    if ($row !== null) {
        $form = ['ProdukID' => (int) $row['ProdukID'], 'NamaProduk' => $row['NamaProduk'], 'Harga' => (string) (float) $row['Harga'], 'Stok' => (string) $row['Stok']];
        $formOpen = true;
    }
}
if (!$formOpen && $canCreate && get('baru') === '1') {
    $formOpen = true;
}

$sql = 'SELECT p.*, (SELECT COUNT(*) FROM tb_detail_penjualan d WHERE d.ProdukID = p.ProdukID) AS dipakai FROM tb_produk p WHERE p.NamaProduk LIKE ?';
$params = ["%{$q}%"];
if ($lowOnly) {
    $sql .= ' AND p.Stok <= ?';
    $params[] = LOW_STOCK;
}
$produk = db_all($sql . ' ORDER BY p.ProdukID', $params);

$hasActions = $canUpdate || $canDelete;
$actions = $canCreate ? '<a class="btn primary" href="' . e(url('produk.php', ['q' => $q, 'menipis' => $lowOnly ? '1' : '', 'baru' => '1'])) . '">' . icon('plus', 17) . ' Tambah Produk</a>' : '';

$rowsHtml = '';
foreach ($produk as $item) {
    $stok = (int) $item['Stok'];
    $used = (int) $item['dipakai'] > 0;
    $stockClass = $stok === 0 ? 'empty' : ($stok <= LOW_STOCK ? 'low' : 'ok');
    $stockLabel = $stok === 0 ? 'Habis' : ($stok <= LOW_STOCK ? 'Menipis' : 'Aman');

    $actionTd = '';
    if ($hasActions) {
        $rowActions = '';
        if ($canUpdate) {
            $rowActions .= '<a class="icon-action" href="' . e(url('produk.php', ['q' => $q, 'menipis' => $lowOnly ? '1' : '', 'edit' => $item['ProdukID']])) . '" aria-label="Ubah ' . e($item['NamaProduk']) . '">' . icon('edit', 16) . '</a>';
        }
        if ($canDelete) {
            if ($used) {
                $rowActions .= '<button type="button" class="icon-action danger" disabled="disabled" title="Produk tercatat pada detail penjualan">' . icon('trash', 16) . '</button>';
            } else {
                $rowActions .= '<form method="post" action="' . e($backUrl) . '" data-confirm-title="Hapus produk?" data-confirm-message="Produk ' . e($item['NamaProduk']) . ' akan dihapus dari katalog." data-confirm-label="Hapus Produk">'
                    . csrf_field()
                    . '<input type="hidden" name="aksi" value="hapus" />'
                    . '<input type="hidden" name="ProdukID" value="' . (int) $item['ProdukID'] . '" />'
                    . '<button type="submit" class="icon-action danger" aria-label="Hapus ' . e($item['NamaProduk']) . '">' . icon('trash', 16) . '</button>'
                    . '</form>';
            }
        }
        $actionTd = '<td><div class="row-actions">' . $rowActions . '</div></td>';
    }

    $rowsHtml .= '<tr>'
        . '<td class="muted">#' . (int) $item['ProdukID'] . '</td>'
        . '<td><strong>' . e($item['NamaProduk']) . '</strong></td>'
        . '<td class="align-right">' . rupiah($item['Harga']) . '</td>'
        . '<td class="align-right"><strong>' . $stok . '</strong></td>'
        . '<td><span class="stock-badge ' . $stockClass . '">' . $stockLabel . '</span></td>'
        . $actionTd
        . '</tr>';
}
if (!$produk) {
    $rowsHtml = empty_row($hasActions ? 6 : 5);
}

$formModalHtml = '';
if ($formOpen) {
    $formModalHtml = '<div class="modal-layer" role="dialog" aria-modal="true" aria-labelledby="form-title" data-close-href="' . e($backUrl) . '">'
        . '<a class="modal-backdrop" href="' . e($backUrl) . '" aria-label="Tutup"></a>'
        . '<form class="modal" method="post" action="' . e($backUrl) . '">'
        . csrf_field()
        . '<input type="hidden" name="aksi" value="simpan" />'
        . '<input type="hidden" name="ProdukID" value="' . (int) $form['ProdukID'] . '" />'
        . '<div class="modal-head"><div><h2 id="form-title">' . ($form['ProdukID'] ? 'Ubah Produk' : 'Tambah Produk') . '</h2></div>'
        . '<a class="icon-button" href="' . e($backUrl) . '" aria-label="Tutup">' . icon('close', 18) . '</a></div>'
        . '<div class="modal-body"><div class="form-grid">'
        . '<div class="span-2"><label class="field"><span>Nama Produk</span>'
        . '<input type="text" name="NamaProduk" maxlength="25" value="' . e($form['NamaProduk']) . '" />'
        . '<small>Maksimal 25 karakter.</small></label></div>'
        . '<label class="field"><span>Harga (Rp)</span><input type="text" name="Harga" value="' . e($form['Harga']) . '" /></label>'
        . '<label class="field"><span>Stok</span><input type="text" name="Stok" value="' . e($form['Stok']) . '" /></label>'
        . '</div>'
        . ($formError !== '' ? '<p class="form-error">' . e($formError) . '</p>' : '')
        . '</div>'
        . '<div class="modal-foot"><a class="btn ghost" href="' . e($backUrl) . '">Batal</a><button type="submit" class="btn primary">Simpan</button></div>'
        . '</form></div>';
}

render('produk', [
    'user' => $user,
    'activeModule' => 'produk',
    'PAGE_HEADER' => page_header('Produk', 'Daftar produk, harga jual, dan stok yang tersedia.', $actions),
    'PERMISSION_BAR' => permission_bar(ACCESS[$role]['produk'], $role === 'Petugas' ? 'Petugas hanya dapat melihat data produk.' : ''),
    'SEARCH_FORM' => search_form($q, 'Cari nama produk...', ['menipis' => $lowOnly ? '1' : '']),
    'SEARCH_Q' => e($q),
    'LOW_ONLY_CHECKBOX' => '<input type="checkbox" name="menipis" value="1" data-autosubmit=""' . attr_if($lowOnly, 'checked') . ' />',
    'ACTIONS_HEADER' => $hasActions ? '<th class="align-right">Aksi</th>' : '',
    'PRODUK_ROWS' => $rowsHtml,
    'FORM_MODAL' => $formModalHtml,
]);