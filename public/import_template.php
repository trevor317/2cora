<?php
/**
 * CSV template for the borrower/loan importer.
 */
require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/import.php';

requireLogin();
requireCompanyScope();
requireRole(ROLE_ADMIN);

header('Content-Type: text/csv; charset=utf-8');
header('Content-Disposition: attachment; filename="cora-import-template.csv"');
header('Cache-Control: no-store');

$out = fopen('php://output', 'w');
fwrite($out, "\xEF\xBB\xBF");

fputcsv($out, array_map('importCsvCell', [
    'Loan Reference', 'Borrower Name', 'Phone', 'Total Payable', 'Amount Paid',
    'Instalment Amount', 'Due Date', 'Missed Instalments', 'Customer ID',
    'Broken Promises', 'Failed Attempts',
]));

fputcsv($out, array_map('importCsvCell', [
    'DEMO-0001', 'Amina Nakato (demo)', '0700 000 001', '1500000', '250000',
    '50000', '12/10/2026', '2', 'CUST-DEMO-001', '1', '0',
]));
fputcsv($out, array_map('importCsvCell', [
    'DEMO-0002', 'Joseph Okello (demo)', '0700 000 002', '800000', '0',
    '40000', '25/11/2026', '0', 'CUST-DEMO-002', '0', '0',
]));

fclose($out);
