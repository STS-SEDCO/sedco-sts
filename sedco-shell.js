(() => {
  const body = document.body;
  if (!body) return;

  const path = (location.pathname.split('/').pop() || 'dashboard.html').toLowerCase();
  const isPhp = path.endsWith('.php');
  const extension = isPhp ? 'php' : 'html';

  const activePage = body.dataset.page || (
    path.includes('application-status') ? 'application-status'
      : path.includes('approval-history') ? 'approval-history'
      : path.includes('submissions') ? 'submissions'
      : path.includes('profile') ? 'profile'
      : path.includes('notifications') ? 'notifications'
      : path.includes('reports') ? 'reports'
      : path.includes('global-search') ? 'global-search'
      : path.includes('admin-users') ? 'admin-users'
      : path.includes('admin-settings') ? 'admin-settings'
      : path.includes('audit-log') ? 'audit-log'
      : /task|bpl|pkk|tea/.test(path) ? 'task'
      : 'dashboard'
  );

  const pageUrl = name => `${name}.${extension}`;
  const logoutUrl = isPhp ? 'logout.php' : 'index.html';

  let previewUser = null;
  if (!isPhp) {
    try {
      previewUser = JSON.parse(localStorage.getItem('sedcoPreviewUser') || 'null');
    } catch {
      previewUser = null;
    }

    if (!previewUser?.email) {
      location.replace('index.html');
      return;
    }
  }

  const rawRole = String(
    body.dataset.role || (!isPhp ? previewUser?.role : '') || ''
  ).toLowerCase();
  const userRole = rawRole === 'head_of_division' ? 'head_of_department' : rawRole;
  let allowedPages = [];
  if (isPhp) {
    try { allowedPages = JSON.parse(body.dataset.allowedPages || '[]'); } catch {}
  } else {
    // Preview navigation only. Real access is enforced by PHP, not browser storage.
    const reviewers = ['admin','training_section','general_manager','head_of_department','pengerusi_besar'];
    const formRoles = [...reviewers, 'staff'];
    const restricted = {
      submissions: reviewers,
      'approval-history': [...reviewers, 'finance'],
      reports: ['admin', 'training_section'],
      task: formRoles,
      bpl: formRoles,
      pkk: formRoles,
      tea: ['head_of_department']
    };
    const pageKey = path.replace(/\.html$/, '');
    if (!['staff', 'finance', ...reviewers].includes(userRole)
        || (restricted[pageKey] && !restricted[pageKey].includes(userRole))) {
      location.replace('dashboard.html');
      return;
    }
  }

  // Resolve the saved theme before the page is revealed to avoid a light/dark flash.
  let sedcoTheme = 'light';
  try {
    sedcoTheme = localStorage.getItem('sedcoTheme') === 'dark' ? 'dark' : 'light';
  } catch {}
  body.dataset.sedcoTheme = sedcoTheme;
  document.documentElement.dataset.sedcoTheme = sedcoTheme;
  body.classList.toggle('sedco-dark-mode', sedcoTheme === 'dark');

  // Resolve the stored sidebar state before the shell is inserted so the
  // first painted layout already has the correct content width.
  try {
    if (window.innerWidth > 900 && localStorage.getItem('sedcoSidebarCollapsed') === '1') {
      body.classList.add('sedco-sidebar-collapsed');
    }
  } catch {}

  const items = [
    ['dashboard', 'Dashboard', 'bi-grid-1x2-fill', pageUrl('dashboard')],
    ...(isPhp ? [['training-operations', 'Training Overview', 'bi-diagram-3', 'training-operations.php']] : []),
    ['task', 'Training Forms', 'bi-file-earmark-text', pageUrl('task')],
    ['training-calendar', 'Training Calendar', 'bi-calendar3', pageUrl('training-calendar')],
    ['application-status', 'Application status', 'bi-clipboard-check', pageUrl('application-status')],
    ['submissions', 'Approval', 'bi-check2-square', pageUrl('submissions')],
    ['approval-history', 'Approval History', 'bi-clock-history', pageUrl('approval-history')],
    ['reports', 'Reports & Analytics', 'bi-bar-chart-line', pageUrl('reports')],
    ...(isPhp ? [
      ['admin-users', 'User Management', 'bi-people', pageUrl('admin-users')],
      ['admin-settings', 'System Settings', 'bi-sliders', pageUrl('admin-settings')],
      ['audit-log', 'Audit Log', 'bi-shield-check', pageUrl('audit-log')]
    ] : [])
  ];

  const visibleItems = items.filter(([key]) => {
    if (isPhp) return Array.isArray(allowedPages) && allowedPages.includes(key);
    if (key === 'training-operations') return ['admin', 'training_section'].includes(userRole);
    if (key === 'task') return ['admin','staff','training_section','general_manager','head_of_department','pengerusi_besar'].includes(userRole);
    if (key === 'submissions') return ['admin','training_section','general_manager','head_of_department','pengerusi_besar'].includes(userRole);
    if (key === 'approval-history') return ['admin','training_section','general_manager','head_of_department','pengerusi_besar','finance'].includes(userRole);
    if (key === 'reports') return ['admin','training_section'].includes(userRole);
    if (['admin-users','admin-settings','audit-log'].includes(key)) return userRole === 'admin';
    return true;
  });

  const sidebarLinks = visibleItems.map(([key, label, icon, href]) => `
    <a class="sedco-nav-item${key === activePage ? ' active' : ''}" href="${href}" data-nav-key="${key}">
      <i class="bi ${icon}"></i>
      <span>${label}</span>
      ${key === 'submissions' ? '<b class="sedco-nav-badge" data-approval-badge hidden>0</b>' : ''}
    </a>
  `).join('');

  const shell = `
    <header class="navbar sedco-navbar">
      <div class="sedco-navbar-inner">
        <div class="sedco-brand-wrap">
          <button class="sedco-mobile-toggle" id="sedcoMobileToggle" type="button" aria-label="Toggle navigation" aria-expanded="true">
            <span class="sedco-burger-lines" aria-hidden="true">
              <span></span>
              <span></span>
              <span></span>
            </span>
          </button>

          <a class="navbar-brand sedco-brand" href="${pageUrl('dashboard')}">
            <span class="brand-mark"><img class="sedco-brand-logo" src="assets/sedco-logo.png" alt="SEDCO" width="34" height="27"></span>
            <span>SMART TRAINING SYSTEM</span>
          </a>
        </div>

        <nav class="sedco-top-links" aria-label="Top navigation">
          <a class="nav-link" href="${pageUrl('dashboard')}">Dashboard</a>
          <span class="nav-link is-disabled" aria-disabled="true">About Us</span>
          <span class="nav-link is-disabled" aria-disabled="true">Contact Us</span>
          <a class="nav-link" href="${logoutUrl}">
            <i class="bi bi-box-arrow-right me-1"></i>Log out
          </a>
          <form class="sedco-navbar-search" role="search" method="get" action="${pageUrl('global-search')}">
            <button type="submit" class="sedco-navbar-search-submit" aria-label="Search STS" title="Search STS">
              <i class="bi bi-search" aria-hidden="true"></i>
            </button>
            <input id="sedcoNavbarSearch" name="q" type="search" placeholder="Search STS..." aria-label="Search STS" autocomplete="off" maxlength="160" required>
          </form>
          <button
            class="sedco-theme-toggle"
            id="sedcoThemeToggle"
            type="button"
            aria-label="Switch to dark mode"
            title="Dark mode"
          >
            <i class="bi bi-moon-stars-fill" aria-hidden="true"></i>
          </button>
          <a
            class="sedco-top-notification${activePage === 'notifications' ? ' active' : ''}"
            href="${pageUrl('notifications')}"
            aria-label="Open notifications"
            title="Notifications"
          >
            <i class="bi bi-bell-fill"></i>
            <b class="sedco-top-notification-badge" data-notification-badge hidden>0</b>
          </a>
          <a
            class="sedco-top-profile${activePage === 'profile' ? ' active' : ''}"
            href="${pageUrl('profile')}"
            aria-label="Open profile"
            title="Profile"
          >
            <i class="bi bi-person-fill"></i>
          </a>
        </nav>
      </div>
    </header>

    <aside class="sidebar sedco-sidebar" id="sedcoSidebar">
      <div class="sedco-sidebar-label">Workspace</div>

      <nav class="sedco-side-nav" aria-label="Sidebar navigation">
        ${sidebarLinks}
      </nav>

      <div class="sedco-sidebar-footer">
        <a class="sedco-nav-item" href="${logoutUrl}">
          <i class="bi bi-box-arrow-left"></i>
          <span>Logout</span>
        </a>
      </div>
    </aside>

    <button
      class="sedco-sidebar-backdrop"
      id="sedcoSidebarBackdrop"
      type="button"
      aria-label="Close navigation"
    ></button>
  `;

  body.insertAdjacentHTML('afterbegin', shell);

  const navbarSearch = document.getElementById('sedcoNavbarSearch');
  if (activePage === 'global-search' && navbarSearch) {
    navbarSearch.value = new URLSearchParams(location.search).get('q') || '';
  }
  navbarSearch?.form?.addEventListener('submit', event => {
    navbarSearch.value = navbarSearch.value.trim();
    if (!navbarSearch.value) {
      event.preventDefault();
      navbarSearch.focus();
    }
  });

  const toggle = document.getElementById('sedcoMobileToggle');
  const backdrop = document.getElementById('sedcoSidebarBackdrop');
  const themeToggle = document.getElementById('sedcoThemeToggle');

  const syncThemeToggle = () => {
    if (!themeToggle) return;
    const dark = body.classList.contains('sedco-dark-mode');
    themeToggle.innerHTML = dark
      ? '<i class="bi bi-sun-fill" aria-hidden="true"></i>'
      : '<i class="bi bi-moon-stars-fill" aria-hidden="true"></i>';
    themeToggle.setAttribute('aria-label', dark ? 'Switch to light mode' : 'Switch to dark mode');
    themeToggle.setAttribute('title', dark ? 'Light mode' : 'Dark mode');
    themeToggle.setAttribute('aria-pressed', String(dark));
  };

  themeToggle?.addEventListener('click', () => {
    const dark = !body.classList.contains('sedco-dark-mode');
    body.classList.toggle('sedco-dark-mode', dark);
    body.dataset.sedcoTheme = dark ? 'dark' : 'light';
    document.documentElement.dataset.sedcoTheme = body.dataset.sedcoTheme;

    try {
      localStorage.setItem('sedcoTheme', dark ? 'dark' : 'light');
    } catch {}

    syncThemeToggle();
  });

  syncThemeToggle();

  if (!isPhp) {
    body.dataset.role = userRole || 'staff';

    document.querySelectorAll(`a[href="${logoutUrl}"]`).forEach(link => {
      link.addEventListener('click', () => {
        localStorage.removeItem('sedcoPreviewUser');
      });
    });
  }

  const closeMenu = () => body.classList.remove('sedco-menu-open');

  const syncToggleState = () => {
    const mobile = window.innerWidth <= 760;
    const expanded = mobile
      ? body.classList.contains('sedco-menu-open')
      : !body.classList.contains('sedco-sidebar-collapsed');

    toggle?.setAttribute('aria-expanded', String(expanded));
  };

  toggle?.addEventListener('click', () => {
    if (window.innerWidth <= 760) {
      body.classList.toggle('sedco-menu-open');
    } else {
      body.classList.toggle('sedco-sidebar-collapsed');

      try {
        localStorage.setItem(
          'sedcoSidebarCollapsed',
          body.classList.contains('sedco-sidebar-collapsed') ? '1' : '0'
        );
      } catch {}
    }

    syncToggleState();
  });

  backdrop?.addEventListener('click', () => {
    closeMenu();
    syncToggleState();
  });

  window.addEventListener('resize', () => {
    if (window.innerWidth > 760) closeMenu();

    if (window.innerWidth <= 900) {
      body.classList.remove('sedco-sidebar-collapsed');
    } else {
      try {
        if (localStorage.getItem('sedcoSidebarCollapsed') === '1') {
          body.classList.add('sedco-sidebar-collapsed');
        }
      } catch {}
    }

    syncToggleState();
  });

  syncToggleState();

  // Reveal the shell and page together after layout state is ready.
  requestAnimationFrame(() => {
    body.classList.add('sedco-shell-ready');
  });

  const updateNotificationBadge = countValue => {
    const badge = document.querySelector('[data-notification-badge]');
    if (!badge) return;

    const count = Math.max(0, Number(countValue || 0));
    badge.hidden = count <= 0;
    badge.textContent = count > 99 ? '99+' : String(count);
    badge.closest('.sedco-top-notification')?.classList.toggle('has-notification', count > 0);
  };

  if (isPhp) {
    fetch('notification-count.php', { credentials: 'same-origin', cache: 'no-store' })
      .then(response => response.ok ? response.json() : null)
      .then(data => updateNotificationBadge(data?.count || 0))
      .catch(() => updateNotificationBadge(0));

    if (allowedPages.includes('submissions')) {
      fetch('approval-count.php', { credentials: 'same-origin' })
        .then(response => response.ok ? response.json() : null)
        .then(data => {
          const badge = document.querySelector('[data-approval-badge]');
          const count = Number(data?.count || 0);
          if (!badge || count <= 0) return;
          badge.textContent = count > 99 ? '99+' : String(count);
          badge.hidden = false;
        })
        .catch(() => {});
    }
  } else {
    try {
      const previewNotifications = JSON.parse(localStorage.getItem('sedcoNotifications') || '[]');
      const unread = Array.isArray(previewNotifications)
        ? previewNotifications.filter(item => item && item.isRead !== true && item.is_read !== 1).length
        : 0;
      updateNotificationBadge(unread);
    } catch {
      updateNotificationBadge(0);
    }
  }
})();
