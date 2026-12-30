<?php //>

namespace matrix\web\backend;

trait EditableLabel {

    private function isEditable($name) {
        // 名稱會組成檔案路徑
        if (!is_string($name) || !preg_match('/^([\w-]+(?:\/[\w-]+)*)\.[\w.\/-]+$/D', $name, $matches)) {
            return false;
        }

        foreach (cfg('backend.label-bundles') ?: [] as $bundle => $enabled) {
            if ($enabled && ($matches[1] === $bundle || (substr($bundle, -1) === '/' && strpos($matches[1], $bundle) === 0))) {
                return true;
            }
        }

        return false;
    }

}
