// ============================================
// assets/js/app.js — Main Alpine.js App
// v2.1: Fix auth mapping, classroom state, quiz search
// ============================================

function QuizBApp() {
  return {
    // ---- State ----
    currentRoute: '/',
    routeParams: [],
    user: null,
    _userLoaded: false, // Flag: true setelah loadUser() selesai — guard route tidak boleh aktif sebelum ini
    themeMode: store.get('themeMode', 'system'),
    darkMode: store.get('darkMode', false),
    colorTheme: store.get('colorTheme', 'emerald'),
    colorThemes: [
      { id: 'emerald', name: 'Emerald',      desc: 'Hijau Zamrud (Default)', preview: '#10b981' },
      { id: 'indigo',  name: 'Indigo',       desc: 'Modern & Ikonik',        preview: '#6366f1' },
      { id: 'blue',    name: 'Ocean Blue',   desc: 'Biru Samudra Bersih',    preview: '#3b82f6' },
      { id: 'rose',    name: 'Rose Red',     desc: 'Merah Delima Dinamis',   preview: '#f43f5e' },
      { id: 'amber',   name: 'Warm Amber',   desc: 'Emas Senja Hangat',      preview: '#f59e0b' },
      { id: 'violet',  name: 'Royal Violet', desc: 'Ungu Elegan & Mewah',    preview: '#8b5cf6' },
      { id: 'cyan',    name: 'Cyan Glow',    desc: 'Toska Cerah Modern',     preview: '#06b6d4' }
    ],
    mobileMenu: false,
    mobileSearch: false,
    search: { q: '', results: [], loading: false, total: 0 },
    pageTransition: { show: false }, // legacy — progress bar used instead
    pageTitle: 'QuizB — Platform Kuis Modern',
    toast: { show: false, message: '', type: 'success', icon: '✅' },
    _toastTimer: null,
    _privateGeneration: 0,
    _notifListRequest: 0,
    _notifCountsRequest: 0,

    // Nav items — dinamis di getter, tapi definisikan base dulu
    get navItems() {
      const base = [
        { href: this.user ? '/dashboard' : '/', label: '🏠  Beranda' },
        { href: '/activity',                    label: '📈  Aktivitas' },
      ];
      if (this.user) {
        base.push({ href: '/classroom', label: '🎓  Kelas' });
        const badge = this.challenge.pendingCount > 0 ? ' (' + this.challenge.pendingCount + ')' : '';
        base.push({ href: '/challenges', label: '⚔️  Tantangan' + badge });
        const tBadge = (this.tournament && this.tournament.pendingCount > 0) ? ' (' + this.tournament.pendingCount + ')' : '';
        base.push({ href: '/tournaments', label: '🏆  Turnamen' + tBadge });
        base.push({ href: '/settings', label: '⚙️  Pengaturan' });
        if (['admin', 'pengajar'].includes(this.user.role)) {
          base.push({ 
            href: '/admin', 
            label: '👑 Admin/Pengajar',
            children: (this.user.role === 'admin') ? [
                { href: '/admin/stats', label: '📊 Statistik' },
              { href: '/admin/content', label: '📁 Konten' },
              { href: '/admin/learn', label: '🎓 Learn' },
              { href: '/admin/users', label: '👥 Pengguna' },
              { href: '/admin/review', label: '🔍 Review Soal' },
              { href: '/admin/analysis', label: '📈 Analisis Soal' },
              { href: '/admin/activity-track', label: '🖱️ Klik & Page Track' }
            ] : [
                { href: '/admin/content', label: '📁 Konten' },
                { href: '/admin/learn', label: '🎓 Learn' }
              ]
          });
        }
      }
      return base;
    },

    // ---- Page Data ----
    home:        { featured: [], categories: [], groups: [], loading: true, stats: { total_questions: 0, total_quizzes: 0, total_categories: 0, total_users: 0 } },
    discovery: { quizzes: [], loading: true },
    get discoveryQuizzes() {
      return this.discovery.quizzes.length ? this.discovery.quizzes : this.home.featured.slice(0, 6);
    },
    categories:  { list: [], loading: true },
    quizzes:     { list: [], loading: true, total: 0, page: 1, categoryId: 0, search: '', difficulty: '' },
    quizDetail:  { quiz: null, loading: true },
    leaderboard: { list: [], loading: true },
    activity:       { list: [], loading: true, total: 0, page: 1, loadingMore: false },
    publicHistory:  { list: [], loading: true, loadingMore: false, total: 0, page: 1, limit: 50,
                      filterType: '', filterId: null, filterLabel: '' },
    dashboard:   { stats: null, userInfo: null, recent: [], loading: true, assignments: [], assignmentsRole: '', assignmentsLoading: false },
    // Modal: attempts for an assignment (student)
    dashboardAttemptModal: { show: false, loading: false, attempts: [], assignment: null, error: '' },
    history:     { list: [], loading: true, total: 0, page: 1 },
    result:      { data: null, loading: true, assignId: null, assignSubmitted: false, assignSubmitting: false, assignError: '', challengeId: null, challengeData: null, mode: null, pollInterval: null },

    // ---- Classroom State ----
    classroom: {
      list:         [],
      loading:      true,
      detail:       null,
      detailLoading: true,
      detailRequest: 0,
      exportingPdf:  false,
      joinModal:    { show: false },
      createModal:  { show: false },
      joinCode:     '',
      joinError:    '',
      joinLoading:  false,
      createForm:   { name: '', description: '' },
      createError:  '',
      createLoading: false,
      // Edit class modal
      editModal:    { show: false },
      editForm:     { id: null, name: '', description: '', is_active: 1 },
      editError:    '',
      editLoading:  false,
      // Delete class modal
      deleteModal:  { show: false, cls: null, loading: false, error: '' },
      // Leave class modal (pelajar)
      leaveModal:   { show: false, loading: false, error: '' },
      // Detail page state
      members:        [],
      assignments:    [],
      teacherQuizzes: [],
      activeTab:      'assignments',
      isTeacher:      false,
      // Create assignment modal
      assignModal: { show: false, editId: null, prefilledQuiz: null },
      assignFromContent: null,
      assignForm:  { title: '', quiz_ids: [], mode: 'bebas', deadline: '', max_questions: '', shuffle_questions: null, shuffle_options: null, timer_per_question: '', duration_minutes: '', require_full_score: false, passing_score: '', require_camera: false, face_check_interval: 5 },
      assignError: '',
      assignLoading: false,
      assignQuizDropdownOpen: false,
      // Quiz list for assignment dropdown
      quizListForAssign: [],
      quizListLoading: false,
    },

    // Assignment monitor state
    assignmentView: {
      loading: false,
      assignment: null,
      results:  null,
      monitor:  null,
      monitorInterval: null,
      studentHistory: null,

      sort: { key: 'rank', dir: 'asc' }
    },

    // Admin state
    admin: {
      tab: 'content',
      stats: null,
      liveChallenges: { live: [], history: [], loading: false, interval: null },
      quizzes: [], quizzesTotal: 0, quizzesPage: 1, quizzesSearch: '', quizzesView: 'list',
      users:   [],   usersTotal: 0,   usersPage: 1,   usersSearch: '',
      categories: [],
      questions: [], questionsQuizId: null, questionsQuizTitle: '',
      questionsAll: [], questionsTotal: 0, questionsPage: 1, questionsSearch: '', questionsQuizFilter: 0,
      // Daftar quiz khusus untuk dropdown di tab Soal — agar tidak menimpa
      // pagination admin.quizzes pada tab Quiz.
      quizPicker: [],
      contentQuizzes: [], contentQuizCount: 0, contentSearch: '', contentCategoryFilter: null,
      contentOpenGroups: [], contentPage: 1, contentPageSize: 20, contentListRequest: 0,
      contentListLoading: false, contentListError: '', contentStructureLoading: false,
      contentStructureError: '', contentStructureRequest: 0,
      contentQuestionsLoading: false, contentQuestionsError: '', questionListRequest: 0,
      copyDestination: { open: false, search: '', page: 1, total: 0, quizzes: [], loading: false, error: '', request: 0 },
      contentSelectedQuiz: null,
      assignmentClassPicker: null,
      groups: [],
      allCategories: [],
      questionsSourceTab: 'quizzes',
      groupAssign: { show: false, group: null, selected: [] },
      // Review Soal
      review: { data: [], expandedId: null, attempts: {}, search: '', page: 1, perPage: 15 },
      // Analisis Soal
      analysis: [],
      analysisQuizId: '',
      // User history modal
      userHistory: { show: false, user: null, allAttempts: [], page: 1, perPage: 15, loading: false, sort: { key: '', dir: 'asc' }, exporting: false },
      // User activity log modal
      userActivity: {
        show: false, tab: 'activities', user: null,
        logs: [],
        summary: { total_all: 0, page_views: 0, menu_clicks: 0, button_clicks: 0, last_activity_at: null },
        page: 1, perPage: 30, total: 0, totalPages: 1,
        eventType: 'all', search: '', loading: false,
      },
      // Global Click & Page Track page
      activityTrack: {
        logs: [],
        summary: { total_all: 0, page_views: 0, menu_clicks: 0, button_clicks: 0, unique_users: 0, today_count: 0 },
        topPages: [],
        topClicks: [],
        page: 1, perPage: 30, total: 0, totalPages: 1,
        eventType: 'all', userType: 'all', search: '', date: '', route: '', loading: false,
      },

      // Sort state per tab (client-side sort current page)
      sort: {
        quizzes:    { key: '', dir: 'asc' },
        users:      { key: '', dir: 'asc' },
        categories: { key: '', dir: 'asc' },
        review:     { key: 'total_plays', dir: 'desc' },
        questions:  { key: '', dir: 'asc' },
        analysis:   { key: 'wrong_count', dir: 'desc' },
      },
      loading: false,
      modal: { show: false, type: '', data: {} },
      form: {},
      formError: '',
      importFile: {
        show: false, loading: false, step: 1,
        questions: [], quizId: null,
      },
      importQuizb: {
        show: false, loading: false,
        themes: [], selectedThemeId: null,
        subthemes: [], selectedSubthemeId: null,
        titles: [], selectedTitleId: null, selectedTitleName: '',
        questions: [], selectedIds: [],
        quizId: null,
      },
    },

    // Auth forms
    loginForm:    { email: '', password: '', loading: false, error: '' },
    registerForm: { name: '', email: '', password: '', password_confirm: '', loading: false, error: '' },
    googleSetupForm: { googleName: '', customName: '', loading: false, error: '' },

    // Settings
    settings: { limit: 10, shuffleQuestions: true, shuffleOptions: true, loading: false, saving: false, error: '', success: '' },

    // Challenge
    challenge: {
      incoming: [], received: [], outgoing: [], loading: false, pendingCount: 0,
      pollInterval: null,
      invite: null, inviteBusy: false, inviteError: '', inviteSeen: [], inviteUserId: null,
    },

    // Tournament
    tournament: {
      activeTab: 'active',
      active: [],
      incoming: [],
      myTournaments: [],
      history: [],
      loading: false,
      pendingCount: 0,
      pollInterval: null,
      detail: null,
      detailLoading: false,
      detailInterval: null,
      invite: null,
      inviteBusy: false,
      inviteError: '',
      inviteSeen: [],
      inviteUserId: null,
      quizOptions: [],
      createModal: {
        show: false,
        error: '',
        title: '',
        description: '',
        quizId: 0,
        searchQ: '',
        searching: false,
        searchResults: [],
        selectedUsers: [],
        submitting: false,
      },
    },

    // Notifications
    notif: {
      unreadCount: 0,
      list: [],
      total: 0,
      page: 1,
      show: false,
      loading: false, error: '', busy: false, readingIds: [], pollInterval: null, revision: 0, trigger: null,
    },

    // Messages
    msgs: {
      unreadCount: 0,
      threads: [],
      activeThread: null,
      chat: [],
      chatTotal: 0,
      chatPage: 1,
      input: '',
      sending: false,
      loading: false,
      chatLoading: false,
      pollInterval: null,
      newChat: { show: false, q: '', results: [], loading: false },
    },

    // ---- Lifecycle ----
    async init() {
      try {
        // Initialize Theme System (Light/Dark/System + Color Palette)
        this.initTheme();

        // Save the original intended hash BEFORE any redirect may change it.
        const initialHash = window.location.hash || '#/';

        // Daftarkan hashchange listener SEBELUM handle route pertama kali
        window.addEventListener('hashchange', () => this.handleRoute(window.location.hash));

        // Search events
        window.addEventListener('search', (e) => this.onSearch(e.detail.q));

        // Handle route awal — _userLoaded masih false, jadi guard TIDAK aktif.
        // Hanya load data halaman yang dijalankan, tanpa redirect paksa ke /login.
        this.handleRoute(initialHash);

        // Load current user
        await this.loadUser();

        // Tandai bahwa user sudah selesai di-load — guard boleh aktif mulai sekarang
        this._userLoaded = true;

        // Sync settings state dengan data user
        if (this.user) {
          this.settings.limit            = this.user.quiz_questions_limit || 10;
          this.settings.shuffleQuestions = this.user.shuffle_questions    ?? true;
          this.settings.shuffleOptions   = this.user.shuffle_options      ?? true;
        }

        // Start challenge + notification polling for logged-in users
        if (this.user) {
          this.startChallengePolling();
          this.startTournamentPolling();
          this.pollCounts();
        }
        // Track semua lalu lintas (login non-admin maupun pengunjung tamu)
        if (this.user?.role !== 'admin') {
          this.initActivityTracker();
          this.trackPageView(this.currentRoute);
        }

        // —— Flash message dari PHP session (verify-email.php redirect) ——
        if (window._phpFlash?.msg) {
          const iconMap = { success: '✅', error: '❌', warning: '⚠️', info: 'ℹ️' };
          this.showToast(
            window._phpFlash.msg,
            window._phpFlash.type || 'success',
            iconMap[window._phpFlash.type] || '✅'
          );
          window._phpFlash = null;
        }

        // Re-check semua guard setelah user selesai di-load.
        // _guardRoute akan menangani:
        //   - user BELUM login → akses protected route → redirect /login
        //   - user SUDAH login → akses /login atau /register → redirect /dashboard
        if (this.currentRoute === '/dashboard' && this.user && this.finishContentLogin()) return;
        this._guardRoute(this.currentRoute);
        if (this.currentRoute === '/admin/content' && window.location.hash === initialHash && ['admin', 'pengajar'].includes(this.user?.role)) {
          this.loadAdminTab('content');
        }
      } catch (e) {
        console.error('App init failed', e);
        this.showToast('Terjadi kesalahan saat memuat aplikasi', 'error', '❌');
      } finally {
        this.hidePageLoader();
      }
    },

    hidePageLoader() {
      const loader = document.getElementById('page-loader');
      if (!loader) return;
      loader.classList.add('hidden');
      setTimeout(() => {
        if (loader.parentNode) loader.parentNode.removeChild(loader);
      }, 300);
    },

    // Lightweight guard re-check (used after async loadUser).
    _guardRoute(route) {
      const protected_routes = ['/dashboard', '/history', '/classroom', '/profile', '/settings', '/challenges', '/messages', '/tournaments', '/tournament'];
      const admin_routes     = ['/admin'];
      const auth_only_routes = ['/login', '/register']; // halaman yang tidak boleh diakses user yg sudah login

      // User sudah login → jangan ke halaman login / register
      if (this.user && auth_only_routes.some(r => route.startsWith(r))) {
        return this.navigate('/dashboard');
      }

          // User belum onboard -> paksa ke onboarding (kecuali sedang di google-setup)
          if (this.user && this.user.role !== 'admin' && !this.user.has_onboarded && !['/onboarding', '/google-setup'].includes(route) && !auth_only_routes.some(r => route.startsWith(r))) {
            return this.navigate('/onboarding');
          }

      if (route === '/onboarding' && !this.user) return this.navigate('/login');
      if (protected_routes.some(r => route.startsWith(r)) && !this.user) {
        this.showToast('Silakan login untuk mengakses halaman ini', 'warning', '⚠️');
        return this.navigate('/login');
      }
      if (route === '/admin/content' && !this.user) return this.redirectToContentLogin();
      if (admin_routes.some(r => route.startsWith(r)) && !['admin', 'pengajar'].includes(this.user?.role)) {
        this.showToast('Akses ditolak', 'error', '⛔');
        return this.navigate('/');
      }
    },

    redirectToContentLogin() {
      try { sessionStorage.setItem('quizb_return_to_content', '1'); } catch (_) {}
      this.showToast('Masuk untuk mengelola konten', 'info', 'ℹ️');
      this.navigate('/login');
    },

    finishContentLogin() {
      let pending = false;
      try {
        pending = sessionStorage.getItem('quizb_return_to_content') === '1';
        sessionStorage.removeItem('quizb_return_to_content');
      } catch (_) {}
      if (!pending) return false;
      if (!['admin', 'pengajar'].includes(this.user?.role)) {
        this.showToast('Halaman Konten hanya tersedia untuk admin dan pengajar', 'warning', '⚠️');
        return false;
      }
      this.navigate('/admin/content');
      return true;
    },

    // ---- Router ----
    handleRoute(hash) {
      // Strip query string from hash for routing (e.g. #/play/5?assign=3 → /play/5)
      const hashClean = hash.replace(/^#/, '').split('?')[0] || '/';
      const path = hashClean;
      const segments = path.split('/').filter(Boolean);
      const base = segments[0] || '';
      const rest = segments.slice(1);

      const routeMap = {
        '':            '/',
        'categories':  '/categories',
        'quizzes':     '/quizzes',
        'quiz':        '/quiz/'        + (rest[0] || ''),
        'play':        '/play/'        + (rest[0] || ''),
        'result':      '/result/'      + (rest[0] || ''),
        'leaderboard': '/leaderboard',
        'dashboard':   '/dashboard',
        'history':     '/history',
        'profile':     '/profile',
        'settings':    '/settings',
        'login':       '/login',
        'register':    '/register',
        'google-setup': '/google-setup',
        'admin':       rest[0] ? '/admin/' + rest[0] : '/admin',
        'classroom':   rest[0] ? '/classroom/' + rest[0] : '/classroom',
        'challenges':      '/challenges',
        'tournaments':     '/tournaments',
        'tournament':      /^\d+$/.test(rest[0] || '') ? '/tournament/' + rest[0] : '/tournaments',
        'activity':        '/activity',
        'public-history':  '/public-history',
        'assignment':  rest[0] ? '/assignment/' + rest.join('/') : '/assignment',
        'onboarding':  '/onboarding',
        'email-sent':  '/email-sent',
        'verify-error':'/verify-error',
        'messages':    '/messages',
        'search':      '/search',
        'about':       '/about',
        'privacy':     '/privacy',
      };

      const route = routeMap[base] || (path === '/' ? '/' : '/404');
      if (this.currentRoute === '/admin/content' && route !== '/admin/content') this.leaveContentQuiz();
      if (this.currentRoute.startsWith('/classroom/') && this.currentRoute !== route) this.classroom.assignModal.show = false;
      if (this.classroom.assignFromContent?.route !== route) this.classroom.assignFromContent = null;
      this.currentRoute = route;
      this.routeParams  = rest;
      window.scrollTo({ top: 0, behavior: 'smooth' });
      this.trackPageView(route);
      this.onRouteChange(route, rest);
    },

    navigate(path) {
      // Thin progress bar — no backdrop-blur, no GPU lag
      const bar = document.getElementById('nav-progress');
      if (bar) {
        bar.style.transition = 'none';
        bar.style.width = '0%';
        bar.style.opacity = '1';
        requestAnimationFrame(() => {
          bar.style.transition = 'width 0.25s cubic-bezier(0.4,0,0.2,1)';
          bar.style.width = '75%';
        });
      }
      window.location.hash = '#' + path;
    },

    _finishProgress() {
      const bar = document.getElementById('nav-progress');
      if (!bar) return;
      bar.style.transition = 'width 0.1s ease-out';
      bar.style.width = '100%';
      setTimeout(() => {
        bar.style.transition = 'opacity 0.15s ease-in';
        bar.style.opacity = '0';
        setTimeout(() => { bar.style.width = '0%'; }, 160);
      }, 110);
    },

    onRouteChange(route, params) {
      // Cek apakah ada pending toast (misal dari redirect penolakan izin kamera)
      try {
        const pendingToast = sessionStorage.getItem('quizb_pending_toast');
        if (pendingToast) {
          sessionStorage.removeItem('quizb_pending_toast');
          const t = JSON.parse(pendingToast);
          setTimeout(() => {
            this.showToast(t.msg || t.message, t.type || 'warning', t.icon || '📷');
          }, 300);
        }
      } catch (_) {}

      // Guard protected routes — hanya aktif setelah _userLoaded = true
      // Sebelum user selesai di-load, skip semua guard agar tidak ada redirect paksa
      if (this._userLoaded) {
        const protected_routes = ['/dashboard', '/history', '/classroom', '/profile', '/settings', '/challenges', '/messages', '/tournaments', '/tournament'];
        const admin_routes     = ['/admin'];
        const auth_only_routes = ['/login', '/register'];

        // User sudah login → jangan ke halaman login / register
        if (this.user && auth_only_routes.some(r => route.startsWith(r))) {
          return this.navigate('/dashboard');
        }

          // User belum onboard -> paksa ke onboarding (kecuali sedang di google-setup)
          if (this.user && this.user.role !== 'admin' && !this.user.has_onboarded && !['/onboarding', '/google-setup'].includes(route) && !auth_only_routes.some(r => route.startsWith(r))) {
            return this.navigate('/onboarding');
          }

        if (route === '/onboarding' && !this.user) return this.navigate('/login');
        if (protected_routes.some(r => route.startsWith(r)) && !this.user) {
          this.showToast('Silakan login untuk mengakses halaman ini', 'warning', '⚠️');
          return this.navigate('/login');
        }
        if (route === '/admin/content' && !this.user) return this.redirectToContentLogin();
        if (admin_routes.some(r => route.startsWith(r)) && !['admin', 'pengajar'].includes(this.user?.role)) {
          this.showToast('Akses ditolak', 'error', '⛔');
          return this.navigate('/');
        }
      }
      // Load data per route
      if (route === '/')                   this.loadHome();
      if (route === '/categories')         this.loadCategories();
      if (route === '/quizzes')            this.loadQuizzes();
      if (route.startsWith('/quiz/'))      this.loadQuizDetail(params[0]);
      if (route.startsWith('/play/'))      { this._finishProgress(); return; } // Quiz engine handles its own load via x-init
      if (route === '/leaderboard')        this.loadLeaderboard();
      if (route === '/dashboard')          this.loadDashboard();
      if (route === '/history')            this.loadHistory();
      if (route === '/profile')            this.loadDashboard(); // reuse dashboard stats
      if (route === '/settings')           this.loadSettings();
      if (route === '/google-setup')       this.loadGoogleSetup();
      if (route.startsWith('/result/'))    this.loadResult(params[0]);
      if (route.startsWith('/admin')) {
        const tab = route.split('/')[2] || 'stats';
        if (route === '/admin') {
          setTimeout(() => this.navigate(this.user?.role === 'admin' ? '/admin/stats' : '/admin/content'), 0);
          return;
        }
        if (tab !== 'content' || this._userLoaded) this.loadAdminTab(tab);
      }
      if (route === '/classroom')          this.loadClassroom();
      if (route.startsWith('/classroom/') && params[0]) this.loadClassroomDetail(params[0]);
      if (route === '/challenges') {
          this.loadChallenges();
          if (!this.challenge.fastPollInterval) {
             this.challenge.fastPollInterval = setInterval(() => {
                 if (this.currentRoute === '/challenges' && this.challenge.outgoing.some(c => c.status === 'pending')) {
                     this.loadChallenges(true); // true = silent fetch
                 }
             }, 3000);
          }
      } else {
          if (this.challenge.fastPollInterval) {
              clearInterval(this.challenge.fastPollInterval);
              this.challenge.fastPollInterval = null;
          }
      }
      if (route === '/tournaments') {
        this.loadTournaments();
      }
      if (route.startsWith('/tournament/') && /^\d+$/.test(params[0] || '')) {
        this.loadTournamentDetail(params[0]);
      }
      if (!route.startsWith('/tournament/')) {
        if (this.tournament.detailInterval) {
          clearInterval(this.tournament.detailInterval);
          this.tournament.detailInterval = null;
        }
      }
      if (route === '/activity')            this.loadActivity();
      if (route === '/public-history')     this.loadPublicHistory();
      if (!this.currentRoute.includes('/monitor') && this.assignmentView && this.assignmentView.monitorInterval) {
        clearInterval(this.assignmentView.monitorInterval);
        this.assignmentView.monitorInterval = null;
      }
      if (/^\/assignment\/\d+\/results$/.test(route)) this.loadAssignmentResults(params[0]);
      if (/^\/assignment\/\d+\/history\/\d+$/.test(route)) this.loadAssignmentStudentHistory(params[0], params[2]);
      if (/^\/assignment\/\d+\/monitor$/.test(route)) this.loadAssignmentMonitor(params[0]);
      if (route === '/messages') {
        this.openMessageRoute();
      } else {
        // Saat meninggalkan halaman pesan, hentikan polling
        if (this.msgs.pollInterval) this.clearMsgPoll();
      }
      if (!route.startsWith('/result/')) {
        if (this.result && this.result.pollInterval) {
          clearInterval(this.result.pollInterval);
          this.result.pollInterval = null;
        }
      }
      if (route === '/search') {
        if (this.search.q.trim().length >= 2) this.loadSearch(this.search.q);
        else this.search.results = [];
      }

      // Complete progress bar
      this._finishProgress();
    },

    // ---- Auth ----
    async loadUser() {
      try {
        const data = await api.get('auth.me');
        // API me returns flat user object with csrf field
        this.user = data ? {
          id:                   data.id,
          name:                 data.name,
          email:                data.email,
          role:                 data.role,
          has_onboarded:        data.has_onboarded,
          is_impersonating:     data.is_impersonating || false,
          quiz_questions_limit: data.quiz_questions_limit || 10,
          shuffle_questions:    data.shuffle_questions    ?? true,
          shuffle_options:      data.shuffle_options      ?? true,
        } : null;
        window._quizbUser = this.user;
        // Sync settings state
        if (this.user) {
          this.settings.limit            = this.user.quiz_questions_limit;
          this.settings.shuffleQuestions = this.user.shuffle_questions;
          this.settings.shuffleOptions   = this.user.shuffle_options;
        }
        // Simpan CSRF token dari respons auth.me agar POST langsung valid
        if (data?.csrf) api.setToken(data.csrf);
      } catch {
        this.user = null;
      }
    },

    async stopImpersonating() {
      try {
        await api.post('auth.stop_impersonating');
        window.location.reload();
      } catch (e) {
        this.showToast(e.message, 'error');
      }
    },

    async login() {
      const f = this.loginForm;
      if (!f.email || !f.password) { f.error = 'Email dan password wajib diisi'; return; }
      f.loading = true; f.error = '';
      try {
        // API auth.login returns flat: { id, name, email, role, csrf_token }
        const data = await api.post('auth.login', { email: f.email, password: f.password });
        this.resetPrivateSession();
        this.user = { id: data.id, name: data.name, email: data.email, role: data.role, has_onboarded: data.has_onboarded };
        window._quizbUser = this.user;
        api._csrfToken = data.csrf_token || null;
        this.startChallengePolling();
        this.startTournamentPolling();
        this.pollCounts();
        this.showToast(`Selamat datang, ${this.user.name}!`, 'success', '👋');
        if (!this.finishContentLogin()) this.navigate('/dashboard');
      } catch (e) {
        f.error = e.message;
      } finally {
        f.loading = false;
      }
    },

    async register() {
      const f = this.registerForm;
      if (!f.name || !f.email || !f.password) { f.error = 'Semua field wajib diisi'; return; }
      if (f.password !== f.password_confirm)   { f.error = 'Password tidak cocok'; return; }
      if (f.password.length < 6)               { f.error = 'Password minimal 6 karakter'; return; }
      f.loading = true; f.error = '';
      try {
        const data = await api.post('auth.register', { name: f.name, email: f.email, password: f.password });
        // Tidak ada auto-login — user harus verifikasi email dulu
        if (data.email_sent) {
          window.emailSentPage = { email: data.email || f.email };
          this.showToast('Cek email kamu untuk link konfirmasi 📧', 'success', '📧');
          this.navigate('/email-sent');
          // Reset form
          f.name = ''; f.email = ''; f.password = ''; f.password_confirm = '';
        }
      } catch (e) {
        f.error = e.message;
      } finally {
        f.loading = false;
      }
    },

    loginWithGoogle() {
      window.location.href = '/api/auth/google?mode=login';
    },

    registerWithGoogle() {
      window.location.href = '/api/auth/google?mode=register';
    },

    async setGoogleName() {
      const f = this.googleSetupForm;
      const name = f.customName.trim();
      if (!name) { f.error = 'Nama wajib diisi'; return; }
      f.loading = true; f.error = '';
      try {
        await api.post('auth.update_profile', { name });
        this.user.name = name;
        this.showToast('Nama berhasil disimpan!', 'success', '✅');
        this.navigate('/onboarding');
      } catch (e) {
        f.error = e.message;
      } finally {
        f.loading = false;
      }
    },

    async logout() {
      try { await api.post('auth.logout'); } catch (e) { this.showToast('Logout gagal. Silakan coba lagi.', 'error'); return; }
      this.resetPrivateSession();
      this.user = null;
      window._quizbUser = null;
      clearInterval(this.challenge.pollInterval);
      this.challenge.pollInterval = null;
      this.challenge.invite = null;
      this.challenge.incoming = [];
      this.challenge.pendingCount = 0;
      clearInterval(this.tournament.pollInterval);
      if (this.tournament.detailInterval) clearInterval(this.tournament.detailInterval);
      this.tournament.pollInterval = null;
      this.tournament.detailInterval = null;
      this.tournament.invite = null;
      this.tournament.incoming = [];
      this.tournament.pendingCount = 0;
      api._csrfToken = null;
      this.showToast('Sampai jumpa!', 'info', '👋');
      this.navigate('/');
    },

    // ---- Page Loaders ----
    async loadHome() {
      this.loadRecentlyPlayed();
      this.home.loading = true;
      try {
        const [cats, quizData, stats, groups] = await Promise.all([
          api.get('category.list'),
          api.getFull('quiz.list', { limit: 6 }),
          api.get('quiz.stats'),
          api.get('category_group.list'),
        ]);
        this.home.categories = Array.isArray(cats)    ? cats    : [];
        this.home.featured   = Array.isArray(quizData.data) ? quizData.data : [];
        this.home.stats      = stats  || {};
        this.home.groups     = Array.isArray(groups)  ? groups  : [];
      } catch (e) {
        this.showToast(e.message, 'error', '❌');
      } finally {
        this.home.loading = false;
      }
    },

    async loadCategories() {
      this.categories.loading = true;
      try {
        this.categories.list = await api.get('category.list');
      } catch (e) {
        this.showToast(e.message, 'error', '❌');
      } finally {
        this.categories.loading = false;
      }
    },

    async loadQuizzes(reset = false) {
      if (reset) { this.quizzes.page = 1; this.quizzes.list = []; }
      this.quizzes.loading = true;

      // Pastikan dropdown kategori terisi meskipun user langsung membuka /quizzes
      // (tanpa lewat homepage). Kalau home.categories belum dimuat, fetch sekali.
      if (!this.home.categories || this.home.categories.length === 0) {
        try {
          const cats = await api.get('category.list');
          this.home.categories = Array.isArray(cats) ? cats : [];
        } catch (_) { /* non-fatal */ }
      }

      try {
        const params = {
          page: this.quizzes.page,
          limit: 12,
          ...(this.quizzes.categoryId                   ? { category:   this.quizzes.categoryId }   : {}),
          ...(this.quizzes.search                       ? { search:     this.quizzes.search }         : {}),
          ...(this.quizzes.difficulty                   ? { difficulty: this.quizzes.difficulty }     : {}),
        };
        const resp = await api.getFull('quiz.list', params);
        this.quizzes.list  = Array.isArray(resp.data) ? resp.data : [];
        this.quizzes.total = resp.meta?.total || 0;
      } catch (e) {
        this.showToast(e.message, 'error', '❌');
      } finally {
        this.quizzes.loading = false;
      }
    },

    async loadQuizDetail(id) {
      this.quizDetail.loading = true; this.quizDetail.quiz = null;
      try {
        const qs = window.location.hash.split('?')[1] || '';
        const assignId = new URLSearchParams(qs).get('assign');
        const params = { id };
        if (assignId) params.assignment_id = assignId;
        const quiz = await api.get('quiz.get', params);
        this.quizDetail.quiz = quiz;
        this.pageTitle = (quiz?.title || 'Quiz') + ' — QuizB';
      } catch (e) {
        this.showToast(e.message, 'error', '❌');
      } finally {
        this.quizDetail.loading = false;
      }
    },

    async loadLeaderboard() {
      this.leaderboard.loading = true;
      try {
        const resp = await api.getFull('leaderboard.global', { limit: 50 });
        this.leaderboard.list = Array.isArray(resp.data) ? resp.data : [];
      } catch (e) {
        this.showToast(e.message, 'error', '❌');
      } finally {
        this.leaderboard.loading = false;
      }
    },

    async loadActivity(reset = false) {
      if (reset) { this.activity.page = 1; this.activity.list = []; }
      this.activity.loading = true;
      try {
        const resp = await api.getFull('activity.feed', { page: 1, limit: 20 });
        this.activity.list  = Array.isArray(resp.data) ? resp.data : [];
        this.activity.total = resp.meta?.total || 0;
        this.activity.page  = 1;
      } catch (e) {
        this.showToast(e.message, 'error', '❌');
      } finally {
        this.activity.loading = false;
      }
    },

    async loadMoreActivity() {
      if (this.activity.loadingMore) return;
      this.activity.loadingMore = true;
      try {
        const nextPage = this.activity.page + 1;
        const resp = await api.getFull('activity.feed', { page: nextPage, limit: 20 });
        const more = Array.isArray(resp.data) ? resp.data : [];
        this.activity.list  = [...this.activity.list, ...more];
        this.activity.total = resp.meta?.total || this.activity.total;
        this.activity.page  = nextPage;
      } catch (e) {
        this.showToast(e.message, 'error', '❌');
      } finally {
        this.activity.loadingMore = false;
      }
    },

    // Shortcut: set filter lalu navigate ke /public-history
    openPublicHistory(type, id, label) {
      this.publicHistory.filterType  = type;
      this.publicHistory.filterId    = id;
      this.publicHistory.filterLabel = label;
      this.publicHistory.page        = 1;
      this.publicHistory.list        = [];
      this.publicHistory.total       = 0;
      this.navigate('/public-history');
    },

    // Helper: bangun params & action sesuai filterType
    _publicHistoryParams() {
      const params = { page: this.publicHistory.page, limit: this.publicHistory.limit };
      let action;
      if (this.publicHistory.filterType === 'user') {
        action = 'activity.user_history';
        params.user_id = this.publicHistory.filterId;
      } else if (this.publicHistory.filterType === 'quiz') {
        action = 'activity.quiz_history';
        params.quiz_id = this.publicHistory.filterId;
      } else {
        action = 'activity.mode_history';
        params.mode = this.publicHistory.filterId;
      }
      return { action, params };
    },

    async loadPublicHistory() {
      if (!this.publicHistory.filterType) return;
      this.publicHistory.loading = true;
      try {
        const { action, params } = this._publicHistoryParams();
        const resp = await api.get(action, params);
        this.publicHistory.list        = Array.isArray(resp.data) ? resp.data : [];
        this.publicHistory.total       = resp.meta?.total || 0;
        this.publicHistory.filterLabel = resp.filter?.label || this.publicHistory.filterLabel;
      } catch (e) {
        this.showToast(e.message, 'error', '❌');
      } finally {
        this.publicHistory.loading = false;
      }
    },

    async loadMorePublicHistory() {
      if (this.publicHistory.loadingMore) return;
      this.publicHistory.loadingMore = true;
      try {
        this.publicHistory.page++;
        const { action, params } = this._publicHistoryParams();
        const resp = await api.get(action, params);
        const more = Array.isArray(resp.data) ? resp.data : [];
        this.publicHistory.list  = [...this.publicHistory.list, ...more];
        this.publicHistory.total = resp.meta?.total || this.publicHistory.total;
      } catch (e) {
        this.publicHistory.page--;          // rollback page jika gagal
        this.showToast(e.message, 'error', '❌');
      } finally {
        this.publicHistory.loadingMore = false;
      }
    },

    async loadRecentlyPlayed() {
      this.discovery.loading = true;
      try {
        const data = await api.get('quiz.recently_played');
        this.discovery.quizzes = Array.isArray(data) ? data : [];
      } catch (_) {
        this.discovery.quizzes = [];
      } finally {
        this.discovery.loading = false;
      }
    },

    async loadDashboard() {
      this.loadRecentlyPlayed();
      this.dashboard.loading = true;
      try {
        // API attempt.dashboard returns { user, stats, recent }
        const data = await api.get('attempt.dashboard');
        this.dashboard.userInfo = data.user   || null;
        this.dashboard.stats    = data.stats  || null;
        this.dashboard.recent   = data.recent || [];
        
        if (!this.home.featured || this.home.featured.length === 0) {
          try {
            const quizData = await api.getFull('quiz.list', { limit: 6 });
            this.home.featured = Array.isArray(quizData.data) ? quizData.data : [];
          } catch (e) {
             console.error("Gagal memuat quiz unggulan", e);
          }
        }
      } catch (e) {
        this.showToast(e.message, 'error', '❌');
      } finally {
        this.dashboard.loading = false;
      }
      // Muat tugas untuk pelajar & pengajar (parallel, tidak block stats)
      if (this.user && ['pelajar', 'pengajar', 'admin', 'user'].includes(this.user.role)) {
        this.dashboard.assignmentsLoading = true;
        try {
          const aData = await api.get('assignment.my_dashboard');
          this.dashboard.assignments     = aData.assignments || [];
          this.dashboard.assignmentsRole = aData.role        || '';
        } catch (e) {
          this.dashboard.assignments = [];
        } finally {
          this.dashboard.assignmentsLoading = false;
        }
      }
    },

    async openAssignmentAttempts(assignId) {
      this.dashboardAttemptModal.show = true;
      this.dashboardAttemptModal.loading = true;
      this.dashboardAttemptModal.attempts = [];
      this.dashboardAttemptModal.assignment = null;
      this.dashboardAttemptModal.error = '';
      try {
        const data = await api.get('assignment.attempts', { id: parseInt(assignId) });
        this.dashboardAttemptModal.assignment = data.assignment || null;
        this.dashboardAttemptModal.attempts = Array.isArray(data.attempts) ? data.attempts : [];
      } catch (e) {
        this.dashboardAttemptModal.error = e.message;
      } finally {
        this.dashboardAttemptModal.loading = false;
      }
    },

    closeAssignmentAttempts() {
      this.dashboardAttemptModal.show = false;
      this.dashboardAttemptModal.attempts = [];
      this.dashboardAttemptModal.assignment = null;
      this.dashboardAttemptModal.error = '';
    },

    async loadHistory(reset = false) {
      if (reset) { this.history.page = 1; this.history.list = []; }
      this.history.loading = true;
      try {
        const resp = await api.getFull('attempt.history', { page: this.history.page, limit: 10 });
        this.history.list  = Array.isArray(resp.data) ? resp.data : [];
        this.history.total = resp.meta?.total || 0;
      } catch (e) {
        this.showToast(e.message, 'error', '❌');
      } finally {
        this.history.loading = false;
      }
    },

    async loadResult(attemptId) {
      this.result.loading = true;
      this.result.data = null;
      this.result.assignSubmitted = false;
      this.result.assignError = '';
      // Baca assignId dan challengeId dari URL hash jika ada
      const hashMatch = window.location.hash.match(/[?&]assign=(\d+)/);
      this.result.assignId = hashMatch ? hashMatch[1] : null;
      const cidMatch = window.location.hash.match(/[?&]cid=(\d+)/);
      this.result.challengeId = cidMatch ? cidMatch[1] : null;
      this.result.challengeData = null;
      const tidMatch = window.location.hash.match(/[?&]tid=(\d+)/);
      this.result.tournamentId = tidMatch ? tidMatch[1] : null;
      const modeMatch = window.location.hash.match(/[?&]mode=([a-z]+)/);
      this.result.mode = modeMatch ? modeMatch[1] : null;
      try {
        const resp = await api.get('attempt.result', { id: attemptId });
        this.result.mode = (modeMatch ? modeMatch[1] : null) || resp.attempt?.mode || 'exam';
        if (resp.attempt?.assignment_id) {
          this.result.assignId = this.result.assignId || resp.attempt.assignment_id;
        }
        if (resp.attempt?.challenge_id) {
          this.result.challengeId = this.result.challengeId || resp.attempt.challenge_id;
        }
        // API returns { attempt: {...}, answers: [...] }
        this.result.data = {
          ...resp.attempt,
          answers: resp.answers || [],
          quiz: {
            id:            resp.attempt.quiz_id,
            title:         resp.attempt.quiz_title,
            passing_score: resp.attempt.passing_score,
            time_limit:    resp.attempt.time_limit,
            category_name: resp.attempt.category_name,
          },
        };
        // Load challenge status jika ada challengeId
        if (this.result.pollInterval) {
          clearInterval(this.result.pollInterval);
          this.result.pollInterval = null;
        }
        if (this.result.challengeId) {
          try {
            this.result.challengeData = await api.get('challenge.status', { id: this.result.challengeId });
            // Cek apakah seluruh partisipan sudah benar-benar selesai (score_final terisi)
            const isFullyCompleted = (data) => {
              if (!data || data.status !== 'completed') return false;
              const participants = data.participants || [];
              return participants.length > 0 && participants.every(p => p.score_final !== null && p.score_final !== undefined);
            };

            // Jika tantangan belum selesai untuk seluruh pemain, jalankan auto-polling setiap 2.5 detik
            if (this.result.challengeData && !isFullyCompleted(this.result.challengeData)) {
              this.result.pollInterval = setInterval(async () => {
                if (!window.location.hash.includes('/result/')) {
                  clearInterval(this.result.pollInterval);
                  this.result.pollInterval = null;
                  return;
                }
                try {
                  const updated = await api.get('challenge.status', { id: this.result.challengeId });
                  if (updated) {
                    this.result.challengeData = updated;
                    if (isFullyCompleted(updated)) {
                      clearInterval(this.result.pollInterval);
                      this.result.pollInterval = null;
                    }
                  }
                } catch (_) {}
              }, 2500);
            }
          } catch (_) {}
        }
      } catch (e) {
        this.showToast(e.message, 'error', '❌');
      } finally {
        this.result.loading = false;
      }
    },

    async submitToAssignment(assignmentId, attemptId) {
      this.result.assignSubmitting = true;
      this.result.assignError = '';
      try {
        await api.post('assignment.submit', {
          assignment_id: parseInt(assignmentId),
          attempt_id:    parseInt(attemptId),
        });
        this.result.assignSubmitted = true;
        this.showToast('Tugas berhasil dikumpulkan! ✅', 'success', '✅');
      } catch (e) {
        this.result.assignError = e.message;
        this.showToast(e.message, 'error', '❌');
      } finally {
        this.result.assignSubmitting = false;
      }
    },

    // ---- Classroom ----
    async loadClassroom() {
      this.classroom.loading = true;
      this.classroom.list = [];
      try {
        const data = await api.get('class.list');
        this.classroom.list = Array.isArray(data) ? data : [];
      } catch (e) {
        this.showToast(e.message, 'error', '❌');
      } finally {
        this.classroom.loading = false;
      }
    },

    async loadClassroomDetail(classId) {
      const route = '/classroom/' + classId;
      const generation = this._privateGeneration;
      const request = ++this.classroom.detailRequest;
      const isCurrent = () => this.currentRoute === route && this._privateGeneration === generation && this.classroom.detailRequest === request;
      this.classroom.detailLoading = true;
      this.classroom.detail = null;
      this.classroom.members = [];
      this.classroom.assignments = [];
      this.classroom.teacherQuizzes = [];
      this.classroom.activeTab = this.classroom.activeTab || 'assignments';
      try {
        const data = await api.get('class.get', { id: classId });
        if (!isCurrent()) return;
        this.classroom.detail         = data.class;
        this.classroom.members        = data.members || [];
        this.classroom.assignments    = data.assignments || [];
        this.classroom.teacherQuizzes = data.teacher_quizzes || [];
        this.classroom.isTeacher      = data.is_teacher || false;
        this.pageTitle = (data.class?.name || 'Kelas') + ' — QuizB';
        const shortcut = this.classroom.assignFromContent;
        if (shortcut?.route === route) {
          this.classroom.assignFromContent = null;
          if (data.is_teacher || this.user?.role === 'admin') {
            this.classroom.activeTab = 'assignments';
            this.openAssignWithQuiz(shortcut.quiz);
          }
        }
      } catch (e) {
        if (isCurrent()) this.showToast(e.message, 'error', '❌');
      } finally {
        if (isCurrent()) this.classroom.detailLoading = false;
      }
    },

    // ---- Onboarding: pilih role untuk user baru ----
    async setOnboardingRole(role) {
      try {
        await api.post('auth.set_role', { role });
        if (this.user) { this.user.role = role; this.user.has_onboarded = 1; }
        if (role === 'pelajar') {
          this.navigate('/classroom');
          await this.$nextTick?.();
          // Buka modal join kelas setelah halaman classroom dimuat
          setTimeout(() => this.openJoinClassModal(), 600);
        } else if (role === 'pengajar') {
          this.navigate('/classroom');
          setTimeout(() => this.openCreateClassModal(), 600);
        } else {
          // role = 'user' → ke beranda
          this.navigate('/');
        }
      } catch (e) {
        this.showToast(e.message, 'error', '❌');
      }
    },

    classReferencePreview() {
      return {
        referenceStudent: '',
        referencePhoto: '',
        referenceError: '',
        referenceRequest: null,

        async openClassReference(member, classId) {
          if (this.$refs.classReferenceDialog.open) return;
          this.clearClassReference();
          const request = new AbortController();
          this.referenceRequest = request;
          this.referenceStudent = member.name;
          this.$refs.classReferenceDialog.showModal();

          try {
            const result = await api.post('proctoring.class_reference', {
              user_id: member.id,
              class_id: classId,
            }, { signal: request.signal });
            if (this.$refs.classReferenceDialog?.open && !request.signal.aborted) this.referencePhoto = result.photo;
          } catch (error) {
            if (!request.signal.aborted) this.referenceError = error.message || 'Foto acuan gagal dimuat.';
          } finally {
            if (this.referenceRequest === request) this.referenceRequest = null;
          }
        },

        clearClassReference() {
          this.referenceRequest?.abort();
          this.referenceRequest = null;
          this.referenceStudent = '';
          this.referencePhoto = '';
          this.referenceError = '';
        },

        destroy() {
          this.clearClassReference();
        },
      };
    },

    resetExamPhotoUserId: null,
    async resetStudentExamPhoto(targetUser, classId = null) {
      if (this.resetExamPhotoUserId !== null) return;
      if (!confirm(`Reset foto acuan wajah untuk "${targetUser.name}"? Foto ini digunakan di semua tugas akun tersebut. Mahasiswa akan diminta mendaftarkan wajah kembali saat membuka tugas berkamera.`)) return;
      this.resetExamPhotoUserId = targetUser.id;
      try {
        const payload = { user_id: targetUser.id };
        if (Number(classId) > 0) payload.class_id = Number(classId);
        const res = await api.post('proctoring.reset_reference', payload);
        this.showToast(res.message || 'Foto acuan ujian berhasil direset.', 'success', '✅');
      } catch (e) {
        this.showToast(e.message || 'Gagal mereset foto acuan.', 'error', '❌');
      } finally {
        this.resetExamPhotoUserId = null;
      }
    },

    openJoinClassModal() {
      this.classroom.joinCode  = '';
      this.classroom.joinError = '';
      this.classroom.joinModal.show = true;
    },

    openCreateClassModal() {
      this.classroom.createForm  = { name: '', description: '' };
      this.classroom.createError = '';
      this.classroom.createModal.show = true;
    },

    async joinClass() {
      const code = this.classroom.joinCode.trim().toUpperCase();
      if (!code) { this.classroom.joinError = 'Masukkan kode kelas'; return; }
      this.classroom.joinLoading = true;
      this.classroom.joinError   = '';
      try {
        const data = await api.post('class.join', { join_code: code });
        this.classroom.joinModal.show = false;
        this.showToast('Berhasil bergabung ke kelas!', 'success', '✅');
        await this.loadClassroom();
      } catch (e) {
        this.classroom.joinError = e.message;
      } finally {
        this.classroom.joinLoading = false;
      }
    },

    async createClass() {
      const f = this.classroom.createForm;
      if (!f.name || f.name.length < 3) { this.classroom.createError = 'Nama kelas minimal 3 karakter'; return; }
      this.classroom.createLoading = true;
      this.classroom.createError   = '';
      try {
        await api.post('class.create', { name: f.name, description: f.description });
        this.classroom.createModal.show = false;
        this.showToast('Kelas berhasil dibuat!', 'success', '✅');
        await this.loadClassroom();
      } catch (e) {
        this.classroom.createError = e.message;
      } finally {
        this.classroom.createLoading = false;
      }
    },

    openEditClassModal(cls) {
      this.classroom.editForm  = { id: cls.id, name: cls.name, description: cls.description || '', is_active: cls.is_active };
      this.classroom.editError = '';
      this.classroom.editModal.show = true;
    },

    async updateClass() {
      const f = this.classroom.editForm;
      if (!f.name || f.name.length < 3) { this.classroom.editError = 'Nama kelas minimal 3 karakter'; return; }
      this.classroom.editLoading = true;
      this.classroom.editError   = '';
      try {
        await api.put('class.update', f.id, { name: f.name, description: f.description, is_active: f.is_active });
        this.classroom.editModal.show = false;
        this.showToast('Kelas berhasil diperbarui!', 'success', '✅');
        await this.loadClassroom();
      } catch (e) {
        this.classroom.editError = e.message;
      } finally {
        this.classroom.editLoading = false;
      }
    },

    openDeleteClassModal(cls) {
      this.classroom.deleteModal = { show: true, cls, loading: false, error: '' };
    },

    async confirmDeleteClass() {
      const dm = this.classroom.deleteModal;
      if (!dm.cls) return;
      dm.loading = true;
      dm.error   = '';
      try {
        await api.delete('class.delete', dm.cls.id);
        dm.show = false;
        this.showToast('Kelas "' + dm.cls.name + '" berhasil dihapus', 'success', '🗑️');
        await this.loadClassroom();
      } catch (e) {
        dm.error = e.message;
      } finally {
        dm.loading = false;
      }
    },

    async leaveClass(classId) {
      const lm = this.classroom.leaveModal;
      lm.loading = true;
      lm.error   = '';
      try {
        await api.delete('class.leave', classId);
        lm.show = false;
        this.showToast('Berhasil keluar dari kelas', 'success', '👋');
        this.navigate('/classroom');
      } catch (e) {
        lm.error = e.message;
      } finally {
        lm.loading = false;
      }
    },

    async kickMember(classId, userId) {
      if (!confirm('Keluarkan anggota ini dari kelas?')) return;
      try {
        await api.delete('class.kick', classId, { user_id: userId });
        this.showToast('Anggota dikeluarkan', 'success', '✅');
        await this.loadClassroomDetail(classId);
      } catch (e) {
        this.showToast(e.message, 'error', '❌');
      }
    },

    async openEditAssignModal(assign) {
      this.classroom.assignModal.editId = assign.id;
      this.classroom.assignModal.prefilledQuiz = null;
      // Ekstrak quiz_ids dari quiz_packages jika tersedia, atau fallback ke quiz_id
      let quizIds = [];
      if (assign.quiz_packages && Array.isArray(assign.quiz_packages)) {
        quizIds = assign.quiz_packages.map(p => parseInt(p.quiz_id));
      } else if (assign.quiz_id) {
        quizIds = [parseInt(assign.quiz_id)];
      }
      
      this.classroom.assignForm = {
        title:             assign.title,
        quiz_ids:          quizIds,
        mode:              assign.mode,
        deadline:          assign.deadline ? assign.deadline.replace(' ', 'T').substring(0, 16) : '',
        max_questions:     assign.max_questions != null ? assign.max_questions : '',
        shuffle_questions: assign.shuffle_questions != null ? (assign.shuffle_questions == 1 ? true : (assign.shuffle_questions == 0 ? false : null)) : null,
        shuffle_options:   assign.shuffle_options   != null ? (assign.shuffle_options   == 1 ? true : (assign.shuffle_options   == 0 ? false : null)) : null,
        timer_per_question:  assign.timer_per_question != null ? assign.timer_per_question : '',
        duration_minutes:    assign.duration_minutes   != null ? assign.duration_minutes   : '',
        require_full_score:  assign.require_full_score ? true : false,
        passing_score:       !assign.require_full_score && assign.passing_score != null ? parseInt(assign.passing_score, 10) : '',
        require_camera:      assign.require_camera == 1,
        face_check_interval: assign.face_check_interval != null ? parseInt(assign.face_check_interval, 10) : 5,
      };
      this.classroom.assignQuizDropdownOpen = false;
      this.classroom.assignError = '';
      this.classroom.assignModal.show = true;

      // Muat daftar quiz untuk dropdown jika belum ada
      if (!this.classroom.quizListForAssign.length) {
        this.classroom.quizListLoading = true;
        try {
          let total = 0;
          try {
            const stats = await api.get('quiz.stats');
            total = parseInt(stats.total_quizzes || 0, 10) || 0;
          } catch (_) { total = 0; }

          const perPage = 50;
          let all = [];
          if (total > 0) {
            const pages = Math.max(1, Math.ceil(total / perPage));
            const promises = [];
            for (let p = 1; p <= pages; p++) {
              promises.push(api.getFull('quiz.list', { limit: perPage, page: p }));
            }
            const results = await Promise.all(promises);
            for (const r of results) {
              if (Array.isArray(r.data)) all = all.concat(r.data);
            }
          } else {
            let page = 1;
            while (true) {
              const r = await api.getFull('quiz.list', { limit: perPage, page });
              const items = Array.isArray(r.data) ? r.data : [];
              all = all.concat(items);
              if (items.length < perPage) break;
              page++;
              if (page > 200) break;
            }
          }
          try {
            all.sort((a, b) => (a.title || '').toString().localeCompare((b.title || '').toString(), undefined, { sensitivity: 'base' }));
          } catch (_) {
            all.sort((a, b) => (a.title || '').toString().toLowerCase().localeCompare((b.title || '').toString().toLowerCase()));
          }
          this.classroom.quizListForAssign = all;
        } catch (e) {
          this.classroom.quizListForAssign = [];
        } finally {
          this.classroom.quizListLoading = false;
        }
      }
    },

    async updateAssignment(classId) {
      const f  = this.classroom.assignForm;
      const id = this.classroom.assignModal.editId;
      if (!f.title || f.title.length < 3) { this.classroom.assignError = 'Judul tugas minimal 3 karakter'; return; }
      if (!f.quiz_ids || f.quiz_ids.length === 0) { this.classroom.assignError = 'Pilih minimal satu paket soal'; return; }
      this.classroom.assignLoading = true;
      this.classroom.assignError   = '';
      try {
        const maxQ     = f.max_questions !== '' && f.max_questions != null ? parseInt(f.max_questions) : null;
        // Konversi boolean JS ke integer untuk PHP: true→1, false→0, null→null
        const shuffleQ = f.shuffle_questions === true ? 1 : (f.shuffle_questions === false ? 0 : null);
        const shuffleO = f.shuffle_options   === true ? 1 : (f.shuffle_options   === false ? 0 : null);
        const timerPerQ = f.timer_per_question !== '' && f.timer_per_question != null ? parseInt(f.timer_per_question) : null;
        const durMins   = f.duration_minutes   !== '' && f.duration_minutes   != null ? parseInt(f.duration_minutes)   : null;
        let passingScore = null;
        if (!f.require_full_score && f.passing_score !== '' && f.passing_score != null) {
          passingScore = parseInt(f.passing_score, 10);
          if (!Number.isFinite(passingScore) || passingScore < 1 || passingScore > 100) {
            this.classroom.assignError = 'KKM harus antara 1 sampai 100';
            return;
          }
        }
        let faceCheckInterval = null;
        if (f.require_camera) {
          faceCheckInterval = f.face_check_interval !== '' && f.face_check_interval != null ? parseInt(f.face_check_interval, 10) : 5;
          if (!Number.isFinite(faceCheckInterval) || faceCheckInterval < 3 || faceCheckInterval > 120) {
            this.classroom.assignError = 'Interval cek wajah harus antara 3 sampai 120 detik';
            return;
          }
        }
        
        const payload = {
          title:              f.title,
          mode:               f.mode,
          deadline:           f.deadline || null,
          max_questions:      maxQ,
          shuffle_questions:  shuffleQ,
          shuffle_options:    shuffleO,
          timer_per_question: timerPerQ,
          duration_minutes:   durMins,
          require_full_score: f.require_full_score ? 1 : 0,
          passing_score:      passingScore,
          require_camera:     f.require_camera ? 1 : 0,
          face_check_interval: faceCheckInterval,
          quiz_ids:           f.quiz_ids,   // selalu kirim agar packages bisa diperbarui
        };
        
        await api.put('assignment.update', id, payload);
        this.classroom.assignModal.show = false;
        this.showToast('Tugas berhasil diperbarui!', 'success', '✅');
        await this.loadClassroomDetail(classId);
      } catch (e) {
        this.classroom.assignError = e.message;
      } finally {
        this.classroom.assignLoading = false;
      }
    },

    openAssignWithQuiz(quiz) {
      return this.openAssignModal(quiz);
    },

    assignmentQuizDetails(id) {
      const quiz = this.classroom.assignModal.prefilledQuiz;
      return Number(quiz?.id) === Number(id) ? quiz : this.classroom.quizListForAssign.find(q => Number(q.id) === Number(id));
    },

    async openAssignModal(quiz = null) {
      this.classroom.assignModal.editId = null;
      this.classroom.assignModal.prefilledQuiz = quiz;
      this.classroom.assignForm  = { 
        title: quiz ? 'Tugas: ' + quiz.title : '',
        quiz_ids: quiz ? [Number(quiz.id)] : [],
        mode: quiz?._learn ? 'learn' : 'bebas',
        deadline: '', 
        max_questions: '', 
        shuffle_questions: null, 
        shuffle_options: null, 
        timer_per_question: '', 
        duration_minutes: '', 
        require_full_score: false,
        passing_score: '',
        require_camera: false,
        face_check_interval: 5
      };
      this.classroom.assignQuizDropdownOpen = false;
      this.classroom.assignError = '';
      this.classroom.assignModal.show = true;
      // Load quiz list for dropdown if not already loaded
      if (!this.classroom.quizListForAssign.length) {
        this.classroom.quizListLoading = true;
        try {
          // Try to get total quizzes first
          let total = 0;
          try {
            const stats = await api.get('quiz.stats');
            total = parseInt(stats.total_quizzes || 0, 10) || 0;
          } catch (_) {
            total = 0;
          }

          const perPage = 50; // server caps page size to 50
          let all = [];

          if (total > 0) {
            // Compute number of pages and fetch them (in parallel)
            const pages = Math.max(1, Math.ceil(total / perPage));
            const promises = [];
            for (let p = 1; p <= pages; p++) {
              promises.push(api.getFull('quiz.list', { limit: perPage, page: p }));
            }
            const results = await Promise.all(promises);
            for (const r of results) {
              if (Array.isArray(r.data)) all = all.concat(r.data);
            }
          } else {
            // Fallback: sequential fetch until a page returns less than perPage items
            let page = 1;
            while (true) {
              const r = await api.getFull('quiz.list', { limit: perPage, page });
              const items = Array.isArray(r.data) ? r.data : [];
              all = all.concat(items);
              if (items.length < perPage) break;
              page++;
              // safety: avoid infinite loop
              if (page > 200) break;
            }
          }

          // Sort quizzes alphabetically by title (A → Z), case-insensitive
          try {
            all.sort((a, b) => (a.title || '').toString().localeCompare((b.title || '').toString(), undefined, { sensitivity: 'base' }));
          } catch (_) {
            // Fallback: basic lower-case compare if localeCompare with options fails
            all.sort((a, b) => (a.title || '').toString().toLowerCase().localeCompare((b.title || '').toString().toLowerCase()));
          }
          this.classroom.quizListForAssign = all;
        } catch (e) {
          this.classroom.quizListForAssign = [];
        } finally {
          this.classroom.quizListLoading = false;
        }
      }
    },

    async createAssignment(classId) {
      const f = this.classroom.assignForm;
      if (!f.title || f.title.length < 3) { this.classroom.assignError = 'Judul tugas minimal 3 karakter'; return; }
      if (!f.quiz_ids || f.quiz_ids.length === 0) { this.classroom.assignError = 'Pilih minimal satu paket soal'; return; }
      this.classroom.assignLoading = true;
      this.classroom.assignError   = '';
      try {
        const maxQ     = f.max_questions !== '' && f.max_questions != null ? parseInt(f.max_questions) : null;
        const shuffleQ  = f.shuffle_questions; // null = ikuti user setting
        const shuffleO  = f.shuffle_options;
        const timerPerQ = f.timer_per_question !== '' && f.timer_per_question != null ? parseInt(f.timer_per_question) : null;
        const durMins   = f.duration_minutes   !== '' && f.duration_minutes   != null ? parseInt(f.duration_minutes)   : null;
        let passingScore = null;
        if (!f.require_full_score && f.passing_score !== '' && f.passing_score != null) {
          passingScore = parseInt(f.passing_score, 10);
          if (!Number.isFinite(passingScore) || passingScore < 1 || passingScore > 100) {
            this.classroom.assignError = 'KKM harus antara 1 sampai 100';
            return;
          }
        }
        let faceCheckInterval = null;
        if (f.require_camera) {
          faceCheckInterval = f.face_check_interval !== '' && f.face_check_interval != null ? parseInt(f.face_check_interval, 10) : 5;
          if (!Number.isFinite(faceCheckInterval) || faceCheckInterval < 3 || faceCheckInterval > 120) {
            this.classroom.assignError = 'Interval cek wajah harus antara 3 sampai 120 detik';
            return;
          }
        }
        await api.post('assignment.create', {
          class_id:           parseInt(classId),
          quiz_ids:           f.quiz_ids,
          title:              f.title,
          mode:               f.mode,
          deadline:           f.deadline || null,
          max_questions:      maxQ,
          ...(shuffleQ  !== null ? { shuffle_questions:  shuffleQ  } : {}),
          ...(shuffleO  !== null ? { shuffle_options:    shuffleO  } : {}),
          ...(timerPerQ !== null ? { timer_per_question: timerPerQ } : {}),
          ...(durMins   !== null ? { duration_minutes:   durMins   } : {}),
          require_full_score: f.require_full_score ? 1 : 0,
          ...(passingScore !== null ? { passing_score: passingScore } : {}),
          require_camera:     f.require_camera ? 1 : 0,
          ...(faceCheckInterval !== null ? { face_check_interval: faceCheckInterval } : {}),
        });
        this.classroom.assignModal.show = false;
        this.showToast('Tugas berhasil dibuat!', 'success', '✅');
        await this.loadClassroomDetail(classId);
      } catch (e) {
        this.classroom.assignError = e.message;
      } finally {
        this.classroom.assignLoading = false;
      }
    },

    // ---- Settings ----
    async loadSettings() {
      if (!this.user) return;
      this.settings.limit   = this.user.quiz_questions_limit || 10;
      this.settings.error   = '';
      this.settings.success = '';
    },

    async loadGoogleSetup() {
      if (!this.user) return this.navigate('/login');
      this.googleSetupForm.googleName = this.user.name || '';
      this.googleSetupForm.customName = '';
      this.googleSetupForm.error = '';
      this.googleSetupForm.loading = false;
      this._finishProgress();
    },

    async saveSettings(limit) {
      const val = parseInt(limit);
      if (!val || val < 1 || val > 100) {
        this.settings.error = 'Jumlah soal harus antara 1 dan 100';
        return;
      }
      this.settings.saving  = true;
      this.settings.error   = '';
      this.settings.success = '';
      try {
        await api.post('auth.update_settings', { quiz_questions_limit: val });
        this.settings.limit = val;
        if (this.user) this.user.quiz_questions_limit = val;
        this.settings.success = 'Pengaturan berhasil disimpan!';
        this.showToast('Pengaturan disimpan', 'success', '✅');
      } catch (e) {
        this.settings.error = e.message;
      } finally {
        this.settings.saving = false;
      }
    },

    async deleteAssignment(assignId, classId) {
      if (!confirm('Hapus tugas ini?')) return;
      try {
        await api.delete('assignment.delete', assignId);
        this.showToast('Tugas dihapus', 'success', '🗑️');
        await this.loadClassroomDetail(classId);
      } catch (e) {
        this.showToast(e.message, 'error', '❌');
      }
    },

    // ---- Admin ----
    async loadAdminTab(tab) {
      this.admin.tab = tab;
      if (tab === 'learn') return; // Studio Learn memuat datanya sendiri (LearnStudio)
      if (tab === 'content') {
        await Promise.all([this.loadContentStructure(), this.loadContentQuizzes()]);
        return;
      }
      this.admin.loading = true;
      try {
        if (tab === 'stats') {
          this.admin.stats = await api.get('admin.stats');
        } else if (tab === 'quizzes') {
          this.admin.quizzesView = 'list';
          const data = await api.get('admin.quiz_list', { page: this.admin.quizzesPage, limit: 15, search: this.admin.quizzesSearch });
          this.admin.quizzes      = data.quizzes || [];
          this.admin.quizzesTotal = data.total   || 0;
          // Also load categories for quiz form dropdown
          if (!this.admin.categories.length) {
            this.admin.categories = await api.get('admin.category_list');
          }
        } else if (tab === 'users') {
          const data = await api.get('admin.user_list', { page: this.admin.usersPage, limit: 15, search: this.admin.usersSearch });
          this.admin.users      = data.users  || [];
          this.admin.usersTotal = data.total  || 0;
        } else if (tab === 'categories') {
          this.admin.categories = await api.get('admin.category_list');
        } else if (tab === 'questions') {
          if (!this.admin.quizPicker.length) {
            const d = await api.get('admin.quiz_list', { limit: 500 });
            let quizzes = d.quizzes || [];
            quizzes.sort((a, b) => a.title.localeCompare(b.title));
            this.admin.quizPicker = quizzes;
          }
          // Load all questions (paginated + searchable + filterable)
          const qData = await api.get('question.list_all', {
            page:    this.admin.questionsPage,
            search:  this.admin.questionsSearch,
            quiz_id: this.admin.questionsQuizFilter || '',
          });
          this.admin.questionsAll   = (qData.questions || []).map(q => ({ ...q, _sel: false }));
          this.admin.questionsTotal = qData.total     || 0;
        } else if (tab === 'groups') {
          const data = await api.get('admin.group_list');
          this.admin.groups        = data.groups         || [];
          this.admin.allCategories = data.all_categories || [];
        } else if (tab === 'review') {
          const data = await api.get('admin.review_soal');
          this.admin.review.data       = Array.isArray(data) ? data : [];
          this.admin.review.expandedId = null;
          this.admin.review.attempts   = {};
        } else if (tab === 'analysis') {
          if (!this.admin.quizPicker.length) {
            const d = await api.get('admin.quiz_list', { limit: 500 });
            let quizzes = d.quizzes || [];
            quizzes.sort((a, b) => a.title.localeCompare(b.title));
            this.admin.quizPicker = quizzes;
          }
          this.admin.analysis = [];
          this.admin.analysisQuizId = '';
        } else if (tab === 'live-challenges') {
          this.loadAdminLiveChallenges();
          if (!this.admin.liveChallenges.interval) {
            this.admin.liveChallenges.interval = setInterval(() => {
              if (this.currentRoute === '/admin/live-challenges') {
                this.loadAdminLiveChallenges(true);
              } else {
                clearInterval(this.admin.liveChallenges.interval);
                this.admin.liveChallenges.interval = null;
              }
            }, 3000);
          }
        } else if (tab === 'activity-track') {
          await this.loadAdminActivityTrack(this.admin.activityTrack.page || 1);
        }
      } catch (e) {
        this.showToast(e.message, 'error', '❌');
      } finally {
        this.admin.loading = false;
      }
    },

    async loadContentStructure() {
      const state = this.admin;
      const request = ++state.contentStructureRequest;
      const generation = this._privateGeneration;
      state.contentStructureLoading = true;
      state.contentStructureError = '';
      try {
        const [categories, groups] = await Promise.all([
          api.get('admin.category_list'),
          api.get('admin.group_list'),
        ]);
        if (state.contentStructureRequest !== request || this._privateGeneration !== generation) return;
        state.categories = categories || [];
        state.groups = groups.groups || [];
        state.allCategories = groups.all_categories || state.categories;
        if (state.contentCategoryFilter && !state.categories.some(c => Number(c.id) === state.contentCategoryFilter)) {
          state.contentCategoryFilter = null;
          state.contentPage = 1;
          this.leaveContentQuiz();
          await this.loadContentQuizzes();
        }
      } catch (_) {
        if (state.contentStructureRequest === request && this._privateGeneration === generation) {
          state.contentStructureError = 'Rumpun dan kategori gagal dimuat.';
        }
      } finally {
        if (state.contentStructureRequest === request && this._privateGeneration === generation) {
          state.contentStructureLoading = false;
        }
      }
    },

    async loadContentQuizzes() {
      const state = this.admin;
      const request = ++state.contentListRequest;
      const generation = this._privateGeneration;
      state.contentListLoading = true;
      state.contentListError = '';
      try {
        const result = await api.get('admin.quiz_list', {
          page: state.contentPage,
          limit: state.contentPageSize,
          search: state.contentSearch.trim(),
          category_id: state.contentCategoryFilter || '',
        });
        if (state.contentListRequest !== request || this._privateGeneration !== generation) return;
        const total = Number(result.total) || 0;
        const lastPage = Math.max(1, Math.ceil(total / state.contentPageSize));
        if (state.contentPage > lastPage) {
          state.contentPage = lastPage;
          return await this.loadContentQuizzes();
        }
        state.contentQuizzes = result.quizzes || [];
        state.contentQuizCount = total;
      } catch (_) {
        if (state.contentListRequest === request && this._privateGeneration === generation) {
          state.contentListError = 'Daftar kuis gagal dimuat.';
        }
      } finally {
        if (state.contentListRequest === request && this._privateGeneration === generation) state.contentListLoading = false;
      }
    },

    onAdminContentSearch(value) {
      this.admin.contentSearch = value;
      this.admin.contentPage = 1;
      this.leaveContentQuiz();
      this.admin.contentListRequest++;
      this.admin.contentListLoading = true;
      this.searchContentQuizzes();
    },

    searchContentQuizzes: debounce(function() {
      if (this.currentRoute === '/admin/content') this.loadContentQuizzes();
    }, 250),

    selectContentCategory(categoryId) {
      this.admin.contentCategoryFilter = categoryId === null ? null : Number(categoryId);
      this.admin.contentPage = 1;
      this.leaveContentQuiz();
      this.loadContentQuizzes();
      this.$nextTick(() => this.$refs.contentListHeading?.focus());
    },

    async selectContentQuiz(quiz) {
      if (Number(this.admin.contentSelectedQuiz?.id) === Number(quiz.id)) return;
      this.admin.contentSelectedQuiz = quiz;
      this.admin.questionsQuizId = quiz.id;
      this.admin.questionsQuizTitle = quiz.title;
      this.admin.questionsQuizFilter = quiz.id;
      this.admin.questionsPage = 1;
      this.admin.questionsSearch = '';
      this.closeContentCopy();
      this.$nextTick(() => this.$refs.contentQuestionHeading?.focus());
      await this.reloadQuizQuestions();
    },

    leaveContentQuiz() {
      this.admin.assignmentClassPicker = null;
      this.admin.questionListRequest++;
      this.admin.contentSelectedQuiz = null;
      this.admin.questionsQuizId = null;
      this.admin.questionsQuizFilter = null;
      this.admin.questionsAll = [];
      this.admin.questionsTotal = 0;
      this.admin.questionsSearch = '';
      this.admin.contentQuestionsLoading = false;
      this.admin.contentQuestionsError = '';
      this.closeContentCopy();
    },

    openAssignmentClassPicker() {
      const quiz = this.admin.contentSelectedQuiz;
      if (!quiz) return;
      this.admin.assignmentClassPicker = { quiz, classes: [], loading: true, error: '' };
      this.loadAssignmentClasses();
    },

    closeAssignmentClassPicker(dialog) {
      dialog.close();
      this.admin.assignmentClassPicker = null;
      this.$refs.contentAssignButton?.focus();
    },

    async loadAssignmentClasses() {
      const picker = this.admin.assignmentClassPicker;
      picker.loading = true;
      picker.error = '';
      try {
        const classes = await api.get('class.list', { for_assignment: 1 });
        if (this.admin.assignmentClassPicker === picker) picker.classes = classes;
      } catch (_) {
        if (this.admin.assignmentClassPicker === picker) picker.error = 'Daftar kelas gagal dimuat.';
      } finally {
        if (this.admin.assignmentClassPicker === picker) picker.loading = false;
      }
    },

    chooseAssignmentClass(cls) {
      const picker = this.admin.assignmentClassPicker;
      if (!picker) return;
      const route = '/classroom/' + cls.id;
      this.classroom.assignFromContent = { route, quiz: picker.quiz };
      this.admin.assignmentClassPicker = null;
      this.navigate(route);
    },

    backToContentQuizList() {
      const quizId = this.admin.contentSelectedQuiz?.id;
      this.leaveContentQuiz();
      this.$nextTick(() => (document.getElementById('content-quiz-' + quizId) || this.$refs.contentListHeading)?.focus());
    },

    toggleContentGroup(groupId) {
      const index = this.admin.contentOpenGroups.indexOf(groupId);
      if (index === -1) this.admin.contentOpenGroups.push(groupId);
      else this.admin.contentOpenGroups.splice(index, 1);
    },

    closeContentCopy() {
      const state = this.admin.copyDestination;
      state.open = false;
      state.request++;
    },

    async loadContentCopyQuizzes() {
      const state = this.admin.copyDestination;
      const request = ++state.request;
      const sourceId = this.admin.contentSelectedQuiz?.id;
      state.loading = true;
      state.error = '';
      try {
        const data = await api.get('admin.quiz_list', {
          page: state.page, limit: 10, search: state.search.trim(), exclude_id: sourceId,
        });
        if (request !== state.request || state !== this.admin.copyDestination) return;
        state.quizzes = data.quizzes || [];
        state.total = Number(data.total) || 0;
      } catch (_) {
        if (request === state.request) state.error = 'Kuis tujuan gagal dimuat.';
      } finally {
        if (request === state.request) state.loading = false;
      }
    },

    openContentCopy() {
      const state = this.admin.copyDestination;
      Object.assign(state, { open: true, search: '', page: 1, total: 0, quizzes: [] });
      this.loadContentCopyQuizzes();
      this.$nextTick(() => this.$refs.contentCopySearch?.focus());
    },

    searchContentCopy: debounce(function() {
      if (this.admin.copyDestination.open) this.loadContentCopyQuizzes();
    }, 250),

    async loadAdminLiveChallenges(silent = false) {
      if (!silent) this.admin.liveChallenges.loading = true;
      try {
        const data = await api.get('admin.live_challenges');
        this.admin.liveChallenges.live = Array.isArray(data.live) ? data.live : [];
        this.admin.liveChallenges.history = Array.isArray(data.history) ? data.history : [];
      } catch (e) {
        if (!silent) this.showToast(e.message, 'error', '❌');
      } finally {
        if (!silent) this.admin.liveChallenges.loading = false;
      }
    },

    // ========== ANALISIS SOAL ==========
    async loadAnalysisData() {
      if (!this.admin.analysisQuizId) {
        this.admin.analysis = [];
        return;
      }
      this.admin.loading = true;
      try {
        const data = await api.get('admin.question_stats', { quiz_id: this.admin.analysisQuizId });
        this.admin.analysis = Array.isArray(data.data) ? data.data : (Array.isArray(data) ? data : []);
      } catch (e) {
        this.showToast(e.message, 'error', '❌');
      } finally {
        this.admin.loading = false;
      }
    },
    
    async editQuestionFromAnalysis(questionId, quizId) {
      const quiz = this.admin.quizPicker.find(q => q.id === quizId);
      this.admin.questionsQuizTitle = quiz ? quiz.title : '';
      this.admin.questionsQuizId = quizId; // Set the quiz ID for reloading correctly
      
      this.admin.loading = true;
      try {
        const qData = await api.get('question.list_all', { quiz_id: quizId });
        const questions = qData.questions || [];
        const q = questions.find(x => x.id == questionId);
        if (q) {
          this.openAdminModal('question_edit', {...q, options: q.options.map(o=>({...o}))});
        } else {
          this.showToast('Soal tidak ditemukan', 'error');
        }
      } catch (e) {
        this.showToast(e.message, 'error');
      } finally {
        this.admin.loading = false;
      }
    },

    // ---- Sort helpers (client-side, per page) ----
    sortAdmin(tab, key) {
      const s = this.admin.sort[tab];
      if (!s) return;
      if (s.key === key) {
        s.dir = s.dir === 'asc' ? 'desc' : 'asc';
      } else {
        s.key = key;
        s.dir = 'asc';
      }
    },

    sortedAdmin(tab, arr) {
      const s = this.admin.sort?.[tab];
      if (!s || !s.key) return arr;
      return [...arr].sort((a, b) => {
        let av = a[s.key] ?? '';
        let bv = b[s.key] ?? '';
        if (typeof av === 'string') { av = av.toLowerCase(); bv = (bv + '').toLowerCase(); }
        if (av < bv) return s.dir === 'asc' ? -1 : 1;
        if (av > bv) return s.dir === 'asc' ? 1 : -1;
        return 0;
      });
    },

    sortIcon(tab, key) {
      const s = this.admin.sort?.[tab];
      if (!s || s.key !== key) return '↕';
      return s.dir === 'asc' ? '↑' : '↓';
    },

    get selectedAdminQuestionsCount() {
      return this.admin.questionsAll?.filter(q => q._sel).length || 0;
    },

    toggleSelectAllQuestions(checked) {
      this.admin.questionsAll = this.admin.questionsAll.map(q => ({ ...q, _sel: checked }));
    },

    async copySelectedQuestionsTo(targetQuizId, targetTitle = null) {
      const sourceRequest = this.admin.questionListRequest;
      const selectedIds = this.admin.questionsAll.filter(q => q._sel).map(q => q.id);
      if (selectedIds.length === 0) return;
      
      const targetQuiz = this.admin.quizPicker.find(q => q.id === targetQuizId) || this.admin.contentQuizzes.find(q => q.id === targetQuizId);
      if (!confirm(`Yakin ingin menyalin ${selectedIds.length} soal terpilih ke quiz "${targetTitle || targetQuiz?.title || ''}"?`)) return;
      
      this.admin.loading = true;
      try {
        await api.post('question.copy_bulk', {
          question_ids: selectedIds,
          target_quiz_id: targetQuizId
        });
        this.showToast(`${selectedIds.length} soal berhasil disalin`, 'success', '📋');
        if (sourceRequest === this.admin.questionListRequest) this.toggleSelectAllQuestions(false);
      } catch (e) {
        this.showToast('Gagal menyalin soal: ' + e.message, 'error', '❌');
      } finally {
        this.admin.loading = false;
      }
    },
    async deleteSelectedQuestions() {
      const ids = this.admin.questionsAll.filter(q => q._sel).map(q => q.id);
      if (ids.length === 0) return;
      if (!confirm(`Yakin ingin menghapus ${ids.length} soal terpilih?`)) return;
      try {
        for (const id of ids) {
          await api.post('question.delete', { id });
        }
        this.showToast(`${ids.length} soal berhasil dihapus`, 'success', '🗑️');
        await this.reloadQuizQuestions();
      } catch (e) {
        this.showToast(e.message, 'error', '❌');
      }
    },

    // ---- Export Quiz Questions (PDF/Excel/Word) ----
    async exportQuizQuestions(format = 'pdf') {
      if (!this.admin.contentSelectedQuiz?.id) {
        this.showToast('Pilih quiz terlebih dahulu', 'warning', '⚠️');
        return;
      }

      const quizId = this.admin.contentSelectedQuiz.id;
      const quizTitle = this.admin.contentSelectedQuiz.title;

      try {
        this.admin.loading = true;
        const response = await api.get('admin.quiz_export', { id: quizId });
        const exportData = response;

        if (format === 'pdf') {
          await this.exportQuizAsPDF(exportData, quizTitle);
        } else if (format === 'excel') {
          await this.exportQuizAsExcel(exportData, quizTitle);
        } else if (format === 'word') {
          await this.exportQuizAsWord(exportData, quizTitle);
        }
      } catch (e) {
        console.error('Export error:', e);
        this.showToast(e.message || `Gagal export soal sebagai ${format.toUpperCase()}`, 'error', '❌');
      } finally {
        this.admin.loading = false;
      }
    },

    // ---- Export as PDF ----
    async exportQuizAsPDF(exportData, quizTitle) {
      // Generate PDF using html2pdf library
      if (typeof html2pdf === 'undefined') {
        // Fallback: download as JSON if html2pdf not available
        this.exportAsJSON(exportData, quizTitle);
        this.showToast('Export JSON berhasil (library PDF tidak tersedia)', 'success', '📥');
        return;
      }

      // Create HTML content for PDF
      const htmlContent = this.generatePDFContent(exportData);

      // Configure html2pdf options
      const opt = {
        margin: 10,
        filename: `${quizTitle.replace(/[^a-z0-9]/gi, '_')}_soal.pdf`,
        image: { type: 'jpeg', quality: 0.98 },
        html2canvas: { scale: 2 },
        jsPDF: { orientation: 'portrait', unit: 'mm', format: 'a4' },
      };

      // Generate and download PDF
      html2pdf().set(opt).from(htmlContent).save();
      this.showToast('Export PDF berhasil', 'success', '📄');
    },

    // ---- Export as Excel ----
    async exportQuizAsExcel(exportData, quizTitle) {
      if (typeof XLSX === 'undefined') {
        this.showToast('Library Excel tidak tersedia', 'error', '❌');
        return;
      }

      const { quiz, questions } = exportData;
      const filename = `${quizTitle.replace(/[^a-z0-9]/gi, '_')}_soal`;

      // Prepare sheets
      const sheets = {};

      // Sheet 1: Quiz Info
      const infoSheet = [
        ['INFORMASI QUIZ'],
        [],
        ['Judul', quiz.title],
        ['Kategori', quiz.category_name || '-'],
        ['Total Soal', quiz.total_questions],
        ['Tingkat Kesulitan', quiz.difficulty === 'easy' ? 'Mudah' : quiz.difficulty === 'medium' ? 'Sedang' : 'Sulit'],
        ['Waktu Limit (menit)', Math.ceil(quiz.time_limit / 60)],
        ['Nilai Kelulusan (%)', quiz.passing_score],
        ['Deskripsi', quiz.description || '-'],
        ['Diekspor pada', new Date().toLocaleString('id-ID')],
      ];
      sheets['Info'] = infoSheet;

      // Sheet 2: Soal & Jawaban
      const questionsSheet = [];
      questionsSheet.push([
        'No. Soal', 'Soal', 'Poin', 'Opsi A', 'Opsi B', 'Opsi C', 'Opsi D', 'Opsi E', 
        'Jawaban Benar', 'Penjelasan'
      ]);

      questions.forEach((q, idx) => {
        const options = ['', '', '', '', ''];
        const labels = ['A', 'B', 'C', 'D', 'E'];
        let correctLabel = '';

        q.options.forEach((opt, oIdx) => {
          if (oIdx < 5) {
            options[oIdx] = opt.option_text;
            if (opt.is_correct) {
              correctLabel = opt.label;
            }
          }
        });

        questionsSheet.push([
          idx + 1,
          q.question_text,
          q.points || '-',
          options[0] || '',
          options[1] || '',
          options[2] || '',
          options[3] || '',
          options[4] || '',
          correctLabel,
          q.explanation || '-'
        ]);
      });
      sheets['Soal'] = questionsSheet;

      // Create workbook
      const wb = XLSX.utils.book_new();

      // Add sheets
      Object.keys(sheets).forEach(sheetName => {
        const ws = XLSX.utils.aoa_to_sheet(sheets[sheetName]);
        
        // Set column widths
        const maxWidth = 50;
        const colWidths = [];
        sheets[sheetName].forEach(row => {
          row.forEach((cell, idx) => {
            const cellLength = String(cell || '').length;
            colWidths[idx] = Math.min(Math.max(colWidths[idx] || 0, cellLength + 2), maxWidth);
          });
        });
        ws['!cols'] = colWidths.map(w => ({ wch: w }));

        XLSX.utils.book_append_sheet(wb, ws, sheetName);
      });

      // Save file
      XLSX.writeFile(wb, `${filename}.xlsx`);
      this.showToast('Export Excel berhasil', 'success', '📊');
    },

    // ---- Export as Word ----
    async exportQuizAsWord(exportData, quizTitle) {
      if (typeof JSZip === 'undefined') {
        this.showToast('Library Word tidak tersedia', 'error', '❌');
        return;
      }

      const { quiz, questions } = exportData;
      const filename = `${quizTitle.replace(/[^a-z0-9]/gi, '_')}_soal`;

      try {
        // Generate HTML content untuk Word
        const htmlContent = this.generateWordContent(exportData);

        // Create DOCX structure using JSZip
        const zip = new JSZip();

        // Add document.xml
        zip.folder('word').file('document.xml', htmlContent);

        // Add _rels/.rels
        const relsContent = `<?xml version="1.0" encoding="UTF-8" standalone="yes"?>
<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">
  <Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" Target="word/document.xml"/>
</Relationships>`;
        zip.folder('_rels').file('.rels', relsContent);

        // Add [Content_Types].xml
        const contentTypesContent = `<?xml version="1.0" encoding="UTF-8" standalone="yes"?>
<Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types">
  <Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/>
  <Default Extension="xml" ContentType="application/xml"/>
  <Override PartName="/word/document.xml" ContentType="application/vnd.openxmlformats-officedocument.wordprocessingml.document.main+xml"/>
</Types>`;
        zip.file('[Content_Types].xml', contentTypesContent);

        // Add word/_rels/document.xml.rels
        const wordRelsContent = `<?xml version="1.0" encoding="UTF-8" standalone="yes"?>
<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">
</Relationships>`;
        zip.folder('word/_rels').file('document.xml.rels', wordRelsContent);

        // Generate BLOB and download
        const blob = await zip.generateAsync({ type: 'blob' });
        const url = URL.createObjectURL(blob);
        const link = document.createElement('a');
        link.href = url;
        link.download = `${filename}.docx`;
        document.body.appendChild(link);
        link.click();
        document.body.removeChild(link);
        URL.revokeObjectURL(url);

        this.showToast('Export Word berhasil', 'success', '📝');
      } catch (e) {
        console.error('Word export error:', e);
        this.showToast('Gagal membuat file Word: ' + e.message, 'error', '❌');
      }
    },

    // Generate Word XML content
    generateWordContent(exportData) {
      const { quiz, questions } = exportData;
      
      // Escape XML special characters
      const escapeXml = (str) => {
        if (!str) return '';
        return String(str)
          .replace(/&/g, '&amp;')
          .replace(/</g, '&lt;')
          .replace(/>/g, '&gt;')
          .replace(/"/g, '&quot;')
          .replace(/'/g, '&apos;');
      };

      let body = '';

      // Title
      body += `<w:p>
        <w:pPr>
          <w:jc w:val="center"/>
          <w:spacing w:before="0" w:after="200"/>
          <w:pStyle w:val="Heading1"/>
        </w:pPr>
        <w:r>
          <w:rPr>
            <w:b/>
            <w:sz w:val="32"/>
          </w:rPr>
          <w:t>${escapeXml(quiz.title)}</w:t>
        </w:r>
      </w:p>`;

      // Category
      body += `<w:p>
        <w:pPr>
          <w:jc w:val="center"/>
          <w:spacing w:before="0" w:after="400"/>
        </w:pPr>
        <w:r>
          <w:rPr>
            <w:color w:val="666666"/>
          </w:rPr>
          <w:t>Kategori: ${escapeXml(quiz.category_name || '-')}</w:t>
        </w:r>
      </w:p>`;

      // Quiz info table
      body += `<w:tbl>
        <w:tblPr>
          <w:tblW w:w="9000" w:type="auto"/>
          <w:tblBorders>
            <w:top w:val="single" w:sz="12" w:space="0" w:color="000000"/>
            <w:left w:val="single" w:sz="12" w:space="0" w:color="000000"/>
            <w:bottom w:val="single" w:sz="12" w:space="0" w:color="000000"/>
            <w:right w:val="single" w:sz="12" w:space="0" w:color="000000"/>
            <w:insideH w:val="single" w:sz="12" w:space="0" w:color="000000"/>
            <w:insideV w:val="single" w:sz="12" w:space="0" w:color="000000"/>
          </w:tblBorders>
        </w:tblPr>
        <w:tr>
          <w:tc>
            <w:tcPr><w:tcW w:w="2250" w:type="dxa"/></w:tcPr>
            <w:p><w:r><w:rPr><w:b/></w:rPr><w:t>Total Soal:</w:t></w:r></w:p>
          </w:tc>
          <w:tc>
            <w:tcPr><w:tcW w:w="2250" w:type="dxa"/></w:tcPr>
            <w:p><w:r><w:t>${quiz.total_questions}</w:t></w:r></w:p>
          </w:tc>
          <w:tc>
            <w:tcPr><w:tcW w:w="2250" w:type="dxa"/></w:tcPr>
            <w:p><w:r><w:rPr><w:b/></w:rPr><w:t>Tingkat Kesulitan:</w:t></w:r></w:p>
          </w:tc>
          <w:tc>
            <w:tcPr><w:tcW w:w="2250" w:type="dxa"/></w:tcPr>
            <w:p><w:r><w:t>${quiz.difficulty === 'easy' ? 'Mudah' : quiz.difficulty === 'medium' ? 'Sedang' : 'Sulit'}</w:t></w:r></w:p>
          </w:tc>
        </w:tr>
        <w:tr>
          <w:tc>
            <w:tcPr><w:tcW w:w="2250" w:type="dxa"/></w:tcPr>
            <w:p><w:r><w:rPr><w:b/></w:rPr><w:t>Waktu Limit:</w:t></w:r></w:p>
          </w:tc>
          <w:tc>
            <w:tcPr><w:tcW w:w="2250" w:type="dxa"/></w:tcPr>
            <w:p><w:r><w:t>${Math.ceil(quiz.time_limit / 60)} menit</w:t></w:r></w:p>
          </w:tc>
          <w:tc>
            <w:tcPr><w:tcW w:w="2250" w:type="dxa"/></w:tcPr>
            <w:p><w:r><w:rPr><w:b/></w:rPr><w:t>Nilai Kelulusan:</w:t></w:r></w:p>
          </w:tc>
          <w:tc>
            <w:tcPr><w:tcW w:w="2250" w:type="dxa"/></w:tcPr>
            <w:p><w:r><w:t>${quiz.passing_score}%</w:t></w:r></w:p>
          </w:tc>
        </w:tr>
      </w:tbl>`;

      // Description
      if (quiz.description) {
        body += `<w:p>
          <w:pPr>
            <w:spacing w:before="400" w:after="400"/>
            <w:pStyle w:val="Normal"/>
          </w:pPr>
          <w:r>
            <w:rPr>
              <w:i/>
              <w:color w:val="666666"/>
            </w:rPr>
            <w:t>Deskripsi: ${escapeXml(quiz.description)}</w:t>
          </w:r>
        </w:p>`;
      }

      // Questions
      questions.forEach((q, idx) => {
        // Question heading
        body += `<w:p>
          <w:pPr>
            <w:spacing w:before="400" w:after="200"/>
            <w:pStyle w:val="Heading2"/>
          </w:pPr>
          <w:r>
            <w:rPr>
              <w:b/>
              <w:sz w:val="24"/>
            </w:rPr>
            <w:t>Soal ${idx + 1}${q.points ? ` (${q.points} poin)` : ''}</w:t>
          </w:r>
        </w:p>`;

        // Question text
        body += `<w:p>
          <w:pPr>
            <w:spacing w:before="0" w:after="200"/>
            <w:ind w:left="720"/>
          </w:pPr>
          <w:r>
            <w:t>${escapeXml(q.question_text)}</w:t>
          </w:r>
        </w:p>`;

        // Options
        q.options.forEach((opt, oIdx) => {
          const isCorrect = opt.is_correct;
          body += `<w:p>
            <w:pPr>
              <w:spacing w:before="0" w:after="100"/>
              <w:ind w:left="1440" w:hanging="360"/>
              <w:numPr>
                <w:ilvl w:val="0"/>
                <w:numId w:val="1"/>
              </w:numPr>
            </w:pPr>
            <w:r>
              <w:rPr>
                ${isCorrect ? '<w:b/>' : ''}
                ${isCorrect ? '<w:color w:val="10B981"/>' : ''}
              </w:rPr>
              <w:t>${opt.label}. ${escapeXml(opt.option_text)}${isCorrect ? ' ✓ (Jawaban Benar)' : ''}</w:t>
            </w:r>
          </w:p>`;
        });

        // Explanation
        if (q.explanation) {
          body += `<w:p>
            <w:pPr>
              <w:spacing w:before="200" w:after="200"/>
              <w:ind w:left="720"/>
              <w:pStyle w:val="Normal"/>
            </w:pPr>
            <w:r>
              <w:rPr>
                <w:i/>
                <w:color w:val="F59E0B"/>
              </w:rPr>
              <w:t>Penjelasan: ${escapeXml(q.explanation)}</w:t>
            </w:r>
          </w:p>`;
        }

        body += '<w:p><w:pPr><w:spacing w:before="0" w:after="0"/></w:pPr></w:p>';
      });

      // Footer
      body += `<w:p>
        <w:pPr>
          <w:jc w:val="center"/>
          <w:spacing w:before="400" w:after="0"/>
          <w:pStyle w:val="Normal"/>
        </w:pPr>
        <w:r>
          <w:rPr>
            <w:sz w:val="18"/>
            <w:color w:val="999999"/>
          </w:rPr>
          <w:t>Diekspor pada: ${new Date().toLocaleString('id-ID')}</w:t>
        </w:r>
      </w:p>`;

      // Complete XML document
      const xml = `<?xml version="1.0" encoding="UTF-8" standalone="yes"?>
<w:document xmlns:w="http://schemas.openxmlformats.org/wordprocessingml/2006/main"
            xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships"
            xmlns:wp="http://schemas.openxmlformats.org/drawingml/2006/wordprocessingDrawing"
            xmlns:a="http://schemas.openxmlformats.org/drawingml/2006/main">
  <w:body>
    ${body}
  </w:body>
</w:document>`;

      return xml;
    },

    // Generate HTML content for PDF
    generatePDFContent(exportData) {
      const { quiz, questions } = exportData;
      const esc = (str) => String(str ?? '')
        .replace(/&/g, '&amp;')
        .replace(/</g, '&lt;')
        .replace(/>/g, '&gt;')
        .replace(/"/g, '&quot;')
        .replace(/'/g, '&#39;');

      let html = `
        <div style="font-family: Arial, sans-serif; line-height: 1.6; color: #333;">
          <!-- Header -->
          <div style="text-align: center; margin-bottom: 30px; border-bottom: 2px solid #333; padding-bottom: 15px;">
            <h1 style="margin: 0; color: #1f2937;">${esc(quiz.title)}</h1>
            <p style="margin: 5px 0; color: #6b7280; font-size: 14px;">${esc(quiz.category_name || 'Kategori tidak ditentukan')}</p>
          </div>

          <!-- Quiz Info -->
          <div style="margin-bottom: 20px; padding: 10px; background-color: #f3f4f6; border-radius: 5px;">
            <table style="width: 100%; font-size: 12px;">
              <tr>
                <td style="width: 50%;"><strong>Total Soal:</strong> ${esc(quiz.total_questions)}</td>
                <td style="width: 50%;"><strong>Tingkat Kesulitan:</strong> ${quiz.difficulty === 'easy' ? 'Mudah' : quiz.difficulty === 'medium' ? 'Sedang' : 'Sulit'}</td>
              </tr>
              <tr>
                <td><strong>Waktu Limit:</strong> ${Math.ceil((quiz.time_limit || 0) / 60)} menit</td>
                <td><strong>Nilai Kelulusan:</strong> ${esc(quiz.passing_score)}%</td>
              </tr>
            </table>
          </div>

          ${quiz.description ? `<div style="margin-bottom: 20px; padding: 10px; background-color: #f0f9ff; border-left: 4px solid #3b82f6;"><strong>Deskripsi:</strong><br/>${esc(quiz.description)}</div>` : ''}

          <!-- Questions -->
          <div style="page-break-after: always;"></div>
      `;

      questions.forEach((q, idx) => {
        html += `
          <div style="margin-bottom: 25px; page-break-inside: avoid;">
            <div style="margin-bottom: 8px;">
              <h3 style="margin: 0; color: #1f2937; font-size: 14px;">
                <strong>Soal ${idx + 1}${q.points ? ` (${esc(q.points)} poin)` : ''}</strong>
              </h3>
              <div style="margin-top: 8px; padding: 8px; background-color: #f9fafb; border-left: 3px solid #3b82f6;">
                ${esc(q.question_text)}
              </div>
            </div>

            <!-- Options -->
            <div style="margin-left: 15px;">
              ${q.options.map((opt, oIdx) => `
                <div style="margin-bottom: 5px; font-size: 12px;">
                  <strong>${esc(opt.label)}.</strong> ${esc(opt.option_text)}
                  ${opt.is_correct ? '<span style="color: #10b981; margin-left: 10px;"><strong>✓ Jawaban Benar</strong></span>' : ''}
                </div>
              `).join('')}
            </div>

            <!-- Explanation -->
            ${q.explanation ? `
              <div style="margin-top: 10px; padding: 8px; background-color: #fef3c7; border-left: 3px solid #f59e0b; font-size: 12px;">
                <strong>Penjelasan:</strong><br/>
                ${esc(q.explanation)}
              </div>
            ` : ''}
          </div>
        `;
      });

      html += `
          <!-- Footer -->
          <div style="margin-top: 30px; padding-top: 15px; border-top: 1px solid #d1d5db; text-align: center; font-size: 11px; color: #9ca3af;">
            <p>Diekspor pada: ${new Date().toLocaleString('id-ID')}</p>
          </div>
        </div>
      `;

      return html;
    },

    // Fallback: Export as JSON
    exportAsJSON(data, filename) {
      const jsonStr = JSON.stringify(data, null, 2);
      const blob = new Blob([jsonStr], { type: 'application/json' });
      const url = URL.createObjectURL(blob);
      const link = document.createElement('a');
      link.href = url;
      link.download = `${filename.replace(/[^a-z0-9]/gi, '_')}_soal.json`;
      document.body.appendChild(link);
      link.click();
      document.body.removeChild(link);
      URL.revokeObjectURL(url);
    },

    // ---- Review attempts per quiz ----
    async toggleReviewExpand(quizId) {
      if (this.admin.review.expandedId === quizId) {
        this.admin.review.expandedId = null;
        return;
      }
      this.admin.review.expandedId = quizId;
      await this.loadReviewAttempts(quizId, 1);
    },

    async loadReviewAttempts(quizId, page = 1) {
      if (!this.admin.review.attempts[quizId]) {
        this.admin.review.attempts[quizId] = { data: [], total: 0, page: 1, loading: false };
      }
      const state = this.admin.review.attempts[quizId];
      state.loading = true;
      state.page    = page;
      try {
        const resp  = await api.getFull('admin.quiz_attempts', { quiz_id: quizId, page, limit: 10 });
        state.data  = resp.data  || [];
        state.total = resp.meta?.total || 0;
      } catch (e) {
        this.showToast(e.message, 'error', '❌');
      } finally {
        state.loading = false;
      }
    },

    async loadAdminQuestions(quizId, quizTitle) {
      this.admin.questionsQuizId    = quizId;
      this.admin.questionsQuizTitle = quizTitle;
      this.admin.loading = true;
      try {
        this.admin.questions = await api.get('question.list', { quiz_id: quizId });
      } catch (e) {
        this.showToast(e.message, 'error', '❌');
      } finally {
        this.admin.loading = false;
      }
    },

    openAdminModal(type, data = {}) {
      this.admin.modal = { show: true, type };
      if (type === 'user_create') {
        this.admin.form = { name: '', email: '', password: '', role: 'pelajar', is_active: true, _showPassword: false };
      } else if (type === 'user_reset_password') {
        this.admin.form = { id: data.id, name: data.name || '', email: data.email || '', password: '', password_confirm: '', _showPassword: false };
      } else {
        this.admin.form = { ...data };
      }
      // Jika menambah quiz saat kategori sedang aktif, otomatis set category_id
      if (type === 'quiz_create' && !this.admin.form.category_id && this.admin.contentCategoryFilter) {
        this.admin.form.category_id = Number(this.admin.contentCategoryFilter);
      }
      this.admin.formError = '';
      // Pastikan groups sudah dimuat untuk dropdown di form kategori
      if ((type === 'category_create' || type === 'category_edit') && !this.admin.groups.length) {
        api.get('admin.group_list').then(d => {
          this.admin.groups = d.groups || [];
        }).catch(() => {});
      }
    },

    generateAdminPassword() {
      const chars = 'ABCDEFGHJKLMNPQRSTUVWXYZabcdefghjkmnpqrstuvwxyz23456789!@#$';
      let pwd = '';
      for (let i = 0; i < 10; i++) {
        pwd += chars.charAt(Math.floor(Math.random() * chars.length));
      }
      this.admin.form.password = pwd;
      this.admin.form.password_confirm = pwd;
      this.admin.form._showPassword = true;
    },

    closeAdminModal() {
      this.$refs.adminFormDialog?.close();
      this.admin.modal.show = false;
      this.admin.form = {};
      this.admin.formError = '';
    },

    async saveAdminForm() {
      const { type } = this.admin.modal;
      const f = this.admin.form;
      this.admin.formError = '';
      if ((type === 'quiz_create' || type === 'quiz_edit') && (f.title || '').trim().length < 3) {
        this.admin.formError = 'Judul kuis wajib diisi, minimal 3 karakter.';
        this.$refs.adminQuizTitle?.focus();
        return;
      }
      if (type === 'user_create') {
        if ((f.name || '').trim().length < 2) {
          this.admin.formError = 'Nama wajib diisi, minimal 2 karakter.';
          return;
        }
        if (!/^[^\s@]+@[^\s@]+\.[^\s@]+$/.test((f.email || '').trim())) {
          this.admin.formError = 'Format email tidak valid.';
          return;
        }
        if ((f.password || '').length < 6) {
          this.admin.formError = 'Password minimal 6 karakter.';
          return;
        }
      }
      if (type === 'user_reset_password') {
        if ((f.password || '').length < 6) {
          this.admin.formError = 'Password baru minimal 6 karakter.';
          return;
        }
        if (f.password !== f.password_confirm) {
          this.admin.formError = 'Konfirmasi password tidak cocok.';
          return;
        }
      }
      this.admin.loading = true;
      try {
        if (type === 'group_create') {
          await api.post('admin.group_create', f);
          this.showToast('Rumpun berhasil dibuat', 'success', '✅');
        } else if (type === 'group_edit') {
          await api.put('admin.group_update', f.id, f);
          this.showToast('Rumpun berhasil diperbarui', 'success', '✅');
        } else if (type === 'quiz_create' || type === 'quiz_edit') {
          // Jika kategori baru perlu dibuat terlebih dahulu
          if (f._newCat) {
            const categoryName = (f._newCatName || '').trim();
            if (categoryName.length < 2) {
              this.admin.formError = 'Nama kategori baru wajib diisi, minimal 2 karakter.';
              this.$refs.adminNewCategory?.focus();
              return;
            }
            const newCat = await api.post('admin.category_create', { name: categoryName });
            f.category_id = Number(newCat.id);
            f._newCat = false;
            this.admin.categories = await api.get('admin.category_list');
          }
          if (!f.category_id) {
            this.admin.formError = 'Pilih kategori atau buat kategori baru.';
            this.$refs.adminQuizCategory?.focus();
            return;
          }
          if (type === 'quiz_create') {
            const newQuiz = await api.post('admin.quiz_create', f);
            this.showToast('Quiz berhasil dibuat', 'success', '✅');
            this.closeAdminModal();
            const isContentPage = this.admin.tab === 'content' || this.currentRoute === '/admin/content';
            if (isContentPage) {
              await this.loadAdminTab('content');
              if (newQuiz && newQuiz.category_id) {
                const catId = Number(newQuiz.category_id);
                this.admin.contentCategoryFilter = catId;
                this.admin.contentPage = 1;
                this.admin.contentSearch = '';
                await this.loadContentQuizzes();
                const catObj = (this.admin.categories || []).find(c => Number(c.id) === catId);
                if (catObj && catObj.group_id && !this.admin.contentOpenGroups.includes(catObj.group_id)) {
                  this.admin.contentOpenGroups.push(catObj.group_id);
                }
              }
              const created = (this.admin.contentQuizzes || []).find(q => Number(q.id) === Number(newQuiz?.id)) || newQuiz;
              await this.selectContentQuiz(created);
            } else {
              await this.loadAdminTab(this.admin.tab);
              await this.openQuizQuestions(newQuiz);
            }
            return;
          } else {
            await api.put('admin.quiz_update', f.id, f);
            this.showToast('Quiz berhasil diperbarui', 'success', '✅');
            if (this.admin.contentSelectedQuiz?.id === f.id) {
              this.admin.contentSelectedQuiz = { ...this.admin.contentSelectedQuiz, ...f };
            }
          }
        } else if (type === 'category_create') {
          await api.post('admin.category_create', f);
          this.showToast('Kategori berhasil dibuat', 'success', '✅');
        } else if (type === 'category_edit') {
          await api.put('admin.category_update', f.id, f);
          this.showToast('Kategori berhasil diperbarui', 'success', '✅');
        } else if (type === 'user_create') {
          await api.post('admin.user_create', {
            name: f.name,
            email: f.email,
            password: f.password,
            role: f.role || 'pelajar',
            is_active: f.is_active ? 1 : 0,
          });
          this.showToast('Akun berhasil dibuat', 'success', '✅');
        } else if (type === 'user_reset_password') {
          await api.post('admin.user_reset_password', {
            id: f.id,
            password: f.password,
          });
          this.showToast('Password berhasil direset', 'success', '🔑');
        } else if (type === 'user_edit') {
          await api.put('admin.user_update', f.id, f);
          this.showToast('User berhasil diperbarui', 'success', '✅');
        } else if (type === 'question_create') {
          await api.post('question.create', f);
          this.showToast('Soal berhasil ditambahkan', 'success', '✅');
          await this.reloadQuizQuestions();
        } else if (type === 'question_edit') {
          await api.post('question.update', f);
          this.showToast('Soal berhasil diperbarui', 'success', '✅');
          await this.reloadQuizQuestions();
          if (this.admin.tab === 'analysis') {
            await this.loadAnalysisData();
          }
        }
        this.closeAdminModal();
        if (type !== 'question_create' && type !== 'question_edit') {
          const tabToLoad = (this.currentRoute === '/admin/content') ? 'content' : this.admin.tab;
          await this.loadAdminTab(tabToLoad);
        }
      } catch (e) {
        this.admin.formError = e.message;
      } finally {
        this.admin.loading = false;
      }
    },

    
    async duplicateAdminQuiz(id) {
      if (!confirm('Yakin ingin menduplikat quiz ini?')) return false;
      this.admin.loading = true;
      try {
        const res = await api.post('admin.quiz_duplicate', { id });
        this.showToast('Quiz berhasil diduplikasi', 'success', '📑');
        await this.loadAdminTab(this.admin.tab);
      } catch (e) {
        this.showToast('Gagal menduplikat quiz: ' + e.message, 'error', '❌');
      } finally {
        this.admin.loading = false;
      }
    },
    async deleteAdminItem(type, id) {
      if (!confirm('Yakin ingin menghapus item ini?')) return false;
      try {
        if (type === 'group')    await api.delete('admin.group_delete', id);
        if (type === 'quiz')     await api.delete('admin.quiz_delete', id);
        if (type === 'category') await api.delete('admin.category_delete', id);
        if (type === 'user')     await api.delete('admin.user_delete', id);
        if (type === 'question') {
          await api.post('question.delete', { id });
          this.showToast('Soal berhasil dihapus', 'success', '🗑️');
          await this.reloadQuizQuestions();
          if (this.admin.tab === 'analysis') await this.loadAnalysisData();
          return true;
        }
        this.showToast('Berhasil dihapus', 'success', '🗑️');
        await this.loadAdminTab(this.admin.tab);
        return true;
      } catch (e) {
        this.showToast(e.message, 'error', '❌');
        return false;
      }
    },

    async loginAsUser(user) {
      if (!confirm(`Login sebagai ${user.name}? Tab ini akan berubah menjadi sesi user tersebut.`)) return;
      try {
        await api.post('admin.user_login_as', { id: user.id });
        // Buka dashboard di tab baru (opsional, karena current tab juga berubah)
        window.open(window.location.origin + '/#/dashboard', '_blank');
        // Refresh current tab agar menyesuaikan sesi baru
        window.location.reload();
      } catch (e) {
        this.showToast(e.message, 'error', '❌');
      }
    },

    // ---- Group (Rumpun) assign modal ----
    openGroupAssignModal(group) {
      const assignedIds = (group.categories || []).map(c => c.id);
      this.admin.groupAssign = {
        show:     true,
        group:    group,
        selected: [...assignedIds],
      };
    },

    toggleGroupCategory(catId) {
      const idx = this.admin.groupAssign.selected.indexOf(catId);
      if (idx === -1) {
        this.admin.groupAssign.selected.push(catId);
      } else {
        this.admin.groupAssign.selected.splice(idx, 1);
      }
    },

    async saveGroupAssign() {
      const { group, selected } = this.admin.groupAssign;
      if (!group) return;
      this.admin.loading = true;
      try {
        await api.post('admin.group_assign', {
          group_id:     group.id,
          category_ids: selected,
        });
        this.admin.groupAssign.show = false;
        this.showToast('Kategori berhasil diperbarui', 'success', '✅');
        // Reload tab yang sedang aktif (content atau tab lain)
        await this.loadAdminTab(this.admin.tab);
      } catch (e) {
        this.showToast(e.message, 'error', '❌');
      } finally {
        this.admin.loading = false;
      }
    },

    // ---- Import soal dari File (Word/Excel) ----

    openImportFileModal() {
      const targetQuizId = this.currentRoute === '/admin/content'
        ? this.admin.contentSelectedQuiz?.id : this.admin.questionsQuizFilter;
      if (!targetQuizId) {
        this.showToast('Pilih filter quiz terlebih dahulu sebagai tujuan import', 'error', '❌');
        return;
      }
      this.admin.importFile = { show: true, loading: false, step: 1, questions: [], quizId: targetQuizId };
    },

    async parseImportFile() {
      const fileInput = document.getElementById('import-file-input');
      if (!fileInput || !fileInput.files[0]) {
        this.showToast('Pilih file terlebih dahulu', 'error', '❌');
        return;
      }
      this.admin.importFile.loading = true;
      try {
        const fd = new FormData();
        fd.append('file', fileInput.files[0]);
        const data = await api.upload('question.import_file_parse', fd);
        if (!data.questions || data.questions.length === 0) {
          this.showToast('Tidak ada soal yang terbaca. Periksa format file.', 'error', '❌');
          return;
        }
        this.admin.importFile.questions = data.questions.map(q => ({ ...q, _sel: true, has_key: q.has_key || false }));
        this.admin.importFile.step = 2;
      } catch (e) {
        this.showToast(e.message, 'error', '❌');
      } finally {
        this.admin.importFile.loading = false;
      }
    },

    async saveImportFile() {
      const sel = this.admin.importFile.questions.filter(q => q._sel);
      if (!sel.length) { this.showToast('Pilih minimal satu soal', 'error', '❌'); return; }
      if (!this.admin.importFile.quizId) { this.showToast('Pilih quiz tujuan import terlebih dahulu', 'error', '❌'); return; }

      // Cek soal yang belum memiliki kunci jawaban
      const noKey = sel.filter(q => !q.options.some(o => o.is_correct));
      if (noKey.length > 0) {
        const ok = confirm(`⚠️ ${noKey.length} soal belum memiliki kunci jawaban yang dipilih.\n\nSoal tersebut akan diimpor dengan kunci jawaban kosong. Lanjutkan?`);
        if (!ok) return;
      }

      this.admin.importFile.loading = true;
      try {
        const data = await api.post('question.import_save', {
          quiz_id:   this.admin.importFile.quizId,
          questions: sel.map(({ question_text, explanation, options }) => ({ question_text, explanation, options })),
        });
        this.admin.importFile.show = false;
        this.showToast(`${data.imported} soal berhasil diimpor`, 'success', '✅');
        await this.reloadQuizQuestions();
      } catch (e) {
        this.showToast(e.message, 'error', '❌');
      } finally {
        this.admin.importFile.loading = false;
      }
    },

    toggleAllImportFile(checked) {
      this.admin.importFile.questions = this.admin.importFile.questions.map(q => ({ ...q, _sel: checked }));
    },

    // Set kunci jawaban secara manual untuk soal tertentu di halaman analisis
    setImportCorrect(qIdx, optIdx) {
      const questions = this.admin.importFile.questions;
      const q = { ...questions[qIdx] };
      q.options = q.options.map((o, i) => ({ ...o, is_correct: i === optIdx ? 1 : 0 }));
      q.has_key = true;
      questions[qIdx] = q;
      this.admin.importFile.questions = [...questions];
    },

    // ---- Import soal dari QuizB ----

    async openImportQuizbModal(quizId = null) {
      const targetQuizId = quizId || (this.currentRoute === '/admin/content'
        ? this.admin.contentSelectedQuiz?.id : this.admin.questionsQuizFilter) || null;
      if (!targetQuizId && !this.admin.quizPicker.length) {
        try {
          const d = await api.get('admin.quiz_list', { limit: 500 });
          this.admin.quizPicker = d.quizzes || [];
        } catch (e) {
          this.showToast('Gagal memuat daftar quiz: ' + e.message, 'error', '❌');
        }
      }
      this.admin.importQuizb = {
        show: true, loading: true,
        themes: [], selectedThemeId: null,
        subthemes: [], selectedSubthemeId: null,
        titles: [], selectedTitleId: null, selectedTitleName: '',
        questions: [], selectedIds: [],
        quizId: targetQuizId,
      };
      try {
        const data = await api.get('question.browse_quizb');
        this.admin.importQuizb.themes = data.themes || [];
      } catch (e) {
        this.showToast(e.message, 'error', '❌');
        this.admin.importQuizb.show = false;
      } finally {
        this.admin.importQuizb.loading = false;
      }
    },

    onQuizbThemeChange() {
      const th = this.admin.importQuizb.themes.find(t => t.id == this.admin.importQuizb.selectedThemeId);
      this.admin.importQuizb.subthemes         = th ? th.subthemes : [];
      this.admin.importQuizb.selectedSubthemeId = null;
      this.admin.importQuizb.titles            = [];
      this.admin.importQuizb.selectedTitleId   = null;
      this.admin.importQuizb.questions         = [];
      this.admin.importQuizb.selectedIds       = [];
    },

    onQuizbSubthemeChange() {
      const sub = this.admin.importQuizb.subthemes.find(s => s.id == this.admin.importQuizb.selectedSubthemeId);
      this.admin.importQuizb.titles          = sub ? sub.titles : [];
      this.admin.importQuizb.selectedTitleId = null;
      this.admin.importQuizb.questions       = [];
      this.admin.importQuizb.selectedIds     = [];
    },

    async loadQuizbQuestions() {
      const tid = this.admin.importQuizb.selectedTitleId;
      if (!tid) return;
      const title = this.admin.importQuizb.titles.find(t => t.id == tid);
      this.admin.importQuizb.selectedTitleName = title ? title.title : '';
      this.admin.importQuizb.loading   = true;
      this.admin.importQuizb.questions = [];
      this.admin.importQuizb.selectedIds = [];
      try {
        const data = await api.get('question.browse_quizb', { title_id: tid });
        this.admin.importQuizb.questions   = data.questions || [];
        this.admin.importQuizb.selectedIds = (data.questions || []).map(q => q.id);
      } catch (e) {
        this.showToast(e.message, 'error', '❌');
      } finally {
        this.admin.importQuizb.loading = false;
      }
    },

    toggleQuizbQuestion(qId) {
      const idx = this.admin.importQuizb.selectedIds.indexOf(qId);
      if (idx === -1) this.admin.importQuizb.selectedIds.push(qId);
      else            this.admin.importQuizb.selectedIds.splice(idx, 1);
    },

    toggleAllQuizb(checked) {
      this.admin.importQuizb.selectedIds = checked
        ? this.admin.importQuizb.questions.map(q => q.id)
        : [];
    },

    async saveImportQuizb() {
      const ids = this.admin.importQuizb.selectedIds;
      if (!ids.length) { this.showToast('Pilih minimal satu soal', 'error', '❌'); return; }
      if (!this.admin.importQuizb.quizId) { this.showToast('Pilih quiz tujuan import terlebih dahulu', 'error', '❌'); return; }
      this.admin.importQuizb.loading = true;
      try {
        const data = await api.post('question.import_quizb', {
          quiz_id:      this.admin.importQuizb.quizId,
          question_ids: ids,
        });
        this.admin.importQuizb.show = false;
        this.showToast(`${data.imported} soal berhasil diimpor dari QuizB`, 'success', '✅');
        await this.reloadQuizQuestions();
      } catch (e) {
        this.showToast(e.message, 'error', '❌');
      } finally {
        this.admin.importQuizb.loading = false;
      }
    },


    // ---- Quiz questions sub-view ----
    async openQuizQuestions(quiz) {
      this.admin.questionsSourceTab  = 'quizzes';   // default; openContentQuizQuestions override di bawah
      this.admin.questionsQuizId     = quiz.id;
      this.admin.questionsQuizTitle  = quiz.title;
      this.admin.questionsQuizFilter = quiz.id;
      this.admin.questionsPage       = 1;
      this.admin.questionsSearch     = '';
      this.admin.quizzesView         = 'questions';
      await this.reloadQuizQuestions();
    },

    async reloadQuizQuestions() {
      const state = this.admin;
      const request = ++state.questionListRequest;
      const generation = this._privateGeneration;
      const quizId = state.questionsQuizFilter;
      const isContent = this.currentRoute === '/admin/content';
      const isCurrent = () => state.questionListRequest === request && state.questionsQuizFilter === quizId
        && this._privateGeneration === generation;
      if (isContent) {
        state.contentQuestionsLoading = true;
        state.contentQuestionsError = '';
        state.questionsAll = [];
        state.questionsTotal = 0;
        this.closeContentCopy();
      } else {
        state.loading = true;
      }
      try {
        const data = await api.get('question.list_all', {
          page: state.questionsPage,
          search: state.questionsSearch,
          quiz_id: quizId,
        });
        if (!isCurrent()) return;
        const total = Number(data.total) || 0;
        const lastPage = Math.max(1, Math.ceil(total / 20));
        if (isContent && state.questionsPage > lastPage) {
          state.questionsPage = lastPage;
          return await this.reloadQuizQuestions();
        }
        state.questionsAll = (data.questions || []).map(q => ({ ...q, _sel: false }));
        state.questionsTotal = total;
        if (!state.questionsSearch) {
          const quiz = state.contentQuizzes.find(q => Number(q.id) === Number(quizId));
          if (quiz) quiz.question_count = total;
        }
      } catch (e) {
        if (!isCurrent()) return;
        if (isContent) state.contentQuestionsError = 'Soal gagal dimuat.';
        else this.showToast(e.message, 'error', '❌');
      } finally {
        if (isCurrent()) {
          if (isContent) state.contentQuestionsLoading = false;
          else state.loading = false;
        }
      }
    },

    updateContentQuestionSearch(value) {
      this.admin.questionsSearch = value;
      this.admin.questionsPage = 1;
      this.admin.questionsAll = [];
      this.admin.questionsTotal = 0;
      this.admin.contentQuestionsLoading = true;
      this.admin.questionListRequest++;
      this.closeContentCopy();
      this.searchContentQuestions();
    },

    searchContentQuestions: debounce(function() {
      if (this.currentRoute === '/admin/content' && this.admin.contentSelectedQuiz) this.reloadQuizQuestions();
    }, 250),

    // ---- Buka Kelola Soal dari tab Content ----
    async openContentQuizQuestions(quiz) {
      this.admin.tab = 'quizzes';
      await this.openQuizQuestions(quiz);
      // Override setelah openQuizQuestions (yang default-nya set ke 'quizzes')
      this.admin.questionsSourceTab = 'content';
    },

    // ---- Kembali dari halaman soal ke tab sumber ----
    async backFromQuestions() {
      if (this.admin.questionsSourceTab === 'content') {
        this.admin.quizzesView = 'list';
        this.admin.questionsSearch = '';
        this.admin.questionsPage = 1;
        await this.loadAdminTab('content');
      } else {
        this.admin.quizzesView = 'list';
        this.admin.questionsSearch = '';
        this.admin.questionsPage = 1;
      }
    },

    // ---- Admin live search ----
    onAdminQuizSearch: debounce(async function(q) {
      this.admin.quizzesSearch = q;
      this.admin.quizzesPage   = 1;
      await this.loadAdminTab('quizzes');
    }, 300),

    onAdminUserSearch: debounce(async function(q) {
      this.admin.usersSearch = q;
      this.admin.usersPage   = 1;
      await this.loadAdminTab('users');
    }, 300),

    onAdminQuestionSearch: debounce(async function(q) {
      this.admin.questionsSearch = q;
      this.admin.questionsPage   = 1;
      await this.reloadQuizQuestions();
    }, 300),

    onAdminReviewSearch(q) {
      this.admin.review.search = q;
      this.admin.review.page   = 1;
    },

    // Client-side filter + sort + paginate for Review Soal tab
    filteredReview() {
      const search = (this.admin.review.search || '').toLowerCase();
      let data = this.admin.review.data;
      if (search) {
        data = data.filter(item => (item.title || '').toLowerCase().includes(search));
      }
      const s = this.admin.sort.review;
      if (s && s.key) {
        data = [...data].sort((a, b) => {
          let av = a[s.key] ?? '';
          let bv = b[s.key] ?? '';
          if (typeof av === 'string') { av = av.toLowerCase(); bv = (bv + '').toLowerCase(); }
          if (av < bv) return s.dir === 'asc' ? -1 : 1;
          if (av > bv) return s.dir === 'asc' ? 1 : -1;
          return 0;
        });
      }
      const pp   = this.admin.review.perPage;
      const page = this.admin.review.page;
      return data.slice((page - 1) * pp, page * pp);
    },

    reviewFilteredTotal() {
      const search = (this.admin.review.search || '').toLowerCase();
      if (!search) return this.admin.review.data.length;
      return this.admin.review.data.filter(item =>
        (item.title || '').toLowerCase().includes(search)
      ).length;
    },

    // ---- Activity Tracker (Halaman, Menu, Tombol) ----
    _activityQueue: [],
    _activityFlushTimer: null,
    _activityTrackerInitialized: false,
    _lastTrackedRoute: '',

    _getActivityVisitorId() {
      try {
        let vid = localStorage.getItem('quizb_visitor_id');
        if (!vid) {
          vid = 'v_' + Math.random().toString(36).slice(2, 10) + Date.now().toString(36);
          localStorage.setItem('quizb_visitor_id', vid);
        }
        return vid;
      } catch (_) {
        return '';
      }
    },

    initActivityTracker() {
      if (this._activityTrackerInitialized) return;
      this._activityTrackerInitialized = true;

      document.addEventListener('click', (e) => {
        if (this.user?.role === 'admin') return;
        const el = e.target?.closest?.('button, a, [role="button"], [data-track]');
        if (!el) return;

        const isNav = !!el.closest('nav, aside, [data-nav]')
          || (el.tagName === 'A' && (el.getAttribute('href') || '').startsWith('#/'));
        const rawLabel = el.getAttribute('data-track-label')
          || el.getAttribute('aria-label')
          || el.getAttribute('title')
          || el.innerText
          || el.textContent
          || '';
        const label = rawLabel.replace(/\s+/g, ' ').trim().slice(0, 120)
          || el.getAttribute('href')
          || el.id
          || el.tagName.toLowerCase();

        const meta = {};
        if (el.id) meta.id = el.id;
        const href = el.getAttribute('href');
        if (href && href !== '#') meta.href = href.slice(0, 160);

        this.trackActivity(
          isNav ? 'menu_click' : 'button_click',
          label,
          el.tagName.toLowerCase(),
          Object.keys(meta).length ? meta : null
        );
      }, true);

      document.addEventListener('visibilitychange', () => {
        if (document.visibilityState === 'hidden') {
          this.flushActivityQueue(true);
        }
      });
    },

    trackPageView(route) {
      if (this.user?.role === 'admin' || !route) return;
      if (this._lastTrackedRoute === route) return;
      this._lastTrackedRoute = route;
      this.trackActivity('page_view', 'Membuka halaman ' + route, 'route', {
        hash: window.location.hash || '',
      });
    },

    trackActivity(eventType, targetLabel, targetElement = '', meta = null) {
      if (this.user?.role === 'admin') return;
      this._activityQueue.push({
        event_type: eventType,
        page_route: this.currentRoute || '/',
        target_label: targetLabel,
        target_element: targetElement,
        meta,
      });
      if (this._activityQueue.length >= 10) {
        this.flushActivityQueue(false);
        return;
      }
      if (!this._activityFlushTimer) {
        this._activityFlushTimer = setTimeout(() => {
          this._activityFlushTimer = null;
          this.flushActivityQueue(false);
        }, 1800);
      }
    },

    async flushActivityQueue(useKeepalive = false) {
      if (this._activityFlushTimer) {
        clearTimeout(this._activityFlushTimer);
        this._activityFlushTimer = null;
      }
      if (!this._activityQueue.length || this.user?.role === 'admin') return;
      const events = this._activityQueue.splice(0, 25);
      const payload = JSON.stringify({ events, visitor_id: this._getActivityVisitorId() });
      const sendBatch = async (csrfToken) => fetch(`${API_BASE}?action=activity.track`, {
        method: 'POST',
        headers: {
          'Content-Type': 'application/json',
          'X-CSRF-Token': csrfToken || '',
        },
        body: payload,
        credentials: 'same-origin',
        keepalive: useKeepalive,
      });

      try {
        let token = api._csrfToken || await api._getToken();
        let res = await sendBatch(token);
        if (res.status === 403 && !useKeepalive) {
          api._csrfToken = null;
          token = await api._getToken();
          if (token) {
            res = await sendBatch(token);
          }
        }
        if (!res.ok) {
          throw new Error('HTTP ' + res.status);
        }
      } catch (_) {
        // Kembalikan event ke antrean (dibatasi agar tidak membengkak) jika pengiriman gagal
        if (!useKeepalive && this._activityQueue.length < 50) {
          this._activityQueue = events.concat(this._activityQueue).slice(0, 50);
        }
      }
    },

    // ---- User Activity Log Modal ----
    async openUserActivityModal(u) {
      const ua = this.admin.userActivity;
      ua.user = u;
      ua.tab = 'activities';
      ua.page = 1;
      ua.eventType = 'all';
      ua.search = '';
      ua.logs = [];
      ua.summary = { total_all: 0, page_views: 0, menu_clicks: 0, button_clicks: 0, last_activity_at: null };
      ua.show = true;
      await this.loadUserActivities(1);
    },

    async switchUserActivityTab(tab) {
      const ua = this.admin.userActivity;
      ua.tab = tab;
      if (tab === 'history' && ua.user) {
        await this.loadUserHistory(ua.user, true);
      }
    },

    async loadUserActivities(page = 1) {
      const ua = this.admin.userActivity;
      if (!ua.user?.id) return;
      ua.page = page;
      ua.loading = true;
      try {
        const data = await api.get('admin.user_activities', {
          user_id: ua.user.id,
          page,
          limit: ua.perPage,
          event_type: ua.eventType,
          search: ua.search || '',
        });
        ua.logs = data.data || [];
        ua.summary = data.summary || { total_all: 0, page_views: 0, menu_clicks: 0, button_clicks: 0, last_activity_at: null };
        ua.total = data.meta?.total || 0;
        ua.totalPages = data.meta?.total_pages || 1;
      } catch (e) {
        this.showToast(e.message, 'error', '❌');
      } finally {
        ua.loading = false;
      }
    },

    onUserActivitySearch: debounce(function() {
      this.loadUserActivities(1);
    }, 300),

    // ---- Global Click & Page Track Page ----
    async loadAdminActivityTrack(page = 1) {
      const at = this.admin.activityTrack;
      at.page = page;
      at.loading = true;
      try {
        const data = await api.get('admin.activity_track_list', {
          page,
          limit: at.perPage,
          event_type: at.eventType,
          user_type: at.userType,
          search: at.search || '',
          date: at.date || '',
          route: at.route || '',
        });
        at.logs       = data.data || [];
        at.summary    = data.summary || { total_all: 0, page_views: 0, menu_clicks: 0, button_clicks: 0, unique_users: 0, today_count: 0 };
        at.topPages   = data.top_pages || [];
        at.topClicks  = data.top_clicks || [];
        at.total      = data.meta?.total || 0;
        at.totalPages = data.meta?.total_pages || 1;
      } catch (e) {
        this.showToast(e.message, 'error', '❌');
      } finally {
        at.loading = false;
      }
    },

    onAdminActivityTrackSearch: debounce(function() {
      this.loadAdminActivityTrack(1);
    }, 300),

    resetAdminActivityTrackFilters() {
      const at = this.admin.activityTrack;
      at.search = '';
      at.eventType = 'all';
      at.userType = 'all';
      at.date = '';
      at.route = '';
      this.loadAdminActivityTrack(1);
    },

    // User history modal
    async loadUserHistory(u, embedded = false) {
      // Reset — jika user berbeda, ambil ulang semua data
      const uh = this.admin.userHistory;
      if ((!uh.show && !embedded) || uh.user?.id !== u.id) {
        uh.user        = u;
        uh.page        = 1;
        uh.allAttempts = [];
        uh.sort        = { key: '', dir: 'asc' };
      }
      if (!embedded) uh.show = true;
      uh.loading = true;
      try {
        // Ambil SEMUA data sekaligus — sort & paginate sepenuhnya di client
        const resp     = await api.getFull('admin.user_history', { user_id: u.id, page: 1, limit: 9999 });
        uh.allAttempts = resp.data || [];
      } catch (e) {
        this.showToast(e.message, 'error', '❌');
      } finally {
        uh.loading = false;
      }
    },

    sortUserHistory(key) {
      const s = this.admin.userHistory.sort;
      if (s.key === key) { s.dir = s.dir === 'asc' ? 'desc' : 'asc'; }
      else               { s.key = key; s.dir = 'asc'; }
      this.admin.userHistory.page = 1; // reset ke hal.1 setelah sort
    },

    sortIconUH(key) {
      const s = this.admin.userHistory.sort;
      if (s.key !== key) return '↕';
      return s.dir === 'asc' ? '↑' : '↓';
    },

    sortedUserHistory() {
      const uh = this.admin.userHistory;
      const s  = uh.sort;
      let data = uh.allAttempts;
      if (s.key) {
        data = [...data].sort((a, b) => {
          let av = a[s.key] ?? '';
          let bv = b[s.key] ?? '';
          if (typeof av === 'string') { av = av.toLowerCase(); bv = (bv + '').toLowerCase(); }
          if (av < bv) return s.dir === 'asc' ? -1 : 1;
          if (av > bv) return s.dir === 'asc' ? 1 : -1;
          return 0;
        });
      }
      // Paginate dari data yang sudah disort
      const from = (uh.page - 1) * uh.perPage;
      return data.slice(from, from + uh.perPage);
    },


    async exportUserHistoryExcel(u) {
      this.admin.userHistory.exporting = true;
      try {
        // Gunakan allAttempts yang sudah ada — tidak perlu fetch ulang
        const uh  = this.admin.userHistory;
        const s   = uh.sort;
        let rows  = uh.allAttempts;
        // Terapkan urutan sort yang sedang aktif ke export
        if (s.key) {
          rows = [...rows].sort((a, b) => {
            let av = a[s.key] ?? '';
            let bv = b[s.key] ?? '';
            if (typeof av === 'string') { av = av.toLowerCase(); bv = (bv + '').toLowerCase(); }
            if (av < bv) return s.dir === 'asc' ? -1 : 1;
            if (av > bv) return s.dir === 'asc' ? 1 : -1;
            return 0;
          });
        }
        const modeLabel = { exam: 'Ujian', instant: 'Instan', end: 'Akhir', challenge: 'Tantangan', learn: 'Learn' };
        const headers   = ['Quiz', 'Mode', 'Skor (%)', 'Benar', 'Waktu (dtk)', 'Selesai'];
        const csv = [
          headers.join(','),
          ...rows.map(r => [
            '"' + (r.quiz_title || '').replace(/"/g, '""') + '"',
            modeLabel[r.mode] || r.mode || '-',
            r.score,
            r.correct_count ?? '-',
            r.time_taken || 0,
            '"' + (r.completed_at || '') + '"',
          ].join(','))
        ].join('\n');
        const blob = new Blob(['\uFEFF' + csv], { type: 'text/csv;charset=utf-8;' });
        const url  = URL.createObjectURL(blob);
        const a    = document.createElement('a');
        a.href     = url;
        a.download = 'riwayat_' + (u.name || 'user').replace(/\s+/g, '_') + '.csv';
        a.click();
        URL.revokeObjectURL(url);
        this.showToast('File berhasil diunduh (' + rows.length + ' baris)', 'success', '✅');
      } catch (e) {
        this.showToast(e.message, 'error', '❌');
      } finally {
        this.admin.userHistory.exporting = false;
      }
    },

    // Helper to build question form with blank options
    buildQuestionForm(quizId) {
      return {
        quiz_id: quizId || this.admin.questionsQuizFilter || null,
        question_text: '',
        type: 'multiple',
        points: 10,
        explanation: '',
        options: [
          { option_text: '', is_correct: true },
          { option_text: '', is_correct: false },
          { option_text: '', is_correct: false },
          { option_text: '', is_correct: false },
        ],
      };
    },

    addOption() {
      if (this.admin.form.options && this.admin.form.options.length < 5) {
        this.admin.form.options = [...this.admin.form.options, { option_text: '', is_correct: false }];
      }
    },

    removeOption(index) {
      if (this.admin.form.options && this.admin.form.options.length > 2) {
        this.admin.form.options = this.admin.form.options.filter((_, i) => i !== index);
      }
    },

    setCorrectOption(index) {
      if (!this.admin.form.options) return;
      this.admin.form.options = this.admin.form.options.map((o, i) => ({
        ...o,
        is_correct: i === index,
      }));
    },

    // ---- Challenge ----
    startChallengePolling() {
      clearInterval(this.challenge.pollInterval);
      this.loadChallenges(true);
      this.challenge.pollInterval = setInterval(() => this.loadChallenges(true), 10000);
    },

    syncChallengeInvite() {
      if (!this.user || this.challenge.inviteBusy || this.currentRoute.startsWith('/play/')) return;
      const state = this.challenge;
      const userId = String(this.user.id);
      if (state.inviteUserId !== userId) {
        state.inviteUserId = userId;
        state.invite = null;
        state.inviteSeen = [];
        try {
          const seen = JSON.parse(sessionStorage.getItem('quizb.challengeInvites.' + userId) || '[]');
          if (Array.isArray(seen)) state.inviteSeen = seen.map(String);
        } catch (_) { /* Storage may be unavailable. */ }
      }
      if (state.invite && !state.incoming.some(c => String(c.id) === String(state.invite.id))) {
        state.invite = null;
      }
      if (state.invite) return;
      const next = state.incoming.find(c => !state.inviteSeen.includes(String(c.id)));
      if (!next) return;
      state.invite = next;
      state.inviteError = '';
      state.inviteSeen.push(String(next.id));
      try {
        sessionStorage.setItem('quizb.challengeInvites.' + userId, JSON.stringify(state.inviteSeen));
      } catch (_) { /* Keep the in-memory list when storage is unavailable. */ }
    },

    dismissChallengeInvite() {
      if (this.challenge.inviteBusy) return;
      this.challenge.invite = null;
      this.challenge.inviteError = '';
      this.syncChallengeInvite();
    },

    async respondToChallengeInvite(accept) {
      const state = this.challenge;
      if (!this.user) return;
      const uid = this.user.id, generation = this._privateGeneration;
      if (!state.invite || state.inviteBusy) return;
      const invite = state.invite;
      state.inviteBusy = true;
      state.inviteError = '';
      try {
        await api.post(accept ? 'challenge.accept' : 'challenge.decline', { challenge_id: parseInt(invite.id, 10) });
        if (!this.privateSessionMatches(uid, generation)) return;
        state.incoming = state.incoming.filter(c => String(c.id) !== String(invite.id));
        state.pendingCount = state.incoming.length;
        state.invite = null;
        if (accept) this.navigate('/play/' + invite.quiz_id + '?mode=challenge&cid=' + invite.id);
      } catch (e) {
        if (!this.privateSessionMatches(uid, generation)) return;
        state.inviteError = e.message || 'Tantangan belum berhasil diproses. Silakan coba lagi.';
      } finally {
        if (this.privateSessionMatches(uid, generation)) state.inviteBusy = false;
      }
      if (!state.invite) await this.loadChallenges(true);
    },

    async loadChallenges(silent = false) {
      if (!this.user) return;
      const userId = this.user.id, generation = this._privateGeneration;
      if (!silent) this.challenge.loading = true;
      try {
        const data = await api.get('challenge.list');
        if (!this.privateSessionMatches(userId, generation)) return;
        
        // Cek jika ada lawan yang baru saja menerima tantangan (pending -> playing)
        if (this.challenge.outgoing && this.challenge.outgoing.length > 0) {
          const newOutgoing = data.outgoing || [];
          for (let newC of newOutgoing) {
            if (newC.status === 'playing') {
              const oldC = this.challenge.outgoing.find(c => c.id === newC.id);
              if (oldC && oldC.status === 'pending') {
                // Auto-redirect ke halaman bermain
                this.showToast('Lawan telah menerima tantangan! Bersiap...', 'success', '⚔️');
                setTimeout(() => {
                  if (!this.privateSessionMatches(userId, generation)) return;
                  this.navigate('/play/' + newC.quiz_id + '?mode=challenge&cid=' + newC.id);
                }, 1000);
                break;
              }
            }
          }
        }

        this.challenge.incoming     = data.incoming      || [];
        this.challenge.received     = data.received      || data.history || [];
        this.challenge.history      = data.history       || data.received || [];
        this.challenge.outgoing     = data.outgoing      || [];
        this.challenge.pendingCount = data.pending_count ?? this.challenge.incoming.length;
        this.syncChallengeInvite();
      } catch (_) {
        // silently fail (polling — jangan ganggu UX)
      } finally {
        if (this.privateSessionMatches(userId, generation)) this.challenge.loading = false;
      }
    },

    async acceptChallenge(challengeId, quizId) {
      try {
        await api.post('challenge.accept', { challenge_id: parseInt(challengeId) });
        this.showToast('Tantangan diterima! Mulai bermain.', 'success', '⚔️ ');
        this.navigate('/play/' + quizId + '?mode=challenge&cid=' + challengeId);
      } catch (e) {
        this.showToast(e.message, 'error', '❌');
      }
    },

    // ---- Tournament System ----
    startTournamentPolling() {
      clearInterval(this.tournament.pollInterval);
      this.loadTournaments(true);
      this.tournament.pollInterval = setInterval(() => this.loadTournaments(true), 12000);
    },

    syncTournamentInvite() {
      if (!this.user || this.tournament.inviteBusy || this.currentRoute.startsWith('/play/')) return;
      const state = this.tournament;
      const userId = String(this.user.id);
      if (state.inviteUserId !== userId) {
        state.inviteUserId = userId;
        state.invite = null;
        state.inviteSeen = [];
        try {
          const seen = JSON.parse(sessionStorage.getItem('quizb.tournamentInvites.' + userId) || '[]');
          if (Array.isArray(seen)) state.inviteSeen = seen.map(String);
        } catch (_) {}
      }
      if (state.invite && !state.incoming.some(t => String(t.id) === String(state.invite.id))) {
        state.invite = null;
      }
      if (state.invite) return;
      // Kunci = id + waktu undangan, agar undangan ulang memunculkan popup lagi
      const inviteKey = t => String(t.id) + (t.invited_at ? ':' + t.invited_at : '');
      const next = state.incoming.find(t => !state.inviteSeen.includes(inviteKey(t)));
      if (!next) return;
      state.invite = next;
      state.inviteError = '';
      state.inviteSeen.push(inviteKey(next));
      try {
        sessionStorage.setItem('quizb.tournamentInvites.' + userId, JSON.stringify(state.inviteSeen));
      } catch (_) {}
    },

    dismissTournamentInvite() {
      if (this.tournament.inviteBusy) return;
      this.tournament.invite = null;
      this.tournament.inviteError = '';
      this.syncTournamentInvite();
    },

    async respondToTournamentInvite(accept) {
      const state = this.tournament;
      if (!this.user || !state.invite || state.inviteBusy) return;
      const invite = state.invite;
      state.inviteBusy = true;
      state.inviteError = '';
      try {
        await api.post(accept ? 'tournament.accept' : 'tournament.decline', { tournament_id: parseInt(invite.id, 10) });
        state.incoming = state.incoming.filter(t => String(t.id) !== String(invite.id));
        state.pendingCount = state.incoming.length;
        state.invite = null;
        if (accept) {
          this.navigate('/tournament/' + invite.id);
        }
      } catch (e) {
        state.inviteError = e.message || 'Undangan turnamen belum berhasil diproses.';
      } finally {
        state.inviteBusy = false;
      }
      if (!state.invite) await this.loadTournaments(true);
    },

    async loadTournaments(silent = false) {
      if (!this.user) return;
      const userId = this.user.id, generation = this._privateGeneration;
      if (!silent) this.tournament.loading = true;
      try {
        const data = await api.get('tournament.list');
        if (!this.privateSessionMatches(userId, generation)) return;
        this.tournament.incoming = data.incoming || [];
        this.tournament.active = data.active || [];
        this.tournament.myTournaments = data.my_tournaments || [];
        this.tournament.history = data.history || [];
        this.tournament.pendingCount = Number(data.pending_count || this.tournament.incoming.length);
        this.syncTournamentInvite();
      } catch (e) {
        console.error('loadTournaments error:', e);
      } finally {
        if (this.privateSessionMatches(userId, generation)) this.tournament.loading = false;
      }
    },

    async openCreateTournamentModal() {
      this.tournament.createModal.show = true;
      this.tournament.createModal.error = '';
      this.tournament.createModal.title = '';
      this.tournament.createModal.description = '';
      this.tournament.createModal.quizId = 0;
      this.tournament.createModal.searchQ = '';
      this.tournament.createModal.searchResults = [];
      this.tournament.createModal.selectedUsers = [];
      this.tournament.createModal.submitting = false;
      this.tournament.createModal.questionCount = 10;

      // Load quiz options if empty
      if (!this.tournament.quizOptions || this.tournament.quizOptions.length === 0) {
        try {
          const res = await api.get('quiz.list', { limit: 50 });
          this.tournament.quizOptions = res.quizzes || (Array.isArray(res) ? res : []);
        } catch (_) {}
      }
    },

    async searchTournamentUsers(q) {
      const qTrim = (q || '').trim();
      if (qTrim.length < 2) {
        this.tournament.createModal.searchResults = [];
        return;
      }
      this.tournament.createModal.searching = true;
      try {
        const res = await api.get('tournament.search_users', { q: qTrim });
        const list = res.users || (Array.isArray(res) ? res : []);
        const selectedIds = this.tournament.createModal.selectedUsers.map(u => u.id);
        if (this.user) selectedIds.push(this.user.id);
        this.tournament.createModal.searchResults = list.filter(u => !selectedIds.includes(u.id));
      } catch (_) {
        this.tournament.createModal.searchResults = [];
      } finally {
        this.tournament.createModal.searching = false;
      }
    },

    selectTournamentUser(u) {
      if (!u || this.tournament.createModal.selectedUsers.some(su => su.id === u.id)) return;
      this.tournament.createModal.selectedUsers.push(u);
      this.tournament.createModal.searchResults = this.tournament.createModal.searchResults.filter(item => item.id !== u.id);
    },

    removeTournamentUser(userId) {
      this.tournament.createModal.selectedUsers = this.tournament.createModal.selectedUsers.filter(u => u.id !== userId);
    },

    async submitCreateTournament() {
      const modal = this.tournament.createModal;
      if (!modal.title.trim()) {
        modal.error = 'Nama / judul turnamen wajib diisi.';
        return;
      }
      if (!modal.quizId || modal.quizId <= 0) {
        modal.error = 'Silakan pilih kuis yang akan dilombakan.';
        return;
      }
      if (!modal.selectedUsers || modal.selectedUsers.length < 2) {
        modal.error = 'Minimal undang 2 pemain untuk bertanding dalam turnamen (pembuat bertindak sebagai juri/pengawas).';
        return;
      }
      modal.submitting = true;
      modal.error = '';
      try {
        const invitees = modal.selectedUsers.map(u => u.id);
        const res = await api.post('tournament.create', {
          title: modal.title.trim(),
          description: modal.description.trim(),
          quiz_id: modal.quizId,
          question_count: modal.questionCount !== undefined ? modal.questionCount : 10,
          invitees: invitees,
          invited_users: invitees
        });
        modal.show = false;
        this.showToast('Turnamen berhasil dibuat dan undangan telah dikirim! 🏆', 'success');
        await this.loadTournaments();
        if (res.tournament_id) {
          this.navigate('/tournament/' + res.tournament_id);
        }
      } catch (e) {
        modal.error = e.message || 'Gagal membuat turnamen. Coba lagi nanti.';
      } finally {
        modal.submitting = false;
      }
    },

    async acceptTournament(tournamentId) {
      const tid = parseInt(tournamentId, 10);
      if (!tid || tid <= 0) { this.showToast('ID turnamen tidak valid', 'error', '❌'); return; }
      try {
        await api.post('tournament.accept', { tournament_id: tid });
        this.showToast('Berhasil bergabung ke turnamen! 🏆', 'success');
        if (this.currentRoute.startsWith('/tournament/')) {
          await this.loadTournamentDetail(tid, true);
        } else {
          this.navigate('/tournament/' + tid);
        }
      } catch (e) {
        this.showToast(e.message || 'Gagal menerima undangan turnamen', 'error', '❌');
      }
    },

    async declineTournament(tournamentId) {
      const tid = parseInt(tournamentId, 10);
      if (!tid || tid <= 0) { this.showToast('ID turnamen tidak valid', 'error', '❌'); return; }
      if (!confirm('Apakah kamu yakin ingin menolak undangan turnamen ini?')) return;
      try {
        await api.post('tournament.decline', { tournament_id: tid });
        this.showToast('Undangan turnamen telah ditolak.', 'info');
        if (this.currentRoute.startsWith('/tournament/')) {
          this.navigate('/tournaments');
        } else {
          await this.loadTournaments();
        }
      } catch (e) {
        this.showToast(e.message || 'Gagal menolak turnamen', 'error', '❌');
      }
    },

    async reinviteTournament(tournamentId, userId = null) {
      const tid = parseInt(tournamentId, 10);
      if (!tid || tid <= 0) { this.showToast('ID turnamen tidak valid', 'error', '❌'); return; }
      const status = this.tournament.detail?.status;
      if (status === 'completed' || status === 'cancelled') {
        if (!confirm('Buka ronde battle baru? Skor & klasemen ronde sebelumnya akan direset, dan semua peserta diundang ulang.')) return;
      }
      try {
        const payload = { tournament_id: tid };
        if (userId) payload.user_id = userId;
        const res = await api.post('tournament.reinvite', payload);
        this.showToast(res.message || 'Undangan berhasil dikirim ulang! 🔔', 'success');
        await this.loadTournamentDetail(tid, true);
      } catch (e) {
        this.showToast(e.message || 'Gagal mengirim ulang undangan', 'error', '❌');
      }
    },

    async startTournament(tournamentId, questionCount = null) {
      const tid = parseInt(tournamentId, 10);
      if (!tid || tid <= 0) { this.showToast('ID turnamen tidak valid', 'error', '❌'); return; }
      try {
        const payload = { tournament_id: tid };
        const qCount = questionCount !== null ? questionCount : this.tournament.startQuestionCount;
        if (qCount !== null && qCount !== undefined) {
          payload.question_count = parseInt(qCount);
        }
        await api.post('tournament.start', payload);
        this.showToast('Turnamen resmi dimulai! 🚀', 'success');
        await this.loadTournamentDetail(tid, true);
      } catch (e) {
        this.showToast(e.message || 'Gagal memulai turnamen', 'error', '❌');
      }
    },

    async stopTournament(tournamentId) {
      const tid = parseInt(tournamentId, 10);
      if (!tid || tid <= 0) { this.showToast('ID turnamen tidak valid', 'error', '❌'); return; }
      if (!confirm('Apakah Anda yakin ingin menghentikan turnamen ini sekarang? Hasil dan peringkat peserta saat ini akan ditetapkan sebagai hasil akhir.')) return;
      try {
        await api.post('tournament.stop', { tournament_id: tid });
        this.showToast('Turnamen telah dihentikan. Hasil akhir telah ditetapkan.', 'info');
        await this.loadTournaments();
        if (this.currentRoute.startsWith('/tournament/')) {
          await this.loadTournamentDetail(tid, true);
        }
      } catch (e) {
        this.showToast(e.message || 'Gagal menghentikan turnamen', 'error', '❌');
      }
    },

    async deleteTournament(tournamentId) {
      const tid = parseInt(tournamentId, 10);
      if (!tid || tid <= 0) { this.showToast('ID turnamen tidak valid', 'error', '❌'); return; }
      if (!confirm('Apakah Anda yakin ingin menghapus turnamen ini secara permanen? Data turnamen dan partisipasi akan dihapus.')) return;
      try {
        await api.post('tournament.delete', { tournament_id: tid });
        this.showToast('Turnamen berhasil dihapus.', 'success');
        await this.loadTournaments();
        if (this.currentRoute.startsWith('/tournament/')) {
          this.navigate('/tournaments');
        }
      } catch (e) {
        this.showToast(e.message || 'Gagal menghapus turnamen', 'error', '❌');
      }
    },

    // Ronde baru (undang ulang sesudah battle): hapus penanda "sudah submit" ronde lama di browser
    clearStaleTournamentSubmit(t) {
      if (!t || t.is_creator || t.status !== 'open') return;
      try { sessionStorage.removeItem('tournament_submitted_' + t.id); } catch (_) {}
    },

    async loadTournamentDetail(id, silent = false) {
      const tid = parseInt(id, 10);
      if (!tid || tid <= 0) return;
      if (!silent) this.tournament.detailLoading = true;
      try {
        const data = await api.get('tournament.detail', { id: tid });
        this.tournament.detail = data.tournament || data;
        this.clearStaleTournamentSubmit(this.tournament.detail);
      } catch (e) {
        console.error('loadTournamentDetail error:', e);
        this.showToast(e.message || 'Gagal memuat detail turnamen', 'error', '❌');
      } finally {
        if (!silent) this.tournament.detailLoading = false;
      }

      // Live sync every 1.5 seconds while on tournament detail page
      if (!this.tournament.detailInterval) {
        this.tournament.detailInterval = setInterval(() => {
          if (this.currentRoute.startsWith('/tournament/') &&
              this.tournament.detail?.status !== 'cancelled' &&
              this.tournament.detail?.status !== 'completed') {
            this.refreshTournamentDetail();
          } else {
            clearInterval(this.tournament.detailInterval);
            this.tournament.detailInterval = null;
          }
        }, 1500);
      }
    },

    async refreshTournamentDetail() {
      if (!this.tournament.detail?.id) return;
      try {
        const oldStatus = this.tournament.detail?.status;
        const data = await api.get('tournament.detail', { id: this.tournament.detail.id });
        const current = data.tournament || data;
        this.tournament.detail = current;
        this.clearStaleTournamentSubmit(current);
        if (current.status === 'completed' || current.status === 'cancelled') {
          if (this.tournament.detailInterval) {
            clearInterval(this.tournament.detailInterval);
            this.tournament.detailInterval = null;
          }
        }

        // Auto-start kuis untuk peserta HANYA saat ada transisi host klik Mulai (open -> in_progress)
        const isSubmitted = current.my_participant?.is_submitted ||
                            current.my_participant?.score_final !== null ||
                            Boolean(sessionStorage.getItem('tournament_submitted_' + current.id));

        if (!current.is_creator &&
            current.my_status === 'accepted' &&
            oldStatus === 'open' &&
            current.status === 'in_progress' &&
            !isSubmitted) {
          if (this.currentRoute.startsWith('/tournament/')) {
            this.showToast('🚀 Turnamen telah dimulai oleh Juri! Membuka soal kuis...', 'info');
            this.navigate('/play/' + current.quiz_id + '?mode=tournament&tid=' + current.id);
          }
        }
      } catch (_) {}
    },

    // ---- Assignment Results & Monitor ----
    async loadAssignmentResults(id) {
      this.assignmentView.loading = true;
      this.assignmentView.results = null;
      try {
        const data = await api.get('assignment.results', { id });
        if (data && Array.isArray(data.submissions)) {
          let rank = 1;
          data.submissions.forEach((s) => {
            s.rank = s.submitted_at ? rank++ : null;
          });
        }
        this.assignmentView.results = data;
        this.assignmentView.assignment = data.assignment;
      } catch (e) {
        this.showToast(e.message, 'error', '❌');
      } finally {
        this.assignmentView.loading = false;
      }
    },

    sortAssignmentResults(key) {
      const s = this.assignmentView.sort;
      if (!s) return;
      if (s.key === key) {
        s.dir = s.dir === 'asc' ? 'desc' : 'asc';
      } else {
        s.key = key;
        s.dir = ['rank', 'student_name', 'time_taken'].includes(key) ? 'asc' : 'desc';
      }
    },

    sortIconResults(key) {
      const s = this.assignmentView.sort;
      if (!s || s.key !== key) return '↕';
      return s.dir === 'asc' ? '↑' : '↓';
    },

    sortedAssignmentSubmissions() {
      const subs = this.assignmentView.results?.submissions || [];
      const s = this.assignmentView.sort;
      if (!s || !s.key) return subs;

      return [...subs].sort((a, b) => {
        let av = a[s.key];
        let bv = b[s.key];

        const aNull = (av === null || av === undefined || av === '');
        const bNull = (bv === null || bv === undefined || bv === '');
        if (aNull && bNull) return 0;
        if (aNull) return 1;
        if (bNull) return -1;

        if (s.key === 'student_name') {
          const cmp = String(av).localeCompare(String(bv), 'id', { sensitivity: 'base', numeric: true });
          return s.dir === 'asc' ? cmp : -cmp;
        }

        if (s.key === 'submitted_at') {
          const at = new Date(typeof av === 'string' ? av.replace(' ', 'T') : av).getTime() || 0;
          const bt = new Date(typeof bv === 'string' ? bv.replace(' ', 'T') : bv).getTime() || 0;
          return s.dir === 'asc' ? at - bt : bt - at;
        }

        const an = Number(av) || 0;
        const bn = Number(bv) || 0;
        return s.dir === 'asc' ? an - bn : bn - an;
      });
    },
    
    async loadAssignmentStudentHistory(assignmentId, userId) {
      this.assignmentView.loading = true;
      this.assignmentView.studentHistory = null;
      try {
        const data = await api.get('assignment.student_history', { assignment_id: assignmentId, user_id: userId });
        this.assignmentView.studentHistory = data;
        this.assignmentView.assignment = data.assignment;
      } catch (e) {
        this.showToast(e.message, 'error', '❌');
      } finally {
        this.assignmentView.loading = false;
      }
    },



    async loadAssignmentMonitor(id) {
      this.assignmentView.loading = true;
      this.assignmentView.monitor = null;
      clearInterval(this.assignmentView.monitorInterval);
      const doFetch = async () => {
        try {
          const data = await api.get('assignment.monitor', { id });
          this.assignmentView.monitor    = data;
          this.assignmentView.assignment = data.assignment;
        } catch (e) {
          this.showToast(e.message, 'error', '❌');
        } finally {
          this.assignmentView.loading = false;
        }
      };
      await doFetch();
      this.assignmentView.monitorInterval = setInterval(doFetch, 5000);
    },

    exportResultsToExcel() {
      const results = this.assignmentView.results;
      const assignment = this.assignmentView.assignment;
      if (!results || !results.submissions) return;

      const title = assignment?.title || 'Hasil Tugas';
      const now = new Date();
      const dateStr = now.toLocaleDateString('id-ID', { day: '2-digit', month: '2-digit', year: 'numeric' }).replace(/\//g, '-');

      // === Sheet 1: Ringkasan ===
      const summaryData = [
        ['Judul Tugas', title],
        ['Tanggal Export', now.toLocaleString('id-ID')],
        [''],
        ['Total Siswa', results.total_members],
        ['Sudah Mengumpulkan', results.submitted],
        ['Belum Mengumpulkan', results.not_submitted],
        ['Rata-rata Skor', results.avg_score || '—'],
      ];

      // === Sheet 2: Detail Siswa ===
      const headers = ['No', 'Nama Siswa', 'Skor', 'Jawaban Benar', 'Waktu (menit)', 'Waktu (detik)', 'Status', 'Waktu Kumpul'];
      const rows = results.submissions.map((s, idx) => {
        const submitted = !!s.submitted_at;
        const mins = s.time_taken ? Math.floor(s.time_taken / 60) : null;
        const secs = s.time_taken ? s.time_taken % 60 : null;
        const waktuKumpul = s.submitted_at
          ? new Date(s.submitted_at).toLocaleString('id-ID')
          : '—';
        return [
          idx + 1,
          s.student_name,
          submitted ? s.score : '—',
          submitted && s.correct_count !== null ? s.correct_count : '—',
          mins !== null ? mins : '—',
          secs !== null ? secs : '—',
          submitted ? 'Sudah Kumpul' : 'Belum Kumpul',
          waktuKumpul,
        ];
      });

      const wb = XLSX.utils.book_new();

      // Sheet Ringkasan
      const wsSummary = XLSX.utils.aoa_to_sheet(summaryData);
      wsSummary['!cols'] = [{ wch: 25 }, { wch: 30 }];
      XLSX.utils.book_append_sheet(wb, wsSummary, 'Ringkasan');

      // Sheet Detail
      const wsDetail = XLSX.utils.aoa_to_sheet([headers, ...rows]);
      wsDetail['!cols'] = [
        { wch: 5 }, { wch: 28 }, { wch: 8 }, { wch: 15 },
        { wch: 14 }, { wch: 14 }, { wch: 18 }, { wch: 22 },
      ];
      XLSX.utils.book_append_sheet(wb, wsDetail, 'Detail Siswa');

      const fileName = `Hasil_Tugas_${title.replace(/[^a-zA-Z0-9\s]/g, '').trim().replace(/\s+/g, '_')}_${dateStr}.xlsx`;
      XLSX.writeFile(wb, fileName);
      this.showToast('File Excel berhasil diunduh!', 'success', '📊');
    },

    async resetStudentSubmission(assignmentId, userId, studentName) {
      if (!confirm(`Hapus hasil tugas siswa "${studentName}"?\n\nSeluruh skor dan jawaban pengerjaan ini akan dihapus permanen agar siswa dapat mengulang mengerjakan dari awal.`)) {
        return;
      }
      try {
        const res = await api.post('assignment.reset_student', {
          assignment_id: assignmentId,
          user_id: userId
        });
        this.showToast(res.message || 'Hasil pengerjaan siswa berhasil dihapus', 'success', '🗑️');
        await this.loadAssignmentResults(assignmentId);
      } catch (e) {
        this.showToast(e.message || 'Gagal menghapus hasil tugas', 'error', '❌');
      }
    },

    async deleteAssignmentAttempt(assignmentId, attemptId, studentName) {
      if (!confirm(`Hapus data percobaan ini untuk "${studentName}"?\n\nPercobaan ini akan dihapus permanen.`)) {
        return;
      }
      try {
        const res = await api.post('assignment.delete_attempt', {
          assignment_id: assignmentId,
          attempt_id: attemptId
        });
        this.showToast(res.message || 'Percobaan berhasil dihapus', 'success', '🗑️');
        const userId = this.routeParams[2];
        if (userId) {
          await this.loadAssignmentStudentHistory(assignmentId, userId);
        }
      } catch (e) {
        this.showToast(e.message || 'Gagal menghapus percobaan', 'error', '❌');
      }
    },

    async deleteAssignmentFromResults(assignId, classId) {
      if (!confirm('Hapus seluruh tugas ini beserta semua data hasil pengerjaannya? Tindakan ini tidak dapat dibatalkan.')) return;
      try {
        await api.delete('assignment.delete', assignId);
        this.showToast('Tugas berhasil dihapus', 'success', '🗑️');
        this.navigate('/classroom/' + (classId || ''));
      } catch (e) {
        this.showToast(e.message || 'Gagal menghapus tugas', 'error', '❌');
      }
    },

    async exportClassroomToPdf(classId) {
      if (!classId || !this.classroom.isTeacher || this.classroom.exportingPdf) return;

      const generation = this._privateGeneration;
      this.classroom.exportingPdf = true;
      try {
        const report = await api.get('assignment.class_report', { class_id: classId });
        if (this._privateGeneration !== generation) return;
        if (!report.assignments?.length) {
          this.showToast('Belum ada tugas di kelas ini', 'warning', '📋');
          return;
        }

        const { blob, filename } = await createClassroomReportPdf(report);
        if (this._privateGeneration !== generation) return;

        const url = URL.createObjectURL(blob);
        const link = document.createElement('a');
        link.href = url;
        link.download = filename;
        document.body.appendChild(link);
        try {
          link.click();
        } finally {
          link.remove();
          setTimeout(() => URL.revokeObjectURL(url), 30000);
        }
        this.showToast('Unduhan PDF kelas dimulai', 'success', '📄');
      } catch (e) {
        if (this._privateGeneration === generation) {
          this.showToast(e.message || 'Gagal mengekspor nilai kelas ke PDF', 'error', '❌');
        }
      } finally {
        this.classroom.exportingPdf = false;
      }
    },

    async exportClassroomToExcel(classId) {
      if (!classId) return;
      this.showToast('Menyiapkan data...', 'info', '⏳');
      try {
        const data = await api.get('assignment.class_report', { class_id: classId });
        const { class: cls, members, assignments, scores } = data;

        if (!assignments || assignments.length === 0) {
          this.showToast('Belum ada tugas di kelas ini', 'warning', '📋');
          return;
        }

        const now     = new Date();
        const dateStr = now.toLocaleDateString('id-ID', { day: '2-digit', month: '2-digit', year: 'numeric' }).replace(/\//g, '-');
        const safe    = s => (s || '').replace(/[^a-zA-Z0-9\s]/g, '').trim().replace(/\s+/g, '_');
        const fmtTime = s => s ? (Math.floor(s / 60) + 'm ' + (s % 60) + 's') : '—';

        const wb = XLSX.utils.book_new();

        // ── Sheet 1: Rekap Nilai (pivot table siswa × tugas) ──────────────────
        const rekapHeader = [
          'No', 'Nama Siswa', 'Email',
          ...assignments.map(a => a.title),
          'Rata-rata', 'Total Tugas Dikerjakan'
        ];

        const rekapRows = members.map((m, idx) => {
          const memberScores = assignments.map(a => {
            const s = (scores[m.id] || {})[a.id];
            return s && s.submitted_at ? s.score : null;
          });
          const doneScores = memberScores.filter(v => v !== null);
          const avg = doneScores.length > 0
            ? Math.round(doneScores.reduce((a, b) => a + b, 0) / doneScores.length)
            : null;

          return [
            idx + 1,
            m.name,
            m.email,
            ...memberScores.map(v => v !== null ? v : '—'),
            avg !== null ? avg : '—',
            `${doneScores.length} / ${assignments.length}`,
          ];
        });

        const wsRekap = XLSX.utils.aoa_to_sheet([
          [`Rekap Nilai Kelas: ${cls.name}`],
          [`Diekspor: ${now.toLocaleString('id-ID')}`],
          [],
          rekapHeader,
          ...rekapRows,
        ]);

        // Lebar kolom rekap
        wsRekap['!cols'] = [
          { wch: 5 }, { wch: 28 }, { wch: 28 },
          ...assignments.map(() => ({ wch: 18 })),
          { wch: 12 }, { wch: 22 },
        ];
        XLSX.utils.book_append_sheet(wb, wsRekap, 'Rekap Nilai');

        // ── Sheet 2: Detail Lengkap (semua kolom per tugas) ───────────────────
        const detailHeader = [
          'No', 'Nama Siswa', 'Email',
          'Nama Tugas', 'Mode', 'Deadline',
          'Skor', 'Jawaban Benar', 'Waktu Pengerjaan', 'Waktu Kumpul', 'Status'
        ];

        const detailRows = [];
        let no = 1;
        for (const a of assignments) {
          for (const m of members) {
            const s = (scores[m.id] || {})[a.id];
            const submitted = s && s.submitted_at;
            detailRows.push([
              no++,
              m.name,
              m.email,
              a.title,
              { bebas: 'Bebas', instant: 'Instan', end: 'Akhir', exam: 'Ujian', learn: 'Learn' }[a.mode] || a.mode,
              a.deadline ? new Date(a.deadline).toLocaleString('id-ID') : '—',
              submitted ? s.score : '—',
              submitted && s.correct_count !== null ? s.correct_count : '—',
              submitted ? fmtTime(s.time_taken) : '—',
              submitted ? new Date(s.submitted_at).toLocaleString('id-ID') : '—',
              submitted ? 'Sudah Kumpul' : 'Belum Kumpul',
            ]);
          }
        }

        const wsDetail = XLSX.utils.aoa_to_sheet([detailHeader, ...detailRows]);
        wsDetail['!cols'] = [
          { wch: 5 }, { wch: 28 }, { wch: 28 }, { wch: 28 }, { wch: 10 }, { wch: 20 },
          { wch: 8 }, { wch: 15 }, { wch: 18 }, { wch: 22 }, { wch: 15 },
        ];
        XLSX.utils.book_append_sheet(wb, wsDetail, 'Detail Lengkap');

        // ── Sheet 3+: Satu sheet per tugas ───────────────────────────────────
        for (const a of assignments) {
          const sheetName = a.title.replace(/[\\\/\?\*\[\]]/g, '').substring(0, 31);
          const header = ['No', 'Nama Siswa', 'Email', 'Skor', 'Jawaban Benar', 'Waktu', 'Waktu Kumpul', 'Status'];
          const rows = members.map((m, idx) => {
            const s = (scores[m.id] || {})[a.id];
            const submitted = s && s.submitted_at;
            return [
              idx + 1,
              m.name,
              m.email,
              submitted ? s.score : '—',
              submitted && s.correct_count !== null ? s.correct_count : '—',
              submitted ? fmtTime(s.time_taken) : '—',
              submitted ? new Date(s.submitted_at).toLocaleString('id-ID') : '—',
              submitted ? 'Sudah Kumpul' : 'Belum Kumpul',
            ];
          });
          const ws = XLSX.utils.aoa_to_sheet([header, ...rows]);
          ws['!cols'] = [
            { wch: 5 }, { wch: 28 }, { wch: 28 }, { wch: 8 },
            { wch: 15 }, { wch: 16 }, { wch: 22 }, { wch: 15 },
          ];
          XLSX.utils.book_append_sheet(wb, ws, sheetName);
        }

        const fileName = `Nilai_Kelas_${safe(cls.name)}_${dateStr}.xlsx`;
        XLSX.writeFile(wb, fileName);
        this.showToast('File Excel kelas berhasil diunduh!', 'success', '📊');
      } catch (e) {
        this.showToast(e.message || 'Gagal mengekspor data', 'error', '❌');
      }
    },

    async forceStopStudent(assignmentId, studentId, studentName) {
      if (!confirm('Hentikan paksa pekerjaan ' + studentName + '?')) return;
      try {
        await api.post('assignment.force_stop', {
          assignment_id: parseInt(assignmentId),
          student_id:    parseInt(studentId),
        });
        this.showToast(studentName + ' berhasil dihentikan', 'success', '🛑');
      } catch (e) {
        this.showToast(e.message, 'error', '❌');
      }
    },

    async declineChallenge(challengeId) {
      try {
        await api.post('challenge.decline', { challenge_id: parseInt(challengeId) });
        this.showToast('Tantangan ditolak.', 'info', '⛔');
        await this.loadChallenges();
      } catch (e) {
        this.showToast(e.message, 'error', '❌');
      }
    },

    async deleteChallenge(challengeId, section) {
      // section: 'incoming' | 'received' | 'outgoing'
      if (!confirm('Hapus tantangan ini? Data tidak bisa dikembalikan.')) return;
      try {
        await api.delete('challenge.delete', challengeId);
        this.showToast('Tantangan berhasil dihapus.', 'success', '🗑️');
        // Hapus dari array lokal tanpa fetch ulang agar lebih cepat
        if (section === 'incoming')  this.challenge.incoming  = this.challenge.incoming.filter(c => c.id !== challengeId);
        if (section === 'received')  this.challenge.received  = this.challenge.received.filter(c => c.id !== challengeId);
        if (section === 'outgoing')  this.challenge.outgoing  = this.challenge.outgoing.filter(c => c.id !== challengeId);
        this.challenge.pendingCount = this.challenge.incoming.length;
      } catch (e) {
        this.showToast(e.message, 'error', '❌');
      }
    },


    // ============================================================
    // NOTIFICATIONS
    // ============================================================
    resetPrivateSession() {
      this._privateGeneration++;
      api.invalidateSession?.();
      clearInterval(this.notif.pollInterval);
      clearInterval(this.challenge.pollInterval);
      clearInterval(this.challenge.fastPollInterval);
      clearInterval(this.tournament.pollInterval);
      clearInterval(this.tournament.detailInterval);
      clearInterval(this.result.pollInterval);
      this.clearMsgPoll();
      this._notifListRequest++;
      this._notifCountsRequest++;
      clearInterval(this.assignmentView.monitorInterval);
      clearInterval(this.admin.liveChallenges.interval);
      const fresh = QuizBApp();
      for (const key of ['notif', 'msgs', 'challenge', 'tournament', 'dashboard', 'history', 'classroom', 'result', 'assignmentView', 'admin', 'dashboardAttemptModal', 'loginForm', 'registerForm', 'googleSetupForm', 'settings']) {
        Object.assign(this[key], fresh[key]);
      }
    },

    privateSessionMatches(userId, generation) {
      return this.user && String(this.user.id) === String(userId) && this._privateGeneration === generation;
    },

    toggleNotifications(trigger) {
      if (this.notif.show) { this.closeNotifications(); return; }
      this.notif.trigger = trigger;
      this.notif.show = true;
      this.$nextTick?.(() => document.getElementById(trigger?.getAttribute('aria-controls'))?.querySelector('button')?.focus());
      this.notif.page = 1;
      this.loadNotifications();
      this.fetchNotificationCounts();
    },

    closeNotifications(restoreFocus = true) {
      this.notif.show = false;
      if (restoreFocus) this.notif.trigger?.focus?.();
    },

    async loadNotifications(more = false) {
      if (!this.user || this.notif.loading) return;
      const uid = this.user.id, generation = this._privateGeneration;
      const request = ++this._notifListRequest, revision = this.notif.revision;
      const target = more ? this.notif.page + 1 : this.notif.page;
      this.notif.loading = true;
      this.notif.error = '';
      try {
        const responses = await Promise.all(Array.from({ length: target }, (_, i) =>
          api.getFull('notification.list', { page: i + 1, limit: 30 })));
        if (!this.privateSessionMatches(uid, generation) || request !== this._notifListRequest || revision !== this.notif.revision) return;
        const unique = new Map();
        for (const response of responses) for (const item of response.data || []) unique.set(item.id, item);
        this.notif.list = Array.from(unique.values());
        this.notif.total = Number(responses[0]?.meta?.total || 0);
        this.notif.page = target;
      } catch (e) {
        if (this.privateSessionMatches(uid, generation) && request === this._notifListRequest)
          this.notif.error = 'Notifikasi gagal dimuat. Periksa koneksi lalu coba lagi.';
      } finally {
        if (this.privateSessionMatches(uid, generation) && request === this._notifListRequest) this.notif.loading = false;
      }
    },

    async markAllNotifRead() {
      if (!this.user || this.notif.busy || this.notif.readingIds.length) return;
      const uid = this.user.id, generation = this._privateGeneration;
      this.notif.busy = true;
      this.notif.revision++;
      try {
        await api.post('notification.mark_read', { all: true });
        if (!this.privateSessionMatches(uid, generation)) return;
        this.notif.list = this.notif.list.map(n => ({ ...n, is_read: true }));
        this.notif.unreadCount = 0;
        await this.fetchNotificationCounts();
      } catch (e) { if (this.privateSessionMatches(uid, generation)) this.notif.error = 'Gagal menandai notifikasi. Silakan coba lagi.'; }
      finally { if (this.privateSessionMatches(uid, generation)) this.notif.busy = false; }
    },

    async clearReadNotif() {
      if (!this.user || this.notif.busy || this.notif.readingIds.length) return;
      const uid = this.user.id, generation = this._privateGeneration;
      this.notif.busy = true;
      this.notif.revision++;
      try {
        await api.delete('notification.delete', 0);
        if (!this.privateSessionMatches(uid, generation)) return;
        this.notif.page = 1;
        this.notif.loading = false;
        this._notifListRequest++;
        await this.loadNotifications();
        await this.fetchNotificationCounts();
      } catch (e) { if (this.privateSessionMatches(uid, generation)) this.notif.error = 'Gagal menghapus notifikasi. Silakan coba lagi.'; }
      finally { if (this.privateSessionMatches(uid, generation)) this.notif.busy = false; }
    },

    async clickNotif(n) {
      if (!this.user || this.notif.busy || this.notif.readingIds.includes(n.id)) return;
      const uid = this.user.id, generation = this._privateGeneration;
      this.notif.readingIds.push(n.id);
      this.notif.revision++;
      try {
        if (!n.is_read) {
          await api.post('notification.mark_read', { id: n.id });
          if (!this.privateSessionMatches(uid, generation)) return;
          n.is_read = true;
          this.notif.unreadCount = Math.max(0, this.notif.unreadCount - 1);
        }
        if (!this.privateSessionMatches(uid, generation)) return;
        this.closeNotifications();
        if (n.type === 'new_user' && n.link) {
          const match = n.link.match(/user_id=(\d+)/);
          if (match) { this.openPublicHistory('user', Number(match[1]), ''); return; }
        }
        if (n.type === 'challenge') {
          const match = (n.link || '').match(/[?&]cid=(\d+)/);
          this.navigate('/challenges');
          await this.loadChallenges(true);
          if (!this.privateSessionMatches(uid, generation)) return;
          const invite = this.challenge.incoming.find(c => String(c.id) === match?.[1]);
          if (invite) { this.challenge.invite = invite; this.challenge.inviteError = ''; }
          else this.showToast('Tantangan sudah direspons atau tidak tersedia. Periksa riwayat tantangan.', 'info', '⚔️');
          return;
        }
        if (n.type === 'tournament') {
          const match = (n.link || '').match(/tournament[s]?\/(\d+)/) || (n.link || '').match(/tid=(\d+)/);
          const tid = match ? match[1] : (n.reference_id || null);
          if (tid) {
            this.navigate('/tournament/' + tid);
          } else {
            this.navigate('/tournaments');
          }
          return;
        }
        if (n.link && /^https:\/\//i.test(n.link)) {
          const url = new URL(n.link);
          if (url.origin === window.location.origin) this.navigate(url.hash.slice(1) || url.pathname + url.search);
          else if (url.hostname === 'play.google.com') window.location.assign(url.href);
          else this.showToast('Tautan notifikasi tidak diizinkan.', 'warning');
        } else if (n.link && /^\/(?!\/)/.test(n.link)) this.navigate(n.link);
      } catch (e) { if (this.privateSessionMatches(uid, generation)) this.notif.error = 'Notifikasi belum berhasil dibuka. Silakan coba lagi.'; }
      finally {
        if (this.privateSessionMatches(uid, generation)) {
          this.notif.readingIds = this.notif.readingIds.filter(id => id !== n.id);
          this.fetchNotificationCounts();
        }
      }
    },

    async fetchNotificationCounts() {
      if (!this.user) return;
      const uid = this.user.id, generation = this._privateGeneration, revision = this.notif.revision;
      const request = ++this._notifCountsRequest;
      try {
        const data = await api.get('notification.counts');
        if (!this.privateSessionMatches(uid, generation) || request !== this._notifCountsRequest || revision !== this.notif.revision) return;
        this.notif.unreadCount = Number(data.notifications || 0);
        this.msgs.unreadCount = Number(data.messages || 0);
        if (this.notif.show && !this.notif.busy && !this.notif.readingIds.length) this.loadNotifications();
      } catch (_) { /* Keep the last verified count; the panel reports list failures. */ }
    },

    async pollCounts() {
      clearInterval(this.notif.pollInterval);
      this.notif.pollInterval = setInterval(() => this.fetchNotificationCounts(), 20000);
      await this.fetchNotificationCounts();
    },

    // ============================================================
    // MESSAGES
    // ============================================================
    async loadMsgThreads() {
      if (!this.user) return;
      const uid = this.user.id, generation = this._privateGeneration;
      this.msgs.loading = true;
      try {
        const data = await api.get('message.threads');
        if (!this.privateSessionMatches(uid, generation)) return;
        this.msgs.threads = Array.isArray(data) ? data : (data?.data || []);
      } catch (e) {
        console.error('loadMsgThreads:', e);
      } finally {
        if (this.privateSessionMatches(uid, generation)) this.msgs.loading = false;
      }
    },

    async openMessageRoute() {
      if (!this.user) return;
      const uid = this.user.id, generation = this._privateGeneration;
      await this.loadMsgThreads();
      if (!this.privateSessionMatches(uid, generation) || this.currentRoute !== '/messages') return;
      const id = new URLSearchParams(window.location.hash.split('?')[1] || '').get('thread');
      try {
        if (id && /^\d+$/.test(id)) {
          const thread = await api.get('message.thread', { thread_id: Number(id) });
          if (!this.privateSessionMatches(uid, generation) || this.currentRoute !== '/messages') return;
          await this.openThread(thread);
        } else if (this.msgs.activeThread) await this.openThread(this.msgs.activeThread);
      } catch (e) { if (this.privateSessionMatches(uid, generation)) this.showToast('Percakapan tidak tersedia untuk akun ini.', 'error'); }
    },

    async openThread(th) {
      if (!this.user) return;
      const uid = this.user.id, generation = this._privateGeneration;
      // Kurangi unreadCount segera sebelum server merespons
      const wasUnread = (int => int > 0 ? int : 0)(th.unread_count || 0);
      if (wasUnread > 0) {
        this.msgs.unreadCount = Math.max(0, this.msgs.unreadCount - wasUnread);
      }

      this.msgs.activeThread = th;
      this.msgs.chat = [];
      this.msgs.chatPage = 1;
      this.msgs.chatTotal = 0;
      await this.loadChat(th.id, 1);
      if (!this.privateSessionMatches(uid, generation)) return;
      this._startMsgPoll(th.id);

      // Tandai thread lokal sebagai sudah dibaca
      const t = this.msgs.threads.find(t => t.id === th.id);
      if (t) t.unread_count = 0;

      await this.fetchNotificationCounts();
    },

    async loadChat(threadId, page) {
      if (!this.user) return;
      const uid = this.user.id, generation = this._privateGeneration;
      this.msgs.chatLoading = true;
      try {
        const resp = await api.getFull('message.thread_messages', { thread_id: threadId, page, limit: 30 });
        if (!this.privateSessionMatches(uid, generation) || this.msgs.activeThread?.id !== threadId) return;
        const rows = resp.data || [];
        if (page === 1) {
          this.msgs.chat = rows;
        } else {
          this.msgs.chat = [...rows, ...this.msgs.chat]; // prepend older
        }
        this.msgs.chatTotal = resp.meta?.total || resp.total || 0;
        this.msgs.chatPage  = page;
        if (page === 1) {
          this.$nextTick
            ? this.$nextTick(() => this._scrollChatBottom())
            : setTimeout(() => this._scrollChatBottom(), 50);
        }
      } catch (e) {
        console.error('loadChat:', e);
      } finally {
        if (this.privateSessionMatches(uid, generation)) this.msgs.chatLoading = false;
      }
    },

    async loadMoreChat() {
      if (!this.msgs.activeThread) return;
      await this.loadChat(this.msgs.activeThread.id, this.msgs.chatPage + 1);
    },

    async sendMessage() {
      const body = this.msgs.input.trim();
      if (!body || this.msgs.sending || !this.msgs.activeThread) return;
      this.msgs.sending = true;
      this.msgs.input   = '';

      // Optimistic update — tampilkan pesan langsung tanpa tunggu server
      const tempId = 'temp_' + Date.now();
      const tempMsg = {
        id:          tempId,
        sender_id:   this.user?.id,
        sender_name: this.user?.name,
        body,
        is_mine:     true,
        is_read:     false,
        created_at:  new Date().toISOString(),
      };
      this.msgs.chat.push(tempMsg);
      this.$nextTick(() => this._scrollChatBottom());

      try {
        const res = await api.post('message.send', { thread_id: this.msgs.activeThread.id, body });
        // Ganti pesan temp dengan data asli dari server
        const realMsg = res?.data ?? res;
        if (realMsg?.id) {
          const idx = this.msgs.chat.findIndex(m => m.id === tempId);
          if (idx !== -1) this.msgs.chat.splice(idx, 1, { ...tempMsg, id: realMsg.id, is_read: false });
        }
        // Refresh thread list preview (background)
        this.loadMsgThreads();
      } catch (e) {
        // Hapus pesan temp jika gagal, kembalikan input
        this.msgs.chat = this.msgs.chat.filter(m => m.id !== tempId);
        this.msgs.input = body;
        this.showToast(e.message || 'Gagal mengirim pesan', 'error', '❌');
      } finally {
        this.msgs.sending = false;
      }
    },

    async deleteChatMsg(msgId) {
      if (!confirm('Hapus pesan ini?')) return;
      try {
        await api.delete('message.delete', msgId);
        this.msgs.chat = this.msgs.chat.filter(m => m.id !== msgId);
      } catch (e) {
        this.showToast(e.message, 'error', '❌');
      }
    },

    async searchMsgUsers(q) {
      const query = q ?? this.msgs.newChat.q;
      if (!query || query.length < 2) { this.msgs.newChat.results = []; return; }
      this.msgs.newChat.loading = true;
      try {
        const data = await api.get('message.search_users', { q: query });
        this.msgs.newChat.results = Array.isArray(data) ? data : (data?.data || []);
      } catch (e) {
        this.msgs.newChat.results = [];
      } finally {
        this.msgs.newChat.loading = false;
      }
    },

    async startNewChat(u) {
      this.msgs.newChat.show = false;
      this.msgs.newChat.q = '';
      this.msgs.newChat.results = [];
      try {
        const data = await api.get('message.open_thread', { user_id: u.id });
        const threadId = data.thread_id;
        // find or create synthetic thread obj
        let th = this.msgs.threads.find(t => t.id === threadId);
        if (!th) {
          th = { id: threadId, other_name: u.name, other_id: u.id, last_body: '', unread_count: 0 };
          this.msgs.threads.unshift(th);
        }
        await this.openThread(th);
      } catch (e) {
        this.showToast(e.message, 'error', '❌');
      }
    },

    _startMsgPoll(threadId) {
      this.clearMsgPoll();
      this.msgs.pollInterval = setInterval(async () => {
        if (this.msgs.activeThread?.id === threadId) {
          if (this.msgs.chatPage === 1) {
            const prevLen = this.msgs.chat.length;
            await this.loadChat(threadId, 1);
            // Jika ada pesan baru masuk, refresh unread count
            if (this.msgs.chat.length !== prevLen) {
              try {
                await this.fetchNotificationCounts();
              } catch (_) {}
            }
          }
        } else {
          this.clearMsgPoll();
        }
      }, 5000);
    },

    clearMsgPoll() {
      if (this.msgs.pollInterval) {
        clearInterval(this.msgs.pollInterval);
        this.msgs.pollInterval = null;
      }
    },

    _scrollChatBottom() {
      const el = document.getElementById('chat-messages') || this.$refs?.chatBox;
      if (el) el.scrollTop = el.scrollHeight;
    },

    // ---- Date helpers ----
    sameDay(d1, d2) {
      const a = new Date(d1), b = new Date(d2);
      return a.getFullYear() === b.getFullYear() && a.getMonth() === b.getMonth() && a.getDate() === b.getDate();
    },

    formatTime(dt) {
      if (!dt) return '';
      return new Date(dt).toLocaleTimeString('id-ID', { hour: '2-digit', minute: '2-digit' });
    },

    formatDuration(seconds) {
      if (seconds == null || isNaN(seconds)) return '-';
      const m = Math.floor(seconds / 60);
      const s = seconds % 60;
      return `${String(m).padStart(2, '0')}:${String(s).padStart(2, '0')}`;
    },

    formatDayLabel(dt) {
      if (!dt) return '';
      const d = new Date(dt);
      const now = new Date();
      const yesterday = new Date(now); yesterday.setDate(now.getDate() - 1);
      if (this.sameDay(d, now))       return 'Hari ini';
      if (this.sameDay(d, yesterday)) return 'Kemarin';
      return d.toLocaleDateString('id-ID', { day: 'numeric', month: 'long', year: 'numeric' });
    },

    formatRelative(dateStr) {
      if (!dateStr) return '';
      const d = new Date(typeof dateStr === 'string' ? dateStr.replace(' ', 'T') : dateStr);
      if (isNaN(d.getTime())) return dateStr;
      const diff = Date.now() - d.getTime();
      if (diff < 0) return 'baru saja';
      const m = Math.floor(diff / 60000);
      if (m < 1)  return 'baru saja';
      if (m < 60) return `${m} menit lalu`;
      const h = Math.floor(m / 60);
      if (h < 24) return `${h} jam lalu`;
      const days = Math.floor(h / 24);
      if (days === 1) return 'kemarin';
      if (days < 7)  return `${days} hari lalu`;
      const dateFormatted = d.toLocaleDateString('id-ID', { day: 'numeric', month: 'short', year: 'numeric' });
      return `${days} hari lalu (${dateFormatted})`;
    },

    formatDateTime(dateStr) {
      if (!dateStr) return '—';
      const d   = new Date(typeof dateStr === 'string' ? dateStr.replace(' ', 'T') : dateStr);
      if (isNaN(d.getTime())) return dateStr;
      const now = new Date();
      const yesterday = new Date(now); yesterday.setDate(now.getDate() - 1);
      const time = d.toLocaleTimeString('id-ID', { hour: '2-digit', minute: '2-digit' });
      if (d.toDateString() === now.toDateString())       return 'Hari ini, ' + time;
      if (d.toDateString() === yesterday.toDateString()) return 'Kemarin, '  + time;
      return d.toLocaleDateString('id-ID', { day: 'numeric', month: 'short', year: 'numeric' }) + ', ' + time;
    },

    // SEARCH PAGE
    // ============================================================
    async loadSearch(q) {
      this.search.q = q;
      if (!q || q.trim().length < 2) {
        this.search.results = [];
        this.search.total   = 0;
        return;
      }
      this.search.loading = true;
      try {
        const resp = await api.getFull('quiz.list', { search: q.trim(), limit: 20, page: 1 });
        this.search.results = Array.isArray(resp?.data) ? resp.data : (Array.isArray(resp) ? resp : []);
        this.search.total   = resp?.meta?.total ?? resp?.total ?? this.search.results.length;
      } catch (e) {
        this.search.results = [];
      } finally {
        this.search.loading = false;
      }
    },

    // ---- Search ----
    onSearch: debounce(async function(q) {
      if (!q || q.length < 2) return;
      this.quizzes.search = q;
      this.quizzes.page = 1;
      this.navigate('/quizzes');
      await this.loadQuizzes(true);
    }, 300),

    // ---- Theme Management (Mode & Color Presets) ----
    initTheme() {
      // 1. Color Theme
      this.colorTheme = store.get('colorTheme', 'emerald');
      this.applyColorTheme();

      // 2. Theme Mode (Light / Dark / System)
      const savedMode = store.get('themeMode', null);
      if (savedMode) {
        this.themeMode = savedMode;
      } else {
        const legacyDark = store.get('darkMode', null);
        this.themeMode = legacyDark !== null ? (legacyDark ? 'dark' : 'light') : 'system';
      }
      this.updateDarkModeState();

      // Listen to OS system color-scheme changes
      if (window.matchMedia) {
        const mediaQuery = window.matchMedia('(prefers-color-scheme: dark)');
        if (mediaQuery.addEventListener) {
          mediaQuery.addEventListener('change', (e) => {
            if (this.themeMode === 'system') {
              this.darkMode = e.matches;
              this.applyDark();
            }
          });
        }
      }
    },

    updateDarkModeState() {
      if (this.themeMode === 'dark') {
        this.darkMode = true;
      } else if (this.themeMode === 'light') {
        this.darkMode = false;
      } else {
        // system
        this.darkMode = window.matchMedia && window.matchMedia('(prefers-color-scheme: dark)').matches;
      }
      store.set('darkMode', this.darkMode);
      this.applyDark();
    },

    setThemeMode(mode) {
      if (!['light', 'dark', 'system'].includes(mode)) return;
      this.themeMode = mode;
      store.set('themeMode', mode);
      this.updateDarkModeState();
      const label = { light: 'Mode Terang aktif', dark: 'Mode Gelap aktif', system: 'Tema mengikuti sistem perangkat' }[mode];
      this.showToast(label, 'info', mode === 'dark' ? '🌙' : mode === 'light' ? '☀️' : '💻');
    },

    setColorTheme(themeId) {
      const found = this.colorThemes.find(t => t.id === themeId);
      if (!found) return;
      this.colorTheme = themeId;
      store.set('colorTheme', themeId);
      this.applyColorTheme();
      this.showToast(`Warna tema ${found.name} diterapkan!`, 'success', '🎨');
    },

    applyColorTheme() {
      document.documentElement.setAttribute('data-color-theme', this.colorTheme || 'emerald');
    },

    toggleDark() {
      const next = !this.darkMode;
      this.setThemeMode(next ? 'dark' : 'light');
    },

    applyDark() {
      document.documentElement.classList.toggle('dark', this.darkMode);
    },

    // ---- Toast ----
    showToast(message, type = 'success', icon = null) {
      clearTimeout(this._toastTimer);
      const resolvedIcon = icon || { success: '✅', error: '❌', warning: '⚠️', info: 'ℹ️' }[type] || '✅';
      this.toast = { show: true, message, type, icon: resolvedIcon };
      this._toastTimer = setTimeout(() => { this.toast.show = false; }, 3500);
    },

    formatModeLabel(mode) {
      return {
        exam: 'Ujian',
        instant: 'Instan',
        end: 'Akhir',
        challenge: 'Tantangan'
      }[mode] || (mode ? mode.charAt(0).toUpperCase() + mode.slice(1) : 'Bebas');
    },
  }
}

function globalTicker() {
  return {
    currentItem: null,
    visible: false,
    _items: [],
    _idx: 0,
    _timer: null,

    async init() {
      try {
        const data = await api.get('attempt.quiz_global_history');
        this._items = Array.isArray(data) ? data : (data?.data || []);
      } catch (_) {}
      if (!this._items.length) return;
      this.currentItem = this._items[0];
      this.visible = true;
      if (this._items.length > 1) this._startTicker();
    },

    _startTicker() {
      this._timer = setInterval(() => {
        this.visible = false;
        setTimeout(() => {
          this._idx = (this._idx + 1) % this._items.length;
          this.currentItem = this._items[this._idx];
          this.visible = true;
        }, 420);
      }, 4500);
    },

    formatModeLabel(mode) {
      return { exam: 'Ujian', instant: 'Instan', end: 'Akhir', challenge: 'Tantangan', learn: 'Learn' }[mode]
        || (mode ? mode.charAt(0).toUpperCase() + mode.slice(1) : 'Bebas');
    },

    formatTimeAgo(dateStr) {
      if (!dateStr) return '';
      const d = new Date(typeof dateStr === 'string' ? dateStr.replace(' ', 'T') : dateStr);
      if (isNaN(d.getTime())) return dateStr;
      const diff = Date.now() - d.getTime();
      if (diff < 0) return 'baru saja';
      const m = Math.floor(diff / 60000);
      if (m < 1)  return 'baru saja';
      if (m < 60) return `${m} menit lalu`;
      const h = Math.floor(m / 60);
      if (h < 24) return `${h} jam lalu`;
      const days = Math.floor(h / 24);
      if (days === 1) return 'kemarin';
      return `${days} hari lalu`;
    },
  };
}

function quizHistorySection() {
  return {
    history: [],
    loading: true,
    currentIndex: 0,
    visible: true,
    _ticker: null,

    async init() {
      await this.loadHistory();
      if (this.history.length > 1) this.startTicker();
    },

    async loadHistory() {
      this.loading = true;
      try {
        const data = await api.get('attempt.quiz_global_history');
        this.history = Array.isArray(data) ? data : (data?.data || []);
      } catch (e) {
        console.error('Failed to load history:', e);
        this.history = [];
      } finally {
        this.loading = false;
      }
    },

    startTicker() {
      this._ticker = setInterval(() => {
        // fade out
        this.visible = false;
        setTimeout(() => {
          this.currentIndex = (this.currentIndex + 1) % this.history.length;
          // fade in
          this.visible = true;
        }, 350);
      }, 4000);
    },

    get currentItem() {
      return this.history.length > 0 ? this.history[this.currentIndex] : null;
    },

    formatTimeAgo(dateStr) {
      if (!dateStr) return '';
      const d = new Date(typeof dateStr === 'string' ? dateStr.replace(' ', 'T') : dateStr);
      if (isNaN(d.getTime())) return dateStr;
      const diffMs = Date.now() - d.getTime();
      if (diffMs < 0) return 'baru saja';
      const diffMins = Math.floor(diffMs / 60000);
      if (diffMins < 1) return 'baru saja';
      if (diffMins < 60) return `${diffMins} menit lalu`;
      const diffHours = Math.floor(diffMins / 60);
      if (diffHours < 24) return `${diffHours} jam lalu`;
      const diffDays = Math.floor(diffHours / 24);
      if (diffDays === 1) return 'kemarin';
      return `${diffDays} hari lalu`;
    },

    formatModeLabel(mode) {
      return { exam: 'Ujian', instant: 'Instan', end: 'Akhir', challenge: 'Tantangan', learn: 'Learn' }[mode]
        || (mode ? mode.charAt(0).toUpperCase() + mode.slice(1) : 'Bebas');
    },
  };
}
