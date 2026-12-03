<?php

namespace App\Domain\Proofs;

use RuntimeException;

/**
 * Mengubah gambar apa pun yang bisa dibaca server menjadi JPEG standar:
 * orientasi EXIF dibetulkan, sisi terpanjang dibatasi, warna dipertahankan.
 * HEIC/HEIF/TIFF dibaca lewat Imagick bila terpasang; tanpa Imagick, browser yang mengonversi sebelum upload.
 *
 * @return array{jpeg: string, width: int, height: int, dhash: string}
 */
class ImageNormalizer
{
    public function normalize(string $path, string $mime, int $maxEdge): array
    {
        $img = $this->decode($path, $mime);
        $img = $this->orient($img, $path, $mime);
        [$w, $h] = [imagesx($img), imagesy($img)];
        if ($w < 50 || $h < 50) {
            throw new RuntimeException('Gambar terlalu kecil untuk dibaca (minimal 50×50 piksel).');
        }

        $scale = min(1, $maxEdge / max($w, $h));
        if ($scale < 1) {
            $nw = max(1, (int) round($w * $scale));
            $nh = max(1, (int) round($h * $scale));
            $dst = imagecreatetruecolor($nw, $nh);
            imagefill($dst, 0, 0, imagecolorallocate($dst, 255, 255, 255));
            imagecopyresampled($dst, $img, 0, 0, 0, 0, $nw, $nh, $w, $h);
            imagedestroy($img);
            $img = $dst;
            [$w, $h] = [$nw, $nh];
        } else {
            // ratakan transparansi (PNG/WebP/GIF) ke latar putih agar teks tetap terbaca
            $dst = imagecreatetruecolor($w, $h);
            imagefill($dst, 0, 0, imagecolorallocate($dst, 255, 255, 255));
            imagecopy($dst, $img, 0, 0, 0, 0, $w, $h);
            imagedestroy($img);
            $img = $dst;
        }

        ob_start();
        imagejpeg($img, null, 90);
        $jpeg = (string) ob_get_clean();
        $dhash = $this->dhash($img);
        imagedestroy($img);

        return ['jpeg' => $jpeg, 'width' => $w, 'height' => $h, 'dhash' => $dhash];
    }

    public static function needsImagick(string $mime, string $ext): bool
    {
        return in_array(strtolower($ext), ['heic', 'heif', 'tif', 'tiff'], true)
            || in_array($mime, ['image/heic', 'image/heif', 'image/heic-sequence', 'image/heif-sequence', 'image/tiff'], true);
    }

    private function decode(string $path, string $mime): \GdImage
    {
        $data = file_get_contents($path);
        if ($data === false || $data === '') {
            throw new RuntimeException('File gambar kosong.');
        }
        $img = @imagecreatefromstring($data);
        if ($img instanceof \GdImage) {
            return $img;
        }
        if (class_exists(\Imagick::class)) {
            try {
                $im = new \Imagick;
                $im->readImageBlob($data);
                $im->setIteratorIndex(0); // HEIC/TIFF multi-halaman → halaman pertama
                $im->autoOrient();
                $im->setImageFormat('png');
                $img = @imagecreatefromstring($im->getImageBlob());
                $im->clear();
                if ($img instanceof \GdImage) {
                    return $img;
                }
            } catch (\Throwable) {
            }
        }
        $hint = self::needsImagick($mime, pathinfo($path, PATHINFO_EXTENSION))
            ? 'Format HEIC/TIFF belum bisa dibaca server ini. Unggah lewat aplikasi (otomatis dikonversi) atau pasang ekstensi Imagick.'
            : 'Format gambar tidak dikenali atau file rusak.';
        throw new RuntimeException($hint);
    }

    /** Putar sesuai EXIF (foto HP sering tersimpan miring). */
    private function orient(\GdImage $img, string $path, string $mime): \GdImage
    {
        if (! function_exists('exif_read_data') || ! in_array($mime, ['image/jpeg', 'image/jpg', 'image/pjpeg'], true)) {
            return $img;
        }
        $exif = @exif_read_data($path);
        $o = (int) ($exif['Orientation'] ?? 1);
        $rotated = match ($o) {
            3 => imagerotate($img, 180, 0),
            6 => imagerotate($img, -90, 0),
            8 => imagerotate($img, 90, 0),
            default => null,
        };
        if ($rotated) {
            imagedestroy($img);

            return $rotated;
        }

        return $img;
    }

    /** Difference hash 64-bit: foto ulang dari nota yang sama menghasilkan hash yang sangat mirip. */
    private function dhash(\GdImage $img): string
    {
        $small = imagecreatetruecolor(9, 8);
        imagecopyresampled($small, $img, 0, 0, 0, 0, 9, 8, imagesx($img), imagesy($img));
        $bits = '';
        for ($y = 0; $y < 8; $y++) {
            for ($x = 0; $x < 8; $x++) {
                $bits .= $this->gray($small, $x, $y) > $this->gray($small, $x + 1, $y) ? '1' : '0';
            }
        }
        imagedestroy($small);

        return str_pad(base_convert(substr($bits, 0, 32), 2, 16), 8, '0', STR_PAD_LEFT).str_pad(base_convert(substr($bits, 32), 2, 16), 8, '0', STR_PAD_LEFT);
    }

    private function gray(\GdImage $img, int $x, int $y): float
    {
        $c = imagecolorat($img, $x, $y);

        return 0.299 * (($c >> 16) & 0xFF) + 0.587 * (($c >> 8) & 0xFF) + 0.114 * ($c & 0xFF);
    }

    public static function hamming(string $a, string $b): int
    {
        $d = 0;
        for ($i = 0; $i < 16; $i += 8) {
            $x = hexdec(substr($a, $i, 8)) ^ hexdec(substr($b, $i, 8));
            $d += substr_count(decbin($x), '1');
        }

        return $d;
    }
}
