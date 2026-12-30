# 已知問題

主程式的 bug 不在測試裡修。測試斷言正確行為，第一行 `markTestSkipped('BUG: <編號> …')`；修好後刪掉該行就是回歸測試，並把該列移到「已修正」。測不了的在測試欄寫「無（原因）」。

## 未修正

下列是已決定接受的風險，不修改程式。

| 編號 | 問題 | 決定（2026-12-30） | 測試 |
|---|---|---|---|
| B-9 | 有「使用者」或「群組」修改權限的帳號，可以替自己加上其他權限，或重設其他管理帳號的密碼 | 這兩項權限視同管理者，只發給信任的人 | 無（已接受的風險） |
| B-10 | 檔案資訊與私密檔案只檢查登入，任一後台帳號知道網址就能讀取 | 目前沒有網站使用私密檔案存放需要分權限的資料。**日後使用前要先補上下載權限**；buckleman 已在使用 | 無（已接受的風險） |
| B-11 | 只有寄信記錄查詢權限的帳號，也可以重寄信件 | 收件者與內容不能更改，影響有限 | 無（已接受的風險） |
| B-12 | 「系統設定」頁會顯示寄信密碼等設定值 | 「系統設定」權限只發給信任的人 | 無（已接受的風險） |

## 已修正

| 編號 | 問題 | 修法 | 回歸測試 |
|---|---|---|---|
| B-1 | deployment/content 不檢查目標清單的權限，任何登入者都能列出任意資料表 | 檢查目標清單的查詢權限，沒有就回 403 | `BackendAuthorizationTest::testDeploymentContentRequiresTargetQueryPermission` |
| B-2 | InsertController 接受用戶端指定的 id，可建立 id<=1000 的帳號取得管理者等級 | `InsertController` 移除表單的編號 | `BackendAuthorizationTest::testInsertIgnoresClientSuppliedId` |
| B-3 | 伺服器照單全收 permissions，可自行授予權限樹不提供的 system 權限 | `SavePermission` 只存權限樹提供的項目，含 `exclude-menu-nodes` 的排除 | `BackendAuthorizationTest::testStaffCannotGrantSystemPermissionToSelf` |
| B-6 | 區塊新增在驗證前就用用戶端的 module 值組設定檔路徑並 require | 只載入 `module` 選項內的設定 | `BackendPageBlockTest::testBlockInsertRejectsUnknownModuleBeforeLoadingIt` |
| B-8 | 新增資料的操作紀錄沒有排除 traceable(false) 欄位，密碼雜湊寫進 base_manipulation_log | 操作紀錄排除 `traceable(false)` 欄位 | `ManipulationLogSecretTest::testInsertLogDoesNotContainPasswordHash` |
| D-1 | UserLog 關聯的閉包 filter 被忽略，root 帳號仍出現在 user.username | 補上 `use Closure` | `ModelRelationTest::testAssociationFilterClosureHidesRootUser`、`DbCriteriaTest::testClosureConditionsAreApplied` |
| F-6 | style() 的值未跳脫就以 Markup 輸出，引號可跳出 style 屬性 | 屬性內做 HTML 跳脫，`<style>` 內移除 `<{}` | `TwigExtensionTest::testStyleCannotBreakOutOfAttribute` |
| F-1 | 億位之後萬位組為 000N 時整個萬位被吃掉 | 改為逐組處理，不再用取代規則 | `FnTest::testChineseNumberKeepsTenThousandGroupAfterHundredMillion` |
| F-2 | 大於 2^53 的整數以浮點數除法拆位，數字全錯 | 以字串拆位，不經浮點數 | `FnTest::testChineseNumberKeepsPrecisionForSixteenDigits` |
| F-3 | 簡訊網址樣板未做 URL 編碼且套用 HTML 跳脫，含 & 的帳密被截斷 | 網址樣板的值自動做 URL 編碼，已有 `url_encode` 的不重複編碼 | `FnMailSmsTest::testGatewayCredentialsSurviveUrlBuilding` |
| F-4 | 信件主旨經 Twig HTML 跳脫，& 與引號變成 HTML 實體 | 主旨不做 HTML 跳脫，內文維持 | `FnMailSmsTest::testMailSubjectKeepsSpecialCharacters` |
| B-4 | 根層複製路徑 menu/insert/{id} 把來源 id 當成父層 | 自我參照的資料表，尾端編號視為來源 | `BackendWriteTest::testCloningTopLevelMenuStaysTopLevel` |
| B-5 | 子層複製路徑的 args 多了 item 字串，子項目不會被複製 | 來源編號由路徑取得 | `BackendWriteTest::testCloningSubMenuCopiesChildren` |
| B-7 | deployment/update 未檢查重複 id，回報成功並寫入重複的排序值 | 拒絕重複的編號 | `BackendActionTest::testDeploymentUpdateRejectsDuplicatedIds` |
| D-3 | insert 時 junction 給空字串會建出一筆值為 0 的關聯列 | 略過空值 | `ModelRelationTest::testEmptyJunctionValueInsertsNothing` |
| W-1 | 合法 JSON 的 \u0022 被先解開成引號，整個請求回 400 | 移除手動轉換，交給 `json_decode` | `RequestWrapTest::testEscapedQuoteWrittenAsUnicodeEscapeIsAccepted` |
| W-2 | JSON 的代理對跳脫（emoji）被逐半轉換成非法 UTF-8，整個請求回 400 | 同 W-1 | `RequestWrapTest::testSurrogatePairEscapesAreAccepted` |
| D-2 | query 的排序欄位不存在時 Table::getColumns 取到 null 而中斷 | 略過不存在的欄位 | `ModelCrudTest::testUnknownOrderColumnIsIgnored` |
| D-4 | OR 群組裡的 notIn([]) 被丟掉，恆真條件反而讓結果變嚴格 | `notIn([])` 產生 `1 = 1` | `DbCriteriaTest::testMatchAllNotInKeepsOrMatchingEverything` |
| D-5 | Table::title() 會先以 Table 物件執行閉包，toString 的閉包分支走不到 | `Table::title()` 回傳原本的閉包 | `ModelCrudTest::testClosureTitleReceivesRowData` |
| D-6 | 關聯解析過後，table(name, false) 的新實例找不到反向欄位而丟例外 | 以資料表名稱比對 | `DbTableTest::testUncachedTableResolvesCompositionAfterCachedOne` |
| F-5 | youtube 過濾器遇 /embed/、/shorts/ 網址產生錯誤的嵌入網址 | 取 `/embed/`、`/shorts/`、`/live/`、`/v/` 之後的編號 | `TwigExtensionTest::testYoutubeAcceptsPathStyleUrls` |
| F-7 | 寬度換算成 0 時不縮圖，存出原尺寸並命名為 .0. | 寬度下限為 1，並限制高度 | `FnImageTest::testVeryNarrowImageStillHonoursHeightLimit` |
| F-8 | 日期/時間/regex/證號驗證器收到陣列時丟 TypeError，而不是回報驗證失敗 | 收到陣列時回報驗證失敗 | `ValidatorTest::testArrayInputIsRejectedWithoutError` |
| F-9 | query() 遇不存在的欄位丟例外而非忽略 | 以 `isset` 判斷欄位 | `TwigDataTest::testQueryFunctionIgnoresUnknownColumns` |
| W-3 | POST JSON 欄位不是物件時丟 TypeError，而非 400 | 不是物件時回 400 | `RequestWrapTest::testScalarJsonFieldIsRejectedAsBadRequest` |
| W-4 | save() 去重刪檔後仍留在清理清單，請求失敗時 cleanup() 重複 unlink 噴 Warning | 刪檔時移出清理清單 | `AttachmentStorageTest::testCleanupAfterDeduplicatedSaveIsSilent` |
| F-10 | url 驗證器接受 `javascript://`、`data://`，輸出成連結時會執行程式 | 拒絕 `javascript`、`data`、`vbscript` | `ValidatorTest::testValidatorAcceptsAndRejects` |
| F-11 | 舊版 Twig 在 `include(template_from_string(…), sandboxed = true)` 內可用 `{% use %}` 執行沙箱外的區塊 | `use` 比照 `extends`，執行時再檢查一次 | `TwigSandboxTest::testSandboxExtensionCanBeDisabledForTrustedTemplates` |
| F-12 | 修改密碼失敗時，`current`、`confirm` 欄位的密碼原文寫進記錄檔 | 加入遮蔽名單，名單移到 `cfg/system.php` 的 `masked-fields`、`masked-keywords`，網站可以覆寫 | `LogMaskTest::testFieldsAreConfigurable` |
| F-13 | 密碼送陣列時存成「Array」的雜湊 | `Password` 欄位、修改密碼、會員註冊與重設密碼都只接受文字 | `BackendGroupUserTest::testPasswordMustBeText`、`BackendActionTest::testChangePasswordRejections`、`MemberFlowTest` |
| F-14 | 區塊或區塊項目的 `extra` 是空值時，`blocks()` 把 null 傳給 `json_decode()`，PHP 8.1 以上產生棄用訊息 | 空值改傳空字串 | `TwigDataTest::testBlocksMergeExtraFieldsAndItems` |
| W-5 | 網頁請求把 HTTP 方法寫成 `cli`，未登入就能執行 `/console/*` 的指令 | 主控台 controller 只在 `PHP_SAPI` 為 `cli` 時可用 | `ResponseSendTest::testConsoleCommandsCannotBeReachedOverHttp` |
| F-15 | `email` 驗證器接受引號內的逗號、分號、空白，寄信時拆成多個收件者 | 拒絕含引號、逗號、分號、空白的地址 | `ValidatorTest::testValidatorAcceptsAndRejects` |
| B-13 | 管理者點別人給的連結，後台首次載入時直接執行網址指向的新增、修改、刪除或自訂動作 | 首次開啟網址帶 `Matrix-Entry`：標準頁面照常開啟，標準寫入不執行並回首頁，自訂 controller 先詢問。controller 可覆寫 `entry()` | `BackendEntryTest`、backend-adminlte 的 `navigation.test.mjs`「由網址開啟：…」 |
| F-16 | 信件樣板可讀到寄信主機、帳號、密碼，並寄出或留在寄信記錄 | 樣板只拿得到 `from`、`sender`，其他寄信設定都移除 | `FnMailSmsTest::testTemplatesCannotReadMailerSettings`、`testQueuedTemplatesCannotReadTheEncryptionKey` |
| B-14 | 標籤編輯可以改寫任何語系檔（含信件樣板的收件者），名稱 `.x` 會把整個語系資料夾改名，內容可夾帶程式 | 檢查名稱格式；只開放 `backend.label-bundles` 列出的語系檔；存檔與執行 Twig 後以 HTML Purifier 移除會執行程式的內容 | `BackendActionTest::testLabelsOutsideTheListCannotBeOpenedOrChanged`、`testDangerousHtmlIsRemovedFromLabels`、`TwigExtensionTest::testRenderedLabelCannotProduceScripts` |
| B-15 | 批次刪除遇到不存在的資料就停止，前面的已刪、後面的沒刪，卻顯示成功 | 有一筆不存在就全部不刪，提示重新整理 | `BackendWriteTest::testDeleteRemovesNothingWhenOneRowIsMissing` |
| B-16 | 後台帳號的密碼沒有任何規則 | 新增 `backend.password-pattern`，預設與前台相同；新增帳號、重設密碼、修改密碼都檢查 | `BackendGroupUserTest::testWeakPasswordIsRejectedWhenCreatingAccounts`、`testWeakPasswordIsRejectedWhenResettingAccounts`、`BackendActionTest::testChangePasswordRejections` |
| F-17 | 像素很大的圖片縮圖時記憶體不足，整頁 500 | 縮圖前估算記憶體，不夠就使用原圖 | `FnImageTest::testLargeImageIsServedAsIsWhenMemoryIsShort` |
| W-6 | 超出檔案大小或前後顛倒的 `Range` 造成錯誤，`0-0` 被當成沒有結尾 | 範圍不合理時回 416，結尾為 0 時照實處理 | `AttachmentTest::testRangeRequests` |
| W-7 | `/images/` 的路徑夾帶換行時，轉址標頭產生警告 | 含控制字元時回 404 | `FilesImagesControllerTest::testImagePathWithControlCharactersIs404` |
| F-18 | 兩個行程同時建立同一個資料夾時，`create_folder()` 產生警告並混入輸出 | 已被其他行程建立時視為成功；真的無法建立時仍發出警告 | `CryptoTest::testConcurrentKeyGenerationYieldsSingleKey`、`FileSystemTest::testFolderThatCannotBeCreatedIsReported` |
| F-19 | 請求沒有 `Accept` 或 `User-Agent` 標頭時，PHP 8.1 以上產生棄用訊息 | 沒有標頭時視為不支援 WebP | `FunctionsResourceTest::testWebpSupportDetection` |
| F-20 | 區塊或區塊項目的 `extra` 是空值時，後台編輯畫面在 PHP 8 以上回應 500 | 空值視為沒有額外欄位 | `BackendPageBlockTest::testBlockAndItemWithoutExtraOpen` |
