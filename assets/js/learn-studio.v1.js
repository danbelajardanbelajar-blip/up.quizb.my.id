// ============================================
// assets/js/learn-studio.v1.js — Studio Mode Learn (pengajar & admin)
// Alur: impor PPTX / buat manual → pilih slide → generate soal HOTS (Gemini) per slide
//       → review, setujui, edit → terbitkan → tawarkan jadikan tugas (pilih kelas → modal tugas).
// Komponen ini dipasang di dalam QuizBApp sehingga dapat memakai navigate(), showToast(), classroom, user.
// ============================================

function LearnStudio() {
  return {
    view: 'list',            // list | editor
    step: 'slides',          // slides | review | publish
    loading: false,
    error: '',
    status: { ai_configured: false, model: '', max_per_slide: 10, render_available: false },
    rendering: false,
    materials: [],
    categories: [],
    material: null,          // payload learn.get
    dirty: false,
    saving: false,
    editingSlideId: null,
    importForm: { open: false, title: '', category_id: '', file: null, uploading: false, error: '' },
    manualForm: { open: false, title: '', category_id: '', error: '', saving: false },
    gen: { running: false, cancel: false, current: null, done: 0, total: 0, errors: [], failedIds: [], phase: '' },
    generatingSlideId: null,
    draftEdit: null,         // { slide_id, id?, question_text, options[5], correct_index, explanation }
    publishForm: { title: '', category_id: '', difficulty: 'hard', publishing: false, error: '' },
    published: null,         // quiz hasil publish
    assignPicker: null,      // { classes, loading, error }

    // ---------- Init ----------
    async open() {
      this.view = 'list';
      this.material = null;
      await Promise.all([this.loadStatus(), this.loadCategories(), this.loadMaterials()]);
    },
    async loadStatus() {
      try { this.status = await api.get('learn.status'); } catch (_) {}
    },
    async loadCategories() {
      if (this.categories.length) return;
      try { this.categories = await api.get('admin.category_list'); } catch (_) { this.categories = []; }
    },
    async loadMaterials() {
      this.loading = true; this.error = '';
      try { this.materials = await api.get('learn.list'); }
      catch (e) { this.error = e.message || 'Daftar materi gagal dimuat.'; }
      finally { this.loading = false; }
    },

    // ---------- Helpers ----------
    letter(i) { return 'ABCDE'[i] || '?'; },
    get selectedSlides() { return (this.material?.slides || []).filter(s => Number(s.is_selected) === 1); },
    get totalPlanned() { return this.selectedSlides.reduce((n, s) => n + Number(s.question_count || 0), 0); },
    countDrafts(status, slide = null) {
      const slides = slide ? [slide] : this.selectedSlides;
      return slides.reduce((n, s) => n + (s.drafts || []).filter(d => d.status === status).length, 0);
    },
    slidePreview(s) { return (s.body || '').split('\n').slice(0, 6).join('\n'); },
    categoryName(id) { return this.categories.find(c => Number(c.id) === Number(id))?.name || ''; },
    imageUrl(p) { return '/' + String(p).replace(/^\/+/, ''); },

    // ---------- Buat / impor ----------
    openImport() {
      this.importForm = { open: true, title: '', category_id: '', file: null, uploading: false, error: '' };
    },
    async submitImport() {
      const f = this.importForm;
      if (!f.file) { f.error = 'Pilih berkas .pptx terlebih dahulu.'; return; }
      if (!/\.pptx$/i.test(f.file.name)) { f.error = /\.ppt$/i.test(f.file.name) ? 'Format .ppt lama belum didukung. Simpan ulang sebagai .pptx.' : 'Hanya berkas .pptx yang didukung.'; return; }
      if (f.file.size > 40 * 1024 * 1024) { f.error = 'Ukuran berkas maksimal 40 MB.'; return; }
      f.uploading = true; f.error = '';
      try {
        const fd = new FormData();
        fd.append('file', f.file);
        if (f.title.trim()) fd.append('title', f.title.trim());
        if (f.category_id) fd.append('category_id', f.category_id);
        const m = await api.upload('learn.import', fd);
        f.open = false;
        if (m.render?.render_error) this.showToast('Slide diimpor sebagai teks: ' + m.render.render_error, 'warning', '⚠️');
        else this.showToast((m.slides?.length || 0) + ' slide diimpor beserta gambar slide asli', 'success', '✅');
        this.enterEditor(m);
      } catch (e) { f.error = e.message || 'Impor gagal.'; }
      finally { f.uploading = false; }
    },
    openManual() { this.manualForm = { open: true, title: '', category_id: '', error: '', saving: false }; },
    async submitManual() {
      const f = this.manualForm;
      if (f.title.trim().length < 3) { f.error = 'Judul materi minimal 3 karakter.'; return; }
      f.saving = true; f.error = '';
      try {
        const m = await api.post('learn.create', { title: f.title.trim(), category_id: f.category_id || null, slides: [{ title: f.title.trim(), body: '' }] });
        f.open = false;
        this.enterEditor(m);
        this.editingSlideId = m.slides?.[0]?.id || null;
      } catch (e) { f.error = e.message; }
      finally { f.saving = false; }
    },
    async openMaterial(id) {
      this.loading = true;
      try { this.enterEditor(await api.get('learn.get', { id })); }
      catch (e) { this.showToast(e.message, 'error', '❌'); }
      finally { this.loading = false; }
    },
    enterEditor(m) {
      this.material = m;
      this.view = 'editor';
      this.dirty = false;
      this.editingSlideId = null;
      this.draftEdit = null;
      this.published = null;
      const anyDraft = (m.slides || []).some(s => (s.drafts || []).length);
      this.step = anyDraft ? 'review' : 'slides';
      this.publishForm = { title: m.title, category_id: m.category_id || '', difficulty: m.difficulty || 'hard', publishing: false, error: '' };
      window.scrollTo({ top: 0, behavior: 'smooth' });
    },
    async backToList() {
      if (this.dirty && !confirm('Perubahan slide belum disimpan. Tinggalkan halaman ini?')) return;
      this.view = 'list';
      this.material = null;
      await this.loadMaterials();
    },
    async deleteMaterial(m) {
      if (!confirm('Hapus materi "' + m.title + '"? Kuis yang sudah terbit tetap ada, tetapi mode Learn untuk kuis itu tidak tersedia lagi.')) return;
      try {
        await api.post('learn.delete', { material_id: m.id });
        this.showToast('Materi dihapus', 'success', '🗑️');
        if (this.material?.id === m.id) { this.view = 'list'; this.material = null; }
        await this.loadMaterials();
      } catch (e) { this.showToast(e.message, 'error', '❌'); }
    },

    get hasSourceSlides() { return (this.material?.slides || []).some(s => s.source_slide_no); },
    get missingSlideImages() { return (this.material?.slides || []).filter(s => s.source_slide_no && !s.slide_image).length; },
    async rerender(file) {
      if (!file) return;
      if (!/\.pptx$/i.test(file.name)) { this.showToast('Pilih berkas .pptx asal materi ini.', 'warning', '⚠️'); return; }
      if (this.dirty && !(await this.saveSlides(true))) return;
      this.rendering = true;
      try {
        const fd = new FormData();
        fd.append('material_id', this.material.id);
        fd.append('file', file);
        const m = await api.upload('learn.render', fd);
        const drafts = new Map(this.material.slides.map(s => [s.id, s.drafts]));
        m.slides.forEach(s => { if (!s.drafts?.length && drafts.has(s.id)) s.drafts = drafts.get(s.id); });
        this.material = m;
        this.showToast('Gambar slide diperbarui', 'success', '🖼️');
      } catch (e) { this.showToast(e.message, 'error', '❌'); }
      finally { this.rendering = false; }
    },

    // ---------- Langkah 1: slide ----------
    markDirty() { this.dirty = true; },
    setAllSelected(v) { (this.material?.slides || []).forEach(s => { s.is_selected = v ? 1 : 0; }); this.markDirty(); },
    toggleSlide(s) { s.is_selected = Number(s.is_selected) === 1 ? 0 : 1; this.markDirty(); },
    setCount(s, v) {
      const max = Number(this.status.max_per_slide || 10);
      s.question_count = Math.max(1, Math.min(max, parseInt(v, 10) || 1));
      this.markDirty();
    },
    setCountAll(v) { this.selectedSlides.forEach(s => this.setCount(s, v)); },
    addSlide() {
      const tmp = 'new-' + Date.now();
      this.material.slides.push({ id: tmp, slide_no: this.material.slides.length + 1, title: '', body: '', images: [], is_selected: 1, question_count: 2, drafts: [] });
      this.editingSlideId = tmp;
      this.markDirty();
    },
    moveSlide(i, dir) {
      const arr = this.material.slides, j = i + dir;
      if (j < 0 || j >= arr.length) return;
      [arr[i], arr[j]] = [arr[j], arr[i]];
      this.markDirty();
    },
    removeSlide(s) {
      const published = (s.drafts || []).some(d => d.question_id);
      if (!confirm(published ? 'Slide ini memiliki soal yang sudah terbit. Soal tersebut akan dihapus dari kuis saat diterbitkan ulang. Lanjutkan?' : 'Hapus slide ini beserta usulan soalnya?')) return;
      this.material.slides = this.material.slides.filter(x => x !== s);
      this.markDirty();
    },
    async saveSlides(silent = false) {
      if (!this.material) return false;
      this.saving = true;
      try {
        const m = await api.post('learn.save_slides', {
          material_id: this.material.id,
          title: this.material.title,
          category_id: this.material.category_id || null,
          slides: this.material.slides.map(s => ({
            id: typeof s.id === 'number' ? s.id : null,
            title: s.title || '', body: s.body || '',
            is_selected: Number(s.is_selected) === 1 ? 1 : 0,
            question_count: Number(s.question_count) || 2,
          })),
        });
        this.material = m;
        this.dirty = false;
        this.editingSlideId = null;
        if (!silent) this.showToast('Slide tersimpan', 'success', '💾');
        return true;
      } catch (e) {
        this.showToast(e.message, 'error', '❌');
        return false;
      } finally { this.saving = false; }
    },
    async goStep(step) {
      if (step === this.step) return;
      if (this.dirty && !(await this.saveSlides(true))) return;
      if (step !== 'slides' && !this.selectedSlides.length) { this.showToast('Pilih minimal satu slide untuk ditampilkan.', 'warning', '⚠️'); return; }
      if (step === 'publish') {
        this.publishForm.title = this.publishForm.title || this.material.title;
        this.publishForm.category_id = this.publishForm.category_id || this.material.category_id || '';
      }
      this.step = step;
      window.scrollTo({ top: 0, behavior: 'smooth' });
    },

    // ---------- Langkah 2: generate & review ----------
    replaceSlideDrafts(slideId, drafts) {
      const s = this.material.slides.find(x => x.id === slideId);
      if (s) s.drafts = drafts;
    },
    async generateSlide(s, { quiet = false } = {}) {
      if (!this.status.ai_configured) { this.showToast('Gemini API belum dikonfigurasi di server.', 'error', '❌'); return false; }
      const pendingOld = (s.drafts || []).filter(d => d.status !== 'approved' && !d.question_id).length;
      if (!quiet && pendingOld && !confirm('Usulan yang belum disetujui pada slide ini akan diganti dengan usulan baru. Lanjutkan?')) return false;
      this.generatingSlideId = s.id;
      try {
        const r = await api.post('learn.generate', { material_id: this.material.id, slide_id: s.id, count: Number(s.question_count) || 2 });
        this.replaceSlideDrafts(s.id, r.drafts);
        if (!quiet) this.showToast(r.generated + ' usulan soal HOTS dibuat untuk slide ' + s.slide_no + (r.unbalanced ? '. ' + r.unbalanced + ' soal perlu dicek: panjang kunci masih menonjol' : ''), 'success', '✨');
        return true;
      } catch (e) {
        if (!quiet) this.showToast(e.message, 'error', '❌');
        else { this.gen.errors.push('Slide ' + s.slide_no + ': ' + e.message); this.gen.failedIds.push(s.id); }
        return false;
      } finally { this.generatingSlideId = null; }
    },
    sleep(ms) { return new Promise(r => setTimeout(r, ms)); },
    // Jalankan generate berurutan; slide yang gagal (Gemini sibuk/timeout) dicoba ulang otomatis sekali.
    async runGeneration(targets) {
      this.gen = { running: true, cancel: false, current: null, done: 0, total: targets.length, errors: [], failedIds: [], phase: '' };
      for (const s of targets) {
        if (this.gen.cancel) break;
        this.gen.current = s.slide_no;
        await this.generateSlide(s, { quiet: true });
        this.gen.done++;
      }
      if (!this.gen.cancel && this.gen.failedIds.length) {
        const retry = this.material.slides.filter(s => this.gen.failedIds.includes(s.id));
        this.gen.phase = 'Mencoba ulang ' + retry.length + ' slide yang gagal…';
        await this.sleep(5000);
        this.gen.errors = []; this.gen.failedIds = [];
        this.gen.done = 0; this.gen.total = retry.length;
        for (const s of retry) {
          if (this.gen.cancel) break;
          this.gen.current = s.slide_no;
          await this.generateSlide(s, { quiet: true });
          this.gen.done++;
        }
      }
      this.gen.running = false; this.gen.phase = '';
      const failed = this.gen.failedIds.length;
      this.showToast(this.gen.cancel ? 'Pembuatan soal dihentikan.' : (failed ? failed + ' slide masih gagal. Gemini sedang sibuk; coba ulang beberapa saat lagi.' : 'Semua slide selesai dibuatkan soal.'), failed ? 'warning' : 'success', failed ? '⚠️' : '✨');
    },
    retryFailed() {
      const targets = this.material.slides.filter(s => this.gen.failedIds.includes(s.id));
      if (targets.length) return this.runGeneration(targets);
    },
    async generateAll(onlyMissing = true) {
      if (!this.status.ai_configured) { this.showToast('Gemini API belum dikonfigurasi di server.', 'error', '❌'); return; }
      const targets = this.selectedSlides.filter(s => !onlyMissing || !(s.drafts || []).some(d => d.status !== 'rejected'));
      if (!targets.length) { this.showToast('Semua slide terpilih sudah memiliki usulan soal.', 'info', 'ℹ️'); return; }
      return this.runGeneration(targets);
    },
    async setDraftStatus(ids, status) {
      ids = ids.filter(Boolean);
      if (!ids.length) return;
      try {
        await api.post('learn.draft_status', { material_id: this.material.id, ids, status });
        this.material.slides.forEach(s => (s.drafts || []).forEach(d => { if (ids.includes(d.id)) d.status = status; }));
      } catch (e) { this.showToast(e.message, 'error', '❌'); }
    },
    approveSlide(s) { return this.setDraftStatus((s.drafts || []).filter(d => d.status === 'pending').map(d => d.id), 'approved'); },
    approveAllPending() {
      const ids = this.selectedSlides.flatMap(s => (s.drafts || []).filter(d => d.status === 'pending').map(d => d.id));
      return this.setDraftStatus(ids, 'approved');
    },
    startDraftEdit(s, d = null) {
      this.draftEdit = d
        ? { slide_id: s.id, id: d.id, question_text: d.question_text, options: [...d.options], correct_index: d.correct_index, explanation: d.explanation || '', status: d.status, error: '', saving: false }
        : { slide_id: s.id, id: null, question_text: '', options: ['', '', '', '', ''], correct_index: 0, explanation: '', status: 'approved', error: '', saving: false };
    },
    async saveDraftEdit(approve = false) {
      const e = this.draftEdit;
      if (!e) return;
      e.saving = true; e.error = '';
      try {
        const d = await api.post('learn.draft_save', {
          material_id: this.material.id, id: e.id, slide_id: e.slide_id,
          question_text: e.question_text, options: e.options, correct_index: Number(e.correct_index), explanation: e.explanation,
          status: approve ? 'approved' : (e.id ? undefined : 'approved'),
        });
        const s = this.material.slides.find(x => x.id === e.slide_id);
        if (s) {
          const i = s.drafts.findIndex(x => x.id === d.id);
          if (i >= 0) s.drafts.splice(i, 1, d); else s.drafts.push(d);
        }
        this.draftEdit = null;
        this.showToast('Soal tersimpan', 'success', '✅');
      } catch (err) { e.error = err.message; }
      finally { if (this.draftEdit) this.draftEdit.saving = false; }
    },
    async deleteDraft(s, d) {
      if (!confirm('Hapus usulan soal ini?')) return;
      try {
        await api.post('learn.draft_delete', { material_id: this.material.id, id: d.id });
        if (d.question_id) d.status = 'rejected';
        else s.drafts = s.drafts.filter(x => x.id !== d.id);
      } catch (e) { this.showToast(e.message, 'error', '❌'); }
    },

    // ---------- Langkah 3: publish & jadikan tugas ----------
    async publish(skipPending = false) {
      const f = this.publishForm;
      f.error = '';
      if (!f.category_id) { f.error = 'Pilih kategori kuis.'; return; }
      f.publishing = true;
      try {
        const r = await api.post('learn.publish', {
          material_id: this.material.id, title: f.title, category_id: Number(f.category_id),
          difficulty: f.difficulty, skip_pending: skipPending ? 1 : 0,
        });
        this.material = r.material;
        this.published = r.quiz;
        this.showToast('Kuis Learn diterbitkan', 'success', '🚀');
        this.openAssignPicker();
      } catch (e) {
        f.error = e.message;
        if (/belum direview/i.test(e.message) && confirm(e.message + '\n\nTerbitkan hanya soal yang sudah disetujui?')) {
          f.publishing = false;
          return this.publish(true);
        }
      } finally { f.publishing = false; }
    },
    async openAssignPicker() {
      this.assignPicker = { classes: [], loading: true, error: '' };
      try {
        const classes = await api.get('class.list', { for_assignment: 1 });
        if (this.assignPicker) this.assignPicker.classes = Array.isArray(classes) ? classes : [];
      } catch (_) {
        if (this.assignPicker) this.assignPicker.error = 'Daftar kelas gagal dimuat.';
      } finally {
        if (this.assignPicker) this.assignPicker.loading = false;
      }
    },
    closeAssignPicker(dialog) {
      dialog?.close?.();
      this.assignPicker = null;
    },
    chooseClassForLearn(cls) {
      const q = this.published;
      if (!q) return;
      const route = '/classroom/' + cls.id;
      // Ditangani loadClassroomDetail(): membuka modal tugas dengan kuis terisi dan mode Learn.
      this.classroom.assignFromContent = {
        route,
        quiz: { id: Number(q.id), title: q.title, question_count: Number(q.question_count || q.total_questions || 0), category_name: q.category_name, _learn: true },
      };
      this.assignPicker = null;
      this.navigate(route);
    },
    tryLearn() {
      if (this.published) this.navigate('/play/' + this.published.id + '?mode=learn');
    },
  };
}
