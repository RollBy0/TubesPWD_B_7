<?php
/** Laporan: rekap pendapatan dan penjualan per periode (baca saja). */
require __DIR__ . '/includes/init.php';

$user = require_login();
require_access($user, 'laporan');

$isDate = fn (string $v) => (bool) preg_match('/^\d{4}-\d{2}-\d{2}$/', $v);
$from = $isDate(get('dari')) ? get('dari') : days_ago(6);
$to = $isDate(get('sampai')) ? get('sampai') : days_ago(0);
if ($from > $to) {
    [$from, $to] = [$to, $from];
}
$range = [$from, $to];

$summary = [];
foreach (db_all('SELECT Status, COUNT(*) AS jumlah, COALESCE(SUM(TotalHarga), 0) AS total FROM tb_penjualan WHERE TanggalPenjualan BETWEEN ? AND ? GROUP BY Status', $range) as $row) {
    $summary[$row['Status']] = ['jumlah' => (int) $row['jumlah'], 'total' => (float) $row['total']];
}
$completed = $summary['Complete'] ?? ['jumlah' => 0, 'total' => 0.0];
$ongoing = $summary['Ongoing'] ?? ['jumlah' => 0, 'total' => 0.0];
$cancelled = $summary['Cancelled'] ?? ['jumlah' => 0, 'total' => 0.0];

$itemsSold = (int) db_value(
    "SELECT COALESCE(SUM(d.JumlahProduk), 0) FROM tb_detail_penjualan d JOIN tb_penjualan p ON p.PenjualanID = d.PenjualanID
     WHERE p.Status = 'Complete' AND p.TanggalPenjualan BETWEEN ? AND ?",
    $range
);
$daily = db_all(
    "SELECT TanggalPenjualan AS tanggal, COUNT(*) AS jumlah, SUM(TotalHarga) AS pendapatan FROM tb_penjualan
     WHERE Status = 'Complete' AND TanggalPenjualan BETWEEN ? AND ?
     GROUP BY TanggalPenjualan ORDER BY TanggalPenjualan DESC",
    $range
);
$topProducts = db_all(
    "SELECT d.ProdukID, COALESCE(pr.NamaProduk, CONCAT('Produk #', d.ProdukID)) AS NamaProduk, SUM(d.JumlahProduk) AS qty, SUM(d.SubTotal) AS total
     FROM tb_detail_penjualan d
     JOIN tb_penjualan p ON p.PenjualanID = d.PenjualanID
     LEFT JOIN tb_produk pr ON pr.ProdukID = d.ProdukID
     WHERE p.Status = 'Complete' AND p.TanggalPenjualan BETWEEN ? AND ?
     GROUP BY d.ProdukID, pr.NamaProduk ORDER BY qty DESC LIMIT 5",
    $range
);

$presets = ['Hari ini' => 0, '7 hari' => 6, '30 hari' => 29];
$presetLinksHtml = '';
foreach ($presets as $label => $days) {
    $selected = ($from === days_ago($days) && $to === days_ago(0)) ? 'selected' : '';
    $href = e(url('laporan.php', ['dari' => days_ago($days), 'sampai' => days_ago(0)]));
    $presetLinksHtml .= '<a class="' . $selected . '" href="' . $href . '">' . e($label) . '</a>';
}

$dailyRowsHtml = '';
foreach ($daily as $day) {
    $dailyRowsHtml .= '<tr>'
        . '<td><strong>' . e(tanggal($day['tanggal'])) . '</strong></td>'
        . '<td class="align-right">' . (int) $day['jumlah'] . '</td>'
        . '<td class="align-right"><strong>' . rupiah($day['pendapatan']) . '</strong></td>'
        . '</tr>';
}
if (!$daily) {
    $dailyRowsHtml = empty_row(3, 'Tidak ada transaksi pada periode ini.');
}
$dailyFooterHtml = $daily
    ? '<tfoot><tr><td>Total</td><td class="align-right">' . $completed['jumlah'] . '</td><td class="align-right">' . rupiah($completed['total']) . '</td></tr></tfoot>'
    : '';

$topMax = max(1, ...array_map(fn ($item) => (int) $item['qty'], $topProducts ?: [['qty' => 1]]));
if ($topProducts) {
    $topProductsHtml = '<ol class="top-list">';
    foreach ($topProducts as $index => $item) {
        $pct = round((int) $item['qty'] / $topMax * 100, 1);
        $topProductsHtml .= '<li><span class="rank">' . ($index + 1) . '</span><div>'
            . '<div class="top-line"><strong>' . e($item['NamaProduk']) . '</strong><span>' . (int) $item['qty'] . ' unit</span></div>'
            . '<div class="progress"><i style="width: ' . $pct . '%"></i></div>'
            . '<small>' . rupiah($item['total']) . '</small>'
            . '</div></li>';
    }
    $topProductsHtml .= '</ol>';
} else {
    $topProductsHtml = '<p class="muted-text">Belum ada penjualan.</p>';
}

render('laporan', [
    'user' => $user,
    'activeModule' => 'laporan',
    'PAGE_HEADER' => page_header('Laporan Transaksi', 'Rekap pendapatan dan penjualan berdasarkan periode.'),
    'PERMISSION_BAR' => permission_bar(ACCESS[$user['role']]['laporan'], 'Laporan hanya dapat dibaca.'),
    'PRESET_LINKS' => $presetLinksHtml,
    'CALENDAR_ICON' => icon('calendar', 17),
    'FROM' => e($from),
    'TO' => e($to),
    'COMPLETED_TOTAL' => rupiah($completed['total']),
    'COMPLETED_COUNT' => $completed['jumlah'],
    'ITEMS_SOLD' => $itemsSold,
    'AVG_TOTAL' => rupiah($completed['jumlah'] ? $completed['total'] / $completed['jumlah'] : 0),
    'ONGOING_COUNT' => $ongoing['jumlah'],
    'CANCELLED_COUNT' => $cancelled['jumlah'],
    'CANCELLED_TOTAL' => rupiah($cancelled['total']),
    'DAILY_ROWS' => $dailyRowsHtml,
    'DAILY_FOOTER' => $dailyFooterHtml,
    'TOP_PRODUCTS' => $topProductsHtml,
]);
