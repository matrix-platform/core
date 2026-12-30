<?php //>

namespace matrix\web\backend;

/**
 * 前端第一次開啟網址時會帶 Matrix-Entry。網址可能是別人給的連結，開啟時不能直接執行寫入。
 */
trait EntryGuard {

    /**
     * 由網址直接開啟時的處理方式：open 照常開啟、confirm 先詢問、deny 不執行並回首頁。
     */
    public function entry() {
        return $this->name() === '/backend/overview' ? 'open' : 'confirm';
    }

    private function intercept($title = null) {
        $entry = empty($_SERVER['HTTP_MATRIX_ENTRY']) ? 'open' : $this->entry();

        if ($entry === 'open') {
            return false;
        }

        $view = cfg('backend.entry-confirmation');

        if ($entry === 'confirm' && $view) {
            lookup($view)->render($this, [], ['success' => true, 'title' => $title]);
        } else {
            $this->response()->json(['type' => 'home', 'message' => i18n('error.entry-denied')]);
        }

        return true;
    }

}
