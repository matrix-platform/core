# 測試

## 執行

```bash
./test.sh                       # 全部：Unit、Integration，PHP 7.4 與 8.5，約 1 分鐘
./test.sh --layer Unit          # 只跑一層，改程式時用
./test.sh --filter Backend      # 只跑名稱符合的測試，可與 --layer 一起用
./test.sh --php 7.4             # 只用一個 PHP 版本
./test.sh --coverage            # 同時收集覆蓋率，與下方的基準比對
./test.sh --detailed            # 印出完整輸出
```

只需要 Docker。第一次執行會建立測試映像 `matrix-core-test:7.4`、`matrix-core-test:8.5`，要幾分鐘；`composer.json` 或 `tests/tools/` 有修改時會自動重建。提交前要跑全部。

結果寫在 `TestResults/<時間>/summary.md`，每個工作的完整輸出在同一目錄。結束碼：0 通過；1 測試失敗；2 參數錯誤或環境未就緒。

## 分層

| 層 | 目錄 | 內容 |
|---|---|---|
| Unit | `Unit/` | 函式、驗證、加解密、SQL 組成、樣板沙箱、寫法檢查。不連資料庫 |
| Integration | `Feature/` | 連測試資料庫：Model、登入與權限、後台的 controller、會員流程、寄信與簡訊、console 指令 |

沒有 Http 與 E2E：core 是套件，由引用它的站台（hungtai、ckl）的測試涵蓋。

`Support/` 是共用元件：

| 檔案 | 用途 |
|---|---|
| `OutboundGuard.php` | 可以連到外部網路時拒絕執行 |
| `DbGuard.php` | 只允許本機、名稱以 `_test` 結尾的 PostgreSQL |
| `errors.php` | core 的警告、通知與棄用訊息都讓測試失敗；相依套件自己的棄用訊息不計 |
| `DatabaseTestCase.php` | Integration 的基底，每個測試前清空資料表並載入 `doc/pgsql/data.sql` |
| `BackendTestCase.php` | 後台測試的基底：登入、權限、送出請求 |
| `judge.php`、`coverage.php`、`coverage-report.php` | 結果判定與覆蓋率 |

backend-adminlte 的測試也使用這裡的映像、`bootstrap.php` 與 `judge.php`，修改後要一併執行它的測試。

## 隔離

- 每個工作在自己的容器內執行，程式唯讀掛載，結束後全部刪除，所以可以同時執行多次。
- 容器不接網路。寄信、簡訊、OAuth、Telegram 指向容器內的假服務、不通的位址或自訂 stream wrapper。
- 資料庫是容器內一次性的 PostgreSQL，結構來自 `doc/pgsql/*.sql`。

## 規則

依據 qa-kit 的 `testing/laravel-principles.md`（草案）中與框架無關的部分。

- 斷言回傳值、回應與資料庫的資料列，不斷言內部實作。只有 `Unit/` 可以用 mock。資料一律虛構。
- 主程式的 bug 不在測試裡修，記在 [known-issues.md](known-issues.md)，測試標 `BUG: <編號>`。
- 沒有「環境不齊就略過」：需要的工具都在映像裡，缺少時測試失敗。
- `Unit/ConventionCheckTest.php` 檢查測試的位置與檔名、Unit 不連資料庫、mock 的範圍、略過與 known-issues 的雙向對照、`phpunit.xml` 的設定。

## 覆蓋率

以 pcov 收集兩層、兩個 PHP 版本執行到的行，計入 `class/`、`controller/`、`include/`、`table/`，含測試另開的 PHP 行程。沒有載入的檔以 0% 計入。基準只能調高。

覆蓋率基準（行）：84%

看 `coverage.md` 的行號時，先排除 pcov 不計的行：多行陣列的元素、`return [`、類別結尾的 `};`。

## 未涵蓋

- 網頁請求的進入點（`app.php`、`include/web.php`），由站台的 Http 層涵蓋。
- 後台的檔案管理（`file/upload-images`、`file-info`）、信件記錄與系統記錄的內容頁、部分區塊編輯頁。
- 真正的 HTTP 上傳中 `move_uploaded_file` 的部分、影音附件的 MediaInfo 分支。
- Facebook 登入（SDK 不在相依內）、`validator/domain`（會查詢真實的 DNS）。
- MySQL 只測 SQL 字串，沒有對伺服器執行。
- 正式環境的 PostgreSQL 版本：映像用 Debian 內附的版本（PHP 7.4 為 13，8.5 為 17）。

## 與 qa-kit 不同的地方

| 規範 | 這裡的做法 | 原因 |
|---|---|---|
| Laravel 的測試工具 | PHPUnit 直接測 | core 不依賴 Laravel |
| 相依套件與 lock 檔一致 | 不鎖定，建立映像時安裝各 PHP 版本可用的最新版 | core 是套件，實際版本由站台決定 |
| ConfigGuard | 沒有 | core 沒有自己的連線設定；容器沒有網路可以連到別處 |
| 執行鎖、`--slot` | 沒有 | 每次執行的容器與資料庫都是獨立的 |
| `--clock-at` | 沒有 | 主程式直接呼叫 `date()`、`time()` |
