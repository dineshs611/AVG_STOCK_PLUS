<?php
require_once __DIR__ . '/config.php';
login_required();
if (!in_array(($_SESSION['role'] ?? ''), ['main_admin','admin'], true)) { http_response_code(403); exit('Main Admin access required.'); }
$log = __DIR__ . '/payment_save_debug.log';
$lines = is_file($log) ? file($log, FILE_IGNORE_NEW_LINES) : [];
$lines = array_slice($lines, -80);
header('Content-Type: text/html; charset=utf-8');
?><!doctype html><html><head><meta charset="utf-8"><title>Payment Save Diagnostic</title><meta http-equiv="refresh" content="5"><style>body{font-family:Arial;background:#f4f7fb;padding:24px}.box{max-width:1000px;margin:auto;background:#fff;border-radius:14px;padding:24px;box-shadow:0 8px 28px #0001}h2{margin-top:0;color:#173b7a}pre{background:#0f172a;color:#e2e8f0;padding:18px;border-radius:10px;white-space:pre-wrap;line-height:1.5}.hint{color:#475569}</style></head><body><div class="box"><h2>AVG STOCK PLUS Payment Save Diagnostic</h2><p class="hint">This page refreshes every 5 seconds. Make one test save, then check the latest stage below.</p><pre><?=htmlspecialchars(implode("\n", $lines), ENT_QUOTES, 'UTF-8')?></pre></div></body></html>
