<?php

namespace App\Http\Controllers; 

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use App\Models\PhotoboothSession; 
use App\Models\SessionPhoto;      
use Carbon\Carbon;
use Illuminate\Support\Facades\File; 

class PhotoBoothSessionController extends Controller
{
    public function savePhotos(Request $request)
    {
        // 1. Validasi input dari Frontend React
        $request->validate([
            'final_photo'     => 'required|string', 
            'raw_photos'      => 'nullable|array',  
            'transaction_id'  => 'nullable|integer', 
            'kiosk_device_id' => 'nullable|integer', 
        ]);

        try {
            DB::beginTransaction();

            $googleDriveService = app(\App\Services\GoogleDriveService::class);

            // 2. Generate UUID untuk Sesi
            $sessionUuid = Str::uuid()->toString();

            // 3. Decode dan Simpan Foto Final (Gabungan 2R)
            // Final photo dari canvas Next.js PASTI berbentuk Base64
            $finalImage = $request->final_photo;
            $finalFileName = 'final_' . $sessionUuid . '.jpg';
            $finalFilePathLocal = 'sessions/' . $finalFileName;
            
            $imageParts = explode(";base64,", $finalImage);
            $imageBase64 = base64_decode($imageParts[1]);
            
            // Simpan lokal (untuk printer & backup)
            Storage::disk('public')->put($finalFilePathLocal, $imageBase64);
            
            // Upload ke Google Drive
            $finalDrive = $googleDriveService->uploadFile($imageBase64, $finalFileName, 'image/jpeg');
            $finalUrl = $finalDrive['webContentLink']; // URL download langsung dari Google Drive
            $finalFilePath = $finalDrive['webContentLink']; // Simpan URL Google Drive di database

            // 4. Simpan ke Database menggunakan Model (Eloquent)
            $session = PhotoboothSession::create([
                'session_uuid'        => $sessionUuid,
                'transaction_id'      => $request->transaction_id,  
                'kiosk_device_id'     => $request->kiosk_device_id, 
                'start_time'          => Carbon::now(),
                'end_time'            => Carbon::now(),
                'final_photo_path'    => $finalFilePath,
                'download_expired_at' => Carbon::now()->addHour(), 
            ]);

            // =================================================================
            // 5. Simpan Foto Mentah ke Google Drive & Database
            // =================================================================
            if ($request->has('raw_photos')) {
                foreach ($request->raw_photos as $index => $rawPhoto) {
                    $rawFileName = 'raw_' . $sessionUuid . '_' . $index . '.jpg';
                    $rawFilePathLocal = 'sessions/' . $rawFileName;
                    $rawContent = null;
                    
                    // Cek apakah ini Base64 atau URL
                    if (strpos($rawPhoto, ';base64,') !== false) {
                        // Jika Base64 (dari kamera darurat/webcam)
                        $rawParts = explode(";base64,", $rawPhoto);
                        $rawBase64 = base64_decode($rawParts[1]);
                        Storage::disk('public')->put($rawFilePathLocal, $rawBase64);
                        $rawContent = $rawBase64;
                    } else {
                        // Jika URL biasa (dari Canon DSLR), ekstrak nama filenya
                        $parsedUrl = parse_url($rawPhoto);
                        $pathInfo = pathinfo($parsedUrl['path']);
                        $originalFileName = $pathInfo['basename']; // misal: IMG_0001.JPG
                        
                        $sourceFile = public_path('raw_photos/' . $originalFileName);
                        
                        // Salin (Copy) file fisik dari folder public ke folder storage
                        if (File::exists($sourceFile)) {
                            File::copy($sourceFile, Storage::disk('public')->path($rawFilePathLocal));
                            $rawContent = File::get($sourceFile);
                        }
                    }

                    if ($rawContent) {
                        // Upload ke Google Drive
                        $rawDrive = $googleDriveService->uploadFile($rawContent, $rawFileName, 'image/jpeg');
                        $rawPhotoPath = $rawDrive['webContentLink'];
                    } else {
                        $rawPhotoPath = $rawFilePathLocal; // Fallback jika upload gagal
                    }

                    SessionPhoto::create([
                        'photobooth_session_id' => $session->id,
                        'raw_photo_path'        => $rawPhotoPath,
                        'is_selected'           => true, 
                    ]);
                }
            }

            DB::commit();

            // =================================================================
            // 6. 🖨️ AUTO-PRINT KE DNP RX1HS (MELEMPAR KE HOT FOLDER)
            // =================================================================
            try {
                $sourceFilePath = Storage::disk('public')->path($finalFilePathLocal);
                
                // KITA KEMBALI GUNAKAN FOLDER 2x6
                $hotFolderDirectory = 'C:\DNP\HotFolderPrint\Prints\s2x6'; 
                
                if (!File::exists($hotFolderDirectory)) {
                    File::makeDirectory($hotFolderDirectory, 0755, true);
                }

                $printTarget = $hotFolderDirectory . '\\' . $finalFileName;

                if (File::exists($sourceFilePath)) {
                    
                    // Buka gambar asli 1200x1800
                    $sourceImage = imagecreatefromjpeg($sourceFilePath);
                    
                    // Buat kanvas kosong ukuran 600x1800 (Separuh/1 Lajur saja)
                    $leftStrip = imagecreatetruecolor(600, 1800);
                    
                    // Salin (Crop) hanya bagian kiri gambar ke kanvas baru
                    imagecopy($leftStrip, $sourceImage, 0, 0, 0, 0, 600, 1800);
                    
                    // Simpan hasil crop langsung ke Hot Folder DNP
                    imagejpeg($leftStrip, $printTarget, 100);
                    
                    // Bersihkan memori server
                    imagedestroy($sourceImage);
                    imagedestroy($leftStrip);

                    \Log::info("BERHASIL dikirim ke printer (Crop Mode): " . $printTarget);
                } else {
                    \Log::error("GAGAL dikirim ke printer: File sumber tidak ditemukan.");
                }
            } catch (\Exception $e) {
                \Log::error("ERROR Printer DNP: " . $e->getMessage());
            }
            // =================================================================

            return response()->json([
                'success' => true,
                'message' => 'Foto berhasil disimpan!',
                'download_link' => $finalUrl, 
            ], 200);

        } catch (\Exception $e) {
            DB::rollBack();
            return response()->json([
                'success' => false,
                'message' => 'Gagal menyimpan foto: ' . $e->getMessage()
            ], 500);
        }
    }
}