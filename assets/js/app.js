/**
 * English Vocab Pro - Frontend Application Engine (Vanilla JS)
 * 100% English Immersion UI + Adaptive Spaced Repetition (SRS)
 */

const App = {
    state: {
        user: null,
        today: '',
        dayOffset: 0,
        currentView: 'dashboard',
        booksCache: [],
        dictRequest: 0,
        dictLoading: false,
        dictLimit: 80,
        dictTotal: 0,
        dictItems: [],
        study: {
            title: 'Daily Smart Review',
            mode: 'flashcard', // 'flashcard' | 'quiz' | 'spelling'
            quizDirection: 'def_to_word', // 'def_to_word' | 'word_to_def'
            queue: [],
            index: 0,
            flipped: false,
            showPersian: false,
            answered: false,
            sessionXP: 0,
            correctCount: 0,
            tomorrowCount: 0,
            graduatedCount: 0
        }
    },

    async init() {
        const savedTheme = localStorage.getItem('english_vocab_theme') || 'dark';
        document.documentElement.setAttribute('data-theme', savedTheme);
        this.updateThemeIcon(savedTheme);

        this.bindKeyboardShortcuts();
        this.pronunciation = new Pronunciation((message, type) => this.toast(message, type));
        await this.checkSession();
    },

    async api(action, method = 'GET', body = null, query = '') {
        const opts = {
            method,
            cache: 'no-store',
            headers: { 'Accept': 'application/json' }
        };
        if (body !== null) {
            opts.headers['Content-Type'] = 'application/json';
            opts.body = JSON.stringify(body);
        }
        try {
            const url = `api.php?action=${encodeURIComponent(action)}${query ? '&' + query : ''}`;
            const res = await fetch(url, opts);
            const data = await res.json();
            return data;
        } catch (err) {
            this.toast('Cannot reach api.php. Please run this app on a PHP server/host.', 'error');
            return { ok: false, error: err.message };
        }
    },

    toast(msg, type = 'info') {
        const wrap = document.getElementById('toast-container');
        const el = document.createElement('div');
        el.className = `toast ${type}`;
        el.textContent = msg;
        wrap.appendChild(el);
        setTimeout(() => {
            el.style.opacity = '0';
            el.style.transform = 'translateY(10px)';
            el.style.transition = '0.25s ease';
            setTimeout(() => el.remove(), 260);
        }, 3200);
    },

    toggleTheme() {
        const cur = document.documentElement.getAttribute('data-theme') || 'dark';
        const next = cur === 'dark' ? 'light' : 'dark';
        document.documentElement.setAttribute('data-theme', next);
        localStorage.setItem('english_vocab_theme', next);
        this.updateThemeIcon(next);
    },

    updateThemeIcon(theme) {
        const btn = document.getElementById('theme-btn');
        if (btn) btn.textContent = theme === 'dark' ? '☀️' : '🌙';
    },

    /* ==================== AUTHENTICATION ==================== */

    switchAuthTab(tab) {
        document.querySelectorAll('.auth-tab').forEach(b => {
            b.classList.toggle('active', b.dataset.tab === tab);
        });
        document.getElementById('login-form').classList.toggle('hidden', tab !== 'login');
        document.getElementById('register-form').classList.toggle('hidden', tab !== 'register');
    },

    async handleLogin(e) {
        e.preventDefault();
        const fd = new FormData(e.target);
        const res = await this.api('login', 'POST', Object.fromEntries(fd.entries()));
        if (res.ok) {
            this.toast(res.message || 'Signed in!', 'success');
            await this.checkSession();
        } else {
            this.toast(res.error || 'Sign in failed.', 'error');
        }
    },

    async handleRegister(e) {
        e.preventDefault();
        const fd = new FormData(e.target);
        const res = await this.api('register', 'POST', Object.fromEntries(fd.entries()));
        if (res.ok) {
            this.toast(res.message || 'Account created!', 'success');
            await this.checkSession();
        } else {
            this.toast(res.error || 'Registration failed.', 'error');
        }
    },

    async handleDemoLogin() {
        const res = await this.api('demo_login', 'POST', {});
        if (res.ok) {
            this.toast('Welcome! Signed into the instant Demo Account.', 'success');
            await this.checkSession();
        } else {
            this.toast(res.error || 'Could not start demo session.', 'error');
        }
    },

    async logout() {
        this.closeMobileMenu();
        await this.api('logout', 'POST', {});
        this.state.user = null;
        document.getElementById('app-shell').classList.add('hidden');
        document.getElementById('mobile-fab-add')?.classList.add('hidden');
        document.getElementById('auth-screen').classList.remove('hidden');
        this.toast('Signed out successfully.');
    },

    async checkSession() {
        const data = await this.api('dashboard');
        if (!data.ok) {
            document.getElementById('app-shell').classList.add('hidden');
            document.getElementById('mobile-fab-add')?.classList.add('hidden');
            document.getElementById('auth-screen').classList.remove('hidden');
            return;
        }
        document.getElementById('auth-screen').classList.add('hidden');
        document.getElementById('app-shell').classList.remove('hidden');
        document.getElementById('mobile-fab-add')?.classList.remove('hidden');
        this.renderDashboardData(data);
    },

    /* ==================== NAVIGATION & DASHBOARD ==================== */

    toggleMobileMenu(event) {
        if (event) event.stopPropagation();
        const sheet = document.getElementById('mobile-more-sheet');
        const backdrop = document.getElementById('mobile-more-backdrop');
        const btn = document.getElementById('nav-more-btn');
        if (!sheet || !backdrop) return;
        const isOpen = !sheet.classList.contains('hidden');
        sheet.classList.toggle('hidden', isOpen);
        backdrop.classList.toggle('hidden', isOpen);
        if (btn) btn.setAttribute('aria-expanded', String(!isOpen));
    },

    closeMobileMenu() {
        const sheet = document.getElementById('mobile-more-sheet');
        const backdrop = document.getElementById('mobile-more-backdrop');
        const btn = document.getElementById('nav-more-btn');
        if (sheet) sheet.classList.add('hidden');
        if (backdrop) backdrop.classList.add('hidden');
        if (btn) btn.setAttribute('aria-expanded', 'false');
    },

    syncNavActive(view) {
        const secondaryViews = ['tips', 'history', 'settings'];
        document.querySelectorAll('.nav-item').forEach(btn => {
            if (btn.id === 'nav-more-btn') {
                btn.classList.toggle('active', secondaryViews.includes(view));
            } else {
                btn.classList.toggle('active', btn.dataset.view === view);
            }
        });
        document.querySelectorAll('.mms-item').forEach(btn => {
            btn.classList.toggle('active', btn.dataset.view === view);
        });
    },

    async navigate(view, selectedBook) {
        this.closeMobileMenu();
        this.state.currentView = view;
        this.syncNavActive(view);
        document.querySelectorAll('.view-section').forEach(sec => {
            sec.classList.toggle('hidden', sec.id !== `view-${view}`);
        });

        if (view === 'dashboard') {
            const data = await this.api('dashboard');
            if (data.ok) this.renderDashboardData(data);
        } else if (view === 'books') {
            await this.loadBooksView();
        } else if (view === 'dictionary') {
            await this.populateBookDropdown();
            if (selectedBook !== undefined) {
                document.getElementById('dict-book').value = selectedBook;
            }
            await this.resetAndLoadDictionary();
        } else if (view === 'tips') {
            await this.populateTipsBookDropdown();
            await this.loadTips();
        } else if (view === 'history') {
            await this.loadHistory();
        } else if (view === 'settings') {
            await this.pronunciation?.changeVoice();
        }
    },

    renderDashboardData(data) {
        this.state.user = data.user;
        this.state.today = data.today;
        this.state.dayOffset = data.day_offset || 0;
        this.state.booksCache = data.books || [];

        // Header User Info
        const initial = (data.user.display_name || 'U').trim().charAt(0).toUpperCase();
        document.getElementById('ui-avatar').textContent = initial;
        document.getElementById('ui-user-name').textContent = `Hello, ${data.user.display_name}`;
        document.getElementById('ui-streak').textContent = data.user.streak_days || 0;
        document.getElementById('ui-xp').textContent = data.user.xp || 0;
        document.getElementById('ui-today-date').textContent = data.today + (this.state.dayOffset > 0 ? ` (+${this.state.dayOffset}d)` : '');
        document.getElementById('btn-reset-day').classList.toggle('hidden', this.state.dayOffset === 0);

        const s = data.stats;
        // Sidebar due badge
        const navBadge = document.getElementById('nav-due-badge');
        navBadge.textContent = s.due_today;
        navBadge.classList.toggle('hidden', s.due_today <= 0);

        // Hero Banner
        document.getElementById('hb-due-count').textContent = s.due_today;
        const goal = Math.max(1, parseInt(data.user.daily_goal || 15, 10));
        const done = s.studied_today || 0;
        document.getElementById('ui-goal-progress').textContent = `${done}/${goal}`;
        const pct = Math.min(1, done / goal);
        const circumference = 364.4;
        document.getElementById('goal-ring-circle').style.strokeDashoffset = (circumference * (1 - pct)).toFixed(1);

        // 4 Stat Cards
        document.getElementById('st-due-today').textContent = s.due_today;
        document.getElementById('st-due-tomorrow').textContent = `Scheduled tomorrow: ${s.due_tomorrow}`;
        document.getElementById('st-learning').textContent = s.learning_words;
        document.getElementById('st-mastered').textContent = s.mastered_words;
        document.getElementById('st-total-words').textContent = `Out of ${s.total_words} loaded words`;
        document.getElementById('st-accuracy').textContent = `${s.accuracy}%`;
        document.getElementById('st-weak-link').textContent = `${s.weak_count} trouble word${s.weak_count === 1 ? '' : 's'} (click to drill)`;

        // Leitner 5-Box Pipeline
        const boxLabels = [
            { level: 0, title: 'Unseen', sub: 'New pool' },
            { level: 1, title: 'Box 1', sub: 'Ask in 1d' },
            { level: 2, title: 'Box 2', sub: '3d interval' },
            { level: 3, title: 'Box 3', sub: '7d interval' },
            { level: 4, title: 'Box 4', sub: '14d interval' },
            { level: 5, title: 'Box 5', sub: '30d+ Mastered' }
        ];
        document.getElementById('leitner-boxes').innerHTML = boxLabels.map(b => `
            <div class="l-box">
                <span class="lb-num">${b.title}</span>
                <strong>${data.boxes[b.level] ?? 0}</strong>
                <small>${b.sub}</small>
            </div>
        `).join('');

        // 7-Day Activity Bar Chart
        const maxVal = Math.max(5, ...(data.chart || []).map(c => c.count));
        document.getElementById('weekly-chart').innerHTML = (data.chart || []).map(c => {
            const h = Math.max(5, Math.round((c.count / maxVal) * 100));
            return `
                <div class="bar-col">
                    <span class="bar-val">${c.count}</span>
                    <div class="bar-track">
                        <div class="bar-fill" style="height:${c.count === 0 ? 4 : h}%; opacity:${c.count === 0 ? 0.25 : 1}"></div>
                    </div>
                    <span class="bar-lbl">${c.label}</span>
                </div>
            `;
        }).join('');

        // Dashboard Books Summary
        const dashBooks = data.books || [];
        const hasImportedBooks = dashBooks.some(b => b.slug !== 'custom');
        const bookCardsHtml = dashBooks.map(b => {
            const isCustom = b.slug === 'custom';
            const wordCount = parseInt(b.word_count || 0, 10);
            const total = Math.max(1, wordCount);
            const started = parseInt(b.started_words || 0, 10);
            const mastered = parseInt(b.mastered_words || 0, 10);
            const progPct = wordCount > 0 ? Math.round((started / total) * 100) : 0;
            const unitLabel = isCustom ? 'Personal Deck' : `${b.loaded_units} Units`;
            return `
                <div class="book-summary-card">
                    <div class="bsc-top">
                        <div>
                            <div class="bsc-title">${this.esc(b.title)}</div>
                            <div class="bsc-author">${this.esc(b.author)} • ${unitLabel}</div>
                        </div>
                        <span class="bsc-level" style="background:${b.color}22; color:${b.color}; border:1px solid ${b.color}44">
                            ${this.esc(b.level)}
                        </span>
                    </div>
                    <p style="font-size:0.84rem; color:var(--text-secondary)">${this.esc(b.description || '')}</p>
                    <div class="prog-line">
                        <div class="prog-fill" style="width:${progPct}%; background:${b.color}"></div>
                    </div>
                    <div class="bsc-meta">
                        <span>Started: <strong>${started}/${wordCount}</strong> (${progPct}%)</span>
                        <span>Mastered: <strong>${mastered}</strong></span>
                    </div>
                    <div class="bsc-actions">
                        ${isCustom ? `
                            <button class="btn btn-sm btn-primary" onclick="App.openAddWordModal()">＋ Add Word</button>
                            ${wordCount > 0 ? `<button class="btn btn-sm btn-glass" onclick="App.startBookSession(${b.id}, '${this.escAttr(b.title)}', 'flashcard')">🃏 Study (${wordCount})</button>` : ''}
                            <button class="btn btn-sm btn-ghost" onclick="App.openUnitInWordBank('personal')">View →</button>
                        ` : `
                            <button class="btn btn-sm btn-primary" onclick="App.startBookSession(${b.id}, '${this.escAttr(b.title)}', 'flashcard')">🃏 Study Book</button>
                            <button class="btn btn-sm btn-glass" onclick="App.startBookSession(${b.id}, '${this.escAttr(b.title)}', 'quiz')">📝 Quiz</button>
                            <button class="btn btn-sm btn-ghost" onclick="App.navigate('books')">Units →</button>
                        `}
                    </div>
                </div>
            `;
        }).join('');
        const importCtaCard = hasImportedBooks ? '' : `
            <div class="book-summary-card empty-import-card">
                <div class="bsc-top">
                    <div>
                        <div class="bsc-title">📥 Import Your Vocabulary Book</div>
                        <div class="bsc-author">JSON or CSV • Auto-creates units</div>
                    </div>
                </div>
                <p style="font-size:0.84rem; color:var(--text-secondary)">Upload your own vocabulary book file (.json or .csv) to unlock units, definitions, collocations, and exam tips.</p>
                <div class="bsc-actions">
                    <button class="btn btn-sm btn-primary" onclick="App.openImportBookModal()">📥 Import Book File</button>
                    <a href="examples/sample-book.json" download class="btn btn-sm btn-ghost">⬇ Sample JSON</a>
                </div>
            </div>
        `;
        document.getElementById('dashboard-books').innerHTML = bookCardsHtml + importCtaCard;
    },

    async timeTravel(step) {
        const res = await this.api('time_travel', 'POST', { step });
        if (res.ok) {
            const msg = step === 'reset'
                ? `Clock reset back to real today (${res.today}).`
                : `Clock advanced to ${res.today}! Words scheduled for tomorrow are now due.`;
            this.toast(msg, 'success');
            await this.navigate(this.state.currentView === 'study' ? 'dashboard' : this.state.currentView);
        }
    },

    /* ==================== BOOKS & UNITS EXPLORER ==================== */

    async loadBooksView() {
        const res = await this.api('books');
        if (!res.ok) return;
        this.state.booksCache = res.books;

        const container = document.getElementById('books-container');
        const hasImportedBooks = res.books.some(b => b.slug !== 'custom');
        const importBanner = hasImportedBooks ? '' : `
            <div class="panel glass empty-import-panel">
                <div>
                    <h3>📥 No Books Imported Yet</h3>
                    <p style="color:var(--text-secondary); margin-top:4px;">Upload your own <strong>.json</strong> or <strong>.csv</strong> vocabulary book to populate units, flashcards, quizzes, and exam tips automatically.</p>
                </div>
                <div style="display:flex; gap:8px; flex-wrap:wrap;">
                    <button class="btn btn-sm btn-primary" onclick="App.openImportBookModal()">📥 Import Your First Book (.json / .csv)</button>
                    <a href="examples/sample-book.json" download class="btn btn-sm btn-glass">⬇ Sample JSON</a>
                    <a href="examples/sample-book.csv" download class="btn btn-sm btn-glass">⬇ Sample CSV</a>
                </div>
            </div>
        `;
        container.innerHTML = importBanner + res.books.map(book => {
            const isCustom = book.slug === 'custom';
            const totalBookWords = book.units.reduce((acc, u) => acc + parseInt(u.word_count || 0, 10), 0);
            return `
            <div class="panel glass">
                <div class="panel-head" style="border-bottom:1px solid var(--border-glass); padding-bottom:14px; flex-wrap:wrap;">
                    <div>
                        <h3 style="font-size:1.18rem;">${isCustom ? '✨' : '📘'} ${this.esc(book.title)}</h3>
                        <small style="color:var(--text-secondary)">${this.esc(book.author)} — ${this.esc(book.level)} • ${totalBookWords} Words</small>
                    </div>
                    <div style="display:flex; gap:8px; align-items:center; flex-wrap:wrap;">
                        ${isCustom
                            ? `<button class="btn btn-xs btn-primary" onclick="App.openAddWordModal()">＋ Add Custom Word</button>`
                            : `<button class="btn btn-xs btn-ghost" style="color:var(--rose);" onclick="App.deleteBook(${Number(book.id)}, '${this.escAttr(book.title)}')">🗑️ Remove</button>`}
                        <span class="badge-subtle">${book.units.length} ${book.units.length === 1 ? 'Deck' : 'Units'}</span>
                    </div>
                </div>

                <div class="units-grid">
                    ${book.units.map(u => {
                        const wordCount = parseInt(u.word_count || 0, 10);
                        const total = Math.max(1, wordCount);
                        const seen = parseInt(u.seen_count || 0, 10);
                        const pct = wordCount > 0 ? Math.round((seen / total) * 100) : 0;
                        const due = parseInt(u.due_count || 0, 10);
                        return `
                            <div class="unit-card">
                                <div>
                                    <div class="uc-head" style="margin-bottom:10px;">
                                        <span class="uc-num">${isCustom ? 'Personal' : `Unit ${u.unit_number}`}</span>
                                        <span class="uc-skill">🎯 ${this.esc(u.skill)}</span>
                                    </div>
                                    <h4>${this.esc(u.title)}</h4>
                                    <div style="font-size:0.8rem; color:var(--text-secondary); margin-top:4px;">
                                        ${wordCount} Words • ${u.mastered_count} Mastered
                                        ${due > 0 ? `<span style="color:var(--rose); font-weight:700;"> • ${due} Due</span>` : ''}
                                    </div>
                                </div>

                                <div>
                                    <div class="prog-line" style="margin-bottom:12px;">
                                        <div class="prog-fill" style="width:${pct}%; background:${book.color}"></div>
                                    </div>
                                    <div class="uc-actions">
                                        ${wordCount > 0 ? `
                                            <button class="btn btn-xs btn-primary" style="flex:1" onclick="App.startUnitSession(${u.id}, '${isCustom ? 'My Custom Words' : `Unit ${u.unit_number}: ${this.escAttr(u.title)}`}', 'flashcard')">🃏 Cards</button>
                                            <button class="btn btn-xs btn-glass" style="flex:1" onclick="App.startUnitSession(${u.id}, '${isCustom ? 'My Custom Words' : `Unit ${u.unit_number}: ${this.escAttr(u.title)}`}', 'quiz')">📝 Quiz</button>
                                        ` : `
                                            <button class="btn btn-xs btn-primary" style="flex:1" onclick="App.openAddWordModal()">＋ Add Your First Word</button>
                                        `}
                                        <button class="btn btn-xs btn-ghost" onclick="App.openUnitInWordBank(${isCustom ? "'personal'" : Number(book.id)})" title="Browse in Word Bank">🔍</button>
                                    </div>
                                </div>
                            </div>
                        `;
                    }).join('')}
                </div>
            </div>
            `;
        }).join('');
    },

    openUnitInWordBank(bookId) {
        if (bookId === 'personal') {
            document.getElementById('dict-search').value = '';
            document.getElementById('dict-status').value = 'all';
            document.getElementById('dict-book').value = bookId;
            return this.navigate('dictionary');
        }
        return this.navigate('dictionary', String(bookId));
    },

    /* ==================== CUSTOM VOCABULARY MODAL ==================== */

    openAddWordModal(wordId = 0) {
        this.closeMobileMenu();
        const modal = document.getElementById('custom-word-modal');
        if (!modal) return;
        const form = document.getElementById('custom-word-form');
        const word = this.state.dictItems.find(item => Number(item.id) === wordId && Number(item.owner_user_id) > 0);
        if (wordId && !word) return;
        form.reset();
        form.dataset.wordId = wordId;
        document.getElementById('custom-word-title').textContent = word ? 'Edit Custom Word' : 'Add Custom Word';
        form.querySelector('button[type="submit"]').textContent = word ? 'Save Changes' : '＋ Save to My Custom Book';
        if (word) {
            for (const field of ['word', 'part_of_speech', 'en_definition', 'fa_meaning', 'fa_definition', 'examples', 'collocations']) {
                form.elements[field].value = word[field] ?? '';
            }
            for (const field of ['examples', 'collocations']) {
                form.elements[field].value = form.elements[field].value.split('|').map(value => value.trim()).join('\n');
            }
        }
        modal.classList.remove('hidden');
        document.getElementById('cw-error').textContent = '';
        document.body.style.overflow = 'hidden';
        setTimeout(() => document.getElementById('cw-word')?.focus(), 120);
    },

    closeAddWordModal() {
        const modal = document.getElementById('custom-word-modal');
        if (!modal || modal.querySelector('button[type="submit"]:disabled')) return;
        modal.classList.add('hidden');
        document.body.style.overflow = '';
    },

    async handleAddCustomWord(e) {
        e.preventDefault();
        const form = e.currentTarget;
        const submit = form.querySelector('button[type="submit"]');
        if (submit.disabled) return;
        const error = document.getElementById('cw-error');
        error.textContent = '';
        const payload = Object.fromEntries(new FormData(form));
        if (!payload.en_definition.trim() && !payload.fa_meaning.trim() && !payload.fa_definition.trim()) {
            error.textContent = 'Enter an English definition, Persian meaning, or Persian explanation.';
            form.elements.en_definition.focus();
            return;
        }
        const wordId = Number(form.dataset.wordId);
        const saveLabel = submit.textContent;
        submit.disabled = true;
        submit.textContent = 'Saving…';
        if (wordId) payload.word_id = wordId;
        const res = await this.api(wordId ? 'edit_custom_word' : 'add_custom_word', 'POST', payload);
        submit.disabled = false;
        submit.textContent = saveLabel;
        if (res.ok) {
            this.toast(res.message || 'Custom word added!', 'success');
            form.reset();
            this.closeAddWordModal();
            if (wordId) {
                await this.resetAndLoadDictionary();
            } else {
                await this.openUnitInWordBank('personal');
            }
        } else {
            error.textContent = res.error || 'Could not save custom word.';
        }
    },

    async deleteCustomWord(wordId) {
        const wordText = this.state.dictItems.find(w => Number(w.id) === wordId)?.word;
        if (!wordText) return;
        if (!confirm(`Delete "${wordText}" from your Custom Vocabulary book?`)) return;
        const res = await this.api('delete_custom_word', 'POST', { word_id: wordId });
        if (res.ok) {
            this.toast(`"${wordText}" deleted.`, 'info');
            await this.resetAndLoadDictionary();
        } else {
            this.toast(res.error || 'Could not delete word.', 'error');
        }
    },

    /* ==================== IMPORT / DELETE BOOK ==================== */

    openImportBookModal() {
        this.closeMobileMenu();
        const modal = document.getElementById('import-book-modal');
        if (!modal) return;
        const form = document.getElementById('import-book-form');
        form.reset();
        document.getElementById('ib-file-label').textContent = 'Click to choose a file or drag & drop here';
        document.getElementById('ib-file-meta').textContent = 'Supports JSON book packs, single-book JSON, word arrays, or CSV (max 10 MB)';
        document.getElementById('ib-dropzone')?.classList.remove('dragover');
        document.getElementById('ib-error').textContent = '';
        modal.classList.remove('hidden');
        document.body.style.overflow = 'hidden';
    },

    closeImportBookModal() {
        const modal = document.getElementById('import-book-modal');
        if (!modal || modal.querySelector('button[type="submit"]:disabled')) return;
        modal.classList.add('hidden');
        document.body.style.overflow = '';
    },

    updateSelectedBookFileLabel(file) {
        const label = document.getElementById('ib-file-label');
        const meta = document.getElementById('ib-file-meta');
        if (!file || !label || !meta) return;
        const kb = (file.size / 1024).toFixed(file.size > 1024 * 1024 ? 0 : 1);
        const sizeStr = file.size > 1024 * 1024 ? `${(file.size / (1024 * 1024)).toFixed(2)} MB` : `${kb} KB`;
        label.textContent = `Selected: ${file.name}`;
        meta.textContent = `${sizeStr} • Ready to import`;
        const titleInput = document.getElementById('ib-title');
        if (titleInput && !titleInput.value.trim()) {
            titleInput.placeholder = file.name.replace(/\.(json|csv)$/i, '').replace(/[-_]+/g, ' ');
        }
    },

    handleBookFileChange(event) {
        const file = event.target.files?.[0];
        if (file) {
            this.updateSelectedBookFileLabel(file);
            document.getElementById('ib-error').textContent = '';
        }
    },

    handleBookDragOver(event) {
        event.preventDefault();
        event.currentTarget.classList.add('dragover');
    },

    handleBookDragLeave(event) {
        event.currentTarget.classList.remove('dragover');
    },

    handleBookDrop(event) {
        event.preventDefault();
        event.currentTarget.classList.remove('dragover');
        const file = event.dataTransfer?.files?.[0];
        if (!file) return;
        if (!/\.(json|csv)$/i.test(file.name)) {
            document.getElementById('ib-error').textContent = 'Only .json and .csv files are supported.';
            return;
        }
        const input = document.getElementById('ib-file');
        if (input && typeof DataTransfer !== 'undefined') {
            const dt = new DataTransfer();
            dt.items.add(file);
            input.files = dt.files;
        }
        this.updateSelectedBookFileLabel(file);
        document.getElementById('ib-error').textContent = '';
    },

    async handleImportBook(e) {
        e.preventDefault();
        const form = e.currentTarget;
        const submit = form.querySelector('button[type="submit"]');
        const error = document.getElementById('ib-error');
        const fileInput = document.getElementById('ib-file');
        if (submit.disabled) return;
        error.textContent = '';

        const file = fileInput?.files?.[0];
        if (!file) {
            error.textContent = 'Please select a .json or .csv file to import.';
            return;
        }

        const fd = new FormData(form);
        const origLabel = submit.textContent;
        submit.disabled = true;
        submit.textContent = 'Importing…';

        let res;
        try {
            const response = await fetch('api.php?action=import_book', {
                method: 'POST',
                cache: 'no-store',
                body: fd
            });
            res = await response.json();
        } catch (err) {
            res = { ok: false, error: 'Cannot reach api.php. Please run this app on a PHP server/host.' };
        }

        submit.disabled = false;
        submit.textContent = origLabel;

        if (res.ok) {
            this.toast(res.message || 'Book imported successfully!', 'success');
            this.closeImportBookModal();
            const targetView = ['dashboard', 'books', 'dictionary', 'tips'].includes(this.state.currentView)
                ? this.state.currentView
                : 'books';
            await this.navigate(targetView);
        } else {
            error.textContent = res.error || 'Could not import book file.';
        }
    },

    async deleteBook(bookId, bookTitle) {
        if (!confirm(`Remove "${bookTitle}" and all of its units, words, tips, and progress? This cannot be undone.`)) return;
        const res = await this.api('delete_book', 'POST', { book_id: bookId });
        if (res.ok) {
            this.toast(res.message || 'Book removed.', 'info');
            await this.navigate(this.state.currentView === 'books' ? 'books' : 'dashboard');
        } else {
            this.toast(res.error || 'Could not remove book.', 'error');
        }
    },

    /* ==================== INTERACTIVE STUDY ROOM ==================== */

    async startDailyReview(preferredMode = 'flashcard') {
        const res = await this.api('study_session', 'GET', null, 'source=daily&include_new=1');
        if (!res.ok) return;
        this.launchStudyQueue('Daily Smart Review', res.queue, preferredMode);
    },

    async startUnitSession(unitId, title, preferredMode = 'flashcard') {
        const res = await this.api('study_session', 'GET', null, `source=unit&unit_id=${unitId}`);
        if (!res.ok) return;
        this.launchStudyQueue(title, res.queue, preferredMode);
    },

    async startBookSession(bookId, title, preferredMode = 'flashcard') {
        const res = await this.api('study_session', 'GET', null, `source=book&book_id=${bookId}`);
        if (!res.ok) return;
        this.launchStudyQueue(title, res.queue, preferredMode);
    },

    async startCustomSession(source) {
        const title = source === 'weak' ? 'Trouble Words Drill' : 'Bookmarked Words Review';
        const res = await this.api('study_session', 'GET', null, `source=${source}`);
        if (!res.ok) return;
        if (!res.queue || res.queue.length === 0) {
            this.toast(source === 'weak' ? 'No trouble words yet! Take a quiz or review cards first.' : 'No bookmarked words yet! Star words during study.', 'info');
            return;
        }
        this.launchStudyQueue(title, res.queue, 'flashcard');
    },

    launchStudyQueue(title, queue, mode = 'flashcard') {
        if (!queue || queue.length === 0) {
            const totalLoaded = (this.state.booksCache || []).reduce((acc, b) => acc + parseInt(b.word_count || 0, 10), 0);
            const msg = totalLoaded === 0
                ? 'No words loaded yet. Import a .json/.csv book or add a custom word first!'
                : 'All caught up for today! Use "Simulate +1 Day" in the sidebar or pick any Unit to practice ahead.';
            this.toast(msg, totalLoaded === 0 ? 'info' : 'success');
            return;
        }

        this.state.study = {
            title,
            mode,
            quizDirection: 'def_to_word',
            queue,
            index: 0,
            flipped: false,
            showPersian: false,
            answered: false,
            sessionXP: 0,
            correctCount: 0,
            tomorrowCount: 0,
            graduatedCount: 0
        };

        this.closeMobileMenu();
        this.state.currentView = 'study';
        this.syncNavActive('study');
        document.querySelectorAll('.view-section').forEach(sec => sec.classList.toggle('hidden', sec.id !== 'view-study'));

        document.getElementById('study-session-title').textContent = title;
        this.syncModeButtons();
        this.renderStudyCard();
    },

    setStudyMode(mode) {
        this.state.study.mode = mode;
        this.state.study.flipped = false;
        this.state.study.answered = false;
        this.syncModeButtons();
        this.renderStudyCard();
    },

    syncModeButtons() {
        document.querySelectorAll('.mode-btn').forEach(b => {
            b.classList.toggle('active', b.dataset.mode === this.state.study.mode);
        });
    },

    renderStudyCard() {
        const st = this.state.study;
        const total = st.queue.length;

        if (st.index >= total) {
            this.renderSessionComplete();
            return;
        }

        const item = st.queue[st.index];
        document.getElementById('study-progress-text').textContent = `${st.index + 1} / ${total}`;
        document.getElementById('study-progress-fill').style.width = `${Math.round((st.index / total) * 100)}%`;

        if (st.mode === 'flashcard') {
            this.renderFlashcard(item);
        } else if (st.mode === 'quiz') {
            this.renderQuizCard(item);
        } else {
            this.renderSpellingCard(item);
        }
    },

    renderFlashcard(item) {
        const stage = document.getElementById('study-stage');
        const examples = (item.examples || '').split('|').map(s => s.trim()).filter(Boolean);
        const collocs = (item.collocations || '').split('|').map(s => s.trim()).filter(Boolean);
        const sp = item.schedule_preview || { again: 1, hard: 1, good: 3, easy: 7 };
        const boxText = parseInt(item.box_level, 10) > 0 ? `Box ${item.box_level}` : 'New Word';

        const showFa = this.state.study.showPersian;
        const hasFa = Boolean((item.fa_meaning || '').trim() || (item.fa_definition || '').trim());

        stage.innerHTML = `
            <div class="flashcard-scene">
                <div id="active-flashcard" class="flashcard-3d ${this.state.study.flipped ? 'is-flipped' : ''}" onclick="App.flipCard(event)">
                    <!-- FRONT FACE -->
                    <div class="fc-face fc-front">
                        <div class="fc-meta-bar">
                            <span class="fc-book-pill">${this.esc(item.book_title)} • Unit ${item.unit_number}</span>
                            <div style="display:flex; gap:8px; align-items:center;">
                                <span class="badge-subtle">${boxText}</span>
                                <button type="button" class="fc-star-btn ${parseInt(item.is_bookmarked, 10) ? 'starred' : ''}" onclick="App.toggleBookmark(event, ${item.id})">
                                    ${parseInt(item.is_bookmarked, 10) ? '★ Saved' : '☆ Save'}
                                </button>
                            </div>
                        </div>

                        <div class="fc-front-center">
                            <div class="fc-word-main">${this.esc(item.word)}</div>
                            <span class="fc-pos-badge">${this.esc(item.part_of_speech)}</span>
                            ${this.pronunciationButton(item.word)}
                        </div>

                        <div class="fc-flip-hint">
                            Tap card or press <kbd style="padding:2px 7px; border-radius:6px; border:1px solid var(--border-glass);">Space</kbd> to reveal explanation
                        </div>
                    </div>

                    <!-- BACK FACE -->
                    <div class="fc-face fc-back" onclick="event.stopPropagation()">
                        <div>
                            <div class="fc-back-header">
                                <div>
                                    <strong style="font-size:1.55rem;">${this.esc(item.word)}</strong>
                                    <span class="fc-pos-badge" style="margin-left:8px;">${this.esc(item.part_of_speech)}</span>
                                </div>
                                <div style="display:flex; gap:8px; align-items:center; flex-wrap:wrap;">
                                    ${this.pronunciationButton(item.word)}
                                    ${hasFa ? `
                                        <button type="button" class="btn btn-xs ${showFa ? 'btn-primary' : 'btn-accent'}" onclick="App.toggleCardPersian(event)">
                                            ${showFa ? '🇬🇧 Hide فارسی' : '🇮🇷 فارسی / Persian'}
                                        </button>
                                    ` : ''}
                                    <button type="button" class="btn btn-xs btn-glass" onclick="App.flipCard(event)">↺ Flip</button>
                                </div>
                            </div>

                            ${hasFa ? `
                                <div id="fc-persian-panel" class="fc-persian-box ${showFa ? '' : 'hidden'}">
                                    ${item.fa_meaning ? `<div class="fc-fa-meaning-pill">📌 ${this.esc(item.fa_meaning)}</div>` : ''}
                                    ${item.fa_definition ? `<div class="fc-fa-def">${this.esc(item.fa_definition)}</div>` : ''}
                                </div>
                            ` : ''}

                            ${item.en_definition ? `
                                <div class="fc-detail-block">
                                    <span class="fc-detail-label">ACADEMIC ENGLISH DEFINITION</span>
                                    <div class="fc-en-def">${this.highlightWord(item.en_definition, item.word)}</div>
                                </div>
                            ` : ''}

                            ${examples.length ? `
                                <div class="fc-detail-block">
                                    <span class="fc-detail-label">ENGLISH CONTEXT EXAMPLES</span>
                                    <ul class="fc-examples">
                                        ${examples.map(ex => `<li>${this.highlightWord(ex, item.word)}</li>`).join('')}
                                    </ul>
                                </div>
                            ` : ''}

                            ${collocs.length ? `
                                <div class="fc-detail-block">
                                    <span class="fc-detail-label">KEY COLLOCATIONS</span>
                                    <div class="colloc-chips">
                                        ${collocs.map(c => `<span class="colloc-chip">${this.esc(c)}</span>`).join('')}
                                    </div>
                                </div>
                            ` : ''}
                        </div>

                        <div class="fc-note-row">
                            <input type="text" id="card-note-input" value="${this.escAttr(item.user_note || '')}" placeholder="Write your own English sentence or memory hook...">
                            <button type="button" class="btn btn-sm btn-glass" onclick="App.saveNote(${item.id})">Save Note</button>
                        </div>
                    </div>
                </div>
            </div>

            <div class="srs-actions">
                <button class="srs-btn srs-again" onclick="App.rateWord('again')">
                    <strong>1 · Again</strong>
                    <small>Ask Tomorrow (${sp.again}d)</small>
                </button>
                <button class="srs-btn srs-hard" onclick="App.rateWord('hard')">
                    <strong>2 · Hard</strong>
                    <small>Ask Tomorrow (${sp.hard}d)</small>
                </button>
                <button class="srs-btn srs-good" onclick="App.rateWord('good')">
                    <strong>3 · Learned</strong>
                    <small>Next in ${sp.good} days</small>
                </button>
                <button class="srs-btn srs-easy" onclick="App.rateWord('easy')">
                    <strong>4 · Mastered</strong>
                    <small>Next in ${sp.easy} days</small>
                </button>
            </div>
        `;
    },

    flipCard(e) {
        if (e) e.stopPropagation();
        this.state.study.flipped = !this.state.study.flipped;
        const card = document.getElementById('active-flashcard');
        if (card) card.classList.toggle('is-flipped', this.state.study.flipped);
    },

    toggleCardPersian(e) {
        if (e) e.stopPropagation();
        this.state.study.showPersian = !this.state.study.showPersian;
        const item = this.state.study.queue[this.state.study.index];
        if (item) this.renderFlashcard(item);
    },

    renderQuizCard(item) {
        const stage = document.getElementById('study-stage');
        const dir = this.state.study.quizDirection;
        const options = dir === 'def_to_word' ? (item.quiz_en_options || []) : (item.quiz_def_options || []);

        stage.innerHTML = `
            <div class="quiz-card glass">
                <div class="quiz-type-toggle">
                    <span class="fc-book-pill">${this.esc(item.book_title)} • Unit ${item.unit_number}</span>
                    <button class="btn btn-xs btn-glass" onclick="App.toggleQuizDirection()">
                        ⇄ Switch Format: ${dir === 'def_to_word' ? 'Definition → Word' : 'Word → Definition'}
                    </button>
                </div>

                <div class="quiz-prompt-box">
                    ${dir === 'def_to_word' ? `
                        <span class="fc-detail-label">WHICH ENGLISH WORD MATCHES THIS DEFINITION? (${this.esc(item.part_of_speech).toUpperCase()})</span>
                        <p dir="auto" style="font-size:1.12rem; font-weight:600; margin-top:6px;">${this.maskWord(item.en_definition || item.fa_meaning || item.fa_definition, item.word)}</p>
                    ` : `
                        <span class="fc-detail-label">CHOOSE THE ACCURATE DEFINITION FOR:</span>
                        <div style="font-size:2rem; font-weight:800; margin-top:4px;">${this.esc(item.word)} <span class="fc-pos-badge">${this.esc(item.part_of_speech)}</span> ${this.pronunciationButton(item.word)}</div>
                    `}
                </div>

                <div class="quiz-options-grid" style="${dir === 'word_to_def' ? 'grid-template-columns: 1fr;' : ''}">
                    ${options.map((opt, idx) => `
                        <button class="quiz-opt" data-correct="${opt.correct ? '1' : '0'}" onclick="App.submitQuizOption(this, ${opt.correct ? 'true' : 'false'})" style="${dir === 'word_to_def' ? 'text-align:left; font-size:0.9rem;' : ''}">
                            ${idx + 1}. <bdi>${dir === 'word_to_def' ? this.maskWord(opt.text, item.word) : this.esc(opt.text)}</bdi>
                        </button>
                    `).join('')}
                </div>

                <div id="quiz-feedback-area" class="hidden"></div>
            </div>
        `;
    },

    toggleQuizDirection() {
        this.state.study.quizDirection = this.state.study.quizDirection === 'def_to_word' ? 'word_to_def' : 'def_to_word';
        this.state.study.answered = false;
        this.renderStudyCard();
    },

    async submitQuizOption(btnEl, isCorrect) {
        if (this.state.study.answered) return;
        this.state.study.answered = true;

        document.querySelectorAll('.quiz-opt').forEach(b => {
            b.disabled = true;
            if (b.dataset.correct === '1') b.classList.add('correct');
        });
        if (!isCorrect) btnEl.classList.add('wrong');

        const item = this.state.study.queue[this.state.study.index];
        const rating = isCorrect ? 'good' : 'again';
        const res = await this.api('submit_review', 'POST', {
            word_id: item.id,
            rating,
            study_mode: 'quiz'
        });

        const days = res.ok ? res.schedule.interval_days : (isCorrect ? 3 : 1);
        this.recordSessionStats(rating, res.ok ? res.schedule.xp_earned : 5, days, item);

        const fb = document.getElementById('quiz-feedback-area');
        fb.className = 'quiz-feedback';
        fb.innerHTML = `
            <div style="display:flex; justify-content:space-between; align-items:center; flex-wrap:wrap; gap:10px;">
                <div>
                    <strong style="color:${isCorrect ? 'var(--emerald)' : 'var(--rose)'}; font-size:1rem;">
                        ${isCorrect ? `✓ Spot on! Scheduled in ${days} days.` : '✕ Not quite! Scheduled for review tomorrow (1d).'}
                    </strong>
                    <div style="font-size:0.86rem; color:var(--text-secondary); margin-top:4px;">
                        <strong>${this.esc(item.word)}</strong> ${this.pronunciationButton(item.word)} <bdi>${this.esc(item.en_definition || item.fa_meaning || item.fa_definition)}</bdi>
                    </div>
                </div>
                <button class="btn btn-primary" onclick="App.nextCard()">Next Word →</button>
            </div>
        `;
    },

    renderSpellingCard(item) {
        const stage = document.getElementById('study-stage');
        const w = item.word.trim();
        const hint = w.charAt(0) + ' ' + '_ '.repeat(Math.max(1, w.length - 2)) + (w.length > 1 ? w.charAt(w.length - 1) : '');

        stage.innerHTML = `
            <div class="quiz-card glass">
                <div class="quiz-type-toggle">
                    <span class="fc-book-pill">${this.esc(item.book_title)} • Unit ${item.unit_number}</span>
                    <span class="badge-subtle">English Spelling Check</span>
                </div>

                <div class="quiz-prompt-box">
                    <span class="fc-detail-label">TYPE THE EXACT WORD FOR THIS DEFINITION (${this.esc(item.part_of_speech).toUpperCase()})</span>
                    <p dir="auto" style="font-size:1.08rem; font-weight:600; margin:8px 0 14px;">${this.maskWord(item.en_definition || item.fa_meaning || item.fa_definition, item.word)}</p>
                    <div style="font-family:monospace; font-size:1.1rem; color:var(--amber); letter-spacing:2px;">
                        Hint: ${this.esc(hint)} (${w.length} letters)
                    </div>
                </div>

                <form onsubmit="App.submitSpelling(event)" style="display:flex; gap:10px;">
                    <input type="text" id="spelling-input" placeholder="Type the exact English spelling..." autocomplete="off" autofocus required style="font-size:1.1rem; font-weight:700;">
                    <button type="submit" id="spelling-submit-btn" class="btn btn-primary">Check Spelling</button>
                </form>

                <div id="spelling-feedback" class="hidden"></div>
            </div>
        `;
        setTimeout(() => document.getElementById('spelling-input')?.focus(), 50);
    },

    async submitSpelling(e) {
        e.preventDefault();
        if (this.state.study.answered) {
            this.nextCard();
            return;
        }
        this.state.study.answered = true;

        const item = this.state.study.queue[this.state.study.index];
        const typed = (document.getElementById('spelling-input').value || '').trim().toLowerCase();
        const target = item.word.trim().toLowerCase();
        const isCorrect = typed === target || typed === target.replace('-', '');

        const rating = isCorrect ? 'good' : 'again';
        const res = await this.api('submit_review', 'POST', {
            word_id: item.id,
            rating,
            study_mode: 'spelling'
        });

        const days = res.ok ? res.schedule.interval_days : (isCorrect ? 3 : 1);
        this.recordSessionStats(rating, res.ok ? res.schedule.xp_earned : 5, days, item);

        document.getElementById('spelling-submit-btn').textContent = 'Next →';
        const fb = document.getElementById('spelling-feedback');
        fb.className = 'quiz-feedback';
        fb.innerHTML = `
            <strong style="color:${isCorrect ? 'var(--emerald)' : 'var(--rose)'}; display:block; margin-bottom:4px;">
                ${isCorrect ? `✓ Perfect spelling! Next review in ${days} days.` : `✕ Correct spelling: "${this.esc(item.word)}" — Scheduled for tomorrow (1d).`}
            </strong>
            <small style="color:var(--text-secondary)">Press Enter or click Next to continue.</small>
        `;
    },

    async rateWord(rating) {
        const st = this.state.study;
        const item = st.queue[st.index];
        if (!item) return;

        const res = await this.api('submit_review', 'POST', {
            word_id: item.id,
            rating,
            study_mode: 'flashcard'
        });

        if (res.ok) {
            const days = res.schedule.interval_days;
            this.recordSessionStats(rating, res.schedule.xp_earned, days, item);
            document.getElementById('ui-xp').textContent = res.new_xp;
            document.getElementById('ui-streak').textContent = res.streak_days;

            const msg = days === 1
                ? `"${item.word}" scheduled for tomorrow's review.`
                : `"${item.word}" learned! Next review in ${days} days.`;
            this.toast(msg, rating === 'again' ? 'info' : 'success');
        }
        this.nextCard();
    },

    recordSessionStats(rating, xp, days, item) {
        const st = this.state.study;
        st.sessionXP += xp;
        if (rating !== 'again') st.correctCount++;
        if (days <= 1) st.tomorrowCount++;
        else st.graduatedCount++;

        // If user clicked 'Again' and it hasn't been re-queued in this session yet, append once to reinforce!
        if (rating === 'again' && !item._requeued) {
            const clone = Object.assign({}, item, { _requeued: true });
            st.queue.push(clone);
        }
    },

    nextCard() {
        this.state.study.index++;
        this.state.study.flipped = false;
        this.state.study.answered = false;
        this.renderStudyCard();
    },

    renderSessionComplete() {
        document.getElementById('study-progress-fill').style.width = '100%';
        const st = this.state.study;
        const total = Math.max(1, st.queue.length);
        const acc = Math.round((st.correctCount / total) * 100);

        document.getElementById('study-stage').innerHTML = `
            <div class="quiz-card glass" style="text-align:center; padding:42px 30px;">
                <div style="font-size:3.4rem; margin-bottom:10px;">🎉</div>
                <h2 style="font-size:1.75rem; font-weight:800; margin-bottom:8px;">Session Complete!</h2>
                <p style="color:var(--text-secondary); max-width:500px; margin:0 auto 26px;">
                    Your learning history and Spaced Repetition intervals have been saved to your account.
                </p>

                <div class="stats-grid" style="margin-bottom:28px; text-align:left;">
                    <div class="stat-card glass">
                        <div class="sc-icon sc-indigo">✨</div>
                        <div><span class="sc-label">XP Earned</span><strong>+${st.sessionXP}</strong></div>
                    </div>
                    <div class="stat-card glass">
                        <div class="sc-icon sc-emerald">🎯</div>
                        <div><span class="sc-label">Session Recall</span><strong>${acc}%</strong></div>
                    </div>
                    <div class="stat-card glass">
                        <div class="sc-icon sc-rose">📅</div>
                        <div><span class="sc-label">Ask Tomorrow</span><strong>${st.tomorrowCount}</strong></div>
                    </div>
                    <div class="stat-card glass">
                        <div class="sc-icon sc-amber">🚀</div>
                        <div><span class="sc-label">Long-Term (3d+)</span><strong>${st.graduatedCount}</strong></div>
                    </div>
                </div>

                <div style="display:flex; justify-content:center; gap:12px; flex-wrap:wrap;">
                    <button class="btn btn-primary btn-lg" onclick="App.navigate('dashboard')">Return to Dashboard</button>
                    <button class="btn btn-glass btn-lg" onclick="App.navigate('books')">Choose Another Unit</button>
                    <button class="btn btn-accent btn-lg" onclick="App.timeTravel('next')">⏩ Simulate Tomorrow (+1d)</button>
                </div>
            </div>
        `;
    },

    async toggleBookmark(e, wordId) {
        if (e) e.stopPropagation();
        const res = await this.api('toggle_bookmark', 'POST', { word_id: wordId });
        if (res.ok) {
            const item = this.state.study.queue[this.state.study.index];
            if (item && parseInt(item.id, 10) === wordId) {
                item.is_bookmarked = res.is_bookmarked;
                this.renderStudyCard();
            }
            this.toast(res.is_bookmarked ? 'Added to Bookmarked Words ★' : 'Removed from Bookmarks');
        }
    },

    async saveNote(wordId) {
        const note = document.getElementById('card-note-input')?.value || '';
        const res = await this.api('save_note', 'POST', { word_id: wordId, note });
        if (res.ok) {
            const item = this.state.study.queue[this.state.study.index];
            if (item) item.user_note = res.note;
            this.toast('Personal study note saved!', 'success');
        }
    },

    bindKeyboardShortcuts() {
        document.addEventListener('keydown', (e) => {
            if (e.key === 'Escape') {
                this.closeMobileMenu();
                this.closeImportBookModal();
                this.closeAddWordModal();
            }
            if (this.state.currentView !== 'study') return;
            if (document.activeElement?.matches('input, textarea, select, .pronunciation-btn')) return;

            const st = this.state.study;
            if (st.mode === 'flashcard' && st.index < st.queue.length) {
                if (e.code === 'Space') {
                    e.preventDefault();
                    this.flipCard();
                } else if (e.key === '1') {
                    this.rateWord('again');
                } else if (e.key === '2') {
                    this.rateWord('hard');
                } else if (e.key === '3') {
                    this.rateWord('good');
                } else if (e.key === '4') {
                    this.rateWord('easy');
                }
            }
        });
    },

    /* ==================== WORD BANK & HISTORY ==================== */

    async populateBookDropdown() {
        const sel = document.getElementById('dict-book');
        const res = await this.api('books');
        if (!res.ok) return;
        const selectedBook = sel.value;
        sel.options.length = 2;
        res.books.forEach(b => {
            if (b.slug === 'custom') return;
            const opt = document.createElement('option');
            opt.value = b.id;
            opt.textContent = b.title;
            sel.appendChild(opt);
        });
        if (Array.from(sel.options).some(option => option.value === selectedBook)) {
            sel.value = selectedBook;
        }
    },

    resetAndLoadDictionary() {
        this.state.dictItems = [];
        return this.loadDictionary(false);
    },

    loadMoreDictionary() {
        if (this.state.dictLoading) return;
        return this.loadDictionary(true);
    },

    async loadDictionary(append = false) {
        const q = document.getElementById('dict-search').value.trim();
        const bookId = document.getElementById('dict-book').value;
        const status = document.getElementById('dict-status').value;

        const request = ++this.state.dictRequest;
        this.state.dictLoading = true;
        const offset = append ? this.state.dictItems.length : 0;
        const query = `book_id=${encodeURIComponent(bookId)}&status=${encodeURIComponent(status)}&search=${encodeURIComponent(q)}&limit=${this.state.dictLimit}&offset=${offset}`;
        const res = await this.api('words', 'GET', null, query);
        if (request !== this.state.dictRequest) return;
        this.state.dictLoading = false;
        if (!res.ok) {
            this.toast(res.error || 'Could not load the Word Bank. Try again.', 'error');
            if (!append) {
                document.getElementById('dict-list').textContent = 'Could not load words. Try changing the filter or reopening Word Bank.';
                document.getElementById('dict-count-label').textContent = '';
                document.getElementById('dict-load-more-wrap')?.classList.add('hidden');
            }
            return;
        }

        this.state.dictTotal = res.total ?? res.words.length;
        if (append) {
            this.state.dictItems = this.state.dictItems.concat(res.words);
        } else {
            this.state.dictItems = res.words;
        }

        const lbl = document.getElementById('dict-count-label');
        if (lbl) {
            lbl.textContent = `Showing ${this.state.dictItems.length} of ${this.state.dictTotal} matching English words.`;
        }

        const wrap = document.getElementById('dict-list');
        const moreWrap = document.getElementById('dict-load-more-wrap');

        if (!this.state.dictItems.length) {
            const emptyMessage = bookId === 'personal' && !q && status === 'all'
                ? 'Your personal word list is empty. Use Add Custom Word to add your first word.'
                : 'No words match your current filter.';
            wrap.innerHTML = `<div class="panel glass" style="grid-column:1/-1; text-align:center; color:var(--text-secondary);">${emptyMessage}</div>`;
            if (moreWrap) moreWrap.classList.add('hidden');
            return;
        }

        wrap.innerHTML = this.state.dictItems.map(w => {
            const box = parseInt(w.box_level, 10);
            const boxTag = box === 0 ? 'Unseen' : (box >= 4 ? `Mastered (Box ${box})` : `Learning (Box ${box})`);
            const boxColor = box === 0 ? 'var(--text-muted)' : (box >= 4 ? 'var(--emerald)' : 'var(--amber)');
            const collocs = (w.collocations || '').split('|').map(s => s.trim()).filter(Boolean);
            const examples = (w.examples || '').split('|').map(s => s.trim()).filter(Boolean);
            const isCustomOwned = w.book_slug === 'custom' && parseInt(w.owner_user_id || 0, 10) > 0;

            return `
                <div class="word-item-card glass">
                    <div class="wic-head">
                        <div>
                            <span class="wic-word">${this.esc(w.word)}</span>
                            <span class="fc-pos-badge" style="margin-left:6px; font-size:0.7rem;">${this.esc(w.part_of_speech)}</span>
                            ${this.pronunciationButton(w.word)}
                        </div>
                        <div style="display:flex; align-items:center; gap:6px;">
                            <span style="font-size:0.75rem; font-weight:700; color:${boxColor}">${boxTag}</span>
                            ${isCustomOwned ? `
                                <button type="button" class="btn btn-xs btn-ghost" onclick="App.openAddWordModal(${Number(w.id)})">Edit</button>
                                <button type="button" class="btn btn-xs btn-ghost" style="color:var(--rose); padding:2px 6px;" onclick="App.deleteCustomWord(${Number(w.id)})" aria-label="Delete custom word">🗑️</button>
                            ` : ''}
                        </div>
                    </div>

                    ${w.en_definition ? `<p class="wic-def">${this.highlightWord(w.en_definition, w.word)}</p>` : ''}
                    ${w.fa_meaning || w.fa_definition ? `
                        <div class="wic-fa-row">
                            ${isCustomOwned ? '' : `<button type="button" class="btn btn-xs btn-ghost" style="padding:2px 8px; font-size:0.75rem;" onclick="this.nextElementSibling.classList.toggle('hidden')">🇮🇷 معنی فارسی</button>`}
                            <div class="wic-fa-box${isCustomOwned ? '' : ' hidden'}" lang="fa">
                                ${w.fa_meaning ? `<strong>${this.esc(w.fa_meaning)}</strong>` : ''}
                                ${w.fa_definition ? `<p>${this.esc(w.fa_definition)}</p>` : ''}
                            </div>
                        </div>
                    ` : ''}

                    ${examples.length ? `
                        <details>
                            <summary>Examples</summary>
                            <ul class="fc-examples">${examples.map(example => `<li>${this.highlightWord(example, w.word)}</li>`).join('')}</ul>
                        </details>
                    ` : ''}

                    ${collocs.length ? `
                        <div class="colloc-chips">
                            ${collocs.map(c => `<span class="colloc-chip">${this.esc(c)}</span>`).join('')}
                        </div>
                    ` : ''}

                    <div class="wic-foot">
                        <span>${this.esc(w.book_title)} • ${w.book_slug === 'custom' ? 'Personal' : `U${w.unit_number}`}</span>
                        <span>${w.next_review_date ? `Next: ${w.next_review_date}` : 'Not scheduled'}</span>
                    </div>
                </div>
            `;
        }).join('');

        if (moreWrap) {
            moreWrap.classList.toggle('hidden', this.state.dictItems.length >= this.state.dictTotal);
        }
    },

    async populateTipsBookDropdown() {
        const sel = document.getElementById('tips-book');
        if (!sel) return;
        const res = await this.api('books');
        if (!res.ok) return;
        const selected = sel.value || 'all';
        sel.options.length = 1;
        res.books.forEach(b => {
            if (b.slug === 'custom') return;
            const opt = document.createElement('option');
            opt.value = b.slug;
            opt.textContent = b.title;
            sel.appendChild(opt);
        });
        if (Array.from(sel.options).some(option => option.value === selected)) {
            sel.value = selected;
        } else {
            sel.value = 'all';
        }
    },

    async loadTips() {
        const q = document.getElementById('tips-search')?.value.trim() || '';
        const bookSlug = document.getElementById('tips-book')?.value || 'all';
        const category = document.getElementById('tips-category')?.value || 'all';
        const query = `book_slug=${encodeURIComponent(bookSlug)}&category=${encodeURIComponent(category)}&search=${encodeURIComponent(q)}`;
        const res = await this.api('tips', 'GET', null, query);
        if (!res.ok) return;

        const wrap = document.getElementById('tips-list');
        if (!res.tips || !res.tips.length) {
            wrap.innerHTML = `<div class="panel glass" style="grid-column:1/-1; text-align:center; color:var(--text-secondary);">No tips match your filter.</div>`;
            return;
        }

        const catStyle = {
            'Exam Tip': { icon: '🎯', bg: 'rgba(99, 102, 241, 0.16)', color: '#a5b4fc' },
            'Error Warning': { icon: '⚠️', bg: 'var(--rose-bg)', color: 'var(--rose)' },
            'Vocabulary Note': { icon: '📘', bg: 'var(--emerald-bg)', color: 'var(--emerald)' }
        };

        wrap.innerHTML = res.tips.map(t => {
            const st = catStyle[t.category] || catStyle['Exam Tip'];
            const bookLabel = this.esc(t.book_title || t.book_slug);
            return `
                <div class="word-item-card glass">
                    <div class="wic-head" style="gap:8px;">
                        <span class="status-tag" style="background:${st.bg}; color:${st.color};">${st.icon} ${this.esc(t.category)}</span>
                        <span class="badge-subtle">${bookLabel} • Unit ${t.unit_number}</span>
                    </div>
                    <h4 style="font-size:1.02rem; font-weight:800; margin-top:4px;">${this.esc(t.title)}</h4>
                    <p class="wic-def" style="color:var(--text-primary); line-height:1.65;">${this.esc(t.content)}</p>
                </div>
            `;
        }).join('');
    },

    async loadHistory() {
        const res = await this.api('history');
        if (!res.ok) return;

        const tbody = document.getElementById('history-tbody');
        if (!res.history.length) {
            tbody.innerHTML = `<tr><td colspan="7" style="text-align:center; color:var(--text-secondary); padding:28px;">No study history recorded yet. Start a review session to track your progress!</td></tr>`;
            return;
        }

        const ratingBadge = {
            again: { label: 'Again (1d)', bg: 'var(--rose-bg)', color: 'var(--rose)' },
            hard:  { label: 'Hard (1d)', bg: 'var(--amber-bg)', color: 'var(--amber)' },
            good:  { label: 'Learned', bg: 'var(--emerald-bg)', color: 'var(--emerald)' },
            easy:  { label: 'Mastered', bg: 'var(--sky-bg)', color: 'var(--sky)' }
        };

        tbody.innerHTML = res.history.map(h => {
            const rb = ratingBadge[h.rating] || ratingBadge.good;
            return `
                <tr>
                    <td><strong>${this.esc(h.word)}</strong> <small style="color:var(--text-muted)">(${this.esc(h.part_of_speech)})</small></td>
                    <td>${this.esc(h.book_title)} <small style="color:var(--text-muted)">U${h.unit_number}</small></td>
                    <td style="text-transform:capitalize;">${this.esc(h.study_mode)}</td>
                    <td><span class="status-tag" style="background:${rb.bg}; color:${rb.color}">${rb.label} (+${h.next_interval}d)</span></td>
                    <td>Box ${h.box_level}</td>
                    <td>${h.next_review_date || '—'}</td>
                    <td style="color:var(--text-muted); font-size:0.8rem;">${this.esc(h.created_at)}</td>
                </tr>
            `;
        }).join('');
    },

    /* ==================== HELPERS ==================== */

    pronunciationButton(word) {
        const label = this.esc(`Pronounce ${word}`);
        return `<button type="button" class="btn btn-xs btn-glass pronunciation-btn" data-word="${this.esc(word)}" aria-label="${label}" title="${label}" onclick="App.pronounceWord(event, this.dataset.word)">🔊</button>`;
    },

    pronounceWord(event, word) {
        event.stopPropagation();
        return this.pronunciation.play(word);
    },

    changePronunciationVoice() {
        return this.pronunciation.changeVoice();
    },

    openPronunciationSettings() {
        return this.navigate('settings');
    },

    downloadPronunciationVoice() {
        return this.pronunciation.download();
    },

    removePronunciationVoice() {
        return this.pronunciation.remove();
    },

    esc(str) {
        return String(str ?? '')
            .replace(/&/g, '&amp;')
            .replace(/</g, '&lt;')
            .replace(/>/g, '&gt;')
            .replace(/"/g, '&quot;');
    },

    escAttr(str) {
        return this.esc(str).replace(/'/g, '&#39;');
    },

    highlightWord(text, word) {
        const safeText = this.esc(text);
        const clean = String(word || '').trim().replace(/[.*+?^${}()|[\]\\]/g, '\\$&');
        if (!clean) return safeText;
        const stem = clean.length > 5 ? clean.slice(0, -1) : clean;
        const regex = new RegExp(`\\b(${stem}[a-z-]*)\\b`, 'gi');
        return safeText.replace(regex, '<mark>$1</mark>');
    },

    maskWord(text, word) {
        const safeText = this.esc(text);
        const clean = String(word || '').trim().replace(/[.*+?^${}()|[\]\\]/g, '\\$&');
        if (!clean) return safeText;
        const stem = clean.length > 5 ? clean.slice(0, -1) : clean;
        const regex = new RegExp(`\\b(${stem}[a-z-]*)\\b`, 'gi');
        return safeText.replace(regex, '_______');
    }
};

document.addEventListener('DOMContentLoaded', () => App.init());
