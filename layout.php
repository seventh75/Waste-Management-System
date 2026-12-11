<?php
// Expects $pageTitle (string), $activePage (string), $pdo (PDO), and $content (string)
$authUser = currentUser();
$unreadCount = getUnreadNotificationCount($pdo);

$navItems = [
    'dashboard'     => ['file' => 'landing.php',       'icon' => 'bi-columns-gap',            'label' => 'Dashboard & Analytics'],
    'devices'       => ['file' => 'devices.php',       'icon' => 'bi-broadcast-pin',          'label' => 'Sensor & Device Health'],
    'notifications' => ['file' => 'notifications.php', 'icon' => 'bi-bell',                   'label' => 'Notifications & Alerts'],
    'bins'          => ['file' => 'bins.php',          'icon' => 'bi-trash3',                 'label' => 'Bin Management'],
    'monitoring'    => ['file' => 'monitoring.php',    'icon' => 'bi-bar-chart-steps',        'label' => 'Waste Level Monitoring'],
    'records'       => ['file' => 'records.php',       'icon' => 'bi-truck',                  'label' => 'Collection Records'],
    'schedules'     => ['file' => 'schedules.php',     'icon' => 'bi-calendar-event',         'label' => 'Collection Schedules'],
    'reports'       => ['file' => 'reports.php',       'icon' => 'bi-file-earmark-bar-graph', 'label' => 'Waste Management Reports'],
];

if (($authUser['role'] ?? '') === 'admin') {
    $navItems['users'] = ['file' => 'users.php', 'icon' => 'bi-people', 'label' => 'User Management'];
}

$displayName = $authUser['full_name'] ?? 'Guest';
$displayRole = ucfirst($authUser['role'] ?? 'Viewer');
?>
<!DOCTYPE html>
<html lang="en">
<head>
  <meta charset="UTF-8">
  <meta name="viewport" content="width=device-width, initial-scale=1.0">
  <title><?= e($pageTitle) ?> — SWMS</title>
  <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css">
  <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.min.css">
  <script src="https://kit.fontawesome.com/f4985fb1b7.js" crossorigin="anonymous"></script>
  <script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/js/bootstrap.bundle.min.js"></script>
  <link rel="stylesheet" href="styles.css">
</head>

<body>
  <div class="container-fluid">
    <div class="row">

      <!-- Left Sidebar Navigation -->
      <aside class="col-12 col-md-3 col-xl-2 px-3 py-3 sidebar">
        <h1 class="fw-bolder mx-3 py-3"><i class="fa-solid fa-recycle me-3"></i>SWMS</h1>

        <div class="sidebar-user">
          <i class="bi bi-person-check avatar"></i>
          <div class="user-info">
            <div class="label-name text-truncate"><?= e($displayName) ?></div>
            <span class="label-user"><?= e($displayRole) ?></span>
          </div>
        </div>

        <nav class="nav flex-column">
          <?php foreach ($navItems as $key => $item): ?>
            <a class="nav-link d-flex justify-content-between align-items-center mt-2 <?= $activePage === $key ? 'active' : '' ?>"
              href="<?= e($item['file']) ?>">
              <span class="d-flex align-items-center"><i class="bi <?= e($item['icon']) ?> me-3 fs-5"></i><?= e($item['label']) ?></span>
              <?php if ($key === 'notifications'): ?>
                <span id="sidebar-unread-badge" class="badge rounded-pill bg-danger <?= $unreadCount > 0 ? '' : 'd-none' ?>"><?= $unreadCount ?></span>
              <?php endif; ?>
            </a>
          <?php endforeach; ?>

          <div class="sidebar-footer mt-4 no-print">
            <button type="button" class="btn btn-danger w-100 py-2" data-bs-toggle="modal" data-bs-target="#exitModal">
              <i class="bi bi-box-arrow-left fs-5 me-2"></i>Exit System
            </button>
          </div>
        </nav>
      </aside>

      <!-- Main Workspace -->
      <div class="col-12 col-md-9 col-xl-10 px-0 main-col">
        <header class="px-4 py-5 rounded-4 d-flex justify-content-between align-items-center top-navbar">
          <div class="sys-sch ms-2">
            <img src="waste-mgmt.png" alt="Smart Waste Management" class="img-fluid top-sidebar">
            <div>
              <h4 class="mb-0 fw-bold sect-title"><?= e($pageTitle) ?></h4>
              <div class="swms">Smart Waste Management System</div>
            </div>
          </div>

          <div class="d-flex align-items-center gap-3">
            <a href="notifications.php" class="btn btn-sm btn-warning top-notif position-relative">
              <i class="bi bi-exclamation-triangle-fill px-1"></i> Alerts
              <span id="topbar-unread-badge" class="position-absolute top-0 start-100 translate-middle badge rounded-pill bg-danger <?= $unreadCount > 0 ? '' : 'd-none' ?>">
                <?= $unreadCount ?>
              </span>
            </a>
            <span class="date-time">
              <i class="bi bi-clock"></i>
              <div class="date"><?= date('l, j F Y') ?></div>
              <div class="time"><?= date('h:i A') ?></div>
            </span>
          </div>
        </header>

        <main class="p-4 main-content">
          <?= $content ?>
        </main>
      </div>

    </div>

    <!-- Exit System Modal -->
    <div class="modal fade" id="exitModal" tabindex="-1">
      <div class="modal-dialog">
        <div class="modal-content">
          <div class="modal-header" style="background-color: rgba(160, 20, 20, 0.95);">
            <i class="bi bi-exclamation-diamond-fill me-2 text-white fs-5"></i>
            <h5 class="modal-title text-white">Exit System</h5>
            <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal"></button>
          </div>
          <div class="modal-body">Do you really want to log out of the Smart Waste Management CMS?</div>
          <div class="modal-footer">
            <button type="button" class="btn btn-sm btn-secondary" data-bs-dismiss="modal">No</button>
            <a href="logout.php" class="btn btn-sm btn-danger">Yes, Log Out</a>
          </div>
        </div>
      </div>
    </div>
  </div>

  <script>
    const timeElement = document.querySelector(".time");
    const dateElement = document.querySelector(".date");

    function formatTime(date) {
      const hours12 = date.getHours() % 12 || 12;
      const minutes = date.getMinutes();
      const amPm = date.getHours() >= 12 ? "PM" : "AM";
      return `${hours12.toString().padStart(2, "0")}:${minutes.toString().padStart(2, "0")} ${amPm}`;
    }

    function formatDate(date) {
      const DAYS = ["Sunday", "Monday", "Tuesday", "Wednesday", "Thursday", "Friday", "Saturday"];
      const MONTHS = ["January", "February", "March", "April", "May", "June", "July", "August", "September", "October", "November", "December"];
      return `${DAYS[date.getDay()]}, ${date.getDate()} ${MONTHS[date.getMonth()]} ${date.getFullYear()}`;
    }

    setInterval(() => {
      const now = new Date();
      if (dateElement) dateElement.textContent = formatDate(now);
      if (timeElement) timeElement.textContent = ` ${formatTime(now)}`;
    }, 1000);

    window.updateSwmsUnreadBadges = function(count) {
      const n = Number(count || 0);
      ['sidebar-unread-badge', 'topbar-unread-badge'].forEach((id) => {
        const el = document.getElementById(id);
        if (!el) return;
        el.textContent = String(n);
        el.classList.toggle('d-none', n <= 0);
      });
    };

    // Live unread notification count sync across all CMS pages
    setInterval(async () => {
      try {
        const res = await fetch('notifications.php?ajax=badge', { cache: 'no-store' });
        if (!res.ok) return;
        const data = await res.json();
        if (data && data.ok) {
          window.updateSwmsUnreadBadges(data.unread_count);
        }
      } catch (_) {}
    }, 8000);
  </script>
</body>
</html>
