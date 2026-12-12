const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const { chromium } = require(process.env.PLAYWRIGHT_MODULE_DIR || 'playwright');

const root = path.resolve(__dirname, '..');
const read = file => fs.readFileSync(path.join(root, file), 'utf8');
const origin = 'https://admin-content.test';
const shell = `<!doctype html>
<html lang="id" x-data="QuizBApp()" x-init="init()">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <style>[x-cloak] { display: none !important; }</style>
  <script src="https://cdn.tailwindcss.com"></script>
  <link rel="stylesheet" href="/assets/css/app.css">
  <script src="/assets/js/utils.v5.js"></script>
  <script src="/assets/js/app.v5.js"></script>
  <script defer src="/alpine.js"></script>
</head>
<body>
  <main x-cloak>
    <section x-show="currentRoute === '/admin/content'">
      ${read('pages/admin-content.html')}
      ${read('pages/admin-modals.html')}
    </section>
    <section x-show="currentRoute === '/login'">${read('pages/login.html')}</section>
    <section x-show="currentRoute.startsWith('/classroom/')">${read('pages/classroom-detail.html')}</section>
  </main>
</body>
</html>`;

const category = { id: 7, name: 'Aljabar', group_id: 6 };
const group = { id: 6, name: 'Matematika', categories: [category] };
const quizzes = Array.from({ length: 521 }, (_, index) => ({
  id: index + 1, title: index === 0 ? 'Kuis A dengan judul panjang untuk menguji tampilan layar sempit' : index === 1 ? 'Kuis B' : 'Kuis Arsip ' + (index + 1),
  category_id: 7, category_name: 'Aljabar', group_name: 'Matematika', question_count: 1, is_published: 1,
}));
const user = { id: 99, name: 'Penguji', role: 'admin', has_onboarded: 1, csrf: 'fixture' };

async function run() {
  const browser = await chromium.launch({headless: true, executablePath: process.env.PLAYWRIGHT_CHROMIUM_EXECUTABLE});
  try {
    const context = await browser.newContext({ viewport: { width: 320, height: 740 }, serviceWorkers: 'block' });
    let signedIn = false;
    let failCatalog = true;
    let failQuestions = false;
    let delayA = false;
    let releaseA;
    let failAssignmentClasses = true;
    let assignmentClasses = [];
    const createdAssignments = [];
    const requests = [];
    await context.route(origin + '/**', async route => {
      const request = route.request();
      const url = new URL(request.url());
      if (url.pathname === '/') return route.fulfill({ contentType: 'text/html', body: shell });
      if (url.pathname === '/alpine.js') return route.fulfill({ contentType: 'text/javascript', path: process.env.ALPINE_JS });
      if (url.pathname.startsWith('/assets/')) return route.fulfill({ path: path.join(root, url.pathname.slice(1)) });
      if (url.pathname !== '/api.php') return route.fulfill({ status: 404 });
      const action = url.searchParams.get('action');
      requests.push({action, params: url.searchParams, method: request.method()});
      let data = null;
      let status = 200;
      if (action === 'auth.me') data = signedIn ? user : null;
      if (action === 'auth.csrf') data = { token: 'fixture' };
      if (action === 'auth.login') { signedIn = true; data = { ...user, csrf_token: 'fixture' }; }
      if (action === 'admin.category_list') data = [category];
      if (action === 'admin.group_list') data = { groups: [group], all_categories: [category] };
      if (action === 'class.list') {
        assert.equal(url.searchParams.get('for_assignment'), '1');
        data = assignmentClasses;
        if (failAssignmentClasses) status = 503;
      }
      if (action === 'class.get') {
        const cls = assignmentClasses.find(cls => String(cls.id) === url.searchParams.get('id'));
        data = { class: { ...cls, is_active: 1 }, is_teacher: cls.id === '8' };
      }
      if (action === 'quiz.stats') data = { total_quizzes: 1 };
      if (action === 'quiz.list') data = [quizzes[1]];
      if (action === 'assignment.create') createdAssignments.push(request.postDataJSON());
      if (action === 'admin.quiz_list') {
        const search = url.searchParams.get('search')?.toLowerCase() || '';
        const limit = Number(url.searchParams.get('limit'));
        const offset = (Number(url.searchParams.get('page')) - 1) * limit;
        const found = quizzes.filter(quiz => quiz.id !== Number(url.searchParams.get('exclude_id')) && quiz.title.toLowerCase().includes(search));
        data = { quizzes: found.slice(offset, offset + limit), total: found.length };
        if (failCatalog) status = 503;
      }
      if (action === 'question.list_all') {
        const id = Number(url.searchParams.get('quiz_id'));
        if (id === 1 && delayA) await new Promise(resolve => { releaseA = resolve; });
        const questions = url.searchParams.get('search') ? [] : [{ id: id * 100, type: 'multiple', points: 10, question_text: 'Soal khusus ' + id, options: [] }];
        data = { questions, total: questions.length };
        if (id === 2 && failQuestions) status = 503;
      }
      await route.fulfill({ status, json: { data, message: status === 503 ? 'Gangguan uji' : '' } });
    });

    const page = await context.newPage();
    page.setDefaultTimeout(10000);
    const errors = [];
    page.on('pageerror', error => errors.push(error.message));
    await page.goto(origin + '/#/admin/content');
    await page.waitForURL('**/#/login');
    assert(!requests.some(request => request.action === 'admin.quiz_list'));
    await page.locator('input[type=email]').fill('reviewer@example.test');
    await page.locator('input[type=password]').fill('password-contoh');
    await page.locator('form').getByRole('button', { name: 'Masuk', exact: true }).click();
    await page.waitForURL('**/#/admin/content');
    await page.getByText('Daftar kuis gagal dimuat.').waitFor();
    failCatalog = false;
    await page.getByRole('button', {name: 'Coba lagi'}).click();
    const openA = page.getByRole('button', {name: /Buka soal untuk Kuis A dengan/});
    const openB = page.getByRole('button', {name: 'Buka soal untuk Kuis B', exact: true});
    await openA.waitFor();
    await page.waitForFunction(() => document.querySelector('#content-quiz-1')?.getBoundingClientRect().height >= 44);
    assert.equal(await page.evaluate(() => document.documentElement.scrollWidth), 320);
    for (const viewport of [{ width: 390, height: 844 }, { width: 1440, height: 900 }]) {
      await page.setViewportSize(viewport);
      await page.waitForFunction(width => window.innerWidth === width, viewport.width);
      assert.equal(await page.evaluate(() => document.documentElement.scrollWidth), viewport.width);
    }
    await page.setViewportSize({ width: 320, height: 740 });

    await page.getByRole('button', {name: 'Matematika', exact: true}).press('Enter');
    await page.getByRole('button', {name: 'Aljabar', exact: true}).press('Enter');
    await openA.waitFor();
    assert(requests.some(request => request.action === 'admin.quiz_list' && request.params.get('category_id') === '7'));
    const pages = page.getByRole('navigation', {name: 'Halaman kuis', exact: true});
    await pages.getByRole('button', {name: 'Berikutnya'}).click();
    await page.getByRole('button', {name: 'Buka soal untuk Kuis Arsip 21', exact: true}).waitFor();
    await page.getByRole('searchbox', {name: 'Cari kuis', exact: true}).fill('Arsip 521');
    await page.getByRole('button', {name: 'Buka soal untuk Kuis Arsip 521', exact: true}).waitFor();
    assert(requests.some(request => request.action === 'admin.quiz_list' && request.params.get('search') === 'Arsip 521' && request.params.get('page') === '1'));
    await page.getByRole('searchbox', {name: 'Cari kuis', exact: true}).fill('Mustahil cocok');
    await page.getByText('Tidak ada kuis yang cocok.').waitFor();
    await page.getByRole('button', {name: 'Hapus kata kunci'}).click();

    await openA.press('Enter');
    const questionHeading = page.locator('#content-question-heading');
    await page.getByText('Soal khusus 1').waitFor();
    assert.equal(await questionHeading.evaluate(el => document.activeElement === el), true);
    const exportMenu = page.getByText('Ekspor soal', {exact: true});
    await exportMenu.press('Enter');
    await page.getByRole('button', { name: 'pdf', exact: true }).waitFor();
    await exportMenu.press('Escape');
    assert.equal(await page.getByRole('button', { name: 'pdf', exact: true }).isVisible(), false);
    await page.getByRole('searchbox', {name: 'Cari soal', exact: true}).fill('Tidak cocok');
    await page.getByText('Tidak ada soal yang cocok.').waitFor();
    assert.equal(await page.getByText('Kuis ini belum memiliki soal.').isVisible(), false);
    await page.getByRole('button', {name: 'Hapus kata kunci'}).click();
    await page.getByText('Soal khusus 1').waitFor();

    const back = page.getByRole('button', {name: '← Daftar kuis'});
    await back.click();
    failQuestions = true;
    await openB.click();
    await page.getByText('Soal gagal dimuat.').waitFor();
    assert.equal(await page.getByText('Soal khusus 1').count(), 0);
    failQuestions = false;
    await page.getByRole('button', {name: 'Coba lagi'}).click();
    await page.getByText('Soal khusus 2').waitFor();
    await back.click();

    delayA = true;
    await openA.click();
    await page.getByText('Memuat soal…').waitFor();
    await back.click();
    await openB.click();
    await page.getByText('Soal khusus 2').waitFor();
    assert.equal(typeof releaseA, 'function');
    const slowResponse = page.waitForResponse(response => new URL(response.url()).searchParams.get('quiz_id') === '1');
    releaseA();
    await slowResponse;
    await page.evaluate(() => new Promise(requestAnimationFrame));
    await page.waitForFunction(() => document.querySelector('#content-question-heading').textContent === 'Kuis B');
    assert.equal(await page.getByText('Soal khusus 1').count(), 0);

    await page.getByRole('checkbox', {name: 'Pilih semua di halaman ini'}).check();
    await page.getByRole('button', {name: 'Salin ke kuis'}).click();
    await page.getByLabel('Cari kuis tujuan').fill('Arsip 521');
    await page.getByRole('button', {name: 'Kuis Arsip 521', exact: true}).waitFor();
    assert(requests.some(request => request.action === 'admin.quiz_list' && request.params.get('exclude_id') === '2'));
    await page.getByRole('button', {name: 'Tutup', exact: true}).click();

    await page.getByRole('button', { name: '+ Kuis', exact: true }).click();
    const dialog = page.getByRole('dialog', {name: 'Kuis'});
    const title = dialog.getByLabel('Judul kuis');
    await title.waitFor();
    assert.equal(await title.evaluate(el => document.activeElement === el), true);
    await dialog.getByRole('button',{name: 'Simpan'}).click();
    await dialog.getByText('Judul kuis wajib diisi, minimal 3 karakter.').waitFor();
    assert(!requests.some(request => request.action === 'admin.quiz_create'));
    await page.keyboard.press('Escape');
    await dialog.waitFor({state: 'hidden'});

    delayA = false;
    await back.click();
    await openA.click();
    await page.getByText('Soal khusus 1').waitFor();
    const assign = page.getByRole('button', {name: 'Jadikan tugas', exact: true});
    assert.equal(await assign.evaluate(el => el.previousElementSibling.querySelector('summary').textContent.trim()), 'Ekspor soal');
    await assign.click();
    const classPicker = page.getByRole('dialog', {name: 'Pilih kelas'});
    await classPicker.getByText('Daftar kelas gagal dimuat.').waitFor();
    failAssignmentClasses = false;
    await classPicker.getByRole('button', {name: 'Coba lagi'}).click();
    await classPicker.getByText('Belum ada kelas yang bisa dipilih.').waitFor();
    await page.keyboard.press('Escape');
    await classPicker.waitFor({state: 'hidden'});
    await page.waitForFunction(() => document.activeElement?.textContent.trim() === 'Jadikan tugas');

    assignmentClasses = [{ id: '8', name: 'Kelas X.12', teacher_name: 'Rani' }, { id: '9', name: 'Kelas X.13', teacher_name: 'Dewi' }];
    await assign.click();
    await classPicker.getByRole('button', {name: 'Kelas X.13 Dewi'}).click();
    await page.waitForURL('**/#/classroom/9');
    const assignmentDialog = page.getByRole('dialog', {name: /Buat Tugas Baru/});
    await assignmentDialog.waitFor();
    assert.equal(await assignmentDialog.getByLabel('Kelas', {exact: true}).inputValue(), 'Kelas X.13');
    await assignmentDialog.getByText(quizzes[0].title, {exact: true}).waitFor();
    assert.equal(await assignmentDialog.getByLabel('Judul Tugas *').inputValue(), 'Tugas: ' + quizzes[0].title);
    assert.equal(createdAssignments.length, 0);
    await assignmentDialog.getByRole('button', {name: 'Buat Tugas', exact: true}).click();
    await assignmentDialog.waitFor({state: 'hidden'});
    assert.equal(createdAssignments.length, 1);
    assert.equal(createdAssignments[0].class_id, 9);
    assert.deepEqual(createdAssignments[0].quiz_ids, [1]);

    await page.evaluate(() => { window.location.hash = '#/classroom/8'; });
    await page.getByRole('button', {name: '+ Buat Tugas Pertama'}).click();
    assert.equal(await assignmentDialog.getByLabel('Kelas', {exact: true}).inputValue(), 'Kelas X.12');
    assert.equal(await assignmentDialog.getByLabel('Judul Tugas *').inputValue(), '');
    await assignmentDialog.getByText('— Pilih dan tambahkan paket soal —').waitFor();

    assert.deepEqual(errors, []);
    console.log('PASS admin content: login return, search/pagination, responsive layouts, keyboard, retries, stale responses, copy lookup, dialog validation, and assignment prefill/submission');
  } finally {
    await browser.close();
  }
}

run().catch(error => { console.error(error); process.exitCode = 1; });
