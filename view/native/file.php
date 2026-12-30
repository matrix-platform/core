<?php //>

$data = $result['data'];
$file = $result['file'];

$folder = $data['privilege'] ? PRIV_FILES_HOME : FILES_HOME;
$path = "{$folder}{$file}";

if ($data['path'] === $file) {
    $size = $data['size'];
    $type = $data['mime_type'];
} else {
    $size = filesize($path);
    $type = mime_content_type($path);
}

$inline = preg_match('/^(image\/(?!svg)|video\/|audio\/|application\/pdf$|text\/plain$)/', $type);

$headers = [
    'Accept-Ranges' => 'bytes',
    'Content-Type' => $type,
    'X-Content-Type-Options' => 'nosniff',
];

if ($type !== 'application/pdf') {
    $headers['Content-Security-Policy'] = 'sandbox';
}

if (preg_match("/^bytes=([\d]+)-([\d]*)$/", $_SERVER['HTTP_RANGE'] ?? '', $matches)) {
    $begin = intval($matches[1]);
    $end = $matches[2] === '' ? null : intval($matches[2]);

    if ($begin >= $size || ($end !== null && $end < $begin)) {
        $controller->response()->status(416)->headers($headers + [
            'Content-Range' => "bytes */{$size}",
            'Content-Length' => 0,
        ]);

        return;
    }

    $end = min($end ?? ($begin + (1024 * 1024) - 1), $size - 1);

    $length = $end - $begin + 1;

    $handle = fopen($path, "rb");

    if ($begin) {
        fseek($handle, $begin);
    }

    echo fread($handle, $length);

    fclose($handle);

    $controller->response()->status(206)->headers($headers + [
        'Content-Range' => "bytes {$begin}-{$end}/{$size}",
        'Content-Length' => $length,
    ]);
} else {
    $controller->response()->file($path)->headers($headers + [
        'Content-Disposition' => ($inline ? 'inline' : 'attachment') . ';filename="' . addslashes($data['name']) . '"',
        'Content-Length' => $size,
    ]);
}
