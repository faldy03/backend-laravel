<?php

namespace App\Services;

use Google\Client;
use Google\Service\Drive;
use Google\Service\Drive\DriveFile;

class GoogleDriveService
{
    protected $client;
    protected $driveService;

    public function __construct()
    {
        $this->client = new Client();
        
        $credentialsPath = env('GOOGLE_DRIVE_CREDENTIALS_PATH');
        if ($credentialsPath) {
            // Resolve relative path from base path if it doesn't start with / or Windows drive (e.g. C:\)
            if (!preg_match('/^(?:[a-zA-Z]:[\\\\\/]|\/)/', $credentialsPath)) {
                $credentialsPath = base_path($credentialsPath);
            }
        } else {
            $credentialsPath = storage_path('app/private/google-credentials.json');
        }

        if (file_exists($credentialsPath)) {
            $this->client->setAuthConfig($credentialsPath);
        } else {
            throw new \Exception("Google credentials file not found at: " . $credentialsPath);
        }

        $this->client->addScope(Drive::DRIVE);
        $this->driveService = new Drive($this->client);
    }

    /**
     * Upload a file to Google Drive.
     *
     * @param string $fileContent Binary content of the file or base64 decoded bytes.
     * @param string $fileName Name of the file in Google Drive.
     * @param string $mimeType Mime type of the file.
     * @return array Array containing id and webViewLink / webContentLink of the uploaded file.
     */
    public function uploadFile($fileContent, $fileName, $mimeType = 'image/jpeg')
    {
        $fileMetadata = new DriveFile([
            'name' => $fileName,
        ]);

        $folderId = env('GOOGLE_DRIVE_FOLDER_ID');
        // Clean up placeholder or default value if they left it
        if ($folderId && !str_contains($folderId, '1XwS8X_...')) {
            $fileMetadata->setParents([$folderId]);
        }

        $file = $this->driveService->files->create($fileMetadata, [
            'data' => $fileContent,
            'mimeType' => $mimeType,
            'uploadType' => 'multipart',
            'fields' => 'id, webViewLink, webContentLink'
        ]);

        // Set permission to anyone with link can view (publicly readable)
        $this->makeFilePublic($file->id);

        // Fetch the updated fields to get webViewLink / webContentLink
        $file = $this->driveService->files->get($file->id, ['fields' => 'id, webViewLink, webContentLink']);

        return [
            'id' => $file->id,
            'webViewLink' => $file->webViewLink,
            'webContentLink' => $file->webContentLink,
        ];
    }

    /**
     * Delete a file from Google Drive.
     *
     * @param string $fileId
     * @return bool
     */
    public function deleteFile($fileId)
    {
        try {
            $this->driveService->files->delete($fileId);
            return true;
        } catch (\Exception $e) {
            \Log::error("Failed to delete file from Google Drive (ID: $fileId): " . $e->getMessage());
            return false;
        }
    }

    /**
     * Download / Fetch file contents directly from Google Drive.
     *
     * @param string $fileId
     * @return array Array containing body content and mimeType
     */
    public function downloadFile($fileId)
    {
        $response = $this->driveService->files->get($fileId, ['alt' => 'media']);
        $content = $response->getBody()->getContents();

        $metadata = $this->driveService->files->get($fileId, ['fields' => 'mimeType']);
        $mimeType = $metadata->mimeType ?? 'image/jpeg';

        return [
            'content' => $content,
            'mimeType' => $mimeType,
        ];
    }

    /**
     * Set file permission to public.
     *
     * @param string $fileId
     * @return void
     */
    protected function makeFilePublic($fileId)
    {
        try {
            $permission = new \Google\Service\Drive\Permission([
                'type' => 'anyone',
                'role' => 'reader',
            ]);
            $this->driveService->permissions->create($fileId, $permission);
        } catch (\Exception $e) {
            \Log::error("Failed to make Google Drive file public (ID: $fileId): " . $e->getMessage());
        }
    }
}
