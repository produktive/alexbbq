<?php

namespace App\Console\Commands;

use GdImage;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\File;
use RuntimeException;

#[Signature('pwa:generate {--force : Rebuild all iOS startup images}')]
#[Description('Render the iOS startup images listed in the PWA manifest')]
class GeneratePwaSplash extends Command
{
    public function handle(): int
    {
        $output = public_path('pwa-splash');
        $source = public_path('pwa-icon-512.png');
        $manifest = file_get_contents(resource_path('data/pwa-splash-screens.json'));
        $screens = json_decode($manifest, true, flags: JSON_THROW_ON_ERROR);
        $name = config('app.name');
        $background = config('pwa.background_color');
        if (! preg_match('/^#([0-9a-f]{6})$/i', $background, $color)) {
            $this->error('PWA_BACKGROUND_COLOR must be a six-digit hex color, e.g. #1d293d.');

            return self::FAILURE;
        }

        $font = $this->font();
        $stamp = storage_path('app/pwa-splash.sha256');
        $fingerprint = hash('sha256', serialize([
            hash_file('sha256', __FILE__), hash_file('sha256', $source),
            hash_file('sha256', $font), $manifest, $name, $background,
        ]));
        $rebuild = $this->option('force') || ! is_file($stamp) || file_get_contents($stamp) !== $fingerprint;

        File::ensureDirectoryExists($output);
        $icon = imagecreatefrompng($source);
        $generated = 0;
        foreach ($screens as $screen) {
            if (! preg_match('/^apple-splash-([1-9][0-9]{1,3})-([1-9][0-9]{1,3})\.png$/D', $screen['file'], $size)) {
                throw new RuntimeException('Invalid splash filename in pwa-splash-screens.json');
            }

            $path = $output.'/'.$screen['file'];
            if (! $rebuild && is_file($path) && filesize($path) > 0) {
                continue;
            }

            $this->render($path, (int) $size[1], (int) $size[2], $icon, hexdec($color[1]), $font, $name);
            $generated++;
        }

        if ($rebuild) {
            File::replace($stamp, $fingerprint);
        }
        $this->info("Generated {$generated} of ".count($screens).' startup images.');

        return self::SUCCESS;
    }

    private function font(): string
    {
        foreach ([
            '/usr/share/fonts/truetype/dejavu/DejaVuSans-Bold.ttf',
            '/System/Library/Fonts/Supplemental/Arial Bold.ttf',
            'C:/Windows/Fonts/arialbd.ttf',
        ] as $font) {
            if (is_readable($font)) {
                return $font;
            }
        }

        throw new RuntimeException('Install fonts-dejavu-core or Arial Bold to render startup images.');
    }

    // Keep only one full-resolution canvas alive on memory-constrained Pis.
    private function render(string $path, int $width, int $height, GdImage $icon, int $background, string $font, string $name): void
    {
        $canvas = imagecreatetruecolor($width, $height);
        imagefill($canvas, 0, 0, $background);
        $side = (int) round(min($width, $height) * 0.4);
        $left = intdiv($width - $side, 2);
        $top = intdiv($height - $side, 2);
        imagecopyresampled($canvas, $icon, $left, $top, 0, 0, $side, $side, imagesx($icon), imagesy($icon));

        $points = max(24, $width * 0.055 * 0.75);
        $box = imagettfbbox($points, 0, $font, $name);
        $points *= min(1, $width * 0.9 / max(1, $box[2] - $box[0]));
        $box = imagettfbbox($points, 0, $font, $name);
        $x = intdiv($width - $box[2] - $box[0], 2);
        $y = $top + $side + (int) round($width * 0.04) - $box[7];
        imagettftext($canvas, $points, 0, $x, $y, 0xFAFAFA, $font, $name);

        $temp = tempnam(dirname($path), 'splash-');
        try {
            if (! imagepng($canvas, $temp, 3) || ! filesize($temp)) {
                throw new RuntimeException("Could not write {$path}");
            }
            chmod($temp, 0644);
            rename($temp, $path);
        } finally {
            if (is_file($temp)) {
                unlink($temp);
            }
        }
    }
}
