<?php

declare(strict_types=1);

/**
 * Generate the plugin's 32x32 PNG icon without GD.
 * Usage: php tools/make-icon.php [output.png]
 */

$width = 32;
$height = 32;
$raw = '';

for ($y = 0; $y < $height; $y++) {
    $raw .= "\x00";

    for ($x = 0; $x < $width; $x++) {
        $dx = $x - 15.5;
        $dy = $y - 15.5;
        $outside = sqrt($dx * $dx + $dy * $dy) > 14.5;

        if ($outside) {
            $raw .= "\x00\x00\x00\x00";
            continue;
        }

        $moon = sqrt(($x - 18) ** 2 + ($y - 13) ** 2) <= 10.5
            && sqrt(($x - 14) ** 2 + ($y - 15) ** 2) >= 10;

        $raw .= $moon
            ? "\xf5\xf5\xf5\xff"
            : "\x22\x3d\x5c\xff";
    }
}

$chunk = static function (string $type, string $data): string {
    return pack('N', strlen($data)) . $type . $data . pack('N', crc32($type . $data));
};

$png = "\x89PNG\r\n\x1a\n"
    . $chunk('IHDR', pack('NNCCCCC', $width, $height, 8, 6, 0, 0, 0))
    . $chunk('IDAT', gzcompress($raw, 9))
    . $chunk('IEND', '');

$output = $argv[1] ?? __DIR__ . '/../src/ha-s3-sleep.png';

if (file_put_contents($output, $png) === false) {
    fwrite(STDERR, "Could not write {$output}\n");
    exit(1);
}

echo "Wrote {$output}\n";
