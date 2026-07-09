<?php

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\File;
use App\Http\Controllers\AuthController;
use App\Http\Controllers\VoucherController;
use App\Http\Controllers\UserController;
use App\Http\Controllers\TransactionController;
use App\Http\middleware\IsAdmin;
use App\Http\Controllers\KioskDeviceController;
use App\Http\Controllers\PhotoAssetController;
use App\Http\Controllers\SystemSettingController;
use App\Http\Controllers\PhotoBoothSessionController;

// Route Publik
Route::post('/admin/login', [AuthController::class, 'login']);
Route::post('/checkout', [TransactionController::class, 'checkout']);
Route::post('/doku/notification', [TransactionController::class, 'notification']);
Route::get('/checkout/status/{invoice}', [TransactionController::class, 'checkStatus']);
Route::get('/kiosk/settings', [SystemSettingController::class, 'index']);
Route::get('/kiosk/frames', [PhotoAssetController::class, 'getActiveFrames']);

// =========================================================================
// 🚀 INI DIA ROUTE YANG HILANG (Untuk Save & Print Foto)
// =========================================================================
Route::post('/sessions/save-photos', [PhotoBoothSessionController::class, 'savePhotos']);
// =========================================================================
// 1. ENDPOINT: Jalur Izin Khusus Canvas (CORS Bypass) untuk Foto Jepretan
// =========================================================================
Route::get('/raw-photo/{filename}', function ($filename) {
    $path = public_path('raw_photos/' . $filename);
    
    if (!File::exists($path)) {
        abort(404);
    }

    return response()->file($path, [
        'Access-Control-Allow-Origin' => '*',
        'Access-Control-Allow-Methods' => 'GET, OPTIONS',
    ]);
});

// =========================================================================
// 2. ENDPOINT: Proxy Image (UNTUK MENGATASI CORS PADA FRAME/BINGKAI)
// =========================================================================
Route::get('/proxy-image', function (Request $request) { 
    $url = $request->query('url');
    
    if (!$url) {
        return response()->json(['error' => 'URL parameter is missing'], 400);
    }

    if (filter_var($url, FILTER_VALIDATE_URL)) {
        try {
            if (strpos($url, 'drive.google.com') !== false) {
                $parsedUrl = parse_url($url);
                parse_str($parsedUrl['query'] ?? '', $queryParams);
                $fileId = $queryParams['id'] ?? null;

                if ($fileId) {
                    $googleDriveService = app(\App\Services\GoogleDriveService::class);
                    $fileData = $googleDriveService->downloadFile($fileId);
                    
                    return response($fileData['content'], 200)
                        ->header('Content-Type', $fileData['mimeType'])
                        ->header('Access-Control-Allow-Origin', '*');
                }
            }

            // Fallback for general external URLs
            $fileContent = file_get_contents($url);
            $headers = get_headers($url, 1);
            $mimeType = $headers['Content-Type'] ?? 'image/jpeg';
            if (is_array($mimeType)) {
                $mimeType = end($mimeType);
            }
            return response($fileContent, 200)
                ->header('Content-Type', $mimeType)
                ->header('Access-Control-Allow-Origin', '*');
        } catch (\Exception $e) {
            return response()->json(['error' => 'Failed to proxy external image: ' . $e->getMessage()], 500);
        }
    }

    $parsedUrl = parse_url($url);
    $path = $parsedUrl['path'] ?? '';
    $relativePath = str_replace('/storage/', '', $path);

    if (\Illuminate\Support\Facades\Storage::disk('public')->exists($relativePath)) {
        $file = \Illuminate\Support\Facades\Storage::disk('public')->get($relativePath);
        $type = \Illuminate\Support\Facades\Storage::disk('public')->mimeType($relativePath);
        
        return response($file, 200)->header('Content-Type', $type)->header('Access-Control-Allow-Origin', '*');
    }
    
    return response()->json(['error' => 'Image not found in storage: ' . $relativePath], 404);
});

// =========================================================================
// 3. ENDPOINT: Menjemput Foto Jepretan Asli dari Canon
// =========================================================================
Route::get('/kiosk/latest-photo', function () {
    clearstatcache();
    $directory = public_path('raw_photos');
    
    if (!File::exists($directory)) {
        File::makeDirectory($directory, 0755, true);
        return response()->json(['success' => false, 'message' => 'Folder kosong']);
    }

    $files = File::files($directory);
    
    if (empty($files)) {
        return response()->json(['success' => false, 'message' => 'Belum ada foto']);
    }

    usort($files, function ($a, $b) {
        return $b->getMTime() - $a->getMTime();
    });

    $latestFile = $files[0];
    $fileName = $latestFile->getFilename();
    
    return response()->json([
        'success' => true,
        'url' => url('/api/raw-photo/' . $fileName), 
        'filename' => $fileName
    ]);
});

// Route Terproteksi
Route::middleware(['auth:sanctum', IsAdmin::class])->prefix('admin')->group(function () {
    Route::post('/admin/logout', [AuthController::class, 'logout']);
    Route::apiResource('vouchers', VoucherController::class);
    Route::apiResource('users', UserController::class);
    Route::get('/transactions/export', [TransactionController::class, 'exportReport']);
    Route::get('/transactions/statistics', [TransactionController::class, 'statistics']);
    Route::apiResource('transactions', TransactionController::class)->only(['index', 'exportReport']);
    Route::apiResource('kiosk-devices', KioskDeviceController::class);
    Route::apiResource('photo-assets', PhotoAssetController::class);
    Route::put('/system-settings', [SystemSettingController::class, 'update']);
});