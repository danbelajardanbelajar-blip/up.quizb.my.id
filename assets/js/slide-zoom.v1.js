// ============================================
// assets/js/slide-zoom.v1.js — Penampil gambar slide dengan zoom & geser (Alpine)
// Pemakaian: <div x-data="slideZoom()"> … <div x-ref="viewport"><img x-ref="img" :style="imgStyle"></div>
// Kontrol: tombol + / − / pas layar / layar penuh, Ctrl+roda mouse, cubit dua jari, seret saat diperbesar,
//          klik ganda untuk memperbesar 2× atau kembali pas layar, tombol keyboard + − 0.
// ============================================

function slideZoom(opts = {}) {
  const MIN = 1, MAX = opts.max || 5, STEP = 0.5;
  return {
    scale: 1, x: 0, y: 0,
    dragging: false,
    isFull: false,
    _pointers: new Map(),
    _pinch: null,
    _drag: null,

    get zoomPercent() { return Math.round(this.scale * 100) + '%'; },
    get canZoomIn() { return this.scale < MAX - 0.001; },
    get canZoomOut() { return this.scale > MIN + 0.001; },
    get imgStyle() {
      return `transform: translate(${this.x}px, ${this.y}px) scale(${this.scale}); transform-origin: 0 0;`
        + (this.dragging || this._pinch ? '' : ' transition: transform 120ms ease-out;')
        + ` cursor: ${this.scale > 1 ? (this.dragging ? 'grabbing' : 'grab') : 'zoom-in'};`;
    },

    _box() { return this.$refs.viewport.getBoundingClientRect(); },

    // Batasi geser agar gambar tidak keluar dari bingkai.
    _clamp() {
      const box = this._box();
      const img = this.$refs.img;
      const w = img.offsetWidth * this.scale, h = img.offsetHeight * this.scale;
      const baseX = img.offsetLeft, baseY = img.offsetTop;
      const minX = Math.min(0, box.width - w - baseX), maxX = Math.max(0, -baseX);
      const minY = Math.min(0, box.height - h - baseY), maxY = Math.max(0, -baseY);
      if (w <= box.width) this.x = (box.width - w) / 2 - baseX; else this.x = Math.min(maxX, Math.max(minX, this.x));
      if (h <= box.height) this.y = (box.height - h) / 2 - baseY; else this.y = Math.min(maxY, Math.max(minY, this.y));
    },

    // Zoom ke skala baru dengan titik (cx, cy) relatif bingkai tetap di tempat.
    zoomTo(next, cx = null, cy = null) {
      const box = this._box();
      const img = this.$refs.img;
      next = Math.min(MAX, Math.max(MIN, next));
      if (cx === null) { cx = box.width / 2; cy = box.height / 2; }
      const px = (cx - img.offsetLeft - this.x) / this.scale;
      const py = (cy - img.offsetTop - this.y) / this.scale;
      this.scale = next;
      this.x = cx - img.offsetLeft - px * next;
      this.y = cy - img.offsetTop - py * next;
      if (next === MIN) { this.x = 0; this.y = 0; }
      this._clamp();
    },
    zoomIn() { this.zoomTo(this.scale + STEP); },
    zoomOut() { this.zoomTo(this.scale - STEP); },
    reset() { this.scale = 1; this.x = 0; this.y = 0; },

    onWheel(e) {
      if (!(e.ctrlKey || e.metaKey) && this.scale === 1) return; // biarkan halaman tetap bisa digulir
      e.preventDefault();
      const box = this._box();
      this.zoomTo(this.scale * (e.deltaY < 0 ? 1.15 : 1 / 1.15), e.clientX - box.left, e.clientY - box.top);
    },
    onDblClick(e) {
      const box = this._box();
      if (this.scale > 1) this.reset(); else this.zoomTo(2, e.clientX - box.left, e.clientY - box.top);
    },
    onKey(e) {
      if (e.key === '+' || e.key === '=') { e.preventDefault(); this.zoomIn(); }
      else if (e.key === '-') { e.preventDefault(); this.zoomOut(); }
      else if (e.key === '0') { e.preventDefault(); this.reset(); }
    },

    onPointerDown(e) {
      this._pointers.set(e.pointerId, { x: e.clientX, y: e.clientY });
      e.currentTarget.setPointerCapture?.(e.pointerId);
      if (this._pointers.size === 2) {
        const [a, b] = [...this._pointers.values()];
        const box = this._box();
        this._pinch = { dist: Math.hypot(a.x - b.x, a.y - b.y), scale: this.scale, cx: (a.x + b.x) / 2 - box.left, cy: (a.y + b.y) / 2 - box.top };
        this._drag = null; this.dragging = false;
      } else if (this.scale > 1) {
        this._drag = { x: e.clientX - this.x, y: e.clientY - this.y };
        this.dragging = true;
      }
    },
    onPointerMove(e) {
      if (!this._pointers.has(e.pointerId)) return;
      this._pointers.set(e.pointerId, { x: e.clientX, y: e.clientY });
      if (this._pinch && this._pointers.size >= 2) {
        e.preventDefault();
        const [a, b] = [...this._pointers.values()];
        this.zoomTo(this._pinch.scale * Math.hypot(a.x - b.x, a.y - b.y) / Math.max(1, this._pinch.dist), this._pinch.cx, this._pinch.cy);
      } else if (this._drag) {
        e.preventDefault();
        this.x = e.clientX - this._drag.x;
        this.y = e.clientY - this._drag.y;
        this._clamp();
      }
    },
    onPointerUp(e) {
      this._pointers.delete(e.pointerId);
      if (this._pointers.size < 2) this._pinch = null;
      if (!this._pointers.size) { this._drag = null; this.dragging = false; }
    },

    toggleFull() {
      const el = this.$root;
      const fsEl = document.fullscreenElement || document.webkitFullscreenElement;
      if (fsEl === el) (document.exitFullscreen || document.webkitExitFullscreen).call(document);
      else (el.requestFullscreen || el.webkitRequestFullscreen)?.call(el)?.catch?.(() => {});
    },
    // Dipanggil dari @fullscreenchange.document / @resize.window pada elemen penampil (tanpa listener global yang bocor).
    syncFull() {
      this.isFull = (document.fullscreenElement || document.webkitFullscreenElement) === this.$root;
      this.$nextTick(() => this.reset());
    },
  };
}
