/*
 * Help Desk JR - Animações (Motion UI)
 *
 * Só cuida da parte visual. Não envia nada ao servidor e não muda
 * nenhuma regra: se este arquivo não carregar, o sistema funciona igual.
 *
 * - Números do dashboard rolam como um painel até o valor.
 * - Abas e menu lateral: destaque que desliza seguindo o mouse.
 * - Cards do dashboard inclinam levemente com o mouse.
 * - Mensagens de sucesso viram notificações (toasts) no canto da tela.
 * - Depois de uma ação no chamado, o status e o último histórico piscam.
 * - Ao trocar de aba na lista, a tabela mostra um "esqueleto" carregando.
 * - Botões de envio mostram um círculo girando enquanto salvam.
 */
(function () {
    'use strict';

    var reduceMotion = window.matchMedia && window.matchMedia('(prefers-reduced-motion: reduce)').matches;

    var ICONS = {
        success: '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.4" stroke-linecap="round" stroke-linejoin="round"><path class="jr-draw" d="M5 12.5l4.5 4.5L19 7.5"/></svg>',
        reject: '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.4" stroke-linecap="round"><path class="jr-draw" d="M7 7l10 10M17 7L7 17"/></svg>',
        assign: '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><circle cx="12" cy="8" r="4"/><path d="M4 21c1.5-4 4.5-6 8-6s6.5 2 8 6"/></svg>',
        error: '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round"><path d="M12 7v6M12 17h.01"/></svg>',
        warning: '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round"><path d="M12 7v6M12 17h.01"/></svg>',
        info: '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round"><path d="M12 11v6M12 7h.01"/></svg>',
        close: '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round"><path d="M6 6l12 12M18 6L6 18"/></svg>'
    };

    var TITLES = {
        success: 'Pronto',
        approve: 'Chamado aprovado',
        reject: 'Chamado recusado',
        done: 'Chamado concluído',
        assign: 'Chamado atribuído',
        error: 'Algo deu errado',
        warning: 'Atenção',
        info: 'Aviso'
    };

    /* ---------- Notificações (toasts) ---------- */

    var stack = null;

    function getStack() {
        if (stack && document.body.contains(stack)) return stack;
        stack = document.createElement('div');
        stack.className = 'jr-toasts';
        stack.setAttribute('aria-live', 'polite');
        stack.setAttribute('aria-atomic', 'false');
        document.body.appendChild(stack);
        return stack;
    }

    function removeToast(toast) {
        if (!toast || toast.classList.contains('is-leaving')) return;
        clearTimeout(toast._jrTimer);
        if (reduceMotion) { toast.remove(); return; }
        toast.classList.add('is-leaving');
        toast.addEventListener('animationend', function () { toast.remove(); }, { once: true });
        setTimeout(function () { toast.remove(); }, 400);
    }

    /*
     * jrToast('success' | 'error' | 'warning' | 'info' | 'approve' | 'reject' | 'done' | 'assign', 'Mensagem', 'Título opcional')
     * Fica disponível para qualquer tela usar.
     */
    function jrToast(kind, message, title) {
        kind = TITLES[kind] ? kind : 'info';

        var tone = kind;
        var icon = ICONS[kind];
        if (kind === 'approve' || kind === 'done') { tone = 'success'; icon = ICONS.success; }
        if (kind === 'reject') { icon = ICONS.reject; }

        var duration = (tone === 'error' || tone === 'warning') ? 8000 : 5000;

        var toast = document.createElement('div');
        toast.className = 'jr-toast jr-toast-' + tone;
        toast.setAttribute('role', tone === 'error' ? 'alert' : 'status');
        toast.style.setProperty('--jr-toast-duration', duration + 'ms');

        var iconBox = document.createElement('span');
        iconBox.className = 'jr-toast-icon';
        iconBox.setAttribute('aria-hidden', 'true');
        iconBox.innerHTML = icon;

        var body = document.createElement('div');
        body.className = 'jr-toast-body';
        var strong = document.createElement('strong');
        strong.className = 'jr-toast-title';
        strong.textContent = title || TITLES[kind];
        var text = document.createElement('span');
        text.className = 'jr-toast-text';
        text.textContent = message;
        body.appendChild(strong);
        body.appendChild(text);

        var closeBtn = document.createElement('button');
        closeBtn.type = 'button';
        closeBtn.className = 'jr-toast-close';
        closeBtn.setAttribute('aria-label', 'Fechar aviso');
        closeBtn.innerHTML = ICONS.close;
        closeBtn.addEventListener('click', function () { removeToast(toast); });

        var timer = document.createElement('span');
        timer.className = 'jr-toast-timer';
        timer.setAttribute('aria-hidden', 'true');

        toast.appendChild(iconBox);
        toast.appendChild(body);
        toast.appendChild(closeBtn);
        toast.appendChild(timer);

        var box = getStack();
        box.appendChild(toast);

        // No máximo 3 avisos ao mesmo tempo
        while (box.children.length > 3) box.firstElementChild.remove();

        // O tempo pausa com o mouse em cima
        var remaining = duration;
        var startedAt = Date.now();
        function schedule() {
            startedAt = Date.now();
            toast._jrTimer = setTimeout(function () { removeToast(toast); }, remaining);
        }
        toast.addEventListener('mouseenter', function () {
            clearTimeout(toast._jrTimer);
            remaining -= Date.now() - startedAt;
        });
        toast.addEventListener('mouseleave', schedule);
        schedule();

        return toast;
    }

    window.jrToast = jrToast;

    // Escolhe o tipo de aviso pelo texto da mensagem
    function kindFromText(message) {
        var m = message.toLowerCase();
        if (/recusad|rejeitad/.test(m)) return 'reject';
        if (/aprovad/.test(m)) return 'approve';
        if (/fechad|conclu|resolvid/.test(m)) return 'done';
        if (/assumiu|assumido|atribu/.test(m)) return 'assign';
        return 'success';
    }

    // Mensagens de sucesso que a página já mostra viram toast
    function convertFlashMessages() {
        var converted = false;
        var alerts = document.querySelectorAll('.jr2-content .jr2-alert-success');

        alerts.forEach(function (alert) {
            var message = (alert.textContent || '').replace(/\s+/g, ' ').trim();
            if (!message) return;
            jrToast(kindFromText(message), message);
            alert.remove();
            converted = true;
        });

        return converted;
    }

    // Na tela do chamado: destaca o status e o último item do histórico
    function highlightTicketChange() {
        var statusBadge = document.querySelector('.tv-title-row .jr2-status');
        if (statusBadge) statusBadge.classList.add('jr-just-changed');

        var items = document.querySelectorAll('.tv-timeline > li');
        if (items.length) items[items.length - 1].classList.add('jr-just-added');
    }

    /* ---------- Contadores do dashboard (números rolando) ---------- */

    function animateCounters() {
        if (reduceMotion) return;

        document.querySelectorAll('.jr2-stat-value').forEach(function (el, index) {
            var raw = (el.textContent || '').trim();
            if (!/^\d+$/.test(raw)) return;

            var odo = document.createElement('span');
            odo.className = 'jr-odo';
            odo.setAttribute('aria-hidden', 'true');

            var strips = [];
            raw.split('').forEach(function (digit) {
                var col = document.createElement('span');
                col.className = 'jr-odo-col';
                var strip = document.createElement('span');
                strip.className = 'jr-odo-strip';
                var html = '';
                for (var n = 0; n < 20; n++) html += '<span>' + (n % 10) + '</span>';
                strip.innerHTML = html;
                col.appendChild(strip);
                odo.appendChild(col);
                strips.push({ strip: strip, digit: parseInt(digit, 10) });
            });

            el.setAttribute('aria-label', raw);
            el.textContent = '';
            el.appendChild(odo);

            // Cada coluna dá uma volta completa e para no número certo
            setTimeout(function () {
                strips.forEach(function (item, i) {
                    item.strip.style.transitionDelay = (i * 0.08) + 's';
                    item.strip.style.transform = 'translateY(-' + (10 + item.digit) + 'em)';
                });
            }, 140 + index * 90);
        });
    }

    /* ---------- Destaque que desliza (abas e menu lateral) ---------- */

    function moveTo(el, target, container, withHeight) {
        var c = container.getBoundingClientRect();
        var r = target.getBoundingClientRect();
        var x = r.left - c.left + container.scrollLeft;
        el.style.width = r.width + 'px';
        el.style.transform = 'translate(' + x + 'px,' + (withHeight ? (r.top - c.top + container.scrollTop) : 0) + 'px)';
        if (withHeight) el.style.height = r.height + 'px';
    }

    function hoverPill(container, itemSelector) {
        var pill = document.createElement('span');
        pill.className = 'jr-hover-pill';
        pill.setAttribute('aria-hidden', 'true');
        container.insertBefore(pill, container.firstChild);
        container.classList.add('jr-glide');

        container.addEventListener('pointerover', function (event) {
            if (event.pointerType === 'touch') return;
            var item = event.target.closest(itemSelector);
            if (!item || !container.contains(item)) return;
            var wasHidden = !pill.classList.contains('is-visible');
            if (wasHidden) pill.classList.add('is-jump');
            moveTo(pill, item, container, true);
            if (wasHidden) {
                pill.offsetWidth;
                pill.classList.remove('is-jump');
            }
            pill.classList.add('is-visible');
        });

        container.addEventListener('pointerleave', function () {
            pill.classList.remove('is-visible');
        });
    }

    var INK_KEY = 'jr_tab_ink';

    function setupTabs() {
        document.querySelectorAll('.jr2-tabs').forEach(function (tabs) {
            var active = tabs.querySelector('.jr2-tab.active');
            hoverPill(tabs, '.jr2-tab');
            if (!active) return;

            var ink = document.createElement('span');
            ink.className = 'jr-ink';
            ink.setAttribute('aria-hidden', 'true');
            tabs.appendChild(ink);

            // Começa onde a aba anterior estava e desliza até a atual
            var saved = null;
            try { saved = JSON.parse(sessionStorage.getItem(INK_KEY) || 'null'); sessionStorage.removeItem(INK_KEY); } catch (e) {}

            if (saved && saved.path === location.pathname && !reduceMotion) {
                ink.style.transition = 'none';
                ink.style.width = saved.width + 'px';
                ink.style.transform = 'translateX(' + saved.x + 'px)';
                ink.offsetWidth;
                ink.style.transition = '';
                requestAnimationFrame(function () {
                    var r = active.getBoundingClientRect(), c = tabs.getBoundingClientRect();
                    ink.style.width = r.width - 20 + 'px';
                    ink.style.transform = 'translateX(' + (r.left - c.left + tabs.scrollLeft + 10) + 'px)';
                });
            } else {
                ink.style.transition = 'none';
                var r = active.getBoundingClientRect(), c = tabs.getBoundingClientRect();
                ink.style.width = r.width - 20 + 'px';
                ink.style.transform = 'translateX(' + (r.left - c.left + tabs.scrollLeft + 10) + 'px)';
                ink.offsetWidth;
                ink.style.transition = '';
            }

            tabs.addEventListener('click', function (event) {
                if (!event.target.closest('.jr2-tab[href]')) return;
                var r = active.getBoundingClientRect(), c = tabs.getBoundingClientRect();
                try {
                    sessionStorage.setItem(INK_KEY, JSON.stringify({
                        path: location.pathname,
                        x: r.left - c.left + tabs.scrollLeft + 10,
                        width: r.width - 20
                    }));
                } catch (e) {}
            }, true);
        });
    }

    function setupSidebarGlide() {
        var nav = document.querySelector('.jr-sidebar .jr-sidebar-nav');
        if (nav) hoverPill(nav, '.jr-sidebar-link');
    }

    /* ---------- Cards que inclinam com o mouse ---------- */

    function setupTilt() {
        if (reduceMotion || !window.matchMedia('(hover: hover) and (pointer: fine)').matches) return;

        document.querySelectorAll('a.jr2-stat').forEach(function (card) {
            var frame = 0;

            card.addEventListener('pointermove', function (event) {
                var r = card.getBoundingClientRect();
                var px = (event.clientX - r.left) / r.width;
                var py = (event.clientY - r.top) / r.height;
                cancelAnimationFrame(frame);
                frame = requestAnimationFrame(function () {
                    card.style.setProperty('--mx', (px * 100) + '%');
                    card.style.setProperty('--my', (py * 100) + '%');
                    card.style.setProperty('--ry', ((px - 0.5) * 8).toFixed(2) + 'deg');
                    card.style.setProperty('--rx', ((0.5 - py) * 8).toFixed(2) + 'deg');
                    card.classList.add('jr-tilting');
                });
            });

            card.addEventListener('pointerleave', function () {
                cancelAnimationFrame(frame);
                card.classList.remove('jr-tilting');
            });
        });
    }

    /* ---------- Skeleton na tabela ---------- */

    function showTableSkeleton() {
        var tbody = document.querySelector('.jr2-content .jr2-table tbody');
        if (!tbody) return;

        var table = tbody.closest('table');
        var columns = table.querySelectorAll('thead th').length || 5;
        var widths = ['38%', '72%', '54%', '64%', '46%', '30%'];
        var html = '';

        for (var r = 0; r < 6; r++) {
            html += '<tr class="jr-skeleton-row" aria-hidden="true">';
            for (var c = 0; c < columns; c++) {
                html += '<td><span class="jr-skel" style="width:' + widths[(r + c) % widths.length] + '"></span></td>';
            }
            html += '</tr>';
        }

        tbody.innerHTML = html;
        table.setAttribute('aria-busy', 'true');
    }

    function isPlainClick(event) {
        return event.button === 0 && !event.metaKey && !event.ctrlKey && !event.shiftKey && !event.altKey;
    }

    document.addEventListener('click', function (event) {
        var tab = event.target.closest && event.target.closest('.jr2-tab[href]');
        if (!tab || !isPlainClick(event) || event.defaultPrevented) return;
        if (tab.classList.contains('active')) return;

        document.querySelectorAll('.jr2-tab.active').forEach(function (t) { t.classList.remove('active'); });
        tab.classList.add('active');
        showTableSkeleton();
    });

    /* ---------- Botões carregando ---------- */

    document.addEventListener('submit', function (event) {
        if (event.defaultPrevented) return;

        var form = event.target;
        if (!form || (form.getAttribute('method') || '').toLowerCase() === 'dialog') return;

        var button = event.submitter || form.querySelector('button[type="submit"], button:not([type])');
        if (button && button.classList.contains('jr2-btn')) {
            button.classList.add('is-loading');
            button.setAttribute('aria-busy', 'true');
        }

        // Filtros da lista (formulário GET) mostram o esqueleto da tabela
        if ((form.getAttribute('method') || 'get').toLowerCase() === 'get') {
            showTableSkeleton();
        }
    });

    // Ao voltar pelo navegador, os botões não ficam presos em "carregando"
    window.addEventListener('pageshow', function (event) {
        if (!event.persisted) return;
        document.querySelectorAll('.jr2-btn.is-loading').forEach(function (b) {
            b.classList.remove('is-loading');
            b.removeAttribute('aria-busy');
        });
    });

    /* ---------- Início ---------- */

    function init() {
        var hadSuccess = convertFlashMessages();
        if (hadSuccess) highlightTicketChange();
        animateCounters();
        setupTabs();
        setupSidebarGlide();
        setupTilt();
    }

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', init);
    } else {
        init();
    }
})();
