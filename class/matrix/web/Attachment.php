<?php //>

namespace matrix\web;

use Mhor\MediaInfo\MediaInfo;

class Attachment {

    private static $extensions = [
        'application/pdf' => 'pdf',
        'audio/mp4' => 'm4a',
        'audio/mpeg' => 'mp3',
        'audio/ogg' => 'ogg',
        'audio/wav' => 'wav',
        'audio/x-m4a' => 'm4a',
        'audio/x-wav' => 'wav',
        'image/gif' => 'gif',
        'image/jpeg' => 'jpg',
        'image/png' => 'png',
        'image/webp' => 'webp',
        'video/mp4' => 'mp4',
        'video/quicktime' => 'mov',
        'video/webm' => 'webm',
    ];

    private static $files = [];

    public static function cleanup() {
        foreach (self::$files as $file) {
            unlink($file);
        }

        self::$files = [];
    }

    public static function from($filename, $content, $description, $privilege = 0) {
        if (!is_string($content)) {
            return null;
        }

        $folder = $privilege ? (PRIV_FILES_HOME . 'p') : FILES_HOME;

        if (preg_match('/^data:/', $content)) {
            $file = tempnam(create_folder($folder . date('Ymd')), '');
            $handle = fopen($file, 'w');
            $raw = tmpfile();

            fwrite($raw, $content);
            fseek($raw, strpos($content, ',') + 1);
            stream_filter_append($handle, 'convert.base64-decode', STREAM_FILTER_WRITE);
            stream_copy_to_stream($raw, $handle);
            fclose($handle);
            fclose($raw);
        } else if (is_uploaded_file($content)) {
            $file = tempnam(create_folder($folder . date('Ymd')), '');
            move_uploaded_file($content, $file);
        } else if (PHP_SAPI === 'cli' && is_file($content)) {
            $file = tempnam(create_folder($folder . date('Ymd')), '');
            rename($content, $file);
        } else {
            return null;
        }

        chmod($file, 0644);

        if (strtolower(pathinfo($filename, PATHINFO_EXTENSION)) !== 'svg') {
            $extension = @self::$extensions[mime_content_type($file)];

            if ($extension) {
                rename($file, "{$file}.{$extension}");

                $file = "{$file}.{$extension}";
            }
        }

        $instance = new Attachment($filename, $file, $description, $privilege);

        self::$files[] = $instance->info['file'];

        return $instance;
    }

    public static function validate($files, $type) {
        if ($type !== null) {
            foreach ($files as $file) {
                if ($file instanceof Attachment) {
                    if (!preg_match("/^{$type}$/", $file->info['mime_type'])) {
                        return false;
                    }
                } else {
                    $file = model('File')->find(['path' => $file]);

                    if (!$file || !preg_match("/^{$type}$/", $file['mime_type'])) {
                        return false;
                    }
                }
            }
        }

        return true;
    }

    private $info;

    public function __construct($name, $file, $description = null, $privilege = 0) {
        if (strtolower(pathinfo($name, PATHINFO_EXTENSION)) === 'svg') {
            $svg = "{$file}.svg";
            rename($file, $svg);
            $file = $svg;
            $mime_type = 'image/svg+xml';
        } else {
            $mime_type = mime_content_type($file);
        }

        $info = [
            'file' => $file,
            'type' => 2,
            'name' => $name ?: 'NO_NAME',
            'path' => substr($file, strlen(dirname($file, 2)) + 1),
            'size' => filesize($file),
            'hash' => md5_file($file),
            'description' => $description,
            'mime_type' => $mime_type,
            'privilege' => $privilege,
        ];

        switch (strstr($mime_type, '/', true)) {
        case 'audio':
        case 'video':
            $media = (new MediaInfo())->getInfo($file, true);
            $videos = $media->getVideos();
            if ($videos) {
                $info['height'] = $videos[0]->get('height')->getAbsoluteValue();
                $info['width'] = $videos[0]->get('width')->getAbsoluteValue();
            }
            $data = $media->getGeneral();
            $info['mime_type'] = $data->get('internet_media_type');
            $info['seconds'] = ceil($data->get('duration')->getMilliseconds() / 1000);
            break;
        case 'image':
            $size = @getimagesize($file);
            if ($size) {
                $info['width'] = $size[0];
                $info['height'] = $size[1];
            }
            break;
        }

        $this->info = $info;
    }

    public function __toString() {
        return $this->info['path'];
    }

    public function getInfo() {
        return $this->info;
    }

    public function save($parent_id = -1) {
        $duplicated = model('File')->query([
            'parent_id' => $parent_id,
            'size' => $this->info['size'],
            'hash' => $this->info['hash'],
            'privilege' => $this->info['privilege'],
        ]);

        if ($duplicated) {
            unlink($this->info['file']);

            self::$files = array_diff(self::$files, [$this->info['file']]);

            $this->info = $duplicated[0];
        } else {
            $this->info['parent_id'] = $parent_id;

            $this->info = model('File')->insert($this->info);
        }

        return $this->info['path'];
    }

}
