<?php
/** Dashboard: ringkasan aktivitas toko hari ini. */
require __DIR__ . '/includes/init.php';

$user = require_login();
require_access($user, 'dashboard');

$today = date('Y-m-d');

$todayRevenue = (float) db_value("SELECT COALESCE(SUM(TotalHarga), 0) FROM tb_penjualan WHERE Status = 'Complete' AND TanggalPenjualan = ?", [$today]);
$todaySales = (int) db_value('SELECT COUNT(*) FROM tb_penjualan WHERE TanggalPenjualan = ?', [$today]);
$ongoingToday = (int) db_value("SELECT COUNT(*) FROM tb_penjualan WHERE Status = 'Ongoing' AND TanggalPenjualan = ?", [$today]);
$itemsToday = (int) db_value(
    "SELECT COALESCE(SUM(d.JumlahProduk), 0) FROM tb_detail_penjualan d
     JOIN tb_penjualan p ON p.PenjualanID = d.PenjualanID
     WHERE p.Status = 'Complete' AND p.TanggalPenjualan = ?",
    [$today]
);
$productCount = (int) db_value('SELECT COUNT(*) FROM tb_produk');
$memberCount = (int) db_value('SELECT COUNT(*) FROM tb_pelanggan');
$weekTotal = (float) db_value(
    "SELECT COALESCE(SUM(TotalHarga), 0) FROM tb_penjualan WHERE Status = 'Complete' AND TanggalPenjualan BETWEEN ? AND ?",
    [days_ago(6), $today]
);
$weekCount = (int) db_value(
    "SELECT COUNT(*) FROM tb_penjualan WHERE Status = 'Complete' AND TanggalPenjualan BETWEEN ? AND ?",
    [days_ago(6), $today]
);
$lowStock = db_all('SELECT ProdukID, NamaProduk, Harga, Stok FROM tb_produk WHERE Stok <= ? ORDER BY Stok ASC, ProdukID ASC LIMIT 4', [LOW_STOCK]);
$latest = db_all(
    'SELECT p.PenjualanID, p.TanggalPenjualan, p.TotalHarga, p.PelangganID, p.Status, pl.NamaPelanggan
     FROM tb_penjualan p LEFT JOIN tb_pelanggan pl ON pl.PelangganID = p.PelangganID
     ORDER BY p.TanggalPenjualan DESC, p.PenjualanID DESC LIMIT 5'
);

$role = $user['role'];

$newTxButton = can($role, 'transaksi', 'create')
    ? '<a class="btn primary" href="transaksi.php?baru=1">' . icon('cart', 17) . ' Transaksi Baru</a>'
    : '';

$lowStockHtml = '';
foreach ($lowStock as $item) {
    $lowStockHtml .= '<div class="stock-row">'
        . '<span class="stock-icon">' . icon('box', 18) . '</span>'
        . '<div class="product-copy"><strong>' . e($item['NamaProduk']) . '</strong><small>ID #' . (int) $item['ProdukID'] . ' · ' . rupiah($item['Harga']) . '</small></div>'
        . '<div class="stock-count"><strong>' . (int) $item['Stok'] . '</strong><small>tersisa</small></div>'
        . '</div>';
}
if (!$lowStock) {
    $lowStockHtml = '<p class="muted-text">Semua stok aman.</p>';
}

$latestHtml = '';
foreach ($latest as $sale) {
    $latestHtml .= '<tr>'
        . '<td><strong>' . e($sale['PenjualanID']) . '</strong><small>' . e(tanggal($sale['TanggalPenjualan'])) . '</small></td>'
        . '<td>' . e(nama_pelanggan((int) $sale['PelangganID'], $sale['NamaPelanggan'])) . '</td>'
        . '<td class="align-right"><strong>' . rupiah($sale['TotalHarga']) . '</strong></td>'
        . '<td>' . status_badge($sale['Status']) . '</td>'
        . '</tr>';
}
if (!$latest) {
    $latestHtml = empty_row(4, 'Belum ada transaksi.');
}

$accessListHtml = '';
foreach (MODULES as $key => $module) {
    if ($key === 'dashboard') {
        continue;
    }
    $letters = '';
    foreach (CRUD as $action) {
        $letters .= '<b class="' . (can($role, $key, $action) ? 'on' : '') . '" title="' . $action . '">' . strtoupper($action[0]) . '</b>';
    }
    $accessListHtml .= '<li><div><strong>' . e($module['label']) . '</strong><small>' . e($module['description']) . '</small></div>'
        . '<span class="crud-letters">' . $letters . '</span></li>';
}

$statCards = [
    ['label' => 'Total Pendapatan',   'value' => rupiah($todayRevenue), 'icon' => 'ikon-pendapatan.png', 'tone' => 'green',  'note' => '', 'noteTone' => ''],
    ['label' => 'Transaksi hari ini', 'value' => (string) $todaySales,  'icon' => 'ikon-transaksi.png',  'tone' => 'cyan',   'note' => $ongoingToday . ' Transaksi Masih Ongoing', 'noteTone' => 'dark'],
    ['label' => 'Produk Terjual',     'value' => (string) $itemsToday,  'icon' => 'ikon-produk.png',     'tone' => 'red',    'note' => 'Dari total ' . $productCount . ' jenis produk', 'noteTone' => 'mid'],
    ['label' => 'Member Terdaftar',   'value' => (string) $memberCount, 'icon' => 'ikon-member.png',     'tone' => 'orange', 'note' => '', 'noteTone' => ''],
];
$statCardsHtml = '';
foreach ($statCards as $card) {
    $noteHtml = $card['note'] !== '' ? '<div class="stat-note ' . $card['noteTone'] . '">' . e($card['note']) . '</div>' : '';
    $statCardsHtml .= '<article class="stat-card' . ($card['note'] !== '' ? ' has-note' : '') . '">'
        . '<div class="stat-icon ' . $card['tone'] . '"><span><img src="images/' . $card['icon'] . '" alt="" /></span></div>'
        . '<div class="stat-body"><div class="stat-copy"><span>' . e($card['label']) . '</span><strong>' . e($card['value']) . '</strong></div>'
        . $noteHtml . '</div></article>';
}

render('dashboard', [
    'user' => $user,
    'activeModule' => 'dashboard',
    'TANGGAL_PANJANG' => e(tanggal_panjang()),
    'NAMA_USER' => e($user['NamaUser']),
    'NEW_TX_BUTTON' => $newTxButton,
    'WEEK_TOTAL' => rupiah($weekTotal),
    'WEEK_COUNT' => $weekCount,
    'LOW_STOCK_LIMIT' => LOW_STOCK,
    'LOW_STOCK_LIST' => $lowStockHtml,
    'CHEVRON_ICON' => icon('chevron', 16),
    'LATEST_ROWS' => $latestHtml,
    'ROLE' => e($role),
    'ACCESS_LIST' => $accessListHtml,
    'STAT_CARDS' => $statCardsHtml,
]);