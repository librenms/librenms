<?php

declare(strict_types=1);

return [
    'alert' => [
        'title' => '警報',
        'viewAll' => [
            'label' => '檢視所有警報',
            'description' => '檢視所有裝置的警報',
        ],
        'view' => [
            'label' => '檢視警報',
            'description' => '檢視使用者可存取裝置的警報',
        ],
        'detail' => [
            'label' => '檢視警報詳細資料',
            'description' => '檢視警報詳細資訊',
        ],
        'update' => [
            'label' => '確認警報',
            'description' => '確認、取消確認警報，以及為警報新增備註',
        ],
        'delete' => [
            'label' => '刪除警報',
            'description' => '從警報歷史記錄中移除警報',
        ],
    ],
    'alert-log' => [
        'title' => '警報記錄',
        'viewAll' => [
            'label' => '檢視所有警報記錄',
            'description' => '檢視所有裝置的警報歷程。',
        ],
        'view' => [
            'label' => '檢視警報記錄',
            'description' => '檢視使用者可存取裝置的警報歷程。',
        ],
    ],
    'alert-rule' => [
        'title' => '警報規則',
        'viewAll' => [
            'label' => '檢視所有警報規則',
            'description' => '檢視所有警報規則',
        ],
        'view' => [
            'label' => '檢視警報規則',
            'description' => '檢視使用者可存取裝置的警報規則',
        ],
        'create' => [
            'label' => '建立警報規則',
            'description' => '建立新的警報規則',
            'risk' => '規則可包含直接在資料庫上執行的原始 SQL。',
        ],
        'update' => [
            'label' => '編輯警報規則',
            'description' => '修改現有的警報規則',
            'risk' => '規則可包含直接在資料庫上執行的原始 SQL。',
        ],
        'delete' => [
            'label' => '刪除警報規則',
            'description' => '刪除警報規則',
        ],
    ],
    'alert-schedule' => [
        'title' => '警報排程',
        'view' => [
            'label' => '檢視排程維護',
            'description' => '檢視排程維護',
        ],
        'create' => [
            'label' => '建立排程維護',
            'description' => '排程維護以將警報靜音',
        ],
        'update' => [
            'label' => '編輯排程維護',
            'description' => '修改排程維護',
        ],
        'delete' => [
            'label' => '刪除排程維護',
            'description' => '刪除排程維護',
        ],
    ],
    'alert-template' => [
        'title' => '警報範本',
        'view' => [
            'label' => '檢視警報範本',
            'description' => '檢視警報訊息所使用的範本',
        ],
        'create' => [
            'label' => '建立警報範本',
            'description' => '建立新的警報範本',
            'risk' => '範本是 Blade 程式碼，可在伺服器上執行 PHP。',
        ],
        'update' => [
            'label' => '編輯警報範本',
            'description' => '修改現有的警報範本',
            'risk' => '範本是 Blade 程式碼，可在伺服器上執行 PHP。',
        ],
        'delete' => [
            'label' => '刪除警報範本',
            'description' => '刪除警報範本',
        ],
    ],
    'alert-transport' => [
        'title' => '警報傳輸',
        'view' => [
            'label' => '檢視警報傳送',
            'description' => '檢視警報的傳送目的地，包括儲存的認證資訊',
        ],
        'create' => [
            'label' => '建立警報傳送',
            'description' => '新增警報的傳送目的地',
            'risk' => '警報傳送可在伺服器上執行程式，並將資料傳送到任何位址。',
        ],
        'update' => [
            'label' => '編輯警報傳送',
            'description' => '修改警報的傳送目的地',
            'risk' => '警報傳送可在伺服器上執行程式，並將資料傳送到任何位址。',
        ],
        'delete' => [
            'label' => '刪除警報傳送',
            'description' => '刪除警報傳送',
        ],
    ],
    'api' => [
        'title' => 'API 存取',
        'access' => [
            'label' => '使用 API',
            'description' => '使用 API 權杖。API 仍會檢查其他權限',
        ],
    ],
    'application' => [
        'title' => '應用程式',
        'viewAll' => [
            'label' => '檢視所有應用程式',
            'description' => '檢視所有裝置上的應用程式。',
        ],
        'view' => [
            'label' => '檢視應用程式',
            'description' => '檢視使用者可存取裝置上的應用程式。',
        ],
        'update' => [
            'label' => '編輯應用程式',
            'description' => '更新應用程式資料',
        ],
    ],
    'auth-log' => [
        'title' => '驗證記錄',
        'view' => [
            'label' => '檢視驗證記錄',
            'description' => '檢視誰在何時、從何處登入',
        ],
    ],
    'bill' => [
        'title' => '帳單',
        'viewAll' => [
            'label' => '檢視所有帳單',
            'description' => '檢視所有帳務記錄',
        ],
        'view' => [
            'label' => '檢視帳單',
            'description' => '檢視使用者可存取的帳單',
        ],
        'create' => [
            'label' => '建立帳單',
            'description' => '建立新的帳務記錄',
        ],
        'update' => [
            'label' => '編輯帳單',
            'description' => '修改帳務設定',
        ],
        'delete' => [
            'label' => '刪除帳單',
            'description' => '移除帳單及其歷史記錄',
        ],
    ],
    'component' => [
        'title' => '元件',
        'viewAll' => [
            'label' => '檢視所有元件',
            'description' => '檢視所有裝置上的元件。',
        ],
        'view' => [
            'label' => '檢視元件',
            'description' => '檢視使用者可存取裝置上的元件。',
        ],
        'create' => [
            'label' => '建立元件',
            'description' => '新增元件。',
        ],
        'update' => [
            'label' => '編輯元件',
            'description' => '更新元件資料',
        ],
        'delete' => [
            'label' => '刪除元件',
            'description' => '移除元件。',
        ],
    ],
    'config-backup' => [
        'title' => '組態備份',
        'view' => [
            'label' => '檢視裝置組態',
            'description' => '檢視已備份的裝置組態。',
            'risk' => '組態中常含有密碼與金鑰。',
        ],
        'refresh' => [
            'label' => '重新取得裝置組態',
            'description' => '立即執行一次新的組態備份。',
        ],
    ],
    'custom-map' => [
        'title' => '自訂地圖',
        'viewAll' => [
            'label' => '檢視所有地圖',
            'description' => '檢視所有自訂地圖',
        ],
        'view' => [
            'label' => '檢視地圖',
            'description' => '檢視包含使用者可存取裝置的網路地圖',
        ],
        'create' => [
            'label' => '建立地圖',
            'description' => '建立新的自訂地圖',
        ],
        'update' => [
            'label' => '編輯地圖',
            'description' => '修改自訂地圖',
        ],
        'delete' => [
            'label' => '刪除地圖',
            'description' => '刪除自訂地圖',
        ],
    ],
    'customoid' => [
        'title' => '自訂 OID',
        'viewAll' => [
            'label' => '檢視所有自訂 OID',
            'description' => '檢視所有裝置上的自訂 OID。',
        ],
        'view' => [
            'label' => '檢視自訂 OID',
            'description' => '檢視使用者可存取裝置上的自訂 OID',
        ],
        'create' => [
            'label' => '建立自訂 OID',
            'description' => '建立新的自訂 OID',
        ],
        'update' => [
            'label' => '編輯自訂 OID',
            'description' => '修改現有的自訂 OID',
        ],
        'delete' => [
            'label' => '刪除自訂 OID',
            'description' => '刪除自訂 OID',
        ],
    ],
    'dashboard' => [
        'title' => '資訊看板',
        'update' => [
            'label' => '編輯共用資訊看板',
            'description' => '修改其他使用者共用編輯的資訊看板。',
        ],
        'delete' => [
            'label' => '刪除任何資訊看板',
            'description' => '移除其他使用者擁有的資訊看板。',
        ],
        'copy' => [
            'label' => '複製資訊看板',
            'description' => '將資訊看板複製給其他使用者',
        ],
    ],
    'device' => [
        'title' => '裝置',
        'viewAll' => [
            'label' => '檢視所有裝置',
            'description' => '檢視所有裝置',
        ],
        'view' => [
            'label' => '檢視裝置',
            'description' => '檢視使用者可存取的裝置',
        ],
        'create' => [
            'label' => '新增裝置',
            'description' => '將新裝置加入 LibreNMS',
        ],
        'update' => [
            'label' => '編輯裝置',
            'description' => '修改裝置設定',
        ],
        'delete' => [
            'label' => '刪除裝置',
            'description' => '移除裝置及其所有資料',
        ],
        'debug' => [
            'label' => '除錯裝置',
            'description' => '依需求對裝置執行 snmpwalk、輪詢與探索',
            'risk' => '除錯輸出可能顯示 SNMP 認證資訊。',
        ],
        'updateNotes' => [
            'label' => '編輯裝置備註',
            'description' => '更新裝置備註',
        ],
    ],
    'device-group' => [
        'title' => '裝置群組',
        'viewAll' => [
            'label' => '檢視所有裝置群組',
            'description' => '檢視所有裝置群組',
        ],
        'view' => [
            'label' => '檢視裝置群組',
            'description' => '檢視包含使用者可存取裝置的裝置群組',
        ],
        'create' => [
            'label' => '建立裝置群組',
            'description' => '建立新的裝置群組',
        ],
        'update' => [
            'label' => '編輯裝置群組',
            'description' => '修改現有的裝置群組',
        ],
        'delete' => [
            'label' => '刪除裝置群組',
            'description' => '刪除裝置群組',
        ],
    ],
    'diskio' => [
        'title' => '磁碟 I/O',
        'viewAll' => [
            'label' => '檢視所有磁碟 I/O',
            'description' => '檢視所有裝置的磁碟 I/O。',
        ],
        'view' => [
            'label' => '檢視磁碟 I/O',
            'description' => '檢視使用者可存取裝置的磁碟 I/O。',
        ],
    ],
    'eventlog' => [
        'title' => '事件記錄',
        'viewAll' => [
            'label' => '檢視所有事件記錄',
            'description' => '檢視所有裝置的事件。',
        ],
        'view' => [
            'label' => '檢視事件記錄',
            'description' => '檢視使用者可存取裝置的事件。',
        ],
        'create' => [
            'label' => '新增事件記錄項目',
            'description' => '透過 API 為使用者可存取的裝置新增事件。',
        ],
    ],
    'inventory' => [
        'title' => '設備',
        'viewAll' => [
            'label' => '檢視所有設備清單',
            'description' => '檢視所有裝置的硬體設備清單。',
        ],
        'view' => [
            'label' => '檢視設備清單',
            'description' => '檢視使用者可存取裝置的硬體設備清單。',
        ],
        'purge' => [
            'label' => '清除設備清單資料',
            'description' => '移除已刪除裝置遺留的設備清單資料。',
        ],
    ],
    'irc' => [
        'title' => 'IRC 機器人',
        'join' => [
            'label' => '讓機器人加入頻道',
            'description' => '指示 IRC 機器人加入頻道。',
        ],
        'quit' => [
            'label' => '讓機器人離開',
            'description' => '指示 IRC 機器人中斷連線。',
        ],
        'reload' => [
            'label' => '重新載入機器人',
            'description' => '指示 IRC 機器人重新載入設定。',
        ],
    ],
    'link' => [
        'title' => '連結',
        'viewAll' => [
            'label' => '檢視所有連結',
            'description' => '檢視所有鄰居連結（CDP、LLDP 等）',
        ],
        'view' => [
            'label' => '檢視連結',
            'description' => '檢視使用者可存取裝置上的連結。',
        ],
    ],
    'location' => [
        'title' => '位置',
        'viewAll' => [
            'label' => '檢視所有位置',
            'description' => '檢視所有位置',
        ],
        'view' => [
            'label' => '檢視位置',
            'description' => '檢視與使用者可存取裝置相關的位置',
        ],
        'create' => [
            'label' => '建立位置',
            'description' => '建立新的位置',
        ],
        'update' => [
            'label' => '編輯位置',
            'description' => '修改位置及其座標',
        ],
        'delete' => [
            'label' => '刪除位置',
            'description' => '刪除位置',
        ],
    ],
    'mempool' => [
        'title' => '記憶體',
        'viewAll' => [
            'label' => '檢視所有記憶體',
            'description' => '檢視所有裝置的記憶體使用量。',
        ],
        'view' => [
            'label' => '檢視記憶體',
            'description' => '檢視使用者可存取裝置的記憶體使用量。',
        ],
        'update' => [
            'label' => '編輯記憶體',
            'description' => '修改記憶體閾值',
        ],
    ],
    'notification' => [
        'title' => '通知',
        'create' => [
            'label' => '建立通知',
            'description' => '發佈通知給所有使用者',
        ],
        'update' => [
            'label' => '編輯通知',
            'description' => '修改現有的通知',
        ],
        'delete' => [
            'label' => '刪除通知',
            'description' => '移除通知。',
        ],
    ],
    'outage' => [
        'title' => '中斷',
        'viewAll' => [
            'label' => '檢視所有中斷記錄',
            'description' => '檢視所有裝置的中斷歷程。',
        ],
        'view' => [
            'label' => '檢視中斷記錄',
            'description' => '檢視使用者可存取裝置的中斷歷程。',
        ],
    ],
    'oxidized' => [
        'title' => 'Oxidized',
        'search' => [
            'label' => '搜尋組態',
            'description' => '搜尋 Oxidized 組態備份的文字內容',
        ],
    ],
    'peering-db' => [
        'title' => 'PeeringDB',
        'view' => [
            'label' => '檢視 PeeringDB',
            'description' => '檢視 PeeringDB 資訊',
        ],
    ],
    'plugin' => [
        'title' => '外掛程式',
        'admin' => [
            'label' => '外掛程式管理',
            'description' => '啟用或停用外掛程式並修改其設定',
            'risk' => '外掛程式會在伺服器上執行 PHP 程式碼。',
        ],
    ],
    'poller' => [
        'title' => '輪詢器',
        'view' => [
            'label' => '檢視輪詢器',
            'description' => '檢視輪詢器資訊與狀態',
        ],
        'update' => [
            'label' => '編輯輪詢器',
            'description' => '修改輪詢器設定',
        ],
        'delete' => [
            'label' => '刪除輪詢器',
            'description' => '從 LibreNMS 移除輪詢器',
        ],
    ],
    'poller-group' => [
        'title' => '輪詢器群組',
        'create' => [
            'label' => '建立輪詢器群組',
            'description' => '建立新的輪詢器群組',
        ],
        'update' => [
            'label' => '編輯輪詢器群組',
            'description' => '修改現有的輪詢器群組',
        ],
        'delete' => [
            'label' => '刪除輪詢器群組',
            'description' => '刪除輪詢器群組',
        ],
    ],
    'port' => [
        'title' => '連接埠',
        'viewAll' => [
            'label' => '檢視所有連接埠',
            'description' => '檢視所有連接埠及其位址、VLAN 與 FDB',
        ],
        'view' => [
            'label' => '檢視連接埠詳細資料',
            'description' => '檢視使用者可存取的連接埠及其位址、VLAN 與 FDB',
        ],
        'update' => [
            'label' => '編輯連接埠',
            'description' => '修改連接埠描述與設定',
        ],
        'delete' => [
            'label' => '刪除連接埠',
            'description' => '永久刪除連接埠及其資料',
        ],
    ],
    'port-group' => [
        'title' => '連接埠群組',
        'viewAll' => [
            'label' => '檢視所有連接埠群組',
            'description' => '檢視所有連接埠群組',
        ],
        'view' => [
            'label' => '檢視連接埠群組',
            'description' => '檢視包含使用者可存取連接埠的連接埠群組',
        ],
        'create' => [
            'label' => '建立連接埠群組',
            'description' => '建立新的連接埠群組',
        ],
        'update' => [
            'label' => '編輯連接埠群組',
            'description' => '修改現有的連接埠群組',
        ],
        'delete' => [
            'label' => '刪除連接埠群組',
            'description' => '刪除連接埠群組',
        ],
    ],
    'processor' => [
        'title' => '處理器',
        'viewAll' => [
            'label' => '檢視所有處理器',
            'description' => '檢視所有裝置的 CPU 使用量',
        ],
        'view' => [
            'label' => '檢視處理器',
            'description' => '檢視使用者可存取裝置的 CPU 使用量',
        ],
        'update' => [
            'label' => '編輯處理器',
            'description' => '修改處理器閾值',
        ],
    ],
    'reporting' => [
        'title' => '報表',
        'update' => [
            'label' => '變更使用情況回報',
            'description' => '啟用或停用匿名使用情況回報',
        ],
    ],
    'role' => [
        'title' => '角色',
        'view' => [
            'label' => '檢視角色',
            'description' => '檢視角色及其權限。',
        ],
        'create' => [
            'label' => '建立角色',
            'description' => '新增角色。',
            'risk' => '可建立具有任何權限的角色。',
        ],
        'update' => [
            'label' => '編輯角色',
            'description' => '修改角色權限與設定',
            'risk' => '可將任何權限授予任何角色，包括自己的角色。',
        ],
        'delete' => [
            'label' => '刪除角色',
            'description' => '移除角色。',
        ],
    ],
    'routing' => [
        'title' => '路由',
        'viewAll' => [
            'label' => '檢視所有路由',
            'description' => '檢視所有裝置的 BGP、OSPF、MPLS、VRF 與路由',
        ],
        'view' => [
            'label' => '檢視路由',
            'description' => '檢視使用者可存取裝置的 BGP、OSPF、MPLS、VRF 與路由',
        ],
        'update' => [
            'label' => '編輯路由',
            'description' => '修改路由資料，例如 BGP 鄰居描述',
        ],
    ],
    'secret' => [
        'title' => '連線認證',
        'viewAll' => [
            'label' => '檢視所有連線認證',
            'description' => '檢視所有連線認證',
        ],
        'view' => [
            'label' => '檢視連線認證',
            'description' => '檢視使用者可存取裝置所用的連線認證',
        ],
        'create' => [
            'label' => '新增連線認證',
            'description' => '新增連線認證',
        ],
        'update' => [
            'label' => '編輯連線認證',
            'description' => '修改連線認證',
        ],
        'delete' => [
            'label' => '刪除連線認證',
            'description' => '移除未使用的連線認證',
        ],
        'unmask' => [
            'label' => '顯示連線認證內容',
            'description' => '檢視密碼與社群字串等連線認證的實際內容',
            'risk' => '會以明文顯示認證資訊。',
        ],
    ],
    'sensor' => [
        'title' => '感測器',
        'viewAll' => [
            'label' => '檢視所有感測器',
            'description' => '檢視所有裝置的健康感測器。',
        ],
        'view' => [
            'label' => '檢視感測器',
            'description' => '檢視使用者可存取裝置的健康感測器。',
        ],
        'update' => [
            'label' => '編輯感測器',
            'description' => '修改感測器閾值與警報設定。',
        ],
    ],
    'service' => [
        'title' => '服務',
        'viewAll' => [
            'label' => '檢視所有服務',
            'description' => '檢視所有服務檢查',
        ],
        'view' => [
            'label' => '檢視服務',
            'description' => '檢視使用者可存取裝置的服務檢查',
        ],
        'create' => [
            'label' => '新增服務',
            'description' => '為裝置新增服務檢查',
            'risk' => '服務檢查會在輪詢器上執行指令。',
        ],
        'update' => [
            'label' => '編輯服務',
            'description' => '修改服務檢查設定',
            'risk' => '服務檢查會在輪詢器上執行指令。',
        ],
        'delete' => [
            'label' => '刪除服務',
            'description' => '從裝置移除服務',
        ],
    ],
    'service-template' => [
        'title' => '服務範本',
        'view' => [
            'label' => '檢視服務範本',
            'description' => '檢視服務範本',
        ],
        'create' => [
            'label' => '建立服務範本',
            'description' => '建立新的服務範本',
            'risk' => '服務檢查會在輪詢器上執行指令。',
        ],
        'update' => [
            'label' => '編輯服務範本',
            'description' => '修改現有的服務範本',
            'risk' => '服務檢查會在輪詢器上執行指令。',
        ],
        'delete' => [
            'label' => '刪除服務範本',
            'description' => '刪除服務範本',
        ],
    ],
    'settings' => [
        'title' => '設定',
        'view' => [
            'label' => '檢視設定',
            'description' => '檢視 LibreNMS 全域設定',
        ],
        'update' => [
            'label' => '編輯設定',
            'description' => '修改 LibreNMS 全域設定',
            'risk' => '設定中包含程式路徑與認證資訊，此權限幾乎等同完整控制權。',
        ],
    ],
    'ssl-certificate' => [
        'title' => 'SSL 憑證',
        'view' => [
            'label' => '檢視憑證',
            'description' => '檢視受監控的 SSL 憑證。',
        ],
        'create' => [
            'label' => '新增憑證',
            'description' => '開始監控 SSL 憑證。',
        ],
        'update' => [
            'label' => '編輯憑證',
            'description' => '修改受監控的 SSL 憑證。',
        ],
        'delete' => [
            'label' => '刪除憑證',
            'description' => '停止監控 SSL 憑證。',
        ],
        'viewAll' => [
            'label' => '檢視所有憑證',
            'description' => '查看所有受監控的 SSL 憑證。',
        ],
    ],
    'storage' => [
        'title' => '儲存',
        'viewAll' => [
            'label' => '檢視所有儲存空間',
            'description' => '檢視所有裝置的磁碟使用量。',
        ],
        'view' => [
            'label' => '檢視儲存空間',
            'description' => '檢視使用者可存取裝置的磁碟使用量。',
        ],
        'update' => [
            'label' => '編輯儲存空間',
            'description' => '修改儲存空間閾值。',
        ],
    ],
    'syslog' => [
        'title' => 'Syslog',
        'viewAll' => [
            'label' => '檢視所有 syslog',
            'description' => '檢視所有裝置的 syslog。',
        ],
        'view' => [
            'label' => '檢視 syslog',
            'description' => '檢視使用者可存取裝置的 syslog。',
        ],
        'delete' => [
            'label' => '刪除 syslog',
            'description' => '刪除 syslog 歷史記錄',
        ],
    ],
    'tools' => [
        'title' => '工具',
        'oui' => [
            'label' => 'MAC 廠商查詢',
            'description' => '查詢 MAC 位址的製造廠商。',
        ],
        'ripe' => [
            'label' => 'RIPE 查詢',
            'description' => '在 RIPE 資料庫中查詢 IP 與 ASN 詳細資料。',
        ],
    ],
    'user' => [
        'title' => '使用者',
        'view' => [
            'label' => '檢視使用者',
            'description' => '檢視使用者帳號詳細資料',
        ],
        'create' => [
            'label' => '建立使用者',
            'description' => '建立新的使用者帳號',
            'risk' => '可建立具有任何角色的帳號。',
        ],
        'update' => [
            'label' => '編輯使用者',
            'description' => '修改使用者帳號及其角色',
            'risk' => '可將任何角色指派給任何使用者，包括自己。',
        ],
        'delete' => [
            'label' => '刪除使用者',
            'description' => '刪除使用者帳號',
        ],
        'manage' => [
            'label' => '管理使用者存取權',
            'description' => '選擇使用者可存取的裝置、連接埠與帳單',
            'risk' => '可讓任何使用者（包括自己）存取所有內容。',
        ],
        'updatePassword' => [
            'label' => '更新密碼',
            'description' => '變更其他使用者的密碼',
            'risk' => '可接管其他帳號。',
        ],
    ],
    'vlan' => [
        'title' => 'VLAN',
        'viewAll' => [
            'label' => '檢視所有 VLAN',
            'description' => '檢視所有裝置的 VLAN',
        ],
    ],
    'vminfo' => [
        'title' => '虛擬機器',
        'viewAll' => [
            'label' => '檢視所有虛擬機器',
            'description' => '檢視所有裝置的虛擬機器',
        ],
        'view' => [
            'label' => '檢視虛擬機器',
            'description' => '檢視使用者可存取裝置的虛擬機器詳細資料',
        ],
        'update' => [
            'label' => '編輯虛擬機器',
            'description' => '更新虛擬機器資料',
        ],
    ],
    'wireless-sensor' => [
        'title' => '無線感測器',
        'viewAll' => [
            'label' => '檢視所有無線感測器',
            'description' => '檢視所有裝置的無線感測器。',
        ],
        'view' => [
            'label' => '檢視無線感測器',
            'description' => '檢視使用者可存取裝置的無線感測器。',
        ],
        'update' => [
            'label' => '編輯無線感測器',
            'description' => '修改無線感測器限制',
        ],
        'delete' => [
            'label' => '刪除無線感測器',
            'description' => '移除無線感測器',
        ],
    ],
    'worker' => [
        'title' => '佇列工作程序',
        'view' => [
            'label' => '檢視佇列',
            'description' => '檢視佇列、工作程序，以及失敗的輪詢與探索作業。',
        ],
        'update' => [
            'label' => '管理佇列作業',
            'description' => '重試或刪除失敗的作業，並記錄裝置的作業。',
        ],
        'horizon' => [
            'label' => '使用 Horizon',
            'description' => '開啟 Horizon 資訊看板，檢視並管理所有佇列作業。',
        ],
    ],
    'rbac' => [
        'title' => '角色與權限',
        'beta_warning_title' => '測試版功能',
        'beta_warning_message' => '這是測試版功能。權限可能尚未正確套用。如遇到任何問題，請回報。',
        'manage_users' => '管理使用者',
        'manage_roles' => '管理角色',
        'add_role' => '新增角色',
        'create_role' => '建立角色',
        'create_new_role' => '建立新角色',
        'edit_role' => '編輯角色',
        'delete_role' => '刪除角色',
        'role_name' => '角色名稱',
        'permissions' => '權限',
        'actions' => '動作',
        'all_permissions' => '所有權限',
        'view_all_permissions' => '檢視所有權限',
        'view_permissions' => '檢視權限',
        'no_permissions' => '未指派任何權限',
        'confirm_delete' => '確定要刪除此角色嗎？',
        'role_name_placeholder' => '例如：network-engineer',
        'search_permissions' => '搜尋權限...',
        'select_all' => '全選',
        'clear_all' => '全部清除',
        'save_role' => '儲存角色',
        'update_role' => '更新角色',
        'created' => '角色 :name 已成功建立',
        'updated' => '角色 :name 已成功更新',
        'deleted' => '角色 :name 已成功刪除',
        'role_name_regex' => '角色名稱只能包含小寫字母與連字號 (-)。',
        'risky' => '具風險',
        'required_by_update' => '更新或刪除所需',
    ],
    'permissions' => [
        'user_permissons' => ':name 的權限',
        'bill_access' => '帳單存取 (:count)',
        'device_access' => '裝置存取 (:count)',
        'device_group_access' => '裝置群組存取 (:count)',
        'port_access' => '連接埠存取 (:count)',
        'bill_all' => '所有帳單',
        'device_all' => '所有裝置',
        'device_group_all' => '所有裝置群組',
        'port_all' => '所有連接埠',
        'none_configured' => '未設定',
    ],
    'vulnerability' => [
        'title' => '漏洞',
        'view' => [
            'label' => '檢視漏洞',
            'description' => '在漏洞頁面以及使用者可存取的裝置上查看已知 CVE。',
        ],
    ],
];
