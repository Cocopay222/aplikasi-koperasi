<?php

use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Storage;
use App\Http\Controllers\AuthController;
use App\Http\Controllers\TicketController;
use App\Http\Controllers\MasterDataController;
use App\Http\Controllers\ReportController;
use App\Http\Controllers\FaqController;
use App\Http\Controllers\SuperAdminController;
use App\Http\Controllers\UserVerificationController;
use App\Http\Middleware\IsPelapor;
use App\Http\Middleware\IsSupport;
use App\Http\Middleware\IsSuperAdmin;

Route::get('/', function () {
    return redirect('/login');
});

Route::middleware('auth')->get('/download-template/{filename}', function($filename) {
    $filename = basename(urldecode($filename));

    if ($filename === '' || str_contains($filename, '..')) {
        abort(403);
    }

    $path = public_path('templates/' . $filename);
    if (file_exists($path)) {
        return response()->download($path);
    }

    $altPath = public_path('../../templates/' . $filename);
    if (file_exists($altPath)) {
        return response()->download($altPath);
    }

    $basePath = base_path('../templates/' . $filename);
    if (file_exists($basePath)) {
        return response()->download($basePath);
    }

    if (Storage::disk('public')->exists('templates/' . $filename)) {
        return Storage::disk('public')->download('templates/' . $filename);
    }

    abort(404, 'File template tidak ditemukan.');
})->where('filename', '[^/\\\\]+')->name('download.template');

Route::get('/login', [AuthController::class, 'showLogin'])->name('login');

Route::get('/storage/{path}', function ($path) {
    $cleanPath = ltrim(str_replace('\\', '/', $path), '/');
    if (str_contains($cleanPath, '..')) {
        abort(403);
    }

    // 1. Check local storage path
    $localBase = realpath(storage_path('app/public'));
    $localPath = $localBase ? realpath($localBase . DIRECTORY_SEPARATOR . $cleanPath) : false;
    if ($localPath && str_starts_with($localPath, $localBase) && is_file($localPath)) {
        return response()->file($localPath);
    }

    // 2. Check /tmp/storage/app/public/
    $tmpBase = realpath('/tmp/storage/app/public');
    $tmpPath = $tmpBase ? realpath($tmpBase . DIRECTORY_SEPARATOR . $cleanPath) : false;
    if ($tmpPath && str_starts_with($tmpPath, $tmpBase) && is_file($tmpPath)) {
        return response()->file($tmpPath);
    }

    // 3. Check public_path('storage/' . $cleanPath)
    $pubBase = realpath(public_path('storage'));
    $pubPath = $pubBase ? realpath($pubBase . DIRECTORY_SEPARATOR . $cleanPath) : false;
    if ($pubPath && str_starts_with($pubPath, $pubBase) && is_file($pubPath)) {
        return response()->file($pubPath);
    }

    // 4. Retrieve from database for serverless persistence
    $record = \App\Models\UploadedFile::where('path', $cleanPath)
        ->orWhere('path', 'like', "%$cleanPath")
        ->first();

    if ($record && !empty($record->content)) {
        $binary = base64_decode($record->content);

        try {
            $tmpFile = '/tmp/storage/app/public/' . $cleanPath;
            $tmpDir = dirname($tmpFile);
            if (!is_dir($tmpDir)) {
                @mkdir($tmpDir, 0777, true);
            }
            @file_put_contents($tmpFile, $binary);
        } catch (\Throwable $e) {}

        return response($binary, 200, [
            'Content-Type' => $record->mime_type ?: 'application/octet-stream',
            'Content-Disposition' => 'inline; filename="' . ($record->original_name ?: basename($cleanPath)) . '"',
            'Cache-Control' => 'public, max-age=31536000',
        ]);
    }

    abort(404);
})->where('path', '.*')->name('storage.serve');
Route::post('/login', [AuthController::class, 'login']);
Route::get('/register', [AuthController::class, 'register'])->name('register');
Route::post('/register', [AuthController::class, 'storeRegister']);
Route::match(['GET', 'POST'], '/logout', [AuthController::class, 'logout'])->name('logout');

// Lupa Kata Sandi & Reset Password (via Email SMTP)
Route::get('/forgot-password', [AuthController::class, 'showForgotPassword'])->name('password.request');
Route::post('/forgot-password', [AuthController::class, 'sendResetLinkEmail'])->name('password.email');
Route::get('/reset-password/{token}', [AuthController::class, 'showResetPassword'])->name('password.reset');
Route::post('/reset-password', [AuthController::class, 'resetPassword'])->name('password.update');

Route::middleware('auth')->group(function () {
    Route::get('/profil-instansi', function () {
        $aplikasis = \App\Models\MasterAplikasi::where('is_active', true)->get();
        return view('profil-instansi', compact('aplikasis'));
    })->name('profil.instansi');
    
    Route::put('/profil-instansi', [AuthController::class, 'updateInstansi'])->name('profil.instansi.update');
    Route::put('/profil/password', [AuthController::class, 'updatePassword'])->name('profil.password.update');

    Route::get('/pengaturan', [AuthController::class, 'pengaturan'])->name('pengaturan');
    Route::put('/pengaturan', [AuthController::class, 'updatePengaturan'])->name('pengaturan.update');
    Route::post('/pengaturan/bahasa', [AuthController::class, 'updateLanguage'])->name('pengaturan.bahasa');

    // Notifications (accessible by all authenticated users: Pelapor & Support)
    Route::get('/notifications/{id}/read', [App\Http\Controllers\NotificationController::class, 'markAsRead'])->name('notifications.read');
    Route::post('/notifications/mark-all-read', [App\Http\Controllers\NotificationController::class, 'markAllAsRead'])->name('notifications.markAllRead');

    // Implementasi & Go-Live Koperasi
    Route::middleware([\App\Http\Middleware\IsSupport::class])->prefix('implementasi')->name('implementasi.')->group(function () {
        Route::get('/', [\App\Http\Controllers\ImplementasiController::class, 'index'])->name('index');
        Route::post('/', [\App\Http\Controllers\ImplementasiController::class, 'store'])->name('store');
        Route::get('/{id}/edit', [\App\Http\Controllers\ImplementasiController::class, 'edit'])->name('edit');
        Route::put('/{id}', [\App\Http\Controllers\ImplementasiController::class, 'update'])->name('update');
        Route::put('/{id}/golive', [\App\Http\Controllers\ImplementasiController::class, 'updateGoLive'])->name('golive.update');
        Route::put('/{id}/cutoff', [\App\Http\Controllers\ImplementasiController::class, 'updateCutOff'])->name('cutoff.update');
        Route::put('/{id}/followup', [\App\Http\Controllers\ImplementasiController::class, 'updateFollowUp'])->name('followup.update');
        Route::get('/{id}', [\App\Http\Controllers\ImplementasiController::class, 'show'])->name('show');
        Route::delete('/{id}', [\App\Http\Controllers\ImplementasiController::class, 'destroy'])->name('destroy');
        Route::put('/checklist/{id}', [\App\Http\Controllers\ImplementasiController::class, 'updateChecklist'])->name('checklist.update');
        Route::post('/{id}/checklist', [\App\Http\Controllers\ImplementasiController::class, 'storeChecklist'])->name('checklist.store');
        Route::delete('/checklist/{id}', [\App\Http\Controllers\ImplementasiController::class, 'destroyChecklist'])->name('checklist.destroy');
    });
});

// Akses Pelapor
Route::middleware(['auth', IsPelapor::class])->prefix('pelapor')->name('pelapor.')->group(function () {
    Route::get('/dashboard', [TicketController::class, 'pelaporDashboard'])->name('dashboard');
    Route::get('/riwayat', [TicketController::class, 'pelaporRiwayat'])->name('riwayat');
    Route::get('/riwayat/export', [TicketController::class, 'exportPelapor'])->name('riwayat.export');
    Route::get('/tickets/{ticket}/dokumen', [TicketController::class, 'dokumen'])->name('tickets.dokumen');
    Route::post('/tickets', [TicketController::class, 'store'])->name('tickets.store');
    Route::put('/tickets/{ticket}/edit', [TicketController::class, 'updatePelapor'])->name('tickets.update_pelapor');
    Route::post('/tickets/{ticket}/rating', [TicketController::class, 'submitRating'])->name('tickets.rating');
    Route::post('/tickets/{ticket}/comments', [TicketController::class, 'storeComment'])->name('tickets.comment');
    Route::post('/tickets/{ticket}/upload-balasan', [TicketController::class, 'uploadBalasan'])->name('tickets.upload_balasan');
    Route::delete('/tickets/{ticket}/balasan/{index}', [TicketController::class, 'deleteBalasan'])->name('tickets.delete_balasan');
    Route::delete('/tickets/{ticket}', [TicketController::class, 'destroy'])->name('tickets.destroy');
    Route::view('/bantuan', 'pelapor.bantuan')->name('bantuan');
    Route::get('/faq/search', [FaqController::class, 'searchPublic'])->name('faq.search');

});

// Akses Support
Route::middleware(['auth', IsSupport::class])->prefix('support')->name('support.')->group(function () {
    Route::get('/dashboard', [TicketController::class, 'supportDashboard'])->name('dashboard');
    Route::get('/prioritas', [TicketController::class, 'prioritas'])->name('prioritas');
    Route::get('/tickets/{ticket}', function () {
        return redirect()->route('support.dashboard');
    });
    Route::get('/tickets/{ticket}/dokumen', [TicketController::class, 'dokumen'])->name('tickets.dokumen');
    Route::match(['PUT', 'POST'], '/tickets/{ticket}', [TicketController::class, 'updateSupport'])->name('tickets.update');
    Route::post('/tickets/{ticket}/comments', [TicketController::class, 'storeComment'])->name('tickets.comment');
    
    // Reporting
    Route::get('/recap', [ReportController::class, 'index'])->name('recap');
    Route::get('/recap/diagram', [ReportController::class, 'diagram'])->name('recap.diagram');
    Route::get('/recap/table', [ReportController::class, 'table'])->name('recap.table');
    Route::get('/recap/history-pic', [ReportController::class, 'historyPic'])->name('recap.history-pic');
    Route::get('/recap/template-surat', [ReportController::class, 'templateSurat'])->name('recap.template-surat');
    Route::get('/recap/detail', [ReportController::class, 'detail'])->name('recap.detail');
    
    // Master Data
    Route::get('/master-data', [MasterDataController::class, 'index'])->name('master-data.index');
    Route::get('/master-data/export', [MasterDataController::class, 'export'])->name('master-data.export');
    Route::post('/master-data/aplikasi', [MasterDataController::class, 'storeAplikasi'])->name('master-data.aplikasi.store');
    Route::match(['PUT', 'POST'], '/master-data/aplikasi/{id}', [MasterDataController::class, 'updateAplikasi'])->name('master-data.aplikasi.update');
    Route::delete('/master-data/aplikasi/{id}/ebook/bulk-delete', [MasterDataController::class, 'bulkDeleteEbook'])->name('master-data.aplikasi.ebook.bulk-destroy');
    Route::delete('/master-data/aplikasi/{id}/ebook/{index}', [MasterDataController::class, 'deleteEbook'])->name('master-data.aplikasi.ebook.destroy');
    Route::delete('/master-data/aplikasi/{id}', [MasterDataController::class, 'destroyAplikasi'])->name('master-data.aplikasi.destroy');
    Route::post('/master-data/kategori', [MasterDataController::class, 'storeKategori'])->name('master-data.kategori.store');
    Route::match(['PUT', 'POST'], '/master-data/kategori/{id}', [MasterDataController::class, 'updateKategori'])->name('master-data.kategori.update');
    Route::delete('/master-data/kategori/{id}', [MasterDataController::class, 'destroyKategori'])->name('master-data.kategori.destroy');
    Route::post('/master-data/koperasi/ajax-store', [MasterDataController::class, 'storeKoperasiAjax'])->name('master-data.koperasi.ajax-store');
    Route::match(['PUT', 'POST'], '/master-data/koperasi/{id}', [MasterDataController::class, 'updateKoperasi'])->name('master-data.koperasi.update');
    Route::delete('/master-data/koperasi/{id}', [MasterDataController::class, 'destroyKoperasi'])->name('master-data.koperasi.destroy');

    // Verifikasi Akun Pelapor
    Route::put('/users/{user}/verify', [UserVerificationController::class, 'verify'])->name('users.verify');
    Route::delete('/users/{user}/reject', [UserVerificationController::class, 'reject'])->name('users.reject');
    
    // Profil Saya (Support)
    Route::get('/profil-saya', [AuthController::class, 'showProfilSaya'])->name('profil.saya');
    Route::put('/profil-saya', [AuthController::class, 'updateProfilSaya'])->name('profil.saya.update');

    // Profil Lengkap Pelapor
    Route::get('/pelapor/{user}/profil', [AuthController::class, 'showPelaporProfile'])->name('pelapor.profile');

    // FAQ CRUD (Master Data)
    Route::post('/master-data/faq', [FaqController::class, 'store'])->name('master-data.faq.store');
    Route::put('/master-data/faq/{id}', [FaqController::class, 'update'])->name('master-data.faq.update');
    Route::delete('/master-data/faq/{id}', [FaqController::class, 'destroy'])->name('master-data.faq.destroy');

    // FAQ API (JSON untuk modal insert di Support)
    Route::get('/faq/list', [FaqController::class, 'allForSupport'])->name('faq.list');
});

// Akses Super Admin (Eksklusif)
Route::middleware(['auth', IsSuperAdmin::class])->prefix('superadmin')->name('superadmin.')->group(function () {
    Route::get('/pengguna', [SuperAdminController::class, 'pengguna'])->name('pengguna');
    Route::post('/pengguna', [SuperAdminController::class, 'storePengguna'])->name('pengguna.store');
    Route::put('/pengguna/{user}', [SuperAdminController::class, 'updatePengguna'])->name('pengguna.update');
    Route::delete('/pengguna/{user}', [SuperAdminController::class, 'destroyPengguna'])->name('pengguna.destroy');
});

