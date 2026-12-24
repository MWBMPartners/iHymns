<?php

declare(strict_types=1);

/**
 * iHymns - uploaded profile photos: hostile files are refused, good ones are redrawn (accounts plan W11, #2300)
 * ============================================================================
 *
 * ELI5
 * ----
 * Anyone can send us a "picture". This guard sends the nastiest files it can build (text, SVG, a file that
 * pretends to be two things, an enormous picture described in a tiny file, a file over the size limit) and checks
 * each is refused with the right reason. It also sends good pictures and checks what comes back is always a
 * 512 pixel JPEG with nothing hidden in it (no location data, nothing tacked on the end).
 *
 * Detailed
 * --------
 *  1. REFUSED, with a machine reason and the right status, BEFORE decoding: empty, wrong type (text, PDF, GIF,
 *     SVG with and without an XML prologue), over 5 MB, a picture header claiming 60000 x 60000 (a "decompression
 *     bomb": tiny file, huge picture), 5000 x 5000 (over 16 megapixels), 9000 x 10 (a side over 8000).
 *  2. LIARS. A file whose first bytes say PNG but whose header says something else; a JPEG with script text
 *     tacked on the end; a truncated JPEG. None may ever come back as anything but a clean 512 JPEG or a refusal.
 *  3. REDRAWN. JPEG, PNG (with see-through parts) and WebP all come back as exactly 512 x 512 JPEG; a JPEG
 *     carrying GPS data and a comment comes back with neither; a picture with a PHP tag after it comes back without it.
 *  4. The source: the photo is only accepted through userAvatarPhotoProcess; SVG is not an accepted type;
 *     avatar.php sends nosniff + a sandboxing CSP, only reads `id`, and the .htaccess alias exists.
 *
 * Mutation proofs (run, seen red, restored) are recorded in the W11 commit: size check removed, the dimension
 * check removed, the type/header agreement check removed, the redraw replaced by a copy of the bytes.
 *
 *   php tests/php/test-avatar-photo-hostile.php
 */

$repo = dirname(__DIR__, 2);
$web  = $repo . '/appWeb/public_html';
require_once $web . '/includes/avatar.php';

$fail = 0;
function chk(string $label, bool $cond, string $detail = ''): void
{
    global $fail;
    echo ($cond ? '  PASS  ' : '  FAIL  ') . $label . ($cond || $detail === '' ? '' : " - $detail") . "\n";
    if (!$cond) { $fail++; }
}

if (!extension_loaded('gd')) {
    echo "  SKIP  the GD picture library is not installed - the hostile-file checks did NOT run (NOT RUN).\n";
    exit(0);
}

$dir = sys_get_temp_dir() . '/ihymns-avatar-' . bin2hex(random_bytes(4));
mkdir($dir);
register_shutdown_function(static function () use ($dir): void {
    foreach (glob($dir . '/*') ?: [] as $f) { @unlink($f); }
    @rmdir($dir);
});
function put(string $name, string $bytes): string { global $dir; $p = $dir . '/' . $name; file_put_contents($p, $bytes); return $p; }
function png_header_only(int $w, int $h): string
{
    /* A real, tiny PNG whose header CLAIMS a huge size: signature + IHDR + IEND, no pixel data at all. */
    $ihdr = pack('NNCCCCC', $w, $h, 8, 2, 0, 0, 0);
    $chunk = static fn(string $type, string $data): string => pack('N', strlen($data)) . $type . $data . pack('N', crc32($type . $data));
    return "\x89PNG\r\n\x1a\n" . $chunk('IHDR', $ihdr) . $chunk('IEND', '');
}
function jpeg_bytes(int $w = 64, int $h = 48): string
{
    $im = imagecreatetruecolor($w, $h);
    imagefilledrectangle($im, 0, 0, $w, $h, imagecolorallocate($im, 200, 30, 30));
    imagefilledellipse($im, (int)($w / 2), (int)($h / 2), (int)($w / 2), (int)($h / 2), imagecolorallocate($im, 20, 20, 200));
    ob_start(); imagejpeg($im, null, 90); return (string)ob_get_clean();
}
function reason(array $r): string { return $r['ok'] ? 'ok' : $r['reason'] . '/' . $r['status']; }
function dims(string $bytes): array { $i = @getimagesizefromstring($bytes); return is_array($i) ? [$i[0], $i[1], $i[2]] : [0, 0, 0]; }

echo "1. refused, before decoding\n";
chk('an empty file is refused', reason(userAvatarPhotoProcess(put('empty', ''))) === 'photo_empty/400');
chk('a text file is refused as the wrong type', reason(userAvatarPhotoProcess(put('t.txt', "hello world\n"))) === 'photo_type/415');
chk('a PDF is refused as the wrong type', reason(userAvatarPhotoProcess(put('a.pdf', "%PDF-1.7\n1 0 obj<<>>endobj\n"))) === 'photo_type/415');
chk('a GIF is refused as the wrong type', reason(userAvatarPhotoProcess(put('a.gif', "GIF89a\x01\x00\x01\x00\x80\x00\x00\x00\x00\x00\xff\xff\xff,\x00\x00\x00\x00\x01\x00\x01\x00\x00\x02\x02D\x01\x00;"))) === 'photo_type/415');
chk('an SVG is refused', reason(userAvatarPhotoProcess(put('a.svg', '<svg xmlns="http://www.w3.org/2000/svg" width="10" height="10"><script>alert(1)</script></svg>'))) === 'photo_type/415');
chk('an SVG with an XML prologue is refused', reason(userAvatarPhotoProcess(put('b.svg', '<?xml version="1.0"?><svg xmlns="http://www.w3.org/2000/svg"/>'))) === 'photo_type/415');
chk('an HTML file named like a picture is refused', reason(userAvatarPhotoProcess(put('c.jpg', '<html><script>alert(1)</script></html>'))) === 'photo_type/415');
$big = "\xFF\xD8\xFF\xE0" . str_repeat('A', USER_AVATAR_PHOTO_MAX_BYTES);
chk('a file over 5 MB is refused as too large (before anything is decoded)', reason(userAvatarPhotoProcess(put('big.jpg', $big))) === 'photo_too_large/413');
unset($big);
chk('a header claiming 60000 x 60000 (a tiny file describing an enormous picture) is refused', reason(userAvatarPhotoProcess(put('bomb.png', png_header_only(60000, 60000)))) === 'photo_dimensions/413');
chk('5000 x 5000 (over 16 megapixels) is refused', reason(userAvatarPhotoProcess(put('p25.png', png_header_only(5000, 5000)))) === 'photo_dimensions/413');
chk('9000 x 10 (a side longer than 8000) is refused', reason(userAvatarPhotoProcess(put('long.png', png_header_only(9000, 10)))) === 'photo_dimensions/413');
chk('0 x 0 is refused', in_array(reason(userAvatarPhotoProcess(put('zero.png', png_header_only(0, 0)))), ['photo_dimensions/413', 'photo_invalid/422'], true));

echo "2. files that lie\n";
chk('PNG signature followed by JPEG bytes (the type and the header disagree) is refused', in_array(reason(userAvatarPhotoProcess(put('liar.png', "\x89PNG\r\n\x1a\n" . jpeg_bytes()))), ['photo_invalid/422', 'photo_dimensions/413'], true));
chk('a JPEG signature with garbage after it is refused as not a real picture', reason(userAvatarPhotoProcess(put('junk.jpg', "\xFF\xD8\xFF\xE0" . str_repeat("\x00", 200)))) === 'photo_invalid/422');
chk('a file that starts like a WebP but is not one is refused as not a real picture', reason(userAvatarPhotoProcess(put('fake.webp', 'RIFF' . pack('V', 100) . 'WEBP' . str_repeat("\x07", 100)))) === 'photo_invalid/422');
$trunc = substr(jpeg_bytes(), 0, 300);
$r = userAvatarPhotoProcess(put('trunc.jpg', $trunc));
chk('a truncated JPEG is refused or comes back as a clean 512 JPEG, never anything else', !$r['ok'] || dims($r['bytes']) === [512, 512, IMAGETYPE_JPEG]);

echo "3. good pictures are redrawn\n";
$r = userAvatarPhotoProcess(put('ok.jpg', jpeg_bytes(300, 200)));
chk('a JPEG comes back as exactly 512 x 512 JPEG', $r['ok'] && dims($r['bytes']) === [512, 512, IMAGETYPE_JPEG] && $r['mime'] === 'image/jpeg', reason($r));
$im = imagecreatetruecolor(100, 100); imagesavealpha($im, true); imagealphablending($im, false);
imagefill($im, 0, 0, imagecolorallocatealpha($im, 0, 0, 0, 127));
ob_start(); imagepng($im); $pngBytes = (string)ob_get_clean();
$r = userAvatarPhotoProcess(put('alpha.png', $pngBytes));
chk('a see-through PNG comes back as a 512 JPEG', $r['ok'] && dims($r['bytes']) === [512, 512, IMAGETYPE_JPEG], reason($r));
if (function_exists('imagewebp')) {
    ob_start(); imagewebp($im); $webp = (string)ob_get_clean();
    $r = userAvatarPhotoProcess(put('ok.webp', $webp));
    chk('a WebP comes back as a 512 JPEG', $r['ok'] && dims($r['bytes']) === [512, 512, IMAGETYPE_JPEG], reason($r));
} else {
    echo "  SKIP  this PHP cannot write WebP, so the WebP case was NOT RUN.\n";
}
/* A JPEG with a GPS-looking EXIF block, a comment and a PHP tag on the end. */
$j = jpeg_bytes(80, 80);
$exif = "Exif\0\0" . "GPSLatitude=51.5074;SECRET-LOCATION";
$app1 = "\xFF\xE1" . pack('n', strlen($exif) + 2) . $exif;
$com  = "\xFF\xFE" . pack('n', strlen('hidden comment XYZZY') + 2) . 'hidden comment XYZZY';
$dirty = substr($j, 0, 2) . $app1 . $com . substr($j, 2) . "<?php system('id'); ?>TACKED-ON";
$r = userAvatarPhotoProcess(put('dirty.jpg', $dirty));
chk('the dirty JPEG is accepted (it is a real picture)', $r['ok'], reason($r));
chk('...and the redrawn picture has no location data, no comment and nothing tacked on the end',
    $r['ok'] && !str_contains($r['bytes'], 'SECRET-LOCATION') && !str_contains($r['bytes'], 'GPSLatitude') && !str_contains($r['bytes'], 'XYZZY') && !str_contains($r['bytes'], '<?php') && !str_contains($r['bytes'], 'TACKED-ON') && !str_contains($r['bytes'], 'Exif'));
chk('...and it is still a 512 JPEG', $r['ok'] && dims($r['bytes']) === [512, 512, IMAGETYPE_JPEG]);

echo "4. the source\n";
$av  = (string)preg_replace('#/\*.*?\*/#s', '', (string)file_get_contents($web . '/includes/avatar.php'));
$ep  = (string)preg_replace('#/\*.*?\*/#s', '', (string)file_get_contents($web . '/avatar.php'));
chk('SVG is not an accepted type anywhere in the photo code (no svg media type, no svg in the type list)', !preg_match('#image/svg|svg\+xml#i', $av . $ep) && !str_contains($av, 'IMAGETYPE_SVG'));
chk('the size check comes before the decode in the processor', ($a = strpos($av, 'USER_AVATAR_PHOTO_MAX_BYTES')) !== false && ($b = strpos($av, 'imagecreatefromstring')) !== false && $a < $b);
chk('the dimension check comes before the decode in the processor', ($a = strpos($av, 'USER_AVATAR_PHOTO_MAX_PIXELS')) !== false && ($b = strpos($av, '@imagecreatefromstring')) !== false && $a < $b);
chk('the stored photo is only ever written by userAvatarPhotoSave, with bytes the redraw produced (the API passes processed bytes)',
    preg_match('/userAvatarPhotoSave\(\$avDb, \$avUserId, \$processed\[\'bytes\'\]/', (string)file_get_contents($web . '/api.php')) === 1);
chk('avatar.php sends nosniff and a sandboxing policy', str_contains($ep, "X-Content-Type-Options: nosniff") && str_contains($ep, "default-src 'none'; sandbox"));
chk('avatar.php reads only the id from the address and checks it is 32 lowercase hex characters', preg_match_all('/\$_GET\[\'(\w+)\'\]/', $ep, $gm) && array_values(array_unique($gm[1])) === ['id'] && str_contains($ep, "[a-f0-9]{32}"));
chk('avatar.php gets bytes only through the one read function', str_contains($ep, 'userAvatarPhotoFetchServeRow(') && !preg_match('/SELECT/i', $ep));
chk('avatar.php refuses to serve a type the processor never writes', str_contains($ep, "'image/jpeg', 'image/png', 'image/webp'"));
chk('the extensionless alias exists in .htaccess', preg_match('/^RewriteRule \^avatar\$\s+avatar\.php\s+\[QSA,L\]/m', (string)file_get_contents($web . '/.htaccess')) === 1);
chk('no page emits the literal .php form of the picture address', !preg_match('#/avatar\.php\?#', (string)file_get_contents($web . '/includes/avatar.php')) && !preg_match('#/avatar\.php\?#', (string)file_get_contents($web . '/js/modules/avatar-services.js')));

exit($fail === 0 ? 0 : 1);
