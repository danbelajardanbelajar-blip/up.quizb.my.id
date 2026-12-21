// Uji UI headless Mode Learn (Studio guru + pemain) dengan API tiruan.
// Jalankan: PLAYWRIGHT_MODULE_DIR=<path>/node_modules/playwright LEARN_SAMPLE_PPTX=<file.pptx> node tests/learn-browser.cjs
// Alpine & Tailwind dimuat dari CDN seperti di produksi.
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const { chromium } = require(process.env.PLAYWRIGHT_MODULE_DIR || 'playwright');

const root = path.resolve(__dirname, '..');
const read = file => fs.readFileSync(path.join(root, file), 'utf8');
const origin = 'https://learn.test';
const shell = `<!doctype html>
<html lang="id" x-data="QuizBApp()" x-init="init()">
<head>
  <meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">
  <style>[x-cloak] { display: none !important; }</style>
  <script src="https://cdn.tailwindcss.com"></script>
  <link rel="stylesheet" href="/assets/css/app.css">
  <script src="/assets/js/utils.v5.js"></script>
  <script src="/assets/js/quiz-engine.v6.js"></script>
  <script src="/assets/js/slide-zoom.v1.js"></script>
  <script src="/assets/js/learn-studio.v1.js"></script>
  <script src="/assets/js/app.v5.js"></script>
  <script defer src="https://unpkg.com/alpinejs@3.x.x/dist/cdn.min.js"></script>
</head>
<body>
  <main x-cloak>
    <template x-if="currentRoute.startsWith('/admin')"><section>${read('pages/admin-learn.html')}</section></template>
    <template x-if="currentRoute.startsWith('/play/')"><section>${read('pages/quiz-engine.html')}</section></template>
    <section x-show="currentRoute.startsWith('/classroom/')"><p id="classroom-marker">Kelas</p></section>
  </main>
</body>
</html>`;

const user = { id: 9, name: 'Guru', role: 'pengajar', has_onboarded: 1 };
const draft = (id, slide, status = 'pending') => ({ id, slide_id: slide, question_text: 'Analisis kasus ' + id + '?', options: ['A1', 'B1', 'C1', 'D1', 'E1'], correct_index: 1, explanation: 'Karena B.', bloom_level: 'C4', status, question_id: null });
const material = () => ({
  id: 3, title: 'Ekosistem', category_id: 7, difficulty: 'hard', quiz_id: null, status: 'draft',
  slides: [
    { id: 11, slide_no: 1, title: 'Judul Bab', body: 'IPA 7', images: [], is_selected: 1, question_count: 2, drafts: [] },
    { id: 12, slide_no: 2, title: 'Komponen Ekosistem', body: 'Biotik\nAbiotik', images: [], is_selected: 1, question_count: 2, drafts: [] },
  ],
});

async function run() {
  const browser = await chromium.launch({ headless: true, executablePath: process.env.PLAYWRIGHT_CHROMIUM_EXECUTABLE });
  const calls = [];
  let mat = material();
  let genFailOnce = true;
  try {
    const context = await browser.newContext({ viewport: { width: 390, height: 844 }, serviceWorkers: 'block' });
    await context.route(origin + '/**', async route => {
      const req = route.request();
      const url = new URL(req.url());
      if (url.pathname === '/') return route.fulfill({ contentType: 'text/html', body: shell });
      if (url.pathname.startsWith('/assets/')) return route.fulfill({ path: path.join(root, url.pathname.slice(1)) });
      if (url.pathname.startsWith('/uploads/learn/')) return route.fulfill({ contentType: 'image/svg+xml', body: '<svg xmlns="http://www.w3.org/2000/svg" width="1600" height="900"><rect width="1600" height="900" fill="#fff"/><text x="80" y="200" font-size="120">Komponen Ekosistem</text></svg>' });
      if (url.pathname !== '/api.php') return route.fulfill({ status: 404, body: '' });
      const action = url.searchParams.get('action');
      let body = null;
      try { body = req.postDataJSON(); } catch (_) { body = null; }
      calls.push({ action, body, params: url.searchParams });
      let data = null, status = 200, message = '';
      switch (action) {
        case 'auth.me': data = user; break;
        case 'auth.csrf': data = { token: 'fixture' }; break;
        case 'learn.status': data = { ai_configured: true, model: 'gemini-uji', max_per_slide: 10 }; break;
        case 'learn.list': data = []; break;
        case 'admin.category_list': data = [{ id: 7, name: 'IPA' }]; break;
        case 'learn.import': data = mat; break;
        case 'learn.save_slides':
          body.slides.forEach((s, i) => Object.assign(mat.slides[i], { is_selected: s.is_selected, question_count: s.question_count }));
          data = mat; break;
        case 'learn.generate': {
          if (genFailOnce) { genFailOnce = false; status = 502; message = 'Server Gemini sedang sibuk (kelebihan permintaan di Google).'; break; }
          const s = mat.slides.find(x => x.id === body.slide_id);
          s.drafts = [draft(101, s.id), draft(102, s.id)];
          data = { drafts: s.drafts, generated: 2, model: 'gemini-uji' }; break;
        }
        case 'learn.draft_status': data = { updated: body.ids.length }; break;
        case 'learn.draft_save': data = { ...draft(body.id, body.slide_id, body.status || 'approved'), question_text: body.question_text }; break;
        case 'learn.publish':
          data = { quiz: { id: 55, title: body.title, question_count: 2, category_name: 'IPA' }, material: { ...mat, quiz_id: 55, status: 'published' } }; break;
        case 'class.list': data = [{ id: 8, name: 'Kelas 7A' }]; break;
        case 'quiz.questions':
          data = {
            quiz: { id: 55, title: 'Ekosistem', time_limit: 600 },
            questions: [
              { id: 501, question_text: 'Soal slide 2 nomor 1', order_num: 1, correct_option_id: 2, explanation: 'Pembahasan satu', options: [{ id: 1, label: 'A', option_text: 'Salah' }, { id: 2, label: 'B', option_text: 'Benar' }, { id: 3, label: 'C', option_text: 'x' }, { id: 4, label: 'D', option_text: 'y' }, { id: 5, label: 'E', option_text: 'z' }] },
              { id: 502, question_text: 'Soal slide 2 nomor 2', order_num: 2, correct_option_id: 7, explanation: 'Pembahasan dua', options: [{ id: 6, label: 'A', option_text: 'p' }, { id: 7, label: 'B', option_text: 'q' }, { id: 8, label: 'C', option_text: 'r' }, { id: 9, label: 'D', option_text: 's' }, { id: 10, label: 'E', option_text: 't' }] },
            ],
            learn_slides: [
              { id: 11, slide_no: 1, title: 'Pengantar Ekosistem', body: 'Isi pengantar', images: [], question_ids: [] },
              { id: 12, slide_no: 2, title: 'Komponen Ekosistem', body: 'Biotik dan abiotik', images: [], slide_image: 'uploads/learn/3/slide_12_abc.jpg', question_ids: [501, 502] },
            ],
          }; break;
        case 'attempt.submit': data = { attempt_id: 900, score: 50 }; break;
      }
      await route.fulfill({ status, json: { success: status < 400, data, message } });
    });

    const page = await context.newPage();
    page.setDefaultTimeout(15000);
    const errors = [];
    page.on('pageerror', e => errors.push(e.message));
    page.on('dialog', d => d.accept());

    // ---------- Studio guru ----------
    await page.goto(origin + '/#/admin/learn');
    await page.getByRole('heading', { name: /Studio Learn/ }).waitFor();
    await page.getByText('Belum ada materi Learn').waitFor();
    await page.getByRole('button', { name: '📥 Impor PPTX' }).first().click();
    await page.locator('#learn-import-file').setInputFiles(process.env.LEARN_SAMPLE_PPTX);
    assert.equal(await page.locator('#learn-import-title').inputValue(), 'sample-learn');
    await page.getByRole('button', { name: 'Impor', exact: true }).click();
    await page.getByRole('navigation', { name: 'Langkah pembuatan' }).waitFor();
    assert(calls.some(c => c.action === 'learn.import'), 'learn.import dipanggil');
    // Langkah 1: kosongkan slide 1, ubah jumlah soal slide 2
    await page.getByRole('checkbox', { name: 'Tampilkan slide 1' }).uncheck();
    await page.locator('input[type=number]:visible').first().fill('3');
    await page.locator('input[type=number]:visible').first().dispatchEvent('change');
    await page.getByRole('button', { name: 'Lanjut: buat soal →' }).click();
    const save = calls.find(c => c.action === 'learn.save_slides');
    assert.deepEqual(save.body.slides.map(s => s.is_selected), [0, 1], 'pilihan slide terkirim');
    assert.equal(save.body.slides[1].question_count, 3, 'jumlah soal per slide terkirim');
    // Langkah 2: generate, setujui, edit
    // Generate semua: panggilan pertama gagal (Gemini sibuk) → dicoba ulang otomatis
    await page.getByRole('button', { name: '✨ Generate slide yang belum punya soal' }).click();
    await page.getByText(/Mencoba ulang 1 slide yang gagal/).waitFor();
    await page.getByText('Analisis kasus 101?').waitFor({ timeout: 20000 });
    assert.equal(calls.filter(c => c.action === 'learn.generate').length, 2, 'slide gagal dicoba ulang sekali');
    assert.equal(await page.getByText('Sebagian slide gagal dibuatkan soal').isVisible(), false, 'tidak ada sisa galat setelah coba ulang berhasil');
    assert.equal(calls.find(c => c.action === 'learn.generate').body.count, 3);
    await page.getByRole('button', { name: '✓ Setujui slide ini' }).click();
    await page.getByText('Disetujui', { exact: true }).first().waitFor();
    await page.getByRole('button', { name: '✏️ Edit' }).first().click();
    await page.getByRole('textbox', { name: 'Teks soal' }).fill('Soal hasil suntingan guru');
    await page.getByRole('button', { name: 'Simpan & setujui' }).click();
    await page.getByText('Soal hasil suntingan guru').waitFor();
    assert.equal(calls.find(c => c.action === 'learn.draft_save').body.options.length, 5);
    // Langkah 3: publish → tawaran tugas → pilih kelas
    await page.getByRole('button', { name: 'Lanjut: terbitkan →' }).click();
    await page.getByRole('button', { name: '🚀 Selesai & terbitkan' }).click();
    await page.getByRole('heading', { name: 'Jadikan tugas?' }).waitFor();
    await page.getByRole('button', { name: 'Kelas 7A' }).click();
    await page.waitForURL('**/#/classroom/8');
    const shortcut = await page.evaluate(() => document.documentElement._x_dataStack[0].classroom.assignFromContent);
    assert.equal(shortcut.quiz.id, 55);
    assert.equal(shortcut.quiz._learn, true, 'modal tugas akan dibuka dengan mode Learn');

    // ---------- Pemain mode Learn ----------
    await page.goto(origin + '/#/play/55?mode=learn');
    await page.getByText('🎓 Mode Learn').waitFor();
    await page.getByRole('button', { name: 'Mulai Sekarang ▶' }).click();
    await page.getByRole('heading', { name: 'Pengantar Ekosistem' }).waitFor();
    await page.getByRole('button', { name: 'Slide berikutnya →' }).click();
    // Slide asli: gambar + zoom, tanpa transkrip teks
    const viewer = page.getByRole('region', { name: 'Slide 2, dapat diperbesar' });
    await viewer.waitFor();
    await viewer.getByRole('img', { name: 'Slide 2: Komponen Ekosistem' }).waitFor();
    assert.equal(await page.getByText('Biotik dan abiotik').count(), 0, 'transkrip tidak ditampilkan');
    await page.waitForFunction(() => document.querySelector('.learn-slide-viewer img')?.complete);
    assert.equal(await viewer.getByText('100%').count(), 1);
    assert(await viewer.getByRole('button', { name: 'Perkecil' }).isDisabled());
    await viewer.getByRole('button', { name: 'Perbesar' }).click();
    await viewer.getByText('150%').waitFor();
    await viewer.getByRole('button', { name: 'Perbesar' }).click();
    await viewer.getByText('200%').waitFor();
    const transform = await page.evaluate(() => document.querySelector('.learn-slide-viewer img').style.transform);
    assert.match(transform, /scale\(2\)/);
    // seret untuk menggeser saat diperbesar
    const box = await viewer.locator('img').boundingBox();
    await page.mouse.move(box.x + box.width / 4, box.y + box.height / 4);
    await page.mouse.down(); await page.mouse.move(box.x + box.width / 4 + 60, box.y + box.height / 4 + 30, { steps: 4 }); await page.mouse.up();
    assert.notEqual(await page.evaluate(() => document.querySelector('.learn-slide-viewer img').style.transform), transform, 'gambar dapat digeser');
    await viewer.getByRole('button', { name: 'Pas layar' }).click();
    await viewer.getByText('100%').waitFor();
    await viewer.focus(); await page.keyboard.press('+');
    await viewer.getByText('150%').waitFor();
    await page.getByText('Berikutnya: 2 soal dari slide ini.').waitFor();
    await page.getByRole('button', { name: 'Jawab soal →' }).click();
    await page.getByText('Soal slide 2 nomor 1').waitFor();
    assert(await page.getByRole('button', { name: 'Lanjut →' }).isDisabled(), 'harus menjawab dulu');
    await page.getByRole('button', { name: /Salah/ }).click();
    await page.getByText('❌ Kurang tepat. Jawaban benar ditandai hijau.').waitFor();
    await page.getByText('💡 Pembahasan satu').waitFor();
    assert(await page.getByRole('button', { name: /Benar/ }).isDisabled(), 'jawaban terkunci');
    await page.getByRole('button', { name: '📖 Lihat materi' }).click();
    await page.getByRole('region', { name: 'Slide 2, dapat diperbesar' }).getByText('100%').waitFor();
    await page.getByRole('button', { name: 'Lanjut →' }).click();
    await page.getByText('Soal slide 2 nomor 2').waitFor();
    await page.getByRole('button', { name: /q$/ }).click();
    await page.getByText('✅ Tepat!').waitFor();
    await page.getByRole('button', { name: /Selesai & kumpulkan/ }).click();
    await page.waitForURL('**/#/result/900?mode=learn');
    const submit = calls.find(c => c.action === 'attempt.submit').body;
    assert.equal(submit.mode, 'learn');
    assert.deepEqual(submit.answers.map(a => a.option_id), [1, 7]);

    await page.evaluate(() => document.fullscreenElement && document.exitFullscreen());
    await page.waitForFunction(() => !document.fullscreenElement);
    for (const viewport of [{ width: 320, height: 740 }, { width: 1280, height: 800 }]) {
      await page.goto(origin + '/#/admin/learn');
      await page.setViewportSize(viewport);
      await page.getByRole('heading', { name: /Studio Learn/ }).waitFor();
      assert(await page.evaluate(() => document.documentElement.scrollWidth <= window.innerWidth + 1), 'tanpa scroll horizontal pada ' + viewport.width);
    }
    assert.deepEqual(errors, [], 'tanpa error JavaScript: ' + errors.join(' | '));
    console.log('learn-browser: semua pemeriksaan UI lolos');
  } finally {
    await browser.close();
  }
}
run().catch(e => { console.error(e); process.exit(1); });
