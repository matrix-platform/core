<?php //>

use Intervention\Image\ImageManagerStatic;

// 實測 GD 的用量：讀入與轉正時同時有兩份原圖，縮圖時有一份原圖與兩份縮圖，每個像素 4 bytes
$affordable = function ($source, $target) {
    $limit = trim(ini_get('memory_limit'));
    $units = ['K' => 1 << 10, 'M' => 1 << 20, 'G' => 1 << 30];
    $bytes = intval($limit) * ($units[strtoupper(substr($limit, -1))] ?? 1);

    // 系統的 GD 函式庫自行配置記憶體，不受 memory_limit 限制
    if ($bytes <= 0 || !defined('GD_BUNDLED') || !GD_BUNDLED) {
        return true;
    }

    $required = max($source * 8, $source * 4 + $target * 8) * 1.05 + (4 << 20);

    return $required <= $bytes - memory_get_usage(true);
};

return function ($image, $width = 0, $height = 0) use ($affordable) {
    $data = is_array($image) ? $image : load_file_data($image);

    if (!$data) {
        return $image;
    }

    if (strtok($data['mime_type'], '/') !== 'image') {
        return $data['path'];
    }

    $type = strtok('/');

    if ($type === 'svg+xml') {
        return $data['path'];
    }

    if (webp()) {
        $to = 'webp';
    } else {
        $to = in_array($type, ['gif', 'png']) ? $type : 'jpeg';
    }

    $path = $data['path'];

    if (!$width && !$height) {
        $max = cfg('system.max-thumb-size');

        if ($data['width'] >= $data['height']) {
            if ($data['width'] > $max) {
                $width = $max;
            }
        } else {
            if ($data['height'] > $max) {
                $height = $max;
            }
        }
    }

    if ($width > 0 || $height > 0) {
        $w = $data['width'];
        $h = $data['height'];
        $r = $w / $h;

        if ($width && $w > $width) {
            $w = $width;
            $h = max(1, intval($w / $r));
        }

        if ($height && $h > $height) {
            $h = $height;
            $w = max(1, intval($h * $r));
        }

        $file = "{$path}.{$w}.{$to}";
    } else {
        $w = 0;
        $file = "{$path}.{$to}";
    }

    $folder = $data['privilege'] ? PRIV_FILES_HOME : FILES_HOME;
    $optimize = "{$folder}{$file}";

    if (!file_exists($optimize)) {
        $source = $data['width'] * $data['height'];
        // 寬度是轉正後的寬度，直拍的照片縮圖會比較高
        $target = $w ? $w * $w * max($r, 1 / $r) : $source;

        if (!$affordable($source, $target)) {
            return $path;
        }

        try {
            $img = ImageManagerStatic::make("{$folder}{$path}")->orientate();

            if ($w) {
                // 寬度已到下限 1 時，等比縮放不會再縮小高度，要另外限制
                $img->resize($w, $w > 1 ? null : $h, function ($constraint) {
                    $constraint->aspectRatio();
                });
            }

            $img->save($optimize);
            $img->destroy();
        } catch (Exception $ignore) {
            return $path;
        }
    }

    return $file;
};
