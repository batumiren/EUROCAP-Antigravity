<?php
declare(strict_types=1);

/**
 * სკოლა ევრო-2000 — ინვენტარის პორტალის კონფიგურაცია
 * School EURO 2000 Inventory Portal Configuration
 *
 * Works immediately both locally and on cPanel without extra setup using SQLite.
 * If you ever prefer MySQL on cPanel, change 'db_driver' to 'mysql' and fill in the MySQL credentials below.
 */

return [
    'school_name' => 'სკოლა ევრო-2000',
    'portal_title' => 'სკოლა ევრო-2000 • ინვენტარის მართვის პორტალი',
    'timezone' => 'Asia/Tbilisi',

    // 'sqlite' (Recommended - zero setup on cPanel & local) or 'mysql'
    'db_driver' => 'sqlite',
    'sqlite_path' => __DIR__ . '/data/inventory.sqlite',
    'seed_csv_path' => __DIR__ . '/data/seed_inventory.csv',
    'photos_dir' => __DIR__ . '/data/photos',
    'session_lifetime' => 28800, // 8 hours

    // Optional MySQL settings (only used if db_driver === 'mysql')
    'mysql' => [
        'host' => 'localhost',
        'port' => 3306,
        'dbname' => 'euro2000_inventory',
        'username' => 'root',
        'password' => '',
        'charset' => 'utf8mb4',
    ],

    // Initial Admin Credentials (created automatically on first run; can be changed in Portal Settings)
    'default_admin_username' => 'admin',
    'default_admin_password' => 'euro2000',
    'default_admin_display_name' => 'ადმინისტრატორი',

    'session_name' => 'euro2000_inv_sess',
];
