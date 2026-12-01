<?php
/**
 * Contoh konfigurasi environment lokal / hosting (JANGAN simpan rahasia nyata di Git).
 * Salin file ini menjadi `config/local.env.php` lalu isi sesuai environment Anda.
 */
return [
    'DB_HOST'   => getenv('CIDP_DB_HOST') ?: 'localhost',
    'DB_USER'   => getenv('CIDP_DB_USER') ?: 'root',
    'DB_PASS'   => getenv('CIDP_DB_PASS') ?: '',
    'DB_NAME'   => getenv('CIDP_DB_NAME') ?: 'cidp_yms',
    'ODOO_HOST' => getenv('CIDP_ODOO_HOST') ?: '',
    'ODOO_DB'   => getenv('CIDP_ODOO_DB') ?: '',
    'ODOO_USER' => getenv('CIDP_ODOO_USER') ?: '',
    'ODOO_PASS' => getenv('CIDP_ODOO_PASS') ?: '',
];
