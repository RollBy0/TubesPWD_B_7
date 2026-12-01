<?php
/** Transaksi: daftar penjualan, detail, ubah status (Admin), input transaksi & struk (Petugas). */
require __DIR__ . '/includes/init.php';

$user = require_login();
require_access($user, 'transaksi');
$role = $user['role'];
$canCreate = can($role, 'transaksi', 'create');
$canUpdate = can($role, 'transaksi', 'update');
$statuses = ['Ongoing', 'Complete', 'Cancelled'];

if (is_post()) {
    verify_csrf();
    $aksi = post('aksi');
    $pdo = db();

    if ($aksi === 'simpan' && $canCreate) {
        // Gabungkan baris keranjang: produk_id[] & jumlah[]
        $lines = [];
        foreach ((array) ($_POST['produk_id'] ?? []) as $i => $rawId) {
            $id = (int) $rawId;
            $qty = (int) ($_POST['jumlah'][$i] ?? 0);
            if ($id > 0 && $qty > 0) {
                $lines[$id] = ($lines[$id] ?? 0) + $qty;
            }
        }
        $pelangganId = (int) post('pelanggan_id');

        try {
            if (!$lines) {
                throw new RuntimeException('Tambahkan minimal satu produk.');
            }
            if ($pelangganId !== UMUM_ID && !db_value('SELECT 1 FROM tb_pelanggan WHERE PelangganID = ?', [$pelangganId])) {
                throw new RuntimeException('Member tidak ditemukan.');
            }

            $pdo->beginTransaction();
            $placeholders = implode(',', array_fill(0, count($lines), '?'));
            $st = $pdo->prepare("SELECT ProdukID, NamaProduk, Harga, Stok FROM tb_produk WHERE ProdukID IN ($placeholders) FOR UPDATE");
            $st->execute(array_keys($lines));
            $products = [];
            foreach ($st->fetchAll() as $row) {
                $products[(int) $row['ProdukID']] = $row;
            }

            $total = 0.0;
            foreach ($lines as $id => $qty) {
                if (!isset($products[$id])) {
                    throw new RuntimeException("Produk #{$id} tidak ditemukan.");
                }
                if ($qty > (int) $products[$id]['Stok']) {
                    throw new RuntimeException("Stok {$products[$id]['NamaProduk']} hanya tersisa {$products[$id]['Stok']}.");
                }
                $total += (float) $products[$id]['Harga'] * $qty;
            }

            // PenjualanID: PJ + yymmdd + nomor urut 3 digit
            $tanggal = date('Y-m-d');
            $prefix = 'PJ' . date('ymd');
            $last = db_value('SELECT PenjualanID FROM tb_penjualan WHERE PenjualanID LIKE ? ORDER BY PenjualanID DESC LIMIT 1 FOR UPDATE', [$prefix . '%']);
            $penjualanId = $prefix . str_pad((string) ($last ? (int) substr($last, 8) + 1 : 1), 3, '0', STR_PAD_LEFT);

            db_exec(
                "INSERT INTO tb_penjualan (PenjualanID, TanggalPenjualan, TotalHarga, PelangganID, UserID, Status) VALUES (?, ?, ?, ?, ?, 'Complete')",
                [$penjualanId, $tanggal, $total, $pelangganId, $user['UserID']]
            );
            foreach ($lines as $id => $qty) {
                db_exec(
                    'INSERT INTO tb_detail_penjualan (PenjualanID, ProdukID, JumlahProduk, SubTotal) VALUES (?, ?, ?, ?)',
                    [$penjualanId, $id, $qty, (float) $products[$id]['Harga'] * $qty]
                );
                db_exec('UPDATE tb_produk SET Stok = Stok - ? WHERE ProdukID = ?', [$qty, $id]);
            }
            $pdo->commit();

            flash("Transaksi {$penjualanId} berhasil disimpan.");
            redirect(url('transaksi.php', ['struk' => $penjualanId]));
        } catch (RuntimeException $ex) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            flash($ex instanceof PDOException ? 'Terjadi kesalahan database, transaksi tidak disimpan.' : $ex->getMessage(), 'error');
            redirect('transaksi.php?baru=1');
        }
    }

    if ($aksi === 'status' && $canUpdate) {
        $id = post('id');
        $status = post('status');
        if (!in_array($status, $statuses, true)) {
            flash('Status tidak valid.', 'error');
            redirect('transaksi.php');
        }

        $pdo->beginTransaction();
        $current = db_value('SELECT Status FROM tb_penjualan WHERE PenjualanID = ? FOR UPDATE', [$id]);
        if ($current === null || $current === 'Cancelled') {
            $pdo->rollBack();
            flash('Transaksi tidak ditemukan atau sudah dibatalkan.', 'error');
            redirect('transaksi.php');
        }
        if ($status === 'Cancelled') {
            // Void / retur: kembalikan stok seluruh barang pada transaksi.
            db_exec(
                'UPDATE tb_produk p JOIN (
                    SELECT ProdukID, SUM(JumlahProduk) AS qty FROM tb_detail_penjualan WHERE PenjualanID = ? GROUP BY ProdukID
                 ) d ON d.ProdukID = p.ProdukID
                 SET p.Stok = p.Stok + d.qty',
                [$id]
            );
        }
        db_exec('UPDATE tb_penjualan SET Status = ? WHERE PenjualanID = ?', [$status, $id]);
        $pdo->commit();

        flash($status === 'Cancelled' ? "Transaksi {$id} dibatalkan, stok dikembalikan." : "Status {$id} diubah menjadi {$status}.");
        redirect('transaksi.php');
    }

    flash('Aksi tidak diizinkan untuk role Anda.', 'error');
    redirect('transaksi.php');
}

/* ---------- Data tampilan ---------- */

$q = get('q');
$filter = in_array(get('status'), $statuses, true) ? get('status') : 'Semua';

$counts = ['Semua' => 0, 'Ongoing' => 0, 'Complete' => 0, 'Cancelled' => 0];
foreach (db_all('SELECT Status, COUNT(*) AS jumlah FROM tb_penjualan GROUP BY Status') as $row) {
    $counts[$row['Status']] = (int) $row['jumlah'];
    $counts['Semua'] += (int) $row['jumlah'];
}

$sql = "SELECT p.*, pl.NamaPelanggan, u.NamaUser
        FROM tb_penjualan p
        LEFT JOIN tb_pelanggan pl ON pl.PelangganID = p.PelangganID
        LEFT JOIN tb_user u ON u.UserID = p.UserID
        WHERE 1 = 1";
$params = [];
if ($filter !== 'Semua') {
    $sql .= ' AND p.Status = ?';
    $params[] = $filter;
}
if ($q !== '') {
    $sql .= " AND (p.PenjualanID LIKE ? OR COALESCE(pl.NamaPelanggan, IF(p.PelangganID = 0, 'Pelanggan Umum', '')) LIKE ?)";
    $params[] = "%{$q}%";
    $params[] = "%{$q}%";
}
$sql .= ' ORDER BY p.TanggalPenjualan DESC, p.PenjualanID DESC';
$sales = db_all($sql, $params);

/** Ambil satu transaksi lengkap dengan barangnya (untuk detail & struk). */
function load_sale(string $id): ?array
{
    $sale = db_row(
        'SELECT p.*, pl.NamaPelanggan, u.NamaUser FROM tb_penjualan p
         LEFT JOIN tb_pelanggan pl ON pl.PelangganID = p.PelangganID
         LEFT JOIN tb_user u ON u.UserID = p.UserID
         WHERE p.PenjualanID = ?',
        [$id]
    );
    if ($sale !== null) {
        $sale['items'] = db_all(
            'SELECT d.*, COALESCE(pr.NamaProduk, CONCAT(\'Produk #\', d.ProdukID)) AS NamaProduk
             FROM tb_detail_penjualan d LEFT JOIN tb_produk pr ON pr.ProdukID = d.ProdukID
             WHERE d.PenjualanID = ? ORDER BY d.DetailID',
            [$id]
        );
    }
    return $sale;
}

$detailSale = get('detail') !== '' ? load_sale(get('detail')) : null;
$receiptSale = ($canCreate && get('struk') !== '') ? load_sale(get('struk')) : null;
$posOpen = $canCreate && get('baru') === '1';

$produk = $canCreate ? db_all('SELECT ProdukID, NamaProduk, Harga, Stok FROM tb_produk ORDER BY NamaProduk') : [];
$pelanggan = $canCreate ? db_all('SELECT PelangganID, NamaPelanggan, NomorTelepon FROM tb_pelanggan ORDER BY NamaPelanggan') : [];

$listUrl = url('transaksi.php', ['q' => $q, 'status' => $filter === 'Semua' ? '' : $filter]);
$actions = $canCreate ? '<button type="button" class="btn primary" data-modal-open="pos-modal">' . icon('cart', 17) . ' Transaksi Baru</button>' : '';

$segmentsHtml = '';
foreach (['Semua', 'Ongoing', 'Complete', 'Cancelled'] as $status) {
    $selected = $filter === $status ? 'selected' : '';
    $href = e(url('transaksi.php', ['q' => $q, 'status' => $status === 'Semua' ? '' : $status]));
    $segmentsHtml .= '<a class="' . $selected . '" href="' . $href . '">' . $status . ' <span>' . $counts[$status] . '</span></a>';
}

$salesRowsHtml = '';
foreach ($sales as $sale) {
    $rowActions = '<a class="icon-action" href="' . e(url('transaksi.php', ['q' => $q, 'status' => $filter === 'Semua' ? '' : $filter, 'detail' => $sale['PenjualanID']])) . '" aria-label="Detail ' . e($sale['PenjualanID']) . '">' . icon('eye', 16) . '</a>';
    if ($canCreate) {
        if ($sale['Status'] === 'Cancelled') {
            $rowActions .= '<button type="button" class="icon-action" disabled="disabled" aria-label="Cetak struk">' . icon('print', 16) . '</button>';
        } else {
            $rowActions .= '<a class="icon-action" href="' . e(url('transaksi.php', ['struk' => $sale['PenjualanID']])) . '" aria-label="Cetak struk ' . e($sale['PenjualanID']) . '">' . icon('print', 16) . '</a>';
        }
    }
    $salesRowsHtml .= '<tr>'
        . '<td><strong>' . e($sale['PenjualanID']) . '</strong></td>'
        . '<td>' . e(tanggal($sale['TanggalPenjualan'])) . '</td>'
        . '<td>' . e(nama_pelanggan((int) $sale['PelangganID'], $sale['NamaPelanggan'])) . '</td>'
        . '<td>' . e($sale['NamaUser'] ?? 'User #' . $sale['UserID']) . '</td>'
        . '<td class="align-right"><strong>' . rupiah($sale['TotalHarga']) . '</strong></td>'
        . '<td>' . status_badge($sale['Status']) . '</td>'
        . '<td><div class="row-actions">' . $rowActions . '</div></td>'
        . '</tr>';
}
if (!$sales) {
    $salesRowsHtml = empty_row(7);
}

$detailModalHtml = '';
if ($detailSale) {
    $locked = $detailSale['Status'] === 'Cancelled';
    $jumlahItem = array_sum(array_map(fn ($item) => (int) $item['JumlahProduk'], $detailSale['items']));
    $itemRows = '';
    foreach ($detailSale['items'] as $item) {
        $itemRows .= '<tr>'
            . '<td>' . e($item['NamaProduk']) . '</td>'
            . '<td class="align-right">' . rupiah($item['SubTotal'] / max(1, (int) $item['JumlahProduk'])) . '</td>'
            . '<td class="align-right">' . (int) $item['JumlahProduk'] . '</td>'
            . '<td class="align-right"><strong>' . rupiah($item['SubTotal']) . '</strong></td>'
            . '</tr>';
    }
    $warnHtml = ($canUpdate && !$locked)
        ? '<p class="inline-warning is-hidden" id="void-warning">' . icon('alert', 16) . ' Status Cancelled bersifat final. Stok setiap produk pada transaksi ini akan dikembalikan.</p>'
        : '';
    $lockNoteHtml = $locked
        ? '<p class="inline-note">' . icon('lock', 15) . ' Transaksi telah dibatalkan dan tidak dapat diubah lagi.</p>'
        : '';

    $footHtml = '';
    if ($canUpdate) {
        $footHtml = '<div class="modal-foot"><div class="status-editor"><label><span>Ubah status</span>'
            . '<select name="status" id="status-select" data-current="' . e($detailSale['Status']) . '"' . attr_if($locked, 'disabled') . '>'
            . '<option value="Ongoing"' . attr_if($detailSale['Status'] === 'Ongoing', 'selected') . '>Ongoing</option>'
            . '<option value="Complete"' . attr_if($detailSale['Status'] === 'Complete', 'selected') . '>Complete</option>'
            . '<option value="Cancelled"' . attr_if($detailSale['Status'] === 'Cancelled', 'selected') . '>Cancelled (void / retur)</option>'
            . '</select></label>'
            . '<button type="submit" class="btn primary" id="status-submit" disabled="disabled">Simpan Status</button>'
            . '</div></div>';
    } elseif ($canCreate) {
        $printBtn = $locked
            ? '<button type="button" class="btn primary" disabled="disabled">' . icon('print', 17) . ' Cetak Struk</button>'
            : '<a class="btn primary" href="' . e(url('transaksi.php', ['struk' => $detailSale['PenjualanID']])) . '">' . icon('print', 17) . ' Cetak Struk</a>';
        $footHtml = '<div class="modal-foot">' . $printBtn . '</div>';
    }

    $detailModalHtml = '<div class="modal-layer" role="dialog" aria-modal="true" aria-labelledby="detail-title" data-close-href="' . e($listUrl) . '">'
        . '<a class="modal-backdrop" href="' . e($listUrl) . '" aria-label="Tutup"></a>'
        . '<form class="modal wide" method="post" action="transaksi.php">'
        . csrf_field()
        . '<input type="hidden" name="aksi" value="status" />'
        . '<input type="hidden" name="id" value="' . e($detailSale['PenjualanID']) . '" />'
        . '<div class="modal-head"><div><h2 id="detail-title">Detail ' . e($detailSale['PenjualanID']) . '</h2>'
        . '<p>' . e(tanggal($detailSale['TanggalPenjualan'])) . ' · Kasir ' . e($detailSale['NamaUser'] ?? 'User #' . $detailSale['UserID']) . '</p></div>'
        . '<a class="icon-button" href="' . e($listUrl) . '" aria-label="Tutup">' . icon('close', 18) . '</a></div>'
        . '<div class="modal-body">'
        . '<div class="info-grid">'
        . '<div><small>Pelanggan</small><strong>' . e(nama_pelanggan((int) $detailSale['PelangganID'], $detailSale['NamaPelanggan'])) . '</strong></div>'
        . '<div><small>Jumlah item</small><strong>' . $jumlahItem . ' barang</strong></div>'
        . '<div><small>Status</small>' . status_badge($detailSale['Status']) . '</div>'
        . '</div>'
        . '<div class="table-wrap bordered"><table class="compact">'
        . '<thead><tr><th>Produk</th><th class="align-right">Harga</th><th class="align-right">Jumlah</th><th class="align-right">Subtotal</th></tr></thead>'
        . '<tbody>' . $itemRows . '</tbody>'
        . '<tfoot><tr><td colspan="3">Total Harga</td><td class="align-right">' . rupiah($detailSale['TotalHarga']) . '</td></tr></tfoot>'
        . '</table></div>'
        . $warnHtml . $lockNoteHtml
        . '</div>'
        . $footHtml
        . '</form></div>';
}

$receiptModalHtml = '';
if ($receiptSale) {
    $receiptItems = '';
    foreach ($receiptSale['items'] as $item) {
        $receiptItems .= '<div><span>' . e($item['NamaProduk']) . '</span>'
            . '<span class="receipt-line"><small>' . (int) $item['JumlahProduk'] . ' x ' . rupiah($item['SubTotal'] / max(1, (int) $item['JumlahProduk'])) . '</small><b>' . rupiah($item['SubTotal']) . '</b></span></div>';
    }
    $receiptModalHtml = '<div class="modal-layer" role="dialog" aria-modal="true" aria-labelledby="struk-title" data-close-href="transaksi.php">'
        . '<a class="modal-backdrop" href="transaksi.php" aria-label="Tutup"></a>'
        . '<div class="modal">'
        . '<div class="modal-head"><div><h2 id="struk-title">Struk Pembayaran</h2><p>Pratinjau struk sebelum dicetak.</p></div>'
        . '<a class="icon-button" href="transaksi.php" aria-label="Tutup">' . icon('close', 18) . '</a></div>'
        . '<div class="modal-body"><div class="receipt print-area">'
        . '<div class="receipt-head"><strong>' . e(STORE_NAME) . '</strong><span>Minimarket</span></div>'
        . '<div class="receipt-meta">'
        . '<span>No</span><span>' . e($receiptSale['PenjualanID']) . '</span>'
        . '<span>Tanggal</span><span>' . e(tanggal($receiptSale['TanggalPenjualan'])) . '</span>'
        . '<span>Kasir</span><span>' . e($receiptSale['NamaUser'] ?? '-') . '</span>'
        . '<span>Pelanggan</span><span>' . e(nama_pelanggan((int) $receiptSale['PelangganID'], $receiptSale['NamaPelanggan'])) . '</span>'
        . '</div>'
        . '<div class="receipt-items">' . $receiptItems . '</div>'
        . '<div class="receipt-total"><span>TOTAL</span><strong>' . rupiah($receiptSale['TotalHarga']) . '</strong></div>'
        . '<p class="receipt-foot">Terima kasih telah berbelanja</p>'
        . '</div></div>'
        . '<div class="modal-foot"><a class="btn ghost" href="transaksi.php">Tutup</a><button type="button" class="btn primary" data-print="">' . icon('print', 17) . ' Cetak</button></div>'
        . '</div></div>';
}

$posModalHtml = '';
if ($canCreate) {
    $pelangganOpts = '<option value="' . UMUM_ID . '">Pelanggan Umum (non-member)</option>';
    foreach ($pelanggan as $member) {
        $pelangganOpts .= '<option value="' . (int) $member['PelangganID'] . '">' . e($member['NamaPelanggan']) . ' · ' . e($member['NomorTelepon']) . '</option>';
    }
    $produkOpts = '';
    foreach ($produk as $item) {
        $produkOpts .= '<option value="' . (int) $item['ProdukID'] . '" data-nama="' . e($item['NamaProduk']) . '" data-harga="' . (float) $item['Harga'] . '" data-stok="' . (int) $item['Stok'] . '"' . attr_if((int) $item['Stok'] <= 0, 'disabled') . '>'
            . e($item['NamaProduk']) . ' — ' . rupiah($item['Harga']) . ' (stok ' . (int) $item['Stok'] . ')</option>';
    }
    $posModalHtml = '<div class="modal-layer' . ($posOpen ? '' : ' is-hidden') . '" id="pos-modal" role="dialog" aria-modal="true" aria-labelledby="pos-title">'
        . '<button type="button" class="modal-backdrop" data-modal-close="" aria-label="Tutup"></button>'
        . '<form class="modal wide" method="post" action="transaksi.php" id="pos-form">'
        . csrf_field()
        . '<input type="hidden" name="aksi" value="simpan" />'
        . '<div class="modal-head"><div><h2 id="pos-title">Transaksi Baru</h2><p>Catat penjualan, lalu cetak struk untuk pelanggan.</p></div>'
        . '<button type="button" class="icon-button" data-modal-close="" aria-label="Tutup">' . icon('close', 18) . '</button></div>'
        . '<div class="modal-body">'
        . '<div class="form-grid"><div class="span-2"><label class="field"><span>Pelanggan</span><select name="pelanggan_id">' . $pelangganOpts . '</select></label></div></div>'
        . '<div class="pos-add">'
        . '<label class="field"><span>Produk</span><select id="pos-product">' . $produkOpts . '</select></label>'
        . '<label class="field"><span>Jumlah</span><input type="text" id="pos-qty" value="1" /></label>'
        . '<button type="button" class="btn secondary" id="pos-add">' . icon('plus', 16) . ' Tambah</button>'
        . '</div>'
        . '<div class="table-wrap bordered"><table class="compact">'
        . '<thead><tr><th>Produk</th><th class="align-right">Harga</th><th class="align-center">Jumlah</th><th class="align-right">Subtotal</th><th></th></tr></thead>'
        . '<tbody id="pos-lines">' . empty_row(5, 'Belum ada produk di keranjang.') . '</tbody>'
        . '</table></div>'
        . '<p class="form-error is-hidden" id="pos-error"></p>'
        . '</div>'
        . '<div class="modal-foot"><div class="pos-total"><small>Total bayar</small><strong id="pos-total">Rp0</strong></div>'
        . '<button type="button" class="btn ghost" data-modal-close="">Batal</button>'
        . '<button type="submit" class="btn primary" id="pos-submit" disabled="disabled">Simpan &amp; Cetak Struk</button></div>'
        . '</form></div>';
}

render('transaksi', [
    'user' => $user,
    'activeModule' => 'transaksi',
    'PAGE_HEADER' => page_header('Transaksi', 'Data penjualan dari tb_penjualan beserta detail barangnya.', $actions),
    'PERMISSION_BAR' => permission_bar(ACCESS[$role]['transaksi'], $role === 'Admin' ? 'Update khusus menyetujui void atau retur (status Cancelled).' : 'Create terbatas untuk mencatat penjualan dan mencetak struk.'),
    'SEARCH_FORM' => search_form($q, 'Cari ID transaksi atau pelanggan...', ['status' => $filter === 'Semua' ? '' : $filter]),
    'STATUS_SEGMENTS' => $segmentsHtml,
    'SALES_ROWS' => $salesRowsHtml,
    'DETAIL_MODAL' => $detailModalHtml,
    'RECEIPT_MODAL' => $receiptModalHtml,
    'POS_MODAL' => $posModalHtml,
]);