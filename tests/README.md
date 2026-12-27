# 測試

## 執行

```bash
bash tests/run.sh                                  # 全部
bash tests/run.sh unit                             # 只跑單元測試
bash tests/run.sh integration --filter Backend     # 整合測試中名稱含 Backend 的
bash tests/run.sh tests/Unit/ValidatorTest.php     # 單一檔
```

需要 PHP 7.4 或 8.x、Composer；整合測試另需 PostgreSQL 的 `initdb`、`pg_ctl`。腳本每次建一次性的資料庫，結束後刪除。要指定 PHP 版本或既有的 vendor，見 `tests/env.sh`。

## 規則

依據 qa-kit 的 `testing/laravel-principles.md`（草案）中與框架無關的部分。

- `Unit/` 不連資料庫；`Integration/` 繼承 `DatabaseTestCase`，不用 mock。
- 整合測試每次執行前會清空資料表。`Support/DbGuard.php` 只允許本機、庫名以 `_test` 結尾的 PostgreSQL。
- 不連外部網路。簡訊、寄信、OAuth、telegram 指向本機假服務、不通的位址或自訂 stream wrapper。
- 主程式的 bug 記在 [known-issues.md](known-issues.md)，測試標 `BUG: <編號>`。
- `Unit/ConventionCheckTest.php` 檢查測試的位置與檔名、mock 的使用範圍、Skip 與 known-issues 的對照。

## 偏離基準

core 是不依賴 Laravel 的 PHP 套件，qa-kit 沒有對應的範本。

| 項目 | 現況 |
|---|---|
| 執行入口 | 沿用 `tests/run.sh`，沒有分層參數、槽位、JUnit 判定與 `summary.md` |
| 守門元件 | 只有 DbGuard。沒有 ConfigGuard、OutboundGuard、RunLock，「不連外」靠各測試自己處理 |
| 覆蓋率 | 沒有收集，沒有基準 |

## 沒涵蓋的部分

- 需要真正 HTTP 上傳的路徑（`is_uploaded_file`、`move_uploaded_file`）、影音附件的 MediaInfo 分支。
- Facebook 登入（SDK 不在相依內）。
- `validator/domain`（會做真實 DNS 查詢）。
- MySQL 只測 SQL 字串與指令，沒有對伺服器執行。
- 後台畫面的 HTML 輸出、部分清單頁與 cfg 類 bundle。
