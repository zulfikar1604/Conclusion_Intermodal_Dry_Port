<?php
// =============================================================================
// FILE: master_rak.php
// CATATAN: Gudang LCL (CFS) telah beralih ke skema 5 Rampa D1–D5 & Lantai
// Staging Terbuka tanpa layout rak bertingkat. Redirect ke modul Gudang LCL.
// =============================================================================
if (!headers_sent()) {
    header('Location: dashboard.php?page=cfs');
    exit;
}
?>
<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="utf-8" />
    <meta http-equiv="refresh" content="0;url=dashboard.php?page=cfs" />
    <title>Pengalihan ke Modul Gudang LCL (CFS)</title>
</head>
<body>
    <p>Layout rak gudang CFS telah dinonaktifkan. <a href="dashboard.php?page=cfs">Buka Modul Gudang LCL (5 Rampa D1–D5) &rarr;</a></p>
</body>
</html>
