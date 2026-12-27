<?php //>

use Intervention\Image\ImageManagerStatic;

return function ($image, $width = 0, $height = 0) {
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
