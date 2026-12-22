// Optional browser checks: STS_PLAYWRIGHT names an installed Playwright package.
const { chromium } = require(process.env.STS_PLAYWRIGHT || 'playwright');
const fs = require('node:fs');
const path = require('node:path');
const assert = require('node:assert/strict');

(async () => {
  const browser = await chromium.launch({executablePath: process.env.STS_CHROMIUM || undefined, headless: true, args:['--no-sandbox']});
  const base = process.env.STS_TEST_BASE;
  let checks = 0;
  const check = (value, message) => { checks++; assert.ok(value, message); };
  const commonMenu = ['dashboard', 'training-calendar', 'application-status'];
  const applicantMenu = [...commonMenu, 'task'];
  const reviewerMenu = [...applicantMenu, 'submissions', 'approval-history'];
  const trainingMenu = [...reviewerMenu, 'training-operations', 'reports'];
  const adminMenu = [...trainingMenu, 'admin-users', 'admin-settings', 'audit-log'];
  const financeMenu = [...commonMenu, 'approval-history'];

  const login = async (number, expectedMenu) => {
    const context = await browser.newContext({viewport:{width:1440,height:1000}});
    await context.route('https://cdn.jsdelivr.net/**', async route => {
      const file = route.request().url().split('/').pop();
      const cached = process.env.STS_BROWSER_ASSETS && path.join(process.env.STS_BROWSER_ASSETS, file);
      if (cached && fs.existsSync(cached)) return route.fulfill({path:cached, contentType:file.endsWith('.js') ? 'text/javascript' : 'text/css'});
      if (process.env.STS_BROWSER_ASSETS) return route.abort();
      return route.continue();
    });
    const page = await context.newPage();
    await page.goto(base+'login.php');
    await page.locator('[name="email"]').fill('user'+number+'@access.test');
    await page.locator('[name="password"]').fill(process.env.STS_TEST_PASSWORD);
    await Promise.all([page.waitForURL('**/dashboard.php'), page.locator('button[type="submit"]').click()]);
    await page.locator('[data-nav-key="dashboard"]').waitFor();
    const menu = await page.locator('[data-nav-key]').evaluateAll(links => links.map(link => link.dataset.navKey));
    assert.deepEqual(menu.sort(), [...expectedMenu].sort(), 'Dashboard menu for test account ' + number);
    checks++;
    return page;
  };
  try {
    const training = await login(4, trainingMenu);
    await training.goto(base+'bpl.php?application=BPL-TEST-TRAINING_FINAL');
    check(await training.locator('[data-review-stage="training"] textarea').isDisabled(), 'Initial Training section stays locked at final action');
    check(await training.locator('[data-review-stage="training_final"] textarea').isEnabled(), 'Training Final section unlocks');
    check(await training.locator('[name="tajuk"]').isDisabled(), 'Training cannot edit applicant course fields');
    await training.goto(base+'submissions.php');
    await training.locator('[data-review-id="BPL-TEST-TRAINING_FINAL"][data-review-decision="approved"]').click();
    await training.locator('#quickReviewModal.show').waitFor();
    check(await training.locator('#quickReviewFields [name="ulasan_final"]').isVisible(), 'Quick review has final comment');
    check(await training.locator('#quickReviewFields [name="tt_final"]').count() === 1, 'Quick review has final signature');
    check(await training.locator('#quickReviewFields [name="bayaran_kursus"]').isVisible(), 'Quick review has payment field');
    await training.locator('#quickReviewModal [data-bs-dismiss="modal"]').first().click();
    await training.locator('#quickReviewModal.show').waitFor({state:'hidden'});
    await training.locator('[data-review-id="BPL-TEST-TRAINING_FINAL"][data-review-decision="correction"]').click();
    await training.locator('#quickReviewModal.show').waitFor();
    check(await training.locator('#quickReviewFields [name="ulasan_final"]').isVisible(), 'Final correction has instructions');
    check(await training.locator('#quickReviewFields [name="correction_fields[]"]').count() > 0, 'Final correction allows field targeting');
    await training.setViewportSize({width:390, height:844});
    await training.locator('#quickReviewModal .btn-close').click();
    await training.locator('#quickReviewModal.show').waitFor({state:'hidden'});
    await training.locator('[data-review-id="BPL-TEST-TRAINING_FINAL"][data-review-decision="approved"]').click();
    await training.locator('#quickReviewModal .btn-close').click();
    await training.locator('#quickReviewModal').waitFor({state:'hidden'});
    checks++;

    const staff = await login(2, applicantMenu);
    // Direct navbar search must route into the existing access-controlled PHP search.
    const navbarSearch = staff.locator('#sedcoNavbarSearch');
    check(await navbarSearch.isVisible(), 'Navbar search is a visible editable field');
    await navbarSearch.fill('BPL-TEST-HOD');
    await Promise.all([staff.waitForURL('**/global-search.php?q=BPL-TEST-HOD'), navbarSearch.press('Enter')]);
    check(await staff.locator('form.global-search-form input[name="q"]').inputValue() === 'BPL-TEST-HOD', 'PHP search receives the entered keyword');
    check(await staff.locator('#sedcoNavbarSearch').inputValue() === 'BPL-TEST-HOD', 'Navbar retains the current query');
    await staff.goto(base+'bpl.php');
    check(await staff.locator('[name="tajuk"]').isEnabled(), 'Applicant course fields unlock');
    check(await staff.locator('[name="ulasan_latihan"]').isDisabled(), 'Applicant cannot edit Training review');
    check(await staff.locator('[name="ulasan_final"]').isDisabled(), 'Applicant cannot edit final action');

    const department = staff.locator('input[name="bahagian"]');
    check(await department.inputValue() === 'Bahagian Audit Dalam (IAD)', 'BPL displays current department from Profile');
    check(!(await department.isEditable()), 'BPL department is read-only');
    check(await department.getAttribute('placeholder') === '-', 'BPL department has a dash fallback');

    // Form-specific dark mode must beat legacy white backgrounds, including locked reviews.
    const brightness = async (page, selector, property = 'backgroundColor') =>
      page.locator(selector).first().evaluate((element, prop) => {
        const rgb = getComputedStyle(element)[prop].match(/[\d.]+/g).slice(0, 3).map(Number);
        return (rgb[0] * 0.2126 + rgb[1] * 0.7152 + rgb[2] * 0.0722);
      }, property);
    const darkSurface = async (page, selector) => {
      // Let existing CSS color transitions finish before checking computed style.
      await page.waitForFunction(selector => {
        const element = document.querySelector(selector);
        if (!element) return false;
        const rgb = getComputedStyle(element).backgroundColor.match(/[\d.]+/g).slice(0, 3).map(Number);
        return rgb[0] * 0.2126 + rgb[1] * 0.7152 + rgb[2] * 0.0722 < 95;
      }, selector, {timeout: 4000});
      check(await brightness(page, selector) < 95, selector + ' has dark background');
    };
    const readableText = async (page, selector) => {
      check(await brightness(page, selector, 'color') > 150, selector + ' has readable foreground');
    };
    // Shared navigation needs a neutral dark shell even when a form has custom styles.
    const getChrome = async () => staff.locator('.sedco-navbar,.sedco-sidebar').evaluateAll(elements =>
      elements.map(element => [getComputedStyle(element).backgroundColor, getComputedStyle(element).backgroundImage]));
    const lightChrome = await getChrome();
    const checkDarkChrome = async () => {
      const chrome = await getChrome();
      check(chrome.length === 2, 'Navbar and sidebar both render');
      for (const [color, image] of chrome) {
        const [r,g,b] = color.match(/[\d.]+/g).slice(0,3).map(Number);
        check(Math.max(r,g,b) < 60 && Math.max(r,g,b) - Math.min(r,g,b) <= 8 && image === 'none', 'Navigation surface is charcoal, not maroon');
      }
      await readableText(staff, '.sedco-nav-item.active');
    };
    await staff.locator('#sedcoThemeToggle').click();
    await checkDarkChrome();
    const accent = staff.locator('.sedco-nav-item.active').first();
    await staff.waitForFunction(() => getComputedStyle(document.querySelector('.sedco-nav-item.active')).backgroundColor === 'rgb(73, 43, 48)');
    check(await accent.evaluate(el => getComputedStyle(el,'::before').backgroundColor) === 'rgb(227, 137, 143)', 'Active navigation keeps maroon accent');
    await staff.locator('#sedcoMobileToggle').click();
    await staff.waitForFunction(() => document.body.classList.contains('sedco-sidebar-collapsed'));
    await checkDarkChrome();
    await staff.locator('#sedcoMobileToggle').click();
    await staff.waitForFunction(() => !document.body.classList.contains('sedco-sidebar-collapsed'));
    await darkSurface(staff, '.content > form');
    await darkSurface(staff, '.bpl-applicant-section');
    await darkSurface(staff, '.bpl-section-training-review tbody tr:nth-child(2) td');
    await darkSurface(staff, '.bpl-section-training-review textarea');
    await readableText(staff, '.bpl-section-training-review textarea');
    await readableText(staff, '.bpl-applicant-label');
    await darkSurface(staff, '.sts-signature-pad');
    check(await staff.locator('.sts-signature-pad canvas').first().evaluate(el => getComputedStyle(el).filter) === 'invert(1)', 'Dark signature display preserves black ink in exported PNG');
    await staff.setViewportSize({width:390,height:844});
    await darkSurface(staff, '.bpl-section-training-review textarea');
    await staff.locator('#sedcoMobileToggle').click();
    await staff.waitForFunction(() => document.body.classList.contains('sedco-menu-open'));
    await checkDarkChrome();
    await staff.locator('#sedcoMobileToggle').click();
    await staff.waitForFunction(() => !document.body.classList.contains('sedco-menu-open'));
    await staff.setViewportSize({width:1440,height:1000});
    await staff.locator('#sedcoThemeToggle').click();
    check(await brightness(staff, '.bpl-applicant-section') > 220, 'Light mode restores original form surface');
    assert.deepEqual(await getChrome(), lightChrome, 'Light mode restores the original maroon navigation');
    // The static preview should also display the exact department or a dash if none is set.
    await staff.evaluate(() => {
      localStorage.setItem('sedcoPreviewUser', JSON.stringify({
        email: 'preview@access.test', role: 'staff', fullname: 'Preview Staff', department: 'Training', job_title: 'Test Officer'
      }));
    });
    await staff.goto(base+'bpl.html');
    check(await staff.locator('input[name="bahagian"]').inputValue() === 'Training', 'Preview displays Training from Profile');
    await staff.evaluate(() => {
      const profile = JSON.parse(localStorage.getItem('sedcoPreviewUser'));
      profile.department = '  ';
      localStorage.setItem('sedcoPreviewUser', JSON.stringify(profile));
    });
    await staff.reload();
    const previewDepartment = staff.locator('input[name="bahagian"]');
    check(await previewDepartment.inputValue() === '', 'Blank preview department stays empty for validation');
    check(await previewDepartment.getAttribute('placeholder') === '-', 'Blank preview displays a dash');
    check(!(await previewDepartment.isEditable()), 'Blank preview department remains read-only');

    await staff.evaluate(() => localStorage.setItem('sedcoTheme','dark'));
    await staff.goto(base+'dashboard.html');
    await darkSurface(staff, '.dashboard-action-empty');
    await readableText(staff, '.dashboard-action-empty strong');
    await staff.setViewportSize({width:390,height:844});
    check(await staff.locator('#sedcoNavbarSearch').isVisible(), 'Phone has usable navbar search');
    check(await staff.locator('.sedco-top-profile').isVisible(), 'Phone retains profile shortcut');
    check(await staff.locator('.sedco-top-notification').isVisible(), 'Phone retains notifications');
    check(await staff.locator('.sedco-navbar-search').evaluate(el => {
      const r = el.getBoundingClientRect();
      return r.width >= 65 && r.left >= 0 && r.right <= window.innerWidth;
    }), 'Search bar stays inside mobile viewport');
    await staff.evaluate(() => {
      localStorage.setItem('sedcoApplications', JSON.stringify([{id:'NAV-SEARCH-TEST',ownerEmail:'preview@access.test',title:'Unique navigator course',type:'BPL',status:'pending'}]));
    });
    await staff.locator('#sedcoNavbarSearch').fill('Unique navigator course');
    await Promise.all([staff.waitForURL('**/global-search.html?q=Unique+navigator+course'), staff.locator('.sedco-navbar-search-submit').click()]);
    check(await staff.locator('#globalSearchInput').inputValue() === 'Unique navigator course', 'Preview search automatically loads the keyword');
    check((await staff.locator('#globalSearchResults').innerText()).includes('Unique navigator course'), 'Preview search returns matching record');
    await staff.goto(base+'dashboard.html');
    check(await staff.locator('.dashboard-action-empty').first().evaluate(el => el.getBoundingClientRect().width <= window.innerWidth), 'Dashboard empty card fits narrow screen');
    await staff.goto(base+'application-status.html');
    await darkSurface(staff, '.status-panel');
    await staff.goto(base+'profile.html');
    await darkSurface(staff, '.profile-panel');
    await staff.setViewportSize({width:1440,height:1000});
    await staff.goto(base+'pkk.html');
    await darkSurface(staff, '.pkk-form-shell');
    await darkSurface(staff, '.pkk-form-card');
    await darkSurface(staff, '.pkk-form-card input.form-control');
    await staff.evaluate(() => {
      const profile = JSON.parse(localStorage.getItem('sedcoPreviewUser'));
      profile.role = 'head_of_department';
      localStorage.setItem('sedcoPreviewUser', JSON.stringify(profile));
    });
    await staff.goto(base+'tea.html');
    await darkSurface(staff, '.tea-system-header');
    await darkSurface(staff, '.tea-system-card');
    await darkSurface(staff, '.tea-system-field .form-control');
    await readableText(staff, '.tea-system-field > span');
    const hod = await login(6, reviewerMenu);
    await hod.goto(base+'bpl.php?application=BPL-TEST-HOD');
    check(await hod.locator('[name="ulasan_bahagian"]').isEnabled(), 'Assigned HOD section unlocks');
    check(await hod.locator('[name="ulasan_latihan"]').count() === 0, 'HOD never receives another reviewer section in DOM');
    check(await hod.locator('[name="tt_final"]').count() === 0, 'HOD never receives final signature');
    await hod.goto(base+'profile.php');
    check(await hod.locator('select[name="department"]').isDisabled(), 'HOD department cannot be changed from Profile');

    // Cover the remaining accounts, including the second Training officer and both HOD role names.
    for (const [number, menu] of [[1, adminMenu], [3, applicantMenu], [5, trainingMenu],
      [7, reviewerMenu], [8, reviewerMenu], [9, reviewerMenu], [10, financeMenu], [11, reviewerMenu]]) {
      const page = await login(number, menu);
      await page.context().close();
    }

    // Verify PKK editing with the real shared permission script for every applicant role.
    for (const role of ['staff','training_section','head_of_department','general_manager','pengerusi_besar','admin']) {
      const page = await browser.newPage();
      await page.setContent('<form data-form-owner="staff"><input name="objektif"></form>');
      await page.evaluate(role => { window.SEDCO_FORM_CONTEXT = {role, mode:'new', formType:'PKK'}; }, role);
      await page.addScriptTag({path:path.join(__dirname,'../form-permissions.js')});
      await page.evaluate(() => document.dispatchEvent(new Event('DOMContentLoaded')));
      check(await page.locator('[name="objektif"]').isEnabled(), role+' can complete its own PKK');
      await page.close();
    }
    if (process.env.STS_BROWSER_SCREENSHOT) {
      await training.goto(base+'bpl.php?application=BPL-TEST-TRAINING_FINAL');
      await training.locator('[data-review-stage="training_final"]').scrollIntoViewIfNeeded();
      await training.screenshot({path:process.env.STS_BROWSER_SCREENSHOT});
    }
    console.log('PASS: '+checks+' browser checks for menus, section locks, PKK and Training Final quick review.');
  } finally {
    await browser.close();
  }
})().catch(error => { console.error(error); process.exitCode=1; });
