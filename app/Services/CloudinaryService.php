<?php

namespace App\Services;

use Illuminate\Http\UploadedFile;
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
            'upload_ticket' => hash_hmac('sha256', $userId . '|' . $publicId . '|' . $timestamp, config('app.key')),
        ];
    }

    /**
     * Verify Cloudinary's signed upload response before saving its asset URL.
     *
     * @return array{url: string, public_id: string}
     */
    public function verifyVideoUploadResponse(array $payload, string $userId): array
    {
        $this->ensureConfigured();

        $publicId = (string) ($payload['public_id'] ?? '');
        $version = (string) ($payload['version'] ?? '');
        $format = strtolower((string) ($payload['format'] ?? ''));
        $signature = (string) ($payload['signature'] ?? '');
        $secureUrl = (string) ($payload['secure_url'] ?? '');
        $timestamp = (string) ($payload['timestamp'] ?? '');
        $ticket = (string) ($payload['upload_ticket'] ?? '');
        $uploadName = basename(str_replace('\\', '/', $publicId));

        if ($publicId === '' || ! ctype_digit($version)
            || ! ctype_digit($timestamp)
            || abs(time() - (int) $timestamp) > 3600
            || ! preg_match('/^exercise-[0-9a-f-]{36}$/i', $uploadName)
            || ! in_array($format, ['mp4', 'mov', 'avi', 'webm', 'mkv'], true)) {
            throw new RuntimeException('Respons upload video Cloudinary tidak valid.');
        }

        $expectedTicket = hash_hmac('sha256', $userId . '|' . $uploadName . '|' . $timestamp, config('app.key'));
        if ($ticket === '' || ! hash_equals($expectedTicket, $ticket)) {
            throw new RuntimeException('Tanda upload video tidak cocok dengan sesi mentor.');
        }

        $expectedSignature = sha1("public_id={$publicId}&version={$version}" . $this->apiSecret);
        if ($signature === '' || ! hash_equals($expectedSignature, $signature)) {
            throw new RuntimeException('Signature respons upload video Cloudinary tidak valid.');
        }

        $url = parse_url($secureUrl);
        $expectedPrefix = '/' . $this->cloudName . '/video/upload/v' . $version . '/';
        $expectedSuffix = '/' . $publicId . '.' . $format;
        if (($url['scheme'] ?? null) !== 'https'
            || ($url['host'] ?? null) !== 'res.cloudinary.com'
            || ! str_starts_with($url['path'] ?? '', $expectedPrefix)
            || ! str_ends_with($url['path'] ?? '', $expectedSuffix)) {
            throw new RuntimeException('URL video Cloudinary tidak cocok dengan respons upload.');
        }

        return ['url' => $secureUrl, 'public_id' => $publicId];
    }

    /**
     * Upload video latihan ke Cloudinary.
     *
     * @return array ['url' => string secure_url, 'public_id' => string]
     */
    public function uploadVideo(UploadedFile $file): array
    {
        $this->ensureConfigured();

        $timestamp = time();

        // Hanya parameter yang dikirim ke Cloudinary (selain file, api_key, signature)
        // yang ikut ditandatangani.
        $signedParams = [
            'folder'    => $this->folder,
            'timestamp' => $timestamp,
        ];

        $response = Http::attach(
            'file',
            fopen($file->getRealPath(), 'r'),
            $file->getClientOriginalName()
        )->post("https://api.cloudinary.com/v1_1/{$this->cloudName}/video/upload", [
            'api_key'   => $this->apiKey,
            'timestamp' => $timestamp,
            'folder'    => $this->folder,
            'signature' => $this->generateSignature($signedParams),
        ]);

        if (! $response->successful()) {
            throw new RuntimeException('Gagal mengunggah video ke Cloudinary: ' . $response->body());
        }

        $data = $response->json();

        return [
            'url'       => $data['secure_url'],
            'public_id' => $data['public_id'],
        ];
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
     * Upload gambar (mis. foto profil) ke Cloudinary.
     *
     * @return array ['url' => string secure_url, 'public_id' => string]
     */
    public function uploadImage(UploadedFile $file, ?string $folder = null): array
    {
        $this->ensureConfigured();

        $folder = $folder ?? $this->folder;
        $timestamp = time();

        $signedParams = [
            'folder'    => $folder,
            'timestamp' => $timestamp,
        ];

        $response = Http::attach(
            'file',
            fopen($file->getRealPath(), 'r'),
            $file->getClientOriginalName()
        )->post("https://api.cloudinary.com/v1_1/{$this->cloudName}/image/upload", [
            'api_key'   => $this->apiKey,
            'timestamp' => $timestamp,
            'folder'    => $folder,
            'signature' => $this->generateSignature($signedParams),
        ]);

        if (! $response->successful()) {
            throw new RuntimeException('Gagal mengunggah gambar ke Cloudinary: ' . $response->body());
        }

        $data = $response->json();

        return [
            'url'       => $data['secure_url'],
            'public_id' => $data['public_id'],
        ];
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
