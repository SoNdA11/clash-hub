<?php
declare(strict_types=1);

namespace App\Http\Controllers;

use App\Core\Request;
use App\Services\ExportService;

/** Admin backup download. */
final class ExportController
{
    public function export(Request $r): never
    {
        header('Content-Type: application/json; charset=utf-8');
        header('Content-Disposition: attachment; filename="clash-hub-' . gmdate('Y-m-d') . '.json"');
        header('Cache-Control: no-store');
        echo ExportService::json();
        exit;
    }
}
