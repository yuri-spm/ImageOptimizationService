<?php

namespace App\Services;

use Illuminate\Support\Facades\Storage;
use Intervention\Image\Drivers\Gd\Driver;
use Intervention\Image\ImageManager;

class ImageOptimizationService
{
    private const SIZES = [
        'thumbnail' => [
            'small' => 300,
            'medium' => 600,
            'large' => 900,
        ],
        'featured' => [
            'small' => 400,
            'medium' => 800,
            'large' => 1200,
        ],
        'full' => [
            'small' => 600,
            'medium' => 1200,
            'large' => 1800,
        ],
    ];

    public function optimizeOnUpload(string $filePath, string $context = 'thumbnail'): array
    {
        $disk = Storage::disk('public');
        $filePath = ltrim($filePath, '/');
        $fullPath = $disk->path($filePath);

        if (!file_exists($fullPath)) {
            throw new \Exception("Arquivo não encontrado: {$filePath}");
        }

        try {
            $sizes = self::SIZES[$context] ?? self::SIZES['thumbnail'];
            $optimizedImages = [];

            foreach ($sizes as $sizeKey => $width) {
                $optimizedImages[$sizeKey] = $this->createOptimizedVersion(
                    $fullPath,
                    $filePath,
                    $width,
                    $sizeKey
                );
            }

            return [
                'original' => $filePath,
                'optimized' => $optimizedImages,
                'context' => $context,
                'sizes' => $sizes,
            ];

        } catch (\Exception $e) {
            \Log::error('Erro ao otimizar imagem', [
                'file' => $filePath,
                'error' => $e->getMessage(),
            ]);
            throw $e;
        }
    }

    private function createOptimizedVersion(
        string $fullPath,
        string $originalPath,
        int $width,
        string $sizeKey
    ): string {
        $disk = Storage::disk('public');

        $pathInfo = pathinfo($originalPath);
        $directory = $pathInfo['dirname'];
        $filename = $pathInfo['filename'];

        $optimizedFilename = "{$filename}-{$sizeKey}.webp";
        $optimizedPath = "{$directory}/{$optimizedFilename}";
        $optimizedFullPath = $disk->path($optimizedPath);

        @mkdir(dirname($optimizedFullPath), 0755, true);

        if ($this->createWithIntervention($fullPath, $optimizedFullPath, $width)) {
            return $optimizedPath;
        }

        if ($this->createWithImageMagick($fullPath, $optimizedFullPath, $width)) {
            return $optimizedPath;
        }

        throw new \RuntimeException('Nenhum driver de imagem disponível para gerar WebP.');
    }

    private function createWithIntervention(string $source, string $destination, int $width): bool
    {
        try {
            $manager = new ImageManager(new Driver());

            $manager
                ->read($source)
                ->scaleDown(width: $width)
                ->toWebp(quality: 82)
                ->save($destination);

            return file_exists($destination) && filesize($destination) > 0;
        } catch (\Throwable $e) {
            \Log::warning('Intervention não conseguiu otimizar imagem', [
                'source' => $source,
                'error' => $e->getMessage(),
            ]);

            return false;
        }
    }

    private function createWithImageMagick(string $source, string $destination, int $width): bool
    {
        $binary = trim((string) shell_exec('command -v magick || command -v convert'));

        if ($binary === '') {
            return false;
        }

        $command = sprintf(
            '%s %s -auto-orient -strip -resize %dx -quality 82 %s 2>&1',
            escapeshellcmd($binary),
            escapeshellarg($source),
            $width,
            escapeshellarg($destination)
        );

        shell_exec($command);

        return file_exists($destination) && filesize($destination) > 0;
    }

    public function hasOptimizedVersions(string $imagePath, string $context = 'thumbnail'): bool
    {
        if ($imagePath === '' || str_contains($imagePath, 'http')) {
            return false;
        }

        $disk = Storage::disk('public');
        $sizes = self::SIZES[$context] ?? self::SIZES['thumbnail'];
        $pathInfo = pathinfo(ltrim($imagePath, '/'));
        $directory = $pathInfo['dirname'];
        $filename = $pathInfo['filename'];

        foreach (array_keys($sizes) as $sizeKey) {
            if (!$disk->exists("{$directory}/{$filename}-{$sizeKey}.webp")) {
                return false;
            }
        }

        return true;
    }

    public function optimizeDirectory(string $directory, string $context = 'thumbnail', bool $force = false): int
    {
        $disk = Storage::disk('public');
        $optimized = 0;

        foreach ($disk->files($directory) as $file) {
            if (!$this->isOptimizableImage($file) || $this->isGeneratedVersion($file)) {
                continue;
            }

            if (!$force && $this->hasOptimizedVersions($file, $context)) {
                continue;
            }

            try {
                $this->optimizeOnUpload($file, $context);
                $optimized++;
            } catch (\Throwable $e) {
                \Log::error('Erro ao otimizar imagem do diretorio', [
                    'file' => $file,
                    'error' => $e->getMessage(),
                ]);
            }
        }

        return $optimized;
    }

    public function isOptimizableImage(string $file): bool
    {
        $ext = strtolower(pathinfo($file, PATHINFO_EXTENSION));

        return in_array($ext, ['jpg', 'jpeg', 'png', 'webp'], true);
    }

    public function isGeneratedVersion(string $file): bool
    {
        return (bool) preg_match('/-(small|medium|large)\.[a-z0-9]+$/i', $file);
    }

    public function generateSrcset(string $imagePath, string $context = 'thumbnail'): string
    {
        if ($imagePath === '' || str_contains($imagePath, 'http')) {
            return '';
        }

        $disk = Storage::disk('public');
        $sizes = self::SIZES[$context] ?? self::SIZES['thumbnail'];
        $imagePath = ltrim($imagePath, '/');
        $pathInfo = pathinfo($imagePath);
        $directory = $pathInfo['dirname'];
        $filename = $pathInfo['filename'];

        $srcsetParts = [];

        foreach ($sizes as $sizeKey => $width) {
            $optimizedPath = "{$directory}/{$filename}-{$sizeKey}.webp";

            if ($disk->exists($optimizedPath)) {
                $srcsetParts[] = $disk->url($optimizedPath) . " {$width}w";
            }
        }

        return implode(', ', $srcsetParts);
    }

    public function generateSizes(string $context = 'thumbnail'): string
    {
        return match ($context) {
            'thumbnail' => '(max-width: 640px) 300px, (max-width: 1024px) 600px, 900px',
            'featured' => '(max-width: 640px) 400px, (max-width: 1024px) 800px, 1200px',
            'full' => '(max-width: 640px) 600px, (max-width: 1024px) 1200px, 1800px',
            default => '100vw',
        };
    }

    public function getOptimizedUrl(string $imagePath, string $size = 'medium'): string
    {
        if ($imagePath === '' || str_contains($imagePath, 'http')) {
            return $imagePath;
        }

        $disk = Storage::disk('public');
        $imagePath = ltrim($imagePath, '/');
        $pathInfo = pathinfo($imagePath);
        $directory = $pathInfo['dirname'];
        $filename = $pathInfo['filename'];

        $optimizedPath = "{$directory}/{$filename}-{$size}.webp";

        if ($disk->exists($optimizedPath)) {
            return $disk->url($optimizedPath);
        }

        return $disk->url($imagePath);
    }

    public function cleanupOptimizedImages(string $imagePath): void
    {
        $disk = Storage::disk('public');
        $pathInfo = pathinfo($imagePath);
        $directory = $pathInfo['dirname'];
        $filename = $pathInfo['filename'];
        $ext = $pathInfo['extension'] ?? 'webp';

        foreach (self::SIZES as $sizeGroup) {
            foreach (array_keys($sizeGroup) as $sizeKey) {
                foreach (["{$directory}/{$filename}-{$sizeKey}.webp", "{$directory}/{$filename}-{$sizeKey}.{$ext}"] as $optimizedPath) {
                    if ($disk->exists($optimizedPath)) {
                        $disk->delete($optimizedPath);
                    }
                }
            }
        }
    }
}
