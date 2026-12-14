<?php
// Nur beim Löschen des Plugins im Admin. Die Arbeit steckt in `includes/Deinstallation.php` (testbar, ein Ort).
defined( 'WP_UNINSTALL_PLUGIN' ) || exit;

require_once __DIR__ . '/includes/Autoloader.php';
\CNovationPay\WooCommerce\Autoloader::registrieren( __DIR__ . '/includes/' );

\CNovationPay\WooCommerce\Deinstallation::ausfuehren();
