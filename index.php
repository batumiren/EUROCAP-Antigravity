<?php
declare(strict_types=1);
require_once __DIR__ . '/lib/db.php';
$cfg = InventoryDB::getConfig();
$schoolName = htmlspecialchars($cfg['school_name'] ?? 'სკოლა ევრო-2000', ENT_QUOTES, 'UTF-8');
$portalTitle = htmlspecialchars($cfg['portal_title'] ?? 'სკოლა ევრო-2000 — ინვენტარის მართვის პორტალი', ENT_QUOTES, 'UTF-8');
?>
<!DOCTYPE html>
<html lang="ka">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?= $portalTitle ?></title>
    <link rel="icon" href="data:image/svg+xml,%3Csvg xmlns='http://www.w3.org/2000/svg' viewBox='0 0 64 64'%3E%3Crect width='64' height='64' rx='14' fill='%231e3a8a'/%3E%3Ctext x='32' y='41' font-family='Arial,sans-serif' font-size='26' font-weight='bold' text-anchor='middle' fill='%23fbbf24'%3EE2K%3C/text%3E%3C/svg%3E">
    <link rel="stylesheet" href="assets/css/style.css?v=1.0.2">
</head>
<body>
    <!-- Loading Splash -->
    <div id="app-loader" class="app-loader">
        <div class="loader-card">
            <div class="brand-emblem lg">E2K</div>
            <div class="spinner"></div>
            <p>იტვირთება მონაცემთა ბაზა...</p>
        </div>
    </div>

    <!-- Login Screen -->
    <section id="login-screen" class="login-screen hidden">
        <div class="login-card">
            <div class="login-header">
                <div class="brand-emblem xl">EURO<span>2000</span></div>
                <h1><?= $schoolName ?></h1>
                <p>ინვენტარის აღრიცხვისა და მართვის ვებ-პორტალი</p>
            </div>
            <form id="login-form" class="login-form" autocomplete="on">
                <div id="login-error" class="alert alert-danger hidden"></div>
                <div class="form-group">
                    <label for="login-username">მომხმარებლის სახელი</label>
                    <input type="text" id="login-username" name="username" required autofocus placeholder="მაგ: admin" autocomplete="username">
                </div>
                <div class="form-group">
                    <label for="login-password">პაროლი</label>
                    <div class="password-input-wrap">
                        <input type="password" id="login-password" name="password" required placeholder="შეიყვანეთ პაროლი" autocomplete="current-password">
                        <button type="button" id="toggle-login-pw" class="btn-icon-inline" title="პაროლის ჩვენება">👁</button>
                    </div>
                </div>
                <button type="submit" id="login-submit-btn" class="btn btn-primary btn-block btn-lg">
                    სისტემაში შესვლა
                </button>
            </form>
            <div class="login-footer">
                <span>უსაფრთხო სესია · ქართული UTF-8 მხარდაჭერა</span>
            </div>
        </div>
    </section>

    <!-- Main Application Shell -->
    <div id="app-shell" class="app-shell hidden no-print">
        <!-- Top Bar -->
        <header class="topbar">
            <div class="topbar-inner">
                <div class="brand-block" id="brand-home-btn" role="button" tabindex="0">
                    <div class="brand-emblem">EURO<span>2000</span></div>
                    <div class="brand-text">
                        <strong><?= $schoolName ?></strong>
                        <span>ინვენტარის მართვის პორტალი</span>
                    </div>
                </div>

                <nav class="main-nav" aria-label="მთავარი მენიუ">
                    <button type="button" class="nav-tab active admin-only" data-tab="dashboard">
                        <span class="nav-icon">📊</span> მთავარი პანელი
                    </button>
                    <button type="button" class="nav-tab" data-tab="inventory">
                        <span class="nav-icon">📦</span> ინვენტარი
                        <span id="nav-total-badge" class="nav-badge">0</span>
                    </button>
                    <button type="button" class="nav-tab" data-tab="inspections">
                        <span class="nav-icon">✅</span> შემოწმება
                    </button>
                    <button type="button" class="nav-tab admin-only" data-tab="transfers">
                        <span class="nav-icon">🚚</span> გადაადგილება
                    </button>
                    <button type="button" class="nav-tab admin-only" data-tab="directories">
                        <span class="nav-icon">🏫</span> ოთახები და პირები
                    </button>
                    <button type="button" class="nav-tab admin-only" data-tab="history">
                        <span class="nav-icon">🕓</span> ისტორია
                    </button>
                </nav>

                <div class="topbar-actions">
                    <button type="button" id="btn-open-scanner" class="btn btn-subtle btn-sm" title="QR / შტრიხკოდ სკანერი">
                        <span>📷</span> <span class="hide-sm">QR შემოწმება</span>
                    </button>
                    <button type="button" id="btn-open-io" class="btn btn-subtle btn-sm admin-only" title="Excel და CSV იმპორტი / ექსპორტი">
                        <span>📥</span> <span class="hide-sm">Excel / CSV</span>
                    </button>
                    <button type="button" id="btn-open-create" class="btn btn-gold btn-sm admin-only">
                        <span>＋</span> ახალი ნივთი
                    </button>
                    <div class="user-menu-wrap">
                        <button type="button" id="btn-open-settings" class="btn btn-ghost btn-sm" title="ადმინისტრატორის პარამეტრები">
                            👤 <span id="topbar-user-name" class="hide-md">ადმინისტრატორი</span> ⚙️
                        </button>
                        <button type="button" id="btn-logout" class="btn btn-ghost btn-sm text-danger" title="სისტემიდან გასვლა">
                            გასვლა
                        </button>
                    </div>
                </div>
            </div>
        </header>

        <!-- Mobile / QR Quick-Inspect Banner View (shown when ?inspect=EUR-XXXXXX or opened via QR lookup) -->
        <section id="inspect-banner" class="inspect-section hidden">
            <div class="container">
                <div class="inspect-card">
                    <div class="inspect-card-header">
                        <div>
                            <span class="eyebrow">📱 QR სწრაფი ინსპექტირების რეჟიმი</span>
                            <div class="inspect-title-row">
                                <span id="inspect-code" class="code-pill lg">EUR-000001</span>
                                <h2 id="inspect-name">—</h2>
                            </div>
                        </div>
                        <div class="inspect-header-btns">
                            <button type="button" id="inspect-next-lookup" class="btn btn-subtle btn-sm">🔍 სხვა კოდი</button>
                            <button type="button" id="inspect-close-btn" class="btn btn-ghost btn-sm">✕ დახურვა</button>
                        </div>
                    </div>

                    <form id="inspect-form" class="inspect-grid">
                        <input type="hidden" id="inspect-id">
                        <div class="form-group">
                            <label for="inspect-room">ოთახი / მდებარეობა</label>
                            <input type="text" id="inspect-room" list="datalist-rooms" placeholder="აირჩიეთ ან ჩაწერეთ ოთახი">
                        </div>
                        <div class="form-group">
                            <label for="inspect-responsible">პასუხისმგებელი პირი</label>
                            <input type="text" id="inspect-responsible" list="datalist-persons" placeholder="სახელი და გვარი">
                        </div>
                        <div class="form-group">
                            <label for="inspect-condition">მდგომარეობა</label>
                            <select id="inspect-condition"></select>
                        </div>
                        <div class="form-group">
                            <label for="inspect-status">სტატუსი</label>
                            <select id="inspect-status"></select>
                        </div>
                        <div class="form-group span-2">
                            <label for="inspect-description">აღწერა / შენიშვნა</label>
                            <input type="text" id="inspect-description" placeholder="დაამატეთ შენიშვნა საჭიროების შემთხვევაში...">
                        </div>
                        <div class="inspect-meta-strip span-2">
                            <span>რაოდენობა: <strong id="inspect-qty">1</strong></span>
                            <span>ბოლო შემოწმება: <strong id="inspect-last-check">—</strong></span>
                            <span>რეგისტრაცია: <strong id="inspect-reg-date">—</strong></span>
                        </div>
                        <div class="inspect-actions span-2">
                            <button type="submit" class="btn btn-success btn-lg">
                                ✓ შემოწმდა დღეს და შენახვა
                            </button>
                            <button type="button" id="inspect-open-full" class="btn btn-subtle">
                                სრული რედაქტირება და ისტორია
                            </button>
                        </div>
                    </form>
                </div>
            </div>
        </section>

        <!-- Main Workspace Content -->
        <main class="main-content container">
            <!-- TAB 1: DASHBOARD -->
            <section id="tab-dashboard" class="tab-pane active">
                <div class="page-head">
                    <div>
                        <h1>სკოლის ინვენტარის მიმოხილვა</h1>
                        <p class="subtitle">რეალურ დროში განახლებადი სტატისტიკა — დააწკაპუნეთ ნებისმიერ მაჩვენებელზე შესაბამისი ნივთების გასაფილტრად</p>
                    </div>
                    <div class="page-head-actions">
                        <button type="button" class="btn btn-subtle" id="dash-refresh-btn">↻ განახლება</button>
                        <button type="button" class="btn btn-primary" id="dash-goto-inv-btn">ყველა ნივთის ნახვა →</button>
                    </div>
                </div>

                <!-- KPI Cards -->
                <div class="kpi-grid" id="kpi-grid">
                    <div class="kpi-card clickable" data-kpi-filter="active">
                        <span class="kpi-label">აქტიური ჩანაწერები</span>
                        <strong class="kpi-value" id="kpi-total-active">0</strong>
                        <span class="kpi-sub">ჯამური ერთეული: <b id="kpi-active-qty">0</b></span>
                    </div>
                    <div class="kpi-card kpi-blue clickable" data-kpi-filter="in_use">
                        <span class="kpi-label">გამოყენებაში</span>
                        <strong class="kpi-value" id="kpi-in-use">0</strong>
                        <span class="kpi-sub">საკლასო და სამუშაო ოთახებში</span>
                    </div>
                    <div class="kpi-card kpi-amber clickable" data-kpi-filter="in_storage">
                        <span class="kpi-label">საწყობში / მარაგში</span>
                        <strong class="kpi-value" id="kpi-in-storage">0</strong>
                        <span class="kpi-sub">მცირეფასიანი: <b id="kpi-low-value">0</b></span>
                    </div>
                    <div class="kpi-card kpi-green clickable" data-kpi-filter="checked">
                        <span class="kpi-label">ინსპექტირებული</span>
                        <strong class="kpi-value" id="kpi-checked">0</strong>
                        <span class="kpi-sub">პასუხისმგებელი მიბმულია: <b id="kpi-assigned">0</b></span>
                    </div>
                    <div class="kpi-card kpi-red clickable" data-kpi-filter="damaged">
                        <span class="kpi-label">დაზიანებული / ჩამოსაწერი</span>
                        <strong class="kpi-value" id="kpi-damaged">0</strong>
                        <span class="kpi-sub">არქივში: <b id="kpi-archived">0</b></span>
                    </div>
                </div>

                <div class="dashboard-columns">
                    <!-- Room Breakdown -->
                    <div class="card">
                        <div class="card-header">
                            <h3>🏫 განაწილება ოთახების მიხედვით</h3>
                            <span class="badge-muted" id="dash-room-count">0 ოთახი</span>
                        </div>
                        <div class="card-body list-scroll" id="dash-rooms-list"></div>
                    </div>

                    <!-- Status & Condition + Top Item Groups -->
                    <div class="stack-col">
                        <div class="card">
                            <div class="card-header">
                                <h3>📌 სტატუსი და მდგომარეობა</h3>
                            </div>
                            <div class="card-body">
                                <h4 class="mini-heading">სტატუსის მიხედვით</h4>
                                <div id="dash-status-bars" class="pill-stats-grid"></div>
                                <h4 class="mini-heading mt-16">ფიზიკური მდგომარეობა</h4>
                                <div id="dash-condition-bars" class="pill-stats-grid"></div>
                            </div>
                        </div>

                        <div class="card">
                            <div class="card-header">
                                <h3>🪑 ყველაზე გავრცელებული ინვენტარი (Top 15)</h3>
                            </div>
                            <div class="card-body list-scroll compact" id="dash-top-names"></div>
                        </div>
                    </div>
                </div>

                <!-- Recent Audit Activity -->
                <div class="card mt-20">
                    <div class="card-header">
                        <h3>🕓 ბოლო ცვლილებები სისტემაში</h3>
                        <button type="button" class="btn btn-ghost btn-sm" id="dash-all-logs-btn">სრული ისტორია →</button>
                    </div>
                    <div class="card-body" id="dash-recent-logs"></div>
                </div>
            </section>

            <!-- TAB 2: INVENTORY TABLE -->
            <section id="tab-inventory" class="tab-pane">
                <!-- Filter Bar -->
                <div class="card filter-card">
                    <div class="filter-top-row">
                        <div class="search-box-wrap">
                            <span class="search-icon">🔍</span>
                            <input type="search" id="filter-q" placeholder="ძებნა კოდით, დასახელებით, ოთახით, პირით ან დიაპაზონით (მაგ: EUR-000001..EUR-000050)...">
                            <button type="button" id="filter-q-clear" class="search-clear hidden" title="გასუფთავება">✕</button>
                        </div>
                        <div class="code-range-wrap" title="კოდების დიაპაზონით ფილტრაცია">
                            <input type="text" id="filter-code-from" placeholder="კოდიდან (მაგ: 1)">
                            <span>—</span>
                            <input type="text" id="filter-code-to" placeholder="კოდამდე (მაგ: 50)">
                        </div>
                        <div class="filter-top-btns">
                            <button type="button" id="btn-print-filtered-qr" class="btn btn-subtle btn-sm" title="QR ეტიკეტების ბეჭდვა მიმდინარე ფილტრისთვის">
                                🖨 QR ბეჭდვა
                            </button>
                            <button type="button" id="btn-export-quick" class="btn btn-subtle btn-sm" title="მიმდინარე სიის Excel-ში ჩამოტვირთვა">
                                📊 Excel ჩამოტვირთვა
                            </button>
                        </div>
                    </div>

                    <div class="filter-selects-row">
                        <div class="filter-item">
                            <label for="filter-room">ოთახი</label>
                            <select id="filter-room">
                                <option value="">ყველა ოთახი</option>
                            </select>
                        </div>
                        <div class="filter-item">
                            <label for="filter-status">სტატუსი</label>
                            <select id="filter-status">
                                <option value="">ყველა სტატუსი</option>
                            </select>
                        </div>
                        <div class="filter-item">
                            <label for="filter-condition">მდგომარეობა</label>
                            <select id="filter-condition">
                                <option value="">ყველა მდგომარეობა</option>
                            </select>
                        </div>
                        <div class="filter-item">
                            <label for="filter-responsible">პასუხისმგებელი პირი</label>
                            <select id="filter-responsible">
                                <option value="">ყველა პირი</option>
                            </select>
                        </div>
                        <div class="filter-item">
                            <label for="filter-checked">შემოწმება</label>
                            <select id="filter-checked">
                                <option value="">ყველა</option>
                                <option value="unchecked">შეუმოწმებელი</option>
                                <option value="checked">შემოწმებული</option>
                            </select>
                        </div>
                        <div class="filter-item">
                            <label for="filter-archive">არქივი</label>
                            <select id="filter-archive">
                                <option value="აქტიური">მხოლოდ აქტიური</option>
                                <option value="all">ყველა (აქტიური + არქივი)</option>
                                <option value="არქივირებული">მხოლოდ არქივირებული</option>
                            </select>
                        </div>
                        <div class="filter-item filter-reset-col">
                            <button type="button" id="btn-reset-filters" class="btn btn-ghost btn-sm">↺ ფილტრის გასუფთავება</button>
                        </div>
                    </div>
                </div>

                <!-- Summary & Pagination Bar (Top) -->
                <div class="table-meta-bar">
                    <div class="table-meta-left">
                        <span>ნაპოვნია: <strong id="inv-total-count">0</strong> ჩანაწერი</span>
                        <span class="sep">·</span>
                        <span>ჯამური რაოდენობა: <strong id="inv-total-qty">0</strong></span>
                        <span id="active-filter-indicator" class="filter-chip hidden">ფილტრი ჩართულია</span>
                    </div>
                    <div class="table-meta-right">
                        <button type="button" id="btn-toggle-grouped" class="btn btn-subtle btn-xs" title="ერთნაირი დასახელების ნივთების დაჯგუფება">
                            📊 დაჯგუფება
                        </button>
                        <label for="inv-per-page" class="inline-label">გვერდზე:</label>
                        <select id="inv-per-page" class="select-sm">
                            <option value="25">25</option>
                            <option value="50" selected>50</option>
                            <option value="100">100</option>
                            <option value="250">250</option>
                        </select>
                        <div class="pagination-controls">
                            <button type="button" id="inv-prev-page" class="btn btn-subtle btn-xs">◀</button>
                            <span id="inv-page-label" class="page-indicator">1 / 1</span>
                            <button type="button" id="inv-next-page" class="btn btn-subtle btn-xs">▶</button>
                        </div>
                    </div>
                </div>

                <!-- Select-All-Filtered Banner -->
                <div id="select-all-filtered-banner" class="select-banner hidden">
                    <span id="select-banner-text">მონიშნულია ამ გვერდის ნივთები.</span>
                    <button type="button" id="btn-toggle-select-filtered" class="btn-link"></button>
                </div>

                <!-- Inventory Data Table -->
                <div class="table-container card">
                    <table class="inv-table" id="inv-table">
                        <thead>
                            <tr id="inv-thead-normal">
                                <th class="col-check">
                                    <input type="checkbox" id="check-all-page" title="გვერდზე ყველას მონიშვნა (Shift+Click დიაპაზონისთვის)">
                                </th>
                                <th class="sortable" data-sort="item_code">კოდი <span class="sort-ind">▲</span></th>
                                <th class="sortable" data-sort="name">დასახელება <span class="sort-ind"></span></th>
                                <th class="sortable" data-sort="room">ოთახი <span class="sort-ind"></span></th>
                                <th class="sortable col-num" data-sort="quantity">რაოდ. <span class="sort-ind"></span></th>
                                <th class="sortable" data-sort="condition">მდგომარეობა <span class="sort-ind"></span></th>
                                <th class="sortable" data-sort="status">სტატუსი <span class="sort-ind"></span></th>
                                <th class="sortable" data-sort="responsible_person">პასუხისმგებელი პირი <span class="sort-ind"></span></th>
                                <th class="sortable" data-sort="last_check_date">ბოლო შემოწმება <span class="sort-ind"></span></th>
                                <th>აღწერა / შენიშვნა</th>
                                <th class="col-actions">მოქმედება</th>
                            </tr>
                            <tr id="inv-thead-grouped" class="hidden">
                                <th class="col-check">—</th>
                                <th>კოდების დიაპაზონი</th>
                                <th>დასახელება (ჯგუფი)</th>
                                <th>ოთახები</th>
                                <th class="col-num">ჯამური რაოდ.</th>
                                <th>მდგომარეობა</th>
                                <th colspan="4">ჩანაწერების რაოდენობა</th>
                                <th class="col-actions">მოქმედება</th>
                            </tr>
                        </thead>
                        <tbody id="inv-tbody"></tbody>
                    </table>
                    <div id="inv-empty-state" class="empty-state hidden">
                        <p>მითითებული ფილტრით ნივთები ვერ მოიძებნა.</p>
                        <button type="button" id="empty-reset-btn" class="btn btn-subtle btn-sm">ფილტრის გასუფთავება</button>
                    </div>
                </div>

                <!-- Bottom Pagination -->
                <div class="table-meta-bar bottom-bar">
                    <span class="hint-text">💡 მინიშნება: დააწკაპუნეთ ნებისმიერ ველზე სწრაფი ჩასწორებისთვის, ან გამოიყენეთ Shift+Click რამდენიმე ნივთის მოსანიშნად.</span>
                    <div class="pagination-controls">
                        <button type="button" id="inv-prev-page-btm" class="btn btn-subtle btn-sm">◀ წინა</button>
                        <span id="inv-page-label-btm" class="page-indicator">1 / 1</span>
                        <button type="button" id="inv-next-page-btm" class="btn btn-subtle btn-sm">შემდეგი ▶</button>
                    </div>
                </div>
            </section>

            <!-- TAB: INSPECTIONS -->
            <section id="tab-inspections" class="tab-pane">
                <div class="page-head">
                    <div>
                        <h1>ოთახის ინვენტარიზაცია და შემოწმება</h1>
                        <p class="subtitle">აირჩიეთ ოთახი, დაასკანერეთ ან ხელით დაადასტურეთ ნივთები — სისტემა ავტომატურად გამოავლენს დანაკლისს და სხვა ოთახის ნივთებს</p>
                    </div>
                </div>

                <div class="card filter-card">
                    <div class="filter-top-row">
                        <select id="insp-room-select" class="audit-type-select" style="flex:1;max-width:380px;">
                            <option value="">აირჩიეთ ოთახი ინსპექტირებისთვის...</option>
                        </select>
                        <button type="button" id="btn-insp-start" class="btn btn-primary btn-sm">▶ შემოწმების დაწყება</button>
                        <button type="button" id="btn-insp-refresh-list" class="btn btn-subtle btn-sm">↻ ისტორია</button>
                    </div>
                </div>

                <!-- Active Inspection Workspace -->
                <div id="insp-workspace" class="hidden mt-16">
                    <div class="card">
                        <div class="card-header">
                            <div>
                                <h3 id="insp-active-title">შემოწმება</h3>
                                <span id="insp-active-meta" class="hint-text"></span>
                            </div>
                            <div class="filter-top-btns">
                                <button type="button" id="btn-insp-complete" class="btn btn-success btn-sm">✓ შემოწმების დასრულება</button>
                                <button type="button" id="btn-insp-close-ws" class="btn btn-ghost btn-sm">✕ დახურვა</button>
                            </div>
                        </div>
                        <div class="card-body">
                            <div class="insp-stats-strip" id="insp-stats-strip"></div>

                            <form id="form-insp-scan" class="inline-add-form mt-12">
                                <input type="text" id="insp-scan-input" placeholder="დაასკანერეთ შტრიხკოდი/QR ან ჩაწერეთ კოდი (მაგ: 125 ან EUR-000125) და Enter...">
                                <button type="submit" class="btn btn-primary btn-sm">✓ დადასტურება</button>
                                <button type="button" id="btn-insp-camera" class="btn btn-subtle btn-sm">📷 კამერა</button>
                            </form>

                            <div class="insp-filter-pills mt-12" id="insp-filter-pills">
                                <button type="button" class="btn btn-subtle btn-xs active" data-ifilter="all">ყველა</button>
                                <button type="button" class="btn btn-subtle btn-xs" data-ifilter="pending">დარჩენილი / დანაკლისი</button>
                                <button type="button" class="btn btn-subtle btn-xs" data-ifilter="confirmed">დადასტურებული</button>
                                <button type="button" class="btn btn-subtle btn-xs" data-ifilter="wrong_room">სხვა ოთახის ნივთი</button>
                            </div>

                            <div class="table-container mt-12">
                                <table class="inv-table">
                                    <thead>
                                        <tr>
                                            <th>კოდი</th>
                                            <th>დასახელება</th>
                                            <th>სტატუსი</th>
                                            <th>მოსალ. / ფაქტ. რაოდ.</th>
                                            <th>მდგომარეობა</th>
                                            <th>შენიშვნა</th>
                                            <th class="col-actions">მოქმედება</th>
                                        </tr>
                                    </thead>
                                    <tbody id="insp-tbody"></tbody>
                                </table>
                            </div>
                        </div>
                    </div>
                </div>

                <!-- Past Inspection Sessions -->
                <div class="card mt-16">
                    <div class="card-header">
                        <h3>📋 ჩატარებული ინსპექტირებების ისტორია</h3>
                    </div>
                    <div class="card-body" id="insp-sessions-list"></div>
                </div>
            </section>

            <!-- TAB: TRANSFERS -->
            <section id="tab-transfers" class="tab-pane">
                <div class="page-head">
                    <div>
                        <h1>ნივთების გადაადგილების ისტორია</h1>
                        <p class="subtitle">ოთახებს შორის ინდივიდუალური და მასობრივი გადაადგილებების აღრიცხვა კომენტარებით</p>
                    </div>
                </div>

                <div class="card filter-card">
                    <div class="filter-top-row">
                        <div class="search-box-wrap">
                            <span class="search-icon">🔍</span>
                            <input type="search" id="tr-q" placeholder="ძებნა კოდით, დასახელებით ან კომენტარით...">
                        </div>
                        <select id="tr-room" class="audit-type-select">
                            <option value="">ყველა ოთახი</option>
                        </select>
                        <input type="date" id="tr-date-from" style="width:auto;" title="თარიღიდან">
                        <input type="date" id="tr-date-to" style="width:auto;" title="თარიღამდე">
                        <button type="button" id="tr-refresh-btn" class="btn btn-subtle btn-sm">↻ განახლება</button>
                    </div>
                </div>

                <div class="card mt-16">
                    <div class="table-container">
                        <table class="inv-table">
                            <thead>
                                <tr>
                                    <th>თარიღი</th>
                                    <th>კოდი</th>
                                    <th>დასახელება</th>
                                    <th>საიდან</th>
                                    <th>სად</th>
                                    <th>კომენტარი / მიზეზი</th>
                                    <th>მომხმარებელი</th>
                                </tr>
                            </thead>
                            <tbody id="tr-tbody"></tbody>
                        </table>
                    </div>
                    <div class="table-meta-bar bottom-bar">
                        <span>სულ გადაადგილება: <strong id="tr-total-count">0</strong></span>
                        <div class="pagination-controls">
                            <button type="button" id="tr-prev-btn" class="btn btn-subtle btn-xs">◀</button>
                            <span id="tr-page-label" class="page-indicator">1 / 1</span>
                            <button type="button" id="tr-next-btn" class="btn btn-subtle btn-xs">▶</button>
                        </div>
                    </div>
                </div>
            </section>

            <!-- TAB 3: DIRECTORIES (ROOMS & PERSONS) -->
            <section id="tab-directories" class="tab-pane">
                <div class="page-head">
                    <div>
                        <h1>ოთახებისა და პასუხისმგებელი პირების ცნობარი</h1>
                        <p class="subtitle">დაამატეთ საკლასო ოთახები, კაბინეტები და თანამშრომლები, ან გადაარქვით სახელი ერთიანად მთელ ბაზაში</p>
                    </div>
                </div>

                <div class="two-col-grid">
                    <!-- Rooms Card -->
                    <div class="card">
                        <div class="card-header">
                            <h3>🏫 ოთახები და სივრცეები</h3>
                            <span id="dir-rooms-count" class="badge-muted">0</span>
                        </div>
                        <div class="card-body">
                            <form id="form-add-room" class="inline-add-form">
                                <input type="text" id="input-new-room" placeholder="ახალი ოთახი (მაგ: ოთახი 204 - ქიმია)" required>
                                <button type="submit" class="btn btn-primary btn-sm">＋ დამატება</button>
                            </form>
                            <div id="dir-rooms-list" class="dir-list mt-12"></div>
                        </div>
                    </div>

                    <!-- Responsible Persons Card -->
                    <div class="card">
                        <div class="card-header">
                            <h3>👤 პასუხისმგებელი პირები</h3>
                            <span id="dir-persons-count" class="badge-muted">0</span>
                        </div>
                        <div class="card-body">
                            <form id="form-add-person" class="inline-add-form">
                                <input type="text" id="input-new-person" placeholder="სახელი და გვარი (მაგ: ნინო ბერიძე)" required>
                                <button type="submit" class="btn btn-primary btn-sm">＋ დამატება</button>
                            </form>
                            <div id="dir-persons-list" class="dir-list mt-12"></div>
                        </div>
                    </div>
                </div>
            </section>

            <!-- TAB 4: AUDIT HISTORY -->
            <section id="tab-history" class="tab-pane">
                <div class="page-head">
                    <div>
                        <h1>ცვლილებების ისტორია (Audit Log)</h1>
                        <p class="subtitle">ყველა განხორციელებული ცვლილება, შემოწმება, იმპორტი და მასობრივი განახლება</p>
                    </div>
                </div>

                <div class="card filter-card">
                    <div class="filter-top-row">
                        <div class="search-box-wrap">
                            <span class="search-icon">🔍</span>
                            <input type="search" id="audit-q" placeholder="ძებნა ნივთის კოდით, მომხმარებლით ან ცვლილების ტექსტით...">
                        </div>
                        <select id="audit-action-type" class="audit-type-select">
                            <option value="">ყველა მოქმედება</option>
                            <option value="შექმნა">შექმნა</option>
                            <option value="რედაქტირება">რედაქტირება</option>
                            <option value="შემოწმება">შემოწმება</option>
                            <option value="მასობრივი განახლება">მასობრივი განახლება</option>
                            <option value="იმპორტი">იმპორტი</option>
                            <option value="არქივაცია">არქივაცია</option>
                            <option value="წაშლა">წაშლა</option>
                        </select>
                        <button type="button" id="audit-refresh-btn" class="btn btn-subtle btn-sm">↻ განახლება</button>
                    </div>
                </div>

                <div class="card mt-16">
                    <div id="audit-list" class="audit-feed"></div>
                    <div class="table-meta-bar bottom-bar">
                        <span>სულ ჩანაწერი: <strong id="audit-total-count">0</strong></span>
                        <div class="pagination-controls">
                            <button type="button" id="audit-prev-btn" class="btn btn-subtle btn-xs">◀</button>
                            <span id="audit-page-label" class="page-indicator">1 / 1</span>
                            <button type="button" id="audit-next-btn" class="btn btn-subtle btn-xs">▶</button>
                        </div>
                    </div>
                </div>
            </section>
        </main>

        <!-- Floating Bulk Action Bar -->
        <div id="bulk-bar" class="bulk-bar hidden">
            <div class="bulk-bar-inner">
                <div class="bulk-count-wrap">
                    <span class="bulk-badge" id="bulk-selected-count">0</span>
                    <span id="bulk-selected-label">ნივთი მონიშნულია</span>
                </div>
                <div class="bulk-actions">
                    <button type="button" id="bulk-btn-edit" class="btn btn-gold btn-sm">✏️ მასობრივი შეცვლა</button>
                    <button type="button" id="bulk-btn-check" class="btn btn-success btn-sm">✓ შემოწმდა დღეს</button>
                    <button type="button" id="bulk-btn-qr" class="btn btn-subtle btn-sm">🖨 QR ეტიკეტები</button>
                    <button type="button" id="bulk-btn-export" class="btn btn-subtle btn-sm">📊 Excel</button>
                    <button type="button" id="bulk-btn-delete" class="btn btn-danger btn-sm">🗑 წაშლა</button>
                    <button type="button" id="bulk-btn-clear" class="btn btn-ghost btn-sm">გაუქმება</button>
                </div>
            </div>
        </div>
    </div>

    <!-- Shared Datalists for Combobox Autocomplete -->
    <datalist id="datalist-rooms"></datalist>
    <datalist id="datalist-persons"></datalist>
    <datalist id="datalist-conditions"></datalist>
    <datalist id="datalist-statuses"></datalist>

    <!-- MODAL: Create / Edit Single Item (+ Item History & QR) -->
    <div id="modal-item" class="modal-backdrop hidden no-print" role="dialog" aria-modal="true">
        <div class="modal-dialog modal-lg">
            <div class="modal-header">
                <div>
                    <h2 id="modal-item-title">ნივთის რედაქტირება</h2>
                    <p id="modal-item-subtitle" class="modal-sub"></p>
                </div>
                <button type="button" class="modal-close" data-close="modal-item">✕</button>
            </div>

            <div class="modal-tabs" id="item-modal-tabs">
                <button type="button" class="modal-tab active" data-itab="details">📝 მონაცემები</button>
                <button type="button" class="modal-tab" data-itab="item-photos">📷 ფოტოები (<span id="item-photo-count">0</span>)</button>
                <button type="button" class="modal-tab" data-itab="item-history">🕓 ნივთის ისტორია</button>
                <button type="button" class="modal-tab" data-itab="item-qr">🏷 QR კოდი</button>
            </div>

            <form id="form-item" class="modal-body">
                <input type="hidden" id="item-id">

                <div id="itab-details" class="itab-pane active">
                    <!-- Batch creation toggle (shown only when creating new item) -->
                    <div id="batch-create-box" class="batch-box hidden">
                        <div class="batch-box-row">
                            <div>
                                <strong>რამდენი ერთნაირი ნივთის დამატება გსურთ?</strong>
                                <p>თუ დაამატებთ მაგ. 25 მერხს, თითოეულს ავტომატურად მიენიჭება მომდევნო უნიკალური კოდი (EUR-XXXXXX).</p>
                            </div>
                            <div class="batch-qty-wrap">
                                <label for="item-batch-count">ჩანაწერების რაოდენობა:</label>
                                <input type="number" id="item-batch-count" min="1" max="500" value="1">
                            </div>
                        </div>
                    </div>

                    <div class="form-grid-2">
                        <div class="form-group">
                            <label for="item-code">ნივთის კოდი *</label>
                            <input type="text" id="item-code" required placeholder="EUR-003432">
                        </div>
                        <div class="form-group">
                            <label for="item-quantity">რაოდენობა *</label>
                            <input type="number" id="item-quantity" min="0" step="1" value="1" required>
                        </div>
                        <div class="form-group span-2">
                            <label for="item-name">დასახელება *</label>
                            <input type="text" id="item-name" required placeholder="მაგ: მოსწავლის მერხი, პროექტორი, კომპიუტერი...">
                        </div>
                        <div class="form-group">
                            <label for="item-room">ოთახი / მდებარეობა</label>
                            <input type="text" id="item-room" list="datalist-rooms" placeholder="აირჩიეთ ან ჩაწერეთ ახალი ოთახი">
                        </div>
                        <div class="form-group">
                            <label for="item-responsible">პასუხისმგებელი პირი</label>
                            <input type="text" id="item-responsible" list="datalist-persons" placeholder="სახელი და გვარი">
                        </div>
                        <div class="form-group">
                            <label for="item-condition">მდგომარეობა</label>
                            <input type="text" id="item-condition" list="datalist-conditions" placeholder="კარგი">
                        </div>
                        <div class="form-group">
                            <label for="item-status">სტატუსი</label>
                            <input type="text" id="item-status" list="datalist-statuses" placeholder="გამოყენებაში / საწყობში">
                        </div>
                        <div class="form-group">
                            <label for="item-last-check">ბოლო შემოწმების თარიღი</label>
                            <div class="input-with-btn">
                                <input type="text" id="item-last-check" placeholder="ჯერ არ შემოწმებულა">
                                <button type="button" id="btn-stamp-now" class="btn btn-subtle btn-xs" title="დღევანდელი თარიღის ჩასმა">დღეს</button>
                            </div>
                        </div>
                        <div class="form-group">
                            <label for="item-reg-date">რეგისტრაციის თარიღი</label>
                            <input type="text" id="item-reg-date" placeholder="ავტომატური">
                        </div>
                        <div class="form-group">
                            <label for="item-archive">არქივის მდგომარეობა</label>
                            <select id="item-archive">
                                <option value="აქტიური">აქტიური</option>
                                <option value="არქივირებული">არქივირებული</option>
                            </select>
                        </div>
                        <div class="form-group span-2">
                            <label for="item-description">აღწერა / შენიშვნა</label>
                            <textarea id="item-description" rows="3" placeholder="დამატებითი დეტალები, სერიული ნომერი ან შენიშვნა..."></textarea>
                        </div>
                    </div>
                </div>

                <!-- Item Specific Photos Pane -->
                <div id="itab-item-photos" class="itab-pane hidden">
                    <div class="photo-upload-bar admin-only">
                        <label class="btn btn-subtle btn-sm" for="item-photo-input">
                            📸 ფოტოების ატვირთვა (მაქს. 30, ავტო-შემცირება 800×800 / ~100KB)
                        </label>
                        <input type="file" id="item-photo-input" accept="image/*" multiple class="hidden">
                        <span id="photo-upload-status" class="hint-text"></span>
                    </div>
                    <div id="item-photos-grid" class="photos-grid mt-12"></div>
                </div>

                <!-- Item Specific History Pane -->
                <div id="itab-item-history" class="itab-pane hidden">
                    <div id="single-item-history" class="audit-feed compact"></div>
                </div>

                <!-- Item Specific QR Label Pane -->
                <div id="itab-item-qr" class="itab-pane hidden">
                    <div class="single-qr-preview">
                        <div id="single-qr-box" class="qr-card-preview"></div>
                        <div class="single-qr-actions">
                            <p class="hint-text">ამ QR კოდის დასკანერებისას ტელეფონზე პირდაპირ გაიხსნება ამ ნივთის სწრაფი შემოწმების ბარათი.</p>
                            <button type="button" id="btn-print-single-qr" class="btn btn-primary">🖨 ამ ეტიკეტის დაბეჭდვა</button>
                        </div>
                    </div>
                </div>

                <div class="modal-footer">
                    <button type="button" id="btn-delete-single" class="btn btn-danger-outline mr-auto hidden">🗑 წაშლა</button>
                    <button type="button" class="btn btn-ghost" data-close="modal-item">გაუქმება</button>
                    <button type="submit" id="btn-save-item" class="btn btn-primary">💾 შენახვა</button>
                </div>
            </form>
        </div>
    </div>

    <!-- MODAL: Bulk Edit -->
    <div id="modal-bulk" class="modal-backdrop hidden no-print" role="dialog" aria-modal="true">
        <div class="modal-dialog">
            <div class="modal-header">
                <div>
                    <h2>მასობრივი რედაქტირება</h2>
                    <p id="modal-bulk-subtitle" class="modal-sub">შეიცვლება მხოლოდ ის ველები, რომლებსაც მონიშნავთ</p>
                </div>
                <button type="button" class="modal-close" data-close="modal-bulk">✕</button>
            </div>
            <form id="form-bulk" class="modal-body">
                <div class="bulk-fields-list">
                    <label class="bulk-row">
                        <input type="checkbox" class="bulk-enable" data-target="bulk-room">
                        <span class="bulk-field-name">ოთახი / გადატანა:</span>
                        <input type="text" id="bulk-room" list="datalist-rooms" placeholder="მაგ: ოთახი 102" disabled>
                    </label>
                    <label class="bulk-row">
                        <input type="checkbox" class="bulk-enable" data-target="bulk-transfer-comment">
                        <span class="bulk-field-name">გადატანის კომენტარი:</span>
                        <input type="text" id="bulk-transfer-comment" placeholder="გადაადგილების მიზეზი (არასავალდებულო)" disabled>
                    </label>
                    <label class="bulk-row">
                        <input type="checkbox" class="bulk-enable" data-target="bulk-responsible">
                        <span class="bulk-field-name">პასუხისმგებელი პირი:</span>
                        <input type="text" id="bulk-responsible" list="datalist-persons" placeholder="სახელი და გვარი (ცარიელი = მოხსნა)" disabled>
                    </label>
                    <label class="bulk-row">
                        <input type="checkbox" class="bulk-enable" data-target="bulk-status">
                        <span class="bulk-field-name">სტატუსი:</span>
                        <input type="text" id="bulk-status" list="datalist-statuses" placeholder="მაგ: გამოყენებაში" disabled>
                    </label>
                    <label class="bulk-row">
                        <input type="checkbox" class="bulk-enable" data-target="bulk-condition">
                        <span class="bulk-field-name">მდგომარეობა:</span>
                        <input type="text" id="bulk-condition" list="datalist-conditions" placeholder="მაგ: კარგი / დაზიანებული" disabled>
                    </label>
                    <label class="bulk-row">
                        <input type="checkbox" class="bulk-enable" data-target="bulk-archive">
                        <span class="bulk-field-name">არქივის მდგომარეობა:</span>
                        <select id="bulk-archive" disabled>
                            <option value="აქტიური">აქტიური</option>
                            <option value="არქივირებული">არქივირებული</option>
                        </select>
                    </label>
                    <label class="bulk-row">
                        <input type="checkbox" id="bulk-mark-checked">
                        <span class="bulk-field-name span-rest">✓ ბოლო შემოწმების თარიღის განახლება (დღევანდელი დროით)</span>
                    </label>
                    <div class="bulk-row bulk-desc-row">
                        <input type="checkbox" class="bulk-enable" data-target="bulk-description">
                        <span class="bulk-field-name">აღწერა / შენიშვნა:</span>
                        <div class="bulk-desc-inputs">
                            <input type="text" id="bulk-description" placeholder="შენიშვნის ტექსტი..." disabled>
                            <select id="bulk-desc-mode" class="select-sm">
                                <option value="append">არსებულზე მიმატება</option>
                                <option value="replace">სრულად ჩანაცვლება</option>
                            </select>
                        </div>
                    </div>
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn btn-ghost" data-close="modal-bulk">გაუქმება</button>
                    <button type="submit" class="btn btn-primary">ცვლილებების გამოყენება</button>
                </div>
            </form>
        </div>
    </div>

    <!-- MODAL: Excel & CSV Import / Export -->
    <div id="modal-io" class="modal-backdrop hidden no-print" role="dialog" aria-modal="true">
        <div class="modal-dialog modal-lg">
            <div class="modal-header">
                <div>
                    <h2>Excel (.xlsx) და CSV იმპორტი / ექსპორტი</h2>
                    <p class="modal-sub">სრული თავსებადობა ქართულ შრიფტთან და EURO 2000-ის 11-სვეტიან ცხრილთან</p>
                </div>
                <button type="button" class="modal-close" data-close="modal-io">✕</button>
            </div>
            <div class="modal-body two-col-grid">
                <!-- Export -->
                <div class="io-box">
                    <h3>📤 ექსპორტი (ჩამოტვირთვა)</h3>
                    <p class="hint-text">ჩამოტვირთეთ ბაზა Excel-ის (`.xlsx`) ან UTF-8 `.csv` ფორმატში.</p>
                    <div class="form-group mt-12">
                        <label for="export-scope">რომელი ჩანაწერები გსურთ?</label>
                        <select id="export-scope">
                            <option value="all">მთლიანი ბაზა (ყველა ნივთი)</option>
                            <option value="filtered">მიმდინარე ფილტრის შედეგი</option>
                            <option value="selected">მხოლოდ მონიშნული ნივთები</option>
                        </select>
                    </div>
                    <div class="io-btn-group mt-16">
                        <button type="button" id="btn-do-export-xlsx" class="btn btn-primary btn-block">📊 Excel (.xlsx) ჩამოტვირთვა</button>
                        <button type="button" id="btn-do-export-csv" class="btn btn-subtle btn-block mt-8">📄 CSV (.csv) ჩამოტვირთვა</button>
                    </div>
                </div>

                <!-- Import -->
                <div class="io-box">
                    <h3>📥 იმპორტი (ატვირთვა)</h3>
                    <p class="hint-text">ატვირთეთ `.xlsx` ან `.csv` ფაილი — ჯერ ნახავთ წინასწარ შემოწმებას (Preview) და შეცდომებს, შემდეგ დაადასტურებთ.</p>
                    <form id="form-import">
                        <div class="form-group mt-12">
                            <label for="import-file">აირჩიეთ ფაილი (.xlsx ან .csv)</label>
                            <input type="file" id="import-file" accept=".xlsx,.csv" required>
                        </div>
                        <div class="form-group">
                            <label for="import-mode">იმპორტის რეჟიმი</label>
                            <select id="import-mode">
                                <option value="upsert">განახლება + ახლის დამატება (რეკომენდებული)</option>
                                <option value="insert_only">მხოლოდ ახალი კოდების დამატება</option>
                                <option value="update_only">მხოლოდ არსებული კოდების განახლება</option>
                            </select>
                        </div>
                        <button type="submit" id="btn-do-import" class="btn btn-gold btn-block mt-16">🔍 შემოწმება და წინასწარი ნახვა</button>
                    </form>

                    <div id="import-preview-box" class="import-preview-box hidden mt-12">
                        <div id="import-preview-summary"></div>
                        <div id="import-preview-errors" class="mt-8"></div>
                        <div id="import-preview-samples" class="mt-8"></div>
                        <div class="filter-top-btns mt-12">
                            <button type="button" id="btn-commit-import" class="btn btn-success btn-sm">✓ დადასტურება და შენახვა</button>
                            <button type="button" id="btn-cancel-import" class="btn btn-ghost btn-sm">გაუქმება</button>
                        </div>
                    </div>
                </div>
            </div>
        </div>
    </div>

    <!-- MODAL: QR Camera Scanner / Quick Code Lookup -->
    <div id="modal-scanner" class="modal-backdrop hidden no-print" role="dialog" aria-modal="true">
        <div class="modal-dialog">
            <div class="modal-header">
                <div>
                    <h2>QR სკანერი და კოდით სწრაფი მოძებნა</h2>
                    <p class="modal-sub">მიუშვირეთ კამერა QR ეტიკეტს ან ჩაწერეთ კოდი (მაგ: 125 ან EUR-000125)</p>
                </div>
                <button type="button" class="modal-close" data-close="modal-scanner">✕</button>
            </div>
            <div class="modal-body">
                <form id="form-quick-lookup" class="inline-add-form">
                    <input type="text" id="scanner-code-input" placeholder="ჩაწერეთ კოდი: მაგ. 25 ან EUR-000025" autofocus>
                    <button type="submit" class="btn btn-primary">გახსნა</button>
                </form>

                <div class="camera-section mt-16">
                    <div id="camera-preview-wrap" class="camera-wrap hidden">
                        <video id="scanner-video" autoplay playsinline muted></video>
                        <div class="scan-frame"></div>
                    </div>
                    <div id="scanner-live-result" class="scanner-live-result hidden"></div>
                    <div class="camera-controls">
                        <button type="button" id="btn-start-camera" class="btn btn-subtle btn-block">📷 კამერის ჩართვა QR სკანირებისთვის</button>
                        <label for="scanner-photo-input" class="btn btn-subtle btn-block mt-8" style="cursor:pointer;">🖼 QR ფოტოს გადაღება / არჩევა</label>
                        <input type="file" id="scanner-photo-input" accept="image/*" capture="environment" class="hidden">
                        <p id="camera-status-msg" class="hint-text mt-8">ასევე შეგიძლიათ ტელეფონის სტანდარტული კამერით დაასკანეროთ ნებისმიერი QR ეტიკეტი.</p>
                    </div>
                </div>
            </div>
        </div>
    </div>

    <!-- MODAL: Admin Settings, Users & Backup -->
    <div id="modal-settings" class="modal-backdrop hidden no-print" role="dialog" aria-modal="true">
        <div class="modal-dialog modal-lg">
            <div class="modal-header">
                <div>
                    <h2>პროფილი, მომხმარებლები და სარეზერვო ასლი</h2>
                    <p class="modal-sub">ოპერატორის პროფილი, ინსპექტორის ანგარიში და JSON სარეზერვო ასლი</p>
                </div>
                <button type="button" class="modal-close" data-close="modal-settings">✕</button>
            </div>
            <div class="modal-body">
                <form id="form-settings">
                    <h3 class="mini-heading">👤 ჩემი პროფილი</h3>
                    <div class="form-grid-2">
                        <div class="form-group">
                            <label for="set-username">მომხმარებლის სახელი (Login)</label>
                            <input type="text" id="set-username" required>
                        </div>
                        <div class="form-group">
                            <label for="set-display-name">საჩვენებელი სახელი</label>
                            <input type="text" id="set-display-name" required placeholder="მაგ: ადმინისტრატორი">
                        </div>
                        <div class="form-group">
                            <label for="set-email">ელ-ფოსტა</label>
                            <input type="email" id="set-email" placeholder="inventory@euro2000.ge">
                        </div>
                        <div class="form-group">
                            <label for="set-new-password">ახალი პაროლი (ცარიელი = უცვლელი)</label>
                            <input type="password" id="set-new-password" placeholder="ახალი პაროლი" autocomplete="new-password">
                        </div>
                        <div class="form-group span-2">
                            <label for="set-current-password">დაადასტურეთ მიმდინარე პაროლი *</label>
                            <div class="input-with-btn">
                                <input type="password" id="set-current-password" required placeholder="მიმდინარე პაროლი" autocomplete="current-password">
                                <button type="submit" class="btn btn-primary btn-sm">პროფილის განახლება</button>
                            </div>
                        </div>
                    </div>
                </form>

                <div class="admin-only">
                    <hr class="divider">
                    <h3 class="mini-heading">🛡️ მომხმარებლები და ინსპექტორის წვდომა</h3>
                    <form id="form-new-user" class="inline-add-form mt-8">
                        <input type="text" id="nu-username" placeholder="Login (მაგ: inspector1)" required>
                        <input type="text" id="nu-display" placeholder="სახელი (მაგ: გიორგი - ინსპექტორი)" required>
                        <select id="nu-role" style="width:auto;">
                            <option value="inspector">ინსპექტორი (მხოლოდ შემოწმება)</option>
                            <option value="admin">ადმინისტრატორი</option>
                        </select>
                        <input type="password" id="nu-password" placeholder="პაროლი (მინ. 4)" required>
                        <button type="submit" class="btn btn-subtle btn-sm">＋ დამატება</button>
                    </form>
                    <div id="users-list-box" class="dir-list mt-8" style="max-height:170px;"></div>

                    <hr class="divider">
                    <h3 class="mini-heading">💾 მონაცემთა ბაზის სარეზერვო ასლი (JSON Backup / Restore)</h3>
                    <div class="two-col-grid mt-8">
                        <div>
                            <button type="button" id="btn-backup-json" class="btn btn-subtle btn-block">⬇ JSON სარეზერვო ასლის ჩამოტვირთვა</button>
                        </div>
                        <form id="form-restore-json" class="inline-add-form">
                            <input type="file" id="restore-json-file" accept=".json" required>
                            <button type="submit" class="btn btn-danger-outline btn-sm">⬆ აღდგენა</button>
                        </form>
                    </div>
                </div>
            </div>
        </div>
    </div>

    <!-- MODAL: Photo Lightbox Viewer -->
    <div id="modal-lightbox" class="modal-backdrop hidden no-print" role="dialog" aria-modal="true">
        <div class="modal-dialog modal-lg">
            <div class="modal-header">
                <div>
                    <h2 id="lightbox-title">ფოტო</h2>
                    <p id="lightbox-sub" class="modal-sub"></p>
                </div>
                <button type="button" class="modal-close" data-close="modal-lightbox">✕</button>
            </div>
            <div class="modal-body" style="text-align:center;">
                <img id="lightbox-img" src="" alt="Asset photo" style="max-width:100%;max-height:65vh;border-radius:8px;">
            </div>
            <div class="modal-footer">
                <button type="button" id="lightbox-prev" class="btn btn-subtle btn-sm">◀ წინა</button>
                <button type="button" id="lightbox-next" class="btn btn-subtle btn-sm">შემდეგი ▶</button>
                <button type="button" id="lightbox-delete" class="btn btn-danger-outline btn-sm mr-auto admin-only">🗑 წაშლა</button>
                <button type="button" class="btn btn-ghost btn-sm" data-close="modal-lightbox">დახურვა</button>
            </div>
        </div>
    </div>

    <!-- PRINTABLE ROOM PASSPORT OVERLAY -->
    <section id="print-passport-overlay" class="print-overlay hidden">
        <div class="print-toolbar no-print">
            <div class="container print-toolbar-inner">
                <div><strong>📄 ოთახის ინვენტარის პასპორტი</strong></div>
                <div class="print-controls">
                    <button type="button" id="btn-passport-print" class="btn btn-gold btn-sm">🖨 დაბეჭდვა / PDF</button>
                    <button type="button" id="btn-passport-close" class="btn btn-ghost btn-sm">✕ დახურვა</button>
                </div>
            </div>
        </div>
        <div class="print-sheet-wrap">
            <div id="print-passport-body"></div>
        </div>
    </section>

    <!-- PRINTABLE QR LABELS OVERLAY (Visible when preparing print & strictly formatted on @media print) -->
    <section id="print-labels-overlay" class="print-overlay hidden">
        <div class="print-toolbar no-print">
            <div class="container print-toolbar-inner">
                <div>
                    <strong>🖨 QR ეტიკეტების ბეჭდვა (<span id="print-count-label">0</span> ცალი)</strong>
                    <span class="hint-text ml-8">მოირგეთ ზომა A4 ფურცლისთვის</span>
                </div>
                <div class="print-controls">
                    <label class="inline-label">ბმულის მისამართი (URL):
                        <input type="text" id="print-base-url" class="print-url-input" title="საიტის მისამართი, რომელიც ჩაიწერება QR კოდში">
                    </label>
                    <select id="print-size-select" class="select-sm">
                        <option value="md" selected>საშუალო (3 სვეტი A4-ზე)</option>
                        <option value="sm">პატარა (4 სვეტი A4-ზე)</option>
                        <option value="lg">დიდი (2 სვეტი A4-ზე)</option>
                    </select>
                    <button type="button" id="btn-trigger-browser-print" class="btn btn-gold btn-sm">🖨 დაბეჭდვა / PDF შენახვა</button>
                    <button type="button" id="btn-close-print" class="btn btn-ghost btn-sm">✕ დახურვა</button>
                </div>
            </div>
        </div>
        <div class="print-sheet-wrap">
            <div id="print-labels-grid" class="print-grid size-md"></div>
        </div>
    </section>

    <!-- Toast Notification Container -->
    <div id="toast-container" class="toast-container no-print"></div>

    <script src="assets/js/jsqr.js?v=1.0.0"></script>
    <script src="assets/js/qrcode.js?v=1.0.0"></script>
    <script src="assets/js/app.js?v=1.0.2"></script>
</body>
</html>
