<?php
ini_set('display_errors', '0');
error_reporting(E_ALL);

putenv('VIEW_COMPILED_PATH=/tmp');
putenv('LOG_CHANNEL=stderr');
putenv('APP_PACKAGES_CACHE=/tmp/packages.php');
putenv('APP_SERVICES_CACHE=/tmp/services.php');
$_ENV['VIEW_COMPILED_PATH'] = '/tmp';
$_ENV['LOG_CHANNEL'] = 'stderr';
$_ENV['APP_PACKAGES_CACHE'] = '/tmp/packages.php';
$_ENV['APP_SERVICES_CACHE'] = '/tmp/services.php';

// Auto invalidate stale compiled blade templates in /tmp across deployments
$versionFile = '/tmp/blade_version.txt';
$deployVer = '20261217_v6';
if (!file_exists($versionFile) || @file_get_contents($versionFile) !== $deployVer) {
    foreach (glob('/tmp/*.php') as $bladeFile) {
        @unlink($bladeFile);
    }
    @file_put_contents($versionFile, $deployVer);
}

$storageDir = '/tmp/storage';
putenv("LARAVEL_STORAGE_PATH={$storageDir}");
$_ENV['LARAVEL_STORAGE_PATH'] = $storageDir;
$_SERVER['LARAVEL_STORAGE_PATH'] = $storageDir;

$dirsToCreate = [
    $storageDir,
    $storageDir . '/app',
    $storageDir . '/app/public',
    $storageDir . '/app/public/lampiran_tiket',
    $storageDir . '/app/public/avatars',
    $storageDir . '/app/public/berita_acara',
    $storageDir . '/app/public/surat_balasan',
    $storageDir . '/app/public/ebooks',
    $storageDir . '/app/private',
    $storageDir . '/framework',
    $storageDir . '/framework/cache',
    $storageDir . '/framework/cache/data',
    $storageDir . '/framework/sessions',
    $storageDir . '/framework/views',
    $storageDir . '/logs',
];
foreach ($dirsToCreate as $d) {
    if (!is_dir($d)) {
        @mkdir($d, 0777, true);
    }
}

// Configure Supabase Transaction Pooler (port 6543) for Vercel Serverless Runtime
$dbHost = getenv('DB_HOST') ?: 'aws-0-ap-southeast-1.pooler.supabase.com';
$dbPort = getenv('DB_PORT') ?: '6543';
$dbDatabase = getenv('DB_DATABASE') ?: 'postgres';
$dbUser = getenv('DB_USERNAME') ?: 'postgres.otwraoiqocjjckmvylgf';
$dbPass = getenv('DB_PASSWORD') ?: 'Athafatthi11';

$dbVars = [
    'DB_CONNECTION' => 'pgsql',
    'DB_HOST' => $dbHost,
    'DB_PORT' => $dbPort,
    'DB_DATABASE' => $dbDatabase,
    'DB_USERNAME' => $dbUser,
    'DB_PASSWORD' => $dbPass,
];
foreach ($dbVars as $key => $val) {
    putenv("$key=$val");
    $_ENV[$key] = $val;
    $_SERVER[$key] = $val;
}

// One-time schema guard per cold container (ensure sla_jam column exists on master_kategoris)
$slaFlag = '/tmp/sla_col_20261217.flag';
if (!file_exists($slaFlag)) {
    try {
        $pdoInit = new PDO(
            "pgsql:host={$dbHost};port={$dbPort};dbname={$dbDatabase}",
            $dbUser,
            $dbPass,
            [PDO::ATTR_EMULATE_PREPARES => true]
        );
        $pdoInit->exec("ALTER TABLE master_kategoris ADD COLUMN IF NOT EXISTS sla_jam INTEGER NOT NULL DEFAULT 24");
        @file_put_contents($slaFlag, '1');
        $pdoInit = null;
    } catch (\Throwable $e) {
        error_log('SLA column guard skipped: ' . $e->getMessage());
    }
}

try {
    // Direct /storage/ handler for high-performance and reliable serverless delivery
    $reqUri = $_SERVER['REQUEST_URI'] ?? '';
    $pathInfo = $_SERVER['PATH_INFO'] ?? '';
    $storageTarget = null;
    
    if (preg_match('#^/storage/(.+)$#', parse_url($reqUri, PHP_URL_PATH) ?? '', $matches)) {
        $storageTarget = urldecode($matches[1]);
    } elseif (preg_match('#^/storage/(.+)$#', $pathInfo, $matches)) {
        $storageTarget = urldecode($matches[1]);
    } elseif (!empty($_GET['storage_path'])) {
        $storageTarget = $_GET['storage_path'];
    }

    if ($storageTarget) {
        $path = ltrim(str_replace('\\', '/', $storageTarget), '/');
        if ($path === '' || str_contains($path, '..')) {
            http_response_code(403);
            exit;
        }
        
        $ext = strtolower(pathinfo($path, PATHINFO_EXTENSION));
        $extMimes = [
            'jpg' => 'image/jpeg',
            'jpeg' => 'image/jpeg',
            'png' => 'image/png',
            'gif' => 'image/gif',
            'webp' => 'image/webp',
            'svg' => 'image/svg+xml',
            'pdf' => 'application/pdf',
            'mp4' => 'video/mp4',
            'csv' => 'text/csv',
            'txt' => 'text/plain',
        ];

        // 1. Check /tmp
        $tmpFile = '/tmp/storage/app/public/' . $path;
        if (file_exists($tmpFile) && is_file($tmpFile)) {
            $mime = $extMimes[$ext] ?? (mime_content_type($tmpFile) ?: 'application/octet-stream');
            header("Content-Type: $mime");
            header("Content-Length: " . filesize($tmpFile));
            header("Cache-Control: public, max-age=31536000");
            readfile($tmpFile);
            exit;
        }

        // 2. Check local disk
        $localFile = dirname(__DIR__) . '/storage/app/public/' . $path;
        if (file_exists($localFile) && is_file($localFile)) {
            $mime = $extMimes[$ext] ?? (mime_content_type($localFile) ?: 'application/octet-stream');
            header("Content-Type: $mime");
            header("Content-Length: " . filesize($localFile));
            header("Cache-Control: public, max-age=31536000");
            readfile($localFile);
            exit;
        }

        // 3. Query Supabase database
        try {
            $pdo = new PDO(
                "pgsql:host={$dbHost};port={$dbPort};dbname={$dbDatabase}",
                $dbUser,
                $dbPass,
                [PDO::ATTR_EMULATE_PREPARES => true]
            );
            $stmt = $pdo->prepare("SELECT mime_type, original_name, content FROM uploaded_files WHERE path = ? OR path LIKE ? LIMIT 1");
            $stmt->execute([$path, "%$path"]);
            $file = $stmt->fetch(PDO::FETCH_ASSOC);
            $pdo = null;

            if ($file && !empty($file['content'])) {
                $binary = base64_decode($file['content']);
                try {
                    $dir = dirname($tmpFile);
                    if (!is_dir($dir)) {
                        @mkdir($dir, 0777, true);
                    }
                    @file_put_contents($tmpFile, $binary);
                } catch (\Throwable $e) {}

                $mime = $extMimes[$ext] ?? ($file['mime_type'] ?: 'application/octet-stream');
                $filename = $file['original_name'] ?: basename($path);
                header("Content-Type: $mime");
                header("Content-Length: " . strlen($binary));
                header("Content-Disposition: inline; filename=\"$filename\"");
                header("Cache-Control: public, max-age=31536000");
                echo $binary;
                exit;
            }
        } catch (\Throwable $e) {}
    }
    require __DIR__ . '/../public/index.php';
} catch (\Throwable $e) {
    error_log('Vercel Runtime Error: ' . $e->getMessage() . ' in ' . $e->getFile() . ':' . $e->getLine());
    http_response_code(500);
    echo "<h1>Terjadi Kesalahan pada Server</h1><p>Silakan muat ulang halaman beberapa saat lagi.</p>";
}
