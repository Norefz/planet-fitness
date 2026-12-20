<?php

namespace App\Services;

use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use RuntimeException;

class CloudinaryService
{
    private ?string $cloudName;
    private ?string $apiKey;
    private ?string $apiSecret;
    private string $folder;

    public function __construct()
    {
        $this->cloudName = config('services.cloudinary.cloud_name');
        $this->apiKey    = config('services.cloudinary.api_key');
        $this->apiSecret = config('services.cloudinary.api_secret');
        $this->folder    = config('services.cloudinary.folder', 'workout-exercises');
    }

    /**
     * Pastikan kredensial Cloudinary sudah dikonfigurasi sebelum benar-benar
     * memanggil API-nya. Constructor sengaja tidak melempar error di sini,
     * supaya controller yang meng-inject service ini (lewat DI) tidak ikut
     * gagal dipakai untuk aksi yang sama sekali tidak menyentuh Cloudinary
     * (mis. hanya menampilkan/menyimpan data teks) saat env belum diisi.
     */
    private function ensureConfigured(): void
    {
        if (! $this->cloudName || ! $this->apiKey || ! $this->apiSecret) {
            throw new RuntimeException(
                'Cloudinary belum dikonfigurasi. Pastikan CLOUDINARY_CLOUD_NAME, '
                . 'CLOUDINARY_API_KEY, dan CLOUDINARY_API_SECRET sudah diisi di file .env.'
            );
        }
    }

    /**
     * Create short-lived parameters for a signed browser-to-Cloudinary upload.
     * The API secret stays on the server; only the signed request is returned.
     */
    public function createVideoUploadSignature(string $userId): array
    {
        $this->ensureConfigured();

        $timestamp = time();
        $publicId = 'exercise-' . Str::uuid();
        $signedParams = [
            'folder' => $this->folder,
            'public_id' => $publicId,
            'timestamp' => $timestamp,
        ];

        return [
            'cloud_name' => $this->cloudName,
            'api_key' => $this->apiKey,
            'upload_url' => "https://api.cloudinary.com/v1_1/{$this->cloudName}/video/upload",
            'folder' => $this->folder,
            'public_id' => $publicId,
            'timestamp' => $timestamp,
            'signature' => $this->generateSignature($signedParams),
            'upload_ticket' => $this->uploadTicket($userId, $publicId, $timestamp, 'video', $this->folder),
        ];
    }

    public function createImageUploadSignature(string $userId, string $folder): array
    {
        $this->ensureConfigured();

        $timestamp = time();
        $publicId = 'profile-' . Str::uuid();
        $signedParams = [
            'folder' => $folder,
            'public_id' => $publicId,
            'timestamp' => $timestamp,
        ];

        return [
            'cloud_name' => $this->cloudName,
            'api_key' => $this->apiKey,
            'upload_url' => "https://api.cloudinary.com/v1_1/{$this->cloudName}/image/upload",
            'folder' => $folder,
            'public_id' => $publicId,
            'timestamp' => $timestamp,
            'signature' => $this->generateSignature($signedParams),
            'upload_ticket' => $this->uploadTicket($userId, $publicId, $timestamp, 'image', $folder),
        ];
    }

    /** @return array{url: string, public_id: string} */
    public function verifyImageUploadResponse(array $payload, string $userId, string $folder): array
    {
        return $this->verifyDirectUploadResponse(
            $payload,
            $userId,
            'image',
            $folder,
            'profile-',
            ['jpg', 'jpeg', 'png', 'webp'],
            2 * 1024 * 1024,
        );
    }

    /**
     * Verify Cloudinary's signed upload response before saving its asset URL.
     *
     * @return array{url: string, public_id: string}
     */
    public function verifyVideoUploadResponse(array $payload, string $userId): array
    {
        return $this->verifyDirectUploadResponse(
            $payload,
            $userId,
            'video',
            $this->folder,
            'exercise-',
            ['mp4', 'mov', 'avi', 'webm', 'mkv'],
            100 * 1024 * 1024,
        );
    }

    private function verifyDirectUploadResponse(array $payload, string $userId, string $resourceType, string $folder, string $publicIdPrefix, array $allowedFormats, int $maxBytes): array
    {
        $this->ensureConfigured();

        $publicId = (string) ($payload['public_id'] ?? '');
        $version = (string) ($payload['version'] ?? '');
        $format = strtolower((string) ($payload['format'] ?? ''));
        $responseSignature = (string) ($payload['signature'] ?? '');
        $secureUrl = (string) ($payload['secure_url'] ?? '');
        $timestamp = (string) ($payload['timestamp'] ?? '');
        $ticket = (string) ($payload['upload_ticket'] ?? '');
        $uploadName = basename(str_replace('\\', '/', $publicId));

        if ($publicId === '' || ! ctype_digit($version)
            || ! ctype_digit($timestamp)
            || abs(time() - (int) $timestamp) > 3600
            || ! preg_match('/^' . preg_quote($publicIdPrefix, '/') . '[0-9a-f-]{36}$/i', $uploadName)
            || ! in_array($format, $allowedFormats, true)) {
            throw new RuntimeException('Respons upload Cloudinary tidak valid.');
        }

        $expectedTicket = $this->uploadTicket($userId, $uploadName, $timestamp, $resourceType, $folder);
        if ($ticket === '' || ! hash_equals($expectedTicket, $ticket)) {
            throw new RuntimeException('Tanda upload tidak cocok dengan akun yang sedang login.');
        }

        $expectedSignature = sha1("public_id={$publicId}&version={$version}" . $this->apiSecret);
        if ($responseSignature === '' || ! hash_equals($expectedSignature, $responseSignature)) {
            throw new RuntimeException('Signature respons upload Cloudinary tidak valid.');
        }

        $url = parse_url($secureUrl);
        $expectedPrefix = '/' . $this->cloudName . '/' . $resourceType . '/upload/v' . $version . '/';
        $expectedSuffix = '/' . $publicId . '.' . $format;
        if (($url['scheme'] ?? null) !== 'https'
            || ($url['host'] ?? null) !== 'res.cloudinary.com'
            || ! str_starts_with($url['path'] ?? '', $expectedPrefix)
            || ! str_ends_with($url['path'] ?? '', $expectedSuffix)) {
            throw new RuntimeException('URL upload Cloudinary tidak cocok dengan tipe file yang diizinkan.');
        }

        $encodedPublicId = implode('/', array_map('rawurlencode', explode('/', $publicId)));
        $assetResponse = Http::acceptJson()
            ->withBasicAuth($this->apiKey, $this->apiSecret)
            ->connectTimeout(5)
            ->timeout(10)
            ->get("https://api.cloudinary.com/v1_1/{$this->cloudName}/resources/{$resourceType}/upload/{$encodedPublicId}");

        if (! $assetResponse->successful()) {
            throw new RuntimeException('Cloudinary tidak bisa memverifikasi file yang baru diunggah.');
        }

        $asset = $assetResponse->json();
        if (($asset['resource_type'] ?? null) !== $resourceType
            || ($asset['public_id'] ?? null) !== $publicId
            || (string) ($asset['version'] ?? '') !== $version
            || strtolower((string) ($asset['format'] ?? '')) !== $format
            || ($asset['secure_url'] ?? null) !== $secureUrl
            || (int) ($asset['bytes'] ?? ($maxBytes + 1)) > $maxBytes) {
            throw new RuntimeException('File Cloudinary bukan gambar/video yang didukung atau melebihi batas ukuran.');
        }

        return ['url' => $asset['secure_url'], 'public_id' => $asset['public_id']];
    }

    private function uploadTicket(string $userId, string $publicId, int|string $timestamp, string $resourceType, string $folder): string
    {
        return hash_hmac(
            'sha256',
            implode('|', [$userId, $publicId, $timestamp, $resourceType, $folder]),
            (string) config('app.key'),
        );
    }

    /**
     * Hapus video dari Cloudinary berdasarkan public_id (mis. saat diganti/dihapus).
     */
    public function deleteVideo(string $publicId): void
    {
        $this->ensureConfigured();

        $timestamp = time();

        $signedParams = [
            'public_id' => $publicId,
            'timestamp' => $timestamp,
        ];

        Http::asForm()->post("https://api.cloudinary.com/v1_1/{$this->cloudName}/video/destroy", [
            'public_id' => $publicId,
            'api_key'   => $this->apiKey,
            'timestamp' => $timestamp,
            'signature' => $this->generateSignature($signedParams),
        ]);
        // Tidak throw error jika video sudah tidak ada di Cloudinary
    }

    /**
     * Hapus gambar dari Cloudinary berdasarkan public_id (mis. saat foto profil diganti/dihapus).
     */
    public function deleteImage(string $publicId): void
    {
        $this->ensureConfigured();

        $timestamp = time();

        $signedParams = [
            'public_id' => $publicId,
            'timestamp' => $timestamp,
        ];

        Http::asForm()->post("https://api.cloudinary.com/v1_1/{$this->cloudName}/image/destroy", [
            'public_id' => $publicId,
            'api_key'   => $this->apiKey,
            'timestamp' => $timestamp,
            'signature' => $this->generateSignature($signedParams),
        ]);
        // Tidak throw error jika gambar sudah tidak ada di Cloudinary
    }

    /**
     * Signature Cloudinary: sha1("param1=val1&param2=val2..." + api_secret),
     * parameter diurutkan alfabetis, tanpa api_key/file/signature/resource_type.
     */
    private function generateSignature(array $params): string
    {
        ksort($params);

        $paramString = collect($params)
            ->map(fn ($value, $key) => "{$key}={$value}")
            ->implode('&');

        return sha1($paramString . $this->apiSecret);
    }
}
