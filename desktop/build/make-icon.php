<?php

// Membuat ikon aplikasi (256x256 PNG + ICO) tanpa alat tambahan: php build/make-icon.php
$size = 256;
$img = imagecreatetruecolor($size, $size);
imagesavealpha($img, true);
imagefill($img, 0, 0, imagecolorallocatealpha($img, 0, 0, 0, 127));
$blue = imagecolorallocate($img, 37, 99, 235);
$white = imagecolorallocate($img, 255, 255, 255);
$r = 52;
imagefilledrectangle($img, $r, 0, $size - $r, $size, $blue);
imagefilledrectangle($img, 0, $r, $size, $size - $r, $blue);
foreach ([[$r, $r], [$size - $r, $r], [$r, $size - $r], [$size - $r, $size - $r]] as [$x, $y]) {
    imagefilledellipse($img, $x, $y, $r * 2, $r * 2, $blue);
}
// layar kasir
imagefilledrectangle($img, 56, 60, 200, 150, $white);
imagefilledrectangle($img, 66, 70, 190, 140, $blue);
// badan mesin kasir
imagefilledrectangle($img, 44, 160, 212, 204, $white);
imagefilledrectangle($img, 118, 150, 138, 162, $white);
// tombol
for ($i = 0; $i < 5; $i++) {
    imagefilledrectangle($img, 60 + $i * 30, 174, 76 + $i * 30, 188, $blue);
}
// struk keluar
imagefilledrectangle($img, 150, 82, 180, 128, $white);

$dir = __DIR__;
imagepng($img, "$dir/icon.png");

// ICO berisi PNG 256 (didukung Windows Vista+)
$png = file_get_contents("$dir/icon.png");
$ico = pack('vvv', 0, 1, 1).pack('CCCCvvVV', 0, 0, 0, 0, 1, 32, strlen($png), 22).$png;
file_put_contents("$dir/icon.ico", $ico);
echo "icon.png & icon.ico dibuat\n";
